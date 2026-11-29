package cmd

import (
	"fmt"
	"io"
	"time"

	"github.com/loupe-ac/loupe/cli/internal/repoentries"
	"github.com/loupe-ac/loupe/cli/internal/rules"
	"github.com/spf13/cobra"
)

// printCheck prints the warnings of set, then a line for each project that
// holds or confirmed a repository file, or has a record of a good fetch.
func printCheck(out io.Writer, set *rules.Set, path string, states map[string]repositoryState) {
	var repositories []string
	waits := false
	for _, slug := range set.Projects() {
		if s, ok := states[slug]; ok && (s.State != repositoryNone || s.LastFetchAt != nil) {
			line := repositoryLine(slug, path, s)
			if s.LastFetchAt != nil {
				line += " (last good fetch at " + s.LastFetchAt.Format(time.RFC3339) + ")"
			}
			repositories = append(repositories, line)
			waits = waits || s.needsOwner()
		}
	}
	warnings := set.Warnings()
	switch {
	case len(warnings) > 0:
		fmt.Fprintf(out, "%s loads, with %d warning(s):\n", path, len(warnings))
		for _, w := range warnings {
			fmt.Fprintf(out, "  %s\n", escapedLine(w))
		}
	// A repository file that waits can list a kind that no project runs yet.
	case waits:
		fmt.Fprintf(out, "%s loads.\n", path)
	default:
		fmt.Fprintf(out, "%s loads, and every project can run every kind it lists.\n", path)
	}
	if len(repositories) > 0 {
		fmt.Fprintln(out, "Repository entries:")
		for _, line := range repositories {
			fmt.Fprintf(out, "  %s\n", line)
		}
	}
}

func newBridgeCheckCmd() *cobra.Command {
	var rulesPath, project string
	var asJSON bool

	cmd := &cobra.Command{
		Use:   "check",
		Short: "Check the rule file and list what each project cannot run",
		Long: "Loads the rule file as the bridge does, with the confirmed repository entries, and " +
			"makes no network call. It then lists " +
			"what the file gets wrong without failing to load: a before, refresh, reset or " +
			"command path that its project folder lacks, a work kind that one project lists and " +
			"another does not, a project entry that runs without the variants of a " +
			"top-level experiment, and a project experiment that covers a kind a top-level " +
			"experiment also covers. A line for each project with a repository file or a confirmed " +
			"copy then gives its state. The line ends with the time of the last good fetch, " +
			"when a bridge or `loupe bridge entries confirm` recorded one for this folder and origin. " +
			"A project with such a time and no file gets a line too.\n\n" +
			"The command exits with status 1 when the file does not load, and 0 otherwise.\n\n" +
			"With --project <slug> --json, it prints one JSON object for that project instead, " +
			"for discovery to read. The slug is the key of the project in the rule file. The object " +
			"holds these fields:\n" +
			"  project, dir, dirExists, rules: the slug, its folder, whether the folder exists, and the rule file.\n" +
			"  kinds: one item for each work kind that the bridge advertises, with kind, source " +
			"(repository, project, shared, app or none), action (worker, interactive, command, app-prompt or " +
			"missing), account, harness, and " +
			"commands. Each command has field (before, refresh, reset or run), argv, checked, " +
			"resolved and exists. checked is false for a command with a placeholder or a ~, which the " +
			"command does not resolve. A path with a slash resolves in the project folder, and a " +
			"bare name resolves on PATH.\n" +
			"  accounts: one item for each account that a kind uses, with name, harness, configDir " +
			"(empty for the default), configDirExists, and mcpServers. mcpServers lists the names " +
			"that the account config and the project .mcp.json declare. It misses the servers that " +
			"a plugin brings. mcpError holds the reason when a file cannot be read.\n" +
			"  repository: how the " + repoentries.FilePath + " of the project compares with the confirmed " +
			"copy, with path, branch, confirmedBlob, pendingBlob and state. The command reads the last " +
			"fetched ref and fetches nothing. lastFetchAt is the time of the last good fetch, and is " +
			"absent when nothing recorded one. state is none (no file and no copy), confirmed, pending " +
			"(a change waits for `loupe bridge entries confirm`), invalid (the confirmed copy fails its " +
			"check) or unreadable (git cannot read the ref). invalid and unreadable add reason.",
		Args: cobra.NoArgs,
		RunE: func(cmd *cobra.Command, _ []string) error {
			path, err := rulesPathOr(rulesPath)
			if err != nil {
				return err
			}
			set, err := rules.Load(path, rules.Defaults{})
			if err != nil {
				return fmt.Errorf("rule file %s: %w", path, err)
			}
			if asJSON {
				return writeProjectCheck(cmd, set, path, project)
			}
			printCheck(cmd.OutOrStdout(), set, path, repositoryStates(cmd.Context(), set, checkStateTimeout))

			return nil
		},
	}
	cmd.Flags().StringVar(&rulesPath, "rules", "", "read rules from this `path`; empty uses rules.yaml in your config directory")
	cmd.Flags().StringVar(&project, "project", "", "report on the project with this `slug`; needs --json")
	cmd.Flags().BoolVar(&asJSON, "json", false, "print the report of one project as JSON; needs --project")
	cmd.MarkFlagsRequiredTogether("project", "json")

	return cmd
}
