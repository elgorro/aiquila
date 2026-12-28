package upgrade

import (
	"slices"
	"strings"
	"testing"

	"github.com/elgorro/aiquila/hetzner/internal/config"
	"gopkg.in/yaml.v3"
)

func TestDetectStack(t *testing.T) {
	for _, s := range []Stack{StackMCP, StackNextcloud, StackFull} {
		got, err := DetectStack(Template(s))
		if err != nil || got != s {
			t.Errorf("DetectStack(template %s) = %q, %v", s, got, err)
		}
	}
	if _, err := DetectStack("services:\n  web:\n    image: nginx\n"); err == nil {
		t.Error("a foreign compose file was accepted")
	}
}

func TestRenderComposePinsTheMCPImage(t *testing.T) {
	for _, s := range []Stack{StackMCP, StackFull} {
		out := RenderCompose(s, "0.5.0")
		if got := MCPImageTag(out); got != "0.5.0" {
			t.Errorf("%s: MCP image tag = %q, want 0.5.0", s, got)
		}
		if strings.Contains(out, "aiquila-mcp:latest") {
			t.Errorf("%s: still names :latest", s)
		}
	}
	if RenderCompose(StackNextcloud, "0.5.0") != Template(StackNextcloud) {
		t.Error("the Nextcloud-only template changed although it has no MCP image")
	}
}

func TestEnvFileKeepsLinesAndAppends(t *testing.T) {
	in := "# header\nA=1\n\nexport B=\"two\"\n# trailing comment\n"
	f := ParseEnv(in)
	if f.Get("A") != "1" || f.Get("B") != "two" || f.Get("C") != "" {
		t.Fatalf("Get: A=%q B=%q", f.Get("A"), f.Get("B"))
	}
	if f.String() != in {
		t.Fatalf("round trip changed the file:\n%s", f.String())
	}
	f.Set("A", "9", "")
	f.Set("C", "3", "line one\n# line two")
	want := "# header\nA=9\n\nexport B=\"two\"\n# trailing comment\n\n# line one\n# line two\nC=3\n"
	if f.String() != want {
		t.Fatalf("got:\n%s\nwant:\n%s", f.String(), want)
	}
}

// A 0.4.x .env: what GenerateFull rendered before MCP_CREDENTIAL_KEY and
// MCP_METRICS_TOKEN existed.
func old04FullEnv(t *testing.T) string {
	e, err := config.GenerateFull("nc.example.com", "mcp.example.com", "admin", "pw", "aiquila-mcp", "app", "")
	if err != nil {
		t.Fatal(err)
	}
	var keep []string
	for _, l := range strings.Split(e.Render(), "\n") {
		if !strings.HasPrefix(l, "MCP_CREDENTIAL_KEY=") && !strings.HasPrefix(l, "MCP_METRICS_TOKEN=") {
			keep = append(keep, l)
		}
	}
	return strings.Join(keep, "\n")
}

func TestMigrateEnvAddsTheCredentialKeyOnce(t *testing.T) {
	env := old04FullEnv(t)
	target := RenderCompose(StackFull, "0.5.0")
	m, err := MigrateEnv(StackFull, env, target)
	if err != nil {
		t.Fatal(err)
	}
	if !slices.Equal(m.Added, []string{"MCP_CREDENTIAL_KEY", "MCP_METRICS_TOKEN"}) {
		t.Fatalf("Added = %v", m.Added)
	}
	if k := ParseEnv(m.Env).Get("MCP_CREDENTIAL_KEY"); len(k) != 128 {
		t.Fatalf("credential key has %d hex chars, want 128", len(k))
	}
	if !strings.HasPrefix(m.Env, strings.TrimSuffix(env, "\n")) {
		t.Error("existing lines were not kept as they were")
	}

	again, err := MigrateEnv(StackFull, m.Env, target)
	if err != nil {
		t.Fatal(err)
	}
	if len(again.Added) != 0 || again.Env != m.Env {
		t.Errorf("second run changed the .env: added %v", again.Added)
	}
}

func TestMigrateEnvKeepsAnExistingKey(t *testing.T) {
	env := old04FullEnv(t) + "\nMCP_CREDENTIAL_KEY=" + strings.Repeat("ab", 64) + "\n"
	m, err := MigrateEnv(StackFull, env, RenderCompose(StackFull, "0.5.0"))
	if err != nil {
		t.Fatal(err)
	}
	if slices.Contains(m.Added, "MCP_CREDENTIAL_KEY") || ParseEnv(m.Env).Get("MCP_CREDENTIAL_KEY") != strings.Repeat("ab", 64) {
		t.Errorf("an existing credential key was replaced (added %v)", m.Added)
	}
}

func TestMigrateEnvStopsOnAVariableItCannotGenerate(t *testing.T) {
	env := strings.ReplaceAll(old04FullEnv(t), "POSTGRES_PASSWORD=", "#POSTGRES_PASSWORD=")
	_, err := MigrateEnv(StackFull, env, RenderCompose(StackFull, "0.5.0"))
	if err == nil || !strings.Contains(err.Error(), "POSTGRES_PASSWORD") {
		t.Fatalf("err = %v, want one naming POSTGRES_PASSWORD", err)
	}
}

func TestEveryTemplateIsSatisfiedByAFreshEnv(t *testing.T) {
	mcp, _ := config.Generate("https://nc.example.com", "", "", "mcp.example.com", "")
	nc, _ := config.GenerateNC("nc.example.com", "admin", "pw", "")
	full, _ := config.GenerateFull("nc.example.com", "mcp.example.com", "admin", "pw", "aiquila-mcp", "app", "")
	for s, env := range map[Stack]string{StackMCP: mcp.Render(), StackNextcloud: nc.Render(), StackFull: full.Render()} {
		m, err := MigrateEnv(s, env, RenderCompose(s, "0.5.0"))
		if err != nil {
			t.Errorf("%s: %v", s, err)
		} else if len(m.Added) != 0 {
			t.Errorf("%s: a freshly created .env needed %v", s, m.Added)
		}
	}
}

func TestTargetTag(t *testing.T) {
	cases := []struct{ req, builtWith, want string }{
		{"", "0.7.6", "0.7.6"},
		{"", "", "latest"},
		{"v0.5.1", "0.5.0", "0.5.1"},
		{"0.4.21", "", "0.4.21"},
	}
	for _, c := range cases {
		if got, err := TargetTag(c.req, c.builtWith); err != nil || got != c.want {
			t.Errorf("TargetTag(%q, %q) = %q, %v; want %q", c.req, c.builtWith, got, err, c.want)
		}
	}
	if _, err := TargetTag("latest-ish", "0.5.0"); err == nil {
		t.Error("a malformed --version was accepted")
	}
}

// Compose requires GRAFANA_PASSWORD even with the monitoring profile off, so a
// server created before the stack had it could not be upgraded without a step.
func TestMigrateEnvAddsTheGrafanaPassword(t *testing.T) {
	nc, _ := config.GenerateNC("nc.example.com", "admin", "pw", "")
	full, _ := config.GenerateFull("nc.example.com", "mcp.example.com", "admin", "pw", "aiquila-mcp", "app", "")
	for s, env := range map[Stack]string{StackNextcloud: nc.Render(), StackFull: full.Render()} {
		old := strings.ReplaceAll(env, "GRAFANA_PASSWORD="+ParseEnv(env).Get("GRAFANA_PASSWORD")+"\n", "")
		m, err := MigrateEnv(s, old, Template(s))
		if err != nil {
			t.Errorf("%s: %v", s, err)
			continue
		}
		if len(m.Added) != 1 || len(ParseEnv(m.Env).Get("GRAFANA_PASSWORD")) != 32 {
			t.Errorf("%s: Added = %v", s, m.Added)
		}
	}
}

func TestEveryStackShipsTheMonitoringProfile(t *testing.T) {
	for _, s := range []Stack{StackMCP, StackNextcloud, StackFull} {
		images, err := ServiceImages(Template(s))
		if err != nil {
			t.Fatal(err)
		}
		for _, svc := range []string{"node-exporter", "cadvisor", "prometheus", "grafana"} {
			if images[svc] == "" {
				t.Errorf("%s: no %s service", s, svc)
			}
		}
		if f := Files(s); !strings.Contains(f.Prometheus, "node-exporter:9100") || !strings.Contains(f.TraefikConfig("ops@example.com"), "ops@example.com") {
			t.Errorf("%s: incomplete configuration files", s)
		}
	}
}

// Traefik ignores the labels of an unhealthy container, so every routed
// container needs a CrowdSec middleware of its own. The plugin lets everything
// through unless it is enabled, and by default blocks everyone when CrowdSec
// is down: stream mode with updatemaxfailure=-1 lets requests pass then.
func TestEveryRouterHasItsOwnFailOpenBouncer(t *testing.T) {
	for _, s := range []Stack{StackMCP, StackNextcloud, StackFull} {
		var doc struct {
			Services map[string]struct {
				Labels []string `yaml:"labels"`
			} `yaml:"services"`
		}
		if err := yaml.Unmarshal([]byte(Template(s)), &doc); err != nil {
			t.Fatal(err)
		}
		for name, svc := range doc.Services {
			if len(svc.Labels) == 0 {
				continue
			}
			all := strings.Join(svc.Labels, "\n") + "\n"
			if !strings.Contains(all, "traefik.http.routers."+name+".middlewares=crowdsec-"+name+"@docker") {
				t.Errorf("%s/%s: the router does not use its own bouncer", s, name)
			}
			for _, o := range []string{"enabled=true", "crowdsecmode=stream", "updatemaxfailure=-1", "crowdseclapikey=${CROWDSEC_BOUNCER_KEY}"} {
				if !strings.Contains(all, "traefik.http.middlewares.crowdsec-"+name+".plugin.crowdsec-bouncer-traefik-plugin."+o+"\n") {
					t.Errorf("%s/%s: the bouncer lacks %s", s, name, o)
				}
			}
		}
		if s.HasMCP() != strings.Contains(Template(s), "aiquila/mcp-whitelist") || s.HasNextcloud() != strings.Contains(Template(s), "PARSERS: crowdsecurity/nextcloud-whitelist") {
			t.Errorf("%s: wrong CrowdSec whitelists", s)
		}
		if !strings.Contains(Files(s).CrowdSec, "force_inotify: true") {
			t.Errorf("%s: CrowdSec would miss a log file created after its start", s)
		}
	}
}

// A scrape job works only if several files agree: the token is mounted where
// the job reads it, the target is a name the service accepts, and Nextcloud is
// reached over the one network its allowlist names.
func TestPrometheusScrapesWhatTheStackRuns(t *testing.T) {
	for _, s := range []Stack{StackMCP, StackNextcloud, StackFull} {
		var prom struct {
			Jobs []struct {
				Name          string `yaml:"job_name"`
				Authorization struct {
					File string `yaml:"credentials_file"`
				} `yaml:"authorization"`
				Static []struct {
					Targets []string          `yaml:"targets"`
					Labels  map[string]string `yaml:"labels"`
				} `yaml:"static_configs"`
			} `yaml:"scrape_configs"`
		}
		if err := yaml.Unmarshal([]byte(Files(s).Prometheus), &prom); err != nil {
			t.Fatal(err)
		}
		targets := map[string]string{}
		for _, j := range prom.Jobs {
			targets[j.Name] = j.Static[0].Targets[0]
			if app := j.Name == "aiquila-mcp" || j.Name == "nextcloud-aiquila"; app && j.Static[0].Labels["stack"] != string(s) {
				t.Errorf("%s/%s: stack label = %q", s, j.Name, j.Static[0].Labels["stack"])
			}
			if j.Name == "aiquila-mcp" && j.Authorization.File != "/run/secrets/mcp-metrics-token" {
				t.Errorf("%s: token file = %q", s, j.Authorization.File)
			}
		}
		if (targets["aiquila-mcp"] == "mcp:3339") != s.HasMCP() || (targets["nextcloud-aiquila"] == "nc-metrics:80") != s.HasNextcloud() {
			t.Errorf("%s: targets = %v", s, targets)
		}

		var compose struct {
			Services map[string]struct {
				Environment yaml.Node `yaml:"environment"`
				Networks    yaml.Node `yaml:"networks"`
				Secrets     []string  `yaml:"secrets"`
			} `yaml:"services"`
			Secrets map[string]struct {
				Environment string `yaml:"environment"`
			} `yaml:"secrets"`
			Networks map[string]struct {
				Internal bool `yaml:"internal"`
			} `yaml:"networks"`
		}
		if err := yaml.Unmarshal([]byte(Template(s)), &compose); err != nil {
			t.Fatal(err)
		}
		if s.HasMCP() {
			var env map[string]string
			mcp := compose.Services["mcp"]
			if err := mcp.Environment.Decode(&env); err != nil {
				t.Fatal(err)
			}
			if env["MCP_METRICS_TOKEN"] != "${MCP_METRICS_TOKEN:-}" || !strings.HasPrefix(env["MCP_ALLOWED_HOSTS"], "mcp,") {
				t.Errorf("%s: the MCP server would refuse the scrape: %v", s, env)
			}
			if !slices.Equal(compose.Services["prometheus"].Secrets, []string{"mcp-metrics-token"}) || compose.Secrets["mcp-metrics-token"].Environment != "MCP_METRICS_TOKEN" {
				t.Errorf("%s: Prometheus does not get the token", s)
			}
		}
		// Traefik on this network would let every visitor read the metrics.
		for name, svc := range compose.Services {
			on := false
			for _, n := range svc.Networks.Content {
				on = on || n.Value == "aiq-metrics"
			}
			if want := s.HasNextcloud() && (name == "nc" || name == "prometheus"); on != want {
				t.Errorf("%s/%s: on aiq-metrics = %v, want %v", s, name, on, want)
			}
		}
		if s.HasNextcloud() && !compose.Networks["aiq-metrics"].Internal {
			t.Errorf("%s: aiq-metrics is not internal", s)
		}
	}
}
