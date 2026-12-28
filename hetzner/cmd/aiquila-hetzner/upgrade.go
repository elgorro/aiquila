// SPDX-License-Identifier: MIT

package main

import (
	"bufio"
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"time"

	hcloudclient "github.com/elgorro/aiquila/hetzner/internal/hcloud"
	"github.com/elgorro/aiquila/hetzner/internal/provision"
	"github.com/elgorro/aiquila/hetzner/internal/upgrade"
	"github.com/spf13/cobra"
	xssh "golang.org/x/crypto/ssh"
)

var (
	upgradeName        string
	upgradeToken       string
	upgradeSSHKey      string
	upgradeVersion     string
	upgradeKeepBackups int
	upgradeDryRun      bool
	upgradeNoConfirm   bool
	upgradeImages      bool
)

const (
	stackDir = "/opt/aiquila"
	// Free space the backup and the new images need, per filesystem.
	minFreeKB = 2 * 1024 * 1024
)

func buildUpgradeCmd() *cobra.Command {
	cmd := &cobra.Command{
		Use:   "upgrade",
		Short: "Upgrade the MCP server and the AIquila app of an existing deployment",
		Long: `Bring a deployment to a new AIquila release without editing files by hand.

Over SSH it checks the server, backs up the database, the Nextcloud config and
app, the MCP state and the .env / docker-compose.yml, adds the configuration
the release needs (keeping every existing value), then upgrades only the MCP
server and the AIquila app. Nextcloud core, PostgreSQL, Redis and the proxy
containers are left running as they are.

The plan lists every third-party image (Traefik, CrowdSec, Redis, the socket
proxy, PostgreSQL, monitoring) the release pins differently from the server.
Without --images they keep their deployed pins. With --images they move to the
release's pins and only the changed services are recreated. Nextcloud core and
a PostgreSQL major are never changed by upgrade, and nothing is downgraded: it
stops when the app or the MCP server is newer than the requested release.

Local changes belong in /opt/aiquila/docker-compose.override.yml. upgrade
replaces docker-compose.yml, and stops before changing anything when that
would drop a service or volume you added there.

Running it again when the deployment is current changes nothing.`,
		RunE: runUpgrade,
	}
	cmd.Flags().StringVar(&upgradeName, "name", "", "Server name (required)")
	cmd.Flags().StringVar(&upgradeVersion, "version", "", "Release to upgrade to, e.g. 0.5.0 (default: the release this CLI was built with)")
	cmd.Flags().IntVar(&upgradeKeepBackups, "keep-backups", 5, "Number of backups to keep in /opt/aiquila/backups")
	cmd.Flags().BoolVar(&upgradeDryRun, "dry-run", false, "Check the server and show the planned changes without making any")
	cmd.Flags().BoolVar(&upgradeNoConfirm, "noconfirm", false, "Do not ask before applying the plan")
	cmd.Flags().BoolVar(&upgradeImages, "images", false, "Also bring third-party images to this release's pins (never Nextcloud core or a PostgreSQL major)")
	cmd.Flags().StringVar(&upgradeToken, "token", "", "Hetzner API token (default: $HCLOUD_TOKEN)")
	cmd.Flags().StringVar(&upgradeSSHKey, "ssh-key", "", "SSH private key path (default: ~/.ssh/aiquila_ed25519)")
	_ = cmd.MarkFlagRequired("name")
	return cmd
}

// remote runs commands in the stack directory of one server.
type remote struct {
	ssh      *provision.Conn
	profiles string     // "--profile monitoring" when that profile is in use
	jobDir   string     // backup directory, where the steps keep their files
	current  *remoteJob // the step that is running, for printInterrupted
}

// run runs a command that is safe to repeat: it runs again when the connection
// drops. Everything else goes through job.
func (r *remote) run(cmd string) (string, error) {
	return r.ssh.Run("cd " + stackDir + " && " + cmd)
}

// composeCmd is docker compose with every profile the deployment uses, so that
// no running service is mistaken for an orphan.
func (r *remote) composeCmd(args string) string {
	return strings.TrimSpace("docker compose "+r.profiles) + " " + args
}

func (r *remote) compose(args string) (string, error) {
	return r.run(r.composeCmd(args))
}

func (r *remote) occ(args string) (string, error) {
	return r.compose("exec -T -u www-data nc php occ " + args)
}

// upgradePlan is what an upgrade would change, worked out before anything is.
type upgradePlan struct {
	stack       upgrade.Stack
	tag         string
	profiles    string
	oldEnv      string
	newEnv      string
	addedKeys   []string
	oldCompose  string
	newCompose  string
	overlays    []upgrade.Overlay     // compose files loaded on top, never written
	local       upgrade.LocalChanges  // what replacing the compose file does to local edits
	database    upgrade.Database      // where the running PostgreSQL keeps its data
	databaseErr error                 // why a recreated nc-db would not find it
	appFrom     string                // installed AIquila app version, "" without Nextcloud
	appTo       string                // "" when the app stays
	mcpFrom     string                // running MCP version
	mcpNoBans   bool                  // the MCP container's routes do not enforce CrowdSec's bans yet
	mcpImageID  string                // image the MCP container runs now
	mcpPulledID string                // image the target tag resolves to after pulling
	mcpStarted  bool                  // the new MCP container was started, so it may have written the state
	running     map[string]bool       // compose services running before the upgrade
	images      []upgrade.ImageChange // third-party images the release pins differently
	applyImages bool                  // --images: move the appliable ones to the release's pins
	recreate    []string              // running services whose image changes, recreated after the MCP
}

// imageApplied says whether this plan moves the service to the release's image.
func (p *upgradePlan) imageApplied(c upgrade.ImageChange) bool {
	return p.applyImages && c.Held == ""
}

// enforcesBans says whether this upgrade starts enforcing CrowdSec's bans. The
// container counts as well as the file: after an interrupted upgrade the file
// is the new one already.
func (p *upgradePlan) enforcesBans() bool {
	return turnsOnBouncer(p.oldCompose, p.newCompose) ||
		(p.mcpNoBans && p.mcpChanged() && strings.Contains(p.newCompose, bouncerEnabled))
}

func (p *upgradePlan) configChanged() bool {
	return p.newEnv != p.oldEnv || p.newCompose != p.oldCompose
}

func (p *upgradePlan) mcpChanged() bool {
	return p.stack.HasMCP() && (p.mcpPulledID == "" || p.mcpPulledID != p.mcpImageID || p.newCompose != p.oldCompose || p.newEnv != p.oldEnv)
}

func (p *upgradePlan) empty() bool {
	return !p.configChanged() && !p.mcpChanged() && p.appTo == "" && len(p.recreate) == 0
}

func runUpgrade(_ *cobra.Command, _ []string) error {
	tag, err := upgrade.TargetTag(upgradeVersion, componentVersion)
	if err != nil {
		return err
	}
	if upgradeKeepBackups < 1 {
		return fmt.Errorf("--keep-backups must be at least 1")
	}
	if upgradeSSHKey == "" {
		home, err := os.UserHomeDir()
		if err != nil {
			return fmt.Errorf("home dir: %w", err)
		}
		upgradeSSHKey = filepath.Join(home, ".ssh", "aiquila_ed25519")
	}

	client, err := hcloudclient.NewClient(upgradeToken, globalProfile)
	if err != nil {
		return err
	}
	srv, err := lookupServer(context.Background(), client, upgradeName)
	if err != nil {
		return err
	}
	serverIP := srv.PublicNet.IPv4.IP.String()
	fmt.Printf("==> Upgrading %q (%s) to %s\n", srv.Name, serverIP, tag)
	appLog.Info("upgrade", "starting", "server", srv.Name, "target", tag)

	sshClient, err := provision.WaitAndDial(serverIP, upgradeSSHKey)
	if err != nil {
		return err
	}
	conn := provision.NewConn(sshClient, func() (*xssh.Client, error) {
		return provision.WaitAndDial(serverIP, upgradeSSHKey)
	})
	defer conn.Close()
	r := &remote{ssh: conn}

	// ── 1. Preflight ──────────────────────────────────────────────────────
	fmt.Println("\n── Preflight")
	plan, err := preflight(r, tag)
	if err != nil {
		return err
	}

	if err := plan.downgrade(); err != nil {
		return fmt.Errorf("nothing was changed: %w", err)
	}

	// ── 2. Plan ───────────────────────────────────────────────────────────
	fmt.Println("\n── Plan")
	if err := planChanges(r, plan); err != nil {
		return err
	}
	printPlan(plan)
	if err := plan.blocked(); err != nil {
		return fmt.Errorf("nothing was changed: %w", err)
	}
	if plan.empty() {
		fmt.Println("\n  Already up to date — nothing to do.")
		return nil
	}
	if upgradeDryRun {
		fmt.Println("\n  Dry run — no changes made.")
		return nil
	}
	if !upgradeNoConfirm && !confirm("Apply this plan?") {
		return fmt.Errorf("aborted")
	}

	// ── 3. Back up ────────────────────────────────────────────────────────
	fmt.Println("\n── Backing up")
	backupDir, err := backup(r, plan)
	if err != nil {
		if connectionLost(err) {
			printInterrupted(r, backupDir)
		}
		return err
	}
	appLog.Info("upgrade", "backup taken", "dir", backupDir)
	fail := func(err error) error {
		if connectionLost(err) {
			printInterrupted(r, backupDir)
			return err
		}
		return withRollback(err, plan, backupDir)
	}

	// ── 4. Migrate the configuration ──────────────────────────────────────
	if plan.configChanged() {
		fmt.Println("\n── Writing the new configuration")
		if err := writeConfig(conn, plan); err != nil {
			return fail(err)
		}
	}

	// ── 5. Update ─────────────────────────────────────────────────────────
	if plan.appTo != "" {
		fmt.Printf("\n── Updating the AIquila app %s → %s\n", plan.appFrom, plan.appTo)
		if err := updateApp(r, plan.appTo); err != nil {
			return fail(err)
		}
	}
	if plan.mcpChanged() {
		fmt.Println("\n── Updating the MCP server")
		if plan.running["crowdsec"] && plan.enforcesBans() {
			n := 0
			if err := prepareBouncer(func(cmd string) (string, error) {
				n++
				return "", r.job(fmt.Sprintf("crowdsec-%d", n), cmd)
			}); err != nil {
				return fail(err)
			}
		}
		// From here the new version may have written the state.
		plan.mcpStarted = true
		if err := r.job("mcp", r.composeCmd("up -d --no-deps mcp")); err != nil {
			return fail(fmt.Errorf("start the new MCP container: %w", err))
		}
	}

	if len(plan.recreate) > 0 {
		fmt.Printf("\n── Recreating %s on the release's images\n", strings.Join(plan.recreate, ", "))
		if err := r.job("images", plan.recreateCmd(r)); err != nil {
			return fail(fmt.Errorf("recreate %s: %w", strings.Join(plan.recreate, ", "), err))
		}
	}

	// ── 6. Verify ─────────────────────────────────────────────────────────
	fmt.Println("\n── Verifying")
	if err := verify(r, plan); err != nil {
		return fail(err)
	}

	fmt.Printf("\n  Upgrade of %q to %s complete. Backup: %s\n", srv.Name, tag, backupDir)
	printRollback(plan, backupDir)
	appLog.Info("upgrade", "complete", "server", srv.Name, "target", tag)
	return nil
}

// preflight reads the deployment and refuses to go on when upgrading it is
// unsafe: Nextcloud in maintenance mode or with a pending upgrade, too little
// disk, a stray directory in custom_apps that would break `occ upgrade`, or a
// step of an earlier upgrade that still runs.
func preflight(r *remote, tag string) (*upgradePlan, error) {
	if err := checkNoRunningJob(r); err != nil {
		return nil, err
	}
	compose, err := r.run("cat docker-compose.yml")
	if err != nil {
		return nil, fmt.Errorf("read %s/docker-compose.yml: %w", stackDir, err)
	}
	env, err := r.run("cat .env")
	if err != nil {
		return nil, fmt.Errorf("read %s/.env: %w", stackDir, err)
	}
	stack, err := upgrade.DetectStack(compose)
	if err != nil {
		return nil, err
	}
	p := &upgradePlan{stack: stack, tag: tag, oldEnv: env, oldCompose: compose, applyImages: upgradeImages}
	fmt.Printf("  Stack: %s\n", stack)
	p.overlays, err = readOverlays(r.run, env)
	if err != nil {
		return nil, err
	}
	for _, o := range p.overlays {
		fmt.Printf("  Local changes: %s, kept as it is\n", o.Name)
	}

	if out, _ := r.run(`docker ps --format '{{.Names}}'`); strings.Contains(out, "aiq-prometheus") || strings.Contains(out, "aiq-grafana") {
		r.profiles = "--profile monitoring"
		p.profiles = r.profiles
		fmt.Println("  Monitoring profile in use — every compose call includes it.")
	}
	p.running = map[string]bool{}
	if out, err := r.compose("ps --services --status running 2>/dev/null"); err == nil {
		for _, s := range strings.Fields(out) {
			p.running[s] = true
		}
	}

	out, err := r.run(`df -Pk ` + stackDir + ` /var/lib/docker | awk 'NR>1 {print $6, $4}'`)
	if err != nil {
		return nil, fmt.Errorf("check free disk space: %w", err)
	}
	for _, line := range strings.Split(strings.TrimSpace(out), "\n") {
		mount, kb, _ := strings.Cut(line, " ")
		if n, err := strconv.Atoi(strings.TrimSpace(kb)); err == nil && n < minFreeKB {
			return nil, fmt.Errorf("only %d MiB free on %s; the backup and new images need %d MiB", n/1024, mount, minFreeKB/1024)
		}
	}
	fmt.Println("  Disk space: ok")

	if stack.HasMCP() {
		v, err := r.compose(`exec -T mcp node -p "require('/app/package.json').version"`)
		if err != nil {
			fmt.Println("  MCP server: not running — it will be started")
		} else {
			p.mcpFrom = strings.TrimSpace(v)
			fmt.Printf("  MCP server: %s\n", p.mcpFrom)
		}
		p.mcpImageID = strings.TrimSpace(mustOut(r.run(`docker inspect -f '{{.Image}}' aiq-mcp 2>/dev/null`)))
		// Only the answer leaves the server: the labels hold the bouncer's key.
		p.mcpNoBans = strings.TrimSpace(mustOut(r.run(mcpBansCmd))) == "off"
	}

	if stack.HasNextcloud() {
		// Before occ: it can fail when the database is the wrong one, and this
		// says why.
		out, err := r.run(upgrade.InspectDatabaseCmd)
		if err != nil {
			return nil, fmt.Errorf("inspect the database container aiq-nc-db: %w", err)
		}
		if p.database, err = upgrade.ParseDatabase(out); err != nil {
			return nil, err
		}
		if err := p.database.Check(); err != nil {
			return nil, err
		}
		st, err := ncStatus(r)
		if err != nil {
			return nil, err
		}
		if st.Maintenance {
			return nil, fmt.Errorf("Nextcloud is in maintenance mode — finish or undo what put it there first (occ maintenance:mode --off)")
		}
		if st.NeedsDBUpgrade {
			return nil, fmt.Errorf("Nextcloud has a pending upgrade — run `occ upgrade` first, so this upgrade does not mix with it")
		}
		fmt.Printf("  Nextcloud: %s, not in maintenance, no pending upgrade\n", st.VersionString)

		stray, err := r.compose(`exec -T nc sh -c 'cd /var/www/html/custom_apps && for d in */; do [ -f "$d/appinfo/info.xml" ] || echo "${d%/}"; done'`)
		if err != nil {
			return nil, fmt.Errorf("check custom_apps: %w", err)
		}
		if s := strings.TrimSpace(stray); s != "" {
			return nil, fmt.Errorf("custom_apps holds directories that are not apps (%s) — move them out of the webroot; `occ upgrade` fails on them", strings.ReplaceAll(s, "\n", ", "))
		}
		fmt.Println("  custom_apps: only valid apps")

		p.appFrom, err = appVersion(r)
		if err != nil {
			return nil, err
		}
		fmt.Printf("  AIquila app: %s\n", p.appFrom)
	}
	return p, nil
}

// mcpBansCmd prints "off" when the MCP container has no label that enforces
// CrowdSec's bans.
const mcpBansCmd = `docker inspect -f '{{range $k, $v := .Config.Labels}}{{$k}}={{$v}}{{println}}{{end}}' aiq-mcp 2>/dev/null | ` +
	`if grep -qF '` + bouncerEnabled + `'; then echo on; else echo off; fi`

// runningImagesArgs makes docker compose list the stack's containers as
// "<service> <image>", with the image named as when they were created.
const runningImagesArgs = `ps -q | xargs -r docker inspect -f '{{index .Config.Labels "com.docker.compose.service"}} {{.Config.Image}}'`

// addUnfinishedImages adds the services an interrupted --images run left
// behind: the file has the release's pin already, the container does not.
func (p *upgradePlan) addUnfinishedImages(tmpl, running string) error {
	file, err := upgrade.ServiceImages(p.oldCompose)
	if err != nil {
		return err
	}
	pins, err := upgrade.ServiceImages(tmpl)
	if err != nil {
		return err
	}
	behind := map[string]string{}
	for _, line := range strings.Split(running, "\n") {
		svc, image, ok := strings.Cut(strings.TrimSpace(line), " ")
		if ok && p.running[svc] && pins[svc] != "" && file[svc] == pins[svc] && image != pins[svc] {
			behind[svc] = image
		}
	}
	c, err := upgrade.CompareLocal(p.oldCompose, tmpl, p.overlays)
	if err != nil {
		return err
	}
	for _, o := range c.OverlayImages {
		delete(behind, o.Service) // the override file decides
	}
	was, err := upgrade.PinImages(p.oldCompose, behind)
	if err != nil {
		return err
	}
	drift, err := upgrade.ImageDrift(was, tmpl)
	if err != nil {
		return err
	}
	for _, d := range drift {
		// A held one must not reach selectImages, which would put the
		// container's image back into the file.
		if behind[d.Service] != "" && d.Held == "" {
			p.images = append(p.images, d)
		}
	}
	return nil
}

// planChanges works out the new configuration and which components move.
func planChanges(r *remote, p *upgradePlan) error {
	var err error
	tmpl := upgrade.RenderCompose(p.stack, p.tag)
	p.images, err = upgrade.ImageDrift(p.oldCompose, tmpl)
	if err != nil {
		return err
	}
	if err := p.holdOverlayImages(tmpl); err != nil {
		return err
	}
	if p.applyImages {
		running, err := r.compose(runningImagesArgs)
		if err != nil {
			return fmt.Errorf("read the running images: %w", err)
		}
		if err := p.addUnfinishedImages(tmpl, running); err != nil {
			return err
		}
	}
	pull, err := p.selectImages(tmpl)
	if err != nil {
		return err
	}
	if p.stack.HasNextcloud() {
		var kept string
		if kept, p.databaseErr = upgrade.KeepDatabase(p.newCompose, p.overlays, p.database); p.databaseErr == nil {
			p.newCompose = kept
		}
	}
	p.local, err = upgrade.CompareLocal(p.oldCompose, p.newCompose, p.overlays)
	if err != nil {
		return err
	}
	m, err := upgrade.MigrateEnv(p.stack, p.oldEnv, p.newCompose)
	if err != nil {
		return err
	}
	p.newEnv, p.addedKeys = m.Env, m.Added

	if p.stack.HasNextcloud() && p.tag != "latest" && p.appFrom != p.tag {
		p.appTo = p.tag
	}
	if p.blocked() != nil {
		return nil // no need to pull anything
	}
	if p.stack.HasMCP() {
		image := "ghcr.io/elgorro/aiquila-mcp:" + p.tag
		if upgradeDryRun {
			id, _ := r.run(fmt.Sprintf("docker image inspect -f '{{.Id}}' %s 2>/dev/null", image))
			p.mcpPulledID = strings.TrimSpace(id)
		} else {
			// Pulling only fills the local image cache; no container changes yet.
			if out, err := r.run("docker pull -q " + image + " 2>&1"); err != nil {
				fmt.Fprintln(os.Stderr, out)
				return fmt.Errorf("pull %s: %w", image, err)
			}
			id, err := r.run(fmt.Sprintf("docker image inspect -f '{{.Id}}' %s", image))
			if err != nil {
				return fmt.Errorf("inspect %s: %w", image, err)
			}
			p.mcpPulledID = strings.TrimSpace(id)
		}
	}
	if !upgradeDryRun {
		for _, image := range uniq(pull) {
			if out, err := r.run("docker pull -q " + shellQuote(image) + " 2>&1"); err != nil {
				fmt.Fprintln(os.Stderr, out)
				return fmt.Errorf("pull %s: %w", image, err)
			}
		}
	}
	return nil
}

// readOverlays reads the compose files the deployment loads on top of
// docker-compose.yml: those COMPOSE_FILE names, else the override file.
func readOverlays(run func(string) (string, error), env string) ([]upgrade.Overlay, error) {
	names, set := upgrade.ComposeFileOverlays(env)
	if !set {
		out, err := run("for f in " + strings.Join(upgrade.OverrideFileNames, " ") + `; do if [ -f "$f" ]; then echo "$f"; break; fi; done`)
		if err != nil {
			return nil, fmt.Errorf("look for a compose override file: %w", err)
		}
		names = strings.Fields(out)
	}
	var overlays []upgrade.Overlay
	for _, n := range names {
		content, err := run("cat " + shellQuote(n))
		if err != nil {
			return nil, fmt.Errorf("read %s: %w", n, err)
		}
		overlays = append(overlays, upgrade.Overlay{Name: n, Content: content})
	}
	return overlays, nil
}

// holdOverlayImages keeps --images away from a service whose image an overlay
// sets: the pin in docker-compose.yml has no effect on it.
func (p *upgradePlan) holdOverlayImages(tmpl string) error {
	c, err := upgrade.CompareLocal(p.oldCompose, tmpl, p.overlays)
	if err != nil {
		return err
	}
	for _, o := range c.OverlayImages {
		for i := range p.images {
			if p.images[i].Service == o.Service {
				p.images[i].Held = "your override file sets " + o.From
			}
		}
	}
	return nil
}

// downgrade refuses a target older than what the server runs: Nextcloud
// accepts older app code on a database a newer version has migrated.
func (p *upgradePlan) downgrade() error {
	mcp := p.mcpFrom
	if mcp == "" && p.stack.HasMCP() {
		mcp = upgrade.MCPImageTag(p.oldCompose) // not running
	}
	var ahead []string
	newest := p.tag
	for _, c := range []struct{ name, version string }{{"the AIquila app", p.appFrom}, {"the MCP server", mcp}} {
		if upgrade.Newer(c.version, p.tag) {
			ahead = append(ahead, c.name+" is on "+c.version)
			if upgrade.Newer(c.version, newest) {
				newest = c.version
			}
		}
	}
	if len(ahead) == 0 {
		return nil
	}
	return fmt.Errorf("%s, newer than the requested %s, and upgrade does not go back to an older release — use --version %s or later", strings.Join(ahead, " and "), p.tag, newest)
}

// blocked says why the plan must not be applied, or nil.
func (p *upgradePlan) blocked() error {
	if err := p.local.Err(); err != nil {
		return err
	}
	if p.databaseErr != nil {
		return p.databaseErr
	}
	for _, o := range p.local.OverlayImages {
		if o.Service == "mcp" {
			return fmt.Errorf("your override file sets the MCP image to %s, so the server would not move to %s — remove that line and try again", o.From, o.To)
		}
	}
	return nil
}

// selectImages sets the new compose file from the template and decides which
// services get recreated, returning the images to pull. Every image this
// upgrade does not move keeps its deployed pin, so that a later `deploy`
// (which pulls what the file names) does not move it either.
func (p *upgradePlan) selectImages(tmpl string) ([]string, error) {
	keep := map[string]string{}
	var pull []string
	p.recreate = nil
	for _, c := range p.images {
		if !p.imageApplied(c) {
			keep[c.Service] = c.From
			continue
		}
		if p.running[c.Service] {
			p.recreate = append(p.recreate, c.Service)
			pull = append(pull, c.To)
		}
	}
	var err error
	p.newCompose, err = upgrade.PinImages(tmpl, keep)
	return uniq(pull), err
}

func uniq(in []string) []string {
	seen := map[string]bool{}
	var out []string
	for _, s := range in {
		if !seen[s] {
			seen[s] = true
			out = append(out, s)
		}
	}
	return out
}

func printPlan(p *upgradePlan) {
	if len(p.addedKeys) > 0 {
		fmt.Printf("  .env: add %s (generated; values not shown)\n", strings.Join(p.addedKeys, ", "))
	} else {
		fmt.Println("  .env: no change")
	}
	if p.newCompose != p.oldCompose {
		fmt.Printf("  docker-compose.yml: replace with the %s template", p.stack)
		if from, to := upgrade.MCPImageTag(p.oldCompose), upgrade.MCPImageTag(p.newCompose); from != to && to != "" {
			fmt.Printf(" (MCP image %s → %s)", orNone(from), to)
		}
		fmt.Println()
	} else {
		fmt.Println("  docker-compose.yml: no change")
	}
	if p.stack.HasMCP() {
		switch {
		case !p.mcpChanged():
			fmt.Printf("  MCP server: stays on %s\n", orNone(p.mcpFrom))
		case p.mcpPulledID == "":
			fmt.Printf("  MCP server: %s → %s (image pulled when applying)\n", orNone(p.mcpFrom), p.tag)
		default:
			fmt.Printf("  MCP server: %s → %s (only the mcp container is recreated)\n", orNone(p.mcpFrom), p.tag)
		}
	}
	if p.stack.HasNextcloud() {
		if p.appTo != "" {
			fmt.Printf("  AIquila app: %s → %s, then occ upgrade\n", p.appFrom, p.appTo)
		} else {
			fmt.Printf("  AIquila app: stays on %s\n", p.appFrom)
		}
		fmt.Println("  Nextcloud core, other apps, PostgreSQL, Redis: not touched")
		if p.database.Major < 18 && p.databaseErr == nil {
			fmt.Printf("  nc-db: keeps the data mount of PostgreSQL %d\n", p.database.Major)
		}
	}
	if p.enforcesBans() {
		fmt.Println("  CrowdSec: its bans now block requests; before, they were only recorded. Each service")
		fmt.Println("  starts enforcing them when it is recreated (run deploy to do that for all).")
	}
	fmt.Print(imagePlan(p))
	fmt.Print(localPlan(p.local, "started by the next deploy"))
	if p.newCompose != p.oldCompose {
		fmt.Println("  Other compose changes to services that are not recreated take effect when you next recreate them.")
	}
}

// imagePlan describes the third-party image drift and what this run does
// with each change.
func imagePlan(p *upgradePlan) string {
	if len(p.images) == 0 {
		return "  Third-party images: on this release's pins\n"
	}
	var b strings.Builder
	b.WriteString("  Third-party images the release pins differently:\n")
	var appliable bool
	for _, c := range p.images {
		var what string
		switch {
		case c.Held != "":
			what = "kept: " + c.Held
		case !p.applyImages:
			what, appliable = "kept (--images applies it)", true
		case p.running[c.Service]:
			what = "recreated"
		default:
			what = "pinned; the service is not running"
		}
		fmt.Fprintf(&b, "    %s: %s → %s (%s)\n", c.Service, c.From, c.To, what)
	}
	if appliable {
		b.WriteString("  Run again with --images to apply the kept ones that can be.\n")
	}
	return b.String()
}

// localPlan describes what the new compose file does to local edits that are
// not reason enough to stop. Settings are named, never shown.
func localPlan(c upgrade.LocalChanges, addedNote string) string {
	var b strings.Builder
	if len(c.Settings) > 0 {
		b.WriteString("  Service settings the new docker-compose.yml drops or changes. Move your own edits to\n")
		b.WriteString("  docker-compose.override.yml first; the rest comes from an older release:\n")
		for _, s := range c.Settings {
			names := s.Settings
			more := ""
			if n := len(names) - maxSettingsShown; n > 0 {
				names, more = names[:maxSettingsShown], fmt.Sprintf(", and %d more", n)
			}
			fmt.Fprintf(&b, "    %s: %s%s\n", s.Service, strings.Join(names, ", "), more)
		}
	}
	var added []string
	for _, a := range c.Added {
		if !a.Profiled {
			added = append(added, a.Service)
		}
	}
	if len(added) > 0 {
		fmt.Fprintf(&b, "  Services the new docker-compose.yml adds, %s: %s\n", addedNote, strings.Join(added, ", "))
	}
	for _, o := range c.OverlayImages {
		fmt.Fprintf(&b, "  Your override file sets the image of %s: %s (the release pins %s)\n", o.Service, o.From, o.To)
	}
	return b.String()
}

const maxSettingsShown = 8

// mcpStateSnapshotJS copies the running server's state database with VACUUM
// INTO, which reads one consistent snapshot even while the server writes. A
// plain tar of state.db and its -wal file could catch them mid-checkpoint.
// Servers before 0.6 keep JSON files instead and have no state.db.
const mcpStateSnapshotJS = `const fs=require("fs");` +
	`const s="/app/state/state.db",d="/tmp/aiq-state/state.db";` +
	`if(fs.existsSync(s)){new (require("node:sqlite").DatabaseSync)(s).exec("VACUUM INTO \x27"+d+"\x27");fs.chmodSync(d,0o600)}`

// mcpStateVolume is the Docker volume holding the MCP state: the name the
// deployed compose files give it, else the one the CLI's templates use.
func mcpStateVolume(compose string, stack upgrade.Stack, overlays ...upgrade.Overlay) string {
	if name := upgrade.VolumeName(compose, overlays, "mcp_state"); name != "" {
		return name
	}
	if stack == upgrade.StackFull {
		return "aiq-full_mcp_state"
	}
	return "aiq-mcp_state"
}

// mcpStateBackupCmd streams a tar of the MCP state volume into
// <dir>/mcp-state.tar.gz, with the state database as a consistent snapshot.
func mcpStateBackupCmd(dir string) string {
	return strings.Join([]string{
		`docker compose exec -T mcp sh -c 'rm -rf /tmp/aiq-state && mkdir -m 700 /tmp/aiq-state && cp -a /app/state/. /tmp/aiq-state/ && rm -f /tmp/aiq-state/state.db /tmp/aiq-state/state.db-wal /tmp/aiq-state/state.db-shm'`,
		fmt.Sprintf("docker compose exec -T mcp node -e %s", shellQuote(mcpStateSnapshotJS)),
		fmt.Sprintf("docker compose exec -T mcp tar -C /tmp/aiq-state -czf - . > %s/mcp-state.tar.gz", dir),
		"docker compose exec -T mcp rm -rf /tmp/aiq-state",
	}, " && ")
}

// backup writes a timestamped directory under /opt/aiquila/backups and keeps
// the newest --keep-backups of them.
func backup(r *remote, p *upgradePlan) (string, error) {
	dir := stackDir + "/backups/" + time.Now().UTC().Format("20060102T150405Z")
	config := []string{".env", "docker-compose.yml"}
	for _, o := range p.overlays {
		config = append(config, o.Name)
	}
	quoted := make([]string, len(config))
	for i, f := range config {
		quoted[i] = shellQuote(f)
	}
	if out, err := r.run("install -d -m 700 " + dir); err != nil {
		fmt.Fprintln(os.Stderr, out)
		return dir, fmt.Errorf("create the backup directory: %w", err)
	}
	r.jobDir = dir
	steps := []struct{ what, cmd string }{
		{strings.Join(config, ", "), fmt.Sprintf("cp -p %s %s/", strings.Join(quoted, " "), dir)},
	}
	if p.stack.HasNextcloud() {
		steps = append(steps,
			struct{ what, cmd string }{"PostgreSQL (pg_dump)",
				fmt.Sprintf("docker compose exec -T nc-db pg_dump -U nextcloud -d nextcloud -Fc > %s/nextcloud-db.dump", dir)},
			struct{ what, cmd string }{"Nextcloud config and AIquila app",
				fmt.Sprintf("docker compose exec -T nc tar -C /var/www/html -czf - config custom_apps/aiquila > %s/nextcloud-config-app.tar.gz", dir)},
		)
	}
	if p.stack.HasMCP() {
		steps = append(steps,
			struct{ what, cmd string }{"MCP state", mcpStateBackupCmd(dir)},
			struct{ what, cmd string }{"MCP image id",
				fmt.Sprintf("echo %s > %s/mcp-image-id", shellQuote(p.mcpImageID), dir)},
		)
	}
	var script strings.Builder
	for _, s := range steps {
		if s.what == "MCP state" && p.mcpFrom == "" {
			// The container is not running; its volume still exists, read it directly.
			s.cmd = fmt.Sprintf("docker run --rm -v %s:/s:ro alpine tar -C /s -czf - . > %s/mcp-state.tar.gz", mcpStateVolume(p.oldCompose, p.stack, p.overlays...), dir)
		}
		fmt.Fprintf(&script, "{ %s; } || { echo %s; exit 1; }\necho %s\n", s.cmd, shellQuote("Could not back up: "+s.what), shellQuote(s.what))
	}
	fmt.Fprintf(&script, "chmod 600 %s/*", dir)
	if err := r.job("backup", script.String()); err != nil {
		return dir, fmt.Errorf("back up: %w", err)
	}
	prune := fmt.Sprintf("ls -1d backups/*/ | sort | head -n -%d | xargs -r rm -rf", upgradeKeepBackups)
	if _, err := r.run(prune); err != nil {
		fmt.Fprintf(os.Stderr, "  Warning: could not prune old backups: %v\n", err)
	}
	fmt.Printf("  Saved to %s (keeping the newest %d)\n", dir, upgradeKeepBackups)
	return dir, nil
}

// writeConfig replaces the files one by one, each in one step, so repeating it
// after a dropped connection is safe.
func writeConfig(conn *provision.Conn, p *upgradePlan) error {
	return conn.Do(func(c *xssh.Client) error { return writeConfigOn(c, p) })
}

func writeConfigOn(sshClient *xssh.Client, p *upgradePlan) error {
	up, err := provision.NewUploader(sshClient)
	if err != nil {
		return err
	}
	defer up.Close()
	if p.newEnv != p.oldEnv {
		if err := up.ReplaceFile(stackDir+"/.env", p.newEnv, 0o600); err != nil {
			return fmt.Errorf("write .env: %w", err)
		}
		fmt.Printf("  .env: added %s\n", strings.Join(p.addedKeys, ", "))
	}
	if p.newCompose != p.oldCompose {
		if err := up.ReplaceFile(stackDir+"/docker-compose.yml", p.newCompose, 0); err != nil {
			return fmt.Errorf("write docker-compose.yml: %w", err)
		}
		fmt.Println("  docker-compose.yml: replaced")
	}
	return nil
}

// updateApp swaps the AIquila app for the release's package, runs occ upgrade
// and enables the app, as one step on the server. The step puts the old copy,
// kept outside the webroot, back by itself when the swap or occ upgrade fails.
func updateApp(r *remote, ver string) error {
	if err := r.job("app", appScript(r.composeCmd, ver)); err != nil {
		return fmt.Errorf("update the AIquila app to %s: %w", ver, err)
	}
	return nil
}

// appScript turns the App Store off for occ upgrade, which would otherwise
// move every enabled app, this one included, to its newest published version.
// Nextcloud reads NC_* variables over config.php, so nothing is left to undo.
// The value has to be 0: PHP takes the string "false" as true.
func appScript(compose func(string) string, ver string) string {
	url := fmt.Sprintf("https://github.com/elgorro/aiquila/releases/download/nc-v%s/aiquila.tar.gz", ver)
	// The copy an earlier upgrade left goes first. If the download then fails,
	// there is nothing to restore, and that older version is not put back.
	install := `set -e
cd /var/www/html
rm -rf /var/www/aiquila.rollback
curl -fsSL -o /tmp/aiquila.tar.gz ` + shellQuote(url) + `
tar -tzf /tmp/aiquila.tar.gz | grep -q '^aiquila/appinfo/info.xml$'
mv custom_apps/aiquila /var/www/aiquila.rollback
tar -xzf /tmp/aiquila.tar.gz -C custom_apps
chown -R www-data:www-data custom_apps/aiquila
rm -f /tmp/aiquila.tar.gz`
	restore := `if test -d /var/www/aiquila.rollback; then rm -rf /var/www/html/custom_apps/aiquila && mv /var/www/aiquila.rollback /var/www/html/custom_apps/aiquila; fi`
	occ := compose("exec -T -u www-data nc php occ ")
	return `restore() {
  echo "Putting the previous AIquila app back"
  ` + compose("exec -T nc bash -c "+shellQuote(restore)) + ` && ` + occ + `maintenance:mode --off || echo "Warning: restoring the previous app failed"
  exit 1
}
` + compose("exec -T nc bash -c "+shellQuote(install)) + ` || { echo "Installing the package failed"; restore; }
echo "Package installed; old copy at /var/www/aiquila.rollback (outside the webroot)"
` + compose("exec -T -u www-data -e NC_appstoreenabled=0 nc php occ upgrade") + ` || { echo "occ upgrade failed"; restore; }
` + occ + `app:enable aiquila`
}

// recreateCmd recreates only the services whose image changed. --no-deps
// keeps compose from recreating what they depend on.
func (p *upgradePlan) recreateCmd(r *remote) string {
	return r.composeCmd("up -d --no-deps " + strings.Join(p.recreate, " "))
}

// verify waits for the MCP healthcheck and checks versions, then runs a short
// MCP smoke test against the server from inside its container.
func verify(r *remote, p *upgradePlan) error {
	if len(p.recreate) > 0 {
		// As long as nc's healthcheck start_period: a new Nextcloud image
		// upgrades the instance before it serves status.php.
		if err := waitRunning(r, p.recreate, 10*time.Minute); err != nil {
			return err
		}
		fmt.Printf("  Recreated: %s, running\n", strings.Join(p.recreate, ", "))
	}
	if p.stack.HasMCP() {
		if err := waitHealthy(r.run, "aiq-mcp", 3*time.Minute); err != nil {
			return err
		}
		v, err := r.compose(`exec -T mcp node -p "require('/app/package.json').version"`)
		if err != nil {
			return fmt.Errorf("read the MCP version: %w", err)
		}
		v = strings.TrimSpace(v)
		if p.tag != "latest" && v != p.tag {
			return fmt.Errorf("the MCP server reports %s, expected %s", v, p.tag)
		}
		fmt.Printf("  MCP server: %s, healthy\n", v)
		out, err := r.compose("exec -T mcp node -e " + shellQuote(mcpSmokeTest))
		if err != nil {
			return fmt.Errorf("MCP smoke test: %w", err)
		}
		fmt.Print(indent(out))
	}
	if p.stack.HasNextcloud() {
		st, err := ncStatus(r)
		if err != nil {
			return err
		}
		if st.Maintenance || st.NeedsDBUpgrade {
			return fmt.Errorf("Nextcloud is left in maintenance mode or with a pending upgrade")
		}
		app, err := appVersion(r)
		if err != nil {
			return err
		}
		if p.appTo != "" && app != p.appTo {
			return fmt.Errorf("the AIquila app reports %s, expected %s", app, p.appTo)
		}
		fmt.Printf("  Nextcloud: no pending upgrade; AIquila app %s\n", app)
	}
	return nil
}

// mcpSmokeTest asks the server what it supports (2026-07-28 server/discover)
// and for its tools. Both need a token unless the operator set
// MCP_LAZY_AUTH=true, so a 401 is the expected answer by default.
const mcpSmokeTest = `
const meta = { 'io.modelcontextprotocol/protocolVersion': '2026-07-28',
  'io.modelcontextprotocol/clientInfo': { name: 'aiquila-hetzner', version: 'upgrade' },
  'io.modelcontextprotocol/clientCapabilities': {} };
const call = async (method) => {
  const r = await fetch('http://localhost:3339/mcp', { method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream',
      'MCP-Protocol-Version': '2026-07-28', 'Mcp-Method': method },
    body: JSON.stringify({ jsonrpc: '2.0', id: 1, method, params: { _meta: meta } }) });
  if (r.status === 401) return null;
  const raw = (await r.text()).trim();
  const line = raw.startsWith('{') ? raw : raw.split('\n').filter(l => l.startsWith('data:')).pop().slice(5);
  const body = JSON.parse(line);
  if (body.error) throw new Error(method + ': ' + body.error.message);
  return body.result;
};
(async () => {
  const d = await call('server/discover');
  if (d === null) { console.log('MCP: /mcp requires a token (MCP_LAZY_AUTH is not true); health check only'); return; }
  const t = await call('tools/list');
  console.log('MCP: protocol ' + d.supportedVersions.join(', ') + '; ' + t.tools.length + ' tools');
})().catch(e => { console.error(e.message); process.exit(1); });
`

// waitRunning waits until every service runs and none that has a
// healthcheck reports unhealthy or is still starting.
func waitRunning(r *remote, services []string, timeout time.Duration) error {
	deadline := time.Now().Add(timeout)
	for {
		out, err := r.compose("ps --format '{{.Service}} {{.State}} {{.Health}}' " + strings.Join(services, " "))
		if connectionLost(err) {
			return err
		}
		pending := pendingServices(out, services)
		if len(pending) == 0 {
			return nil
		}
		if time.Now().After(deadline) {
			return fmt.Errorf("%s did not come up within %s — see `docker compose logs %s`", strings.Join(pending, ", "), timeout, pending[0])
		}
		time.Sleep(5 * time.Second)
	}
}

// pendingServices lists the services `docker compose ps` does not report as
// running and, where they have a healthcheck, healthy.
func pendingServices(psOut string, services []string) []string {
	ok := map[string]bool{}
	for _, line := range strings.Split(psOut, "\n") {
		f := strings.Fields(line)
		if len(f) >= 2 && f[1] == "running" && (len(f) == 2 || f[2] == "healthy") {
			ok[f[0]] = true
		}
	}
	var pending []string
	for _, s := range services {
		if !ok[s] {
			pending = append(pending, s)
		}
	}
	return pending
}

func waitHealthy(run func(string) (string, error), container string, timeout time.Duration) error {
	deadline := time.Now().Add(timeout)
	for {
		out, err := run(fmt.Sprintf("docker inspect -f '{{.State.Health.Status}}' %s", container))
		if connectionLost(err) {
			return err
		}
		switch strings.TrimSpace(out) {
		case "healthy":
			return nil
		case "unhealthy":
			return fmt.Errorf("%s is unhealthy — see `docker logs %s`", container, container)
		}
		if time.Now().After(deadline) {
			return fmt.Errorf("%s did not become healthy within %s", container, timeout)
		}
		time.Sleep(5 * time.Second)
	}
}

type ncStatusInfo struct {
	Maintenance    bool   `json:"maintenance"`
	NeedsDBUpgrade bool   `json:"needsDbUpgrade"`
	VersionString  string `json:"versionstring"`
}

func ncStatus(r *remote) (ncStatusInfo, error) {
	var st ncStatusInfo
	out, err := r.occ("status --output=json")
	if err != nil {
		return st, fmt.Errorf("occ status: %w", err)
	}
	if err := json.Unmarshal([]byte(lastJSONLine(out)), &st); err != nil {
		return st, fmt.Errorf("parse occ status: %w", err)
	}
	return st, nil
}

func appVersion(r *remote) (string, error) {
	out, err := r.occ("app:list --output=json")
	if err != nil {
		return "", fmt.Errorf("occ app:list: %w", err)
	}
	var apps struct {
		Enabled  map[string]string `json:"enabled"`
		Disabled map[string]string `json:"disabled"`
	}
	if err := json.Unmarshal([]byte(lastJSONLine(out)), &apps); err != nil {
		return "", fmt.Errorf("parse occ app:list: %w", err)
	}
	if v, ok := apps.Enabled["aiquila"]; ok {
		return v, nil
	}
	if v, ok := apps.Disabled["aiquila"]; ok {
		return v, nil
	}
	return "", fmt.Errorf("the AIquila app is not installed in this Nextcloud")
}

// lastJSONLine skips warnings occ prints before its JSON.
func lastJSONLine(out string) string {
	lines := strings.Split(strings.TrimSpace(out), "\n")
	for i := len(lines) - 1; i >= 0; i-- {
		if strings.HasPrefix(strings.TrimSpace(lines[i]), "{") {
			return lines[i]
		}
	}
	return out
}

func withRollback(err error, p *upgradePlan, backupDir string) error {
	fmt.Fprintf(os.Stderr, "\nUpgrade failed: %v\n", err)
	printRollback(p, backupDir)
	return err
}

func printRollback(p *upgradePlan, dir string) {
	fmt.Print(rollbackSteps(p, dir))
}

// rollbackSteps returns the commands that put the previous release back.
//
// The MCP state is never restored from the backup. It only moves forward: a
// copy from before the upgrade would bring back refresh tokens rotated or
// revoked since, as unspent and valid, beyond the reach of reuse detection
// (RFC 9700 §4.14.2). Once the new version has run, the old one starts on an
// empty state volume and every user signs in again.
func rollbackSteps(p *upgradePlan, dir string) string {
	var b strings.Builder
	fmt.Fprintf(&b, "\nTo roll back, on the server:\n  cd %s\n", stackDir)
	fmt.Fprintf(&b, "  cp %s/.env %s/docker-compose.yml .\n", dir, dir)
	if p.stack.HasMCP() && p.mcpImageID != "" {
		if from := upgrade.MCPImageTag(p.oldCompose); from != "" {
			fmt.Fprintf(&b, "  docker tag %s ghcr.io/elgorro/aiquila-mcp:%s\n", p.mcpImageID, from)
		}
		if p.mcpStarted {
			fmt.Fprintf(&b, "  docker compose stop mcp\n")
			fmt.Fprintf(&b, "  docker run --rm -v %s:/s alpine find /s -mindepth 1 -delete\n", mcpStateVolume(p.oldCompose, p.stack, p.overlays...))
		}
		fmt.Fprintf(&b, "  docker compose %sup -d --no-deps mcp\n", profileArg(p))
		if p.mcpStarted {
			b.WriteString("  # The MCP state starts empty: every user signs in again. Their old app passwords\n")
			b.WriteString("  # stay valid in Nextcloud until removed: each user under Settings → Security →\n")
			b.WriteString("  # Devices & sessions (\"AIquila MCP (…)\"), or an admin with\n")
			b.WriteString("  # occ user:auth-tokens:list <user> and occ user:auth-tokens:delete <user> <id>.\n")
		}
	}
	if len(p.recreate) > 0 {
		b.WriteString("  # the previous images are still in the local cache:\n")
		fmt.Fprintf(&b, "  docker compose %sup -d --no-deps %s\n", profileArg(p), strings.Join(p.recreate, " "))
	}
	if p.stack.HasNextcloud() && p.appTo != "" {
		b.WriteString("  docker compose exec -T nc rm -rf /var/www/html/custom_apps/aiquila\n")
		fmt.Fprintf(&b, "  docker compose exec -T nc tar -C /var/www/html -xzf - custom_apps/aiquila < %s/nextcloud-config-app.tar.gz\n", dir)
		b.WriteString("  # if occ upgrade already ran, restore the database too:\n")
		fmt.Fprintf(&b, "  docker compose exec -T nc-db pg_restore -U nextcloud -d nextcloud --clean --if-exists < %s/nextcloud-db.dump\n", dir)
	}
	return b.String()
}

func profileArg(p *upgradePlan) string {
	if p.profiles == "" {
		return ""
	}
	return p.profiles + " "
}

func confirm(q string) bool {
	fmt.Printf("\n%s [y/N] ", q)
	line, _ := bufio.NewReader(os.Stdin).ReadString('\n')
	return strings.EqualFold(strings.TrimSpace(line), "y") || strings.EqualFold(strings.TrimSpace(line), "yes")
}

func orNone(s string) string {
	if s == "" {
		return "(none)"
	}
	return s
}

func indent(s string) string {
	s = strings.TrimRight(s, "\n")
	if s == "" {
		return ""
	}
	return "  " + strings.ReplaceAll(s, "\n", "\n  ") + "\n"
}

func mustOut(s string, _ error) string { return s }
