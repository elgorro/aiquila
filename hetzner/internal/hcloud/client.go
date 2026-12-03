// SPDX-License-Identifier: MIT

package hcloud

import (
	"fmt"
	"os"

	"github.com/elgorro/aiquila/hetzner/internal/profile"
	"github.com/hetznercloud/hcloud-go/v2/hcloud"
)

// NewClient initialises a hcloud API client.
// Token resolution order (first non-empty wins):
//  1. flagToken argument (from --token flag)
//  2. HCLOUD_TOKEN environment variable
//  3. Token stored in the named profile (profileName)
//  4. Token stored in the current/default profile
func NewClient(flagToken, profileName string) (*hcloud.Client, error) {
	token := flagToken
	if token == "" {
		token = os.Getenv("HCLOUD_TOKEN")
	}
	if token == "" {
		cfg, err := profile.Load()
		if err == nil {
			if p, _, ok := cfg.Active(profileName); ok && p.Token != "" {
				token = p.Token
			}
		}
	}
	if token == "" {
		return nil, fmt.Errorf(
			"no Hetzner API token: use --token, $HCLOUD_TOKEN, or configure a profile with 'aiquila-hetzner profile add'",
		)
	}
	opts := []hcloud.ClientOption{hcloud.WithToken(token)}
	// HCLOUD_ENDPOINT and HETZNER_ENDPOINT point the client at another URL for
	// the Cloud API and the Hetzner API (Storage Boxes, Inference Tokens) — a
	// proxy or a mock — as they do for Hetzner's own hcloud CLI.
	if endpoint := os.Getenv("HCLOUD_ENDPOINT"); endpoint != "" {
		opts = append(opts, hcloud.WithEndpoint(endpoint))
	}
	if endpoint := os.Getenv("HETZNER_ENDPOINT"); endpoint != "" {
		opts = append(opts, hcloud.WithHetznerEndpoint(endpoint))
	}
	return hcloud.NewClient(opts...), nil
}
