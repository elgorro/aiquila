// SPDX-License-Identifier: MIT

package main

import (
	"context"
	cryptorand "crypto/rand"
	"fmt"
	"io"
	"math/rand"
	"os"
	"regexp"
	"strconv"
	"strings"
	"time"

	templates "github.com/elgorro/aiquila/hetzner/docker"
	"github.com/elgorro/aiquila/hetzner/internal/config"
	"github.com/elgorro/aiquila/hetzner/internal/dns"
	"github.com/elgorro/aiquila/hetzner/internal/firewall"
	hcloudclient "github.com/elgorro/aiquila/hetzner/internal/hcloud"
	profilepkg "github.com/elgorro/aiquila/hetzner/internal/profile"
	"github.com/elgorro/aiquila/hetzner/internal/provision"
	"github.com/elgorro/aiquila/hetzner/internal/publicip"
	"github.com/elgorro/aiquila/hetzner/internal/secret"
	"github.com/elgorro/aiquila/hetzner/internal/server"
	"github.com/elgorro/aiquila/hetzner/internal/storagebox"
	"github.com/elgorro/aiquila/hetzner/internal/volume"
	"github.com/hetznercloud/hcloud-go/v2/hcloud"
	"github.com/spf13/cobra"
	xssh "golang.org/x/crypto/ssh"
)

var version = "dev"

// componentVersion is the release of the MCP server and the Nextcloud app that
// upgrade installs by default. The release build sets it; the CLI's own version
// is numbered separately.
var componentVersion = ""

var (
	// global flags
	globalProfile string
	logFilePath   string

	// package-level NDJSON logger (initialised by PersistentPreRunE)
	appLog *jsonLogger

	// create flags
	createName       string
	createStack      string
	createType       string
	createImage      string
	createLocation   string
	createSSHKey     string
	createMCPDomain  string
	createNCDomain   string
	createNCURL      string
	createNCUser     string
	createNCPassword string
	// NC self-hosted flags (--stack nextcloud / full)
	createNCAdminUser     string
	createNCAdminPassword string
	createNCMCPUser       string
	// Hetzner Inference — preconfigures the AIquila app's LLM provider
	createInferenceToken       string
	createInferenceModel       string
	createInferenceCreateToken bool
	createInferenceCostCap     string
	createToken                string
	createAcmeEmail            string
	createMonitoring           bool
	createVolumeSize           int
	createLUKS                 bool
	createStorageBox           int
	createStorageBoxPassword   string
	createDryRun               bool
	createNoConfirm            bool
	createLabels               []string
	createDNSZone              string
	createSSHAllowCIDR         string
	createSSHAllowAny          bool
	createNetworkName          string
	createSwap                 string
	createConfig               string
	createPackages             []string
	// createExtraDNSNames are record names in --dns-zone that also point at
	// the new server. Not a flag: `uat up` sets it for its two domains. A flag
	// would let create repoint an existing production record by accident.
	createExtraDNSNames []string

	// destroy flags
	destroyName    string
	destroyToken   string
	destroyDNSZone string
)

func main() {
	rootCmd := &cobra.Command{
		Use:     "aiquila-hetzner",
		Short:   "Provision AIquila on Hetzner Cloud",
		Version: version,
		Long: `aiquila-hetzner — single-command provisioner for AIquila MCP Server on Hetzner Cloud.

Creates a server, configures a firewall (22/80/443), installs Docker via cloud-init,
uploads a production docker-compose stack (Traefik + CrowdSec), and starts the services.`,
	}

	rootCmd.PersistentFlags().StringVar(&globalProfile, "profile", "", "Named configuration profile to use (see 'profile' subcommand)")
	rootCmd.PersistentFlags().StringVar(&logFilePath, "log-file", "aiquila-hetzner.log.json", "NDJSON audit log path (empty string to disable)")

	rootCmd.PersistentPreRunE = func(cmd *cobra.Command, _ []string) error {
		var err error
		appLog, err = openLog(logFilePath, cmd.Name())
		if err != nil {
			fmt.Fprintf(os.Stderr, "WARNING: cannot open log file: %v\n", err)
			appLog, _ = openLog("", cmd.Name()) // fall back to no-op
		}
		return nil
	}

	rootCmd.AddCommand(buildCreateCmd())
	rootCmd.AddCommand(buildDestroyCmd())
	rootCmd.AddCommand(buildListCmd())
	rootCmd.AddCommand(buildStopCmd())
	rootCmd.AddCommand(buildStartCmd())
	rootCmd.AddCommand(buildRestartCmd())
	rootCmd.AddCommand(buildDeleteCmd())
	rootCmd.AddCommand(buildDeployCmd())
	rootCmd.AddCommand(buildLogsCmd())
	rootCmd.AddCommand(buildProfileCmd())
	rootCmd.AddCommand(buildDNSCmd())
	rootCmd.AddCommand(buildFirewallCmd())
	rootCmd.AddCommand(buildNetworkCmd())
	rootCmd.AddCommand(buildSnapshotCmd())
	rootCmd.AddCommand(buildRebuildCmd())
	rootCmd.AddCommand(buildUpgradeCmd())
	rootCmd.AddCommand(buildOptionsCmd())
	rootCmd.AddCommand(buildUATCmd())

	runErr := rootCmd.Execute()
	if appLog != nil {
		appLog.Done(runErr)
		appLog.Close()
	}
	if runErr != nil {
		os.Exit(1)
	}
}

// ── create ────────────────────────────────────────────────────────────────────

// Defaults for create. Hetzner retires server types and images: check its
// changelog (https://docs.hetzner.cloud/changelog) when updating them.
const (
	defaultTypeMCP       = "cpx22" // 4 GB
	defaultTypeNextcloud = "cpx32" // 8 GB
	defaultImage         = "fedora-44"
)

// defaultServerType is the server type for a stack when none is given. The
// stacks with Nextcloud need 8 GB.
func defaultServerType(stack string) string {
	if stack == "mcp" {
		return defaultTypeMCP
	}
	return defaultTypeNextcloud
}

func buildCreateCmd() *cobra.Command {
	cmd := &cobra.Command{
		Use:   "create",
		Short: "Create and provision an AIquila server on Hetzner",
		RunE:  runCreate,
	}

	cmd.Flags().StringVar(&createName, "name", "", "Server name (default: aiquila-<random>)")
	cmd.Flags().StringVar(&createStack, "stack", "mcp", "Stack to deploy: mcp (MCP-only, external NC), nextcloud (NC-only), full (NC+MCP on one server)")
	cmd.Flags().StringVar(&createType, "type", "", "Server type, e.g. cpx22/cpx32/cx23/cx33/ccx13; in ash and hil cpx21/cpx31\n\t\t\t\t(default: "+defaultTypeMCP+" for --stack mcp, "+defaultTypeNextcloud+" for nextcloud and full)")
	cmd.Flags().StringVar(&createImage, "image", defaultImage, "OS image: a Hetzner image of ubuntu, debian, fedora, centos-stream, rocky,\n\t\t\t\talma, opensuse or arch; run 'aiquila-hetzner options' for the current names")
	cmd.Flags().StringVar(&createLocation, "location", "nbg1", "Datacenter location (nbg1/fsn1/hel1/ash/hil/sin)")
	cmd.Flags().StringVar(&createSSHKey, "ssh-key", "", "Path to existing SSH public key (omit to generate Ed25519 pair)")
	cmd.Flags().StringVar(&createMCPDomain, "mcp-domain", "", "FQDN for the MCP server (required for --stack mcp/full)")
	cmd.Flags().StringVar(&createNCDomain, "nc-domain", "", "FQDN for the Nextcloud server (required for --stack nextcloud/full)")
	// External NC flags (--stack mcp)
	cmd.Flags().StringVar(&createNCURL, "nc-url", "", "Nextcloud URL (--stack mcp; or $NEXTCLOUD_URL)")
	cmd.Flags().StringVar(&createNCUser, "nc-user", "", "Deprecated: Nextcloud service account, only used by MCP_INTERNAL_TOKEN (--stack mcp; or $NEXTCLOUD_USER)")
	cmd.Flags().StringVar(&createNCPassword, "nc-password", "", "Deprecated: app password of the service account (--stack mcp; or $NEXTCLOUD_PASSWORD)")
	// Self-hosted NC flags (--stack nextcloud/full)
	cmd.Flags().StringVar(&createNCAdminUser, "nc-admin-user", "admin", "Nextcloud admin username (--stack nextcloud/full)")
	cmd.Flags().StringVar(&createNCAdminPassword, "nc-admin-password", "", "Nextcloud admin password (--stack nextcloud/full)")
	cmd.Flags().StringVar(&createNCMCPUser, "nc-mcp-user", defaultNCMCPUser,
		"Non-admin account the Nextcloud app's MCP connection acts as, created during provisioning (--stack full)")
	cmd.Flags().StringVar(&createInferenceToken, "hetzner-inference-token", "",
		"Hetzner Inference Token — preconfigures AIquila to use it as LLM provider\n\t\t\t\t(--stack nextcloud/full; or $HETZNER_INFERENCE_TOKEN; usage-based billing;\n\t\t\t\t create one in Hetzner Console: project → Inference → Create Inference Token)")
	cmd.Flags().StringVar(&createInferenceModel, "hetzner-inference-model", "",
		"Model id for the Hetzner Inference provider, e.g. zai-org/GLM-5.3-Flash for image input\n\t\t\t\t(default: the app's built-in default, Aleph-Alpha/Kolibri-1)")
	cmd.Flags().BoolVar(&createInferenceCreateToken, "hetzner-inference-create-token", false,
		"Create a usage-based Inference Token <name>-inference through the Hetzner API instead of passing one;\n\t\t\t\t'destroy' deletes it (--stack nextcloud/full)")
	cmd.Flags().StringVar(&createInferenceCostCap, "hetzner-inference-cost-cap", "",
		"Monthly consumption cap in EUR excl. VAT for --hetzner-inference-create-token, e.g. 5.00\n\t\t\t\t(default: Hetzner's, €10)")
	cmd.Flags().StringVar(&createToken, "token", "", "Hetzner API token (default: $HCLOUD_TOKEN)")
	cmd.Flags().StringVar(&createAcmeEmail, "acme-email", "", "Email for Let's Encrypt cert expiry notices (optional)")
	cmd.Flags().BoolVar(&createMonitoring, "monitoring", false, "Start monitoring profile (Prometheus + Grafana at /grafana)")
	cmd.Flags().IntVar(&createVolumeSize, "volume-size", 0, "Create Hetzner Cloud Volume (GB) and mount at /opt/aiquila")
	cmd.Flags().BoolVar(&createLUKS, "luks", false, "[EXPERIMENTAL] LUKS-encrypt the Cloud Volume (requires --volume-size)")
	cmd.Flags().IntVar(&createStorageBox, "storage-box", 0,
		"Hetzner Storage Box ID — mount at /mnt/storagebox via CIFS")
	cmd.Flags().StringVar(&createStorageBoxPassword, "storage-box-password", "",
		"CIFS password for the storage box (default: auto-generate; env: $HETZNER_STORAGE_BOX_PASSWORD)")
	cmd.Flags().BoolVar(&createDryRun, "dry-run", false, "Print what would be created without making any API calls")
	cmd.Flags().StringArrayVar(&createLabels, "label", nil, "Resource label key=value (repeatable, applied to server/firewall/key/volume)")
	cmd.Flags().StringVar(&createDNSZone, "dns-zone", "", "Hetzner DNS zone (e.g. example.com) — creates <name>.<zone> A record after server IP is known")
	cmd.Flags().StringVar(&createSSHAllowCIDR, "ssh-allow-cidr", "",
		"Restrict SSH (port 22) to this CIDR (e.g. 203.0.113.0/24); default: your detected public IP")
	cmd.Flags().BoolVar(&createSSHAllowAny, "ssh-allow-any", false,
		"Allow SSH (port 22) from any IP (0.0.0.0/0) — disables public-IP auto-detection")
	cmd.Flags().StringVar(&createNetworkName, "network", "", "Attach server to this private network (must exist; create with 'network create')")
	cmd.Flags().StringVar(&createSwap, "swap", "", "Create a swap file of this size (e.g. 1G, 2G) — useful for types with 2-4 GB of memory")
	cmd.Flags().StringVar(&createConfig, "config", "", "Path to YAML or JSON deployment config file")
	cmd.Flags().StringArrayVar(&createPackages, "package", nil, "Extra package to install via cloud-init (repeatable; distro-native pkg manager)")
	cmd.Flags().BoolVar(&createNoConfirm, "noconfirm", false,
		"Skip interactive prompts; all warnings are still printed (useful for CI/CD)")

	return cmd
}

func runCreate(cmd *cobra.Command, _ []string) error {
	// ── 1. Env var fallbacks for MCP external-NC credentials ───────────────
	if createNCURL == "" {
		createNCURL = os.Getenv("NEXTCLOUD_URL")
	}
	if createNCUser == "" {
		createNCUser = os.Getenv("NEXTCLOUD_USER")
	}
	if createNCPassword == "" {
		createNCPassword = os.Getenv("NEXTCLOUD_PASSWORD")
	}

	// ── 2b. Profile credential fallback ────────────────────────────────────
	{
		cfg, err := profilepkg.Load()
		if err == nil {
			if p, _, ok := cfg.Active(globalProfile); ok {
				if createNCURL == "" {
					createNCURL = p.NextcloudURL
				}
				if createNCUser == "" {
					createNCUser = p.NextcloudUser
				}
				if createNCPassword == "" {
					createNCPassword = p.NextcloudPassword
				}
				if createAcmeEmail == "" {
					createAcmeEmail = p.AcmeEmail
				}
			}
		}
	}

	// ── 2c. Config file fallbacks ──────────────────────────────────────────
	var fileCfg DeployConfig
	if createConfig != "" {
		fc, err := loadDeployConfig(createConfig)
		if err != nil {
			return err
		}
		fileCfg = *fc
	}
	if createName == "" {
		createName = fileCfg.Name
	}
	if createMCPDomain == "" {
		createMCPDomain = fileCfg.Domain
	}
	if createNCURL == "" {
		createNCURL = fileCfg.NCURL
	}
	if createNCUser == "" {
		createNCUser = fileCfg.NCUser
	}
	if createNCPassword == "" {
		createNCPassword = fileCfg.NCPassword
	}
	if createAcmeEmail == "" {
		createAcmeEmail = fileCfg.AcmeEmail
	}
	if createSSHKey == "" {
		createSSHKey = fileCfg.SSHKey
	}
	if createToken == "" {
		createToken = fileCfg.Token
	}
	if fileCfg.Monitoring {
		createMonitoring = true
	}
	if !cmd.Flags().Changed("stack") && fileCfg.Stack != "" {
		createStack = fileCfg.Stack
	}
	if !cmd.Flags().Changed("image") && fileCfg.Image != "" {
		createImage = fileCfg.Image
	}
	if !cmd.Flags().Changed("location") && fileCfg.Location != "" {
		createLocation = fileCfg.Location
	}
	if createType == "" {
		createType = fileCfg.Type
	}
	if createType == "" {
		createType = defaultServerType(createStack)
	}
	if createSwap == "" && fileCfg.Swap != "" {
		createSwap = fileCfg.Swap
	}
	if createVolumeSize == 0 && fileCfg.VolumeSize != 0 {
		createVolumeSize = fileCfg.VolumeSize
	}
	if !createLUKS && fileCfg.LUKS {
		createLUKS = true
	}
	if createStorageBox == 0 && fileCfg.StorageBox != 0 {
		createStorageBox = fileCfg.StorageBox
	}
	if createStorageBoxPassword == "" {
		createStorageBoxPassword = fileCfg.StorageBoxPassword
	}
	if createNetworkName == "" && fileCfg.Network != "" {
		createNetworkName = fileCfg.Network
	}
	if len(createLabels) == 0 && len(fileCfg.Labels) > 0 {
		createLabels = fileCfg.Labels
	}
	if createDNSZone == "" && fileCfg.DNSZone != "" {
		createDNSZone = fileCfg.DNSZone
	}
	if createSSHAllowCIDR == "" && fileCfg.SSHAllowCIDR != "" {
		createSSHAllowCIDR = fileCfg.SSHAllowCIDR
	}
	if !cmd.Flags().Changed("ssh-allow-any") && fileCfg.SSHAllowAny {
		createSSHAllowAny = true
	}
	if createNCDomain == "" && fileCfg.NCDomain != "" {
		createNCDomain = fileCfg.NCDomain
	}
	if !cmd.Flags().Changed("nc-admin-user") && fileCfg.NCAdminUser != "" {
		createNCAdminUser = fileCfg.NCAdminUser
	}
	if createNCAdminPassword == "" && fileCfg.NCAdminPassword != "" {
		createNCAdminPassword = fileCfg.NCAdminPassword
	}
	if !cmd.Flags().Changed("nc-mcp-user") && fileCfg.NCMCPUser != "" {
		createNCMCPUser = fileCfg.NCMCPUser
	}
	if createInferenceToken == "" && fileCfg.InferenceToken != "" {
		createInferenceToken = fileCfg.InferenceToken
	}
	if createInferenceModel == "" && fileCfg.InferenceModel != "" {
		createInferenceModel = fileCfg.InferenceModel
	}
	if !cmd.Flags().Changed("hetzner-inference-create-token") && fileCfg.InferenceCreateToken {
		createInferenceCreateToken = true
	}
	if createInferenceCostCap == "" && fileCfg.InferenceCostCap != "" {
		createInferenceCostCap = fileCfg.InferenceCostCap
	}
	if createInferenceToken == "" && !createInferenceCreateToken {
		createInferenceToken = os.Getenv("HETZNER_INFERENCE_TOKEN")
	}

	// Packages: config file takes priority over CLI --package flags.
	var packages []string
	if len(fileCfg.Packages) > 0 {
		packages = fileCfg.Packages
	} else {
		packages = createPackages
	}

	if createStorageBoxPassword == "" {
		createStorageBoxPassword = os.Getenv("HETZNER_STORAGE_BOX_PASSWORD")
	}

	// ── 3. Validate flags per stack ────────────────────────────────────────
	var missing []string
	switch createStack {
	case "mcp":
		if createMCPDomain == "" {
			missing = append(missing, "--mcp-domain")
		}
		if createNCURL == "" {
			missing = append(missing, "--nc-url / $NEXTCLOUD_URL")
		}
	case "nextcloud":
		if createNCDomain == "" {
			missing = append(missing, "--nc-domain")
		}
		if createNCAdminPassword == "" {
			missing = append(missing, "--nc-admin-password")
		}
	case "full":
		if createMCPDomain == "" {
			missing = append(missing, "--mcp-domain")
		}
		if createNCDomain == "" {
			missing = append(missing, "--nc-domain")
		}
		if createNCAdminPassword == "" {
			missing = append(missing, "--nc-admin-password")
		}
		if createNCMCPUser == "" {
			missing = append(missing, "--nc-mcp-user")
		}
	default:
		return fmt.Errorf("unknown --stack %q: must be mcp, nextcloud, or full", createStack)
	}

	// The inference token configures the AIquila app, which only exists on a
	// self-hosted Nextcloud. On --stack mcp the app lives on the external
	// instance we do not control, so the flag has nothing to act on.
	if createInferenceCreateToken && createInferenceToken != "" {
		return fmt.Errorf("--hetzner-inference-create-token and --hetzner-inference-token are mutually exclusive")
	}
	if err := validateCostCap(createInferenceCostCap); err != nil {
		return err
	}
	if (createInferenceToken != "" || createInferenceCreateToken) && createStack == "mcp" {
		fmt.Fprintln(os.Stderr, "WARNING: Hetzner Inference needs a self-hosted Nextcloud (--stack nextcloud/full); ignoring")
		createInferenceToken = ""
		createInferenceModel = ""
		createInferenceCreateToken = false
		createInferenceCostCap = ""
	}
	if createInferenceModel != "" && createInferenceToken == "" && !createInferenceCreateToken {
		fmt.Fprintln(os.Stderr, "WARNING: --hetzner-inference-model requires --hetzner-inference-token or --hetzner-inference-create-token; ignoring")
		createInferenceModel = ""
	}
	if createInferenceCostCap != "" && !createInferenceCreateToken {
		fmt.Fprintln(os.Stderr, "WARNING: --hetzner-inference-cost-cap requires --hetzner-inference-create-token; ignoring")
		createInferenceCostCap = ""
	}
	if len(missing) > 0 {
		return fmt.Errorf("required values missing: %s", strings.Join(missing, ", "))
	}

	if createLUKS && createVolumeSize == 0 {
		fmt.Fprintln(os.Stderr, "WARNING: --luks requires --volume-size; ignoring --luks")
		createLUKS = false
	}

	// Resolve the SSH firewall source before anything is created, so a bad CIDR
	// fails before a server is billed. Under --dry-run we never reach out to the
	// network; the plan just states that detection happens at create time.
	sshSourceDesc, err := resolveSSHAllowCIDR(context.Background(), createDryRun)
	if err != nil {
		return err
	}

	if createName == "" {
		createName = "aiquila-" + randomSuffix(6)
	}

	// ── 4. Parse labels ────────────────────────────────────────────────────
	labels, err := parseLabels(createLabels)
	if err != nil {
		return err
	}

	// ── 5. Dry-run — print plan and exit ───────────────────────────────────
	if createDryRun {
		return printDryRun(createSwap, packages, sshSourceDesc)
	}

	// ── 5b. Cost confirmation ───────────────────────────────────────────────
	if err := confirmCost(createType, createLocation, createNoConfirm); err != nil {
		return err
	}

	ctx := context.Background()
	fmt.Printf("==> aiquila-hetzner create (stack=%s)\n", createStack)
	appLog.Info("start", "creating server",
		"name", createName, "type", createType,
		"location", createLocation, "stack", createStack)

	// ── 6. SSH key ─────────────────────────────────────────────────────────
	fmt.Println("\n── SSH key")
	var privKeyPath, pubKeyContent string

	if createSSHKey != "" {
		content, err := provision.LoadPublicKey(createSSHKey)
		if err != nil {
			return err
		}
		pubKeyContent = content
		privKeyPath = strings.TrimSuffix(createSSHKey, ".pub")
		fmt.Printf("  Using provided SSH key: %s\n", createSSHKey)
	} else {
		kp, err := provision.GenerateKeyPair()
		if err != nil {
			return fmt.Errorf("generate SSH key pair: %w", err)
		}
		privKeyPath = kp.PrivatePath
		pubKeyContent = kp.PublicKey
	}

	// ── 7. Init hcloud client ──────────────────────────────────────────────
	fmt.Println("\n── Hetzner Cloud API")
	client, err := hcloudclient.NewClient(createToken, globalProfile)
	if err != nil {
		return err
	}

	// ── 8. Upload SSH public key to Hetzner (idempotent) ──────────────────
	hcloudKeyName, err := ensureSSHKey(ctx, client, createName, pubKeyContent, labels)
	if err != nil {
		return err
	}

	// ── 8b. Look up private network (if requested) ─────────────────────────
	var createNetworks []*hcloud.Network
	if createNetworkName != "" {
		fmt.Println("\n── Private network")
		net, _, err := client.Network.GetByName(ctx, createNetworkName)
		if err != nil {
			return fmt.Errorf("look up network %q: %w", createNetworkName, err)
		}
		if net == nil {
			return fmt.Errorf("network %q not found — create it first with 'network create'", createNetworkName)
		}
		fmt.Printf("  Found network %q (id=%d)\n", net.Name, net.ID)
		createNetworks = []*hcloud.Network{net}
	}

	// ── 9. Create server with cloud-init userData ──────────────────────────
	fmt.Println("\n── Creating server")
	srv, err := server.Create(ctx, client, server.Options{
		Name:       createName,
		ServerType: createType,
		Image:      createImage,
		Location:   createLocation,
		SSHKeyName: hcloudKeyName,
		UserData:   cloudInitYAML(createSwap, packages),
		Labels:     labels,
		Networks:   createNetworks,
	})
	if err != nil {
		return err
	}
	serverIP := srv.PublicNet.IPv4.IP.String()
	appLog.Info("server", "server created", "server", createName, "ip", serverIP)
	// Hetzner reuses IPs: a key recorded for this address belongs to an older
	// server. The first connection below records the new server's key, and
	// every later command checks it.
	if err := provision.ForgetHost(serverIP); err != nil {
		return err
	}

	// provisionedSrv is non-nil once the server exists; used for partial-failure handling.
	provisionedSrv := srv

	provisionErr := func() error {
		// ── 10. DNS record (before Traefik starts requesting certs) ───────────
		if createDNSZone != "" {
			fmt.Println("\n── DNS")
			for _, record := range append([]string{createName}, createExtraDNSNames...) {
				if err := dns.EnsureRecord(ctx, client, createDNSZone, record, serverIP, "A"); err != nil {
					return err
				}
				ipv6 := srv.PublicNet.IPv6.IP
				if ipv6 != nil && !ipv6.IsUnspecified() {
					// Use the first host address of the /64 prefix (/64 → ::1 suffix).
					ipv6Host := ipv6.Mask(srv.PublicNet.IPv6.Network.Mask)
					ipv6Host[len(ipv6Host)-1] = 1
					if err := dns.EnsureRecord(ctx, client, createDNSZone, record, ipv6Host.String(), "AAAA"); err != nil {
						return err
					}
				}
			}
		}

		// ── 11. Create firewall + attach to server ─────────────────────────────
		fmt.Println("\n── Firewall")
		if _, err := firewall.Setup(ctx, client, createName+"-fw", srv, labels, createSSHAllowCIDR); err != nil {
			return err
		}

		// ── 12. Create + attach Hetzner Cloud Volume (if requested) ────────────
		var volumeDevicePath string
		if createVolumeSize > 0 {
			fmt.Println("\n── Cloud Volume")
			var err error
			_, volumeDevicePath, err = volume.Create(ctx, client, srv, createName+"-vol", createVolumeSize, labels)
			if err != nil {
				return err
			}
		}

		// ── 12a. Hetzner Inference Token (if requested) ─────────────────────
		if createInferenceCreateToken {
			fmt.Println("\n── Hetzner Inference Token")
			key, err := createInferenceTokenFor(ctx, client, createName, createInferenceCostCap, labels)
			if err != nil {
				return err
			}
			createInferenceToken = key
		}

		// ── 12b. Storage Box ─────────────────────────────────────────────────────
		var storageBoxLogin, storageBoxHost, sbPassword string
		if createStorageBox > 0 {
			fmt.Println("\n── Storage Box")
			storageBoxLogin, storageBoxHost, sbPassword, err = setupStorageBox(
				ctx, client, int64(createStorageBox), createStorageBoxPassword, cryptorand.Reader)
			if err != nil {
				return err
			}
		}

		// ── 13. Wait for SSH ────────────────────────────────────────────────────
		fmt.Println("\n── Waiting for SSH")
		sshClient, err := provision.WaitAndDial(serverIP, privKeyPath)
		if err != nil {
			return err
		}
		defer sshClient.Close()

		appLog.Info("ssh", "SSH connected", "ip", serverIP)

		// ── 14. Wait for cloud-init to finish ───────────────────────────────────
		fmt.Println("\n── Waiting for cloud-init / Docker install")
		if err := provision.WaitCloudInit(sshClient); err != nil {
			return err
		}

		// ── 15. Format + mount volume (if requested) ────────────────────────────
		if createVolumeSize > 0 {
			fmt.Println("\n── Mounting volume")
			if createLUKS {
				if err := volume.SetupLUKS(sshClient, volumeDevicePath); err != nil {
					return err
				}
			} else {
				if err := volume.FormatAndMount(sshClient, volumeDevicePath); err != nil {
					return err
				}
			}
		}

		// ── 15b. Mount Storage Box ───────────────────────────────────────────────
		if createStorageBox > 0 {
			fmt.Println("\n── Mounting Storage Box")
			if err := storagebox.Mount(sshClient, storageBoxHost, storageBoxLogin, sbPassword); err != nil {
				return err
			}
		}

		// ── 16. Stack-specific provisioning ─────────────────────────────────────
		switch createStack {
		case "mcp":
			return provisionMCPStack(sshClient, srv, serverIP, privKeyPath)
		case "nextcloud":
			return provisionNCStack(sshClient, srv, serverIP, privKeyPath)
		case "full":
			return provisionFullStack(sshClient, srv, serverIP, privKeyPath)
		}
		return nil
	}()

	if provisionErr != nil {
		printPartialSummary(provisionedSrv, privKeyPath)
		if createNoConfirm {
			fmt.Println("\n  --noconfirm set — deleting partial deployment…")
			_ = cleanupServer(ctx, client, createName, createDNSZone)
		} else {
			if !askKeepOrDelete() {
				fmt.Println("\n── Deleting partial deployment")
				_ = cleanupServer(ctx, client, createName, createDNSZone)
			} else {
				fmt.Printf("\n  Keeping server.  To delete later:\n"+
					"    aiquila-hetzner delete --name %s\n", createName)
			}
		}
		return provisionErr
	}
	return nil
}

// provisionMCPStack uploads MCP stack files and starts services (external Nextcloud).
func provisionMCPStack(sshClient *xssh.Client, srv *hcloud.Server, serverIP, privKeyPath string) error {
	fmt.Println("\n── Generating configuration")
	env, err := config.Generate(createNCURL, createNCUser, createNCPassword, createMCPDomain, createAcmeEmail)
	if err != nil {
		return err
	}

	// CrowdSec always on local SSD — never goes to storage box.
	if _, err := provision.RunCommand(sshClient, "mkdir -p /opt/crowdsec"); err != nil {
		return fmt.Errorf("prepare data dirs: %w", err)
	}

	fmt.Println("\n── Uploading files to /opt/aiquila")
	uploader, err := provision.NewUploader(sshClient)
	if err != nil {
		return err
	}
	defer uploader.Close()

	uploads := []struct{ path, content string }{
		{"/opt/aiquila/docker-compose.yml", templates.MCPDockerCompose},
		{"/opt/aiquila/traefik.yml", strings.ReplaceAll(templates.MCPTraefik, "${ACME_EMAIL}", env.AcmeEmail)},
		{"/opt/aiquila/crowdsec/acquis.yml", templates.MCPCrowdSecAcquis},
		{"/opt/aiquila/.env", env.Render()},
	}
	if createMonitoring {
		uploads = append(uploads, struct{ path, content string }{
			prometheusConfigPath, templates.MCPPrometheus,
		})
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

	fmt.Println("\n── Starting Docker services")
	composeCmd := "cd /opt/aiquila && docker compose up -d 2>&1"
	if createMonitoring {
		composeCmd = "cd /opt/aiquila && docker compose --profile monitoring up -d 2>&1"
	}
	out, err := provision.RunCommand(sshClient, composeCmd)
	if err != nil {
		fmt.Fprintln(os.Stderr, out)
		return fmt.Errorf("docker compose up: %w", err)
	}
	fmt.Print(out)

	return printMCPSummary(srv, serverIP, privKeyPath)
}

// provisionNCStack uploads NC stack files, builds the image, waits for Nextcloud,
// then installs the AIquila app via OCC.
func provisionNCStack(sshClient *xssh.Client, srv *hcloud.Server, serverIP, privKeyPath string) error {
	fmt.Println("\n── Generating configuration")
	ncEnv, err := config.GenerateNC(createNCDomain, createNCAdminUser, createNCAdminPassword, createAcmeEmail)
	if err != nil {
		return err
	}

	// CrowdSec always on local SSD.
	if _, err := provision.RunCommand(sshClient, "mkdir -p /opt/crowdsec"); err != nil {
		return fmt.Errorf("prepare crowdsec dir: %w", err)
	}
	// nc_data: symlink to storage box if present, otherwise local.
	if createStorageBox > 0 {
		cmds := "mkdir -p /mnt/storagebox/nextcloud /opt/aiquila/data && " +
			"ln -sf /mnt/storagebox/nextcloud /opt/aiquila/data/nc"
		if _, err := provision.RunCommand(sshClient, cmds); err != nil {
			return fmt.Errorf("prepare nc data dir: %w", err)
		}
	} else {
		if _, err := provision.RunCommand(sshClient, "mkdir -p /opt/aiquila/data/nc"); err != nil {
			return fmt.Errorf("prepare nc data dir: %w", err)
		}
	}

	fmt.Println("\n── Uploading files to /opt/aiquila")
	uploader, err := provision.NewUploader(sshClient)
	if err != nil {
		return err
	}
	defer uploader.Close()

	uploads := []struct{ path, content string }{
		{"/opt/aiquila/docker-compose.yml", templates.NCDockerCompose},
		{"/opt/aiquila/traefik.yml", strings.ReplaceAll(templates.NCTraefik, "${ACME_EMAIL}", ncEnv.AcmeEmail)},
		{"/opt/aiquila/crowdsec/acquis.yml", templates.NCCrowdSecAcquis},
		{"/opt/aiquila/.env", ncEnv.Render()},
	}
	if createMonitoring {
		uploads = append(uploads, struct{ path, content string }{prometheusConfigPath, templates.NCPrometheus})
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

	fmt.Println("\n── Starting Docker services")
	out, err := provision.RunCommand(sshClient, "cd /opt/aiquila && docker compose up -d 2>&1")
	if err != nil {
		fmt.Fprintln(os.Stderr, out)
		return fmt.Errorf("docker compose up: %w", err)
	}
	fmt.Print(out)

	fmt.Println("\n── Waiting for Nextcloud first-run initialisation (~3-5 min)")
	waitCmd := `timeout 600 bash -c 'until curl -sf http://localhost/status.php 2>/dev/null | grep -q "\"installed\":true"; do echo -n "."; sleep 10; done; echo " done."'`
	out, err = provision.RunCommand(sshClient, waitCmd)
	if err != nil {
		fmt.Fprintln(os.Stderr, out)
		return fmt.Errorf("wait for Nextcloud: %w", err)
	}
	fmt.Print(out)

	if err := installAiquilaAppFromStore(sshClient); err != nil {
		return err
	}

	if createMonitoring {
		if err := startMonitoring(sshClient); err != nil {
			return err
		}
		checkMetrics(sshClient)
	}

	return printNCSummary(srv, serverIP, privKeyPath)
}

// provisionFullStack uploads full stack files, builds the NC image, waits for
// Nextcloud, installs AIquila via OCC, then starts all services.
func provisionFullStack(sshClient *xssh.Client, srv *hcloud.Server, serverIP, privKeyPath string) error {
	fmt.Println("\n── Generating configuration")
	// For the full stack, MCP connects to NC over the internal Docker network.
	// NC_MCP_PASSWORD stays empty until the service account exists: it is
	// created via OCC once NC is up, and the .env is uploaded again with it.
	fullEnv, err := config.GenerateFull(
		createNCDomain, createMCPDomain,
		createNCAdminUser, createNCAdminPassword,
		createNCMCPUser, "",
		createAcmeEmail,
	)
	if err != nil {
		return err
	}

	// CrowdSec always on local SSD.
	if _, err := provision.RunCommand(sshClient, "mkdir -p /opt/crowdsec"); err != nil {
		return fmt.Errorf("prepare crowdsec dir: %w", err)
	}
	// nc_data: symlink to storage box if present, otherwise local.
	if createStorageBox > 0 {
		cmds := "mkdir -p /mnt/storagebox/nextcloud /opt/aiquila/data && " +
			"ln -sf /mnt/storagebox/nextcloud /opt/aiquila/data/nc"
		if _, err := provision.RunCommand(sshClient, cmds); err != nil {
			return fmt.Errorf("prepare nc data dir: %w", err)
		}
	} else {
		if _, err := provision.RunCommand(sshClient, "mkdir -p /opt/aiquila/data/nc"); err != nil {
			return fmt.Errorf("prepare nc data dir: %w", err)
		}
	}

	fmt.Println("\n── Uploading files to /opt/aiquila")
	uploader, err := provision.NewUploader(sshClient)
	if err != nil {
		return err
	}
	defer uploader.Close()

	uploads := []struct{ path, content string }{
		{"/opt/aiquila/docker-compose.yml", templates.FullDockerCompose},
		{"/opt/aiquila/traefik.yml", strings.ReplaceAll(templates.FullTraefik, "${ACME_EMAIL}", fullEnv.AcmeEmail)},
		{"/opt/aiquila/crowdsec/acquis.yml", templates.FullCrowdSecAcquis},
		{"/opt/aiquila/.env", fullEnv.Render()},
	}
	if createMonitoring {
		uploads = append(uploads, struct{ path, content string }{prometheusConfigPath, templates.FullPrometheus})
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

	fmt.Println("\n── Starting NC services (Nextcloud + cron + DB + Redis + Traefik + CrowdSec)")
	// Start NC services first; MCP will start after app password is generated.
	out, err := provision.RunCommand(sshClient, "cd /opt/aiquila && docker compose up -d nc nc-cron nc-db nc-redis traefik crowdsec 2>&1")
	if err != nil {
		fmt.Fprintln(os.Stderr, out)
		return fmt.Errorf("docker compose up (NC): %w", err)
	}
	fmt.Print(out)

	fmt.Println("\n── Waiting for Nextcloud first-run initialisation (~3-5 min)")
	waitCmd := `timeout 600 bash -c 'until curl -sf http://localhost/status.php 2>/dev/null | grep -q "\"installed\":true"; do echo -n "."; sleep 10; done; echo " done."'`
	out, err = provision.RunCommand(sshClient, waitCmd)
	if err != nil {
		fmt.Fprintln(os.Stderr, out)
		return fmt.Errorf("wait for Nextcloud: %w", err)
	}
	fmt.Print(out)

	if err := installAiquilaAppFromStore(sshClient); err != nil {
		return err
	}

	appPass, err := createMCPServiceAccount(sshClient, createNCMCPUser)
	if err != nil {
		return err
	}
	fullEnv.NCMCPPassword = appPass
	if err := uploader.WriteFile("/opt/aiquila/.env", fullEnv.Render()); err != nil {
		return fmt.Errorf("upload .env with the MCP app password: %w", err)
	}
	if err := uploader.Chmod("/opt/aiquila/.env", 0o600); err != nil {
		return fmt.Errorf("secure .env: %w", err)
	}
	fmt.Println("  NC_MCP_USER / NC_MCP_PASSWORD written to /opt/aiquila/.env")

	// Auto-register the MCP server in the AIquila NC app so it connects on first boot
	fmt.Println("\n── Registering MCP server in AIquila app")
	registerCmd := fmt.Sprintf(
		`docker compose -f /opt/aiquila/docker-compose.yml exec -T nc php occ aiquila:mcp:add `+
			`--name "AIquila MCP" --url "http://mcp:3339/mcp" --auth bearer --token "%s"`,
		fullEnv.MCPInternalToken,
	)
	regOut, regErr := provision.RunCommand(sshClient, registerCmd)
	if regErr != nil {
		fmt.Fprintf(os.Stderr, "  Warning: MCP registration failed: %v\n%s", regErr, regOut)
	} else {
		fmt.Print(regOut)
	}

	fmt.Println("\n── Starting MCP service")
	out, err = provision.RunCommand(sshClient, "cd /opt/aiquila && docker compose up -d mcp 2>&1")
	if err != nil {
		fmt.Fprintln(os.Stderr, out)
		return fmt.Errorf("docker compose up (MCP): %w", err)
	}
	fmt.Print(out)

	if createMonitoring {
		if err := startMonitoring(sshClient); err != nil {
			return err
		}
		checkMetrics(sshClient)
	}

	return printFullSummary(srv, serverIP, privKeyPath)
}

// defaultNCMCPUser is the service account the full stack creates for the
// Nextcloud app's MCP connection (MCP_INTERNAL_TOKEN acts as it).
const defaultNCMCPUser = "aiquila-mcp"

// createMCPServiceAccount creates the Nextcloud account MCP_INTERNAL_TOKEN acts
// as and returns a fresh app password for it. A new account gets a random login
// password that never leaves the server; it is only needed so the app password
// carries it. An existing account (e.g. --nc-mcp-user set to the admin) is kept
// and only gets a new app password.
func createMCPServiceAccount(sshClient *xssh.Client, user string) (string, error) {
	fmt.Printf("\n── Creating Nextcloud service account %q for the MCP server\n", user)
	u := shellQuote(user)
	script := `set -e
cd /opt/aiquila
if docker compose exec -T nc php occ user:info ` + u + ` >/dev/null 2>&1; then
  echo "  Account exists — adding an app password only." >&2
  docker compose exec -T nc php occ user:auth-tokens:add --no-interaction --name "AIquila MCP" ` + u + `
else
  NC_PASS="$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')"
  export NC_PASS
  docker compose exec -T -e NC_PASS nc php occ user:add --password-from-env --display-name "AIquila MCP" ` + u + ` >&2
  docker compose exec -T -e NC_PASS nc php occ user:auth-tokens:add --password-from-env --no-interaction --name "AIquila MCP" ` + u + `
fi`
	out, err := provision.RunCommand(sshClient, "bash -c "+shellQuote(script))
	if err != nil {
		return "", fmt.Errorf("create MCP service account: %w", err)
	}
	appPass, ok := parseAppPassword(out)
	if !ok {
		return "", fmt.Errorf("create MCP service account: no app password in OCC output — check the Nextcloud log")
	}
	fmt.Println("  App password generated.")
	return appPass, nil
}

// parseAppPassword picks the token from `occ user:auth-tokens:add`, which
// prints "app password:" followed by the token on its own line. Other output
// (warnings, the account creation message) is ignored.
func parseAppPassword(out string) (string, bool) {
	lines := strings.Split(strings.TrimSpace(out), "\n")
	for i := len(lines) - 1; i >= 0; i-- {
		tok := strings.TrimSpace(lines[i])
		if appPasswordRe.MatchString(tok) {
			return tok, true
		}
	}
	return "", false
}

var appPasswordRe = regexp.MustCompile(`^[A-Za-z0-9]{32,}$`)

// companionApps are the Nextcloud apps the AIquila tools work with. They are a
// convenience: one the app store does not offer for this Nextcloud version is
// skipped with a warning.
var companionApps = []string{"spreed", "notes", "tasks"}

// ncSetupCommands are the settings every provisioned Nextcloud needs. A failure
// stops the provisioning.
var ncSetupCommands = []string{
	`config:system:set trusted_proxies 0 --value="172.16.0.0/12"`,
	`config:system:set forwarded_for_headers 0 --value="HTTP_X_FORWARDED_FOR"`,
	"config:system:set maintenance_window_start --type=integer --value=1",
	"background:cron",
	"db:add-missing-indices",
	"maintenance:repair --include-expensive",
}

// ncSetupScript is what runs in the Nextcloud container after its first start:
// the AIquila app, the companion apps, then the settings.
func ncSetupScript() string {
	var b strings.Builder
	b.WriteString("set -e\nphp occ app:install aiquila\n")
	for _, app := range companionApps {
		// app:install fails for an app that is already there; enabling it is enough then.
		fmt.Fprintf(&b, "php occ app:install %[1]s || php occ app:enable %[1]s || echo \"WARNING: could not install the %[1]s app, skipping it\"\n", app)
	}
	for _, c := range ncSetupCommands {
		b.WriteString("php occ " + c + "\n")
	}
	b.WriteString(allowMetricsScript)
	return b.String()
}

// installAiquilaAppFromStore installs the AIquila Nextcloud app from the app
// store, the companion apps, and applies the Nextcloud settings.
func installAiquilaAppFromStore(sshClient *xssh.Client) error {
	fmt.Println("\n── Installing AIquila app from Nextcloud app store")
	installCmd := "docker compose -f /opt/aiquila/docker-compose.yml exec -T nc bash -c " + shellQuote(ncSetupScript()) + " 2>&1"
	out, err := provision.RunCommand(sshClient, installCmd)
	if err != nil {
		fmt.Fprintln(os.Stderr, out)
		return fmt.Errorf("set up Nextcloud and the AIquila app: %w", err)
	}
	fmt.Print(out)
	fmt.Println("AIquila app installed from store.")

	return configureInferenceProvider(sshClient)
}

// configureInferenceProvider points the freshly installed AIquila app at the
// Hetzner Inference API when a token was supplied. The token is passed through
// occ (which stores it in Nextcloud's encrypted credential manager) and is
// never echoed back to the terminal.
func configureInferenceProvider(sshClient *xssh.Client) error {
	if createInferenceToken == "" {
		return nil
	}
	fmt.Println("\n── Configuring Hetzner Inference as the AIquila LLM provider")

	args := fmt.Sprintf("--provider hetzner --provider-key %s", shellQuote(createInferenceToken))
	if createInferenceModel != "" {
		args += fmt.Sprintf(" --provider-model %s", shellQuote(createInferenceModel))
	}
	configureCmd := fmt.Sprintf(
		"docker compose -f /opt/aiquila/docker-compose.yml exec -T nc php occ aiquila:configure %s", args)

	out, err := provision.RunCommand(sshClient, configureCmd)
	if err != nil {
		fmt.Fprintln(os.Stderr, redactSecret(out, createInferenceToken))
		return fmt.Errorf("configure Hetzner Inference provider: %w", err)
	}
	fmt.Print(redactSecret(out, createInferenceToken))
	fmt.Println("Hetzner Inference configured. Billing is usage-based, capped per token in Hetzner Console; the service has no SLA.")
	return nil
}

// shellQuote wraps a value in single quotes for safe interpolation into a
// remote shell command.
func shellQuote(v string) string {
	return "'" + strings.ReplaceAll(v, "'", `'\''`) + "'"
}

// redactSecret removes a secret from command output before it is printed.
func redactSecret(out, secret string) string {
	if secret == "" {
		return out
	}
	return strings.ReplaceAll(out, secret, "***")
}

// confirmCost prints a cost warning and, unless noConfirm is set, prompts the
// user to confirm before the first billable API call.
func confirmCost(serverType, location string, noConfirm bool) error {
	fmt.Printf("\n⚠  This will create a Hetzner Cloud server (%s in %s) and incur costs.\n",
		serverType, location)
	if noConfirm {
		fmt.Println("   --noconfirm set — proceeding automatically.")
		return nil
	}
	fmt.Print("   Continue? [y/N]: ")
	var answer string
	fmt.Scanln(&answer)
	if answer != "y" && answer != "Y" {
		return fmt.Errorf("aborted by user")
	}
	return nil
}

// printPartialSummary prints a banner for a server that was created but whose
// provisioning did not complete, so the user knows it is still running.
func printPartialSummary(srv *hcloud.Server, privKeyPath string) {
	ip := srv.PublicNet.IPv4.IP.String()
	price := serverPriceStr(srv)
	w := 44
	fmt.Println()
	fmt.Printf("╔%s╗\n", strings.Repeat("═", w))
	fmt.Printf("║  %-*s║\n", w-2, "⚠  Partial deployment — server is live")
	fmt.Printf("╠%s╣\n", strings.Repeat("═", w))
	fmt.Printf("  Name:    %s\n", srv.Name)
	fmt.Printf("  Server:  %s\n", ip)
	fmt.Printf("  SSH:     ssh -i %s root@%s\n", privKeyPath, ip)
	if price != "" {
		fmt.Printf("  Cost:    %s  ← still accruing\n", price)
	}
	fmt.Printf("╚%s╝\n", strings.Repeat("═", w))
}

// askKeepOrDelete asks the user whether to keep or delete the partial server.
// Returns true = keep, false = delete.
func askKeepOrDelete() bool {
	fmt.Print("\n  Keep this server? [y/N]: ")
	var answer string
	fmt.Scanln(&answer)
	return answer == "y" || answer == "Y"
}

// printSupportNote prints a single, unobtrusive funding pointer after a
// successful deployment summary. Success paths only, and never in the JSON log.
func printSupportNote() {
	fmt.Println("\nAIquila is free software. Support it: https://github.com/sponsors/elgorro")
}

func printMCPSummary(srv *hcloud.Server, serverIP, privKeyPath string) error {
	grafanaLine := grafanaSummaryLine(createMonitoring, createMCPDomain)

	storageBoxLine := ""
	if createStorageBox > 0 {
		storageBoxLine = fmt.Sprintf("  Storage Box: #%d — /mnt/storagebox (persists across server deletions)\n", createStorageBox)
	}

	privateLine := ""
	if createNetworkName != "" {
		for _, pn := range srv.PrivateNet {
			if pn.Network.Name == createNetworkName {
				privateLine = fmt.Sprintf("  Private IP: %s  (network: %s)\n", pn.IP, createNetworkName)
				break
			}
		}
	}

	priceLine := ""
	if p := serverPriceStr(srv); p != "" {
		priceLine = fmt.Sprintf("  Cost:       %s\n", p)
	}

	dnsNote := fmt.Sprintf("Note: DNS must point to %s before HTTPS is available.", serverIP)
	if createDNSZone != "" {
		dnsNote = fmt.Sprintf("Note: DNS A record created (%s.%s → %s).\n      Allow a few minutes for propagation before HTTPS is available.", createName, createDNSZone, serverIP)
	}

	fmt.Printf(`
╔══════════════════════════════════════╗
║    AIquila MCP deployment complete   ║
╠══════════════════════════════════════╣
  Server IP:  %s
%s  SSH:        ssh -i %s root@%s
  MCP URL:    https://%s/mcp
%s%s%s╚══════════════════════════════════════╝

%s
`,
		serverIP,
		privateLine,
		privKeyPath, serverIP,
		createMCPDomain,
		grafanaLine,
		storageBoxLine,
		priceLine,
		dnsNote,
	)
	printSupportNote()
	return nil
}

func printNCSummary(srv *hcloud.Server, serverIP, privKeyPath string) error {
	storageBoxLine := ""
	if createStorageBox > 0 {
		storageBoxLine = fmt.Sprintf("  Storage Box: #%d — /mnt/storagebox (persists across server deletions)\n", createStorageBox)
	}

	privateLine := ""
	if createNetworkName != "" {
		for _, pn := range srv.PrivateNet {
			if pn.Network.Name == createNetworkName {
				privateLine = fmt.Sprintf("  Private IP: %s  (network: %s)\n", pn.IP, createNetworkName)
				break
			}
		}
	}

	priceLine := ""
	if p := serverPriceStr(srv); p != "" {
		priceLine = fmt.Sprintf("  Cost:       %s\n", p)
	}

	dnsNote := fmt.Sprintf("Note: DNS must point to %s before HTTPS is available.", serverIP)
	if createDNSZone != "" {
		dnsNote = fmt.Sprintf("Note: DNS A record created (%s.%s → %s).\n      Allow a few minutes for propagation before HTTPS is available.", createName, createDNSZone, serverIP)
	}

	fmt.Printf(`
╔══════════════════════════════════════╗
║  AIquila Nextcloud deployment done   ║
╠══════════════════════════════════════╣
  Server IP:  %s
%s  SSH:        ssh -i %s root@%s
  Nextcloud:  https://%s
  AIquila:    installed via OCC
%s%s%s%s╚══════════════════════════════════════╝

%s
`,
		serverIP,
		privateLine,
		privKeyPath, serverIP,
		createNCDomain,
		grafanaSummaryLine(createMonitoring, createNCDomain),
		inferenceSummaryLine(),
		storageBoxLine,
		priceLine,
		dnsNote,
	)
	printSupportNote()
	return nil
}

// inferenceSummaryLine reports the preconfigured LLM provider in the deployment
// summary, or an empty string when none was configured.
func inferenceSummaryLine() string {
	if createInferenceToken == "" {
		return ""
	}
	model := createInferenceModel
	if model == "" {
		model = "app default"
	}
	return fmt.Sprintf("  LLM:        Hetzner Inference — model: %s\n", model)
}

func printFullSummary(srv *hcloud.Server, serverIP, privKeyPath string) error {
	storageBoxLine := ""
	if createStorageBox > 0 {
		storageBoxLine = fmt.Sprintf("  Storage Box: #%d — /mnt/storagebox (persists across server deletions)\n", createStorageBox)
	}

	privateLine := ""
	if createNetworkName != "" {
		for _, pn := range srv.PrivateNet {
			if pn.Network.Name == createNetworkName {
				privateLine = fmt.Sprintf("  Private IP: %s  (network: %s)\n", pn.IP, createNetworkName)
				break
			}
		}
	}

	priceLine := ""
	if p := serverPriceStr(srv); p != "" {
		priceLine = fmt.Sprintf("  Cost:       %s\n", p)
	}

	dnsNote := fmt.Sprintf("Note: DNS must point to %s and %s before HTTPS is available.", serverIP, serverIP)
	if createDNSZone != "" {
		dnsNote = fmt.Sprintf("Note: DNS A records created (%s.%s, %s.%s → %s).\n      Allow a few minutes for propagation before HTTPS is available.",
			createName, createDNSZone, createName, createDNSZone, serverIP)
	}

	fmt.Printf(`
╔══════════════════════════════════════╗
║   AIquila Full deployment complete   ║
╠══════════════════════════════════════╣
  Server IP:  %s
%s  SSH:        ssh -i %s root@%s
  Nextcloud:  https://%s
  MCP URL:    https://%s/mcp
  AIquila:    installed via OCC
%s%s%s%s╚══════════════════════════════════════╝

%s
`,
		serverIP,
		privateLine,
		privKeyPath, serverIP,
		createNCDomain,
		createMCPDomain,
		grafanaSummaryLine(createMonitoring, createMCPDomain),
		inferenceSummaryLine(),
		storageBoxLine,
		priceLine,
		dnsNote,
	)
	printSupportNote()
	return nil
}

// serverPriceStr returns a formatted "€X.XXXX/hr  €X.XX/mo" string for the
// server type at its actual location, or an empty string if unavailable.
func serverPriceStr(srv *hcloud.Server) string {
	if srv.ServerType == nil || srv.Location == nil {
		return ""
	}
	locName := srv.Location.Name
	for _, p := range srv.ServerType.Pricings {
		if p.Location != nil && p.Location.Name == locName {
			hourly, err1 := strconv.ParseFloat(p.Hourly.Gross, 64)
			monthly, err2 := strconv.ParseFloat(p.Monthly.Gross, 64)
			if err1 != nil || err2 != nil {
				return ""
			}
			sym := currencySymbol(p.Hourly.Currency)
			return fmt.Sprintf("%s%.4f/hr  %s%.2f/mo (gross incl. VAT)", sym, hourly, sym, monthly)
		}
	}
	return ""
}

func currencySymbol(code string) string {
	switch code {
	case "EUR":
		return "€"
	case "USD":
		return "$"
	default:
		return code + " "
	}
}

// ── destroy ───────────────────────────────────────────────────────────────────

func buildDestroyCmd() *cobra.Command {
	cmd := &cobra.Command{
		Use:   "destroy",
		Short: "Destroy an AIquila server and its firewall on Hetzner",
		RunE:  runDestroy,
	}

	cmd.Flags().StringVar(&destroyName, "name", "", "Server name to destroy (required)")
	cmd.Flags().StringVar(&destroyToken, "token", "", "Hetzner API token (default: $HCLOUD_TOKEN)")
	cmd.Flags().StringVar(&destroyDNSZone, "dns-zone", "", "Hetzner DNS zone — deletes <name>.<zone> A/AAAA records")
	_ = cmd.MarkFlagRequired("name")

	return cmd
}

func runDestroy(_ *cobra.Command, _ []string) error {
	ctx := context.Background()
	client, err := hcloudclient.NewClient(destroyToken, globalProfile)
	if err != nil {
		return err
	}
	appLog.Info("start", "destroying server", "name", destroyName)
	fmt.Printf("==> Destroying %q and associated resources\n", destroyName)
	return cleanupServer(ctx, client, destroyName, destroyDNSZone)
}

// ── helpers ───────────────────────────────────────────────────────────────────

// resolveSSHAllowCIDR settles what the firewall's inbound TCP 22 rule will
// allow and returns a human-readable description of the source for the plan
// output. It mutates createSSHAllowCIDR, which is what firewall.Setup consumes.
//
// Precedence: an explicit --ssh-allow-cidr, then --ssh-allow-any, then this
// machine's detected public IP. Detection failures never block a deploy — they
// fall back to the world-open default with a warning.
func resolveSSHAllowCIDR(ctx context.Context, dryRun bool) (string, error) {
	const anyCIDR = "0.0.0.0/0"

	if createSSHAllowCIDR != "" && createSSHAllowAny {
		return "", fmt.Errorf("--ssh-allow-cidr and --ssh-allow-any are mutually exclusive")
	}

	if createSSHAllowCIDR != "" {
		if _, err := firewall.ParseSSHSources(createSSHAllowCIDR); err != nil {
			return "", err
		}
		appLog.Info("firewall", "ssh source from --ssh-allow-cidr", "cidr", createSSHAllowCIDR)
		return createSSHAllowCIDR, nil
	}

	if createSSHAllowAny {
		fmt.Fprintln(os.Stderr, "WARNING: --ssh-allow-any: SSH (port 22) will be reachable from any IP")
		createSSHAllowCIDR = anyCIDR
		appLog.Info("firewall", "ssh open to all IPs (--ssh-allow-any)", "cidr", anyCIDR)
		return anyCIDR + " (any IP)", nil
	}

	if dryRun {
		return "your detected public IP (auto-detected at create time)", nil
	}

	ip, err := publicip.Detect(ctx)
	if err != nil {
		fmt.Fprintf(os.Stderr,
			"WARNING: could not detect your public IP (%v); SSH (port 22) will be open to %s — "+
				"pass --ssh-allow-cidr to restrict it\n", err, anyCIDR)
		createSSHAllowCIDR = anyCIDR
		appLog.Info("firewall", "public IP detection failed; ssh open to all IPs", "error", err.Error())
		return anyCIDR + " (any IP)", nil
	}

	createSSHAllowCIDR = publicip.CIDR(ip)
	fmt.Printf("No --ssh-allow-cidr specified, restricting SSH to your current IP: %s\n", createSSHAllowCIDR)
	appLog.Info("firewall", "ssh restricted to detected public IP", "cidr", createSSHAllowCIDR)
	return createSSHAllowCIDR + " (auto-detected)", nil
}

func printDryRun(swapSize string, packages []string, sshSourceDesc string) error {
	home, _ := os.UserHomeDir()
	keyDesc := "generate Ed25519 → " + home + "/.ssh/aiquila_ed25519"
	if createSSHKey != "" {
		keyDesc = createSSHKey
	}

	volumeDesc := "(none)"
	if createVolumeSize > 0 {
		enc := "plain ext4"
		if createLUKS {
			enc = "LUKS + ext4 [EXPERIMENTAL]"
		}
		volumeDesc = fmt.Sprintf("%d GB, %s", createVolumeSize, enc)
	}

	monDesc := "no"
	composeCmd := "docker compose up -d"
	if createMonitoring {
		monDesc = "yes (Prometheus + Grafana at /grafana)"
		composeCmd = "docker compose --profile monitoring up -d"
	}

	acme := createAcmeEmail
	if acme == "" {
		acme = "(none — expiry notices disabled)"
	}

	inferenceDesc := "(none)"
	switch {
	case createInferenceCreateToken:
		capDesc := "Hetzner default"
		if createInferenceCostCap != "" {
			capDesc = "€" + createInferenceCostCap + " net"
		}
		inferenceDesc = fmt.Sprintf("create token %s (usage-based, monthly cap: %s)", inferenceTokenName(createName), capDesc)
	case createInferenceToken != "":
		inferenceDesc = "use the supplied token"
	}

	fmt.Printf(`
==> Dry run — no changes will be made

  Stack:     %s
  Server:    %s (%s, %s, %s)
  Firewall:  %s-fw  (TCP 22/80/443, UDP 443)
  SSH from:  %s
  SSH key:   %s-key  (%s)
  Volume:    %s
  MCP Domain: %s
  NC Domain:  %s
  ACME:      %s
  Monitoring: %s
  Inference: %s

  Would run: %s

  Note: DNS must resolve to the server IP before HTTPS is available.
`,
		createStack,
		createName, createType, createImage, createLocation,
		createName,
		sshSourceDesc,
		createName, keyDesc,
		volumeDesc,
		createMCPDomain,
		createNCDomain,
		acme,
		monDesc,
		inferenceDesc,
		composeCmd,
	)

	fmt.Println("==> Cloud-init user-data")
	fmt.Println("---")
	fmt.Print(cloudInitYAML(swapSize, packages))
	return nil
}

func randomSuffix(n int) string {
	const chars = "abcdefghijklmnopqrstuvwxyz0123456789"
	// Server names are public (DNS, the Hetzner Console) and protect nothing, so
	// a predictable suffix is harmless: it only needs to avoid name clashes.
	r := rand.New(rand.NewSource(time.Now().UnixNano())) //nolint:gosec // G404: server-name suffix, not a secret
	b := make([]byte, n)
	for i := range b {
		b[i] = chars[r.Intn(len(chars))]
	}
	return string(b)
}

// setupStorageBox enables Samba on the Storage Box and sets its password: the
// given one, or else one generated from rnd that meets Hetzner's password
// policy. It returns the login, host and password to mount it with.
func setupStorageBox(ctx context.Context, client *hcloud.Client, id int64, password string, rnd io.Reader) (login, host, pw string, err error) {
	box, _, err := client.StorageBox.GetByID(ctx, id)
	if err != nil {
		return "", "", "", fmt.Errorf("get storage box %d: %w", id, err)
	}
	if box == nil {
		return "", "", "", fmt.Errorf("storage box %d not found", id)
	}
	locName := ""
	if box.Location != nil {
		locName = box.Location.Name
	}
	typeName := ""
	if box.StorageBoxType != nil {
		typeName = box.StorageBoxType.Description
	}
	fmt.Printf("  Storage Box #%d: %s (%s, %s)\n", box.ID, typeName, locName, box.Server)
	if !box.AccessSettings.SambaEnabled {
		fmt.Println("  Enabling Samba/CIFS access...")
		action, _, err := client.StorageBox.UpdateAccessSettings(ctx, box, hcloud.StorageBoxUpdateAccessSettingsOpts{
			SambaEnabled: hcloud.Ptr(true),
		})
		if err != nil {
			return "", "", "", fmt.Errorf("enable samba: %w", err)
		}
		if err := client.Action.WaitForFunc(ctx, nil, action); err != nil {
			return "", "", "", fmt.Errorf("wait for samba enable: %w", err)
		}
	}
	pw = password
	if pw == "" {
		if pw, err = secret.StorageBoxPassword(rnd); err != nil {
			return "", "", "", fmt.Errorf("generate storage box password: %w", err)
		}
		fmt.Println("  Generated a new Storage Box password (stored only on the server, in the mount credentials)")
	}
	pwAction, _, err := client.StorageBox.ResetPassword(ctx, box, hcloud.StorageBoxResetPasswordOpts{
		Password: pw,
	})
	if err != nil {
		return "", "", "", fmt.Errorf("set storage box password: %w", err)
	}
	if err := client.Action.WaitForFunc(ctx, nil, pwAction); err != nil {
		return "", "", "", fmt.Errorf("wait for password reset: %w", err)
	}
	return box.Username, box.Server, pw, nil
}

// ensureSSHKey uploads the public key to Hetzner if not already present,
// identified by name. Returns the key name used.
func ensureSSHKey(ctx context.Context, client *hcloud.Client, serverName, pubKeyContent string, labels map[string]string) (string, error) {
	keyName := serverName + "-key"

	existing, _, err := client.SSHKey.GetByName(ctx, keyName)
	if err != nil {
		return "", fmt.Errorf("look up SSH key %q: %w", keyName, err)
	}
	if existing != nil {
		fmt.Printf("  Reusing existing Hetzner SSH key %q (id=%d)\n", keyName, existing.ID)
		return keyName, nil
	}

	// Parse and display fingerprint for reference
	pk, _, _, _, err := xssh.ParseAuthorizedKey([]byte(pubKeyContent))
	if err != nil {
		return "", fmt.Errorf("parse public key: %w", err)
	}
	fp := xssh.FingerprintSHA256(pk)
	// Hetzner stores fingerprints in MD5 colon-hex format (e.g. aa:bb:cc:...)
	fpMD5 := xssh.FingerprintLegacyMD5(pk)

	key, _, err := client.SSHKey.Create(ctx, hcloud.SSHKeyCreateOpts{
		Name:      keyName,
		PublicKey: pubKeyContent,
		Labels:    labels,
	})
	if err != nil {
		// Hetzner rejects duplicate fingerprints even under a different name.
		// Fall back to finding the existing key by MD5 fingerprint and reuse it.
		existing2, _, err2 := client.SSHKey.GetByFingerprint(ctx, fpMD5)
		if err2 != nil || existing2 == nil {
			return "", fmt.Errorf("upload SSH key to Hetzner: %w", err)
		}
		fmt.Printf("  Reusing existing Hetzner SSH key %q (id=%d, fingerprint=%s)\n", existing2.Name, existing2.ID, fp)
		return existing2.Name, nil
	}
	fmt.Printf("  Uploaded SSH key %q (id=%d, fingerprint=%s)\n", keyName, key.ID, fp)
	return keyName, nil
}

// parseLabels converts a slice of "key=value" strings into a map.
func parseLabels(pairs []string) (map[string]string, error) {
	if len(pairs) == 0 {
		return nil, nil
	}
	labels := make(map[string]string, len(pairs))
	for _, pair := range pairs {
		k, v, found := strings.Cut(pair, "=")
		if !found || k == "" {
			return nil, fmt.Errorf("invalid label %q: must be key=value", pair)
		}
		labels[k] = v
	}
	return labels, nil
}

// cloudInitYAML returns the cloud-init user-data for Docker installation.
// swapSize, if non-empty (e.g. "2G"), creates and enables a swap file at /swapfile.
// packages, if non-empty, are installed via cloud-init's native package module.
// Pinned Docker install inputs for cloud-init. Verified at boot so a substituted
// key or a tampered binary fails the provision instead of running as root.
const (
	// Docker's official package signing key (https://download.docker.com/linux/*/gpg).
	dockerGPGFingerprint = "9DC858229FC7DD38854AE2D88D81803C0EBFCD88"

	// Standalone compose plugin, used only on distros that do not package it
	// (openSUSE). Checksums come from the release's checksums.txt.
	composeVersion       = "v2.40.3"
	composeSHA256x86_64  = "dba9d98e1ba5bfe11d88c99b9bd32fc4a0624a30fafe68eea34d61a3e42fd372"
	composeSHA256aarch64 = "d26373b19e89160546d15407516cc59f453030d9bc5b43ba7faf16f7b4980137"
)

func cloudInitYAML(swapSize string, packages []string) string {
	swapStep := ""
	if swapSize != "" {
		swapStep = fmt.Sprintf(`  - |
    fallocate -l %s /swapfile
    chmod 600 /swapfile
    mkswap /swapfile
    swapon /swapfile
    echo '/swapfile none swap sw 0 0' >> /etc/fstab
`, swapSize)
	}

	pkgBlock := ""
	if len(packages) > 0 {
		lines := "packages:\n"
		for _, p := range packages {
			lines += fmt.Sprintf("  - %s\n", p)
		}
		pkgBlock = lines + "\n"
	}

	return `#cloud-config
package_update: true

` + pkgBlock + `runcmd:
  - |
    set -e
    . /etc/os-release

    # Docker's official signing key. The key is fetched over TLS, but TLS alone
    # is trust-on-first-use: pinning the fingerprint means a substituted key is
    # rejected instead of silently trusted for every later package install.
    DOCKER_GPG_FINGERPRINT="` + dockerGPGFingerprint + `"

    verify_docker_gpg() {
      # $1 = path to the downloaded ASCII-armoured key
      command -v gpg >/dev/null 2>&1 || { echo "gpg not available for key verification" >&2; exit 1; }
      got=$(gpg --show-keys --with-colons "$1" 2>/dev/null | awk -F: '/^fpr:/ {print $10; exit}')
      if [ "$got" != "$DOCKER_GPG_FINGERPRINT" ]; then
        echo "Docker GPG fingerprint mismatch: got '$got', expected '$DOCKER_GPG_FINGERPRINT'" >&2
        exit 1
      fi
    }

    if command -v dnf >/dev/null 2>&1; then
      # Fedora 41+ uses DNF5 which dropped the config-manager --add-repo syntax;
      # download the .repo file directly instead (works on DNF4 and DNF5).
      if [ "$ID" = "fedora" ]; then
        curl -fsSL https://download.docker.com/linux/fedora/docker-ce.repo \
          -o /etc/yum.repos.d/docker-ce.repo
      else
        dnf -y install dnf-plugins-core
        dnf config-manager --add-repo https://download.docker.com/linux/centos/docker-ce.repo
      fi
      # The shipped .repo files enable gpgcheck, but set it explicitly so a
      # tampered file cannot quietly turn signature checking off.
      for f in /etc/yum.repos.d/docker-ce.repo; do
        [ -f "$f" ] || continue
        sed -i 's/^gpgcheck=.*/gpgcheck=1/' "$f"
        grep -q '^gpgcheck=' "$f" || echo 'gpgcheck=1' >> "$f"
      done
      rpm --import https://download.docker.com/linux/${ID}/gpg
      dnf -y install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
    elif command -v pacman >/dev/null 2>&1; then
      pacman -Sy --noconfirm docker docker-compose
    elif command -v zypper >/dev/null 2>&1; then
      zypper install -y docker gpg2 || zypper install -y docker
      mkdir -p /usr/local/lib/docker/cli-plugins
      # Pinned release + pinned digest: the compose binary is fetched straight
      # from GitHub and made executable, so an unverified download here would be
      # arbitrary code execution as root on first boot.
      case "$(uname -m)" in
        x86_64)  COMPOSE_ARCH=x86_64;  COMPOSE_SHA256="` + composeSHA256x86_64 + `" ;;
        aarch64|arm64) COMPOSE_ARCH=aarch64; COMPOSE_SHA256="` + composeSHA256aarch64 + `" ;;
        *) echo "Unsupported architecture for docker compose: $(uname -m)" >&2; exit 1 ;;
      esac
      curl -fsSL "https://github.com/docker/compose/releases/download/` + composeVersion + `/docker-compose-linux-${COMPOSE_ARCH}" \
        -o /usr/local/lib/docker/cli-plugins/docker-compose
      echo "${COMPOSE_SHA256}  /usr/local/lib/docker/cli-plugins/docker-compose" | sha256sum -c - || {
        echo "docker-compose checksum mismatch — refusing to install" >&2
        rm -f /usr/local/lib/docker/cli-plugins/docker-compose
        exit 1
      }
      chmod +x /usr/local/lib/docker/cli-plugins/docker-compose
    elif command -v apt-get >/dev/null 2>&1; then
      apt-get install -y ca-certificates curl gnupg
      install -m 0755 -d /etc/apt/keyrings
      curl -fsSL "https://download.docker.com/linux/${ID}/gpg" -o /etc/apt/keyrings/docker.asc
      verify_docker_gpg /etc/apt/keyrings/docker.asc
      chmod a+r /etc/apt/keyrings/docker.asc
      echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/${ID} ${VERSION_CODENAME} stable" \
        > /etc/apt/sources.list.d/docker.list
      apt-get update -y
      apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
    else
      echo "Unsupported distribution: no dnf, pacman, zypper or apt-get found" >&2
      exit 1
    fi
  - systemctl enable --now docker
  - mkdir -p /opt/aiquila
` + swapStep
}
