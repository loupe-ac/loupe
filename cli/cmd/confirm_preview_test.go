package cmd

import (
	"bufio"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/loupe-ac/loupe/cli/internal/repoentries"
)

// logFile stands for stdout that a shell sends to a file.
func logFile(t *testing.T) *os.File {
	t.Helper()
	f, err := os.Create(filepath.Join(t.TempDir(), "log"))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = f.Close() })

	return f
}

func TestConfirmAsksNothingWhenThePreviewGoesToAFile(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	path := entriesRules(t, "loupe", r.dir)
	run := func(args ...string) (string, error) {
		log := logFile(t)
		cmd := newRootCmd()
		cmd.SetOut(log)
		cmd.SetErr(log)
		cmd.SetIn(strings.NewReader("y\n"))
		cmd.SetArgs(append([]string{"bridge", "entries", "confirm", "--project", "loupe", "--rules", path}, args...))
		err := cmd.Execute()

		return readOrEmpty(t, log.Name()), err
	}

	out, err := run()

	if _, ok := storedCopy(t, "loupe"); ok || err == nil || !strings.Contains(err.Error(), "pass --yes") || strings.Contains(out, "Run these entries") {
		t.Fatalf("stored = %v, err = %v\n%s", ok, err, out)
	}

	out, err = run("--yes")

	if _, ok := storedCopy(t, "loupe"); !ok || err != nil {
		t.Fatalf("stored = %v, err = %v\n%s", ok, err, out)
	}
	wantOutput(t, out, "build (added)")
}

func TestInitAsksNothingWhenThePreviewGoesToAFile(t *testing.T) {
	w := newEntriesWorld(t, goneBuild)
	log := logFile(t)
	cmd := newInitCmd()
	cmd.SetOut(log)
	cmd.SetErr(log)
	cmd.SetIn(bufio.NewReader(strings.NewReader("y\n")))
	cmd.SetArgs([]string{"--verbose", "--no-mcp", "--project", "dev"})

	err := cmd.Execute()

	out := readOrEmpty(t, log.Name())
	if _, ok := storedCopy(t, "dev"); ok || err != nil || w.reloads != 0 || strings.Contains(out, "Run these entries") {
		t.Fatalf("stored = %v, reloads = %d, err = %v\n%s", ok, w.reloads, err, out)
	}
	wantOutput(t, out, "build (added)", "Entries: skipped, no terminal can answer")
	wantOutput(t, whatRemains(t, out), entriesAction("to confirm the change to "+repoentries.FilePath))
}
