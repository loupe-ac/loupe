// Package testhome keeps the tests of a package away from the Loupe setup of
// the machine that runs them.
package testhome

import (
	"fmt"
	"os"
	"path/filepath"
	"testing"
)

// Run runs the tests with a new, empty home folder, so the default setup holds
// no file. It must add no environment variable: a bridge that a test starts
// execs the test binary again while the environment holds a name it refuses,
// and a name added here would make that loop for ever.
func Run(m *testing.M) int {
	cache, cacheErr := os.UserCacheDir()
	userHome, homeErr := os.UserHomeDir()
	// The control socket of a bridge sits under the home folder, and its path
	// has a length limit that the temp folder of macOS can pass.
	home, err := os.MkdirTemp("/tmp", "lh")
	if err != nil {
		home, err = os.MkdirTemp("", "lh")
	}
	if err != nil {
		fmt.Fprintln(os.Stderr, err)

		return 1
	}
	defer os.RemoveAll(home)
	os.Unsetenv("LOUPE_CONFIG")
	os.Unsetenv("XDG_CONFIG_HOME")
	os.Setenv("HOME", home)
	// A test that builds keeps the Go caches. RemoveAll removes a link and
	// leaves its target.
	if now, err := os.UserCacheDir(); err == nil && cacheErr == nil {
		link(filepath.Join(cache, "go-build"), filepath.Join(now, "go-build"))
	}
	if homeErr == nil {
		link(filepath.Join(userHome, "go"), filepath.Join(home, "go"))
	}

	return m.Run()
}

// link makes to point at the folder from, when from exists and to does not.
func link(from, to string) {
	if _, err := os.Stat(from); err != nil {
		return
	}
	if _, err := os.Lstat(to); err == nil {
		return
	}
	if os.MkdirAll(filepath.Dir(to), 0o700) == nil {
		_ = os.Symlink(from, to)
	}
}
