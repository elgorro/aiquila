// SPDX-License-Identifier: MIT

package provision

import (
	"bufio"
	"bytes"
	"errors"
	"fmt"
	"net"
	"os"
	"path/filepath"
	"strings"
	"sync"

	xssh "golang.org/x/crypto/ssh"
	"golang.org/x/crypto/ssh/knownhosts"
)

// KnownHostsFile is where the CLI records server host keys, separate from the
// user's own ~/.ssh/known_hosts so that create can replace an entry when
// Hetzner hands a reused IP to a new server.
const KnownHostsFile = "aiquila_known_hosts"

// knownHostsMu serialises reads and writes of the file within this process.
var knownHostsMu sync.Mutex

// HostKeyChangedError means the server presented a key other than the one
// recorded for its address. WaitAndDial does not retry it.
type HostKeyChangedError struct {
	Host, File    string
	Got, Recorded string // SHA256 fingerprints
}

func (e *HostKeyChangedError) Error() string {
	host := strings.TrimSuffix(e.Host, ":"+sshPort)
	return fmt.Sprintf("host key of %s changed: it presented %s, but %s records %s. "+
		"Someone may be intercepting the connection. If you rebuilt or replaced the server, "+
		"remove the old entry with: ssh-keygen -R %s -f %s",
		host, e.Got, e.File, e.Recorded, host, e.File)
}

// KnownHostsPath returns ~/.ssh/aiquila_known_hosts.
func KnownHostsPath() (string, error) {
	home, err := os.UserHomeDir()
	if err != nil {
		return "", fmt.Errorf("home directory: %w", err)
	}
	return filepath.Join(home, ".ssh", KnownHostsFile), nil
}

// ForgetHost removes every recorded key for host (an IP or name, port 22), so
// the next connection records the key it sees. create calls it for a server
// it has just made, whose IP may have belonged to another server before.
func ForgetHost(host string) error {
	path, err := KnownHostsPath()
	if err != nil {
		return err
	}
	knownHostsMu.Lock()
	defer knownHostsMu.Unlock()
	data, err := os.ReadFile(path)
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if err != nil {
		return fmt.Errorf("read %s: %w", path, err)
	}
	addr := knownhosts.Normalize(net.JoinHostPort(host, sshPort))
	var out bytes.Buffer
	for _, line := range strings.SplitAfter(string(data), "\n") {
		if line == "" {
			continue
		}
		if hosts, _, ok := parseLine(line); ok && contains(hosts, addr) {
			continue
		}
		out.WriteString(line)
	}
	if err := os.WriteFile(path, out.Bytes(), 0o600); err != nil {
		return fmt.Errorf("write %s: %w", path, err)
	}
	return nil
}

// recordedKeys returns the keys recorded for addr (host:port, normalised).
func recordedKeys(path, addr string) ([]xssh.PublicKey, error) {
	f, err := os.Open(path)
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, fmt.Errorf("read %s: %w", path, err)
	}
	defer f.Close()
	var keys []xssh.PublicKey
	sc := bufio.NewScanner(f)
	for sc.Scan() {
		if hosts, key, ok := parseLine(sc.Text()); ok && contains(hosts, addr) {
			keys = append(keys, key)
		}
	}
	return keys, sc.Err()
}

func parseLine(line string) ([]string, xssh.PublicKey, bool) {
	line = strings.TrimSpace(line)
	if line == "" || strings.HasPrefix(line, "#") {
		return nil, nil, false
	}
	marker, hosts, key, _, _, err := xssh.ParseKnownHosts([]byte(line))
	if err != nil || marker != "" {
		return nil, nil, false
	}
	return hosts, key, true
}

func contains(hosts []string, addr string) bool {
	for _, h := range hosts {
		if knownhosts.Normalize(h) == addr {
			return true
		}
	}
	return false
}

// hostKeyConfig returns the host key callback for addr and the key algorithms
// to ask the server for. With keys on record it accepts only those, and asks
// only for their algorithms so the server cannot answer with an unrecorded
// type. With none, it records the key the server presents (trust on first
// use, like OpenSSH's StrictHostKeyChecking=accept-new).
func hostKeyConfig(addr string) (xssh.HostKeyCallback, []string, error) {
	path, err := KnownHostsPath()
	if err != nil {
		return nil, nil, err
	}
	addr = knownhosts.Normalize(addr)
	knownHostsMu.Lock()
	recorded, err := recordedKeys(path, addr)
	knownHostsMu.Unlock()
	if err != nil {
		return nil, nil, err
	}

	if len(recorded) == 0 {
		return func(_ string, _ net.Addr, key xssh.PublicKey) error {
			return recordKey(path, addr, key)
		}, nil, nil
	}

	var algos []string
	for _, k := range recorded {
		algos = append(algos, algorithmsFor(k.Type())...)
	}
	return func(_ string, _ net.Addr, key xssh.PublicKey) error {
		for _, k := range recorded {
			if bytes.Equal(k.Marshal(), key.Marshal()) {
				return nil
			}
		}
		return &HostKeyChangedError{
			Host: addr, File: path,
			Got: xssh.FingerprintSHA256(key), Recorded: xssh.FingerprintSHA256(recorded[0]),
		}
	}, algos, nil
}

// algorithmsFor lists the host key algorithms that yield a key of keyType.
func algorithmsFor(keyType string) []string {
	if keyType == xssh.KeyAlgoRSA {
		return []string{xssh.KeyAlgoRSASHA512, xssh.KeyAlgoRSASHA256, xssh.KeyAlgoRSA}
	}
	return []string{keyType}
}

func recordKey(path, addr string, key xssh.PublicKey) error {
	knownHostsMu.Lock()
	defer knownHostsMu.Unlock()
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return fmt.Errorf("create %s: %w", filepath.Dir(path), err)
	}
	f, err := os.OpenFile(path, os.O_APPEND|os.O_CREATE|os.O_WRONLY, 0o600)
	if err != nil {
		return fmt.Errorf("open %s: %w", path, err)
	}
	defer f.Close()
	if _, err := fmt.Fprintln(f, knownhosts.Line([]string{addr}, key)); err != nil {
		return fmt.Errorf("write %s: %w", path, err)
	}
	fmt.Printf("\n  Recorded host key %s for %s in %s\n", xssh.FingerprintSHA256(key), addr, path)
	return nil
}
