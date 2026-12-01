package cmd

import (
	"context"
	"maps"
	"slices"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/rules"
)

// loginExpiryInterval is the time between two reads of the end of each login. A
// person who logs in again moves the end of an account that stays ready.
const loginExpiryInterval = 24 * time.Hour

// loginExpiryWarning is how long before the end of a login
// `loupe bridge accounts` prints its fix.
const loginExpiryWarning = 72 * time.Hour

// loginReadDue says whether the daily read of the ends is due. It compares wall
// clock times, because a machine that sleeps stops the monotonic clock. A clock
// that went back makes it due, so the read never waits more than a day.
func loginReadDue(last, now time.Time) bool {
	elapsed := now.Round(0).Sub(last.Round(0))

	return elapsed < 0 || elapsed >= loginExpiryInterval
}

func formatLoginExpiry(at time.Time) string {
	return at.UTC().Format(time.RFC3339)
}

// nextExpiries is the end of the login of each declared account after results.
// prev holds the ends before. Only a check that read a status changes one, so a
// timeout never drops it.
func nextExpiries(prev map[string]time.Time, declared []string, results []accountResult) map[string]time.Time {
	next := map[string]time.Time{}
	for _, name := range declared {
		if at, ok := prev[name]; ok {
			next[name] = at
		}
	}
	for _, a := range results {
		switch {
		case !a.expiry.Read || !slices.Contains(declared, a.name):
		case a.expiry.At.IsZero():
			delete(next, a.name)
		default:
			next[a.name] = a.expiry.At
		}
	}

	return next
}

func sameExpiries(a, b map[string]time.Time) bool {
	return maps.EqualFunc(a, b, time.Time.Equal)
}

// carriedExpiries gives the ends of old that still hold on next. An account
// that now names another harness or config folder has another login.
func carriedExpiries(old, next *rules.Set) map[string]time.Time {
	login := func(set *rules.Set, name string) [2]string {
		run, _ := set.Account(name, "")

		return [2]string{harnessNameOf(run), claudeConfigDir(set, run)}
	}
	out := old.LoginExpiries()
	maps.DeleteFunc(out, func(name string, _ time.Time) bool { return login(old, name) != login(next, name) })

	return out
}

// refreshLoginExpiries reads the end of the login of every declared account. It
// turns no account on or off, and logs no problem, because the set keeps the
// reasons it logged. kept is false for a late result, which it drops as
// recheckAccounts does. changed says an end changed. The recheck loop calls it,
// so no recheck runs beside it.
func (r *router) refreshLoginExpiries(ctx context.Context) (kept, changed bool) {
	set := r.rules()
	check := r.recheck
	if check == nil {
		check = r.checkNamedAccounts
	}
	results := check(ctx, set, nil)

	r.mu.Lock()
	if ctx.Err() != nil || r.shut() || r.reloading || r.rules() != set {
		r.mu.Unlock()

		return false, false
	}
	prev := set.LoginExpiries()
	next := nextExpiries(prev, set.DeclaredAccounts(), results)
	if sameExpiries(prev, next) {
		r.mu.Unlock()

		return true, false
	}
	set.SetLoginExpiries(next)
	heartbeat := r.heartbeat
	r.mu.Unlock()

	r.publishAccounts(heartbeat)

	return true, true
}
