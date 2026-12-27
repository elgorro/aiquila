// SPDX-License-Identifier: MIT

package upgrade

import (
	"encoding/json"
	"fmt"
	"path"
	"regexp"
	"strconv"
	"strings"
)

const dbDocs = "https://github.com/elgorro/aiquila/blob/main/docs/hetzner/advanced.md#where-the-data-volume-is-mounted"

// InspectDatabaseCmd prints what ParseDatabase reads. It leaves out the rest
// of the environment, which holds the password.
const InspectDatabaseCmd = `docker inspect -f '{{json .Mounts}}{{println}}{{range .Config.Env}}{{println .}}{{end}}' aiq-nc-db 2>/dev/null | grep -E '^(\[|PGDATA=|PG_MAJOR=)'`

// Database is where the running PostgreSQL container keeps its data. The
// compose file may say something else: a change to it only takes effect when
// the container is recreated.
type Database struct {
	Major  int
	Data   string // PGDATA
	mounts []containerMount
}

type containerMount struct {
	Type        string
	Name        string
	Source      string
	Destination string
}

// ParseDatabase reads the output of InspectDatabaseCmd.
func ParseDatabase(out string) (Database, error) {
	var d Database
	for _, line := range strings.Split(out, "\n") {
		line = strings.TrimSpace(line)
		if v, ok := strings.CutPrefix(line, "PGDATA="); ok {
			d.Data = path.Clean(v)
		} else if v, ok := strings.CutPrefix(line, "PG_MAJOR="); ok {
			d.Major, _ = strconv.Atoi(v)
		} else if strings.HasPrefix(line, "[") {
			if err := json.Unmarshal([]byte(line), &d.mounts); err != nil {
				return d, fmt.Errorf("parse the mounts of aiq-nc-db: %w", err)
			}
		}
	}
	if d.Major == 0 || d.Data == "" {
		return d, fmt.Errorf("aiq-nc-db does not look like a PostgreSQL container")
	}
	return d, nil
}

// dataMount is the container's mount that holds the data.
func (d Database) dataMount() containerMount {
	at := map[string]string{}
	for _, m := range d.mounts {
		at[path.Clean(m.Destination)] = ""
	}
	target := mountOf(at, d.Data)
	for _, m := range d.mounts {
		if path.Clean(m.Destination) == target {
			return m
		}
	}
	return containerMount{}
}

// Check fails when the container keeps its data in a volume without a name.
// None of the CLI's compose files do that on purpose.
func (d Database) Check() error {
	m := d.dataMount()
	if m.Type == "" || (m.Type == "volume" && anonymousRe.MatchString(m.Name)) {
		return fmt.Errorf("the running database keeps its data in an unnamed volume, not in the one docker-compose.yml names. "+
			"An earlier upgrade may have moved the mount: Nextcloud's own data is then still in the named volume — see %s", dbDocs)
	}
	return nil
}

var anonymousRe = regexp.MustCompile(`^[0-9a-f]{64}$`)

// templateMountRe is the templates' database mount with the comment above it.
var templateMountRe = regexp.MustCompile(`(?m)^(?: *#.*\n)*( *)- nc_db_data:/var/lib/postgresql$`)

// KeepDatabase makes compose, a file about to replace the deployed one, mount
// the database's data where its PostgreSQL version looks for it. Up to 17 that
// is /var/lib/postgresql/data. The templates mount the parent directory, as 18
// needs it. An older version starts on an empty database there once its container
// is removed and created again; up -d alone carries the old mount over (#1297).
//
// It fails when a container created from the result would not find the data the
// running one uses.
func KeepDatabase(compose string, overlays []Overlay, live Database) (string, error) {
	if err := live.Check(); err != nil {
		return "", err
	}
	doc, err := effective(compose, overlays)
	if err != nil {
		return "", err
	}
	db := asMap(section(doc, "services")["nc-db"])
	major := live.Major
	// Other images, such as pgvector's, put their own version in the tag.
	image, _ := db["image"].(string)
	if path.Base(imageRepo(image)) == "postgres" {
		if n, err := strconv.Atoi(majorOf(imageTag(image))); err == nil {
			major = n
		}
	}
	if major != live.Major {
		return "", fmt.Errorf("the database runs PostgreSQL %d, but the new configuration sets %s, which cannot read its data — see %s", live.Major, image, dbDocs)
	}

	data, declared := fmt.Sprintf("/var/lib/postgresql/%d/docker", major), "/var/lib/postgresql"
	if major < 18 {
		data, declared = "/var/lib/postgresql/data", "/var/lib/postgresql/data"
		if n := len(templateMountRe.FindAllString(compose, -1)); n != 1 {
			return "", fmt.Errorf("docker-compose.yml: found %d database mounts to adjust for PostgreSQL %d, expected 1", n, major)
		}
		compose = templateMountRe.ReplaceAllString(compose,
			"${1}# PostgreSQL before 18 keeps its data here, not in a subdirectory of the parent.\n${1}- nc_db_data:/var/lib/postgresql/data")
		if doc, err = effective(compose, overlays); err != nil {
			return "", err
		}
		db = asMap(section(doc, "services")["nc-db"])
	}
	if v, _ := asMap(db["environment"])["PGDATA"].(string); v != "" {
		data = path.Clean(v)
	}
	if data != live.Data {
		return "", fmt.Errorf("the database keeps its data in %s, but would look in %s after the next restart — see %s", live.Data, data, dbDocs)
	}

	used := live.dataMount()
	mounts := serviceMounts(db)
	if _, ok := mounts[declared]; !ok {
		mounts[declared] = "" // the image declares it, so Docker puts an unnamed volume there
	}
	src := mounts[mountOf(mounts, data)]
	if !used.is(src, doc) {
		have := used.Name
		if used.Type != "volume" {
			have = used.Source
		}
		return "", fmt.Errorf("the running database keeps its data in %s, but the new docker-compose.yml mounts %q there, so it would start on other data. "+
			"Mount %s in /opt/aiquila/docker-compose.override.yml and try again — see %s", have, src, have, dbDocs)
	}
	return compose, nil
}

// is says whether src, the source of a mount in the compose file doc, is what
// the container has mounted.
func (m containerMount) is(src string, doc map[string]any) bool {
	switch {
	case strings.ContainsAny(src, "$~"):
		return true // not resolved here; only an override file has these
	case src == "":
		return false
	case hostPath(src):
		if !path.IsAbs(src) {
			src = path.Join("/opt/aiquila", src)
		}
		return m.Type == "bind" && path.Clean(m.Source) == path.Clean(src)
	}
	if name, _ := asMap(section(doc, "volumes")[src])["name"].(string); name != "" {
		return m.Type == "volume" && m.Name == name
	}
	return m.Type == "volume" && strings.HasSuffix(m.Name, "_"+src) // <project>_<volume>
}

// mountOf is the mount point that holds dir, or "".
func mountOf(mounts map[string]string, dir string) string {
	for d := dir; ; d = path.Dir(d) {
		if _, ok := mounts[d]; ok {
			return d
		}
		if d == "/" || d == "." {
			return ""
		}
	}
}

func hostPath(src string) bool {
	return strings.HasPrefix(src, "/") || strings.HasPrefix(src, ".") || strings.HasPrefix(src, "~")
}

// serviceMounts maps the mount points of a service to their sources. Compose
// merges the files' volumes by mount point, so the last one wins.
func serviceMounts(service map[string]any) map[string]string {
	out := map[string]string{}
	l, _ := service["volumes"].([]any)
	for _, e := range l {
		var src, target string
		switch v := e.(type) {
		case string:
			// Not at the first colon: ${DIR:-/srv} has one, too.
			i := strings.Index(v, ":/")
			if i < 0 {
				target = v
				break
			}
			src = v[:i]
			target, _, _ = strings.Cut(v[i+1:], ":")
		case map[string]any:
			src, _ = v["source"].(string)
			target, _ = v["target"].(string)
		}
		if target != "" {
			out[path.Clean(target)] = src
		}
	}
	return out
}
