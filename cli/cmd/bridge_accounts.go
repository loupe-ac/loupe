package cmd

import (
	"cmp"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"maps"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/envallow"
	harn "github.com/loupe-ac/loupe/cli/internal/harness"
	"github.com/loupe-ac/loupe/cli/internal/rules"
	"github.com/spf13/cobra"
)

// statusAccount is one account that the rule file declares, as the bridge
// holds it now.
type statusAccount struct {
	Name    string `json:"name"`
	Harness string `json:"harness"`
	// Reason says why the whole account is off, and is "" for a ready one.
	Reason string `json:"reason,omitempty"`
	// Cause is "login" when only a person who logs in can mend the account.
	Cause string `json:"cause,omitempty"`
	// ConfigDir is the CLAUDE_CONFIG_DIR of a Claude Code account that waits
	// for a login or has a login end, and "" when its workers get none.
	ConfigDir string `json:"configDir,omitempty"`
	// LoginExpiresAt is the end of the login, and zero when none is known.
	LoginExpiresAt time.Time `json:"loginExpiresAt,omitzero"`
	Unused         bool      `json:"unused,omitempty"`
	// FailedProjects maps each project the account failed for to the reason.
	FailedProjects map[string]string `json:"failedProjects,omitempty"`
}

// statusAccounts lists the declared accounts of set with the given problems. It
// is never nil, so a reader can tell it from the answer of an older bridge.
func statusAccounts(set *rules.Set, off map[string]rules.Failure, causes map[string]string, projectsOff map[string]map[string]rules.Failure, expiries map[string]time.Time) []statusAccount {
	out := []statusAccount{}
	used := set.UsedAccounts()
	for _, name := range set.DeclaredAccounts() {
		run, _ := set.Account(name, "")
		a := statusAccount{
			Name: name, Harness: harnessNameOf(run), Reason: off[name].Reason, Cause: causes[name],
			Unused: !slices.Contains(used, name), FailedProjects: failureReasons(projectsOff[name]),
			LoginExpiresAt: expiries[name],
		}
		if a.needsClaudeLogin() || a.Harness == rules.HarnessClaudeCode && !a.LoginExpiresAt.IsZero() {
			a.ConfigDir = claudeConfigDir(set, run)
		}
		out = append(out, a)
	}

	return out
}

func failureReasons(failures map[string]rules.Failure) map[string]string {
	if len(failures) == 0 {
		return nil
	}
	out := make(map[string]string, len(failures))
	for key, f := range failures {
		out[key] = f.Reason
	}

	return out
}

func (a statusAccount) needsClaudeLogin() bool {
	return a.Cause == harn.CauseLogin && a.Harness == rules.HarnessClaudeCode
}

// loginEndsSoon says whether the login of a Claude Code account ends within
// loginExpiryWarning of now, or ended before it.
func (a statusAccount) loginEndsSoon(now time.Time) bool {
	return a.Harness == rules.HarnessClaudeCode && !a.LoginExpiresAt.IsZero() && !a.LoginExpiresAt.After(now.Add(loginExpiryWarning))
}

// claudeConfigDir is the config folder that a worker of the account gets: the
// one of the account, else the one of the bridge. An env file cannot set it.
func claudeConfigDir(set *rules.Set, run rules.RunSettings) string {
	dir := ""
	for _, kv := range envallow.EnvironWith(envallow.HarnessClaude, set.PassEnv()) {
		if v, found := strings.CutPrefix(kv, "CLAUDE_CONFIG_DIR="); found {
			dir = v
		}
	}

	return cmp.Or(run.ConfigDir, dir)
}

// plainPath is a path that a shell reads as one word with no quotes, so a ~ in
// front of it still expands.
var plainPath = regexp.MustCompile(`^[A-Za-z0-9._/-]*$`)

// claudeLoginCommand is the command that logs the account of configDir in. A
// folder under home reads as ~/ when the shell can take it with no quotes.
// Claude Code names its stored login after the exact folder text, so the
// command never cleans a path. With no folder, it drops the one of the shell.
func claudeLoginCommand(configDir, home string) string {
	if configDir == "" {
		return "env -u CLAUDE_CONFIG_DIR claude auth login"
	}
	if home != "" {
		rest, err := filepath.Rel(home, configDir)
		exact := err == nil && filepath.Join(home, rest) == configDir
		if exact && rest != "." && filepath.IsLocal(rest) && plainPath.MatchString(rest) {
			return "CLAUDE_CONFIG_DIR=~/" + rest + " claude auth login"
		}
	}
	if !plainPath.MatchString(configDir) {
		configDir = "'" + strings.ReplaceAll(configDir, "'", `'\''`) + "'"
	}

	return "CLAUDE_CONFIG_DIR=" + configDir + " claude auth login"
}

// printAccounts prints one line for each account, and the fix of each one that
// waits for a Claude Code login or whose login ends soon. held reports a fix of
// the first kind, and soon one of the second.
func printAccounts(out io.Writer, accounts []statusAccount, home string, now time.Time) (held, soon bool) {
	if len(accounts) == 0 {
		fmt.Fprintln(out, "  The rule file declares no account.")
	}
	for _, a := range accounts {
		label := a.Harness
		if a.Unused {
			label += ", unused"
		}
		state := "ready"
		switch {
		case a.Reason != "":
			state = "failing: " + a.Reason
		case len(a.FailedProjects) > 0:
			state = "ready, failing for some projects"
		}
		fmt.Fprintf(out, "  %s (%s): %s\n", escapedLine(a.Name), escapedLine(label), escapedLine(state))
		for _, slug := range slices.Sorted(maps.Keys(a.FailedProjects)) {
			fmt.Fprintf(out, "    project %s: %s\n", escapedLine(slug), escapedLine(a.FailedProjects[slug]))
		}
		waits, ending := a.needsClaudeLogin(), a.loginEndsSoon(now)
		if !waits && !ending {
			continue
		}
		if ending {
			fmt.Fprintf(out, "    Login expiry date: %s\n", formatLoginExpiry(a.LoginExpiresAt))
		}
		// An account that waits for a login takes the footer of a held one.
		held, soon = held || waits, soon || !waits
		fmt.Fprintf(out, "    Fix: %s\n", escapedLine(claudeLoginCommand(a.ConfigDir, home)))
	}

	return held, soon
}

func newBridgeAccountsCmd() *cobra.Command {
	var name, rulesPath string

	cmd := &cobra.Command{
		Use:   "accounts",
		Short: "Show the accounts of the bridge and the command that fixes a login",
		Long: "Lists each account of each running bridge on this machine, with its state. It asks " +
			"each bridge over its control socket, so it shows what the bridge holds now. An account " +
			"whose login expired gets a `Fix:` line. Run that command on this machine. The bridge " +
			"takes the work back within 5 minutes, or at once after `loupe bridge reload`.\n\n" +
			"A Claude Code account whose login ends within 3 days, or has ended, gets the expiry " +
			"date in UTC and the same `Fix:` line. After that login, run `loupe bridge reload`. " +
			"Otherwise the new date of a ready account can wait for the daily check.\n\n" +
			"The bridge can hold an account whose `claude auth status` passes, because a run found " +
			"that the login no longer works. A Codex account gets no `Fix:` line.\n\n" +
			"With no running bridge, the command checks the accounts of the rule file itself, as " +
			"`loupe status` does. That check cannot see a login that only a run finds dead. " +
			"--rules names the file, and is read only when no bridge runs.\n\n" +
			"A bridge on an older CLI cannot list its accounts. The command exits with status 1 " +
			"when no bridge it shows could list them, or when it cannot read the rule file.",
		Args: cobra.NoArgs,
		RunE: func(cmd *cobra.Command, _ []string) error {
			reports, err := collectBridges()
			if err != nil {
				return err
			}
			if name != "" {
				if reports, err = bridgesNamed(reports, name); err != nil {
					return err
				}
			}
			out := cmd.OutOrStdout()
			home, _ := os.UserHomeDir()
			if len(reports) == 0 {
				return printRuleFileAccounts(cmd, rulesPath, home)
			}
			listed, held, soon := 0, false, false
			for i, b := range reports {
				if i > 0 {
					fmt.Fprintln(out)
				}
				fmt.Fprintln(out, escapedLine(b.heading()))
				switch {
				case b.older || b.problem == "" && b.status.Accounts == nil:
					fmt.Fprintln(out, "  Runs on an older CLI that cannot list its accounts. Run `loupe update`.")
				case b.problem != "":
					fmt.Fprintln(out, "  Runs, but gave no status: "+escapedLine(b.problem))
				default:
					listed++
					h, s := printAccounts(out, b.status.Accounts, home, time.Now())
					held, soon = held || h, soon || s
				}
			}
			switch {
			case soon:
				fmt.Fprintln(out, "\nAfter you log in, run `loupe bridge reload`. Without it, a failing account comes back within 5 minutes, but the new date of a ready account can wait for the daily check.")
			case held:
				fmt.Fprintln(out, "\nAfter you log in, the bridge takes the work back within 5 minutes. Run `loupe bridge reload` to check at once.")
			}
			if listed == 0 {
				return errors.New("no bridge could list its accounts")
			}

			return nil
		},
	}
	cmd.Flags().StringVar(&name, "bridge", "", "show the bridge with this `name`")
	cmd.Flags().StringVar(&rulesPath, "rules", "", "with no running bridge, check the accounts of this `path`; empty uses rules.yaml in your config directory")

	return cmd
}

// printRuleFileAccounts checks the accounts of the rule file, for a machine
// where no bridge runs.
func printRuleFileAccounts(cmd *cobra.Command, rulesPath, home string) error {
	path, err := rulesPathOr(rulesPath)
	if err != nil {
		return err
	}
	set, err := rules.Load(path, rules.Defaults{})
	if errors.Is(err, fs.ErrNotExist) || errors.Is(err, rules.ErrMissing) {
		return fmt.Errorf("no bridge is running, and there is no rule file at %s", path)
	}
	if err != nil {
		return fmt.Errorf("rule file %s: %w", path, err)
	}
	envallow.SetPass(set.PassEnv())
	results := checkAccounts(cmd.Context(), set)
	out := cmd.OutOrStdout()
	fmt.Fprintf(out, "No bridge is running. The accounts of %s, checked now:\n", escapedLine(path))
	accounts := statusAccounts(set, accountsOff(results), accountCauses(results), projectsOff(results), nextExpiries(nil, set.DeclaredAccounts(), results))
	if held, soon := printAccounts(out, accounts, home, time.Now()); held || soon {
		fmt.Fprintln(out, "\nAfter you log in, start the bridge with `loupe bridge run -d`.")
	}

	return nil
}
