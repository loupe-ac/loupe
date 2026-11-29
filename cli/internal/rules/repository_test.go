package rules

import (
	"cmp"
	"errors"
	"fmt"
	"maps"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/config"
	"github.com/loupe-ac/loupe/cli/internal/repoentries"
)

// repoAccounts declares claude, the default, then other, and strong, whose own
// permissionMode skips every check.
const repoAccounts = `accounts:
  claude:
    harness: claude-code
  other:
    harness: claude-code
    configDir: /tmp/other
  strong:
    harness: claude-code
    permissionMode: bypassPermissions
defaults:
  account: claude
  permissions: workspace
workerPools:
  quick: {size: 1}
`

// machineFile maps loupe and plans. projects holds the lines under loupe, and
// rest follows the shared work map.
func machineFile(t *testing.T, loupe, rest string) string {
	t.Helper()

	return repoAccounts + "projects:\n  loupe:\n    dir: " + t.TempDir() + "\n" + loupe + "  plans:\n    dir: " + t.TempDir() + "\n" + rest
}

const sharedFix = "work:\n  fix:\n    prompt: Shared fix.\n"

func texts(bySlug map[string]string) map[string]RepositoryText {
	out := map[string]RepositoryText{}
	for slug, text := range bySlug {
		out[slug] = RepositoryText{Text: []byte(text)}
	}

	return out
}

// parseRepo parses a machine file with the repository text of each project, and
// resolves loupe and plans.
func parseRepo(t *testing.T, machine string, repo map[string]string) *Set {
	t.Helper()
	s, err := ParseWith([]byte(machine), Defaults{}, texts(repo))
	if err != nil {
		t.Fatalf("ParseWith: %v", err)
	}
	if err := s.Check(t.Context(), columnsServer(t, map[string]string{"loupe": loupeColumns, "plans": otherColumns})); err != nil {
		t.Fatal(err)
	}

	return s
}

func noProblems(t *testing.T, s *Set) {
	t.Helper()
	if got := s.RepositoryProblems(); len(got) != 0 {
		t.Fatalf("RepositoryProblems = %v", got)
	}
}

// droppedFor reports that the repository layer of loupe alone is gone, for a
// reason that holds want.
func droppedFor(t *testing.T, s *Set, want string) {
	t.Helper()
	got := s.RepositoryProblems()
	if len(got) != 1 || !strings.Contains(got["loupe"], want) {
		t.Fatalf("RepositoryProblems = %q, want loupe with %q", got, want)
	}
	if kinds := s.RepositoryWorkKinds("loupe"); len(kinds) != 0 {
		t.Fatalf("RepositoryWorkKinds = %v", kinds)
	}
}

func effective(t *testing.T, s *Set, slug, kind string) WorkEntry {
	t.Helper()
	w, ok := s.WorkEntryFor(slug, kind)
	if !ok {
		t.Fatalf("no entry %s for %s", kind, slug)
	}

	return w
}

func TestARepositoryEntryComesBeforeTheProjectAndTheSharedEntry(t *testing.T) {
	loupe := "    work:\n      implement:\n        prompt: Project implement.\n      review:\n        prompt: Project review.\n"
	s := parseRepo(t, machineFile(t, loupe, sharedFix+"  implement:\n    prompt: Shared implement.\n"), map[string]string{
		"loupe": "work:\n  implement:\n    prompt: Repository implement.\n  deploy:\n    prompt: Repository deploy.\n",
	})
	noProblems(t, s)

	for kind, want := range map[string]struct {
		prompt string
		layer  Layer
		own    bool
	}{
		"implement": {"Repository implement.", LayerRepository, true},
		"deploy":    {"Repository deploy.", LayerRepository, true},
		"review":    {"Project review.", LayerProject, true},
		"fix":       {"Shared fix.", "", false},
	} {
		if got := effective(t, s, "loupe", kind).Prompt; got != want.prompt {
			t.Errorf("%s = %q", kind, got)
		}
		w, layer, own := s.OwnEntryFor("loupe", kind)
		if own != want.own || layer != want.layer || own && w.Prompt != want.prompt {
			t.Errorf("OwnEntryFor(%s) = %q, %q, %v", kind, w.Prompt, layer, own)
		}
	}
	if got := s.RepositoryWorkKinds("loupe"); !slices.Equal(got, []string{"deploy", "implement"}) {
		t.Fatalf("RepositoryWorkKinds = %v", got)
	}
	// Another project reads the machine file alone.
	if got := effective(t, s, "plans", "implement").Prompt; got != "Shared implement." {
		t.Fatalf("plans implement = %q", got)
	}
	m := s.MatchWork(requestFor(projectID, "implement"))
	if m.Skip != Run || !strings.HasPrefix(m.Prompt, "Repository implement.") {
		t.Fatalf("match = %+v", m)
	}
	if m := s.MatchWork(requestFor(otherProjectID, "deploy")); m.Skip != NoRule {
		t.Fatalf("plans deploy = %+v", m)
	}
}

func TestACoveredCopyIsALayerOfItsOwn(t *testing.T) {
	loupe := "    experiments:\n      trial:\n        covers: [fix]\n        baseline: a\n        variants:\n          - {name: a, weight: 1, model: opus}\n"
	s := parseRepo(t, machineFile(t, loupe, sharedFix), nil)

	if _, layer, own := s.OwnEntryFor("loupe", "fix"); !own || layer != LayerCovered {
		t.Fatalf("layer = %q, %v", layer, own)
	}
}

func TestARepositoryOnlyKindIsAdvertisedAndItsAccountsAreReported(t *testing.T) {
	s := parseRepo(t, machineFile(t, "", sharedFix), map[string]string{
		"loupe": "work:\n  triage:\n    prompt: x\n    account: other\n  session:\n    action: interactive\n    prompt: y\n  digest:\n    prompt: z\n    subject: analysis\n",
		"plans": "work:\n  ship:\n    action: command\n    run: [ship]\n",
	})
	if got := s.RepositoryProblems(); !strings.Contains(got["loupe"], "launch.command") {
		t.Fatalf("RepositoryProblems = %v", got)
	}

	s = parseRepo(t, "launch:\n  command: [term, '{script}']\n"+machineFile(t, "", sharedFix), map[string]string{
		"loupe": "work:\n  triage:\n    prompt: x\n    account: other\n  session:\n    action: interactive\n    prompt: y\n  digest:\n    prompt: z\n    subject: analysis\n",
		"plans": "work:\n  ship:\n    action: command\n    run: [ship]\n",
	})
	noProblems(t, s)
	for _, kind := range []string{"triage", "session", "inbox-item:session", "analysis:digest", "ship", "fix"} {
		if got := s.WorkKindsOn(); !slices.Contains(got, kind) {
			t.Errorf("WorkKindsOn = %v, lacks %s", got, kind)
		}
	}
	if got := s.WorkKinds(); !slices.Equal(got, []string{"digest", "fix", "session", "ship", "triage"}) {
		t.Errorf("WorkKinds = %v", got)
	}
	if got := s.AccountKinds("other"); !slices.Equal(got, []string{"triage"}) {
		t.Errorf("AccountKinds = %v", got)
	}
	for _, capability := range []string{CapabilityWorkRequests, CapabilityInteractive, CapabilitySession, "subject-analysis"} {
		if got := s.Capabilities(); !slices.Contains(got, capability) {
			t.Errorf("Capabilities = %v, lacks %s", got, capability)
		}
	}
	if got := s.UsedAccounts(); !slices.Equal(got, []string{"claude", "other"}) {
		t.Errorf("UsedAccounts = %v", got)
	}
	if got := s.UsedAccountsFor("plans"); !slices.Equal(got, []string{"claude"}) {
		t.Errorf("UsedAccountsFor(plans) = %v", got)
	}
	if !s.HasInteractive() || !s.HasWork() {
		t.Error("HasInteractive or HasWork is false")
	}
}

func TestAHiddenMachineEntryIsNeitherReportedNorAdvertised(t *testing.T) {
	loupe := "    work:\n      review:\n        prompt: x\n        account: other\n        subject: analysis\n"
	s := parseRepo(t, machineFile(t, loupe, sharedFix), map[string]string{
		"loupe": "work:\n  review:\n    prompt: y\n    account: claude\n",
	})
	noProblems(t, s)

	if got := s.UsedAccounts(); !slices.Equal(got, []string{"claude"}) {
		t.Errorf("UsedAccounts = %v", got)
	}
	if got := s.AccountKinds("other"); len(got) != 0 {
		t.Errorf("AccountKinds = %v", got)
	}
	if got := s.WorkKindsOn(); slices.Contains(got, "analysis:review") || !slices.Contains(got, "review") {
		t.Errorf("WorkKindsOn = %v", got)
	}
	if got := s.Capabilities(); slices.Contains(got, "subject-analysis") {
		t.Errorf("Capabilities = %v", got)
	}
}

func TestARepositoryEntryTakesWhatItLeavesOutFromTheMachineEntry(t *testing.T) {
	launch := "launch:\n  command: [term, '{script}']\n"
	loupe := "    work:\n      own:\n        prompt: x\n        account: other\n        model: opus\n        permissions: read-only\n        workerPool: quick\n"
	shared := sharedFix + "  talk:\n    prompt: x\n    account: other\n    model: opus\n    permissions: read-only\n    workerPool: quick\n"
	s := parseRepo(t, launch+machineFile(t, loupe, shared), map[string]string{
		"loupe": "work:\n  own:\n    prompt: r\n  talk:\n    action: interactive\n    prompt: r\n  fix:\n    prompt: r\n",
		"plans": "work:\n  talk:\n    action: command\n    run: [make]\n",
	})
	noProblems(t, s)

	w := effective(t, s, "loupe", "own")
	if w.Account != "other" || w.Model != "opus" || w.Permissions != PermissionsReadOnly || w.WorkerPool != "quick" || w.RunSettings().PermissionMode != "plan" {
		t.Errorf("own = %+v", w)
	}
	if m := s.MatchWork(requestFor(projectID, "own")); m.Account != "other" || m.Model != "opus" || m.PermissionMode != "plan" || m.Pool != "quick" {
		t.Errorf("match = %+v", m)
	}
	w = effective(t, s, "loupe", "talk")
	if w.Account != "other" || w.Model != "opus" || w.Permissions != PermissionsReadOnly || w.WorkerPool != "" {
		t.Errorf("interactive = %+v", w)
	}
	w = effective(t, s, "plans", "talk")
	if w.Account != "" || w.Model != "" || w.Permissions != "" || w.WorkerPool != "" {
		t.Errorf("command = %+v", w)
	}
	w = effective(t, s, "loupe", "fix")
	if w.Account != "" || w.RunSettings().Account != "claude" || w.RunSettings().PermissionMode != "auto" {
		t.Errorf("usual defaults = %+v", w)
	}
}

func TestARepositoryEntryOverridesTheAccountTheModelAndThePool(t *testing.T) {
	s := parseRepo(t, machineFile(t, "    work:\n      review:\n        prompt: x\n        account: claude\n        model: opus\n", sharedFix), map[string]string{
		"loupe": "work:\n  review:\n    prompt: y\n    account: other\n    model: sonnet\n    workerPool: quick\n",
	})
	noProblems(t, s)

	m := s.MatchWork(requestFor(projectID, "review"))
	if m.Account != "other" || m.ConfigDir != "/tmp/other" || m.Model != "sonnet" || m.Pool != "quick" {
		t.Fatalf("match = %+v", m)
	}
}

// The level of a repository entry must be provably no looser than what the
// machine file gives.
func TestARepositoryCanKeepOrLowerThePermissionsOnly(t *testing.T) {
	strong := Account{PermissionMode: "bypassPermissions"}
	worker := func(level string) WorkEntry { return WorkEntry{Permissions: level} }
	talk := func(level string) WorkEntry { return WorkEntry{Action: ActionInteractive, Permissions: level} }
	command := WorkEntry{Action: ActionCommand}
	for name, tc := range map[string]struct {
		repo, machine               WorkEntry
		repoAccount, machineAccount Account
		fallback                    string
		pass                        bool
	}{
		"lower":                                      {repo: worker("read-only"), machine: worker("full"), pass: true},
		"lower by one":                               {repo: worker("workspace"), machine: worker("full"), pass: true},
		"equal":                                      {repo: worker("full"), machine: worker("full"), pass: true},
		"higher than the entry":                      {repo: worker("full"), machine: worker("workspace"), fallback: "full"},
		"higher than read-only":                      {repo: worker("workspace"), machine: worker("read-only"), fallback: "full"},
		"read-only against nothing":                  {repo: worker("read-only"), repoAccount: strong, machineAccount: strong, pass: true},
		"no level at all":                            {repo: worker(""), repoAccount: strong, fallback: "read-only", pass: true},
		"equal to the default":                       {repo: worker("workspace"), fallback: "workspace", pass: true},
		"higher than the default":                    {repo: worker("full"), fallback: "workspace"},
		"no machine level":                           {repo: worker("workspace")},
		"the machine account has a mode":             {repo: worker("workspace"), machineAccount: strong, fallback: "full"},
		"the repository account has a mode":          {repo: worker("workspace"), repoAccount: strong, fallback: "full"},
		"the entry beats the account mode":           {repo: worker("workspace"), machine: worker("workspace"), repoAccount: strong, machineAccount: strong, pass: true},
		"interactive ignores the default":            {repo: talk("workspace"), fallback: "full"},
		"interactive under its own level":            {repo: talk("workspace"), machine: talk("full"), pass: true},
		"interactive under a worker level":           {repo: talk("workspace"), machine: worker("workspace"), pass: true},
		"interactive over a bare worker":             {repo: talk("workspace"), machine: worker(""), fallback: "full"},
		"worker over a bare interactive":             {repo: worker("workspace"), machine: talk(""), fallback: "full"},
		"read-only interactive":                      {repo: talk("read-only"), pass: true},
		"worker over a command, under the default":   {repo: worker("workspace"), machine: command, fallback: "workspace", pass: true},
		"worker over a command, above the default":   {repo: worker("full"), machine: command, fallback: "workspace"},
		"a command takes no level":                   {repo: command, machine: worker("read-only"), pass: true},
		"a machine level that is no level":           {repo: worker("workspace"), machine: worker("everything"), fallback: "full"},
		"a default that is no level":                 {repo: worker("workspace"), fallback: "everything"},
		"a repository level that is not read-only":   {repo: worker("everything"), machine: worker("full")},
		"interactive over a bare interactive":        {repo: talk("workspace"), machine: talk(""), fallback: "full"},
		"inherited full of an interactive, a worker": {repo: worker("full"), machine: talk("full"), fallback: "read-only", pass: true},
	} {
		t.Run(name, func(t *testing.T) {
			err := checkRepositoryLevel(tc.repo, tc.machine, tc.repoAccount, tc.machineAccount, tc.fallback)
			if (err == nil) != tc.pass {
				t.Fatalf("err = %v, want pass %v", err, tc.pass)
			}
		})
	}
}

// An agent entry with no level runs what its account and the defaults give, so
// that mode must be provably no looser than the machine side.
func TestARepositoryEntryWithNoLevelNeverRunsALooserDefault(t *testing.T) {
	accounts := map[string]Account{
		"claude": {Harness: HarnessClaudeCode},
		"other":  {Harness: HarnessClaudeCode},
		"plan":   {Harness: HarnessClaudeCode, PermissionMode: "plan"},
		"plan2":  {Harness: HarnessClaudeCode, PermissionMode: "plan"},
		"auto":   {Harness: HarnessClaudeCode, PermissionMode: "auto"},
		"bypass": {Harness: HarnessClaudeCode, PermissionMode: "bypassPermissions"},
		"codex":  {Harness: HarnessCodex},
		"codex2": {Harness: HarnessCodex},
	}
	worker := func(account string) WorkEntry { return WorkEntry{Account: account} }
	talk := func(account string) WorkEntry { return WorkEntry{Action: ActionInteractive, Account: account} }
	leveled := func(account string) WorkEntry { return WorkEntry{Account: account, Permissions: PermissionsReadOnly} }
	command := WorkEntry{Action: ActionCommand}
	for name, tc := range map[string]struct {
		repo, machine WorkEntry
		// account is defaults.account, and claude when empty.
		account, fallback, want string
	}{
		"a worker over a bare interactive":                {repo: worker(""), machine: talk(""), want: "set permissions: read-only, or keep action: interactive"},
		"a worker over a bare interactive, with defaults": {repo: worker(""), machine: talk(""), fallback: "read-only", want: "set permissions: read-only, or keep action: interactive"},
		"read-only over a bare interactive":               {repo: leveled(""), machine: talk(""), fallback: "full"},
		"a level of its own":                              {repo: leveled("bypass")},
		"an interactive over a bare interactive":          {repo: talk(""), machine: talk("")},
		"a command over a bare interactive":               {repo: command, machine: talk("")},
		"the same account":                                {repo: worker("bypass"), machine: worker("bypass")},
		"the default account by name":                     {repo: worker("claude"), machine: worker("")},

		"another account under the defaults":      {repo: worker("other"), machine: worker(""), fallback: "workspace"},
		"another harness under the defaults":      {repo: worker("codex"), machine: worker(""), fallback: "workspace"},
		"another harness from codex":              {repo: worker("other"), machine: worker("codex"), fallback: "full"},
		"another harness with no defaults":        {repo: worker("codex"), machine: worker(""), want: "set permissions: read-only, drop account"},
		"another harness with no defaults, back":  {repo: worker("claude"), machine: worker("codex"), want: "drop account"},
		"the same harness with no defaults":       {repo: worker("other"), machine: worker(""), want: "drop account"},
		"codex to codex with no defaults":         {repo: worker("codex2"), machine: worker("codex")},
		"a looser account mode":                   {repo: worker("bypass"), machine: worker(""), fallback: "workspace", want: "drop account"},
		"a machine account mode that goes away":   {repo: worker("other"), machine: worker("plan"), fallback: "full", want: "drop account"},
		"two account modes that differ":           {repo: worker("auto"), machine: worker("plan"), fallback: "full", want: "drop account"},
		"two equal account modes":                 {repo: worker("plan2"), machine: worker("plan")},
		"an account mode that the defaults give":  {repo: worker("auto"), machine: worker(""), fallback: "workspace"},
		"a new kind on the default account":       {repo: worker(""), fallback: "full"},
		"a new kind on a looser account":          {repo: worker("bypass"), fallback: "workspace", want: "drop account"},
		"a new kind on an account that is full":   {repo: worker("bypass"), fallback: "full"},
		"a new kind under a default account mode": {repo: worker("other"), account: "plan", fallback: "full", want: "drop account"},
		"over a command, on a looser account":     {repo: worker("bypass"), machine: command, fallback: "workspace", want: "drop account"},
		"over a command, under the defaults":      {repo: worker("other"), machine: command, fallback: "workspace"},

		// An interactive session takes no mode from an account or the defaults.
		"an interactive on another account":                   {repo: talk("bypass"), machine: talk(""), want: "drop account"},
		"an interactive on one account":                       {repo: talk("bypass"), machine: talk("bypass")},
		"an interactive over a worker, the same harness":      {repo: talk("bypass"), machine: worker(""), want: "drop account"},
		"an interactive on another harness":                   {repo: talk("codex"), machine: talk(""), want: "drop account"},
		"an interactive on another harness, with defaults":    {repo: talk("codex"), machine: talk(""), fallback: "workspace", want: "drop account"},
		"an interactive new kind on another harness":          {repo: talk("codex"), fallback: "workspace", want: "drop account"},
		"an account that is not declared has an error of own": {repo: worker("nope"), machine: worker("")},
	} {
		t.Run(name, func(t *testing.T) {
			defaults := FileDefaults{Account: cmp.Or(tc.account, "claude"), Permissions: tc.fallback}
			err := checkRepositoryDefault(tc.repo, tc.machine, accounts, defaults)
			if tc.want == "" && err != nil || tc.want != "" && (err == nil || !strings.Contains(err.Error(), tc.want)) {
				t.Fatalf("err = %v, want %q", err, tc.want)
			}
		})
	}
}

func TestAnEntryWithNoLevelIsCheckedOnEachLoadAlike(t *testing.T) {
	// With no defaults.permissions, a flag of plan would make both modes equal.
	// The check reads no flag, so each bridge drops the copy.
	machine := strings.Replace(machineFile(t, "", sharedFix), "  permissions: workspace\n", "", 1)
	machine = strings.Replace(machine, "bypassPermissions", "plan", 1)
	repo := texts(map[string]string{"loupe": "work:\n  fix: {prompt: y, account: strong}\n"})
	for _, flags := range []Defaults{{}, {PermissionMode: "plan"}} {
		s, err := ParseWith([]byte(machine), flags, repo)
		if err != nil {
			t.Fatal(err)
		}
		droppedFor(t, s, `line 2: repository work "fix"`)
	}
}

func TestAWorkerWithNoLevelNeverReplacesABareInteractive(t *testing.T) {
	machine := "launch:\n  command: [term, '{script}']\n" + machineFile(t, "", sharedFix+"  talk: {action: interactive, prompt: x}\n")
	droppedFor(t, parseRepo(t, machine, map[string]string{"loupe": "work:\n  talk: {prompt: y}\n"}), "keep action: interactive")
	noProblems(t, parseRepo(t, machine, map[string]string{"loupe": "work:\n  talk: {prompt: y, permissions: read-only}\n"}))
}

func TestAConfirmedCopyAboveALoweredMachineLevelIsDropped(t *testing.T) {
	repo := map[string]string{"loupe": "work:\n  review:\n    prompt: y\n    permissions: workspace\n"}
	machine := func(level string) string {
		return machineFile(t, "    work:\n      review:\n        prompt: x\n        permissions: "+level+"\n", sharedFix)
	}
	noProblems(t, parseRepo(t, machine("workspace"), repo))

	s := parseRepo(t, machine("read-only"), repo)
	droppedFor(t, s, `line 4: repository work "review": permissions "workspace"`)
	if w := effective(t, s, "loupe", "review"); w.Prompt != "x" || w.Permissions != PermissionsReadOnly {
		t.Fatalf("review = %+v", w)
	}
}

func TestAnOmittedLevelInheritsTheReadOnlyOfTheMachine(t *testing.T) {
	s := parseRepo(t, machineFile(t, "", sharedFix+"    permissions: read-only\n"), map[string]string{"loupe": "work:\n  fix:\n    prompt: y\n    account: strong\n"})
	noProblems(t, s)

	if m := s.MatchWork(requestFor(projectID, "fix")); m.PermissionMode != "plan" || m.Permissions != PermissionsReadOnly {
		t.Fatalf("match = %+v", m)
	}
}

func TestAnAccountWithAModeLetsARepositoryNameReadOnlyAlone(t *testing.T) {
	text := func(level string) map[string]string {
		return map[string]string{"loupe": "work:\n  fix:\n    prompt: y\n    account: strong\n    permissions: " + level + "\n"}
	}
	droppedFor(t, parseRepo(t, machineFile(t, "", sharedFix), text("workspace")), "read-only")
	noProblems(t, parseRepo(t, machineFile(t, "", sharedFix), text("read-only")))
}

func TestABrokenCopyDropsTheRepositoryLayerOfItsProjectAlone(t *testing.T) {
	for name, tc := range map[string]struct{ text, want string }{
		"text that does not parse":   {"work: [\n", ".loupe/bridge.yaml: "},
		"an experiments block":       {"work: {}\nexperiments: {}\n", "line 2"},
		"permissionMode":             {"work:\n  a:\n    prompt: x\n    permissionMode: auto\n", "line 4"},
		"an unknown field":           {"work:\n  a:\n    prompt: x\n    bogus: 1\n", "line 4: field bogus"},
		"no prompt":                  {"work:\n  a: {}\n", `repository work "a": prompt is required`},
		"a bad kind":                 {"work:\n  Bad_Kind: {prompt: x}\n", `repository work "Bad_Kind"`},
		"an undefined account":       {"work:\n  a:\n    prompt: x\n    account: nope\n", `line 4: repository work "a": account "nope" is not in accounts`},
		"an undefined pool":          {"work:\n  a: {prompt: x, workerPool: nope}\n", `workerPool "nope"`},
		"a command with an account":  {"work:\n  a: {action: command, run: [x], account: other}\n", "account names agent behaviour"},
		"a command with a bad param": {"work:\n  a: {action: command, run: ['{nope}']}\n", "unknown placeholder"},
		"a level that is no level":   {"work:\n  a: {prompt: x, permissions: all}\n", `permissions "all" is not`},
	} {
		t.Run(name, func(t *testing.T) {
			text := tc.text
			s := parseRepo(t, machineFile(t, "    work:\n      review:\n        prompt: Machine review.\n", sharedFix), map[string]string{
				"loupe": text,
				"plans": "work:\n  deploy: {prompt: x}\n",
			})
			droppedFor(t, s, tc.want)
			if got := effective(t, s, "loupe", "review").Prompt; got != "Machine review." {
				t.Fatalf("review = %q", got)
			}
			if got := s.WorkKinds(); !slices.Equal(got, []string{"deploy", "fix", "review"}) {
				t.Fatalf("WorkKinds = %v", got)
			}
		})
	}
}

func TestACopyTheStoreCannotReadIsTheProblemOfItsProject(t *testing.T) {
	s, err := ParseWith([]byte(machineFile(t, "", sharedFix)), Defaults{}, map[string]RepositoryText{"loupe": {Err: errors.New("disk says no")}})
	if err != nil {
		t.Fatal(err)
	}
	droppedFor(t, s, "disk says no")
}

func TestACopyOfAProjectTheFileDoesNotMapIsIgnored(t *testing.T) {
	s := parseRepo(t, machineFile(t, "", sharedFix), map[string]string{"elsewhere": "work: [", "also": "work:\n  deploy: {prompt: x}\n"})
	noProblems(t, s)
	if got := s.WorkKinds(); !slices.Equal(got, []string{"fix"}) {
		t.Fatalf("WorkKinds = %v", got)
	}
}

// The failures that depend on the whole file drop the copy that causes them.
func TestACopyThatBreaksTheWholeFileIsDroppedAlone(t *testing.T) {
	good := "work:\n  deploy: {prompt: x}\n"
	trial := "    experiments:\n      trial:\n        covers: [fix]\n        baseline: a\n        variants:\n          - {name: a, weight: 1, model: opus}\n"
	noSlot := strings.Replace(repoAccounts, "quick: {size: 1}", "quick: {size: 3}", 1)
	for name, tc := range map[string]struct{ machine, text, want string }{
		"an interactive entry with no launch command": {machineFile(t, "", sharedFix), "work:\n  talk: {action: interactive, prompt: x}\n", "launch.command is required"},
		"a project experiment over a command":         {machineFile(t, trial, sharedFix), "work:\n  fix: {action: command, run: [make]}\n", `experiment "trial": covers kind "fix"`},
		"a default pool with no slot": {
			noSlot + "projects:\n  loupe:\n    dir: " + t.TempDir() + "\n  plans:\n    dir: " + t.TempDir() + "\nwork:\n  fix: {prompt: x, workerPool: quick}\n",
			"work:\n  talk: {prompt: x}\n", "the default pool has no slot",
		},
	} {
		t.Run(name, func(t *testing.T) {
			// The pool of the good copy has a slot in each machine file.
			s := parseRepo(t, tc.machine, map[string]string{"loupe": tc.text, "plans": strings.Replace(good, "prompt: x", "prompt: x, workerPool: quick", 1)})
			droppedFor(t, s, tc.want)
			if _, ok := s.WorkEntryFor("plans", "deploy"); !ok {
				t.Fatal("the copy of plans is gone")
			}
		})
	}
}

// coveredByBoth is a machine file that is valid only with both copies, because
// each project covers a kind that only its repository lists.
func coveredByBoth(t *testing.T) string {
	t.Helper()
	trial := func(name string) string {
		return "    experiments:\n      " + name + ":\n        covers: [triage]\n        baseline: a\n        variants:\n          - {name: a, weight: 1, model: opus}\n"
	}

	return repoAccounts + "projects:\n  loupe:\n    dir: " + t.TempDir() + "\n" + trial("one") + "  plans:\n    dir: " + t.TempDir() + "\n" + trial("two") +
		"  third:\n    dir: " + t.TempDir() + "\n"
}

func TestAFileThatOnlyItsCopiesMakeValidLosesTheBrokenCopyAlone(t *testing.T) {
	triage := "work:\n  triage: {prompt: x}\n"
	s, err := ParseWith([]byte(coveredByBoth(t)), Defaults{}, texts(map[string]string{"loupe": triage, "plans": triage, "third": "work: ["}))
	if err != nil {
		t.Fatal(err)
	}
	if got := slices.Collect(maps.Keys(s.RepositoryProblems())); !slices.Equal(got, []string{"third"}) {
		t.Fatalf("RepositoryProblems = %v", s.RepositoryProblems())
	}
}

func TestAMachineFileThatStaysInvalidReturnsItsOwnErrorAndEachDroppedCopy(t *testing.T) {
	_, err := ParseWith([]byte(repoAccounts+"projects:\n  loupe:\n    dir: "+t.TempDir()+"\n"), Defaults{}, texts(map[string]string{"loupe": "work: ["}))
	if err == nil || !strings.Contains(err.Error(), "the rule file has no work") || !strings.Contains(err.Error(), "repository entries of project loupe") {
		t.Fatalf("err = %v", err)
	}
	_, err = ParseWith([]byte("bogus: 1\n"), Defaults{}, texts(map[string]string{"loupe": "work: {}\n"}))
	if err == nil || !strings.Contains(err.Error(), "field bogus") || strings.Contains(err.Error(), "repository") {
		t.Fatalf("err = %v", err)
	}
}

func TestACopyAloneGivesAFileItsWork(t *testing.T) {
	machine := repoAccounts + "projects:\n  loupe:\n    dir: " + t.TempDir() + "\n"
	if _, err := ParseWith([]byte(machine), Defaults{}, texts(map[string]string{"loupe": "work:\n  fix: {prompt: x}\n"})); err != nil {
		t.Fatal(err)
	}
	if _, err := ParseWith([]byte(machine), Defaults{}, texts(map[string]string{"loupe": "work: {}\n"})); err == nil {
		t.Fatal("a file with no work passed")
	}
}

func TestAProjectExperimentCoversARepositoryEntry(t *testing.T) {
	trial := "    experiments:\n      trial:\n        covers: [fix, triage]\n        baseline: a\n        variants:\n          - {name: a, weight: 1, permissions: full}\n"
	s := parseRepo(t, machineFile(t, trial+"    work:\n      fix: {prompt: Project fix.}\n", sharedFix), map[string]string{
		"loupe": "work:\n  fix: {prompt: Repository fix., permissions: read-only}\n  triage: {prompt: x}\n",
	})
	noProblems(t, s)

	for _, kind := range []string{"fix", "triage"} {
		w, layer, _ := s.OwnEntryFor("loupe", kind)
		if layer != LayerRepository || w.experiment == nil || w.experiment.Name != "trial" {
			t.Fatalf("%s = %q %+v", kind, layer, w.experiment)
		}
	}
	m := s.MatchWork(requestFor(projectID, "fix"))
	if m.Experiment == nil || !strings.HasPrefix(m.Prompt, "Repository fix.") {
		t.Fatalf("match = %+v", m)
	}
	// A variant is a setting of the machine, so it can name a looser level.
	if got := m.ApplyVariant(m.Experiment.Variants[0]); got.PermissionMode != "bypassPermissions" {
		t.Fatalf("variant = %+v", got)
	}
	if got := s.CoveredWorkKinds("loupe"); len(got) != 0 {
		t.Fatalf("CoveredWorkKinds = %v", got)
	}
	if w, _ := s.ProjectWorkEntry("loupe", "fix"); w.experiment != nil {
		t.Fatalf("the hidden project entry holds %+v", w.experiment)
	}
}

const topTrial = "experiments:\n  top:\n    covers: [fix]\n    baseline: a\n    variants:\n      - {name: a, weight: 1, model: opus}\n"

func TestWarningsReadTheEffectiveEntryAndNameItsLayer(t *testing.T) {
	onlyLoupe := func(got []string) []string {
		return slices.DeleteFunc(got, func(line string) bool { return !strings.HasPrefix(line, "project loupe:") })
	}
	for name, tc := range map[string]struct {
		loupe, repo string
		want        []string
	}{
		"a repository entry hides a machine entry with an experiment": {
			"    experiments:\n      mine:\n        covers: [fix]\n        baseline: a\n        variants:\n          - {name: a, weight: 1, model: opus}\n    work:\n      fix: {prompt: x}\n",
			"work:\n  fix: {prompt: y}\n",
			[]string{`project loupe: experiment "mine" covers repository work fix for this project, so its runs leave the top-level experiment "top"`},
		},
		"a repository command hides a project worker": {
			"    work:\n      fix: {prompt: x}\n",
			"work:\n  fix: {action: command, run: [make]}\n",
			[]string{`project loupe: repository work fix runs without the variants of experiment "top", which covers the shared entry only`},
		},
		"a project experiment on a repository entry": {
			"    experiments:\n      mine:\n        covers: [fix]\n        baseline: a\n        variants:\n          - {name: a, weight: 1, model: opus}\n",
			"work:\n  fix: {prompt: y}\n",
			[]string{`project loupe: experiment "mine" covers repository work fix for this project, so its runs leave the top-level experiment "top"`},
		},
		"a repository entry hides a shared entry with a top-level experiment": {
			"",
			"work:\n  fix: {prompt: y}\n",
			[]string{`project loupe: repository work fix runs without the variants of experiment "top", which covers the shared entry only; add an experiments: block under the project to run a trial on it`},
		},
		"a missing file of a repository entry": {
			"",
			"work:\n  review: {prompt: y, before: {run: [bin/x]}}\n",
			[]string{"project loupe: repository work review before runs bin/x, which does not exist in "},
		},
	} {
		t.Run(name, func(t *testing.T) {
			s, err := ParseWith([]byte(machineFile(t, tc.loupe, sharedFix+topTrial)), Defaults{}, texts(map[string]string{"loupe": tc.repo}))
			if err != nil {
				t.Fatal(err)
			}
			noProblems(t, s)
			got := onlyLoupe(s.Warnings())
			if len(got) != len(tc.want) {
				t.Fatalf("Warnings =\n%s", strings.Join(got, "\n"))
			}
			for i := range got {
				// The command warning ends here, with no advice to add a trial.
				if name == "a repository command hides a project worker" && got[i] != tc.want[i] {
					t.Fatalf("warning = %q, want %q", got[i], tc.want[i])
				}
				if !strings.HasPrefix(got[i], tc.want[i]) {
					t.Fatalf("warning = %q, want %q", got[i], tc.want[i])
				}
			}
		})
	}
}

// A hidden project entry must not lend its experiment, or its listing, to a
// warning.
func TestWarningsSaySilentAboutAHiddenMachineEntry(t *testing.T) {
	s := parseRepo(t, machineFile(t, "    work:\n      review: {prompt: x, before: {run: [bin/hidden]}}\n", sharedFix), map[string]string{
		"loupe": "work:\n  review: {prompt: y}\n",
	})
	for _, line := range s.Warnings() {
		if strings.HasPrefix(line, "project loupe:") {
			t.Fatalf("warning = %q", line)
		}
	}
}

func TestCommandEntriesFollowTheEffectiveEntry(t *testing.T) {
	loupe := "    work:\n      ship: {action: command, run: [old]}\n      lint: {action: command, run: [lint]}\n"
	shared := "work:\n  build: {action: command, run: [make]}\n  test: {action: command, run: [make, test]}\n"
	s := parseRepo(t, machineFile(t, loupe, shared), map[string]string{
		"loupe": "work:\n  build: {prompt: x}\n  ship: {action: command, run: [new]}\n  lint: {prompt: x}\n  deploy: {action: command, run: [deploy]}\n",
		"plans": "work:\n  test: {action: command, run: [other]}\n",
	})
	noProblems(t, s)

	var got []string
	for _, c := range s.CommandEntries() {
		got = append(got, fmt.Sprintf("%s/%s %v except=%v", c.Slug, c.Name, c.Entry.Run, c.Except))
	}
	want := []string{
		"/build [make] except=[loupe]",
		"/test [make test] except=[plans]",
		"loupe/deploy [deploy] except=[]",
		"loupe/ship [new] except=[]",
		"plans/test [other] except=[]",
	}
	if !slices.Equal(got, want) {
		t.Fatalf("CommandEntries =\n%s\nwant\n%s", strings.Join(got, "\n"), strings.Join(want, "\n"))
	}
	w := requestFor(projectID, "ship")
	w.Capability, w.Run = CapabilityRunCommand, []string{"old"}
	if got := s.RunCommandRefusal(w); got != RefuseEntryChanged {
		t.Fatalf("refusal = %q", got)
	}
}

func TestLoadReadsTheConfirmedCopiesOfTheSetup(t *testing.T) {
	t.Setenv("HOME", t.TempDir())
	dir, err := config.Dir()
	if err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(t.TempDir(), FileName)
	if err := os.WriteFile(path, []byte(machineFile(t, "", sharedFix)), 0o600); err != nil {
		t.Fatal(err)
	}
	s, err := Load(path, Defaults{})
	if err != nil {
		t.Fatal(err)
	}
	noProblems(t, s)

	record := repoentries.Record{Text: "work:\n  triage: {prompt: x}\n", BlobID: "abc", ConfirmedAt: time.Now(), Via: repoentries.ViaInit}
	if err := repoentries.Write(dir, "loupe", record); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(repoentries.Dir(dir), "plans.yaml"), []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}
	s, err = Load(path, Defaults{})
	if err != nil {
		t.Fatal(err)
	}
	if got := s.RepositoryWorkKinds("loupe"); !slices.Equal(got, []string{"triage"}) {
		t.Fatalf("RepositoryWorkKinds = %v", got)
	}
	if got := s.RepositoryProblems(); len(got) != 1 || !strings.Contains(got["plans"], "decode the confirmed copy") {
		t.Fatalf("RepositoryProblems = %v", got)
	}
	if got := s.WorkKinds(); !slices.Equal(got, []string{"fix", "triage"}) {
		t.Fatalf("WorkKinds = %v", got)
	}
}
