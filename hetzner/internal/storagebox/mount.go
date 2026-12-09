// SPDX-License-Identifier: MIT

package storagebox

import (
	"fmt"
	"strings"

	"github.com/elgorro/aiquila/hetzner/internal/provision"
	xssh "golang.org/x/crypto/ssh"
)

const (
	mountPoint = "/mnt/storagebox"
	credFile   = "/root/.aiquila-storagebox.cred"
)

// Mount installs cifs-utils, writes a credentials file, mounts the storage
// box share via CIFS, and appends a persistent fstab entry.
//
// The credentials reach the server on stdin of the step that writes them, so
// the password is never part of a command line: not in the remote process
// list, and not in an error that quotes a failed command.
func Mount(sshClient *xssh.Client, host, login, password string) error {
	if strings.ContainsAny(login, "\r\n") || strings.ContainsAny(password, "\r\n") {
		return fmt.Errorf("storage box login and password must be a single line")
	}
	if err := writeCredentials(sshClient, login, password); err != nil {
		return err
	}
	shareUNC := fmt.Sprintf("//%s/backup", host)
	// seal: SMB 3 encryption. Hetzner does not encrypt SMB by default, and
	// without it file contents cross the network in the clear.
	mountOpts := fmt.Sprintf(
		"credentials=%s,uid=0,gid=0,file_mode=0755,dir_mode=0755,vers=3.0,seal",
		credFile,
	)
	fstabOpts := fmt.Sprintf(
		"credentials=%s,uid=0,gid=0,file_mode=0755,dir_mode=0755,vers=3.0,seal,nofail,_netdev",
		credFile,
	)

	cmds := []struct {
		desc string
		cmd  string
	}{
		{
			"install cifs-utils",
			"dnf install -y cifs-utils 2>/dev/null || apt-get install -y -q cifs-utils 2>/dev/null || true",
		},
		{
			"create mountpoint",
			fmt.Sprintf("mkdir -p %s", mountPoint),
		},
		{
			"mount CIFS",
			fmt.Sprintf("mount -t cifs %s %s -o %s", shareUNC, mountPoint, mountOpts),
		},
		{
			"fstab entry",
			fmt.Sprintf("echo '%s %s cifs %s 0 0' >> /etc/fstab",
				shareUNC, mountPoint, fstabOpts),
		},
	}

	for _, step := range cmds {
		fmt.Printf("    → %s\n", step.desc)
		out, err := provision.RunCommand(sshClient, step.cmd)
		if err != nil {
			return fmt.Errorf("storage box mount (%s): %w\noutput: %s", step.desc, err, out)
		}
	}

	fmt.Printf("  Storage Box mounted at %s.\n", mountPoint)
	return nil
}

// writeCredentials writes the mount.cifs credentials file, mode 600 from the
// start, with the login and password read from stdin.
func writeCredentials(sshClient *xssh.Client, login, password string) error {
	fmt.Println("    → write credentials")
	cmd := fmt.Sprintf("umask 077 && cat > %s && chmod 600 %s", credFile, credFile)
	content := fmt.Sprintf("username=%s\npassword=%s\n", login, password)
	if out, err := provision.RunCommandInput(sshClient, cmd, content); err != nil {
		return fmt.Errorf("storage box mount (write credentials): %w\noutput: %s", err, out)
	}
	return nil
}
