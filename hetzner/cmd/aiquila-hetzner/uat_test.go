// SPDX-License-Identifier: MIT

package main

import (
	"net"
	"net/http"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/elgorro/aiquila/hetzner/internal/hcloudtest"
	"github.com/elgorro/aiquila/hetzner/internal/sshtest"
	"github.com/elgorro/aiquila/hetzner/internal/uat"
	"github.com/hetznercloud/hcloud-go/v2/hcloud"
)

var uatTestNow = time.Date(2026, 12, 8, 12, 0, 0, 0, time.UTC)

func fixUATClock(t *testing.T) {
	t.Helper()
	old := uatNow
	uatNow = func() time.Time { return uatTestNow }
	t.Cleanup(func() { uatNow = old })
}

func uatServerJSON(id int64, name string, expires time.Time) map[string]any {
	s := serverJSON(id, name, "running")
	s["labels"] = map[string]any{
		labelUAT:       "true",
		labelExpires:   strconv.FormatInt(expires.Unix(), 10),
		labelNCDomain:  "nc-uat.example.com",
		labelMCPDomain: "mcp-uat.example.com",
		labelDNSZone:   "example.com",
	}
	return s
}

// destroyRoutes answers everything cleanupServer and destroyUAT ask for.
func destroyRoutes(api *hcloudtest.API) {
	api.JSON("GET /firewalls", map[string]any{"firewalls": []any{}})
	api.JSON("GET /ssh_keys", map[string]any{"ssh_keys": []any{}})
	api.JSON("GET /volumes", map[string]any{"volumes": []any{}})
	api.JSON("GET /inference_tokens", map[string]any{"inference_tokens": []any{}})
	api.JSON("GET /zones/example.com", map[string]any{"zone": map[string]any{"id": 5, "name": "example.com"}})
	for _, name := range []string{"nc-uat", "mcp-uat", "old-uat", "new-uat", "broken-uat"} {
		api.NotFound("GET /zones/5/rrsets/" + name + "/A")
		api.NotFound("GET /zones/5/rrsets/" + name + "/AAAA")
	}
}

func TestSweepDestroysOnlyExpiredUATServers(t *testing.T) {
	fixUATClock(t)
	api := fakeHetzner(t)
	old := uatServerJSON(1, "old-uat", uatTestNow.Add(-time.Hour))
	fresh := uatServerJSON(2, "new-uat", uatTestNow.Add(time.Hour))
	broken := uatServerJSON(3, "broken-uat", uatTestNow)
	broken["labels"].(map[string]any)[labelExpires] = "soon"
	servers(api, old, fresh, broken)
	api.JSON("DELETE /servers/1", map[string]any{"action": hcloudtest.Action(1, "delete_server")})
	api.JSON("DELETE /servers/3", map[string]any{"action": hcloudtest.Action(2, "delete_server")})
	destroyRoutes(api)
	uatDryRun = false

	out, err := stdout(t, func() error { return runUATSweep(nil, nil) })
	if err != nil {
		t.Fatal(err)
	}
	if q := api.Last("GET /servers").Query.Get("label_selector"); q != "aiquila-uat=true" {
		// The last call is cleanupServer's lookup by name; the first is the sweep's.
		if q2 := api.Requests()[0].Query.Get("label_selector"); q2 != "aiquila-uat=true" {
			t.Errorf("label_selector = %q", q2)
		}
	}
	if api.Called("DELETE /servers/1") != 1 || api.Called("DELETE /servers/3") != 1 {
		t.Errorf("expired servers not destroyed: %v", api.Requests())
	}
	if api.Called("DELETE /servers/2") != 0 {
		t.Error("a server that has not expired was destroyed")
	}
	// Both domain records were looked up for deletion, not only <name>.<zone>.
	if api.Called("GET /zones/5/rrsets/nc-uat/A") == 0 || api.Called("GET /zones/5/rrsets/mcp-uat/A") == 0 {
		t.Error("the domains' DNS records were not removed")
	}
	if !strings.Contains(out, "new-uat: expires") || !strings.Contains(out, "broken-uat: no valid") {
		t.Errorf("output:\n%s", out)
	}
}

func TestSweepDryRunDestroysNothing(t *testing.T) {
	fixUATClock(t)
	api := fakeHetzner(t)
	servers(api, uatServerJSON(1, "old-uat", uatTestNow.Add(-time.Hour)))
	uatDryRun = true
	t.Cleanup(func() { uatDryRun = false })
	if _, err := stdout(t, func() error { return runUATSweep(nil, nil) }); err != nil {
		t.Fatal(err)
	}
	if api.Called("DELETE /servers/1") != 0 {
		t.Error("dry run destroyed a server")
	}
}

func TestUATCommandsRefuseAServerWithoutTheLabel(t *testing.T) {
	api := fakeHetzner(t)
	servers(api, serverJSON(1, "aiquila-uat", "running"))
	uatName, uatTTL = defaultUATName, defaultUATTTL
	for name, run := range map[string]func() error{
		"down":   func() error { return runUATDown(nil, nil) },
		"reseed": func() error { return runUATReseed(nil, nil) },
		"extend": func() error { return runUATExtend(nil, nil) },
	} {
		_, err := stdout(t, run)
		if err == nil || !strings.Contains(err.Error(), "refusing") {
			t.Errorf("%s: err = %v", name, err)
		}
	}
	if api.Called("DELETE /servers/1") != 0 {
		t.Error("a server without the UAT label was destroyed")
	}
}

func TestExtendMovesTheExpiryAndKeepsTheOtherLabels(t *testing.T) {
	fixUATClock(t)
	api := fakeHetzner(t)
	servers(api, uatServerJSON(1, "aiquila-uat", uatTestNow.Add(time.Hour)))
	api.Handle("PUT /servers/1", func(r hcloudtest.Request) (int, any) {
		return http.StatusOK, map[string]any{"server": uatServerJSON(1, "aiquila-uat", uatTestNow.Add(48*time.Hour))}
	})
	uatName, uatTTL = defaultUATName, 48*time.Hour
	t.Cleanup(func() { uatTTL = defaultUATTTL })

	if _, err := stdout(t, func() error { return runUATExtend(nil, nil) }); err != nil {
		t.Fatal(err)
	}
	labels, _ := api.Last("PUT /servers/1").Body["labels"].(map[string]any)
	want := strconv.FormatInt(uatTestNow.Add(48*time.Hour).Unix(), 10)
	if labels[labelExpires] != want || labels[labelNCDomain] != "nc-uat.example.com" {
		t.Errorf("update labels = %v", labels)
	}
}

func TestCheckTTL(t *testing.T) {
	for ttl, ok := range map[time.Duration]bool{0: false, time.Hour: true, maxUATTTL: true, maxUATTTL + time.Second: false} {
		if (checkTTL(ttl) == nil) != ok {
			t.Errorf("checkTTL(%s) ok = %v", ttl, !ok)
		}
	}
}

func TestRecordName(t *testing.T) {
	for _, c := range []struct {
		domain, zone, want string
		ok                 bool
	}{
		{"nc.example.com", "example.com", "nc", true},
		{"nc.uat.example.com.", "example.com", "nc.uat", true},
		{"example.com", "example.com", "", false},
		{"nc.example.org", "example.com", "", false},
		{"notexample.com", "example.com", "", false},
	} {
		got, ok := recordName(c.domain, c.zone)
		if got != c.want || ok != c.ok {
			t.Errorf("recordName(%q, %q) = %q, %v", c.domain, c.zone, got, ok)
		}
	}
}

func TestValidLabelValue(t *testing.T) {
	for v, ok := range map[string]bool{
		"nc.example.com": true, "1765195200": true, "true": true,
		"-x": false, "x-": false, "a b": false, strings.Repeat("a", 64): false,
	} {
		if validLabelValue(v) != ok {
			t.Errorf("validLabelValue(%q) = %v", v, !ok)
		}
	}
}

func TestSSHRuleWith(t *testing.T) {
	port := "22"
	_, anyV4, _ := net.ParseCIDR("198.51.100.7/32")
	_, runner, _ := net.ParseCIDR("203.0.113.5/32")
	http80 := "80"
	rules := []hcloud.FirewallRule{
		{Direction: hcloud.FirewallRuleDirectionIn, Protocol: hcloud.FirewallRuleProtocolTCP, Port: &port, SourceIPs: []net.IPNet{*anyV4}},
		{Direction: hcloud.FirewallRuleDirectionIn, Protocol: hcloud.FirewallRuleProtocolTCP, Port: &http80},
	}

	added, changed := sshRuleWith(rules, *runner, true)
	if !changed || len(added) != 2 || len(added[0].SourceIPs) != 2 {
		t.Fatalf("allow: %+v changed=%v", added, changed)
	}
	if _, changed := sshRuleWith(added, *runner, true); changed {
		t.Error("allowing an address twice changed the rules")
	}
	removed, changed := sshRuleWith(added, *runner, false)
	if !changed || len(removed[0].SourceIPs) != 1 || removed[0].SourceIPs[0].String() != anyV4.String() {
		t.Fatalf("revoke: %+v", removed)
	}
	// The last source goes: the rule goes, the HTTP rule stays.
	empty, _ := sshRuleWith(removed, *anyV4, false)
	if len(empty) != 1 || *empty[0].Port != "80" {
		t.Fatalf("revoke last: %+v", empty)
	}
	back, changed := sshRuleWith(empty, *runner, true)
	if !changed || len(back) != 2 || back[1].SourceIPs[0].String() != runner.String() {
		t.Fatalf("allow without a rule: %+v", back)
	}
}

func TestSSHOCCKeepsPasswordsOffTheCommandLine(t *testing.T) {
	t.Setenv("HOME", t.TempDir())
	srv, _ := fakeSSH(t)
	occ := sshOCC(srv.Client())
	if _, err := occ(t.Context(), map[string]string{"OC_PASS": "s3cret-pass"}, "user:add", "--password-from-env", "--display-name=Alice O'Hara", "uat-alice"); err != nil {
		t.Fatal(err)
	}
	cmds := srv.Commands()
	if len(cmds) != 1 {
		t.Fatalf("commands = %v", cmds)
	}
	cmd := cmds[0]
	if strings.Contains(cmd, "s3cret-pass") {
		t.Errorf("the password is on the command line: %s", cmd)
	}
	if in := srv.Stdins()[0]; in != "s3cret-pass\n" {
		t.Errorf("stdin = %q, want the password", in)
	}
	for _, want := range []string{"read -r OC_PASS", "-e OC_PASS", "-u www-data", "occ --no-interaction", "uat-alice"} {
		if !strings.Contains(cmd, want) {
			t.Errorf("command lacks %q: %s", want, cmd)
		}
	}
	if _, err := occ(t.Context(), map[string]string{"OC_PASS": "two\nlines"}, "user:add"); err == nil {
		t.Error("a value with a line break was accepted")
	}
}

func TestSSHOCCReportsAFailure(t *testing.T) {
	t.Setenv("HOME", t.TempDir())
	srv, _ := fakeSSH(t)
	srv.Handle = func(string) sshtest.Result { return sshtest.Result{Output: "User already exists", Exit: 1} }
	_, err := sshOCC(srv.Client())(t.Context(), nil, "user:add", "uat-bob")
	if err == nil || !strings.Contains(err.Error(), "User already exists") {
		t.Fatalf("err = %v", err)
	}
}

func TestCredentialsRoundTripOnTheServer(t *testing.T) {
	t.Setenv("HOME", t.TempDir())
	srv, _ := fakeSSH(t)
	creds := uat.NewCredentials("admin", "adm", func() string { return "pw" })
	if err := writeUATCredentials(srv.Client(), creds); err != nil {
		t.Fatal(err)
	}
	if mode, ok := srv.Mode(uat.CredentialsPath); !ok || mode != 0o600 {
		t.Errorf("credentials mode = %v, %v", mode, ok)
	}
	stored, err := srv.ReadFile(uat.CredentialsPath)
	if err != nil {
		t.Fatal(err)
	}
	srv.Handle = func(cmd string) sshtest.Result {
		if strings.Contains(cmd, "cat "+uat.CredentialsPath) {
			return sshtest.Result{Output: stored}
		}
		return sshtest.Result{}
	}
	got, err := readUATCredentials(srv.Client())
	if err != nil || got == nil || got.AdminPassword != "adm" || got.Users["uat-alice"] != "pw" {
		t.Fatalf("read back %+v, %v", got, err)
	}
}

func TestCredentialsExportsWhatTheSuitesRead(t *testing.T) {
	s := &hcloud.Server{Labels: map[string]string{labelNCDomain: "nc.example.com", labelMCPDomain: "mcp.example.com"}}
	creds := uat.NewCredentials("admin", "adm", func() string { return "pw" })
	vars := map[string]string{}
	for _, kv := range uatEnv(s, creds, "/k/id") {
		vars[kv[0]] = kv[1]
	}
	for k, want := range map[string]string{
		"E2E_BASE_URL":       "https://nc.example.com",
		"E2E_NC_CONTAINER":   "aiq-nc",
		"E2E_MOCK_URL":       "http://aiq-uat-mock:8000",
		"E2E_ADMIN_PASSWORD": "pw",
		"INTEGRATION_TARGET": "existing",
		"NC_ADMIN_PASSWORD":  "adm",
		"MCP_DOMAIN":         "mcp.example.com",
		"UAT_PASSWORD_ALICE": "pw",
	} {
		if vars[k] != want {
			t.Errorf("%s = %q, want %q", k, vars[k], want)
		}
	}
	if !strings.HasPrefix(vars["E2E_EXEC"], "ssh -i /k/id ") || !strings.HasSuffix(vars["E2E_EXEC"], "root@nc.example.com") {
		t.Errorf("E2E_EXEC = %q", vars["E2E_EXEC"])
	}
}

func TestCredentialsGitHubEnvMasksEveryValue(t *testing.T) {
	api := fakeHetzner(t)
	srv, key := fakeSSH(t)
	servers(api, uatServerJSON(1, "aiquila-uat", uatTestNow.Add(time.Hour)))
	creds := uat.NewCredentials("admin", "adm-secret", func() string { return "pw-secret" })
	if err := writeUATCredentials(srv.Client(), creds); err != nil {
		t.Fatal(err)
	}
	stored, _ := srv.ReadFile(uat.CredentialsPath)
	srv.Handle = func(cmd string) sshtest.Result {
		if strings.Contains(cmd, "cat ") {
			return sshtest.Result{Output: stored}
		}
		return sshtest.Result{}
	}
	envFile := filepath.Join(t.TempDir(), "github_env")
	if err := os.WriteFile(envFile, nil, 0o600); err != nil {
		t.Fatal(err)
	}
	t.Setenv("GITHUB_ENV", envFile)
	t.Setenv("GITHUB_ACTIONS", "true")
	uatName, uatSSHKey, uatGitHubEnv = defaultUATName, key, true
	t.Cleanup(func() { uatSSHKey, uatGitHubEnv = "", false })

	out, err := stdout(t, func() error { return runUATCredentials(nil, nil) })
	if err != nil {
		t.Fatal(err)
	}
	if strings.Contains(strings.ReplaceAll(out, "::add-mask::adm-secret", ""), "adm-secret") {
		t.Errorf("the admin password was printed unmasked:\n%s", out)
	}
	for _, v := range []string{"adm-secret", "pw-secret", "nc-uat.example.com"} {
		if !strings.Contains(out, "::add-mask::"+v) {
			t.Errorf("%s not masked", v)
		}
	}
	written, _ := os.ReadFile(envFile)
	if !strings.Contains(string(written), "NC_ADMIN_PASSWORD=adm-secret\n") {
		t.Errorf("GITHUB_ENV:\n%s", written)
	}
}

func TestSecurePasswordIsRandomAndAlphanumeric(t *testing.T) {
	a, b := securePassword(), securePassword()
	if a == b || len(a) != 24 {
		t.Fatalf("%q %q", a, b)
	}
	for _, r := range a {
		if !(r >= 'a' && r <= 'z' || r >= 'A' && r <= 'Z' || r >= '0' && r <= '9') {
			t.Fatalf("unexpected rune %q", r)
		}
	}
}

func TestStatusShowsTheCostUntilExpiry(t *testing.T) {
	fixUATClock(t)
	loc := &hcloud.Location{Name: "nbg1"}
	srv := &hcloud.Server{
		Name: "aiquila-uat", Status: hcloud.ServerStatusRunning, Location: loc,
		ServerType: &hcloud.ServerType{Name: "cpx31", Pricings: []hcloud.ServerTypeLocationPricing{{
			Location: loc,
			Hourly:   hcloud.Price{Currency: "EUR", Gross: "0.0300"},
			Monthly:  hcloud.Price{Currency: "EUR", Gross: "20.00"},
		}}},
		Labels: map[string]string{labelExpires: strconv.FormatInt(uatTestNow.Add(100*time.Hour).Unix(), 10)},
	}
	out, _ := stdout(t, func() error { printUATStatus(srv); return nil })
	if !strings.Contains(out, "about €3.00 until it expires") || !strings.Contains(out, "in 100h0m0s") {
		t.Errorf("status:\n%s", out)
	}
}

func TestSSHClearHomeRunsTheScriptForOneUser(t *testing.T) {
	t.Setenv("HOME", t.TempDir())
	srv, _ := fakeSSH(t)
	if err := sshClearHome(srv.Client())(t.Context(), "uat-alice"); err != nil {
		t.Fatal(err)
	}
	cmd := srv.Commands()[0]
	for _, want := range []string{"-u www-data", "-w /var/www/html", "config:system:get datadirectory", "find ", " sh 'uat-alice'"} {
		if !strings.Contains(cmd, want) {
			t.Errorf("command lacks %q: %s", want, cmd)
		}
	}
	srv.Handle = func(string) sshtest.Result { return sshtest.Result{Output: "holds files", Exit: 1} }
	if err := sshClearHome(srv.Client())(t.Context(), "uat-bob"); err == nil || !strings.Contains(err.Error(), "holds files") {
		t.Errorf("err = %v", err)
	}
}
