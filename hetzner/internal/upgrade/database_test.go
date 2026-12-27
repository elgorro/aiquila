// SPDX-License-Identifier: MIT

package upgrade

import (
	"fmt"
	"reflect"
	"strings"
	"testing"
)

const anonymous = `{"Type":"volume","Name":"da6f1c96be36a493fd40e9976f56274212f6643045de1b5e05565c01ef2c37a6","Destination":"/var/lib/postgresql/data"}`

// inspected is InspectDatabaseCmd's output, in the form Docker 29 prints it.
func inspected(major int, mounts ...string) string {
	data := "/var/lib/postgresql/data"
	if major >= 18 {
		data = fmt.Sprintf("/var/lib/postgresql/%d/docker", major)
	}
	return fmt.Sprintf("[%s]\nPG_MAJOR=%d\nPGDATA=%s\n", strings.Join(mounts, ","), major, data)
}

func namedVolume(name, dest string) string {
	return fmt.Sprintf(`{"Type":"volume","Name":%q,"Source":"/var/lib/docker/volumes/%s/_data","Destination":%q}`, name, name, dest)
}

func bindMount(src, dest string) string {
	return fmt.Sprintf(`{"Type":"bind","Source":%q,"Destination":%q}`, src, dest)
}

func keep(t *testing.T, compose, overlay, container string) (string, error) {
	t.Helper()
	db, err := ParseDatabase(container)
	if err != nil {
		t.Fatal(err)
	}
	var overlays []Overlay
	if overlay != "" {
		overlays = []Overlay{{"docker-compose.override.yml", overlay}}
	}
	return KeepDatabase(compose, overlays, db)
}

func dbMounts(t *testing.T, compose string) map[string]string {
	t.Helper()
	doc, err := effective(compose, nil)
	if err != nil {
		t.Fatal(err)
	}
	return serviceMounts(asMap(section(doc, "services")["nc-db"]))
}

func TestKeepDatabase(t *testing.T) {
	const parent, data = "/var/lib/postgresql", "/var/lib/postgresql/data"
	for stack, volume := range map[Stack]string{StackNextcloud: "aiq-nc_db_data", StackFull: "aiq-full_nc_db_data"} {
		tmpl := RenderCompose(stack, "0.8.0")
		images, _ := ServiceImages(tmpl)
		pin := func(image string) string {
			return edit(t, tmpl, "image: "+images["nc-db"], "image: "+image)
		}
		old := pin("postgres:16")
		live16 := inspected(16, namedVolume(volume, data))
		live18 := inspected(18, namedVolume(volume, parent))
		db := func(s string) string { return "services:\n  nc-db:\n    " + s + "\n" }

		for name, c := range map[string]struct {
			compose, overlay, container string
			target                      string // of nc_db_data; "" when it must fail
			err                         string
		}{
			"16":                         {old, "", live16, data, ""},
			"16 by a floating tag":       {pin("postgres:latest"), "", live16, data, ""},
			"16 in another image":        {pin("pgvector/pgvector:0.8.1-pg16"), "", live16, data, ""},
			"16 set in the override":     {tmpl, db("image: postgres:16"), live16, data, ""},
			"16 bound in the override":   {old, db(`volumes: ["./pg:` + data + `"]`), inspected(16, bindMount("/opt/aiquila/pg", data)), data, ""},
			"16 with both mounts":        {old, "", inspected(16, namedVolume(volume, parent), namedVolume(volume, data)), data, ""}, // the wrong file after up -d
			"16 already on an empty one": {old, "", inspected(16, namedVolume(volume, parent), anonymous), "", "unnamed volume"},
			"16 on a lost bind mount":    {old, "", inspected(16, bindMount("/opt/aiquila/pg", data)), "", "/opt/aiquila/pg"},
			"16 with the file on 18":     {tmpl, "", live16, "", "runs PostgreSQL 16"},
			"18":                         {tmpl, "", live18, parent, ""},
			"18 bound in the override":   {tmpl, db("volumes: [{type: bind, source: /srv/pg, target: " + parent + "}]"), inspected(18, bindMount("/srv/pg", parent)), parent, ""},
			"18 on a lost bind mount":    {tmpl, "", inspected(18, bindMount("/opt/aiquila/pg", parent)), "", "/opt/aiquila/pg"},
			"18 on another volume":       {tmpl, "", inspected(18, namedVolume("other", parent)), "", "other"},
			"18 with a moved PGDATA":     {tmpl, db("environment: {PGDATA: /srv/x}"), live18, "", "would look in /srv/x"},
		} {
			t.Run(string(stack)+"/"+name, func(t *testing.T) {
				out, err := keep(t, c.compose, c.overlay, c.container)
				if c.err != "" {
					if err == nil || !strings.Contains(err.Error(), c.err) {
						t.Fatalf("err = %v, want %q", err, c.err)
					}
					return
				}
				if err != nil {
					t.Fatal(err)
				}
				if got := dbMounts(t, out); !reflect.DeepEqual(got, map[string]string{c.target: "nc_db_data"}) {
					t.Errorf("mounts = %v, want nc_db_data on %s", got, c.target)
				}
				if c.target == parent && out != c.compose {
					t.Error("a PostgreSQL 18 file was changed")
				}
			})
		}
	}
}

func TestParseDatabaseRefusesWhatIsNotPostgres(t *testing.T) {
	for _, out := range []string{"", "[]\n", "[oops\nPG_MAJOR=16\nPGDATA=/x\n"} {
		if _, err := ParseDatabase(out); err == nil {
			t.Errorf("%q was accepted", out)
		}
	}
}

// #1299: the same path with other data behind it.
func TestAReplacedDataMountStopsTheReplacement(t *testing.T) {
	tmpl := RenderCompose(StackFull, "0.8.0")
	old := edit(t, tmpl, "- nc_db_data:/var/lib/postgresql", "- ./pgdata:/var/lib/postgresql")
	c := compare(t, old, tmpl, "")
	if !reflect.DeepEqual(c.Mounts, []string{"nc-db: /var/lib/postgresql"}) || c.Err() == nil || !strings.Contains(c.Err().Error(), "nc-db: /var/lib/postgresql") {
		t.Errorf("mounts = %v, err = %v", c.Mounts, c.Err())
	}
	if c := compare(t, old, tmpl, "services:\n  nc-db:\n    volumes: [\"./pgdata:/var/lib/postgresql\"]\n"); c.Err() != nil {
		t.Errorf("moved to the override file: %v", c.Err())
	}
	// A configuration file is only listed.
	conf := edit(t, tmpl, "- ./traefik.yml:/etc/traefik/traefik.yml", "- ./mine.yml:/etc/traefik/traefik.yml")
	if c := compare(t, conf, tmpl, ""); c.Err() != nil || len(c.Settings) != 1 {
		t.Errorf("changed configuration file: %+v", c)
	}
}

func TestServiceMounts(t *testing.T) {
	doc, err := effective("services:\n  a:\n    volumes: ['${D:-/srv}:/a:ro', /b, v:/c/, {type: volume, source: w, target: /d}, z:/c]\n", nil)
	if err != nil {
		t.Fatal(err)
	}
	want := map[string]string{"/a": "${D:-/srv}", "/b": "", "/c": "z", "/d": "w"}
	if got := serviceMounts(asMap(section(doc, "services")["a"])); !reflect.DeepEqual(got, want) {
		t.Errorf("got %v, want %v", got, want)
	}
}
