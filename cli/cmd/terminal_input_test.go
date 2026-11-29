//go:build linux || darwin

package cmd

import (
	"bufio"
	"bytes"
	"io"
	"os"
	"strings"
	"testing"

	"golang.org/x/sys/unix"
)

// typeAhead types text on master and waits until slave can read it.
func typeAhead(t *testing.T, master, slave *os.File, text string) {
	t.Helper()
	if _, err := master.WriteString(text); err != nil {
		t.Error(err)

		return
	}
	for {
		n, err := unix.Poll([]unix.PollFd{{Fd: int32(slave.Fd()), Events: unix.POLLIN}}, 5000)
		if err == unix.EINTR {
			continue
		}
		if err != nil || n != 1 {
			t.Errorf("the typed text did not arrive: %d, %v", n, err)
		}

		return
	}
}

// typingOutput types on the terminal while the command writes to it.
type typingOutput struct {
	bytes.Buffer
	onWrite func(text string)
}

func (w *typingOutput) Write(p []byte) (int, error) {
	w.onWrite(string(p))

	return w.Buffer.Write(p)
}

func TestConfirmIgnoresInputTypedBeforeTheQuestion(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	path := entriesRules(t, "loupe", r.dir)
	master, slave := openPty(t)
	// A line typed during the fetch, and one typed while the diff prints.
	typeAhead(t, master, slave, "y\n")
	out := &typingOutput{}
	out.onWrite = func(text string) {
		switch {
		case strings.Contains(text, "Summary for loupe:"):
			typeAhead(t, master, slave, "y\n")
		case strings.Contains(text, "Run these entries"):
			typeAhead(t, master, slave, "n\n")
		}
	}
	cmd := newRootCmd()
	cmd.SetOut(out)
	cmd.SetErr(io.Discard)
	cmd.SetIn(slave)
	cmd.SetArgs([]string{"bridge", "entries", "confirm", "--project", "loupe", "--rules", path})

	err := cmd.Execute()

	if _, ok := storedCopy(t, "loupe"); ok || err == nil || !strings.Contains(err.Error(), "nothing is confirmed") {
		t.Fatalf("input from before the question answered it: stored = %v, err = %v\n%s", ok, err, out.String())
	}
}

func TestDiscardTypedInputDropsTheBufferOfATerminalAlone(t *testing.T) {
	_, terminal := openPty(t)
	for name, tc := range map[string]struct {
		raw  io.Reader
		left int
	}{
		"a terminal": {terminal, 0},
		"a reader":   {strings.NewReader(""), 2},
	} {
		buffered := bufio.NewReader(strings.NewReader("y\n"))
		if _, err := buffered.Peek(2); err != nil {
			t.Fatal(err)
		}

		err := discardTypedInput(tc.raw, buffered)

		if err != nil || buffered.Buffered() != tc.left {
			t.Errorf("%s: buffered = %d, want %d, err = %v", name, buffered.Buffered(), tc.left, err)
		}
	}
}
