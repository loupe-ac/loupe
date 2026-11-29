package cmd

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"testing"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/config"
	"github.com/loupe-ac/loupe/cli/internal/repoentries"
	"github.com/loupe-ac/loupe/cli/internal/rules"
	"github.com/spf13/cobra"
	"golang.org/x/sys/unix"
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

// sessionOfChild waits for the child of git, and returns its session.
func sessionOfChild(t *testing.T, asked string) int {
	t.Helper()
	deadline := time.After(30 * time.Second)
	for !exists(asked) {
		select {
		case <-deadline:
			t.Fatal("git never called the origin")
		case <-time.After(10 * time.Millisecond):
		}
	}
	data, err := os.ReadFile(asked)
	if err != nil {
		t.Fatal(err)
	}
	pid, err := strconv.Atoi(strings.TrimSpace(string(data)))
	if err != nil {
		t.Fatal(err)
	}
	sid, err := unix.Getsid(pid)
	if err != nil {
		t.Fatal(err)
	}

	return sid
}

func ownSession(t *testing.T) int {
	t.Helper()
	sid, err := unix.Getsid(0)
	if err != nil {
		t.Fatal(err)
	}

	return sid
}

// slowOrigin points the clone at an origin that never answers. asked holds the
// pid of the child of git once git calls it. gone closes when that child ends,
// which closes its end of a FIFO.
func slowOrigin(t *testing.T, r entriesRepo) (asked string, gone <-chan struct{}) {
	t.Helper()
	dir := t.TempDir()
	asked = filepath.Join(dir, "asked")
	alive := filepath.Join(dir, "alive")
	if err := syscall.Mkfifo(alive, 0o600); err != nil {
		t.Fatal(err)
	}
	ended := make(chan struct{})
	go func() {
		f, err := os.Open(alive)
		if err != nil {
			return
		}
		defer f.Close()
		_, _ = io.Copy(io.Discard, f)
		close(ended)
	}()
	t.Setenv("GIT_SSH_COMMAND", "exec 3>'"+alive+"'; echo $$ > '"+asked+".tmp'; mv '"+asked+".tmp' '"+asked+"'; exec sleep 600 #")
	t.Setenv("GIT_SSH_VARIANT", "simple")
	runGit(t, r.dir, "remote", "set-url", "origin", "ssh://host.invalid/repo")
	// A test that fails, or the fetch of confirm, leaves the child behind.
	t.Cleanup(func() {
		data, err := os.ReadFile(asked)
		if pid, perr := strconv.Atoi(strings.TrimSpace(string(data))); err == nil && perr == nil {
			_ = syscall.Kill(pid, syscall.SIGKILL)
		}
	})

	return asked, ended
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
	if got := recordedDefaultBranch(context.Background(), r.dir); got != "main" {
		t.Fatalf("origin/HEAD = %q", got)
	}
	if got := stateIn(t, set).Branch; got != "next" {
		t.Fatalf("the state reads %q", got)
	}
}

func stateIn(t *testing.T, set *rules.Set) repositoryState {
	t.Helper()

	return repositoryStates(context.Background(), set, checkStateTimeout)["loupe"]
}

// handSet gives the clone of r a default branch that a person chose.
func handSet(t *testing.T, r entriesRepo, branch string) {
	t.Helper()
	runGit(t, r.origin, "branch", branch)
	r.fetch(t)
	runGit(t, r.dir, "remote", "set-head", "origin", branch)
}

func seedRecord(t *testing.T, dir, origin, branch string, at time.Time) {
	t.Helper()
	configDir, err := config.Dir()
	if err != nil {
		t.Fatal(err)
	}
	if err := writeLastFetch(configDir, "loupe", fetchRecord{Dir: dir, OriginURL: origin, Branch: branch, FetchedAt: at}); err != nil {
		t.Fatal(err)
	}
}

func recordOf(t *testing.T, r entriesRepo) (fetchRecord, bool) {
	t.Helper()
	configDir, err := config.Dir()
	if err != nil {
		t.Fatal(err)
	}

	return readFetchRecord(configDir, "loupe", r.dir, r.origin)
}

var oldFetch = time.Date(2026, 11, 1, 10, 0, 0, 0, time.UTC)

func TestAFetchLeavesAHandSetDefaultBranch(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "")
	handSet(t, r, "develop")
	r.commit(t, repoBuild)
	h, w, set := watchOf(t, r)

	// The start and each reload run this fetch.
	fetchNow(w, set)

	if got := recordedDefaultBranch(context.Background(), r.dir); got != "develop" {
		t.Fatalf("origin/HEAD = %q", got)
	}
	if got := stateIn(t, set); got.Branch != "main" || got.State != repositoryPending || got.PendingBlob != r.blob(t) {
		t.Fatalf("state = %+v", got)
	}
	if line := h.only(t, "repository_entries_pending"); str(t, line, "branch") != "main" {
		t.Fatalf("line = %v", line)
	}
}

// A detached HEAD on origin names no default branch, so git's own record is a
// guess.
func TestAFetchDoesNotRecordAGuessedDefaultBranch(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	handSet(t, r, "develop")
	runGit(t, r.origin, "checkout", "--detach")
	_, w, set := watchOf(t, r)

	fetchNow(w, set)

	if got, ok := recordOf(t, r); !ok || got.Branch != "" {
		t.Fatalf("record = %+v, %v", got, ok)
	}

	seedRecord(t, r.dir, r.origin, "main", oldFetch)
	fetchNow(w, set)

	if got, ok := recordOf(t, r); !ok || got.Branch != "main" || !got.FetchedAt.After(oldFetch) {
		t.Fatalf("record = %+v, %v", got, ok)
	}
}

func TestAWorktreeFetchKeepsTheBranchThatOriginReported(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	handSet(t, r, "develop")
	_, w, _ := watchOf(t, r)
	seedRecord(t, r.dir, r.origin, "main", oldFetch)

	w.worktreeFetched("loupe", r.dir, "develop", true, time.Now())
	w.wg.Wait()

	if got, ok := recordOf(t, r); !ok || got.Branch != "main" || !got.FetchedAt.Equal(oldFetch) {
		t.Fatalf("a fetch of another branch changed the record: %+v, %v", got, ok)
	}

	w.worktreeFetched("loupe", r.dir, "main", true, time.Now())
	w.wg.Wait()

	if got, ok := recordOf(t, r); !ok || got.Branch != "main" || !got.FetchedAt.After(oldFetch) {
		t.Fatalf("record = %+v, %v", got, ok)
	}
}

func TestAWorktreeFetchRecordsNoBranchOfItsOwn(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	_, w, _ := watchOf(t, r)
	// A record of another origin counts for nothing.
	seedRecord(t, r.dir, "https://example.com/old.git", "old", oldFetch)

	w.worktreeFetched("loupe", r.dir, "main", true, time.Now())
	w.wg.Wait()

	if got, ok := recordOf(t, r); !ok || got.Branch != "" {
		t.Fatalf("record = %+v, %v", got, ok)
	}
}

func TestTheStateIgnoresTheBranchOfAnotherFolderOrOrigin(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	_, _, set := watchOf(t, r)
	for name, tc := range map[string]struct{ folder, origin string }{
		"another folder": {t.TempDir(), r.origin},
		"another origin": {r.dir, "https://example.com/old.git"},
	} {
		seedRecord(t, tc.folder, tc.origin, "old", oldFetch)
		if got := stateIn(t, set); got.Branch != "main" || got.State != repositoryPending {
			t.Errorf("%s: state = %+v", name, got)
		}
	}
}

// With no branch from origin, confirm reads the one of git, as a person set it.
func TestConfirmTakesTheBranchOfGitWhenOriginNamesNone(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	handSet(t, r, "develop")
	runGit(t, r.origin, "checkout", "--detach")
	path := entriesRules(t, "loupe", r.dir)
	seedRecord(t, r.dir, r.origin, "main", oldFetch)

	confirmNow(t, path, "loupe")

	if got := recordedDefaultBranch(context.Background(), r.dir); got != "develop" {
		t.Fatalf("origin/HEAD = %q", got)
	}
	if got, ok := recordOf(t, r); !ok || got.Branch != "develop" {
		t.Fatalf("record = %+v, %v", got, ok)
	}
	wantState(t, stateOf(t, path, "loupe"), repositoryConfirmed, "develop", r.blob(t), "")
}

func TestConfirmReplacesAStaleRecord(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	handSet(t, r, "develop")
	path := entriesRules(t, "loupe", r.dir)
	seedRecord(t, r.dir, r.origin, "develop", oldFetch)

	confirmNow(t, path, "loupe")

	if got, ok := recordOf(t, r); !ok || got.Branch != "main" || !got.FetchedAt.After(oldFetch) {
		t.Fatalf("record = %+v, %v", got, ok)
	}
	wantState(t, stateOf(t, path, "loupe"), repositoryConfirmed, "main", r.blob(t), "")
	// Confirm still records the default branch for git.
	if got := recordedDefaultBranch(context.Background(), r.dir); got != "main" {
		t.Fatalf("origin/HEAD = %q", got)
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

// The confirmed copy names an account that the rule file no longer has.
func TestAChangeThatWaitsBehindAnInvalidCopyIsReported(t *testing.T) {
	for name, change := range map[string]func(*testing.T, entriesRepo) string{
		"another file": func(t *testing.T, r entriesRepo) string {
			r.commit(t, repoBuild)

			return r.blob(t)
		},
		"a removed file": func(t *testing.T, r entriesRepo) string {
			r.remove(t)

			return ""
		},
		"no change": nil,
	} {
		t.Run(name, func(t *testing.T) {
			shortConfigHome(t)
			r := newEntriesRepo(t, "work:\n  fix: {prompt: y, account: claude}\n")
			path := entriesRules(t, "loupe", r.dir)
			confirmNow(t, path, "loupe")
			confirmed := r.blob(t)
			data, err := os.ReadFile(path)
			if err != nil {
				t.Fatal(err)
			}
			if err := os.WriteFile(path, []byte(strings.NewReplacer("  claude:\n", "  main:\n", "account: claude", "account: main").Replace(string(data))), 0o600); err != nil {
				t.Fatal(err)
			}
			set, err := rules.Load(path, rules.Defaults{})
			if err != nil {
				t.Fatal(err)
			}
			var log syncBuffer
			w := newRepositoryWatch(newBridgeLogger(&log), path, func() *rules.Set { return set })
			w.open(context.Background())
			t.Cleanup(w.close)
			h := &harness{log: &log}
			pending := ""
			if change != nil {
				pending = change(t, r)
			}

			fetchNow(w, set)

			if got := stateIn(t, set); got.State != repositoryInvalid || got.Reason == "" {
				t.Fatalf("state = %+v", got)
			}
			if change == nil {
				if got := h.events(t, "repository_entries_pending"); len(got) != 0 {
					t.Fatalf("lines = %v", got)
				}

				return
			}
			line := h.only(t, "repository_entries_pending")
			if str(t, line, "pending_blob") != pending || str(t, line, "confirmed_blob") != confirmed {
				t.Fatalf("line = %v", line)
			}
		})
	}
}

func TestAPendingBlobThatComesBackIsReportedAgain(t *testing.T) {
	const b, c = "work:\n  ship: {action: command, run: [ship]}\n", "work:\n  ship: {action: command, run: [ship, all]}\n"
	for name, between := range map[string]func(*testing.T, entriesRepo, *harness, *repositoryWatch, *rules.Set){
		// The watch sees no state between the two fetches of b.
		"after a confirm of another blob": func(t *testing.T, r entriesRepo, h *harness, _ *repositoryWatch, _ *rules.Set) {
			r.commit(t, c)
			confirmNow(t, h.router.rulesPath, "loupe")
		},
		"after nothing waits": func(t *testing.T, r entriesRepo, _ *harness, w *repositoryWatch, set *rules.Set) {
			r.commit(t, repoBuild)
			fetchNow(w, set)
		},
	} {
		t.Run(name, func(t *testing.T) {
			shortConfigHome(t)
			r := newEntriesRepo(t, repoBuild)
			h, w, set := watchOf(t, r)
			confirmNow(t, h.router.rulesPath, "loupe")
			r.commit(t, b)
			first := r.blob(t)
			fetchNow(w, set)
			between(t, r, h, w, set)
			r.commit(t, b)

			fetchNow(w, set)

			got := h.events(t, "repository_entries_pending")
			if len(got) != 2 || str(t, got[0], "pending_blob") != first || str(t, got[1], "pending_blob") != first {
				t.Fatalf("lines = %v", got)
			}
		})
	}
}

// A state that git cannot read says nothing about what waits.
func TestAnUnreadableStateDoesNotRepeatTheLine(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	h, w, set := watchOf(t, r)
	fetchNow(w, set)
	if err := os.Rename(r.dir+"/.git", r.dir+"/.git-away"); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(r.dir+"/.git", []byte("no repository"), 0o600); err != nil {
		t.Fatal(err)
	}
	w.report(context.Background(), "loupe")
	if err := os.Remove(r.dir + "/.git"); err != nil {
		t.Fatal(err)
	}
	if err := os.Rename(r.dir+"/.git-away", r.dir+"/.git"); err != nil {
		t.Fatal(err)
	}

	w.report(context.Background(), "loupe")

	h.only(t, "repository_entries_pending")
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

// The first fetch asks origin, then ends after a second one that got another
// default branch.
func TestALaterFetchDoesNotLoseToAnOlderOne(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	_, w, _ := watchOf(t, r)
	gate := t.TempDir()
	held, release := filepath.Join(gate, "held"), filepath.Join(gate, "release")
	// The first upload-pack gives its answer, and then does not exit.
	script := filepath.Join(gate, "upload-pack")
	text := "#!/bin/sh\ngit-upload-pack \"$@\"\nstatus=$?\n" +
		"if mkdir '" + held + "' 2>/dev/null; then\n" +
		"  n=0\n  while [ ! -e '" + release + "' ] && [ $n -lt 1000 ]; do sleep 0.01; n=$((n+1)); done\n" +
		"fi\nexit $status\n"
	if err := os.WriteFile(script, []byte(text), 0o700); err != nil {
		t.Fatal(err)
	}
	runGit(t, r.dir, "config", "remote.origin.uploadpack", script)

	older := make(chan struct{})
	go func() {
		defer close(older)
		w.fetch(context.Background(), "loupe", r.dir)
	}()
	waitFor(t, func() bool {
		_, err := os.Stat(held)

		return err == nil
	})
	runGit(t, r.origin, "checkout", "-b", "develop")
	w.fetch(context.Background(), "loupe", r.dir)
	if got, ok := recordOf(t, r); !ok || got.Branch != "develop" {
		t.Fatalf("record of the later fetch = %+v, %v", got, ok)
	}
	if err := os.WriteFile(release, nil, 0o600); err != nil {
		t.Fatal(err)
	}
	<-older

	if got, ok := recordOf(t, r); !ok || got.Branch != "develop" {
		t.Fatalf("record = %+v, %v", got, ok)
	}
}

// Each writer of the record can end after a writer that started later.
func TestAnOlderResultDoesNotReplaceTheRecord(t *testing.T) {
	asked := time.Now().Add(-time.Minute).UTC()
	fetched := asked.Add(30 * time.Second).Truncate(time.Second)
	newer := fetchRecord{Dir: "/work/loupe", OriginURL: "a", Branch: "develop", AskedAt: asked, FetchedAt: fetched}
	for name, tc := range map[string]struct {
		late, want fetchRecord
	}{
		"an older check of another branch": {
			late: fetchRecord{Dir: newer.Dir, OriginURL: "a", Branch: "main", AskedAt: asked.Add(-time.Second), FetchedAt: fetched.Add(time.Second)},
			want: newer,
		},
		"an older check of the same branch": {
			late: fetchRecord{Dir: newer.Dir, OriginURL: "a", Branch: "develop", AskedAt: asked.Add(-time.Second), FetchedAt: fetched.Add(time.Second)},
			want: fetchRecord{Dir: newer.Dir, OriginURL: "a", Branch: "develop", AskedAt: asked, FetchedAt: fetched.Add(time.Second)},
		},
		"a later check of another branch with an earlier time": {
			late: fetchRecord{Dir: newer.Dir, OriginURL: "a", Branch: "main", AskedAt: asked.Add(time.Second), FetchedAt: fetched.Add(-time.Second)},
			want: fetchRecord{Dir: newer.Dir, OriginURL: "a", Branch: "main", AskedAt: asked.Add(time.Second), FetchedAt: fetched.Add(-time.Second)},
		},
		"an older fetch time": {
			late: fetchRecord{Dir: newer.Dir, OriginURL: "a", AskedAt: asked.Add(time.Second), FetchedAt: fetched.Add(-time.Second)},
			want: newer,
		},
		"an older check of another origin": {
			late: fetchRecord{Dir: newer.Dir, OriginURL: "b", Branch: "main", AskedAt: asked.Add(-time.Second), FetchedAt: fetched.Add(time.Second)},
			want: newer,
		},
		"a later check": {
			late: fetchRecord{Dir: newer.Dir, OriginURL: "a", Branch: "main", AskedAt: asked.Add(time.Second), FetchedAt: fetched.Add(time.Second)},
			want: fetchRecord{Dir: newer.Dir, OriginURL: "a", Branch: "main", AskedAt: asked.Add(time.Second), FetchedAt: fetched.Add(time.Second)},
		},
	} {
		t.Run(name, func(t *testing.T) {
			dir := t.TempDir()
			for _, r := range []fetchRecord{newer, tc.late} {
				if err := writeLastFetch(dir, "loupe", r); err != nil {
					t.Fatal(err)
				}
			}
			path, err := fetchRecordPath(dir, "loupe")
			if err != nil {
				t.Fatal(err)
			}
			if got, ok := storedFetchRecord(path); !ok || got != tc.want {
				t.Fatalf("record = %+v, want %+v", got, tc.want)
			}
		})
	}
}

// A clock that went back must not freeze the record.
func TestARecordFromTheFutureOrdersNothing(t *testing.T) {
	dir := t.TempDir()
	future, now := time.Now().Add(time.Hour), time.Now()
	for _, r := range []fetchRecord{
		{Dir: "/work/loupe", OriginURL: "a", Branch: "develop", AskedAt: future, FetchedAt: future},
		{Dir: "/work/loupe", OriginURL: "a", Branch: "main", AskedAt: now, FetchedAt: now},
	} {
		if err := writeLastFetch(dir, "loupe", r); err != nil {
			t.Fatal(err)
		}
	}
	got, ok := readFetchRecord(dir, "loupe", "/work/loupe", "a")
	if !ok || got.Branch != "main" || got.FetchedAt.After(now) {
		t.Fatalf("record = %+v, %v", got, ok)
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
	if err := writeLastFetch(dir, "loupe", fetchRecord{Dir: r.dir, OriginURL: r.origin, FetchedAt: good}); err != nil {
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
	record := fetchRecord{Dir: "/work/loupe", OriginURL: "https://example.com/a.git", FetchedAt: at}
	if err := writeLastFetch(dir, "loupe", record); err != nil {
		t.Fatal(err)
	}
	if got, ok := readFetchRecord(dir, "loupe", "/work/loupe/", "https://example.com/a.git"); !ok || !got.FetchedAt.Equal(at) {
		t.Fatalf("last fetch = %v", got)
	}
	for name, tc := range map[string]struct{ slug, folder, origin string }{
		"another folder":  {"loupe", "/work/other", "https://example.com/a.git"},
		"another origin":  {"loupe", "/work/loupe", "https://example.com/b.git"},
		"another project": {"other", "/work/loupe", "https://example.com/a.git"},
	} {
		if got, ok := readFetchRecord(dir, tc.slug, tc.folder, tc.origin); ok {
			t.Errorf("%s: last fetch = %v", name, got)
		}
	}
	if err := writeLastFetch(dir, "../escape", record); err == nil {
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
				_, _, err := fetchOriginDefault(context.Background(), r.dir, nil)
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
		w.worktreeFetched("loupe", r.dir, "main", true, time.Now())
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
	asked, gone := slowOrigin(t, r)

	// A fetchAll that waited for the origin would never return.
	w.fetchAll(set)
	// With no terminal, ssh cannot ask a question.
	if sessionOfChild(t, asked) == ownSession(t) {
		t.Fatal("an unattended fetch runs in the session of the bridge")
	}
	w.close()

	select {
	case <-gone:
	case <-time.After(30 * time.Second):
		t.Fatal("the child of git outlived close")
	}
	if got := h.events(t, "repository_fetch_failed"); len(got) != 0 {
		t.Fatalf("a fetch that the shutdown ended is reported: %v", got)
	}
}

func TestTheFetchOfConfirmKeepsTheTerminalSession(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	asked, _ := slowOrigin(t, r)
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() {
		defer close(done)
		_, _, _ = readOriginFile(ctx, r.dir, true, nil)
	}()
	defer func() { cancel(); <-done }()

	if sessionOfChild(t, asked) != ownSession(t) {
		t.Fatal("confirm runs git away from its terminal")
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

	w.worktreeFetched("loupe", r.dir, "main", true, time.Now())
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
	if err := writeLastFetch(dir, "loupe", fetchRecord{Dir: r.dir, OriginURL: r.origin, FetchedAt: oldFetch}); err != nil {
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

func TestBridgeCheckShowsTheLastGoodFetchOfAProjectWithNoFile(t *testing.T) {
	shortConfigHome(t)
	none := newEntriesRepo(t, "")
	unfetched := newEntriesRepo(t, "")
	path := entriesRules(t, "loupe", none.dir, "other", unfetched.dir)
	dir, err := config.Dir()
	if err != nil {
		t.Fatal(err)
	}
	at := time.Date(2026, 11, 1, 10, 0, 0, 0, time.UTC)
	if err := writeLastFetch(dir, "loupe", fetchRecord{Dir: none.dir, OriginURL: none.origin, Branch: "main", FetchedAt: at}); err != nil {
		t.Fatal(err)
	}

	out, err := runBridgeCheck(t, "--rules", path)

	if err != nil || !strings.Contains(out, "Repository entries:\n  loupe: main holds no "+repoentries.FilePath+" (last good fetch at 2026-11-01T10:00:00Z)\n") ||
		strings.Contains(out, "other:") || !strings.Contains(out, "every project can run every kind it lists") {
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
	if err := writeLastFetch(dir, "loupe", fetchRecord{Dir: none.dir, OriginURL: none.origin, FetchedAt: at}); err != nil {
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
