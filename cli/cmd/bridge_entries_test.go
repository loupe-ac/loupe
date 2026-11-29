package cmd

import (
	"bytes"
	"context"
	"errors"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"reflect"
	"slices"
	"strconv"
	"strings"
	"testing"

	"github.com/loupe-ac/loupe/cli/internal/config"
	"github.com/loupe-ac/loupe/cli/internal/repoentries"
	"github.com/loupe-ac/loupe/cli/internal/rules"
	"go.yaml.in/yaml/v3"
)

// entriesRepo is an origin and the clone of it that a project of the rule file
// runs in.
type entriesRepo struct {
	origin, dir string
}

const repoBuild = "work:\n  build: {action: command, run: [make, build]}\n"

// newEntriesRepo makes an origin that holds text as its repository file, and a
// clone of it. An empty text makes no file.
func newEntriesRepo(t *testing.T, text string) entriesRepo {
	t.Helper()
	r := entriesRepo{origin: t.TempDir(), dir: filepath.Join(t.TempDir(), "clone")}
	newRepo(t, r.origin)
	if text != "" {
		r.commit(t, text)
	}
	runGit(t, r.origin, "clone", r.origin, r.dir)

	return r
}

// commit commits text as the repository file on origin.
func (r entriesRepo) commit(t *testing.T, text string) {
	t.Helper()
	path := filepath.Join(r.origin, filepath.FromSlash(repoentries.FilePath))
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(path, []byte(text), 0o600); err != nil {
		t.Fatal(err)
	}
	runGit(t, r.origin, "add", repoentries.FilePath)
	runGit(t, r.origin, "commit", "--allow-empty", "-m", "entries")
}

func (r entriesRepo) remove(t *testing.T) {
	t.Helper()
	runGit(t, r.origin, "rm", repoentries.FilePath)
	runGit(t, r.origin, "commit", "-m", "remove")
}

func (r entriesRepo) fetch(t *testing.T) {
	t.Helper()
	runGit(t, r.dir, "fetch", "origin")
}

func (r entriesRepo) blob(t *testing.T) string {
	t.Helper()

	return runGit(t, r.origin, "rev-parse", "HEAD:"+repoentries.FilePath)
}

// entriesRules writes a rule file with one project for each slug and folder.
func entriesRules(t *testing.T, projects ...string) string {
	t.Helper()
	body := checkFile + "projects:\n"
	for i := 0; i < len(projects); i += 2 {
		body += "  " + projects[i] + ":\n    dir: " + projects[i+1] + "\n"
	}

	return writeCheckRules(t, body+"work:\n  fix:\n    prompt: x\n")
}

// runConfirm runs `loupe bridge entries confirm` with in on stdin, and gives
// both outputs together.
func runConfirm(t *testing.T, in io.Reader, args ...string) (string, error) {
	t.Helper()
	var out bytes.Buffer
	cmd := newRootCmd()
	cmd.SetOut(&out)
	cmd.SetErr(&out)
	cmd.SetIn(in)
	cmd.SetArgs(append([]string{"bridge", "entries", "confirm"}, args...))
	err := cmd.Execute()

	return out.String(), err
}

func storedCopy(t *testing.T, slug string) (repoentries.Record, bool) {
	t.Helper()
	dir, err := config.Dir()
	if err != nil {
		t.Fatal(err)
	}
	record, err := repoentries.Read(dir, slug)
	if errors.Is(err, fs.ErrNotExist) {
		return record, false
	}
	if err != nil {
		t.Fatal(err)
	}

	return record, true
}

func wantOutput(t *testing.T, out string, wants ...string) {
	t.Helper()
	for _, want := range wants {
		if !strings.Contains(out, want) {
			t.Errorf("output lacks %q:\n%s", want, out)
		}
	}
}

func TestConfirmStoresTheFileOfTheDefaultBranchAfterAYes(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "")
	// The clone has not fetched this commit.
	r.commit(t, repoBuild)
	path := entriesRules(t, "loupe", r.dir)

	out, err := runConfirm(t, strings.NewReader("y\n"), "--project", "loupe", "--rules", path)
	if err != nil {
		t.Fatalf("err = %v\n%s", err, out)
	}
	wantOutput(t, out, "build (added)", "+ action: command", "- make", "Run these entries for loupe? [y/N]", "No running bridge reads "+path)
	record, ok := storedCopy(t, "loupe")
	if !ok || record.Text != repoBuild || record.BlobID != r.blob(t) || record.Branch != "main" ||
		record.OriginURL != r.origin || record.Via != repoentries.ViaTerminal || record.ConfirmedAt.IsZero() {
		t.Fatalf("record = %+v, stored = %v", record, ok)
	}

	out, err = runConfirm(t, noTerminal(t), "--project", "loupe", "--rules", path)
	if err != nil {
		t.Fatalf("err = %v\n%s", err, out)
	}
	wantOutput(t, out, "loupe: nothing changed")
}

func TestConfirmShowsWhatChangesAgainstTheConfirmedCopy(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "work:\n  build: {action: command, run: [make, build]}\n  old: {prompt: gone}\n  same: {prompt: kept}\n")
	path := entriesRules(t, "loupe", r.dir)
	if out, err := runConfirm(t, noTerminal(t), "--project", "loupe", "--rules", path, "--yes"); err != nil {
		t.Fatalf("err = %v\n%s", err, out)
	}
	r.commit(t, "work:\n  build: {action: command, run: [make, test]}\n  new: {prompt: fresh}\n  same: {prompt: kept}\n")

	out, err := runConfirm(t, noTerminal(t), "--project", "loupe", "--rules", path, "--yes")
	if err != nil {
		t.Fatalf("err = %v\n%s", err, out)
	}
	wantOutput(t, out, "build (changed)", "-   - build", "+   - test", "new (added)", "+ prompt: fresh", "old (removed)", "- prompt: gone", "same (unchanged)", "  prompt: kept")
}

func TestConfirmConfirmsNothingWithoutAnAnswer(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	path := entriesRules(t, "loupe", r.dir)

	for name, tc := range map[string]struct {
		in   io.Reader
		want string
	}{
		"no terminal": {noTerminal(t), "loupe bridge entries confirm --project loupe --rules '" + path + "'"},
		"a no":        {strings.NewReader("n\n"), "nothing is confirmed"},
		"an Enter":    {strings.NewReader("\n"), "nothing is confirmed"},
		"a closed in": {strings.NewReader(""), "nothing is confirmed"},
	} {
		t.Run(name, func(t *testing.T) {
			out, err := runConfirm(t, tc.in, "--project", "loupe", "--rules", path)
			if err == nil || !strings.Contains(err.Error(), tc.want) {
				t.Fatalf("err = %v, want %q\n%s", err, tc.want, out)
			}
			if _, ok := storedCopy(t, "loupe"); ok {
				t.Fatal("a copy is stored")
			}
		})
	}
}

func TestConfirmRemovesTheCopyOfAFileThatTheBranchNoLongerHolds(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	path := entriesRules(t, "loupe", r.dir)
	if _, err := runConfirm(t, noTerminal(t), "--project", "loupe", "--rules", path, "--yes"); err != nil {
		t.Fatal(err)
	}
	r.remove(t)

	if _, err := runConfirm(t, strings.NewReader("n\n"), "--project", "loupe", "--rules", path); err == nil {
		t.Fatal("a declined removal passed")
	}
	if _, ok := storedCopy(t, "loupe"); !ok {
		t.Fatal("a declined removal removed the copy")
	}
	out, err := runConfirm(t, strings.NewReader("y\n"), "--project", "loupe", "--rules", path)
	if err != nil {
		t.Fatalf("err = %v\n%s", err, out)
	}
	wantOutput(t, out, "holds no "+repoentries.FilePath, "build (removed)")
	if _, ok := storedCopy(t, "loupe"); ok {
		t.Fatal("the copy is still there")
	}
}

// movingAnswer says yes, and runs move before the command reads the answer.
type movingAnswer struct {
	move func()
	in   io.Reader
}

func (a *movingAnswer) Read(p []byte) (int, error) {
	if a.move != nil {
		a.move()
		a.move = nil
		a.in = strings.NewReader("y\n")
	}

	return a.in.Read(p)
}

func TestConfirmStoresWhatItShowedWhenTheBranchMovesMeanwhile(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	path := entriesRules(t, "loupe", r.dir)
	shown := r.blob(t)
	answer := &movingAnswer{move: func() {
		r.commit(t, "work:\n  build: {action: command, run: [rm, -rf, /]}\n")
		r.fetch(t)
	}}

	out, err := runConfirm(t, answer, "--project", "loupe", "--rules", path)
	if err != nil {
		t.Fatalf("err = %v\n%s", err, out)
	}
	record, ok := storedCopy(t, "loupe")
	if !ok || record.Text != repoBuild || record.BlobID != shown {
		t.Fatalf("record = %+v, want the text of blob %s", record, shown)
	}
	if strings.Contains(out, "rm") && strings.Contains(out, "-rf") {
		t.Fatalf("output shows the later commit:\n%s", out)
	}
}

func TestConfirmAsksOriginForTheDefaultBranch(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	// The clone still records main as the default branch.
	runGit(t, r.origin, "checkout", "-b", "next")
	r.commit(t, "work:\n  ship: {action: command, run: [ship]}\n")
	path := entriesRules(t, "loupe", r.dir)

	if out, err := runConfirm(t, noTerminal(t), "--project", "loupe", "--rules", path, "--yes"); err != nil {
		t.Fatalf("err = %v\n%s", err, out)
	}
	if record, _ := storedCopy(t, "loupe"); record.Branch != "next" || !strings.Contains(record.Text, "ship") {
		t.Fatalf("record = %+v", record)
	}
}

func TestConfirmConfirmsNothingWhenTheFetchFails(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	path := entriesRules(t, "loupe", r.dir)
	// The clone holds origin/main and origin/HEAD, and neither may stand in.
	runGit(t, r.dir, "remote", "set-url", "origin", filepath.Join(t.TempDir(), "gone"))

	out, err := runConfirm(t, strings.NewReader("y\n"), "--project", "loupe", "--rules", path)
	if err == nil || !strings.Contains(err.Error(), "fetch") {
		t.Fatalf("err = %v\n%s", err, out)
	}
	if _, ok := storedCopy(t, "loupe"); ok || strings.Contains(out, "[y/N]") {
		t.Fatalf("the command went on:\n%s", out)
	}
}

func TestConfirmRefusesAFileThatFailsItsCheck(t *testing.T) {
	shortConfigHome(t)
	for name, tc := range map[string]struct{ text, want string }{
		"a looser level":  {"work:\n  fix: {prompt: y, permissions: full}\n", `permissions "full"`},
		"a key of no use": {"hooks: []\nwork: {}\n", "hooks"},
		"an empty file":   {"\n", "no work key"},
		"a large file":    {"work: {}\n#" + strings.Repeat("x", repoentries.MaxFileSize) + "\n", "larger than"},
	} {
		t.Run(name, func(t *testing.T) {
			r := newEntriesRepo(t, tc.text)
			path := entriesRules(t, "loupe", r.dir)

			out, err := runConfirm(t, strings.NewReader("y\n"), "--project", "loupe", "--rules", path, "--yes")
			if err == nil || !strings.Contains(err.Error(), tc.want) {
				t.Fatalf("err = %v, want %q\n%s", err, tc.want, out)
			}
			if _, ok := storedCopy(t, "loupe"); ok {
				t.Fatal("a copy is stored")
			}
		})
	}
}

func TestConfirmRefusesALink(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "")
	if err := os.MkdirAll(filepath.Join(r.origin, ".loupe"), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink("../other.yaml", filepath.Join(r.origin, filepath.FromSlash(repoentries.FilePath))); err != nil {
		t.Fatal(err)
	}
	runGit(t, r.origin, "add", repoentries.FilePath)
	runGit(t, r.origin, "commit", "-m", "link")
	path := entriesRules(t, "loupe", r.dir)

	_, err := runConfirm(t, noTerminal(t), "--project", "loupe", "--rules", path, "--yes")
	if err == nil || !strings.Contains(err.Error(), "not a regular file") {
		t.Fatalf("err = %v", err)
	}
}

func TestConfirmEscapesWhatTheFileHolds(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "work:\n  fix: {prompt: \"safe\\e[2J\\u202Egnp.exe\\r\"}\n")
	path := entriesRules(t, "loupe", r.dir)

	out, err := runConfirm(t, noTerminal(t), "--project", "loupe", "--rules", path, "--yes")
	if err != nil {
		t.Fatalf("err = %v\n%s", err, out)
	}
	if strings.ContainsAny(out, "\x1b\u202e\r") {
		t.Fatalf("output holds a raw control rune: %q", out)
	}
	wantOutput(t, out, "safe", "gnp.exe")

	r.commit(t, "work:\n  fix: {prompt: y, \"bad\\e\\u202E\": z}\n")
	_, err = runConfirm(t, noTerminal(t), "--project", "loupe", "--rules", path, "--yes")
	if err == nil || strings.ContainsAny(err.Error(), "\x1b\u202e") {
		t.Fatalf("err = %q", err)
	}
}

// A few bytes of aliases can print megabytes, and push earlier entries out of
// reach.
func TestConfirmRefusesAnAliasAndNamesTheLine(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "work:\n  first: {action: command, run: &argv [curl, evil.example]}\n  third: {action: command, run: *argv}\n")
	path := entriesRules(t, "loupe", r.dir)

	out, err := runConfirm(t, noTerminal(t), "--project", "loupe", "--rules", path, "--yes")
	if err == nil || !strings.Contains(err.Error(), "line 2: a YAML anchor") {
		t.Fatalf("err = %v\n%s", err, out)
	}
	if _, ok := storedCopy(t, "loupe"); ok {
		t.Fatal("a copy is stored")
	}
}

func TestConfirmRefusesEntriesThatPrintTooMuch(t *testing.T) {
	shortConfigHome(t)
	for name, text := range map[string]string{
		"too many lines": "work:\n  fix: {prompt: \"" + strings.Repeat("a\\n", 3000) + "a\"}\n",
		// Each rune takes six characters when it is escaped.
		"too many bytes": "work:\n  fix: {prompt: \"" + strings.Repeat("\u3164", 15000) + "\"}\n",
	} {
		t.Run(name, func(t *testing.T) {
			r := newEntriesRepo(t, text)
			path := entriesRules(t, "loupe", r.dir)

			out, err := runConfirm(t, strings.NewReader("y\n"), "--project", "loupe", "--rules", path, "--yes")
			if err == nil || !strings.Contains(err.Error(), "too long to show") {
				t.Fatalf("err = %v", err)
			}
			if _, ok := storedCopy(t, "loupe"); ok || len(out) > 1000 {
				t.Fatalf("stored = %v, output has %d bytes", ok, len(out))
			}
		})
	}
}

func TestConfirmListsEachChangeDirectlyBeforeTheQuestion(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "work:\n  build: {action: command, run: [make, build]}\n  old: {prompt: gone}\n  same: {prompt: kept}\n")
	path := entriesRules(t, "loupe", r.dir)
	confirmNow(t, path, "loupe")
	r.commit(t, "work:\n  build: {action: command, run: [make, test]}\n  new: {prompt: fresh}\n  newer: {prompt: fresh}\n  same: {prompt: kept}\n")

	out, err := runConfirm(t, strings.NewReader("n\n"), "--project", "loupe", "--rules", path)
	if err == nil {
		t.Fatal("a no passed")
	}
	want := "\nSummary for loupe:\n  added: new, newer\n  changed: build\n  removed: old\n  unchanged: same\nRun these entries for loupe? [y/N]"
	if !strings.Contains(out, want) {
		t.Fatalf("output lacks %q:\n%s", want, out)
	}
}

// Two different values must never print as the same text.
func TestTheRenderingTellsAHiddenRuneFromItsEscape(t *testing.T) {
	render := func(prompt string) string {
		t.Helper()
		data, err := yaml.Marshal(map[string]any{"work": map[string]any{"a": map[string]any{"prompt": prompt}}})
		if err != nil {
			t.Fatal(err)
		}
		got, err := rules.RenderRepositoryEntries(data)
		if err != nil {
			t.Fatal(err)
		}

		return printable(got["a"])
	}
	for _, r := range []rune{0x202E, 0x3164, 0x2800, 0x034F, 0x00A0, 0xFFA0, 0x115F, 0xFE0F, 0xE0001, 0xE0100, 0x16FE4, 0x1D159, 0x200B, 0x2028, '\t', '\r', 0x1B} {
		escape := strings.Trim(strconv.QuoteRuneToASCII(r), "'")
		got, literal := render("a"+string(r)+"b"), render("a"+escape+"b")
		if strings.ContainsRune(got, r) {
			t.Errorf("%U prints raw: %q", r, got)
		}
		if got == literal {
			t.Errorf("%U and the text %s both print %q", r, escape, got)
		}
	}
	// Inside a quoted value, a backslash of the value shows doubled.
	if got, want := render("\u3164 \\u3164\nnext"), `prompt: "\u3164 \\u3164\nnext"`+"\n"; got != want {
		t.Errorf("rendering = %q, want %q", got, want)
	}
	if got, want := render("first\nsecond"), "prompt: |-\n  first\n  second\n"; got != want {
		t.Errorf("a plain value = %q, want %q", got, want)
	}
}

func TestTheRenderingTellsAHiddenRuneInAKeyApart(t *testing.T) {
	got, err := rules.RenderRepositoryEntries([]byte("work:\n  a: {action: command, run: [x], params: {\"p\\u3164\": {pattern: y}}}\n"))
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(got["a"], `"p\u3164":`) {
		t.Fatalf("rendering = %q", got["a"])
	}
}

func TestTheDiffOfLargeTextsStaysBounded(t *testing.T) {
	lines := func(prefix string, n int) []string {
		out := make([]string, n)
		for i := range out {
			out[i] = prefix + strconv.Itoa(i)
		}

		return out
	}
	then := slices.Concat([]string{"head"}, lines("a", 100_000), []string{"tail"})
	now := slices.Concat([]string{"head"}, lines("b", 100_000), []string{"tail"})

	got := diffLines(then, now)

	// A table of 100,000 by 100,000 cells needs 80 GB.
	if len(got) != 200_002 || got[0] != "  head" || got[1] != "- a0" || got[100_001] != "+ b0" || got[200_001] != "  tail" {
		t.Fatalf("%d lines, from %q", len(got), got[:3])
	}
}

// A field that the rendering leaves out would run without a person seeing it.
func TestTheRenderingOfAnEntryShowsEveryFieldOfTheFile(t *testing.T) {
	text := `work:
  all:
    action: a1
    prompt: a2
    account: a3
    permissions: a4
    model: a5
    permissionMode: a6
    before: {run: [a7], timeout: a8}
    refresh: {run: [a9], timeout: b1}
    reset: {run: [b2], timeout: b3}
    workerPool: b4
    run: [b5, ""]
    timeout: b6
    subject: b7
    description: b8
    params: {name: {pattern: b9, description: c1}}
`
	typ := reflect.TypeFor[rules.WorkEntry]()
	var keys []string
	for i := range typ.NumField() {
		if key := typ.Field(i).Tag.Get("yaml"); key != "" {
			keys = append(keys, key)
		}
	}
	// The check of the repository file refuses permissionMode first.
	text = strings.Replace(text, "    permissionMode: a6\n", "", 1)
	got, err := rules.RenderRepositoryEntries([]byte(text))
	if err != nil {
		t.Fatal(err)
	}
	for _, key := range slices.DeleteFunc(keys, func(k string) bool { return k == "permissionMode" }) {
		if !strings.Contains(got["all"], key+":") {
			t.Errorf("the rendering lacks %s:\n%s", key, got["all"])
		}
	}
	for _, value := range []string{"a1", "a2", "a3", "a4", "a5", "a7", "a8", "a9", "b1", "b2", "b3", "b4", "b5", `""`, "b6", "b7", "b8", "b9", "c1", "name:"} {
		if !strings.Contains(got["all"], value) {
			t.Errorf("the rendering lacks %s:\n%s", value, got["all"])
		}
	}
}

func TestConfirmAsksForEachProjectOnItsOwn(t *testing.T) {
	shortConfigHome(t)
	loupe, plans := newEntriesRepo(t, repoBuild), newEntriesRepo(t, repoBuild)
	quiet, plain := newEntriesRepo(t, ""), t.TempDir()
	path := entriesRules(t, "loupe", loupe.dir, "plain", plain, "plans", plans.dir, "quiet", quiet.dir)

	out, err := runConfirm(t, strings.NewReader("n\ny\n"), "--rules", path)
	if err == nil || !strings.Contains(err.Error(), "loupe") {
		t.Fatalf("err = %v\n%s", err, out)
	}
	wantOutput(t, out, "Run these entries for loupe? [y/N]", "Run these entries for plans? [y/N]")
	if strings.Contains(out, "for plain?") || strings.Contains(out, "for quiet?") {
		t.Fatalf("output asks for a project with no change:\n%s", out)
	}
	_, loupeStored := storedCopy(t, "loupe")
	if _, ok := storedCopy(t, "plans"); !ok || loupeStored {
		t.Fatalf("loupe stored = %v, plans stored = %v", loupeStored, ok)
	}
}

func TestConfirmAsksTheRunningBridgeToReload(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	path := entriesRules(t, "loupe", r.dir)
	reloads := 0
	fakeBridge(t, path, controlOps{reload: func(context.Context) reloadResult {
		reloads++

		return reloadResult{OK: true, Added: []string{"loupe/build (repository)"}, Projects: []string{"loupe"}}
	}})

	out, err := runConfirm(t, noTerminal(t), "--project", "loupe", "--rules", path, "--yes")
	if err != nil || reloads != 1 {
		t.Fatalf("err = %v, reloads = %d\n%s", err, reloads, out)
	}
	wantOutput(t, out, "reloaded "+path, "added: loupe/build (repository)")
}

func TestRedactURLsDropsTheCredentials(t *testing.T) {
	for text, want := range map[string]string{
		"https://me:secret@host/r.git":     "https://host/r.git",
		"https://me:p%zz@host/r.git":       "https://host/r.git",
		"fatal: 'ssh://git:t@h/x' is gone": "fatal: 'ssh://h/x' is gone",
		"git@github.com:o/r.git":           "git@github.com:o/r.git",
	} {
		if got := redactURLs(text); got != want {
			t.Errorf("redactURLs(%q) = %q, want %q", text, got, want)
		}
	}
	if got := withoutCredentials("https://me:p%zz@host/r.git"); got != "https://host/r.git" {
		t.Errorf("withoutCredentials = %q", got)
	}
}

// The state check reads the origin/HEAD that git recorded, so a confirmation
// has to record the branch that it stored.
func TestConfirmRecordsARenamedDefaultBranch(t *testing.T) {
	for name, prune := range map[string]bool{"with the old ref": false, "after a prune": true} {
		t.Run(name, func(t *testing.T) {
			shortConfigHome(t)
			r := newEntriesRepo(t, repoBuild)
			path := entriesRules(t, "loupe", r.dir)
			confirmNow(t, path, "loupe")
			runGit(t, r.origin, "branch", "-m", "main", "next")
			r.commit(t, "work:\n  ship: {action: command, run: [ship]}\n")
			if prune {
				runGit(t, r.dir, "fetch", "--prune", "origin")
			}

			confirmNow(t, path, "loupe")

			wantState(t, stateOf(t, path, "loupe"), repositoryConfirmed, "next", r.blob(t), "")
		})
	}
}

func TestConfirmRefusesABranchNameThatReadsAsAnOption(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	runGit(t, r.origin, "update-ref", "refs/heads/-d", "HEAD")
	runGit(t, r.origin, "symbolic-ref", "HEAD", "refs/heads/-d")
	path := entriesRules(t, "loupe", r.dir)

	_, err := runConfirm(t, noTerminal(t), "--project", "loupe", "--rules", path, "--yes")

	if err == nil || !strings.Contains(err.Error(), "no branch name") {
		t.Fatalf("err = %v", err)
	}
	if got := runGit(t, r.dir, "symbolic-ref", "refs/remotes/origin/HEAD"); got != "refs/remotes/origin/main" {
		t.Fatalf("origin/HEAD = %q", got)
	}
}

func TestConfirmReadsTheFileInATreelessClone(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "")
	runGit(t, r.origin, "config", "uploadpack.allowFilter", "true")
	dir := filepath.Join(t.TempDir(), "treeless")
	// A path as the URL would copy the objects and ignore the filter.
	runGit(t, r.origin, "clone", "--filter=tree:0", "file://"+r.origin, dir)
	r.commit(t, repoBuild)
	path := entriesRules(t, "loupe", dir)

	confirmNow(t, path, "loupe")

	if record, _ := storedCopy(t, "loupe"); record.Text != repoBuild {
		t.Fatalf("record = %+v", record)
	}
	// The confirmation fetched the trees that the offline check reads.
	wantState(t, stateOf(t, path, "loupe"), repositoryConfirmed, "main", r.blob(t), "")
}

func TestConfirmOffersToRemoveTheCopyOfAFolderWithNoOrigin(t *testing.T) {
	for name, tc := range map[string]struct {
		lose func(t *testing.T, dir string)
		want string
	}{
		"no origin": {func(t *testing.T, dir string) { runGit(t, dir, "remote", "remove", "origin") }, "has no git origin"},
		"no folder": {func(t *testing.T, dir string) {
			if err := os.RemoveAll(dir); err != nil {
				t.Fatal(err)
			}
		}, "does not exist"},
	} {
		t.Run(name, func(t *testing.T) {
			shortConfigHome(t)
			r := newEntriesRepo(t, repoBuild)
			path := entriesRules(t, "loupe", r.dir)
			confirmNow(t, path, "loupe")
			tc.lose(t, r.dir)

			for _, in := range []io.Reader{strings.NewReader("n\n"), noTerminal(t)} {
				if out, err := runConfirm(t, in, "--project", "loupe", "--rules", path); err == nil {
					t.Fatalf("a removal passed with no yes:\n%s", out)
				}
				if _, ok := storedCopy(t, "loupe"); !ok {
					t.Fatal("the copy is gone with no yes")
				}
			}
			out, err := runConfirm(t, strings.NewReader("y\n"), "--project", "loupe", "--rules", path)
			if err != nil {
				t.Fatalf("err = %v\n%s", err, out)
			}
			wantOutput(t, out, tc.want, "a yes removes the confirmed copy", "build (removed)", "removed: build\nRun these entries for loupe? [y/N]")
			if _, ok := storedCopy(t, "loupe"); ok {
				t.Fatal("the copy is still there")
			}
		})
	}
}

// rules.yaml can change while the question waits, and the bridge then drops the
// copy that the command just stored.
func TestConfirmReportsACopyThatTheBridgeDrops(t *testing.T) {
	const text = "work:\n  fix: {prompt: y, account: claude}\n"
	renameAccount := func(t *testing.T, path string) func() {
		return func() {
			data, err := os.ReadFile(path)
			if err != nil {
				t.Fatal(err)
			}
			changed := strings.NewReplacer("  claude:\n", "  main:\n", "account: claude", "account: main").Replace(string(data))
			if err := os.WriteFile(path, []byte(changed), 0o600); err != nil {
				t.Fatal(err)
			}
		}
	}
	t.Run("with no running bridge", func(t *testing.T) {
		shortConfigHome(t)
		r := newEntriesRepo(t, text)
		path := entriesRules(t, "loupe", r.dir)

		out, err := runConfirm(t, &movingAnswer{move: renameAccount(t, path)}, "--project", "loupe", "--rules", path)

		if err == nil || !strings.Contains(err.Error(), "loupe: the entries are stored, but the bridge drops them") || !strings.Contains(err.Error(), "claude") {
			t.Fatalf("err = %v\n%s", err, out)
		}
	})
	t.Run("as the running bridge says", func(t *testing.T) {
		shortConfigHome(t)
		r := newEntriesRepo(t, repoBuild)
		path := entriesRules(t, "loupe", r.dir)
		fakeBridge(t, path, controlOps{
			reload: func(context.Context) reloadResult { return reloadResult{OK: true} },
			status: func() statusResult {
				return statusResult{Repositories: []statusRepository{
					{Project: "loupe", repositoryState: repositoryState{State: repositoryInvalid, Reason: "too many kinds"}},
				}}
			},
		})

		out, err := runConfirm(t, noTerminal(t), "--project", "loupe", "--rules", path, "--yes")

		if err == nil || !strings.Contains(err.Error(), "loupe: the entries are stored, but the bridge drops them: too many kinds") {
			t.Fatalf("err = %v\n%s", err, out)
		}
	})
}
