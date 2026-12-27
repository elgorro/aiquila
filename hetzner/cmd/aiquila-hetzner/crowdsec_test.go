// SPDX-License-Identifier: MIT

package main

import (
	"errors"
	"strings"
	"testing"

	"github.com/elgorro/aiquila/hetzner/internal/upgrade"
)

// withoutBouncer is a compose file from before the bouncer was enabled.
func withoutBouncer(s upgrade.Stack) string {
	return strings.ReplaceAll(upgrade.Template(s), bouncerEnabled, "loglevel=INFO")
}

func TestTurnsOnBouncer(t *testing.T) {
	for _, s := range []upgrade.Stack{upgrade.StackMCP, upgrade.StackNextcloud, upgrade.StackFull} {
		if !turnsOnBouncer(withoutBouncer(s), upgrade.Template(s)) {
			t.Errorf("%s: an older server is not recognised", s)
		}
		if turnsOnBouncer(upgrade.Template(s), upgrade.Template(s)) {
			t.Errorf("%s: a current server is prepared again", s)
		}
	}
}

func TestPrepareBouncerLoadsTheWhitelistBeforeClearingBans(t *testing.T) {
	var cmds []string
	if err := prepareBouncer(func(c string) (string, error) { cmds = append(cmds, c); return "", nil }); err != nil {
		t.Fatal(err)
	}
	if len(cmds) != 2 || cmds[0] != reloadCrowdSec || cmds[1] != clearSignInBans {
		t.Errorf("commands = %q", cmds)
	}
	if prepareBouncer(func(string) (string, error) { return "", errors.New("boom") }) == nil {
		t.Error("a failure was ignored")
	}
}

func TestRebuildClearsSignInBansOnlyWhenTheBouncerIsNew(t *testing.T) {
	for _, s := range []upgrade.Stack{upgrade.StackNextcloud, upgrade.StackFull} {
		for compose, want := range map[string]bool{withoutBouncer(s): true, upgrade.Template(s): false} {
			ssh, _, err := rebuildOn(t, deployed{compose, oldEnv(t, s), false, ""}, nil)
			if err != nil {
				t.Fatal(err)
			}
			cmds := strings.Join(ssh.Commands(), "\n")
			if got := strings.Contains(cmds, clearSignInBans); got != want {
				t.Errorf("%s: cleared = %v, want %v", s, got, want)
			}
			if want && strings.Index(cmds, clearSignInBans) > strings.Index(cmds, "up -d --remove-orphans") {
				t.Errorf("%s: the bans were cleared after enforcement started", s)
			}
		}
	}
}
