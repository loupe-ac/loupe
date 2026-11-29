package cmd

import (
	"fmt"
	"strings"
	"unicode/utf8"

	"github.com/loupe-ac/loupe/cli/internal/rules"
)

// printable escapes each hidden rune, except newline and tab. Text from a
// repository or from origin can hold terminal escapes and bidi controls, which
// change what a person reads.
func printable(text string) string {
	var b strings.Builder
	for i := 0; i < len(text); {
		r, size := utf8.DecodeRuneInString(text[i:])
		switch {
		case r == utf8.RuneError && size == 1:
			fmt.Fprintf(&b, `\x%02x`, text[i])
		case r == '\n' || r == '\t' || !rules.Hidden(r):
			b.WriteRune(r)
		default:
			b.WriteString(rules.EscapeRune(r))
		}
		i += size
	}

	return b.String()
}

// escapedLine is printable text on one line.
func escapedLine(text string) string {
	return printable(strings.ReplaceAll(strings.TrimSpace(text), "\n", "; "))
}
