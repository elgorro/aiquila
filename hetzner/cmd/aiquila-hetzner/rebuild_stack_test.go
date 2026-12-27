// SPDX-License-Identifier: MIT

package main

import (
	"strings"
	"testing"

	"github.com/elgorro/aiquila/hetzner/internal/config"
	"github.com/elgorro/aiquila/hetzner/internal/sshtest"
	"github.com/elgorro/aiquila/hetzner/internal/upgrade"
)

// deployed is what a rebuild finds on the server.
type deployed struct {
	compose, env string
	grafana      bool   // the monitoring profile is running
	database     string // docker inspect of the database container
}

func oldEnv(t *testing.T, stack upgrade.Stack) string {
	t.Helper()
	switch stack {
	case upgrade.StackNextcloud:
		e, err := config.GenerateNC("cloud.example.com", "admin", "pw", "ops@example.com")
		if err != nil {
			t.Fatal(err)
		}
		return e.Render()
	case upgrade.StackFull:
		e, err := config.GenerateFull("cloud.example.com", "mcp.example.com", "admin", "pw", "aiquila-mcp", "app-pw", "ops@example.com")
		if err != nil {
			t.Fatal(err)
		}
		return e.Render()
	}
	e, err := config.Generate("https://cloud.example.com", "", "", "mcp.example.com", "ops@example.com")
	if err != nil {
		t.Fatal(err)
	}
	return e.Render()
}

// rebuildOn runs rebuild with flags against a server in the given state.
func rebuildOn(t *testing.T, d deployed, flags map[string]string) (*sshtest.Server, string, error) {
	t.Helper()
	api := fakeHetzner(t)
	servers(api, serverJSON(1, "aiq", "running"))
	t.Setenv("NEXTCLOUD_URL", "")
	ssh, key := fakeSSH(t)
	ssh.Handle = func(cmd string) sshtest.Result {
		switch {
		case strings.HasPrefix(cmd, "cat /opt/aiquila/.env"):
			return sshtest.Result{Output: d.env}
		case strings.HasPrefix(cmd, "cat /opt/aiquila/docker-compose.yml"):
			return sshtest.Result{Output: d.compose}
		case strings.HasPrefix(cmd, "docker ps -q --filter name=aiq-grafana") && d.grafana:
			return sshtest.Result{Output: "abc123\n"}
		case strings.HasPrefix(cmd, "docker inspect") && strings.Contains(cmd, "aiq-nc-db"):
			return sshtest.Result{Output: d.database}
		case strings.Contains(cmd, ".State.Health.Status"):
			return sshtest.Result{Output: "healthy\n"}
		}
		return sshtest.Result{}
	}
	cmd := buildRebuildCmd()
	t.Cleanup(func() { buildRebuildCmd() }) // resets the flag variables
	args := map[string]string{"name": "aiq", "ssh-key": key}
	for k, v := range flags {
		args[k] = v
	}
	for k, v := range args {
		if err := cmd.Flags().Set(k, v); err != nil {
			t.Fatal(err)
		}
	}
	out, err := stdout(t, func() error { return runRebuild(cmd, nil) })
	return ssh, out, err
}

func wroteAnything(ssh *sshtest.Server) bool {
	for _, f := range []string{".env", "docker-compose.yml"} {
		if _, err := ssh.ReadFile("/opt/aiquila/" + f); err == nil {
			return true
		}
	}
	return strings.Contains(strings.Join(ssh.Commands(), "\n"), " up -d")
}

func TestRebuildKeepsTheStackAndItsMonitoring(t *testing.T) {
	for _, stack := range []upgrade.Stack{upgrade.StackMCP, upgrade.StackNextcloud, upgrade.StackFull} {
		for _, monitoring := range []bool{true, false} {
			env := oldEnv(t, stack)
			flags := map[string]string{}
			if stack == upgrade.StackMCP {
				flags = map[string]string{"domain": "mcp.example.com", "nc-url": "https://cloud.example.com"}
			}
			ssh, _, err := rebuildOn(t, deployed{upgrade.Template(stack), env, monitoring, ""}, flags)
			if err != nil {
				t.Fatalf("%s: %v", stack, err)
			}
			compose, _ := ssh.ReadFile("/opt/aiquila/docker-compose.yml")
			if got, err := upgrade.DetectStack(compose); err != nil || got != stack {
				t.Errorf("%s: rebuild wrote the %s stack (%v)", stack, got, err)
			}
			if got, _ := ssh.ReadFile("/opt/aiquila/.env"); got != env {
				t.Errorf("%s: rebuild changed a complete .env", stack)
			}
			cmds := strings.Join(ssh.Commands(), "\n")
			if strings.Contains(cmds, "--profile monitoring up -d") != monitoring {
				t.Errorf("%s: monitoring was %v; commands:\n%s", stack, monitoring, cmds)
			}
			_, afterUp, _ := strings.Cut(cmds, "up -d")
			if strings.Contains(afterUp, "openmetrics_allowed_clients aiquila-prometheus") != (monitoring && stack.HasNextcloud()) {
				t.Errorf("%s: monitoring was %v; wrong /metrics allowlist step after the start:\n%s", stack, monitoring, afterUp)
			}
			if strings.Contains(afterUp, "restart prometheus") != monitoring {
				t.Errorf("%s: monitoring was %v; a running Prometheus must reload its new config:\n%s", stack, monitoring, afterUp)
			}
			if _, err := ssh.ReadFile(prometheusConfigPath); (err == nil) != monitoring {
				t.Errorf("%s: monitoring was %v, Prometheus config upload: %v", stack, monitoring, err)
			}
		}
	}
}

func TestRebuildTurnsMonitoringOnAndOff(t *testing.T) {
	// A server from before the stack had monitoring: no GRAFANA_PASSWORD yet.
	env := oldEnv(t, upgrade.StackFull)
	pw := upgrade.ParseEnv(env).Get("GRAFANA_PASSWORD")
	d := deployed{upgrade.Template(upgrade.StackFull), strings.ReplaceAll(env, "GRAFANA_PASSWORD="+pw+"\n", ""), false, ""}
	ssh, out, err := rebuildOn(t, d, map[string]string{"monitoring": "true"})
	if err != nil {
		t.Fatal(err)
	}
	got, _ := ssh.ReadFile("/opt/aiquila/.env")
	if len(upgrade.ParseEnv(got).Get("GRAFANA_PASSWORD")) != 32 || !strings.Contains(out, "https://mcp.example.com/grafana") {
		t.Errorf("no Grafana password or URL; output:\n%s", out)
	}

	ssh, _, err = rebuildOn(t, deployed{d.compose, env, true, ""}, map[string]string{"monitoring": "false"})
	if err != nil {
		t.Fatal(err)
	}
	cmds := strings.Join(ssh.Commands(), "\n")
	if !strings.Contains(cmds, "--profile monitoring rm -sf node-exporter cadvisor prometheus grafana") || strings.Contains(cmds, "--profile monitoring up") {
		t.Errorf("monitoring was not removed; commands:\n%s", cmds)
	}
}

func TestRebuildKeepsTheNextcloudAndMCPImages(t *testing.T) {
	old := strings.ReplaceAll(upgrade.RenderCompose(upgrade.StackFull, "0.7.1"), "nextcloud:35-apache", "nextcloud:34-apache")
	ssh, _, err := rebuildOn(t, deployed{old, oldEnv(t, upgrade.StackFull), false, ""}, nil)
	if err != nil {
		t.Fatal(err)
	}
	compose, _ := ssh.ReadFile("/opt/aiquila/docker-compose.yml")
	images, _ := upgrade.ServiceImages(compose)
	if images["nc"] != "nextcloud:34-apache" || images["nc-cron"] != "nextcloud:34-apache" || upgrade.MCPImageTag(compose) != "0.7.1" {
		t.Errorf("images = %v", images)
	}
}

func TestRebuildRotatesTheFullStacksMCPSecrets(t *testing.T) {
	env := oldEnv(t, upgrade.StackFull)
	ssh, _, err := rebuildOn(t, deployed{upgrade.Template(upgrade.StackFull), env, false, ""}, map[string]string{"rotate-secrets": "true"})
	if err != nil {
		t.Fatal(err)
	}
	got, _ := ssh.ReadFile("/opt/aiquila/.env")
	was, is := upgrade.ParseEnv(env), upgrade.ParseEnv(got)
	for k, rotated := range map[string]bool{"MCP_AUTH_SECRET": true, "MCP_REGISTRATION_TOKEN": true, "MCP_CREDENTIAL_KEY": false, "POSTGRES_PASSWORD": false, "NC_MCP_PASSWORD": false, "GRAFANA_PASSWORD": false} {
		if (was.Get(k) != is.Get(k)) != rotated || is.Get(k) == "" {
			t.Errorf("%s: rotated = %v, want %v", k, was.Get(k) != is.Get(k), rotated)
		}
	}
}

// Each of these would break or replace a running deployment.
func TestRebuildRefusesBeforeWriting(t *testing.T) {
	full, nc := upgrade.Template(upgrade.StackFull), upgrade.Template(upgrade.StackNextcloud)
	fullEnv, ncEnv := oldEnv(t, upgrade.StackFull), oldEnv(t, upgrade.StackNextcloud)
	for name, c := range map[string]struct {
		d     deployed
		flags map[string]string
		want  string
	}{
		"foreign compose file": {deployed{compose: "services:\n  web:\n    image: nginx\n"}, nil, "not a stack provisioned"},
		"compose file lost":    {deployed{env: ncEnv}, nil, "docker-compose.yml is missing"},
		".env lost":            {deployed{compose: full}, nil, ".env is missing"},
		"older PostgreSQL":     {deployed{compose: strings.ReplaceAll(full, "postgres:18.7", "postgres:17.2"), env: fullEnv}, nil, "Upgrading PostgreSQL"},
		"other MCP domain":     {deployed{compose: full, env: fullEnv}, map[string]string{"domain": "new.example.com"}, "MCP_DOMAIN"},
		"other NC domain":      {deployed{compose: nc, env: ncEnv}, map[string]string{"domain": "new.example.com"}, "NC_DOMAIN"},
		"nothing to rotate":    {deployed{compose: nc, env: ncEnv}, map[string]string{"rotate-secrets": "true"}, "--rotate-secrets"},
		"mcp without a URL":    {deployed{compose: upgrade.Template(upgrade.StackMCP), env: oldEnv(t, upgrade.StackMCP)}, nil, "--nc-url"},
	} {
		t.Run(name, func(t *testing.T) {
			ssh, _, err := rebuildOn(t, c.d, c.flags)
			if err == nil || !strings.Contains(err.Error(), c.want) {
				t.Errorf("err = %v, want one naming %q", err, c.want)
			}
			if wroteAnything(ssh) {
				t.Error("rebuild changed the server")
			}
		})
	}
	if _, err := rebuildStack(full, fullEnv, "mcp"); err == nil {
		t.Error("a config file for another stack was accepted")
	}
}
