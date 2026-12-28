// SPDX-License-Identifier: MIT

package main

import (
	"strings"
	"testing"

	"github.com/elgorro/aiquila/hetzner/internal/sshtest"
	"github.com/elgorro/aiquila/hetzner/internal/upgrade"
)

const watchtowerService = "  watchtower:\n    image: nickfedor/watchtower:1.24.3\n"

// upgradeOn runs upgrade --noconfirm to 0.7.4 against an MCP server on 0.7.3.
func upgradeOn(t *testing.T, compose, override string) (*sshtest.Server, string, error) {
	t.Helper()
	api := fakeHetzner(t)
	servers(api, serverJSON(1, "aiq", "running"))
	ssh, key := fakeSSH(t)
	env := oldEnv(t, upgrade.StackMCP)
	upgraded := false
	ssh.Handle = (&fakeJobs{t: t}).handle(func(cmd string) sshtest.Result {
		cmd = strings.TrimPrefix(cmd, "cd /opt/aiquila && ")
		out := ""
		switch {
		case cmd == "cat docker-compose.yml":
			out = compose
		case cmd == "cat .env":
			out = env
		case strings.HasPrefix(cmd, "for f in compose.override.yml") && override != "":
			out = "docker-compose.override.yml\n"
		case cmd == "cat 'docker-compose.override.yml'":
			out = override
		case strings.Contains(cmd, "package.json"):
			out = "0.7.3\n"
			if upgraded {
				out = "0.7.4\n"
			}
		case strings.Contains(cmd, ".State.Health.Status"):
			out = "healthy\n"
		case strings.Contains(cmd, "up -d --no-deps mcp"):
			upgraded = true
		}
		return sshtest.Result{Output: out}
	})
	cmd := buildUpgradeCmd()
	t.Cleanup(func() { buildUpgradeCmd() }) // resets the flag variables
	for k, v := range map[string]string{"name": "aiq", "ssh-key": key, "version": "0.7.4", "noconfirm": "true"} {
		if err := cmd.Flags().Set(k, v); err != nil {
			t.Fatal(err)
		}
	}
	out, err := stdout(t, func() error { return runUpgrade(cmd, nil) })
	return ssh, out, err
}

func TestUpgradeStopsBeforeDroppingAHandAddedService(t *testing.T) {
	compose := strings.Replace(upgrade.RenderCompose(upgrade.StackMCP, "0.7.3"), "services:\n", "services:\n"+watchtowerService, 1)
	ssh, _, err := upgradeOn(t, compose, "")
	if err == nil || !strings.Contains(err.Error(), "watchtower") {
		t.Fatalf("err = %v", err)
	}
	cmds := strings.Join(ssh.Commands(), "\n")
	if wroteAnything(ssh) || strings.Contains(cmds, "docker pull") || strings.Contains(cmds, "backups/") {
		t.Errorf("it changed the server first:\n%s", cmds)
	}
}

func TestUpgradeKeepsAndBacksUpTheOverrideFile(t *testing.T) {
	ssh, out, err := upgradeOn(t, upgrade.RenderCompose(upgrade.StackMCP, "0.7.3"), "services:\n"+watchtowerService)
	if err != nil {
		t.Fatalf("%v\n%s", err, out)
	}
	if !strings.Contains(unquoteScripts(ssh.Commands()), "cp -p '.env' 'docker-compose.yml' 'docker-compose.override.yml' /opt/aiquila/backups/") {
		t.Errorf("the override file is not backed up:\n%s", strings.Join(ssh.Commands(), "\n"))
	}
	if _, err := ssh.ReadFile("/opt/aiquila/docker-compose.override.yml"); err == nil {
		t.Error("upgrade wrote the override file")
	}
	if compose, _ := ssh.ReadFile("/opt/aiquila/docker-compose.yml"); upgrade.MCPImageTag(compose) != "0.7.4" {
		t.Errorf("MCP image tag %q", upgrade.MCPImageTag(compose))
	}
}

// With the image set in the override file the container would stay on it, and
// the upgrade would only fail once it verifies the version.
func TestUpgradeStopsWhenTheOverrideFileSetsTheMCPImage(t *testing.T) {
	ssh, _, err := upgradeOn(t, upgrade.RenderCompose(upgrade.StackMCP, "0.7.3"), "services:\n  mcp:\n    image: aiquila-mcp:dev\n")
	if err == nil || !strings.Contains(err.Error(), "aiquila-mcp:dev") || wroteAnything(ssh) {
		t.Errorf("err = %v, wrote = %v", err, wroteAnything(ssh))
	}
}

func TestRebuildStopsBeforeReplacingAVolume(t *testing.T) {
	compose := strings.Replace(upgrade.Template(upgrade.StackFull), "name: aiq-full_nc_db_data", "name: my_db", 1)
	ssh, _, err := rebuildOn(t, deployed{compose, oldEnv(t, upgrade.StackFull), false, ""}, nil)
	if err == nil || !strings.Contains(err.Error(), "nc_db_data") || wroteAnything(ssh) {
		t.Errorf("err = %v, wrote = %v", err, wroteAnything(ssh))
	}
}

func TestImagesHoldsAnImageTheOverrideFileSets(t *testing.T) {
	tmpl := upgrade.RenderCompose(upgrade.StackFull, "0.7.4")
	images, _ := upgrade.ServiceImages(tmpl)
	old := strings.Replace(tmpl, "image: "+images["traefik"], "image: traefik:v3.7.0", 1)
	drift, err := upgrade.ImageDrift(old, tmpl)
	if err != nil {
		t.Fatal(err)
	}
	p := &upgradePlan{oldCompose: old, applyImages: true, images: drift, running: map[string]bool{"traefik": true},
		overlays: []upgrade.Overlay{{Name: "docker-compose.override.yml", Content: "services:\n  traefik:\n    image: traefik:v3.6.0\n"}}}
	if err := p.holdOverlayImages(tmpl); err != nil {
		t.Fatal(err)
	}
	if _, err := p.selectImages(tmpl); err != nil {
		t.Fatal(err)
	}
	if len(p.recreate) != 0 || !strings.Contains(imagePlan(p), "your override file sets traefik:v3.6.0") {
		t.Errorf("recreate %v\n%s", p.recreate, imagePlan(p))
	}
}

func TestLocalPlanNamesSettingsAndAddedServices(t *testing.T) {
	names := strings.Split("a b c d e f g h i j", " ")
	out := localPlan(upgrade.LocalChanges{
		Settings: []upgrade.ServiceSettings{{Service: "nc", Settings: names}},
		Added:    []upgrade.AddedService{{Service: "nc-cron"}, {Service: "grafana", Profiled: true}},
	}, "started by the next deploy")
	if !strings.Contains(out, "nc: a, b, c, d, e, f, g, h, and 2 more") || !strings.Contains(out, "started by the next deploy: nc-cron\n") {
		t.Errorf("plan:\n%s", out)
	}
	if localPlan(upgrade.LocalChanges{}, "") != "" {
		t.Error("an unedited server has something to report")
	}
}

// Emptying the wrong volume on a rollback would leave the real state behind.
func TestMCPStateVolumeFollowsTheOverrideFile(t *testing.T) {
	o := upgrade.Overlay{Name: "docker-compose.override.yml", Content: "volumes:\n  mcp_state:\n    name: my-state\n"}
	if got := mcpStateVolume(upgrade.Template(upgrade.StackFull), upgrade.StackFull, o); got != "my-state" {
		t.Errorf("volume %q, want my-state", got)
	}
}
