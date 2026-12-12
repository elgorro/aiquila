// SPDX-License-Identifier: MIT

package main

import (
	"context"
	"crypto/rand"
	"errors"
	"strings"
	"testing"

	"github.com/elgorro/aiquila/hetzner/internal/hcloudtest"
	"github.com/elgorro/aiquila/hetzner/internal/secret"
)

// fakeStorageBox registers box 7 with Samba as given, and the actions create
// calls on it.
func fakeStorageBox(api *hcloudtest.API, samba bool) {
	api.JSON("GET /storage_boxes/7", map[string]any{"storage_box": map[string]any{
		"id": 7, "username": "u123", "server": "u123.your-storagebox.de", "status": "active",
		"name": "backup", "created": "2026-01-01T00:00:00Z",
		"access_settings": map[string]any{"samba_enabled": samba},
	}})
	api.JSON("POST /storage_boxes/7/actions/update_access_settings",
		map[string]any{"action": hcloudtest.Action(1, "update_access_settings")})
	api.JSON("POST /storage_boxes/7/actions/reset_password",
		map[string]any{"action": hcloudtest.Action(2, "reset_password")})
}

// recordingReader passes crypto/rand through and remembers what it handed out,
// to tell a password drawn from it from one drawn anywhere else.
type recordingReader struct{ n int }

func (r *recordingReader) Read(p []byte) (int, error) {
	n, err := rand.Reader.Read(p)
	r.n += n
	return n, err
}

func TestStorageBoxGetsAGeneratedPolicyConformingPassword(t *testing.T) {
	api := fakeHetzner(t)
	fakeStorageBox(api, false)
	rnd := &recordingReader{}

	var login, host, pw string
	out, err := stdout(t, func() error {
		var err error
		login, host, pw, err = setupStorageBox(context.Background(), api.Client(), 7, "", rnd)
		return err
	})
	if err != nil {
		t.Fatal(err)
	}
	if login != "u123" || host != "u123.your-storagebox.de" {
		t.Errorf("login, host = %q, %q", login, host)
	}
	sent := api.Last("POST /storage_boxes/7/actions/reset_password").Body["password"]
	if sent != pw {
		t.Errorf("sent %q to Hetzner, returned %q to mount with", sent, pw)
	}
	if rnd.n == 0 || len(pw) != secret.StorageBoxPasswordLength || !secret.MeetsStorageBoxPolicy(pw) {
		t.Errorf("password %q (read %d random bytes) is not from secret.StorageBoxPassword", pw, rnd.n)
	}
	if got := api.Last("POST /storage_boxes/7/actions/update_access_settings").Body["samba_enabled"]; got != true {
		t.Errorf("samba_enabled = %v", got)
	}
	if strings.Contains(out, pw) {
		t.Errorf("password printed:\n%s", out)
	}
}

func TestStorageBoxKeepsAnExplicitPasswordUnchanged(t *testing.T) {
	api := fakeHetzner(t)
	fakeStorageBox(api, true)
	const given = "My-Own pass,word%s'1"

	var pw string
	out, err := stdout(t, func() error {
		var err error
		_, _, pw, err = setupStorageBox(context.Background(), api.Client(), 7, given, failingRand{})
		return err
	})
	if err != nil {
		t.Fatal(err)
	}
	if sent := api.Last("POST /storage_boxes/7/actions/reset_password").Body["password"]; sent != given || pw != given {
		t.Errorf("sent %q, returned %q, want %q", sent, pw, given)
	}
	if api.Called("POST /storage_boxes/7/actions/update_access_settings") != 0 {
		t.Error("changed access settings although Samba was on")
	}
	if strings.Contains(out, given) {
		t.Errorf("password printed:\n%s", out)
	}
}

type failingRand struct{}

func (failingRand) Read([]byte) (int, error) { return 0, errors.New("no entropy") }

func TestStorageBoxStopsBeforeResettingWhenGenerationFails(t *testing.T) {
	api := fakeHetzner(t)
	fakeStorageBox(api, true)
	_, err := stdout(t, func() error {
		_, _, _, err := setupStorageBox(context.Background(), api.Client(), 7, "", failingRand{})
		return err
	})
	if err == nil || !strings.Contains(err.Error(), "no entropy") {
		t.Fatalf("err = %v", err)
	}
	if api.Called("POST /storage_boxes/7/actions/reset_password") != 0 {
		t.Error("reset the password without one")
	}
}
