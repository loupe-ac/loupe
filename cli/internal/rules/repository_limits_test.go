package rules

import (
	"errors"
	"fmt"
	"os"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/config"
	"github.com/loupe-ac/loupe/cli/internal/repoentries"
)

// A bare interactive session takes its mode from the folder settings, and a
// bridge flag can limit any worker, so it must not replace one.
func TestABareInteractiveNeverReplacesAWorker(t *testing.T) {
	const launch = "launch:\n  command: [term, '{script}']\n"
	const talk = "work:\n  fix: {action: interactive, prompt: p}\n"
	unlimited := func(rest string) string {
		return launch + strings.Replace(machineFile(t, "", rest), "  permissions: workspace\n", "", 1)
	}
	codex := strings.Replace(unlimited(sharedFix), "  claude:\n    harness: claude-code\n", "  claude:\n    harness: codex\n", 1)
	prompts := "appPrompts: true\nwork:\n  other: {prompt: x}\n"

	for name, machine := range map[string]string{
		"by defaults.permissions":       launch + machineFile(t, "", sharedFix),
		"by its account mode":           unlimited(sharedFix + "    account: strong\n"),
		"by the codex sandbox":          codex,
		"with no limit in a file":       unlimited(sharedFix),
		"as an app prompt with none":    unlimited(prompts),
		"by defaults, as an app prompt": launch + machineFile(t, "", prompts),
	} {
		t.Run(name, func(t *testing.T) {
			droppedFor(t, parseRepo(t, machine, map[string]string{"loupe": talk}), "set permissions: read-only")
			withLevel := "work:\n  fix: {action: interactive, prompt: p, permissions: read-only}\n"
			noProblems(t, parseRepo(t, machine, map[string]string{"loupe": withLevel}))
		})
	}
	for name, machine := range map[string]string{
		"a kind that nothing else runs":   launch + machineFile(t, "", "work:\n  other: {prompt: x}\n"),
		"a bare interactive of the rules": launch + machineFile(t, "", "work:\n  fix: {action: interactive, prompt: x}\n"),
		"a command of the rules":          launch + machineFile(t, "", "work:\n  fix: {action: command, run: [make]}\n"),
	} {
		t.Run(name, func(t *testing.T) {
			noProblems(t, parseRepo(t, machine, map[string]string{"loupe": talk}))
		})
	}
}

func TestABareInteractiveInheritsTheLevelOfTheWorkerItReplaces(t *testing.T) {
	machine := "launch:\n  command: [term, '{script}']\n" + machineFile(t, "", sharedFix+"    permissions: read-only\n")
	s := parseRepo(t, machine, map[string]string{"loupe": "work:\n  fix: {action: interactive, prompt: p}\n"})
	noProblems(t, s)

	if m := s.MatchWork(requestFor(projectID, "fix")); m.PermissionMode != "plan" {
		t.Fatalf("match = %+v", m)
	}
}

func TestARepositoryTimeoutLongerThanTheHeartbeatTakesIsRefused(t *testing.T) {
	text := func(timeout string) map[string]string {
		return map[string]string{"loupe": "work:\n  ship: {action: command, run: [make], timeout: '" + timeout + "'}\n"}
	}
	noProblems(t, parseRepo(t, machineFile(t, "", sharedFix), text("1m0.00000000000000s")))
	droppedFor(t, parseRepo(t, machineFile(t, "", sharedFix), text("1m0.000000000000000000s")), "timeout is longer than 20 characters")
}

func TestARepositoryTextThatNoCommandCanTakeIsRefused(t *testing.T) {
	for name, entry := range map[string]string{
		"a NUL byte":             `{action: command, run: ["make", "a\0b"]}`,
		"bytes that are no text": `{action: command, run: [make, !!binary /w==]}`,
	} {
		t.Run(name, func(t *testing.T) {
			droppedFor(t, parseRepo(t, machineFile(t, "", sharedFix), map[string]string{"loupe": "work:\n  ship: " + entry + "\n"}), "UTF-8 text with no NUL")
		})
	}
}

// kinds lists n worker entries, named prefix and a number.
func kinds(prefix string, n int, more string) string {
	var b strings.Builder
	b.WriteString("work:\n")
	for i := range n {
		fmt.Fprintf(&b, "  %s%d: {prompt: x%s}\n", prefix, i, more)
	}

	return b.String()
}

func droppedProjects(s *Set) []string {
	var out []string
	for slug := range s.RepositoryProblems() {
		out = append(out, slug)
	}
	slices.Sort(out)

	return out
}

func TestARepositoryPastTheWorkKindsOfAHeartbeatIsDropped(t *testing.T) {
	// The list also holds fix and the teardown that the bridge adds.
	machine := machineFile(t, "", sharedFix)
	fits := parseRepo(t, machine, map[string]string{"loupe": kinds("a", 48, "")})
	noProblems(t, fits)
	if got := len(fits.WorkKindsOn()); got != 50 {
		t.Fatalf("work kinds = %d", got)
	}

	over := parseRepo(t, machine, map[string]string{"loupe": kinds("a", 49, "")})
	droppedFor(t, over, "work kinds")
	if got := len(over.WorkKindsOn()); got != 2 {
		t.Fatalf("work kinds = %d", got)
	}

	// Projects count in name order, so the later one goes.
	for range 5 {
		both := parseRepo(t, machine, map[string]string{"loupe": kinds("a", 30, ""), "plans": kinds("b", 30, "")})
		if got := droppedProjects(both); !slices.Equal(got, []string{"plans"}) {
			t.Fatalf("dropped = %v", got)
		}
		if got := len(both.RepositoryWorkKinds("loupe")); got != 30 {
			t.Fatalf("loupe kinds = %d", got)
		}
	}
}

func TestARepositoryPastTheCapabilitiesOfAHeartbeatIsDropped(t *testing.T) {
	subjects := func(n int) string {
		var b strings.Builder
		b.WriteString("work:\n")
		for i := range n {
			fmt.Fprintf(&b, "  k%d: {prompt: x, subject: s%d}\n", i, i)
		}

		return b.String()
	}
	for _, accept := range []bool{false, true} {
		machine := machineFile(t, "", sharedFix)
		// work-requests takes one place of those left to the rule file.
		room := maxReportCapabilities - len(BridgeCapabilities) - 1
		if accept {
			machine = "acceptEntries: true\n" + machine
			room -= len(EntryCapabilities)
		}
		noProblems(t, parseRepo(t, machine, map[string]string{"loupe": subjects(room)}))
		droppedFor(t, parseRepo(t, machine, map[string]string{"loupe": subjects(room + 1)}), "capabilities")
	}
}

// The kinds of an account are some of the work kinds, so the limit of the work
// kinds also bounds each account row.
func TestTheKindsOfAnAccountStayWithinTheWorkKinds(t *testing.T) {
	machine := "launch:\n  command: [term, '{script}']\n" + machineFile(t, "", "work:\n  session: {action: interactive, prompt: x, account: other}\n")
	s := parseRepo(t, machine, map[string]string{"loupe": kinds("a", 47, ", account: other")})
	noProblems(t, s)

	if got, all := s.AccountKinds("other"), s.WorkKindsOn(); len(got) != 49 || len(all) != 50 {
		t.Fatalf("account kinds = %d, work kinds = %d", len(got), len(all))
	}
}

func TestARuleFilePastAHeartbeatLimitOnItsOwnLoadsAsBefore(t *testing.T) {
	s := parseRepo(t, machineFile(t, "", kinds("m", 60, "")), map[string]string{"loupe": "work:\n  m1: {prompt: y}\n"})
	noProblems(t, s)

	s = parseRepo(t, machineFile(t, "", kinds("m", 60, "")), map[string]string{"loupe": "work:\n  extra: {prompt: y}\n"})
	droppedFor(t, s, "work kinds")
}

const acceptFile = "acceptEntries: true\naccounts:\n  claude:\n    harness: claude-code\ndefaults:\n  account: claude\n"

func storeCopy(t *testing.T, slug, text string) {
	t.Helper()
	dir, err := config.Dir()
	if err != nil {
		t.Fatal(err)
	}
	record := repoentries.Record{Text: text, BlobID: "abc", ConfirmedAt: time.Now(), Via: repoentries.ViaTerminal}
	if err := repoentries.Write(dir, slug, record); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = repoentries.Remove(dir, slug) })
}

func refusalOf(t *testing.T, err error, reason, want string) {
	t.Helper()
	var refusal *EntryRefusal
	if !errors.As(err, &refusal) || refusal.Reason != reason || !strings.Contains(err.Error(), want) {
		t.Fatalf("err = %v, want %s with %q", err, reason, want)
	}
}

func TestAnAddOfAKindThatTheRepositoryHoldsIsRefused(t *testing.T) {
	storeCopy(t, "loupe", "work:\n  ship: {action: command, run: [make, repo]}\n")
	path := writeRules(t, acceptFile+"projects:\n  loupe:\n    dir: "+t.TempDir()+"\nwork:\n  fix:\n    prompt: x\n")
	before, _ := os.ReadFile(path)

	_, err := AddWorkEntry(path, "loupe", "ship: {action: command, run: [make]}", Defaults{})
	refusalOf(t, err, RefuseEntryExists, repoentries.FilePath)
	if after, _ := os.ReadFile(path); string(after) != string(before) {
		t.Fatalf("the file changed:\n%s", after)
	}
}

func TestAnAddWorksWhenAnExperimentCoversARepositoryKind(t *testing.T) {
	storeCopy(t, "loupe", "work:\n  triage: {prompt: y}\n")
	path := writeRules(t, acceptFile+"projects:\n  loupe:\n    dir: "+t.TempDir()+"\n    experiments:\n      trial:\n        covers: [triage]\n        baseline: a\n        variants:\n          - {name: a, weight: 1, model: opus}\n")

	if _, err := AddWorkEntry(path, "loupe", "ship: {action: command, run: [make]}", Defaults{}); err != nil {
		t.Fatalf("AddWorkEntry: %v", err)
	}
}

func TestAnAddThatBreaksAStoredCopyIsRefused(t *testing.T) {
	// The copy of plans leaves room for one more shared kind.
	storeCopy(t, "plans", kinds("a", 48, ""))
	path := writeRules(t, acceptFile+"projects:\n  loupe:\n    dir: "+t.TempDir()+"\n  plans:\n    dir: "+t.TempDir()+"\n")
	before, _ := os.ReadFile(path)
	if _, err := AddWorkEntry(path, "loupe", "ship: {action: command, run: [make]}", Defaults{}); err != nil {
		t.Fatalf("AddWorkEntry: %v", err)
	}

	_, err := AddWorkEntry(path, "loupe", "deploy: {action: command, run: [make]}", Defaults{})
	refusalOf(t, err, RefuseEntryInvalid, "plans")
	after, _ := os.ReadFile(path)
	if strings.Contains(string(after), "deploy") || string(after) == string(before) {
		t.Fatalf("file:\n%s", after)
	}
}

// trialOn is a project experiment of loupe over the kinds of covers.
func trialOn(covers string) string {
	return "    experiments:\n      trial:\n        covers: [" + covers + "]\n        baseline: a\n        variants:\n          - {name: a, weight: 1, model: opus}\n"
}

// rules.yaml can cover a kind that the repository alone lists. A dropped copy
// must not turn that into a fault of the whole file.
func TestADroppedCopyLeavesAnExperimentOnItsKindsAside(t *testing.T) {
	const looser = "work:\n  triage: {prompt: y}\n  fix: {prompt: y, permissions: full}\n"
	machine := machineFile(t, trialOn("triage, fix"), sharedFix)

	for name, tc := range map[string]struct {
		text RepositoryText
		want string
	}{
		"its own failure":                 {RepositoryText{Text: []byte(looser)}, `permissions "full"`},
		"a text that does not decode":     {RepositoryText{Text: []byte("work: [\n")}, "line "},
		"a copy that cannot be read":      {RepositoryText{Err: errors.New("denied")}, "denied"},
		"a limit of the heartbeat":        {RepositoryText{Text: []byte(kinds("a", 60, "") + "  triage: {prompt: y}\n")}, "work kinds"},
		"a kind that no experiment takes": {RepositoryText{Text: []byte("work:\n  triage: {action: command, run: [make]}\n")}, "worker entry for a card only"},
	} {
		t.Run(name, func(t *testing.T) {
			s, err := ParseWith([]byte(machine), Defaults{}, map[string]RepositoryText{"loupe": tc.text})
			if err != nil {
				t.Fatalf("ParseWith: %v", err)
			}
			droppedFor(t, s, tc.want)
			if got := s.RepositoryProblems()["loupe"]; !strings.Contains(got, `experiment "trial" of rules.yaml does not cover triage`) {
				t.Fatalf("reason = %q", got)
			}
			// The experiment still covers the kind that rules.yaml lists.
			if got := s.CoveredWorkKinds("loupe"); !slices.Equal(got, []string{"fix"}) {
				t.Fatalf("covered = %v", got)
			}
		})
	}
}

func TestAnExperimentOnAKindThatNoDroppedCopyListedStillFailsTheLoad(t *testing.T) {
	machine := machineFile(t, trialOn("triage"), sharedFix)

	for name, repo := range map[string]map[string]string{
		"no copy":                      nil,
		"a null work":                  {"loupe": "work:\n"},
		"an empty first document":      {"loupe": "---\n---\nwork:\n  fix: {prompt: y, permissions: full}\n"},
		"a good copy without the kind": {"loupe": "work:\n  other: {prompt: y}\n"},
		"a dropped copy without it":    {"loupe": "work:\n  fix: {prompt: y, permissions: full}\n"},
		"a dropped copy of another":    {"plans": "work:\n  triage: {prompt: y, permissions: full}\n"},
	} {
		t.Run(name, func(t *testing.T) {
			_, err := ParseWith([]byte(machine), Defaults{}, texts(repo))
			if err == nil || !strings.Contains(err.Error(), `covers kind "triage", and work has no entry for it`) {
				t.Fatalf("err = %v", err)
			}
		})
	}
}

// The override of a command can be what the experiment needs.
func TestADroppedOverrideOfACommandLeavesItsExperimentAside(t *testing.T) {
	machine := machineFile(t, trialOn("ship"), sharedFix+"  ship: {action: command, run: [make]}\n")

	s := parseRepo(t, machine, map[string]string{"loupe": "work:\n  ship: {prompt: y, permissions: full}\n"})

	droppedFor(t, s, `permissions "full"`)
}

// commandKinds lists n command entries under work, each line indented by
// indent.
func commandKinds(indent, prefix string, n int) string {
	var b strings.Builder
	b.WriteString(indent + "work:\n")
	for i := range n {
		fmt.Fprintf(&b, "%s  %s%d: {action: command, run: [make]}\n", indent, prefix, i)
	}

	return b.String()
}

// The heartbeat keeps the first rows and cuts the rest, so a repository could
// take a later project out of the list of Loupe.
func TestARepositoryPastTheCommandEntriesOfAHeartbeatIsDropped(t *testing.T) {
	both := parseRepo(t, machineFile(t, "", sharedFix), map[string]string{"loupe": commandKinds("", "c", 40), "plans": commandKinds("", "c", 40)})
	if got := droppedProjects(both); !slices.Equal(got, []string{"plans"}) {
		t.Fatalf("dropped = %v", got)
	}
	if got := both.RepositoryProblems()["plans"]; !strings.Contains(got, "80 command entries") {
		t.Fatalf("reason = %q", got)
	}
	if got := len(both.CommandEntries()); got != 40 {
		t.Fatalf("command entries = %d", got)
	}

	// The commands of plans come from rules.yaml here, and stay.
	machine := repoAccounts + "projects:\n  loupe:\n    dir: " + t.TempDir() + "\n  plans:\n    dir: " + t.TempDir() + "\n" + commandKinds("    ", "c", 11) + sharedFix
	noProblems(t, parseRepo(t, machine, map[string]string{"loupe": commandKinds("", "c", 39)}))
	over := parseRepo(t, machine, map[string]string{"loupe": commandKinds("", "c", 40)})
	droppedFor(t, over, "command entries")
	if got := len(over.CommandEntries()); got != 11 {
		t.Fatalf("command entries = %d", got)
	}

	// A rule file past the limit on its own drops no copy that adds no row.
	alone := machineFile(t, "", sharedFix+strings.TrimPrefix(commandKinds("", "s", 49), "work:\n")+"  s49: {action: command, run: [make]}\n  s50: {action: command, run: [make]}\n")
	noProblems(t, parseRepo(t, alone, map[string]string{"loupe": "work:\n  fix: {prompt: y}\n"}))
}
