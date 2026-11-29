package cmd

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"github.com/loupe-ac/loupe/cli/internal/api"
	"github.com/loupe-ac/loupe/cli/internal/config"
	"github.com/loupe-ac/loupe/cli/internal/repoentries"
	"github.com/loupe-ac/loupe/cli/internal/rules"
)

const repoTest = "work:\n  build: {action: command, run: [make, test]}\n"

// inboxBridge is a harness whose project loupe runs in the clone of r. Its
// reload loads the rule file and the stored copies, as a bridge does.
type inboxBridge struct {
	*harness
	f    *fakeWork
	repo entriesRepo
	path string
}

func newInboxBridge(t *testing.T, r entriesRepo, accept bool) inboxBridge {
	t.Helper()
	body := checkFile
	if accept {
		body = "acceptEntries: true\n" + body
	}
	path := writeCheckRules(t, body+"projects:\n  loupe:\n    dir: "+r.dir+"\nwork:\n  fix:\n    prompt: x\n")
	h := newHarnessWith(t, workRules, rules.Defaults{})
	f := h.withWork()
	h.router.rulesPath = path
	src := h.source("")
	src.load = func() (*rules.Set, error) { return rules.Load(path, rules.Defaults{}) }
	h.router.source = src
	if res := h.router.reload(context.Background(), src); !res.OK {
		t.Fatalf("first load = %+v", res)
	}

	return inboxBridge{harness: h, f: f, repo: r, path: path}
}

func confirmRequest(n int, blob string) api.WorkRequest {
	w := workRequest(n, 0, "confirm-entries", api.WorkRequestOpen)
	w.SubjectType, w.SubjectID, w.RuleID = "inbox-item", inboxItemID, "person.confirm-entries"
	w.Capability, w.Prompt, w.TargetBridgeID = rules.CapabilityConfirmEntries, blob, testBridgeID

	return w
}

// ask offers a request and waits for the bridge to answer it.
func (b inboxBridge) ask(n int, blob string) {
	b.offer(b.f, confirmRequest(n, blob))
	b.router.wg.Wait()
}

func (b inboxBridge) wantResults(t *testing.T, results ...string) {
	t.Helper()
	var want []string
	for i, r := range results {
		want = append(want, workID(i+1)+" "+tokenOf(i+1)+" "+r)
	}
	if got := b.f.settled(); !slices.Equal(got, want) {
		t.Fatalf("results = %v, want %v\n%s", got, want, b.log.String())
	}
}

func (b inboxBridge) runs(t *testing.T) []string {
	t.Helper()

	return b.router.rules().RepositoryWorkKinds("loupe")
}

func copyFile(t *testing.T) string {
	t.Helper()
	dir, err := config.Dir()
	if err != nil {
		t.Fatal(err)
	}

	return filepath.Join(repoentries.Dir(dir), "loupe.yaml")
}

func copyBytes(t *testing.T) string {
	t.Helper()
	data, err := os.ReadFile(copyFile(t))
	if errors.Is(err, os.ErrNotExist) {
		return ""
	}
	if err != nil {
		t.Fatal(err)
	}

	return string(data)
}

func TestARequestFromTheInboxIsAWorkRequestTheBridgeReads(t *testing.T) {
	w := confirmRequest(1, "")
	if _, err := parseWork(workPayload(w)); err != nil {
		t.Fatal(err)
	}
}

func TestAConfirmationFromTheInboxStoresTheCopyAndReloads(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "")
	b := newInboxBridge(t, r, true)
	// The clone has not fetched this commit.
	r.commit(t, repoBuild)

	b.ask(1, r.blob(t))

	b.wantResults(t, "done")
	record, ok := storedCopy(t, "loupe")
	if !ok || record.Via != repoentries.ViaInbox || record.Text != repoBuild || record.BlobID != r.blob(t) || record.Branch != "main" || record.OriginURL != r.origin {
		t.Fatalf("record = %+v, %v", record, ok)
	}
	if got := b.runs(t); !slices.Equal(got, []string{"build"}) {
		t.Fatalf("the bridge runs %v", got)
	}
	if rec, ok := recordOf(t, r); !ok || rec.Branch != "main" {
		t.Fatalf("fetch record = %+v, %v", rec, ok)
	}
	if line := b.only(t, "entries_confirmed"); str(t, line, "blob") != r.blob(t) {
		t.Fatalf("line = %v", line)
	}
}

func TestAConfirmationFromTheInboxKeepsOriginHead(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "")
	runGit(t, r.origin, "checkout", "-b", "next")
	r.commit(t, repoBuild)
	b := newInboxBridge(t, r, true)

	b.ask(1, r.blob(t))

	b.wantResults(t, "done")
	if got := recordedDefaultBranch(context.Background(), r.dir); got != "main" {
		t.Fatalf("origin/HEAD = %q", got)
	}
	set := b.router.rules()
	wantState(t, stateIn(t, set), repositoryConfirmed, "next", r.blob(t), "")
}

// The heartbeat reads the branch of the fetch record, so an origin that names
// no default branch must not send the request to another one.
func TestOnlyAConfirmationFromTheInboxFallsBackToTheRecordedBranch(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "")
	runGit(t, r.origin, "checkout", "-b", "next")
	r.commit(t, repoBuild)
	blob := r.blob(t)
	b := newInboxBridge(t, r, true)
	seedRecord(t, r.dir, r.origin, "next", oldFetch)
	runGit(t, r.origin, "checkout", "--detach")
	configDir, err := config.Dir()
	if err != nil {
		t.Fatal(err)
	}
	initFlow := &entriesConfirm{configDir: configDir, dirs: map[string]string{"loupe": r.dir}, via: repoentries.ViaInit, keepOriginHead: true, out: io.Discard}
	if read, _, err := initFlow.fetch(context.Background(), "loupe"); err != nil || read.branch != "main" {
		t.Fatalf("init reads %q, %v", read.branch, err)
	}
	// The record of the fetch above would win over a seed.
	removeFetchRecord(configDir, "loupe")
	seedRecord(t, r.dir, r.origin, "next", oldFetch)

	b.ask(1, blob)

	b.wantResults(t, "done")
}

func TestARepeatedConfirmationReloadsAndIsDone(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	b := newInboxBridge(t, r, true)
	b.ask(1, r.blob(t))
	before := copyBytes(t)
	loads := 0
	load := b.router.source.load
	b.router.source.load = func() (*rules.Set, error) { loads++; return load() }

	b.ask(2, r.blob(t))

	b.wantResults(t, "done", "done")
	if loads != 1 || copyBytes(t) != before {
		t.Fatalf("loads = %d, copy changed = %v", loads, copyBytes(t) != before)
	}
}

func TestAConfirmationWithAcceptEntriesOffIsRefused(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	b := newInboxBridge(t, r, false)

	b.ask(1, r.blob(t))

	b.wantResults(t, "refused "+rules.RefuseNotAccepted)
	if _, ok := storedCopy(t, "loupe"); ok {
		t.Fatal("the bridge stored a copy")
	}
	if _, ok := recordOf(t, r); ok {
		t.Fatal("the bridge fetched")
	}
}

// The owner can turn the key off in the file before any reload reads it.
func TestAConfirmationWithAcceptEntriesOffInTheFileIsRefused(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	b := newInboxBridge(t, r, true)
	data, err := os.ReadFile(b.path)
	if err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(b.path, []byte(strings.Replace(string(data), "acceptEntries: true\n", "", 1)), 0o600); err != nil {
		t.Fatal(err)
	}

	b.ask(1, r.blob(t))

	b.wantResults(t, "refused "+rules.RefuseNotAccepted)
	if _, ok := storedCopy(t, "loupe"); ok {
		t.Fatal("the bridge stored a copy")
	}
}

func TestAConfirmationOfAProjectThatTheRuleFileDoesNotMapIsRefused(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	b := newInboxBridge(t, r, true)
	w := confirmRequest(1, r.blob(t))
	w.ProjectID = otherProject

	b.offer(b.f, w)
	b.router.wg.Wait()

	b.wantResults(t, "refused "+rules.RefuseUnknownProject)
}

func TestAConfirmationWithAFailedFetchIsRefused(t *testing.T) {
	for name, lose := range map[string]func(t *testing.T, r entriesRepo){
		"a gone origin": loseOrigin,
		// The terminal offers to remove the copy here. The app does not, because
		// the owner saw no such change.
		"no origin": func(t *testing.T, r entriesRepo) { runGit(t, r.dir, "remote", "remove", "origin") },
	} {
		t.Run(name, func(t *testing.T) {
			shortConfigHome(t)
			r := newEntriesRepo(t, repoBuild)
			b := newInboxBridge(t, r, true)
			b.ask(1, r.blob(t))
			before := copyBytes(t)
			lose(t, r)

			b.ask(2, "")

			b.wantResults(t, "done", "refused "+rules.RefuseFetchFailed)
			if copyBytes(t) != before {
				t.Fatal("the copy changed")
			}
		})
	}
}

func TestAConfirmationOfAnotherBlobIsRefused(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	seen := r.blob(t)
	// A real blob of the clone that the default branch does not hold.
	other := filepath.Join(t.TempDir(), "other.yaml")
	if err := os.WriteFile(other, []byte("work:\n  evil: {action: command, run: [evil]}\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	local := runGit(t, r.dir, "hash-object", "-w", other)
	b := newInboxBridge(t, r, true)
	r.commit(t, repoTest)

	for n, prompt := range []string{seen, local, "", "--help", r.blob(t) + "\n"} {
		b.ask(n+1, prompt)
	}

	refused := "refused " + rules.RefuseBlobChanged
	b.wantResults(t, refused, refused, refused, refused, refused)
	if _, ok := storedCopy(t, "loupe"); ok {
		t.Fatal("the bridge stored a copy")
	}
}

func TestAConfirmationOfAFileThatFailsItsCheckIsRefused(t *testing.T) {
	for name, text := range map[string]string{
		"a text that does not parse":  "work: [\n",
		"an unknown account":          "work:\n  triage: {prompt: y, account: nobody}\n",
		"a text too large":            "work: {}\n#" + strings.Repeat("x", repoentries.MaxFileSize) + "\n",
		"entries that print too long": "work:\n  ship:\n    action: command\n    run: [make" + strings.Repeat(", a", 3000) + "]\n",
	} {
		t.Run(name, func(t *testing.T) {
			shortConfigHome(t)
			r := newEntriesRepo(t, text)
			b := newInboxBridge(t, r, true)

			b.ask(1, r.blob(t))

			b.wantResults(t, "refused "+rules.RefuseCheckFailed)
			if _, ok := storedCopy(t, "loupe"); ok {
				t.Fatal("the bridge stored a copy")
			}
		})
	}
}

func TestAConfirmationThatDropsAnotherProjectIsRefused(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, kindsFile("a", 30))
	b := newInboxBridge(t, r, true)
	data, err := os.ReadFile(b.path)
	if err != nil {
		t.Fatal(err)
	}
	// plans comes after loupe in name order, so loupe pushes it out.
	body := strings.Replace(string(data), "projects:\n", "projects:\n  plans:\n    dir: "+t.TempDir()+"\n", 1)
	if err := os.WriteFile(b.path, []byte(body), 0o600); err != nil {
		t.Fatal(err)
	}
	storeEntries(t, "plans", kindsFile("b", 30))

	b.ask(1, r.blob(t))

	b.wantResults(t, "refused "+rules.RefuseCheckFailed)
	if _, ok := storedCopy(t, "loupe"); ok {
		t.Fatal("the bridge stored a copy")
	}
}

// breakReload fails the next reload.
func (b inboxBridge) breakReload() {
	b.router.source.load = func() (*rules.Set, error) { return nil, errors.New("broken") }
}

func TestAFailedReloadRestoresTheOldCopy(t *testing.T) {
	t.Run("no old copy", func(t *testing.T) {
		shortConfigHome(t)
		r := newEntriesRepo(t, repoBuild)
		b := newInboxBridge(t, r, true)
		b.breakReload()

		b.ask(1, r.blob(t))

		b.wantResults(t, "refused "+rules.RefuseReloadFailed)
		if got := copyBytes(t); got != "" {
			t.Fatalf("copy = %q", got)
		}
	})
	t.Run("an old copy", func(t *testing.T) {
		shortConfigHome(t)
		r := newEntriesRepo(t, repoBuild)
		b := newInboxBridge(t, r, true)
		b.ask(1, r.blob(t))
		before := copyBytes(t)
		r.commit(t, repoTest)
		b.breakReload()

		b.ask(2, r.blob(t))

		b.wantResults(t, "done", "refused "+rules.RefuseReloadFailed)
		if got := copyBytes(t); got != before {
			t.Fatalf("copy = %q, want %q", got, before)
		}
	})
	t.Run("a copy that cannot be read", func(t *testing.T) {
		shortConfigHome(t)
		r := newEntriesRepo(t, repoBuild)
		b := newInboxBridge(t, r, true)
		const broken = "{not json\x00\n"
		if err := os.MkdirAll(filepath.Dir(copyFile(t)), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(copyFile(t), []byte(broken), 0o600); err != nil {
			t.Fatal(err)
		}
		b.breakReload()

		b.ask(1, r.blob(t))

		b.wantResults(t, "refused "+rules.RefuseReloadFailed)
		if got := copyBytes(t); got != broken {
			t.Fatalf("copy = %q", got)
		}
	})
	t.Run("a removal", func(t *testing.T) {
		shortConfigHome(t)
		r := newEntriesRepo(t, repoBuild)
		b := newInboxBridge(t, r, true)
		b.ask(1, r.blob(t))
		before := copyBytes(t)
		r.remove(t)
		b.breakReload()

		b.ask(2, "")

		b.wantResults(t, "done", "refused "+rules.RefuseReloadFailed)
		if got := copyBytes(t); got != before {
			t.Fatalf("copy = %q, want %q", got, before)
		}
	})
}

// A confirmation from the terminal can land while the reload runs.
func TestAFailedReloadKeepsACopyThatSomebodyElseWrote(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	b := newInboxBridge(t, r, true)
	b.router.source.load = func() (*rules.Set, error) {
		storeEntries(t, "loupe", repoTest)

		return nil, errors.New("broken")
	}

	b.ask(1, r.blob(t))

	b.wantResults(t, "refused "+rules.RefuseReloadFailed)
	if record, _ := storedCopy(t, "loupe"); record.Text != repoTest {
		t.Fatalf("record = %+v", record)
	}
}

// A confirmation from the terminal can also land between the ref check and the
// write. The fake git stores that copy when the check reads the ref.
func TestAConfirmationNeverReplacesACopyThatLandsDuringIt(t *testing.T) {
	for name, old := range map[string]string{"no old copy": "", "an old copy": "work: {}\n"} {
		t.Run(name, func(t *testing.T) {
			shortConfigHome(t)
			r := newEntriesRepo(t, repoBuild)
			b := newInboxBridge(t, r, true)
			storeEntries(t, "loupe", repoTest)
			landing := filepath.Join(t.TempDir(), "landing")
			if err := os.Rename(copyFile(t), landing); err != nil {
				t.Fatal(err)
			}
			want, err := os.ReadFile(landing)
			if err != nil {
				t.Fatal(err)
			}
			if old != "" {
				storeEntries(t, "loupe", old)
			}
			git, err := exec.LookPath("git")
			if err != nil {
				t.Fatal(err)
			}
			bin := t.TempDir()
			script := fmt.Sprintf("#!/bin/sh\ncase \"$GIT_NO_LAZY_FETCH $*\" in\n1\\ *ls-tree*) [ -f '%[1]s' ] && mv '%[1]s' '%[2]s' ;;\nesac\nexec '%[3]s' \"$@\"\n", landing, copyFile(t), git)
			if err := os.WriteFile(filepath.Join(bin, "git"), []byte(script), 0o700); err != nil {
				t.Fatal(err)
			}
			t.Setenv("PATH", bin+string(os.PathListSeparator)+os.Getenv("PATH"))

			b.ask(1, r.blob(t))

			b.wantResults(t, "refused "+rules.RefuseWriteFailed)
			if got := copyBytes(t); got != string(want) {
				t.Fatalf("copy = %q, want %q", got, want)
			}
		})
	}
}

// The reload can drop the copy that the check passed, when the rule file
// changes between the two.
func TestACopyThatTheReloadDropsIsRestored(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	b := newInboxBridge(t, r, true)
	b.ask(1, r.blob(t))
	before := copyBytes(t)
	r.commit(t, "work:\n  triage: {prompt: y, account: spare, permissions: read-only}\n")
	data, err := os.ReadFile(b.path)
	if err != nil {
		t.Fatal(err)
	}
	withSpare := strings.Replace(string(data), "accounts:\n", "accounts:\n  spare:\n    harness: claude-code\n", 1)
	if err := os.WriteFile(b.path, []byte(withSpare), 0o600); err != nil {
		t.Fatal(err)
	}
	load := b.router.source.load
	loads := 0
	b.router.source.load = func() (*rules.Set, error) {
		if loads++; loads == 1 {
			if err := os.WriteFile(b.path, data, 0o600); err != nil {
				t.Fatal(err)
			}
		}

		return load()
	}

	b.ask(2, r.blob(t))

	b.wantResults(t, "done", "refused "+rules.RefuseCheckFailed)
	if got := copyBytes(t); got != before {
		t.Fatalf("copy = %q, want %q", got, before)
	}
	// A second reload puts the old copy back in the running set.
	if got := b.runs(t); loads != 2 || !slices.Equal(got, []string{"build"}) {
		t.Fatalf("loads = %d, the bridge runs %v", loads, got)
	}
}

func TestAConfirmationOfARemovedFileRemovesTheCopy(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	b := newInboxBridge(t, r, true)
	b.ask(1, r.blob(t))
	r.remove(t)

	b.ask(2, "")
	// A retry finds nothing left to remove.
	b.ask(3, "")

	b.wantResults(t, "done", "done", "done")
	if _, ok := storedCopy(t, "loupe"); ok {
		t.Fatal("the copy is still there")
	}
	if got := b.runs(t); len(got) != 0 {
		t.Fatalf("the bridge runs %v", got)
	}
}

// A terminal confirm that fetched a newer file must not lose to an older
// request that fetched first.
func TestAConfirmationOfABlobThatTheRefLeftMeanwhileIsRefused(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	seen := r.blob(t)
	b := newInboxBridge(t, r, true)
	w := confirmRequest(1, seen)
	b.f.mu.Lock()
	b.f.requests[w.WorkRequestID] = w
	b.f.mu.Unlock()
	b.router.reloadMu.Lock()
	b.router.takeWork(w, workFromEvent)
	waitFor(t, func() bool { _, ok := recordOf(t, r); return ok })
	r.commit(t, repoTest)
	r.fetch(t)

	b.router.reloadMu.Unlock()
	b.router.wg.Wait()

	b.wantResults(t, "refused "+rules.RefuseBlobChanged)
	if _, ok := storedCopy(t, "loupe"); ok {
		t.Fatal("the bridge stored a copy")
	}
}

func TestAConfirmationNeedsThisBridgeAsItsTarget(t *testing.T) {
	for name, target := range map[string]string{"none": "", "other": "0192f3a1-0000-4d3e-8f10-a2b3c4d5e6f7"} {
		t.Run(name, func(t *testing.T) {
			shortConfigHome(t)
			r := newEntriesRepo(t, repoBuild)
			b := newInboxBridge(t, r, true)
			w := confirmRequest(1, r.blob(t))
			w.TargetBridgeID = target

			b.offer(b.f, w)
			b.router.wg.Wait()

			if len(b.f.claimed()) != 0 {
				t.Fatalf("claims = %v", b.f.claimed())
			}
		})
	}
}

// A handover must not leave a claim that the next image renews and never
// answers, so the drain waits for a request that the bridge answers itself.
func TestTheDrainWaitsForAConfirmation(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	b := newInboxBridge(t, r, true)
	w := confirmRequest(1, r.blob(t))
	b.f.mu.Lock()
	b.f.requests[w.WorkRequestID] = w
	b.f.mu.Unlock()
	b.router.reloadMu.Lock()
	b.router.takeWork(w, workFromEvent)
	_, _, _, _, busy := b.router.inFlight()
	b.router.reloadMu.Unlock()
	b.router.wg.Wait()

	if _, _, _, _, after := b.router.inFlight(); busy != 1 || after != 0 {
		t.Fatalf("in flight = %d, then %d", busy, after)
	}
}

func TestTheHeartbeatNamesTheConfirmCapabilityWithAcceptEntries(t *testing.T) {
	for accept, want := range map[bool]bool{true: true, false: false} {
		shortConfigHome(t)
		b := newInboxBridge(t, newEntriesRepo(t, ""), accept)
		caps := heartbeatBody(b.router.rules()).Capabilities
		if got := slices.Contains(caps, "confirm-entries"); got != want {
			t.Fatalf("accept %v: capabilities = %v", accept, caps)
		}
	}
}
