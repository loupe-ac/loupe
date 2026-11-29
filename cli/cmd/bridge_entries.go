package cmd

import (
	"bufio"
	"cmp"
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
			"only a copy that you confirmed: with this command, with `loupe init`, or with the " +
			"Confirm button of Loupe on a bridge that sets acceptEntries.\n\n" +
			"The command asks origin for its default branch, fetches that branch and reads the file " +
			"on it. It prints each entry and each change against the confirmed copy, and then asks " +
			"`Run these entries for <slug>?`. After a yes it stores the bytes that it showed, and " +
			"asks the running bridge to reload. A file that the branch no longer holds removes the " +
			"confirmed copy. For a project folder with no git origin, the command offers to " +
			"remove that copy.\n\n" +
			"With no --project, it asks about each project of the rule file that has a change, one " +
			"at a time. With no terminal on stdin, or with its output in a file or a pipe, it " +
			"confirms nothing unless you pass --yes. It drops what you typed before the question. It " +
			"also confirms nothing when the fetch fails or the file fails its check.\n\n" +
			"The command exits with status 1 when a project with a change is not confirmed, or " +
			"when the bridge drops a copy that it stored.",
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

// entriesConfirm is one run of the confirm flow, by `loupe bridge entries
// confirm` or by `loupe init`.
type entriesConfirm struct {
	rulesPath, configDir string
	dirs                 map[string]string
	via                  repoentries.Via
	yes, canAsk          bool
	// keepOriginHead leaves origin/HEAD alone, which a person can set. The state
	// then reads the branch of the fetch record, so that record must be written.
	keepOriginHead bool
	stdin          io.Reader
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
		rulesPath: path, configDir: configDir, dirs: dirs, via: repoentries.ViaTerminal, yes: yes,
		canAsk: isTerminal(cmd.InOrStdin()) && showsToPerson(cmd.OutOrStdout()),
		stdin:  cmd.InOrStdin(), in: lineReader(cmd.InOrStdin()), out: cmd.OutOrStdout(),
	}

	var failed []error
	var changed []string
	for _, slug := range targets {
		result, detail, err := c.project(cmd.Context(), slug)
		switch result {
		case entriesNothing:
			if project != "" {
				fmt.Fprintln(c.out, escapedLine(slug+": nothing to confirm: "+detail))
			}
		case entriesUnchanged:
			fmt.Fprintln(c.out, escapedLine(slug+": nothing changed. The confirmed copy is "+detail+"."))
		case entriesStored:
			fmt.Fprintf(c.out, "%s: confirmed.\n", slug)
		case entriesRemoved:
			fmt.Fprintf(c.out, "%s: removed the confirmed copy.\n", slug)
		}
		if result.wrote() {
			changed = append(changed, slug)
		}
		if err != nil {
			failed = append(failed, fmt.Errorf("%s: %w", slug, err))
		}
	}
	if len(changed) > 0 {
		if err := reloadAfterConfirm(cmd, configDir, path, changed); err != nil {
			failed = append(failed, err)
		}
	} else if project == "" && len(failed) == 0 {
		fmt.Fprintln(c.out, "Nothing is confirmed.")
	}

	return errors.Join(failed...)
}

// confirmResult is how the confirm flow ended for one project. Each result from
// entriesNoTerminal on comes with an error, and stores nothing.
type confirmResult int

const (
	entriesNothing confirmResult = iota
	entriesUnchanged
	entriesStored
	entriesRemoved
	// entriesNoTerminal and entriesDeclined leave a change that got no yes.
	entriesNoTerminal
	entriesDeclined
	entriesFetchFailed
	entriesFailed
)

func (r confirmResult) wrote() bool { return r == entriesStored || r == entriesRemoved }

// project confirms the entries of one project. detail says why there is nothing
// to confirm, or names the file of an unchanged copy.
func (c *entriesConfirm) project(ctx context.Context, slug string) (result confirmResult, detail string, err error) {
	record, readErr := repoentries.Read(c.configDir, slug)
	hasCopy := !errors.Is(readErr, fs.ErrNotExist)

	read, found, err := c.fetch(ctx, slug)
	if err != nil {
		if read.fetchedAt.IsZero() && !errors.Is(err, errFetchNotRecorded) {
			return entriesFetchFailed, "", err
		}

		return entriesFailed, "", err
	}
	if !found {
		if !hasCopy {
			return entriesNothing, c.dirs[slug] + " has no git origin", nil
		}
		// With no origin there is no file, so the one change left is to remove
		// the copy.
		read.lost = "the folder " + c.dirs[slug] + " has no git origin"
		if !isDir(c.dirs[slug]) {
			read.lost = "the folder " + c.dirs[slug] + " does not exist"
		}
	}
	if read.blob == "" && !hasCopy {
		return entriesNothing, "origin/" + read.branch + " holds no " + repoentries.FilePath, nil
	}

	dropped, err := c.check(slug, read)
	if err != nil {
		return entriesFailed, "", err
	}
	for _, other := range slices.Sorted(maps.Keys(dropped)) {
		fmt.Fprintln(c.out, escapedLine(fmt.Sprintf("Warning: with these entries, the bridge drops the repository entries of project %s: %s", other, dropped[other])))
	}
	if readErr == nil && read.stored(record) {
		return entriesUnchanged, fmt.Sprintf("the %s of origin/%s", repoentries.FilePath, read.branch), nil
	}
	diff, err := entriesDiff(slug, read, record, hasCopy, readErr)
	if err != nil {
		return entriesFailed, "", err
	}
	if _, err := io.WriteString(c.out, diff); err != nil {
		return entriesFailed, "", err
	}
	if !c.yes {
		if !c.canAsk {
			return entriesNoTerminal, "", fmt.Errorf("nobody can answer here, so nothing is confirmed: run `%s` in a terminal, or pass --yes", confirmCommand(slug, c.rulesPath))
		}
		// An answer typed before this point answers a diff that nobody saw.
		if err := discardTypedInput(c.stdin, c.in); err != nil {
			return entriesFailed, "", fmt.Errorf("could not drop the input typed before the question: %w", err)
		}
		if !confirmNo(c.out, c.in, "Run these entries for "+slug+"?") {
			return entriesDeclined, "", errors.New("nothing is confirmed")
		}
	}

	if err := c.store(slug, read); err != nil {
		return entriesFailed, "", err
	}
	if read.blob == "" {
		return entriesRemoved, "", nil
	}

	return entriesStored, "", nil
}

// errFetchNotRecorded marks a good fetch that left no record, which a run with
// keepOriginHead needs.
var errFetchNotRecorded = errors.New("could not record the fetch")

// fetch reads the repository file of a project on origin, and records a good
// fetch.
func (c *entriesConfirm) fetch(ctx context.Context, slug string) (originFile, bool, error) {
	dir := c.dirs[slug]
	var last func(string) string
	if c.via == repoentries.ViaInbox {
		// The owner saw the branch of the heartbeat, which reads the record
		// first. So it stands in when origin names no default branch.
		last = func(origin string) string {
			r, _ := readFetchRecord(c.configDir, slug, dir, origin)

			return r.Branch
		}
	}
	read, found, err := readOriginFile(ctx, dir, !c.keepOriginHead, last)
	// A file that fails a check below still came with a good fetch.
	if read.fetchedAt.IsZero() {
		return read, found, err
	}
	fetched := fetchRecord{Dir: dir, OriginURL: read.origin, Branch: read.branch, FetchedAt: read.fetchedAt, AskedAt: read.askedAt}
	if werr := writeLastFetch(c.configDir, slug, fetched); werr != nil {
		if c.keepOriginHead {
			return read, found, fmt.Errorf("%w of %s: %w", errFetchNotRecorded, dir, werr)
		}
		// An old record would override the branch that confirm read.
		removeFetchRecord(c.configDir, slug)
		fmt.Fprintln(c.out, escapedLine(fmt.Sprintf("Warning: the time of the fetch of %s is not recorded: %v", slug, werr)))
	}

	return read, found, err
}

// store writes the confirmed copy of read, or removes the copy when the branch
// holds no file.
func (c *entriesConfirm) store(slug string, read originFile) error {
	if read.blob == "" {
		return repoentries.Remove(c.configDir, slug)
	}

	return repoentries.Write(c.configDir, slug, c.record(read))
}

// record is the copy that a confirmation of read stores.
func (c *entriesConfirm) record(read originFile) repoentries.Record {
	return repoentries.Record{
		Text: string(read.text), BlobID: read.blob, OriginURL: read.origin, Branch: read.branch,
		ConfirmedAt: time.Now().UTC(), Via: c.via,
	}
}

// originFile is the repository file on the default branch of origin. blob and
// text are empty when the branch holds no such file. lost says why a folder
// has no origin to read.
type originFile struct {
	origin, branch, blob string
	text                 []byte
	lost                 string
	// fetchedAt is the time of a good fetch, and zero with none. askedAt is the
	// time of its question to origin.
	fetchedAt, askedAt time.Time
}

// stored reports whether record is the confirmed copy of f.
func (f originFile) stored(record repoentries.Record) bool {
	return record.BlobID == f.blob && record.OriginURL == f.origin && record.Branch == f.branch
}

// readOriginFile fetches the default branch of origin and reads the repository
// file on it. It resolves the blob once and reads the text by that id, so a ref
// that moves afterwards changes nothing. found is false for a folder with no
// git or no origin. With setHead, it records the fetched branch as the default
// one of origin, because the owner asked for it. last is as in
// fetchOriginDefault.
func readOriginFile(ctx context.Context, dir string, setHead bool, last func(origin string) string) (read originFile, found bool, err error) {
	ctx, cancel := context.WithTimeout(ctx, fetchTimeout)
	defer cancel()
	fetched, found, err := fetchOriginDefault(ctx, dir, last)
	read.origin, read.branch, read.askedAt = fetched.origin, fetched.branch, fetched.asked
	if err != nil || !found {
		return read, found, err
	}
	if setHead {
		if _, err := readGit(ctx, dir, nil, "remote", "set-head", "origin", read.branch); err != nil {
			return read, true, fmt.Errorf("could not record %s as the default branch of origin: %w", read.branch, err)
		}
	}
	read.fetchedAt = time.Now()
	file, err := repositoryFileOn(ctx, dir, read.branch, nil)
	if err != nil || file.id == "" {
		return read, true, err
	}
	if read.text, err = repositoryText(ctx, dir, read.branch, file, nil); err != nil {
		return read, true, err
	}
	read.blob = file.id

	return read, true, nil
}

// repositoryText reads the blob of the repository file by its id, when it is a
// regular file of a size that the bridge takes. env goes to git.
func repositoryText(ctx context.Context, dir, branch string, file treeEntry, env []string) ([]byte, error) {
	if file.kind != "blob" || file.mode != "100644" && file.mode != "100755" {
		return nil, fmt.Errorf("%s on origin/%s is not a regular file", repoentries.FilePath, branch)
	}
	// The size comes first, because anybody who can commit writes the file.
	out, err := readGit(ctx, dir, env, "cat-file", "-s", file.id)
	if err != nil {
		return nil, err
	}
	if size, err := strconv.Atoi(strings.TrimSpace(string(out))); err != nil || size > repoentries.MaxFileSize {
		return nil, fmt.Errorf("%s on origin/%s is larger than %d bytes", repoentries.FilePath, branch, repoentries.MaxFileSize)
	}

	return readGit(ctx, dir, env, "cat-file", "blob", file.id)
}

// originDefaultBranch asks origin for its default branch, because the one git
// recorded can be old. When origin does not say, last or else the one of git
// stands in, reported is false, and the fetch that follows still has to reach
// origin. last is the branch of the fetch record.
func originDefaultBranch(ctx context.Context, dir, last string) (branch string, reported bool, err error) {
	out, askErr := readGit(ctx, dir, nil, "ls-remote", "--symref", "origin", "HEAD")
	for line := range strings.SplitSeq(string(out), "\n") {
		if ref, ok := strings.CutPrefix(line, "ref: refs/heads/"); ok {
			if name, _, found := strings.Cut(ref, "\t"); found {
				branch = name
			}
		}
	}
	reported = branch != ""
	if branch == "" {
		branch = cmp.Or(last, recordedDefaultBranch(ctx, dir))
	}
	if branch == "" {
		if askErr != nil {
			return "", false, fmt.Errorf("could not fetch the default branch of origin: %w", askErr)
		}

		return "", false, errors.New("could not fetch: origin names no default branch")
	}
	// The name comes from origin. A refspec must read it as a branch alone, and
	// set-head must not read it as an option.
	if _, err := readGit(ctx, dir, nil, "check-ref-format", "refs/heads/"+branch); err != nil || strings.HasPrefix(branch, "-") {
		return "", false, fmt.Errorf("origin names the default branch %q, which is no branch name", branch)
	}

	return branch, reported, nil
}

// check loads the rule file with the new text of one project, as the bridge
// would, and fails when the entries of that project fail. dropped maps each
// other project whose entries the bridge would then drop to the reason.
func (c *entriesConfirm) check(slug string, read originFile) (dropped map[string]string, err error) {
	data, err := os.ReadFile(c.rulesPath)
	if err != nil {
		return nil, fmt.Errorf("read rule file: %w", err)
	}
	stored, err := rules.ConfirmedEntries(data)
	if err != nil {
		return nil, err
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
		// A removal cannot break a rule file that already fails to load, such as
		// one that maps a folder that is gone.
		if read.blob == "" && before == nil {
			return nil, nil
		}

		return nil, fmt.Errorf("nothing is confirmed, because the rule file %s does not load with these entries: %w", c.rulesPath, err)
	}
	if problem := after.RepositoryProblems()[slug]; problem != "" {
		return nil, fmt.Errorf("nothing is confirmed, because the entries on origin/%s fail their check: %s", read.branch, problem)
	}

	return rules.NewlyDropped(before, after), nil
}

// entriesDiff gives each entry of the new file, and its changes against the
// confirmed copy, as the owner reads them before a yes. It escapes each rune
// that a person cannot see.
func entriesDiff(slug string, read originFile, record repoentries.Record, hasCopy bool, readErr error) (string, error) {
	var b strings.Builder
	var entries map[string]string
	if read.lost != "" {
		fmt.Fprintf(&b, "%s: %s, so a yes removes the confirmed copy.\n", slug, read.lost)
	} else if read.blob == "" {
		fmt.Fprintf(&b, "%s: origin/%s of %s holds no %s, so a yes removes the confirmed copy.\n", slug, read.branch, read.origin, repoentries.FilePath)
	} else {
		fmt.Fprintf(&b, "%s: %s on origin/%s of %s, blob %s\n", slug, repoentries.FilePath, read.branch, read.origin, read.blob)
		var err error
		if entries, err = rules.RenderRepositoryEntries(read.text); err != nil {
			return "", err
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
		} else if read.lost == "" && record.OriginURL != read.origin {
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
		// A key of the file can hold a newline, which would start a line that
		// reads as part of an entry.
		name := strings.ReplaceAll(kind, "\n", `\n`)
		changes[change] = append(changes[change], name)
		fmt.Fprintf(&b, "\n%s (%s)\n", name, change)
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

	return printable(b.String()), nil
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
// `loupe bridge reload` does. rules.yaml can change while a question waits, so
// it then fails for each changed project whose copy a bridge drops.
func reloadAfterConfirm(cmd *cobra.Command, configDir, path string, changed []string) error {
	sock, err := socketPath(path)
	if err != nil {
		return err
	}
	res, err := requestReload(sock)
	running := true
	switch {
	case connRefused(err) || errors.Is(err, fs.ErrNotExist):
		running = false
		fmt.Fprintln(cmd.OutOrStdout(), "No running bridge reads "+path+". A bridge reads the entries when it starts.")
	case err != nil:
		return fmt.Errorf("the entries are stored, but the reload failed, so run `loupe bridge reload`: %w", err)
	case !res.OK:
		return fmt.Errorf("the entries are stored, but the bridge did not apply them: %s", strings.Join(res.Problems, "; "))
	default:
		printReload(cmd.OutOrStdout(), path, res)
	}
	// A removal leaves no copy that a bridge can drop.
	var kept []string
	for _, slug := range changed {
		if _, err := repoentries.Read(configDir, slug); !errors.Is(err, fs.ErrNotExist) {
			kept = append(kept, slug)
		}
	}
	if len(kept) == 0 {
		return nil
	}
	problems, err := droppedCopies(sock, path, running)
	if err != nil {
		return err
	}
	var failed []error
	for _, slug := range kept {
		if reason, ok := problems[slug]; ok {
			failed = append(failed, fmt.Errorf("%s: the entries are stored, but the bridge drops them: %s", slug, reason))
		}
	}

	return errors.Join(failed...)
}

// droppedCopies maps each project whose copy the bridge drops to the reason. A
// running bridge says it in its status. With no answer from one, it loads the
// rule file here as a bridge does.
func droppedCopies(sock, path string, running bool) (map[string]string, error) {
	if running {
		// A refusal holds problems, and no repository.
		if res, err := requestStatus(sock); err == nil && len(res.Problems) == 0 {
			out := map[string]string{}
			for _, r := range res.Repositories {
				if r.State == repositoryInvalid {
					out[r.Project] = r.Reason
				}
			}

			return out, nil
		}
	}
	set, err := rules.Load(path, rules.Defaults{})
	if err != nil {
		return nil, fmt.Errorf("the entries are stored, but the rule file no longer loads: %w", err)
	}

	return set.RepositoryProblems(), nil
}
