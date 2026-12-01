package cmd

import (
	"bytes"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/rules"
)

func runBridgeAccounts(t *testing.T, args ...string) (string, error) {
	t.Helper()
	var out, errOut bytes.Buffer
	cmd := newRootCmd()
	cmd.SetOut(&out)
	cmd.SetErr(&errOut)
	cmd.SetArgs(append([]string{"bridge", "accounts"}, args...))
	err := cmd.Execute()

	return out.String(), err
}

func TestClaudeLoginCommand(t *testing.T) {
	for dir, want := range map[string]string{
		"":                          "env -u CLAUDE_CONFIG_DIR claude auth login",
		"/home/me/.claude-worker/":  "CLAUDE_CONFIG_DIR=/home/me/.claude-worker/ claude auth login",
		"/home/me//cfg":             "CLAUDE_CONFIG_DIR=/home/me//cfg claude auth login",
		"/home/me/.claude-worker":   "CLAUDE_CONFIG_DIR=~/.claude-worker claude auth login",
		"/home/me/cfg/worker":       "CLAUDE_CONFIG_DIR=~/cfg/worker claude auth login",
		"/home/me/my config":        "CLAUDE_CONFIG_DIR='/home/me/my config' claude auth login",
		"/home/me/a;rm":             "CLAUDE_CONFIG_DIR='/home/me/a;rm' claude auth login",
		"/home/me/it's":             `CLAUDE_CONFIG_DIR='/home/me/it'\''s' claude auth login`,
		"/home/mel/.claude":         "CLAUDE_CONFIG_DIR=/home/mel/.claude claude auth login",
		"/home/me":                  "CLAUDE_CONFIG_DIR=/home/me claude auth login",
		"/srv/claude worker/config": "CLAUDE_CONFIG_DIR='/srv/claude worker/config' claude auth login",
	} {
		if got := claudeLoginCommand(dir, "/home/me"); got != want {
			t.Errorf("claudeLoginCommand(%q) = %q, want %q", dir, got, want)
		}
	}
}

// A run can hold an account whose auth status passes, so the command reads the
// state of the running bridge.
func TestBridgeAccountsShowsTheFixOfAHeldAccount(t *testing.T) {
	shortConfigHome(t)
	h, f := loginHarness(t)
	h.offer(f, workRequest(1, 87, "implement", "open"))
	res := h.router.status()
	res.Name = "laptop"
	res.Accounts[0].ConfigDir = filepath.Join(os.Getenv("HOME"), ".claude-worker")
	fakeBridge(t, "rules.yaml", statusOps(res))

	out, err := runBridgeAccounts(t)

	want := "laptop\n  claude (claude-code): failing: login expired\n    Fix: CLAUDE_CONFIG_DIR=~/.claude-worker claude auth login\n\nAfter you log in, the bridge takes the work back within 5 minutes. Run `loupe bridge reload` to check at once.\n"
	if err != nil || out != want {
		t.Fatalf("err = %v, out = %q", err, out)
	}
}

func TestStatusAccountsReadsTheConfigFolderOfTheBridge(t *testing.T) {
	t.Setenv("CLAUDE_CONFIG_DIR", "/home/me/.claude-bridge")
	set, _ := loadRules(t, workRules, rules.Defaults{})

	got := statusAccounts(set, map[string]rules.Failure{"claude": {Reason: "login expired"}}, map[string]string{"claude": "login"}, nil, nil)

	if len(got) != 1 || got[0].ConfigDir != "/home/me/.claude-bridge" {
		t.Fatalf("accounts = %+v", got)
	}
}

func TestBridgeAccountsGivesAClaudeFixForALoginOnly(t *testing.T) {
	shortConfigHome(t)
	res := validStatus("laptop")
	res.Accounts = []statusAccount{
		{Name: "codex", Harness: "codex", Reason: "not logged in", Cause: "login"},
		{Name: "claude", Harness: "claude-code", Reason: "claude is not on PATH"},
		{Name: "spare", Harness: "claude-code", Unused: true, FailedProjects: map[string]string{"plans": "bad\x1b[2Jthing"}},
	}
	fakeBridge(t, "rules.yaml", statusOps(res))

	out, err := runBridgeAccounts(t)

	if err != nil || strings.Contains(out, "Fix:") || strings.Contains(out, "\x1b") {
		t.Fatalf("err = %v, out = %q", err, out)
	}
	for _, line := range []string{
		"  codex (codex): failing: not logged in\n",
		"  claude (claude-code): failing: claude is not on PATH\n",
		"  spare (claude-code, unused): ready, failing for some projects\n    project plans: bad",
	} {
		if !strings.Contains(out, line) {
			t.Errorf("no %q in %q", line, out)
		}
	}
}

func TestBridgeAccountsExplainsAnOlderBridge(t *testing.T) {
	for name, ops := range map[string]controlOps{
		"no status op":   {},
		"no account key": statusOps(validStatus("laptop")),
	} {
		t.Run(name, func(t *testing.T) {
			shortConfigHome(t)
			fakeBridge(t, "rules.yaml", ops)

			out, err := runBridgeAccounts(t)

			if err == nil || !strings.Contains(out, "older CLI that cannot list its accounts") {
				t.Fatalf("err = %v, out = %q", err, out)
			}
		})
	}
}

func TestAStatusAnswerWithNoAccountKeepsTheKey(t *testing.T) {
	set, _ := loadRules(t, workRules, rules.Defaults{})
	body, err := json.Marshal(statusResult{Accounts: statusAccounts(set, nil, nil, nil, nil)[:0]})
	if err != nil || !strings.Contains(string(body), `"accounts":[]`) {
		t.Fatalf("body = %s, err = %v", body, err)
	}
}

func TestBridgeAccountsPicksABridgeByName(t *testing.T) {
	shortConfigHome(t)
	one, two := validStatus("alpha"), validStatus("beta")
	one.Accounts = []statusAccount{{Name: "first", Harness: "claude-code"}}
	two.Accounts = []statusAccount{{Name: "second", Harness: "claude-code"}}
	fakeBridge(t, "one.yaml", statusOps(one))
	fakeBridge(t, "two.yaml", statusOps(two))

	out, err := runBridgeAccounts(t, "--bridge", "beta")

	if err != nil || out != "beta\n  second (claude-code): ready\n" {
		t.Fatalf("err = %v, out = %q", err, out)
	}
}

func TestBridgeAccountsChecksTheRuleFileWithNoBridge(t *testing.T) {
	shortConfigHome(t)
	bin := t.TempDir()
	if err := os.WriteFile(filepath.Join(bin, "claude"), []byte("#!/bin/sh\nexit 1\n"), 0o700); err != nil {
		t.Fatal(err)
	}
	t.Setenv("PATH", bin+string(os.PathListSeparator)+os.Getenv("PATH"))
	t.Setenv("CLAUDE_CONFIG_DIR", "")
	dir := t.TempDir()
	path := filepath.Join(dir, "rules.yaml")
	if err := os.WriteFile(path, []byte(strings.ReplaceAll(workRules, "{dir}", dir)), 0o600); err != nil {
		t.Fatal(err)
	}

	out, err := runBridgeAccounts(t, "--rules", path)

	if err != nil || !strings.Contains(out, "No bridge is running.") || !strings.Contains(out, "failing: not logged in\n    Fix: env -u CLAUDE_CONFIG_DIR claude auth login\n") || !strings.Contains(out, "loupe bridge run -d") {
		t.Fatalf("err = %v, out = %q", err, out)
	}

	if _, err := runBridgeAccounts(t, "--rules", filepath.Join(dir, "none.yaml")); err == nil {
		t.Fatal("a missing rule file passed")
	}
}

func TestAStatusAccountWithALoginDateCarriesItsConfigFolder(t *testing.T) {
	t.Setenv("CLAUDE_CONFIG_DIR", "/home/me/.claude-bridge")
	set, _ := loadRules(t, workRules, rules.Defaults{})

	got := statusAccounts(set, nil, nil, nil, map[string]time.Time{"claude": oldExpiry})

	if len(got) != 1 || got[0].ConfigDir != "/home/me/.claude-bridge" || !got[0].LoginExpiresAt.Equal(oldExpiry) {
		t.Fatalf("accounts = %+v", got)
	}
}

func TestPrintAccountsWarnsOfALoginThatEndsWithinThreeDays(t *testing.T) {
	now := time.Date(2026, 12, 1, 12, 0, 0, 0, time.UTC)
	fix := "    Fix: CLAUDE_CONFIG_DIR=~/.claude-worker claude auth login\n"
	for name, tc := range map[string]struct {
		account    statusAccount
		want       string
		held, soon bool
	}{
		"in three days":     {statusAccount{LoginExpiresAt: now.Add(72 * time.Hour)}, "    Login expiry date: 2026-12-04T12:00:00Z\n" + fix, false, true},
		"later":             {statusAccount{LoginExpiresAt: now.Add(72*time.Hour + time.Second)}, "", false, false},
		"past":              {statusAccount{LoginExpiresAt: now.Add(-time.Hour)}, "    Login expiry date: 2026-12-01T11:00:00Z\n" + fix, false, true},
		"no date":           {statusAccount{}, "", false, false},
		"codex":             {statusAccount{Harness: "codex", LoginExpiresAt: now}, "", false, false},
		"waits, date past":  {statusAccount{Reason: "login expired", Cause: "login", LoginExpiresAt: now}, "    Login expiry date: 2026-12-01T12:00:00Z\n" + fix, true, false},
		"waits, date later": {statusAccount{Reason: "login expired", Cause: "login", LoginExpiresAt: now.Add(96 * time.Hour)}, fix, true, false},
		"waits, no date":    {statusAccount{Reason: "login expired", Cause: "login"}, fix, true, false},
	} {
		t.Run(name, func(t *testing.T) {
			a := tc.account
			a.Name, a.ConfigDir = "claude", "/home/me/.claude-worker"
			if a.Harness == "" {
				a.Harness = "claude-code"
			}
			var out bytes.Buffer

			held, soon := printAccounts(&out, []statusAccount{a}, "/home/me", now)

			_, rest, _ := strings.Cut(out.String(), "\n")
			if rest != tc.want || held != tc.held || soon != tc.soon {
				t.Fatalf("held = %v, soon = %v, rest = %q", held, soon, rest)
			}
		})
	}
}

func TestBridgeAccountsAsksForAReloadAfterTheLoginOfAnExpiringAccount(t *testing.T) {
	shortConfigHome(t)
	res := validStatus("laptop")
	ends := time.Now().Add(time.Hour).UTC().Truncate(time.Second)
	res.Accounts = []statusAccount{{Name: "claude", Harness: "claude-code", LoginExpiresAt: ends}}
	fakeBridge(t, "rules.yaml", statusOps(res))

	out, err := runBridgeAccounts(t)

	want := "laptop\n  claude (claude-code): ready\n    Login expiry date: " + ends.Format(time.RFC3339) + "\n    Fix: env -u CLAUDE_CONFIG_DIR claude auth login\n\n" +
		"After you log in, run `loupe bridge reload`. Without it, a failing account comes back within 5 minutes, but the new date of a ready account can wait for the daily check.\n"
	if err != nil || out != want {
		t.Fatalf("err = %v, out = %q", err, out)
	}
}

func TestBridgeAccountsWithNoBridgeShowsAnExpiringLogin(t *testing.T) {
	shortConfigHome(t)
	bin := t.TempDir()
	ends := time.Now().Add(time.Hour).UTC().Truncate(time.Second)
	body := "#!/bin/sh\necho '{\"loggedIn\":true,\"loginExpiresAt\":\"" + ends.Format(time.RFC3339) + "\"}'\n"
	if err := os.WriteFile(filepath.Join(bin, "claude"), []byte(body), 0o700); err != nil {
		t.Fatal(err)
	}
	t.Setenv("PATH", bin+string(os.PathListSeparator)+os.Getenv("PATH"))
	t.Setenv("CLAUDE_CONFIG_DIR", "")
	dir := t.TempDir()
	path := filepath.Join(dir, "rules.yaml")
	if err := os.WriteFile(path, []byte(strings.ReplaceAll(workRules, "{dir}", dir)), 0o600); err != nil {
		t.Fatal(err)
	}

	out, err := runBridgeAccounts(t, "--rules", path)

	want := "    Login expiry date: " + ends.Format(time.RFC3339) + "\n    Fix: env -u CLAUDE_CONFIG_DIR claude auth login\n\nAfter you log in, start the bridge with `loupe bridge run -d`.\n"
	if err != nil || !strings.HasSuffix(out, want) {
		t.Fatalf("err = %v, out = %q", err, out)
	}
}
