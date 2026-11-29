// Package repoentries reads the work entries that a repository commits, and
// keeps the copy of them that the owner confirmed. The bridge runs that copy
// alone. The rules package checks the entries, so this package must not import
// it.
package repoentries

import (
	"bytes"
	"errors"
	"fmt"
	"io"
	"maps"
	"slices"
	"strings"
	"unicode/utf8"

	"go.yaml.in/yaml/v3"
)

// FilePath is the file a repository commits, relative to its root.
const FilePath = ".loupe/bridge.yaml"

// MaxFileSize bounds the file, because anybody who can commit writes it.
const MaxFileSize = 64 << 10

var errNoWork = errors.New("the file has no work key; write work: {} to list no entry")

// Check refuses a file that holds anything but work entries. It does not check
// the fields of an entry, which the rules package does.
func Check(data []byte) error {
	_, err := Decode(data, nil)

	return err
}

// Decode checks the file as Check does. It then decodes it into out, which is
// nil to skip that step, and refuses a key that out does not define. It returns
// the top mapping, which gives the line of a key.
func Decode(data []byte, out any) (*yaml.Node, error) {
	if len(data) > MaxFileSize {
		return nil, fmt.Errorf("the file is larger than %d bytes", MaxFileSize)
	}
	if !utf8.Valid(data) {
		return nil, errors.New("the file is not UTF-8 text")
	}
	root, document, err := onlyDocument(data)
	if err != nil {
		return nil, err
	}
	if err := checkTop(root); err != nil {
		return nil, err
	}
	if out == nil {
		return root, nil
	}
	// A second pass, because KnownFields applies to a decoder and not to a node.
	dec := yaml.NewDecoder(bytes.NewReader(data))
	dec.KnownFields(true)
	for i := range document + 1 {
		var target any = &yaml.Node{}
		if i == document {
			target = out
		}
		if err := dec.Decode(target); err != nil {
			return nil, err
		}
	}

	return root, nil
}

// onlyDocument returns the top node of the one document that holds content,
// and the index of that document. An empty document holds nothing.
func onlyDocument(data []byte) (*yaml.Node, int, error) {
	docs := yaml.NewDecoder(bytes.NewReader(data))
	var root *yaml.Node
	document := 0
	for i := 0; ; i++ {
		var node yaml.Node
		if err := docs.Decode(&node); errors.Is(err, io.EOF) {
			break
		} else if err != nil {
			return nil, 0, err
		}
		// Before any decode, so nothing expands first.
		if err := refuseShared(&node); err != nil {
			return nil, 0, err
		}
		var value any
		if err := node.Decode(&value); err != nil {
			return nil, 0, err
		}
		if value == nil {
			continue
		}
		if root != nil {
			return nil, 0, fmt.Errorf("line %d: a second YAML document, and the file holds one", node.Content[0].Line)
		}
		root, document = node.Content[0], i
	}
	if root == nil {
		return nil, 0, errNoWork
	}

	return root, document, nil
}

// refuseShared refuses an anchor, an alias and a merge key under n. A few bytes
// of them can stand for megabytes, which no person can read before a yes.
func refuseShared(n *yaml.Node) error {
	switch {
	case n.Anchor != "":
		return fmt.Errorf("line %d: a YAML anchor (&%s) is not allowed in this file; write each value out", n.Line, n.Anchor)
	case n.Kind == yaml.AliasNode:
		return fmt.Errorf("line %d: a YAML alias (*%s) is not allowed in this file; write each value out", n.Line, n.Value)
	}
	for i, child := range n.Content {
		if n.Kind == yaml.MappingNode && i%2 == 0 && isMergeKey(child) {
			return fmt.Errorf("line %d: a merge key (<<) is not allowed in this file; write each value out", child.Line)
		}
		if err := refuseShared(child); err != nil {
			return err
		}
	}

	return nil
}

// isMergeKey matches what the yaml package merges.
func isMergeKey(n *yaml.Node) bool {
	return n.Kind == yaml.ScalarNode && n.Value == "<<" && (n.Tag == "" || n.Tag == "!" || n.ShortTag() == "!!merge")
}

func checkTop(root *yaml.Node) error {
	if root.Kind != yaml.MappingNode {
		return fmt.Errorf("line %d: the file is not a mapping with the key work", root.Line)
	}
	var errs []error
	var key, work *yaml.Node
	for i := 0; i+1 < len(root.Content); i += 2 {
		if k := root.Content[i]; k.Value == "work" {
			key, work = k, root.Content[i+1]
		} else {
			errs = append(errs, fmt.Errorf("line %d: %q is not a key of this file, which takes work alone", k.Line, k.Value))
		}
	}
	if len(errs) > 0 {
		return errors.Join(errs...)
	}
	if work == nil {
		return errNoWork
	}

	return checkEntries(key.Line, work)
}

// checkEntries refuses a string that is no text, and permissionMode in an entry.
func checkEntries(workLine int, work *yaml.Node) error {
	var value any
	if err := work.Decode(&value); err != nil {
		return err
	}
	if value == nil {
		return nil
	}
	if !plainText(value) {
		return fmt.Errorf("line %d: work holds a string that is not UTF-8 text with no NUL byte", workLine)
	}
	entries, ok := mapping(value)
	if !ok {
		return fmt.Errorf("line %d: work is not a mapping of kinds to entries", workLine)
	}
	var errs []error
	for _, kind := range slices.Sorted(maps.Keys(entries)) {
		fields, _ := mapping(entries[kind])
		if _, ok := fields["permissionMode"]; ok {
			errs = append(errs, fmt.Errorf("line %d: work %q: permissionMode is not a key of a repository entry; use permissions", permissionModeLine(workLine, work, kind), kind))
		}
	}

	return errors.Join(errs...)
}

// plainText reports whether every string of a decoded value is UTF-8 text with
// no NUL byte. A !!binary value can hold other bytes in a UTF-8 file, and no
// command takes them.
func plainText(value any) bool {
	switch v := value.(type) {
	case string:
		return utf8.ValidString(v) && !strings.ContainsRune(v, 0)
	case []any:
		return !slices.ContainsFunc(v, func(item any) bool { return !plainText(item) })
	}
	entries, ok := mapping(value)
	if !ok {
		return true
	}
	for key, item := range entries {
		if !plainText(key) || !plainText(item) {
			return false
		}
	}

	return true
}

// mapping reads a decoded YAML mapping. yaml gives map[any]any when a key is
// not a string.
func mapping(value any) (map[string]any, bool) {
	switch m := value.(type) {
	case map[string]any:
		return m, true
	case map[any]any:
		out := map[string]any{}
		for k, v := range m {
			out[fmt.Sprint(k)] = v
		}

		return out, true
	}

	return nil, false
}

// permissionModeLine is the line of the permissionMode key of the entry of
// kind, else the line of that entry.
func permissionModeLine(workLine int, work *yaml.Node, kind string) int {
	for i := 0; i+1 < len(work.Content); i += 2 {
		if work.Content[i].Value != kind {
			continue
		}
		entry := work.Content[i+1]
		for j := 0; entry.Kind == yaml.MappingNode && j+1 < len(entry.Content); j += 2 {
			if entry.Content[j].Value == "permissionMode" {
				return entry.Content[j].Line
			}
		}

		return work.Content[i].Line
	}

	return workLine
}
