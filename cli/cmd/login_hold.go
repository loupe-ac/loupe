package cmd

import (
	"context"
	"maps"
	"slices"
	"sync"

	"github.com/loupe-ac/loupe/cli/internal/api"
	harn "github.com/loupe-ac/loupe/cli/internal/harness"
	"github.com/loupe-ac/loupe/cli/internal/harness/claude"
	"github.com/loupe-ac/loupe/cli/internal/rules"
)

// loginHandBack is the hand-back of a run that stopped because a person must
// log in, or nil. A run that took a turn can quote the message in its own
// words, so only a run with no turn counts. Codex prints no known login
// message, and its runs count no turn.
func loginHandBack(res workerResult, harness string) *api.HandBack {
	if harness == rules.HarnessCodex || !endedShort(res) || res.hasResult || res.assistantTurn || !claude.IsLoginFailure(res.output) {
		return nil
	}

	return &api.HandBack{Cause: api.CauseLoginExpired}
}

// showsDeadLogin reports whether the run showed that a person must log in. A usage
// limit is read first, as in workOutcome.
func showsDeadLogin(res workerResult, harness string) bool {
	return limitHandBack(res) == nil && loginHandBack(res, harness) != nil
}

// isQueuedResume reports whether p is the resume of a session that a command
// asked for. It claims no work request, so no server offer can replace it.
func (p pending) isQueuedResume() bool {
	return !p.isWork() && p.continues != "" && p.spec.resume
}

// awaitsLoginLocked reports whether p is a resume that waits in the queue for
// the login of its account. The caller holds mu.
func (r *router) awaitsLoginLocked(p pending) bool {
	_, held := r.loginHolds[p.spec.account]

	return held && p.isQueuedResume()
}

// A login hold is an account that a run turned off, because its login needs a
// person. auth status can pass on such a login, so only a probe run ends the
// hold. The router keeps the holds apart from the rule set, so they live on
// through a reload. Each hold has a number, so a check that started before it
// cannot end it.

// holdLoginLocked holds the account and turns it off in the current set. It
// reports whether the account changed. The caller holds mu.
func (r *router) holdLoginLocked(account string) bool {
	set := r.rules()
	if !slices.Contains(set.DeclaredAccounts(), account) {
		return false
	}
	if r.loginHolds == nil {
		r.loginHolds = map[string]uint64{}
	}
	// A new failure gets a new number, so a check that ran before it cannot end
	// the hold.
	r.holdSeq++
	r.loginHolds[account] = r.holdSeq

	return set.TurnAccountOff(account, claude.ReasonLoginExpired, harn.CauseLogin)
}

func (r *router) loginHoldSnapshot() map[string]uint64 {
	r.mu.Lock()
	defer r.mu.Unlock()

	return maps.Clone(r.loginHolds)
}

// proveHolds probes each held account of results that passed its check, and
// rewrites the result of each held account. An account that stays held reads
// as an expired login, whatever failed, so its alert stays open. The detail
// goes to the log.
func (r *router) proveHolds(ctx context.Context, set *rules.Set, results []accountResult, holds map[string]uint64) []accountResult {
	probe := r.probeLogin
	if probe == nil {
		probe = probeAccountLogin
	}
	out := slices.Clone(results)
	var wg sync.WaitGroup
	for i := range out {
		if _, held := holds[out[i].name]; !held {
			continue
		}
		wg.Go(func() {
			a := &out[i]
			var failed *harn.Problem
			if a.reason() != "" {
				failed = &harn.Problem{Detail: a.detail()}
			} else {
				failed = probe(ctx, set, a.name)
			}
			if failed == nil {
				return
			}
			if ctx.Err() == nil {
				r.log.Info("account_probe_failed", "account", a.name, "reason", failed.Reason, "detail", failed.Detail)
			}
			projects := slices.DeleteFunc(slices.Clone(a.problems), func(p harn.Problem) bool { return p.Project == "" })
			a.problems = append([]harn.Problem{{Reason: claude.ReasonLoginExpired, Detail: failed.Detail, Cause: harn.CauseLogin}}, projects...)
		})
	}
	wg.Wait()

	return out
}

// probeAccountLogin probes the login of one account. A harness with no probe
// passes, because its check is all that can say.
func probeAccountLogin(ctx context.Context, set *rules.Set, name string) *harn.Problem {
	projects := map[string]string{}
	for _, slug := range set.Projects() {
		projects[slug] = set.Dir(slug)
	}
	h, spec, problem := accountCheckSpec(set, name, projects)
	if problem != nil {
		return problem
	}
	if prober, ok := h.(harn.LoginProber); ok {
		return prober.ProbeLogin(ctx, spec)
	}

	return nil
}

// settleHoldsLocked puts the holds on a set that a reload is about to swap in,
// with the results and the holds its checks saw. A hold that the checks proved
// ends, and one that came during the checks stays. The caller holds mu.
func (r *router) settleHoldsLocked(set *rules.Set, seen map[string]uint64) {
	declared := set.DeclaredAccounts()
	off := set.AccountsOff()
	for name, seq := range r.loginHolds {
		checked, ok := seen[name]
		switch {
		case !slices.Contains(declared, name), ok && checked == seq && off[name].Reason == "":
			delete(r.loginHolds, name)
		case !ok || checked != seq:
			set.TurnAccountOff(name, claude.ReasonLoginExpired, harn.CauseLogin)
		}
	}
}
