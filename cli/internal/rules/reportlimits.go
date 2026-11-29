package rules

import (
	"fmt"
	"maps"
	"slices"

	"github.com/loupe-ac/loupe/cli/internal/repoentries"
)

// BridgeCapabilities names what every bridge supports. The heartbeat sends them
// with the capabilities of the rules, so they count against the same limit.
var BridgeCapabilities = []string{"commands", "rerun-command", "session-usage", "try-now", CapabilityRunCommand, "git-identities", "waits"}

// maxReportTimeout is the longest timeout text of a command entry that the
// server takes in a heartbeat.
const maxReportTimeout = 20

// The most names of each list the server takes in a heartbeat. It refuses the
// whole heartbeat past either one.
const (
	maxReportKinds        = 50
	maxReportCapabilities = 20
)

// reportCounts gives the length of each limited list of the heartbeat with
// every account on, which is the longest a list gets. The kinds of an account
// are some of the work kinds, so they need no count of their own.
func (s *Set) reportCounts() (kinds, capabilities int) {
	capabilities = len(BridgeCapabilities) + len(s.Capabilities())
	if s.acceptEntries {
		capabilities++
	}

	return len(s.advertisedLocked()), capabilities
}

// withRepositories is s with the repository entries of repo alone.
func (s *Set) withRepositories(repo map[string]map[string]WorkEntry) *Set {
	return &Set{
		work: s.work, projectWork: s.projectWork, coveredWork: s.coveredWork, repoWork: repo,
		appPrompts: s.appPrompts, appRun: s.appRun, agentsOff: s.agentsOff,
		acceptEntries: s.acceptEntries, fileDefaults: s.fileDefaults,
	}
}

// reportFaults names the first project, in name order, whose repository entries
// push a list of the heartbeat past the limit of the server. A list that the
// rule file alone makes too long drops no project that does not add to it.
func (s *Set) reportFaults() map[string]error {
	repo := map[string]map[string]WorkEntry{}
	kinds, capabilities := s.withRepositories(repo).reportCounts()
	for _, slug := range slices.Sorted(maps.Keys(s.repoWork)) {
		repo[slug] = s.repoWork[slug]
		nextKinds, nextCapabilities := s.withRepositories(repo).reportCounts()
		var fault error
		switch {
		case nextKinds > maxReportKinds && nextKinds > kinds:
			fault = fmt.Errorf("%s: with these entries the heartbeat lists %d work kinds, and Loupe takes %d", repoentries.FilePath, nextKinds, maxReportKinds)
		case nextCapabilities > maxReportCapabilities && nextCapabilities > capabilities:
			fault = fmt.Errorf("%s: with these entries the heartbeat lists %d capabilities, and Loupe takes %d", repoentries.FilePath, nextCapabilities, maxReportCapabilities)
		}
		if fault != nil {
			return map[string]error{slug: fault}
		}
		kinds, capabilities = nextKinds, nextCapabilities
	}

	return nil
}
