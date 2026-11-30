package cmd

import (
	"context"
	"encoding/json"
	"maps"
	"os"
	"path/filepath"
	"reflect"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/api"
	"github.com/loupe-ac/loupe/cli/internal/envallow"
	harn "github.com/loupe-ac/loupe/cli/internal/harness"
	"github.com/loupe-ac/loupe/cli/internal/rules"
)

// loggedInClaude puts on PATH a claude that is logged in only for a config
// folder that holds a file named in, and lists no plugin.
func loggedInClaude(t *testing.T) {
	t.Helper()
	dir := t.TempDir()
	body := "#!/bin/sh\ncase \"$1\" in\nauth) [ -f \"$CLAUDE_CONFIG_DIR/in\" ] ;;\nplugin) echo '[]' ;;\nesac\n"
	if err := os.WriteFile(filepath.Join(dir, "claude"), []byte(body), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dir, "loupe"), []byte("#!/bin/sh\n"), 0o700); err != nil {
		t.Fatal(err)
	}
	t.Setenv("PATH", dir+string(os.PathListSeparator)+os.Getenv("PATH"))
	t.Setenv("CLAUDE_CONFIG_DIR", t.TempDir())
	t.Setenv("HOME", t.TempDir())
}

// readyProject is a project folder that declares the loupe MCP server and
// holds the Loupe skills.
func readyProject(t *testing.T) string {
	t.Helper()
	dir := t.TempDir()
	if err := os.MkdirAll(filepath.Join(dir, ".claude", "skills", "loupe-board"), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dir, ".claude", "skills", "loupe-board", "SKILL.md"), nil, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dir, ".mcp.json"), []byte(`{"mcpServers":{"loupe":{"command":"loupe","args":["mcp"]}}}`), 0o600); err != nil {
		t.Fatal(err)
	}

	return dir
}

// accountSet has three accounts: broken reads an env file that is not there,
// out is logged out, and in is ready.
func accountSet(t *testing.T) (*rules.Set, string) {
	t.Helper()
	in, out := t.TempDir(), t.TempDir()
	if err := os.WriteFile(filepath.Join(in, "in"), nil, 0o600); err != nil {
		t.Fatal(err)
	}
	missing := filepath.Join(t.TempDir(), "secret.env")
	body := "accounts:\n" +
		"  broken:\n    harness: claude-code\n    envFile: " + missing + "\n" +
		"  out:\n    harness: claude-code\n    configDir: " + out + "\n" +
		"  in:\n    harness: claude-code\n    configDir: " + in + "\n" +
		"defaults:\n  account: in\nprojects:\n  loupe:\n    dir: " + readyProject(t) + "\nwork:\n" +
		"  plan:\n    prompt: go\n  fix:\n    prompt: go\n    account: broken\n  review:\n    prompt: go\n    account: out\n"
	set, err := rules.Parse([]byte(body), rules.Defaults{})
	if err != nil {
		t.Fatal(err)
	}

	return set, missing
}

func TestCheckAccountsChecksEachUsedAccount(t *testing.T) {
	loggedInClaude(t)
	set, missing := accountSet(t)

	got := checkAccounts(context.Background(), set)
	if names := []string{got[0].name, got[1].name, got[2].name}; len(got) != 3 || !slices.Equal(names, []string{"broken", "in", "out"}) {
		t.Fatalf("checkAccounts = %+v", got)
	}
	if got[0].reason() != "env file does not read" || !strings.Contains(got[0].detail(), missing) {
		t.Fatalf("broken = %+v", got[0])
	}
	if got[1].reason() != "" || got[1].harness != "claude-code" {
		t.Fatalf("in = %+v", got[1])
	}
	if got[2].reason() != "not logged in" || !strings.Contains(got[2].detail(), "claude auth login") {
		t.Fatalf("out = %+v", got[2])
	}
	if off := accountsOff(got); len(off) != 2 || off["broken"].Reason == "" || off["out"].Reason == "" {
		t.Fatalf("accountsOff = %v", off)
	}
}

// The heartbeat carries a row for each used account, and no row names a path,
// so neither a folder nor an env file leaves the machine.
func TestTheHeartbeatReportsEachAccountWithNoPath(t *testing.T) {
	loggedInClaude(t)
	set, _ := accountSet(t)
	if hb := heartbeatBody(set); hb.Accounts != nil {
		t.Fatalf("an unchecked set reports accounts: %+v", hb.Accounts)
	}

	set.SetAccountProblems(accountsOff(checkAccounts(context.Background(), set)))
	hb := heartbeatBody(set)
	want := []api.AccountReport{
		{Name: "broken", Harness: "claude-code", State: api.AccountFailing, Reason: "env file does not read", Used: true, Kinds: []string{"fix"}, StopAt: 95},
		{Name: "in", Harness: "claude-code", State: api.AccountReady, Used: true, Kinds: []string{"plan"}, StopAt: 95},
		{Name: "out", Harness: "claude-code", State: api.AccountFailing, Reason: "not logged in", Used: true, Kinds: []string{"review"}, StopAt: 95},
	}
	if !reflect.DeepEqual(hb.Accounts, want) {
		t.Fatalf("Accounts = %+v, want %+v", hb.Accounts, want)
	}
	b, err := json.Marshal(hb.Accounts)
	if err != nil {
		t.Fatal(err)
	}
	if strings.Contains(string(b), "/") {
		t.Fatalf("the account rows name a path: %s", b)
	}
	if !strings.Contains(string(b), `{"name":"in","harness":"claude-code","state":"ready","used":true,"kinds":["plan"],"stopAt":95}`) {
		t.Fatalf("a ready row = %s", b)
	}
}

// A checked set whose rules use no account still reports each declared
// account, as unused.
func TestACheckedSetOfCommandsSendsUnusedAccountRows(t *testing.T) {
	body := "accounts:\n  claude:\n    harness: claude-code\ndefaults:\n  account: claude\nprojects:\n  loupe:\n    dir: " + t.TempDir() +
		"\nwork:\n  test:\n    action: command\n    run: [make]\n"
	set, err := rules.Parse([]byte(body), rules.Defaults{})
	if err != nil {
		t.Fatal(err)
	}
	set.SetAccountProblems(accountsOff(checkAccounts(context.Background(), set)))
	b, err := json.Marshal(heartbeatBody(set))
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(b), `"accounts":[{"name":"claude","harness":"claude-code",`) || !strings.Contains(string(b), `"used":false,"kinds":[],"stopAt":95}]`) {
		t.Fatalf("heartbeat body = %s", b)
	}
}

func TestAReloadTurnsOffAFailingAccount(t *testing.T) {
	h := newHarness(t)
	client := &fakeHeartbeats{}
	hh := startHeartbeater(t, client, time.Minute)
	h.router.heartbeat = hh.h
	src := h.source(defaultRules)
	src.checkAccounts = func(_ context.Context, set *rules.Set) []accountResult {
		return []accountResult{{name: "claude", harness: "claude-code", used: true, problems: []harn.Problem{{Reason: "not logged in", Detail: "run `claude auth login`"}}}}
	}

	res := h.router.reload(context.Background(), src)
	if !res.OK || res.AccountsOff["claude"] != "not logged in" {
		t.Fatalf("result = %+v", res)
	}
	line := h.only(t, "account_failed")
	for key, want := range map[string]string{"account": "claude", "harness": "claude-code", "reason": "not logged in", "detail": "run `claude auth login`"} {
		if got := str(t, line, key); got != want {
			t.Fatalf("account_failed %s = %q, want %q", key, got, want)
		}
	}
	if m := h.router.rules().MatchWork(workRequest(1, 7, "plan", api.WorkRequestOpen)); m.Skip != rules.NoRule {
		t.Fatalf("match on a failing account = %+v", m)
	}
	// sent waits for the n-th heartbeat, and gives its account rows.
	sent := func(n int) []api.AccountReport {
		t.Helper()
		var rows []api.AccountReport
		eventually(t, "the heartbeat of the swap", func() bool {
			client.mu.Lock()
			defer client.mu.Unlock()
			if len(client.sent) < n {
				return false
			}
			rows = client.sent[n-1].Accounts

			return true
		})

		return rows
	}
	if rows := sent(1); rows != nil {
		t.Fatalf("the heartbeat before the reload has account rows %+v", rows)
	}
	if rows, want := sent(2), []api.AccountReport{{Name: "claude", Harness: "claude-code", State: api.AccountFailing, Reason: "not logged in", Used: true, Kinds: []string{"plan"}, StopAt: 95}}; !reflect.DeepEqual(rows, want) {
		t.Fatalf("the heartbeat of the swap has rows %+v, want %+v", rows, want)
	}

	// A later reload that finds the account ready sends the ready row.
	src.checkAccounts = func(context.Context, *rules.Set) []accountResult {
		return []accountResult{{name: "claude", harness: "claude-code", used: true}}
	}
	if res := h.router.reload(context.Background(), src); !res.OK || res.AccountsOff != nil {
		t.Fatalf("result = %+v", res)
	}
	if rows, want := sent(3), []api.AccountReport{{Name: "claude", Harness: "claude-code", State: api.AccountReady, Used: true, Kinds: []string{"plan"}, StopAt: 95}}; !reflect.DeepEqual(rows, want) {
		t.Fatalf("the heartbeat of the second swap has rows %+v, want %+v", rows, want)
	}
}

func TestALongReasonFitsTheServerLimit(t *testing.T) {
	long := strings.Repeat("loupe MCP server not declared for project p; ", 10)
	got := cutReason(long)
	if n := len([]rune(got)); n != maxAccountReason {
		t.Fatalf("cutReason gave %d characters, want %d", n, maxAccountReason)
	}
	if short := "not logged in"; cutReason(short) != short {
		t.Fatalf("cutReason changed a short reason to %q", cutReason(short))
	}
}

// An account that no rule runs on is checked and reported, and its failure
// turns nothing off.
func TestAFailingUnusedAccountIsReportedAndTurnsNothingOff(t *testing.T) {
	loggedInClaude(t)
	in, out := t.TempDir(), t.TempDir()
	if err := os.WriteFile(filepath.Join(in, "in"), nil, 0o600); err != nil {
		t.Fatal(err)
	}
	body := "accounts:\n  in:\n    harness: claude-code\n    configDir: " + in + "\n" +
		"  spare:\n    harness: claude-code\n    configDir: " + out + "\n" +
		"defaults:\n  account: in\nprojects:\n  loupe:\n    dir: " + readyProject(t) + "\nwork:\n  plan:\n    prompt: go\n"
	set, err := rules.Parse([]byte(body), rules.Defaults{})
	if err != nil {
		t.Fatal(err)
	}

	got := checkAccounts(context.Background(), set)
	if len(got) != 2 || got[0].name != "in" || !got[0].used || got[1].name != "spare" || got[1].used || got[1].reason() != "not logged in" {
		t.Fatalf("checkAccounts = %+v", got)
	}
	set.SetAccountProblems(accountsOff(got))
	if m := set.MatchWork(workRequest(1, 7, "plan", api.WorkRequestOpen)); m.Skip == rules.NoRule {
		t.Fatalf("the used account is off: %+v", m)
	}
	want := []api.AccountReport{
		{Name: "in", Harness: "claude-code", State: api.AccountReady, Used: true, Kinds: []string{"plan"}, StopAt: 95},
		{Name: "spare", Harness: "claude-code", State: api.AccountFailing, Reason: "not logged in", Kinds: []string{}, StopAt: 95},
	}
	if rows := accountReports(set); !reflect.DeepEqual(rows, want) {
		t.Fatalf("rows = %+v, want %+v", rows, want)
	}
}

func TestTheHeartbeatReportsTheStopValueOfAnAccount(t *testing.T) {
	body := "accounts:\n  claude:\n    harness: claude-code\n    stopAt: 80\ndefaults:\n  account: claude\nprojects:\n  loupe:\n    dir: " + t.TempDir() +
		"\nwork:\n  plan:\n    prompt: go\n"
	set, err := rules.Parse([]byte(body), rules.Defaults{})
	if err != nil {
		t.Fatal(err)
	}
	set.SetAccountProblems(map[string]rules.Failure{})
	rows := accountReports(set)
	if len(rows) != 1 || rows[0].StopAt != 80 || !slices.Equal(rows[0].Kinds, []string{"plan"}) {
		t.Fatalf("rows = %+v", rows)
	}
}

// The heartbeat marks the account that runs the app prompts, and no other.
func TestTheHeartbeatMarksTheAccountOfTheAppPrompts(t *testing.T) {
	body := "appPrompts: true\naccounts:\n  claude:\n    harness: claude-code\n  spare:\n    harness: claude-code\ndefaults:\n  account: claude\nprojects:\n  loupe:\n    dir: " + t.TempDir() + "\n"
	set, err := rules.Parse([]byte(body), rules.Defaults{})
	if err != nil {
		t.Fatal(err)
	}
	set.SetAccountProblems(map[string]rules.Failure{})
	rows := accountReports(set)
	if len(rows) != 2 || rows[0].Name != "claude" || !rows[0].AppPrompts || rows[1].AppPrompts {
		t.Fatalf("rows = %+v", rows)
	}
}

// A problem of one project fails that project alone: the account stays ready,
// and the heartbeat names the project by id with a reason that names no slug.
func TestAProjectProblemFailsOnlyThatProject(t *testing.T) {
	results := []accountResult{{name: "a", harness: "claude-code", used: true, problems: []harn.Problem{
		{Reason: "claude is not on PATH", Project: "other", Detail: "no claude"},
	}}}
	if off := accountsOff(results); len(off) != 0 {
		t.Fatalf("accountsOff = %v, want none", off)
	}
	if got, want := projectsOff(results), map[string]map[string]rules.Failure{"a": {"other": {Reason: "claude is not on PATH"}}}; !reflect.DeepEqual(got, want) {
		t.Fatalf("projectsOff = %v, want %v", got, want)
	}
	if reason := results[0].reason(); reason != "" {
		t.Fatalf("reason = %q, want none", reason)
	}

	mixed := accountResult{name: "a", problems: []harn.Problem{
		{Reason: "not logged in"},
		{Reason: "claude is not on PATH", Project: "other"},
	}}
	if got := mixed.reason(); got != "not logged in" {
		t.Fatalf("reason = %q, want the account problem alone", got)
	}
}

// A joined reason is temporary only when each of its problems is.
func TestAJoinedReasonIsTemporaryOnlyWhenEachProblemIs(t *testing.T) {
	timeout := func(project, reason string) harn.Problem {
		return harn.Problem{Project: project, Reason: reason, Temporary: true}
	}
	fault := func(project, reason string) harn.Problem { return harn.Problem{Project: project, Reason: reason} }
	for _, tc := range []struct {
		name     string
		problems []harn.Problem
		whole    rules.Failure
		projects map[string]rules.Failure
	}{
		{name: "no problem", projects: map[string]rules.Failure{}},
		{
			name: "one timeout", problems: []harn.Problem{timeout("", "a")},
			whole: rules.Failure{Reason: "a", Temporary: true}, projects: map[string]rules.Failure{},
		},
		{
			name: "two timeouts", problems: []harn.Problem{timeout("", "a"), timeout("", "b")},
			whole: rules.Failure{Reason: "a; b", Temporary: true}, projects: map[string]rules.Failure{},
		},
		{
			name: "a timeout before a fault", problems: []harn.Problem{timeout("", "a"), fault("", "b")},
			whole: rules.Failure{Reason: "a; b"}, projects: map[string]rules.Failure{},
		},
		{
			name: "a fault before a timeout", problems: []harn.Problem{fault("", "a"), timeout("", "b")},
			whole: rules.Failure{Reason: "a; b"}, projects: map[string]rules.Failure{},
		},
		{
			name:     "a project timeout alone gives the account no mark",
			problems: []harn.Problem{timeout("one", "a")},
			projects: map[string]rules.Failure{"one": {Reason: "a", Temporary: true}},
		},
		{
			name:     "each project and the account take their own mark",
			problems: []harn.Problem{fault("", "w"), timeout("one", "a"), timeout("two", "a"), fault("two", "b"), fault("three", "a"), timeout("three", "b"), timeout("one", "c")},
			whole:    rules.Failure{Reason: "w"},
			projects: map[string]rules.Failure{"one": {Reason: "a; c", Temporary: true}, "two": {Reason: "a; b"}, "three": {Reason: "a; b"}},
		},
	} {
		t.Run(tc.name, func(t *testing.T) {
			results := []accountResult{{name: "x", problems: tc.problems}}
			if got := accountsOff(results)["x"]; got != tc.whole {
				t.Errorf("accountsOff = %+v, want %+v", got, tc.whole)
			}
			if got := results[0].failure(); got != tc.whole {
				t.Errorf("failure = %+v, want %+v", got, tc.whole)
			}
			got := projectsOff(results)["x"]
			if !maps.Equal(got, tc.projects) {
				t.Errorf("projectsOff = %+v, want %+v", got, tc.projects)
			}
		})
	}
}

// The heartbeat sends the temporary key only when it is true.
func TestTheHeartbeatSendsTheTemporaryKeyOnlyWhenTrue(t *testing.T) {
	h := newHarness(t)
	set := h.router.rules()
	id := set.ProjectID("loupe")
	project := harn.Problem{Reason: "p", Project: "loupe"}
	temporaryProject := project
	temporaryProject.Temporary = true
	row := func(state, rest string) string {
		return `[{"name":"claude","harness":"claude-code",` + state + `"used":true,` + rest + `"kinds":["plan"],"stopAt":95}]`
	}
	failed := func(mark string) string {
		return `"failedProjects":[{"projectId":"` + id + `","reason":"p"` + mark + `}],`
	}
	for _, tc := range []struct {
		name     string
		problems []harn.Problem
		want     string
	}{
		{"a ready account", nil, row(`"state":"ready",`, "")},
		{"a timeout", []harn.Problem{loginTimedOut}, row(`"state":"failing","reason":"login check timed out","temporary":true,`, "")},
		{"a real fault", []harn.Problem{loggedOut}, row(`"state":"failing","reason":"not logged in",`, "")},
		{"a project timeout", []harn.Problem{temporaryProject}, row(`"state":"ready",`, failed(`,"temporary":true`))},
		{"a project fault", []harn.Problem{project}, row(`"state":"ready",`, failed(""))},
	} {
		t.Run(tc.name, func(t *testing.T) {
			results := claudeResult(tc.problems...)
			set.SetAccountProblems(accountsOff(results))
			set.SetProjectProblems(projectsOff(results))

			got, err := json.Marshal(accountReports(set))

			if err != nil || string(got) != tc.want {
				t.Fatalf("rows = %s, %v, want %s", got, err, tc.want)
			}
		})
	}
}

func TestReloadKeepsTheOldPassEnvUntilTheSwap(t *testing.T) {
	h := newHarness(t)
	envallow.SetPass([]string{"OLD_PASS"})
	t.Cleanup(func() { envallow.SetPass(nil) })
	src := h.source("passEnv: [NEW_PASS]\n" + defaultRules)
	var during, spec []string
	src.checkAccounts = func(_ context.Context, set *rules.Set) []accountResult {
		during, spec = envallow.Pass(), set.PassEnv()

		return nil
	}
	if res := h.router.reload(context.Background(), src); !res.OK {
		t.Fatalf("result = %+v", res)
	}
	if !slices.Equal(during, []string{"OLD_PASS"}) {
		t.Fatalf("a worker launched during the checks saw pass names %v, want [OLD_PASS]", during)
	}
	if !slices.Equal(spec, []string{"NEW_PASS"}) {
		t.Fatalf("the check set held pass names %v, want [NEW_PASS]", spec)
	}
	if got := envallow.Pass(); !slices.Equal(got, []string{"NEW_PASS"}) {
		t.Fatalf("after the swap pass names = %v, want [NEW_PASS]", got)
	}

	envallow.SetPass([]string{"OLD_PASS"})
	bad := h.source("passEnv: [BAD_PASS]\nnot a rule file: [")
	if res := h.router.reload(context.Background(), bad); res.OK {
		t.Fatalf("a broken rule file reloaded: %+v", res)
	}
	if got := envallow.Pass(); !slices.Equal(got, []string{"OLD_PASS"}) {
		t.Fatalf("a failed reload left pass names %v, want [OLD_PASS]", got)
	}
}
