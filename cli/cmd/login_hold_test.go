package cmd

import (
	"context"
	"errors"
	"fmt"
	"slices"
	"sync"
	"testing"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/api"
	harn "github.com/loupe-ac/loupe/cli/internal/harness"
	"github.com/loupe-ac/loupe/cli/internal/harness/claude"
	"github.com/loupe-ac/loupe/cli/internal/rules"
)

const loginMessage = "Failed to authenticate: this login reached its time limit and cannot be renewed. Run `claude auth login` to sign in again, or use `claude setup-token` and set CLAUDE_CODE_OAUTH_TOKEN for unattended jobs"

func TestWorkOutcomeHandsBackAnExpiredLogin(t *testing.T) {
	for name, tc := range map[string]struct {
		res  workerResult
		want string
	}{
		"exit 1":                  {workerResult{exitCode: 1, output: loginMessage}, api.CauseLoginExpired},
		"no result, exit 0":       {workerResult{output: "note\n" + loginMessage}, api.CauseLoginExpired},
		"usage limit wins":        {workerResult{exitCode: 1, output: loginMessage, limit: limitedReading("week")}, api.CauseUsageLimit},
		"login wins over network": {workerResult{exitCode: 1, output: loginMessage, loupeDown: true}, api.CauseLoginExpired},
		"structured result":       {workerResult{hasResult: true, status: "finished", output: loginMessage}, ""},
		"failed with a result":    {workerResult{exitCode: 1, hasResult: true, status: "blocked", output: loginMessage}, ""},
		"the run took a turn":     {workerResult{exitCode: 1, output: loginMessage, assistantTurn: true}, ""},
		"another auth failure":    {workerResult{exitCode: 1, output: "Failed to authenticate. API Error: 401 Invalid bearer token"}, ""},
		"quoted inside a line":    {workerResult{exitCode: 1, output: "the log said " + loginMessage}, ""},
		"timed out":               {workerResult{timedOut: true, output: loginMessage}, ""},
		"command":                 {workerResult{command: true, exitCode: 1, output: loginMessage}, ""},
	} {
		t.Run(name, func(t *testing.T) {
			got := ""
			if st := workOutcome(tc.res, ""); st.back != nil {
				got = st.back.Cause
			}
			if got != tc.want {
				t.Fatalf("cause = %q, want %q", got, tc.want)
			}
		})
	}
}

// loginHarness is a bridge with checked accounts, whose next worker ends at an
// expired login.
func loginHarness(t *testing.T) (*harness, *fakeWork) {
	t.Helper()
	h := newHarnessWith(t, workRules, rules.Defaults{})
	f := h.withWork()
	h.startAccounts(claudeResult())
	h.worker.result = workerResult{exitCode: 1, output: loginMessage}

	return h, f
}

func claudeRow(t *testing.T, set *rules.Set) api.AccountReport {
	t.Helper()
	for _, row := range accountReports(set) {
		if row.Name == "claude" {
			return row
		}
	}
	t.Fatal("no claude row")

	return api.AccountReport{}
}

func (h *harness) probes(answers ...*harn.Problem) *int {
	calls := 0
	h.router.probeLogin = func(context.Context, *rules.Set, string) *harn.Problem {
		answer := answers[min(calls, len(answers)-1)]
		calls++

		return answer
	}

	return &calls
}

var deadLogin = &harn.Problem{Reason: claude.ReasonLoginExpired, Detail: "run `claude auth login`", Cause: harn.CauseLogin}

func TestARunAtAnExpiredLoginHandsBackAndHoldsTheAccount(t *testing.T) {
	h, f := loginHarness(t)
	rec := h.states()
	before := claudeRow(t, h.router.rules())

	h.offer(f, workRequest(1, 87, "implement", api.WorkRequestOpen))

	if got := f.settled(); !slices.Equal(got, []string{workID(1) + " " + tokenOf(1) + " open login-expired"}) {
		t.Fatalf("results = %v", got)
	}
	wantStates(t, rec.states(), api.RunQueued, api.RunRunning, api.RunLoginExpired)
	row := claudeRow(t, h.router.rules())
	if row.State != api.AccountFailing || row.Cause != harn.CauseLogin || row.Reason != claude.ReasonLoginExpired || !slices.Equal(row.Kinds, before.Kinds) || len(row.Kinds) == 0 {
		t.Fatalf("row = %+v", row)
	}
	if kinds := h.router.rules().WorkKindsOn(); slices.Contains(kinds, "implement") {
		t.Fatalf("the bridge still offers %v", kinds)
	}
	h.wantEvents(t, map[string]int{"account_failed": 1})

	h.offer(f, workRequest(2, 88, "implement", api.WorkRequestOpen))

	if got := f.claimed(); len(got) != 1 {
		t.Fatalf("claims = %v", got)
	}
	if got := f.settled(); len(got) != 1 {
		t.Fatalf("the held offer got a result: %v", got)
	}
}

func TestAQueuedOfferOfAHeldAccountLeavesTheQueue(t *testing.T) {
	h, f := loginHarness(t)
	h.router.personPaused = true
	w := workRequest(1, 87, "implement", api.WorkRequestOpen)
	f.requests[w.WorkRequestID] = w
	h.reply(api.HeartbeatReply{WorkRequests: []api.WorkRequest{w}})

	h.router.mu.Lock()
	h.router.holdLoginLocked("claude")
	dead := h.router.dropDeadWorkLocked()
	h.router.mu.Unlock()

	if len(dead) != 1 || h.queueLen() != 0 || len(f.settled()) != 0 {
		t.Fatalf("dead = %d, queue = %d, results = %v", len(dead), h.queueLen(), f.settled())
	}
}

func TestAnAppPromptAccountKeepsItsFlagWhileHeld(t *testing.T) {
	set, _ := loadRules(t, appPromptRules, rules.Defaults{})
	set.SetAccountProblems(map[string]rules.Failure{})
	if !claudeRow(t, set).AppPrompts || !slices.Contains(set.Capabilities(), rules.CapabilityAppPrompts) {
		t.Fatalf("row = %+v, capabilities = %v", claudeRow(t, set), set.Capabilities())
	}

	set.TurnAccountOff("claude", claude.ReasonLoginExpired, harn.CauseLogin)

	if !claudeRow(t, set).AppPrompts || slices.Contains(set.Capabilities(), rules.CapabilityAppPrompts) {
		t.Fatalf("row = %+v, capabilities = %v", claudeRow(t, set), set.Capabilities())
	}
}

func TestOnlyAPassingProbeHealsAHeldAccount(t *testing.T) {
	h, f := loginHarness(t)
	h.offer(f, workRequest(1, 87, "implement", api.WorkRequestOpen))
	h.fakeRecheck(claudeResult(), claudeResult(loginTimedOut), claudeResult())
	calls := h.probes(&harn.Problem{Reason: "login probe failed", Detail: "no route to host", Cause: harn.CauseLogin}, nil)

	h.router.recheckAccounts(context.Background())
	if row := claudeRow(t, h.router.rules()); row.State != api.AccountFailing || row.Cause != harn.CauseLogin || row.Reason != claude.ReasonLoginExpired {
		t.Fatalf("after a failed probe: %+v", row)
	}
	if got := h.events(t, "account_probe_failed"); len(got) != 1 {
		t.Fatalf("probe lines = %v", got)
	}

	// A check that fails runs no probe, and keeps the cause.
	h.router.recheckAccounts(context.Background())
	if row := claudeRow(t, h.router.rules()); row.Cause != harn.CauseLogin || row.Reason != claude.ReasonLoginExpired || *calls != 1 {
		t.Fatalf("after a timed out check: %+v, probes = %d", row, *calls)
	}

	h.router.recheckAccounts(context.Background())
	if row := claudeRow(t, h.router.rules()); row.State != api.AccountReady || row.Cause != "" || len(h.router.loginHoldSnapshot()) != 0 {
		t.Fatalf("after a passing probe: %+v, holds = %v", row, h.router.loginHoldSnapshot())
	}
	h.wantEvents(t, map[string]int{"account_failed": 1, "account_recovered": 1})
}

func TestARecheckThatStartedBeforeAHoldDoesNotEndIt(t *testing.T) {
	h, _ := loginHarness(t)
	h.startAccounts(claudeResult(loginTimedOut))
	checks := h.fakeRecheck(claudeResult())
	calls := h.probes(nil)
	checks.during = func() {
		h.router.mu.Lock()
		h.router.holdLoginLocked("claude")
		h.router.mu.Unlock()
	}

	h.router.recheckAccounts(context.Background())

	if row := claudeRow(t, h.router.rules()); row.State != api.AccountFailing || row.Cause != harn.CauseLogin || *calls != 0 || len(h.router.loginHoldSnapshot()) != 1 {
		t.Fatalf("row = %+v, probes = %d", row, *calls)
	}
}

func TestAStartCheckThatReadsNoLoginHealsWithNoProbe(t *testing.T) {
	h, _ := loginHarness(t)
	results := claudeResult(harn.Problem{Reason: "not logged in", Cause: harn.CauseLogin})
	h.router.rules().SetAccountCauses(accountCauses(results))
	h.startAccounts(results)
	calls := h.probes(deadLogin)
	h.fakeRecheck(claudeResult(loginTimedOut), claudeResult())

	h.router.recheckAccounts(context.Background())
	if row := claudeRow(t, h.router.rules()); row.Cause != harn.CauseLogin {
		t.Fatalf("a timed out check lost the cause: %+v", row)
	}

	h.router.recheckAccounts(context.Background())
	if row := claudeRow(t, h.router.rules()); row.State != api.AccountReady || row.Cause != "" || *calls != 0 {
		t.Fatalf("row = %+v, probes = %d", row, *calls)
	}
}

func TestAReloadProbesAHeldAccountAtOnce(t *testing.T) {
	for name, tc := range map[string]struct {
		probe *harn.Problem
		want  string
	}{"dead": {deadLogin, api.AccountFailing}, "works": {nil, api.AccountReady}} {
		t.Run(name, func(t *testing.T) {
			h, f := loginHarness(t)
			h.offer(f, workRequest(1, 87, "implement", api.WorkRequestOpen))
			calls := h.probes(tc.probe)
			src := h.source(workRules)
			src.checkAccounts = func(context.Context, *rules.Set) []accountResult { return claudeResult() }

			if res := h.router.reload(context.Background(), src); !res.OK {
				t.Fatalf("result = %+v", res)
			}

			if row := claudeRow(t, h.router.rules()); row.State != tc.want || *calls != 1 {
				t.Fatalf("row = %+v, probes = %d", row, *calls)
			}
			if held := len(h.router.loginHoldSnapshot()) == 1; held != (tc.probe != nil) {
				t.Fatalf("holds = %v", h.router.loginHoldSnapshot())
			}
		})
	}
}

func TestAHoldThatComesDuringAReloadStands(t *testing.T) {
	h, _ := loginHarness(t)
	calls := h.probes(nil)
	src := h.source(workRules)
	src.checkAccounts = func(context.Context, *rules.Set) []accountResult {
		h.router.mu.Lock()
		h.router.holdLoginLocked("claude")
		h.router.mu.Unlock()

		return claudeResult()
	}

	if res := h.router.reload(context.Background(), src); !res.OK {
		t.Fatalf("result = %+v", res)
	}

	if row := claudeRow(t, h.router.rules()); row.State != api.AccountFailing || row.Cause != harn.CauseLogin || *calls != 0 {
		t.Fatalf("row = %+v, probes = %d", row, *calls)
	}
}

func TestAHandoverKeepsTheLoginHolds(t *testing.T) {
	h, f := loginHarness(t)
	h.offer(f, workRequest(1, 87, "implement", api.WorkRequestOpen))
	st := h.router.freeze()

	next, _ := loginHarness(t)
	next.router.adopt(st)

	if row := claudeRow(t, next.router.rules()); !slices.Equal(st.LoginHolds, []string{"claude"}) || row.State != api.AccountFailing || row.Cause != harn.CauseLogin {
		t.Fatalf("holds = %v, row = %+v", st.LoginHolds, row)
	}
}

// oldLoupe refuses the login hand-back, as a server that predates it does.
type oldLoupe struct{ *fakeWork }

func (o oldLoupe) HandBackWorkRequest(context.Context, string, string, string, api.HandBack) (string, error) {
	return "", fmt.Errorf("settle: %w", &api.WorkRequestRefusal{Status: 422, Code: "invalid_cause"})
}

func TestAnOldLoupeGetsAFailedRefusalAndTheAccountStaysOff(t *testing.T) {
	h, f := loginHarness(t)
	h.router.workAPI = oldLoupe{f}

	h.offer(f, workRequest(1, 87, "implement", api.WorkRequestOpen))

	if got := f.settled(); !slices.Equal(got, []string{workID(1) + " " + tokenOf(1) + " refused failed"}) {
		t.Fatalf("results = %v", got)
	}
	if row := claudeRow(t, h.router.rules()); row.State != api.AccountFailing || len(h.heldClaims()) != 0 {
		t.Fatalf("row = %+v, claims = %v", row, h.heldClaims())
	}
}

type refusingRunState struct {
	runReportClient
	sent []string
}

func (r *refusingRunState) ReportRunState(_ context.Context, _, _ string, report api.RunStateReport) (bool, error) {
	r.sent = append(r.sent, report.State)
	if report.State == api.RunLoginExpired {
		return false, fmt.Errorf("%w: 422", api.ErrReportRefused)
	}

	return true, nil
}

func TestAnOldLoupeReadsALoginRunAsFailed(t *testing.T) {
	client := &refusingRunState{}

	_, err := newRunReports(client, nil).sendState(context.Background(), "p", "r", api.RunStateReport{State: api.RunLoginExpired})

	if err != nil || !slices.Equal(client.sent, []string{api.RunLoginExpired, api.RunFailed}) {
		t.Fatalf("sent = %v, err = %v", client.sent, errors.Unwrap(err))
	}
}

func TestTheFirstHeartbeatAfterAHandoverReportsTheHold(t *testing.T) {
	for name, update := range map[string]*bridgeUpdate{
		"resumed":   {resumed: &handoverState{LoginHolds: []string{"claude"}}},
		"recovered": {recovered: &handoverState{LoginHolds: []string{"claude"}}},
	} {
		t.Run(name, func(t *testing.T) {
			h, _ := loginHarness(t)
			h.router.update = update
			h.router.identities = newIdentityReporter(context.Background(), nil, "", nil, h.router.log)
			client := &fakeHeartbeats{}

			h.router.announceStart(context.Background(), client, h.router.rules())

			if rows := lastAccounts(client); len(rows) != 1 || rows[0].State != api.AccountFailing || rows[0].Cause != harn.CauseLogin {
				t.Fatalf("the first heartbeat has rows %+v", rows)
			}
		})
	}
}

// A hold that lands while another writer builds its body must reach the last one.
func TestAnOlderHeartbeatBodyNeverReplacesANewerOne(t *testing.T) {
	h, _ := loginHarness(t)
	hb := newHeartbeater(context.Background(), &hookQueue{}, &fakeHeartbeats{}, testBridgeID, api.Heartbeat{}, time.Minute, h.router.log)
	second := make(chan struct{})
	var once sync.Once
	h.router.buildBody = func(set *rules.Set) api.Heartbeat {
		body := heartbeatBody(set)
		once.Do(func() {
			h.router.mu.Lock()
			h.router.holdLoginLocked("claude")
			h.router.mu.Unlock()
			go func() {
				defer close(second)
				h.router.publishAccounts(hb)
			}()
			select {
			case <-second:
			case <-time.After(200 * time.Millisecond):
			}
		})

		return body
	}

	h.router.publishAccounts(hb)
	<-second

	hb.mu.Lock()
	defer hb.mu.Unlock()
	if rows := hb.body.Accounts; len(rows) != 1 || rows[0].State != api.AccountFailing {
		t.Fatalf("the last body has rows %+v", rows)
	}
}

func TestACodexRunNeverReadsAsAnExpiredLogin(t *testing.T) {
	res := workerResult{exitCode: 1, output: loginMessage}

	if got := workOutcome(res, rules.HarnessCodex); got.back != nil {
		t.Fatalf("hand-back = %+v", got.back)
	}
}

// A second login failure during a check outlives a probe that passed before it.
func TestAHoldThatIsRenewedDuringACheckStands(t *testing.T) {
	h, f := loginHarness(t)
	h.offer(f, workRequest(1, 87, "implement", api.WorkRequestOpen))
	h.fakeRecheck(claudeResult())
	h.router.probeLogin = func(context.Context, *rules.Set, string) *harn.Problem {
		h.router.mu.Lock()
		defer h.router.mu.Unlock()
		h.router.holdLoginLocked("claude")

		return nil
	}

	h.router.recheckAccounts(context.Background())

	if row := claudeRow(t, h.router.rules()); row.State != api.AccountFailing || len(h.router.loginHoldSnapshot()) != 1 {
		t.Fatalf("row = %+v, holds = %v", row, h.router.loginHoldSnapshot())
	}
}

// The slot that a login failure frees must start no queued run on that account.
func TestARunThatHoldsItsAccountDropsTheQueuedOffers(t *testing.T) {
	h := newHarnessWith(t, withMaxWorkers(workRules, 1), rules.Defaults{})
	f := h.withWork()
	h.startAccounts(claudeResult())
	h.worker.result = workerResult{exitCode: 1, output: loginMessage}
	h.worker.started, h.worker.block = make(chan workerSpec, 2), make(chan struct{})
	first, second := workRequest(1, 87, "implement", api.WorkRequestOpen), workRequest(2, 88, "implement", api.WorkRequestOpen)
	f.mu.Lock()
	f.requests[first.WorkRequestID], f.requests[second.WorkRequestID] = first, second
	f.mu.Unlock()

	h.router.onData([]byte(workPayload(first)))
	<-h.worker.started
	h.router.onData([]byte(workPayload(second)))
	eventually(t, "the second offer queues", func() bool { return h.queueLen() == 1 })
	close(h.worker.block)
	h.router.wg.Wait()

	if got := len(h.worker.recorded()); got != 1 || h.queueLen() != 0 {
		t.Fatalf("%d workers ran, %d stay queued", got, h.queueLen())
	}
	if got := f.claimed(); len(got) != 1 {
		t.Fatalf("claims = %v", got)
	}
}

// heldResume is a bridge with one slot, whose run held the account while a
// person's resume waited for that slot. The next worker succeeds.
func heldResume(t *testing.T) *harness {
	t.Helper()
	h := newHarnessWith(t, withMaxWorkers(workRules, 1), rules.Defaults{})
	f := h.withWork()
	h.startAccounts(claudeResult())
	h.transcripts(true)
	h.router.readCard = (&cardReads{column: "next"}).read
	h.worker.result = workerResult{exitCode: 1, output: loginMessage}
	h.worker.started, h.worker.block = make(chan workerSpec, 2), make(chan struct{})
	first := workRequest(1, 87, "implement", api.WorkRequestOpen)
	f.mu.Lock()
	f.requests[first.WorkRequestID] = first
	f.mu.Unlock()

	h.router.onData([]byte(workPayload(first)))
	<-h.worker.started
	if state, reason := h.router.resumeRun(claudeResume()); state != api.CommandDone {
		t.Fatalf("resume = %s %q", state, reason)
	}
	eventually(t, "the resume queues", func() bool { return h.queueLen() == 1 })
	close(h.worker.block)
	h.router.wg.Wait()
	if got := len(h.worker.recorded()); got != 1 || h.queueLen() != 1 {
		t.Fatalf("%d workers ran, %d stay queued", got, h.queueLen())
	}
	h.worker.result = workerResult{hasResult: true, status: "finished"}

	return h
}

func claudeResume() api.Command {
	c := resumeOf(endedRunKey)
	c.WorkKind, c.Account = "implement", "claude"

	return c
}

func (h *harness) wantResumed(t *testing.T) {
	t.Helper()
	h.router.wg.Wait()
	calls := h.worker.recorded()
	if len(calls) == 0 || !calls[len(calls)-1].resume || calls[len(calls)-1].sessionID != testSession || calls[len(calls)-1].account != "claude" || h.queueLen() != 0 {
		t.Fatalf("workers = %+v, queued = %d", calls, h.queueLen())
	}
}

func TestAQueuedResumeOfAHeldAccountStartsWhenTheLoginWorks(t *testing.T) {
	h := heldResume(t)
	h.fakeRecheck(claudeResult())
	h.probes(deadLogin, nil)

	h.router.recheckAccounts(context.Background())
	h.router.dispatch()
	h.router.wg.Wait()
	if got := len(h.worker.recorded()); got != 1 || h.queueLen() != 1 {
		t.Fatalf("on a dead login: %d workers ran, %d stay queued", got, h.queueLen())
	}

	h.router.recheckAccounts(context.Background())

	h.wantResumed(t)
}

// The waiting resume must not stop work of its card that another account runs.
func TestAWaitingResumeBlocksNoOtherRunOfItsCard(t *testing.T) {
	h := heldResume(t)
	h.router.mu.Lock()
	waiting := h.router.queue[0]
	other := waiting
	other.runID, other.continues, other.spec.resume, other.spec.account = "other", "", false, "another"
	h.router.queue = append(h.router.queue, other)
	h.router.mu.Unlock()

	h.router.dispatch()
	h.router.wg.Wait()

	if got := len(h.worker.recorded()); got != 2 || h.queueLen() != 1 {
		t.Fatalf("%d workers ran, %d stay queued", got, h.queueLen())
	}
}

func TestAWaitingResumeLivesThroughAReload(t *testing.T) {
	for name, probe := range map[string]*harn.Problem{"still dead": deadLogin, "works": nil} {
		t.Run(name, func(t *testing.T) {
			h := heldResume(t)
			h.probes(probe, nil)
			src := h.source(withMaxWorkers(workRules, 1))
			src.checkAccounts = func(context.Context, *rules.Set) []accountResult { return claudeResult() }

			if res := h.router.reload(context.Background(), src); !res.OK {
				t.Fatalf("result = %+v", res)
			}
			if probe != nil {
				if h.queueLen() != 1 {
					t.Fatalf("queued = %d after the reload", h.queueLen())
				}
				h.fakeRecheck(claudeResult())
				h.router.recheckAccounts(context.Background())
			}

			h.wantResumed(t)
		})
	}
}

// The rule file can lose the kind of a waiting resume during the hold.
func TestAWaitingResumeThatNoEntryRunsIsDroppedWhenTheHoldEnds(t *testing.T) {
	h := heldResume(t)
	h.probes(deadLogin, nil)
	src := h.source(planWorkRules)
	src.checkAccounts = func(context.Context, *rules.Set) []accountResult { return claudeResult() }
	if res := h.router.reload(context.Background(), src); !res.OK {
		t.Fatalf("result = %+v", res)
	}
	h.fakeRecheck(claudeResult())
	rec := h.states()

	h.router.recheckAccounts(context.Background())
	h.router.wg.Wait()

	if got := len(h.worker.recorded()); got != 1 || h.queueLen() != 0 {
		t.Fatalf("%d workers ran, %d stay queued", got, h.queueLen())
	}
	wantStates(t, rec.states(), api.RunDropped)
}

func TestAWaitingResumeLivesThroughAHandover(t *testing.T) {
	st := roundTrip(t, heldResume(t).router.freeze())

	next := newHarnessWith(t, withMaxWorkers(workRules, 1), rules.Defaults{})
	next.withWork()
	next.startAccounts(claudeResult())
	next.transcripts(true)
	next.router.adopt(st)
	next.router.wg.Wait()
	if next.runs() != 0 || next.queueLen() != 1 {
		t.Fatalf("%d workers ran, %d stay queued", next.runs(), next.queueLen())
	}
	next.fakeRecheck(claudeResult())
	next.probes(nil)

	next.router.recheckAccounts(context.Background())

	next.wantResumed(t)
}

// A resume claims no work request, so it has nothing to hand back.
func TestAResumeAtAnExpiredLoginHoldsTheAccount(t *testing.T) {
	h, f := loginHarness(t)
	h.transcripts(true)
	h.router.readCard = (&cardReads{column: "next"}).read
	rec := h.states()

	if state, reason := h.resume(claudeResume()); state != api.CommandDone {
		t.Fatalf("resume = %s %q", state, reason)
	}

	if row := claudeRow(t, h.router.rules()); row.State != api.AccountFailing || row.Cause != harn.CauseLogin || len(h.router.loginHoldSnapshot()) != 1 {
		t.Fatalf("row = %+v, holds = %v", row, h.router.loginHoldSnapshot())
	}
	wantStates(t, rec.states(), api.RunQueued, api.RunRunning, api.RunFailed)
	h.wantEvents(t, map[string]int{"account_failed": 1})
	if got := f.settled(); len(got) != 0 {
		t.Fatalf("results = %v", got)
	}
}

// The transcript of an account with its own folder is not in the default one,
// so a refused resume must name the account before it looks for the session.
func TestAResumeOnAHeldAccountNamesTheAccount(t *testing.T) {
	h, f := loginHarness(t)
	h.offer(f, workRequest(1, 87, "implement", api.WorkRequestOpen))
	h.transcripts(false)
	h.router.readCard = (&cardReads{column: "next"}).read
	c := resumeOf(endedRunKey)
	c.WorkKind, c.Account = "implement", "claude"

	state, reason := h.router.resumeRun(c)
	h.router.wg.Wait()

	if want := fmt.Sprintf(accountFailing, "claude", claude.ReasonLoginExpired); state != api.CommandRefused || reason != want {
		t.Fatalf("resume = %s %q, want refused %q", state, reason, want)
	}
}

// A held account waits for a person, so a probe that ran out of time neither
// reads as a timeout in Loupe nor shortens the wait for the next recheck.
func TestAHeldAccountNeverReadsAsATimeout(t *testing.T) {
	h, f := loginHarness(t)
	h.offer(f, workRequest(1, 87, "implement", api.WorkRequestOpen))
	h.probes(&harn.Problem{Reason: "login probe failed", Detail: "no answer in time", Temporary: true})
	h.router.recheckSoon = true
	h.fakeRecheck(claudeResult())

	h.router.recheckAccounts(context.Background())

	row := claudeRow(t, h.router.rules())
	if row.Cause != harn.CauseLogin || row.Temporary || h.recheckSoon() {
		t.Fatalf("row = %+v, recheckSoon = %t", row, h.recheckSoon())
	}
}

// A check that times out keeps the login cause of an earlier check, and the row
// then does not read as a timeout alone. The next check still comes soon.
func TestATimeoutAfterALoggedOutCheckKeepsTheLoginRow(t *testing.T) {
	h, _ := loginHarness(t)
	out := loggedOut
	out.Cause = harn.CauseLogin
	h.startAccounts(claudeResult(out))
	h.router.rules().SetAccountCauses(accountCauses(claudeResult(out)))
	h.fakeRecheck(claudeResult(loginTimedOut))

	h.router.recheckAccounts(context.Background())

	row := claudeRow(t, h.router.rules())
	if row.Reason != loginTimedOut.Reason || row.Cause != harn.CauseLogin || row.Temporary || !h.recheckSoon() {
		t.Fatalf("row = %+v, recheckSoon = %t", row, h.recheckSoon())
	}
}
