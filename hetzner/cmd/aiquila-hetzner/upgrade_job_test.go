// SPDX-License-Identifier: MIT

package main

import (
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/elgorro/aiquila/hetzner/internal/provision"
	"github.com/elgorro/aiquila/hetzner/internal/sshtest"
	"github.com/elgorro/aiquila/hetzner/internal/upgrade"
	xssh "golang.org/x/crypto/ssh"
)

// fakeJobs plays systemd on the fake server: it answers the commands that
// start and follow a step, and passes everything else on.
type fakeJobs struct {
	t       *testing.T
	mu      sync.Mutex                              // a dropped connection's handler can still run next to the new one's
	started []string                                // steps in the order they first started
	results map[string]*sshtest.Result              // by step; nil means it vanished
	onStart func(step string)                       // before the start command answers
	onPoll  func(step string, n int) (running bool) // n counts from 1
	polls   map[string]int
}

var (
	startRe = regexp.MustCompile(`(?s)printf %s (.*) > \S+\.sh && systemd-run .*--unit=aiquila-upgrade-[0-9TZ]+-(\S+) `)
	pollRe  = regexp.MustCompile(`systemctl is-active --quiet aiquila-upgrade-[0-9TZ]+-(\S+);.*tail -c \+(\d+)`)
)

func unquoteScripts(cmds []string) string {
	return strings.ReplaceAll(strings.Join(cmds, "\n"), `'\''`, "'")
}

func (f *fakeJobs) handle(next func(string) sshtest.Result) func(string) sshtest.Result {
	oldPoll := jobPoll
	jobPoll = time.Millisecond
	f.t.Cleanup(func() { jobPoll = oldPoll })
	f.results, f.polls = map[string]*sshtest.Result{}, map[string]int{}
	return func(cmd string) sshtest.Result {
		f.mu.Lock()
		defer f.mu.Unlock()
		if m := startRe.FindStringSubmatch(cmd); m != nil {
			step := m[2]
			if _, again := f.results[step]; !again {
				f.started = append(f.started, step)
				res := next(unquoteScripts([]string{m[1]}))
				f.results[step] = &res
			}
			if f.onStart != nil {
				f.onStart(step)
			}
			return sshtest.Result{}
		}
		if m := pollRe.FindStringSubmatch(cmd); m != nil {
			step := m[1]
			f.polls[step]++
			running := f.onPoll != nil && f.onPoll(step, f.polls[step])
			res := f.results[step]
			if res == nil {
				return sshtest.Result{Output: "gone\n"}
			}
			state, log := strconv.Itoa(int(res.Exit)), res.Output
			if running {
				state, log = "running", log[:len(log)/2]
			}
			from, _ := strconv.Atoi(m[2])
			return sshtest.Result{Output: state + "\n" + log[min(from-1, len(log)):]}
		}
		return next(cmd)
	}
}

// fullUpgrade runs upgrade --noconfirm from 0.7.3 to 0.7.4 on a full stack.
// change adjusts the fakes; answer, when it returns true, replaces an answer.
func fullUpgrade(t *testing.T, compose string, flags map[string]string, change func(*sshtest.Server, *fakeJobs), answer func(cmd string) (string, bool)) (*sshtest.Server, *fakeJobs, string, error) {
	t.Helper()
	api := fakeHetzner(t)
	servers(api, serverJSON(1, "aiq", "running"))
	ssh, key := fakeSSH(t)
	env := oldEnv(t, upgrade.StackFull)
	jobs := &fakeJobs{t: t}
	app, mcp := "0.7.3", "0.7.3"
	ssh.Handle = jobs.handle(func(cmd string) sshtest.Result {
		if answer != nil {
			if out, ok := answer(cmd); ok {
				return sshtest.Result{Output: out}
			}
		}
		out := ""
		switch {
		case strings.HasSuffix(cmd, "&& cat docker-compose.yml"):
			out = compose
		case strings.HasSuffix(cmd, "&& cat .env"):
			out = env
		case strings.Contains(cmd, "ps --services"):
			out = "nc\nnc-db\nmcp\ntraefik\ncrowdsec\n"
		case strings.Contains(cmd, "{{.Service}} {{.State}}"):
			out = "traefik running\n"
		case strings.Contains(cmd, "docker inspect") && strings.Contains(cmd, "aiq-nc-db"):
			out = `[{"Type":"volume","Name":"aiq-full_nc_db_data","Destination":"/var/lib/postgresql"}]` + "\nPG_MAJOR=18\nPGDATA=/var/lib/postgresql/18/docker\n"
		case strings.Contains(cmd, "Config.Labels") && strings.Contains(cmd, "aiq-mcp"):
			out = "on\n"
		case strings.Contains(cmd, "occ status"):
			out = `{"installed":true,"versionstring":"35.0.1","maintenance":false,"needsDbUpgrade":false}`
		case strings.Contains(cmd, "occ app:list"):
			out = fmt.Sprintf(`{"enabled":{"aiquila":%q},"disabled":{}}`, app)
		case strings.Contains(cmd, "package.json"):
			out = mcp + "\n"
		case strings.Contains(cmd, ".State.Health.Status"):
			out = "healthy\n"
		case strings.Contains(cmd, "occ upgrade"):
			app = "0.7.4"
			out = "Package installed\nUpdating <aiquila> ...\nUpdate successful\n"
		case strings.Contains(cmd, "up -d --no-deps mcp"):
			mcp = "0.7.4"
		}
		return sshtest.Result{Output: out}
	})
	if change != nil {
		change(ssh, jobs)
	}
	cmd := buildUpgradeCmd()
	t.Cleanup(func() { buildUpgradeCmd() }) // resets the flag variables
	all := map[string]string{"name": "aiq", "ssh-key": key, "version": "0.7.4", "noconfirm": "true"}
	for k, v := range flags {
		all[k] = v
	}
	for k, v := range all {
		if err := cmd.Flags().Set(k, v); err != nil {
			t.Fatal(err)
		}
	}
	out, err := stdout(t, func() error { return runUpgrade(cmd, nil) })
	return ssh, jobs, out, err
}

func TestUpgradeSurvivesDropsWithoutRepeatingAStep(t *testing.T) {
	old := upgrade.RenderCompose(upgrade.StackFull, "0.7.3")
	for name, change := range map[string]func(*sshtest.Server, *fakeJobs){
		"no drop": nil,
		"while a step starts": func(s *sshtest.Server, j *fakeJobs) {
			dropped := map[string]bool{}
			j.onStart = func(step string) {
				if !dropped[step] {
					dropped[step] = true
					s.Drop()
				}
			}
		},
		"during occ upgrade": func(s *sshtest.Server, j *fakeJobs) {
			j.onPoll = func(step string, n int) bool {
				if step == "app" && n == 2 {
					s.Drop()
				}
				return n < 4
			}
		},
		"while verifying": func(s *sshtest.Server, _ *fakeJobs) {
			next, dropped := s.Handle, false
			s.Handle = func(cmd string) sshtest.Result {
				if strings.Contains(cmd, ".State.Health.Status") && !dropped {
					dropped = true
					s.Drop()
				}
				return next(cmd)
			}
		},
	} {
		t.Run(name, func(t *testing.T) {
			ssh, jobs, out, err := fullUpgrade(t, old, nil, change, nil)
			if err != nil {
				t.Fatalf("%v\n%s", err, out)
			}
			if got := strings.Join(jobs.started, " "); got != "backup app mcp" {
				t.Errorf("steps = %q", got)
			}
			if n := strings.Count(out, "Update successful"); n != 1 || !strings.Contains(out, "  Updating <aiquila> ...\n") {
				t.Errorf("the log of occ upgrade is shown %d times or not whole:\n%s", n, out)
			}
			if compose, _ := ssh.ReadFile("/opt/aiquila/docker-compose.yml"); upgrade.MCPImageTag(compose) != "0.7.4" {
				t.Errorf("MCP image tag %q", upgrade.MCPImageTag(compose))
			}
			if name != "no drop" && !strings.Contains(out, "reconnecting") {
				t.Error("nothing dropped, so this tested nothing")
			}
		})
	}
}

func TestUpgradeStopsWhenItCannotReconnect(t *testing.T) {
	_, jobs, _, err := fullUpgrade(t, upgrade.RenderCompose(upgrade.StackFull, "0.7.3"), nil, func(s *sshtest.Server, j *fakeJobs) {
		var down atomic.Bool
		provision.Dial = func(network, addr string, cfg *xssh.ClientConfig) (*xssh.Client, error) {
			if down.Load() {
				// The one dial error WaitAndDial does not retry for minutes.
				return nil, &provision.HostKeyChangedError{Host: "203.0.113.10"}
			}
			return s.Dial(network, addr, cfg)
		}
		j.onPoll = func(step string, _ int) bool {
			if step == "app" {
				down.Store(true)
				s.Drop()
			}
			return false
		}
	}, nil)
	if !connectionLost(err) {
		t.Fatalf("err = %v", err)
	}
	if got := strings.Join(jobs.started, " "); got != "backup app" {
		t.Errorf("steps = %q", got)
	}
	msg := interruptedSteps(&remoteJob{unit: "aiquila-upgrade-X-app", base: "/b/X/app"}, "/b/X")
	for _, want := range []string{"systemctl status aiquila-upgrade-X-app", "/b/X/app.log", "same upgrade command again", "Backup from before the upgrade: /b/X"} {
		if !strings.Contains(msg, want) {
			t.Errorf("the message lacks %q:\n%s", want, msg)
		}
	}
	if strings.Contains(msg, "roll back") || strings.Contains(interruptedSteps(nil, "/b/X"), "systemctl") {
		t.Error("the message offers a rollback, or a step when none runs")
	}
}

func TestUpgradeReportsAStepThatFailsOrVanishes(t *testing.T) {
	for want, result := range map[string]*sshtest.Result{
		"exit status 1":          {Output: "occ upgrade failed\n", Exit: 1},
		"ended without a result": nil,
	} {
		_, jobs, out, err := fullUpgrade(t, upgrade.RenderCompose(upgrade.StackFull, "0.7.3"), nil, func(_ *sshtest.Server, j *fakeJobs) {
			j.onStart = func(step string) {
				if step == "app" {
					j.results[step] = result
				}
			}
		}, nil)
		if err == nil || !strings.Contains(err.Error(), want) || !strings.Contains(err.Error(), "/app.log") {
			t.Errorf("err = %v, want %q", err, want)
		}
		if got := strings.Join(jobs.started, " "); got != "backup app" || !strings.Contains(out, "To roll back") {
			t.Errorf("steps = %q, output:\n%s", got, out)
		}
	}
}

func TestUpgradeWaitsForAnEarlierStep(t *testing.T) {
	ssh, jobs, _, err := fullUpgrade(t, upgrade.RenderCompose(upgrade.StackFull, "0.7.3"), nil, nil, func(cmd string) (string, bool) {
		return "aiquila-upgrade-20261228T100000Z-app.service loaded active running /bin/bash\n", strings.Contains(cmd, "systemctl list-units")
	})
	if err == nil || !strings.Contains(err.Error(), "/opt/aiquila/backups/20261228T100000Z/app.log") || wroteAnything(ssh) || len(jobs.started) > 0 {
		t.Errorf("err = %v, steps = %q", err, jobs.started)
	}
}

// After an interrupted upgrade the files are the new ones already, and only
// the containers show what is left to do.
func TestRerunFinishesAnInterruptedUpgrade(t *testing.T) {
	current := upgrade.RenderCompose(upgrade.StackFull, "0.7.4")
	images, err := upgrade.ServiceImages(current)
	if err != nil {
		t.Fatal(err)
	}
	for name, c := range map[string]struct{ bans, traefik, images, want string }{
		"bans not enforced yet":     {"off", images["traefik"], "false", "backup app crowdsec-1 crowdsec-2 mcp"},
		"bans enforced already":     {"on", images["traefik"], "false", "backup app mcp"},
		"an image not recreated":    {"on", "traefik:v3.0.0", "true", "backup app mcp images"},
		"the same without --images": {"on", "traefik:v3.0.0", "false", "backup app mcp"},
		"a newer image":             {"on", "traefik:v99.0.0", "true", "backup app mcp"},
	} {
		t.Run(name, func(t *testing.T) {
			_, jobs, out, err := fullUpgrade(t, current, map[string]string{"images": c.images}, nil, func(cmd string) (string, bool) {
				switch {
				case strings.Contains(cmd, "Config.Labels") && strings.Contains(cmd, "aiq-mcp"):
					return c.bans + "\n", true
				case strings.Contains(cmd, "com.docker.compose.service"):
					return "traefik " + c.traefik + "\nnc-db postgres:16\n", true
				}
				return "", false
			})
			if err != nil {
				t.Fatalf("%v\n%s", err, out)
			}
			if got := strings.Join(jobs.started, " "); got != c.want {
				t.Errorf("steps = %q, want %q\n%s", got, c.want, out)
			}
		})
	}
}

// server is a directory standing in for the server, to run the real shell
// commands in: systemd-run starts the script in the foreground.
func shellServer(t *testing.T, docker string) (run func(string) (string, int), dir string) {
	t.Helper()
	dir = t.TempDir()
	bin := filepath.Join(dir, "bin")
	for name, body := range map[string]string{
		"systemd-run": `echo run >> "$ROOT/starts"; while [ "${1#--}" != "$1" ]; do shift; done; "$@"`,
		"systemctl":   `[ -e "$ROOT/active" ]`,
		"docker":      docker,
	} {
		if err := os.MkdirAll(bin, 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(filepath.Join(bin, name), []byte("#!/bin/bash\n"+body+"\n"), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	return func(script string) (string, int) {
		cmd := exec.Command("bash", "-c", strings.ReplaceAll(script, stackDir, dir))
		cmd.Env = append(os.Environ(), "ROOT="+dir, "PATH="+bin+":"+os.Getenv("PATH"))
		out, err := cmd.CombinedOutput()
		var exit *exec.ExitError
		if err != nil && !errors.As(err, &exit) {
			t.Fatal(err)
		}
		return string(out), cmd.ProcessState.ExitCode()
	}, dir
}

func TestJobCommandsInARealShell(t *testing.T) {
	run, dir := shellServer(t, "")
	j := remoteJob{unit: "aiquila-upgrade-X-app", base: stackDir + "/app"}
	if out, _ := run(j.pollCmd(0)); out != "gone\n" {
		t.Errorf("before the start: %q", out)
	}
	script := "echo 'it'\\''s' \"$HOME\" >&2\n{ false; } || { echo ünd; exit 7; }\necho not reached"
	for range 2 {
		if out, code := run(j.startCmd(script)); code != 0 || out != "" {
			t.Fatalf("start: %q, exit %d", out, code)
		}
	}
	if b, _ := os.ReadFile(filepath.Join(dir, "starts")); string(b) != "run\n" {
		t.Errorf("started %d times", strings.Count(string(b), "run"))
	}
	out, _ := run(j.pollCmd(0))
	if !strings.HasPrefix(out, "7\nit's ") || !strings.HasSuffix(out, "\nünd\n") {
		t.Errorf("poll: %q", out)
	}
	_, log, _ := strings.Cut(out, "\n")
	if out, _ := run(j.pollCmd(len(log) - len("ünd\n"))); out != "7\nünd\n" {
		t.Errorf("poll from an offset: %q", out)
	}
	_ = os.Remove(filepath.Join(dir, "app.exit"))
	_ = os.WriteFile(filepath.Join(dir, "active"), nil, 0o644)
	if out, _ := run(j.pollCmd(len(log))); out != "running\n" {
		t.Errorf("while it runs: %q", out)
	}
}

func TestAppScriptRestoresTheOldAppByItself(t *testing.T) {
	compose := func(args string) string { return "docker compose " + args }
	for name, c := range map[string]struct {
		fail string
		code int
		want []string
	}{
		"success":           {"nothing", 0, []string{"curl", "php occ upgrade", "app:enable"}},
		"the package fails": {"curl", 1, []string{"curl", "test -d", "maintenance:mode --off"}},
		"occ upgrade fails": {"php occ upgrade", 1, []string{"curl", "php occ upgrade", "test -d", "maintenance:mode --off"}},
		"enabling fails":    {"app:enable", 1, []string{"curl", "php occ upgrade", "app:enable"}},
	} {
		run, dir := shellServer(t, `for k in curl "test -d" "php occ upgrade" app:enable "maintenance:mode --off"; do
  case "$*" in *"$k"*) echo "$k" >> "$ROOT/calls"; [ "$k" != "`+c.fail+`" ]; exit;; esac
done`)
		out, code := run(appScript(compose, "0.7.4"))
		calls, _ := os.ReadFile(filepath.Join(dir, "calls"))
		if got := strings.Split(strings.TrimSpace(string(calls)), "\n"); code != c.code || strings.Join(got, "|") != strings.Join(c.want, "|") {
			t.Errorf("%s: exit %d, calls %q\n%s", name, code, got, out)
		}
	}
	// Without this occ upgrade installs the newest App Store version (#1314).
	if s := appScript(compose, "0.7.4"); !strings.Contains(s, "-e NC_appstoreenabled=0 nc php occ upgrade") {
		t.Errorf("occ upgrade runs with the App Store on:\n%s", s)
	}
	// The copy an earlier upgrade left must not be what a failed download restores.
	if s := appScript(compose, "0.7.4"); strings.Index(s, "rm -rf /var/www/aiquila.rollback") > strings.Index(s, "curl") {
		t.Error("a stale rollback copy is removed only after the download")
	}
}

// Nextcloud would accept the older app on the migrated database and report
// success, so the CLI has to refuse (#1314).
func TestUpgradeRefusesToDowngrade(t *testing.T) {
	for name, c := range map[string]struct{ app, mcp, tag, want string }{
		"newer app":               {"0.7.6", "0.7.3", "0.7.3", "the AIquila app is on 0.7.6, newer"},
		"newer MCP server":        {"0.7.3", "0.7.10", "0.7.3", "the MCP server is on 0.7.10, newer"},
		"both, the newest wins":   {"0.7.5", "0.7.6", "0.7.3", "use --version 0.7.6 or later"},
		"stopped MCP, newer file": {"0.7.3", "", "0.7.6", "the MCP server is on 0.7.6, newer"},
	} {
		t.Run(name, func(t *testing.T) {
			_, jobs, out, err := fullUpgrade(t, upgrade.RenderCompose(upgrade.StackFull, c.tag), nil, nil, func(cmd string) (string, bool) {
				switch {
				case strings.Contains(cmd, "occ app:list"):
					return fmt.Sprintf(`{"enabled":{"aiquila":%q},"disabled":{}}`, c.app), true
				case strings.Contains(cmd, "package.json"):
					return c.mcp + "\n", true
				}
				return "", false
			})
			if err == nil || !strings.Contains(err.Error(), c.want) {
				t.Errorf("err = %v, want %q\n%s", err, c.want, out)
			}
			if len(jobs.started) > 0 {
				t.Errorf("steps ran: %q", jobs.started)
			}
		})
	}
	for _, tag := range []string{"0.7.4", "0.7.10", "latest"} {
		p := &upgradePlan{stack: upgrade.StackFull, tag: tag, appFrom: "0.7.4", mcpFrom: "0.7.4"}
		if err := p.downgrade(); err != nil {
			t.Errorf("0.7.4 to %s: %v", tag, err)
		}
	}
}
