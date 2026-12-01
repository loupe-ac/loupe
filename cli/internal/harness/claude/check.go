package claude

import (
	"context"
	"encoding/json"
	"errors"
	"github.com/loupe-ac/loupe/cli/internal/envallow"
	"github.com/loupe-ac/loupe/cli/internal/envfile"
	"maps"
	"os"
	"os/exec"
	"path/filepath"
	"slices"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/harness"
)

// checkTimeout bounds each claude command of a check.
const checkTimeout = 10 * time.Second

// Check confirms that claude is on PATH in each project and that the account
// is logged in. The bridge gives a worker its skills and the loupe MCP server at
// start, so a check of either would stop a worker that runs. Of auth status it
// reads loggedIn and loginExpiresAt alone, because other fields name the person.
func (h Harness) Check(ctx context.Context, spec harness.CheckSpec) []harness.Problem {
	problems, _ := h.CheckWithExpiry(ctx, spec)

	return problems
}

// CheckWithExpiry is Check, and also gives the end of the login that the same
// auth status names.
func (h Harness) CheckWithExpiry(ctx context.Context, spec harness.CheckSpec) ([]harness.Problem, harness.LoginExpiry) {
	env := envfile.Overlay(envallow.EnvironWith(envallow.HarnessClaude, spec.Pass), spec.Env)
	slugs := slices.Sorted(maps.Keys(spec.Projects))
	binaries, loginDir, lookErr := h.binaries(env, slugs, spec.Projects)
	if len(binaries) == 0 {
		return []harness.Problem{{Reason: "claude is not on PATH", Detail: lookErr.Error()}}, harness.LoginExpiry{}
	}
	var problems []harness.Problem
	var expiry harness.LoginExpiry
	out, err := runCheck(ctx, binaries[firstKey(binaries, slugs)], loginDir, env, "auth", "status")
	if err != nil {
		problems = append(problems, loginProblem(err, spec.ConfigDir))
	} else {
		var problem *harness.Problem
		if problem, expiry = readStatus(out, time.Now(), spec.ConfigDir); problem != nil {
			problems = append(problems, *problem)
		}
	}
	for _, slug := range slugs {
		if _, ok := binaries[slug]; !ok {
			problems = append(problems, harness.Problem{Reason: "claude is not on PATH", Project: slug, Detail: "no claude on the PATH of the account from " + spec.Projects[slug]})
		}
	}

	return problems, expiry
}

// binaries finds the claude of each project. A worker starts in its project
// folder, which a relative PATH entry counts from, so each project finds its
// own. loginDir is the first project with one. With no project, the one entry
// has the key "". lookErr is set when a lookup failed.
func (h Harness) binaries(env, slugs []string, projects map[string]string) (found map[string]string, loginDir string, lookErr error) {
	found = map[string]string{}
	if len(slugs) == 0 {
		binary, err := envfile.LookPath(h.Program(), env, "")
		if err != nil {
			return found, "", err
		}
		found[""] = binary

		return found, "", nil
	}
	for _, slug := range slugs {
		binary, err := envfile.LookPath(h.Program(), env, projects[slug])
		if err != nil {
			lookErr = err

			continue
		}
		if len(found) == 0 {
			loginDir = projects[slug]
		}
		found[slug] = binary
	}

	return found, loginDir, lookErr
}

// firstKey is the first slug, in order, that has a binary.
func firstKey(binaries map[string]string, slugs []string) string {
	for _, slug := range slugs {
		if _, ok := binaries[slug]; ok {
			return slug
		}
	}

	return ""
}

// loginProblem tells a login check that ran out of time from a logged-out
// account, because a person fixes the two in different ways.
func loginProblem(err error, configDir string) harness.Problem {
	if errors.Is(err, context.DeadlineExceeded) {
		return harness.Problem{Reason: "login check timed out", Detail: "claude auth status did not answer in " + checkTimeout.String(), Temporary: true}
	}

	return harness.Problem{Reason: "not logged in", Detail: loginDetail(configDir), Cause: harness.CauseLogin}
}

// ReasonLoginExpired is the reason of a login past its time limit.
const ReasonLoginExpired = "login expired"

// readStatus reads the answer of an auth status that exited 0. An answer that
// does not read leaves the exit status to decide, and says nothing about the
// end of the login. So does an end that is no date.
func readStatus(out []byte, now time.Time, configDir string) (*harness.Problem, harness.LoginExpiry) {
	var status *struct {
		LoggedIn       *bool   `json:"loggedIn"`
		LoginExpiresAt *string `json:"loginExpiresAt"`
	}
	if json.Unmarshal(out, &status) != nil || status == nil {
		return nil, harness.LoginExpiry{}
	}
	expiry := harness.LoginExpiry{Read: true}
	if status.LoginExpiresAt != nil {
		at, err := time.Parse(time.RFC3339, *status.LoginExpiresAt)
		if err != nil {
			expiry.Read = false
		} else {
			// The bridge sends whole seconds, so a new fraction is no change.
			expiry.At = at.UTC().Truncate(time.Second)
		}
	}
	if status.LoggedIn != nil && !*status.LoggedIn {
		return &harness.Problem{Reason: "not logged in", Detail: loginDetail(configDir), Cause: harness.CauseLogin}, expiry
	}
	if !expiry.At.IsZero() && !expiry.At.After(now) {
		return &harness.Problem{Reason: ReasonLoginExpired, Detail: loginDetail(configDir), Cause: harness.CauseLogin}, expiry
	}

	return nil, expiry
}

// probeTimeout bounds the probe run, which waits for an answer of the model.
var probeTimeout = 60 * time.Second

// probeArgs make the smallest run that needs a working login. The default model
// with its tools and system prompt costs more than the cap, so the run would
// fail on a working login.
var probeArgs = []string{
	"-p", "--model", "haiku", "--tools", "", "--strict-mcp-config", "--system-prompt", "Reply with the word ok.",
	"--output-format", "json", "--no-session-persistence", "--max-budget-usd", "0.01", "--", "ok",
}

// ProbeLogin makes one small run in an empty folder, because auth status can
// pass on a login that the service refuses. Only a result with no error proves
// the login. claude can exit 0 on a failed run, and the exit status is unread.
func (h Harness) ProbeLogin(ctx context.Context, spec harness.CheckSpec) *harness.Problem {
	failed := func(reason, detail string) *harness.Problem {
		return &harness.Problem{Reason: reason, Detail: detail, Cause: harness.CauseLogin}
	}
	env := envfile.Overlay(envallow.EnvironWith(envallow.HarnessClaude, spec.Pass), spec.Env)
	slugs := slices.Sorted(maps.Keys(spec.Projects))
	found, _, lookErr := h.binaries(env, slugs, spec.Projects)
	if len(found) == 0 {
		return failed("login probe failed", lookErr.Error())
	}
	binary, err := filepath.Abs(found[firstKey(found, slugs)])
	if err != nil {
		return failed("login probe failed", err.Error())
	}
	dir, err := os.MkdirTemp("", "loupe-login-probe-")
	if err != nil {
		return failed("login probe failed", err.Error())
	}
	defer func() { _ = os.RemoveAll(dir) }()

	out, runErr := runCommand(ctx, probeTimeout, binary, dir, env, probeArgs...)
	var result struct {
		Type    string `json:"type"`
		Subtype string `json:"subtype"`
		IsError *bool  `json:"is_error"`
		Result  string `json:"result"`
	}
	decoded := json.Unmarshal(out, &result) == nil && result.Type == "result"
	switch {
	case decoded && result.Subtype == "success" && result.IsError != nil && !*result.IsError:
		return nil
	case decoded && IsLoginFailure(result.Result):
		return failed(ReasonLoginExpired, loginDetail(spec.ConfigDir))
	case decoded:
		return failed("login probe failed", "the probe run ended with "+result.Subtype+": "+result.Result)
	case runErr != nil:
		return failed("login probe failed", "the probe run gave no result: "+runErr.Error())
	}

	return failed("login probe failed", "the probe run gave no result")
}

// runCheck runs one claude command with a timeout, and gives its stdout.
func runCheck(ctx context.Context, binary, dir string, env []string, args ...string) ([]byte, error) {
	return runCommand(ctx, checkTimeout, binary, dir, env, args...)
}

func runCommand(ctx context.Context, timeout time.Duration, binary, dir string, env []string, args ...string) ([]byte, error) {
	ctx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()
	cmd := exec.CommandContext(ctx, binary, args...)
	cmd.Dir, cmd.Env, cmd.WaitDelay = dir, env, time.Second

	out, err := cmd.Output()
	if err != nil && ctx.Err() != nil {
		err = errors.Join(err, ctx.Err())
	}

	return out, err
}

func loginDetail(configDir string) string {
	if configDir == "" {
		return "run `claude auth login`"
	}

	return "run `CLAUDE_CONFIG_DIR=" + shellQuote(configDir) + " claude auth login`"
}
