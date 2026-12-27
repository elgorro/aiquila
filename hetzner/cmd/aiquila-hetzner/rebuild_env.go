// SPDX-License-Identifier: MIT

package main

import (
	"fmt"
	"slices"
	"strings"

	"github.com/elgorro/aiquila/hetzner/internal/config"
	"github.com/elgorro/aiquila/hetzner/internal/provision"
	"github.com/elgorro/aiquila/hetzner/internal/upgrade"
	xssh "golang.org/x/crypto/ssh"
)

// rebuildEnvResult is the .env a rebuild writes and what happened to its secrets.
type rebuildEnvResult struct {
	content   string
	acmeEmail string
	kept      []string // secrets carried over from the server's .env
	rotated   []string // secrets the server had that --rotate-secrets replaced
	generated []string // secrets the server's .env lacked
	added     []string // other keys the server's .env lacked
}

// rebuildSecret is a generated .env value a rebuild keeps by default.
type rebuildSecret struct {
	key string
	val *string
	// rotatable: --rotate-secrets replaces it. Only secrets that take effect on
	// a restart qualify. CROWDSEC_BOUNCER_KEY is registered in the crowdsec_db
	// volume and GRAFANA_PASSWORD is applied once, when Grafana creates its
	// admin in grafana_data, so a new value in .env alone would no longer match.
	rotatable bool
	// keepEmpty: an empty assignment is a choice the operator made and is kept.
	// An empty MCP_REGISTRATION_TOKEN leaves registration open, which turns on
	// Client ID Metadata Documents.
	keepEmpty bool
}

// rebuildFlagKeys are set from the rebuild flags, config file or profile. A
// non-empty value replaces the server's; an empty one keeps it.
var rebuildFlagKeys = map[string]bool{
	"NEXTCLOUD_URL":      true,
	"NEXTCLOUD_USER":     true,
	"NEXTCLOUD_PASSWORD": true,
	"MCP_DOMAIN":         true,
	"MCP_AUTH_ISSUER":    true,
	"ACME_EMAIL":         true,
}

// mergeRebuildEnv builds the .env a rebuild writes on top of the server's
// existing one. It keeps every value and comment there, including keys this CLI
// does not write, sets the values that come from the rebuild's inputs, and adds
// only the keys that are missing. fresh supplies the generated values for those.
//
// MCP_CREDENTIAL_KEY is always kept: the state volume holds app passwords sealed
// with it. With rotate, MCP_AUTH_SECRET and MCP_REGISTRATION_TOKEN are replaced.
func mergeRebuildEnv(fresh *config.Env, existing string, rotate bool) rebuildEnvResult {
	cur := upgrade.ParseEnv(existing)
	present := map[string]bool{}
	for _, k := range cur.Keys() {
		present[k] = true
	}

	var r rebuildEnvResult
	if len(present) == 0 {
		// No .env on the server: write the generated one as create does.
		r.generated = []string{"MCP_AUTH_SECRET", "MCP_CREDENTIAL_KEY", "MCP_REGISTRATION_TOKEN", "CROWDSEC_BOUNCER_KEY", "GRAFANA_PASSWORD", "MCP_METRICS_TOKEN"}
		r.content = fresh.Render()
		r.acmeEmail = fresh.AcmeEmail
		return r
	}
	if key := config.ExistingCredentialKey(existing); key != "" {
		fresh.CredentialKey = key
		r.kept = append(r.kept, "MCP_CREDENTIAL_KEY")
	} else if present["MCP_CREDENTIAL_KEY"] {
		// Not a usable key, so nothing can have been sealed with it.
		r.rotated = append(r.rotated, "MCP_CREDENTIAL_KEY")
	} else {
		r.generated = append(r.generated, "MCP_CREDENTIAL_KEY")
	}

	secrets := []rebuildSecret{
		{key: "MCP_AUTH_SECRET", val: &fresh.AuthSecret, rotatable: true},
		{key: "MCP_REGISTRATION_TOKEN", val: &fresh.RegistrationToken, rotatable: true, keepEmpty: true},
		{key: "CROWDSEC_BOUNCER_KEY", val: &fresh.CrowdSecBouncerKey},
		{key: "GRAFANA_PASSWORD", val: &fresh.GrafanaPassword},
		{key: "MCP_METRICS_TOKEN", val: &fresh.MetricsToken},
	}
	for _, s := range secrets {
		old := cur.Get(s.key)
		has := old != "" || (s.keepEmpty && present[s.key])
		switch {
		case has && !(rotate && s.rotatable):
			*s.val = old
			r.kept = append(r.kept, s.key)
		case present[s.key]:
			r.rotated = append(r.rotated, s.key)
		default:
			r.generated = append(r.generated, s.key)
		}
	}
	// Kept secrets are left as written; only new values are set.
	keptSecret := map[string]bool{}
	for _, k := range r.kept {
		keptSecret[k] = true
	}

	want := upgrade.ParseEnv(fresh.Render())
	for _, k := range want.Keys() {
		v := want.Get(k)
		switch {
		case keptSecret[k]:
		case rebuildFlagKeys[k] && v != "", isSecretKey(k) && present[k]:
			cur.Set(k, v, "")
		case !present[k]:
			cur.Set(k, v, "")
			if !rebuildFlagKeys[k] && !isSecretKey(k) {
				r.added = append(r.added, k)
			}
		}
	}

	r.content = cur.String()
	r.acmeEmail = cur.Get("ACME_EMAIL")
	return r
}

// rebuildStack recognises the stack a server runs. A server without a compose
// file is taken for the mcp stack, unless its .env belongs to a Nextcloud:
// writing the wrong stack would remove the running one.
func rebuildStack(compose, env, configured string) (upgrade.Stack, error) {
	stack := upgrade.StackMCP
	if strings.TrimSpace(compose) != "" {
		var err error
		if stack, err = upgrade.DetectStack(compose); err != nil {
			return "", err
		}
	} else if upgrade.ParseEnv(env).Get("NC_DOMAIN") != "" {
		return "", fmt.Errorf("/opt/aiquila/docker-compose.yml is missing but the .env belongs to a Nextcloud stack — restore the compose file first")
	}
	if configured != "" && configured != string(stack) {
		return "", fmt.Errorf("the server runs the %s stack but the config file says %q — rebuild cannot change the stack", stack, configured)
	}
	return stack, nil
}

// checkRebuildDomains refuses a domain that differs from the server's. On a
// stack with Nextcloud the domain is also part of its config.php.
func checkRebuildDomains(stack upgrade.Stack, existing, domain, ncDomain string) error {
	cur := upgrade.ParseEnv(existing)
	check := func(want, key string) error {
		if have := cur.Get(key); want != "" && have != "" && want != have {
			return fmt.Errorf("the server's %s is %s, not %s — rebuild does not change the domains of the %s stack", key, have, want, stack)
		}
		return nil
	}
	if stack.HasMCP() {
		if err := check(domain, "MCP_DOMAIN"); err != nil {
			return err
		}
	} else if err := check(domain, "NC_DOMAIN"); err != nil {
		return err
	}
	return check(ncDomain, "NC_DOMAIN")
}

// rebuildCompose is the compose file a rebuild writes on a stack with
// Nextcloud: this CLI's template, with the deployed Nextcloud and MCP images.
// Those move through their own upgrades. An older PostgreSQL major is an
// error: the template mounts the data where that image does not look, so it
// would start on an empty database.
func rebuildCompose(stack upgrade.Stack, old string) (string, error) {
	tmpl := upgrade.Template(stack)
	if tag := upgrade.MCPImageTag(old); tag != "" {
		tmpl = upgrade.RenderCompose(stack, tag)
	}
	drift, err := upgrade.ImageDrift(old, tmpl)
	if err != nil {
		return "", err
	}
	keep := map[string]string{}
	for _, c := range drift {
		if c.Held == "" {
			continue
		}
		if c.Service == "nc-db" {
			return "", fmt.Errorf("the server runs %s and this release needs %s: %s — see \"Upgrading PostgreSQL to 18\" in docs/hetzner/advanced.md", c.From, c.To, c.Held)
		}
		keep[c.Service] = c.From
		fmt.Printf("  %s stays on %s (%s)\n", c.Service, c.From, c.Held)
	}
	return upgrade.PinImages(tmpl, keep)
}

// keepRebuildEnv is the .env a rebuild writes on a stack with Nextcloud: the
// server's own, plus the keys the compose file needs and it lacks. The database
// and Nextcloud hold passwords that a generated file would not match, so a
// server without a .env is an error.
func keepRebuildEnv(stack upgrade.Stack, existing, compose, acmeEmail string, rotate bool) (rebuildEnvResult, error) {
	var r rebuildEnvResult
	cur := upgrade.ParseEnv(existing)
	if len(cur.Keys()) == 0 {
		return r, fmt.Errorf("/opt/aiquila/.env is missing or empty: its passwords cannot be generated again for an existing Nextcloud — restore it from /opt/aiquila/backups")
	}
	if rotate && !stack.HasMCP() {
		return r, fmt.Errorf("--rotate-secrets replaces secrets of the MCP server, which the %s stack does not run", stack)
	}
	if acmeEmail != "" {
		cur.Set("ACME_EMAIL", acmeEmail, "")
	}
	if rotate {
		fresh, err := config.GenerateFull("", "", "", "", "", "", "")
		if err != nil {
			return r, err
		}
		cur.Set("MCP_AUTH_SECRET", fresh.AuthSecret, "")
		cur.Set("MCP_REGISTRATION_TOKEN", fresh.RegistrationToken, "")
		r.rotated = []string{"MCP_AUTH_SECRET", "MCP_REGISTRATION_TOKEN"}
	}
	before := cur.String()
	m, err := upgrade.MigrateEnv(stack, before, compose)
	if err != nil {
		return r, err
	}
	r.generated = m.Added
	for _, k := range upgrade.ParseEnv(before).Keys() {
		if (isSecretKey(k) || k == "POSTGRES_PASSWORD" || k == "NC_MCP_PASSWORD") && cur.Get(k) != "" && !slices.Contains(r.rotated, k) {
			r.kept = append(r.kept, k)
		}
	}
	r.content = m.Env
	r.acmeEmail = cur.Get("ACME_EMAIL")
	return r, nil
}

// isSecretKey reports whether k is one of the generated secrets a rebuild keeps.
func isSecretKey(k string) bool {
	switch k {
	case "MCP_AUTH_SECRET", "MCP_CREDENTIAL_KEY", "MCP_REGISTRATION_TOKEN", "CROWDSEC_BOUNCER_KEY", "GRAFANA_PASSWORD", "MCP_METRICS_TOKEN":
		return true
	}
	return false
}

// printSecretChanges names what a rebuild did to the .env. Values are never shown.
func printSecretChanges(r rebuildEnvResult) {
	line := func(label string, keys []string) {
		if len(keys) > 0 {
			fmt.Printf("  %s %s\n", label, strings.Join(keys, ", "))
		}
	}
	line("Kept:     ", r.kept)
	line("Rotated:  ", r.rotated)
	line("Generated:", r.generated)
	line("Added:    ", r.added)
	for _, k := range r.rotated {
		if k == "MCP_AUTH_SECRET" {
			fmt.Println("  MCP_AUTH_SECRET is new: every user signs in again.")
		}
	}
}

// rebuildDatabase checks that the new compose file gives nc-db the data it runs
// on now, see upgrade.KeepDatabase. Without a container there is nothing to
// compare with.
func rebuildDatabase(c *xssh.Client, compose string, overlays []upgrade.Overlay) (string, error) {
	out, err := provision.RunCommand(c, upgrade.InspectDatabaseCmd+" || true")
	if err != nil {
		return compose, fmt.Errorf("inspect the database container aiq-nc-db: %w", err)
	}
	if strings.TrimSpace(out) == "" {
		return compose, nil
	}
	db, err := upgrade.ParseDatabase(out)
	if err != nil {
		return compose, err
	}
	kept, err := upgrade.KeepDatabase(compose, overlays, db)
	if err != nil {
		return compose, err
	}
	return kept, nil
}
