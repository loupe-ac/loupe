package cmd

import (
	"bytes"
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"net/url"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"slices"
	"strings"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/api"
	"github.com/loupe-ac/loupe/cli/internal/config"
	"github.com/loupe-ac/loupe/cli/internal/harness/codex"
	"github.com/loupe-ac/loupe/cli/internal/initview"
	"github.com/loupe-ac/loupe/cli/internal/mcpjson"
	"github.com/loupe-ac/loupe/cli/internal/profile"
	"github.com/loupe-ac/loupe/cli/internal/projectfile"
	"github.com/loupe-ac/loupe/cli/internal/repoentries"
	"github.com/loupe-ac/loupe/cli/internal/rules"
	"github.com/loupe-ac/loupe/cli/internal/skills"
	"github.com/loupe-ac/loupe/cli/internal/update"
	"github.com/spf13/cobra"
)

const (
	pluginMarketplace = "loupe-ac/loupe"
	pluginPackage     = "loupe"
	lifecyclePackage  = "loupe-lifecycle"
	pluginSpec        = pluginPackage + "@loupe"
	lifecyclePlugin   = lifecyclePackage + "@loupe"
	playwrightCommand = "npx playwright install chromium"
)

// The programs init runs, and the checks it makes, are variables so a test
// replaces them.
var (
	initLookPath = exec.LookPath
	initGOOS     = runtime.GOOS
	initExec     = func(ctx context.Context, dir string, env []string, name string, args ...string) ([]byte, error) {
		c := exec.CommandContext(ctx, name, args...)
		c.Dir = dir
		if env != nil {
			c.Env = append(os.Environ(), env...)
		}

		return c.CombinedOutput()
	}
	initStartBridge = startDaemon
	initBusyHomes   = busyCodexHomes
	initBridgeRuns  = func(rulesPath string) bool {
		abs, err := filepath.Abs(rulesPath)
		if err != nil {
			return false
		}
		sock, err := socketPath(abs)

		return err == nil && controlAnswers(sock)
	}
	initReloadBridge = func(rulesPath string) error {
		abs, err := filepath.Abs(rulesPath)
		if err != nil {
			return err
		}
		sock, err := socketPath(abs)
		if err != nil {
			return err
		}
		res, err := requestReload(sock)
		if err != nil {
			return err
		}
		if !res.OK {
			problems := cmp.Or(strings.Join(res.Problems, "; "), "the bridge did not apply the rule file")
			if res.Stage != "" {
				problems = res.Stage + ": " + problems
			}

			return errors.New(problems)
		}

		return nil
	}
)

// initOptions are the flags of `loupe init`.
type initOptions struct {
	link      projectLinkOptions
	reset     bool
	repoint   bool
	rulesPath string
	baseURL   string
	allowHTTP bool
	name      string
	folder    string
	domain    string
	origins   []string

	agent         string
	reviewProfile bool
	verbose       bool
}

func newInitCmd() *cobra.Command {
	var o initOptions

	cmd := &cobra.Command{
		Use:   "init",
		Short: "Set up Loupe for this repository: sign in, link the project, write the rules and start the bridge",
		Long: "Runs the first-run steps in order. Each step skips itself when it is done already, " +
			"so you can run the command again and nothing changes.\n\n" +
			"1. Check the folder. When this folder is below the root of its git repository, ask which to set up: the root (the default) or this folder. " +
			"--folder root|current gives the answer. With no terminal and no --folder, the command stops before it writes anything. " +
			"A folder below the root gets a warning, because a bridge worker starts at the root and cannot find that setup. " +
			"The root as the answer runs every later step at the root, also for a relative --rules path.\n" +
			"2. Sign in with `loupe login`, when you are not signed in. --url names the instance. A login to another instance stops the command.\n" +
			"3. Choose the project. --project names it by its id or its slug. Else " + projectfile.Name + " in this directory " +
			"names it. Else the command lists your projects, also when you have one, and the last row creates a new project. " +
			"With no terminal to answer, the command prints the list and stops: pass --project <slug> to use a project, " +
			"or --name \"<name>\" to create one. --name creates a project with that name and skips the list. " +
			"--domain sets its domain, and --origin adds an allowed origin for the site-review widget. " +
			"--origin can repeat, and both flags need --name. " +
			"The server checks every value first, and a bad value creates no project. " +
			"--name cannot go with --project, and it needs --force when " + projectfile.Name + " names a project already. " +
			"When the name is taken and the login lists that project, the command asks \"You already have a project named <name>. Use it?\" and reuses it only on a yes; with no terminal it stops with the error. " +
			"When your login covers no project, the command creates one from the `origin` remote of this repository.\n" +
			"4. Link this directory with `loupe project link`. That writes " + projectfile.Name + ", and checks the `" + mcpjson.ServerKey + "` MCP server. --force, --mcp, " +
			"--no-mcp and --mcp-json work as they do there. An existing " + projectfile.Name + " is kept.\n" +
			"5. Install the Loupe plugins that this project needs in Claude Code, when `claude` is on your PATH " +
			"and lacks one: `loupe`, and `loupe-lifecycle` when the workflow of the project uses it. When only `codex` is on your PATH, declare `loupe mcp` to Codex instead, " +
			"as --mcp and --no-mcp say. Then set default_tools_approval_mode = \"approve\" for each " +
			"Codex account of the rule file: in its profile file when that sets the mode, else in config.toml " +
			"of its Codex home. Then fill the skill store, build a local plugin marketplace from it, and " +
			"install the Loupe plugins in the Codex home of each account. A home with a running worker " +
			"is left to the bridge. After the last home, the Loupe skill folders in ~/.agents/skills/ move to " +
			"the backup folder of the skill store, because Codex reads that folder for every home. The Codex " +
			"part runs after step 6, because it reads the Codex accounts of the rule file. " +
			"When a command fails, the step prints it for you to run.\n" +
			"6. Write the rule file, rules.yaml in your config directory, or --rules. A new file gets " +
			"the first-run rules. An existing file gets only the keys it lacks, and its comments stay. " +
			"--reset writes the first-run rules again and keeps the projects map. A projects entry " +
			"that maps this project to another directory stops the command, unless you pass --repoint or answer yes to the question that offers to point it at this directory.\n" +
			"7. Ask whether to turn on automatic updates, when the rule file has no autoUpdate key. " +
			"The default is no, and a session with no terminal answers no.\n" +
			"8. Confirm the work entries that the repository commits in " + repoentries.FilePath + ", as " +
			"`loupe bridge entries confirm` does for this project. It fetches the default branch of origin, " +
			"shows each entry and each change against the confirmed copy, and asks " +
			"`Run these entries for <slug>?`. The default is no. It drops what you typed before the question. " +
			"With no terminal, or with the output in a file or a pipe, it confirms nothing. " +
			"It never changes the default branch that git records for origin. When it cannot record the fetch, it confirms nothing. " +
			"With nothing to confirm, the step asks nothing.\n" +
			"9. Start the bridge in the background, as `loupe bridge run -d` does. A bridge that " +
			"runs already reloads when step 6 or 7 changed the rule file, or step 8 changed a confirmed copy.\n" +
			"10. Install the Playwright browser, when the package.json of the repository root or of one of " +
			"its direct subfolders lists Playwright and the browser " +
			"is missing. The command asks first.\n" +
			"11. Start an agent that looks for blockers, when the workflow of the project needs a profile and " +
			profile.Path + " is missing. It writes nothing to that file. " +
			"--review-profile starts the agent also when the file exists. --agent picks claude or codex; with both on the PATH " +
			"and a terminal, the command asks once. With no terminal or no agent, it prints the prompt.\n" +
			"12. Offer to start discovery, only when the profile is complete and pushed and the accounts pass. It asks once, and starts nothing without a terminal.\n" +
			"13. Print what remains and the project page. When the Loupe GitHub App does not cover the repository of the origin remote, or its state is unknown, the install link comes first. The accounts are reported before step 11, so a failing account never stops the agent. " +
			"When step 8 left entries to confirm, What remains lists the command that confirms them. " +
			"That line does not stop discovery, and it does not change the exit status. " +
			"This step also reports the bridge check of the project, from the rule file. What remains lists each command whose program is missing. " +
			"It also lists each work kind that needs an entry because appPrompts is off, and each other rule file warning of the project. " +
			"When a work kind that the rule file lists runs the app prompt for the project, a line that starts with \"Note:\" names it. " +
			"That app prompt runs no before command. The line also names the setup scripts that the repository holds. " +
			"A script counts when its name holds setup and it is in bin, bin/worktrees or scripts. " +
			"What remains also lists a confirmed copy that the running bridge drops. " +
			"These lines do not stop discovery, and they do not change the exit status.\n\n" +
			"Steps 1, 2, 3, 4 and 6 stop the command when they fail. The other steps report a failure and go on. " +
			"A bridge that fails to start, or a used account that fails for this project, makes the command exit with an error after the last step.",
		Args: cobra.NoArgs,
		RunE: func(cmd *cobra.Command, _ []string) error {
			return runInit(cmd, o)
		},
	}
	cmd.Flags().StringVar(&o.link.projectID, "project", "", "project id or slug to use, instead of choosing from a list")
	cmd.Flags().StringVar(&o.name, "name", "", "create a project with this `name` and use it, instead of choosing from a list")
	cmd.Flags().StringVar(&o.domain, "domain", "", "domain of the new project; needs --name")
	cmd.Flags().StringArrayVar(&o.origins, "origin", nil, "allowed origin of the new project for the site-review widget; repeat it for more; needs --name")
	cmd.Flags().StringVar(&o.folder, "folder", "", "folder to set up when this one is below the repository root: root or current; else init asks")
	cmd.Flags().BoolVar(&o.repoint, "repoint", false, "point a rule file entry that maps another directory at this one")
	cmd.Flags().BoolVar(&o.reset, "reset", false, "write the first-run rules again, and keep the projects map")
	cmd.Flags().BoolVar(&o.link.force, "force", false, "set the project in an existing "+projectfile.Name+", and keep its other keys")
	cmd.Flags().BoolVar(&o.link.writeMcp, "mcp", false, "declare `loupe mcp` to Claude Code without asking")
	cmd.Flags().BoolVar(&o.link.skipMcp, "no-mcp", false, "leave the MCP server alone without asking")
	cmd.Flags().BoolVar(&o.link.writeMcpJSON, "mcp-json", false, "write "+mcpjson.Name+" instead, to commit the server to the repository")
	cmd.Flags().StringVar(&o.agent, "agent", "", "agent that writes the repository profile: claude or codex; else init asks when both are on the PATH")
	cmd.Flags().BoolVar(&o.reviewProfile, "review-profile", false, "start the blocker agent also when "+profile.Path+" exists")
	cmd.Flags().BoolVar(&o.verbose, "verbose", false, "print one line for each step with its reason, the form a script reads")
	cmd.Flags().StringVar(&o.rulesPath, "rules", "", "read and write the rule file at this `path`; empty uses rules.yaml in your config directory")
	cmd.Flags().StringVar(&o.baseURL, "url", "", "Loupe base URL to sign in to (else LOUPE_URL env, else "+DefaultBaseURL+")")
	cmd.Flags().BoolVar(&o.allowHTTP, "allow-http", false, "allow plain http:// to a host that is not this machine, when the network is trusted (or set "+config.AllowHTTPEnv+"=1)")
	cmd.MarkFlagsMutuallyExclusive("name", "project")
	cmd.MarkFlagsMutuallyExclusive("mcp", "no-mcp")
	cmd.MarkFlagsMutuallyExclusive("mcp-json", "no-mcp")

	return cmd
}

// runInit runs the steps in order. A step that cannot go on returns its
// error. The bridge is the one step that reports its error after the last.
func runInit(cmd *cobra.Command, o initOptions) (err error) {
	view := initview.NewWriter(cmd.OutOrStdout(), o.verbose)
	cmd.SetOut(view)
	defer view.Finish()

	if err := checkNameFlags(cmd, &o); err != nil {
		return err
	}
	dir, err := os.Getwd()
	if err != nil {
		return err
	}
	if dir, err = initFolder(cmd, dir, o.folder); err != nil {
		return err
	}
	if o.rulesPath != "" && !filepath.IsAbs(o.rulesPath) {
		o.rulesPath = filepath.Join(dir, o.rulesPath)
	}
	if _, err := makeSetupPin(); err != nil {
		return err
	}
	cfg, err := initSignIn(cmd, o)
	if err != nil {
		return err
	}
	listCtx, cancelList := context.WithTimeout(cmd.Context(), 30*time.Second)
	sites, err := apiClient(cfg).Sites(listCtx)
	cancelList()
	if err != nil {
		return err
	}
	site, err := initProject(cmd, cfg, dir, o, sites)
	if err != nil {
		return err
	}
	client := apiClient(cfg)
	run := startInitRun(cmd.Context(), cmd.OutOrStdout(), client, site.ID)
	defer func() {
		if err == nil {
			run.Finish()

			return
		}
		run.Close()
	}()
	if err := initLink(cmd, dir, site.ID, o); err != nil {
		return err
	}
	var left initLeft
	if inSecondSetup() {
		skipSharedStep(cmd, "Plugin")
	} else {
		left.restart = initPlugin(cmd, dir, site)
	}

	path, err := rulesPathOr(o.rulesPath)
	if err != nil {
		return err
	}
	changed, err := initRules(cmd, path, dir, site, o)
	if err != nil {
		return err
	}
	// The wait for the App can change the slug of site, and not this key.
	ruleKey := siteRuleSlug(site)
	if inSecondSetup() {
		skipSharedStep(cmd, "Codex")
	} else if targets := codexTargets(path); len(targets) > 0 {
		initCodex(cmd, dir, o.link, targets)
	}
	if initAutoUpdate(cmd, path) {
		changed = true
	}
	// The reload of the bridge step follows with no question between, so a stop
	// at a question leaves no stored copy that the bridge did not read.
	left.entries = initEntries(cmd, path, ruleKey)
	if left.entries.changed {
		changed = true
	}
	bridgeErr := initBridge(cmd, o.rulesPath, path, changed)
	if inSecondSetup() {
		skipSharedStep(cmd, "Playwright")
	} else {
		initPlaywright(cmd, dir)
	}
	left.accounts, left.accountCheck = reportAccountsStep(cmd.Context(), cmd.OutOrStdout(), path, site, sites)
	left.app = refineApp(cmd.Context(), client.GitHubRepositoryStatus, site, checkApp(cfg.BaseURL, dir, site))
	if fresh, ok := initWaitForApp(cmd, client.Sites, run, site, left.app); ok {
		site = fresh
		left.app = refineApp(cmd.Context(), client.GitHubRepositoryStatus, site, checkApp(cfg.BaseURL, dir, site))
	}
	left.profile, left.profileRan = initProfile(cmd, dir, site, o, left.app)
	initDiscovery(cmd, cfg, dir, site, &left)
	left.bridge = checkInitBridge(path, ruleKey)
	// A failed reload leaves the old rules in the bridge, and an invalid copy
	// has its line already.
	if bridgeErr == nil && !left.bridge.invalidCopy {
		if action := droppedCopyAction(path, ruleKey); action != "" {
			left.bridge.actions = append(left.bridge.actions, action)
		}
	}
	view.Finish()
	initNext(cmd.OutOrStdout(), cfg.BaseURL, dir, site, left)

	var accountErr error
	if len(left.accounts) > 0 {
		accountErr = fmt.Errorf("an account that a rule uses fails for this project: %s", strings.Join(left.accounts, "; "))
	}

	return errors.Join(bridgeErr, accountErr)
}

// checkNameFlags checks the flags that need no network, before init signs in.
func checkNameFlags(cmd *cobra.Command, o *initOptions) error {
	o.name = strings.TrimSpace(o.name)
	if cmd.Flags().Changed("name") && o.name == "" {
		return errors.New("--name needs a project name")
	}
	if o.folder != "" && o.folder != folderRoot && o.folder != folderCurrent {
		return fmt.Errorf("--folder takes %s or %s, not %q", folderRoot, folderCurrent, o.folder)
	}
	if o.name == "" {
		for _, flag := range []string{"domain", "origin"} {
			if cmd.Flags().Changed(flag) {
				return fmt.Errorf("--%s needs --name: it sets a value of the new project", flag)
			}
		}
	}

	return nil
}

// inSecondSetup reports whether the setup is not the default one. A second
// setup leaves the files that other tools share alone.
func inSecondSetup() bool {
	return config.Current().Source != config.SourceDefault
}

func skipSharedStep(cmd *cobra.Command, name string) {
	step(cmd.OutOrStdout(), name, "skipped", "a second setup leaves shared files alone")
}

// step records the line a step owes: its name, whether it ran, and why. A
// writer from initview draws the line later, with the others. Any other
// writer gets the plain line at once.
func step(out io.Writer, name, state, detail string) {
	recordStep(out, initview.Step{Name: name, State: state, Reason: detail})
}

// stepSet records a step that was set up already. The output folds these into
// one line.
func stepSet(out io.Writer, name, detail string) {
	recordStep(out, initview.Step{Name: name, State: "skipped", Reason: detail, Fold: true})
}

func recordStep(out io.Writer, s initview.Step) {
	w, ok := out.(*initview.Writer)
	if !ok {
		fmt.Fprintf(out, "%s: %s, %s.\n", s.Name, s.State, s.Reason)

		return
	}
	s.Short = initview.ShortPath(s.Reason)
	if s.State == "done" || s.Fold {
		s.Short = initview.Brief(s.Short)
	}
	w.Record(s)
}

// initSignIn signs in when no login is stored.
func initSignIn(cmd *cobra.Command, o initOptions) (config.Config, error) {
	out := cmd.OutOrStdout()
	cfg, err := config.Load()
	if err == nil {
		// The machine holds one login, so a request for another instance
		// stops rather than replace the login a running bridge uses.
		if o.baseURL != "" || os.Getenv("LOUPE_URL") != "" {
			want, err := resolveBaseURL(o.baseURL, os.Getenv("LOUPE_URL"), o.allowHTTP || cfg.AllowsHTTP())
			if err != nil {
				return config.Config{}, err
			}
			if !strings.EqualFold(want, strings.TrimRight(cfg.BaseURL, "/")) {
				return config.Config{}, fmt.Errorf("you are signed in to %s, not %s: run `loupe login --url %s` to switch, then run `loupe init` again", cfg.BaseURL, want, want)
			}
		}
		stepSet(out, "Sign in", "you are signed in to "+cfg.BaseURL)

		return cfg, nil
	}
	if !errors.Is(err, config.ErrNotLoggedIn) {
		return config.Config{}, err
	}

	allow := o.allowHTTP || config.AllowHTTPFromEnv()
	resolved, err := resolveBaseURL(o.baseURL, os.Getenv("LOUPE_URL"), allow)
	if err != nil {
		return config.Config{}, err
	}
	if err := deviceLogin(cmd, resolved, allow); err != nil {
		return config.Config{}, err
	}
	step(out, "Sign in", "done", "you are signed in")

	return config.Load()
}

// initProject chooses the project of this repository. The returned site holds
// the slug when the server lists the project.
func initProject(cmd *cobra.Command, cfg config.Config, dir string, o initOptions, sites []api.Site) (api.Site, error) {
	out := cmd.OutOrStdout()
	ctx, cancel := context.WithTimeout(cmd.Context(), 30*time.Second)
	defer cancel()

	client := apiClient(cfg)
	// find takes an id or a slug, because the first-run command names the
	// project by its slug. A handle that no listed project has stays as given.
	find := func(handle string) (api.Site, bool) {
		for _, s := range sites {
			if strings.EqualFold(s.ID, handle) || (s.Slug != "" && s.Slug == handle) {
				return s, true
			}
		}

		return api.Site{ID: handle}, false
	}

	if inSecondSetup() {
		return initSetupProject(cmd, cfg, dir, o, sites, find)
	}

	// init keeps a project file without --force, so the file decides the
	// project, and a flag that names another one stops the command.
	linked := ""
	if _, err := os.Stat(filepath.Join(dir, projectfile.Name)); err == nil && !o.link.force {
		file, err := projectfile.Load(dir)
		if err != nil {
			return api.Site{}, fmt.Errorf("%w\n\nPass --force to replace the file", err)
		}
		if file.Project == "" {
			return api.Site{}, fmt.Errorf("%s names no project: pass --force to replace it", projectfile.Name)
		}
		linked = file.Project
	}

	if o.name != "" {
		if linked != "" {
			linkedSite, _ := find(linked)

			return api.Site{}, fmt.Errorf("%s names %s: pass --force to create the new project and replace the file", projectfile.Name, describe(linkedSite))
		}

		return initCreateNamed(cmd, client, dir, find, o)
	}

	if o.link.projectID != "" {
		site, ok := find(o.link.projectID)
		if !ok {
			return api.Site{}, fmt.Errorf("no project of yours has the id or slug %q", o.link.projectID)
		}
		if linked != "" && !strings.EqualFold(linked, site.ID) {
			linkedSite, _ := find(linked)
			return api.Site{}, fmt.Errorf("%s names %s, not %s: pass --force to replace the file, or leave out --project", projectfile.Name, describe(linkedSite), describe(site))
		}
		step(out, "Project", "done", "using "+describe(site))

		return site, nil
	}

	if linked != "" {
		site, ok := find(linked)
		if !ok {
			return api.Site{}, fmt.Errorf("%s names %s, which your login does not cover: sign in with the login that covers it, or pass --force to replace the file", projectfile.Name, linked)
		}
		stepSet(out, "Project", projectfile.Name+" names "+describe(site))

		return site, nil
	}

	if len(sites) == 0 {
		site, err := createProjectFromRemote(ctx, client, dir, cfg.BaseURL)
		if err != nil {
			return api.Site{}, err
		}
		step(out, "Project", "done", "created "+describe(site))

		return site, nil
	}

	return initPickProject(cmd, client, dir, sites, find)
}

// initSetupProject chooses the project in a setup other than the default. The
// link of the setup decides, and .loupe.yaml is never read, because the file
// belongs to the default setup.
func initSetupProject(cmd *cobra.Command, cfg config.Config, dir string, o initOptions, sites []api.Site, find func(string) (api.Site, bool)) (api.Site, error) {
	out := cmd.OutOrStdout()
	setup := config.Current()
	linked, err := projectfile.LoadLink(setup.Dir, projectfile.LinkKey(dir))
	if err != nil {
		return api.Site{}, err
	}
	if o.link.force {
		linked = ""
	}

	if o.name != "" {
		if linked != "" {
			linkedSite, _ := find(linked)

			return api.Site{}, fmt.Errorf("the setup %s links this folder to %s: pass --force to create the new project and replace the link", setup.Dir, describe(linkedSite))
		}

		return initCreateNamed(cmd, apiClient(cfg), dir, find, o)
	}

	if o.link.projectID != "" {
		site, ok := find(o.link.projectID)
		if !ok {
			return api.Site{}, fmt.Errorf("no project of yours has the id or slug %q", o.link.projectID)
		}
		if linked != "" && !strings.EqualFold(linked, site.ID) {
			linkedSite, _ := find(linked)

			return api.Site{}, fmt.Errorf("the setup %s links this folder to %s: pass --force to replace the link, or leave out --project", setup.Dir, describe(linkedSite))
		}
		step(out, "Project", "done", "using "+describe(site))

		return site, nil
	}

	if linked != "" {
		site, ok := find(linked)
		if !ok {
			return api.Site{}, fmt.Errorf("the setup %s links this folder to %s, which the login of that setup does not cover: sign in with the login that covers it, or pass --force to replace the link", setup.Dir, linked)
		}
		stepSet(out, "Project", "the setup links this folder to "+describe(site))

		return site, nil
	}

	if len(sites) == 0 {
		ctx, cancel := context.WithTimeout(cmd.Context(), 30*time.Second)
		defer cancel()
		site, err := createProjectFromRemote(ctx, apiClient(cfg), dir, cfg.BaseURL)
		if err != nil {
			return api.Site{}, err
		}
		step(out, "Project", "done", "created "+describe(site))

		return site, nil
	}

	return initPickProject(cmd, apiClient(cfg), dir, sites, find)
}

// initPickProject asks which project to use. The last row of the list creates
// one.
func initPickProject(cmd *cobra.Command, client *api.Client, dir string, sites []api.Site, find func(string) (api.Site, bool)) (api.Site, error) {
	out := cmd.OutOrStdout()
	choice, err := chooseProject(out, cmd.InOrStdin(), sites, true)
	if err != nil {
		return api.Site{}, err
	}
	if !choice.create {
		site, _ := find(choice.id)
		step(out, "Project", "done", "using "+describe(site))

		return site, nil
	}

	site, reused, err := createByAsking(cmd, client, dir, find)
	if err != nil {
		return api.Site{}, err
	}
	stepProject(out, site, reused)

	return site, nil
}

// stepProject says whether init created the project or took an existing one.
func stepProject(out io.Writer, site api.Site, reused bool) {
	if reused {
		step(out, "Project", "done", "using "+describe(site))

		return
	}
	step(out, "Project", "done", "created "+describe(site))
}

// createByAsking asks for a project name until the server takes one. Enter
// sends the remote alone, and the server names the project after it. reused is
// true when the name was taken and the person chose that project.
func createByAsking(cmd *cobra.Command, client *api.Client, dir string, find func(string) (api.Site, bool)) (site api.Site, reused bool, err error) {
	out, in := cmd.OutOrStdout(), cmd.InOrStdin()
	remote := initOriginRemote(cmd.Context(), dir)

	for {
		name, err := askProjectName(out, in, remote)
		if err != nil {
			return api.Site{}, false, err
		}
		req := api.CreateProjectRequest{Name: name}
		if name == "" {
			req.Remote = remote
		}

		ctx, cancel := context.WithTimeout(cmd.Context(), 30*time.Second)
		site, err := client.CreateProject(ctx, req)
		cancel()

		var taken *api.NameTakenError
		if errors.As(err, &taken) {
			if existing, ok := find(taken.Slug); taken.Slug != "" && ok {
				if confirm(out, cmd.InOrStdin(), fmt.Sprintf("You already have a project named %s. Use it?", cmp.Or(name, existing.Name))) {
					return existing, true, nil
				}

				continue
			}
			fmt.Fprintln(out, "You already have a project with this name or slug. Choose another name.")

			continue
		}
		if err != nil {
			return api.Site{}, false, err
		}

		return site, false, nil
	}
}

// askProjectName reads a project name. It returns "" when the user pressed
// Enter and the remote can name the project. With no remote, Enter asks again.
func askProjectName(out io.Writer, in io.Reader, remote string) (string, error) {
	r := lineReader(in)
	for {
		if remote == "" {
			fmt.Fprint(out, "Project name: ")
		} else {
			fmt.Fprintf(out, "Project name (Enter: name it after %s): ", remote)
		}

		line, err := r.ReadString('\n')
		if err != nil && (!errors.Is(err, io.EOF) || line == "") {
			if errors.Is(err, io.EOF) {
				return "", errors.New("no project name was given: pass --name \"<name>\" or --project <slug>")
			}

			return "", err
		}

		name := strings.TrimSpace(line)
		if name != "" || remote != "" {
			return name, nil
		}
		fmt.Fprintln(out, "This repository has no origin remote to name the project, so type a name.")
	}
}

// initCreateNamed creates the project that --name asks for. A name that is
// taken offers the project that holds it, on a terminal. Reusing it needs an
// answer, because --name means create, and two repositories with one name
// could otherwise share one project and its workers.
func initCreateNamed(cmd *cobra.Command, client *api.Client, dir string, find func(string) (api.Site, bool), o initOptions) (api.Site, error) {
	out := cmd.OutOrStdout()
	ctx, cancel := context.WithTimeout(cmd.Context(), 30*time.Second)
	defer cancel()

	site, err := createNamedProject(ctx, client, o)
	var taken *api.NameTakenError
	if errors.As(err, &taken) {
		existing, known := find(taken.Slug)
		if taken.Slug == "" || !known || !isTerminal(cmd.InOrStdin()) {
			return api.Site{}, takenNameError(o.name, taken)
		}
		if !confirm(out, cmd.InOrStdin(), fmt.Sprintf("You already have a project named %s. Use it?", o.name)) {
			site, reused, err := createByAsking(cmd, client, dir, find)
			if err != nil {
				return api.Site{}, err
			}
			stepProject(out, site, reused)

			return site, nil
		}
		if o.domain != "" || len(o.origins) > 0 {
			fmt.Fprintln(out, "Note: --domain and --origin apply to a new project, so they changed nothing on this one.")
		}
		stepProject(out, existing, true)

		return existing, nil
	}
	if err != nil {
		return api.Site{}, err
	}
	if o.domain != "" && site.Domain == "" || len(o.origins) > 0 && len(site.AllowedOrigins) == 0 {
		fmt.Fprintln(out, "Warning: this Loupe instance ignored --domain or --origin, because it is older than this CLI. Set them in the project settings.")
	}
	stepProject(out, site, false)

	return site, nil
}

// createNamedProject sends the name, the domain and the origins. It sends no
// remote, because the server uses the remote only to find a name. A name that
// is taken comes back as the typed error.
func createNamedProject(ctx context.Context, client *api.Client, o initOptions) (api.Site, error) {
	return client.CreateProject(ctx, api.CreateProjectRequest{Name: o.name, Domain: o.domain, Origins: o.origins})
}

// takenNameError is the error of a run that cannot ask about a taken name.
func takenNameError(name string, taken *api.NameTakenError) error {
	if taken.Slug == "" {
		return fmt.Errorf("you already have a project with the name or slug of %q: choose another name", name)
	}

	return fmt.Errorf("you already have a project with this name, %s: pass --project %s to use it, or choose another name", taken.Slug, taken.Slug)
}

// originRemote returns the origin remote of the repository without its
// credentials, or "" when there is none.
func initOriginRemote(ctx context.Context, dir string) string {
	raw, err := initExec(ctx, dir, nil, "git", "remote", "get-url", "origin")
	if err != nil {
		return ""
	}

	return withoutUserinfo(strings.TrimSpace(string(raw)))
}

// createProjectFromRemote creates the project of a login that covers none,
// and names it after the origin remote of the repository.
func createProjectFromRemote(ctx context.Context, client *api.Client, dir, baseURL string) (api.Site, error) {
	byHand := fmt.Sprintf("pass --project <id>, or create the project in the app at %s", baseURL)

	remote := initOriginRemote(ctx, dir)
	if remote == "" {
		return api.Site{}, fmt.Errorf("your login covers no project, and this repository has no origin remote to name one: %s", byHand)
	}

	site, err := client.CreateProject(ctx, api.CreateProjectRequest{Remote: remote})
	if err != nil {
		return api.Site{}, fmt.Errorf("create a project from %s: %w\n\n%s", remote, err, byHand)
	}

	return site, nil
}

// withoutUserinfo drops the user and password of a URL remote, which can hold
// a token. An scp-style remote such as git@host:path has no password. A URL
// that url.Parse refuses, such as a password with a bare %, is cut by hand.
func withoutUserinfo(remote string) string {
	u, err := url.Parse(remote)
	if err != nil {
		scheme, rest, ok := strings.Cut(remote, "://")
		if !ok {
			return remote
		}
		authority, path, hasPath := strings.Cut(rest, "/")
		if at := strings.LastIndex(authority, "@"); at >= 0 {
			authority = authority[at+1:]
		}
		if !hasPath {
			return scheme + "://" + authority
		}

		return scheme + "://" + authority + "/" + path
	}
	if u.User == nil {
		return remote
	}
	u.User = nil

	return u.String()
}

// initLink writes the project file, the profile and the MCP declaration. A
// project file that exists is kept, and the profile and the MCP server still
// get their checks, because a clone of the repository has the file and lacks
// the declaration.
func initLink(cmd *cobra.Command, dir, projectID string, o initOptions) error {
	out := cmd.OutOrStdout()
	if inSecondSetup() {
		return initSetupLink(cmd, dir, projectID)
	}
	link := o.link
	// `claude mcp` is missing on a machine with Codex alone, and initCodex
	// declares the server there, so the Claude Code declaration stays out.
	if codexOnly() && !link.writeMcpJSON {
		link.writeMcp, link.skipMcp = false, true
	}

	if _, err := os.Stat(filepath.Join(dir, projectfile.Name)); err == nil && !link.force {
		if err := offerServer(cmd, dir, step, link.writeMcp, link.skipMcp, link.writeMcpJSON); err != nil {
			return err
		}
		stepSet(out, "Link", projectfile.Name+" exists already")

		return nil
	}

	if err := projectfile.Write(dir, projectID); err != nil {
		return err
	}
	if err := offerServer(cmd, dir, step, link.writeMcp, link.skipMcp, link.writeMcpJSON); err != nil {
		return err
	}
	step(out, "Link", "done", projectfile.Name+" names the project "+projectID)

	return nil
}

// initSetupLink links the folder in the setup. It writes no shared file.
func initSetupLink(cmd *cobra.Command, dir, projectID string) error {
	setup := config.Current()
	key := projectfile.LinkKey(dir)
	current, err := projectfile.LoadLink(setup.Dir, key)
	if err != nil {
		return err
	}
	if strings.EqualFold(current, projectID) {
		stepSet(cmd.OutOrStdout(), "Link", "the setup links this folder to the project already")

		return nil
	}
	if err := projectfile.WriteLink(setup.Dir, key, projectID); err != nil {
		return err
	}
	step(cmd.OutOrStdout(), "Link", "done", "the setup links this folder to the project")

	return nil
}

// initPlugin installs the plugins of handPlugins in Claude Code. It never fails:
// what it cannot do, it prints for you to run. It reports whether it installed one.
func initPlugin(cmd *cobra.Command, dir string, site api.Site) bool {
	out := cmd.OutOrStdout()
	specs := handPlugins(site)

	if _, err := initLookPath("claude"); err != nil {
		step(out, "Plugin", "skipped", "Claude Code is not on your PATH; to install the plugin later, "+pluginCommands(specs))

		return false
	}
	ctx, cancel := context.WithTimeout(cmd.Context(), 2*time.Minute)
	defer cancel()

	listed, listErr := initExec(ctx, dir, nil, "claude", "plugin", "list")
	missing := specs
	if listErr == nil {
		missing = slices.DeleteFunc(slices.Clone(specs), func(spec string) bool {
			name, _, _ := strings.Cut(spec, "@")

			return strings.Contains(string(listed), name+"@")
		})
	}
	if len(missing) == 0 {
		stepSet(out, "Plugin", "Claude Code has the Loupe plugins")

		return false
	}

	// A marketplace that is added already can make this command fail while the
	// install still works, so only the install decides.
	_, _ = initExec(ctx, dir, nil, "claude", "plugin", "marketplace", "add", pluginMarketplace)
	var installed []string
	for i, spec := range missing {
		if raw, err := initExec(ctx, dir, nil, "claude", "plugin", "install", spec); err != nil {
			step(out, "Plugin", "failed", fmt.Sprintf("%v%s; %s", err, indented(raw), pluginCommands(missing[i:])))

			return len(installed) > 0
		}
		installed = append(installed, spec)
	}
	step(out, "Plugin", "done", "installed "+strings.Join(installed, " and ")+". Restart Claude Code to load it")

	return true
}

// handPlugins names the plugins for a hand session: the core plugin, and the
// Lifecycle plugin when PackagesIn lists it for the site.
func handPlugins(site api.Site) []string {
	specs := []string{pluginSpec}
	if slices.Contains(site.PackagesIn([]string{pluginPackage, lifecyclePackage}), lifecyclePackage) {
		specs = append(specs, lifecyclePlugin)
	}

	return specs
}

// pluginCommands says how to install these plugins by hand.
func pluginCommands(specs []string) string {
	installs := make([]string, 0, len(specs))
	for _, spec := range specs {
		installs = append(installs, "`claude plugin install "+spec+"`")
	}

	return "run `claude plugin marketplace add " + pluginMarketplace + "`, then " + strings.Join(installs, " and ")
}

// codexOnly reports whether Codex is on the PATH and Claude Code is not, which
// is when the first-run rules give the bridge a Codex account.
func codexOnly() bool {
	return rules.FirstRunOptions{LookPath: initLookPath}.Harness() == rules.HarnessCodex
}

// initCodex connects each Codex account of the rule file. For each account, it
// declares `loupe mcp` as --mcp and --no-mcp say, in the Codex home and profile
// of that account. Without --no-mcp, it approves the Loupe tools of a
// declaration that starts `loupe mcp`. Then it installs the plugins.
func initCodex(cmd *cobra.Command, dir string, link projectLinkOptions, targets []codexTarget) {
	ctx, cancel := context.WithTimeout(cmd.Context(), 2*time.Minute)
	defer cancel()

	for _, t := range targets {
		if initCodexServer(ctx, cmd, dir, link, t) && !link.skipMcp {
			initCodexApproval(cmd.OutOrStdout(), t)
		}
	}
	initCodexPlugins(ctx, cmd.OutOrStdout(), targets)
}

// initCodexServer checks the declaration of one Codex account, and reports
// whether that account then starts `loupe mcp`.
func initCodexServer(ctx context.Context, cmd *cobra.Command, dir string, link projectLinkOptions, t codexTarget) bool {
	out := cmd.OutOrStdout()
	// A new or replaced declaration keeps an enabled = false that a file sets.
	enabled := func(declared bool) bool {
		if declared && codex.ServerDisabled(t.codexHome(), t.profile) {
			return enableCodexServer(cmd, link, t)
		}

		return declared
	}
	add := t.command("mcp", "add", mcpjson.ServerKey, "--", "loupe", "mcp")

	raw, getErr := t.run(ctx, dir, "mcp", "get", mcpjson.ServerKey, "--json")
	decl, parseErr := codex.ParseDeclaration(raw)
	switch {
	case getErr == nil && parseErr == nil && decl.StartsLoupeMcp() && decl.Enabled:
		stepSet(out, "Codex", "Codex declares the `"+mcpjson.ServerKey+"` MCP server already"+t.suffix())

		return true
	case getErr == nil && parseErr == nil && decl.StartsLoupeMcp():
		return enableCodexServer(cmd, link, t)
	case getErr == nil && link.skipMcp:
		step(out, "Codex", "skipped", "--no-mcp is set; Codex starts `"+mcpjson.ServerKey+"` as something other than `loupe mcp`"+t.suffix())
	case getErr == nil:
		return enabled(replaceCodexServer(ctx, cmd, dir, t, decl, parseErr))
	case link.skipMcp:
		step(out, "Codex", "skipped", "--no-mcp is set; to give Codex the Loupe tools, run `"+add+"`")
	case !link.writeMcp && !confirm(out, cmd.InOrStdin(), "Declare `loupe mcp` to Codex"+t.suffix()+"?"):
		step(out, "Codex", "skipped", "to give Codex the Loupe tools, run `"+add+"`")
	default:
		if declared, replaced := replaceProfileServer(cmd, t); declared {
			return enabled(replaced)
		}
		if raw, err := t.run(ctx, dir, "mcp", "add", mcpjson.ServerKey, "--", "loupe", "mcp"); err != nil {
			step(out, "Codex", "failed", fmt.Sprintf("%v%s; run `%s`", err, indented(raw), add))

			return false
		}
		step(out, "Codex", "done", "declared `loupe mcp`"+t.suffix())

		return enabled(true)
	}

	return false
}

// enableCodexServer offers to enable a disabled `loupe mcp` declaration, and
// reports whether it did. It always asks, because somebody disabled the server
// by hand.
func enableCodexServer(cmd *cobra.Command, link projectLinkOptions, t codexTarget) bool {
	out := cmd.OutOrStdout()
	byHand := "set enabled = true under [mcp_servers." + mcpjson.ServerKey + "] in " + t.configFile()
	disabled := "the `" + mcpjson.ServerKey + "` MCP server is disabled" + t.suffix()
	if link.skipMcp {
		step(out, "Codex", "skipped", "--no-mcp is set; "+disabled+"; "+byHand)

		return false
	}
	if !confirm(out, cmd.InOrStdin(), "Codex"+t.suffix()+" has the `"+mcpjson.ServerKey+"` MCP server disabled. Enable it?") {
		step(out, "Codex", "skipped", disabled+"; "+byHand)

		return false
	}
	path, changed, err := codex.EnableServer(t.codexHome(), t.profile)
	switch {
	case err != nil:
		step(out, "Codex", "failed", fmt.Sprintf("%v; %s", err, byHand))
	case !changed:
		step(out, "Codex", "failed", "no config file of the account sets enabled = false; "+byHand)
	default:
		step(out, "Codex", "done", "enabled the `"+mcpjson.ServerKey+"` MCP server in "+path)

		return true
	}

	return false
}

// replaceCodexServer offers to replace a declaration that does not start
// `loupe mcp`, and reports whether it did. It always asks, because a script
// must not remove a declaration somebody made by hand.
func replaceCodexServer(ctx context.Context, cmd *cobra.Command, dir string, t codexTarget, decl codex.Declaration, parseErr error) bool {
	out := cmd.OutOrStdout()
	fix := t.command("mcp", "remove", mcpjson.ServerKey) + " && " + t.command("mcp", "add", mcpjson.ServerKey, "--", "loupe", "mcp")
	shown := decl.Summary()
	if parseErr != nil {
		shown = "a server init cannot read"
	}
	fmt.Fprintf(out, "Codex%s starts %q as %s, which is not `loupe mcp`, so the bridge turns its Codex account off.\n", t.suffix(), mcpjson.ServerKey, shown)
	if declared, replaced := replaceProfileServer(cmd, t); declared {
		return replaced
	}
	if !confirm(out, cmd.InOrStdin(), "Replace it with `loupe mcp`?") {
		step(out, "Codex", "skipped", "to replace it, run `"+fix+"`")

		return false
	}
	if raw, err := t.run(ctx, dir, "mcp", "remove", mcpjson.ServerKey); err != nil {
		step(out, "Codex", "failed", fmt.Sprintf("%v%s; run `%s`", err, indented(raw), fix))

		return false
	}
	if raw, err := t.run(ctx, dir, "mcp", "add", mcpjson.ServerKey, "--", "loupe", "mcp"); err != nil {
		step(out, "Codex", "failed", fmt.Sprintf("%v%s; run `%s`", err, indented(raw), fix))

		return false
	}
	step(out, "Codex", "done", "replaced the declaration with `loupe mcp`"+t.suffix())

	return true
}

// codexTarget is the Codex home and profile of one Codex account. An empty
// home is the default one.
type codexTarget struct{ home, profile string }

// args puts the profile flag before the codex arguments, as the bridge check
// does.
func (t codexTarget) args(args ...string) []string {
	if t.profile == "" {
		return args
	}

	return append([]string{"-p", t.profile}, args...)
}

// run runs codex in the home and profile of the account.
func (t codexTarget) run(ctx context.Context, dir string, args ...string) ([]byte, error) {
	var env []string
	if t.home != "" {
		env = []string{"CODEX_HOME=" + t.home}
	}

	return initExec(ctx, dir, env, "codex", t.args(args...)...)
}

// command is the shell command that run runs, for a step to print.
func (t codexTarget) command(args ...string) string {
	line := strings.Join(append([]string{"codex"}, t.args(args...)...), " ")
	if t.home != "" {
		line = "CODEX_HOME=" + t.home + " " + line
	}

	return line
}

// suffix names a home or profile that is not the default, for a step line.
func (t codexTarget) suffix() string {
	switch {
	case t.home != "" && t.profile != "":
		return " in " + t.home + " with profile " + t.profile
	case t.home != "":
		return " in " + t.home
	case t.profile != "":
		return " with profile " + t.profile
	}

	return ""
}

// replaceProfileServer offers to rewrite a loupe server that the profile file
// declares, because `codex mcp add` and `remove` write only config.toml. It
// reports whether the profile declares one, and whether init replaced it. It
// always asks, because somebody wrote that declaration by hand.
func replaceProfileServer(cmd *cobra.Command, t codexTarget) (declared, replaced bool) {
	path, ok := codex.ProfileDeclaration(t.codexHome(), t.profile)
	if !ok {
		return false, false
	}
	out := cmd.OutOrStdout()
	byHand := "set command = \"loupe\" and args = [\"mcp\"] under [mcp_servers." + mcpjson.ServerKey + "] in " + path
	if !confirm(out, cmd.InOrStdin(), "Profile "+t.profile+" declares its own `"+mcpjson.ServerKey+"` MCP server in "+path+". Replace it with `loupe mcp`?") {
		step(out, "Codex", "skipped", byHand)

		return true, false
	}
	if err := codex.ReplaceProfileServer(path); err != nil {
		step(out, "Codex", "failed", fmt.Sprintf("%v; %s", err, byHand))

		return true, false
	}
	step(out, "Codex", "done", "replaced the `"+mcpjson.ServerKey+"` MCP server in "+path+" with `loupe mcp`")

	return true, true
}

// codexHome is the Codex home of the account, with the default one resolved.
func (t codexTarget) codexHome() string {
	if t.home != "" {
		return t.home
	}
	home, _ := codex.Home()

	return home
}

// configFile is the config.toml of the account's Codex home.
func (t codexTarget) configFile() string {
	if t.home != "" {
		return filepath.Join(t.home, "config.toml")
	}

	return "~/.codex/config.toml"
}

// codexTargets lists the Codex accounts of the rule file, which initRules
// wrote. A file that does not load falls back to the first-run choice: the
// default home with no profile when Codex is alone on the PATH, else none.
func codexTargets(path string) []codexTarget {
	var fallback []codexTarget
	if codexOnly() {
		fallback = []codexTarget{{}}
	}
	data, err := os.ReadFile(path)
	if err != nil {
		return fallback
	}
	set, err := rules.ParseStored(data, rules.Defaults{})
	if err != nil {
		return fallback
	}
	var out []codexTarget
	for _, name := range set.DeclaredAccounts() {
		r, _ := set.Account(name, "")
		if t := (codexTarget{r.ConfigDir, r.Profile}); r.Harness == rules.HarnessCodex && !slices.Contains(out, t) {
			out = append(out, t)
		}
	}

	return out
}

// initCodexApproval lets the workers of one Codex account call the Loupe tools
// without a prompt. Without it, the bridge check turns the account off.
func initCodexApproval(out io.Writer, t codexTarget) {
	home := t.home
	if home == "" {
		h, err := codex.Home()
		if err != nil {
			step(out, "Codex approval", "failed", fmt.Sprintf("%v; add `default_tools_approval_mode = \"approve\"` under [mcp_servers.%s] in ~/.codex/config.toml", err, mcpjson.ServerKey))

			return
		}
		home = h
	}
	path, changed, err := codex.ApproveTools(home, t.profile)
	switch {
	case err != nil:
		step(out, "Codex approval", "failed", fmt.Sprintf("%v; add `default_tools_approval_mode = \"approve\"` under [mcp_servers.%s] in %s", err, mcpjson.ServerKey, path))
	case changed:
		step(out, "Codex approval", "done", "Codex runs the Loupe tools without asking, as "+path+" says")
	default:
		stepSet(out, "Codex approval", "Codex runs the Loupe tools without asking already, as "+path+" says")
	}
}

// initCodexPlugins installs the Loupe plugins in the Codex home of each account.
// It fills the store from the starting copy, builds the local marketplace, and
// installs each plugin whose version differs. A home with a running worker waits
// for the bridge. After the last home, it moves the old skill folders of the user
// home away, because Codex reads that folder for every home.
func initCodexPlugins(ctx context.Context, out io.Writer, targets []codexTarget) {
	const name = "Codex plugins"
	dir, err := config.Dir()
	if err != nil {
		step(out, name, "failed", err.Error())

		return
	}
	if _, err := skills.Install(dir); err != nil {
		step(out, name, "failed", fmt.Sprintf("fill the skill store: %v; run `loupe update`", err))

		return
	}
	picks, err := skills.BuildMarketplace(dir, version)
	if err != nil {
		step(out, name, "failed", fmt.Sprintf("build the plugin marketplace: %v", err))

		return
	}
	if len(picks) == 0 {
		step(out, name, "skipped", "the skill store holds no package for Codex; run `loupe update`")

		return
	}
	binary, err := initLookPath("codex")
	if err != nil {
		step(out, name, "failed", err.Error())

		return
	}
	busy := initBusyHomes()
	allDone := true
	var done []string
	for _, t := range targets {
		home := filepath.Clean(t.codexHome())
		if slices.Contains(done, home) {
			continue
		}
		done = append(done, home)
		lock, free, err := reserveInitHome(dir, home, busy)
		switch {
		case err != nil:
			allDone = false
			step(out, name, "failed", err.Error())
		case !free:
			allDone = false
			step(out, name, "skipped", "a worker runs on "+home+", the bridge installs it later")
		default:
			installed, err := codex.SyncPlugins(ctx, binary, codex.HomeEnv(os.Environ(), home), skills.MarketplaceDir(dir), picks)
			lock.Release()
			switch {
			case err != nil:
				allDone = false
				step(out, name, "failed", fmt.Sprintf("%v; run `%s`", err, "CODEX_HOME="+home+" codex plugin list"))
			case len(installed) == 0:
				stepSet(out, name, "the Loupe plugins in "+home+" are current")
			default:
				step(out, name, "done", "installed "+strings.Join(installed, ", ")+" in "+home)
			}
		}
	}
	if !allDone {
		return
	}
	// A running worker can read the old folders, so the move waits for it.
	for _, home := range done {
		lock, free, err := reserveInitHome(dir, home, busy)
		if err != nil {
			step(out, "Codex skills", "failed", err.Error())

			return
		}
		if !free {
			step(out, "Codex skills", "skipped", "a worker runs on "+home+", the bridge moves the old folders later")

			return
		}
		defer lock.Release()
	}
	switch moved, err := codex.BackupLegacySkills(filepath.Join(skills.StoreDir(dir), "backup"), skills.PickSkills(picks), time.Now()); {
	case err != nil:
		step(out, "Codex skills", "failed", err.Error())
	case moved != "":
		step(out, "Codex skills", "done", "moved the old Loupe skill folders of ~/.agents/skills to "+moved)
	}
}

// reserveInitHome takes the Codex home for an install, and reports false when a
// worker or a session uses it. busy names the homes of the workers that a running
// bridge reported. A worker that a bridge starts now waits for the lock.
func reserveInitHome(dir, home string, busy map[string]bool) (*skills.HomeLock, bool, error) {
	if busy[home] {
		return nil, false, nil
	}
	lock, free, err := skills.ReserveHome(dir, home)
	if err != nil || !free {
		return nil, false, err
	}
	if used, _ := sessionOnHome(dir, home, listProcesses); used {
		lock.Release()

		return nil, false, nil
	}

	return lock, true, nil
}

// busyCodexHomes names the Codex homes that a running bridge has a worker on.
func busyCodexHomes() map[string]bool {
	reports, _ := collectBridges()
	busy := map[string]bool{}
	for _, b := range reports {
		for _, w := range b.status.Workers {
			if w.CodexHome != "" {
				busy[w.CodexHome] = true
			}
		}
	}

	return busy
}

// indented formats the output of a failed command as a block after a message.
func indented(raw []byte) string {
	text := strings.TrimSpace(string(raw))
	if text == "" {
		return ""
	}
	if len(text) > maxStartError {
		text = text[len(text)-maxStartError:]
	}

	return ":\n  " + strings.ReplaceAll(text, "\n", "\n  ") + "\n"
}

// siteRuleSlug is the key of the project in the projects map that initRules
// writes. A project with no slug yet goes by its id.
func siteRuleSlug(site api.Site) string {
	return cmp.Or(site.Slug, site.ID)
}

// initRules writes the first-run rule file, or adds to the one that exists. It
// reports whether it changed a file that existed.
func initRules(cmd *cobra.Command, path, dir string, site api.Site, o initOptions) (bool, error) {
	out := cmd.OutOrStdout()
	opts := rules.FirstRunOptions{Slug: siteRuleSlug(site), ID: site.ID, Dir: dir, LookPath: initLookPath, GOOS: initGOOS, Repoint: o.repoint}

	existing, err := os.ReadFile(path)
	missing := errors.Is(err, fs.ErrNotExist)
	if err != nil && !missing {
		return false, fmt.Errorf("read rule file: %w", err)
	}

	next, detail, err := initRulesNext(path, existing, missing, o.reset, opts)
	var mismatch *rules.DirMismatchError
	if errors.As(err, &mismatch) && !opts.Repoint &&
		confirm(out, cmd.InOrStdin(), fmt.Sprintf("projects.%s maps %s. Point it at %s?", mismatch.Slug, mismatch.Mapped, dir)) {
		opts.Repoint = true
		next, detail, err = initRulesNext(path, existing, missing, o.reset, opts)
	}
	if err != nil {
		return false, err
	}
	if detail == "" {
		stepSet(out, "Rules", path+" has what the first run needs")
		noteNoProductDesign(out, path, next, opts)

		return false, nil
	}

	if !missing && bytes.Equal(existing, next) {
		stepSet(out, "Rules", path+" is the same already")
		noteNoProductDesign(out, path, next, opts)

		return false, nil
	}
	if err := saveRuleFile(path, next); err != nil {
		return false, err
	}
	step(out, "Rules", "done", detail)
	noteNoProductDesign(out, path, next, opts)

	return !missing, nil
}

// initRulesNext builds the rule file init writes, and says what it did. An
// empty detail means the file has what the first run needs.
func initRulesNext(path string, existing []byte, missing, reset bool, opts rules.FirstRunOptions) ([]byte, string, error) {
	switch {
	case missing:
		next, err := rules.FirstRun(opts)

		return next, "wrote " + path, err
	case reset:
		next, err := rules.Reset(existing, opts)
		if err != nil {
			return nil, "", fmt.Errorf("rule file %s: %w", path, err)
		}

		return next, "wrote the first-run rules to " + path + " and kept its projects map", nil
	}
	next, added, err := rules.Merge(existing, opts)
	if err != nil {
		return nil, "", fmt.Errorf("rule file %s: %w", path, err)
	}
	if len(added) == 0 {
		return next, "", nil
	}

	return next, "added " + strings.Join(added, ", ") + " to " + path, nil
}

// noteNoProductDesign says so when the rule file runs no interactive work
// because first-run knows no terminal on this machine.
func noteNoProductDesign(out io.Writer, path string, data []byte, opts rules.FirstRunOptions) {
	if opts.Terminal() != nil {
		return
	}
	set, err := rules.ParseStored(data, rules.Defaults{})
	if err != nil || set.HasInteractive() {
		return
	}
	step(out, "Product design", "skipped", fmt.Sprintf("this machine has no known terminal, so %s has no interactive entry and product design waits for a person. To run it here, add a `launch` command and a `work.%s` entry with `action: %s` to that file", path, rules.ProductDesignKind, rules.ActionInteractive))
}

// saveRuleFile replaces the file through a rename. A new file gets mode 0600
// in a config directory with mode 0700, and an old file keeps its mode. A
// symlink keeps pointing where it did.
func saveRuleFile(path string, data []byte) error {
	target, mode := path, os.FileMode(0o600)
	if real, err := filepath.EvalSymlinks(path); err == nil {
		target = real
		if info, err := os.Stat(real); err == nil {
			mode = info.Mode().Perm()
		}
	} else if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return fmt.Errorf("create config dir: %w", err)
	}

	return update.WriteFile(target, data, mode)
}

// initAutoUpdate asks about automatic updates when the rule file is silent on
// them, and reports whether it wrote the answer. It is a note on failure,
// because the file is written already.
func initAutoUpdate(cmd *cobra.Command, path string) bool {
	out := cmd.OutOrStdout()

	on, present, err := rules.ReadAutoUpdate(path)
	if err != nil {
		step(out, "Auto-update", "failed", err.Error())

		return false
	}
	if present {
		stepSet(out, "Auto-update", "the rule file sets autoUpdate to "+fmt.Sprint(on))

		return false
	}

	on = false
	// The raw reader says whether it is a terminal. A buffered one does not.
	if stdin := cmd.InOrStdin(); isTerminal(stdin) {
		in := lineReader(stdin)
		// A stray yes, typed during an earlier step, must not turn updates on.
		if err := discardTypedInput(stdin, in); err != nil {
			step(out, "Auto-update", "failed", err.Error())

			return false
		}
		on = confirmNo(out, in, "Turn on automatic updates?")
	}
	if _, err := rules.SetAutoUpdate(path, on); err != nil {
		step(out, "Auto-update", "failed", err.Error())

		return false
	}
	step(out, "Auto-update", "done", "automatic updates are "+onOff(on))
	if !on {
		fmt.Fprintln(out, "To turn them on later, run `loupe update auto on`.")
	}

	return true
}

// initBridge starts the bridge in the background, or reloads a running one
// when the rule file or a confirmed copy changed. It returns the failure instead of ending the
// command, so the later steps still run.
func initBridge(cmd *cobra.Command, rulesFlag, path string, changed bool) error {
	out := cmd.OutOrStdout()
	flag := ""
	if rulesFlag != "" {
		flag = " --rules " + rulesFlag
	}
	if initBridgeRuns(path) {
		if !changed {
			stepSet(out, "Bridge", "it runs already and reads "+path)

			return nil
		}
		if err := initReloadBridge(path); err != nil {
			step(out, "Bridge", "failed", fmt.Sprintf("it runs and did not reload %s: %v. After you fix that, run `loupe bridge reload%s`", path, err, flag))

			return fmt.Errorf("reload the bridge: %w", err)
		}
		step(out, "Bridge", "done", "it reloaded "+path)

		return nil
	}

	run := newBridgeRunCmd()
	run.SetOut(out)
	run.SetErr(cmd.ErrOrStderr())
	byHand := "loupe bridge run -d" + flag
	if rulesFlag != "" {
		if err := run.Flags().Set("rules", rulesFlag); err != nil {
			return err
		}
	}

	if err := initStartBridge(run, bridgeRunOptions{rulesPath: rulesFlag}); err != nil {
		step(out, "Bridge", "failed", fmt.Sprintf("%v. After you fix that, run `%s`", err, byHand))

		return fmt.Errorf("start the bridge: %w", err)
	}
	step(out, "Bridge", "done", "it runs in the background")

	return nil
}

// initPlaywright installs the Playwright browser when the repository uses
// Playwright and the browser is missing.
func initPlaywright(cmd *cobra.Command, dir string) {
	out := cmd.OutOrStdout()
	pkg, ok := playwrightPackage(dir)
	if !ok {
		stepSet(out, "Playwright", "no package.json lists it")

		return
	}
	if playwrightBrowserInstalled(pkg) {
		stepSet(out, "Playwright", "the Chromium browser is installed")

		return
	}
	byHand := playwrightCommand
	if rel, err := filepath.Rel(dir, pkg); err == nil && rel != "." {
		byHand = "cd " + rel + " && " + playwrightCommand
	}
	if !confirm(out, cmd.InOrStdin(), "Install the Playwright browser?") {
		step(out, "Playwright", "skipped", "to install the browser later, run `"+byHand+"`")

		return
	}

	fmt.Fprintln(out, "Installing the browser. This can take a few minutes.")
	ctx, cancel := context.WithTimeout(cmd.Context(), 15*time.Minute)
	defer cancel()
	if raw, err := initExec(ctx, pkg, nil, "npx", "playwright", "install", "chromium"); err != nil {
		step(out, "Playwright", "failed", fmt.Sprintf("%v%s; run `%s`", err, indented(raw), byHand))

		return
	}
	step(out, "Playwright", "done", "the Chromium browser is installed")
}

// playwrightPackage finds the folder whose package.json depends on Playwright:
// dir itself, or else one of its direct subfolders, such as e2e.
func playwrightPackage(dir string) (string, bool) {
	if listsPlaywright(dir) {
		return dir, true
	}
	entries, err := os.ReadDir(dir)
	if err != nil {
		return "", false
	}
	for _, e := range entries {
		if !e.IsDir() || strings.HasPrefix(e.Name(), ".") || e.Name() == "node_modules" {
			continue
		}
		if sub := filepath.Join(dir, e.Name()); listsPlaywright(sub) {
			return sub, true
		}
	}

	return "", false
}

// listsPlaywright reports whether package.json in dir depends on Playwright.
func listsPlaywright(dir string) bool {
	return listsPackage(dir, "@playwright/test") || listsPackage(dir, "playwright")
}

// listsPackage reports whether package.json in dir depends on name.
func listsPackage(dir, name string) bool {
	raw, err := os.ReadFile(filepath.Join(dir, "package.json"))
	if err != nil {
		return false
	}
	var pkg struct {
		Dependencies    map[string]any `json:"dependencies"`
		DevDependencies map[string]any `json:"devDependencies"`
	}
	if json.Unmarshal(raw, &pkg) != nil {
		return false
	}
	_, dep := pkg.Dependencies[name]
	_, dev := pkg.DevDependencies[name]

	return dep || dev
}

// playwrightBrowserInstalled reports whether the browser cache of Playwright
// holds the Chromium revision that the playwright-core of pkg asks for. With no
// playwright-core installed, the revision is unknown, so it reports false.
func playwrightBrowserInstalled(pkg string) bool {
	core, rev, ok := playwrightChromiumRevision(pkg)
	if !ok {
		return false
	}
	cache := os.Getenv("PLAYWRIGHT_BROWSERS_PATH")
	switch {
	case cache == "0":
		cache = filepath.Join(core, ".local-browsers")
	case cache != "":
	default:
		home, err := os.UserHomeDir()
		if err != nil {
			return false
		}
		cache = filepath.Join(home, ".cache", "ms-playwright")
		if runtime.GOOS == "darwin" {
			cache = filepath.Join(home, "Library", "Caches", "ms-playwright")
		}
	}
	_, err := os.Stat(filepath.Join(cache, "chromium-"+rev, "INSTALLATION_COMPLETE"))

	return err == nil
}

// playwrightChromiumRevision follows the chain that Node resolves from pkg,
// @playwright/test when pkg lists it, then playwright, then playwright-core,
// so a core nested under the Playwright package wins over a hoisted one. It
// reads the Chromium revision from the browsers.json of that core.
func playwrightChromiumRevision(pkg string) (string, string, bool) {
	from := pkg
	if listsPackage(pkg, "@playwright/test") {
		if dir, ok := resolveNodePackage(from, "@playwright/test"); ok {
			from = dir
		}
	}
	if dir, ok := resolveNodePackage(from, "playwright"); ok {
		from = dir
	}
	core, ok := resolveNodePackage(from, "playwright-core")
	if !ok {
		return "", "", false
	}
	raw, err := os.ReadFile(filepath.Join(core, "browsers.json"))
	if err != nil {
		return "", "", false
	}
	var list struct {
		Browsers []struct {
			Name     string `json:"name"`
			Revision string `json:"revision"`
		} `json:"browsers"`
	}
	if json.Unmarshal(raw, &list) != nil {
		return "", "", false
	}
	for _, b := range list.Browsers {
		if b.Name == "chromium" && b.Revision != "" {
			return core, b.Revision, true
		}
	}

	return "", "", false
}

// resolveNodePackage finds the folder of package name as Node resolves it
// from the folder from: node_modules/<name> in from and each parent folder.
func resolveNodePackage(from, name string) (string, bool) {
	for dir := from; ; dir = filepath.Dir(dir) {
		if filepath.Base(dir) != "node_modules" {
			candidate := filepath.Join(dir, "node_modules", filepath.FromSlash(name))
			if _, err := os.Stat(filepath.Join(candidate, "package.json")); err == nil {
				return candidate, true
			}
		}
		if filepath.Dir(dir) == dir {
			return "", false
		}
	}
}
