// SPDX-License-Identifier: MIT

package main

import (
	"context"
	"crypto/rand"
	"crypto/tls"
	"encoding/json"
	"errors"
	"fmt"
	"math/big"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"time"

	templates "github.com/elgorro/aiquila/hetzner/docker"
	"github.com/elgorro/aiquila/hetzner/internal/dns"
	hcloudclient "github.com/elgorro/aiquila/hetzner/internal/hcloud"
	"github.com/elgorro/aiquila/hetzner/internal/provision"
	"github.com/elgorro/aiquila/hetzner/internal/publicip"
	"github.com/elgorro/aiquila/hetzner/internal/uat"
	"github.com/hetznercloud/hcloud-go/v2/hcloud"
	"github.com/spf13/cobra"
	xssh "golang.org/x/crypto/ssh"
)

// Server labels of a UAT server. The labels are the server's whole state on
// the Hetzner side: sweep and down need nothing else to clean up.
const (
	labelUAT       = "aiquila-uat"
	labelExpires   = "aiquila-uat-expires" // Unix seconds
	labelNCDomain  = "aiquila-uat-nc-domain"
	labelMCPDomain = "aiquila-uat-mcp-domain"
	labelDNSZone   = "aiquila-uat-dns-zone"

	defaultUATName = "aiquila-uat"
	defaultUATTTL  = 7 * 24 * time.Hour
	maxUATTTL      = 30 * 24 * time.Hour
	uatRemoteDir   = "/opt/aiquila/uat"
)

var (
	uatName         string
	uatToken        string
	uatSSHKey       string
	uatNCDomain     string
	uatMCPDomain    string
	uatDNSZone      string
	uatTTL          time.Duration
	uatType         string
	uatLocation     string
	uatImage        string
	uatSSHAllowCIDR string
	uatInference    bool
	uatCostCap      string
	uatGitHubEnv    bool
	uatSSHCIDR      string
	uatDryRun       bool

	// uatNow is the clock of expiry decisions; tests replace it.
	uatNow = time.Now
	// uatHTTPClient reaches the server's public URL for seeding; tests replace it.
	uatHTTPClient = &http.Client{Timeout: 5 * time.Minute}
	// uatHTTPSWait bounds the wait for the certificate after create.
	uatHTTPSWait = 10 * time.Minute
)

func buildUATCmd() *cobra.Command {
	cmd := &cobra.Command{
		Use:   "uat",
		Short: "Run the long-lived UAT server: full stack with seeded fixtures",
		Long: `A long-lived --stack full server with a known set of users, groups, files,
shares, tags, calendar entries, conversations and Coworkers, for reproducing
bugs and running the E2E and integration suites against populated data.

The server carries an expiry label. 'uat sweep' (run daily by the UAT
workflow) destroys it once that passes; 'uat up' and 'uat extend' push it out.

See docs/hetzner/uat.md.`,
	}
	cmd.PersistentFlags().StringVar(&uatName, "name", defaultUATName, "UAT server name")
	cmd.PersistentFlags().StringVar(&uatToken, "token", "", "Hetzner API token (default: $HCLOUD_TOKEN)")
	cmd.AddCommand(buildUATUpCmd(), buildUATReseedCmd(), buildUATExtendCmd(), buildUATStatusCmd(),
		buildUATCredentialsCmd(), buildUATSSHCmd(), buildUATDownCmd(), buildUATSweepCmd())
	return cmd
}

func addUATSSHKeyFlag(cmd *cobra.Command) {
	cmd.Flags().StringVar(&uatSSHKey, "ssh-key", "", "SSH private key for the server; its public half is <key>.pub (default: ~/.ssh/aiquila_ed25519)")
}

func addUATTTLFlag(cmd *cobra.Command) {
	cmd.Flags().DurationVar(&uatTTL, "ttl", defaultUATTTL, "Time from now until 'uat sweep' destroys the server (at most 720h)")
}

func buildUATUpCmd() *cobra.Command {
	cmd := &cobra.Command{
		Use:   "up",
		Short: "Create the UAT server if it does not exist, then reset and seed it",
		Long: `Creates the UAT server (--stack full) when none of that name exists, then
resets it to the fixtures and seeds them. On an existing UAT server it only
resets and seeds, and moves the expiry to --ttl from now.

The seed always uses the mock model on the server. With
--hetzner-inference the server also gets a capped Hetzner Inference token, and
the app's default provider is set back to it after seeding, for exploring by
hand.`,
		RunE: runUATUp,
	}
	addUATSSHKeyFlag(cmd)
	addUATTTLFlag(cmd)
	cmd.Flags().StringVar(&uatNCDomain, "nc-domain", "", "FQDN for Nextcloud (required to create)")
	cmd.Flags().StringVar(&uatMCPDomain, "mcp-domain", "", "FQDN for the MCP server (required to create)")
	cmd.Flags().StringVar(&uatDNSZone, "dns-zone", "", "Hetzner DNS zone; points both domains at the server and removes the records on down/sweep")
	cmd.Flags().StringVar(&uatType, "type", "cpx31", "Server type (the full stack needs 8 GB)")
	cmd.Flags().StringVar(&uatLocation, "location", "nbg1", "Datacenter location")
	cmd.Flags().StringVar(&uatImage, "image", "", "OS image (default: create's)")
	cmd.Flags().StringVar(&uatSSHAllowCIDR, "ssh-allow-cidr", "", "Allow SSH from this CIDR (default: your public IP; add more with 'uat ssh allow')")
	cmd.Flags().BoolVar(&uatInference, "hetzner-inference", false, "Create a capped Hetzner Inference token and make it the default provider after seeding")
	cmd.Flags().StringVar(&uatCostCap, "hetzner-inference-cost-cap", "1.00", "Monthly cap of that token in EUR excl. VAT")
	return cmd
}

func buildUATReseedCmd() *cobra.Command {
	cmd := &cobra.Command{
		Use:   "reseed",
		Short: "Reset an existing UAT server to the fixtures, without rebuilding it",
		RunE:  runUATReseed,
	}
	addUATSSHKeyFlag(cmd)
	return cmd
}

func buildUATExtendCmd() *cobra.Command {
	cmd := &cobra.Command{
		Use:   "extend",
		Short: "Move the UAT server's expiry to --ttl from now",
		RunE:  runUATExtend,
	}
	addUATTTLFlag(cmd)
	return cmd
}

func buildUATStatusCmd() *cobra.Command {
	return &cobra.Command{
		Use:   "status",
		Short: "Show the UAT server, its URLs and when it expires",
		RunE:  runUATStatus,
	}
}

func buildUATCredentialsCmd() *cobra.Command {
	cmd := &cobra.Command{
		Use:   "credentials",
		Short: "Print the accounts and the E2E/integration settings as shell exports",
		Long: `Reads the credentials from the server and prints them as export lines for
the E2E suite (E2E_*), the integration runner (INTEGRATION_TARGET, NC_*, MCP_*)
and by hand (UAT_*):

  eval "$(aiquila-hetzner uat credentials)"

With --github-env (in GitHub Actions) each value is masked first and the
lines are appended to $GITHUB_ENV instead of printed.`,
		RunE: runUATCredentials,
	}
	addUATSSHKeyFlag(cmd)
	cmd.Flags().BoolVar(&uatGitHubEnv, "github-env", false, "Mask every value and append to $GITHUB_ENV (GitHub Actions)")
	return cmd
}

func buildUATSSHCmd() *cobra.Command {
	cmd := &cobra.Command{
		Use:   "ssh",
		Short: "Open or close SSH on the UAT server for one address",
	}
	for _, allow := range []bool{true, false} {
		use, short := "allow", "Allow SSH from --cidr (default: this machine's public IP)"
		if !allow {
			use, short = "revoke", "Remove --cidr (default: this machine's public IP) from the SSH rule"
		}
		sub := &cobra.Command{
			Use:   use,
			Short: short,
			RunE: func(*cobra.Command, []string) error {
				return runUATSSH(allow)
			},
		}
		sub.Flags().StringVar(&uatSSHCIDR, "cidr", "", "Source address or CIDR")
		cmd.AddCommand(sub)
	}
	return cmd
}

func buildUATDownCmd() *cobra.Command {
	return &cobra.Command{
		Use:   "down",
		Short: "Destroy the UAT server and its DNS records",
		RunE:  runUATDown,
	}
}

func buildUATSweepCmd() *cobra.Command {
	cmd := &cobra.Command{
		Use:   "sweep",
		Short: "Destroy every UAT server whose expiry has passed",
		RunE:  runUATSweep,
	}
	cmd.Flags().BoolVar(&uatDryRun, "dry-run", false, "Only list what would be destroyed")
	return cmd
}

// ── up / reseed ─────────────────────────────────────────────────────────────

func runUATUp(cmd *cobra.Command, _ []string) error {
	if err := checkTTL(uatTTL); err != nil {
		return err
	}
	ctx := context.Background()
	client, err := hcloudclient.NewClient(uatToken, globalProfile)
	if err != nil {
		return err
	}
	srv, _, err := client.Server.GetByName(ctx, uatName)
	if err != nil {
		return fmt.Errorf("look up server %q: %w", uatName, err)
	}
	privKey, err := uatPrivateKey()
	if err != nil {
		return err
	}

	var creds *uat.Credentials
	if srv == nil {
		creds, err = createUATServer(ctx, client, privKey)
		if err != nil {
			return err
		}
		if srv, err = lookupServer(ctx, client, uatName); err != nil {
			return err
		}
	} else {
		if err := requireUAT(srv); err != nil {
			return err
		}
		if cmd.Flags().Changed("nc-domain") || cmd.Flags().Changed("mcp-domain") || cmd.Flags().Changed("dns-zone") {
			fmt.Fprintln(os.Stderr, "WARNING: the server exists; its domains and zone stay as they are (recreate with 'uat down' to change them)")
		}
		if err := setExpiry(ctx, client, srv, uatTTL); err != nil {
			return err
		}
	}
	return reseedUAT(ctx, srv, privKey, creds)
}

func runUATReseed(_ *cobra.Command, _ []string) error {
	ctx := context.Background()
	client, err := hcloudclient.NewClient(uatToken, globalProfile)
	if err != nil {
		return err
	}
	srv, err := lookupUAT(ctx, client)
	if err != nil {
		return err
	}
	privKey, err := uatPrivateKey()
	if err != nil {
		return err
	}
	return reseedUAT(ctx, srv, privKey, nil)
}

// createUATServer runs create for a full stack with the UAT labels and
// returns the new server's credentials. They are stored on the server by the
// reseed that follows.
func createUATServer(ctx context.Context, client *hcloud.Client, privKey string) (*uat.Credentials, error) {
	if uatNCDomain == "" || uatMCPDomain == "" {
		return nil, fmt.Errorf("server %q does not exist: --nc-domain and --mcp-domain are required to create it", uatName)
	}
	labels := map[string]string{
		labelUAT:       "true",
		labelExpires:   strconv.FormatInt(uatNow().Add(uatTTL).Unix(), 10),
		labelNCDomain:  uatNCDomain,
		labelMCPDomain: uatMCPDomain,
	}
	var records []string
	if uatDNSZone != "" {
		labels[labelDNSZone] = uatDNSZone
		for _, d := range []string{uatNCDomain, uatMCPDomain} {
			name, ok := recordName(d, uatDNSZone)
			if !ok {
				fmt.Fprintf(os.Stderr, "WARNING: %s is not below the zone %s; point it at the server yourself\n", d, uatDNSZone)
				continue
			}
			records = append(records, name)
		}
	}
	for k, v := range labels {
		if !validLabelValue(v) {
			return nil, fmt.Errorf("%s=%q is not a valid Hetzner label value (at most 63 letters, digits, '-', '_' or '.')", k, v)
		}
	}
	if _, err := os.Stat(privKey + ".pub"); err != nil {
		return nil, fmt.Errorf("public key %s.pub: %w (derive it with: ssh-keygen -y -f %s > %s.pub)", privKey, err, privKey, privKey)
	}

	adminPassword := securePassword()
	creds := uat.NewCredentials("admin", adminPassword, securePassword)
	creds.Inference = uatInference
	ghaMask(creds.Secrets()...)

	c := buildCreateCmd()
	set := map[string]string{
		"stack":             "full",
		"name":              uatName,
		"nc-domain":         uatNCDomain,
		"mcp-domain":        uatMCPDomain,
		"nc-admin-user":     creds.AdminUser,
		"nc-admin-password": adminPassword,
		"type":              uatType,
		"location":          uatLocation,
		"ssh-key":           privKey + ".pub",
		"noconfirm":         "true",
	}
	if uatImage != "" {
		set["image"] = uatImage
	}
	if uatToken != "" {
		set["token"] = uatToken
	}
	if uatDNSZone != "" {
		set["dns-zone"] = uatDNSZone
	}
	if uatSSHAllowCIDR != "" {
		set["ssh-allow-cidr"] = uatSSHAllowCIDR
	}
	if uatInference {
		set["hetzner-inference-create-token"] = "true"
		set["hetzner-inference-cost-cap"] = uatCostCap
	}
	for k, v := range set {
		if err := c.Flags().Set(k, v); err != nil {
			return nil, fmt.Errorf("create --%s: %w", k, err)
		}
	}
	for _, k := range sortedLabelKeys(labels) {
		if err := c.Flags().Set("label", k+"="+labels[k]); err != nil {
			return nil, err
		}
	}
	createExtraDNSNames = records
	defer func() { createExtraDNSNames = nil }()
	fmt.Printf("==> uat up: creating %s (expires %s)\n", uatName, uatNow().Add(uatTTL).UTC().Format(time.RFC3339))
	if err := runCreate(c, nil); err != nil {
		return nil, err
	}
	return creds, nil
}

// reseedUAT puts the mock model on the server, then resets and seeds it.
// newCreds is set right after create; otherwise the server's own are used.
func reseedUAT(ctx context.Context, srv *hcloud.Server, privKey string, newCreds *uat.Credentials) error {
	ncDomain := srv.Labels[labelNCDomain]
	if ncDomain == "" {
		return fmt.Errorf("server %q has no %s label", srv.Name, labelNCDomain)
	}
	ip := srv.PublicNet.IPv4.IP.String()
	ghaMask(ip)

	fmt.Println("\n── SSH")
	sshClient, err := provision.WaitAndDial(ip, privKey)
	if err != nil {
		return err
	}
	defer sshClient.Close()

	creds := newCreds
	if creds == nil {
		if creds, err = readUATCredentials(sshClient); err != nil {
			return err
		}
		if creds == nil {
			return fmt.Errorf("no %s on %s: was it created by 'uat up'? Recreate it with 'uat down' and 'uat up'", uat.CredentialsPath, srv.Name)
		}
		if uatInference && !creds.Inference {
			return fmt.Errorf("%s was created without --hetzner-inference; recreate it to add a token", srv.Name)
		}
	}
	creds.Complete(securePassword)
	ghaMask(creds.Secrets()...)
	if err := writeUATCredentials(sshClient, creds); err != nil {
		return err
	}

	fmt.Println("\n── Mock model")
	if err := deployUATMock(sshClient); err != nil {
		return err
	}

	baseURL := "https://" + ncDomain
	fmt.Printf("\n── Waiting for %s over HTTPS\n", ncDomain)
	if err := waitHTTPS(ctx, baseURL+"/status.php", uatHTTPSWait); err != nil {
		return err
	}

	seeder := &uat.Seeder{BaseURL: baseURL, HTTP: uatHTTPClient, OCC: sshOCC(sshClient), Creds: creds, Log: os.Stdout,
		ClearHome: sshClearHome(sshClient)}
	fmt.Println("\n── Provider settings")
	if err := seeder.ConfigureMock(ctx, creds.Inference); err != nil {
		return err
	}
	if err := seeder.Reset(ctx); err != nil {
		return err
	}
	sum, err := seeder.Seed(ctx)
	if err != nil {
		return err
	}
	appLog.Info("uat", "seeded", "server", srv.Name)
	fmt.Printf("\n✓ Seeded %s: %s\n", srv.Name, sum)
	printUATStatus(srv)
	fmt.Printf("\n  Accounts and suite settings: aiquila-hetzner uat credentials --name %s\n", srv.Name)
	return nil
}

// ── extend / status / credentials ──────────────────────────────────────────

func runUATExtend(_ *cobra.Command, _ []string) error {
	if err := checkTTL(uatTTL); err != nil {
		return err
	}
	ctx := context.Background()
	client, err := hcloudclient.NewClient(uatToken, globalProfile)
	if err != nil {
		return err
	}
	srv, err := lookupUAT(ctx, client)
	if err != nil {
		return err
	}
	if err := setExpiry(ctx, client, srv, uatTTL); err != nil {
		return err
	}
	fmt.Printf("%s now expires %s\n", srv.Name, uatNow().Add(uatTTL).UTC().Format(time.RFC3339))
	return nil
}

func runUATStatus(_ *cobra.Command, _ []string) error {
	ctx := context.Background()
	client, err := hcloudclient.NewClient(uatToken, globalProfile)
	if err != nil {
		return err
	}
	srv, err := lookupUAT(ctx, client)
	if err != nil {
		return err
	}
	printUATStatus(srv)
	return nil
}

func printUATStatus(srv *hcloud.Server) {
	expires := "never (no expiry label)"
	cost := serverPriceStr(srv)
	if t, ok := expiry(srv); ok {
		if left := remainingCost(srv, t); left != "" {
			cost += "; " + left + " until it expires"
		}
		left := t.Sub(uatNow()).Round(time.Minute)
		if left > 0 {
			expires = fmt.Sprintf("%s (in %s)", t.UTC().Format(time.RFC3339), left)
		} else {
			expires = fmt.Sprintf("%s (passed: the next sweep destroys it)", t.UTC().Format(time.RFC3339))
		}
	}
	serverType := "?"
	if srv.ServerType != nil {
		serverType = srv.ServerType.Name
	}
	fmt.Printf("\n  Server:    %s (%s, %s)\n", srv.Name, serverType, srv.Status)
	fmt.Printf("  Nextcloud: https://%s\n", srv.Labels[labelNCDomain])
	fmt.Printf("  MCP:       https://%s/mcp\n", srv.Labels[labelMCPDomain])
	fmt.Printf("  Expires:   %s\n", expires)
	if cost != "" {
		fmt.Printf("  Cost:      %s\n", cost)
	}
}

// remainingCost is the server's hourly price times the hours left until
// until, in the currency Hetzner bills in.
func remainingCost(srv *hcloud.Server, until time.Time) string {
	if srv.ServerType == nil || srv.Location == nil {
		return ""
	}
	hours := until.Sub(uatNow()).Hours()
	if hours <= 0 {
		return ""
	}
	for _, p := range srv.ServerType.Pricings {
		if p.Location != nil && p.Location.Name == srv.Location.Name {
			hourly, err := strconv.ParseFloat(p.Hourly.Gross, 64)
			if err != nil {
				return ""
			}
			return fmt.Sprintf("about %s%.2f", currencySymbol(p.Hourly.Currency), hourly*hours)
		}
	}
	return ""
}

func runUATCredentials(_ *cobra.Command, _ []string) error {
	ctx := context.Background()
	client, err := hcloudclient.NewClient(uatToken, globalProfile)
	if err != nil {
		return err
	}
	srv, err := lookupUAT(ctx, client)
	if err != nil {
		return err
	}
	privKey, err := uatPrivateKey()
	if err != nil {
		return err
	}
	ghaMask(srv.PublicNet.IPv4.IP.String())
	sshClient, err := provision.WaitAndDial(srv.PublicNet.IPv4.IP.String(), privKey)
	if err != nil {
		return err
	}
	defer sshClient.Close()
	creds, err := readUATCredentials(sshClient)
	if err != nil {
		return err
	}
	if creds == nil {
		return fmt.Errorf("no %s on %s: run 'uat reseed' first", uat.CredentialsPath, srv.Name)
	}
	vars := uatEnv(srv, creds, privKey)

	if !uatGitHubEnv {
		for _, kv := range vars {
			fmt.Printf("export %s=%s\n", kv[0], shellQuote(kv[1]))
		}
		return nil
	}
	path := os.Getenv("GITHUB_ENV")
	if path == "" {
		return fmt.Errorf("--github-env: $GITHUB_ENV is not set")
	}
	f, err := os.OpenFile(path, os.O_APPEND|os.O_WRONLY, 0)
	if err != nil {
		return fmt.Errorf("open $GITHUB_ENV: %w", err)
	}
	defer f.Close()
	for _, kv := range vars {
		// Every value, not only the passwords: the domains and the host are
		// masked in this repository's logs too.
		if kv[1] != "" && kv[1] != "true" && kv[1] != "false" && kv[1] != "existing" {
			fmt.Printf("::add-mask::%s\n", kv[1])
		}
		if _, err := fmt.Fprintf(f, "%s=%s\n", kv[0], kv[1]); err != nil {
			return err
		}
	}
	fmt.Printf("Wrote %d variables to $GITHUB_ENV\n", len(vars))
	return nil
}

// uatEnv is what 'uat credentials' exports, in order.
func uatEnv(srv *hcloud.Server, c *uat.Credentials, privKey string) [][2]string {
	nc, mcp := srv.Labels[labelNCDomain], srv.Labels[labelMCPDomain]
	sshCmd := fmt.Sprintf("ssh -i %s -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o LogLevel=ERROR root@%s", privKey, nc)
	vars := [][2]string{
		{"UAT_NC_URL", "https://" + nc},
		{"UAT_MCP_URL", "https://" + mcp},
		{"UAT_ADMIN_USER", c.AdminUser},
		{"UAT_ADMIN_PASSWORD", c.AdminPassword},
	}
	for _, u := range uat.Users {
		vars = append(vars, [2]string{"UAT_PASSWORD_" + envName(strings.TrimPrefix(u.ID, uat.Prefix)), c.Users[u.ID]})
	}
	vars = append(vars,
		// nextcloud-app/tests/e2e/env.js
		[2]string{"E2E_BASE_URL", "https://" + nc},
		[2]string{"E2E_EXEC", sshCmd},
		[2]string{"E2E_NC_CONTAINER", "aiq-nc"},
		[2]string{"E2E_MOCK_URL", uat.MockURL},
		[2]string{"E2E_USER", c.E2EUser},
		[2]string{"E2E_USER_PASSWORD", c.E2EUserPassword},
		[2]string{"E2E_ADMIN_USER", c.E2EAdmin},
		[2]string{"E2E_ADMIN_PASSWORD", c.E2EAdminPassword},
		// hetzner/scripts/integration-test.ts
		[2]string{"INTEGRATION_TARGET", "existing"},
		[2]string{"NC_DOMAIN", nc},
		[2]string{"MCP_DOMAIN", mcp},
		[2]string{"NC_ADMIN_USER", c.AdminUser},
		[2]string{"NC_ADMIN_PASSWORD", c.AdminPassword},
		[2]string{"SSH_KEY_PATH", privKey},
	)
	return vars
}

func envName(s string) string {
	return strings.ToUpper(strings.NewReplacer("-", "_", ".", "_").Replace(s))
}

// ── ssh allow / revoke ──────────────────────────────────────────────────────

func runUATSSH(allow bool) error {
	ctx := context.Background()
	client, err := hcloudclient.NewClient(uatToken, globalProfile)
	if err != nil {
		return err
	}
	srv, _, err := client.Server.GetByName(ctx, uatName)
	if err != nil {
		return fmt.Errorf("look up server %q: %w", uatName, err)
	}
	if srv == nil {
		// The workflow opens SSH before every action, 'up' on a new server included.
		fmt.Printf("Server %q does not exist; nothing to change\n", uatName)
		return nil
	}
	if err := requireUAT(srv); err != nil {
		return err
	}
	cidr := uatSSHCIDR
	if cidr == "" {
		ip, err := publicip.Detect(ctx)
		if err != nil {
			return fmt.Errorf("detect this machine's public IP (pass --cidr): %w", err)
		}
		cidr = publicip.CIDR(ip)
	} else if !strings.Contains(cidr, "/") {
		ip := net.ParseIP(cidr)
		if ip == nil {
			return fmt.Errorf("--cidr %q is not an address or CIDR", cidr)
		}
		cidr = publicip.CIDR(ip)
	}
	_, source, err := net.ParseCIDR(cidr)
	if err != nil {
		return fmt.Errorf("--cidr: %w", err)
	}
	ghaMask(source.IP.String())

	fwName := uatName + "-fw"
	fw, _, err := client.Firewall.GetByName(ctx, fwName)
	if err != nil {
		return fmt.Errorf("look up firewall %q: %w", fwName, err)
	}
	if fw == nil {
		return fmt.Errorf("firewall %q not found", fwName)
	}
	rules, changed := sshRuleWith(fw.Rules, *source, allow)
	if !changed {
		fmt.Println("SSH rule already as requested")
		return nil
	}
	actions, _, err := client.Firewall.SetRules(ctx, fw, hcloud.FirewallSetRulesOpts{Rules: rules})
	if err != nil {
		return fmt.Errorf("set firewall rules: %w", err)
	}
	for _, a := range actions {
		if err := client.Action.WaitForFunc(ctx, nil, a); err != nil {
			return fmt.Errorf("wait for firewall update: %w", err)
		}
	}
	if allow {
		fmt.Println("SSH allowed from this address")
	} else {
		fmt.Println("SSH from this address removed")
	}
	return nil
}

// sshRuleWith adds source to the inbound TCP 22 rule, or removes it. A rule
// left without sources is dropped, since Hetzner refuses an empty one; allow
// adds it back.
func sshRuleWith(rules []hcloud.FirewallRule, source net.IPNet, allow bool) ([]hcloud.FirewallRule, bool) {
	isSSH := func(r hcloud.FirewallRule) bool {
		return r.Direction == hcloud.FirewallRuleDirectionIn && r.Protocol == hcloud.FirewallRuleProtocolTCP &&
			r.Port != nil && *r.Port == "22"
	}
	out := make([]hcloud.FirewallRule, 0, len(rules)+1)
	found, changed := false, false
	for _, r := range rules {
		if !isSSH(r) {
			out = append(out, r)
			continue
		}
		found = true
		var sources []net.IPNet
		has := false
		for _, s := range r.SourceIPs {
			if s.String() == source.String() {
				has = true
				if !allow {
					changed = true
					continue
				}
			}
			sources = append(sources, s)
		}
		if allow && !has {
			sources = append(sources, source)
			changed = true
		}
		if len(sources) == 0 {
			continue
		}
		r.SourceIPs = sources
		out = append(out, r)
	}
	if allow && !found {
		port := "22"
		out = append(out, hcloud.FirewallRule{
			Direction: hcloud.FirewallRuleDirectionIn, Protocol: hcloud.FirewallRuleProtocolTCP,
			Port: &port, SourceIPs: []net.IPNet{source}, Description: hcloud.Ptr("SSH"),
		})
		changed = true
	}
	return out, changed
}

// ── down / sweep ────────────────────────────────────────────────────────────

func runUATDown(_ *cobra.Command, _ []string) error {
	ctx := context.Background()
	client, err := hcloudclient.NewClient(uatToken, globalProfile)
	if err != nil {
		return err
	}
	srv, err := lookupUAT(ctx, client)
	if err != nil {
		return err
	}
	return destroyUAT(ctx, client, srv)
}

func runUATSweep(_ *cobra.Command, _ []string) error {
	ctx := context.Background()
	client, err := hcloudclient.NewClient(uatToken, globalProfile)
	if err != nil {
		return err
	}
	srvs, err := client.Server.AllWithOpts(ctx, hcloud.ServerListOpts{
		ListOpts: hcloud.ListOpts{LabelSelector: labelUAT + "=true"},
	})
	if err != nil {
		return fmt.Errorf("list UAT servers: %w", err)
	}
	sort.Slice(srvs, func(i, j int) bool { return srvs[i].Name < srvs[j].Name })
	var failed []string
	for _, srv := range srvs {
		t, ok := expiry(srv)
		switch {
		case !ok:
			// A label someone broke by hand: treat it as expired rather than
			// leave a server billing with no end.
			fmt.Printf("%s: no valid %s label; destroying\n", srv.Name, labelExpires)
		case t.After(uatNow()):
			fmt.Printf("%s: expires %s; kept\n", srv.Name, t.UTC().Format(time.RFC3339))
			continue
		default:
			fmt.Printf("%s: expired %s; destroying\n", srv.Name, t.UTC().Format(time.RFC3339))
		}
		if uatDryRun {
			continue
		}
		if err := destroyUAT(ctx, client, srv); err != nil {
			fmt.Fprintf(os.Stderr, "  %s: %v\n", srv.Name, err)
			failed = append(failed, srv.Name)
		}
	}
	if len(srvs) == 0 {
		fmt.Println("No UAT servers")
	}
	if len(failed) > 0 {
		return fmt.Errorf("could not destroy %s", strings.Join(failed, ", "))
	}
	return nil
}

func destroyUAT(ctx context.Context, client *hcloud.Client, srv *hcloud.Server) error {
	zone := srv.Labels[labelDNSZone]
	if zone != "" {
		fmt.Println("── DNS (domains)")
		for _, d := range []string{srv.Labels[labelNCDomain], srv.Labels[labelMCPDomain]} {
			name, ok := recordName(d, zone)
			if !ok {
				continue
			}
			if err := dns.DeleteRecords(ctx, client, zone, name); err != nil {
				return err
			}
		}
	}
	appLog.Info("uat", "destroying", "server", srv.Name)
	return cleanupServer(ctx, client, srv.Name, zone)
}

// ── helpers ─────────────────────────────────────────────────────────────────

func lookupUAT(ctx context.Context, client *hcloud.Client) (*hcloud.Server, error) {
	srv, err := lookupServer(ctx, client, uatName)
	if err != nil {
		return nil, err
	}
	return srv, requireUAT(srv)
}

// requireUAT refuses any server without the UAT label: reseed deletes users
// and down destroys the server, so neither may touch a production server
// that happens to share the name.
func requireUAT(srv *hcloud.Server) error {
	if srv.Labels[labelUAT] != "true" {
		return fmt.Errorf("server %q has no %s=true label; refusing to treat it as a UAT server", srv.Name, labelUAT)
	}
	return nil
}

func expiry(srv *hcloud.Server) (time.Time, bool) {
	sec, err := strconv.ParseInt(srv.Labels[labelExpires], 10, 64)
	if err != nil {
		return time.Time{}, false
	}
	return time.Unix(sec, 0), true
}

func setExpiry(ctx context.Context, client *hcloud.Client, srv *hcloud.Server, ttl time.Duration) error {
	labels := make(map[string]string, len(srv.Labels)+1)
	for k, v := range srv.Labels {
		labels[k] = v
	}
	labels[labelExpires] = strconv.FormatInt(uatNow().Add(ttl).Unix(), 10)
	updated, _, err := client.Server.Update(ctx, srv, hcloud.ServerUpdateOpts{Labels: labels})
	if err != nil {
		return fmt.Errorf("update expiry label: %w", err)
	}
	if updated != nil {
		srv.Labels = updated.Labels
	} else {
		srv.Labels = labels
	}
	return nil
}

func checkTTL(ttl time.Duration) error {
	if ttl <= 0 || ttl > maxUATTTL {
		return fmt.Errorf("--ttl must be between 1s and %s, got %s", maxUATTTL, ttl)
	}
	return nil
}

// recordName is domain's record name in zone ("nc" for nc.example.com in
// example.com). The apex and names outside the zone are not ours to set.
func recordName(domain, zone string) (string, bool) {
	domain, zone = strings.TrimSuffix(domain, "."), strings.TrimSuffix(zone, ".")
	name, ok := strings.CutSuffix(domain, "."+zone)
	if !ok || name == "" {
		return "", false
	}
	return name, true
}

func validLabelValue(v string) bool {
	if len(v) > 63 {
		return false
	}
	for i, r := range v {
		alnum := r >= 'a' && r <= 'z' || r >= 'A' && r <= 'Z' || r >= '0' && r <= '9'
		if (i == 0 || i == len(v)-1) && !alnum {
			return false
		}
		if !alnum && r != '-' && r != '_' && r != '.' {
			return false
		}
	}
	return true
}

func sortedLabelKeys(m map[string]string) []string {
	keys := make([]string, 0, len(m))
	for k := range m {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	return keys
}

func uatPrivateKey() (string, error) {
	if uatSSHKey != "" {
		return uatSSHKey, nil
	}
	home, err := os.UserHomeDir()
	if err != nil {
		return "", fmt.Errorf("home dir: %w", err)
	}
	key := filepath.Join(home, ".ssh", "aiquila_ed25519")
	if _, err := os.Stat(key); os.IsNotExist(err) {
		// First use on this machine: the same key create would generate.
		if _, err := provision.GenerateKeyPair(); err != nil {
			return "", fmt.Errorf("generate SSH key pair: %w", err)
		}
	}
	return key, nil
}

// securePassword returns 24 random letters and digits.
func securePassword() string {
	const chars = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789"
	b := make([]byte, 24)
	for i := range b {
		n, err := rand.Int(rand.Reader, big.NewInt(int64(len(chars))))
		if err != nil {
			panic(err) // crypto/rand does not fail on supported platforms
		}
		b[i] = chars[n.Int64()]
	}
	return string(b)
}

// ghaMask asks GitHub Actions to hide each value in the job log from here on.
func ghaMask(values ...string) {
	if os.Getenv("GITHUB_ACTIONS") != "true" {
		return
	}
	for _, v := range values {
		if v != "" {
			fmt.Printf("::add-mask::%s\n", v)
		}
	}
}

func waitHTTPS(ctx context.Context, url string, timeout time.Duration) error {
	deadline := time.Now().Add(timeout)
	for {
		req, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
		if err != nil {
			return err
		}
		res, err := uatHTTPClient.Do(req)
		if err == nil {
			ok := res.StatusCode == http.StatusOK
			_ = res.Body.Close()
			if ok {
				fmt.Println("  reachable, certificate valid")
				return nil
			}
		}
		if time.Now().After(deadline) {
			var tlsErr *tls.CertificateVerificationError
			if errors.As(err, &tlsErr) {
				return fmt.Errorf("%s: no valid certificate after %s (DNS pointing elsewhere?): %w", url, timeout, err)
			}
			return fmt.Errorf("%s not reachable after %s: %v", url, timeout, err)
		}
		time.Sleep(10 * time.Second)
	}
}

// ── on the server ───────────────────────────────────────────────────────────

// sshOCC runs occ in the nc container as www-data. Environment values go
// through stdin into the remote shell and on to occ with `exec -e NAME`, so
// a password never appears on a command line.
func sshOCC(c *xssh.Client) uat.OCC {
	return func(_ context.Context, env map[string]string, args ...string) (string, error) {
		keys := make([]string, 0, len(env))
		for k := range env {
			keys = append(keys, k)
		}
		sort.Strings(keys)
		var script, stdin strings.Builder
		script.WriteString("set -e\n")
		exec := "docker compose -f /opt/aiquila/docker-compose.yml exec -T -u www-data"
		for _, k := range keys {
			if strings.ContainsAny(env[k], "\n\r") {
				return "", fmt.Errorf("occ: %s holds a line break", k)
			}
			fmt.Fprintf(&script, "IFS= read -r %s\nexport %s\n", k, k)
			stdin.WriteString(env[k] + "\n")
			exec += " -e " + k
		}
		quoted := make([]string, len(args))
		for i, a := range args {
			quoted[i] = shellQuote(a)
		}
		script.WriteString(exec + " nc php occ --no-interaction " + strings.Join(quoted, " ") + " </dev/null\n")
		out, err := runWithStdin(c, "bash -c "+shellQuote(script.String()), stdin.String())
		if err != nil {
			return out, fmt.Errorf("occ %s: %w", args[0], err)
		}
		return out, nil
	}
}

// sshClearHome runs uat.ClearHomeScript in the nc container.
func sshClearHome(c *xssh.Client) func(context.Context, string) error {
	return func(_ context.Context, user string) error {
		cmd := "docker compose -f /opt/aiquila/docker-compose.yml exec -T -u www-data -w /var/www/html nc sh -c " +
			shellQuote(uat.ClearHomeScript) + " sh " + shellQuote(user)
		if out, err := provision.RunCommand(c, cmd); err != nil {
			return fmt.Errorf("%w: %s", err, strings.TrimSpace(out))
		}
		return nil
	}
}

func runWithStdin(c *xssh.Client, cmd, stdin string) (string, error) {
	sess, err := c.NewSession()
	if err != nil {
		return "", fmt.Errorf("new SSH session: %w", err)
	}
	defer sess.Close()
	sess.Stdin = strings.NewReader(stdin)
	out, err := sess.CombinedOutput(cmd)
	if err != nil {
		return string(out), fmt.Errorf("%w (output: %s)", err, strings.TrimSpace(string(out)))
	}
	return string(out), nil
}

func readUATCredentials(c *xssh.Client) (*uat.Credentials, error) {
	out, err := provision.RunCommand(c, "if [ -f "+uat.CredentialsPath+" ]; then cat "+uat.CredentialsPath+"; fi")
	if err != nil {
		return nil, fmt.Errorf("read credentials: %w", err)
	}
	if strings.TrimSpace(out) == "" {
		return nil, nil
	}
	var creds uat.Credentials
	if err := json.Unmarshal([]byte(out), &creds); err != nil {
		return nil, fmt.Errorf("parse %s: %w", uat.CredentialsPath, err)
	}
	return &creds, nil
}

func writeUATCredentials(c *xssh.Client, creds *uat.Credentials) error {
	if _, err := provision.RunCommand(c, "install -d -m 700 "+uatRemoteDir+" "+uatRemoteDir+"/mock-llm"); err != nil {
		return fmt.Errorf("prepare %s: %w", uatRemoteDir, err)
	}
	data, err := json.MarshalIndent(creds, "", "  ")
	if err != nil {
		return err
	}
	up, err := provision.NewUploader(c)
	if err != nil {
		return err
	}
	defer up.Close()
	if err := up.WriteFile(uat.CredentialsPath, string(data)+"\n"); err != nil {
		return fmt.Errorf("write credentials: %w", err)
	}
	return up.Chmod(uat.CredentialsPath, 0o600)
}

func deployUATMock(c *xssh.Client) error {
	up, err := provision.NewUploader(c)
	if err != nil {
		return err
	}
	defer up.Close()
	for path, content := range map[string]string{
		uatRemoteDir + "/docker-compose.yml": templates.UATDockerCompose,
		uatRemoteDir + "/mock-llm/server.py": templates.UATMockServer,
	} {
		if err := up.WriteFile(path, content); err != nil {
			return fmt.Errorf("upload %s: %w", path, err)
		}
	}
	out, err := provision.RunCommand(c, "docker compose -p aiq-uat -f "+uatRemoteDir+"/docker-compose.yml up -d --wait 2>&1 && "+
		"docker exec aiq-nc curl -fsS -o /dev/null "+uat.MockURL+"/health")
	if err != nil {
		return fmt.Errorf("start the mock model: %w", err)
	}
	fmt.Print(out)
	fmt.Println("  mock model answers from Nextcloud")
	return nil
}
