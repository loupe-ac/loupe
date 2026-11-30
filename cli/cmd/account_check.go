package cmd

import (
	"cmp"
	"context"
	"log/slog"
	"maps"
	"slices"
	"strings"
	"sync"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/api"
	harn "github.com/loupe-ac/loupe/cli/internal/harness"
	"github.com/loupe-ac/loupe/cli/internal/rules"
)

// accountCheckTimeout bounds the checks of all the accounts of a set.
const accountCheckTimeout = 60 * time.Second

// maxAccountReason is the longest reason the server takes. A longer one
// fails the whole heartbeat.
const maxAccountReason = 200

// accountResult is the check of one account, which is ready when it has no
// problem.
type accountResult struct {
	name, harness string
	// used is false for an account no rule runs on.
	used bool
	// usedIn lists the mapped projects whose effective work entries run on
	// the account.
	usedIn   []string
	problems []harn.Problem
	// expiry is what the check read about the end of the login. Its zero value
	// says the check read nothing.
	expiry harn.LoginExpiry
}

// reason joins the reasons of the problems of the whole account, and is ""
// for an account that is ready or fails for single projects alone.
func (a accountResult) reason() string {
	return a.join(func(p harn.Problem) string { return p.Reason })
}

func (a accountResult) detail() string {
	return a.join(func(p harn.Problem) string { return p.Detail })
}

func (a accountResult) join(field func(harn.Problem) string) string {
	parts := make([]string, 0, len(a.problems))
	for _, p := range a.problems {
		if p.Project == "" {
			parts = append(parts, field(p))
		}
	}

	return strings.Join(parts, "; ")
}

// cause is the cause of the first problem of the whole account that names one.
func (a accountResult) cause() string {
	for _, p := range a.problems {
		if p.Project == "" && p.Cause != "" {
			return p.Cause
		}
	}

	return ""
}

func (a accountResult) failure() rules.Failure {
	return a.failureOf("", a.reason())
}

// failureOf marks reason, which joins the problems of project, as temporary
// when each of those problems is. An empty project means the whole account.
func (a accountResult) failureOf(project, reason string) rules.Failure {
	lasting := slices.ContainsFunc(a.problems, func(p harn.Problem) bool { return p.Project == project && !p.Temporary })

	return rules.Failure{Reason: reason, Temporary: reason != "" && !lasting}
}

// projectFailures maps each project the account failed for to the failure of
// its problems.
func (a accountResult) projectFailures() map[string]rules.Failure {
	parts := map[string][]string{}
	for _, p := range a.problems {
		if p.Project != "" {
			parts[p.Project] = append(parts[p.Project], p.Reason)
		}
	}
	out := make(map[string]rules.Failure, len(parts))
	for slug, reasons := range parts {
		out[slug] = a.failureOf(slug, strings.Join(reasons, "; "))
	}

	return out
}

// checkAccounts checks the accounts of the set before the bridge knows the
// project list, so a project needs every package the store holds.
func checkAccounts(ctx context.Context, set *rules.Set) []accountResult {
	return checkAccountsWith(ctx, set, nil, nil)
}

// checkAccountsWith checks each account that the set declares with its harness,
// in every project of the set, with the environment a worker of the account gets.
// sites is the project list that tells a Codex check which plugins a project
// needs. A nil only checks every declared account.
func checkAccountsWith(ctx context.Context, set *rules.Set, sites []api.Site, only []string) []accountResult {
	ctx, cancel := context.WithTimeout(ctx, accountCheckTimeout)
	defer cancel()
	projects := map[string]string{}
	for _, slug := range set.Projects() {
		projects[slug] = set.Dir(slug)
	}
	names := set.DeclaredAccounts()
	if only != nil {
		names = slices.DeleteFunc(names, func(name string) bool { return !slices.Contains(only, name) })
	}
	used := set.UsedAccounts()
	usedIn := map[string][]string{}
	for _, slug := range set.Projects() {
		for _, name := range set.UsedAccountsFor(slug) {
			usedIn[name] = append(usedIn[name], slug)
		}
	}
	plugins := checkInputs(slices.Collect(maps.Keys(projects)), sites)
	// Each account runs in its own goroutine, so a slow one cannot use up the
	// time of the next.
	out := make([]accountResult, len(names))
	var wg sync.WaitGroup
	for i, name := range names {
		wg.Go(func() {
			out[i] = checkAccount(ctx, set, name, projects, plugins)
			out[i].used = slices.Contains(used, name)
			out[i].usedIn = usedIn[name]
		})
	}
	wg.Wait()

	return out
}

func checkAccount(ctx context.Context, set *rules.Set, name string, projects map[string]string, plugins codexCheckInputs) accountResult {
	run, _ := set.Account(name, "")
	res := accountResult{name: name, harness: harnessNameOf(run)}
	h, spec, problem := accountCheckSpec(set, name, projects)
	if problem != nil {
		res.problems = []harn.Problem{*problem}

		return res
	}
	spec.Packages, spec.MissingPackages, spec.LegacySkills = plugins.packages, plugins.missing, plugins.legacy
	if reader, ok := h.(harn.LoginExpiryChecker); ok {
		res.problems, res.expiry = reader.CheckWithExpiry(ctx, spec)
	} else {
		res.problems = h.Check(ctx, spec)
	}

	return res
}

// accountCheckSpec is the harness of an account and what a check of it takes,
// or the problem that keeps the bridge from building them.
func accountCheckSpec(set *rules.Set, name string, projects map[string]string) (harn.Harness, harn.CheckSpec, *harn.Problem) {
	run, _ := set.Account(name, "")
	h, err := harnessByName(run.Harness, run.ConfigDir, run.Profile)
	if err != nil {
		return nil, harn.CheckSpec{}, &harn.Problem{Reason: "unknown harness", Detail: err.Error()}
	}
	env, err := workerSpec{envFiles: run.EnvFiles, harnessName: run.Harness, configDir: run.ConfigDir}.accountEnv()
	if err != nil {
		return nil, harn.CheckSpec{}, &harn.Problem{Reason: "env file does not read", Detail: err.Error()}
	}

	return h, harn.CheckSpec{Account: name, ConfigDir: run.ConfigDir, Env: env, Pass: set.PassEnv(), Projects: projects}, nil
}

// harnessNameOf names the harness of an account, and Claude Code when the
// account names none.
func harnessNameOf(run rules.RunSettings) string {
	return cmp.Or(run.Harness, defaultHarness().Name())
}

// accountsOff maps each failing account to its failure. An account that no rule
// runs on turns nothing off, so it is safe to list it for the heartbeat.
func accountsOff(results []accountResult) map[string]rules.Failure {
	off := map[string]rules.Failure{}
	for _, a := range results {
		if failure := a.failure(); failure.Reason != "" {
			off[a.name] = failure
		}
	}

	return off
}

// accountCauses maps each failing account to its cause, when it names one.
func accountCauses(results []accountResult) map[string]string {
	causes := map[string]string{}
	for _, a := range results {
		if cause := a.cause(); cause != "" && a.reason() != "" {
			causes[a.name] = cause
		}
	}

	return causes
}

// nextCauses is the cause of each account of off after a recheck. A check that
// ran out of time says nothing new, so it keeps the cause, as does an account
// with no result.
func nextCauses(causes map[string]string, off map[string]rules.Failure, results []accountResult) map[string]string {
	next := map[string]string{}
	for name := range off {
		cause := causes[name]
		for _, a := range results {
			temporary := slices.ContainsFunc(a.problems, func(p harn.Problem) bool { return p.Project == "" && p.Temporary })
			if a.name == name && a.reason() != "" && (a.cause() != "" || !temporary) {
				cause = a.cause()
			}
		}
		if cause != "" {
			next[name] = cause
		}
	}

	return next
}

// projectsOff maps each account to the projects it failed for, and each of
// them to the failure. An account with no failed project has no entry.
func projectsOff(results []accountResult) map[string]map[string]rules.Failure {
	off := map[string]map[string]rules.Failure{}
	for _, a := range results {
		if projects := a.projectFailures(); len(projects) > 0 {
			off[a.name] = projects
		}
	}

	return off
}

// healOnly applies a recheck to the state of the failing accounts. It heals and
// updates failing parts, and never turns off a ready one. A check stops at a
// problem of the whole account, so such a result says nothing about a project. An
// account with no result keeps its state.
func healOnly(off map[string]rules.Failure, projectsOff map[string]map[string]rules.Failure, results []accountResult) (map[string]rules.Failure, map[string]map[string]rules.Failure) {
	nextOff := map[string]rules.Failure{}
	maps.Copy(nextOff, off)
	nextProjects := map[string]map[string]rules.Failure{}
	for account, projects := range projectsOff {
		nextProjects[account] = maps.Clone(projects)
	}
	for _, a := range results {
		failure, found := a.failure(), a.projectFailures()
		wasOff, fails := off[a.name].Reason != "", failure.Reason != ""
		switch {
		case wasOff && fails:
			nextOff[a.name] = failure

			continue
		case wasOff:
			delete(nextOff, a.name)
		case fails:
			continue
		default:
			maps.DeleteFunc(found, func(slug string, _ rules.Failure) bool { return projectsOff[a.name][slug].Reason == "" })
		}
		delete(nextProjects, a.name)
		if len(found) > 0 {
			nextProjects[a.name] = found
		}
	}

	return nextOff, nextProjects
}

// warnAccountsOff logs each failing account.
func warnAccountsOff(log *slog.Logger, results []accountResult) {
	for _, a := range results {
		if a.reason() != "" {
			log.Warn("account_failed", "account", a.name, "harness", a.harness, "unused", !a.used, "reason", a.reason(), "detail", a.detail())
		}
		for _, p := range a.problems {
			if p.Project != "" {
				log.Warn("project_failed", "account", a.name, "harness", a.harness, "unused", !a.used, "project", p.Project, "reason", p.Reason, "detail", p.Detail)
			}
		}
	}
}

// accountReports gives a row for each account the set declares, and nil when no
// check ran on the set.
func accountReports(set *rules.Set) []api.AccountReport {
	off, projectsOff, causes := set.AccountsOff(), set.ProjectsOff(), set.AccountCauses()
	expiries := set.LoginExpiries()
	if off == nil {
		return nil
	}
	reports := []api.AccountReport{}
	used := set.UsedAccounts()
	for _, name := range set.DeclaredAccounts() {
		run, _ := set.Account(name, "")
		row := api.AccountReport{Name: name, Harness: harnessNameOf(run), State: api.AccountReady, Used: slices.Contains(used, name), Kinds: nonNil(set.AccountKinds(name)), StopAt: set.StopAt(name), AppPrompts: set.RunsAppPrompts(name)}
		if at, ok := expiries[name]; ok {
			row.LoginExpiresAt = formatLoginExpiry(at)
		}
		if failure := off[name]; failure.Reason != "" {
			row.State, row.Reason, row.Cause = api.AccountFailing, cutReason(failure.Reason), causes[name]
			// A cause says what a person must do, so the row never reads as a
			// timeout that a later check can pass.
			row.Temporary = failure.Temporary && row.Cause == ""
		}
		row.FailedProjects = failedProjects(set, projectsOff[name])
		reports = append(reports, row)
	}

	return reports
}

// failedProjects lists the projects of m, which maps a slug to a failure, by
// project id, in slug order. A slug without an id leaves the list.
func failedProjects(set *rules.Set, m map[string]rules.Failure) []api.FailedProject {
	var out []api.FailedProject
	for _, slug := range slices.Sorted(maps.Keys(m)) {
		if id := set.ProjectID(slug); id != "" {
			out = append(out, api.FailedProject{ProjectID: id, Reason: cutReason(m[slug].Reason), Temporary: m[slug].Temporary})
		}
	}

	return out
}

// cutReason keeps a reason within maxAccountReason characters.
func cutReason(reason string) string {
	runes := []rune(reason)
	if len(runes) <= maxAccountReason {
		return reason
	}

	return string(runes[:maxAccountReason-1]) + "…"
}

// nonNil turns a nil slice into an empty one, so a JSON field shows as [] and not null.
func nonNil(kinds []string) []string {
	if kinds == nil {
		return []string{}
	}

	return kinds
}
