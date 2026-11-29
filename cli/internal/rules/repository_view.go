package rules

import (
	"bytes"
	"fmt"
	"slices"

	"go.yaml.in/yaml/v3"

	"github.com/loupe-ac/loupe/cli/internal/event"
	"github.com/loupe-ac/loupe/cli/internal/repoentries"
)

// ProjectDirs maps each project of a rule file to its folder. It checks no
// more of the file than that, so it reads a file that only the repository
// entries of its projects make valid.
func ProjectDirs(data []byte) (map[string]string, error) {
	f, _, err := decodeFile(data)
	if err != nil {
		return nil, err
	}
	out := map[string]string{}
	for slug, p := range f.Projects {
		if !event.SlugPattern.MatchString(slug) {
			return nil, fmt.Errorf("project %q: the key is not a project slug", slug)
		}
		if out[slug], err = checkPath("dir", p.Dir); err != nil {
			return nil, fmt.Errorf("project %q: %w", slug, err)
		}
	}

	return out, nil
}

// RenderRepositoryEntries gives each entry of a repository file as YAML, by
// kind. It decodes the file as the bridge does and writes what it decoded, so
// no alias, merge key or tag can hide a value. It leaves out each empty
// setting, and keeps each element of a list.
func RenderRepositoryEntries(text []byte) (map[string]string, error) {
	var f repositoryFile
	if _, err := repoentries.Decode(text, &f); err != nil {
		return nil, fmt.Errorf("%s: %w", repoentries.FilePath, err)
	}
	out := map[string]string{}
	for kind, w := range f.Work {
		var node yaml.Node
		if err := node.Encode(w); err != nil {
			return nil, fmt.Errorf("%s: work %q: %w", repoentries.FilePath, kind, err)
		}
		prune(&node)
		var b bytes.Buffer
		enc := yaml.NewEncoder(&b)
		enc.SetIndent(2)
		if err := enc.Encode(&node); err != nil {
			return nil, fmt.Errorf("%s: work %q: %w", repoentries.FilePath, kind, err)
		}
		if err := enc.Close(); err != nil {
			return nil, fmt.Errorf("%s: work %q: %w", repoentries.FilePath, kind, err)
		}
		out[kind] = b.String()
	}

	return out, nil
}

// prune drops each key of a mapping under n whose value is empty.
func prune(n *yaml.Node) {
	if n.Kind != yaml.MappingNode {
		return
	}
	var kept []*yaml.Node
	for pair := range slices.Chunk(n.Content, 2) {
		value := pair[1]
		prune(value)
		empty := value.Kind == yaml.ScalarNode && (value.Tag == "!!null" || value.Tag == "!!str" && value.Value == "") ||
			value.Kind != yaml.ScalarNode && len(value.Content) == 0
		if !empty {
			kept = append(kept, pair...)
		}
	}
	n.Content = kept
}
