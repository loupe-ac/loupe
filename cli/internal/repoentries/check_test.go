package repoentries

import (
	"strings"
	"testing"
)

func TestCheckAcceptsAFileThatHoldsWork(t *testing.T) {
	for name, text := range map[string]string{
		"one entry":                  "work:\n  review:\n    prompt: x\n",
		"an empty work map":          "work: {}\n",
		"a null work":                "work:\n",
		"empty documents around it":  "---\n---\nwork: {}\n---\n",
		"a quoted merge key":         "work:\n  a:\n    params:\n      \"<<\": {pattern: x}\n",
		"the merge text as a value":  "work:\n  a: {prompt: \"<<\", description: '&x *x'}\n",
		"a file at the size limit":   "work: {}\n#" + strings.Repeat("x", MaxFileSize-len("work: {}\n#")),
		"a param named like the key": "work:\n  a:\n    params:\n      permissionMode: {pattern: x}\n",
	} {
		t.Run(name, func(t *testing.T) {
			if err := Check([]byte(text)); err != nil {
				t.Fatalf("Check: %v", err)
			}
		})
	}
}

func TestCheckRefusesAndNamesTheLine(t *testing.T) {
	for name, tc := range map[string]struct{ text, want string }{
		"experiments":                   {"work: {}\nexperiments: {}\n", `line 2: "experiments" is not a key`},
		"another key":                   {"# c\naccounts: {}\nwork: {}\n", `line 2: "accounts" is not a key`},
		"a top-level merge":             {"work: {}\n<<: {}\n", "line 2: a merge key"},
		"an anchor":                     {"work:\n  a: &a\n    prompt: x\n", "line 2: a YAML anchor"},
		"an alias":                      {"work:\n  a: &a\n    prompt: x\n  b: *a\n", "line 2: a YAML anchor"},
		"an anchor on a key":            {"work:\n  &k a:\n    prompt: x\n", "line 2: a YAML anchor"},
		"an anchor in a later document": {"work: {}\n---\n&x\n", "line 3: a YAML anchor"},
		"an inline merge":               {"work:\n  a:\n    <<: {prompt: x}\n", "line 3: a merge key"},
		"a tagged merge":                {"work:\n  a:\n    !!merge <<: {prompt: x}\n", "line 3: a merge key"},
		"permissionMode":                {"work:\n  a:\n    prompt: x\n    permissionMode: bypassPermissions\n", `line 4: work "a": permissionMode`},
		"an empty permissionMode":       {"work:\n  a: {prompt: x, permissionMode: ''}\n", `line 2: work "a": permissionMode`},
		"a second document":             {"work: {}\n---\nwork: {}\n", "line 3: a second YAML document"},
		"a list":                        {"- work\n", "line 1: the file is not a mapping"},
		"a work list":                   {"work:\n  - a\n", "line 1: work is not a mapping"},
		"an empty file":                 {"", "no work key"},
		"a comment alone":               {"# nothing\n", "no work key"},
		"an empty mapping":              {"{}\n", "no work key"},
		"a duplicate key":               {"work: {}\nwork: {}\n", "line 2"},
		"text that does not parse":      {"work: [\n", "line "},
		"text that is not UTF-8":        {"work: {}\n#\xff\n", "UTF-8"},
		"a file over the size limit":    {"work: {}\n#" + strings.Repeat("x", MaxFileSize), "larger than"},
		"a non-string key at the top":   {"work: {}\n1: x\n", `line 2: "1" is not a key`},
		"permissionMode among numbers":  {"work:\n  a: {1: x, permissionMode: auto}\n", `line 2: work "a": permissionMode`},
	} {
		t.Run(name, func(t *testing.T) {
			err := Check([]byte(tc.text))
			if err == nil || !strings.Contains(err.Error(), tc.want) {
				t.Fatalf("err = %v, want %q", err, tc.want)
			}
		})
	}
}

func TestDecodeRefusesAKeyThatTheTargetDoesNotDefine(t *testing.T) {
	var out struct {
		Work map[string]struct {
			Prompt string `yaml:"prompt"`
		} `yaml:"work"`
	}
	if _, err := Decode([]byte("---\n---\nwork:\n  a:\n    bogus: 1\n"), &out); err == nil || !strings.Contains(err.Error(), "line 5: field bogus") {
		t.Fatalf("err = %v", err)
	}
	root, err := Decode([]byte("---\n---\nwork:\n  a:\n    prompt: x\n"), &out)
	if err != nil || out.Work["a"].Prompt != "x" || root == nil || root.Content[0].Line != 3 {
		t.Fatalf("out = %+v, root = %+v, err = %v", out, root, err)
	}
}
