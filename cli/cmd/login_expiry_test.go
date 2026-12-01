package cmd

import (
	"context"
	"encoding/json"
	"maps"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/api"
	harn "github.com/loupe-ac/loupe/cli/internal/harness"
	"github.com/loupe-ac/loupe/cli/internal/rules"
)

var (
	oldExpiry = time.Date(2026, 12, 19, 18, 17, 58, 0, time.UTC)
	newExpiry = time.Date(2027, 1, 20, 9, 0, 0, 0, time.UTC)
)

// claudeExpiry is a claude result whose check read a status with the date at,
// which is zero for a status with none.
func claudeExpiry(at time.Time, problems ...harn.Problem) []accountResult {
	results := claudeResult(problems...)
	results[0].expiry = harn.LoginExpiry{Read: true, At: at}

	return results
}

func (h *harness) startExpiry(results []accountResult) {
	h.startAccounts(results)
	set := h.router.rules()
	set.SetLoginExpiries(nextExpiries(nil, set.DeclaredAccounts(), results))
}

func wantExpiry(t *testing.T, set *rules.Set, want time.Time) {
	t.Helper()
	expected := map[string]time.Time{}
	if !want.IsZero() {
		expected["claude"] = want
	}
	if got := set.LoginExpiries(); !maps.EqualFunc(got, expected, time.Time.Equal) {
		t.Fatalf("expiries = %v, want %v", got, expected)
	}
}

func TestOnlyAStatusThatWasReadChangesTheDate(t *testing.T) {
	prev := map[string]time.Time{"claude": oldExpiry, "gone": oldExpiry}
	for name, tc := range map[string]struct {
		results []accountResult
		want    time.Time
	}{
		"no result":                 {nil, oldExpiry},
		"no status":                 {claudeResult(), oldExpiry},
		"a timeout":                 {claudeResult(loginTimedOut), oldExpiry},
		"a new date":                {claudeExpiry(newExpiry), newExpiry},
		"a status with no date":     {claudeExpiry(time.Time{}), time.Time{}},
		"a failure with a new date": {claudeExpiry(newExpiry, loggedOut), newExpiry},
	} {
		t.Run(name, func(t *testing.T) {
			got := nextExpiries(prev, []string{"claude"}, tc.results)

			want := map[string]time.Time{}
			if !tc.want.IsZero() {
				want["claude"] = tc.want
			}
			if !maps.EqualFunc(got, want, time.Time.Equal) {
				t.Fatalf("expiries = %v, want %v", got, want)
			}
		})
	}
}

func TestTheHeartbeatCarriesTheLoginDateInUTCWithNoFraction(t *testing.T) {
	h := newHarness(t)
	at := time.Date(2026, 12, 19, 19, 17, 58, 49e6, time.FixedZone("CET", 3600))
	h.startExpiry(claudeExpiry(at))

	if row := claudeRow(t, h.router.rules()); row.LoginExpiresAt != "2026-12-19T18:17:58Z" {
		t.Fatalf("row = %+v", row)
	}
	h.router.rules().SetLoginExpiries(nil)
	body, err := json.Marshal(claudeRow(t, h.router.rules()))
	if err != nil || strings.Contains(string(body), "loginExpiresAt") {
		t.Fatalf("body = %s, err = %v", body, err)
	}
}

// The real check carries the date out of the one auth status that it runs.
func TestAnAccountCheckReadsTheLoginDate(t *testing.T) {
	loggedInClaude(t)
	bin := t.TempDir()
	body := "#!/bin/sh\necho '{\"loggedIn\":true,\"loginExpiresAt\":\"2999-01-02T03:04:05.678Z\"}'\n"
	if err := os.WriteFile(filepath.Join(bin, "claude"), []byte(body), 0o700); err != nil {
		t.Fatal(err)
	}
	t.Setenv("PATH", bin+string(os.PathListSeparator)+os.Getenv("PATH"))
	set, _ := loadRules(t, defaultRules, rules.Defaults{})

	got := checkAccounts(context.Background(), set)

	if len(got) != 1 || !got[0].expiry.Read || got[0].expiry.At.Year() != 2999 {
		t.Fatalf("checkAccounts = %+v", got)
	}
}

func TestARecheckKeepsOrChangesTheLoginDate(t *testing.T) {
	failedProject := harn.Problem{Reason: "claude is not on PATH", Project: "loupe"}
	for name, tc := range map[string]struct {
		start, answer []accountResult
		changed       bool
		want          time.Time
	}{
		"a timeout keeps the date":    {claudeExpiry(oldExpiry, loginTimedOut), claudeResult(loginTimedOut), false, oldExpiry},
		"a heal with no status":       {claudeExpiry(oldExpiry, loginTimedOut), claudeResult(), true, oldExpiry},
		"a heal reads a new date":     {claudeExpiry(oldExpiry, loggedOut), claudeExpiry(newExpiry), true, newExpiry},
		"only the date changes":       {claudeExpiry(oldExpiry, failedProject), claudeExpiry(newExpiry, failedProject), true, newExpiry},
		"a read status clears it":     {claudeExpiry(oldExpiry, failedProject), claudeExpiry(time.Time{}, failedProject), true, time.Time{}},
		"the same state sends no row": {claudeExpiry(oldExpiry, failedProject), claudeExpiry(oldExpiry, failedProject), false, oldExpiry},
	} {
		t.Run(name, func(t *testing.T) {
			h := newHarness(t)
			h.startExpiry(tc.start)
			h.fakeRecheck(tc.answer)

			if changed := h.router.recheckAccounts(context.Background()); changed != tc.changed {
				t.Fatalf("changed = %v", changed)
			}

			wantExpiry(t, h.router.rules(), tc.want)
		})
	}
}

// A held account fails its probe, and the date its check read still counts.
func TestARecheckOfAHeldAccountKeepsTheDateItRead(t *testing.T) {
	h := newHarness(t)
	h.startExpiry(claudeExpiry(oldExpiry))
	h.router.mu.Lock()
	h.router.holdLoginLocked("claude")
	h.router.mu.Unlock()
	h.router.probeLogin = func(context.Context, *rules.Set, string) *harn.Problem {
		return &harn.Problem{Reason: "login probe failed"}
	}
	h.fakeRecheck(claudeExpiry(newExpiry))

	h.router.recheckAccounts(context.Background())

	wantExpiry(t, h.router.rules(), newExpiry)
	if row := claudeRow(t, h.router.rules()); row.State != api.AccountFailing {
		t.Fatalf("row = %+v", row)
	}
}

func TestAReloadCarriesTheDateOfTheSameLogin(t *testing.T) {
	moved := strings.Replace(defaultRules, "harness: claude-code\n", "harness: claude-code\n    configDir: /srv/other-login\n", 1)
	renamed := strings.NewReplacer("  claude:\n", "  other:\n", "account: claude\n", "account: other\n").Replace(defaultRules)
	codex := strings.Replace(defaultRules, "harness: claude-code", "harness: codex", 1)
	for name, tc := range map[string]struct {
		rules  string
		answer []accountResult
		want   time.Time
	}{
		"the check times out":        {defaultRules, claudeResult(loginTimedOut), oldExpiry},
		"the check gives no result":  {defaultRules, nil, oldExpiry},
		"the check reads a new date": {defaultRules, claudeExpiry(newExpiry), newExpiry},
		"the check reads no date":    {defaultRules, claudeExpiry(time.Time{}), time.Time{}},
		"another config folder":      {moved, claudeResult(loginTimedOut), time.Time{}},
		"another harness":            {codex, claudeResult(loginTimedOut), time.Time{}},
		"the account is removed":     {renamed, nil, time.Time{}},
	} {
		t.Run(name, func(t *testing.T) {
			h := newHarness(t)
			h.startExpiry(claudeExpiry(oldExpiry))
			old := h.router.rules()
			src := h.source(tc.rules)
			src.checkAccounts = func(context.Context, *rules.Set) []accountResult { return tc.answer }

			if res := h.router.reload(context.Background(), src); !res.OK {
				t.Fatalf("result = %+v", res)
			}

			if h.router.rules() == old {
				t.Fatal("the reload swapped no set")
			}
			wantExpiry(t, h.router.rules(), tc.want)
		})
	}
}

func TestTheDailyCheckChangesDatesAlone(t *testing.T) {
	failedProject := harn.Problem{Reason: "claude is not on PATH", Project: "loupe"}
	for name, tc := range map[string]struct {
		start, answer []accountResult
		changed       bool
		want          time.Time
	}{
		"a new date":                   {claudeExpiry(oldExpiry), claudeExpiry(newExpiry), true, newExpiry},
		"the same date":                {claudeExpiry(oldExpiry), claudeExpiry(oldExpiry), false, oldExpiry},
		"no status":                    {claudeExpiry(oldExpiry), claudeResult(loginTimedOut), false, oldExpiry},
		"no date":                      {claudeExpiry(oldExpiry), claudeExpiry(time.Time{}), true, time.Time{}},
		"a ready account that fails":   {claudeExpiry(oldExpiry), claudeExpiry(newExpiry, loggedOut, failedProject), true, newExpiry},
		"a failing account that heals": {claudeExpiry(oldExpiry, loggedOut), claudeExpiry(newExpiry), true, newExpiry},
	} {
		t.Run(name, func(t *testing.T) {
			h := newHarness(t)
			h.startExpiry(tc.start)
			h.router.rules().SetAccountCauses(accountCauses(tc.start))
			set := h.router.rules()
			off, causes, projects := set.AccountsOff(), set.AccountCauses(), set.ProjectsOff()
			client := &fakeHeartbeats{}
			h.router.heartbeat = startHeartbeater(t, client, time.Minute).h
			eventually(t, "the first heartbeat", func() bool { return client.count() == 1 })
			h.router.probeLogin = func(context.Context, *rules.Set, string) *harn.Problem {
				t.Error("the daily check ran a probe")

				return nil
			}
			checks := h.fakeRecheck(tc.answer)
			logged := h.log.String()

			if kept, changed := h.router.refreshLoginExpiries(context.Background()); !kept || changed != tc.changed {
				t.Fatalf("kept = %v, changed = %v", kept, changed)
			}

			if asked := checks.calls(); len(asked) != 1 || asked[0] != nil {
				t.Fatalf("checks = %v, want one of every account", asked)
			}
			wantExpiry(t, set, tc.want)
			if !maps.Equal(off, set.AccountsOff()) || !maps.Equal(causes, set.AccountCauses()) || !maps.EqualFunc(projects, set.ProjectsOff(), maps.Equal) {
				t.Fatalf("the daily check changed the state: %v %v %v", set.AccountsOff(), set.AccountCauses(), set.ProjectsOff())
			}
			if h.recheckSoon() || h.log.String() != logged {
				t.Fatalf("recheckSoon = %v, log = %s", h.recheckSoon(), h.log.String())
			}
			if tc.changed {
				eventually(t, "the heartbeat with the new date", func() bool {
					rows := lastAccounts(client)
					want := ""
					if !tc.want.IsZero() {
						want = tc.want.Format(time.RFC3339)
					}

					return client.count() == 2 && len(rows) == 1 && rows[0].LoginExpiresAt == want
				})
			} else if client.count() != 1 {
				t.Fatalf("heartbeats = %d, want 1", client.count())
			}
		})
	}
}

// A held account stays held, whatever the daily check reads.
func TestTheDailyCheckKeepsALoginHold(t *testing.T) {
	h := newHarness(t)
	h.startExpiry(claudeExpiry(oldExpiry))
	h.router.mu.Lock()
	h.router.holdLoginLocked("claude")
	h.router.mu.Unlock()
	h.fakeRecheck(claudeExpiry(newExpiry))

	h.router.refreshLoginExpiries(context.Background())

	wantExpiry(t, h.router.rules(), newExpiry)
	if row := claudeRow(t, h.router.rules()); row.State != api.AccountFailing || len(h.router.loginHoldSnapshot()) != 1 {
		t.Fatalf("row = %+v, holds = %v", row, h.router.loginHoldSnapshot())
	}
}

func TestTheDailyCheckDropsAResultThatCameTooLate(t *testing.T) {
	for name, during := range map[string]func(t *testing.T, h *harness, cancel context.CancelFunc){
		"the set changed": func(t *testing.T, h *harness, _ context.CancelFunc) {
			next, _ := loadRules(t, defaultRules, rules.Defaults{})
			next.SetAccountProblems(map[string]rules.Failure{})
			next.SetLoginExpiries(map[string]time.Time{"claude": oldExpiry})
			h.router.set.Store(next)
		},
		"a reload runs": func(_ *testing.T, h *harness, _ context.CancelFunc) {
			h.router.mu.Lock()
			h.router.reloading = true
			h.router.mu.Unlock()
		},
		"the context ended":    func(_ *testing.T, _ *harness, cancel context.CancelFunc) { cancel() },
		"the router shut down": func(_ *testing.T, h *harness, _ context.CancelFunc) { h.router.shutdown() },
	} {
		t.Run(name, func(t *testing.T) {
			h := newHarness(t)
			h.startExpiry(claudeExpiry(oldExpiry))
			old := h.router.rules()
			ctx, cancel := context.WithCancel(context.Background())
			defer cancel()
			f := h.fakeRecheck(claudeExpiry(newExpiry))
			f.during = func() { during(t, h, cancel) }

			if kept, changed := h.router.refreshLoginExpiries(ctx); kept || changed {
				t.Fatalf("a late result: kept = %v, changed = %v", kept, changed)
			}

			wantExpiry(t, old, oldExpiry)
			wantExpiry(t, h.router.rules(), oldExpiry)
		})
	}
}

func TestTheDailyReadIsDueByTheWallClock(t *testing.T) {
	last := oldExpiry
	for elapsed, want := range map[time.Duration]bool{
		0:                          false,
		24*time.Hour - time.Second: false,
		24 * time.Hour:             true,
		72 * time.Hour:             true,
		// A clock set back must not hold the read for longer than a day.
		-time.Second: true,
	} {
		if got := loginReadDue(last, last.Add(elapsed)); got != want {
			t.Errorf("loginReadDue after %s = %v, want %v", elapsed, got, want)
		}
	}
}

// dailyLoop runs the recheck loop on a fake clock with a ready account, so each
// check it asks for is a daily one. tick moves the clock and ends one wait.
func (h *harness) dailyLoop(t *testing.T) (clock *fakeClock, tick func(time.Duration)) {
	t.Helper()
	clock = &fakeClock{t: oldExpiry}
	h.router.expiryNow = clock.now
	timers := h.startRecheckLoop(t)
	n := 1
	wantWait(t, timers, n, 5*time.Minute)

	return clock, func(d time.Duration) {
		t.Helper()
		clock.advance(d)
		wantWait(t, timers, n, 5*time.Minute) <- time.Now()
		n++
		wantWait(t, timers, n, 5*time.Minute)
	}
}

func wantDailyChecks(t *testing.T, f *fakeRecheck, want int) {
	t.Helper()
	asked := f.calls()
	if len(asked) != want || slices.ContainsFunc(asked, func(names []string) bool { return names != nil }) {
		t.Fatalf("checks = %v, want %d of every account", asked, want)
	}
}

// A machine that sleeps stops the timers, so the wall clock says when the read
// of the dates is due, at the next wake of the recheck.
func TestTheRecheckLoopReadsTheDatesOnceADay(t *testing.T) {
	h := newHarness(t)
	h.startExpiry(claudeExpiry(oldExpiry))
	checks := h.fakeRecheck(claudeExpiry(newExpiry))
	_, tick := h.dailyLoop(t)

	tick(5 * time.Minute)
	tick(24*time.Hour - 5*time.Minute - time.Second)
	wantDailyChecks(t, checks, 0)
	tick(time.Second)
	wantDailyChecks(t, checks, 1)
	wantExpiry(t, h.router.rules(), newExpiry)

	tick(5 * time.Minute)
	tick(23 * time.Hour)
	wantDailyChecks(t, checks, 1)
	// A sleep of three days gives one read at the next wake, and no more.
	tick(72 * time.Hour)
	tick(5 * time.Minute)
	wantDailyChecks(t, checks, 2)
}

func TestADroppedDailyReadStaysDue(t *testing.T) {
	for name, tc := range map[string]struct {
		drop, mend func(t *testing.T, h *harness)
	}{
		"a reload runs": {
			func(_ *testing.T, h *harness) { h.setReloading(true) },
			func(_ *testing.T, h *harness) { h.setReloading(false) },
		},
		"the set changed": {
			func(t *testing.T, h *harness) {
				next, _ := loadRules(t, defaultRules, rules.Defaults{})
				next.SetAccountProblems(map[string]rules.Failure{})
				h.router.set.Store(next)
			},
			func(*testing.T, *harness) {},
		},
	} {
		t.Run(name, func(t *testing.T) {
			h := newHarness(t)
			h.startExpiry(claudeExpiry(oldExpiry))
			checks := h.fakeRecheck(claudeExpiry(newExpiry))
			var once sync.Once
			checks.during = func() { once.Do(func() { tc.drop(t, h) }) }
			_, tick := h.dailyLoop(t)

			tick(24 * time.Hour)
			wantDailyChecks(t, checks, 1)
			if got := h.router.rules().LoginExpiries()["claude"]; got.Equal(newExpiry) {
				t.Fatal("the dropped result changed the date")
			}
			tc.mend(t, h)

			tick(5 * time.Minute)
			wantDailyChecks(t, checks, 2)
			wantExpiry(t, h.router.rules(), newExpiry)
			tick(5 * time.Minute)
			wantDailyChecks(t, checks, 2)
		})
	}
}

func (h *harness) setReloading(on bool) {
	h.router.mu.Lock()
	defer h.router.mu.Unlock()
	h.router.reloading = on
}

func TestTheStartCheckStoresTheLoginDate(t *testing.T) {
	loggedInClaude(t)
	bin := t.TempDir()
	body := "#!/bin/sh\necho '{\"loggedIn\":true,\"loginExpiresAt\":\"2999-01-02T03:04:05.678Z\"}'\n"
	if err := os.WriteFile(filepath.Join(bin, "claude"), []byte(body), 0o700); err != nil {
		t.Fatal(err)
	}
	t.Setenv("PATH", bin+string(os.PathListSeparator)+os.Getenv("PATH"))
	set, _ := loadRules(t, defaultRules, rules.Defaults{})

	if got := checkAtStart(context.Background(), set); len(got) != 1 {
		t.Fatalf("checkAtStart = %+v", got)
	}

	if row := claudeRow(t, set); row.State != api.AccountReady || row.LoginExpiresAt != "2999-01-02T03:04:05Z" {
		t.Fatalf("row = %+v", row)
	}
}

func TestTheStatusOfABridgeCarriesTheLoginDate(t *testing.T) {
	h := newHarness(t)
	h.startExpiry(claudeExpiry(oldExpiry))

	got := h.router.status().Accounts

	if len(got) != 1 || !got[0].LoginExpiresAt.Equal(oldExpiry) {
		t.Fatalf("accounts = %+v", got)
	}
}

// The race detector reads this one.
func TestTheDateChecksAndAReloadRunTogether(t *testing.T) {
	h := newHarness(t)
	h.startExpiry(claudeExpiry(oldExpiry, loggedOut))
	client := &fakeHeartbeats{}
	h.router.heartbeat = startHeartbeater(t, client, time.Minute).h
	var mu sync.Mutex
	n := 0
	h.router.recheck = func(context.Context, *rules.Set, []string) []accountResult {
		mu.Lock()
		defer mu.Unlock()
		n++

		return claudeExpiry(oldExpiry.Add(time.Duration(n)*time.Hour), loggedOut)
	}
	src := h.source(defaultRules)
	src.checkAccounts = func(context.Context, *rules.Set) []accountResult { return claudeResult(loginTimedOut) }

	var wg sync.WaitGroup
	for _, step := range []func(){
		func() { h.router.refreshLoginExpiries(context.Background()) },
		func() { h.router.recheckAccounts(context.Background()) },
		func() { h.router.reload(context.Background(), src) },
		func() { h.router.status() },
	} {
		wg.Go(func() {
			for range 20 {
				step()
			}
		})
	}
	wg.Wait()

	if got := h.router.rules().LoginExpiries()["claude"]; got.Before(oldExpiry) {
		t.Fatalf("expiry = %v", got)
	}
}
