package rules

import (
	"os"
	"testing"

	"github.com/loupe-ac/loupe/cli/internal/testhome"
)

// Load reads the confirmed repository entries of the setup, so no test may see
// the setup of this machine.
func TestMain(m *testing.M) {
	os.Exit(testhome.Run(m))
}
