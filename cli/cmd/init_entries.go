package cmd

import (
	"context"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"

	"github.com/loupe-ac/loupe/cli/internal/config"
	"github.com/loupe-ac/loupe/cli/internal/initview"
	"github.com/loupe-ac/loupe/cli/internal/repoentries"
	"github.com/loupe-ac/loupe/cli/internal/rules"
	"github.com/spf13/cobra"
)

const entriesStep = "Entries"

// initEntriesLeft is what the entries step leaves behind.
type initEntriesLeft struct {
	// changed says that the store changed, so a running bridge has to reload.
	changed bool
	// action is the line the owner owes, and is empty with none.
	action string
	// unconfirmable says that no yes could confirm the entries.
	unconfirmable bool
}

// initEntries runs the confirm flow of `loupe bridge entries confirm` for the
// project with the key slug in the rule file at path. It never stops init.
func initEntries(cmd *cobra.Command, path, slug string) initEntriesLeft {
	out := cmd.OutOrStdout()
	command := "Run `" + confirmCommand(slug, path) + "` "
	// failed takes an error that can hold what origin or the file wrote.
	failed := func(err error, why string) initEntriesLeft {
		step(out, entriesStep, "failed", escapedLine(err.Error()))

		return initEntriesLeft{action: escapedLine(command + "to confirm the entries, because " + why + ". The Entries step above says why."), unconfirmable: true}
	}

	dirs, err := ruleProjectDirs(path)
	if err != nil {
		// The confirm command would fail on the same file, and the account step
		// puts the file in What remains.
		step(out, entriesStep, "failed", escapedLine(err.Error()))

		return initEntriesLeft{}
	}
	configDir, err := config.Dir()
	if err != nil {
		return failed(err, "init confirmed nothing")
	}

	// The preview must show each byte that a yes confirms. The view shortens
	// home paths, so the preview goes under it.
	var preview io.Writer = out
	if w, ok := out.(*initview.Writer); ok {
		preview = w.Unwrap()
	}
	c := &entriesConfirm{
		rulesPath: path, configDir: configDir, dirs: dirs, via: repoentries.ViaInit,
		canAsk: isTerminal(cmd.InOrStdin()) && showsToPerson(preview), keepOriginHead: true,
		stdin: cmd.InOrStdin(), in: lineReader(cmd.InOrStdin()), out: preview,
	}
	result, detail, err := c.project(cmd.Context(), slug)

	waits := func(reason, because string) initEntriesLeft {
		step(out, entriesStep, "skipped", reason)

		return initEntriesLeft{action: escapedLine(command + "to confirm the change to " + repoentries.FilePath + ", because " + because + ".")}
	}
	switch result {
	case entriesStored:
		step(out, entriesStep, "done", "stored the confirmed "+repoentries.FilePath)
	case entriesRemoved:
		step(out, entriesStep, "done", "removed the confirmed copy")
	case entriesNothing:
		stepSet(out, entriesStep, escapedLine(detail))
	case entriesUnchanged:
		stepSet(out, entriesStep, escapedLine("the confirmed copy is "+detail))
	case entriesNoTerminal:
		return waits("no terminal can answer, so nothing is confirmed", "init has no terminal to ask you")
	case entriesDeclined:
		return waits("you did not say yes, so nothing is confirmed", "you did not say yes")
	case entriesFetchFailed:
		if !signOfRepositoryFile(cmd.Context(), configDir, slug, dirs[slug]) {
			step(out, entriesStep, "skipped", escapedLine(err.Error()))

			return initEntriesLeft{}
		}

		return failed(err, "init could not fetch "+repoentries.FilePath)
	default:
		return failed(err, "init confirmed nothing")
	}

	return initEntriesLeft{changed: result.wrote()}
}

// signOfRepositoryFile reports whether the project has a confirmed copy, or a
// repository file on its last fetched ref. It makes no network call.
func signOfRepositoryFile(ctx context.Context, configDir, slug, dir string) bool {
	record, err := repoentries.Read(configDir, slug)
	if !errors.Is(err, fs.ErrNotExist) {
		return true
	}
	ctx, cancel := context.WithTimeout(ctx, checkStateTimeout)
	defer cancel()

	return compareWithRef(ctx, configDir, slug, dir, record, false).PendingBlob != ""
}

// droppedCopyAction is the line the owner owes when the running bridge drops
// the confirmed copy of slug, and is empty when it does not. A bridge checks
// the copy with its own flags, which init does not know.
func droppedCopyAction(path, slug string) string {
	sock, err := socketPath(path)
	if err != nil || !initBridgeRuns(path) {
		return ""
	}
	// The account step reports a rule file that does not load.
	problems, err := droppedCopies(sock, path, true)
	reason, dropped := problems[slug]
	if err != nil || !dropped {
		return ""
	}

	return escapedLine(fmt.Sprintf("Fix %s or the flags of the running bridge. The running bridge runs no entry of %s for project %s, because %s. It checks the file with its own --permission-mode and --model flags.", path, repoentries.FilePath, slug, reason))
}

func ruleProjectDirs(path string) (map[string]string, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}

	return rules.ProjectDirs(data)
}
