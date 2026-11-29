package rules

import (
	"bytes"
	"fmt"
	"maps"
	"slices"
	"strconv"
	"strings"
	"unicode"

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

// The most that the entries of one file may print. A longer text pushes its
// first entries out of reach before the question.
const (
	maxRenderedBytes = repoentries.MaxFileSize
	maxRenderedLines = 2000
)

// Hidden reports whether a person cannot see r as itself: it does not print,
// or it prints as blank space or as nothing.
func Hidden(r rune) bool {
	switch r {
	// The blank braille cell, the Khitan filler and the null notehead print
	// as blank, and Unicode does not list them as ignorable.
	case 0x2800, 0x16FE4, 0x1D159:
		return true
	}

	return !unicode.IsPrint(r) || unicode.In(r, unicode.Other_Default_Ignorable_Code_Point, unicode.Variation_Selector)
}

// EscapeRune writes r in ASCII, as a double-quoted YAML string reads it.
func EscapeRune(r rune) string {
	quoted := strconv.QuoteRuneToASCII(r)

	return quoted[1 : len(quoted)-1]
}

// hiddenInYAML is Hidden for rendered YAML, where a newline ends a line.
func hiddenInYAML(r rune) bool {
	return r != '\n' && Hidden(r)
}

// RenderRepositoryEntries gives each entry of a repository file as YAML, by
// kind. It decodes the file as the bridge does and writes what it decoded. It
// leaves out each empty setting, and keeps each element of a list. A string
// with a hidden rune is double-quoted with that rune escaped, so it never reads
// as a string that holds the text of the escape. It refuses a result that is
// too long, and never cuts one.
func RenderRepositoryEntries(text []byte) (map[string]string, error) {
	var f repositoryFile
	if _, err := repoentries.Decode(text, &f); err != nil {
		return nil, fmt.Errorf("%s: %w", repoentries.FilePath, err)
	}
	out := map[string]string{}
	size, lines := 0, 0
	for _, kind := range slices.Sorted(maps.Keys(f.Work)) {
		w := f.Work[kind]
		var node yaml.Node
		if err := node.Encode(w); err != nil {
			return nil, fmt.Errorf("%s: work %q: %w", repoentries.FilePath, kind, err)
		}
		prune(&node)
		quoteHidden(&node)
		var b bytes.Buffer
		enc := yaml.NewEncoder(&b)
		enc.SetIndent(2)
		if err := enc.Encode(&node); err != nil {
			return nil, fmt.Errorf("%s: work %q: %w", repoentries.FilePath, kind, err)
		}
		if err := enc.Close(); err != nil {
			return nil, fmt.Errorf("%s: work %q: %w", repoentries.FilePath, kind, err)
		}
		out[kind] = escapeHidden(b.String())
		size += len(out[kind])
		lines += strings.Count(out[kind], "\n")
		if size > maxRenderedBytes || lines > maxRenderedLines {
			return nil, fmt.Errorf("%s: the entries are too long to show: at most %d bytes and %d lines", repoentries.FilePath, maxRenderedBytes, maxRenderedLines)
		}
	}

	return out, nil
}

// escapeHidden escapes each hidden rune of encoded YAML. quoteHidden puts each
// one inside a double-quoted string.
func escapeHidden(text string) string {
	var b strings.Builder
	for _, r := range text {
		if hiddenInYAML(r) {
			b.WriteString(EscapeRune(r))
		} else {
			b.WriteRune(r)
		}
	}

	return b.String()
}

// quoteHidden gives each string under n that holds a hidden rune the
// double-quoted style, keys included.
func quoteHidden(n *yaml.Node) {
	if n.Kind == yaml.ScalarNode && strings.ContainsFunc(n.Value, hiddenInYAML) {
		n.Style = yaml.DoubleQuotedStyle
	}
	for _, child := range n.Content {
		quoteHidden(child)
	}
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
