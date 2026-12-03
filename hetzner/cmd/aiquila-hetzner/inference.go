// SPDX-License-Identifier: MIT

package main

import (
	"context"
	"fmt"
	"maps"
	"regexp"

	"github.com/hetznercloud/hcloud-go/v2/hcloud"
)

// inferenceTokenType is the only Inference Token type Hetzner offers: billed
// per use, with a monthly consumption cap.
// See https://docs.hetzner.com/ai/inference-api/integrations/
const inferenceTokenType = "usgb"

// inferenceServerLabel marks an Inference Token as created by 'create' for a
// server, so 'destroy' deletes only the token it made and none the user
// created by hand.
const inferenceServerLabel = "aiquila-server"

// costCapRe matches a net euro amount with at most two decimals, the form the
// Hetzner API takes for cost_cap.net (e.g. "5", "10.00").
var costCapRe = regexp.MustCompile(`^[0-9]+(\.[0-9]{1,2})?$`)

func validateCostCap(v string) error {
	if v == "" || costCapRe.MatchString(v) {
		return nil
	}
	return fmt.Errorf("--hetzner-inference-cost-cap %q: want a euro amount such as 5 or 10.00", v)
}

// inferenceTokenName is the name 'create' gives the Inference Token it makes
// for a server.
func inferenceTokenName(serverName string) string {
	return serverName + "-inference"
}

// createInferenceTokenFor creates a usage-based Inference Token for the
// server and returns its key. Hetzner returns the key only on creation; the
// caller hands it to the AIquila app, so it never needs to be shown.
// An empty costCap leaves the Hetzner default (€10 per month) in place.
func createInferenceTokenFor(ctx context.Context, client *hcloud.Client, serverName, costCap string, labels map[string]string) (string, error) {
	tokenLabels := maps.Clone(labels)
	if tokenLabels == nil {
		tokenLabels = map[string]string{}
	}
	tokenLabels[inferenceServerLabel] = serverName

	opts := hcloud.InferenceTokenCreateOpts{
		Name:               inferenceTokenName(serverName),
		InferenceTokenType: &hcloud.InferenceTokenType{Name: inferenceTokenType},
		Labels:             tokenLabels,
	}
	if costCap != "" {
		opts.CostCap = &hcloud.InferenceTokenOptsCostCap{Net: costCap}
	}
	res, _, err := client.InferenceToken.Create(ctx, opts)
	if err != nil {
		return "", fmt.Errorf("create Inference Token: %w", err)
	}
	if res.Key == "" {
		return "", fmt.Errorf("create Inference Token: the API returned no key")
	}
	capDesc := "Hetzner default"
	if c := res.InferenceToken.CostCap; c != nil && c.Net != "" {
		capDesc = fmt.Sprintf("%s %s net", c.Net, c.Currency)
	}
	fmt.Printf("  Created Inference Token %q (id=%d, monthly cap: %s)\n",
		res.InferenceToken.Name, res.InferenceToken.ID, capDesc)
	return res.Key, nil
}

// deleteInferenceTokens removes the Inference Tokens 'create' made for the
// server, found by label rather than name.
func deleteInferenceTokens(ctx context.Context, client *hcloud.Client, serverName string) error {
	tokens, err := client.InferenceToken.AllWithOpts(ctx, hcloud.InferenceTokenListOpts{
		ListOpts: hcloud.ListOpts{LabelSelector: inferenceServerLabel + "=" + serverName},
	})
	if err != nil {
		return fmt.Errorf("look up Inference Tokens: %w", err)
	}
	if len(tokens) == 0 {
		fmt.Printf("  Inference Token for %q not found — skipping\n", serverName)
		return nil
	}
	for _, tok := range tokens {
		if _, err := client.InferenceToken.Delete(ctx, tok); err != nil {
			return fmt.Errorf("delete Inference Token %q: %w", tok.Name, err)
		}
		fmt.Printf("  Deleted Inference Token %q (id=%d)\n", tok.Name, tok.ID)
	}
	return nil
}
