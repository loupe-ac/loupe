package cmd

import "golang.org/x/sys/unix"

func flushTerminalInput(fd int) error {
	// TIOCFLUSH takes a pointer to the queues, and TCIFLUSH names the input one.
	return unix.IoctlSetPointerInt(fd, unix.TIOCFLUSH, unix.TCIFLUSH)
}
