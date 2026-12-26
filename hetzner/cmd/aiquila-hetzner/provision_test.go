// SPDX-License-Identifier: MIT

package main

import (
	"os/exec"
	"strings"
	"testing"

	"github.com/elgorro/aiquila/hetzner/internal/sshtest"
	"github.com/elgorro/aiquila/hetzner/internal/upgrade"
	"github.com/hetznercloud/hcloud-go/v2/hcloud"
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

// provisionWithFakes runs a stack's provisioning against an in-memory server
// and returns the commands it ran.
func provisionWithFakes(t *testing.T, stack string, monitoring bool) (*sshtest.Server, string) {
	t.Helper()
	ssh := sshtest.New(t)
	ssh.Handle = func(cmd string) sshtest.Result {
		if strings.Contains(cmd, "user:auth-tokens:add") {
			return sshtest.Result{Output: "app password:\n" + strings.Repeat("a", 72) + "\n"}
		}
		return sshtest.Result{}
	}
	old := []string{createStack, createMCPDomain, createNCDomain, createNCAdminPassword, createNCMCPUser}
	oldMon, oldLog := createMonitoring, appLog
	appLog, _ = openLog("", "test")
	createStack, createMCPDomain, createNCDomain, createNCAdminPassword, createNCMCPUser = stack, "mcp.example.com", "cloud.example.com", "pw", "aiquila-mcp"
	createMonitoring = monitoring
	t.Cleanup(func() {
		createStack, createMCPDomain, createNCDomain, createNCAdminPassword, createNCMCPUser = old[0], old[1], old[2], old[3], old[4]
		createMonitoring, appLog = oldMon, oldLog
	})
	srv := &hcloud.Server{Name: "aiq"}
	run := provisionNCStack
	if stack == "full" {
		run = provisionFullStack
	}
	out, err := stdout(t, func() error { return run(ssh.Client(), srv, "203.0.113.10", "key") })
	if err != nil {
		t.Fatal(err)
	}
	return ssh, out
}

func TestCreateStartsMonitoringOnTheNextcloudStacks(t *testing.T) {
	for stack, grafana := range map[string]string{"nextcloud": "https://cloud.example.com/grafana", "full": "https://mcp.example.com/grafana"} {
		ssh, out := provisionWithFakes(t, stack, true)
		cmds := ssh.Commands()
		if last := cmds[len(cmds)-1]; !strings.Contains(last, "--profile monitoring up -d node-exporter cadvisor prometheus grafana") {
			t.Errorf("%s: last command = %q", stack, last)
		}
		if _, err := ssh.ReadFile(prometheusConfigPath); err != nil {
			t.Errorf("%s: no Prometheus config uploaded", stack)
		}
		env, _ := ssh.ReadFile("/opt/aiquila/.env")
		if pw := upgrade.ParseEnv(env).Get("GRAFANA_PASSWORD"); pw == "" || strings.Contains(out, pw) {
			t.Errorf("%s: GRAFANA_PASSWORD missing from the .env, or printed", stack)
		}
		if !strings.Contains(out, grafana) {
			t.Errorf("%s: summary lacks %s", stack, grafana)
		}
	}
}

func TestCreateLeavesMonitoringOutByDefault(t *testing.T) {
	for _, stack := range []string{"nextcloud", "full"} {
		ssh, out := provisionWithFakes(t, stack, false)
		if strings.Contains(strings.Join(ssh.Commands(), "\n"), "monitoring") || strings.Contains(out, "Grafana") {
			t.Errorf("%s: monitoring started without --monitoring", stack)
		}
		if _, err := ssh.ReadFile(prometheusConfigPath); err == nil {
			t.Errorf("%s: uploaded the Prometheus config", stack)
		}
	}
}

func TestCreateDefaultsTheServerTypePerStack(t *testing.T) {
	for _, c := range []struct{ stack, flag, want string }{
		{"mcp", "", "cpx22"}, {"nextcloud", "", "cpx32"}, {"full", "", "cpx32"}, {"full", "cx33", "cx33"},
	} {
		fakeHetzner(t)
		cmd := buildCreateCmd()
		t.Cleanup(func() { buildCreateCmd() }) // resets the flag variables
		args := map[string]string{"stack": c.stack, "dry-run": "true", "mcp-domain": "mcp.example.com",
			"nc-domain": "cloud.example.com", "nc-url": "https://cloud.example.com", "nc-admin-password": "pw"}
		if c.flag != "" {
			args["type"] = c.flag
		}
		for k, v := range args {
			if err := cmd.Flags().Set(k, v); err != nil {
				t.Fatal(err)
			}
		}
		out, err := stdout(t, func() error { return cmd.RunE(cmd, nil) })
		if err != nil {
			t.Fatal(err)
		}
		if !strings.Contains(out, "("+c.want+", fedora-44, ") {
			t.Errorf("%s --type %q: plan lacks %s:\n%s", c.stack, c.flag, c.want, out[:min(len(out), 400)])
		}
	}
}
