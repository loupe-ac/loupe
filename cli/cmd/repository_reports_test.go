package cmd

import (
	"context"
	"os"
	"slices"
	"strings"
	"testing"

	"github.com/loupe-ac/loupe/cli/internal/rules"
)

// A switch of layer reads as a change, also when both entries hold the same
// settings, and a repository entry says that it is one.
func TestDiffRulesNamesARepositoryEntry(t *testing.T) {
	dir := t.TempDir()
	parse := func(project, repo string) *rules.Set {
		t.Helper()
		texts := map[string]rules.RepositoryText{}
		if repo != "" {
			texts["loupe"] = rules.RepositoryText{Text: []byte(repo)}
		}
		set, err := rules.ParseWith([]byte(checkFile+"projects:\n  loupe:\n    dir: "+dir+"\n"+project+"work:\n  fix:\n    prompt: x\n"), rules.Defaults{}, texts)
		if err != nil {
			t.Fatal(err)
		}

		return set
	}
	const own = "    work:\n      build: {prompt: same}\n"
	const repo = "work:\n  build: {prompt: same}\n"
	for name, tc := range map[string]struct {
		old, set               *rules.Set
		added, removed, change []string
	}{
		"an added entry":              {old: parse("", ""), set: parse("", repo), added: []string{"loupe/build (repository)"}},
		"a removed entry":             {old: parse("", repo), set: parse("", ""), removed: []string{"loupe/build (repository)"}},
		"a changed entry":             {old: parse("", repo), set: parse("", "work:\n  build: {prompt: other}\n"), change: []string{"loupe/build (repository)"}},
		"the same entry":              {old: parse("", repo), set: parse("", repo)},
		"over the entry of a project": {old: parse(own, ""), set: parse(own, repo), change: []string{"loupe/build (repository)"}},
		"back to the project entry":   {old: parse(own, repo), set: parse(own, ""), change: []string{"loupe/build"}},
		"over a shared entry":         {old: parse("", ""), set: parse("", "work:\n  fix: {prompt: x}\n"), added: []string{"loupe/fix (repository)"}},
	} {
		t.Run(name, func(t *testing.T) {
			res := diffRules(tc.old, tc.set)
			if !slices.Equal(res.Added, tc.added) || !slices.Equal(res.Removed, tc.removed) || !slices.Equal(res.Changed, tc.change) {
				t.Fatalf("added %q, removed %q, changed %q", res.Added, res.Removed, res.Changed)
			}
		})
	}
}

func TestAReloadLogsARepositoryFileThatTheBridgeDropped(t *testing.T) {
	h := newHarness(t)
	src := h.source(defaultRules)
	src.load = func() (*rules.Set, error) {
		return rules.ParseWith([]byte(strings.ReplaceAll(defaultRules, "{dir}", h.dir)), rules.Defaults{}, map[string]rules.RepositoryText{"loupe": {Text: []byte("hooks: []\n")}})
	}

	if res := h.router.reload(context.Background(), src); !res.OK {
		t.Fatalf("reload = %+v", res)
	}
	line := h.only(t, "repository_entries_invalid")
	if str(t, line, "project") != "loupe" || !strings.Contains(str(t, line, "error"), "hooks") {
		t.Fatalf("line = %v", line)
	}
}

func TestInitNamesTheRepositoryFileForItsOwnEntries(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "work:\n  fix: {action: command, run: [bin/gone]}\n")
	path := writeCheckRules(t, checkFile+"projects:\n  loupe:\n    dir: "+r.dir+"\nwork:\n  fix: {action: command, run: [make]}\n")
	confirmNow(t, path, "loupe")

	got := checkInitBridge(path, "loupe").actions
	want := "Fix the run command of the work entry fix in .loupe/bridge.yaml of " + r.dir + ". The command is `bin/gone`, and bin/gone does not exist in " + r.dir + ". After you merge the change, run `loupe bridge entries confirm --project loupe --rules '" + path + "'`."
	if !slices.Equal(got, []string{want}) {
		t.Fatalf("actions = %q", got)
	}
}

func TestInitReportsAConfirmedCopyThatFailsItsCheck(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "work:\n  fix: {prompt: y, account: claude}\n")
	path := entriesRules(t, "loupe", r.dir)
	confirmNow(t, path, "loupe")
	data, _ := os.ReadFile(path)
	if err := os.WriteFile(path, []byte(strings.NewReplacer("  claude:\n", "  main:\n", "account: claude", "account: main").Replace(string(data))), 0o600); err != nil {
		t.Fatal(err)
	}

	got := checkInitBridge(path, "loupe").actions
	if len(got) != 1 || !strings.HasPrefix(got[0], "Fix .loupe/bridge.yaml of "+r.dir+" or "+path+". The bridge runs no entry of the file, because ") ||
		!strings.Contains(got[0], "claude") || strings.Contains(got[0], "\n") {
		t.Fatalf("actions = %q", got)
	}
}
