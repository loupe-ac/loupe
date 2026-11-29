package cmd

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
	"unicode/utf8"

	"github.com/loupe-ac/loupe/cli/internal/api"
	"github.com/loupe-ac/loupe/cli/internal/config"
	"github.com/loupe-ac/loupe/cli/internal/event"
	"github.com/loupe-ac/loupe/cli/internal/repoentries"
	"github.com/loupe-ac/loupe/cli/internal/rules"
)

func parseWork(payload string) (api.WorkRequest, error) {
	return event.ParseWorkRequest([]byte(payload))
}

// kindsFile lists n worker entries, named prefix and a number.
func kindsFile(prefix string, n int) string {
	var b strings.Builder
	b.WriteString("work:\n")
	for i := range n {
		fmt.Fprintf(&b, "  %s%d: {prompt: x}\n", prefix, i)
	}

	return b.String()
}

func storeEntries(t *testing.T, slug, text string) {
	t.Helper()
	dir, err := config.Dir()
	if err != nil {
		t.Fatal(err)
	}
	record := repoentries.Record{Text: text, BlobID: "abc", ConfirmedAt: time.Now(), Via: repoentries.ViaTerminal}
	if err := repoentries.Write(dir, slug, record); err != nil {
		t.Fatal(err)
	}
}

func oneRow(t *testing.T, set *rules.Set) api.RepositoryEntryReport {
	t.Helper()
	rows := repositoryEntryReports(context.Background(), set, "")
	if len(rows) != 1 {
		t.Fatalf("rows = %+v", rows)
	}

	return rows[0]
}

func TestTheHeartbeatRowOfARepositoryFileFollowsItsState(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "")
	b := newInboxBridge(t, r, true)
	set := b.router.rules

	want := api.RepositoryEntryReport{ProjectID: testProject, State: "none", Branch: "main"}
	if got := oneRow(t, set()); got != want {
		t.Fatalf("row = %+v", got)
	}

	r.commit(t, repoBuild)
	r.fetch(t)
	got := oneRow(t, set())
	if got.State != "pending" || got.Branch != "main" || got.ConfirmedBlob != "" || got.PendingBlob != r.blob(t) || got.DiffTruncated {
		t.Fatalf("row = %+v", got)
	}
	wantOutput(t, got.Diff, "blob "+r.blob(t), "build (added)", "+ action: command", "Summary for loupe:")

	confirmed := r.blob(t)
	b.ask(1, confirmed)
	want = api.RepositoryEntryReport{ProjectID: testProject, State: "confirmed", Branch: "main", ConfirmedBlob: confirmed}
	if got := oneRow(t, set()); got != want {
		t.Fatalf("row = %+v", got)
	}

	r.remove(t)
	r.fetch(t)
	got = oneRow(t, set())
	if got.State != "pending" || got.PendingBlob != "" || got.ConfirmedBlob != confirmed || got.DiffTruncated {
		t.Fatalf("row = %+v", got)
	}
	wantOutput(t, got.Diff, "holds no .loupe/bridge.yaml", "build (removed)")

	loseRef := filepath.Join(r.dir, ".git")
	if err := os.Rename(loseRef, loseRef+".gone"); err != nil {
		t.Fatal(err)
	}
	got = oneRow(t, set())
	if got.State != "unreadable" || got.Diff != "" || got.PendingBlob != "" {
		t.Fatalf("row = %+v", got)
	}
}

// The server closes the item of a change that no longer waits, so a copy that
// fails its check must not hide one.
func TestTheHeartbeatSendsPendingForAnInvalidCopyWithAChange(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, repoBuild)
	storeEntries(t, "loupe", "work:\n  triage: {prompt: y, account: nobody}\n")
	b := newInboxBridge(t, r, true)

	if got := oneRow(t, b.router.rules()); got.State != "pending" || got.PendingBlob != r.blob(t) || got.Diff == "" {
		t.Fatalf("row = %+v", got)
	}
}

func TestTheHeartbeatSaysWhyAChangeCannotShow(t *testing.T) {
	for name, tc := range map[string]struct {
		commit func(t *testing.T, r entriesRepo)
		want   string
	}{
		"a file that does not parse": {func(t *testing.T, r entriesRepo) { r.commit(t, "work: [\n") }, "yaml"},
		"a file too large": {func(t *testing.T, r entriesRepo) {
			r.commit(t, "work: {}\n#"+strings.Repeat("x", repoentries.MaxFileSize)+"\n")
		}, "larger than"},
		"a link": {func(t *testing.T, r entriesRepo) {
			link := filepath.Join(r.origin, filepath.FromSlash(repoentries.FilePath))
			if err := os.MkdirAll(filepath.Dir(link), 0o700); err != nil {
				t.Fatal(err)
			}
			if err := os.Symlink("../other.yaml", link); err != nil {
				t.Fatal(err)
			}
			runGit(t, r.origin, "add", repoentries.FilePath)
			runGit(t, r.origin, "commit", "-m", "link")
		}, "not a regular file"},
	} {
		t.Run(name, func(t *testing.T) {
			shortConfigHome(t)
			r := newEntriesRepo(t, "")
			tc.commit(t, r)
			r.fetch(t)
			b := newInboxBridge(t, r, true)

			got := oneRow(t, b.router.rules())
			if got.State != "pending" || got.PendingBlob == "" || !got.DiffTruncated {
				t.Fatalf("row = %+v", got)
			}
			wantOutput(t, got.Diff, tc.want)
		})
	}
}

// The diff is what a person reads before a click, so no rune of it can hide or
// reorder text, and no key can start a line of its own.
func TestTheHeartbeatDiffEscapesWhatAPersonCannotSee(t *testing.T) {
	shortConfigHome(t)
	hidden := []rune{0x202e, 0x2066, 0x200b, 0xfeff, 0x00a0, 0x2028, 0x001b}
	r := newEntriesRepo(t, "work:\n  build: {action: command, run: [make, \"a\\u202E\\u2066\\u200B\\uFEFF\\u00A0\\u2028\\eb\"]}\n"+
		"  \"z\\n  run: [safe]\": {prompt: x}\n")
	b := newInboxBridge(t, r, true)

	got := oneRow(t, b.router.rules())

	for _, c := range hidden {
		if strings.ContainsRune(got.Diff, c) {
			t.Errorf("the diff holds U+%04X:\n%q", c, got.Diff)
		}
	}
	if strings.Contains(got.Diff, "\n  run: [safe]") {
		t.Fatalf("a key starts a line:\n%s", got.Diff)
	}
	wantOutput(t, got.Diff, `\u202e`, `z\n  run: [safe] (added)`)
}

func TestCutDiffCutsAtALineAndElseAtARune(t *testing.T) {
	line := strings.Repeat("a", 99) + "\n"
	for name, tc := range map[string]struct {
		in, want string
		cut      bool
	}{
		"short":          {"abc\n", "abc\n", false},
		"at the limit":   {strings.Repeat("a", maxDiffBytes), strings.Repeat("a", maxDiffBytes), false},
		"lines":          {strings.Repeat(line, 200), strings.Repeat(line, maxDiffBytes/100), true},
		"one long line":  {strings.Repeat("a", maxDiffBytes+1), strings.Repeat("a", maxDiffBytes), true},
		"a split rune":   {"a" + strings.Repeat("é", maxDiffBytes), "a" + strings.Repeat("é", (maxDiffBytes-1)/2), true},
		"a newline last": {strings.Repeat("a", maxDiffBytes-1) + "\nmore", strings.Repeat("a", maxDiffBytes-1) + "\n", true},
	} {
		got, cut := cutDiff(tc.in)
		if got != tc.want || cut != tc.cut || !utf8.ValidString(got) || len(got) > maxDiffBytes {
			t.Errorf("%s: %d bytes, cut %v", name, len(got), cut)
		}
	}
}

// Loupe refuses a whole heartbeat past its body limit, so the diffs of many
// projects share one budget.
func TestTheHeartbeatDiffsStayWithinOneBudget(t *testing.T) {
	rows := make([]api.RepositoryEntryReport, 100)
	for i := range rows {
		rows[i] = api.RepositoryEntryReport{State: "pending", Diff: strings.Repeat("<", maxDiffBytes)}
	}

	boundDiffs(rows, func(int) string { return "run the command" })

	body, err := json.Marshal(rows)
	if err != nil {
		t.Fatal(err)
	}
	if len(body) > 600<<10 {
		t.Fatalf("the rows take %d bytes", len(body))
	}
	if first, last := rows[0], rows[99]; first.DiffTruncated || last.Diff != "run the command" || !last.DiffTruncated {
		t.Fatalf("first = %v, last = %+v", first.DiffTruncated, last)
	}
}

func TestTheHeartbeatSendsNoRepositoryRowsWithNoConfigFolder(t *testing.T) {
	shortConfigHome(t)
	b := newInboxBridge(t, newEntriesRepo(t, ""), true)
	set := b.router.rules()
	t.Setenv("XDG_CONFIG_HOME", "")
	t.Setenv("HOME", "")

	if rows := repositoryEntryReports(context.Background(), set, ""); rows != nil {
		t.Fatalf("rows = %+v", rows)
	}
}

// A partial clone lacks the blob of a new file, and the heartbeat fetches
// nothing.
func TestAFetchBringsTheBlobThatTheHeartbeatShows(t *testing.T) {
	shortConfigHome(t)
	r := newEntriesRepo(t, "")
	runGit(t, r.origin, "config", "uploadpack.allowFilter", "true")
	dir := filepath.Join(t.TempDir(), "blobless")
	runGit(t, r.origin, "clone", "--filter=blob:none", "file://"+r.origin, dir)
	r.dir = dir
	r.commit(t, repoBuild)
	_, w, set := watchOf(t, r)
	if err := set.Check(context.Background(), boardColumns{}); err != nil {
		t.Fatal(err)
	}

	fetchNow(w, set)

	rows := repositoryEntryReports(context.Background(), set, "")
	if len(rows) != 1 || rows[0].DiffTruncated {
		t.Fatalf("rows = %+v", rows)
	}
	wantOutput(t, rows[0].Diff, "build (added)")
}
