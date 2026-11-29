package rules

import (
	"bytes"
	"cmp"
	"errors"
	"fmt"
	"maps"
	"os"
	"slices"
	"strings"
	"unicode/utf8"

	"go.yaml.in/yaml/v3"

	"github.com/loupe-ac/loupe/cli/internal/config"
	"github.com/loupe-ac/loupe/cli/internal/event"
	"github.com/loupe-ac/loupe/cli/internal/repoentries"
)

// RepositoryText is the confirmed repository file of one project, or why the
// bridge could not read it.
type RepositoryText struct {
	Text []byte
	Err  error
}

// repositoryFile is the repository file as written.
type repositoryFile struct {
	Work map[string]WorkEntry `yaml:"work"`
}

// ParseWith is Parse with the repository file of each project of repo, by slug.
// A repository entry comes before each entry of the rule file for its project.
// A project that the rule file does not map is ignored. When the file of a
// project fails a check, the set drops the repository entries of that project
// alone, and RepositoryProblems says why.
func ParseWith(data []byte, defaults Defaults, repo map[string]RepositoryText) (*Set, error) {
	repo = maps.Clone(repo)
	problems := map[string]string{}
	dropped := map[string]RepositoryText{}
	// Each pass with a fault drops at least one project, so the loop ends. A
	// pass reports each fault at once, because two files can each be needed for
	// the rule file to be valid, so adding them one at a time could not work.
	for {
		s, faults, err := parseLayers(data, defaults, repo, dropped)
		if len(faults) == 0 {
			if err != nil {
				return nil, withDropped(err, problems)
			}
			for slug, notes := range s.setAside {
				problems[slug] += "; " + strings.Join(notes, "; ")
			}
			s.repoProblems = problems

			return s, nil
		}
		for slug, fault := range faults {
			problems[slug] = fault.Error()
			dropped[slug] = repo[slug]
			delete(repo, slug)
		}
	}
}

// withDropped adds each dropped repository file to the error of the rule file,
// because a dropped file can be why the rule file is not valid.
func withDropped(err error, problems map[string]string) error {
	errs := []error{err}
	for _, slug := range slices.Sorted(maps.Keys(problems)) {
		errs = append(errs, fmt.Errorf("the bridge also dropped the repository entries of project %s: %s", slug, problems[slug]))
	}

	return errors.Join(errs...)
}

// ParseStored is ParseWith with the confirmed repository entries of the setup,
// which every check of a rule file on disk needs.
func ParseStored(data []byte, defaults Defaults) (*Set, error) {
	repo, err := ConfirmedEntries(data)
	if err != nil {
		return nil, err
	}

	return ParseWith(data, defaults, repo)
}

// NewlyDropped maps each project whose repository entries after drops, and
// before keeps, to the reason. A nil before keeps each of them.
func NewlyDropped(before, after *Set) map[string]string {
	out := after.RepositoryProblems()
	if before != nil {
		for slug := range before.repoProblems {
			delete(out, slug)
		}
	}

	return out
}

// ConfirmedEntries reads the confirmed copy of each project that the rule file
// maps. It reads one file for each project, so a store it cannot read is the
// problem of each project and never fails the load.
func ConfirmedEntries(data []byte) (map[string]RepositoryText, error) {
	f, _, err := decodeFile(data)
	if err != nil {
		// ParseWith reports the fault of the rule file.
		return nil, nil
	}
	dir, err := config.Dir()
	if err != nil {
		return nil, err
	}
	out := map[string]RepositoryText{}
	for slug := range f.Projects {
		if !event.SlugPattern.MatchString(slug) {
			continue
		}
		record, err := repoentries.Read(dir, slug)
		switch {
		case errors.Is(err, os.ErrNotExist):
		case err != nil:
			out[slug] = RepositoryText{Err: err}
		default:
			out[slug] = RepositoryText{Text: []byte(record.Text)}
		}
	}

	return out, nil
}

// mayList reports whether a repository file lists a kind. A file whose list
// cannot be read may list any kind.
func mayList(text RepositoryText) func(kind string) bool {
	anyKind := func(string) bool { return true }
	if text.Err != nil {
		return anyKind
	}
	// As the check of the file does, skip each empty document.
	docs := yaml.NewDecoder(bytes.NewReader(text.Text))
	for {
		var doc map[string]any
		if docs.Decode(&doc) != nil {
			return anyKind
		}
		if doc == nil {
			continue
		}
		value, present := doc["work"]
		work, ok := value.(map[string]any)
		if !present || value != nil && !ok {
			return anyKind
		}

		return func(kind string) bool {
			_, listed := work[kind]

			return listed
		}
	}
}

// checkRepository checks the repository file of one project against the rule
// file, and fills each entry as checkProjectWork does. It runs before any
// experiment attaches, so it reads each machine entry as written.
func (s *Set) checkRepository(slug string, text RepositoryText, declaredPools map[string]WorkerPool, pools map[string]int, known, declared []string) (map[string]WorkEntry, error) {
	if text.Err != nil {
		return nil, text.Err
	}
	var f repositoryFile
	root, err := repoentries.Decode(text.Text, &f)
	if err != nil {
		return nil, fmt.Errorf("%s: %w", repoentries.FilePath, err)
	}
	out := map[string]WorkEntry{}
	var errs []error
	for _, kind := range slices.Sorted(maps.Keys(f.Work)) {
		w := f.Work[kind]
		label := fmt.Sprintf("repository work %q", kind)
		if err := checkWork(kind, &w); err != nil {
			errs = append(errs, fmt.Errorf("%s: %w", label, err))
		}
		machine, listed := s.projectWork[slug][kind]
		if !listed {
			machine, listed = s.work[kind]
		}
		// With appPrompts, a kind that the rule file does not list runs a worker.
		machineWorker := machine.Action == "" && (listed || s.appPrompts)
		if w.Action == ActionCommand && utf8.RuneCountInString(w.Timeout) > maxReportTimeout {
			errs = append(errs, fmt.Errorf("%s: timeout is longer than %d characters", label, maxReportTimeout))
		}
		inherit(&w, machine)
		errs = append(errs, s.checkEntryAccounts([]any{"work", kind}, label+": ", &w, declared, root)...)
		account := func(e WorkEntry) Account { return s.accounts[cmp.Or(e.Account, s.fileDefaults.Account)] }
		// One of the two applies: an entry with a level, or one without.
		for _, err := range []error{
			checkRepositoryLevel(w, machine, account(w), account(machine), s.fileDefaults.Permissions),
			checkRepositoryDefault(w, machine, s.accounts, s.fileDefaults),
			checkRepositoryBare(w, machineWorker),
		} {
			if err != nil {
				at := cmp.Or(lineOf(root, "work", kind, "permissions"), lineOf(root, "work", kind))
				errs = append(errs, fmt.Errorf("%s%s: %w", at, label, err))
			}
		}
		if w.Action == "" {
			if err := checkPool(w.WorkerPool, declaredPools, pools, known, s.maxWorkers); err != nil {
				errs = append(errs, fmt.Errorf("%s: %w", label, err))
			}
			// A nil map of fields always builds.
			w.schema, _ = resultSchema(nil)
		}
		out[kind] = w
	}
	if len(errs) > 0 {
		return nil, fmt.Errorf("%s: %w", repoentries.FilePath, errors.Join(errs...))
	}

	return out, nil
}

// inherit fills each setting that a repository entry leaves out from the entry
// of the rule file that it replaces, as far as its action takes the setting.
func inherit(w *WorkEntry, machine WorkEntry) {
	if w.Action != "" && w.Action != ActionInteractive {
		return
	}
	w.Account = cmp.Or(w.Account, machine.Account)
	w.Model = cmp.Or(w.Model, machine.Model)
	w.Permissions = cmp.Or(w.Permissions, machine.Permissions)
	if w.Action == "" {
		w.WorkerPool = cmp.Or(w.WorkerPool, machine.WorkerPool)
	}
}

// permissionRank orders the levels. A word that is no level has no rank.
var permissionRank = map[string]int{PermissionsReadOnly: 1, PermissionsWorkspace: 2, PermissionsFull: 3}

// checkRepositoryLevel refuses a level that is not provably as tight as what
// the rule file gives. repo has its inherited settings. machine is the entry of
// the rule file as written, or zero, and fallback is defaults.permissions. A
// repository command entry names no level, so it passes.
func checkRepositoryLevel(repo, machine WorkEntry, repoAccount, machineAccount Account, fallback string) error {
	level := repo.Permissions
	if repo.Action == ActionCommand || level == "" || level == PermissionsReadOnly {
		return nil
	}
	most := machine.Permissions
	// An interactive session never reads defaults. The mode of an account beats
	// defaults, and no level bounds what that mode allows.
	interactive := repo.Action == ActionInteractive || machine.Action == ActionInteractive
	if most == "" && !interactive && repoAccount.PermissionMode == "" && machineAccount.PermissionMode == "" {
		most = fallback
	}
	if most == "" {
		return fmt.Errorf("permissions %q: rules.yaml names no level that bounds this kind, so a repository entry can set %s only", level, PermissionsReadOnly)
	}
	if permissionRank[level] == 0 || permissionRank[level] > permissionRank[most] {
		return fmt.Errorf("permissions %q is looser than %q in rules.yaml, and a repository can only keep or lower the level", level, most)
	}

	return nil
}

// checkRepositoryDefault checks a repository agent entry that ends with no
// level, as checkRepositoryLevel checks one with a level. Its account and the
// defaults then give its mode. It reads no bridge flag, so each load agrees.
func checkRepositoryDefault(repo, machine WorkEntry, accounts map[string]Account, defaults FileDefaults) error {
	if repo.Action == ActionCommand || repo.Permissions != "" {
		return nil
	}
	if repo.Action == "" && machine.Action == ActionInteractive {
		return fmt.Errorf("rules.yaml runs this kind as an interactive session with no level, and a worker with no level runs unattended on the defaults; set permissions: %s, or keep action: %s", PermissionsReadOnly, ActionInteractive)
	}
	name, machineName := cmp.Or(repo.Account, defaults.Account), cmp.Or(machine.Account, defaults.Account)
	account, declared := accounts[name]
	// An account that is not declared has an error of its own.
	if name == machineName || !declared {
		return nil
	}
	machineAccount := accounts[machineName]
	interactive := repo.Action == ActionInteractive
	mode := func(a Account) string { return modeOf(a, "", defaults.Permissions, "", interactive) }
	// Two modes that neither file names are unknown, so they are never equal.
	if account.Harness == machineAccount.Harness && mode(account) != "" && mode(account) == mode(machineAccount) {
		return nil
	}
	// defaults.permissions gives both workers one level, on any harness. An
	// interactive session never reads it.
	if !interactive && account.PermissionMode == "" && machineAccount.PermissionMode == "" && permissionRank[defaults.Permissions] > 0 {
		return nil
	}

	return fmt.Errorf("account %q can run this entry with a looser mode than account %q of rules.yaml; set permissions: %s, drop account, or set a level on the entry of rules.yaml", name, machineName, PermissionsReadOnly)
}

// checkRepositoryBare refuses an interactive entry with no level that replaces
// a worker. Such a session takes its mode from the folder settings, and a flag
// of the bridge can limit a worker that no file limits. repo has its inherited
// settings, so a level of the machine entry is in it.
func checkRepositoryBare(repo WorkEntry, machineWorker bool) error {
	if repo.Action != ActionInteractive || repo.Permissions != "" || !machineWorker {
		return nil
	}

	return fmt.Errorf("rules.yaml runs a worker for this kind, and an interactive session with no level takes its mode from the folder settings; set permissions: %s, or set a level on the entry of rules.yaml", PermissionsReadOnly)
}

// launchFaults names each project whose repository lists an interactive entry,
// when the rule file has no command that opens a terminal.
func (s *Set) launchFaults(c LaunchConfig) map[string]error {
	out := map[string]error{}
	if len(c.Command) > 0 {
		return out
	}
	for slug, entries := range s.repoWork {
		var kinds []string
		for _, kind := range slices.Sorted(maps.Keys(entries)) {
			if entries[kind].Action == ActionInteractive {
				kinds = append(kinds, kind)
			}
		}
		if len(kinds) > 0 {
			out[slug] = fmt.Errorf("%s: launch.command is required for action: %s, which repository work %s sets, and rules.yaml has none", repoentries.FilePath, ActionInteractive, strings.Join(kinds, ", "))
		}
	}

	return out
}

// RepositoryProblems maps each project whose repository entries the set dropped
// to the reason.
func (s *Set) RepositoryProblems() map[string]string {
	return maps.Clone(s.repoProblems)
}

// RepositoryWorkKinds lists the kinds the repository of a project lists, in
// name order.
func (s *Set) RepositoryWorkKinds(slug string) []string {
	return slices.Sorted(maps.Keys(s.repoWork[slug]))
}
