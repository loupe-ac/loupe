package cmd

import (
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/rules"
)

func stateOf(t *testing.T, path, slug string) repositoryState {
	t.Helper()
	set, err := rules.Load(path, rules.Defaults{})
	if err != nil {
		t.Fatal(err)
	}

	return repositoryStates(context.Background(), set, checkStateTimeout)[slug]
}

func confirmNow(t *testing.T, path, slug string) {
	t.Helper()
	if out, err := runConfirm(t, noTerminal(t), "--project", slug, "--rules", path, "--yes"); err != nil {
		t.Fatalf("confirm: %v\n%s", err, out)
	}
}

func wantState(t *testing.T, got repositoryState, state, branch, confirmed, pending string) {
	t.Helper()
	if got.State != state || got.Branch != branch || got.ConfirmedBlob != confirmed || got.PendingBlob != pending || got.Path != ".loupe/bridge.yaml" {
		t.Fatalf("state = %+v, want %s on %q, confirmed %q, pending %q", got, state, branch, confirmed, pending)
	}
}

func TestRepositoryStateFollowsTheFetchedRefAndTheCopy(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	path := entriesRules(t, "loupe", r.dir)
	first := r.blob(t)
	wantState(t, stateOf(t, path, "loupe"), repositoryPending, "main", "", first)

	confirmNow(t, path, "loupe")
	wantState(t, stateOf(t, path, "loupe"), repositoryConfirmed, "main", first, "")

	r.commit(t, "work:\n  build: {action: command, run: [make, all]}\n")
	second := r.blob(t)
	// The state fetches nothing.
	wantState(t, stateOf(t, path, "loupe"), repositoryConfirmed, "main", first, "")
	r.fetch(t)
	wantState(t, stateOf(t, path, "loupe"), repositoryPending, "main", first, second)

	r.remove(t)
	r.fetch(t)
	wantState(t, stateOf(t, path, "loupe"), repositoryPending, "main", first, "")
}

func TestRepositoryStateIsPendingWhenTheOriginIsAnother(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	path := entriesRules(t, "loupe", r.dir)
	confirmNow(t, path, "loupe")
	other := filepath.Join(t.TempDir(), "other")
	runGit(t, r.origin, "clone", "--bare", r.origin, other)
	runGit(t, r.dir, "remote", "set-url", "origin", other)

	wantState(t, stateOf(t, path, "loupe"), repositoryPending, "main", r.blob(t), r.blob(t))
	confirmNow(t, path, "loupe")
	wantState(t, stateOf(t, path, "loupe"), repositoryConfirmed, "main", r.blob(t), "")
}

func TestRepositoryStateIsNoneWithNoFileAndNoCopy(t *testing.T) {
	shortConfigHome(t)
	local := t.TempDir()
	newRepo(t, local)
	for name, dir := range map[string]string{
		"a clone with no file":    newEntriesRepo(t, "").dir,
		"a folder with no git":    t.TempDir(),
		"a folder with no origin": local,
	} {
		t.Run(name, func(t *testing.T) {
			if got := stateOf(t, entriesRules(t, "loupe", dir), "loupe"); got.State != repositoryNone || got.Reason != "" {
				t.Fatalf("state = %+v", got)
			}
		})
	}
}

func TestRepositoryStateIsInvalidWhenTheCopyFailsItsCheck(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "work:\n  fix: {prompt: y, permissions: read-only}\n  deploy: {prompt: z, account: claude}\n")
	path := entriesRules(t, "loupe", r.dir)
	confirmNow(t, path, "loupe")
	// The rule file no longer declares the account that the copy names.
	data, _ := os.ReadFile(path)
	if err := os.WriteFile(path, []byte(strings.NewReplacer("  claude:\n", "  main:\n", "account: claude", "account: main").Replace(string(data))), 0o600); err != nil {
		t.Fatal(err)
	}

	got := stateOf(t, path, "loupe")
	wantState(t, got, repositoryInvalid, "main", r.blob(t), "")
	if !strings.Contains(got.Reason, "claude") {
		t.Fatalf("reason = %q", got.Reason)
	}
	r.commit(t, repoBuild)
	r.fetch(t)
	if got := stateOf(t, path, "loupe"); got.State != repositoryInvalid || got.PendingBlob != r.blob(t) {
		t.Fatalf("state = %+v", got)
	}
}

func TestRepositoryStateIsUnreadableWhenTheRefCannotBeRead(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	path := entriesRules(t, "loupe", r.dir)
	confirmNow(t, path, "loupe")
	// With no origin/HEAD, the branch of the copy stands in.
	runGit(t, r.dir, "remote", "set-head", "origin", "--delete")
	wantState(t, stateOf(t, path, "loupe"), repositoryConfirmed, "main", r.blob(t), "")

	runGit(t, r.dir, "update-ref", "-d", "refs/remotes/origin/main")
	if got := stateOf(t, path, "loupe"); got.State != repositoryUnreadable || got.Reason == "" {
		t.Fatalf("state = %+v", got)
	}
	runGit(t, r.dir, "remote", "remove", "origin")
	if got := stateOf(t, path, "loupe"); got.State != repositoryUnreadable || !strings.Contains(got.Reason, "no git origin") {
		t.Fatalf("state = %+v", got)
	}

	// A remote added by hand records no default branch.
	byHand := t.TempDir()
	newRepo(t, byHand)
	runGit(t, byHand, "remote", "add", "origin", r.origin)
	shortConfigHome(t)
	if got := stateOf(t, entriesRules(t, "loupe", byHand), "loupe"); got.State != repositoryUnreadable || !strings.Contains(got.Reason, "set-head") {
		t.Fatalf("state = %+v", got)
	}
}

func TestBridgeCheckJSONNamesTheRepositoryLayer(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	path := writeCheckRules(t, checkFile+"projects:\n  loupe:\n    dir: "+r.dir+"\n    work:\n      review: {prompt: x}\n      build: {prompt: hidden}\nwork:\n  fix:\n    prompt: x\n")
	confirmNow(t, path, "loupe")

	out, err := runBridgeCheck(t, "--rules", path, "--project", "loupe", "--json")
	if err != nil {
		t.Fatal(err)
	}
	var report struct {
		Kinds      []kindCheck    `json:"kinds"`
		Repository map[string]any `json:"repository"`
	}
	if err := json.Unmarshal([]byte(out), &report); err != nil {
		t.Fatal(err)
	}
	sources := map[string]string{}
	for _, k := range report.Kinds {
		sources[k.Kind] = k.Source
	}
	if sources["build"] != "repository" || sources["review"] != "project" || sources["fix"] != "shared" {
		t.Fatalf("sources = %v", sources)
	}
	want := map[string]any{"path": ".loupe/bridge.yaml", "branch": "main", "confirmedBlob": r.blob(t), "pendingBlob": "", "state": "confirmed"}
	// The confirm recorded its fetch.
	if report.Repository["lastFetchAt"] == nil || len(report.Repository) != len(want)+1 {
		t.Fatalf("repository = %v", report.Repository)
	}
	for key, value := range want {
		if report.Repository[key] != value {
			t.Fatalf("repository = %v", report.Repository)
		}
	}
}

func TestBridgeCheckSaysWhatWaitsForTheOwner(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	path := entriesRules(t, "loupe", r.dir)

	out, err := runBridgeCheck(t, "--rules", path)
	if err != nil {
		t.Fatal(err)
	}
	wantOutput(t, out, path+" loads.\n", "loupe: a change to .loupe/bridge.yaml on main waits for `loupe bridge entries confirm --project loupe --rules '"+path+"'`")
	if strings.Contains(out, "every project can run") {
		t.Fatalf("out = %s", out)
	}

	confirmNow(t, path, "loupe")
	out, err = runBridgeCheck(t, "--rules", path)
	if err != nil {
		t.Fatal(err)
	}
	wantOutput(t, out, "loads, and every project can run every kind it lists", "loupe: .loupe/bridge.yaml on main is confirmed")
}

func TestBridgeStatusShowsWhatWaitsForTheOwner(t *testing.T) {
	shortConfigHome(t)
	res := validStatus("laptop")
	res.Repositories = []statusRepository{
		{Project: "make-plans", repositoryState: repositoryState{State: repositoryPending, Path: ".loupe/bridge.yaml", Branch: "main"}},
		{Project: "other", repositoryState: repositoryState{State: repositoryInvalid, Path: ".loupe/bridge.yaml", Reason: "line 1: bad\u202e\nline 2: worse"}},
	}
	fakeBridge(t, "rules.yaml", statusOps(res))

	out, err := runBridgeStatus(t)
	if err != nil {
		t.Fatal(err)
	}
	wantOutput(t, out, "Repository:  make-plans: a change to .loupe/bridge.yaml on main waits for `loupe bridge entries confirm --project make-plans --rules '/home/me/laptop.yaml'`\n", `line 1: bad\u202e; line 2: worse`)
}

func TestTheStatusOfABridgeListsTheProjectsThatNeedTheOwner(t *testing.T) {
	shortConfigHome(t)
	pending, quiet := newEntriesRepo(t, repoBuild), newEntriesRepo(t, "")
	set, err := rules.Load(entriesRules(t, "loupe", pending.dir, "quiet", quiet.dir), rules.Defaults{})
	if err != nil {
		t.Fatal(err)
	}
	h := newHarness(t)
	h.router.set.Store(set)

	got := h.router.status().Repositories
	if len(got) != 1 || got[0].Project != "loupe" || got[0].State != repositoryPending {
		t.Fatalf("repositories = %+v", got)
	}
}

func TestASlowGitDoesNotHoldTheStatusAnswer(t *testing.T) {
	if runtime.GOOS == "windows" {
		t.Skip("the stub is a shell script")
	}
	shortConfigHome(t)
	projects := []string{}
	for _, slug := range []string{"a", "b", "c", "d", "e", "f", "g", "h", "i", "j", "k", "l"} {
		projects = append(projects, slug, t.TempDir())
	}
	set, err := rules.Load(entriesRules(t, projects...), rules.Defaults{})
	if err != nil {
		t.Fatal(err)
	}
	bin := t.TempDir()
	if err := os.WriteFile(filepath.Join(bin, "git"), []byte("#!/bin/sh\nsleep 30\n"), 0o700); err != nil {
		t.Fatal(err)
	}
	t.Setenv("PATH", bin+string(os.PathListSeparator)+os.Getenv("PATH"))
	h := newHarness(t)
	h.router.set.Store(set)

	start := time.Now()
	got := h.router.status().Repositories
	if took := time.Since(start); took > requestTimeout-time.Second {
		t.Fatalf("status took %s", took)
	}
	if len(got) != 12 || got[0].State != repositoryUnreadable {
		t.Fatalf("repositories = %+v", got)
	}
}
