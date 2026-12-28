// SPDX-License-Identifier: MIT

package provision

import (
	"fmt"
	"io"
	"os"
	"strings"

	"github.com/pkg/sftp"
	xssh "golang.org/x/crypto/ssh"
)

// Uploader uploads files to a remote host via SFTP.
type Uploader struct {
	client *sftp.Client
}

// NewUploader creates an SFTP client from an existing SSH connection.
func NewUploader(sshClient *xssh.Client) (*Uploader, error) {
	sc, err := sftp.NewClient(sshClient)
	if err != nil {
		return nil, fmt.Errorf("open SFTP session: %w", err)
	}
	return &Uploader{client: sc}, nil
}

// Close closes the underlying SFTP session.
func (u *Uploader) Close() error {
	return u.client.Close()
}

// WriteFile writes content to a remote path, creating parent directories as needed.
func (u *Uploader) WriteFile(remotePath, content string) error {
	// Ensure remote directory exists
	dir := remotePath[:strings.LastIndex(remotePath, "/")]
	if err := u.client.MkdirAll(dir); err != nil {
		return fmt.Errorf("mkdir %q: %w", dir, err)
	}

	f, err := u.client.Create(remotePath)
	if err != nil {
		return fmt.Errorf("create remote file %q: %w", remotePath, err)
	}
	defer f.Close()

	if _, err := io.WriteString(f, content); err != nil {
		return fmt.Errorf("write remote file %q: %w", remotePath, err)
	}
	return nil
}

// Chmod sets the permissions on a remote file.
func (u *Uploader) Chmod(remotePath string, mode os.FileMode) error {
	if err := u.client.Chmod(remotePath, mode); err != nil {
		return fmt.Errorf("chmod %q to %o: %w", remotePath, mode, err)
	}
	return nil
}

// ReplaceFile writes content to remotePath in one step: the old file stays
// complete until the new one is, also when the connection drops in between. A
// symlink is followed. With mode 0 the file keeps the permissions it has.
func (u *Uploader) ReplaceFile(remotePath, content string, mode os.FileMode) error {
	if real, err := u.client.RealPath(remotePath); err == nil && real != "" {
		remotePath = real
	}
	if mode == 0 {
		mode = 0o644
		if st, err := u.client.Stat(remotePath); err == nil {
			mode = st.Mode().Perm()
		}
	}
	tmp := remotePath + ".new"
	// Empty first, so that the content is never readable with a wider mode.
	if err := u.WriteFile(tmp, ""); err != nil {
		return err
	}
	if err := u.Chmod(tmp, mode); err != nil {
		return err
	}
	if err := u.WriteFile(tmp, content); err != nil {
		return err
	}
	if err := u.client.PosixRename(tmp, remotePath); err != nil {
		return fmt.Errorf("replace %q: %w", remotePath, err)
	}
	return nil
}
