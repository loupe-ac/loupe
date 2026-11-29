package cmd

import (
	"bufio"
	"io"
	"os"

	"golang.org/x/term"
)

// discardTypedInput drops what waits on a terminal stdin: its input queue, and
// what buffered holds of it already. Any other reader keeps its input.
func discardTypedInput(stdin io.Reader, buffered *bufio.Reader) error {
	f, ok := stdin.(*os.File)
	if !ok || !term.IsTerminal(int(f.Fd())) {
		return nil
	}
	if _, err := buffered.Discard(buffered.Buffered()); err != nil {
		return err
	}

	return flushTerminalInput(int(f.Fd()))
}

// showsToPerson reports whether somebody can read a preview on out before they
// answer. As in isTerminal, only a file has to prove that it is a terminal.
func showsToPerson(out io.Writer) bool {
	if _, ok := out.(*os.File); !ok {
		return true
	}

	return isTerminalWriter(out)
}
