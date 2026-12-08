// SPDX-License-Identifier: MIT

package uat

import (
	"bytes"
	"encoding/binary"
	"fmt"
	"hash/fnv"
	"image"
	"image/color"
	"image/png"
	"strings"
	"time"
)

// Prefix marks everything the seeder owns: users, groups and system tags.
// Reset deletes exactly what carries it, so hand-made data survives a reseed.
const Prefix = "uat-"

// The fixture set. It is fixed, so two seeds of the same server look the same
// apart from IDs and timestamps; only calendar dates move with the seed time.

// User is a Nextcloud account the seeder creates.
type User struct {
	ID       string
	Name     string
	Groups   []string
	Quota    string // "" keeps the default
	Language string // "" keeps the default
	// Disabled accounts are disabled after their data is seeded, so their
	// shares and files exist but they cannot sign in.
	Disabled bool
}

// Groups the seeder creates, before the users.
var Groups = []string{"uat-staff", "uat-managers", "uat-readonly"}

// Users the seeder creates, in this order.
var Users = []User{
	{ID: "uat-alice", Name: "Alice Archer", Groups: []string{"uat-staff", "uat-managers"}, Quota: "5 GB"},
	{ID: "uat-bob", Name: "Bob Baker", Groups: []string{"uat-staff"}},
	{ID: "uat-carol", Name: "Carol Chen", Groups: []string{"uat-staff"}, Language: "de"},
	{ID: "uat-dave", Name: "Dave Diaz", Groups: []string{"uat-readonly"}, Disabled: true},
	// No group and a small quota: the edge cases of sharing and storage.
	{ID: "uat-erin", Name: "Erin Evans", Quota: "100 MB"},
}

// File is a file the seeder uploads through WebDAV. Parent folders are
// created as needed.
type File struct {
	Owner string
	Path  string // below the owner's root, without a leading slash
	Data  []byte
}

// Files returns the folder tree: varied types and sizes, names with spaces
// and non-ASCII letters, a folder deep enough to nest and one long enough to
// page through.
func Files() []File {
	var files []File
	add := func(owner, path string, data []byte) {
		files = append(files, File{Owner: owner, Path: path, Data: data})
	}
	for _, owner := range []string{"uat-alice", "uat-bob"} {
		add(owner, "UAT/Documents/Readme.md", []byte("# UAT workspace\n\nSeeded by `aiquila-hetzner uat`. Reseeding resets this folder.\n"))
		add(owner, "UAT/Documents/notes.txt", []byte(strings.Repeat("A plain text note, one line of many.\n", 40)))
		add(owner, "UAT/Documents/budget.csv", budgetCSV())
		add(owner, "UAT/Documents/data.json", []byte(`{"project":"alpha","milestones":[{"name":"design","done":true},{"name":"build","done":false}]}`+"\n"))
		add(owner, "UAT/Documents/diagram.svg", []byte(`<svg xmlns="http://www.w3.org/2000/svg" width="120" height="60"><rect width="120" height="60" fill="#0082c9"/><text x="10" y="35" fill="#fff">AIquila</text></svg>`+"\n"))
		add(owner, "UAT/Documents/logo.png", pngImage(64, 64))
		add(owner, "UAT/Documents/Übersicht – Q4.md", []byte("# Übersicht Q4\n\nUmlaute, Gedankenstrich und Leerzeichen im Namen.\n"))
		add(owner, "UAT/Documents/with space.txt", []byte("A file name with a space.\n"))
		add(owner, "UAT/Projects/Alpha/2026/spec.md", []byte("# Alpha spec\n\n- Goal: ship\n- Owner: Alice\n"))
		add(owner, "UAT/Projects/Alpha/2026/plan.md", []byte("# Alpha plan\n\n1. Design\n2. Build\n3. Review\n"))
		add(owner, "UAT/Projects/Beta/brief.md", []byte("# Beta brief\n\nA second project, shared for editing.\n"))
	}
	// Pagination: more entries than one listing page holds.
	for i := 1; i <= 120; i++ {
		add("uat-alice", fmt.Sprintf("UAT/Archive/2025/entry-%03d.txt", i), []byte(fmt.Sprintf("Archive entry %d\n", i)))
	}
	// Size: one file above a few chunk boundaries.
	add("uat-alice", "UAT/Large/blob-6MiB.bin", pseudoRandom(6<<20))
	add("uat-carol", "UAT/Dokumente/Bericht.md", []byte("# Bericht\n\nEin deutschsprachiges Konto.\n"))
	add("uat-dave", "UAT/Readonly/handbook.md", []byte("# Handbook\n\nOwned by a disabled account.\n"))
	add("uat-erin", "UAT/Small/quota.txt", []byte("Erin has a 100 MB quota and no group.\n"))
	return files
}

func budgetCSV() []byte {
	var b strings.Builder
	b.WriteString("month,category,amount,currency\n")
	cats := []string{"travel", "hardware", "software", "training"}
	for m := 1; m <= 12; m++ {
		for i, c := range cats {
			fmt.Fprintf(&b, "2026-%02d,%s,%d.%02d,EUR\n", m, c, 100+m*17+i*31, (m*7+i)%100)
		}
	}
	return []byte(b.String())
}

func pngImage(w, h int) []byte {
	img := image.NewRGBA(image.Rect(0, 0, w, h))
	for y := 0; y < h; y++ {
		for x := 0; x < w; x++ {
			img.Set(x, y, color.RGBA{R: uint8(x * 4), G: uint8(y * 4), B: 0xc9, A: 0xff})
		}
	}
	var buf bytes.Buffer
	_ = png.Encode(&buf, img)
	return buf.Bytes()
}

// pseudoRandom returns n bytes that do not compress, the same on every seed.
func pseudoRandom(n int) []byte {
	out := make([]byte, 0, n+8)
	h := fnv.New64a()
	var block [8]byte
	for i := uint64(0); len(out) < n; i++ {
		binary.LittleEndian.PutUint64(block[:], i)
		h.Write(block[:])
		out = binary.LittleEndian.AppendUint64(out, h.Sum64())
	}
	return out[:n]
}

// Share types and permissions of the OCS Share API.
const (
	ShareUser  = 0
	ShareGroup = 1
	ShareLink  = 3

	PermRead = 1
	PermEdit = 15 // read, update, create, delete
	PermAll  = 31 // edit plus reshare
)

// Share is a share the owner creates through the OCS Share API.
type Share struct {
	Owner       string
	Path        string
	Type        int
	With        string // user or group; "" for a link
	Permissions int
}

// Shares cover a user, a group and a public link, read-only and editable.
var Shares = []Share{
	{Owner: "uat-alice", Path: "UAT/Projects/Alpha", Type: ShareGroup, With: "uat-staff", Permissions: PermAll},
	{Owner: "uat-alice", Path: "UAT/Documents/budget.csv", Type: ShareUser, With: "uat-bob", Permissions: PermRead},
	{Owner: "uat-alice", Path: "UAT/Documents/Readme.md", Type: ShareLink, Permissions: PermRead},
	{Owner: "uat-bob", Path: "UAT/Projects/Beta", Type: ShareUser, With: "uat-carol", Permissions: PermEdit},
	{Owner: "uat-dave", Path: "UAT/Readonly", Type: ShareGroup, With: "uat-staff", Permissions: PermRead},
}

// Tag is a collaborative (system) tag.
type Tag struct {
	Name           string
	UserVisible    bool
	UserAssignable bool
}

// Tags: two anyone can assign, one only admins can.
var Tags = []Tag{
	{Name: "uat-urgent", UserVisible: true, UserAssignable: true},
	{Name: "uat-review", UserVisible: true, UserAssignable: true},
	{Name: "uat-restricted", UserVisible: true, UserAssignable: false},
}

// TagAssignment puts a tag on one of the owner's files.
type TagAssignment struct {
	Owner, Path, Tag string
}

// TagAssignments are made by the file's owner, so only assignable tags.
var TagAssignments = []TagAssignment{
	{Owner: "uat-alice", Path: "UAT/Documents/budget.csv", Tag: "uat-urgent"},
	{Owner: "uat-alice", Path: "UAT/Projects/Alpha/2026/spec.md", Tag: "uat-review"},
	{Owner: "uat-alice", Path: "UAT/Projects/Alpha/2026/plan.md", Tag: "uat-review"},
	{Owner: "uat-bob", Path: "UAT/Projects/Beta/brief.md", Tag: "uat-urgent"},
}

// CalendarName is the calendar the seeder creates for each event owner.
const CalendarName = "uat"

// Event is a calendar entry. Times are relative to the seed, so the
// calendar always has past, current and upcoming entries.
type Event struct {
	Owner   string
	UID     string
	Summary string
	Start   time.Duration // from the start of the seed day, UTC
	Length  time.Duration
	AllDay  bool
	RRule   string
}

const day = 24 * time.Hour

// Events per owner: a recurring series, an all-day entry, past and upcoming
// meetings and a multi-day one.
var Events = []Event{
	{Owner: "uat-alice", UID: "uat-standup", Summary: "Team standup", Start: 9 * time.Hour, Length: 15 * time.Minute, RRule: "FREQ=WEEKLY;BYDAY=MO,WE,FR"},
	{Owner: "uat-alice", UID: "uat-review", Summary: "Quarterly review", Start: 3*day + 14*time.Hour, Length: 2 * time.Hour},
	{Owner: "uat-alice", UID: "uat-retro", Summary: "Retrospective (past)", Start: -20*day + 15*time.Hour, Length: time.Hour},
	{Owner: "uat-alice", UID: "uat-offsite", Summary: "Offsite", Start: 14 * day, Length: 3 * day, AllDay: true},
	{Owner: "uat-bob", UID: "uat-1on1", Summary: "1:1 with Alice", Start: 1*day + 10*time.Hour, Length: 30 * time.Minute, RRule: "FREQ=WEEKLY;COUNT=12"},
	{Owner: "uat-bob", UID: "uat-holiday", Summary: "Holiday", Start: 7 * day, Length: day, AllDay: true},
}

// ICS renders the event as an iCalendar object, anchored at the given day.
func (e Event) ICS(seedDay time.Time) string {
	start := seedDay.Add(e.Start)
	end := start.Add(e.Length)
	var b strings.Builder
	b.WriteString("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//AIquila//UAT seed//EN\r\nBEGIN:VEVENT\r\n")
	fmt.Fprintf(&b, "UID:%s\r\n", e.UID)
	fmt.Fprintf(&b, "DTSTAMP:%s\r\n", seedDay.Format("20060102T150405Z"))
	if e.AllDay {
		fmt.Fprintf(&b, "DTSTART;VALUE=DATE:%s\r\nDTEND;VALUE=DATE:%s\r\n", start.Format("20060102"), end.Format("20060102"))
	} else {
		fmt.Fprintf(&b, "DTSTART:%s\r\nDTEND:%s\r\n", start.Format("20060102T150405Z"), end.Format("20060102T150405Z"))
	}
	if e.RRule != "" {
		fmt.Fprintf(&b, "RRULE:%s\r\n", e.RRule)
	}
	fmt.Fprintf(&b, "SUMMARY:%s\r\n", e.Summary)
	b.WriteString("END:VEVENT\r\nEND:VCALENDAR\r\n")
	return b.String()
}

// Conversation is an AIquila chat; each prompt gets the model's reply.
type Conversation struct {
	Owner   string
	Title   string
	Prompts []string
}

// Conversations include one long enough to page through.
func Conversations() []Conversation {
	long := make([]string, 25)
	for i := range long {
		long[i] = fmt.Sprintf("Step %d of the long thread: what comes next?", i+1)
	}
	return []Conversation{
		{Owner: "uat-alice", Title: "Long thread", Prompts: long},
		{Owner: "uat-alice", Title: "Budget questions", Prompts: []string{"Summarise the budget.", "Which category grew most?"}},
		{Owner: "uat-alice", Title: "Alpha planning", Prompts: []string{"Draft a plan for Alpha.", "Shorten it.", "List the risks."}},
		{Owner: "uat-alice", Title: "Quick question", Prompts: []string{"Hello?"}},
		{Owner: "uat-bob", Title: "Beta brief", Prompts: []string{"Review the Beta brief.", "Suggest a title."}},
		{Owner: "uat-bob", Title: "Meeting notes", Prompts: []string{"Turn my notes into action items."}},
		{Owner: "uat-carol", Title: "Übersetzung", Prompts: []string{"Übersetze: good morning."}},
	}
}

// Coworker is a scheduled AIquila Coworker with some run history.
type Coworker struct {
	Owner    string
	Title    string
	Schedule string
	Prompt   string
	Runs     int
	Paused   bool
	Inactive bool
}

// Coworkers in each state: active with history, paused, disabled.
var Coworkers = []Coworker{
	{Owner: "uat-alice", Title: "Daily summary", Schedule: "0 6 * * *", Prompt: "Summarise yesterday in one line.", Runs: 3},
	{Owner: "uat-alice", Title: "Weekly report (paused)", Schedule: "0 8 * * 1", Prompt: "Write the weekly report.", Runs: 1, Paused: true},
	{Owner: "uat-alice", Title: "Old digest (disabled)", Schedule: "30 7 * * *", Prompt: "Send the digest.", Runs: 1, Inactive: true},
	{Owner: "uat-bob", Title: "Inbox triage", Schedule: "0 9 * * 1-5", Prompt: "Triage my inbox.", Runs: 2},
}
