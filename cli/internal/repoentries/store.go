package repoentries

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"time"
	"unicode/utf8"

	"github.com/loupe-ac/loupe/cli/internal/event"
	"github.com/loupe-ac/loupe/cli/internal/update"
)

// storeFolder holds one confirmed copy for each project, in the config folder.
const storeFolder = "repository-entries"

const copySuffix = ".yaml"

// Via is the path by which the owner confirmed a copy.
type Via string

const (
	ViaInit     Via = "init"
	ViaTerminal Via = "terminal"
	ViaInbox    Via = "inbox"
)

// Record is one confirmed copy. The file holds it as JSON, which is also YAML,
// because JSON gives each byte of Text back as it was.
type Record struct {
	Text        string    `json:"text"`
	BlobID      string    `json:"blobId"`
	OriginURL   string    `json:"originUrl"`
	Branch      string    `json:"branch"`
	ConfirmedAt time.Time `json:"confirmedAt"`
	Via         Via       `json:"path"`
}

func (r Record) check() error {
	switch {
	case r.Text == "":
		return errors.New("it holds no text")
	case !utf8.ValidString(r.Text):
		return errors.New("its text is not UTF-8")
	case r.BlobID == "":
		return errors.New("it names no blob id")
	case r.ConfirmedAt.IsZero():
		return errors.New("it names no time of confirmation")
	case !slices.Contains([]Via{ViaInit, ViaTerminal, ViaInbox}, r.Via):
		return fmt.Errorf("its path %q is not %s, %s or %s", r.Via, ViaInit, ViaTerminal, ViaInbox)
	}

	return nil
}

// Copy is the stored copy of one project, or why it cannot be read.
type Copy struct {
	Record Record
	Err    error
}

// Dir is the folder of the confirmed copies in the config folder.
func Dir(configDir string) string {
	return filepath.Join(configDir, storeFolder)
}

// copyPath is the file of the copy of a project. It refuses a slug that could
// name another file.
func copyPath(configDir, slug string) (string, error) {
	if !event.SlugPattern.MatchString(slug) {
		return "", fmt.Errorf("%q is not a project slug", slug)
	}

	return filepath.Join(Dir(configDir), slug+copySuffix), nil
}

// Read gives the copy of one project. The error matches os.ErrNotExist when the
// project has none.
func Read(configDir, slug string) (Record, error) {
	path, err := copyPath(configDir, slug)
	if err != nil {
		return Record{}, err
	}
	data, err := os.ReadFile(path)
	if err != nil {
		return Record{}, fmt.Errorf("read the confirmed copy: %w", err)
	}
	var r Record
	if err := json.Unmarshal(data, &r); err != nil {
		return Record{}, fmt.Errorf("decode the confirmed copy %s: %w", path, err)
	}
	if err := r.check(); err != nil {
		return Record{}, fmt.Errorf("the confirmed copy %s is not complete: %w", path, err)
	}

	return r, nil
}

// ReadAll gives the copy of each project that has one, by slug. A missing
// folder holds none. A copy that cannot be read carries its own error.
func ReadAll(configDir string) (map[string]Copy, error) {
	files, err := os.ReadDir(Dir(configDir))
	if errors.Is(err, os.ErrNotExist) {
		return map[string]Copy{}, nil
	}
	if err != nil {
		return nil, fmt.Errorf("list the confirmed copies: %w", err)
	}
	out := map[string]Copy{}
	for _, file := range files {
		slug, ok := strings.CutSuffix(file.Name(), copySuffix)
		if !ok || !event.SlugPattern.MatchString(slug) {
			continue
		}
		r, err := Read(configDir, slug)
		out[slug] = Copy{Record: r, Err: err}
	}

	return out, nil
}

// Write puts the copy of a project in place in one step, for the owner alone to
// read.
func Write(configDir, slug string, r Record) error {
	path, err := copyPath(configDir, slug)
	if err != nil {
		return err
	}
	if err := r.check(); err != nil {
		return fmt.Errorf("write the confirmed copy: %w", err)
	}
	data, err := json.MarshalIndent(r, "", "  ")
	if err != nil {
		return fmt.Errorf("write the confirmed copy: %w", err)
	}
	folder := Dir(configDir)
	if err := os.MkdirAll(folder, 0o700); err != nil {
		return fmt.Errorf("write the confirmed copy: %w", err)
	}
	if err := os.Chmod(folder, 0o700); err != nil {
		return fmt.Errorf("write the confirmed copy: %w", err)
	}
	if err := update.ReplaceFile(path, data, 0o600, nil); err != nil {
		return fmt.Errorf("write the confirmed copy: %w", err)
	}

	return nil
}

// ErrChanged marks a stored file that another writer replaced.
var ErrChanged = errors.New("the confirmed copy changed meanwhile")

// Saved is the stored file of one project, byte for byte, also when Read
// refuses it. The zero data of a project with no file differs from an empty one.
type Saved struct {
	path   string
	data   []byte
	exists bool
}

// Save reads the stored file of a project as it is.
func Save(configDir, slug string) (Saved, error) {
	path, err := copyPath(configDir, slug)
	if err != nil {
		return Saved{}, err
	}

	return saveFile(path)
}

func saveFile(path string) (Saved, error) {
	data, err := os.ReadFile(path)
	if errors.Is(err, os.ErrNotExist) {
		return Saved{path: path}, nil
	}
	if err != nil {
		return Saved{}, fmt.Errorf("save the confirmed copy: %w", err)
	}

	return Saved{path: path, data: data, exists: true}, nil
}

// Restore puts s back while the file is still as left saved it, so it never
// undoes the write of somebody else.
func (s Saved) Restore(left Saved) error {
	unchanged := func() error {
		now, err := saveFile(s.path)
		if err != nil {
			return err
		}
		if now.exists != left.exists || !bytes.Equal(now.data, left.data) {
			return ErrChanged
		}

		return nil
	}
	if !s.exists {
		if err := unchanged(); err != nil {
			return err
		}
		if err := os.Remove(s.path); err != nil && !errors.Is(err, os.ErrNotExist) {
			return fmt.Errorf("restore the confirmed copy: %w", err)
		}

		return nil
	}
	if err := update.ReplaceFile(s.path, s.data, 0o600, unchanged); err != nil {
		return fmt.Errorf("restore the confirmed copy: %w", err)
	}

	return nil
}

// Remove deletes the copy of a project. A project with none is no error.
func Remove(configDir, slug string) error {
	path, err := copyPath(configDir, slug)
	if err != nil {
		return err
	}
	if err := os.Remove(path); err != nil && !errors.Is(err, os.ErrNotExist) {
		return fmt.Errorf("remove the confirmed copy: %w", err)
	}

	return nil
}
