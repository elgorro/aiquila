// SPDX-License-Identifier: MIT

package provision

import (
	"errors"
	"strings"
	"testing"
	"time"

	"github.com/elgorro/aiquila/hetzner/internal/sshtest"
	xssh "golang.org/x/crypto/ssh"
)

func connTo(t *testing.T, srv *sshtest.Server) (*Conn, *int) {
	t.Helper()
	dials := 0
	c := NewConn(srv.Client(), func() (*xssh.Client, error) { dials++; return srv.Client(), nil })
	t.Cleanup(func() { _ = c.Close() })
	return c, &dials
}

func TestConnRunsACommandAgainAfterADrop(t *testing.T) {
	srv := sshtest.New(t)
	runs := 0
	srv.Handle = func(string) sshtest.Result {
		if runs++; runs == 1 {
			srv.Drop()
		}
		return sshtest.Result{Output: "ok"}
	}
	c, dials := connTo(t, srv)
	out, err := c.Run("cat .env")
	if err != nil || out != "ok" || runs != 2 || *dials != 1 {
		t.Errorf("out = %q, err = %v, runs = %d, dials = %d", out, err, runs, *dials)
	}
}

func TestConnDoesNotRepeatAFailedCommand(t *testing.T) {
	srv := sshtest.New(t)
	srv.Handle = func(string) sshtest.Result { return sshtest.Result{Output: "no", Exit: 3} }
	c, dials := connTo(t, srv)
	_, err := c.Run("false")
	var exit *xssh.ExitError
	if !errors.As(err, &exit) || exit.ExitStatus() != 3 || len(srv.Commands()) != 1 || *dials != 0 {
		t.Errorf("err = %v, commands = %q, dials = %d", err, srv.Commands(), *dials)
	}
	boom := errors.New("boom")
	if err := c.Do(func(*xssh.Client) error { return boom }); err != boom || *dials != 0 {
		t.Errorf("err = %v, dials = %d", err, *dials)
	}
}

func TestConnGivesUpWhenItCannotReconnect(t *testing.T) {
	srv := sshtest.New(t)
	srv.Handle = func(string) sshtest.Result { srv.Drop(); return sshtest.Result{} }
	dials := 0
	c := NewConn(srv.Client(), func() (*xssh.Client, error) { dials++; return nil, errors.New("no route") })
	for range 2 {
		_, err := c.Run("true")
		var lost *LostError
		if !errors.As(err, &lost) || !strings.Contains(err.Error(), "no route") {
			t.Errorf("err = %v", err)
		}
	}
	if dials != 1 {
		t.Errorf("dialled %d times, want once", dials)
	}

	always, n := connTo(t, srv)
	if _, err := always.Run("true"); err == nil || *n != maxReconnects {
		t.Errorf("a link that always drops: err = %v after %d reconnects", err, *n)
	}
}

// A link can die without either side being told.
func TestConnNoticesASilentServer(t *testing.T) {
	srv := sshtest.New(t)
	release := make(chan struct{})
	t.Cleanup(func() { close(release) })
	first := true
	srv.Handle = func(string) sshtest.Result {
		if first {
			first = false
			srv.SetSilent(true)
			<-release
		}
		return sshtest.Result{Output: "ok"}
	}
	c := newConn(srv.Client(), func() (*xssh.Client, error) { srv.SetSilent(false); return srv.Client(), nil },
		5*time.Millisecond, 50*time.Millisecond)
	defer c.Close()
	done := make(chan error, 1)
	go func() { _, err := c.Run("true"); done <- err }()
	select {
	case err := <-done:
		if err != nil {
			t.Error(err)
		}
	case <-time.After(10 * time.Second):
		t.Fatal("the dead connection was not noticed")
	}
}

func TestReplaceFileKeepsOrSetsTheMode(t *testing.T) {
	srv := sshtest.New(t)
	up, err := NewUploader(srv.Client())
	if err != nil {
		t.Fatal(err)
	}
	defer up.Close()
	if err := up.WriteFile("/opt/aiquila/.env", "OLD=1\n"); err != nil {
		t.Fatal(err)
	}
	if err := up.ReplaceFile("/opt/aiquila/.env", "NEW=1\n", 0o600); err != nil {
		t.Fatal(err)
	}
	if got, _ := srv.ReadFile("/opt/aiquila/.env"); got != "NEW=1\n" {
		t.Errorf("content = %q", got)
	}
	if mode, ok := srv.Mode("/opt/aiquila/.env"); !ok || mode != 0o600 {
		t.Errorf("mode = %o, set = %v", mode, ok)
	}
	if _, err := srv.ReadFile("/opt/aiquila/.env.new"); err == nil {
		t.Error("the temporary file is left behind")
	}
	if err := up.ReplaceFile("/opt/aiquila/docker-compose.yml", "name: x\n", 0); err != nil {
		t.Fatal(err)
	}
}
