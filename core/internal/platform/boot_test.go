package platform

import (
	"context"
	"strings"
	"testing"
	"time"

	"github.com/veltiq/core/internal/store"
)

// A configured database is authoritative: when it is unreachable the core must
// report an error (so the container restarts) instead of degrading to an empty
// file state, which used to drop the license on a boot race with Postgres.
func TestNewFailsWhenConfiguredDatabaseIsUnreachable(t *testing.T) {
	started := time.Now()

	_, err := New(context.Background(), Config{
		StateDir:              t.TempDir(),
		AppKey:                "base64:test-app-key",
		DatabaseURL:           "postgres://postgres:secret@127.0.0.1:1/veltiq?sslmode=disable",
		DatabaseRetryFor:      150 * time.Millisecond,
		DatabaseRetryInterval: 30 * time.Millisecond,
	})

	if err == nil {
		t.Fatal("expected an error when the configured database is unreachable")
	}

	if !strings.Contains(err.Error(), "refusing to fall back") {
		t.Fatalf("unexpected error text: %v", err)
	}

	// The retry window is honoured but bounded.
	if elapsed := time.Since(started); elapsed > 5*time.Second {
		t.Fatalf("startup took %s, the retry window should be bounded", elapsed)
	}
}

// Without a database the file store stays the primary store (bare metal).
func TestNewUsesFileStoreWithoutDatabase(t *testing.T) {
	dir := t.TempDir()

	service, err := New(context.Background(), Config{
		StateDir: dir,
		AppKey:   "base64:test-app-key",
	})
	if err != nil {
		t.Fatalf("new service: %v", err)
	}

	service.mu.RLock()
	mirror := service.mirror
	service.mu.RUnlock()

	if mirror != nil {
		t.Fatal("no mirror is expected when the file store is the primary store")
	}
}

// While Postgres is primary, every persist must also refresh the file mirror so
// a manual fallback still finds the license.
func TestPersistMirrorsStateToFileStore(t *testing.T) {
	dir := t.TempDir()

	mirror, err := store.NewFileStore(dir)
	if err != nil {
		t.Fatalf("file store: %v", err)
	}

	primary := &memoryStore{}
	service := &Service{
		store:  primary,
		mirror: mirror,
		state: store.State{
			LicenseRaw: `{"payload":"payload","sig":"sig"}`,
			Extensions: map[string]store.Extension{},
		},
	}

	if err := service.persist(); err != nil {
		t.Fatalf("persist: %v", err)
	}

	if primary.saved.LicenseRaw == "" {
		t.Fatal("primary store did not receive the state")
	}

	loaded, err := mirror.Load()
	if err != nil {
		t.Fatalf("mirror load: %v", err)
	}

	if loaded.LicenseRaw != service.state.LicenseRaw {
		t.Fatalf("mirror license = %q, want %q", loaded.LicenseRaw, service.state.LicenseRaw)
	}
}

// memoryStore is a Store that keeps the last snapshot in memory.
type memoryStore struct {
	saved store.State
}

func (m *memoryStore) Load() (store.State, error) { return m.saved, nil }

func (m *memoryStore) Save(state store.State) error {
	m.saved = state

	return nil
}

func (m *memoryStore) AppendAudit(store.Audit) error { return nil }

func (m *memoryStore) Close() error { return nil }
