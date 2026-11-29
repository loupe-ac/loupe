package cmd

import (
	"bufio"
	"context"
	"io"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/config"
	"github.com/loupe-ac/loupe/cli/internal/repoentries"
)

const goneBuild = "work:\n  build: {action: command, run: [bin/gone]}\n"

// entriesWorld runs init in a clone. Its rule file is complete and a bridge
// runs, so only the entries step can make that bridge reload.
type entriesWorld struct {
	*initWorld
	repo      entriesRepo
	dir, path string
}

func newEntriesWorld(t *testing.T, text string) entriesWorld {
	t.Helper()
	w := newInitWorld(t, devSite())
	inRepo(t, w.server.URL)
	// init maps the working directory, which can differ by a symlink.
	dir, err := os.Getwd()
	if err != nil {
		t.Fatal(err)
	}
	r := newEntriesRepo(t, text)
	runGit(t, dir, "clone", r.origin, ".")
	r.dir = dir
	w.gitClean = true
	path, err := defaultRulesPath()
	if err != nil {
		t.Fatal(err)
	}
	writeFile(t, path, "autoUpdate: false\n")
	if out, err := runInitCmd(t, "n\n", "--no-mcp", "--project", "dev"); err != nil {
		t.Fatalf("the first run: %v\n%s", err, out)
	}
	w.bridgeUp, w.bridgeStarts, w.reloads = true, 0, 0

	return entriesWorld{w, r, dir, path}
}

// run runs init for the dev project with answers on a terminal.
func (w entriesWorld) run(t *testing.T, answers string) string {
	t.Helper()
	out, err := runInitCmd(t, answers, "--no-mcp", "--project", "dev")
	if err != nil {
		t.Fatalf("init: %v\n%s", err, out)
	}

	return out
}

func (w entriesWorld) runWithInput(t *testing.T, in io.Reader) string {
	t.Helper()
	out, err := runInitWithIn(t, in, "--no-mcp", "--project", "dev")
	if err != nil {
		t.Fatalf("init: %v\n%s", err, out)
	}

	return out
}

// confirm confirms what origin holds now, through init.
func (w entriesWorld) confirm(t *testing.T) {
	t.Helper()
	w.run(t, "y\n")
	if _, ok := storedCopy(t, "dev"); !ok {
		t.Fatal("no copy is stored")
	}
	w.reloads = 0
}

func answers(text string) func(*testing.T) io.Reader {
	return func(*testing.T) io.Reader { return bufio.NewReader(strings.NewReader(text)) }
}

func whatRemains(t *testing.T, out string) string {
	t.Helper()
	i := strings.Index(out, "What remains:")
	if i < 0 {
		return ""
	}

	return out[i:]
}

func entriesAction(rest string) string {
	return "Run `loupe bridge entries confirm --project dev` " + rest
}

func TestInitConfirmsTheRepositoryEntriesAfterAYes(t *testing.T) {
	w := newEntriesWorld(t, goneBuild)

	out := w.run(t, "y\n")

	wantOutput(t, out, "build (added)", "Run these entries for dev? [y/N]", "Entries: done, stored the confirmed "+repoentries.FilePath, "Bridge: done, it reloaded")
	record, ok := storedCopy(t, "dev")
	if !ok || record.Via != repoentries.ViaInit || record.Text != goneBuild || record.BlobID != w.repo.blob(t) {
		t.Fatalf("record = %+v, stored = %v", record, ok)
	}
	if w.reloads != 1 || w.bridgeStarts != 0 {
		t.Errorf("reloads = %d, starts = %d, want 1 and 0", w.reloads, w.bridgeStarts)
	}
	last := whatRemains(t, out)
	if !strings.Contains(last, "Fix the run command of the work entry build in "+repoentries.FilePath) {
		t.Errorf("the bridge check does not read the confirmed entries:\n%s", out)
	}
	if strings.Contains(last, "to confirm the change") {
		t.Errorf("a confirmed change still waits:\n%s", last)
	}

	out = w.run(t, "")
	if !strings.Contains(out, "Entries: skipped, the confirmed copy is the "+repoentries.FilePath+" of origin/main") {
		t.Errorf("a confirmed file is not quiet:\n%s", out)
	}
	if strings.Contains(out, "Run these entries") || w.reloads != 1 {
		t.Errorf("the second run asked or reloaded: reloads = %d\n%s", w.reloads, out)
	}
}

func TestInitKeepsTheAnswersOfTheLaterQuestions(t *testing.T) {
	w := newEntriesWorld(t, goneBuild)
	writeFile(t, w.path, strings.Replace(readOrEmpty(t, w.path), "autoUpdate: false\n", "", 1))

	out := w.run(t, "n\ny\n")

	if _, ok := storedCopy(t, "dev"); !ok {
		t.Errorf("the second answer is lost:\n%s", out)
	}
	if body := readOrEmpty(t, w.path); !strings.Contains(body, "autoUpdate: false") {
		t.Errorf("rules:\n%s", body)
	}
}

// A stop at a later question would leave a stored copy that no bridge read.
func TestInitAsksNothingBetweenTheStoreAndTheReload(t *testing.T) {
	w := newEntriesWorld(t, goneBuild)
	writeFile(t, w.path, strings.Replace(readOrEmpty(t, w.path), "autoUpdate: false\n", "", 1))

	out := w.run(t, "n\ny\n")

	at := 0
	for _, want := range []string{"Turn on automatic updates?", "Run these entries for dev?", "Entries: done", "Bridge: done, it reloaded"} {
		i := strings.Index(out[at:], want)
		if i < 0 {
			t.Fatalf("%q is missing or out of order:\n%s", want, out)
		}
		at += i
	}
}

func TestInitLeavesAHandSetDefaultBranch(t *testing.T) {
	for name, tc := range map[string]struct{ file, answer string }{
		"a yes":   {goneBuild, "y\n"},
		"a no":    {goneBuild, "n\n"},
		"no file": {"", ""},
	} {
		t.Run(name, func(t *testing.T) {
			w := newEntriesWorld(t, tc.file)
			handSet(t, w.repo, "develop")

			w.run(t, tc.answer)

			if got := recordedDefaultBranch(context.Background(), w.dir); got != "develop" {
				t.Fatalf("origin/HEAD = %q", got)
			}
			if tc.answer == "y\n" {
				wantState(t, stateOf(t, w.path, "dev"), repositoryConfirmed, "main", w.repo.blob(t), "")
			}
		})
	}
}

// With no record and no set-head, the state would read the branch of git.
func TestInitConfirmsNothingWhenItCannotRecordTheFetch(t *testing.T) {
	w := newEntriesWorld(t, goneBuild)
	handSet(t, w.repo, "develop")
	configDir, err := config.Dir()
	if err != nil {
		t.Fatal(err)
	}
	records := filepath.Join(configDir, fetchRecordFolder)
	if err := os.RemoveAll(records); err != nil {
		t.Fatal(err)
	}
	writeFile(t, records, "no folder")

	out := w.run(t, "y\n")

	wantOutput(t, out, "Entries: failed, could not record the fetch")
	wantOutput(t, whatRemains(t, out), entriesAction("to confirm the entries, because init confirmed nothing."))
	if _, ok := storedCopy(t, "dev"); ok || strings.Contains(out, "Run these entries") || w.reloads != 0 {
		t.Errorf("stored = %v, reloads = %d\n%s", ok, w.reloads, out)
	}
	if got := recordedDefaultBranch(context.Background(), w.dir); got != "develop" {
		t.Errorf("origin/HEAD = %q", got)
	}
}

// The test name and the temp folder are short, because both are part of the
// path of the control socket.
func TestInitDrop(t *testing.T) {
	const dropped = "The running bridge runs no entry of " + repoentries.FilePath
	says := func(reason string) statusResult {
		return statusResult{Repositories: []statusRepository{
			{Project: "dev", repositoryState: repositoryState{State: repositoryInvalid, Reason: reason}},
		}}
	}
	t.Run("bridge", func(t *testing.T) {
		t.Setenv("TMPDIR", "/tmp")
		w := newEntriesWorld(t, goneBuild)
		fakeBridge(t, w.path, statusOps(says("its check \x1b[2J refuses it")))

		out := w.run(t, "y\n")

		wantOutput(t, whatRemains(t, out), dropped, `its check \x1b[2J refuses it`)
		// A later run stores nothing, and the bridge still drops the copy.
		wantOutput(t, whatRemains(t, w.run(t, "")), dropped)
	})
	t.Run("both", func(t *testing.T) {
		t.Setenv("TMPDIR", "/tmp")
		w := newEntriesWorld(t, goneBuild)
		configDir, err := config.Dir()
		if err != nil {
			t.Fatal(err)
		}
		bad := "hooks: []\nwork: {}\n"
		w.repo.commit(t, bad)
		w.storeUnchecked(t, configDir, bad)
		fakeBridge(t, w.path, statusOps(says("bad")))

		last := whatRemains(t, w.run(t, ""))

		if strings.Contains(last, dropped) || strings.Count(last, "The bridge runs no entry of the file") != 1 {
			t.Errorf("want the line of the bridge check alone:\n%s", last)
		}
	})
}

func TestInitConfirmsNothingWithoutAYes(t *testing.T) {
	for name, tc := range map[string]struct {
		in      func(t *testing.T) io.Reader
		step    string
		because string
	}{
		"a no":        {answers("n\n"), "Entries: skipped, you did not say yes", "because you did not say yes."},
		"an Enter":    {answers("\n"), "Entries: skipped, you did not say yes", "because you did not say yes."},
		"no terminal": {func(t *testing.T) io.Reader { return noTerminal(t) }, "Entries: skipped, no terminal can answer", "because init has no terminal to ask you."},
	} {
		t.Run(name, func(t *testing.T) {
			w := newEntriesWorld(t, goneBuild)

			out := w.runWithInput(t, tc.in(t))

			wantOutput(t, out, "build (added)", tc.step)
			if _, ok := storedCopy(t, "dev"); ok || w.reloads != 0 {
				t.Errorf("stored = %v, reloads = %d, want nothing", ok, w.reloads)
			}
			last := whatRemains(t, out)
			if want := entriesAction("to confirm the change to " + repoentries.FilePath + ", " + tc.because); strings.Count(last, want) != 1 {
				t.Errorf("what remains lacks %q:\n%s", want, last)
			}
			if strings.Contains(out, "bin/gone does not exist") || strings.Contains(out, "--yes") {
				t.Errorf("output:\n%s", out)
			}
		})
	}
}

func TestInitOffersToRemoveTheCopyOfARemovedFile(t *testing.T) {
	w := newEntriesWorld(t, goneBuild)
	w.confirm(t)
	w.repo.remove(t)

	out := w.run(t, "n\n")
	wantOutput(t, whatRemains(t, out), entriesAction("to confirm the change"))
	if _, ok := storedCopy(t, "dev"); !ok {
		t.Fatal("a no removed the copy")
	}

	out = w.run(t, "y\n")
	wantOutput(t, out, "Entries: done, removed the confirmed copy")
	if _, ok := storedCopy(t, "dev"); ok || w.reloads != 1 {
		t.Errorf("stored = %v, reloads = %d", ok, w.reloads)
	}
}

func TestInitOffersToRemoveTheCopyOfAFolderWithNoOrigin(t *testing.T) {
	w := newEntriesWorld(t, goneBuild)
	w.confirm(t)
	runGit(t, w.dir, "remote", "remove", "origin")

	out := w.run(t, "y\n")

	wantOutput(t, out, "has no git origin, so a yes removes the confirmed copy", "Entries: done, removed the confirmed copy")
}

func TestInitListsAFailedFetchWhenTheProjectHasARepositoryFile(t *testing.T) {
	for name, confirmed := range map[string]bool{"a file on the last fetched ref": false, "a confirmed copy": true} {
		t.Run(name, func(t *testing.T) {
			w := newEntriesWorld(t, goneBuild)
			if confirmed {
				w.confirm(t)
			}
			runGit(t, w.dir, "remote", "set-url", "origin", filepath.Join(t.TempDir(), "gone"))
			if confirmed {
				// The ref of the new origin holds no file, so the copy is the sign.
				runGit(t, w.dir, "update-ref", "-d", "refs/remotes/origin/main")
			}

			out := w.run(t, "y\n")

			wantOutput(t, out, "Entries: failed, could not fetch")
			want := entriesAction("to confirm the entries, because init could not fetch " + repoentries.FilePath + ". The Entries step above says why.")
			wantOutput(t, whatRemains(t, out), want)
			if strings.Contains(out, "Run these entries") || w.reloads != 0 {
				t.Errorf("init went on: reloads = %d\n%s", w.reloads, out)
			}
		})
	}
}

func TestInitListsAFailedFetchWithNoSignOfAFile(t *testing.T) {
	for name, breakOrigin := range map[string]func(t *testing.T, w entriesWorld){
		"an unreachable origin": func(t *testing.T, w entriesWorld) {
			runGit(t, w.dir, "remote", "set-url", "origin", filepath.Join(t.TempDir(), "gone"))
		},
		"an origin with no commit": func(t *testing.T, w entriesWorld) {
			empty := t.TempDir()
			runGit(t, empty, "init", "--bare")
			runGit(t, w.dir, "remote", "remove", "origin")
			runGit(t, w.dir, "remote", "add", "origin", empty)
		},
	} {
		t.Run(name, func(t *testing.T) {
			w := newEntriesWorld(t, "")
			breakOrigin(t, w)

			out := w.run(t, "")

			wantOutput(t, out, "Entries: failed, could not fetch")
			wantOutput(t, whatRemains(t, out), entriesAction("to confirm the entries, because init could not fetch "+repoentries.FilePath+". The Entries step above says why."))
		})
	}
}

func TestInitIsQuietWithNothingToConfirm(t *testing.T) {
	w := newEntriesWorld(t, "")

	out := w.run(t, "")

	wantOutput(t, out, "Entries: skipped, origin/main holds no "+repoentries.FilePath)
	if strings.Contains(out, "entries confirm") || w.reloads != 0 {
		t.Errorf("reloads = %d:\n%s", w.reloads, out)
	}

	runGit(t, w.dir, "remote", "remove", "origin")
	wantOutput(t, w.run(t, ""), "Entries: skipped, ", " has no git origin.")
}

func TestInitListsAFileThatFailsItsCheck(t *testing.T) {
	w := newEntriesWorld(t, "hooks: []\nwork: {}\n")

	out := w.run(t, "y\n")

	wantOutput(t, out, "Entries: failed, nothing is confirmed", "hooks")
	want := entriesAction("to confirm the entries, because init confirmed nothing. The Entries step above says why.")
	wantOutput(t, whatRemains(t, out), want)
	if _, ok := storedCopy(t, "dev"); ok {
		t.Fatal("a copy is stored")
	}
}

func TestInitNamesAnInvalidCopyOnce(t *testing.T) {
	w := newEntriesWorld(t, goneBuild)
	configDir, err := config.Dir()
	if err != nil {
		t.Fatal(err)
	}
	bad := "hooks: []\nwork: {}\n"
	w.repo.commit(t, bad)
	w.storeUnchecked(t, configDir, bad)

	last := whatRemains(t, w.run(t, "y\n"))

	if strings.Count(last, "loupe bridge entries confirm") != 1 || !strings.Contains(last, "The bridge runs no entry of the file") {
		t.Errorf("want the line of the bridge check alone:\n%s", last)
	}
}

// storeUnchecked stores text as the confirmed copy with no check, as a copy that a
// later rule file made invalid.
func (w entriesWorld) storeUnchecked(t *testing.T, configDir, text string) {
	t.Helper()
	err := repoentries.Write(configDir, "dev", repoentries.Record{
		Text: text, BlobID: w.repo.blob(t), OriginURL: w.repo.origin, Branch: "main",
		ConfirmedAt: time.Now(), Via: repoentries.ViaTerminal,
	})
	if err != nil {
		t.Fatal(err)
	}
}

func TestInitShowsTheEntriesWithTheirFullPaths(t *testing.T) {
	w := newEntriesWorld(t, "")
	home, err := os.UserHomeDir()
	if err != nil {
		t.Fatal(err)
	}
	w.repo.commit(t, "work:\n  build: {action: command, run: ["+home+"/bin/gone]}\n")

	out, err := runInitRaw(t, answers("n\n")(t), "--no-mcp", "--project", "dev")
	if err != nil {
		t.Fatalf("init: %v\n%s", err, out)
	}

	preview, _, _ := strings.Cut(out, "Summary for dev:")
	if !strings.Contains(preview, "- "+home+"/bin/gone") {
		t.Errorf("the preview changes what the person confirms:\n%s", out)
	}
}

func TestInitListsNoConfirmCommandForARuleFileThatItCannotRead(t *testing.T) {
	w := newEntriesWorld(t, goneBuild)
	body := readOrEmpty(t, w.path)
	// A second project, at the indent of the first, whose key is no slug.
	_, rest, _ := strings.Cut(body, "projects:\n")
	indent := rest[:len(rest)-len(strings.TrimLeft(rest, " "))]
	writeFile(t, w.path, strings.Replace(body, "projects:\n", "projects:\n"+indent+"Bad_Key: {dir: /tmp}\n", 1))

	out := w.run(t, "y\n")

	wantOutput(t, out, "Entries: failed, ", "Bad_Key")
	if strings.Contains(whatRemains(t, out), "entries confirm") {
		t.Errorf("the command would fail on the same file:\n%s", out)
	}
}
