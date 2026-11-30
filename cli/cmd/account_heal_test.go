package cmd

import (
	"context"
	"maps"
	"reflect"
	"slices"
	"testing"

	harn "github.com/loupe-ac/loupe/cli/internal/harness"
	"github.com/loupe-ac/loupe/cli/internal/rules"
)

func TestHealOnlyNeverTurnsOffAReadyPart(t *testing.T) {
	whole := harn.Problem{Reason: "login check timed out"}
	of := func(slug, reason string) harn.Problem { return harn.Problem{Project: slug, Reason: reason} }
	result := func(problems ...harn.Problem) []accountResult {
		return []accountResult{{name: "a", problems: problems}}
	}
	type failures = map[string]rules.Failure
	type projects = map[string]failures
	for _, tc := range []struct {
		name            string
		off             failures
		projectsOff     projects
		results         []accountResult
		wantOff         failures
		wantProjectsOff projects
	}{
		{
			name: "a whole failure that passes",
			off:  failures{"a": {Reason: "not logged in"}}, projectsOff: projects{"a": {"one": {Reason: "old"}}},
			results: result(), wantOff: failures{}, wantProjectsOff: projects{},
		},
		{
			name: "a whole failure that now fails some projects takes the new ones",
			off:  failures{"a": {Reason: "not logged in"}}, projectsOff: projects{"a": {"one": {Reason: "old"}}},
			results: result(of("two", "new")), wantOff: failures{}, wantProjectsOff: projects{"a": {"two": {Reason: "new"}}},
		},
		{
			name: "a whole failure that stays takes the new reason and keeps the projects",
			off:  failures{"a": {Reason: "not logged in"}}, projectsOff: projects{"a": {"one": {Reason: "old"}}},
			results: result(whole, of("two", "new")),
			wantOff: failures{"a": {Reason: "login check timed out"}}, wantProjectsOff: projects{"a": {"one": {Reason: "old"}}},
		},
		{
			name:    "a whole timeout that becomes a real fault with the same reason loses the mark",
			off:     failures{"a": {Reason: "r", Temporary: true}},
			results: result(harn.Problem{Reason: "r"}),
			wantOff: failures{"a": {Reason: "r"}}, wantProjectsOff: projects{},
		},
		{
			name:    "a real fault of the whole account that becomes a timeout takes the mark",
			off:     failures{"a": {Reason: "r"}},
			results: result(harn.Problem{Reason: "r", Temporary: true}),
			wantOff: failures{"a": {Reason: "r", Temporary: true}}, wantProjectsOff: projects{},
		},
		{
			name: "a project timeout that becomes a real fault with the same reason loses the mark",
			off:  failures{}, projectsOff: projects{"a": {"one": {Reason: "r", Temporary: true}}},
			results: result(of("one", "r")),
			wantOff: failures{}, wantProjectsOff: projects{"a": {"one": {Reason: "r"}}},
		},
		{
			name: "a real fault of a project that becomes a timeout takes the mark",
			off:  failures{}, projectsOff: projects{"a": {"one": {Reason: "r"}}},
			results: result(harn.Problem{Project: "one", Reason: "r", Temporary: true}),
			wantOff: failures{}, wantProjectsOff: projects{"a": {"one": {Reason: "r", Temporary: true}}},
		},
		{
			name: "a project failure keeps its state when the whole check fails",
			off:  failures{}, projectsOff: projects{"a": {"one": {Reason: "old"}}},
			results: result(whole, of("one", "new")), wantOff: failures{}, wantProjectsOff: projects{"a": {"one": {Reason: "old"}}},
		},
		{
			name: "a project failure heals, changes, and turns off no ready project",
			off:  failures{}, projectsOff: projects{"a": {"one": {Reason: "old"}, "two": {Reason: "old"}}},
			results: result(of("two", "new"), of("two", "more"), of("three", "new")),
			wantOff: failures{}, wantProjectsOff: projects{"a": {"two": {Reason: "new; more"}}},
		},
		{
			name: "the last failed project heals",
			off:  failures{}, projectsOff: projects{"a": {"one": {Reason: "old"}}},
			results: result(of("three", "new")), wantOff: failures{}, wantProjectsOff: projects{},
		},
		{
			name:    "a ready account stays ready",
			results: result(whole, of("one", "new")), wantOff: failures{}, wantProjectsOff: projects{},
		},
		{
			name: "an account with no result stays as it is",
			off:  failures{"b": {Reason: "not logged in"}}, projectsOff: projects{"c": {"one": {Reason: "old"}}},
			results: result(), wantOff: failures{"b": {Reason: "not logged in"}}, wantProjectsOff: projects{"c": {"one": {Reason: "old"}}},
		},
	} {
		t.Run(tc.name, func(t *testing.T) {
			off := maps.Clone(tc.off)
			var before projects
			if tc.projectsOff != nil {
				before = projects{}
				for k, v := range tc.projectsOff {
					before[k] = maps.Clone(v)
				}
			}

			gotOff, gotProjects := healOnly(tc.off, tc.projectsOff, tc.results)

			if !reflect.DeepEqual(gotOff, tc.wantOff) || !reflect.DeepEqual(gotProjects, tc.wantProjectsOff) {
				t.Fatalf("healOnly = %v, %v, want %v, %v", gotOff, gotProjects, tc.wantOff, tc.wantProjectsOff)
			}
			if !reflect.DeepEqual(tc.off, off) || !reflect.DeepEqual(tc.projectsOff, before) {
				t.Fatalf("healOnly changed its inputs: %v, %v", tc.off, tc.projectsOff)
			}
		})
	}
}

func TestCheckAccountsWithChecksOnlyTheNamedAccounts(t *testing.T) {
	loggedInClaude(t)
	set, _ := accountSet(t)
	checked := func(names []string) []string {
		var out []string
		for _, a := range checkAccountsWith(context.Background(), set, nil, names) {
			out = append(out, a.name)
		}

		return out
	}

	for _, tc := range []struct {
		names, want []string
	}{
		{nil, []string{"broken", "in", "out"}},
		{[]string{}, nil},
		{[]string{"out", "broken", "gone"}, []string{"broken", "out"}},
	} {
		if got := checked(tc.names); !slices.Equal(got, tc.want) {
			t.Errorf("checkAccountsWith(%q) checked %q, want %q", tc.names, got, tc.want)
		}
	}
}
