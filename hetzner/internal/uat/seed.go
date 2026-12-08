// SPDX-License-Identifier: MIT

// Package uat seeds the long-lived UAT server with a known set of fixtures
// and resets it to that set. Accounts, groups and settings go through occ;
// files, tags, shares, calendars, conversations and Coworkers go through
// Nextcloud's and the AIquila app's own HTTP APIs, so the fixtures take the
// same write paths a user does.
package uat

import (
	"bytes"
	"context"
	"encoding/json"
	"encoding/xml"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"path"
	"sort"
	"strconv"
	"strings"
	"time"
)

// OCC runs occ on the server as the web server user. env is passed to occ
// without appearing on a command line (user:add --password-from-env reads
// OC_PASS from it).
type OCC func(ctx context.Context, env map[string]string, args ...string) (string, error)

// Credentials are the accounts of a UAT server. They live on the server
// (CredentialsPath, mode 600), so every machine that can reach it over SSH
// seeds and tests with the same ones.
type Credentials struct {
	AdminUser     string            `json:"admin_user"`
	AdminPassword string            `json:"admin_password"`
	Users         map[string]string `json:"users"`
	// E2E accounts of the Playwright suite. It creates them itself; the
	// passwords are kept here so they are never the suite's public defaults.
	E2EUser          string `json:"e2e_user"`
	E2EUserPassword  string `json:"e2e_user_password"`
	E2EAdmin         string `json:"e2e_admin"`
	E2EAdminPassword string `json:"e2e_admin_password"`
	// Inference is true when the server was created with a Hetzner Inference
	// token: after seeding, the default provider goes back to it.
	Inference bool `json:"inference"`
}

// CredentialsPath is where the credentials live on the server.
const CredentialsPath = "/opt/aiquila/uat/credentials.json"

// Mock model: the same settings as docker/installation's e2e profile, so the
// Playwright suite runs against either unchanged.
const (
	MockContainer = "aiq-uat-mock"
	MockURL       = "http://" + MockContainer + ":8000"
	MockModel     = "e2e-mock"
	MockReply     = "alpha bravo charlie delta echo foxtrot golf hotel india juliett"
)

// NewCredentials generates passwords for every fixture account.
func NewCredentials(adminUser, adminPassword string, password func() string) *Credentials {
	c := &Credentials{
		AdminUser:        adminUser,
		AdminPassword:    adminPassword,
		Users:            map[string]string{},
		E2EUser:          "e2euser",
		E2EUserPassword:  password(),
		E2EAdmin:         "e2eadmin",
		E2EAdminPassword: password(),
	}
	c.Complete(password)
	return c
}

// Complete adds a password for any fixture account that has none, so a
// credentials file from an older fixture set gains the new accounts.
func (c *Credentials) Complete(password func() string) {
	if c.Users == nil {
		c.Users = map[string]string{}
	}
	for _, u := range Users {
		if c.Users[u.ID] == "" {
			c.Users[u.ID] = password()
		}
	}
}

// Secrets lists every password, for log masking.
func (c *Credentials) Secrets() []string {
	out := []string{c.AdminPassword, c.E2EUserPassword, c.E2EAdminPassword}
	ids := make([]string, 0, len(c.Users))
	for id := range c.Users {
		ids = append(ids, id)
	}
	sort.Strings(ids)
	for _, id := range ids {
		out = append(out, c.Users[id])
	}
	return out
}

// Seeder resets and seeds one server.
type Seeder struct {
	BaseURL string // public Nextcloud URL, e.g. https://nc.example.com
	HTTP    *http.Client
	OCC     OCC
	Creds   *Credentials
	Log     io.Writer
	// Now anchors the calendar; zero means time.Now.
	Now time.Time
	// RateLimitWait is how long to wait after an HTTP 429 before trying again;
	// zero means a minute and a second. The app meters chat messages (30 a
	// minute) and Coworker runs (20 a minute) per user, and the long thread
	// alone sends more than that.
	RateLimitWait time.Duration
	// ClearHome removes a fixture user's home directory if it is left over
	// with no files in it. Background jobs queued for a deleted user (file
	// metadata, the first-run wizard) recreate the empty directory, and
	// user:add then refuses the name. Nil skips it.
	ClearHome func(ctx context.Context, user string) error
}

// rateLimitRetries bounds the retries of one call after HTTP 429.
const rateLimitRetries = 3

func (s *Seeder) logf(format string, args ...any) {
	if s.Log != nil {
		fmt.Fprintf(s.Log, format+"\n", args...)
	}
}

// Reset deletes what the seeder owns: users with the prefix (their files,
// shares, calendars, conversations and Coworkers go with them), groups with
// the prefix, system tags with the prefix, and the E2E accounts.
func (s *Seeder) Reset(ctx context.Context) error {
	s.logf("── Reset")
	out, err := s.OCC(ctx, nil, "user:list", "--output=json", "--limit=10000")
	if err != nil {
		return fmt.Errorf("list users: %w", err)
	}
	users, err := occMap(out)
	if err != nil {
		return fmt.Errorf("parse user:list: %w", err)
	}
	for _, id := range sortedKeys(users) {
		if !strings.HasPrefix(id, Prefix) && id != s.Creds.E2EUser && id != s.Creds.E2EAdmin {
			continue
		}
		if _, err := s.OCC(ctx, nil, "user:delete", id); err != nil {
			return fmt.Errorf("delete user %s: %w", id, err)
		}
		s.logf("  deleted user %s", id)
	}

	out, err = s.OCC(ctx, nil, "group:list", "--output=json", "--limit=10000")
	if err != nil {
		return fmt.Errorf("list groups: %w", err)
	}
	groups, err := occMap(out)
	if err != nil {
		return fmt.Errorf("parse group:list: %w", err)
	}
	for _, g := range sortedKeys(groups) {
		if !strings.HasPrefix(g, Prefix) {
			continue
		}
		if _, err := s.OCC(ctx, nil, "group:delete", g); err != nil {
			return fmt.Errorf("delete group %s: %w", g, err)
		}
		s.logf("  deleted group %s", g)
	}

	tags, err := s.systemTags(ctx)
	if err != nil {
		return err
	}
	for name, id := range tags {
		if !strings.HasPrefix(name, Prefix) {
			continue
		}
		if _, err := s.request(ctx, s.Creds.AdminUser, http.MethodDelete, "/remote.php/dav/systemtags/"+id, nil, nil, http.StatusNoContent, http.StatusNotFound); err != nil {
			return fmt.Errorf("delete tag %s: %w", name, err)
		}
		s.logf("  deleted tag %s", name)
	}
	return nil
}

// ConfigureMock points the app's "local" provider at the mock model. With
// inference false it also makes "local" the default provider; with true the
// default stays Hetzner Inference, which create configured.
func (s *Seeder) ConfigureMock(ctx context.Context, inference bool) error {
	settings := [][2]string{
		{"local_base_url", MockURL},
		{"model_local", MockModel},
		{"local_auth_mode", "none"},
		// The mock is on the Docker network, a private address.
		{"local_allow_local_address", "yes"},
	}
	if inference {
		settings = append(settings, [2]string{"provider", "hetzner"})
	} else {
		settings = append(settings, [2]string{"provider", "local"})
	}
	for _, kv := range settings {
		if _, err := s.OCC(ctx, nil, "config:app:set", "aiquila", kv[0], "--value="+kv[1]); err != nil {
			return fmt.Errorf("set %s: %w", kv[0], err)
		}
	}
	return nil
}

// ClearHomeScript removes "$datadirectory/$1" when it holds no regular file.
// Run it with sh in the Nextcloud container, as the web server user, from
// Nextcloud's directory, with the user id as $1.
const ClearHomeScript = `d="$(php occ config:system:get datadirectory)/$1"
[ -d "$d" ] || exit 0
if [ -n "$(find "$d" -type f -print -quit)" ]; then
  echo "$d holds files; not removing it" >&2
  exit 1
fi
rm -r "$d"`

// Summary counts what Seed created.
type Summary struct {
	Groups, Users, Files, Shares, Tags, Events, Conversations, Messages, Coworkers, Runs int
}

func (s Summary) String() string {
	return fmt.Sprintf("%d groups, %d users, %d files, %d shares, %d tags, %d calendar events, "+
		"%d conversations with %d messages, %d Coworkers with %d runs",
		s.Groups, s.Users, s.Files, s.Shares, s.Tags, s.Events, s.Conversations, s.Messages, s.Coworkers, s.Runs)
}

// Seed creates the fixtures. Run Reset first: Seed expects none of them to
// exist. It checks what it can read back and fails on a mismatch.
func (s *Seeder) Seed(ctx context.Context) (Summary, error) {
	var sum Summary
	steps := []struct {
		name string
		run  func(context.Context, *Summary) error
	}{
		{"Groups and users", s.seedAccounts},
		{"Files", s.seedFiles},
		{"Tags", s.seedTags},
		{"Shares", s.seedShares},
		{"Calendars", s.seedEvents},
		{"Conversations", s.seedConversations},
		{"Coworkers", s.seedCoworkers},
		{"Disabled accounts", s.disableAccounts},
		{"Check", s.check},
	}
	for _, st := range steps {
		s.logf("── %s", st.name)
		if err := st.run(ctx, &sum); err != nil {
			return sum, fmt.Errorf("%s: %w", strings.ToLower(st.name), err)
		}
	}
	return sum, nil
}

func (s *Seeder) seedAccounts(ctx context.Context, sum *Summary) error {
	for _, g := range Groups {
		if _, err := s.OCC(ctx, nil, "group:add", g); err != nil {
			return err
		}
		sum.Groups++
	}
	for _, u := range Users {
		pass := s.Creds.Users[u.ID]
		if pass == "" {
			return fmt.Errorf("no password for %s in the credentials", u.ID)
		}
		if s.ClearHome != nil {
			if err := s.ClearHome(ctx, u.ID); err != nil {
				return fmt.Errorf("clear the leftover home of %s: %w", u.ID, err)
			}
		}
		args := []string{"user:add", "--password-from-env", "--display-name=" + u.Name}
		for _, g := range u.Groups {
			args = append(args, "--group="+g)
		}
		args = append(args, u.ID)
		if _, err := s.OCC(ctx, map[string]string{"OC_PASS": pass}, args...); err != nil {
			return err
		}
		if u.Quota != "" {
			if _, err := s.OCC(ctx, nil, "user:setting", u.ID, "files", "quota", u.Quota); err != nil {
				return err
			}
		}
		if u.Language != "" {
			if _, err := s.OCC(ctx, nil, "user:setting", u.ID, "core", "lang", u.Language); err != nil {
				return err
			}
		}
		sum.Users++
		s.logf("  %s (%s)", u.ID, strings.Join(u.Groups, ", "))
	}
	return nil
}

func (s *Seeder) disableAccounts(ctx context.Context, _ *Summary) error {
	for _, u := range Users {
		if !u.Disabled {
			continue
		}
		if _, err := s.OCC(ctx, nil, "user:disable", u.ID); err != nil {
			return err
		}
		s.logf("  disabled %s", u.ID)
	}
	return nil
}

func (s *Seeder) seedFiles(ctx context.Context, sum *Summary) error {
	made := map[string]bool{}
	var bytesTotal int
	for _, f := range Files() {
		dir := path.Dir(f.Path)
		var parts []string
		for _, seg := range strings.Split(dir, "/") {
			parts = append(parts, seg)
			p := strings.Join(parts, "/")
			if made[f.Owner+"/"+p] {
				continue
			}
			// 405: the folder exists (a skeleton folder of the same name).
			if _, err := s.request(ctx, f.Owner, "MKCOL", davFiles(f.Owner, p), nil, nil, http.StatusCreated, http.StatusMethodNotAllowed); err != nil {
				return err
			}
			made[f.Owner+"/"+p] = true
		}
		if _, err := s.request(ctx, f.Owner, http.MethodPut, davFiles(f.Owner, f.Path), f.Data,
			map[string]string{"Content-Type": "application/octet-stream"}, http.StatusCreated, http.StatusNoContent); err != nil {
			return err
		}
		sum.Files++
		bytesTotal += len(f.Data)
	}
	s.logf("  %d files, %d folders, %.1f MiB", sum.Files, len(made), float64(bytesTotal)/(1<<20))
	return nil
}

func (s *Seeder) seedTags(ctx context.Context, sum *Summary) error {
	ids := map[string]string{}
	for _, t := range Tags {
		body, _ := json.Marshal(map[string]any{"name": t.Name, "userVisible": t.UserVisible, "userAssignable": t.UserAssignable})
		res, err := s.request(ctx, s.Creds.AdminUser, http.MethodPost, "/remote.php/dav/systemtags/", body,
			map[string]string{"Content-Type": "application/json"}, http.StatusCreated)
		if err != nil {
			return err
		}
		loc := res.Header.Get("Content-Location")
		id := path.Base(loc)
		if _, err := strconv.Atoi(id); err != nil {
			return fmt.Errorf("tag %s: no id in Content-Location %q", t.Name, loc)
		}
		ids[t.Name] = id
		sum.Tags++
	}
	for _, a := range TagAssignments {
		fileID, err := s.fileID(ctx, a.Owner, a.Path)
		if err != nil {
			return err
		}
		if _, err := s.request(ctx, a.Owner, http.MethodPut,
			"/remote.php/dav/systemtags-relations/files/"+fileID+"/"+ids[a.Tag], nil, nil, http.StatusCreated, http.StatusConflict); err != nil {
			return err
		}
	}
	s.logf("  %d tags, %d assignments", sum.Tags, len(TagAssignments))
	return nil
}

func (s *Seeder) seedShares(ctx context.Context, sum *Summary) error {
	for _, sh := range Shares {
		form := url.Values{
			"path":        {"/" + sh.Path},
			"shareType":   {strconv.Itoa(sh.Type)},
			"permissions": {strconv.Itoa(sh.Permissions)},
		}
		if sh.With != "" {
			form.Set("shareWith", sh.With)
		}
		if _, err := s.request(ctx, sh.Owner, http.MethodPost, "/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json",
			[]byte(form.Encode()), map[string]string{"Content-Type": "application/x-www-form-urlencoded"}, http.StatusOK); err != nil {
			return err
		}
		sum.Shares++
	}
	s.logf("  %d shares", sum.Shares)
	return nil
}

func (s *Seeder) seedEvents(ctx context.Context, sum *Summary) error {
	now := s.Now
	if now.IsZero() {
		now = time.Now()
	}
	seedDay := now.UTC().Truncate(24 * time.Hour)
	made := map[string]bool{}
	for _, e := range Events {
		cal := "/remote.php/dav/calendars/" + url.PathEscape(e.Owner) + "/" + CalendarName + "/"
		if !made[e.Owner] {
			body := []byte(`<?xml version="1.0" encoding="UTF-8"?>` +
				`<c:mkcalendar xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">` +
				`<d:set><d:prop><d:displayname>UAT</d:displayname></d:prop></d:set></c:mkcalendar>`)
			if _, err := s.request(ctx, e.Owner, "MKCALENDAR", cal, body,
				map[string]string{"Content-Type": "application/xml"}, http.StatusCreated, http.StatusMethodNotAllowed); err != nil {
				return err
			}
			made[e.Owner] = true
		}
		if _, err := s.request(ctx, e.Owner, http.MethodPut, cal+e.UID+".ics", []byte(e.ICS(seedDay)),
			map[string]string{"Content-Type": "text/calendar; charset=utf-8"}, http.StatusCreated, http.StatusNoContent); err != nil {
			return err
		}
		sum.Events++
	}
	s.logf("  %d events in %d calendars", sum.Events, len(made))
	return nil
}

const appAPI = "/index.php/apps/aiquila/api"

func (s *Seeder) seedConversations(ctx context.Context, sum *Summary) error {
	for _, c := range Conversations() {
		var conv struct {
			ID int `json:"id"`
		}
		if err := s.appJSON(ctx, c.Owner, http.MethodPost, "/conversations", map[string]any{"provider": "local"}, &conv); err != nil {
			return err
		}
		for _, p := range c.Prompts {
			var reply json.RawMessage
			if err := s.appJSON(ctx, c.Owner, http.MethodPost, fmt.Sprintf("/conversations/%d/messages", conv.ID), map[string]any{"prompt": p}, &reply); err != nil {
				return err
			}
			if !bytes.Contains(reply, []byte(MockReply)) {
				return fmt.Errorf("conversation %q: the reply is not the mock model's: %.200s", c.Title, reply)
			}
			sum.Messages++
		}
		if err := s.appJSON(ctx, c.Owner, http.MethodPut, fmt.Sprintf("/conversations/%d", conv.ID), map[string]any{"title": c.Title}, nil); err != nil {
			return err
		}
		sum.Conversations++
		s.logf("  %s: %q, %d prompts", c.Owner, c.Title, len(c.Prompts))
	}
	return nil
}

func (s *Seeder) seedCoworkers(ctx context.Context, sum *Summary) error {
	for _, cw := range Coworkers {
		var created struct {
			ID int `json:"id"`
		}
		if err := s.appJSON(ctx, cw.Owner, http.MethodPost, "/coworkers", map[string]any{
			"title":         cw.Title,
			"task_type":     "agent:run",
			"provider":      "local",
			"custom_prompt": cw.Prompt,
			"cron_schedule": cw.Schedule,
			"output_type":   "none",
			"is_active":     true,
			"options":       map[string]any{"tools": []any{}},
		}, &created); err != nil {
			return err
		}
		for i := 0; i < cw.Runs; i++ {
			var run struct {
				Status string `json:"status"`
			}
			if err := s.appJSON(ctx, cw.Owner, http.MethodPost, fmt.Sprintf("/coworkers/%d/run", created.ID), nil, &run); err != nil {
				return err
			}
			switch run.Status {
			case "success", "completed", "done", "pending", "running":
			default:
				return fmt.Errorf("coworker %q: run ended %q", cw.Title, run.Status)
			}
			sum.Runs++
		}
		if cw.Paused {
			if err := s.appJSON(ctx, cw.Owner, http.MethodPost, fmt.Sprintf("/coworkers/%d/pause", created.ID), nil, nil); err != nil {
				return err
			}
		}
		if cw.Inactive {
			if err := s.appJSON(ctx, cw.Owner, http.MethodPost, fmt.Sprintf("/coworkers/%d/disable", created.ID), nil, nil); err != nil {
				return err
			}
		}
		sum.Coworkers++
		s.logf("  %s: %q, %d runs", cw.Owner, cw.Title, cw.Runs)
	}
	return nil
}

// check reads back per-user counts from the app, so a seed that silently
// wrote less fails here.
func (s *Seeder) check(ctx context.Context, _ *Summary) error {
	want := map[string][2]int{}
	for _, c := range Conversations() {
		w := want[c.Owner]
		w[0]++
		want[c.Owner] = w
	}
	for _, cw := range Coworkers {
		w := want[cw.Owner]
		w[1]++
		want[cw.Owner] = w
	}
	for _, owner := range sortedKeys(want) {
		var convs, cws []json.RawMessage
		if err := s.appJSON(ctx, owner, http.MethodGet, "/conversations", nil, &convs); err != nil {
			return err
		}
		if err := s.appJSON(ctx, owner, http.MethodGet, "/coworkers", nil, &cws); err != nil {
			return err
		}
		if len(convs) != want[owner][0] || len(cws) != want[owner][1] {
			return fmt.Errorf("%s has %d conversations and %d Coworkers, want %d and %d",
				owner, len(convs), len(cws), want[owner][0], want[owner][1])
		}
	}
	s.logf("  counts match")
	return nil
}

// ── HTTP ──────────────────────────────────────────────────────────────────────

// HTTPError is a response with a status the caller did not expect.
type HTTPError struct {
	Method, Path string
	Status       int
	Body         string
}

func (e *HTTPError) Error() string {
	return fmt.Sprintf("%s %s: HTTP %d %.300s", e.Method, e.Path, e.Status, strings.TrimSpace(e.Body))
}

type response struct {
	Header http.Header
	Body   []byte
}

func (s *Seeder) password(user string) string {
	if user == s.Creds.AdminUser {
		return s.Creds.AdminPassword
	}
	return s.Creds.Users[user]
}

// request sends one call as user and fails unless the status is one of want.
// A rate-limited call (HTTP 429) is sent again after RateLimitWait.
func (s *Seeder) request(ctx context.Context, user, method, p string, body []byte, header map[string]string, want ...int) (*response, error) {
	for attempt := 0; ; attempt++ {
		res, err := s.send(ctx, user, method, p, body, header, want...)
		var he *HTTPError
		if attempt >= rateLimitRetries || !errors.As(err, &he) || he.Status != http.StatusTooManyRequests {
			return res, err
		}
		wait := s.RateLimitWait
		if wait == 0 {
			wait = 61 * time.Second
		}
		s.logf("  rate limited on %s %s; waiting %s", method, p, wait)
		select {
		case <-ctx.Done():
			return nil, ctx.Err()
		case <-time.After(wait):
		}
	}
}

func (s *Seeder) send(ctx context.Context, user, method, p string, body []byte, header map[string]string, want ...int) (*response, error) {
	var rd io.Reader
	if body != nil {
		rd = bytes.NewReader(body)
	}
	req, err := http.NewRequestWithContext(ctx, method, strings.TrimRight(s.BaseURL, "/")+p, rd)
	if err != nil {
		return nil, err
	}
	req.SetBasicAuth(user, s.password(user))
	// Basic auth plus this header passes Nextcloud's CSRF check.
	req.Header.Set("OCS-APIRequest", "true")
	for k, v := range header {
		req.Header.Set(k, v)
	}
	client := s.HTTP
	if client == nil {
		client = http.DefaultClient
	}
	res, err := client.Do(req)
	if err != nil {
		return nil, fmt.Errorf("%s %s: %w", method, p, err)
	}
	defer res.Body.Close()
	data, err := io.ReadAll(res.Body)
	if err != nil {
		return nil, fmt.Errorf("%s %s: read body: %w", method, p, err)
	}
	for _, w := range want {
		if res.StatusCode == w {
			return &response{Header: res.Header, Body: data}, nil
		}
	}
	return nil, &HTTPError{Method: method, Path: p, Status: res.StatusCode, Body: string(data)}
}

// appJSON calls the AIquila app's API and decodes the JSON answer into out.
func (s *Seeder) appJSON(ctx context.Context, user, method, p string, in, out any) error {
	var body []byte
	header := map[string]string{"Accept": "application/json"}
	if in != nil {
		var err error
		if body, err = json.Marshal(in); err != nil {
			return err
		}
		header["Content-Type"] = "application/json"
	}
	res, err := s.request(ctx, user, method, appAPI+p, body, header, http.StatusOK, http.StatusCreated)
	if err != nil {
		return err
	}
	if out == nil {
		return nil
	}
	if err := json.Unmarshal(res.Body, out); err != nil {
		return fmt.Errorf("%s %s: decode: %w", method, p, err)
	}
	return nil
}

func davFiles(user, p string) string {
	segs := strings.Split(p, "/")
	for i, seg := range segs {
		segs[i] = url.PathEscape(seg)
	}
	return "/remote.php/dav/files/" + url.PathEscape(user) + "/" + strings.Join(segs, "/")
}

// multistatus is the part of a WebDAV PROPFIND answer the seeder reads.
type multistatus struct {
	Responses []struct {
		Href     string `xml:"DAV: href"`
		Propstat []struct {
			Prop struct {
				FileID      string `xml:"http://owncloud.org/ns fileid"`
				ID          string `xml:"http://owncloud.org/ns id"`
				DisplayName string `xml:"http://owncloud.org/ns display-name"`
			} `xml:"DAV: prop"`
			Status string `xml:"DAV: status"`
		} `xml:"DAV: propstat"`
	} `xml:"DAV: response"`
}

func (s *Seeder) propfind(ctx context.Context, user, p, depth, props string) (*multistatus, error) {
	body := []byte(`<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop>` + props + `</d:prop></d:propfind>`)
	res, err := s.request(ctx, user, "PROPFIND", p, body,
		map[string]string{"Depth": depth, "Content-Type": "application/xml"}, http.StatusMultiStatus)
	if err != nil {
		return nil, err
	}
	var ms multistatus
	if err := xml.Unmarshal(res.Body, &ms); err != nil {
		return nil, fmt.Errorf("PROPFIND %s: %w", p, err)
	}
	return &ms, nil
}

func (s *Seeder) fileID(ctx context.Context, user, p string) (string, error) {
	ms, err := s.propfind(ctx, user, davFiles(user, p), "0", "<oc:fileid/>")
	if err != nil {
		return "", err
	}
	for _, r := range ms.Responses {
		for _, ps := range r.Propstat {
			if ps.Prop.FileID != "" {
				return ps.Prop.FileID, nil
			}
		}
	}
	return "", fmt.Errorf("no file id for %s/%s", user, p)
}

// systemTags maps every system tag's name to its id.
func (s *Seeder) systemTags(ctx context.Context) (map[string]string, error) {
	ms, err := s.propfind(ctx, s.Creds.AdminUser, "/remote.php/dav/systemtags/", "1", "<oc:id/><oc:display-name/>")
	if err != nil {
		var he *HTTPError
		if errors.As(err, &he) && he.Status == http.StatusNotFound {
			return map[string]string{}, nil
		}
		return nil, fmt.Errorf("list tags: %w", err)
	}
	tags := map[string]string{}
	for _, r := range ms.Responses {
		for _, ps := range r.Propstat {
			if ps.Prop.ID != "" && ps.Prop.DisplayName != "" {
				tags[ps.Prop.DisplayName] = ps.Prop.ID
			}
		}
	}
	return tags, nil
}

// occMap decodes the JSON object occ prints for user:list and group:list.
// Anything before it (a deprecation notice) is skipped, and an empty list,
// which PHP encodes as [], is an empty map.
func occMap(out string) (map[string]any, error) {
	if i := strings.IndexAny(out, "{["); i >= 0 {
		out = out[i:]
	}
	if strings.TrimSpace(out) == "[]" {
		return map[string]any{}, nil
	}
	var m map[string]any
	if err := json.Unmarshal([]byte(out), &m); err != nil {
		return nil, err
	}
	return m, nil
}

func sortedKeys[V any](m map[string]V) []string {
	keys := make([]string, 0, len(m))
	for k := range m {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	return keys
}
