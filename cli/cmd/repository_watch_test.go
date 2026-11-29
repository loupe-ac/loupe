package cmd

import (
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/config"
	"github.com/loupe-ac/loupe/cli/internal/rules"
	"github.com/spf13/cobra"
)

// watched gives h an open repository watch over its rule set.
func watched(t *testing.T, h *harness) *repositoryWatch {
	t.Helper()
	w := newRepositoryWatch(h.router.log, "", h.router.rules)
	w.open(context.Background())
	t.Cleanup(w.close)
	h.router.entries = w

	return w
}

// watchOf is a harness whose project loupe runs in the clone of r, with an
// open repository watch.
func watchOf(t *testing.T, r entriesRepo) (*harness, *repositoryWatch, *rules.Set) {
	t.Helper()
	path := entriesRules(t, "loupe", r.dir)
	set, err := rules.Load(path, rules.Defaults{})
	if err != nil {
		t.Fatal(err)
	}
	h := &harness{log: &syncBuffer{}, dir: r.dir}
	h.router = withRules(&router{log: newBridgeLogger(h.log), rulesPath: path}, set)
	w := newRepositoryWatch(h.router.log, path, h.router.rules)
	w.open(context.Background())
	t.Cleanup(w.close)
	h.router.entries = w

	return h, w, set
}

// fetchNow fetches each project of set and waits for the end.
func fetchNow(w *repositoryWatch, set *rules.Set) {
	w.fetchAll(set)
	w.wg.Wait()
}

func fetchTime(t *testing.T, set *rules.Set, slug string) *time.Time {
	t.Helper()
	dir, err := config.Dir()
	if err != nil {
		t.Fatal(err)
	}

	return repositoryStateOf(context.Background(), set, dir, slug).LastFetchAt
}

func loseOrigin(t *testing.T, r entriesRepo) {
	t.Helper()
	runGit(t, r.dir, "remote", "set-url", "origin", filepath.Join(t.TempDir(), "gone"))
}

// slowOrigin points the clone at an origin that does not answer for a while.
// asked exists once git calls it, and gaveUp once it ends on its own.
func slowOrigin(t *testing.T, r entriesRepo) (asked, gaveUp string) {
	t.Helper()
	dir := t.TempDir()
	asked, gaveUp = filepath.Join(dir, "asked"), filepath.Join(dir, "gave-up")
	t.Setenv("GIT_SSH_COMMAND", "touch '"+asked+"'; sleep 8; touch '"+gaveUp+"' #")
	t.Setenv("GIT_SSH_VARIANT", "simple")
	runGit(t, r.dir, "remote", "set-url", "origin", "ssh://host.invalid/repo")

	return asked, gaveUp
}

func TestAFetchReportsAChangeThatWaits(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "")
	r.commit(t, repoBuild)
	h, w, set := watchOf(t, r)
	if at := fetchTime(t, set, "loupe"); at != nil {
		t.Fatalf("last fetch before any fetch = %v", at)
	}
	before := time.Now().Add(-time.Second)

	fetchNow(w, set)

	line := h.only(t, "repository_entries_pending")
	if str(t, line, "project") != "loupe" || str(t, line, "branch") != "main" || str(t, line, "confirmed_blob") != "" ||
		str(t, line, "pending_blob") != r.blob(t) || str(t, line, "level") != "INFO" ||
		!strings.Contains(str(t, line, "message"), confirmCommand("loupe", h.router.rulesPath)) {
		t.Fatalf("line = %v", line)
	}
	if at := fetchTime(t, set, "loupe"); at == nil || at.Before(before) {
		t.Fatalf("last fetch = %v", at)
	}
	if _, ok := storedCopy(t, "loupe"); ok {
		t.Fatal("the fetch confirmed the change")
	}
}

func TestAFetchAsksOriginForItsDefaultBranch(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "")
	runGit(t, r.origin, "checkout", "-b", "next")
	r.commit(t, repoBuild)
	h, w, set := watchOf(t, r)

	fetchNow(w, set)

	if line := h.only(t, "repository_entries_pending"); str(t, line, "branch") != "next" {
		t.Fatalf("line = %v", line)
	}
	if got := recordedDefaultBranch(context.Background(), r.dir); got != "next" {
		t.Fatalf("recorded default branch = %q", got)
	}
}

func TestEachPendingBlobIsReportedOnce(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	h, w, set := watchOf(t, r)
	confirmNow(t, h.router.rulesPath, "loupe")
	confirmed := r.blob(t)

	fetchNow(w, set)
	if got := h.events(t, "repository_entries_pending"); len(got) != 0 {
		t.Fatalf("a confirmed file is reported: %v", got)
	}
	r.commit(t, "work:\n  ship: {action: command, run: [ship]}\n")
	fetchNow(w, set)
	fetchNow(w, set)
	changed := r.blob(t)
	r.remove(t)
	fetchNow(w, set)
	fetchNow(w, set)

	got := h.events(t, "repository_entries_pending")
	if len(got) != 2 || str(t, got[0], "pending_blob") != changed || str(t, got[1], "pending_blob") != "" ||
		str(t, got[1], "confirmed_blob") != confirmed {
		t.Fatalf("lines = %v", got)
	}
}

func TestAFailedFetchKeepsTheLastRefAndTheLastGoodTime(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "")
	h, w, set := watchOf(t, r)
	r.commit(t, repoBuild)
	r.fetch(t)
	loseOrigin(t, r)

	fetchNow(w, set)

	line := h.only(t, "repository_fetch_failed")
	if str(t, line, "project") != "loupe" || str(t, line, "level") != "INFO" || str(t, line, "error") == "" {
		t.Fatalf("line = %v", line)
	}
	if got := h.only(t, "repository_entries_pending"); str(t, got, "pending_blob") != r.blob(t) {
		t.Fatalf("line = %v", got)
	}
	if at := fetchTime(t, set, "loupe"); at != nil {
		t.Fatalf("a failed fetch wrote a record: %v", at)
	}
}

func TestAFailedFetchDoesNotOverwriteTheRecord(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	h, w, set := watchOf(t, r)
	dir, err := config.Dir()
	if err != nil {
		t.Fatal(err)
	}
	// An old time, so a new write cannot give the same one.
	good := time.Date(2026, 11, 1, 10, 0, 0, 0, time.UTC)
	if err := writeLastFetch(dir, "loupe", r.dir, r.origin, good); err != nil {
		t.Fatal(err)
	}
	// The same URL, with nothing behind it.
	if err := os.Rename(r.origin, r.origin+"-away"); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = os.Rename(r.origin+"-away", r.origin) })

	fetchNow(w, set)

	h.only(t, "repository_fetch_failed")
	if at := fetchTime(t, set, "loupe"); at == nil || !at.Equal(good) {
		t.Fatalf("last fetch = %v, want %v", at, good)
	}
}

func TestARecordCountsOnlyForItsFolderAndOrigin(t *testing.T) {
	shortConfigHome(t)
	dir, err := config.Dir()
	if err != nil {
		t.Fatal(err)
	}
	at := time.Date(2026, 11, 1, 10, 0, 0, 0, time.UTC)
	if err := writeLastFetch(dir, "loupe", "/work/loupe", "https://example.com/a.git", at); err != nil {
		t.Fatal(err)
	}
	if got := lastFetch(dir, "loupe", "/work/loupe/", "https://example.com/a.git"); got == nil || !got.Equal(at) {
		t.Fatalf("last fetch = %v", got)
	}
	for name, tc := range map[string]struct{ slug, folder, origin string }{
		"another folder":  {"loupe", "/work/other", "https://example.com/a.git"},
		"another origin":  {"loupe", "/work/loupe", "https://example.com/b.git"},
		"another project": {"other", "/work/loupe", "https://example.com/a.git"},
	} {
		if got := lastFetch(dir, tc.slug, tc.folder, tc.origin); got != nil {
			t.Errorf("%s: last fetch = %v", name, got)
		}
	}
	if err := writeLastFetch(dir, "../escape", "/work/loupe", "x", at); err == nil {
		t.Fatal("a slug that names another file passed")
	}
	if _, err := os.Stat(filepath.Join(dir, "repository-entries")); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("the record touched the store of the confirmed copies: %v", err)
	}
}

func TestAFolderWithNoOriginIsSkippedInSilence(t *testing.T) {
	shortConfigHome(t)
	alone := t.TempDir()
	newRepo(t, alone)
	for name, folder := range map[string]string{"no git": t.TempDir(), "no origin": alone} {
		t.Run(name, func(t *testing.T) {
			h, w, set := watchOf(t, entriesRepo{dir: folder})
			fetchNow(w, set)
			if got := h.log.String(); got != "" {
				t.Fatalf("log = %s", got)
			}
		})
	}
}

func TestAFetchRunsBesideAnotherFetchOfTheSameRef(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	for range 20 {
		r.commit(t, repoBuild)
		done := make(chan error, 2)
		for range 2 {
			go func() {
				_, _, err := fetchOriginDefault(context.Background(), r.dir)
				done <- err
			}()
		}
		for range 2 {
			if err := <-done; err != nil {
				t.Fatal(err)
			}
		}
	}
}

func TestARefLockIsTriedAgainAFewTimes(t *testing.T) {
	for name, tc := range map[string]struct {
		errs []error
		runs int
		fail bool
	}{
		"success":           {[]error{nil}, 1, false},
		"another failure":   {[]error{errors.New("no such host")}, 1, true},
		"a lock, then none": {[]error{errors.New("error: cannot lock ref 'x'"), nil}, 2, false},
		"a lock that stays": {[]error{errors.New("cannot lock ref"), errors.New("cannot lock ref"), errors.New("cannot lock ref"), nil}, 3, true},
	} {
		t.Run(name, func(t *testing.T) {
			runs := 0
			err := retryRefLock(func() error {
				runs++

				return tc.errs[runs-1]
			})
			if runs != tc.runs || (err != nil) != tc.fail {
				t.Fatalf("runs = %d, err = %v", runs, err)
			}
		})
	}
}

func TestAWatchThatIsNilOrNotOpenDoesNothing(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	h, opened, set := watchOf(t, r)
	opened.close()

	var none *repositoryWatch
	for _, w := range []*repositoryWatch{none, newRepositoryWatch(h.router.log, "", h.router.rules), opened} {
		w.fetchAll(set)
		w.worktreeFetched("loupe", r.dir, "main", true)
		ctx := context.Background()
		if w == nil && w.observe(ctx, "loupe", r.dir) != ctx {
			t.Fatal("a nil watch observes the fetch")
		}
		if w != nil {
			w.wg.Wait()
		}
		w.close()
	}
	if got := h.log.String(); got != "" || fetchTime(t, set, "loupe") != nil {
		t.Fatalf("log = %s", got)
	}
}

func TestCloseEndsAFetchOfASlowOrigin(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	h, w, set := watchOf(t, r)
	asked, gaveUp := slowOrigin(t, r)

	w.fetchAll(set)
	deadline := time.After(30 * time.Second)
	for !exists(asked) {
		select {
		case <-deadline:
			t.Fatal("git never called the origin")
		case <-time.After(10 * time.Millisecond):
		}
	}
	if exists(gaveUp) {
		t.Fatal("fetchAll waited for the origin")
	}
	w.close()

	if exists(gaveUp) {
		t.Fatal("close waited for the origin")
	}
	if got := h.events(t, "repository_fetch_failed"); len(got) != 0 {
		t.Fatalf("a fetch that the shutdown ended is reported: %v", got)
	}
}

func TestAnAppliedReloadFetches(t *testing.T) {
	isolateConfig(t)
	r := newEntriesRepo(t, "")
	r.commit(t, repoBuild)
	h := newHarness(t)
	h.dir = r.dir
	w := watched(t, h)

	if res := h.reload(t, "projects: [\n"); res.OK {
		t.Fatal("a broken file reloaded")
	}
	w.wg.Wait()
	if got := h.events(t, "repository_entries_pending"); len(got) != 0 {
		t.Fatalf("a failed reload fetched: %v", got)
	}
	if res := h.reload(t, defaultRules); !res.OK {
		t.Fatalf("reload = %+v", res)
	}
	w.wg.Wait()

	if line := h.only(t, "repository_entries_pending"); str(t, line, "pending_blob") != r.blob(t) {
		t.Fatalf("line = %v", line)
	}
}

func TestTheStartOfTheBridgeFetches(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "")
	r.commit(t, repoBuild)
	fake := &fakeLoupe{}
	server := httptest.NewServer(http.HandlerFunc(fake.serve))
	t.Cleanup(server.Close)
	cfg := testLogin(server.URL)
	set, err := rules.Parse([]byte(checkFile+"projects:\n  loupe:\n    dir: "+r.dir+"\nwork:\n  plan:\n    prompt: go\n"), rules.Defaults{})
	if err != nil {
		t.Fatal(err)
	}
	if err := set.Check(context.Background(), apiClient(cfg)); err != nil {
		t.Fatal(err)
	}
	worker := &fakeWorker{result: finishedRun}
	h := &harness{worker: worker, log: &syncBuffer{}}
	h.router = withRules(&router{log: newBridgeLogger(h.log), worker: worker.ops(), bridgeID: testBridgeID}, set)
	h.router.entries = newRepositoryWatch(h.router.log, "", h.router.rules)

	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	cmd := &cobra.Command{}
	cmd.SetContext(ctx)
	done := make(chan error, 1)
	go func() { done <- subscribe(cmd, cfg, h.router) }()

	deadline := time.After(8 * time.Second)
	for !strings.Contains(h.log.String(), `"event":"repository_entries_pending"`) {
		select {
		case <-deadline:
			t.Fatalf("log = %s", h.log.String())
		case <-time.After(20 * time.Millisecond):
		}
	}
	cancel()
	if err := <-done; err != nil {
		t.Fatal(err)
	}
}

func TestANewCardWorktreeReportsWhatItsFetchBrought(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "")
	r.commit(t, repoBuild)
	h, w, set := watchOf(t, r)

	if _, ok := h.router.cardWorktree(pending{project: "loupe", spec: workerSpec{dir: r.dir}}, 87); !ok {
		t.Fatalf("no worktree: %s", h.log.String())
	}
	w.wg.Wait()

	if line := h.only(t, "repository_entries_pending"); str(t, line, "pending_blob") != r.blob(t) {
		t.Fatalf("line = %v", line)
	}
	good := fetchTime(t, set, "loupe")
	if good == nil {
		t.Fatal("a good fetch wrote no record")
	}

	// A worktree that exists fetches nothing.
	r.commit(t, "work: {}\n")
	if _, ok := h.router.cardWorktree(pending{project: "loupe", spec: workerSpec{dir: r.dir}}, 87); !ok {
		t.Fatalf("no worktree: %s", h.log.String())
	}
	w.wg.Wait()
	if at := fetchTime(t, set, "loupe"); !at.Equal(*good) {
		t.Fatalf("last fetch = %v, want %v", at, good)
	}
}

func TestACardWorktreeWithAFailedFetchStillReportsAndWritesNoRecord(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "")
	r.commit(t, repoBuild)
	r.fetch(t)
	h, w, set := watchOf(t, r)
	loseOrigin(t, r)

	if _, ok := h.router.cardWorktree(pending{project: "loupe", spec: workerSpec{dir: r.dir}}, 87); !ok {
		t.Fatalf("no worktree: %s", h.log.String())
	}
	w.wg.Wait()

	h.only(t, "repository_entries_pending")
	if at := fetchTime(t, set, "loupe"); at != nil {
		t.Fatalf("a failed fetch wrote a record: %v", at)
	}
}

// A clone of one branch has no refspec for the default branch after origin
// changes it, so a bare fetch would leave the ref behind.
func TestANewWorktreeUpdatesTheRefThatNoRefspecCovers(t *testing.T) {
	isolateConfig(t)
	r := newEntriesRepo(t, "")
	runGit(t, r.dir, "config", "remote.origin.fetch", "+refs/heads/other:refs/remotes/origin/other")
	commitFile(t, r.origin, "second.txt")

	got, err := ensureWorktree(context.Background(), r.dir, "loupe", 5)
	if err != nil {
		t.Fatal(err)
	}

	if _, err := os.Stat(filepath.Join(got, "second.txt")); err != nil {
		t.Fatalf("the worktree starts at a stale ref: %v", err)
	}
}

func TestAnItemSessionWorktreeReportsWhatItsFetchBrought(t *testing.T) {
	h, f, _ := itemHarness(t, `[sh, -c, 'exit 0', sh, '{script}']`)
	origin := newEntriesRepo(t, "")
	origin.commit(t, repoBuild)
	runGit(t, h.dir, "remote", "add", "origin", origin.origin)
	runGit(t, h.dir, "fetch", "origin")
	runGit(t, h.dir, "remote", "set-head", "origin", "main")
	w := watched(t, h)

	h.offer(f, itemSessionRequest(1))
	w.wg.Wait()

	if line := h.only(t, "repository_entries_pending"); str(t, line, "pending_blob") != origin.blob(t) {
		t.Fatalf("line = %v", line)
	}
	if fetchTime(t, h.router.rules(), "loupe") == nil {
		t.Fatal("a good fetch wrote no record")
	}
}

// With no recorded default branch, the state reads another branch than the one
// the worktree fetched, so the fetch says nothing about its age.
func TestAWorktreeFetchWithNoRecordedDefaultBranchWritesNoRecord(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	_, w, set := watchOf(t, r)
	runGit(t, r.dir, "remote", "set-head", "origin", "--delete")

	w.worktreeFetched("loupe", r.dir, "main", true)
	w.wg.Wait()

	if at := fetchTime(t, set, "loupe"); at != nil {
		t.Fatalf("last fetch = %v", at)
	}
}

func TestConfirmRecordsItsGoodFetch(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	path := entriesRules(t, "loupe", r.dir)
	set, err := rules.Load(path, rules.Defaults{})
	if err != nil {
		t.Fatal(err)
	}
	confirmNow(t, path, "loupe")

	if fetchTime(t, set, "loupe") == nil {
		t.Fatal("confirm wrote no record")
	}
}

func TestBridgeCheckShowsTheLastGoodFetch(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	path := entriesRules(t, "loupe", r.dir)

	out, err := runBridgeCheck(t, "--rules", path)
	if err != nil || strings.Contains(out, "fetch at") {
		t.Fatalf("out = %q, err = %v", out, err)
	}
	out, err = runBridgeCheck(t, "--rules", path, "--project", "loupe", "--json")
	if err != nil || strings.Contains(out, "lastFetchAt") {
		t.Fatalf("out = %q, err = %v", out, err)
	}

	dir, err := config.Dir()
	if err != nil {
		t.Fatal(err)
	}
	if err := writeLastFetch(dir, "loupe", r.dir, r.origin, time.Date(2026, 11, 1, 10, 0, 0, 0, time.UTC)); err != nil {
		t.Fatal(err)
	}

	out, err = runBridgeCheck(t, "--rules", path)
	if err != nil || !strings.Contains(out, "loupe bridge entries confirm --project loupe --rules '"+path+"'` (last good fetch at 2026-11-01T10:00:00Z)\n") {
		t.Fatalf("out = %q, err = %v", out, err)
	}
	out, err = runBridgeCheck(t, "--rules", path, "--project", "loupe", "--json")
	var report struct {
		Repository map[string]any `json:"repository"`
	}
	if err != nil || json.Unmarshal([]byte(out), &report) != nil || report.Repository["lastFetchAt"] != "2026-11-01T10:00:00Z" {
		t.Fatalf("out = %q, err = %v", out, err)
	}
}

func TestBridgeStatusShowsTheLastGoodFetchOfEachProject(t *testing.T) {
	shortConfigHome(t)
	// Neither project waits for the owner: one holds no file.
	none := newEntriesRepo(t, "")
	unfetched := newEntriesRepo(t, "")
	path := entriesRules(t, "loupe", none.dir, "other", unfetched.dir)
	set, err := rules.Load(path, rules.Defaults{})
	if err != nil {
		t.Fatal(err)
	}
	dir, err := config.Dir()
	if err != nil {
		t.Fatal(err)
	}
	at := time.Date(2026, 11, 1, 10, 0, 0, 0, time.UTC)
	if err := writeLastFetch(dir, "loupe", none.dir, none.origin, at); err != nil {
		t.Fatal(err)
	}
	h := newHarness(t)
	h.router.set.Store(set)

	res := h.router.status()
	if len(res.Repositories) != 0 || len(res.RepositoryFetches) != 1 || res.RepositoryFetches[0].Project != "loupe" || !res.RepositoryFetches[0].LastFetchAt.Equal(at) {
		t.Fatalf("status = %+v", res)
	}
	fakeBridge(t, "rules.yaml", statusOps(res))
	out, err := runBridgeStatus(t)
	if err != nil || !strings.Contains(out, "  Last fetch:  loupe at 2026-11-01T10:00:00Z\n") {
		t.Fatalf("out = %q, err = %v", out, err)
	}
}
