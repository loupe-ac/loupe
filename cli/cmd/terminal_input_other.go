//go:build !darwin && !linux

package cmd

func flushTerminalInput(int) error { return nil }
