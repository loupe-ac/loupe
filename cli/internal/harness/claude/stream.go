package claude

import (
	"bufio"
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"regexp"
	"strings"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/stream"
	"github.com/loupe-ac/loupe/cli/internal/usage"
)

// maxLine is the longest line the reader decodes. It skips a longer one.
var maxLine = 64 << 20

// ReadFile reads the stdout file at path, which claude -p --verbose
// --output-format stream-json wrote.
func ReadFile(path string) (stream.Output, error) {
	f, err := os.Open(path)
	if err != nil {
		return stream.Output{}, fmt.Errorf("read worker output: %w", err)
	}
	defer f.Close()

	return Read(f)
}

// Read reads a stream line by line: one JSON object per line. It finds the
// last result line and one Call for each tool_use block. A session wakes
// after each background task and prints one more result line, so only the
// last one holds the final answer and the usage of the whole run. The older
// --output-format json prints one result line, so the same reader takes both.
// A line that is no JSON object, such as a torn last line, counts for nothing.
func Read(r io.Reader) (stream.Output, error) {
	var rd reader
	br := bufio.NewReaderSize(r, 64<<10)
	var buf []byte
	skipping := false
	for {
		chunk, err := br.ReadSlice('\n')
		if !skipping {
			if len(buf)+len(chunk) > maxLine {
				skipping, buf = true, buf[:0]
			} else {
				buf = append(buf, chunk...)
			}
		}
		if errors.Is(err, bufio.ErrBufferFull) {
			continue
		}
		if !skipping && len(buf) > 0 {
			rd.line(buf)
		}
		buf, skipping = buf[:0], false
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return rd.output(), fmt.Errorf("read worker output: %w", err)
		}
	}

	return rd.output(), nil
}

type entry struct {
	Type            string          `json:"type"`
	Subtype         string          `json:"subtype"`
	Timestamp       string          `json:"timestamp"`
	ParentToolUseID *string         `json:"parent_tool_use_id"`
	Message         json.RawMessage `json:"message"`
	ToolUseResult   json.RawMessage `json:"tool_use_result"`
}

type block struct {
	Type      string          `json:"type"`
	ID        string          `json:"id"`
	Name      string          `json:"name"`
	Input     json.RawMessage `json:"input"`
	ToolUseID string          `json:"tool_use_id"`
	IsError   *bool           `json:"is_error"`
	Content   json.RawMessage `json:"content"`
	Text      json.RawMessage `json:"text"`
}

// reader holds what the lines read so far told.
type reader struct {
	result []byte
	calls  []stream.Call
	// ids holds the tool_use id of each call, and ends how each call ended.
	ids  []string
	ends []stream.End
	// byID maps a tool_use id to its index in calls, and answered marks each
	// call that has a tool result.
	byID     map[string]int
	answered map[int]bool
	// lastChild is the timestamp of the last line each parent call holds.
	lastChild map[string]time.Time
	clock     stream.Clock
	peak      *int64
	turns     int
	// retryNoStatus is set by a retry line with no status and cleared by the
	// next assistant line.
	retryNoStatus bool
	harness       string
	skill         string
	// first is the first main-session assistant message. A streamed message
	// repeats its line as it grows, so the largest count of each field is the
	// final one. A line with another message id ends the turn.
	first     stream.TurnUsage
	firstID   string
	firstDone bool
	firstSeen bool
}

func (rd *reader) line(raw []byte) {
	raw = bytes.TrimSpace(raw)
	var e entry
	if len(raw) == 0 || raw[0] != '{' || json.Unmarshal(raw, &e) != nil {
		return
	}
	if e.Type == "system" {
		rd.init(raw)
		rd.retry(raw, e.Subtype)

		return
	}
	if e.Type == "result" {
		rd.result = bytes.Clone(raw)

		return
	}
	if e.Type != "assistant" && e.Type != "user" {
		return
	}
	if e.Type == "assistant" {
		rd.retryNoStatus = false
	}

	ts, timed := stamp(e.Timestamp)
	if timed {
		rd.clock.Tick(ts)
	}
	parent := ""
	if e.ParentToolUseID != nil {
		parent = *e.ParentToolUseID
	}
	if parent != "" && timed {
		if rd.lastChild == nil {
			rd.lastChild = map[string]time.Time{}
		}
		if ts.After(rd.lastChild[parent]) {
			rd.lastChild[parent] = ts
		}
	}

	var msg struct {
		ID      string          `json:"id"`
		Model   string          `json:"model"`
		Content json.RawMessage `json:"content"`
		Usage   struct {
			Input       *int64 `json:"input_tokens"`
			CacheRead   *int64 `json:"cache_read_input_tokens"`
			CacheCreate *int64 `json:"cache_creation_input_tokens"`
		} `json:"usage"`
	}
	if json.Unmarshal(e.Message, &msg) != nil {
		return
	}
	if u := msg.Usage; e.Type == "assistant" && parent == "" && u.Input != nil && u.CacheRead != nil && u.CacheCreate != nil {
		if size := *u.Input + *u.CacheRead + *u.CacheCreate; rd.peak == nil || size > *rd.peak {
			rd.peak = &size
		}
	}
	// Claude Code writes a refused login as an assistant line of its own, so
	// the agent took no turn.
	if e.Type == "assistant" && isLoginNotice(msg.Model, msg.Content) {
		return
	}
	if e.Type == "assistant" && parent == "" {
		rd.firstTurn(msg.ID, msg.Content, msg.Usage.Input, msg.Usage.CacheRead, msg.Usage.CacheCreate)
	}
	var blocks []block
	if json.Unmarshal(msg.Content, &blocks) != nil {
		return
	}
	if e.Type == "assistant" && parent == "" && !isLimitMessage(blocks) {
		rd.turns++
	}
	agent := asyncAgent(e.ToolUseResult, blocks)
	for _, b := range blocks {
		switch {
		case e.Type == "assistant" && b.Type == "tool_use":
			rd.use(b, ts, parent != "")
		case e.Type == "user" && b.Type == "tool_result":
			rd.answer(b, ts, timed, agent)
		}
	}
}

// firstTurn folds one main-session assistant line into the first turn. A line
// with no id, a usage limit notice, or a missing count does not count.
func (rd *reader) firstTurn(id string, content json.RawMessage, input, read, write *int64) {
	if rd.firstDone || id == "" {
		return
	}
	if rd.firstID == "" {
		var blocks []block
		_ = json.Unmarshal(content, &blocks)
		if isLimitMessage(blocks) {
			return
		}
		rd.firstID = id
	}
	if id != rd.firstID {
		rd.firstDone = true

		return
	}
	if input == nil || read == nil || write == nil {
		return
	}
	rd.firstSeen = true
	rd.first.InputTokens = max(rd.first.InputTokens, *input)
	rd.first.CacheReadTokens = max(rd.first.CacheReadTokens, *read)
	rd.first.CacheWriteTokens = max(rd.first.CacheWriteTokens, *write)
}

// asyncAgent is the id of the async agent a user line launched, and "" when
// it launched none. The line must hold one tool result, so the id has one owner.
func asyncAgent(raw json.RawMessage, blocks []block) string {
	var result struct {
		IsAsync bool   `json:"isAsync"`
		AgentID string `json:"agentId"`
	}
	results := 0
	for _, b := range blocks {
		if b.Type == "tool_result" {
			results++
		}
	}
	if results != 1 || json.Unmarshal(raw, &result) != nil || !result.IsAsync {
		return ""
	}

	return stream.Cut(result.AgentID, stream.MaxName)
}

// isLoginNotice reports whether Claude Code itself wrote the line to say that
// the login needs a person. A model that quotes the message names its own model.
func isLoginNotice(model string, content json.RawMessage) bool {
	var blocks []block
	if model != syntheticModel || json.Unmarshal(content, &blocks) != nil || len(blocks) != 1 || blocks[0].Type != "text" {
		return false
	}
	var text string
	_ = json.Unmarshal(blocks[0].Text, &text)

	return IsLoginFailure(text)
}

// syntheticModel is the model of a line that no model wrote.
const syntheticModel = "<synthetic>"

// isLimitMessage reports whether the blocks hold nothing but the usage limit
// message, which Claude Code writes as an assistant line.
func isLimitMessage(blocks []block) bool {
	if len(blocks) != 1 || blocks[0].Type != "text" {
		return false
	}
	var text string
	_ = json.Unmarshal(blocks[0].Text, &text)

	return usage.IsLimitMessage(text)
}

func (rd *reader) use(b block, ts time.Time, inSubagent bool) {
	if rd.byID == nil {
		rd.byID, rd.answered = map[string]int{}, map[int]bool{}
	}
	if _, seen := rd.byID[b.ID]; !seen && b.ID != "" {
		rd.byID[b.ID] = len(rd.calls)
	}
	c := stream.Call{
		Seq:        len(rd.calls) + 1,
		Tool:       stream.Cut(b.Name, stream.MaxName),
		Kind:       kindOf(b.Name),
		StartedAt:  ts,
		InSubagent: inSubagent,
		FullText:   stream.Cut(string(b.Input), stream.MaxFullText),
	}
	if c.Kind == stream.KindShell {
		var input struct {
			Command string `json:"command"`
		}
		_ = json.Unmarshal(b.Input, &input)
		c.Commands = stream.Commands(input.Command)
	}
	// A call can name only an id whose result it has seen, so the ids known
	// now are all it can wait on.
	for j := len(rd.calls) - 1; j >= 0; j-- {
		if id := rd.calls[j].BackgroundID; id != nil && bytes.Contains(b.Input, []byte(*id)) {
			c.WaitsOn = id

			break
		}
	}
	rd.ids = append(rd.ids, b.ID)
	rd.ends = append(rd.ends, stream.End{})
	rd.calls = append(rd.calls, c)
}

// kindOf gives the kind of a call from its Claude Code tool name.
func kindOf(name string) string {
	switch name {
	case "Bash":
		return stream.KindShell
	case "Agent", "Task":
		return stream.KindSubagent
	}

	return stream.KindTool
}

func (rd *reader) answer(b block, ts time.Time, timed bool, agent string) {
	i, ok := rd.byID[b.ToolUseID]
	if !ok || rd.answered[i] {
		return
	}
	rd.answered[i] = true
	if timed {
		rd.ends[i].Result = ts
	}
	rd.calls[i].IsError = b.IsError
	if agent != "" {
		rd.calls[i].BackgroundID = &agent

		return
	}
	rd.calls[i].BackgroundID = backgroundID(text(b.Content))
}

// retry keeps whether the last retry line had an HTTP status. A connection
// failure has none.
func (rd *reader) retry(raw []byte, subtype string) {
	if subtype != "api_retry" {
		return
	}
	var l struct {
		Status *int `json:"error_status"`
	}
	if json.Unmarshal(raw, &l) != nil {
		return
	}
	rd.retryNoStatus = l.Status == nil || *l.Status == 0
}

// maxSkillVersion bounds the skill version the server takes, in bytes.
const maxSkillVersion = 100

// init keeps the version of claude and of the Loupe plugins from the start line.
// One Loupe plugin gives its bare version. Several, such as the packages a
// worker starts with, give name-version pairs joined with "+", in the order of
// the line and cut at a whole pair to fit the server. A plugin with no version,
// such as one served from a checkout, gives none.
func (rd *reader) init(raw []byte) {
	var l struct {
		Subtype string `json:"subtype"`
		Version string `json:"claude_code_version"`
		Plugins []struct {
			Name    string `json:"name"`
			Source  string `json:"source"`
			Version string `json:"version"`
		} `json:"plugins"`
	}
	if json.Unmarshal(raw, &l) != nil || l.Subtype != "init" || rd.harness != "" {
		return
	}
	rd.harness = l.Version
	var pairs []string
	var bare string
	for _, p := range l.Plugins {
		name := p.Name
		if name == "" {
			name, _, _ = strings.Cut(p.Source, "@")
		}
		if p.Version == "" || !isLoupePackage(name) {
			continue
		}
		pairs = append(pairs, name+"-"+p.Version)
		bare = p.Version
	}
	if len(pairs) == 1 {
		rd.skill = bare

		return
	}
	for _, pair := range pairs {
		next := pair
		if rd.skill != "" {
			next = rd.skill + "+" + pair
		}
		if len(next) > maxSkillVersion {
			break
		}
		rd.skill = next
	}
}

// isLoupePackage reports whether a plugin name is a Loupe skill package.
func isLoupePackage(name string) bool {
	return name == "loupe" || strings.HasPrefix(name, "loupe-")
}

func (rd *reader) output() stream.Output {
	for i, id := range rd.ids {
		rd.ends[i].Last = rd.lastChild[id]
	}
	timing := rd.clock.Finish(rd.calls, rd.ends)

	var first *stream.TurnUsage
	if rd.firstSeen {
		first = &rd.first
	}

	return stream.Output{Result: rd.result, Calls: rd.calls, Timing: timing, PeakContextTokens: rd.peak, AssistantTurns: rd.turns, LastRetryNoStatus: rd.retryNoStatus, HarnessVersion: rd.harness, SkillVersion: rd.skill, FirstTurn: first}
}

func stamp(s string) (time.Time, bool) {
	if s == "" {
		return time.Time{}, false
	}
	t, err := time.Parse(time.RFC3339Nano, s)

	return t, err == nil
}

// text is the text of a tool result, which is a string or a list of blocks.
func text(content json.RawMessage) string {
	var s string
	if json.Unmarshal(content, &s) == nil {
		return s
	}
	var parts []struct {
		Text string `json:"text"`
	}
	_ = json.Unmarshal(content, &parts)
	texts := make([]string, 0, len(parts))
	for _, p := range parts {
		texts = append(texts, p.Text)
	}

	return strings.Join(texts, "\n")
}

var backgroundPattern = regexp.MustCompile(`running in background with ID: (\S+)`)

func backgroundID(s string) *string {
	m := backgroundPattern.FindStringSubmatch(s)
	if m == nil {
		return nil
	}
	id := stream.Cut(strings.TrimRight(m[1], ".,;:!?)]}'\"`"), stream.MaxName)
	if id == "" {
		return nil
	}

	return &id
}
