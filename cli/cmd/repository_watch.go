package cmd

import (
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
}

// fetchOriginDefault asks origin for its default branch, fetches that branch
// and records it as the default one, which the state check reads. found is
// false for a folder with no git or no origin. The caller bounds ctx.
func fetchOriginDefault(ctx context.Context, dir string) (out originFetch, found bool, err error) {
	out.origin, found, err = repositoryOrigin(ctx, dir)
	if err != nil || !found {
		return out, found, err
	}
	if out.branch, err = originDefaultBranch(ctx, dir); err != nil {
		return out, true, err
	}
	err = retryRefLock(func() error {
		_, err := readGit(ctx, dir, nil, "fetch", "--no-tags", "--no-recurse-submodules", "origin", branchRefspec(out.branch))

		return err
	})
	if err != nil {
		return out, true, fmt.Errorf("could not fetch %s from origin: %w", out.branch, err)
	}
	if _, err := readGit(ctx, dir, nil, "remote", "set-head", "origin", out.branch); err != nil {
		return out, true, fmt.Errorf("could not record %s as the default branch of origin: %w", out.branch, err)
	}

	return out, true, nil
}

// fetchRecordFolder holds the last good fetch of each project, in the config
// folder. `loupe bridge check` reads it, because it fetches nothing.
const fetchRecordFolder = "repository-fetches"

// fetchRecord counts only for the folder and the origin that it names.
type fetchRecord struct {
	Dir       string    `json:"dir"`
	OriginURL string    `json:"originUrl"`
	FetchedAt time.Time `json:"fetchedAt"`
}

func fetchRecordPath(configDir, slug string) (string, error) {
	if !event.SlugPattern.MatchString(slug) {
		return "", fmt.Errorf("%q is not a project slug", slug)
	}

	return filepath.Join(configDir, fetchRecordFolder, slug+".json"), nil
}

func writeLastFetch(configDir, slug, dir, origin string, at time.Time) error {
	path, err := fetchRecordPath(configDir, slug)
	if err != nil {
		return err
	}
	data, err := json.Marshal(fetchRecord{Dir: filepath.Clean(dir), OriginURL: origin, FetchedAt: at.UTC().Truncate(time.Second)})
	if err != nil {
		return err
	}
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return err
	}

	return update.ReplaceFile(path, data, 0o600, nil)
}

// lastFetch is the time of the last good fetch of a project, and nil when no
// record of this folder and origin can be read.
func lastFetch(configDir, slug, dir, origin string) *time.Time {
	path, err := fetchRecordPath(configDir, slug)
	if err != nil {
		return nil
	}
	data, err := os.ReadFile(path)
	if err != nil {
		return nil
	}
	var r fetchRecord
	if json.Unmarshal(data, &r) != nil || r.Dir != filepath.Clean(dir) || r.OriginURL != origin || r.FetchedAt.IsZero() {
		return nil
	}

	return &r.FetchedAt
}

type fetchObserverKey struct{}

// observeFetch tells the observer of ctx, if any, how the fetch of branch
// ended. The observer must not block, because the caller holds worktreeMu.
func observeFetch(ctx context.Context, branch string, ok bool) {
	if f, found := ctx.Value(fetchObserverKey{}).(func(string, bool)); found {
		f(branch, ok)
	}
}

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
	// told holds each project and pending blob that the log already names.
	told map[[2]string]bool
}

func newRepositoryWatch(log *slog.Logger, rulesPath string, set func() *rules.Set) *repositoryWatch {
	return &repositoryWatch{log: log, rulesPath: rulesPath, set: set, slots: make(chan struct{}, stateReaders), told: map[[2]string]bool{}}
}

func (w *repositoryWatch) open(ctx context.Context) {
	if w == nil {
		return
	}
	w.mu.Lock()
	defer w.mu.Unlock()
	w.ctx, w.cancel = context.WithCancel(ctx)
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
	fetchCtx, cancel := context.WithTimeout(ctx, fetchTimeout)
	defer cancel()
	got, found, err := fetchOriginDefault(fetchCtx, dir)
	switch {
	case ctx.Err() != nil:
		// The watch closed, so the failure says nothing about origin.
	case err != nil:
		// Info, so an offline start leaves the last error of the status alone.
		w.log.Info("repository_fetch_failed", "project", slug, "error", err.Error())
	case found:
		w.record(slug, dir, got.origin, time.Now())
	}
}

func (w *repositoryWatch) record(slug, dir, origin string, at time.Time) {
	configDir, err := config.Dir()
	if err == nil {
		err = writeLastFetch(configDir, slug, dir, origin, at)
	}
	if err != nil {
		w.log.Info("repository_fetch_not_recorded", "project", slug, "error", err.Error())
	}
}

// observe returns a ctx that tells the watch about the fetch of a new worktree
// of the project.
func (w *repositoryWatch) observe(ctx context.Context, slug, dir string) context.Context {
	if w == nil {
		return ctx
	}

	return context.WithValue(ctx, fetchObserverKey{}, func(branch string, ok bool) {
		w.worktreeFetched(slug, dir, branch, ok)
	})
}

// worktreeFetched takes the fetch that a new worktree ran. It records a good
// one only when the state reads the branch it brought, which is the one that
// git records as the default of origin.
func (w *repositoryWatch) worktreeFetched(slug, dir, branch string, ok bool) {
	at := time.Now()
	w.spawn(func(ctx context.Context) {
		if ok {
			readCtx, cancel := context.WithTimeout(ctx, checkStateTimeout)
			defer cancel()
			if recordedDefaultBranch(readCtx, dir) == branch {
				if origin, found, err := repositoryOrigin(readCtx, dir); err == nil && found {
					w.record(slug, dir, origin, at)
				}
			}
		}
		w.report(ctx, slug)
	})
}

// report logs a pending change once for each project and blob. The level is
// Info, because nothing failed, and `loupe bridge status` lists the project.
func (w *repositoryWatch) report(ctx context.Context, slug string) {
	configDir, err := config.Dir()
	if err != nil {
		return
	}
	ctx, cancel := context.WithTimeout(ctx, checkStateTimeout)
	defer cancel()
	state := repositoryStateOf(ctx, w.set(), configDir, slug)
	if state.State != repositoryPending {
		return
	}
	key := [2]string{slug, state.PendingBlob}
	w.mu.Lock()
	told := w.told[key]
	w.told[key] = true
	w.mu.Unlock()
	if told {
		return
	}
	w.log.Info("repository_entries_pending", "project", slug, "branch", state.Branch,
		"confirmed_blob", state.ConfirmedBlob, "pending_blob", state.PendingBlob,
		"message", fmt.Sprintf("A change to %s waits for the owner. The bridge does not apply it. Run `%s` to confirm it.",
			repoentries.FilePath, confirmCommand(slug, w.rulesPath)))
}
