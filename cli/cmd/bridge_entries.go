package cmd

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"maps"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/config"
	"github.com/loupe-ac/loupe/cli/internal/repoentries"
	"github.com/loupe-ac/loupe/cli/internal/rules"
	"github.com/spf13/cobra"
)

func newBridgeEntriesCmd() *cobra.Command {
	cmd := &cobra.Command{
		Use:   "entries",
		Short: "Manage the work entries that a repository commits",
	}
	cmd.AddCommand(newBridgeEntriesConfirmCmd())

	return cmd
}

func newBridgeEntriesConfirmCmd() *cobra.Command {
	var rulesPath, project string
	var yes bool

	cmd := &cobra.Command{
		Use:   "confirm",
		Short: "Show the work entries of a repository, and run them after a yes",
		Long: "A repository can commit work entries in " + repoentries.FilePath + ". The bridge runs " +
			"the copy that you confirmed with this command, and no other.\n\n" +
			"The command asks origin for its default branch, fetches that branch and reads the file " +
			"on it. It prints each entry and each change against the confirmed copy, and then asks " +
			"`Run these entries for <slug>?`. After a yes it stores the bytes that it showed, and " +
			"asks the running bridge to reload. A file that the branch no longer holds removes the " +
			"confirmed copy.\n\n" +
			"With no --project, it asks about each project of the rule file that has a change, one " +
			"at a time. With no terminal on stdin, it confirms nothing unless you pass --yes. It " +
			"also confirms nothing when the fetch fails or the file fails its check.\n\n" +
			"The command exits with status 1 when a project with a change is not confirmed.",
		Args: cobra.NoArgs,
		RunE: func(cmd *cobra.Command, _ []string) error {
			err := confirmEntries(cmd, rulesPath, project, yes)
			if err != nil {
				// The text can hold what origin or the file wrote.
				return errors.New(printable(err.Error()))
			}

			return nil
		},
	}
	cmd.Flags().StringVar(&rulesPath, "rules", "", "read rules from this `path`; empty uses rules.yaml in your config directory")
	cmd.Flags().StringVar(&project, "project", "", "confirm the entries of the project with this `slug` alone")
	cmd.Flags().BoolVar(&yes, "yes", false, "confirm without the question")

	return cmd
}

// entriesConfirm is one run of `loupe bridge entries confirm`.
type entriesConfirm struct {
	rulesPath, configDir string
	dirs                 map[string]string
	yes, canAsk          bool
	// in buffers stdin once, so no answer of a later question is lost.
	in  *bufio.Reader
	out io.Writer
}

func confirmEntries(cmd *cobra.Command, rulesPath, project string, yes bool) error {
	path, err := rulesPathOr(rulesPath)
	if err != nil {
		return err
	}
	if path, err = filepath.Abs(path); err != nil {
		return err
	}
	data, err := os.ReadFile(path)
	if err != nil {
		return fmt.Errorf("read rule file: %w", err)
	}
	dirs, err := rules.ProjectDirs(data)
	if err != nil {
		return fmt.Errorf("rule file %s: %w", path, err)
	}
	targets := slices.Sorted(maps.Keys(dirs))
	if project != "" {
		if _, ok := dirs[project]; !ok {
			return fmt.Errorf("rule file %s has no project %q; it maps %s", path, project, strings.Join(targets, ", "))
		}
		targets = []string{project}
	}
	configDir, err := config.Dir()
	if err != nil {
		return err
	}
	c := &entriesConfirm{
		rulesPath: path, configDir: configDir, dirs: dirs, yes: yes, canAsk: isTerminal(cmd.InOrStdin()),
		in: lineReader(cmd.InOrStdin()), out: cmd.OutOrStdout(),
	}

	var failed []error
	stored := false
	for _, slug := range targets {
		wrote, err := c.project(cmd.Context(), slug, project != "")
		stored = stored || wrote
		if err != nil {
			failed = append(failed, fmt.Errorf("%s: %w", slug, err))
		}
	}
	if stored {
		if err := reloadAfterConfirm(cmd, path); err != nil {
			failed = append(failed, err)
		}
	} else if project == "" && len(failed) == 0 {
		fmt.Fprintln(c.out, "Nothing is confirmed.")
	}

	return errors.Join(failed...)
}

// project confirms the entries of one project, and reports whether it changed
// the store. named says that the person asked for this project, so a project
// with nothing to confirm says why.
func (c *entriesConfirm) project(ctx context.Context, slug string, named bool) (bool, error) {
	record, readErr := repoentries.Read(c.configDir, slug)
	hasCopy := !errors.Is(readErr, fs.ErrNotExist)
	nothing := func(why string) (bool, error) {
		if named {
			fmt.Fprintln(c.out, escapedLine(slug+": nothing to confirm: "+why))
		}

		return false, nil
	}

	read, found, err := readOriginFile(ctx, c.dirs[slug])
	if err != nil {
		return false, err
	}
	if !found {
		if hasCopy {
			return false, fmt.Errorf("the folder %s has no git origin, and a copy is confirmed", c.dirs[slug])
		}

		return nothing(c.dirs[slug] + " has no git origin")
	}
	if read.blob == "" && !hasCopy {
		return nothing("origin/" + read.branch + " holds no " + repoentries.FilePath)
	}

	if err := c.check(slug, read); err != nil {
		return false, err
	}
	if hasCopy && readErr == nil && record.BlobID == read.blob && record.OriginURL == read.origin && record.Branch == read.branch {
		fmt.Fprintln(c.out, escapedLine(fmt.Sprintf("%s: nothing changed. The confirmed copy is the %s of origin/%s.", slug, repoentries.FilePath, read.branch)))

		return false, nil
	}
	if err := c.show(slug, read, record, hasCopy, readErr); err != nil {
		return false, err
	}
	if !c.yes {
		if !c.canAsk {
			return false, fmt.Errorf("nobody can answer here, so nothing is confirmed: run `%s` in a terminal, or pass --yes", confirmCommand(slug, c.rulesPath))
		}
		if !confirmNo(c.out, c.in, "Run these entries for "+slug+"?") {
			return false, errors.New("nothing is confirmed")
		}
	}

	if read.blob == "" {
		if err := repoentries.Remove(c.configDir, slug); err != nil {
			return false, err
		}
		fmt.Fprintf(c.out, "%s: removed the confirmed copy.\n", slug)

		return true, nil
	}
	err = repoentries.Write(c.configDir, slug, repoentries.Record{
		Text: string(read.text), BlobID: read.blob, OriginURL: read.origin, Branch: read.branch,
		ConfirmedAt: time.Now().UTC(), Via: repoentries.ViaTerminal,
	})
	if err != nil {
		return false, err
	}
	fmt.Fprintf(c.out, "%s: confirmed.\n", slug)

	return true, nil
}

// originFile is the repository file on the default branch of origin. blob and
// text are empty when the branch holds no such file.
type originFile struct {
	origin, branch, blob string
	text                 []byte
}

// readOriginFile fetches the default branch of origin and reads the repository
// file on it. It resolves the blob once and reads the text by that id, so a ref
// that moves afterwards changes nothing. found is false for a folder with no
// git or no origin.
func readOriginFile(ctx context.Context, dir string) (read originFile, found bool, err error) {
	ctx, cancel := context.WithTimeout(ctx, fetchTimeout)
	defer cancel()
	read.origin, found, err = repositoryOrigin(ctx, dir)
	if err != nil || !found {
		return read, found, err
	}
	if read.branch, err = originDefaultBranch(ctx, dir); err != nil {
		return read, true, err
	}
	ref := "+refs/heads/" + read.branch + ":refs/remotes/origin/" + read.branch
	if _, err := readGit(ctx, dir, nil, "fetch", "--no-tags", "--no-recurse-submodules", "origin", ref); err != nil {
		return read, true, fmt.Errorf("could not fetch %s from origin: %w", read.branch, err)
	}
	file, err := repositoryFileOn(ctx, dir, read.branch)
	if err != nil || file.id == "" {
		return read, true, err
	}
	if file.kind != "blob" || file.mode != "100644" && file.mode != "100755" {
		return read, true, fmt.Errorf("%s on origin/%s is not a regular file", repoentries.FilePath, read.branch)
	}
	// The size comes first, because anybody who can commit writes the file.
	out, err := readGit(ctx, dir, nil, "cat-file", "-s", file.id)
	if err != nil {
		return read, true, err
	}
	if size, err := strconv.Atoi(strings.TrimSpace(string(out))); err != nil || size > repoentries.MaxFileSize {
		return read, true, fmt.Errorf("%s on origin/%s is larger than %d bytes", repoentries.FilePath, read.branch, repoentries.MaxFileSize)
	}
	if read.text, err = readGit(ctx, dir, nil, "cat-file", "blob", file.id); err != nil {
		return read, true, err
	}
	read.blob = file.id

	return read, true, nil
}

// originDefaultBranch asks origin for its default branch, because the one git
// recorded can be old. When origin does not say, the recorded one stands in,
// and the fetch that follows still has to reach origin.
func originDefaultBranch(ctx context.Context, dir string) (string, error) {
	out, askErr := readGit(ctx, dir, nil, "ls-remote", "--symref", "origin", "HEAD")
	branch := ""
	for line := range strings.SplitSeq(string(out), "\n") {
		if ref, ok := strings.CutPrefix(line, "ref: refs/heads/"); ok {
			if name, _, found := strings.Cut(ref, "\t"); found {
				branch = name
			}
		}
	}
	if branch == "" {
		branch = recordedDefaultBranch(ctx, dir)
	}
	if branch == "" {
		if askErr != nil {
			return "", fmt.Errorf("could not fetch the default branch of origin: %w", askErr)
		}

		return "", errors.New("could not fetch: origin names no default branch")
	}
	// The name comes from origin, and a refspec must read it as a branch alone.
	if _, err := readGit(ctx, dir, localOnly, "check-ref-format", "refs/heads/"+branch); err != nil {
		return "", fmt.Errorf("origin names the default branch %q, which is no branch name", branch)
	}

	return branch, nil
}

// check loads the rule file with the new text of one project, as the bridge
// would, and fails when the entries of that project fail. It warns about
// another project whose entries the bridge would then drop.
func (c *entriesConfirm) check(slug string, read originFile) error {
	data, err := os.ReadFile(c.rulesPath)
	if err != nil {
		return fmt.Errorf("read rule file: %w", err)
	}
	stored, err := rules.ConfirmedEntries(data)
	if err != nil {
		return err
	}
	// A file that does not load now gives no set to compare with.
	before, _ := rules.ParseWith(data, rules.Defaults{}, stored)
	next := maps.Clone(stored)
	if next == nil {
		next = map[string]rules.RepositoryText{}
	}
	if read.blob == "" {
		delete(next, slug)
	} else {
		next[slug] = rules.RepositoryText{Text: read.text}
	}
	after, err := rules.ParseWith(data, rules.Defaults{}, next)
	if err != nil {
		return fmt.Errorf("nothing is confirmed, because the rule file %s does not load with these entries: %w", c.rulesPath, err)
	}
	if problem := after.RepositoryProblems()[slug]; problem != "" {
		return fmt.Errorf("nothing is confirmed, because the entries on origin/%s fail their check: %s", read.branch, problem)
	}
	dropped := rules.NewlyDropped(before, after)
	for _, other := range slices.Sorted(maps.Keys(dropped)) {
		fmt.Fprintln(c.out, escapedLine(fmt.Sprintf("Warning: with these entries, the bridge drops the repository entries of project %s: %s", other, dropped[other])))
	}

	return nil
}

// show prints each entry of the new file, and its changes against the
// confirmed copy.
func (c *entriesConfirm) show(slug string, read originFile, record repoentries.Record, hasCopy bool, readErr error) error {
	var b strings.Builder
	var entries map[string]string
	if read.blob == "" {
		fmt.Fprintf(&b, "%s: origin/%s of %s holds no %s, so a yes removes the confirmed copy.\n", slug, read.branch, read.origin, repoentries.FilePath)
	} else {
		fmt.Fprintf(&b, "%s: %s on origin/%s of %s, blob %s\n", slug, repoentries.FilePath, read.branch, read.origin, read.blob)
		var err error
		if entries, err = rules.RenderRepositoryEntries(read.text); err != nil {
			return err
		}
	}
	var confirmed map[string]string
	if hasCopy {
		var err error
		if readErr == nil {
			confirmed, err = rules.RenderRepositoryEntries([]byte(record.Text))
		}
		if readErr != nil || err != nil {
			fmt.Fprintln(&b, "The confirmed copy cannot be read, so each entry shows as added.")
		} else if record.OriginURL != read.origin {
			fmt.Fprintf(&b, "The confirmed copy came from another origin: %s\n", record.OriginURL)
		}
	}
	kinds := slices.Concat(slices.Collect(maps.Keys(entries)), slices.Collect(maps.Keys(confirmed)))
	slices.Sort(kinds)
	if len(kinds) == 0 {
		fmt.Fprintln(&b, "It lists no entry.")
	}
	changes := map[string][]string{}
	for _, kind := range slices.Compact(kinds) {
		now, is := entries[kind]
		then, was := confirmed[kind]
		change := "unchanged"
		switch {
		case !was:
			change = "added"
		case !is:
			change = "removed"
		case now != then:
			change = "changed"
		}
		changes[change] = append(changes[change], kind)
		fmt.Fprintf(&b, "\n%s (%s)\n", kind, change)
		for _, line := range diffLines(entryLines(then), entryLines(now)) {
			fmt.Fprintln(&b, line)
		}
	}
	// The question follows this list, so it stays in view after long entries.
	if len(changes) > 0 {
		fmt.Fprintf(&b, "\nSummary for %s:\n", slug)
		for _, change := range []string{"added", "changed", "removed", "unchanged"} {
			if len(changes[change]) > 0 {
				fmt.Fprintf(&b, "  %s: %s\n", change, strings.Join(changes[change], ", "))
			}
		}
	} else {
		fmt.Fprintln(&b)
	}
	_, err := io.WriteString(c.out, printable(b.String()))

	return err
}

func entryLines(text string) []string {
	if text = strings.TrimSuffix(text, "\n"); text == "" {
		return nil
	}

	return strings.Split(text, "\n")
}

// maxDiffCells bounds the table of lineRuns, which holds one number for each
// pair of lines.
const maxDiffCells = 5_000_000

// diffLines marks each line of then and now: "- " for a line that now lacks,
// "+ " for a new one, and two spaces for a line that both hold. It keeps the
// longest common run of lines. When the parts that differ are too long to
// compare, it gives each of them in full.
func diffLines(then, now []string) []string {
	head := 0
	for head < len(then) && head < len(now) && then[head] == now[head] {
		head++
	}
	tail := 0
	for tail < len(then)-head && tail < len(now)-head && then[len(then)-1-tail] == now[len(now)-1-tail] {
		tail++
	}
	var out []string
	mark := func(prefix string, lines []string) {
		for _, line := range lines {
			out = append(out, prefix+line)
		}
	}
	mark("  ", then[:head])
	oldPart, newPart := then[head:len(then)-tail], now[head:len(now)-tail]
	if (len(oldPart)+1)*(len(newPart)+1) > maxDiffCells {
		mark("- ", oldPart)
		mark("+ ", newPart)
	} else {
		out = append(out, lineRuns(oldPart, newPart)...)
	}
	mark("  ", then[len(then)-tail:])

	return out
}

// lineRuns is diffLines with no bound on its memory.
func lineRuns(then, now []string) []string {
	// common[i][j] is the length of that run for then[i:] and now[j:].
	common := make([][]int, len(then)+1)
	for i := range common {
		common[i] = make([]int, len(now)+1)
	}
	for i := len(then) - 1; i >= 0; i-- {
		for j := len(now) - 1; j >= 0; j-- {
			if then[i] == now[j] {
				common[i][j] = common[i+1][j+1] + 1
			} else {
				common[i][j] = max(common[i+1][j], common[i][j+1])
			}
		}
	}
	var out []string
	i, j := 0, 0
	for i < len(then) || j < len(now) {
		switch {
		case i < len(then) && j < len(now) && then[i] == now[j]:
			out = append(out, "  "+then[i])
			i, j = i+1, j+1
		case j >= len(now) || i < len(then) && common[i+1][j] >= common[i][j+1]:
			out = append(out, "- "+then[i])
			i++
		default:
			out = append(out, "+ "+now[j])
			j++
		}
	}

	return out
}

// reloadAfterConfirm asks the bridge that reads the rule file to reload, as
// `loupe bridge reload` does.
func reloadAfterConfirm(cmd *cobra.Command, path string) error {
	sock, err := socketPath(path)
	if err != nil {
		return err
	}
	res, err := requestReload(sock)
	if connRefused(err) || errors.Is(err, fs.ErrNotExist) {
		fmt.Fprintln(cmd.OutOrStdout(), "No running bridge reads "+path+". A bridge reads the entries when it starts.")

		return nil
	}
	if err != nil {
		return fmt.Errorf("the entries are stored, but the reload failed, so run `loupe bridge reload`: %w", err)
	}
	if !res.OK {
		return fmt.Errorf("the entries are stored, but the bridge did not apply them: %s", strings.Join(res.Problems, "; "))
	}
	printReload(cmd.OutOrStdout(), path, res)

	return nil
}
