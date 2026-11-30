package claude

import "strings"

// IsLoginFailure reports whether a line of text is the message Claude Code
// ends with when only a person who logs in can mend the login. Another auth
// failure names no login command, so it keeps the retries of a failed run.
func IsLoginFailure(text string) bool {
	for line := range strings.SplitSeq(text, "\n") {
		line = strings.TrimSpace(line)
		if strings.HasPrefix(line, "Failed to authenticate:") && strings.Contains(line, "claude auth login") {
			return true
		}
	}

	return false
}
