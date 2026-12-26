// SPDX-License-Identifier: MIT

package main

import (
	"fmt"
	"os"
	"strings"
)

const (
	bouncerEnabled = "crowdsec-bouncer-traefik-plugin.enabled=true"
	// clearSignInBans removes the bans for repeated 401 answers. Before the
	// whitelist for the MCP endpoint existed, ordinary sign-ins caused them.
	clearSignInBans = "docker compose exec -T crowdsec cscli decisions delete --scenario LePresidente/http-generic-401-bf 2>&1"
	reloadCrowdSec  = "docker compose up -d --no-deps --wait --wait-timeout 180 crowdsec 2>&1"
)

// turnsOnBouncer says whether replacing the old compose file with the new one
// starts enforcing CrowdSec's bans, which older releases only recorded.
func turnsOnBouncer(oldCompose, newCompose string) bool {
	return !strings.Contains(oldCompose, bouncerEnabled) && strings.Contains(newCompose, bouncerEnabled)
}

// prepareBouncer gives CrowdSec its new whitelists and drops the bans they
// would have prevented, before a recreated container starts enforcing bans.
func prepareBouncer(run func(string) (string, error)) error {
	for _, cmd := range []string{reloadCrowdSec, clearSignInBans} {
		if out, err := run(cmd); err != nil {
			fmt.Fprintln(os.Stderr, out)
			return fmt.Errorf("prepare CrowdSec for enforcing bans: %w", err)
		}
	}
	return nil
}
