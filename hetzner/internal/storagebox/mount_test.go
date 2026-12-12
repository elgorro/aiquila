// SPDX-License-Identifier: MIT

package storagebox

import (
	"strings"
	"testing"

	"github.com/elgorro/aiquila/hetzner/internal/sshtest"
)

func TestMountWritesPrivateCredentialsAndAPersistentEntry(t *testing.T) {
	t.Setenv("HOME", t.TempDir())
	srv := sshtest.New(t)
	if err := Mount(srv.Client(), "u123.your-storagebox.de", "u123", "s3cret"); err != nil {
		t.Fatal(err)
	}
	cmds := srv.Commands()
	if len(cmds) != 5 {
		t.Fatalf("commands = %q", cmds)
	}
	if want := "umask 077 && cat > /root/.aiquila-storagebox.cred && chmod 600 /root/.aiquila-storagebox.cred"; cmds[0] != want {
		t.Errorf("credentials step = %q", cmds[0])
	}
	if got := srv.Stdins()[0]; got != "username=u123\npassword=s3cret\n" {
		t.Errorf("credentials = %q", got)
	}
	if !strings.HasPrefix(cmds[3], "mount -t cifs //u123.your-storagebox.de/backup /mnt/storagebox -o credentials=/root/.aiquila-storagebox.cred,") {
		t.Errorf("mount step = %q", cmds[3])
	}
	// The password reaches only the credentials file, on stdin: no command
	// line carries it, so no process list or quoted error can show it.
	for _, c := range cmds {
		if strings.Contains(c, "s3cret") {
			t.Errorf("password in %q", c)
		}
	}
	// Both the mount and the fstab entry encrypt the SMB traffic.
	for _, c := range []string{cmds[3], cmds[4]} {
		if !strings.Contains(c, ",vers=3.0,seal") {
			t.Errorf("no seal in %q", c)
		}
	}
	// A missing share must not stop the server from booting.
	if !strings.Contains(cmds[4], ",nofail,_netdev 0 0' >> /etc/fstab") {
		t.Errorf("fstab step = %q", cmds[4])
	}
}

// A password with characters a shell or printf would read is written as is.
func TestMountWritesAnyPasswordVerbatim(t *testing.T) {
	t.Setenv("HOME", t.TempDir())
	srv := sshtest.New(t)
	const pw = `it's 100%s \n "$(id)"`
	if err := Mount(srv.Client(), "h", "u", pw); err != nil {
		t.Fatal(err)
	}
	if got := srv.Stdins()[0]; got != "username=u\npassword="+pw+"\n" {
		t.Errorf("credentials = %q", got)
	}
}

func TestMountRefusesAMultiLinePassword(t *testing.T) {
	t.Setenv("HOME", t.TempDir())
	srv := sshtest.New(t)
	if err := Mount(srv.Client(), "h", "u", "pw\nusername=other"); err == nil {
		t.Fatal("no error")
	}
	if len(srv.Commands()) != 0 {
		t.Errorf("ran %q", srv.Commands())
	}
}

func TestAFailedCredentialsStepDoesNotShowThePassword(t *testing.T) {
	t.Setenv("HOME", t.TempDir())
	srv := sshtest.New(t)
	srv.Handle = func(cmd string) sshtest.Result {
		return sshtest.Result{Output: "cat: /root/x: Read-only file system", Exit: 1}
	}
	err := Mount(srv.Client(), "h", "u", "s3cret")
	if err == nil || !strings.Contains(err.Error(), "write credentials") || !strings.Contains(err.Error(), "Read-only") {
		t.Fatalf("err = %v", err)
	}
	if strings.Contains(err.Error(), "s3cret") {
		t.Errorf("password in error: %v", err)
	}
}

func TestMountStopsAtTheFirstFailingStep(t *testing.T) {
	t.Setenv("HOME", t.TempDir())
	srv := sshtest.New(t)
	srv.Handle = func(cmd string) sshtest.Result {
		if strings.HasPrefix(cmd, "mount ") {
			return sshtest.Result{Output: "mount error(13): Permission denied", Exit: 32}
		}
		return sshtest.Result{}
	}

	err := Mount(srv.Client(), "h", "u", "p")
	if err == nil || !strings.Contains(err.Error(), "mount CIFS") || !strings.Contains(err.Error(), "Permission denied") {
		t.Fatalf("err = %v", err)
	}
	for _, c := range srv.Commands() {
		if strings.Contains(c, "/etc/fstab") {
			t.Error("wrote an fstab entry after the mount failed")
		}
	}
}
