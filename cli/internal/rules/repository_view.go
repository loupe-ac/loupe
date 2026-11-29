package rules

import (
	"bytes"
	"errors"
	"fmt"
	"maps"
	"reflect"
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

// AcceptsEntries reports whether a rule file sets acceptEntries. It checks no
// more of the file than its keys.
func AcceptsEntries(data []byte) (bool, error) {
	f, _, err := decodeFile(data)

	return f.AcceptEntries, err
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

// RenderRepositoryEntries gives each entry of a repository file, as the bridge
// decodes it, as YAML by kind. It leaves out each empty setting, and keeps each
// element of a list. A string with a hidden rune is double-quoted and escaped,
// so it never reads as the text of the escape. It refuses a result that does
// not read back as the entry, or that is too long, and never cuts one.
func RenderRepositoryEntries(text []byte) (map[string]string, error) {
	var f repositoryFile
	if _, err := repoentries.Decode(text, &f); err != nil {
		return nil, fmt.Errorf("%s: %w", repoentries.FilePath, err)
	}
	out := map[string]string{}
	size, lines := 0, 0
	for _, kind := range slices.Sorted(maps.Keys(f.Work)) {
		w := f.Work[kind]
		text, err := renderEntry(w)
		if err != nil {
			return nil, fmt.Errorf("%s: work %q: %w", repoentries.FilePath, kind, err)
		}
		out[kind] = text
		size += len(out[kind])
		lines += strings.Count(out[kind], "\n")
		if size > maxRenderedBytes || lines > maxRenderedLines {
			return nil, fmt.Errorf("%s: the entries are too long to show: at most %d bytes and %d lines", repoentries.FilePath, maxRenderedBytes, maxRenderedLines)
		}
	}

	return out, nil
}

// renderEntry gives w as YAML, and reads the text back, so that a fault of the
// encoder never shows another entry than the one that runs.
func renderEntry(w WorkEntry) (string, error) {
	node := nodeOf(reflect.ValueOf(w))
	var b bytes.Buffer
	enc := yaml.NewEncoder(&b)
	enc.SetIndent(2)
	if err := enc.Encode(node); err != nil {
		return "", err
	}
	if err := enc.Close(); err != nil {
		return "", err
	}
	text := escapeHidden(b.String())
	var back WorkEntry
	if err := yaml.Unmarshal([]byte(text), &back); err != nil {
		return "", fmt.Errorf("the entry cannot be shown exactly: %w", err)
	}
	if !reflect.DeepEqual(node, nodeOf(reflect.ValueOf(back))) {
		return "", errors.New("the entry cannot be shown exactly")
	}

	return text, nil
}

// nodeOf builds the YAML node of a value of a work entry. yaml.Node.Encode is
// no use here, because it can drop the leading spaces of a string.
func nodeOf(v reflect.Value) *yaml.Node {
	switch v.Kind() {
	case reflect.Pointer:
		if v.IsNil() {
			return &yaml.Node{Kind: yaml.ScalarNode, Tag: "!!null", Value: "null"}
		}

		return nodeOf(v.Elem())
	case reflect.String:
		return stringNode(v.String())
	case reflect.Slice:
		n := &yaml.Node{Kind: yaml.SequenceNode, Tag: "!!seq"}
		for i := range v.Len() {
			n.Content = append(n.Content, nodeOf(v.Index(i)))
		}

		return n
	case reflect.Map:
		n := &yaml.Node{Kind: yaml.MappingNode, Tag: "!!map"}
		keys := v.MapKeys()
		slices.SortFunc(keys, func(a, b reflect.Value) int { return strings.Compare(a.String(), b.String()) })
		for _, key := range keys {
			addPair(n, key.String(), nodeOf(v.MapIndex(key)))
		}

		return n
	case reflect.Struct:
		n := &yaml.Node{Kind: yaml.MappingNode, Tag: "!!map"}
		for i := range v.NumField() {
			field := v.Type().Field(i)
			if name, _, _ := strings.Cut(field.Tag.Get("yaml"), ","); field.IsExported() && name != "" {
				addPair(n, name, nodeOf(v.Field(i)))
			}
		}

		return n
	}
	// The read back refuses a field of any other kind.
	return &yaml.Node{Kind: yaml.ScalarNode, Value: fmt.Sprint(v.Interface())}
}

// addPair adds a key to a mapping, unless its value is empty.
func addPair(n *yaml.Node, key string, value *yaml.Node) {
	empty := value.Kind == yaml.ScalarNode && (value.Tag == "!!null" || value.Tag == "!!str" && value.Value == "") ||
		value.Kind != yaml.ScalarNode && len(value.Content) == 0
	if !empty {
		n.Content = append(n.Content, stringNode(key), value)
	}
}

// stringNode picks the style of a string. A block keeps the lines of a script
// readable. A string is double-quoted when a block would hide a part of it.
func stringNode(text string) *yaml.Node {
	n := &yaml.Node{Kind: yaml.ScalarNode, Tag: "!!str", Value: text}
	switch {
	case strings.ContainsFunc(text, hiddenInYAML),
		strings.Contains(text, "\n") && (strings.TrimLeft(text, " \t\n") != text ||
			strings.HasSuffix(text, "\n\n") || strings.Contains(text, " \n") || strings.Contains(text, "\t\n")):
		n.Style = yaml.DoubleQuotedStyle
	case strings.Contains(text, "\n"):
		n.Style = yaml.LiteralStyle
	}

	return n
}

// escapeHidden escapes each hidden rune of encoded YAML. stringNode puts each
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
