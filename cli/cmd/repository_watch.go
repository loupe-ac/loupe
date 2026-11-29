package cmd

import (
	"cmp"
	"context"
	"encoding/json"
	"fmt"
	"log/slog"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/config"
	"github.com/loupe-ac/loupe/cli/internal/event"
	"github.com/loupe-ac/loupe/cli/internal/repoentries"
	"github.com/loupe-ac/loupe/cli/internal/rules"
	"github.com/loupe-ac/loupe/cli/internal/update"
)

// fetchTries bounds the runs of a git command that loses a ref lock.
const fetchTries = 3

// retryRefLock runs a git command again while it loses a ref lock. When two
// processes fetch one new commit at once, git fails one of them.
func retryRefLock(run func() error) error {
	var err error
	for range fetchTries {
		if err = run(); err == nil || !strings.Contains(err.Error(), "cannot lock ref") {
			break
		}
	}

	return err
}

// branchRefspec updates the tracking ref of branch, also when no configured
// refspec of the clone covers it.
func branchRefspec(branch string) string {
	return "+refs/heads/" + branch + ":refs/remotes/origin/" + branch
}

// originFetch is a fetch of the default branch of origin.
type originFetch struct {
	origin, branch string
	// reported says that origin named the branch. If not, it is a local guess.
	reported bool
	// asked is the time just before the question to origin.
	asked time.Time
}

// fetchOriginDefault asks origin for its default branch and fetches it. It
// never writes origin/HEAD, which a person can set and a new worktree reads.
// When origin names no branch, the branch that last gives for the origin comes
// first, and a nil last gives none. found is false for a folder with no git or
// no origin. The caller bounds ctx.
func fetchOriginDefault(ctx context.Context, dir string, last func(origin string) string) (out originFetch, found bool, err error) {
	out.origin, found, err = repositoryOrigin(ctx, dir)
	if err != nil || !found {
		return out, found, err
	}
	known := ""
	if last != nil {
		known = last(out.origin)
	}
	out.asked = time.Now()
	if out.branch, out.reported, err = originDefaultBranch(ctx, dir, known); err != nil {
		return out, true, err
	}
	err = retryRefLock(func() error {
		_, err := readGit(ctx, dir, nil, "fetch", "--no-tags", "--no-recurse-submodules", "origin", branchRefspec(out.branch))

		return err
	})
	if err != nil {
		return out, true, fmt.Errorf("could not fetch %s from origin: %w", out.branch, err)
	}

	return out, true, nil
}

// stateBranch is the branch that the state compares with: the one of the fetch
// record, then origin/HEAD, then the one of the confirmed copy.
func stateBranch(fetched, originHead, confirmed string) string {
	return cmp.Or(fetched, originHead, confirmed)
}

// fetchRecordFolder holds the last good fetch of each project, in the config
// folder. `loupe bridge check` reads it, because it fetches nothing.
const fetchRecordFolder = "repository-fetches"

// fetchRecord counts only for the folder and the origin that it names.
type fetchRecord struct {
	Dir       string `json:"dir"`
	OriginURL string `json:"originUrl"`
	// Branch is the default branch of origin as origin or a confirm gave it,
	// and "" when neither did.
	Branch    string    `json:"branch,omitempty"`
	FetchedAt time.Time `json:"fetchedAt"`
	// AskedAt is the time of the question that gave Branch, and zero with none.
	// A writer sets it to the start of its own fetch.
	AskedAt time.Time `json:"askedAt,omitzero"`
}

func fetchRecordPath(configDir, slug string) (string, error) {
	if !event.SlugPattern.MatchString(slug) {
		return "", fmt.Errorf("%q is not a project slug", slug)
	}

	return filepath.Join(configDir, fetchRecordFolder, slug+".json"), nil
}

// lockFetchRecord runs fn while no other writer, in any process, holds the
// record at path.
func lockFetchRecord(path string, fn func() error) error {
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return err
	}
	f, err := os.OpenFile(strings.TrimSuffix(path, ".json")+".lock", os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return err
	}
	defer f.Close()
	if err := waitLockFile(f, true); err != nil {
		return err
	}

	return fn()
}

// writeLastFetch merges r into the record of a project, because fetches can end
// out of order. r.Branch is "" when its fetch named no default branch. A result
// that a newer one makes useless changes nothing, and is no error.
func writeLastFetch(configDir, slug string, r fetchRecord) error {
	return writeLastFetchIf(configDir, slug, r, nil)
}

// writeLastFetchIf is writeLastFetch when accept takes the branch of the stored
// record of this folder and origin, or "" with none. No writer changes that
// record between the two. A nil accept takes each one.
func writeLastFetchIf(configDir, slug string, r fetchRecord, accept func(branch string) bool) error {
	path, err := fetchRecordPath(configDir, slug)
	if err != nil {
		return err
	}
	r.Dir = filepath.Clean(r.Dir)
	r.AskedAt, r.FetchedAt = r.AskedAt.UTC(), r.FetchedAt.UTC().Truncate(time.Second)

	return lockFetchRecord(path, func() error {
		last, ok := storedFetchRecord(path)
		now := time.Now()
		// A time in the future means that the clock went back, so it orders
		// nothing.
		newer := ok && last.AskedAt.After(r.AskedAt) && !last.AskedAt.After(now)
		same := ok && last.Dir == r.Dir && last.OriginURL == r.OriginURL
		if accept != nil {
			branch := ""
			if same {
				branch = last.Branch
			}
			if !accept(branch) {
				return nil
			}
		}
		// An older result of another check says nothing about the newer one.
		if newer && (!same || r.Branch != "" && r.Branch != last.Branch) {
			return nil
		}
		if same {
			if r.Branch == "" || newer {
				r.Branch, r.AskedAt = last.Branch, last.AskedAt
			}
			// The time of a fetch of another branch does not count.
			if r.Branch == last.Branch && last.FetchedAt.After(r.FetchedAt) && !last.FetchedAt.After(now) {
				r.FetchedAt = last.FetchedAt
			}
		}
		if r.Branch == "" {
			r.AskedAt = time.Time{}
		}
		data, err := json.Marshal(r)
		if err != nil {
			return err
		}

		return update.ReplaceFile(path, data, 0o600, nil)
	})
}

func storedFetchRecord(path string) (r fetchRecord, ok bool) {
	data, err := os.ReadFile(path)
	if err != nil || json.Unmarshal(data, &r) != nil {
		return fetchRecord{}, false
	}

	return r, true
}

func removeFetchRecord(configDir, slug string) {
	path, err := fetchRecordPath(configDir, slug)
	if err != nil {
		return
	}
	remove := func() error { return os.Remove(path) }
	if lockFetchRecord(path, remove) != nil {
		// A lock that fails must not keep an old record.
		_ = remove()
	}
}

// readFetchRecord is the record of the last good fetch of a project. ok is
// false when no record of this folder and origin can be read.
func readFetchRecord(configDir, slug, dir, origin string) (r fetchRecord, ok bool) {
	path, err := fetchRecordPath(configDir, slug)
	if err != nil {
		return fetchRecord{}, false
	}
	r, ok = storedFetchRecord(path)
	if !ok || r.Dir != filepath.Clean(dir) || r.OriginURL != origin || r.FetchedAt.IsZero() {
		return fetchRecord{}, false
	}

	return r, true
}

type fetchObserverKey struct{}

// observeFetch tells the observer of ctx, if any, how the fetch of branch
// ended. The observer must not block, because the caller holds worktreeMu.
func observeFetch(ctx context.Context, branch string, ok bool) {
	if f, found := ctx.Value(fetchObserverKey{}).(func(string, bool)); found {
		f(branch, ok)
	}
}

// unattendedKey marks a ctx whose git calls have nobody to answer a question.
type unattendedKey struct{}

// repositoryWatch fetches the default branch of each project, and says when a
// change to its repository file waits for the owner. It never applies one. A
// nil watch does nothing, and so does one that is not open. Its goroutines have
// their own wait group, so a slow origin delays no worker and no shutdown.
type repositoryWatch struct {
	log       *slog.Logger
	rulesPath string
	set       func() *rules.Set
	// slots bounds the fetches that run at once.
	slots chan struct{}

	mu     sync.Mutex
	ctx    context.Context
	cancel context.CancelFunc
	wg     sync.WaitGroup
	// told holds, for each project with a change that waits, the confirmed and
	// pending blobs that the log named last.
	told map[string][2]string

	// reportMu keeps an older state from replacing a newer one in told.
	reportMu sync.Mutex
}

func newRepositoryWatch(log *slog.Logger, rulesPath string, set func() *rules.Set) *repositoryWatch {
	return &repositoryWatch{log: log, rulesPath: rulesPath, set: set, slots: make(chan struct{}, stateReaders), told: map[string][2]string{}}
}

func (w *repositoryWatch) open(ctx context.Context) {
	if w == nil {
		return
	}
	w.mu.Lock()
	defer w.mu.Unlock()
	w.ctx, w.cancel = context.WithCancel(context.WithValue(ctx, unattendedKey{}, true))
}

// close ends each fetch and waits for it.
func (w *repositoryWatch) close() {
	if w == nil {
		return
	}
	w.mu.Lock()
	if w.cancel != nil {
		w.cancel()
	}
	w.mu.Unlock()
	w.wg.Wait()
}

// spawn runs f on its own goroutine while the watch is open. close cancels
// under mu, so no Add follows its Wait.
func (w *repositoryWatch) spawn(f func(ctx context.Context)) {
	if w == nil {
		return
	}
	w.mu.Lock()
	defer w.mu.Unlock()
	ctx := w.ctx
	if ctx == nil || ctx.Err() != nil {
		return
	}
	w.wg.Add(1)
	go func() {
		defer w.wg.Done()
		f(ctx)
	}()
}

// fetchAll fetches each project of set and returns at once.
func (w *repositoryWatch) fetchAll(set *rules.Set) {
	if w == nil {
		return
	}
	for _, slug := range set.Projects() {
		dir := set.Dir(slug)
		if dir == "" {
			continue
		}
		w.spawn(func(ctx context.Context) {
			select {
			case w.slots <- struct{}{}:
			case <-ctx.Done():
				return
			}
			defer func() { <-w.slots }()
			w.fetch(ctx, slug, dir)
			w.report(ctx, slug)
		})
	}
}

func (w *repositoryWatch) fetch(ctx context.Context, slug, dir string) {
	configDir, err := config.Dir()
	if err != nil {
		return
	}
	fetchCtx, cancel := context.WithTimeout(ctx, fetchTimeout)
	defer cancel()
	got, found, err := fetchOriginDefault(fetchCtx, dir, func(origin string) string {
		r, _ := readFetchRecord(configDir, slug, dir, origin)

		return r.Branch
	})
	switch {
	case ctx.Err() != nil:
		// The watch closed, so the failure says nothing about origin.
	case err != nil:
		// Info, so an offline start leaves the last error of the status alone.
		w.log.Info("repository_fetch_failed", "project", slug, "error", err.Error())
	case found:
		r := fetchRecord{Dir: dir, OriginURL: got.origin, FetchedAt: time.Now(), AskedAt: got.asked}
		if got.reported {
			r.Branch = got.branch
		}
		w.record(configDir, slug, r, nil)
	}
}

// record writes r, as writeLastFetchIf does.
func (w *repositoryWatch) record(configDir, slug string, r fetchRecord, accept func(string) bool) {
	if err := writeLastFetchIf(configDir, slug, r, accept); err != nil {
		w.log.Info("repository_fetch_not_recorded", "project", slug, "error", err.Error())
	}
}

// observe returns a ctx that tells the watch about the fetch of a new worktree
// of the project.
func (w *repositoryWatch) observe(ctx context.Context, slug, dir string) context.Context {
	if w == nil {
		return ctx
	}

	started := time.Now()

	return context.WithValue(ctx, fetchObserverKey{}, func(branch string, ok bool) {
		w.worktreeFetched(slug, dir, branch, ok, started)
	})
}

// worktreeFetched takes the fetch that a new worktree ran. It records the time
// of a good one only when the state reads the branch it brought. That branch is
// a local choice, so the record keeps its own.
func (w *repositoryWatch) worktreeFetched(slug, dir, branch string, ok bool, started time.Time) {
	at := time.Now()
	w.spawn(func(ctx context.Context) {
		if ok {
			w.recordWorktreeFetch(ctx, slug, dir, branch, started, at)
		}
		w.report(ctx, slug)
	})
}

func (w *repositoryWatch) recordWorktreeFetch(ctx context.Context, slug, dir, branch string, started, at time.Time) {
	configDir, err := config.Dir()
	if err != nil {
		return
	}
	ctx, cancel := context.WithTimeout(ctx, checkStateTimeout)
	defer cancel()
	origin, found, err := repositoryOrigin(ctx, dir)
	if err != nil || !found {
		return
	}
	head := recordedDefaultBranch(ctx, dir)
	confirmed, _ := repoentries.Read(configDir, slug)
	w.record(configDir, slug, fetchRecord{Dir: dir, OriginURL: origin, FetchedAt: at, AskedAt: started}, func(last string) bool {
		return stateBranch(last, head, confirmed.Branch) == branch
	})
}

// report logs a change that waits, once until the confirmed or the pending blob
// changes, or until nothing waits. A confirmed copy that fails its check can
// also have one. The level is Info, because nothing failed.
func (w *repositoryWatch) report(ctx context.Context, slug string) {
	configDir, err := config.Dir()
	if err != nil {
		return
	}
	var state repositoryState
	// It runs after the unlock, because it can reach origin.
	parent := ctx
	defer func() { w.bringBlob(parent, w.set().Dir(slug), state) }()
	w.reportMu.Lock()
	defer w.reportMu.Unlock()
	ctx, cancel := context.WithTimeout(ctx, checkStateTimeout)
	defer cancel()
	state = repositoryStateOf(ctx, w.set(), configDir, slug)
	// An unreadable ref says nothing about what waits.
	if state.compared == repositoryUnreadable {
		return
	}
	blobs := [2]string{state.ConfirmedBlob, state.PendingBlob}
	w.mu.Lock()
	last, told := w.told[slug]
	if state.compared == repositoryPending {
		w.told[slug] = blobs
	} else {
		delete(w.told, slug)
	}
	w.mu.Unlock()
	if state.compared != repositoryPending || told && last == blobs {
		return
	}
	w.log.Info("repository_entries_pending", "project", slug, "branch", state.Branch,
		"confirmed_blob", state.ConfirmedBlob, "pending_blob", state.PendingBlob,
		"message", fmt.Sprintf("A change to %s waits for the owner. The bridge does not apply it. Run `%s` to confirm it.",
			repoentries.FilePath, confirmCommand(slug, w.rulesPath)))
}

// bringBlob makes git hold the blob of a change that waits. The heartbeat
// shows that blob and fetches nothing, and a partial clone lacks it.
func (w *repositoryWatch) bringBlob(ctx context.Context, dir string, state repositoryState) {
	if state.compared != repositoryPending || state.file.kind != "blob" {
		return
	}
	ctx, cancel := context.WithTimeout(ctx, fetchTimeout)
	defer cancel()
	// A failure shows in the diff of the heartbeat.
	_, _ = readGit(ctx, dir, nil, "cat-file", "-s", state.file.id)
}
