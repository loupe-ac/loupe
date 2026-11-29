package api

import (
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// sentEntries sends one heartbeat with rows, and returns its repositoryEntries
// key as it went out.
func sentEntries(t *testing.T, rows []RepositoryEntryReport) (json.RawMessage, bool) {
	t.Helper()
	var body map[string]json.RawMessage
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		data, _ := io.ReadAll(r.Body)
		_ = json.Unmarshal(data, &body)
		w.WriteHeader(http.StatusNoContent)
	}))
	defer server.Close()
	if _, err := New(server.URL, "t", server.Client()).Heartbeat(context.Background(), "b", Heartbeat{RepositoryEntries: rows}); err != nil {
		t.Fatal(err)
	}
	raw, ok := body["repositoryEntries"]

	return raw, ok
}

func TestAHeartbeatSendsRepositoryEntriesOnlyWithAList(t *testing.T) {
	if raw, ok := sentEntries(t, nil); ok {
		t.Fatalf("a nil list sent %s", raw)
	}
	if raw, ok := sentEntries(t, []RepositoryEntryReport{}); !ok || string(raw) != "[]" {
		t.Fatalf("an empty list sent %s, %v", raw, ok)
	}
}

func TestARepositoryEntryRowHoldsEachKeyWithinItsLimits(t *testing.T) {
	raw, _ := sentEntries(t, []RepositoryEntryReport{{ProjectID: "p", State: "none"}})
	if want := `[{"projectId":"p","state":"none","branch":"","confirmedBlob":"","pendingBlob":"","diff":"","diffTruncated":false}]`; string(raw) != want {
		t.Fatalf("sent %s", raw)
	}

	rows := make([]RepositoryEntryReport, MaxRepositoryEntries+1)
	rows[0] = RepositoryEntryReport{Branch: strings.Repeat("é", 300), ConfirmedBlob: strings.Repeat("a", 70), PendingBlob: strings.Repeat("b", 70)}
	raw, _ = sentEntries(t, rows)
	var sent []RepositoryEntryReport
	if err := json.Unmarshal(raw, &sent); err != nil {
		t.Fatal(err)
	}
	if len(sent) != 500 || sent[0].Branch != strings.Repeat("é", 255) || len(sent[0].ConfirmedBlob) != 64 || len(sent[0].PendingBlob) != 64 {
		t.Fatalf("sent %d rows, first %+v", len(sent), sent[0])
	}
}
