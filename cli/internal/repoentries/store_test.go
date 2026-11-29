package repoentries

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"testing"
	"time"
)

func record() Record {
	return Record{
		// Each of these bytes must survive the round trip.
		Text:        "\twork:\r\n  a:\n    prompt: |\n      é <&>  \n\n\n",
		BlobID:      "3b18e512dba79e4c8300dd08aeb37f8e728b8dad",
		OriginURL:   "git@github.com:acme/app.git",
		Branch:      "main",
		ConfirmedAt: time.Date(2026, 3, 4, 5, 6, 7, 0, time.UTC),
		Via:         ViaTerminal,
	}
}

func mode(t *testing.T, path string) os.FileMode {
	t.Helper()
	info, err := os.Stat(path)
	if err != nil {
		t.Fatal(err)
	}

	return info.Mode().Perm()
}

func TestWriteKeepsTheCopyPrivateAndReadGivesItBack(t *testing.T) {
	dir := t.TempDir()
	// A folder and a file that others can read lose that right.
	if err := os.Mkdir(Dir(dir), 0o755); err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(Dir(dir), "my-app.yaml")
	if err := os.WriteFile(path, []byte("old"), 0o644); err != nil {
		t.Fatal(err)
	}

	if err := Write(dir, "my-app", record()); err != nil {
		t.Fatal(err)
	}
	if got := mode(t, path); got != 0o600 {
		t.Fatalf("file mode = %o", got)
	}
	if got := mode(t, Dir(dir)); got != 0o700 {
		t.Fatalf("folder mode = %o", got)
	}
	got, err := Read(dir, "my-app")
	if err != nil || got != record() {
		t.Fatalf("Read = %+v, %v", got, err)
	}
}

func TestWriteMakesTheFolders(t *testing.T) {
	dir := filepath.Join(t.TempDir(), "loupe")
	if err := Write(dir, "app", record()); err != nil {
		t.Fatal(err)
	}
	if got := mode(t, Dir(dir)); got != 0o700 {
		t.Fatalf("folder mode = %o", got)
	}
}

func TestASlugThatIsNoSlugNamesNoFile(t *testing.T) {
	dir := t.TempDir()
	for _, slug := range []string{"", ".", "..", "../evil", "a/b", "A", "a.yaml"} {
		if err := Write(dir, slug, record()); err == nil {
			t.Errorf("Write(%q) passed", slug)
		}
		if _, err := Read(dir, slug); err == nil || errors.Is(err, os.ErrNotExist) {
			t.Errorf("Read(%q) = %v", slug, err)
		}
		if err := Remove(dir, slug); err == nil {
			t.Errorf("Remove(%q) passed", slug)
		}
	}
}

func TestWriteRefusesARecordThatCannotBeReadBack(t *testing.T) {
	for name, change := range map[string]func(*Record){
		"no text":            func(r *Record) { r.Text = "" },
		"text not UTF-8":     func(r *Record) { r.Text = "\xff" },
		"no blob id":         func(r *Record) { r.BlobID = "" },
		"no time":            func(r *Record) { r.ConfirmedAt = time.Time{} },
		"an unknown path":    func(r *Record) { r.Via = "email" },
		"no confirming path": func(r *Record) { r.Via = "" },
	} {
		t.Run(name, func(t *testing.T) {
			dir := t.TempDir()
			r := record()
			change(&r)
			if err := Write(dir, "app", r); err == nil {
				t.Fatal("Write passed")
			}
			if _, err := Read(dir, "app"); !errors.Is(err, os.ErrNotExist) {
				t.Fatalf("Read = %v", err)
			}
		})
	}
}

func TestAMissingCopyAndAMissingFolderAreNoCopy(t *testing.T) {
	dir := t.TempDir()
	if _, err := Read(dir, "app"); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("Read = %v", err)
	}
	if got, err := ReadAll(dir); err != nil || len(got) != 0 {
		t.Fatalf("ReadAll = %v, %v", got, err)
	}
	if err := Remove(dir, "app"); err != nil {
		t.Fatalf("Remove = %v", err)
	}
}

func TestReadAllGivesABadCopyAsTheProblemOfItsProject(t *testing.T) {
	dir := t.TempDir()
	if err := Write(dir, "good", record()); err != nil {
		t.Fatal(err)
	}
	for name, body := range map[string]string{"garbled.yaml": "{", "hollow.yaml": "{}", "notes.txt": "x", "Bad_Name.yaml": "x", ".good.yaml-123": "x"} {
		if err := os.WriteFile(filepath.Join(Dir(dir), name), []byte(body), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.Mkdir(filepath.Join(Dir(dir), "folder.yaml"), 0o700); err != nil {
		t.Fatal(err)
	}

	got, err := ReadAll(dir)
	if err != nil {
		t.Fatal(err)
	}
	var slugs []string
	for slug, c := range got {
		slugs = append(slugs, slug)
		if (c.Err == nil) != (slug == "good") {
			t.Errorf("%s: err = %v", slug, c.Err)
		}
	}
	slices.Sort(slugs)
	if want := []string{"folder", "garbled", "good", "hollow"}; !slices.Equal(slugs, want) {
		t.Fatalf("slugs = %v, want %v", slugs, want)
	}
	if got["good"].Record != record() {
		t.Fatalf("good = %+v", got["good"].Record)
	}
}

func TestRemoveDeletesTheCopy(t *testing.T) {
	dir := t.TempDir()
	if err := Write(dir, "app", record()); err != nil {
		t.Fatal(err)
	}
	if err := Remove(dir, "app"); err != nil {
		t.Fatal(err)
	}
	if _, err := Read(dir, "app"); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("Read = %v", err)
	}
}

func TestReplaceWritesOnlyOverTheFileThatItSaved(t *testing.T) {
	mine, theirs := record(), record()
	mine.BlobID, theirs.BlobID = "mine", "theirs"
	for name, next := range map[string]*Record{"a write": &mine, "a removal": nil} {
		t.Run(name, func(t *testing.T) {
			dir := t.TempDir()
			before, err := Save(dir, "app")
			if err != nil {
				t.Fatal(err)
			}
			if err := Write(dir, "app", theirs); err != nil {
				t.Fatal(err)
			}

			if _, err := before.Replace(next); !errors.Is(err, ErrChanged) {
				t.Fatalf("err = %v", err)
			}
			if got, err := Read(dir, "app"); err != nil || got.BlobID != "theirs" {
				t.Fatalf("record = %+v, %v", got, err)
			}
		})
	}
}

func TestARestoreAfterReplaceKeepsALaterWrite(t *testing.T) {
	dir := t.TempDir()
	before, err := Save(dir, "app")
	if err != nil {
		t.Fatal(err)
	}
	mine, theirs := record(), record()
	mine.BlobID, theirs.BlobID = "mine", "theirs"
	left, err := before.Replace(&mine)
	if err != nil {
		t.Fatal(err)
	}
	if err := Write(dir, "app", theirs); err != nil {
		t.Fatal(err)
	}

	if err := before.Restore(left); !errors.Is(err, ErrChanged) {
		t.Fatalf("err = %v", err)
	}
	if got, err := Read(dir, "app"); err != nil || got.BlobID != "theirs" {
		t.Fatalf("record = %+v, %v", got, err)
	}
}

func TestEachWriterWaitsForTheLockOfTheCopy(t *testing.T) {
	dir := t.TempDir()
	path, err := copyPath(dir, "app")
	if err != nil {
		t.Fatal(err)
	}
	before, err := Save(dir, "app")
	if err != nil {
		t.Fatal(err)
	}
	r := record()
	for name, write := range map[string]func() error{
		"Write":   func() error { return Write(dir, "app", r) },
		"Remove":  func() error { return Remove(dir, "app") },
		"Replace": func() error { _, err := before.Replace(nil); return err },
		"Restore": func() error { return before.Restore(before) },
	} {
		t.Run(name, func(t *testing.T) {
			done := make(chan error, 1)
			err := locked(path, func() error {
				go func() { done <- write() }()
				select {
				case err := <-done:
					return fmt.Errorf("it did not wait: %v", err)
				case <-time.After(100 * time.Millisecond):
					return nil
				}
			})
			if err != nil {
				t.Fatal(err)
			}
			if err := <-done; err != nil && !errors.Is(err, ErrChanged) {
				t.Fatal(err)
			}
		})
	}
}
