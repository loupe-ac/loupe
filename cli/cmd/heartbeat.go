package cmd

import (
	"context"
	"errors"
	"log/slog"
	"slices"
	"sync"
	"sync/atomic"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/api"
	"github.com/loupe-ac/loupe/cli/internal/outbound"
	"github.com/loupe-ac/loupe/cli/internal/rules"
	"github.com/loupe-ac/loupe/cli/internal/usage"
)

// defaultHeartbeatInterval applies when the server shares no usable interval,
// which is what a server older than the flag does.
const defaultHeartbeatInterval = time.Minute

// minHeartbeatSeconds is the server's own floor. A shorter interval lets one
// bridge spend most of its token's rate limit.
const minHeartbeatSeconds = 10

// heartbeatLane is the latest-wins lane of the outbound queue that carries the
// heartbeat.
const heartbeatLane = "heartbeat"

// poolsWindow is the shortest time between a heartbeat and one that a change
// of the hook rows or the pool rows sends.
const poolsWindow = 10 * time.Second

// heartbeatSender sends one heartbeat. *api.Client is one.
type heartbeatSender interface {
	Heartbeat(ctx context.Context, bridgeID string, hb api.Heartbeat) (api.HeartbeatReply, error)
}

// heartbeater tells Loupe that the bridge runs: once at start, then at each
// interval. Each heartbeat goes through the latest-wins lane of the outbound
// queue, so a newer one replaces one that has not gone out, a failed one waits
// for the next interval, and none of them delays a run report.
type heartbeater struct {
	ctx      context.Context
	queue    outbound.Queue
	client   heartbeatSender
	bridgeID string
	log      *slog.Logger
	// after is time.After, and a field so a test waits for no real interval.
	after func(time.Duration) <-chan time.Time
	// onRange receives the CLI range of each answer, on the goroutine of the
	// lane, so it must not block. update gives the update state of each
	// heartbeat. Either may be nil.
	onRange func(string)
	// onRevoked receives the revoked release key fingerprints of each answer.
	onRevoked func([]string)
	update    func() api.HeartbeatUpdate
	// skills gives the state of each skill package for a heartbeat. It may be
	// nil, and it may return nil.
	skills func() []api.SkillReport
	// onSent runs after each heartbeat the server accepted, and onReply gets
	// its reply first, both on the goroutine of the lane. Either may be nil.
	onSent  func()
	onReply func(api.HeartbeatReply)
	// onLost gets the claims the reply names lost, each with the token this
	// heartbeat sent, before onReply. It may be nil.
	onLost func([]api.WorkClaim)
	// worktrees reads the worktrees of the followed projects when a heartbeat
	// goes out. It returns nil on a failure, which sends no list. It may be nil.
	worktrees func(context.Context) []api.WorktreeReport
	// repositories reads the folder and origin remote of each followed project
	// when a heartbeat goes out. It may be nil.
	repositories func(context.Context) []api.RepositoryReport
	// repositoryEntries reads the state of the repository file of each followed
	// project when a heartbeat goes out. It returns nil on a failure, which
	// sends no list. It may be nil.
	repositoryEntries func(context.Context) []api.RepositoryEntryReport
	// gitIdentities reads the cached git identities when a heartbeat goes out.
	// It may be nil.
	gitIdentities func(context.Context) ([]api.GitIdentityReport, time.Duration)
	// sessions reads the watched interactive sessions when a heartbeat goes
	// out. It may be nil.
	sessions func(context.Context, []string) []api.InteractiveSessionReading
	// usage holds the account readings of the live runs. It may be nil.
	usage *usage.Collector
	// skips holds the offers the bridge skipped for a blocked account. It may
	// be nil.
	skips *skipLog

	// lastOK is the time of the last heartbeat the server accepted. A status
	// request reads it from another goroutine.
	lastOK atomic.Pointer[time.Time]

	mu   sync.Mutex
	body api.Heartbeat
	// hooks lives apart from body, because a reload replaces body. Nil sends
	// no hooks key, which keeps the rows the server holds.
	hooks []api.HookReport
	// pools lives apart from body too. hooksSent, poolsSent and sentAt are the
	// rows and the time of the last send.
	pools     []api.WorkerPoolReport
	hooksSent []api.HookReport
	poolsSent []api.WorkerPoolReport
	// paused is the pause of a person that the router applies. It lives apart
	// from body too.
	paused bool
	// claims are the work claims the router holds. They live apart from body
	// too.
	claims []api.WorkClaim
	// samples are the host samples no accepted heartbeat has carried yet, and
	// sampleSeq counts every sample ever added.
	samples   []api.HostSample
	sampleSeq uint64
	sentAt    time.Time
	// watch holds the session ids of the last accepted reply. The next
	// heartbeat reads them.
	watch    []string
	interval time.Duration
	// reset wakes the loop to arm its timer with a new interval.
	reset chan struct{}
	// poolsChanged wakes the loop to send changed hook rows or pool rows.
	poolsChanged chan struct{}
	done         chan struct{}
	// now is time.Now, and a field so a test controls the pool window.
	now func() time.Time

	// holding is set while the last heartbeat failed. Every send except the
	// timer tick returns at once then, so a failing server sees one heartbeat
	// an interval.
	holding atomic.Bool

	// The queue calls record from the one goroutine of the lane, and nothing
	// else reads or writes these.
	sent        bool
	failed      int
	unsupported bool
}

func newHeartbeater(ctx context.Context, queue outbound.Queue, client heartbeatSender, bridgeID string, body api.Heartbeat, interval time.Duration, log *slog.Logger) *heartbeater {
	return &heartbeater{
		ctx:      ctx,
		queue:    queue,
		client:   client,
		bridgeID: bridgeID,
		body:     body,
		log:      log,
		after:    time.After,
		interval: interval,
		reset:    make(chan struct{}, 1),
		done:     make(chan struct{}),

		poolsChanged: make(chan struct{}, 1),
		now:          time.Now,
	}
}

// heartbeatInterval reads the interval from a GET /api/v1/bridge/events answer, and falls
// back when the flag is missing or holds no whole number of at least ten.
func heartbeatInterval(events api.Events) time.Duration {
	if seconds, ok := events.Seconds(api.HeartbeatIntervalFlag); ok && seconds >= minHeartbeatSeconds {
		return time.Duration(seconds) * time.Second
	}

	return defaultHeartbeatInterval
}

// start sends the first heartbeat and runs the loop until the context ends.
func (h *heartbeater) start() {
	go h.loop()
}

// wait blocks until the loop has returned, which it does once the context ends.
func (h *heartbeater) wait() {
	<-h.done
}

// setInterval applies the interval of a fresh GET /api/v1/bridge/events. A change arms a
// new timer at once, so a shorter interval does not wait out the old one.
func (h *heartbeater) setInterval(d time.Duration) {
	h.mu.Lock()
	if d == h.interval {
		h.mu.Unlock()

		return
	}
	h.interval = d
	h.mu.Unlock()
	h.log.Info("heartbeat_interval_changed", "interval_seconds", int(d/time.Second))

	select {
	case h.reset <- struct{}{}:
	default:
	}
}

// setBody applies a new body, and sends it at once, so the server reads the
// new projects before the next interval. After a failed heartbeat, the next
// tick sends it.
func (h *heartbeater) setBody(b api.Heartbeat) {
	h.mu.Lock()
	h.body = b
	h.mu.Unlock()

	h.send()
}

// setHooks applies the rows of the hook runner. The loop sends a change, at
// most once per poolsWindow. It never blocks. A nil heartbeater, which a
// bridge with no id has, drops them.
func (h *heartbeater) setHooks(rows []api.HookReport) {
	if h == nil {
		return
	}
	h.mu.Lock()
	same := sameHooks(rows, h.hooks)
	h.hooks = rows
	h.mu.Unlock()
	if same {
		return
	}

	h.wake()
}

// setPaused applies the pause the router holds, and sends a change at once.
func (h *heartbeater) setPaused(paused bool) {
	h.mu.Lock()
	same := paused == h.paused
	h.paused = paused
	h.mu.Unlock()
	if !same {
		h.send()
	}
}

// setClaims applies the work claims the router holds, which the next
// heartbeat renews. It never blocks, so the router calls it under its lock.
func (h *heartbeater) setClaims(claims []api.WorkClaim) {
	h.mu.Lock()
	h.claims = claims
	h.mu.Unlock()
}

// setPools applies the rows of the worker pools. The loop sends a change, at
// most once per poolsWindow. It never blocks, so the router calls it under its
// lock. A nil heartbeater drops the rows.
func (h *heartbeater) setPools(rows []api.WorkerPoolReport) {
	if h == nil {
		return
	}
	h.mu.Lock()
	same := slices.Equal(rows, h.pools)
	h.pools = rows
	h.mu.Unlock()
	if same {
		return
	}

	h.wake()
}

// sameHooks compares hook rows. Nil sends no hooks key and an empty list
// clears the rows the server holds, so the two differ.
func sameHooks(a, b []api.HookReport) bool {
	return (a == nil) == (b == nil) && slices.Equal(a, b)
}

// wake tells the loop that the hook rows or the pool rows changed.
func (h *heartbeater) wake() {
	select {
	case h.poolsChanged <- struct{}{}:
	default:
	}
}

// addHostSample keeps s for the next heartbeat, which does not go out sooner.
// The buffer drops the oldest sample past api.MaxHostSamples. A nil
// heartbeater drops s.
func (h *heartbeater) addHostSample(s api.HostSample) {
	if h == nil {
		return
	}
	h.mu.Lock()
	defer h.mu.Unlock()
	h.samples = append(h.samples, s)
	h.sampleSeq++
	if over := len(h.samples) - api.MaxHostSamples; over > 0 {
		h.samples = slices.Delete(h.samples, 0, over)
	}
}

// pendingHostSamples copies the oldest api.HostSamplesPerHeartbeat samples,
// with the count of samples added up to the last of them.
func (h *heartbeater) pendingHostSamples() ([]api.HostSample, uint64) {
	h.mu.Lock()
	defer h.mu.Unlock()
	n := min(len(h.samples), api.HostSamplesPerHeartbeat)

	return slices.Clone(h.samples[:n]), h.sampleSeq - uint64(len(h.samples)-n)
}

// clearHostSamples empties the buffer. A nil heartbeater does nothing.
func (h *heartbeater) clearHostSamples() {
	if h == nil {
		return
	}
	h.mu.Lock()
	defer h.mu.Unlock()
	h.samples = nil
}

// dropHostSamples removes the samples up to the upto-th one added, which an
// accepted heartbeat carried.
func (h *heartbeater) dropHostSamples(upto uint64) {
	h.mu.Lock()
	defer h.mu.Unlock()
	if n := len(h.samples) - int(h.sampleSeq-upto); n > 0 {
		h.samples = slices.Delete(h.samples, 0, n)
	}
}

// sendChanges sends the hook rows and the pool rows when they differ from the
// last sent ones. Inside the window of the last send, it returns a timer for
// the window end. While a heartbeat has failed, the next tick carries them.
func (h *heartbeater) sendChanges() <-chan time.Time {
	h.mu.Lock()
	changed := !slices.Equal(h.pools, h.poolsSent) || !sameHooks(h.hooks, h.hooksSent)
	wait := poolsWindow - h.now().Sub(h.sentAt)
	h.mu.Unlock()
	if !changed || h.holding.Load() {
		return nil
	}
	if wait > 0 {
		return h.after(wait)
	}
	h.send()

	return nil
}

func (h *heartbeater) currentInterval() time.Duration {
	h.mu.Lock()
	defer h.mu.Unlock()

	return h.interval
}

func (h *heartbeater) loop() {
	defer close(h.done)

	h.dispatch()
	tick := h.after(h.currentInterval())
	// window fires at the end of the window a change of rows waits for.
	var window <-chan time.Time
	for {
		select {
		case <-h.ctx.Done():
			return
		case <-h.reset:
			tick = h.after(h.currentInterval())
		case <-tick:
			h.dispatch()
			tick = h.after(h.currentInterval())
		case <-h.poolsChanged:
			if window == nil {
				window = h.sendChanges()
			}
		case <-window:
			window = h.sendChanges()
		}
	}
}

// send hands one heartbeat to the queue, unless the last one failed. Then the
// next timer tick sends the latest state.
func (h *heartbeater) send() {
	if h.holding.Load() {
		return
	}
	h.dispatch()
}

// dispatch hands one heartbeat to the queue. The timer tick calls it direct.
func (h *heartbeater) dispatch() {
	h.mu.Lock()
	body := h.body
	body.Hooks = h.hooks
	body.WorkerPools = h.pools
	body.WorkClaims = h.claims
	paused := h.paused
	body.Paused, body.Capabilities = &paused, slices.Concat(rules.BridgeCapabilities, body.Capabilities)
	h.hooksSent, h.poolsSent, h.sentAt = h.hooks, h.pools, h.now()
	h.mu.Unlock()
	if h.update != nil {
		if u := h.update(); u.State != "" {
			body.Update = &u
		}
	}
	if h.skills != nil {
		body.Skills = h.skills()
	}

	h.queue.SendLatest(heartbeatLane, func(ctx context.Context) error {
		// The samples are read when the heartbeat goes out, because a newer
		// heartbeat can replace this one before then.
		var upto uint64
		body.HostSamples, upto = h.pendingHostSamples()
		if h.worktrees != nil {
			body.Worktrees = h.worktrees(ctx)
		}
		if h.repositories != nil {
			body.Repositories = h.repositories(ctx)
		}
		if h.repositoryEntries != nil {
			body.RepositoryEntries = h.repositoryEntries(ctx)
		}
		if h.gitIdentities != nil {
			var age time.Duration
			body.GitIdentities, age = h.gitIdentities(ctx)
			body.GitIdentitiesAge = int64(age / time.Second)
		}
		if h.sessions != nil {
			h.mu.Lock()
			watch := h.watch
			h.mu.Unlock()
			body.InteractiveSessions = h.sessions(ctx, watch)
		}
		var carried map[string][]usage.Reading
		if h.usage != nil && body.Accounts != nil {
			h.usage.Poll(h.now())
			body.Accounts, carried = withReadings(body.Accounts, h.usage.Pending())
		}
		body.Skipped = h.skips.Pending()
		reply, err := h.client.Heartbeat(ctx, h.bridgeID, body)
		if err == nil {
			h.usage.Drop(carried)
			h.skips.Drop(body.Skipped)
			h.dropHostSamples(upto)
			h.mu.Lock()
			h.watch = reply.WatchSessions
			h.mu.Unlock()
		}
		if err == nil && h.onRevoked != nil {
			h.onRevoked(reply.RevokedReleaseKeys)
		}
		if err == nil && h.onRange != nil {
			h.onRange(reply.CLIRange)
		}
		// A lost claim goes first, so an offer of the same request in the reply
		// finds the claim gone and is claimed again.
		if lost := lostOf(body.WorkClaims, reply.LostClaims); err == nil && h.onLost != nil && len(lost) > 0 {
			h.onLost(lost)
		}
		if err == nil && h.onReply != nil {
			h.onReply(reply)
		}

		return err
	}, h.record)
}

// record logs only what an operator acts on: the first heartbeat that lands,
// each run of 404 answers once, and each failure streak at its start and its end.
func (h *heartbeater) record(err error) {
	h.holding.Store(err != nil)
	switch {
	case err == nil:
		if !h.sent || h.failed > 0 || h.unsupported {
			h.log.Info("heartbeat_sent", "bridge_id", h.bridgeID, "interval_seconds", int(h.currentInterval()/time.Second), "failed_before", h.failed)
		}
		h.sent, h.failed, h.unsupported = true, 0, false
		now := h.now()
		h.lastOK.Store(&now)
		if h.onSent != nil {
			h.onSent()
		}
	case errors.Is(err, api.ErrHeartbeatMissing):
		if !h.unsupported {
			h.unsupported = true
			h.log.Warn("heartbeat_unsupported", "error", err.Error(),
				"message", "Loupe has no heartbeat endpoint or has agent push off, so no page shows this bridge as running. The bridge keeps working and keeps trying.")
		}
	default:
		if h.failed == 0 {
			h.log.Warn("heartbeat_failed", "error", err.Error(), "retry_in_seconds", int(h.currentInterval()/time.Second))
		}
		h.failed++
	}
}

// withReadings gives a copy of the account rows with the readings of each
// account, and the readings it put in. The rows of the body stay as they were.
func withReadings(rows []api.AccountReport, pending map[string][]usage.Reading) ([]api.AccountReport, map[string][]usage.Reading) {
	out := slices.Clone(rows)
	carried := map[string][]usage.Reading{}
	for i := range out {
		if readings := pending[out[i].Name]; len(readings) > 0 {
			out[i].Readings = readings
			carried[out[i].Name] = readings
		}
	}

	return out, carried
}
