// SPDX-License-Identifier: MIT

package uat

import (
	"context"
	"fmt"
	"os"
	"os/exec"
	"strings"
	"testing"
)

// TestSeedAgainstTheDevStack runs Reset, Seed and Reset against a running
// docker/installation dev stack, so the fixtures meet a real Nextcloud
// without a Hetzner server. Opt-in, as it writes to that stack:
//
//	cd docker/installation && docker compose --profile e2e up -d mock-llm
//	cd hetzner && UAT_DEV_STACK=1 UAT_DEV_ADMIN_USER=admin UAT_DEV_ADMIN_PASSWORD=... \
//	  go test ./internal/uat/ -run DevStack -v
//
// It points the "local" provider at the dev stack's mock-llm for the run and
// puts the previous values back afterwards. The last Reset removes the
// fixtures again.
func TestSeedAgainstTheDevStack(t *testing.T) {
	if os.Getenv("UAT_DEV_STACK") != "1" {
		t.Skip("set UAT_DEV_STACK=1 to seed the running dev stack")
	}
	container := envOr("UAT_DEV_CONTAINER", "aiquila-nextcloud")
	occ := func(_ context.Context, env map[string]string, args ...string) (string, error) {
		argv := []string{"exec"}
		for k := range env {
			argv = append(argv, "-e", k)
		}
		argv = append(argv, "-u", "www-data", container, "php", "occ", "--no-interaction")
		cmd := exec.Command("docker", append(argv, args...)...)
		cmd.Env = os.Environ()
		for k, v := range env {
			cmd.Env = append(cmd.Env, k+"="+v)
		}
		out, err := cmd.CombinedOutput()
		if err != nil {
			return string(out), fmt.Errorf("occ %s: %w: %s", args[0], err, out)
		}
		return string(out), nil
	}
	ctx := context.Background()

	// The dev stack's mock is mock-llm, not the UAT server's aiq-uat-mock.
	settings := map[string]string{
		"provider": "local", "local_base_url": "http://mock-llm:8000", "model_local": MockModel,
		"local_auth_mode": "none", "local_allow_local_address": "yes",
	}
	for k, v := range settings {
		old, err := occ(ctx, nil, "config:app:get", "aiquila", k)
		had := err == nil
		if _, err := occ(ctx, nil, "config:app:set", "aiquila", k, "--value="+v); err != nil {
			t.Fatal(err)
		}
		t.Cleanup(func() {
			if had {
				_, _ = occ(ctx, nil, "config:app:set", "aiquila", k, "--value="+strings.TrimSpace(old))
			} else {
				_, _ = occ(ctx, nil, "config:app:delete", "aiquila", k)
			}
		})
	}

	n := 0
	creds := NewCredentials(envOr("UAT_DEV_ADMIN_USER", "admin"), os.Getenv("UAT_DEV_ADMIN_PASSWORD"), func() string {
		n++
		return fmt.Sprintf("Uat-Dev-Passw0rd-%02d", n)
	})
	s := &Seeder{BaseURL: envOr("UAT_DEV_URL", "http://localhost:8080"), OCC: occ, Creds: creds, Log: testLog{t}}
	s.ClearHome = func(_ context.Context, user string) error {
		out, err := exec.Command("docker", "exec", "-u", "www-data", "-w", "/var/www/html", container,
			"sh", "-c", ClearHomeScript, "sh", user).CombinedOutput()
		if err != nil {
			return fmt.Errorf("%w: %s", err, out)
		}
		return nil
	}

	if err := s.Reset(ctx); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		if err := s.Reset(ctx); err != nil {
			t.Errorf("final reset: %v", err)
		}
	})
	sum, err := s.Seed(ctx)
	if err != nil {
		t.Fatal(err)
	}
	t.Logf("seeded: %s", sum)

	// A second seed after a reset is the reseed path: it must start clean.
	if err := s.Reset(ctx); err != nil {
		t.Fatal(err)
	}
	if _, err := s.Seed(ctx); err != nil {
		t.Fatalf("reseed: %v", err)
	}
}

func envOr(k, d string) string {
	if v := os.Getenv(k); v != "" {
		return v
	}
	return d
}

type testLog struct{ t *testing.T }

func (l testLog) Write(p []byte) (int, error) {
	l.t.Log(strings.TrimRight(string(p), "\n"))
	return len(p), nil
}
