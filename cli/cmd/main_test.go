package cmd

import (
	"fmt"
	"os"
	"testing"

	"github.com/loupe-ac/loupe/cli/internal/envallow"
	"github.com/loupe-ac/loupe/cli/internal/testhome"
)

func TestMain(m *testing.M) {
	if os.Getenv("LOUPE_TEST_AS_CLI") != "" {
		// A test installs this binary as the loupe that a worker calls.
		if err := Execute(); err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		os.Exit(0)
	}
	os.Setenv(envallow.FilteredMarker, "")
	// rules.Load reads the confirmed repository entries of the setup, so no
	// test may see the setup of this machine.
	os.Exit(testhome.Run(m))
}
