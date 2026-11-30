package cmd

import (
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"slices"
	"strings"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/api"
	"github.com/loupe-ac/loupe/cli/internal/claudecode"
	"github.com/loupe-ac/loupe/cli/internal/config"
	"github.com/loupe-ac/loupe/cli/internal/envallow"
	"github.com/loupe-ac/loupe/cli/internal/mcpjson"
	"github.com/loupe-ac/loupe/cli/internal/mcpproxy"
	"github.com/loupe-ac/loupe/cli/internal/projectfile"
	"github.com/loupe-ac/loupe/cli/internal/rules"
	"github.com/loupe-ac/loupe/cli/internal/setupbuild"
	"github.com/loupe-ac/loupe/cli/internal/skills"
	"github.com/modelcontextprotocol/go-sdk/mcp"
	"github.com/spf13/cobra"
)

// The last line of `loupe status` on stdout. The error follows it on stderr.
const (
	statusPass = "loupe status: PASS"
	statusFail = "loupe status: FAIL"
)

// statusTimeout bounds the whole check, from the first request to the close.
const statusTimeout = 30 * time.Second

func newStatusCmd() *cobra.Command {
	var projectID, rulesPath string

	cmd := &cobra.Command{
		Use:   "status",
		Short: "Check the login, the project, the MCP connection and the bridge accounts",
		Long: "Checks the setup that `loupe mcp` depends on, with one real call. It reads your " +
			"login, resolves the project the same way `loupe mcp` does, opens one MCP session " +
			"with your Loupe instance, and calls project_current.\n\n" +
			"The project comes from --project, else from " + projectfile.Name + " in this " +
			"directory, else from the single project your login covers.\n\n" +
			"It prints the instance and the project, then notes how Claude Code starts the `" +
			mcpjson.ServerKey + "` MCP server. That note never fails the check, because an agent " +
			"other than Claude Code keeps its own configuration. A pass proves the login and the " +
			"project that `loupe mcp` uses in this directory. It does not read the command an " +
			"agent is configured to start.\n\n" +
			"Then it checks each account that the rule file of the bridge declares, as the bridge " +
			"does at start. A Claude Code account needs `claude` on PATH and a login. A Codex account " +
			"needs `codex` on PATH, its login or API key, and in each project the `" + mcpjson.ServerKey + "` " +
			"MCP server and the Loupe plugins. " +
			"An account that no rule runs on is labelled `unused`. A failing account that a rule runs on " +
			"fails the check. A failing unused account, or a failure for single projects only, is printed " +
			"and does not fail it. " +
			"With no rule file, it checks no account. It also notes what the rule file lacks to run work " +
			"in this directory: a permission default, a prompt source, or a project that maps this " +
			"directory. A note never fails the check, and `loupe init` fixes it.\n\n" +
			"The `Skills:` lines give the version of each skill package in the store. A line names a bridge " +
			"when that bridge holds another version, or when its last update of the package failed, and says why. " +
			"A note never fails the check.\n\n" +
			"The `Codex:` lines give the state of the Loupe plugins in each Codex home that a running bridge keeps. " +
			"A home waits while a worker runs on it, and the bridge retries each hour. " +
			"A note never fails the check.\n\n" +
			"The `Bridges:` line counts the running bridges and gives their login state. No running bridge " +
			"is reported and does not fail the check. A bridge that waits for a new login fails it. " +
			"`loupe bridge status` gives the detail.\n\n" +
			"The last line on stdout is `" + statusPass + "` or `" + statusFail + "`. A failure " +
			"exits non-zero, and the error on stderr says what to run next. Read the exit " +
			"status, because the error comes after the verdict when the two streams merge.",
		RunE: func(cmd *cobra.Command, _ []string) error {
			out := cmd.OutOrStdout()
			setup := config.Current()
			fmt.Fprintf(out, "Setup:       %s (%s)\n", setup.Dir, setup.Source)
			fmt.Fprintf(out, "Binary:      %s\n", binaryDescription(setup))
			current, err := checkStatus(cmd.Context(), out, projectID, cmd.ErrOrStderr())
			noteClaudeCode(out)
			err = errors.Join(err, checkStatusAccounts(cmd.Context(), out, rulesPath))
			bridges, listErr := collectBridges()
			err = errors.Join(err, printStatusBridges(out, bridges, listErr))
			noteSkills(out, bridges)
			noteCodexPlugins(out, bridges)
			noteRuleGaps(out, rulesPath, current)
			if err != nil {
				fmt.Fprintln(out, statusFail)

				return err
			}
			fmt.Fprintln(out, statusPass)

			return nil
		},
	}
	cmd.Flags().StringVar(&projectID, "project", "", "project id to check (else "+projectfile.Name+" in this directory)")
	cmd.Flags().StringVar(&rulesPath, "rules", "", "check the accounts of this `path`; empty uses rules.yaml in your config directory")

	return cmd
}

// checkStatus runs the checks that decide pass or fail, prints what each one
// found, and returns the project that `loupe mcp` uses here.
func checkStatus(ctx context.Context, out io.Writer, projectID string, notes io.Writer) (api.Site, error) {
	cfg, err := config.Load()
	if err != nil {
		return api.Site{}, err
	}
	fmt.Fprintf(out, "Instance:    %s\n", cfg.BaseURL)

	project, source, err := mcpProjectSource(projectID, notes)
	if err != nil {
		return api.Site{}, err
	}

	ctx, cancel := context.WithTimeout(ctx, statusTimeout)
	defer cancel()

	hc := &http.Client{Transport: withUserAgent(&mcpproxy.Credentials{
		Tokens:        tokenSource(cfg, &http.Client{Timeout: refreshTimeout, Transport: withUserAgent(nil, cfg.AllowsHTTP())}),
		Project:       project,
		Setup:         setupFolder(),
		ProjectSource: source,
	}, cfg.AllowsHTTP())}
	client := mcp.NewClient(&mcp.Implementation{Name: "loupe-status", Version: versionString()}, nil)
	session, err := client.Connect(ctx, loupeTransport(cfg.BaseURL+mcpPath, hc), nil)
	if err != nil {
		return api.Site{}, fmt.Errorf("could not open an MCP session with %s: %w\n\nCheck that the instance is up, or run `loupe login` again", cfg.BaseURL, err)
	}
	defer func() { _ = session.Close() }()

	res, err := session.CallTool(ctx, &mcp.CallToolParams{Name: "project_current"})
	if err != nil {
		return api.Site{}, fmt.Errorf("project_current failed: %w\n\nCheck that the instance is up, or run `loupe login` again", err)
	}
	if res.IsError {
		return api.Site{}, fmt.Errorf("project_current refused: %s", toolText(res))
	}

	current, err := readCurrentProject(res)
	if err != nil {
		return api.Site{}, err
	}
	fmt.Fprintf(out, "Project:     %s\n", describe(current))

	return current, nil
}

// checkStatusAccounts checks each account that the rule file declares, and prints
// one line for each. A missing default rule file checks nothing, and a
// missing --rules file fails.
func checkStatusAccounts(ctx context.Context, out io.Writer, rulesPath string) error {
	path, err := rulesPathOr(rulesPath)
	if err != nil {
		return err
	}
	set, err := rules.Load(path, rules.Defaults{})
	if errors.Is(err, rules.ErrMissing) && rulesPath != "" {
		return fmt.Errorf("--rules %s: %w", path, rules.ErrMissing)
	}
	if errors.Is(err, rules.ErrMissing) {
		fmt.Fprintf(out, "Accounts:    no rule file at %s, so no account to check\n", path)

		return nil
	}
	if err != nil {
		return fmt.Errorf("rule file %s: %w", path, err)
	}
	envallow.SetPass(set.PassEnv())
	results := checkAccounts(ctx, set)
	if !slices.ContainsFunc(results, func(a accountResult) bool { return a.used }) {
		fmt.Fprintf(out, "Accounts:    %s runs no agent, so no account is in use\n", path)
	}
	var failing []string
	for _, a := range results {
		label := a.harness
		if !a.used {
			label += ", unused"
		}
		if len(a.problems) == 0 {
			fmt.Fprintf(out, "Account:     %s (%s): ready\n", a.name, label)

			continue
		}
		if reason := a.reason(); reason != "" {
			if a.used {
				failing = append(failing, a.name)
			}
			fmt.Fprintf(out, "Account:     %s (%s): failing: %s\n", a.name, label, reason)
		} else {
			fmt.Fprintf(out, "Account:     %s (%s): ready, failing for some projects\n", a.name, label)
		}
		for _, p := range a.problems {
			if p.Project != "" {
				fmt.Fprintf(out, "             project %s: %s\n", p.Project, p.Detail)
			} else {
				fmt.Fprintf(out, "             %s\n", p.Detail)
			}
		}
	}
	if len(failing) > 0 {
		return fmt.Errorf("the bridge runs no work on the failing accounts %s: fix them, then run `loupe bridge reload`", strings.Join(failing, ", "))
	}

	return nil
}

// checkStatusBridges prints one line about the running bridges. No running
// bridge is reported and does not fail. A bridge that waits for a new login
// fails.
func checkStatusBridges(out io.Writer) error {
	reports, err := collectBridges()

	return printStatusBridges(out, reports, err)
}

func printStatusBridges(out io.Writer, reports []bridgeReport, err error) error {
	if err != nil {
		fmt.Fprintf(out, "Bridges:     could not list them: %v\n", err)

		return nil
	}
	line, expired := bridgesLine(reports)
	fmt.Fprintf(out, "Bridges:     %s\n", line)
	if expired {
		return errLoginExpired
	}

	return nil
}

// noteSkills prints one line for each skill package: its version and its state.
// The store gives the version and the last failure for this setup. A running
// bridge can run another setup, so its report gives its own. A line from a report
// names its bridge, and it replaces the line of the store when it names the same
// failure. It is a note only, so it never fails the check.
func noteSkills(out io.Writer, bridges []bridgeReport) {
	dir, err := config.Dir()
	if err != nil {
		return
	}
	type report struct {
		bridge string
		res    skills.Result
	}
	reports := map[string][]report{}
	names := skills.Held(dir)
	for _, b := range bridges {
		for _, r := range b.status.Skills {
			names = append(names, r.Package)
			v := r.Version
			if v == noSkillVersion {
				v = ""
			}
			reports[r.Package] = append(reports[r.Package], report{b.heading(), skills.Result{Package: r.Package, Version: v, State: r.State, Reason: r.Reason}})
		}
	}
	slices.Sort(names)
	names = slices.Compact(names)
	if len(names) == 0 {
		fmt.Fprintln(out, "Skills:      none in the store")

		return
	}
	for _, name := range names {
		local := skills.Report(dir, version, name)
		failed := slices.ContainsFunc(reports[name], func(r report) bool { return r.res.State == skills.StateFailed })
		var lines []string
		for _, r := range reports[name] {
			if r.res.State == skills.StateFailed || r.res.Version != local.Version {
				lines = append(lines, fmt.Sprintf("%s (bridge %s)", strings.TrimPrefix(skillLine(r.res), "skills: "), r.bridge))
			}
		}
		ownFailure := local.State == skills.StateFailed && local.Version != ""
		sameFailure := slices.ContainsFunc(reports[name], func(r report) bool {
			return r.res.State == skills.StateFailed && r.res.Version == local.Version
		})
		if (ownFailure && !sameFailure) || (!ownFailure && !failed && (len(lines) == 0 || local.State != skills.StateFailed)) {
			fmt.Fprintf(out, "Skills:      %s\n", strings.TrimPrefix(skillLine(local), "skills: "))
		}
		for _, line := range lines {
			fmt.Fprintf(out, "Skills:      %s\n", line)
		}
	}
}

// noteCodexPlugins prints one line for each Codex home a bridge keeps the Loupe
// plugins in: its state, and why it waits or failed. It is a note only.
func noteCodexPlugins(out io.Writer, bridges []bridgeReport) {
	for _, b := range bridges {
		for _, rep := range b.status.CodexPlugins {
			fmt.Fprintf(out, "Codex:       %s (bridge %s)\n", describePluginReport(rep), b.heading())
		}
	}
}

// noteRuleGaps prints what the rule file lacks for this directory and its
// linked project. It is a note only. A missing or unreadable file prints
// nothing, because the account check reports it. A project that did not
// resolve leaves any project that maps the directory enough.
func noteRuleGaps(out io.Writer, rulesPath string, project api.Site) {
	path, err := rulesPathOr(rulesPath)
	if err != nil {
		return
	}
	data, err := os.ReadFile(path)
	if err != nil {
		return
	}
	dir, err := os.Getwd()
	if err != nil {
		return
	}
	var keys []string
	if project.ID != "" {
		keys = []string{cmp.Or(project.Slug, project.ID), project.ID}
	}
	gaps, err := rules.Gaps(data, dir, keys...)
	if err != nil {
		return
	}
	for _, gap := range gaps {
		fmt.Fprintf(out, "Rules:       note: %s. Run `loupe init` to fix it.\n", gap)
	}
}

// readCurrentProject takes the project from the structured content, or from a
// text block that holds the same JSON.
func readCurrentProject(res *mcp.CallToolResult) (api.Site, error) {
	var body struct {
		Project struct {
			ID   string  `json:"id"`
			Slug *string `json:"slug"`
			Name string  `json:"name"`
		} `json:"project"`
	}
	raw, err := json.Marshal(res.StructuredContent)
	if err != nil || res.StructuredContent == nil {
		raw = []byte(toolText(res))
	}
	if err := json.Unmarshal(raw, &body); err != nil || body.Project.ID == "" {
		return api.Site{}, errors.New("project_current answered with no project: update the CLI with `loupe update`, or report it")
	}

	site := api.Site{ID: body.Project.ID, Name: body.Project.Name}
	if body.Project.Slug != nil {
		site.Slug = *body.Project.Slug
	}

	return site, nil
}

// toolText joins the text blocks of a tool result.
func toolText(res *mcp.CallToolResult) string {
	var parts []string
	for _, c := range res.Content {
		if text, ok := c.(*mcp.TextContent); ok {
			parts = append(parts, text.Text)
		}
	}
	if len(parts) == 0 {
		return "the tool sent no reason"
	}

	return strings.Join(parts, "\n")
}

// noteClaudeCode says how Claude Code starts the server. It is a note only, so
// it returns nothing.
func noteClaudeCode(out io.Writer) {
	dir, err := os.Getwd()
	if err != nil {
		fmt.Fprintf(out, "Claude Code: could not check how it starts %q: %v\n", mcpjson.ServerKey, err)

		return
	}
	got, err := claudecode.Effective(dir, mcpjson.ServerKey, "")
	switch {
	case err != nil:
		fmt.Fprintf(out, "Claude Code: could not check how it starts %q: %v\n", mcpjson.ServerKey, err)
	case got.Correct():
		fmt.Fprintf(out, "Claude Code: starts `loupe mcp` for %s.\n", got.Where())
	case got.Declared():
		fmt.Fprintf(out, "Claude Code: starts %q from %s as %s, which is not `loupe mcp`. Run `loupe project link --mcp` to fix it.\n", mcpjson.ServerKey, got.Where(), got.Entry.Summary())
	default:
		fmt.Fprintf(out, "Claude Code: does not declare %q. Run `loupe project link --mcp` to declare it. Other agents keep their own configuration.\n", mcpjson.ServerKey)
	}
}

// binaryDescription names the build that runs: a release version, or a build
// of a checkout at a commit.
func binaryDescription(setup config.Setup) string {
	if version != "" {
		return version
	}
	if setup.Source != config.SourceDefault {
		if rec, err := setupbuild.LoadRecord(setup.Dir); err == nil && rec.Checkout != "" {
			return "a build of " + rec.Checkout + " at " + rec.Commit + dirtyMark(rec.Dirty)
		}
	}

	return "a build at " + commit + dirtyMark(dirty == "true")
}

func dirtyMark(dirty bool) string {
	if dirty {
		return " (dirty)"
	}

	return ""
}
