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
	"syscall"
	"time"
	"unicode/utf8"

	"github.com/loupe-ac/loupe/cli/internal/event"
	"github.com/loupe-ac/loupe/cli/internal/update"
)

// storeFolder holds one confirmed copy for each project, in the config folder.
const storeFolder = "repository-entries"

const (
	copySuffix = ".yaml"
	lockSuffix = ".lock"
)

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
	data, err := encode(r)
	if err != nil {
		return err
	}

	return locked(path, func() error { return writeCopy(path, data) })
}

func encode(r Record) ([]byte, error) {
	if err := r.check(); err != nil {
		return nil, fmt.Errorf("write the confirmed copy: %w", err)
	}
	data, err := json.MarshalIndent(r, "", "  ")
	if err != nil {
		return nil, fmt.Errorf("write the confirmed copy: %w", err)
	}

	return data, nil
}

func writeCopy(path string, data []byte) error {
	if err := update.ReplaceFile(path, data, 0o600, nil); err != nil {
		return fmt.Errorf("write the confirmed copy: %w", err)
	}

	return nil
}

func removeCopy(path string) error {
	if err := os.Remove(path); err != nil && !errors.Is(err, os.ErrNotExist) {
		return fmt.Errorf("remove the confirmed copy: %w", err)
	}

	return nil
}

// locked runs fn while no other writer of the copy at path runs, in this
// process or another. Each change of a copy goes through it, so a check that fn
// makes still holds at its write.
func locked(path string, fn func() error) error {
	folder := filepath.Dir(path)
	if err := os.MkdirAll(folder, 0o700); err != nil {
		return fmt.Errorf("lock the confirmed copy: %w", err)
	}
	if err := os.Chmod(folder, 0o700); err != nil {
		return fmt.Errorf("lock the confirmed copy: %w", err)
	}
	f, err := os.OpenFile(strings.TrimSuffix(path, copySuffix)+lockSuffix, os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return fmt.Errorf("lock the confirmed copy: %w", err)
	}
	defer f.Close()
	for {
		err = syscall.Flock(int(f.Fd()), syscall.LOCK_EX)
		if !errors.Is(err, syscall.EINTR) {
			break
		}
	}
	if err != nil {
		return fmt.Errorf("lock the confirmed copy: %w", err)
	}

	return fn()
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

// unchanged returns ErrChanged unless the file is still as s saved it.
func (s Saved) unchanged() error {
	now, err := saveFile(s.path)
	if err != nil {
		return err
	}
	if now.exists != s.exists || !bytes.Equal(now.data, s.data) {
		return ErrChanged
	}

	return nil
}

// Replace puts r in place of the copy, or removes the copy for a nil r, only
// while the file is still as s saved it. left is what this call put there,
// which no later writer can change.
func (s Saved) Replace(r *Record) (left Saved, err error) {
	left = Saved{path: s.path}
	if r != nil {
		if left.data, err = encode(*r); err != nil {
			return Saved{}, err
		}
		left.exists = true
	}
	if err := s.put(left); err != nil {
		return Saved{}, err
	}

	return left, nil
}

// Restore puts s back while the file is still as left saved it, so it never
// undoes the write of somebody else.
func (s Saved) Restore(left Saved) error {
	return left.put(s)
}

// put writes next while the file is still as s saved it.
func (s Saved) put(next Saved) error {
	return locked(s.path, func() error {
		if err := s.unchanged(); err != nil {
			return err
		}
		if !next.exists {
			return removeCopy(s.path)
		}

		return writeCopy(s.path, next.data)
	})
}

// Remove deletes the copy of a project. A project with none is no error.
func Remove(configDir, slug string) error {
	path, err := copyPath(configDir, slug)
	if err != nil {
		return err
	}

	return locked(path, func() error { return removeCopy(path) })
}
