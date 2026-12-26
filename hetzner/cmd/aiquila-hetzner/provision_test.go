// SPDX-License-Identifier: MIT

package main

import (
	"os/exec"
	"strings"
	"testing"

	"github.com/elgorro/aiquila/hetzner/internal/sshtest"
)

// runSetupScript runs ncSetupScript in bash with a stub php that fails for the
// occ calls containing one of fail. It returns the occ calls made.
func runSetupScript(t *testing.T, fail ...string) ([]string, error) {
	t.Helper()
	stub := "php() { echo \"CALL $*\"; case \"$*\" in "
	for _, f := range fail {
		stub += "*'" + f + "'*) return 1;; "
	}
	stub += "esac; }\n"
	out, err := exec.Command("bash", "-c", stub+ncSetupScript()).CombinedOutput()
	var calls []string
	for _, l := range strings.Split(string(out), "\n") {
		if c, ok := strings.CutPrefix(l, "CALL occ "); ok {
			calls = append(calls, c)
		}
	}
	return calls, err
}

// #1194: one app missing from the app store must not skip the core settings.
func TestSetupScriptAppliesTheSettingsWhenACompanionAppIsMissing(t *testing.T) {
	calls, err := runSetupScript(t, "app:install spreed", "app:enable spreed")
	if err != nil {
		t.Fatalf("a missing companion app stopped the setup: %v", err)
	}
	all := strings.Join(calls, "\n")
	for _, want := range []string{"app:install aiquila", "app:install notes", "app:install tasks", "trusted_proxies", "background:cron", "maintenance:repair"} {
		if !strings.Contains(all, want) {
			t.Errorf("setup did not run %q; calls:\n%s", want, all)
		}
	}
	if strings.Contains(all, "metrics") {
		t.Error("setup enables a metrics app, which Nextcloud does not have")
	}
}

func TestSetupScriptStopsWhenARequiredStepFails(t *testing.T) {
	for _, f := range []string{"app:install aiquila", "trusted_proxies", "background:cron"} {
		if _, err := runSetupScript(t, f); err == nil {
			t.Errorf("setup went on after %q failed", f)
		}
	}
}

func TestInstallReportsAFailedSetup(t *testing.T) {
	ssh := sshtest.New(t)
	ssh.Handle = func(string) sshtest.Result { return sshtest.Result{Exit: 1} }
	if _, err := stdout(t, func() error { return installAiquilaAppFromStore(ssh.Client()) }); err == nil {
		t.Error("a failed setup was reported as success")
	}
}
