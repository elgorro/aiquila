// SPDX-License-Identifier: MIT

package main

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"

	"github.com/elgorro/aiquila/hetzner/internal/config"
	hcloudclient "github.com/elgorro/aiquila/hetzner/internal/hcloud"
	profilepkg "github.com/elgorro/aiquila/hetzner/internal/profile"
	"github.com/elgorro/aiquila/hetzner/internal/provision"
	"github.com/elgorro/aiquila/hetzner/internal/upgrade"
	"github.com/spf13/cobra"
	"gopkg.in/yaml.v3"
)

// DeployConfig holds the deployment parameters that can be supplied via a
// YAML or JSON config file (keys match flag names, snake_case).
type DeployConfig struct {
	Name       string   `yaml:"name"        json:"name"`
	Domain     string   `yaml:"domain"      json:"domain"`
	NCURL      string   `yaml:"nc_url"      json:"nc_url"`
	NCUser     string   `yaml:"nc_user"     json:"nc_user"`
	NCPassword string   `yaml:"nc_password" json:"nc_password"`
	AcmeEmail  string   `yaml:"acme_email"  json:"acme_email"`
	Monitoring bool     `yaml:"monitoring"  json:"monitoring"`
	SSHKey     string   `yaml:"ssh_key"     json:"ssh_key"`
	Token      string   `yaml:"token"       json:"token"`
	Packages   []string `yaml:"packages"    json:"packages"`
	// Infrastructure
	Stack              string   `yaml:"stack"       json:"stack"`
	Image              string   `yaml:"image"       json:"image"`
	Location           string   `yaml:"location"    json:"location"`
	Type               string   `yaml:"type"        json:"type"`
	Swap               string   `yaml:"swap"        json:"swap"`
	VolumeSize         int      `yaml:"volume_size" json:"volume_size"`
	LUKS               bool     `yaml:"luks"        json:"luks"`
	StorageBox         int      `yaml:"storage_box"          json:"storage_box"`
	StorageBoxPassword string   `yaml:"storage_box_password" json:"storage_box_password"`
	Network            string   `yaml:"network"     json:"network"`
	Labels             []string `yaml:"labels"    json:"labels"`
	// DNS
	DNSZone  string `yaml:"dns_zone"  json:"dns_zone"`
	DNSToken string `yaml:"dns_token" json:"dns_token"` // deprecated: DNS uses the Cloud API token
	// SSH
	SSHAllowCIDR string `yaml:"ssh_allow_cidr" json:"ssh_allow_cidr"`
	SSHAllowAny  bool   `yaml:"ssh_allow_any" json:"ssh_allow_any"`
	// Nextcloud self-hosted (--stack nextcloud/full)
	NCDomain        string `yaml:"nc_domain"          json:"nc_domain"`
	NCAdminUser     string `yaml:"nc_admin_user"      json:"nc_admin_user"`
	NCAdminPassword string `yaml:"nc_admin_password"  json:"nc_admin_password"`
	NCMCPUser       string `yaml:"nc_mcp_user"        json:"nc_mcp_user"`
	// Hetzner Inference — preconfigures the AIquila LLM provider
	InferenceToken       string `yaml:"hetzner_inference_token" json:"hetzner_inference_token"`
	InferenceModel       string `yaml:"hetzner_inference_model"        json:"hetzner_inference_model"`
	InferenceCreateToken bool   `yaml:"hetzner_inference_create_token" json:"hetzner_inference_create_token"`
	InferenceCostCap     string `yaml:"hetzner_inference_cost_cap"     json:"hetzner_inference_cost_cap"`
}

var (
	rebuildName       string
	rebuildConfig     string
	rebuildDomain     string
	rebuildNCURL      string
	rebuildNCUser     string
	rebuildNCPassword string
	rebuildAcmeEmail  string
	rebuildMonitoring bool
	rebuildSSHKey     string
	rebuildToken      string
	rebuildRotate     bool
)

func buildRebuildCmd() *cobra.Command {
	cmd := &cobra.Command{
		Use:   "rebuild",
		Short: "Re-provision an existing AIquila server without destroy/create",
		Long: `rebuild re-uploads all configuration files and restarts the Docker stack
on an already-running server. It does not touch Hetzner infrastructure
(no server, firewall, volume, or network changes). The stack (mcp, nextcloud
or full) is recognised from the server's docker-compose.yml.

The .env on the server is kept: every value and comment in it stays and only
missing keys are added. Secrets are kept, so signed-in users stay signed in.
--rotate-secrets replaces MCP_AUTH_SECRET (every user signs in again) and
MCP_REGISTRATION_TOKEN.

On the mcp stack the values from --domain, --nc-url, --nc-user, --nc-password
and --acme-email replace the ones in the .env. The nextcloud and full stacks
keep the domains they were created with and take only --acme-email. They also
keep the Nextcloud and MCP image versions: use upgrade to move AIquila.

docker-compose.yml is replaced. Keep local changes in
/opt/aiquila/docker-compose.override.yml; rebuild stops before changing
anything when replacing the file would drop a service or volume you added.

Monitoring stays as it is on the server: --monitoring turns it on,
--monitoring=false removes its containers and keeps their data.

Credentials can be supplied via --config (YAML or JSON file), flags, or
environment variables. Priority order: explicit flag > config file > env var > profile.`,
		RunE: runRebuild,
	}

	cmd.Flags().StringVar(&rebuildName, "name", "", "Server name (required unless provided by --config)")
	cmd.Flags().StringVar(&rebuildConfig, "config", "", "Path to YAML or JSON deployment config file")
	cmd.Flags().StringVar(&rebuildDomain, "domain", "", "FQDN of the MCP server — overrides config file (required on the mcp stack)")
	cmd.Flags().StringVar(&rebuildNCURL, "nc-url", "", "Nextcloud URL — overrides config file (mcp stack only)")
	cmd.Flags().StringVar(&rebuildNCUser, "nc-user", "", "Nextcloud username — overrides config file")
	cmd.Flags().StringVar(&rebuildNCPassword, "nc-password", "", "Nextcloud app password — overrides config file")
	cmd.Flags().StringVar(&rebuildAcmeEmail, "acme-email", "", "ACME email — overrides config file")
	cmd.Flags().BoolVar(&rebuildMonitoring, "monitoring", false, "Turn monitoring (Prometheus + Grafana) on, or off with =false (default: keep what the server runs)")
	cmd.Flags().StringVar(&rebuildSSHKey, "ssh-key", "", "Path to private SSH key for server access")
	cmd.Flags().StringVar(&rebuildToken, "token", "", "Hetzner API token (default: $HCLOUD_TOKEN)")
	cmd.Flags().BoolVar(&rebuildRotate, "rotate-secrets", false, "Replace MCP_AUTH_SECRET and MCP_REGISTRATION_TOKEN; every user signs in again")

	return cmd
}

func runRebuild(cmd *cobra.Command, _ []string) error {
	// ── 1. Load config file (if given) ────────────────────────────────────
	var fileCfg DeployConfig
	if rebuildConfig != "" {
		fc, err := loadDeployConfig(rebuildConfig)
		if err != nil {
			return err
		}
		fileCfg = *fc
	}

	// ── 2. Merge: explicit CLI flags override config-file values ──────────
	name := mergeString(rebuildName, fileCfg.Name)
	domain := mergeString(rebuildDomain, fileCfg.Domain)
	ncURL := mergeString(rebuildNCURL, fileCfg.NCURL)
	ncUser := mergeString(rebuildNCUser, fileCfg.NCUser)
	ncPassword := mergeString(rebuildNCPassword, fileCfg.NCPassword)
	acmeEmail := mergeString(rebuildAcmeEmail, fileCfg.AcmeEmail)
	sshKey := mergeString(rebuildSSHKey, fileCfg.SSHKey)
	token := mergeString(rebuildToken, fileCfg.Token)

	// ── 3. Env var fallbacks ───────────────────────────────────────────────
	if ncURL == "" {
		ncURL = os.Getenv("NEXTCLOUD_URL")
	}
	if ncUser == "" {
		ncUser = os.Getenv("NEXTCLOUD_USER")
	}
	if ncPassword == "" {
		ncPassword = os.Getenv("NEXTCLOUD_PASSWORD")
	}

	// ── 4. Profile fallback ────────────────────────────────────────────────
	{
		cfg, err := profilepkg.Load()
		if err == nil {
			if p, _, ok := cfg.Active(globalProfile); ok {
				if ncURL == "" {
					ncURL = p.NextcloudURL
				}
				if ncUser == "" {
					ncUser = p.NextcloudUser
				}
				if ncPassword == "" {
					ncPassword = p.NextcloudPassword
				}
				if acmeEmail == "" {
					acmeEmail = p.AcmeEmail
				}
			}
		}
	}

	// ── 5. Validate ────────────────────────────────────────────────────────
	// Which stack the server runs is only known once connected, so the values
	// only the mcp stack needs are checked again there.
	var missing, missingMCP []string
	if name == "" {
		missing = append(missing, "--name / config.name")
	}
	if sshKey == "" {
		missing = append(missing, "--ssh-key / config.ssh_key")
	}
	if domain == "" {
		missingMCP = append(missingMCP, "--domain / config.domain")
	}
	if ncURL == "" {
		missingMCP = append(missingMCP, "--nc-url / $NEXTCLOUD_URL")
	}
	if len(missing) > 0 {
		msg := "required values missing: " + strings.Join(missing, ", ")
		if len(missingMCP) > 0 {
			msg += "; on the mcp stack also: " + strings.Join(missingMCP, ", ")
		}
		return errors.New(msg)
	}

	sshKey = expandHome(sshKey)

	fmt.Printf("==> aiquila-hetzner rebuild %q\n", name)
	appLog.Info("start", "rebuilding server", "name", name, "domain", domain)

	// ── 6. Init hcloud client + get server IP ─────────────────────────────
	fmt.Println("\n── Hetzner Cloud API")
	client, err := hcloudclient.NewClient(token, globalProfile)
	if err != nil {
		return err
	}

	ctx := context.Background()
	srv, err := lookupServer(ctx, client, name)
	if err != nil {
		return err
	}
	serverIP := srv.PublicNet.IPv4.IP.String()
	fmt.Printf("  Server %q found (id=%d, ip=%s)\n", name, srv.ID, serverIP)
	appLog.Info("server", "server found", "server", name, "ip", serverIP)

	// ── 7. SSH into server ────────────────────────────────────────────────
	fmt.Println("\n── Connecting via SSH")
	sshClient, err := provision.WaitAndDial(serverIP, sshKey)
	if err != nil {
		return err
	}
	defer sshClient.Close()
	appLog.Info("ssh", "SSH connected", "ip", serverIP)

	// ── 8. Read the deployment, then generate the configuration ───────────
	existing, err := provision.RunCommand(sshClient, "cat /opt/aiquila/.env 2>/dev/null || true")
	if err != nil {
		// Writing a fresh .env would sign every user out and leave the stored
		// app passwords unreadable, so don't guess.
		return fmt.Errorf("read the existing /opt/aiquila/.env: %w", err)
	}
	oldCompose, err := provision.RunCommand(sshClient, "cat /opt/aiquila/docker-compose.yml 2>/dev/null || true")
	if err != nil {
		return fmt.Errorf("read the existing /opt/aiquila/docker-compose.yml: %w", err)
	}
	stack, err := rebuildStack(oldCompose, existing, fileCfg.Stack)
	if err != nil {
		return err
	}
	fmt.Printf("  Stack: %s\n", stack)

	wasMonitoring := monitoringRunning(sshClient)
	monitoring := wasMonitoring || fileCfg.Monitoring
	if cmd.Flags().Changed("monitoring") {
		monitoring = rebuildMonitoring
	}

	fmt.Println("\n── Generating configuration")
	var env rebuildEnvResult
	compose := upgrade.Template(stack)
	if stack == upgrade.StackMCP {
		if len(missingMCP) > 0 {
			return fmt.Errorf("required values missing: %s", strings.Join(missingMCP, ", "))
		}
		fresh, err := config.Generate(ncURL, ncUser, ncPassword, domain, acmeEmail)
		if err != nil {
			return err
		}
		env = mergeRebuildEnv(fresh, existing, rebuildRotate)
	} else {
		if err := checkRebuildDomains(stack, existing, domain, fileCfg.NCDomain); err != nil {
			return err
		}
		compose, err = rebuildCompose(stack, oldCompose)
		if err != nil {
			return err
		}
		env, err = keepRebuildEnv(stack, existing, compose, acmeEmail, rebuildRotate)
		if err != nil {
			return err
		}
	}
	if strings.TrimSpace(oldCompose) != "" {
		overlays, err := readOverlays(func(c string) (string, error) {
			return provision.RunCommand(sshClient, "cd /opt/aiquila && "+c)
		}, existing)
		if err != nil {
			return err
		}
		var databaseErr error
		if stack.HasNextcloud() {
			compose, databaseErr = rebuildDatabase(sshClient, compose, overlays)
		}
		local, err := upgrade.CompareLocal(oldCompose, compose, overlays)
		if err != nil {
			return err
		}
		fmt.Print(localPlan(local, "started now"))
		if err := local.Err(); err != nil {
			return fmt.Errorf("nothing was changed: %w", err)
		}
		if databaseErr != nil {
			return fmt.Errorf("nothing was changed: %w", databaseErr)
		}
	}
	printSecretChanges(env)

	// ── 9. Upload files via SFTP ──────────────────────────────────────────
	fmt.Println("\n── Uploading files to /opt/aiquila")
	uploader, err := provision.NewUploader(sshClient)
	if err != nil {
		return err
	}
	defer uploader.Close()

	files := upgrade.Files(stack)
	uploads := []struct{ path, content string }{
		{"/opt/aiquila/docker-compose.yml", compose},
		{"/opt/aiquila/traefik.yml", files.TraefikConfig(env.acmeEmail)},
		{"/opt/aiquila/crowdsec/acquis.yml", files.CrowdSec},
		{"/opt/aiquila/.env", env.content},
	}
	if monitoring {
		uploads = append(uploads, struct{ path, content string }{prometheusConfigPath, files.Prometheus})
	}

	for _, f := range uploads {
		if err := uploader.WriteFile(f.path, f.content); err != nil {
			return fmt.Errorf("upload %s: %w", f.path, err)
		}
		fmt.Printf("  Uploaded %s\n", f.path)
	}
	if err := uploader.Chmod("/opt/aiquila/.env", 0o600); err != nil {
		return fmt.Errorf("secure .env: %w", err)
	}

	appLog.Info("upload", "files uploaded", "count", len(uploads))

	// ── 10. Pull + restart stack ───────────────────────────────────────────
	if wasMonitoring && !monitoring {
		if err := stopMonitoring(sshClient); err != nil {
			return err
		}
	}
	if turnsOnBouncer(oldCompose, compose) && strings.TrimSpace(oldCompose) != "" {
		fmt.Println("\n── CrowdSec: its bans now block requests; before, they were only recorded")
		if err := prepareBouncer(func(c string) (string, error) {
			return provision.RunCommand(sshClient, "cd /opt/aiquila && "+c)
		}); err != nil {
			return err
		}
	}
	fmt.Println("\n── Restarting Docker services")
	composeCmd := "cd /opt/aiquila && docker compose pull && docker compose up -d --remove-orphans 2>&1"
	if monitoring {
		composeCmd = "cd /opt/aiquila && docker compose --profile monitoring pull && docker compose --profile monitoring up -d --remove-orphans 2>&1"
	}
	out, err := provision.RunCommand(sshClient, composeCmd)
	if err != nil {
		fmt.Fprintln(os.Stderr, out)
		return fmt.Errorf("docker compose restart: %w", err)
	}
	fmt.Print(out)
	if wasMonitoring && monitoring {
		// Compose does not notice a changed prometheus.yml.
		if out, err := provision.RunCommand(sshClient, "cd /opt/aiquila && docker compose --profile monitoring restart prometheus 2>&1"); err != nil {
			fmt.Fprintln(os.Stderr, out)
			return fmt.Errorf("restart prometheus: %w", err)
		}
	}
	if monitoring && stack.HasNextcloud() {
		if err := allowMetrics(sshClient); err != nil {
			return err
		}
		checkMetrics(sshClient)
	}

	// ── 11. Summary ────────────────────────────────────────────────────────
	cur := upgrade.ParseEnv(env.content)
	mcpDomain, ncDomain := cur.Get("MCP_DOMAIN"), cur.Get("NC_DOMAIN")
	var b strings.Builder
	fmt.Fprintf(&b, "  Server:     %s (%s)\n", name, serverIP)
	if stack.HasNextcloud() {
		fmt.Fprintf(&b, "  Nextcloud:  https://%s\n", ncDomain)
	}
	if stack.HasMCP() {
		fmt.Fprintf(&b, "  AIquila:    https://%[1]s\n  MCP URL:    https://%[1]s/mcp\n", mcpDomain)
		b.WriteString(grafanaSummaryLine(monitoring, mcpDomain))
	} else {
		b.WriteString(grafanaSummaryLine(monitoring, ncDomain))
	}
	fmt.Printf(`
╔══════════════════════════════════════╗
║    AIquila rebuild complete          ║
╠══════════════════════════════════════╣
%s╚══════════════════════════════════════╝
`, b.String())
	printSupportNote()
	return nil
}

// loadDeployConfig reads a YAML or JSON deployment config file.
// JSON is detected by a .json extension; everything else is parsed as YAML.
func loadDeployConfig(path string) (*DeployConfig, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return nil, fmt.Errorf("read config file %q: %w", path, err)
	}

	var cfg DeployConfig
	if strings.ToLower(filepath.Ext(path)) == ".json" {
		if err := json.Unmarshal(data, &cfg); err != nil {
			return nil, fmt.Errorf("parse JSON config %q: %w", path, err)
		}
	} else {
		if err := yaml.Unmarshal(data, &cfg); err != nil {
			return nil, fmt.Errorf("parse YAML config %q: %w", path, err)
		}
	}
	return &cfg, nil
}

// mergeString returns flagVal if non-empty, otherwise fileVal.
func mergeString(flagVal, fileVal string) string {
	if flagVal != "" {
		return flagVal
	}
	return fileVal
}

// expandHome expands a leading ~ to the user's home directory.
func expandHome(path string) string {
	if !strings.HasPrefix(path, "~") {
		return path
	}
	home, err := os.UserHomeDir()
	if err != nil {
		return path
	}
	return filepath.Join(home, path[1:])
}
