package cmd

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"log/slog"
	"maps"
	"os"
	"slices"
	"strings"
	"sync"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/api"
	"github.com/loupe-ac/loupe/cli/internal/config"
	"github.com/loupe-ac/loupe/cli/internal/event"
	"github.com/loupe-ac/loupe/cli/internal/outbound"
	"github.com/loupe-ac/loupe/cli/internal/repoentries"
	"github.com/loupe-ac/loupe/cli/internal/rules"
)

// workClient claims and settles work requests. *api.Client is one.
type workClient interface {
	ClaimWorkRequest(ctx context.Context, bridgeID, id, account string) (api.Claim, error)
	SettleWorkRequest(ctx context.Context, bridgeID, id, token, state, reason string) (string, error)
	HandBackWorkRequest(ctx context.Context, bridgeID, id, token string, h api.HandBack) (string, error)
}

// The channels a work request arrives on, as its log lines name them.
const (
	workFromEvent     = "event"
	workFromHeartbeat = "heartbeat"
)

// The fallback reasons of a refused work request.
const (
	workBlocked    = "blocked"
	workUnfinished = "unfinished"
	workFailed     = "failed"
	workTimeout    = "timeout"
)

// heldClaim is a work request the bridge claims or holds. token is "" while
// the claim call runs. running is on from the claim until the run ends, and
// a held claim with running off waits for its result to land. gone marks a
// request that was cancelled or expired while the claim call ran.
type heldClaim struct {
	token   string
	runID   string
	req     api.WorkRequest
	running bool
	gone    bool
	// abort ends the launch of an interactive claim until its command returns.
	abort context.CancelFunc
}

// abortableLocked is the context of the launch of p, which an end of its claim
// cancels. The caller holds mu.
func (r *router) abortableLocked(p pending) context.Context {
	c := r.claims[p.work.WorkRequestID]
	if c == nil {
		return context.Background()
	}
	ctx, cancel := context.WithCancel(context.Background())
	c.abort = cancel

	return ctx
}

// isWork reports whether p runs a work request.
func (p pending) isWork() bool {
	return p.work.WorkRequestID != ""
}

// followsWork reports whether p continues a run of a work request, as a
// person's resume or rerun asks.
func (p pending) followsWork() bool {
	return p.origin.Kind != ""
}

// workOrOrigin is the work request p runs or continues, and empty for the run
// of an event.
func (p pending) workOrOrigin() api.WorkRequest {
	if p.isWork() {
		return p.work
	}

	return p.origin
}

// workEvent is the event a run of the work request reports and logs with. It
// names the card of a card subject only.
func workEvent(w api.WorkRequest) event.Event {
	e := event.Event{
		Type: event.WorkRequestType, Subject: event.Subject{Type: "work-request", ID: w.WorkRequestID},
		ProjectID: w.ProjectID,
	}
	if w.OnCard() {
		e.CardID, e.CardNumber = w.SubjectID, w.CardNumber
	}

	return e
}

// matchPending matches a queued run again on set: a work request against the
// work map, and the run of a person's command against the entry of its kind.
// The match keeps the action.
func matchPending(set *rules.Set, p pending) (rules.Match, bool) {
	var m rules.Match
	switch {
	case p.isWork():
		m = set.MatchWork(p.work)
	case p.followsWork():
		m = set.MatchKind(p.origin)
		if _, reason := p.startedOn.settings(set, m.Run()); reason != "" {
			return m, false
		}
	default:
		return rules.Match{Skip: rules.NoRule}, false
	}

	return m, m.Skip == rules.Run && m.Action == p.action
}

// onWorkRequestEvent takes a bridge.work_request event.
func (r *router) onWorkRequestEvent(data []byte) {
	w, err := event.ParseWorkRequest(data)
	if err != nil {
		r.log.Warn("work_request_dropped", "reason", "malformed", "source", workFromEvent, "error", err.Error())

		return
	}
	r.takeWork(w, workFromEvent)
}

// takeWork acts on one checked work request. An open one is an offer, and any
// other state ends what the bridge holds of it.
func (r *router) takeWork(w api.WorkRequest, source string) {
	if r.workAPI == nil || r.bridgeID == "" {
		return
	}
	if !w.ForBridge(r.bridgeID) {
		r.log.Debug("work_request_dropped", append(workAttrs(w, source), "reason", "other_bridge")...)

		return
	}
	if w.State == api.WorkRequestOpen {
		if r.claimWaits.waiting(w.WorkRequestID, r.claimTime()) {
			r.log.Debug("work_request_skipped", append(workAttrs(w, source), "reason", "claim_wait")...)

			return
		}
		r.offerWork(w, source)

		return
	}
	r.claimWaits.clear(w.WorkRequestID)
	r.quiesce.RLock()
	defer r.quiesce.RUnlock()
	r.mu.Lock()
	id := w.WorkRequestID
	removed := r.dropQueuedWorkLocked(id)
	c := r.claims[id]
	switch w.State {
	case api.WorkRequestCancelled, api.WorkRequestExpired:
		if c != nil {
			r.log.Info("work_request_ended", append(workAttrs(w, source), "state", w.State)...)
			r.endClaimLocked(id, c)
		}
	case api.WorkRequestDone, api.WorkRequestRefused:
		// A result that landed already dropped the claim. One whose post is
		// in flight drops it here, so the next heartbeat renews no settled
		// claim, and a launch that still runs aborts.
		if c != nil && c.token != "" && !c.running {
			r.endClaimLocked(id, c)
		}
	}
	dropped := r.dispatchLocked()
	r.mu.Unlock()
	if removed {
		r.log.Info("work_request_withdrawn", append(workAttrs(w, source), "state", w.State)...)
	}
	r.logDropped(dropped)
}

// offerWork queues an open offer that the work map runs. The queue drops a
// copy of an offer it holds already.
func (r *router) offerWork(w api.WorkRequest, source string) {
	switch w.Capability {
	case rules.CapabilityAddEntry:
		r.addEntry(w, source)

		return
	case rules.CapabilityConfirmEntries:
		r.confirmEntries(w, source)

		return
	}
	set := r.rules()
	runCommand := w.Capability == rules.CapabilityRunCommand
	if runCommand {
		r.mu.Lock()
		known := r.knownWorkLocked(w.WorkRequestID)
		r.mu.Unlock()
		if known {
			return
		}
	}
	m := set.MatchWork(w)
	switch m.Skip {
	case rules.Run:
		if runCommand {
			if _, ok := r.worktreeDir(context.Background(), m.Dir, w.RunBranch()); !ok {
				r.refuseWork(w, rules.RefuseWorktreeMissing)

				return
			}
		}
	case rules.Unmapped:
		r.mu.Lock()
		first := r.markUnmappedLocked(w.ProjectID)
		r.mu.Unlock()
		if first {
			r.log.Warn("project_unmapped", "project", w.ProjectID)
		}

		return
	default:
		if reason := set.RunCommandRefusal(w); reason != "" {
			r.refuseWork(w, reason)

			return
		}
		// The heartbeat offers an open request again at each interval.
		level := slog.LevelInfo
		if source == workFromHeartbeat {
			level = slog.LevelDebug
		}
		r.log.Log(context.Background(), level, "work_request_skipped", append(workAttrs(w, source), "reason", "no_entry")...)

		return
	}
	p := pending{key: w.SubjectID, event: workEvent(w), work: w, set: set}
	// The pin of the card picks the variant, so the account checked and
	// claimed is the account the run starts on.
	var variant *rules.RunSettings
	var pin runPin
	p.account = m.Account
	if m.Experiment != nil {
		p.experiment = m.Experiment
		settings, resolved := r.resolveVariant(p)
		variant, pin, p.account = &settings, resolved, settings.Account
	}
	if p.account != "" && r.blocked.has(p.account) {
		r.skipBlocked(w, p.account, source)

		return
	}
	// A session that is not on this machine cannot resume, so the work starts fresh.
	if w.ResumeSessionID != "" && m.Action == "" && slices.ContainsFunc(resumeRuns(m), func(run rules.RunSettings) bool {
		return r.hasTranscript(w.ResumeSessionID, run)
	}) {
		p.event.SessionID = w.ResumeSessionID
	}
	p.apply(m)
	p.variant, p.pin = variant, pin
	r.enqueue(p)
}

// refuseWork claims a request the bridge cannot run, and settles it as refused
// with the reason code. It starts no run and reports no worker run, as the
// refusal of an invalid claim does. A claim another bridge won, or a claim that
// fails, leaves nothing, and the next offer tries again.
func (r *router) refuseWork(w api.WorkRequest, reason string) {
	r.claimAndSettle(w, func(p pending) (string, string, func()) {
		r.log.Info("work_request_refused", append(about(p.event, p.rule), "reason", reason)...)

		return api.WorkRequestRefused, reason, nil
	})
}

// claimAndSettle claims a request the bridge answers without a run. After the
// claim, act decides the result and may return a function to call once the
// result is queued. It takes no pool slot and reports no worker run. A claim
// another bridge won, or a claim that fails, leaves nothing, and the next
// offer tries again.
func (r *router) claimAndSettle(w api.WorkRequest, act func(p pending) (state, reason string, after func())) {
	p := pending{key: w.SubjectID, event: workEvent(w), work: w, rule: rules.WorkRulePrefix + w.Kind, runID: config.NewUUID()}
	id := w.WorkRequestID
	r.mu.Lock()
	if r.frozen || r.shut() {
		r.mu.Unlock()

		return
	}
	if err := r.registerClaimLocked(p); err != nil {
		r.mu.Unlock()
		r.claimFailed(id, about(p.event, p.rule), err)

		return
	}
	r.wg.Add(1)
	// A handover waits for the answer. The next image would renew the claim,
	// and nothing there would ever answer it.
	r.commanding++
	r.mu.Unlock()
	go func() {
		defer r.wg.Done()
		answered := sync.OnceFunc(func() {
			r.mu.Lock()
			defer r.mu.Unlock()
			r.commanding--
		})
		defer answered()

		claim, err := r.requestClaim(p)
		if err == nil {
			r.claimWaits.clear(id)
		}
		r.mu.Lock()
		c := r.claims[id]
		if err != nil || c == nil || c.gone || r.shut() {
			if c != nil {
				delete(r.claims, id)
			}
			r.mu.Unlock()
			if err != nil {
				r.claimFailed(id, about(p.event, p.rule), err)
			}

			return
		}
		c.token = claim.ClaimToken
		p.claimToken = claim.ClaimToken
		r.noteClaimsLocked()
		r.mu.Unlock()
		state, reason, after := act(p)
		r.settleWork(p, settlement{state: state, reason: reason})
		answered()
		if after != nil {
			after()
		}
	}()
}

// forThisBridge reports whether the bridge may take a request to change its own
// entries: only the bridge that the request names takes it, and only once.
func (r *router) forThisBridge(w api.WorkRequest, source string) bool {
	if w.TargetBridgeID == "" {
		r.log.Warn("work_request_skipped", append(workAttrs(w, source), "reason", "no_target")...)

		return false
	}
	r.mu.Lock()
	defer r.mu.Unlock()

	return !r.knownWorkLocked(w.WorkRequestID)
}

// addEntry answers a request to add a command entry to the rule file. The
// request is no work for an agent, so it never matches the work map. Only the
// bridge the request names takes it. The request is done only once a reload
// runs the entry. A failed reload takes the entry out again and refuses. A
// retry that finds the same entry in the file reloads, and is done.
func (r *router) addEntry(w api.WorkRequest, source string) {
	if !r.forThisBridge(w, source) {
		return
	}
	r.claimAndSettle(w, func(p pending) (string, string, func()) {
		attrs := about(p.event, p.rule)
		if !r.rules().AcceptEntries() {
			r.log.Info("work_request_refused", append(attrs, "reason", rules.RefuseNotAccepted)...)

			return api.WorkRequestRefused, rules.RefuseNotAccepted, nil
		}
		r.reloadMu.Lock()
		defer r.reloadMu.Unlock()
		undo, err := r.addEntryToFile(r.rules().Slug(w.ProjectID), w.Prompt)
		if errors.Is(err, rules.ErrEntryPresent) {
			undo, err = nil, nil
		}
		if err != nil {
			reason := rules.RefuseWriteFailed
			var refusal *rules.EntryRefusal
			if errors.As(err, &refusal) {
				reason = refusal.Reason
			}
			r.log.Warn("work_request_refused", append(attrs, "reason", reason, "error", err.Error())...)

			return api.WorkRequestRefused, reason, nil
		}
		if res := r.reloadLocked(r.workerContext(), r.source); !res.OK {
			failed := append(attrs, "stage", res.Stage, "problems", res.Problems)
			if undo != nil {
				if err := undo(); err != nil {
					failed = append(failed, "undo_error", err.Error())
				}
			}
			r.log.Warn("entry_reload_failed", failed...)

			return api.WorkRequestRefused, rules.RefuseReloadFailed, nil
		}
		r.log.Info("entry_added", attrs...)

		return api.WorkRequestDone, "", nil
	})
}

// addEntryToFile adds the entry text to the rule file, for a request of the
// project slug.
func (r *router) addEntryToFile(slug, text string) (func() error, error) {
	if r.source.addEntry == nil {
		return nil, &rules.EntryRefusal{Reason: rules.RefuseWriteFailed, Err: errors.New("the bridge cannot write the rule file")}
	}

	return r.source.addEntry(slug, text)
}

// confirmEntries answers a request of the inbox to confirm the repository
// entries of a project. The prompt holds the blob id that the owner saw, and
// is empty for a removal. The bridge only compares the prompt with what it
// fetched, and never gives it to git, because the server writes it.
func (r *router) confirmEntries(w api.WorkRequest, source string) {
	if !r.forThisBridge(w, source) {
		return
	}
	r.claimAndSettle(w, func(p pending) (string, string, func()) {
		attrs := about(p.event, p.rule)
		blob, err := r.confirmFromInbox(r.workerContext(), w.ProjectID, w.Prompt)
		if err != nil {
			reason := rules.RefuseWriteFailed
			var refusal *rules.EntryRefusal
			if errors.As(err, &refusal) {
				reason = refusal.Reason
			}
			// The text can hold what origin or the file wrote.
			r.log.Warn("work_request_refused", append(attrs, "reason", reason, "error", printable(err.Error()))...)

			return api.WorkRequestRefused, reason, nil
		}
		r.log.Info("entries_confirmed", append(attrs, "blob", blob)...)

		return api.WorkRequestDone, "", nil
	})
}

// confirmFromInbox confirms the blob seen for the project, and returns that
// blob once a reload runs its entries. The fetch runs off reloadMu, because
// origin can be slow, so every check after it reads the rules, the ref and the
// copy again under the lock. Each error is a *rules.EntryRefusal.
func (r *router) confirmFromInbox(ctx context.Context, projectID, seen string) (string, error) {
	refuse := func(reason, format string, args ...any) (string, error) {
		return "", &rules.EntryRefusal{Reason: reason, Err: fmt.Errorf(format, args...)}
	}
	set := r.rules()
	if !set.AcceptEntries() {
		return refuse(rules.RefuseNotAccepted, "the rule file does not set acceptEntries: true")
	}
	slug := set.Slug(projectID)
	dir := set.Dir(slug)
	if slug == "" || dir == "" {
		return refuse(rules.RefuseUnknownProject, "the rule file maps no folder for the project")
	}
	configDir, err := config.Dir()
	if err != nil {
		return refuse(rules.RefuseWriteFailed, "%w", err)
	}
	c := &entriesConfirm{
		rulesPath: r.rulesPath, configDir: configDir, dirs: map[string]string{slug: dir}, via: repoentries.ViaInbox,
		// With keepOriginHead, the fetch prints nothing.
		keepOriginHead: true, out: io.Discard,
	}
	read, found, err := c.fetch(context.WithValue(ctx, unattendedKey{}, true), slug)
	switch {
	case errors.Is(err, errFetchNotRecorded):
		return refuse(rules.RefuseWriteFailed, "%w", err)
	case err != nil && read.fetchedAt.IsZero():
		return refuse(rules.RefuseFetchFailed, "%w", err)
	case err != nil:
		return refuse(rules.RefuseCheckFailed, "%w", err)
	case !found:
		// The terminal offers to remove the copy here. The owner saw no such
		// change in Loupe.
		return refuse(rules.RefuseFetchFailed, "the folder %s has no git origin", dir)
	case read.blob != seen:
		return refuse(rules.RefuseBlobChanged, "origin/%s now holds the blob %q", read.branch, read.blob)
	}

	r.reloadMu.Lock()
	defer r.reloadMu.Unlock()
	data, err := os.ReadFile(r.rulesPath)
	if err != nil {
		return refuse(rules.RefuseCheckFailed, "read rule file: %w", err)
	}
	// The loaded set and the file must both agree, because a reload that
	// follows reads the file.
	accepts, err := rules.AcceptsEntries(data)
	if err != nil {
		return refuse(rules.RefuseCheckFailed, "rule file: %w", err)
	}
	set = r.rules()
	if !accepts || !set.AcceptEntries() {
		return refuse(rules.RefuseNotAccepted, "the rule file does not set acceptEntries: true")
	}
	dirs, err := rules.ProjectDirs(data)
	if err != nil {
		return refuse(rules.RefuseCheckFailed, "rule file: %w", err)
	}
	if set.Slug(projectID) != slug || set.Dir(slug) != dir || dirs[slug] != dir {
		return refuse(rules.RefuseUnknownProject, "the rule file no longer maps %s to %s", slug, dir)
	}
	// Read this before the ref check, so that a terminal confirmation of a newer
	// file either moves the ref or makes the write below fail.
	before, err := repoentries.Save(configDir, slug)
	if err != nil {
		return refuse(rules.RefuseWriteFailed, "%w", err)
	}
	// A confirmation in the terminal can have fetched a newer file meanwhile,
	// and this older one must not replace it.
	// An older git can fetch although localOnly forbids it, and a reload
	// waits for this lock.
	readCtx, cancel := context.WithTimeout(context.WithValue(ctx, unattendedKey{}, true), checkStateTimeout)
	defer cancel()
	file, err := repositoryFileOn(readCtx, dir, read.branch, localOnly)
	if err != nil {
		return refuse(rules.RefuseFetchFailed, "%w", err)
	}
	if file.id != read.blob {
		return refuse(rules.RefuseBlobChanged, "origin/%s now holds the blob %q", read.branch, file.id)
	}
	dropped, err := c.check(slug, read)
	if err != nil {
		return refuse(rules.RefuseCheckFailed, "%w", err)
	}
	// The terminal warns about this and goes on. The owner cannot read a
	// warning in Loupe before the click.
	if len(dropped) > 0 {
		other := slices.Min(slices.Collect(maps.Keys(dropped)))

		return refuse(rules.RefuseCheckFailed, "with these entries, the bridge drops the repository entries of project %s: %s", other, dropped[other])
	}
	if read.blob != "" {
		// Nobody can have read entries that do not print.
		if _, err := rules.RenderRepositoryEntries(read.text); err != nil {
			return refuse(rules.RefuseCheckFailed, "%w", err)
		}
	}

	record, readErr := repoentries.Read(configDir, slug)
	// A repeat of a request finds its work done, and only reloads.
	done := readErr == nil && read.blob != "" && read.stored(record) || read.blob == "" && errors.Is(readErr, fs.ErrNotExist)
	restore := func() error { return nil }
	if !done {
		var next *repoentries.Record
		if read.blob != "" {
			confirmed := c.record(read)
			next = &confirmed
		}
		left, err := before.Replace(next)
		if err != nil {
			return refuse(rules.RefuseWriteFailed, "%w", err)
		}
		restore = func() error { return before.Restore(left) }
	}
	if res := r.reloadLocked(r.workerContext(), r.source); !res.OK {
		failed := fmt.Errorf("the reload failed at %q: %s", res.Stage, strings.Join(res.Problems, "; "))

		return refuse(rules.RefuseReloadFailed, "%w", errors.Join(failed, restore()))
	}
	// The rule file can change between the check and the reload.
	if problem := r.rules().RepositoryProblems()[slug]; read.blob != "" && problem != "" {
		err := restore()
		// The running set follows the store again.
		if res := r.reloadLocked(r.workerContext(), r.source); !res.OK {
			err = errors.Join(err, fmt.Errorf("the second reload failed: %s", strings.Join(res.Problems, "; ")))
		}

		return refuse(rules.RefuseCheckFailed, "%w", errors.Join(fmt.Errorf("the bridge dropped the entries: %s", problem), err))
	}

	return read.blob, nil
}

// resumeRuns are the settings a run of m can take: those of its entry, and
// those of each variant, which resolves only at start.
func resumeRuns(m rules.Match) []rules.RunSettings {
	runs := []rules.RunSettings{m.Run()}
	if m.Experiment != nil {
		for _, v := range m.Experiment.Variants {
			runs = append(runs, m.Experiment.Settings(v))
		}
	}

	return runs
}

// workAttrs names a work request in a log line.
func workAttrs(w api.WorkRequest, source string) []any {
	return []any{"work_request", w.WorkRequestID, "kind", w.Kind, "subject_type", w.SubjectType, "card", w.CardNumber, "project", w.ProjectID, "source", source}
}

// knownWorkLocked reports whether the bridge queues, claims or holds the work
// request. The caller holds mu.
func (r *router) knownWorkLocked(id string) bool {
	return r.claims[id] != nil || slices.ContainsFunc(r.queue, func(p pending) bool { return p.work.WorkRequestID == id })
}

// dropQueuedWorkLocked removes the queued offer of the work request, and
// reports whether there was one. An offer holds nothing, and the server has
// no run of it, so it goes with no report. The caller holds mu.
func (r *router) dropQueuedWorkLocked(id string) bool {
	n := len(r.queue)
	r.queue = slices.DeleteFunc(r.queue, func(p pending) bool { return p.work.WorkRequestID == id })

	return len(r.queue) != n
}

// dropDeadResumesLocked removes the queued resumes that the current set no
// longer runs, such as one on an account that went off. The caller holds mu.
func (r *router) dropDeadResumesLocked() []pending {
	set := r.rules()
	var dropped []pending
	r.queue = slices.DeleteFunc(r.queue, func(p pending) bool {
		if p.isWork() || !p.followsWork() {
			return false
		}
		if _, ok := matchPending(set, p); ok {
			return false
		}
		p.dropReason = api.DropRuleDead
		dropped = append(dropped, p)

		return true
	})
	if len(dropped) > 0 {
		r.noteBusyLocked()
		r.notePoolsLocked()
	}

	return dropped
}

// dropDeadWorkLocked removes the queued offers that the current set no longer
// runs, as a slug change or a gone project leaves them. The caller holds mu.
func (r *router) dropDeadWorkLocked() []pending {
	set := r.rules()
	var dropped []pending
	r.queue = slices.DeleteFunc(r.queue, func(p pending) bool {
		if !p.isWork() || set.MatchWork(p.work).Skip == rules.Run {
			return false
		}
		p.dropReason = api.DropRuleDead
		dropped = append(dropped, p)

		return true
	})
	if len(dropped) > 0 {
		r.noteBusyLocked()
		r.notePoolsLocked()
	}

	return dropped
}

// claimThenLocked claims the work request of p on its own goroutine, and on a
// claim calls run under mu. When the run must not start, release gives back
// what p holds. A run reports nothing before its claim, so a claim another
// bridge won leaves no run on the server. The caller holds mu.
func (r *router) claimThenLocked(p pending, run func(pending), release func()) {
	registered := r.registerClaimLocked(p)
	r.wg.Add(1)
	go func() {
		defer r.wg.Done()

		var claim api.Claim
		err := registered
		if err == nil {
			claim, err = r.requestClaim(p)
		}
		r.mu.Lock()
		p, verdict := r.takeClaimLocked(p, claim, err, registered == nil)
		if verdict == claimRun {
			run(p)
		} else {
			release()
		}
		dropped := r.dispatchLocked()
		r.mu.Unlock()
		r.logDropped(dropped)
		if verdict == claimRefuse {
			r.settleWork(p, settlement{state: api.WorkRequestRefused, reason: workFailed})
		}
	}()
}

// The verdicts on a claim call.
const (
	claimRun = iota
	claimSkip
	claimRefuse
)

// errClaimCap marks a claim the bridge did not ask for, because it holds the
// most claims one heartbeat renews.
var errClaimCap = fmt.Errorf("the bridge holds %d claims, the most one heartbeat renews", api.MaxWorkClaims)

// errClaimHeld marks a claim the bridge did not ask for, because it claims or
// holds the request already.
var errClaimHeld = errors.New("the bridge claims or holds this work request already")

// registerClaimLocked records the claim before its call starts, so no second
// offer of the request runs or takes its place. The caller holds mu.
func (r *router) registerClaimLocked(p pending) error {
	id := p.work.WorkRequestID
	switch {
	case r.claims[id] != nil:
		return errClaimHeld
	case len(r.claims) >= api.MaxWorkClaims:
		return errClaimCap
	}
	if r.claims == nil {
		r.claims = map[string]*heldClaim{}
	}
	r.claims[id] = &heldClaim{runID: p.runID, req: p.work}

	return nil
}

// requestClaim asks the server for the claim, off mu.
func (r *router) requestClaim(p pending) (api.Claim, error) {
	id := p.work.WorkRequestID
	timeout := r.checkTimeout
	if timeout <= 0 {
		timeout = readTimeout
	}
	ctx, cancel := context.WithTimeout(r.workerContext(), timeout)
	defer cancel()

	return r.workAPI.ClaimWorkRequest(ctx, r.bridgeID, id, p.account)
}

// takeClaimLocked reads the answer to a claim. On a claim it keeps the token
// and reports the run as queued. registered says the claim of p made the
// entry, which a failure removes. The caller holds mu.
func (r *router) takeClaimLocked(p pending, claim api.Claim, err error, registered bool) (pending, int) {
	id := p.work.WorkRequestID
	attrs := about(p.event, p.rule)
	if err == nil {
		r.claimWaits.clear(id)
		err = checkClaim(claim, p.work)
		if err != nil {
			r.log.Warn("work_request_claim_invalid", append(attrs, "error", err.Error())...)
			p.claimToken = claim.ClaimToken
			if c := r.claims[id]; c != nil {
				c.token = claim.ClaimToken
			}
			r.noteClaimsLocked()

			return p, claimRefuse
		}
	}
	c := r.claims[id]
	if err != nil {
		if registered && c != nil && c.token == "" {
			delete(r.claims, id)
		}
		r.claimFailed(id, attrs, err)

		return p, claimSkip
	}
	if c == nil || c.gone || r.shut() {
		// The request ended while the claim call ran, or the bridge shuts
		// down. The lease runs out on the server.
		delete(r.claims, id)
		r.log.Info("work_request_not_claimed", append(attrs, "reason", "ended")...)

		return p, claimSkip
	}
	if r.draining {
		// A drain began while the claim call ran. The claim leaves the set, so
		// no heartbeat renews it, the lease runs out, and the server offers the
		// request again.
		delete(r.claims, id)
		r.log.Info("work_request_not_claimed", append(attrs, "reason", "draining")...)

		return p, claimSkip
	}
	c.token, c.running = claim.ClaimToken, p.action != rules.ActionInteractive
	p.claimToken = claim.ClaimToken
	r.noteClaimsLocked()
	r.log.Info("work_request_claimed", attrs...)
	// A launch reports through its own endpoint, and never as a queued run.
	if p.action != rules.ActionInteractive {
		r.emitLocked(p, api.RunStateReport{State: api.RunQueued})
	}

	return p, claimRun
}

// checkClaim checks the request a claim answers with, and that it is the
// request the offer named.
func checkClaim(claim api.Claim, offer api.WorkRequest) error {
	w := claim.WorkRequest
	if err := event.CheckWorkRequest(&w); err != nil {
		return err
	}
	if w.WorkRequestID != offer.WorkRequestID || w.Kind != offer.Kind || w.ProjectID != offer.ProjectID ||
		w.SubjectType != offer.SubjectType || w.SubjectID != offer.SubjectID {
		return errors.New("the claim answers with another request than the offer")
	}

	return nil
}

// claimTime is the time the claim waits count from.
func (r *router) claimTime() time.Time {
	if r.claimClock != nil {
		return r.claimClock()
	}

	return time.Now()
}

// claimFailed logs a failed claim and sets the wait before the bridge claims
// the request again. A lasting refusal asks for an update check, because a
// newer release may fix it.
func (r *router) claimFailed(id string, attrs []any, err error) {
	wait := r.claimWaits.note(id, err, r.claimTime())
	if wait > 0 {
		attrs = append(slices.Clip(attrs), "retry_in_seconds", int(wait/time.Second))
	}
	r.logClaimFailed(attrs, err)
	if wait > 0 && lastingRefusal(err) && r.updateCheck != nil {
		r.updateCheck()
	}
}

// logClaimFailed says why a claim gave nothing. The heartbeat offers an open
// request again, so a failure that clears on its own needs no retry here.
func (r *router) logClaimFailed(attrs []any, err error) {
	var refusal *api.WorkRequestRefusal
	switch {
	case errors.Is(err, api.ErrWorkRequestAlreadyClaimed):
		r.log.Info("work_request_not_claimed", append(attrs, "reason", "already_claimed")...)
	case errors.Is(err, api.ErrWorkRequestNotFound):
		r.log.Info("work_request_not_claimed", append(attrs, "reason", "not_found")...)
	case errors.As(err, &refusal) && refusal.RateLimited():
		r.log.Info("work_request_not_claimed", append(attrs, "reason", "rate_limited")...)
	case errors.Is(err, errClaimHeld):
		r.log.Info("work_request_not_claimed", append(attrs, "reason", "duplicate")...)
	case errors.Is(err, api.ErrWorkRequestsUnsupported), errors.As(err, &refusal), errors.Is(err, errClaimCap):
		r.log.Warn("work_request_not_claimed", append(attrs, "reason", "refused", "error", err.Error())...)
	default:
		r.log.Info("work_request_not_claimed", append(attrs, "reason", "error", "error", err.Error())...)
	}
}

// endClaimLocked ends what the bridge holds of a request that is no longer
// its own. It drops the claim and stops a run that has not ended, which then
// reports stopped and posts no result. A claim call in flight learns of it
// when it returns. The caller holds mu.
func (r *router) endClaimLocked(id string, c *heldClaim) {
	if c.token == "" {
		c.gone = true

		return
	}
	delete(r.claims, id)
	r.noteClaimsLocked()
	// A launch command that returned already leaves the session to the person.
	if c.abort != nil {
		c.abort()
	}
	if !c.running {
		return
	}
	if r.stops == nil {
		r.stops = map[string]bool{}
	}
	if r.stops[c.runID] {
		return
	}
	r.stops[c.runID] = true
	if run, ok := r.live[c.runID]; ok {
		r.stopLiveLocked(run)
	}
}

// loseClaims acts on the claims a heartbeat reply names lost, each with the
// token that heartbeat sent. A claim taken again since then holds another
// token, so the stale answer leaves it. A frozen router leaves them all, so
// the next image reads them in its own reply.
func (r *router) loseClaims(lost []api.WorkClaim) {
	r.quiesce.RLock()
	defer r.quiesce.RUnlock()
	r.mu.Lock()
	defer r.mu.Unlock()
	if r.frozen {
		return
	}
	for _, l := range lost {
		c := r.claims[l.ID]
		if c == nil || c.token == "" || c.token != l.ClaimToken {
			continue
		}
		r.log.Warn("work_request_lost", append(workAttrs(c.req, workFromHeartbeat), "message", "the server no longer holds this claim for the bridge, so the bridge stops its run")...)
		r.endClaimLocked(l.ID, c)
	}
}

// lostOf names, with its token, each claim the heartbeat sent that the reply
// names lost.
func lostOf(sent []api.WorkClaim, ids []string) []api.WorkClaim {
	var out []api.WorkClaim
	for _, c := range sent {
		if slices.Contains(ids, c.ID) {
			out = append(out, c)
		}
	}

	return out
}

// noteWorkDeathLocked logs once when a kill ends the work of a project. The
// work map names no project, so nothing else shows that its offers now go
// unclaimed. before is the reason the work was dead before the kill. The
// caller holds mu.
func (r *router) noteWorkDeathLocked(set *rules.Set, id, before string) {
	slug := slugOf(set, id)
	if slug == "" || before != "" || !set.HasWork() {
		return
	}
	if reason := set.WorkDead(slug); reason != "" {
		r.log.Info("work_dead", "project", id, "project_slug", slug, "reason", reason,
			"message", fmt.Sprintf("the bridge claims no work request of project %s until you fix rules.yaml and run loupe bridge reload", slug))
	}
}

// workClaimsLocked lists the claims the next heartbeat renews, in id order.
// The caller holds mu.
func (r *router) workClaimsLocked() []api.WorkClaim {
	var out []api.WorkClaim
	for _, id := range slices.Sorted(maps.Keys(r.claims)) {
		if c := r.claims[id]; c.token != "" {
			out = append(out, api.WorkClaim{ID: id, ClaimToken: c.token})
		}
	}

	return out
}

// noteClaimsLocked hands the held claims to the heartbeat. The caller holds mu.
func (r *router) noteClaimsLocked() {
	if r.heartbeat == nil {
		return
	}
	r.heartbeat.setClaims(r.workClaimsLocked())
}

// dropClaimLocked forgets the claim of p, when p still holds it. The caller
// holds mu.
func (r *router) dropClaimLocked(id, token string) {
	if c := r.claims[id]; c != nil && c.token == token {
		delete(r.claims, id)
		r.noteClaimsLocked()
	}
}

// workResultLocked decides the result of a work run that ended, and marks its
// claim as settling. It answers false when the run posts none: the claim is
// gone, or the bridge stopped the run. The caller holds mu.
func (r *router) workResultLocked(p pending, res workerResult, shut bool) (settlement, bool) {
	if !p.isWork() || p.claimToken == "" {
		return settlement{}, false
	}
	id := p.work.WorkRequestID
	c := r.claims[id]
	if c == nil || c.token != p.claimToken {
		return settlement{}, false
	}
	if shut || res.killed {
		r.dropClaimLocked(id, p.claimToken)

		return settlement{}, false
	}
	c.running = false

	return backOf(p, workOutcome(res, p.spec.harnessName)), true
}

// workOutcome maps how a run ended to the result of its work request. A done
// result carries the reason of the structured result too, because a workflow
// rule can match on it. A run that a usage limit, an expired login or a network
// outage stopped gives the request back.
func workOutcome(res workerResult, harness string) settlement {
	refused := func(fallback string) settlement {
		if res.hasResult {
			return settlement{state: api.WorkRequestRefused, reason: cmp.Or(resultReason(res.reason), fallback)}
		}

		return settlement{state: api.WorkRequestRefused, reason: fallback}
	}
	if back := cmp.Or(limitHandBack(res), loginHandBack(res, harness), networkHandBack(res)); back != nil {
		return settlement{state: api.WorkRequestOpen, back: back}
	}
	switch {
	case res.timedOut:
		return settlement{state: api.WorkRequestRefused, reason: workTimeout}
	case res.command && res.exitCode == 0:
		return settlement{state: api.WorkRequestDone}
	case res.command, res.before, res.resumeGone, res.err != nil, res.exitCode != 0, !res.hasResult:
		return refused(workFailed)
	case res.status == "blocked":
		return refused(workBlocked)
	case res.status == "unfinished":
		return refused(workUnfinished)
	}

	return settlement{state: api.WorkRequestDone, reason: resultReason(res.reason)}
}

// settleWork posts the result of a work request through the report queue,
// which retries a network failure. The claim stays renewed until the post
// settles, so a slow post never loses its lease. A post the queue gives up
// or drops ends the claim too.
func (r *router) settleWork(p pending, st settlement) {
	id, token := p.work.WorkRequestID, p.claimToken
	attrs := append(about(p.event, p.rule), "state", st.state, "reason", st.reason)
	if st.back != nil {
		attrs = append(attrs, "cause", st.back.Cause, "account", st.back.Account, "session_id", st.back.SessionID)
	}
	if r.reports == nil || r.bridgeID == "" {
		r.mu.Lock()
		r.dropClaimLocked(id, token)
		r.mu.Unlock()

		return
	}
	_, number := cardOf(p.event)
	r.reports.Enqueue(outbound.Report{
		Card: number,
		Rule: p.rule,
		Send: func(ctx context.Context) (bool, error) {
			var stored string
			var err error
			if st.back != nil {
				stored, err = r.workAPI.HandBackWorkRequest(ctx, r.bridgeID, id, token, *st.back)
			} else {
				stored, err = r.workAPI.SettleWorkRequest(ctx, r.bridgeID, id, token, st.state, st.reason)
			}
			var refusal *api.WorkRequestRefusal
			// An older Loupe knows no login hand-back, so the request ends as
			// a failed run does. The account stays off.
			if st.back != nil && st.back.Cause == api.CauseLoginExpired && errors.As(err, &refusal) && refusal.Code == "invalid_cause" {
				stored, err = r.workAPI.SettleWorkRequest(ctx, r.bridgeID, id, token, api.WorkRequestRefused, workFailed)
				refusal = nil
			}
			switch {
			case err == nil:
				r.log.Info("work_request_settled", append(attrs, "stored", stored)...)
			case errors.Is(err, api.ErrClaimLost):
				r.log.Warn("work_request_result_lost", append(attrs, "message", "the server no longer holds this claim for the bridge, so it dropped the result")...)
			case errors.As(err, &refusal) && refusal.RateLimited():
				return false, err
			case errors.As(err, &refusal), errors.Is(err, api.ErrWorkRequestNotFound), errors.Is(err, api.ErrWorkRequestsUnsupported):
				r.log.Warn("work_request_result_refused", append(attrs, "error", err.Error())...)
			default:
				return false, err
			}
			r.mu.Lock()
			r.dropClaimLocked(id, token)
			r.mu.Unlock()

			return true, nil
		},
		// The lease of a result that never lands runs out, and the server
		// offers the request again. Renewing it would hold the request forever.
		Lost: func(outbound.LossReason) {
			r.log.Warn("work_request_result_dropped", attrs...)
			r.mu.Lock()
			r.dropClaimLocked(id, token)
			r.mu.Unlock()
		},
	})
}
