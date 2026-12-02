package platform

import (
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"encoding/base64"
	"testing"
	"time"

	"github.com/veltiq/core/internal/license"
	"github.com/veltiq/core/internal/store"
)

func newServiceAt(t *testing.T, dir string) *Service {
	t.Helper()

	service, err := New(context.Background(), Config{
		StateDir:         dir,
		ClusterID:        "test-cluster",
		AppKey:           "base64:test-app-key",
		AllowGrandfather: false,
	})
	if err != nil {
		t.Fatalf("new service: %v", err)
	}

	return service
}

func installIDAt(t *testing.T, dir string) string {
	t.Helper()

	fileStore, err := store.NewFileStore(dir)
	if err != nil {
		t.Fatalf("file store: %v", err)
	}

	state, err := fileStore.Load()
	if err != nil {
		t.Fatalf("load state: %v", err)
	}

	if state.Meta.InstallID == "" {
		t.Fatal("expected the installation id to be persisted")
	}

	return state.Meta.InstallID
}

// A container recreation hands the core a new hostname; the fingerprint (and so
// the license) must survive it.
func TestInstallationIDAndFingerprintSurviveRestart(t *testing.T) {
	dir := t.TempDir()

	first := newServiceAt(t, dir)
	id := installIDAt(t, dir)

	if first.Fingerprint() != license.Fingerprint(id) {
		t.Fatalf("fingerprint %s must derive from the installation id", first.Fingerprint())
	}

	// Second boot of the "same installation" (new container, same volume).
	second := newServiceAt(t, dir)

	if second.Fingerprint() != first.Fingerprint() {
		t.Fatalf("fingerprint changed across restart: %s -> %s", first.Fingerprint(), second.Fingerprint())
	}

	if installIDAt(t, dir) != id {
		t.Fatal("the installation id must not be regenerated")
	}
}

// The host based value is still accepted: an upgrade must not unsign an
// installation that was licensed before the installation id existed.
func TestLicenseBoundToLegacyFingerprintStaysValid(t *testing.T) {
	publicKey, privateKey, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		t.Fatalf("key: %v", err)
	}

	service := newServiceAt(t, t.TempDir())
	service.vendorKey = publicKey

	// Reproduce the historical formula (cluster + app key + host identity).
	legacy := fingerprint(Config{ClusterID: "test-cluster", AppKey: "base64:test-app-key"})
	if legacy == service.Fingerprint() {
		t.Fatal("precondition: the legacy value must differ from the stable one")
	}

	sealed, err := license.Seal(license.License{
		Lic:       "L-LEGACY",
		Customer:  "ACME",
		Edition:   "business",
		Features:  []string{"crm"},
		NotBefore: time.Now().Add(-time.Hour).Format(time.RFC3339),
		ExpiresAt: time.Now().Add(24 * time.Hour).Format(time.RFC3339),
		Servers:   []string{legacy},
		Nonce:     "nonce-legacy",
	}, privateKey)
	if err != nil {
		t.Fatalf("seal: %v", err)
	}

	if _, err := service.Activate(sealed); err != nil {
		t.Fatalf("activate: %v", err)
	}

	status := service.Status()
	if status.State != license.StateValid || status.Access != license.AccessFull {
		t.Fatalf("expected the legacy license to stay valid, got %+v", status)
	}

	// The licence server must keep seeing the identity it knows.
	if service.Fingerprint() != legacy {
		t.Fatalf("expected the reported fingerprint to be the licensed one, got %s", service.Fingerprint())
	}
}

func TestLicenseBoundToInstallationFingerprintIsValid(t *testing.T) {
	publicKey, privateKey, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		t.Fatalf("key: %v", err)
	}

	service := newServiceAt(t, t.TempDir())
	service.vendorKey = publicKey

	sealed, err := license.Seal(license.License{
		Lic:       "L-STABLE",
		Customer:  "ACME",
		Edition:   "business",
		NotBefore: time.Now().Add(-time.Hour).Format(time.RFC3339),
		ExpiresAt: time.Now().Add(24 * time.Hour).Format(time.RFC3339),
		Servers:   []string{service.Fingerprint()},
		Nonce:     "nonce-stable",
	}, privateKey)
	if err != nil {
		t.Fatalf("seal: %v", err)
	}

	if _, err := service.Activate(sealed); err != nil {
		t.Fatalf("activate: %v", err)
	}

	if status := service.Status(); status.State != license.StateValid {
		t.Fatalf("expected valid, got %+v", status)
	}
}

// CORE_INSTALL_ID lets an operator restore an installation on a new volume (or
// after migrating the server) without requesting a new license.
func TestInstallIDOverrideWins(t *testing.T) {
	service, err := New(context.Background(), Config{
		StateDir:        t.TempDir(),
		InstallID:       "restored-installation-id",
		ClusterID:       "test-cluster",
		AppKey:          "base64:test-app-key",
		PublicKeyBase64: base64.StdEncoding.EncodeToString([]byte("01234567890123456789012345678901")),
	})
	if err != nil {
		t.Fatalf("new service: %v", err)
	}

	if service.Fingerprint() != installationFingerprint("restored-installation-id", false) {
		t.Fatalf("expected the override to define the fingerprint, got %s", service.Fingerprint())
	}
}

func TestFingerprintCandidatesPreferTheStableValue(t *testing.T) {
	candidates := fingerprintCandidates(Config{ClusterID: "c", AppKey: "a"}, "install-1")

	if len(candidates) < 3 {
		t.Fatalf("expected the stable value plus legacy fallbacks, got %v", candidates)
	}

	if candidates[0] != installationFingerprint("install-1", false) {
		t.Fatalf("expected the installation fingerprint first, got %v", candidates)
	}

	seen := map[string]bool{}
	for _, candidate := range candidates {
		if seen[candidate] {
			t.Fatalf("duplicate candidate in %v", candidates)
		}

		seen[candidate] = true
	}
}
