// SPDX-License-Identifier: MIT

package upgrade

import (
	"fmt"
	"reflect"
	"sort"
	"strings"

	"gopkg.in/yaml.v3"
)

// Overlay is a compose file loaded on top of docker-compose.yml, such as
// docker-compose.override.yml. The CLI reads it and never writes it.
type Overlay struct {
	Name    string
	Content string
}

// OverrideFileNames are the files Compose loads by itself next to
// docker-compose.yml, first match only (compose-go DefaultOverrideFileNames).
var OverrideFileNames = []string{
	"compose.override.yml", "compose.override.yaml",
	"docker-compose.override.yml", "docker-compose.override.yaml",
}

// ComposeFileOverlays reads COMPOSE_FILE from a .env. set is false when it is
// absent and Compose looks for an override file by name instead.
func ComposeFileOverlays(env string) (files []string, set bool) {
	v := ParseEnv(env).Get("COMPOSE_FILE")
	if v == "" {
		return nil, false
	}
	for _, f := range strings.Split(v, ":") {
		if f = strings.TrimPrefix(strings.TrimSpace(f), "./"); f != "" && f != "docker-compose.yml" && f != "/opt/aiquila/docker-compose.yml" {
			files = append(files, f)
		}
	}
	return files, true
}

// ServiceSettings names settings of one service, never their values: an
// environment entry can hold a secret.
type ServiceSettings struct {
	Service  string
	Settings []string
}

// AddedService is a service the deployment does not have yet.
type AddedService struct {
	Service string
	// Profiled services start only with their profile.
	Profiled bool
}

// LocalChanges is what replacing the deployed compose file with a new one does
// to the deployment, with the overlays applied to both.
type LocalChanges struct {
	// LostServices, Volumes and Mounts stop the replacement: the first would
	// drop a service, the others would start services on different data.
	LostServices []string
	Volumes      []string
	// Mounts are "service: path" where the new file mounts other data.
	Mounts []string
	// ProjectName: the file's top-level name, which prefixes unnamed volumes.
	ProjectName bool

	// Settings the deployed file has and the new one drops or changes. These
	// can be local edits or an older template, which look the same.
	Settings []ServiceSettings
	Added    []AddedService
	// Images an overlay sets; To is the image it hides.
	OverlayImages []ImageChange
}

// CompareLocal works out what replacing oldCompose with newCompose changes.
func CompareLocal(oldCompose, newCompose string, overlays []Overlay) (LocalChanges, error) {
	var c LocalChanges
	from, err := effective(oldCompose, overlays)
	if err != nil {
		return c, err
	}
	to, err := effective(newCompose, overlays)
	if err != nil {
		return c, err
	}

	fromSvc, toSvc := section(from, "services"), section(to, "services")
	for _, name := range sortedKeys(fromSvc) {
		_, ok := toSvc[name]
		f, t := asMap(fromSvc[name]), asMap(toSvc[name])
		// An overlay that only adjusts a service cannot start it without an image.
		if !ok || (f["image"] != nil && t["image"] == nil && t["build"] == nil) {
			c.LostServices = append(c.LostServices, name)
			continue
		}
		fromMounts, toMounts := serviceMounts(f), serviceMounts(t)
		for target, src := range fromMounts {
			// Two host paths are configuration files, listed as a setting.
			if n, ok := toMounts[target]; ok && n != src && !(hostPath(src) && hostPath(n)) {
				c.Mounts = append(c.Mounts, name+": "+target)
			}
		}
		var lost []string
		for _, key := range sortedKeys(f) {
			if key != "image" { // ImageDrift reports it
				lost = append(lost, lostSettings(key, f[key], t[key], 1)...)
			}
		}
		if len(lost) > 0 {
			c.Settings = append(c.Settings, ServiceSettings{name, lost})
		}
	}
	for _, name := range sortedKeys(toSvc) {
		if _, ok := fromSvc[name]; !ok {
			profiles, _ := asMap(toSvc[name])["profiles"].([]any)
			c.Added = append(c.Added, AddedService{name, len(profiles) > 0})
		}
	}

	sort.Strings(c.Mounts)

	fromVol, toVol := section(from, "volumes"), section(to, "volumes")
	for _, name := range sortedKeys(fromVol) {
		t, ok := toVol[name]
		if !ok || !reflect.DeepEqual(volumeIdentity(fromVol[name]), volumeIdentity(t)) {
			c.Volumes = append(c.Volumes, name)
		}
	}
	c.ProjectName = !reflect.DeepEqual(from["name"], to["name"])

	images, err := ServiceImages(newCompose)
	if err != nil {
		return c, err
	}
	for _, name := range sortedKeys(toSvc) {
		hidden, ok := images[name]
		if img, _ := asMap(toSvc[name])["image"].(string); ok && img != "" && img != hidden {
			c.OverlayImages = append(c.OverlayImages, ImageChange{Service: name, From: img, To: hidden})
		}
	}
	return c, nil
}

// Err refuses a replacement that would lose a service, a volume or a data
// mount, and says how to keep them.
func (c LocalChanges) Err() error {
	var b strings.Builder
	if len(c.LostServices) > 0 {
		fmt.Fprintf(&b, "\n  services it would drop: %s", strings.Join(c.LostServices, ", "))
	}
	if len(c.Volumes) > 0 {
		fmt.Fprintf(&b, "\n  volumes it would define differently, so services would start on other data: %s", strings.Join(c.Volumes, ", "))
	}
	if len(c.Mounts) > 0 {
		fmt.Fprintf(&b, "\n  mounts it would replace, so services would start on other data: %s", strings.Join(c.Mounts, ", "))
	}
	if c.ProjectName {
		b.WriteString("\n  the project name (top-level `name:`)")
	}
	if b.Len() == 0 {
		return nil
	}
	return fmt.Errorf("the server's docker-compose.yml has local changes that replacing it would lose:%s\n"+
		"Move them to /opt/aiquila/docker-compose.override.yml, which is loaded on top and never overwritten, and try again. See https://github.com/elgorro/aiquila/blob/main/docs/hetzner/advanced.md#local-changes", b.String())
}

// VolumeName is the Docker name a compose file, with its overlays, gives a
// volume, or "" when it sets none.
func VolumeName(compose string, overlays []Overlay, volume string) string {
	doc, err := effective(compose, overlays)
	if err != nil {
		return ""
	}
	name, _ := asMap(section(doc, "volumes")[volume])["name"].(string)
	return name
}

// effective applies the overlays to compose the way Compose merges files:
// mappings merge, lists append, everything else is replaced. It is only
// close enough to compare two files with, not to run them.
func effective(compose string, overlays []Overlay) (map[string]any, error) {
	out := map[string]any{}
	for _, f := range append([]Overlay{{"docker-compose.yml", compose}}, overlays...) {
		var doc yaml.Node
		if err := yaml.Unmarshal([]byte(f.Content), &doc); err != nil {
			return nil, fmt.Errorf("parse %s: %w", f.Name, err)
		}
		if len(doc.Content) == 0 {
			continue
		}
		if err := merge(out, doc.Content[0]); err != nil {
			return nil, fmt.Errorf("parse %s: %w", f.Name, err)
		}
	}
	return out, nil
}

func merge(dst map[string]any, n *yaml.Node) error {
	if n.Kind == yaml.AliasNode {
		n = n.Alias
	}
	if n.Kind != yaml.MappingNode {
		return fmt.Errorf("line %d: expected a mapping", n.Line)
	}
	// `<<` first: the mapping's own keys win over it.
	for i := 0; i+1 < len(n.Content); i += 2 {
		if n.Content[i].Tag != "!!merge" {
			continue
		}
		from := []*yaml.Node{n.Content[i+1]}
		if from[0].Kind == yaml.SequenceNode {
			from = from[0].Content
		}
		for j := len(from) - 1; j >= 0; j-- { // the first one listed wins
			if err := merge(dst, from[j]); err != nil {
				return err
			}
		}
	}
	for i := 0; i+1 < len(n.Content); i += 2 {
		key, val := n.Content[i], n.Content[i+1]
		if key.Tag == "!!merge" {
			continue
		}
		if val.Tag == "!reset" {
			delete(dst, key.Value)
			continue
		}
		old := dst[key.Value]
		if val.Tag == "!override" {
			old = nil
		}
		v, err := value(key.Value, old, val)
		if err != nil {
			return err
		}
		dst[key.Value] = v
	}
	return nil
}

// value is n merged onto old. Scalars become strings, so that `1` and "1"
// compare equal.
func value(key string, old any, n *yaml.Node) (any, error) {
	if n.Kind == yaml.AliasNode {
		n = n.Alias
	}
	switch n.Kind {
	case yaml.MappingNode:
		m := map[string]any{}
		for k, v := range asMap(old) {
			m[k] = v
		}
		return m, merge(m, n)
	case yaml.SequenceNode:
		if key == "environment" || key == "labels" { // the KEY=value form
			m := map[string]any{}
			for k, v := range asMap(old) {
				m[k] = v
			}
			for _, e := range n.Content {
				k, v, _ := strings.Cut(e.Value, "=")
				m[k] = v
			}
			return m, nil
		}
		var l []any
		if o, ok := old.([]any); ok {
			l = append(l, o...)
		}
		for _, e := range n.Content {
			v, err := value("", nil, e)
			if err != nil {
				return nil, err
			}
			if !contains(l, v) {
				l = append(l, v)
			}
		}
		return l, nil
	}
	if n.Tag == "!!null" {
		return old, nil
	}
	return n.Value, nil
}

// lostSettings names what from has and to drops or changes, two levels deep
// ("environment.INFO"). What only to has is not a loss.
func lostSettings(path string, from, to any, depth int) []string {
	if reflect.DeepEqual(from, to) {
		return nil
	}
	if f, ok := from.(map[string]any); ok && depth < 3 {
		t := asMap(to)
		var out []string
		for _, k := range sortedKeys(f) {
			if lost := lostSettings(path+"."+k, f[k], t[k], depth+1); len(lost) > 0 {
				if depth == 2 {
					return []string{path}
				}
				out = append(out, lost...)
			}
		}
		return out
	}
	if f, ok := from.([]any); ok {
		if t, ok := to.([]any); ok {
			for _, e := range f {
				if !contains(t, e) {
					return []string{path}
				}
			}
			return nil
		}
	}
	return []string{path}
}

// volumeIdentity is a volume's definition without what does not decide which
// data it holds.
func volumeIdentity(v any) map[string]any {
	out := map[string]any{}
	for k, e := range asMap(v) {
		if k == "labels" || (k == "driver" && e == "local") || (k == "external" && e == "false") {
			continue
		}
		out[k] = e
	}
	return out
}

func section(doc map[string]any, key string) map[string]any { return asMap(doc[key]) }

func asMap(v any) map[string]any {
	m, _ := v.(map[string]any)
	return m
}

func contains(l []any, v any) bool {
	for _, e := range l {
		if reflect.DeepEqual(e, v) {
			return true
		}
	}
	return false
}

func sortedKeys(m map[string]any) []string {
	out := make([]string, 0, len(m))
	for k := range m {
		out = append(out, k)
	}
	sort.Strings(out)
	return out
}
