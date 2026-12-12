// SPDX-License-Identifier: MIT

package uat

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"net/url"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"
)

// fakeNC is a Nextcloud that answers the calls the seeder makes and keeps
// enough state to read them back.
type fakeNC struct {
	t     *testing.T
	creds *Credentials

	mu            sync.Mutex
	users         map[string]bool // id → exists
	groups        map[string]bool
	tags          map[string]string // id → name
	nextID        int
	files         map[string][]byte // owner/path
	dirs          map[string]bool
	shares        []url.Values
	events        map[string]string
	conversations map[string]int // owner → count
	coworkers     map[string]int
	runs          int
	occ           [][]string
	occEnv        []map[string]string
	authFailures  int
}

func newFakeNC(t *testing.T) (*fakeNC, *Seeder) {
	t.Helper()
	n := 0
	creds := NewCredentials("admin", "admin-pass", func() string { n++; return fmt.Sprintf("pw%02d", n) })
	f := &fakeNC{
		t: t, creds: creds,
		users:         map[string]bool{"admin": true, "keep-me": true, "uat-stale": true, "e2euser": true},
		groups:        map[string]bool{"admin": true, "uat-old": true, "staff": true},
		tags:          map[string]string{"1": "uat-urgent", "2": "keep"},
		nextID:        100,
		files:         map[string][]byte{},
		dirs:          map[string]bool{},
		events:        map[string]string{},
		conversations: map[string]int{},
		coworkers:     map[string]int{},
	}
	srv := httptest.NewServer(http.HandlerFunc(f.serve))
	t.Cleanup(srv.Close)
	return f, &Seeder{
		BaseURL: srv.URL,
		HTTP:    srv.Client(),
		OCC:     f.runOCC,
		Creds:   creds,
		Now:     time.Date(2026, 12, 8, 13, 0, 0, 0, time.UTC),
	}
}

func (f *fakeNC) runOCC(_ context.Context, env map[string]string, args ...string) (string, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.occ = append(f.occ, args)
	f.occEnv = append(f.occEnv, env)
	switch args[0] {
	case "user:list":
		m := map[string]string{}
		for u := range f.users {
			m[u] = u
		}
		b, _ := json.Marshal(m)
		return "Deprecated: something\n" + string(b), nil
	case "group:list":
		if len(f.groups) == 0 {
			return "[]", nil
		}
		m := map[string][]string{}
		for g := range f.groups {
			m[g] = nil
		}
		b, _ := json.Marshal(m)
		return string(b), nil
	case "user:delete":
		delete(f.users, args[1])
	case "group:delete":
		delete(f.groups, args[1])
	case "group:add":
		f.groups[args[1]] = true
	case "user:add":
		id := args[len(args)-1]
		if env["OC_PASS"] != f.creds.Users[id] {
			return "", fmt.Errorf("user:add %s without its password", id)
		}
		f.users[id] = true
	}
	return "", nil
}

func (f *fakeNC) serve(w http.ResponseWriter, r *http.Request) {
	f.mu.Lock()
	defer f.mu.Unlock()
	user, pass, ok := r.BasicAuth()
	want := f.creds.Users[user]
	if user == f.creds.AdminUser {
		want = f.creds.AdminPassword
	}
	if !ok || pass == "" || pass != want || !f.users[user] {
		f.authFailures++
		http.Error(w, "unauthorized", http.StatusUnauthorized)
		return
	}
	if r.Header.Get("OCS-APIRequest") != "true" {
		http.Error(w, "CSRF check failed", http.StatusPreconditionFailed)
		return
	}
	body, _ := io.ReadAll(r.Body)
	p := r.URL.Path
	switch {
	case r.Method == "PROPFIND" && p == "/remote.php/dav/systemtags/":
		var b strings.Builder
		b.WriteString(`<?xml version="1.0"?><d:multistatus xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">`)
		b.WriteString(`<d:response><d:href>/remote.php/dav/systemtags/</d:href><d:propstat><d:prop/><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>`)
		for id, name := range f.tags {
			fmt.Fprintf(&b, `<d:response><d:href>/remote.php/dav/systemtags/%s</d:href><d:propstat><d:prop><oc:id>%s</oc:id><oc:display-name>%s</oc:display-name></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>`, id, id, name)
		}
		b.WriteString(`</d:multistatus>`)
		w.WriteHeader(http.StatusMultiStatus)
		_, _ = io.WriteString(w, b.String())
	case r.Method == http.MethodDelete && strings.HasPrefix(p, "/remote.php/dav/systemtags/"):
		delete(f.tags, strings.TrimPrefix(p, "/remote.php/dav/systemtags/"))
		w.WriteHeader(http.StatusNoContent)
	case r.Method == http.MethodPost && p == "/remote.php/dav/systemtags/":
		var t struct{ Name string }
		_ = json.Unmarshal(body, &t)
		f.nextID++
		id := fmt.Sprint(f.nextID)
		f.tags[id] = t.Name
		w.Header().Set("Content-Location", "/remote.php/dav/systemtags/"+id)
		w.WriteHeader(http.StatusCreated)
	case r.Method == "MKCOL":
		parent := p[:strings.LastIndex(p, "/")]
		if strings.Count(parent, "/") > 4 && !f.dirs[parent] {
			http.Error(w, "parent missing: "+parent, http.StatusConflict)
			return
		}
		f.dirs[p] = true
		w.WriteHeader(http.StatusCreated)
	case r.Method == http.MethodPut && strings.HasPrefix(p, "/remote.php/dav/files/"):
		if !f.dirs[p[:strings.LastIndex(p, "/")]] {
			http.Error(w, "parent missing", http.StatusConflict)
			return
		}
		f.files[p] = body
		w.WriteHeader(http.StatusCreated)
	case r.Method == "PROPFIND" && strings.HasPrefix(p, "/remote.php/dav/files/"):
		if _, ok := f.files[p]; !ok {
			http.NotFound(w, r)
			return
		}
		w.WriteHeader(http.StatusMultiStatus)
		fmt.Fprintf(w, `<?xml version="1.0"?><d:multistatus xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:response><d:href>%s</d:href><d:propstat><d:prop><oc:fileid>%d</oc:fileid></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response></d:multistatus>`, p, len(p))
	case r.Method == http.MethodPut && strings.HasPrefix(p, "/remote.php/dav/systemtags-relations/files/"):
		w.WriteHeader(http.StatusCreated)
	case r.Method == http.MethodPost && p == "/ocs/v2.php/apps/files_sharing/api/v1/shares":
		form, _ := url.ParseQuery(string(body))
		form.Set("owner", user)
		f.shares = append(f.shares, form)
		_, _ = io.WriteString(w, `{"ocs":{"meta":{"status":"ok"},"data":{}}}`)
	case r.Method == "MKCALENDAR":
		w.WriteHeader(http.StatusCreated)
	case r.Method == http.MethodPut && strings.HasPrefix(p, "/remote.php/dav/calendars/"):
		f.events[p] = string(body)
		w.WriteHeader(http.StatusCreated)
	case strings.HasPrefix(p, appAPI):
		f.app(w, r, user, strings.TrimPrefix(p, appAPI), body)
	default:
		http.Error(w, "unexpected "+r.Method+" "+p, http.StatusTeapot)
	}
}

func (f *fakeNC) app(w http.ResponseWriter, r *http.Request, user, p string, body []byte) {
	switch {
	case r.Method == http.MethodPost && p == "/conversations":
		f.conversations[user]++
		_, _ = io.WriteString(w, `{"id":7}`)
	case r.Method == http.MethodPost && strings.HasSuffix(p, "/messages"):
		_, _ = io.WriteString(w, `{"content":"`+MockReply+`"}`)
	case r.Method == http.MethodPut && strings.HasPrefix(p, "/conversations/"):
		_, _ = io.WriteString(w, `{}`)
	case r.Method == http.MethodPost && p == "/coworkers":
		var cw map[string]any
		_ = json.Unmarshal(body, &cw)
		if cw["provider"] != "local" {
			http.Error(w, `{"error":"provider"}`, http.StatusBadRequest)
			return
		}
		f.coworkers[user]++
		_, _ = io.WriteString(w, `{"id":9}`)
	case r.Method == http.MethodPost && strings.HasSuffix(p, "/run"):
		f.runs++
		_, _ = io.WriteString(w, `{"status":"success"}`)
	case r.Method == http.MethodPost && (strings.HasSuffix(p, "/pause") || strings.HasSuffix(p, "/disable")):
		_, _ = io.WriteString(w, `{}`)
	case r.Method == http.MethodGet && p == "/conversations":
		_, _ = io.WriteString(w, "["+strings.TrimSuffix(strings.Repeat(`{},`, f.conversations[user]), ",")+"]")
	case r.Method == http.MethodGet && p == "/coworkers":
		_, _ = io.WriteString(w, "["+strings.TrimSuffix(strings.Repeat(`{},`, f.coworkers[user]), ",")+"]")
	default:
		http.Error(w, "unexpected app call "+r.Method+" "+p, http.StatusTeapot)
	}
}

func TestResetDeletesOnlyWhatTheSeederOwns(t *testing.T) {
	f, s := newFakeNC(t)
	if err := s.Reset(context.Background()); err != nil {
		t.Fatal(err)
	}
	for _, u := range []string{"uat-stale", "e2euser"} {
		if f.users[u] {
			t.Errorf("user %s survived the reset", u)
		}
	}
	for _, u := range []string{"admin", "keep-me"} {
		if !f.users[u] {
			t.Errorf("user %s was deleted", u)
		}
	}
	if f.groups["uat-old"] || !f.groups["staff"] || !f.groups["admin"] {
		t.Errorf("groups after reset: %v", f.groups)
	}
	if _, ok := f.tags["1"]; ok {
		t.Error("tag uat-urgent survived the reset")
	}
	if f.tags["2"] != "keep" {
		t.Error("tag keep was deleted")
	}
}

func TestSeedCreatesTheFixtures(t *testing.T) {
	f, s := newFakeNC(t)
	var cleared []string
	s.ClearHome = func(_ context.Context, user string) error { cleared = append(cleared, user); return nil }
	ctx := context.Background()
	if err := s.Reset(ctx); err != nil {
		t.Fatal(err)
	}
	sum, err := s.Seed(ctx)
	if err != nil {
		t.Fatal(err)
	}
	want := Summary{
		Groups: len(Groups), Users: len(Users), Files: len(Files()), Shares: len(Shares),
		Tags: len(Tags), Events: len(Events), Conversations: len(Conversations()), Coworkers: len(Coworkers),
	}
	for _, c := range Conversations() {
		want.Messages += len(c.Prompts)
	}
	for _, cw := range Coworkers {
		want.Runs += cw.Runs
	}
	if sum != want {
		t.Errorf("summary = %+v\nwant      %+v", sum, want)
	}
	if f.runs != want.Runs {
		t.Errorf("server saw %d runs, want %d", f.runs, want.Runs)
	}
	if f.authFailures != 0 {
		t.Errorf("%d calls failed authentication", f.authFailures)
	}
	if len(f.files) != len(Files()) {
		t.Errorf("server has %d files, want %d", len(f.files), len(Files()))
	}
	// Non-ASCII and spaces reach WebDAV as one escaped segment each.
	if _, ok := f.files["/remote.php/dav/files/uat-alice/UAT/Documents/Übersicht – Q4.md"]; !ok {
		t.Error("the file with a non-ASCII name is missing")
	}
	// Passwords travel through the environment, never as an argument.
	for i, args := range f.occ {
		for _, a := range args {
			for _, secret := range s.Creds.Secrets() {
				if a == secret || strings.Contains(a, "="+secret) {
					t.Errorf("occ %v carries a password", f.occ[i])
				}
			}
		}
	}
	if len(cleared) != len(Users) || cleared[0] != "uat-alice" {
		t.Errorf("ClearHome ran for %v", cleared)
	}
	if !slices.ContainsFunc(f.occ, func(a []string) bool { return slices.Equal(a, []string{"user:disable", "uat-dave"}) }) {
		t.Error("uat-dave was not disabled")
	}
	ics := f.events["/remote.php/dav/calendars/uat-alice/uat/uat-standup.ics"]
	if !strings.Contains(ics, "DTSTART:20261208T090000Z") || !strings.Contains(ics, "RRULE:FREQ=WEEKLY") {
		t.Errorf("standup event:\n%s", ics)
	}
}

func TestSeedFailsWhenTheModelIsNotTheMock(t *testing.T) {
	_, s := newFakeNC(t)
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if strings.HasSuffix(r.URL.Path, "/messages") {
			_, _ = io.WriteString(w, `{"content":"a real model"}`)
			return
		}
		_, _ = io.WriteString(w, `{"id":1}`)
	}))
	t.Cleanup(srv.Close)
	s.BaseURL = srv.URL
	err := s.seedConversations(context.Background(), &Summary{})
	if err == nil || !strings.Contains(err.Error(), "not the mock model") {
		t.Fatalf("err = %v", err)
	}
}

func TestSeedReportsAnUnexpectedStatus(t *testing.T) {
	_, s := newFakeNC(t)
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		http.Error(w, "quota exceeded", http.StatusInsufficientStorage)
	}))
	t.Cleanup(srv.Close)
	s.BaseURL = srv.URL
	err := s.seedFiles(context.Background(), &Summary{})
	if err == nil || !strings.Contains(err.Error(), "HTTP 507") || !strings.Contains(err.Error(), "quota exceeded") {
		t.Fatalf("err = %v", err)
	}
}

func TestCredentialsCompleteAddsNewAccountsOnly(t *testing.T) {
	c := &Credentials{Users: map[string]string{"uat-alice": "kept"}}
	c.Complete(func() string { return "new" })
	if c.Users["uat-alice"] != "kept" {
		t.Error("an existing password changed")
	}
	if c.Users["uat-bob"] != "new" {
		t.Error("a missing account got no password")
	}
}

func TestOCCMapAcceptsAnEmptyList(t *testing.T) {
	m, err := occMap("[]\n")
	if err != nil || len(m) != 0 {
		t.Fatalf("occMap([]) = %v, %v", m, err)
	}
}

func TestPseudoRandomIsStable(t *testing.T) {
	a, b := pseudoRandom(1000), pseudoRandom(1000)
	if string(a) != string(b) || len(a) != 1000 {
		t.Fatal("pseudoRandom is not deterministic")
	}
}

func TestRequestWaitsOutTheRateLimit(t *testing.T) {
	_, s := newFakeNC(t)
	calls := 0
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		calls++
		if calls <= 2 {
			http.Error(w, "", http.StatusTooManyRequests)
			return
		}
		_, _ = io.WriteString(w, `{"id":3}`)
	}))
	t.Cleanup(srv.Close)
	s.BaseURL, s.RateLimitWait = srv.URL, time.Millisecond
	var out struct{ ID int }
	if err := s.appJSON(context.Background(), "uat-alice", http.MethodPost, "/conversations", map[string]any{}, &out); err != nil {
		t.Fatal(err)
	}
	if calls != 3 || out.ID != 3 {
		t.Fatalf("calls = %d, id = %d", calls, out.ID)
	}
}

func TestRequestGivesUpAfterTheRetries(t *testing.T) {
	_, s := newFakeNC(t)
	calls := 0
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		calls++
		http.Error(w, "slow down", http.StatusTooManyRequests)
	}))
	t.Cleanup(srv.Close)
	s.BaseURL, s.RateLimitWait = srv.URL, time.Millisecond
	err := s.appJSON(context.Background(), "uat-alice", http.MethodGet, "/conversations", nil, nil)
	if err == nil || !strings.Contains(err.Error(), "HTTP 429") || calls != rateLimitRetries+1 {
		t.Fatalf("err = %v after %d calls", err, calls)
	}
}
