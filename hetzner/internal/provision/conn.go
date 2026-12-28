// SPDX-License-Identifier: MIT

package provision

import (
	"errors"
	"fmt"
	"sync"
	"time"

	xssh "golang.org/x/crypto/ssh"
)

const (
	// A dead link is noticed within keepaliveInterval + keepaliveTimeout. TCP's
	// own keepalive takes minutes.
	keepaliveInterval = 15 * time.Second
	keepaliveTimeout  = 30 * time.Second
)

// maxReconnects bounds how often one Do call starts over, so that a link that
// drops at the same point every time ends in an error.
const maxReconnects = 10

// LostError says the connection dropped and could not be opened again.
type LostError struct{ Err error }

func (e *LostError) Error() string {
	return fmt.Sprintf("lost the SSH connection and could not reconnect: %v", e.Err)
}

func (e *LostError) Unwrap() error { return e.Err }

// Conn is an SSH connection that is opened again when it drops.
type Conn struct {
	client *xssh.Client
	redial func() (*xssh.Client, error)
	stop   func() // ends the keepalive of client
	lost   *LostError

	interval, timeout time.Duration // of the keepalive
}

// NewConn takes over client and calls redial for a new one when it drops.
func NewConn(client *xssh.Client, redial func() (*xssh.Client, error)) *Conn {
	return newConn(client, redial, keepaliveInterval, keepaliveTimeout)
}

func newConn(client *xssh.Client, redial func() (*xssh.Client, error), interval, timeout time.Duration) *Conn {
	c := &Conn{redial: redial, interval: interval, timeout: timeout}
	c.use(client)
	return c
}

func (c *Conn) use(client *xssh.Client) {
	c.client = client
	done := make(chan struct{})
	c.stop = sync.OnceFunc(func() { close(done) })
	go keepalive(client, c.interval, c.timeout, done)
}

// Close ends the connection.
func (c *Conn) Close() error {
	c.stop()
	return c.client.Close()
}

// Do calls f, and calls it again on a new connection when the current one
// drops meanwhile. What f runs on the server may then have run already, or may
// still be running, so f must be safe to repeat. An error of f with the
// connection intact is returned as it is. Once reconnecting has failed, every
// call returns the same *LostError.
func (c *Conn) Do(f func(*xssh.Client) error) error {
	for tries := 0; ; tries++ {
		if c.lost != nil {
			return c.lost
		}
		err := f(c.client)
		if err == nil {
			return nil
		}
		var exit *xssh.ExitError
		if errors.As(err, &exit) || ping(c.client, c.timeout) {
			return err
		}
		_ = c.Close()
		if tries == maxReconnects {
			c.lost = &LostError{err}
			return c.lost
		}
		fmt.Println("\n  Lost the SSH connection, reconnecting")
		client, dialErr := c.redial()
		if dialErr != nil {
			c.lost = &LostError{dialErr}
			return c.lost
		}
		c.use(client)
	}
}

// Run is RunCommand on a connection that reconnects: see Do.
func (c *Conn) Run(cmd string) (string, error) {
	var out string
	err := c.Do(func(client *xssh.Client) (err error) {
		out, err = RunCommand(client, cmd)
		return err
	})
	return out, err
}

// keepalive closes client when the server stops answering, which ends every
// call waiting on it.
func keepalive(client *xssh.Client, interval, timeout time.Duration, done <-chan struct{}) {
	t := time.NewTicker(interval)
	defer t.Stop()
	for {
		select {
		case <-done:
			return
		case <-t.C:
			if !ping(client, timeout) {
				_ = client.Close()
				return
			}
		}
	}
}

// ping says whether the server answers. Servers refuse the request name, and
// the refusal is an answer too (OpenSSH's client does the same).
func ping(client *xssh.Client, timeout time.Duration) bool {
	answered := make(chan error, 1)
	go func() {
		_, _, err := client.SendRequest("keepalive@openssh.com", true, nil)
		answered <- err
	}()
	select {
	case err := <-answered:
		return err == nil
	case <-time.After(timeout):
		return false
	}
}
