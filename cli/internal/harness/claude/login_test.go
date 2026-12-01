package claude

import (
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/harness"
)

const expiredMessage = "Failed to authenticate: this login reached its time limit and cannot be renewed. Run `claude auth login` to sign in again, or use `claude setup-token` and set CLAUDE_CODE_OAUTH_TOKEN for unattended jobs"

func TestOnlyTheLoginNoticeOfClaudeCountsAsNoTurn(t *testing.T) {
	for name, tc := range map[string]struct {
		model, text string
		want        int
	}{
		"the notice":                    {"<synthetic>", expiredMessage, 0},
		"a model that quotes it":        {"claude-opus-5-5", expiredMessage, 1},
		"another synthetic notice":      {"<synthetic>", "Failed to authenticate. API Error: 401 Invalid bearer token", 1},
		"a model that says other words": {"claude-opus-5-5", "ok", 1},
	} {
		t.Run(name, func(t *testing.T) {
			line, err := json.Marshal(map[string]any{"type": "assistant", "parent_tool_use_id": nil, "message": map[string]any{
				"id": "msg_1", "model": tc.model, "content": []map[string]any{{"type": "text", "text": tc.text}},
				"usage": map[string]int{"input_tokens": 0, "cache_read_input_tokens": 0, "cache_creation_input_tokens": 0},
			}})
			if err != nil {
				t.Fatal(err)
			}
			path := filepath.Join(t.TempDir(), "stdout")
			if err := os.WriteFile(path, append(line, '\n'), 0o600); err != nil {
				t.Fatal(err)
			}

			out, err := ReadFile(path)

			if err != nil || out.AssistantTurns != tc.want || (out.FirstTurn != nil) != (tc.want == 1) {
				t.Fatalf("turns = %d, first = %+v, err = %v", out.AssistantTurns, out.FirstTurn, err)
			}
		})
	}
}

func TestReadStatusReadsTheLoginFields(t *testing.T) {
	now := time.Date(2026, 11, 20, 20, 0, 0, 0, time.UTC)
	ends := time.Date(2026, 12, 19, 18, 17, 58, 0, time.UTC)
	dated := func(at time.Time) harness.LoginExpiry { return harness.LoginExpiry{Read: true, At: at} }
	read, unread := harness.LoginExpiry{Read: true}, harness.LoginExpiry{}
	for name, tc := range map[string]struct {
		out, want string
		expiry    harness.LoginExpiry
	}{
		"logged in":           {`{"loggedIn":true,"loginExpiresAt":"2026-12-19T18:17:58.049Z"}`, "", dated(ends)},
		"an offset":           {`{"loggedIn":true,"loginExpiresAt":"2026-12-19T19:17:58+01:00"}`, "", dated(ends)},
		"no expiry":           {`{"loggedIn":true,"loginExpiresAt":null}`, "", read},
		"no expiry key":       {`{"loggedIn":true}`, "", read},
		"logged out":          {`{"loggedIn":false}`, "not logged in", read},
		"past its time limit": {`{"loggedIn":true,"loginExpiresAt":"2026-11-20T19:00:00.000Z"}`, ReasonLoginExpired, dated(time.Date(2026, 11, 20, 19, 0, 0, 0, time.UTC))},
		"not a date":          {`{"loggedIn":true,"loginExpiresAt":"soon"}`, "", unread},
		"not JSON":            {`Logged in`, "", unread},
		"null":                {`null`, "", unread},
		"unknown shape":       {`{"loginExpiresAt":12}`, "", unread},
	} {
		t.Run(name, func(t *testing.T) {
			got, expiry := readStatus([]byte(tc.out), now, "")
			if expiry.Read != tc.expiry.Read || expiry.At != tc.expiry.At {
				t.Fatalf("expiry = %+v, want %+v", expiry, tc.expiry)
			}
			if tc.want == "" {
				if got != nil {
					t.Fatalf("problem = %+v", got)
				}

				return
			}
			if got == nil || got.Reason != tc.want || got.Cause != harness.CauseLogin {
				t.Fatalf("problem = %+v, want %q", got, tc.want)
			}
		})
	}
}

func TestCheckWithExpiryRunsAuthStatusOnce(t *testing.T) {
	for name, tc := range map[string]struct {
		script string
		read   bool
	}{
		"an answer":        {`echo '{"loggedIn":true,"loginExpiresAt":"2999-01-02T03:04:05.678Z"}'`, true},
		"a failed command": {`echo '{"loggedIn":true,"loginExpiresAt":"2999-01-02T03:04:05.678Z"}'; exit 1`, false},
	} {
		t.Run(name, func(t *testing.T) {
			isolate(t)
			dir := t.TempDir()
			log := filepath.Join(dir, "calls.log")
			body := "#!/bin/sh\necho \"$*\" >> " + shellQuote(log) + "\n" + tc.script + "\n"
			if err := os.WriteFile(filepath.Join(dir, "claude"), []byte(body), 0o700); err != nil {
				t.Fatal(err)
			}
			t.Setenv("PATH", dir+string(os.PathListSeparator)+os.Getenv("PATH"))

			_, expiry := New("").CheckWithExpiry(context.Background(), harness.CheckSpec{Projects: map[string]string{"a": t.TempDir(), "b": t.TempDir()}})

			if expiry.Read != tc.read || expiry.At.IsZero() == tc.read {
				t.Fatalf("expiry = %+v", expiry)
			}
			calls, err := os.ReadFile(log)
			if err != nil || string(calls) != "auth status\n" {
				t.Fatalf("calls = %q, err = %v", calls, err)
			}
		})
	}
}

func TestACheckWithNoClaudeReadsNoStatus(t *testing.T) {
	isolate(t)

	problems, expiry := New("").CheckWithExpiry(context.Background(), harness.CheckSpec{Env: []string{"PATH=" + t.TempDir()}})

	if len(problems) != 1 || expiry.Read {
		t.Fatalf("problems = %+v, expiry = %+v", problems, expiry)
	}
}

func TestProbeLoginPassesOnlyOnAResultWithNoError(t *testing.T) {
	login, err := json.Marshal(expiredMessage)
	if err != nil {
		t.Fatal(err)
	}
	for name, tc := range map[string]struct {
		script, want string
	}{
		"success":              {`echo '{"type":"result","subtype":"success","is_error":false}'`, ""},
		"success, exit 1":      {`echo '{"type":"result","subtype":"success","is_error":false}'; exit 1`, ""},
		"error, exit 0":        {`echo '{"type":"result","subtype":"success","is_error":true,"result":"Failed to authenticate. API Error: 401"}'`, "login probe failed"},
		"over the budget":      {`echo '{"type":"result","subtype":"error_max_budget_usd","is_error":true}'; exit 1`, "login probe failed"},
		"the login message":    {`cat <<'END'` + "\n" + `{"type":"result","subtype":"success","is_error":true,"result":` + string(login) + "}\nEND", ReasonLoginExpired},
		"no JSON":              {`echo boom >&2; exit 1`, "login probe failed"},
		"no is_error":          {`echo '{"type":"result","subtype":"success"}'`, "login probe failed"},
		"runs past its budget": {`exec sleep 5`, "login probe failed"},
	} {
		t.Run(name, func(t *testing.T) {
			isolate(t)
			previous := probeTimeout
			probeTimeout = 2 * time.Second
			t.Cleanup(func() { probeTimeout = previous })
			dir := t.TempDir()
			log := filepath.Join(dir, "calls.log")
			body := "#!/bin/sh\necho \"$CLAUDE_CONFIG_DIR|$(pwd)|$*\" >> " + shellQuote(log) + "\n" + tc.script + "\n"
			if err := os.WriteFile(filepath.Join(dir, "claude"), []byte(body), 0o700); err != nil {
				t.Fatal(err)
			}
			t.Setenv("PATH", dir+string(os.PathListSeparator)+os.Getenv("PATH"))
			project, config := t.TempDir(), t.TempDir()

			got := New(config).ProbeLogin(context.Background(), harness.CheckSpec{ConfigDir: config, Env: []string{"CLAUDE_CONFIG_DIR=" + config}, Projects: map[string]string{"loupe": project}})

			if tc.want == "" && got != nil || tc.want != "" && (got == nil || got.Reason != tc.want || got.Cause != harness.CauseLogin) {
				t.Fatalf("problem = %+v, want %q", got, tc.want)
			}
			calls, err := os.ReadFile(log)
			if err != nil {
				t.Fatal(err)
			}
			line := string(calls)
			if !strings.HasPrefix(line, config+"|") || strings.Contains(line, project) || !strings.Contains(line, "loupe-login-probe-") {
				t.Fatalf("the probe ran in the wrong place:\n%s", line)
			}
			for _, flag := range []string{"--model haiku", "--max-budget-usd 0.01", "--no-session-persistence", "--output-format json", "--strict-mcp-config"} {
				if !strings.Contains(line, flag) {
					t.Fatalf("the probe has no %s:\n%s", flag, line)
				}
			}
		})
	}
}

// The probe takes the claude of the first project that has one, as the check does.
func TestProbeLoginFindsTheClaudeOfALaterProject(t *testing.T) {
	isolate(t)
	without, with := t.TempDir(), t.TempDir()
	mkdir(t, filepath.Join(with, "bin"))
	body := "#!/bin/sh\necho '{\"type\":\"result\",\"subtype\":\"success\",\"is_error\":false}'\n"
	if err := os.WriteFile(filepath.Join(with, "bin", "claude"), []byte(body), 0o700); err != nil {
		t.Fatal(err)
	}

	got := New("").ProbeLogin(context.Background(), harness.CheckSpec{Env: []string{"PATH=bin"}, Projects: map[string]string{"a": without, "b": with}})

	if got != nil {
		t.Fatalf("problem = %+v", got)
	}
}
