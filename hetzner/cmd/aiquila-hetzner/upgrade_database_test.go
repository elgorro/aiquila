// SPDX-License-Identifier: MIT

package main

import (
	"strings"
	"testing"

	"github.com/elgorro/aiquila/hetzner/internal/sshtest"
	"github.com/elgorro/aiquila/hetzner/internal/upgrade"
)

const (
	pg16Live   = `[{"Type":"volume","Name":"aiq-nc_db_data","Destination":"/var/lib/postgresql/data"}]` + "\nPG_MAJOR=16\nPGDATA=/var/lib/postgresql/data\n"
	pg16Lost   = `[{"Type":"volume","Name":"aiq-nc_db_data","Destination":"/var/lib/postgresql"},{"Type":"volume","Name":"da6f1c96be36a493fd40e9976f56274212f6643045de1b5e05565c01ef2c37a6","Destination":"/var/lib/postgresql/data"}]` + "\nPG_MAJOR=16\nPGDATA=/var/lib/postgresql/data\n"
	pg18OnBind = `[{"Type":"bind","Source":"/opt/aiquila/pgdata","Destination":"/var/lib/postgresql"}]` + "\nPG_MAJOR=18\nPGDATA=/var/lib/postgresql/18/docker\n"

	mount16 = "- nc_db_data:/var/lib/postgresql/data\n"
	mount18 = "- nc_db_data:/var/lib/postgresql\n"
)

// nc16 is the nextcloud template on postgres:16 with the given data mount.
func nc16(t *testing.T, mount string) string {
	t.Helper()
	tmpl := upgrade.Template(upgrade.StackNextcloud)
	images, err := upgrade.ServiceImages(tmpl)
	if err != nil {
		t.Fatal(err)
	}
	return strings.NewReplacer("image: "+images["nc-db"], "image: postgres:16", mount18, mount).Replace(tmpl)
}

// upgradeNC runs upgrade --noconfirm on a nextcloud stack.
func upgradeNC(t *testing.T, compose, container string, images bool) (*sshtest.Server, string, error) {
	t.Helper()
	api := fakeHetzner(t)
	servers(api, serverJSON(1, "aiq", "running"))
	ssh, key := fakeSSH(t)
	env := oldEnv(t, upgrade.StackNextcloud)
	ssh.Handle = (&fakeJobs{t: t}).handle(func(cmd string) sshtest.Result {
		out := ""
		switch {
		case strings.HasSuffix(cmd, "&& cat docker-compose.yml"):
			out = compose
		case strings.HasSuffix(cmd, "&& cat .env"):
			out = env
		case strings.Contains(cmd, "docker inspect") && strings.Contains(cmd, "aiq-nc-db"):
			out = container
		case strings.Contains(cmd, "occ status"):
			out = `{"installed":true,"versionstring":"35.0.1","maintenance":false,"needsDbUpgrade":false}`
		case strings.Contains(cmd, "occ app:list"):
			out = `{"enabled":{"aiquila":"0.7.4"},"disabled":{}}`
		}
		return sshtest.Result{Output: out}
	})
	cmd := buildUpgradeCmd()
	t.Cleanup(func() { buildUpgradeCmd() }) // resets the flag variables
	flags := map[string]string{"name": "aiq", "ssh-key": key, "version": "0.7.4", "noconfirm": "true"}
	if images {
		flags["images"] = "true"
	}
	for k, v := range flags {
		if err := cmd.Flags().Set(k, v); err != nil {
			t.Fatal(err)
		}
	}
	out, err := stdout(t, func() error { return runUpgrade(cmd, nil) })
	return ssh, out, err
}

func TestUpgradeKeepsTheMountOfAnOlderPostgres(t *testing.T) {
	for name, mount := range map[string]string{"as created": mount16, "after an upgrade with 0.5.10": mount18} {
		for _, images := range []bool{false, true} {
			// A dropped setting, so that there is something to upgrade.
			old := strings.Replace(nc16(t, mount), "      POSTGRES_DB: nextcloud\n", "      POSTGRES_DB: nextcloud\n      TZ: UTC\n", 1)
			ssh, out, err := upgradeNC(t, old, pg16Live, images)
			if err != nil {
				t.Fatalf("%s: %v\n%s", name, err, out)
			}
			compose, _ := ssh.ReadFile("/opt/aiquila/docker-compose.yml")
			if got, _ := upgrade.ServiceImages(compose); got["nc-db"] != "postgres:16" || !strings.Contains(compose, mount16) || strings.Contains(compose, mount18) {
				t.Errorf("%s, --images=%v: image %s, compose:\n%s", name, images, got["nc-db"], compose)
			}
			if !strings.Contains(out, "keeps the data mount of PostgreSQL 16") {
				t.Errorf("%s: the plan does not say so:\n%s", name, out)
			}
		}
	}
}

func TestUpgradeStopsWhenTheDatabaseWouldNotFindItsData(t *testing.T) {
	for name, c := range map[string]struct{ compose, container, want string }{
		"already on an empty database": {nc16(t, mount18), pg16Lost, "unnamed volume"},
		"bind mount in the file":       {strings.Replace(upgrade.Template(upgrade.StackNextcloud), mount18, "- ./pgdata:/var/lib/postgresql\n", 1), pg18OnBind, "docker-compose.override.yml"},
		"bind mount already replaced":  {upgrade.Template(upgrade.StackNextcloud), pg18OnBind, "/opt/aiquila/pgdata"},
	} {
		ssh, _, err := upgradeNC(t, c.compose, c.container, false)
		if err == nil || !strings.Contains(err.Error(), c.want) || wroteAnything(ssh) {
			t.Errorf("%s: err = %v, wrote = %v", name, err, wroteAnything(ssh))
		}
	}
}

func TestRebuildStopsBeforeReplacingADatabaseMount(t *testing.T) {
	tmpl := upgrade.Template(upgrade.StackNextcloud)
	bind := strings.Replace(tmpl, mount18, "- ./pgdata:/var/lib/postgresql\n", 1)
	for name, c := range map[string]deployed{
		"in the file":      {compose: bind},
		"already replaced": {compose: tmpl, database: pg18OnBind},
	} {
		c.env = oldEnv(t, upgrade.StackNextcloud)
		ssh, _, err := rebuildOn(t, c, nil)
		if err == nil || !strings.Contains(err.Error(), "nothing was changed") || wroteAnything(ssh) {
			t.Errorf("%s: err = %v, wrote = %v", name, err, wroteAnything(ssh))
		}
	}
}
