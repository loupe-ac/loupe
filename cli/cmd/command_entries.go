package cmd

import (
	"bytes"
	"context"
	"log/slog"
	"net/url"
	"os/exec"
	"regexp"
	"slices"
	"strings"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/api"
	"github.com/loupe-ac/loupe/cli/internal/rules"
)

// maxTimeoutText is the longest timeout text the server takes.
const maxTimeoutText = 20

// worktreeTimeout bounds the git calls of one heartbeat, all projects together.
const worktreeTimeout = 5 * time.Second

// reportableCommandEntries drops the entries of a project with no id, because
// the server would read their rows as shared.
func reportableCommandEntries(set *rules.Set) []rules.CommandEntry {
	return slices.DeleteFunc(set.CommandEntries(), func(c rules.CommandEntry) bool {
		return c.Slug != "" && set.ProjectID(c.Slug) == ""
	})
}

// commandEntryReports lists the command entries of the set for the heartbeat,
// the shared ones first, at most api.MaxCommandEntries of them. It is never
// nil, so an empty list clears the rows the server holds.
func commandEntryReports(set *rules.Set) []api.CommandEntryReport {
	entries := reportableCommandEntries(set)
	out := make([]api.CommandEntryReport, 0, min(len(entries), api.MaxCommandEntries))
	for _, c := range entries[:min(len(entries), api.MaxCommandEntries)] {
		params := make([]api.CommandParamReport, 0, len(c.Entry.Params))
		for _, name := range sortedParamNames(c.Entry.Params) {
			p := c.Entry.Params[name]
			params = append(params, api.CommandParamReport{Name: name, Pattern: p.Pattern, Description: p.Description})
		}
		timeout := c.Entry.Timeout
		if timeout == "" {
			timeout = strings.TrimSuffix(rules.DefaultCommandTimeout.String(), "0s")
		}
		// A rule file can write a duration at a length that makes the server
		// refuse the whole heartbeat.
		if d, err := time.ParseDuration(timeout); err == nil && len(timeout) > maxTimeoutText {
			timeout = d.String()
		}
		var except []string
		for _, slug := range c.Except {
			if id := set.ProjectID(slug); id != "" {
				except = append(except, id)
			}
		}
		projectID := ""
		if c.Slug != "" {
			projectID = set.ProjectID(c.Slug)
		}
		out = append(out, api.CommandEntryReport{Name: c.Name, Description: c.Entry.Description, Params: params, Run: c.Entry.Run, Timeout: timeout, ProjectID: projectID, ExceptProjects: except})
	}

	return out
}

// warnCommandEntriesCut names the command entries that the heartbeat cannot
// carry. It runs when a set loads, so no heartbeat repeats the line.
func warnCommandEntriesCut(log *slog.Logger, set *rules.Set) {
	entries := reportableCommandEntries(set)
	if len(entries) <= api.MaxCommandEntries {
		return
	}
	var dropped []string
	for _, c := range entries[api.MaxCommandEntries:] {
		name := c.Name
		if c.Slug != "" {
			name = c.Slug + "/" + name
		}
		dropped = append(dropped, name)
	}
	log.Warn("command_entries_cut", "limit", api.MaxCommandEntries, "dropped", dropped,
		"message", "Loupe does not list these command entries, so it cannot offer to run them.")
}

func sortedParamNames(params map[string]rules.Param) []string {
	names := make([]string, 0, len(params))
	for name := range params {
		names = append(names, name)
	}
	slices.Sort(names)

	return names
}

// worktreeReports reads `git worktree list` in the folder of each followed
// project. It returns nil when any call fails, so the heartbeat keeps the rows
// the server holds. A set with no project returns nil too.
func worktreeReports(ctx context.Context, set *rules.Set) []api.WorktreeReport {
	slugs := set.Projects()
	if len(slugs) == 0 {
		return nil
	}
	ctx, cancel := context.WithTimeout(ctx, worktreeTimeout)
	defer cancel()
	out := []api.WorktreeReport{}
	for _, slug := range slugs {
		var stdout bytes.Buffer
		cmd := exec.CommandContext(ctx, "git", "-C", set.Dir(slug), "worktree", "list", "--porcelain")
		cmd.Stdout = &stdout
		if cmd.Run() != nil {
			return nil
		}
		id := set.ProjectID(slug)
		for _, w := range parseWorktrees(stdout.String()) {
			if len(w.Branch) > 255 || len(w.Path) > 4096 {
				continue
			}
			out = append(out, api.WorktreeReport{ProjectID: id, Branch: w.Branch, Path: w.Path})
		}
	}

	return out[:min(len(out), api.MaxWorktrees)]
}

// maxRemoteURL is the longest remote the server stores.
const maxRemoteURL = 2048

// repositoryReports reads the origin remote in the folder of each followed
// project. A folder with no readable remote still goes out, with its path and
// an empty remote, because the path says the project is linked.
func repositoryReports(ctx context.Context, set *rules.Set) []api.RepositoryReport {
	slugs := set.Projects()
	if len(slugs) == 0 {
		return nil
	}
	ctx, cancel := context.WithTimeout(ctx, worktreeTimeout)
	defer cancel()
	out := make([]api.RepositoryReport, 0, min(len(slugs), api.MaxRepositories))
	for _, slug := range slugs[:min(len(slugs), api.MaxRepositories)] {
		dir, id := set.Dir(slug), set.ProjectID(slug)
		if id == "" || len(dir) > 4096 {
			continue
		}
		remote := originRemote(ctx, dir)
		out = append(out, api.RepositoryReport{ProjectID: id, Path: dir, RemoteURL: remote})
	}

	return out
}

// originRemote is the origin remote of the repository in dir, without
// credentials, and "" when git has none to give.
func originRemote(ctx context.Context, dir string) string {
	var stdout bytes.Buffer
	cmd := exec.CommandContext(ctx, "git", "-C", dir, "remote", "get-url", "origin")
	cmd.Stdout = &stdout
	if cmd.Run() != nil {
		return ""
	}

	return withoutCredentials(strings.TrimSpace(stdout.String()))
}

// withoutCredentials drops the user and password of a URL remote, which a
// person may have written into it. An scp-style remote holds none, and a value
// over the server's limit gives "".
func withoutCredentials(remote string) string {
	if len(remote) > maxRemoteURL {
		return ""
	}
	u, err := url.Parse(remote)
	if err != nil {
		return redactURLs(remote)
	}
	if u.User != nil {
		u.User = nil

		return u.String()
	}

	return remote
}

var urlUser = regexp.MustCompile(`([a-zA-Z][a-zA-Z0-9+.-]*://)[^/\s'"]*@`)

// redactURLs drops the user and password of every URL in text.
func redactURLs(text string) string {
	return urlUser.ReplaceAllString(text, "$1")
}

// listWorktrees reads `git worktree list --porcelain` in dir. It reads git
// fresh at each call, so a worktree made a moment ago counts.
func listWorktrees(ctx context.Context, dir string) ([]worktree, error) {
	ctx, cancel := context.WithTimeout(ctx, worktreeTimeout)
	defer cancel()
	var stdout bytes.Buffer
	cmd := exec.CommandContext(ctx, "git", "-C", dir, "worktree", "list", "--porcelain")
	cmd.Stdout = &stdout
	if err := cmd.Run(); err != nil {
		return nil, err
	}

	return parseWorktrees(stdout.String()), nil
}

// worktreeDir is the folder where branch is checked out in the project at
// projectDir, and false when no folder holds it or git fails.
func (r *router) worktreeDir(ctx context.Context, projectDir, branch string) (string, bool) {
	list := r.worktrees
	if list == nil {
		list = listWorktrees
	}
	found, err := list(ctx, projectDir)
	if err != nil {
		r.log.Warn("worktree_list_failed", "dir", projectDir, "error", err.Error())

		return "", false
	}
	for _, w := range found {
		if w.Branch == branch {
			return w.Path, true
		}
	}

	return "", false
}

// worktree is one entry of `git worktree list --porcelain` that has a branch.
type worktree struct{ Branch, Path string }

// parseWorktrees reads the porcelain output. It skips a detached or bare
// entry, which has no branch.
func parseWorktrees(text string) []worktree {
	var out []worktree
	var path, branch string
	flush := func() {
		if path != "" && branch != "" {
			out = append(out, worktree{Branch: branch, Path: path})
		}
		path, branch = "", ""
	}
	for line := range strings.SplitSeq(text, "\n") {
		line = strings.TrimRight(line, "\r")
		switch {
		case line == "":
			flush()
		case strings.HasPrefix(line, "worktree "):
			flush()
			path = strings.TrimPrefix(line, "worktree ")
		case strings.HasPrefix(line, "branch "):
			branch = strings.TrimPrefix(strings.TrimPrefix(line, "branch "), "refs/heads/")
		}
	}
	flush()

	return out
}
