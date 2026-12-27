// SPDX-License-Identifier: MIT

package upgrade

import (
	"reflect"
	"strings"
	"testing"
)

func edit(t *testing.T, s string, oldNew ...string) string {
	t.Helper()
	for i := 0; i < len(oldNew); i += 2 {
		if !strings.Contains(s, oldNew[i]) {
			t.Fatalf("the template has no %q", oldNew[i])
		}
		s = strings.Replace(s, oldNew[i], oldNew[i+1], 1)
	}
	return s
}

func compare(t *testing.T, from, to string, overlay string) LocalChanges {
	t.Helper()
	var overlays []Overlay
	if overlay != "" {
		overlays = []Overlay{{"docker-compose.override.yml", overlay}}
	}
	c, err := CompareLocal(from, to, overlays)
	if err != nil {
		t.Fatal(err)
	}
	return c
}

const watchtower = "  watchtower:\n    image: nickfedor/watchtower:1.24.3\n    network_mode: none\n"

// A server the CLI set up and nobody edited has nothing to report.
func TestAFreshDeploymentHasNoLocalChanges(t *testing.T) {
	for _, s := range []Stack{StackMCP, StackNextcloud, StackFull} {
		if c := compare(t, RenderCompose(s, "0.7.3"), RenderCompose(s, "0.7.4"), ""); !reflect.DeepEqual(c, LocalChanges{}) {
			t.Errorf("%s: %+v", s, c)
		}
	}
}

// The server of #1174: Watchtower added, and more allowed on the socket proxy.
func TestAHandAddedServiceStopsTheReplacement(t *testing.T) {
	tmpl := RenderCompose(StackFull, "0.7.4")
	old := edit(t, tmpl, "services:\n", "services:\n"+watchtower, "      CONTAINERS: 1\n", "      CONTAINERS: 1\n      INFO: s3cret\n")

	c := compare(t, old, tmpl, "")
	if !reflect.DeepEqual(c.LostServices, []string{"watchtower"}) || len(c.Volumes) != 0 {
		t.Errorf("lost services %v, volumes %v", c.LostServices, c.Volumes)
	}
	if want := []ServiceSettings{{"socket-proxy", []string{"environment.INFO"}}}; !reflect.DeepEqual(c.Settings, want) {
		t.Errorf("settings = %v, want %v", c.Settings, want)
	}
	if err := c.Err(); err == nil || !strings.Contains(err.Error(), "watchtower") || !strings.Contains(err.Error(), "docker-compose.override.yml") {
		t.Errorf("err = %v", err)
	}

	// Moved to the override file, both survive, whatever the base still says.
	overlay := "services:\n" + watchtower + "  socket-proxy:\n    environment:\n      - INFO=s3cret\n"
	for _, base := range []string{old, tmpl} {
		if c := compare(t, base, tmpl, overlay); c.Err() != nil || len(c.Settings) != 0 {
			t.Errorf("with an override file: %+v", c)
		}
	}
	// Adjusting the service there is not enough to keep it.
	if c := compare(t, old, tmpl, "services:\n  watchtower:\n    restart: always\n"); c.Err() == nil {
		t.Error("a service left without an image was accepted")
	}
}

// Another volume name means another volume: the database would start empty.
func TestAChangedVolumeStopsTheReplacement(t *testing.T) {
	tmpl := RenderCompose(StackFull, "0.7.4")
	renamed := edit(t, tmpl, "name: aiq-full_nc_db_data", "name: my_db")
	if c := compare(t, renamed, tmpl, ""); !reflect.DeepEqual(c.Volumes, []string{"nc_db_data"}) || c.Err() == nil {
		t.Errorf("renamed volume: %+v", c)
	}
	if c := compare(t, renamed, tmpl, "volumes:\n  nc_db_data:\n    name: my_db\n"); c.Err() != nil {
		t.Errorf("renamed in the override file: %v", c.Err())
	}

	// Templates before the bind mounts kept Nextcloud's files in a named volume.
	named := edit(t, tmpl, "  nc_data:\n    driver: local\n    driver_opts:\n      type: none\n      o: bind\n      device: /opt/aiquila/data/nc\n",
		"  nc_data:\n    name: aiq-full_nc_data\n")
	if c := compare(t, named, tmpl, ""); !reflect.DeepEqual(c.Volumes, []string{"nc_data"}) {
		t.Errorf("volume with other options: %+v", c)
	}
	// Merging alone would keep the template's bind mount.
	if c := compare(t, named, tmpl, "volumes:\n  nc_data:\n    name: aiq-full_nc_data\n"); c.Err() == nil {
		t.Error("a volume that keeps the template's driver_opts was accepted")
	}
	if c := compare(t, named, tmpl, "volumes:\n  nc_data: !override\n    name: aiq-full_nc_data\n"); c.Err() != nil {
		t.Errorf("replaced with !override: %v", c.Err())
	}

	if c := compare(t, "name: mine\n"+tmpl, tmpl, ""); !c.ProjectName || c.Err() == nil {
		t.Errorf("project name: %+v", c)
	}
}

// A removed Traefik would come back. Nothing is lost, so it is only reported,
// and a profile in the override file keeps it off.
func TestARemovedServiceIsReportedAsAdded(t *testing.T) {
	tmpl := RenderCompose(StackMCP, "0.7.4")
	old := edit(t, tmpl, "  traefik:\n", "  other:\n")
	c := compare(t, old, tmpl, "")
	if !reflect.DeepEqual(c.Added, []AddedService{{"traefik", false}}) {
		t.Errorf("added = %v", c.Added)
	}
	c = compare(t, old, tmpl, "services:\n  traefik:\n    profiles: [disabled]\n")
	if len(c.Added) != 0 {
		t.Errorf("added = %v although the override file turns it off", c.Added)
	}
}

func TestOverlayImagesAreReported(t *testing.T) {
	tmpl := RenderCompose(StackMCP, "0.7.4")
	c := compare(t, tmpl, tmpl, "services:\n  mcp:\n    image: aiquila-mcp:dev\n")
	want := []ImageChange{{Service: "mcp", From: "aiquila-mcp:dev", To: mcpImage + ":0.7.4"}}
	if !reflect.DeepEqual(c.OverlayImages, want) {
		t.Errorf("overlay images = %v, want %v", c.OverlayImages, want)
	}
}

func TestEffectiveMergesLikeCompose(t *testing.T) {
	base := `x-env: &env {A: 1, B: two}
services:
  a:
    environment:
      <<: *env
      B: own
    command: [x, y]
    ports: ["80:80"]
  gone: {image: x}
`
	overlay := "services:\n  a:\n    environment: [C=3]\n    command: !override [z]\n    ports: [\"81:81\"]\n  gone: !reset null\n"
	got, err := effective(base, []Overlay{{"o.yml", overlay}, {"empty.yml", "# nothing yet\n"}})
	if err != nil {
		t.Fatal(err)
	}
	want := map[string]any{"a": map[string]any{
		"environment": map[string]any{"A": "1", "B": "own", "C": "3"},
		"command":     []any{"z"},
		"ports":       []any{"80:80", "81:81"},
	}}
	if !reflect.DeepEqual(got["services"], want) {
		t.Errorf("got  %v\nwant %v", got["services"], want)
	}
	if _, err := effective(base, []Overlay{{"o.yml", "- a\n"}}); err == nil || !strings.Contains(err.Error(), "o.yml") {
		t.Errorf("a file that is not a mapping: err = %v", err)
	}
}

func TestComposeFileOverlays(t *testing.T) {
	if f, set := ComposeFileOverlays("A=1\n"); set || f != nil {
		t.Errorf("without COMPOSE_FILE: %v %v", f, set)
	}
	f, set := ComposeFileOverlays("COMPOSE_FILE=docker-compose.yml:./docker-compose.monitoring.yml\n")
	if !set || !reflect.DeepEqual(f, []string{"docker-compose.monitoring.yml"}) {
		t.Errorf("COMPOSE_FILE: %v %v", f, set)
	}
}
