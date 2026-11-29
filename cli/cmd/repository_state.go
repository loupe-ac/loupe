package cmd

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"slices"
	"strings"
	"sync"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/config"
	"github.com/loupe-ac/loupe/cli/internal/repoentries"
	"github.com/loupe-ac/loupe/cli/internal/rules"
)

// The states of the repository entries of one project.
const (
	repositoryNone       = "none"
	repositoryConfirmed  = "confirmed"
	repositoryPending    = "pending"
	repositoryInvalid    = "invalid"
	repositoryUnreadable = "unreadable"
)

const (
	// checkStateTimeout bounds the git calls of one `loupe bridge check`.
	checkStateTimeout = 15 * time.Second
	// statusStateTimeout bounds the git calls of one status answer, all
	// projects together. It stays well under requestTimeout.
	statusStateTimeout = 2 * time.Second
	// stateReaders is how many projects git reads at once.
	stateReaders = 8
)

// repositoryState says how the repository file of a project compares with the
// copy the owner confirmed.
type repositoryState struct {
	Path          string `json:"path"`
	Branch        string `json:"branch"`
	ConfirmedBlob string `json:"confirmedBlob"`
	PendingBlob   string `json:"pendingBlob"`
	State         string `json:"state"`
	// Reason says why the state is invalid or unreadable.
	Reason string `json:"reason,omitempty"`
	// LastFetchAt is the last good fetch of the project that left a record.
	LastFetchAt *time.Time `json:"lastFetchAt,omitempty"`
	// compared is the State that the comparison with the ref gave, which an
	// invalid confirmed copy does not replace.
	compared string
	// The rest is what the comparison read, so that a diff of a pending change
	// shows the same copy and the same blob. file is the entry on the ref.
	record    repoentries.Record
	recordErr error
	origin    string
	file      treeEntry
}

// needsOwner reports whether a person has something to do.
func (s repositoryState) needsOwner() bool {
	return s.State == repositoryPending || s.State == repositoryInvalid || s.State == repositoryUnreadable
}

// readGit runs git in dir and returns its standard output as it is. It never
// reads a replaced object, so a blob id always names the bytes it returns.
func readGit(ctx context.Context, dir string, env []string, args ...string) ([]byte, error) {
	cmd := exec.CommandContext(ctx, "git", args...)
	cmd.Dir = dir
	cmd.Env = slices.Concat(os.Environ(), []string{"GIT_TERMINAL_PROMPT=0", "GIT_NO_REPLACE_OBJECTS=1"}, env)
	// A child of git, such as ssh, can hold the pipes open after the kill.
	cmd.WaitDelay = 500 * time.Millisecond
	if ctx.Value(unattendedKey{}) != nil {
		newSession(cmd)
	}
	var stdout, stderr bytes.Buffer
	cmd.Stdout, cmd.Stderr = &stdout, &stderr
	if err := cmd.Run(); err != nil {
		what := "git " + args[0]
		if ctx.Err() != nil {
			return nil, fmt.Errorf("%s did not answer in time: %w", what, ctx.Err())
		}
		if text := strings.TrimSpace(stderr.String()); text != "" {
			return nil, fmt.Errorf("%s failed: %w: %s", what, err, redactURLs(text))
		}

		return nil, fmt.Errorf("%s failed: %w", what, err)
	}

	return stdout.Bytes(), nil
}

// localOnly keeps git from fetching an object that a partial clone lacks. The
// state check sets it, because it makes no network call.
var localOnly = []string{"GIT_NO_LAZY_FETCH=1"}

// repositoryOrigin is the origin remote of the repository in dir, without
// credentials. found is false for a folder with no git or no origin.
func repositoryOrigin(ctx context.Context, dir string) (url string, found bool, err error) {
	if !isDir(dir) {
		return "", false, nil
	}
	if _, err := readGit(ctx, dir, nil, "config", "--get", "remote.origin.url"); err != nil {
		var exit *exec.ExitError
		if ctx.Err() == nil && errors.As(err, &exit) && exit.ExitCode() == 1 {
			return "", false, nil
		}

		return "", false, err
	}
	out, err := readGit(ctx, dir, nil, "remote", "get-url", "origin")
	if err != nil {
		return "", false, err
	}

	return withoutCredentials(strings.TrimSpace(string(out))), true, nil
}

// recordedDefaultBranch is the default branch of origin as git last recorded
// it, and "" when it records none. A clone records it, and a remote added by
// hand records nothing.
func recordedDefaultBranch(ctx context.Context, dir string) string {
	out, err := readGit(ctx, dir, nil, "symbolic-ref", "--quiet", "refs/remotes/origin/HEAD")
	if err != nil {
		return ""
	}
	branch, _ := strings.CutPrefix(strings.TrimSpace(string(out)), "refs/remotes/origin/")

	return branch
}

// treeEntry is the repository file in one commit. A zero value means that the
// commit has no such file.
type treeEntry struct {
	mode, kind, id string
}

// repositoryFileOn reads the entry of the repository file on the last fetched
// ref of branch. An error means that git cannot read the ref, which differs
// from a ref with no such file. env goes to git.
func repositoryFileOn(ctx context.Context, dir, branch string, env []string) (treeEntry, error) {
	// --full-tree reads the path from the root, also in a folder below it.
	out, err := readGit(ctx, dir, env, "ls-tree", "--full-tree", "refs/remotes/origin/"+branch, "--", repoentries.FilePath)
	if err != nil {
		return treeEntry{}, err
	}
	meta, _, _ := strings.Cut(string(out), "\t")
	fields := strings.Fields(meta)
	if len(fields) != 3 {
		return treeEntry{}, nil
	}

	return treeEntry{mode: fields[0], kind: fields[1], id: fields[2]}, nil
}

// repositoryStateOf compares the last fetched ref of a project with its
// confirmed copy. It makes no network call. A copy that fails its check in set
// is invalid, whatever the ref holds.
func repositoryStateOf(ctx context.Context, set *rules.Set, configDir, slug string) repositoryState {
	record, err := repoentries.Read(configDir, slug)
	hasCopy := !errors.Is(err, os.ErrNotExist)
	out := compareWithRef(ctx, configDir, slug, set.Dir(slug), record, hasCopy)
	out.compared = out.State
	out.record, out.recordErr = record, err
	if problem := set.RepositoryProblems()[slug]; problem != "" {
		out.State, out.Reason = repositoryInvalid, problem
	}

	return out
}

func compareWithRef(ctx context.Context, configDir, slug, dir string, record repoentries.Record, hasCopy bool) repositoryState {
	out := repositoryState{Path: repoentries.FilePath, Branch: record.Branch, ConfirmedBlob: record.BlobID, State: repositoryNone}
	unreadable := func(reason string) repositoryState {
		out.State, out.Reason = repositoryUnreadable, reason

		return out
	}
	origin, found, err := repositoryOrigin(ctx, dir)
	var fetched fetchRecord
	if origin != "" {
		var ok bool
		if fetched, ok = readFetchRecord(configDir, slug, dir, origin); ok {
			out.LastFetchAt = &fetched.FetchedAt
		}
	}
	switch {
	case err != nil:
		return unreadable(err.Error())
	case !found && !hasCopy:
		return out
	case !found:
		return unreadable("the folder " + dir + " has no git origin")
	}
	out.Branch = stateBranch(fetched.Branch, recordedDefaultBranch(ctx, dir), record.Branch)
	if out.Branch == "" {
		return unreadable("git records no default branch of origin; run `git remote set-head origin --auto` in " + dir)
	}
	file, err := repositoryFileOn(ctx, dir, out.Branch, localOnly)
	if err != nil {
		return unreadable(err.Error())
	}
	switch {
	case file.id != record.BlobID || hasCopy && record.OriginURL != origin:
		out.State, out.PendingBlob = repositoryPending, file.id
		out.origin, out.file = origin, file
	case hasCopy:
		out.State = repositoryConfirmed
	}

	return out
}

// repositoryStates reads the state of each project of set, within timeout for
// all of them together.
func repositoryStates(ctx context.Context, set *rules.Set, timeout time.Duration) map[string]repositoryState {
	configDir, err := config.Dir()
	if err != nil {
		return nil
	}
	ctx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()
	var mu sync.Mutex
	out := map[string]repositoryState{}
	slugs := set.Projects()
	inParallel(len(slugs), func(i int) {
		state := repositoryStateOf(ctx, set, configDir, slugs[i])
		mu.Lock()
		defer mu.Unlock()
		out[slugs[i]] = state
	})

	return out
}

// inParallel runs read for each index below n, at most stateReaders at once,
// and returns when all of them end.
func inParallel(n int, read func(i int)) {
	var wg sync.WaitGroup
	slots := make(chan struct{}, stateReaders)
	for i := range n {
		slots <- struct{}{}
		wg.Add(1)
		go func() {
			defer wg.Done()
			defer func() { <-slots }()
			read(i)
		}()
	}
	wg.Wait()
}

// confirmCommand is the command that confirms the repository entries of a
// project for the bridge that reads rulesPath.
func confirmCommand(slug, rulesPath string) string {
	command := "loupe bridge entries confirm --project " + slug
	if def, err := defaultRulesPath(); err == nil && rulesPath != "" && rulesPath != def {
		command += " --rules " + shellQuote(rulesPath)
	}

	return command
}

// repositoryLine says in one line what waits for a person.
func repositoryLine(slug, rulesPath string, s repositoryState) string {
	command := "`" + confirmCommand(slug, rulesPath) + "`"
	var line string
	switch s.State {
	case repositoryPending:
		line = fmt.Sprintf("%s: a change to %s on %s waits for %s", slug, s.Path, s.Branch, command)
	case repositoryInvalid:
		line = fmt.Sprintf("%s: the bridge runs no entry of %s, because the confirmed copy fails its check: %s", slug, s.Path, s.Reason)
	case repositoryUnreadable:
		line = fmt.Sprintf("%s: cannot read %s: %s", slug, s.Path, s.Reason)
	case repositoryNone:
		line = fmt.Sprintf("%s: %s holds no %s", slug, s.Branch, s.Path)
	default:
		line = fmt.Sprintf("%s: %s on %s is %s", slug, s.Path, s.Branch, s.State)
	}

	return escapedLine(line)
}
