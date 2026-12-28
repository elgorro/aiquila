// SPDX-License-Identifier: MIT

package main

import (
	"errors"
	"fmt"
	"os"
	"path"
	"strconv"
	"strings"
	"time"

	"github.com/elgorro/aiquila/hetzner/internal/provision"
	xssh "golang.org/x/crypto/ssh"
)

// jobUnitPrefix starts the name of every systemd unit upgrade creates:
// aiquila-upgrade-<backup directory>-<step>.
const jobUnitPrefix = "aiquila-upgrade-"

// jobPoll is the time between two looks at a running step.
var jobPoll = time.Second

// jobMisses is how often in a row a step may look neither running nor finished
// before it counts as gone. One such look is normal just as it starts or ends.
const jobMisses = 5

// remoteJob is a step that runs on the server as a systemd unit of its own, so
// that it does not depend on the SSH connection. Its script, log and exit
// status are files next to the backup.
type remoteJob struct {
	unit string
	base string // path of the files without their extension
}

func (j remoteJob) log() string { return j.base + ".log" }

// startCmd starts the script once, however often the command itself runs: only
// the first call can create the .started file.
func (j remoteJob) startCmd(script string) string {
	file := "cd " + stackDir + "\n(\n" + script + "\n) > " + j.log() + " 2>&1 < /dev/null\n" +
		"echo $? > " + j.base + ".exit.new && mv " + j.base + ".exit.new " + j.base + ".exit\n"
	return "if (set -C; : > " + j.base + ".started) 2>/dev/null; then " +
		"printf %s " + shellQuote(file) + " > " + j.base + ".sh && " +
		// A system unit has no HOME, which docker needs to find its config.
		"systemd-run --quiet --collect --unit=" + j.unit + " --setenv=HOME=/root /bin/bash " + j.base + ".sh; fi 2>&1"
}

// pollCmd prints the exit status, "running" or "gone", then the log from
// offset. The state is read first: with an exit status the log is complete.
func (j remoteJob) pollCmd(offset int) string {
	return fmt.Sprintf("if [ -e %[1]s.exit ]; then cat %[1]s.exit; elif systemctl is-active --quiet %[2]s; then echo running; else echo gone; fi; "+
		"tail -c +%[3]d %[1]s.log 2>/dev/null || true", j.base, j.unit, offset+1)
}

// job runs script, a list of shell commands, as a step on the server and
// prints its output as it comes. A dropped connection does not affect the
// step: following it goes on after reconnecting.
func (r *remote) job(name, script string) error {
	j := remoteJob{unit: jobUnitPrefix + path.Base(r.jobDir) + "-" + name, base: r.jobDir + "/" + name}
	r.current = &j
	err := r.ssh.Do(func(c *xssh.Client) error {
		// RunCommandInput because RunCommand's errors quote the whole script.
		_, err := provision.RunCommandInput(c, j.startCmd(script), "")
		return err
	})
	if err != nil {
		if !connectionLost(err) {
			r.current = nil
		}
		return fmt.Errorf("start the step %q: %w", name, err)
	}

	offset, misses := 0, 0
	rest := "" // the last line, while it is incomplete
	for {
		out, err := r.ssh.Run(j.pollCmd(offset))
		if connectionLost(err) {
			return err
		}
		state, log, _ := strings.Cut(out, "\n")
		if err != nil {
			state = "gone" // a server going down kills the poll too
		} else {
			offset += len(log)
			rest += log
			if i := strings.LastIndexByte(rest, '\n'); i >= 0 {
				fmt.Print(indent(rest[:i]))
				rest = rest[i+1:]
			}
		}
		switch code, convErr := strconv.Atoi(state); {
		case convErr == nil:
			fmt.Print(indent(rest))
			r.current = nil
			if code != 0 {
				return fmt.Errorf("the step %q failed with exit status %d (log on the server: %s)", name, code, j.log())
			}
			return nil
		case state == "running":
			misses = 0
		default:
			if misses++; misses >= jobMisses {
				r.current = nil
				return fmt.Errorf("the step %q ended without a result, for example because the server restarted (log on the server: %s)", name, j.log())
			}
		}
		time.Sleep(jobPoll)
	}
}

func connectionLost(err error) bool {
	var lost *provision.LostError
	return errors.As(err, &lost)
}

// checkNoRunningJob stops when a step of an earlier upgrade still runs.
func checkNoRunningJob(r *remote) error {
	out, err := r.run("systemctl list-units --plain --no-legend --state=active,activating '" + jobUnitPrefix + "*'")
	if err != nil {
		return fmt.Errorf("look for a running upgrade: %w", err)
	}
	f := strings.Fields(out)
	if len(f) == 0 {
		return nil
	}
	unit := strings.TrimSuffix(f[0], ".service")
	backup, step, _ := strings.Cut(strings.TrimPrefix(unit, jobUnitPrefix), "-")
	return fmt.Errorf("an earlier upgrade is still running on the server (%s) — wait for it to finish, then try again; its log: %s/backups/%s/%s.log",
		unit, stackDir, backup, step)
}

// printInterrupted says how to go on after the connection was lost for good.
// It names no rollback commands: they could collide with the running step.
func printInterrupted(r *remote, dir string) {
	fmt.Fprint(os.Stderr, interruptedSteps(r.current, dir))
}

func interruptedSteps(j *remoteJob, dir string) string {
	var b strings.Builder
	b.WriteString("\nThe upgrade is not complete.\n")
	if j != nil {
		b.WriteString("The current step does not need the connection and runs to its end on the server:\n")
		fmt.Fprintf(&b, "  state: systemctl status %s\n  log:   %s\n", j.unit, j.log())
	}
	b.WriteString("Once the server is reachable again, run the same upgrade command again. It does what\n")
	b.WriteString("is left, or stops and says so while the step is still running.\n")
	b.WriteString("If your own IP address changed, the firewall may block SSH until you allow the new one.\n")
	fmt.Fprintf(&b, "Backup from before the upgrade: %s\n", dir)
	return b.String()
}
