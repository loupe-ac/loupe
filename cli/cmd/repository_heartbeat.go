package cmd

import (
	"context"
	"encoding/json"
	"errors"
	"io/fs"
	"strings"
	"unicode/utf8"

	"github.com/loupe-ac/loupe/cli/internal/api"
	"github.com/loupe-ac/loupe/cli/internal/config"
	"github.com/loupe-ac/loupe/cli/internal/rules"
)

const (
	// maxDiffBytes is the longest diff of one heartbeat row.
	maxDiffBytes = 16 << 10
	// maxDiffTotal bounds the diffs of one heartbeat together, as JSON writes
	// them. The nginx of Loupe refuses a body over 8 MB (PHP takes 16 MB), and
	// a proxy in front can allow less. This does not bound the other lists.
	maxDiffTotal = 512 << 10
)

// repositoryEntryReports lists the state of the repository file of each
// followed project, in slug order. It runs local git alone, within one time
// budget. It returns nil when it cannot find the config folder, which sends no
// list.
func repositoryEntryReports(ctx context.Context, set *rules.Set, rulesPath string) []api.RepositoryEntryReport {
	configDir, err := config.Dir()
	if err != nil {
		return nil
	}
	var slugs []string
	for _, slug := range set.Projects() {
		if set.ProjectID(slug) != "" && len(slugs) < api.MaxRepositoryEntries {
			slugs = append(slugs, slug)
		}
	}
	// An older git can fetch a missing object although localOnly forbids it, so
	// ssh must have nobody to ask.
	ctx, cancel := context.WithTimeout(context.WithValue(ctx, unattendedKey{}, true), worktreeTimeout)
	defer cancel()
	rows := make([]api.RepositoryEntryReport, len(slugs))
	inParallel(len(slugs), func(i int) {
		rows[i] = repositoryEntryRow(ctx, set, configDir, slugs[i])
	})
	boundDiffs(rows, func(i int) string {
		return "This heartbeat has no room for the diff. Run `" + confirmCommand(slugs[i], rulesPath) + "` to read it."
	})

	return rows
}

func repositoryEntryRow(ctx context.Context, set *rules.Set, configDir, slug string) api.RepositoryEntryReport {
	state := repositoryStateOf(ctx, set, configDir, slug)
	row := api.RepositoryEntryReport{ProjectID: set.ProjectID(slug), State: state.State, Branch: state.Branch, ConfirmedBlob: state.ConfirmedBlob}
	switch state.compared {
	case repositoryUnreadable:
		row.State = repositoryUnreadable
	case repositoryPending:
		// A change waits also behind a copy that fails its check.
		diff, whole, err := pendingDiff(ctx, slug, set.Dir(slug), state)
		if err != nil {
			row.State = repositoryUnreadable

			return row
		}
		row.State, row.PendingBlob = repositoryPending, state.PendingBlob
		var cut bool
		row.Diff, cut = cutDiff(diff)
		row.DiffTruncated = cut || !whole
	}

	return row
}

// pendingDiff is the text that `loupe bridge entries confirm` shows for the
// change of state. whole is false for a change that cannot show, and the text
// then says why. An error means that git did not answer in time, so the text
// says nothing about the change.
func pendingDiff(ctx context.Context, slug, dir string, state repositoryState) (diff string, whole bool, err error) {
	read := originFile{origin: state.origin, branch: state.Branch}
	cannot := func(err error) (string, bool, error) {
		if ctx.Err() != nil {
			return "", false, ctx.Err()
		}

		return printable(err.Error()), false, nil
	}
	if state.file.id != "" {
		if read.text, err = repositoryText(ctx, dir, state.Branch, state.file, localOnly); err != nil {
			return cannot(err)
		}
		read.blob = state.file.id
	}
	diff, err = entriesDiff(slug, read, state.record, !errors.Is(state.recordErr, fs.ErrNotExist), state.recordErr)
	if err != nil {
		return cannot(err)
	}

	return diff, true, nil
}

// cutDiff cuts text to maxDiffBytes, after its last whole line, or else after
// its last whole rune.
func cutDiff(text string) (string, bool) {
	if len(text) <= maxDiffBytes {
		return text, false
	}
	if end := strings.LastIndexByte(text[:maxDiffBytes], '\n'); end >= 0 {
		return text[:end+1], true
	}
	end := maxDiffBytes
	for end > 0 && !utf8.RuneStart(text[end]) {
		end--
	}

	return text[:end], true
}

// boundDiffs replaces each diff past maxDiffTotal with the text of without,
// and marks it as cut.
func boundDiffs(rows []api.RepositoryEntryReport, without func(i int) string) {
	total := 0
	for i := range rows {
		if rows[i].Diff == "" {
			continue
		}
		// The length that counts is the one on the wire, where one byte can
		// take six.
		body, err := json.Marshal(rows[i].Diff)
		if err == nil && total+len(body) <= maxDiffTotal {
			total += len(body)

			continue
		}
		rows[i].Diff, rows[i].DiffTruncated = without(i), true
	}
}
