// SPDX-License-Identifier: MIT

package provision

import (
	"errors"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/elgorro/aiquila/hetzner/internal/sshtest"
	xssh "golang.org/x/crypto/ssh"
)

// dialVia makes WaitAndDial reach srv, and records the config it used.
func dialVia(t *testing.T, srv **sshtest.Server) *[]*xssh.ClientConfig {
	t.Helper()
	var cfgs []*xssh.ClientConfig
	old := Dial
	Dial = func(network, addr string, cfg *xssh.ClientConfig) (*xssh.Client, error) {
		cfgs = append(cfgs, cfg)
		return (*srv).Dial(network, addr, cfg)
	}
	t.Cleanup(func() { Dial = old })
	return &cfgs
}

func knownHosts(t *testing.T) string {
	t.Helper()
	path, err := KnownHostsPath()
	if err != nil {
		t.Fatal(err)
	}
	data, err := os.ReadFile(path)
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		t.Fatal(err)
	}
	return string(data)
}

func TestTheFirstConnectionRecordsTheHostKeyAndLaterOnesCheckIt(t *testing.T) {
	kp := keyPair(t)
	srv := sshtest.New(t)
	cfgs := dialVia(t, &srv)

	c, err := WaitAndDial("203.0.113.7", kp.PrivatePath)
	if err != nil {
		t.Fatal(err)
	}
	c.Close()
	recorded := knownHosts(t)
	if !strings.HasPrefix(recorded, "203.0.113.7 ssh-ed25519 ") || strings.Count(recorded, "\n") != 1 {
		t.Fatalf("known hosts = %q", recorded)
	}
	path, _ := KnownHostsPath()
	if fi, err := os.Stat(path); err != nil || fi.Mode().Perm() != 0o600 {
		t.Errorf("mode = %v, err %v", fi.Mode().Perm(), err)
	}

	c, err = WaitAndDial("203.0.113.7", kp.PrivatePath)
	if err != nil {
		t.Fatalf("second connection to the same server: %v", err)
	}
	c.Close()
	if knownHosts(t) != recorded {
		t.Errorf("file changed on a known host: %q", knownHosts(t))
	}
	// With a key on record, only its algorithm is offered, so the server
	// cannot answer with a type that was never recorded.
	if got := (*cfgs)[1].HostKeyAlgorithms; len(got) != 1 || got[0] != xssh.KeyAlgoED25519 {
		t.Errorf("HostKeyAlgorithms = %v", got)
	}
}

func TestAChangedHostKeyIsRefusedAtOnce(t *testing.T) {
	kp := keyPair(t)
	srv := sshtest.New(t)
	dialVia(t, &srv)
	c, err := WaitAndDial("203.0.113.7", kp.PrivatePath)
	if err != nil {
		t.Fatal(err)
	}
	c.Close()

	srv = sshtest.New(t) // another server, another host key, same address
	start := time.Now()
	_, err = WaitAndDial("203.0.113.7", kp.PrivatePath)
	var changed *HostKeyChangedError
	if !errors.As(err, &changed) {
		t.Fatalf("err = %v, want a HostKeyChangedError", err)
	}
	if time.Since(start) > sshRetryInterval {
		t.Error("retried a changed host key")
	}
	if !strings.Contains(err.Error(), "ssh-keygen -R 203.0.113.7 -f ") || changed.Got == changed.Recorded {
		t.Errorf("err = %v", err)
	}
	if len(srv.Commands()) != 0 {
		t.Error("ran commands on the impostor")
	}
}

func TestForgetHostLetsANewServerOnTheSameAddressIn(t *testing.T) {
	kp := keyPair(t)
	srv := sshtest.New(t)
	dialVia(t, &srv)
	for _, ip := range []string{"203.0.113.7", "2001:db8::5"} {
		c, err := WaitAndDial(ip, kp.PrivatePath)
		if err != nil {
			t.Fatal(err)
		}
		c.Close()
	}
	before := knownHosts(t)

	if err := ForgetHost("203.0.113.7"); err != nil {
		t.Fatal(err)
	}
	if got := knownHosts(t); strings.Contains(got, "203.0.113.7") || !strings.HasPrefix(got, "2001:db8::5 ssh-ed25519 ") {
		t.Fatalf("after ForgetHost: %q (before %q)", got, before)
	}

	srv = sshtest.New(t)
	c, err := WaitAndDial("203.0.113.7", kp.PrivatePath)
	if err != nil {
		t.Fatalf("new server after ForgetHost: %v", err)
	}
	c.Close()
	if !strings.Contains(knownHosts(t), "203.0.113.7 ssh-ed25519 ") {
		t.Errorf("new key not recorded: %q", knownHosts(t))
	}
}

func TestForgetHostWithoutAFileIsNotAnError(t *testing.T) {
	t.Setenv("HOME", t.TempDir())
	if err := ForgetHost("203.0.113.7"); err != nil {
		t.Fatal(err)
	}
}
