// SPDX-License-Identifier: MIT

package main

import (
	"context"
	"net/http"
	"strings"
	"testing"

	"github.com/elgorro/aiquila/hetzner/internal/hcloudtest"
)

func inferenceTokenJSON(id int64, name string) map[string]any {
	return map[string]any{
		"id": id, "name": name, "key_prefix": "hit_abc", "created": "2026-12-01T00:00:00Z",
		"labels":               map[string]any{"aiquila-server": strings.TrimSuffix(name, "-inference")},
		"inference_token_type": map[string]any{"id": 1, "name": "usgb", "kind": "usage_based"},
		"cost_cap":             map[string]any{"currency": "EUR", "vat_rate": "19.00", "net": "5.00", "gross": "5.95"},
		"usage":                map[string]any{"currency": "EUR", "vat_rate": "19.00", "net": "0.00", "gross": "0.00"},
	}
}

func TestValidateCostCap(t *testing.T) {
	for _, ok := range []string{"", "5", "5.0", "10.00", "20000"} {
		if err := validateCostCap(ok); err != nil {
			t.Errorf("validateCostCap(%q) = %v", ok, err)
		}
	}
	for _, bad := range []string{"5,00", "€5", "-1", "5.001", "abc", ".5"} {
		if err := validateCostCap(bad); err == nil {
			t.Errorf("validateCostCap(%q) accepted", bad)
		}
	}
}

func TestCreateInferenceTokenSendsTypeCapAndServerLabel(t *testing.T) {
	api := fakeHetzner(t)
	api.Handle("POST /inference_tokens", func(hcloudtest.Request) (int, any) {
		return http.StatusCreated, map[string]any{"inference_token": inferenceTokenJSON(11, "aiq-inference"), "key": "hit_secret"}
	})

	var key string
	out, err := stdout(t, func() error {
		var err error
		key, err = createInferenceTokenFor(context.Background(), api.Client(), "aiq", "5.00", map[string]string{"env": "prod"})
		return err
	})
	if err != nil {
		t.Fatal(err)
	}
	if key != "hit_secret" {
		t.Errorf("key = %q", key)
	}
	if strings.Contains(out, "hit_secret") {
		t.Errorf("printed the key: %s", out)
	}
	body := api.Last("POST /inference_tokens").Body
	if body["name"] != "aiq-inference" || body["inference_token_type"] != "usgb" {
		t.Errorf("body = %v", body)
	}
	if capv, _ := body["cost_cap"].(map[string]any); capv["net"] != "5.00" {
		t.Errorf("cost_cap = %v", body["cost_cap"])
	}
	labels, _ := body["labels"].(map[string]any)
	if labels["aiquila-server"] != "aiq" || labels["env"] != "prod" {
		t.Errorf("labels = %v", labels)
	}
}

func TestCreateInferenceTokenLeavesTheDefaultCapToHetzner(t *testing.T) {
	api := fakeHetzner(t)
	api.Handle("POST /inference_tokens", func(hcloudtest.Request) (int, any) {
		return http.StatusCreated, map[string]any{"inference_token": inferenceTokenJSON(11, "aiq-inference"), "key": "hit_secret"}
	})
	labels := map[string]string{"env": "prod"}

	if _, err := stdout(t, func() error {
		_, err := createInferenceTokenFor(context.Background(), api.Client(), "aiq", "", labels)
		return err
	}); err != nil {
		t.Fatal(err)
	}
	if _, ok := api.Last("POST /inference_tokens").Body["cost_cap"]; ok {
		t.Error("sent a cost_cap without --hetzner-inference-cost-cap")
	}
	if _, ok := labels["aiquila-server"]; ok {
		t.Error("mutated the caller's label map")
	}
}

func TestDeleteInferenceTokensSkipsWhenNoneWasCreated(t *testing.T) {
	api := fakeHetzner(t)
	api.JSON("GET /inference_tokens", map[string]any{"inference_tokens": []any{}})

	out, err := stdout(t, func() error { return deleteInferenceTokens(context.Background(), api.Client(), "aiq") })
	if err != nil || !strings.Contains(out, "not found — skipping") {
		t.Fatalf("out %q, err %v", out, err)
	}
}
