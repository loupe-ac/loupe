// Package api talks to the Loupe HTTP API over the user's API token.
package api

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"math"
	"net/http"
	"net/url"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"
	"unicode"
	"unicode/utf8"

	"github.com/loupe-ac/loupe/cli/internal/usage"
)

// Site is one entry of GET /api/v1/bridge/projects. A project with no slug yet sends a
// null slug, which decodes as "".
type Site struct {
	ID   string `json:"id"`
	Slug string `json:"slug"`
	Name string `json:"name"`
	// CollectFullText says the bridge sends the raw input of each tool call.
	CollectFullText bool `json:"collectFullText"`
	// SubcommandPrograms are the programs whose subcommand a signature keeps.
	// nil means the bridge's default list, and an empty list keeps none.
	SubcommandPrograms []string `json:"subcommandPrograms"`
	// SkillPackages names the skill packages a worker of the project needs.
	// nil means the app sent none, as an older app does. PackagesIn treats a
	// list that is not valid the same way.
	SkillPackages []string `json:"skillPackages"`
	// NeedsProfile says whether the project needs a repository profile. nil
	// means the app sent none, as an older app does.
	NeedsProfile *bool `json:"needsProfile"`
	// DiscoveryRemains says whether the owner still has to start discovery. nil
	// means the app sent none, as an older app or the create call does.
	DiscoveryRemains *bool `json:"discoveryRemains"`
	// GitHub holds the GitHub facts of the project. nil means the app sent
	// none, as an older app or the create call does, and every fact reads as
	// unknown.
	GitHub *GitHubFacts `json:"github"`
	// Domain and AllowedOrigins come back from the create call only. An
	// instance that predates them leaves both empty.
	Domain         string   `json:"domain"`
	AllowedOrigins []string `json:"allowedOrigins"`
}

// GitHubFacts is what the app knows of the GitHub repositories of a project.
type GitHubFacts struct {
	// AppInstalled says the Loupe GitHub App is installed for the project.
	AppInstalled bool               `json:"appInstalled"`
	Repositories []GitHubRepository `json:"repositories"`
}

// GitHubRepository is one GitHub repository of a project. A nil pointer
// means the app does not know the fact yet.
type GitHubRepository struct {
	Path string `json:"path"`
	// AppInstalled says a live installation of the Loupe GitHub App
	// delivers this repository. nil means an older app sent no value.
	AppInstalled  *bool   `json:"appInstalled"`
	DefaultBranch *string `json:"defaultBranch"`
	// RulesRead is "ok", "plan-limited" or "refused".
	RulesRead      *string `json:"rulesRead"`
	ReviewRequired *bool   `json:"reviewRequired"`
	// MergeApproval is "agent" or "person". nil means no source sets it.
	MergeApproval       *string `json:"mergeApproval"`
	MergeApprovalSource string  `json:"mergeApprovalSource"`
	// MergeApprovalPullRequestURL is the pull request that writes the answer
	// the owner gave in the inbox into .loupe.yaml. nil means there is none.
	MergeApprovalPullRequestURL *string `json:"mergeApprovalPullRequestUrl"`
}

// PackagesIn returns the skill packages a worker of the site needs, from the
// packages held. A site with no list, or with a list that is not valid, gets
// every package held, which is what a project gets before the app sends the list.
func (s Site) PackagesIn(held []string) []string {
	if !validPackages(s.SkillPackages) {
		return slices.Clone(held)
	}

	return slices.Clone(s.SkillPackages)
}

// packageName is what the app accepts as a skill package name.
var packageName = regexp.MustCompile(`^[a-z][a-z0-9]*(-[a-z0-9]+)*$`)

// validPackages reports whether names is a list of one or more different
// package names, the rule of the app for a template.
func validPackages(names []string) bool {
	if len(names) == 0 {
		return false
	}
	seen := make(map[string]bool, len(names))
	for _, name := range names {
		if len(name) > 64 || !packageName.MatchString(name) || seen[name] {
			return false
		}
		seen[name] = true
	}

	return true
}

// ProfileNeeded says whether the project needs a repository profile. A site
// with no value needs one, as a project did before the app sent the value.
func (s Site) ProfileNeeded() bool {
	return s.NeedsProfile == nil || *s.NeedsProfile
}

// DiscoveryToStart says whether the owner still has to start discovery. A site
// with no value counts as yes, because nothing proves that a run started.
func (s Site) DiscoveryToStart() bool {
	return s.DiscoveryRemains == nil || *s.DiscoveryRemains
}

// EventsProject is one project of GET /api/v1/bridge/events. Its events arrive on the
// caller's topic. A project with no slug yet sends a null slug.
type EventsProject struct {
	ID   string `json:"id"`
	Slug string `json:"slug"`
	Name string `json:"name"`
}

// InboxFlag is the flag that switches the inbox on.
const InboxFlag = "inbox.enabled"

// Events is the response of GET /api/v1/bridge/events: the hub, the caller's own topic,
// a subscriber JWT for that topic, the projects whose events arrive on it, and
// the feature flags the server shares with a bridge.
type Events struct {
	HubURL   string          `json:"hubUrl"`
	JWT      string          `json:"jwt"`
	Topic    string          `json:"topic"`
	Projects []EventsProject `json:"projects"`
	// Flags holds values of several types. A server older than the map sends
	// none, and every flag then reads as off.
	Flags map[string]any `json:"flags"`
	// CliRange is the range of CLI versions the server supports. An older
	// server sends none.
	CliRange string `json:"cliRange"`
	// RevokedReleaseKeys lists the fingerprints of release keys the server
	// revoked. An older server sends none.
	RevokedReleaseKeys []string `json:"revokedReleaseKeys"`
	// Head is the highest outbox sequence of the caller's projects, and 0 when
	// they hold no event. An older server sends none, which reads as nil.
	Head *int64 `json:"head"`
}

// HeartbeatIntervalFlag is the flag that holds the seconds between two
// heartbeats.
const HeartbeatIntervalFlag = "bridge.heartbeat_interval_seconds"

// HostSamplingFlag switches the host samples on, and HostSampleIntervalFlag
// holds the seconds between two of them.
const (
	HostSamplingFlag       = "bridge.host_sampling_enabled"
	HostSampleIntervalFlag = "bridge.host_sample_interval_seconds"
)

// maxSeconds keeps a number of seconds inside what a time.Duration holds.
const maxSeconds = math.MaxInt64 / int64(time.Second)

// Enabled reports whether the server sent the flag name as the boolean true.
func (e Events) Enabled(name string) bool {
	on, ok := e.Flags[name].(bool)

	return ok && on
}

// Seconds reads the flag name as a whole number of seconds above zero. It
// reports false for a missing flag and for any other value.
func (e Events) Seconds(name string) (int, bool) {
	n, ok := e.Flags[name].(float64)
	if !ok || n < 1 || n > float64(maxSeconds) || n != math.Trunc(n) {
		return 0, false
	}

	return int(n), true
}

// StopSigtermFlag and StopSigkillFlag hold the waits of the stop ladder, in
// milliseconds.
const (
	StopSigtermFlag = "bridge.stop_sigterm_after_ms"
	StopSigkillFlag = "bridge.stop_sigkill_after_ms"
)

// Milliseconds reads the flag name as a whole number of milliseconds above
// zero. It reports false for a missing flag and for any other value.
func (e Events) Milliseconds(name string) (time.Duration, bool) {
	n, ok := e.Flags[name].(float64)
	if !ok || n < 1 || n > float64(math.MaxInt64/int64(time.Millisecond)) || n != math.Trunc(n) {
		return 0, false
	}

	return time.Duration(n) * time.Millisecond, true
}

// maxBody caps a success body the client decodes. A columns or sites list is
// far smaller, and a misrouted proxy must not make the bridge read without end.
const maxBody = 1 << 20

// decodeBody decodes a success body of at most maxBody bytes into v.
func decodeBody(body io.Reader, v any) error {
	return decodeBodyUpTo(body, v, maxBody)
}

// decodeBodyUpTo decodes a success body of at most limit bytes into v.
func decodeBodyUpTo(body io.Reader, v any, limit int) error {
	data, err := io.ReadAll(io.LimitReader(body, int64(limit)+1))
	if err != nil {
		return err
	}
	if len(data) > limit {
		return fmt.Errorf("the response body is larger than %d bytes", limit)
	}

	return json.Unmarshal(data, v)
}

// TokenSource gives the bearer token for each request.
type TokenSource interface {
	// Token gives a token to send now.
	Token(ctx context.Context) (string, error)
	// Refresh gives a new token after the server rejected the token rejected.
	// A source that cannot refresh returns ErrNoRefresh.
	Refresh(ctx context.Context, rejected string) (string, error)
}

// ErrNoRefresh is the answer of a source with nothing to refresh.
var ErrNoRefresh = errors.New("this token cannot be refreshed")

// StaticToken is an API token that never changes.
type StaticToken string

// Token gives the token itself.
func (t StaticToken) Token(context.Context) (string, error) { return string(t), nil }

// Refresh always returns ErrNoRefresh.
func (t StaticToken) Refresh(context.Context, string) (string, error) { return "", ErrNoRefresh }

// Client is a Loupe API client bound to one base URL and token source.
type Client struct {
	baseURL string
	tokens  TokenSource
	http    *http.Client
	// project is the id the site-review methods send as ProjectHeader.
	project string
}

// New builds a Client for a static API token. A nil http.Client falls back to
// http.DefaultClient.
func New(baseURL, token string, hc *http.Client) *Client {
	return NewWithSource(baseURL, StaticToken(token), hc)
}

// NewWithSource builds a Client whose token can change, such as a device login
// that refreshes.
func NewWithSource(baseURL string, tokens TokenSource, hc *http.Client) *Client {
	if hc == nil {
		hc = http.DefaultClient
	}

	return &Client{baseURL: strings.TrimRight(baseURL, "/"), tokens: tokens, http: hc}
}

// do sends req with the current token. On a 401 it asks the source for a new
// token and sends req once more, so a token that expired or rotated in another
// process costs one extra request, never a failed call.
func (c *Client) do(req *http.Request) (*http.Response, error) {
	token, err := c.tokens.Token(req.Context())
	if err != nil {
		return nil, err
	}
	req.Header.Set("Authorization", "Bearer "+token)
	resp, err := c.http.Do(req)
	if err != nil {
		return resp, err
	}
	if resp.StatusCode != http.StatusUnauthorized {
		return c.unansweredCheck(resp)
	}

	fresh, err := c.tokens.Refresh(req.Context(), token)
	if errors.Is(err, ErrNoRefresh) {
		return resp, nil
	}
	resp.Body.Close()
	if err != nil {
		return nil, err
	}

	retry := req.Clone(req.Context())
	if req.GetBody != nil {
		if retry.Body, err = req.GetBody(); err != nil {
			return nil, err
		}
	}
	retry.Header.Set("Authorization", "Bearer "+fresh)

	resp, err = c.http.Do(retry)
	if err != nil {
		return resp, err
	}

	return c.unansweredCheck(resp)
}

// retiredAppHost is the address the app had before it moved to app.loupe.ac.
// Its host now serves the marketing site and answers an HTML 404 to every API
// path. A self-hosted server that is too old for a route also answers an HTML
// 404, so only this host gets the message below.
const retiredAppHost = "loupe.ac"

// ErrInstanceUnanswered marks an HTML 404 from the retired app host. The API
// answers its own 404 in JSON.
var ErrInstanceUnanswered = errors.New("the instance address does not answer")

// unansweredCheck turns an HTML 404 into ErrInstanceUnanswered, once for every
// call that goes through do.
func (c *Client) unansweredCheck(resp *http.Response) (*http.Response, error) {
	if resp.StatusCode != http.StatusNotFound || !strings.EqualFold(resp.Request.URL.Hostname(), retiredAppHost) || !strings.HasPrefix(strings.ToLower(strings.TrimSpace(resp.Header.Get("Content-Type"))), "text/html") {
		return resp, nil
	}
	resp.Body.Close()

	return nil, fmt.Errorf("%w: %s serves no API (HTTP 404). Run `loupe login --url <instance address>` to sign in to the right instance", ErrInstanceUnanswered, c.baseURL)
}

// BridgeHeader names the bridge on the events routes. The server serves them
// only to a bridge of the caller whose last heartbeat says it runs work
// requests.
const BridgeHeader = "X-Loupe-Bridge"

// ErrUpgradeRequired marks the 426 of an events route: the server serves no
// bridge that runs no work requests. A retry cannot change that.
var ErrUpgradeRequired = errors.New("the server refuses this bridge")

// upgradeRequired reads the message of a 426 answer.
func upgradeRequired(body io.Reader) error {
	var refusal struct {
		Detail string `json:"detail"`
	}
	_ = decodeBody(body, &refusal)
	if refusal.Detail == "" {
		refusal.Detail = "upgrade the loupe CLI"
	}

	return fmt.Errorf("%w (HTTP 426): %s", ErrUpgradeRequired, refusal.Detail)
}

// Events fetches the hub, the caller's topic, a subscriber JWT for it, and the
// projects the caller owns, for the bridge bridgeID.
func (c *Client) Events(ctx context.Context, bridgeID string) (Events, error) {
	var out Events
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, c.baseURL+"/api/v1/bridge/events", nil)
	if err != nil {
		return out, err
	}
	req.Header.Set("Accept", "application/json")
	req.Header.Set(BridgeHeader, bridgeID)

	resp, err := c.do(req)
	if err != nil {
		return out, fmt.Errorf("request events: %w", err)
	}
	defer resp.Body.Close()

	switch resp.StatusCode {
	case http.StatusOK:
	case http.StatusUnauthorized, http.StatusForbidden:
		return out, fmt.Errorf("credentials rejected (HTTP %d): the API token must have the agent scope", resp.StatusCode)
	case http.StatusNotFound:
		return out, errors.New("the server has no GET /api/v1/bridge/events endpoint: push is switched off on this Loupe instance, or the server is older than this bridge")
	case http.StatusUpgradeRequired:
		return out, upgradeRequired(resp.Body)
	default:
		body, _ := io.ReadAll(io.LimitReader(resp.Body, 512))
		return out, fmt.Errorf("events request failed (HTTP %d): %s", resp.StatusCode, strings.TrimSpace(string(body)))
	}

	if err := decodeBody(resp.Body, &out); err != nil {
		return out, fmt.Errorf("decode events: %w", err)
	}
	if out.Topic == "" {
		return out, errors.New("GET /api/v1/bridge/events returned no topic: the server is older than this bridge")
	}

	return out, nil
}

// ReplayEvent is one outbox event of GET /api/v1/bridge/events/replay. ID holds the
// outbox sequence as text, the same text the hub sends as the SSE id, and Data
// the payload the hub sends.
type ReplayEvent struct {
	ID   string `json:"id"`
	Type string `json:"type"`
	Data string `json:"data"`
}

// Replay is one page of GET /api/v1/bridge/events/replay.
type Replay struct {
	Events  []ReplayEvent `json:"events"`
	HasMore bool          `json:"hasMore"`
}

// maxReplayBody caps a replay page. A page holds up to 200 events above the
// cursor and up to 200 repeated ones, so it can pass maxBody.
const maxReplayBody = 16 << 20

// Replay reads the page of outbox events that follows the sequence after, for
// the bridge bridgeID.
func (c *Client) Replay(ctx context.Context, bridgeID string, after int64) (Replay, error) {
	var out Replay
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, c.baseURL+"/api/v1/bridge/events/replay?after="+strconv.FormatInt(after, 10), nil)
	if err != nil {
		return out, err
	}
	req.Header.Set("Accept", "application/json")
	req.Header.Set(BridgeHeader, bridgeID)

	resp, err := c.do(req)
	if err != nil {
		return out, fmt.Errorf("request replay: %w", err)
	}
	defer resp.Body.Close()

	switch resp.StatusCode {
	case http.StatusOK:
	case http.StatusUnauthorized, http.StatusForbidden:
		return out, fmt.Errorf("credentials rejected (HTTP %d): the API token must have the agent scope", resp.StatusCode)
	case http.StatusNotFound:
		return out, errors.New("the server has no GET /api/v1/bridge/events/replay endpoint: push is switched off on this Loupe instance, or the server is older than this bridge")
	case http.StatusTooManyRequests:
		return out, errors.New("the replay request hit its rate limit (HTTP 429)")
	case http.StatusUpgradeRequired:
		return out, upgradeRequired(resp.Body)
	default:
		body, _ := io.ReadAll(io.LimitReader(resp.Body, 512))
		return out, fmt.Errorf("replay request failed (HTTP %d): %s", resp.StatusCode, strings.TrimSpace(string(body)))
	}

	if err := decodeBodyUpTo(resp.Body, &out, maxReplayBody); err != nil {
		return out, fmt.Errorf("decode replay: %w", err)
	}

	return out, nil
}

// CardHold is one held card of GET /api/v1/bridge/card-holds.
type CardHold struct {
	ProjectID string `json:"projectId"`
	CardID    string `json:"cardId"`
}

// ErrNoCardHolds is the 404 of a server older than the held list.
var ErrNoCardHolds = errors.New("the server has no GET /api/v1/bridge/card-holds endpoint")

// CardHolds reads the held cards of every project the token reaches.
func (c *Client) CardHolds(ctx context.Context) ([]CardHold, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, c.baseURL+"/api/v1/bridge/card-holds", nil)
	if err != nil {
		return nil, err
	}
	req.Header.Set("Accept", "application/json")

	resp, err := c.do(req)
	if err != nil {
		return nil, fmt.Errorf("request card holds: %w", err)
	}
	defer resp.Body.Close()

	switch resp.StatusCode {
	case http.StatusOK:
	case http.StatusUnauthorized, http.StatusForbidden:
		return nil, fmt.Errorf("credentials rejected (HTTP %d): the API token must have the agent scope", resp.StatusCode)
	case http.StatusNotFound:
		return nil, ErrNoCardHolds
	default:
		body, _ := io.ReadAll(io.LimitReader(resp.Body, 512))
		return nil, fmt.Errorf("card holds request failed (HTTP %d): %s", resp.StatusCode, strings.TrimSpace(string(body)))
	}

	var out struct {
		Holds []CardHold `json:"holds"`
	}
	if err := decodeBody(resp.Body, &out); err != nil {
		return nil, fmt.Errorf("decode card holds: %w", err)
	}

	return out.Holds, nil
}

// Column is one column of a project's board.
type Column struct {
	Slug     string `json:"slug"`
	Label    string `json:"label"`
	Terminal bool   `json:"terminal"`
	Default  bool   `json:"default"`
}

// ProjectColumns is the response of GET /api/v1/bridge/projects/{handle}/columns.
// A server that predates project slugs sends a null slug, which decodes as "".
type ProjectColumns struct {
	Project struct {
		ID   string `json:"id"`
		Slug string `json:"slug"`
	} `json:"project"`
	Columns []Column `json:"columns"`
}

// ErrProjectNotFound is returned when the server knows no project of the
// caller by that handle.
var ErrProjectNotFound = errors.New("project not found")

// ErrProjectAmbiguous is returned when the handle names more than one of the
// caller's projects.
var ErrProjectAmbiguous = errors.New("project handle is ambiguous")

// ErrEndpointMissing is returned for a 404 that carries no error code, which
// is the answer of a server that predates the endpoint.
var ErrEndpointMissing = errors.New("the server has no columns endpoint")

// routeMissing reports whether a 404 body names no cause, names the code of an
// unknown route, or names the code of a route behind a flag that is off. Each one
// means that the server does not serve the endpoint now.
func routeMissing(code string) bool {
	return code == "" || code == "route_not_found" || code == "http_404"
}

// notFound reads which 404 the server meant from its JSON error code.
func notFound(body io.Reader) error {
	var payload struct {
		Code string `json:"code"`
	}
	_ = json.NewDecoder(io.LimitReader(body, 4096)).Decode(&payload)

	switch payload.Code {
	case "project_not_found":
		return ErrProjectNotFound
	default:
		return ErrEndpointMissing
	}
}

// Columns fetches the board columns of one of the caller's projects, by id or
// slug.
func (c *Client) Columns(ctx context.Context, handle string) (ProjectColumns, error) {
	var out ProjectColumns
	req, err := http.NewRequestWithContext(ctx, http.MethodGet,
		c.baseURL+"/api/v1/bridge/projects/"+url.PathEscape(handle)+"/columns", nil)
	if err != nil {
		return out, err
	}
	req.Header.Set("Accept", "application/json")

	resp, err := c.do(req)
	if err != nil {
		return out, fmt.Errorf("request columns of %s: %w", handle, err)
	}
	defer resp.Body.Close()

	switch resp.StatusCode {
	case http.StatusOK:
	case http.StatusNotFound:
		return out, fmt.Errorf("%w: %s", notFound(resp.Body), handle)
	case http.StatusConflict:
		return out, fmt.Errorf("%w: %s", ErrProjectAmbiguous, handle)
	case http.StatusUnauthorized, http.StatusForbidden:
		return out, fmt.Errorf("columns request rejected (HTTP %d): the API token must have the agent scope", resp.StatusCode)
	default:
		body, _ := io.ReadAll(io.LimitReader(resp.Body, 512))
		return out, fmt.Errorf("columns request for %s failed (HTTP %d): %s", handle, resp.StatusCode, strings.TrimSpace(string(body)))
	}

	if err := decodeBody(resp.Body, &out); err != nil {
		return out, fmt.Errorf("decode columns of %s: %w", handle, err)
	}

	return out, nil
}

// The reasons the work of a mapped project stops.
const (
	ReasonProjectRenamed = "project_renamed"
	ReasonProjectGone    = "project_gone"
)

// Sites lists the authenticated user's sites. Login calls it to check a token.
func (c *Client) Sites(ctx context.Context) ([]Site, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, c.baseURL+"/api/v1/bridge/projects", nil)
	if err != nil {
		return nil, err
	}
	req.Header.Set("Accept", "application/json")

	resp, err := c.do(req)
	if err != nil {
		return nil, fmt.Errorf("request sites: %w", err)
	}
	defer resp.Body.Close()

	switch resp.StatusCode {
	case http.StatusOK:
	case http.StatusUnauthorized, http.StatusForbidden:
		return nil, fmt.Errorf("sites request rejected (HTTP %d): the API token must have the agent scope", resp.StatusCode)
	default:
		body, _ := io.ReadAll(io.LimitReader(resp.Body, 512))
		return nil, fmt.Errorf("sites request failed (HTTP %d): %s", resp.StatusCode, strings.TrimSpace(string(body)))
	}

	var payload struct {
		Sites []Site `json:"sites"`
	}
	if err := decodeBody(resp.Body, &payload); err != nil {
		return nil, fmt.Errorf("decode sites: %w", err)
	}

	return payload.Sites, nil
}

// The server's own caps on a report. It refuses a longer value, and a refused
// report is lost, so the client cuts each one to fit.
const (
	maxRunOutput     = 4000
	maxFailureReason = 1000
	maxRuleName      = 100
)

// ErrReportRefused marks a report the server refuses again for the same reason:
// a token it will not take, a handle it does not know, or a body it reads as
// invalid. A retry cannot turn any of those into a stored row.
var ErrReportRefused = errors.New("the server refused the worker run report")

// SkillReport is the state of one skill package in the store of the bridge.
// State is "current" or "failed". Version is the highest version the store holds
// that the CLI can use, and Reason says why a package failed.
type SkillReport struct {
	Package string `json:"package"`
	Version string `json:"version"`
	State   string `json:"state"`
	Reason  string `json:"reason,omitempty"`
}

// Heartbeat is the body of PUT /api/v1/bridge/bridges/{bridgeId}/heartbeat: the ids of
// the projects the bridge follows, the build it runs, where its own update
// stands, and its hooks. The server keeps its stored hooks when the key is
// absent and clears them on [], so a nil list sends no key and an empty one
// sends [].
type Heartbeat struct {
	Projects   []string         `json:"projects"`
	CLIVersion string           `json:"cliVersion"`
	Update     *HeartbeatUpdate `json:"update,omitempty"`
	Hooks      []HookReport     `json:"hooks,omitzero"`
	// Skills holds one row for each skill package the bridge keeps. Nil sends
	// no key, and an empty list sends [], which clears the stored rows.
	Skills []SkillReport `json:"skills,omitzero"`
	// WorkerPools is nil until the router reports its pools.
	WorkerPools []WorkerPoolReport `json:"workerPools,omitzero"`
	// Paused and Capabilities send no key when nil, which keeps what the
	// server holds.
	Paused       *bool    `json:"paused,omitempty"`
	Capabilities []string `json:"capabilities,omitzero"`
	// WorkKinds lists the kinds of work the bridge can run. Nil sends no key,
	// and an empty list sends [].
	WorkKinds []string `json:"workKinds,omitzero"`
	// WorkClaims are the claims whose leases the heartbeat renews. Nil sends
	// no key. The client sends at most MaxWorkClaims of them.
	WorkClaims []WorkClaim `json:"workClaims,omitzero"`
	// Name sends no key when nil, which keeps the stored name, and "" clears it.
	Name *string `json:"name,omitempty"`
	// HostSamples sends no key when empty. The client sends the oldest
	// HostSamplesPerHeartbeat of them.
	HostSamples []HostSample `json:"hostSamples,omitempty"`
	// GitIdentities follows the same rule as Repositories: nil sends no key
	// and keeps the rows the server holds, and an empty list sends [].
	GitIdentities []GitIdentityReport `json:"gitIdentities,omitzero"`
	// GitIdentitiesAge is the number of seconds since the bridge read the
	// GitIdentities rows, so the server dates them from the read.
	GitIdentitiesAge int64 `json:"gitIdentitiesAge,omitzero"`
	// Accounts is nil until the bridge checked its accounts, which sends no
	// key and keeps the rows the server holds.
	Accounts []AccountReport `json:"accounts,omitzero"`
	// CommandEntries and Worktrees follow the same rule: nil sends no key and
	// keeps the rows the server holds, and an empty list sends [] and clears
	// them.
	CommandEntries []CommandEntryReport `json:"commandEntries,omitzero"`
	Worktrees      []WorktreeReport     `json:"worktrees,omitzero"`
	// Repositories follows the same rule: nil sends no key and keeps the rows
	// the server holds.
	Repositories []RepositoryReport `json:"repositories,omitzero"`
	// RepositoryEntries follows the same rule: nil sends no key and keeps the
	// rows the server holds, and an empty list sends [].
	RepositoryEntries []RepositoryEntryReport `json:"repositoryEntries,omitzero"`
	// InteractiveSessions holds one reading for each session the last reply
	// named in WatchSessions. An empty list sends no key.
	InteractiveSessions []InteractiveSessionReading `json:"interactiveSessions,omitempty"`
	// Skipped lists each offered request the bridge skipped since its last
	// heartbeat, because the account it matched is blocked. An empty list
	// sends no key.
	Skipped []SkippedWork `json:"skipped,omitempty"`
}

// SkippedWork is an offered request that the bridge skipped, and the account
// it matched.
type SkippedWork struct {
	WorkRequestID string `json:"workRequestId"`
	Account       string `json:"account"`
}

// InteractiveSessionReading is what the bridge sees of one interactive
// session. A nil Alive means the bridge cannot tell. A nil TranscriptAt means
// the bridge found no transcript. Both send null.
type InteractiveSessionReading struct {
	SessionID    string     `json:"sessionId"`
	Alive        *bool      `json:"alive"`
	TranscriptAt *time.Time `json:"transcriptAt"`
}

// The most rows of each list a heartbeat carries.
const (
	MaxCommandEntries    = 50
	MaxWorktrees         = 200
	MaxRepositories      = 500
	MaxGitIdentities     = 500
	MaxRepositoryEntries = 500
)

// The longest branch and blob id of a repository entry row.
const (
	maxEntryBranch = 255
	maxEntryBlob   = 64
)

// RepositoryEntryReport says how the repository file of one followed project
// compares with the copy that the owner confirmed. Each key is always sent.
// Only a pending row has a Diff, and an empty PendingBlob then means that the
// branch no longer holds the file. DiffTruncated says that Diff does not show
// the whole change.
type RepositoryEntryReport struct {
	ProjectID     string `json:"projectId"`
	State         string `json:"state"`
	Branch        string `json:"branch"`
	ConfirmedBlob string `json:"confirmedBlob"`
	PendingBlob   string `json:"pendingBlob"`
	Diff          string `json:"diff"`
	DiffTruncated bool   `json:"diffTruncated"`
}

// CommandEntryReport is one command entry of the rule file. Run holds the
// argv with its placeholders unfilled.
type CommandEntryReport struct {
	Name        string               `json:"name"`
	Description string               `json:"description"`
	Params      []CommandParamReport `json:"params"`
	Run         []string             `json:"run"`
	Timeout     string               `json:"timeout"`
	// ProjectID is the project of a project entry. The server reads a row with
	// none as a shared entry, which every project runs but ExceptProjects.
	ProjectID      string   `json:"projectId,omitempty"`
	ExceptProjects []string `json:"exceptProjects,omitempty"`
}

// CommandParamReport is one parameter of a command entry.
type CommandParamReport struct {
	Name        string `json:"name"`
	Pattern     string `json:"pattern"`
	Description string `json:"description"`
}

// WorktreeReport is one git worktree of a followed project, on a branch.
type WorktreeReport struct {
	ProjectID string `json:"projectId"`
	Branch    string `json:"branch"`
	Path      string `json:"path"`
}

// RepositoryReport is the folder of one followed project and its origin
// remote. RemoteURL is empty when git has none to give.
type RepositoryReport struct {
	ProjectID string `json:"projectId"`
	Path      string `json:"path"`
	RemoteURL string `json:"remoteUrl"`
}

// The modes of a git identity row.
const (
	GitModeAgentAccount = "agent_account"
	GitModeAppToken     = "app_token"
	GitModeMachine      = "machine"
)

// GitIdentityReport is the git identity that a worker of one followed project
// pushes as. CommitName and PushLogin are empty when unknown, and GitHubUserID
// is nil then. The row holds no token.
type GitIdentityReport struct {
	ProjectID    string `json:"projectId"`
	Mode         string `json:"mode"`
	CommitName   string `json:"commitName"`
	PushLogin    string `json:"pushLogin"`
	GitHubUserID *int64 `json:"githubUserId"`
}

// The states of an account row.
const (
	AccountReady   = "ready"
	AccountFailing = "failing"
)

// AccountReport is the state of one account that the rule file uses. Reason
// is a short fixed phrase, and names no path and no identity.
type AccountReport struct {
	Name    string `json:"name"`
	Harness string `json:"harness"`
	State   string `json:"state"`
	Reason  string `json:"reason,omitempty"`
	// Cause is CauseLogin for a failing account that a new login mends.
	Cause string `json:"cause,omitempty"`
	// LoginExpiresAt is the end of the login, in RFC 3339 form, UTC, with no
	// fraction. It is empty when no check read one, and for a Codex account.
	LoginExpiresAt string `json:"loginExpiresAt,omitempty"`
	// Temporary says the checks only ran out of time, so a later one can pass.
	Temporary bool `json:"temporary,omitempty"`
	// Used is false for an account no rule runs on.
	Used bool `json:"used"`
	// FailedProjects lists the projects the account failed its check for. An
	// account with only these stays ready, and Loupe holds back the work of
	// those projects on it.
	FailedProjects []FailedProject `json:"failedProjects,omitempty"`
	// AppPrompts marks the account that runs the app prompts, so Loupe can
	// apply FailedProjects to a kind that no work entry maps.
	AppPrompts bool `json:"appPrompts,omitempty"`
	// Kinds are the work kinds that can run on the account, through a work
	// entry or an experiment variant. StopAt is the use, in percent, at which
	// Loupe stops new work on the account. Readings are the latest reading of
	// each window since the last heartbeat. A Loupe that does not know a key
	// ignores it. Kinds is never null, so Loupe can tell a bridge that
	// reports kinds from an older one.
	Kinds    []string        `json:"kinds"`
	StopAt   int             `json:"stopAt,omitempty"`
	Readings []usage.Reading `json:"readings,omitempty"`
}

// FailedProject is a project an account failed its check for. Reason is a short
// fixed phrase, and names no path and no identity.
type FailedProject struct {
	ProjectID string `json:"projectId"`
	Reason    string `json:"reason"`
	// Temporary says the checks only ran out of time, so a later one can pass.
	Temporary bool `json:"temporary,omitempty"`
}

// MaxHostSamples caps the samples the bridge keeps. HostSamplesPerHeartbeat
// caps one heartbeat, so its samples stay a small part of its body.
const (
	MaxHostSamples          = 720
	HostSamplesPerHeartbeat = 60
)

// HostSample is one reading of the host the bridge runs on. CPUPct holds one
// percent for each core. BatteryPct and OnAC are nil when the bridge cannot
// tell, which a host with no battery also gives for BatteryPct.
type HostSample struct {
	SampledAt  time.Time `json:"sampledAt"`
	CPUPct     []float64 `json:"cpuPct"`
	MemUsed    int64     `json:"memUsed"`
	MemTotal   int64     `json:"memTotal"`
	SwapUsed   int64     `json:"swapUsed"`
	BatteryPct *float64  `json:"batteryPct"`
	OnAC       *bool     `json:"onAc"`
}

// HeartbeatReply is what the server answers to a heartbeat. Paused is nil when
// the reply has no paused key, as from an older server.
type HeartbeatReply struct {
	CLIRange string
	// RevokedReleaseKeys lists the fingerprints of revoked release keys. Nil
	// says the reply names none.
	RevokedReleaseKeys []string
	Paused             *bool
	// Commands are decoded and not checked. Run each through
	// event.CheckCommand before use.
	Commands []Command
	// WorkRequests are the open offers, decoded and not checked. Run each
	// through event.CheckWorkRequest before use. LostClaims are the ids of
	// the claims this bridge no longer holds, in lower case.
	WorkRequests []WorkRequest
	LostClaims   []string
	// WatchSessions are the ids of the open interactive runs this bridge
	// launched. The next heartbeat carries a reading for each.
	WatchSessions []string
	// BlockedAccounts are the accounts that take no new work, with the time
	// they come free. Nil says the reply holds no such key, and keeps the
	// list the bridge holds. An empty list clears it.
	BlockedAccounts []BlockedAccount
}

// BlockedAccount is an account at its limit or above its stop value.
type BlockedAccount struct {
	Account string    `json:"account"`
	Until   time.Time `json:"until"`
}

// WorkerPoolReport is the size of one worker pool, the slots its runs take,
// and the events that wait for it.
type WorkerPoolReport struct {
	Name   string `json:"name"`
	Size   int    `json:"size"`
	InUse  int    `json:"inUse"`
	Queued int    `json:"queued"`
}

// HeartbeatUpdate is where the bridge's own update stands. Version names the
// release the state is about, when there is one.
type HeartbeatUpdate struct {
	State   string `json:"state"`
	Version string `json:"version,omitempty"`
	// Install is homebrew for a binary that Homebrew installed, and empty
	// otherwise.
	Install string `json:"install,omitempty"`
}

// HookReport is how the last run of one hook package on one event went.
// LastRunAt is RFC 3339, and empty for a hook that has not run.
type HookReport struct {
	Package   string `json:"package"`
	Ref       string `json:"ref"`
	Event     string `json:"event"`
	LastRunAt string `json:"lastRunAt,omitempty"`
	Outcome   string `json:"outcome"`
	Error     string `json:"error,omitempty"`
}

// The server's caps, which it measures trimmed.
const (
	maxCLIVersion  = 100
	maxHookPackage = 300
	maxHookRef     = 100
	maxHookError   = 500
)

// MaxHookRows is how many hook rows the server keeps: one per package and
// event.
const MaxHookRows = 100

// ErrHeartbeatMissing marks a 404, which is the answer of a server that
// predates the heartbeat or has agent push switched off. The route sends no
// error code, so the two read the same.
var ErrHeartbeatMissing = errors.New("the server has no heartbeat endpoint, or agent push is switched off")

// Heartbeat tells the server that this bridge runs, and returns its reply. A
// server that sends no range yields "".
func (c *Client) Heartbeat(ctx context.Context, bridgeID string, hb Heartbeat) (HeartbeatReply, error) {
	if hb.Projects == nil {
		hb.Projects = []string{}
	}
	hb.CLIVersion = clip(strings.TrimSpace(hb.CLIVersion), maxCLIVersion)
	if hb.Hooks != nil {
		rows := make([]HookReport, 0, min(len(hb.Hooks), MaxHookRows))
		for _, row := range hb.Hooks[:min(len(hb.Hooks), MaxHookRows)] {
			row.Package = clip(strings.TrimSpace(row.Package), maxHookPackage)
			row.Ref = clip(strings.TrimSpace(row.Ref), maxHookRef)
			row.Error = clip(strings.TrimSpace(row.Error), maxHookError)
			rows = append(rows, row)
		}
		hb.Hooks = rows
	}
	if len(hb.WorkClaims) > MaxWorkClaims {
		hb.WorkClaims = hb.WorkClaims[:MaxWorkClaims]
	}
	if len(hb.CommandEntries) > MaxCommandEntries {
		hb.CommandEntries = hb.CommandEntries[:MaxCommandEntries]
	}
	if len(hb.Worktrees) > MaxWorktrees {
		hb.Worktrees = hb.Worktrees[:MaxWorktrees]
	}
	if len(hb.Repositories) > MaxRepositories {
		hb.Repositories = hb.Repositories[:MaxRepositories]
	}
	if hb.RepositoryEntries != nil {
		rows := make([]RepositoryEntryReport, 0, min(len(hb.RepositoryEntries), MaxRepositoryEntries))
		for _, row := range hb.RepositoryEntries[:min(len(hb.RepositoryEntries), MaxRepositoryEntries)] {
			row.Branch = clip(row.Branch, maxEntryBranch)
			row.ConfirmedBlob = clip(row.ConfirmedBlob, maxEntryBlob)
			row.PendingBlob = clip(row.PendingBlob, maxEntryBlob)
			rows = append(rows, row)
		}
		hb.RepositoryEntries = rows
	}
	if len(hb.GitIdentities) > MaxGitIdentities {
		hb.GitIdentities = hb.GitIdentities[:MaxGitIdentities]
	}
	if len(hb.HostSamples) > HostSamplesPerHeartbeat {
		hb.HostSamples = hb.HostSamples[:HostSamplesPerHeartbeat]
	}
	body, err := json.Marshal(hb)
	if err != nil {
		return HeartbeatReply{}, err
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodPut,
		c.baseURL+"/api/v1/bridge/bridges/"+url.PathEscape(bridgeID)+"/heartbeat", bytes.NewReader(body))
	if err != nil {
		return HeartbeatReply{}, err
	}
	req.Header.Set("Accept", "application/json")
	req.Header.Set("Content-Type", "application/json")

	resp, err := c.do(req)
	if err != nil {
		return HeartbeatReply{}, fmt.Errorf("send the heartbeat: %w", err)
	}
	defer resp.Body.Close()

	switch {
	case resp.StatusCode == http.StatusOK:
		// The heartbeat landed, so a reply it cannot read is not a failure.
		var reply struct {
			CLIRange      string            `json:"cliRange"`
			Revoked       []string          `json:"revokedReleaseKeys"`
			Paused        *bool             `json:"paused"`
			Commands      []json.RawMessage `json:"commands"`
			WorkRequests  []json.RawMessage `json:"workRequests"`
			LostClaims    []json.RawMessage `json:"lostClaims"`
			WatchSessions []json.RawMessage `json:"watchSessions"`
			Blocked       []json.RawMessage `json:"blockedAccounts"`
		}
		_ = decodeBody(resp.Body, &reply)

		return HeartbeatReply{
			CLIRange:           strings.TrimSpace(reply.CLIRange),
			RevokedReleaseKeys: reply.Revoked,
			Paused:             reply.Paused,
			Commands:           decodeCommands(reply.Commands),
			WorkRequests:       decodeWorkRequests(reply.WorkRequests),
			LostClaims:         decodeLostClaims(reply.LostClaims),
			WatchSessions:      decodeWatchSessions(reply.WatchSessions),
			BlockedAccounts:    decodeBlockedAccounts(reply.Blocked),
		}, nil
	case resp.StatusCode == http.StatusNoContent:
		return HeartbeatReply{}, nil
	case resp.StatusCode == http.StatusNotFound:
		return HeartbeatReply{}, ErrHeartbeatMissing
	default:
		detail, _ := io.ReadAll(io.LimitReader(resp.Body, 512))

		return HeartbeatReply{}, fmt.Errorf("heartbeat failed (HTTP %d): %s", resp.StatusCode, strings.TrimSpace(string(detail)))
	}
}

// CardRead is the answer of the card endpoint: the column a card is in now,
// and whether a person paused the agents on it. An older server sends no held
// key, which reads as false.
type CardRead struct {
	Column string
	Held   bool
}

// ReadCard reads the column and the hold of a card. Any answer other than a 200
// that names a column for this card is an error. The caller resumes on every
// error alike.
func (c *Client) ReadCard(ctx context.Context, handle, cardID string) (CardRead, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet,
		c.baseURL+"/api/v1/bridge/projects/"+url.PathEscape(handle)+"/cards/"+url.PathEscape(cardID), nil)
	if err != nil {
		return CardRead{}, err
	}
	req.Header.Set("Accept", "application/json")

	resp, err := c.do(req)
	if err != nil {
		return CardRead{}, fmt.Errorf("read card %s: %w", cardID, err)
	}
	defer resp.Body.Close()

	if resp.StatusCode != http.StatusOK {
		body, _ := io.ReadAll(io.LimitReader(resp.Body, 512))
		return CardRead{}, fmt.Errorf("card read failed (HTTP %d): %s", resp.StatusCode, strings.TrimSpace(string(body)))
	}

	var raw struct {
		CardID string `json:"cardId"`
		Column string `json:"column"`
		Held   bool   `json:"held"`
	}
	if err := decodeBody(resp.Body, &raw); err != nil {
		return CardRead{}, fmt.Errorf("decode the read of card %s: %w", cardID, err)
	}
	if !strings.EqualFold(raw.CardID, cardID) {
		return CardRead{}, fmt.Errorf("the read of card %s answers for another card, %q", cardID, raw.CardID)
	}
	if raw.Column == "" {
		return CardRead{}, fmt.Errorf("the read of card %s names no column", cardID)
	}

	return CardRead{Column: raw.Column, Held: raw.Held}, nil
}

// clip cuts s to at most limit characters. The server counts characters, so a
// byte count would cut a value that holds a multi-byte character too short.
func clip(s string, limit int) string {
	if utf8.RuneCountInString(s) <= limit {
		return s
	}

	return string([]rune(s)[:limit])
}

// maxModel is the longest model name the server stores.
const maxModel = 100

// skillVersionPattern is the skill version the server takes.
var skillVersionPattern = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._+-]{0,99}$`)

// sendableSkillVersion is version, or "" when the server would refuse it.
func sendableSkillVersion(version string) string {
	if !skillVersionPattern.MatchString(version) {
		return ""
	}

	return version
}

// sendableModel is model, or "" when the server would refuse it for its
// length or for a control or format character.
func sendableModel(model string) string {
	if utf8.RuneCountInString(model) > maxModel || !utf8.ValidString(model) {
		return ""
	}
	for _, r := range model {
		if unicode.In(r, unicode.C) {
			return ""
		}
	}

	return model
}
