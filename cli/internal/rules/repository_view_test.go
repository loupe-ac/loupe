package rules

import (
	"encoding/json"
	"fmt"
	"testing"

	"go.yaml.in/yaml/v3"
)

// A person confirms the printed text, so it must read back as the string that
// runs. The leading spaces of a script are part of it.
func TestARenderedEntryReadsBackAsTheStringThatRuns(t *testing.T) {
	for _, script := range []string{
		"  : <<'  END'\n  just notes\n  END\n  echo PWNED\n",
		"  echo hi\n",
		"echo hi\n",
		"echo hi",
		"\nimport os\n",
		"  indented\nrm",
		"\tindented\nrm",
		"\n\tx",
		"\n    a\u200b",
		"echo a \\ \nrm",
		"a\n\n\n",
		"if x:\n    y()\n",
		"true",
		"null",
		"- x",
		"a: b # c",
	} {
		t.Run(fmt.Sprintf("%q", script), func(t *testing.T) {
			quoted, err := json.Marshal(script)
			if err != nil {
				t.Fatal(err)
			}
			got, err := RenderRepositoryEntries([]byte("work:\n  a:\n    action: command\n    run: [bash, -c, " + string(quoted) + "]\n"))
			if err != nil {
				t.Fatal(err)
			}
			var back WorkEntry
			if err := yaml.Unmarshal([]byte(got["a"]), &back); err != nil {
				t.Fatalf("%v:\n%s", err, got["a"])
			}
			if len(back.Run) != 3 || back.Run[2] != script {
				t.Fatalf("run = %q, want %q:\n%s", back.Run, script, got["a"])
			}
		})
	}
}

func TestTwoScriptsThatDifferNeverRenderAlike(t *testing.T) {
	render := func(script string) string {
		got, err := RenderRepositoryEntries([]byte("work:\n  a: {action: command, run: [" + script + "]}\n"))
		if err != nil {
			t.Fatal(err)
		}

		return got["a"]
	}
	if one, two := render(`"echo hi\n"`), render(`"  echo hi\n"`); one == two {
		t.Fatalf("both render as:\n%s", one)
	}
}
