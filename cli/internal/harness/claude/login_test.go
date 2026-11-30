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

func TestStatusProblemReadsTheLoginFields(t *testing.T) {
	now := time.Date(2026, 11, 20, 20, 0, 0, 0, time.UTC)
	for name, tc := range map[string]struct {
		out, want string
	}{
		"logged in":           {`{"loggedIn":true,"loginExpiresAt":"2026-12-19T18:17:58.049Z"}`, ""},
		"no expiry":           {`{"loggedIn":true,"loginExpiresAt":null}`, ""},
		"logged out":          {`{"loggedIn":false}`, "not logged in"},
		"past its time limit": {`{"loggedIn":true,"loginExpiresAt":"2026-11-20T19:00:00.000Z"}`, ReasonLoginExpired},
		"not JSON":            {`Logged in`, ""},
		"unknown shape":       {`{"loginExpiresAt":12}`, ""},
	} {
		t.Run(name, func(t *testing.T) {
			got := statusProblem([]byte(tc.out), now, "")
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
