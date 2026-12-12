// SPDX-License-Identifier: MIT

package secret

import (
	"crypto/rand"
	"errors"
	"io"
	"strings"
	"testing"
)

// cycleReader returns 0, 1, …, 255, 0, 1, … forever: every byte value equally
// often, so an unbiased sampler must return every character equally often.
type cycleReader struct{ n byte }

func (c *cycleReader) Read(p []byte) (int, error) {
	for i := range p {
		p[i] = c.n
		c.n++
	}
	return len(p), nil
}

type failingReader struct{}

func (failingReader) Read([]byte) (int, error) { return 0, errors.New("entropy gone") }

// constReader always returns the same byte: every draw is the same character.
type constReader byte

func (c constReader) Read(p []byte) (int, error) {
	for i := range p {
		p[i] = byte(c)
	}
	return len(p), nil
}

func onlyFrom(s, alphabet string) bool {
	for _, r := range s {
		if !strings.ContainsRune(alphabet, r) {
			return false
		}
	}
	return true
}

func TestPasswordHasTheLengthAndAlphabet(t *testing.T) {
	for _, n := range []int{0, 1, 24, 100} {
		p, err := Password(rand.Reader, n)
		if err != nil {
			t.Fatal(err)
		}
		if len(p) != n || !onlyFrom(p, Alnum) {
			t.Errorf("Password(%d) = %q", n, p)
		}
	}
}

func TestStorageBoxPasswordAlwaysMeetsHetznersPolicy(t *testing.T) {
	for range 2000 {
		p, err := StorageBoxPassword(rand.Reader)
		if err != nil {
			t.Fatal(err)
		}
		if len(p) != StorageBoxPasswordLength || !onlyFrom(p, StorageBoxAlphabet) || !MeetsStorageBoxPolicy(p) {
			t.Fatalf("StorageBoxPassword() = %q", p)
		}
	}
}

// The special characters must be ones Hetzner's policy allows, and none that a
// shell, printf or a CIFS credentials file would interpret.
func TestStorageBoxSpecialsAreAllowedAndInert(t *testing.T) {
	const hetznerAllowed = "^°!§$%/()=?+#-.,;:~*@{}_&"
	for _, r := range storageBoxSpecials {
		if !strings.ContainsRune(hetznerAllowed, r) {
			t.Errorf("%q is not in Hetzner's allowed set", r)
		}
		if strings.ContainsRune("'\"`\\$%!*?=,#;&(){}", r) {
			t.Errorf("%q needs quoting somewhere the password goes", r)
		}
	}
}

func TestMeetsStorageBoxPolicy(t *testing.T) {
	for p, want := range map[string]bool{
		"aaaaaaaaaaaaaaaaaaaaaaaa": false,
		"abcDEF123456":             false, // no special character
		"abcDEF12345-":             true,
		"abDE12-":                  false, // too short
		"ABCDEF12345-":             false, // no lower case
		"abcdef12345-":             false, // no upper case
		"abcdefGHIJK-":             false, // no digit
	} {
		if got := MeetsStorageBoxPolicy(p); got != want {
			t.Errorf("MeetsStorageBoxPolicy(%q) = %v, want %v", p, got, want)
		}
	}
}

func TestNoRepeatsAcrossManyCalls(t *testing.T) {
	seen := map[string]bool{}
	for range 10000 {
		p, err := StorageBoxPassword(rand.Reader)
		if err != nil {
			t.Fatal(err)
		}
		if seen[p] {
			t.Fatalf("repeat after %d passwords: %q", len(seen), p)
		}
		seen[p] = true
	}
}

// The old generator seeded math/rand from the clock: two calls in the same
// clock tick returned the same password. Back-to-back calls must differ.
func TestBackToBackCallsDiffer(t *testing.T) {
	a, _ := StorageBoxPassword(rand.Reader)
	b, _ := StorageBoxPassword(rand.Reader)
	if a == b {
		t.Fatalf("two calls returned %q", a)
	}
}

func TestAFailingReaderIsAnErrorNotAPanic(t *testing.T) {
	if _, err := Password(failingReader{}, 24); err == nil || !strings.Contains(err.Error(), "entropy gone") {
		t.Errorf("Password: err = %v", err)
	}
	if _, err := StorageBoxPassword(failingReader{}); err == nil {
		t.Error("StorageBoxPassword: no error")
	}
	// A reader that ends early is a failure too, not a short password.
	if _, err := Password(io.LimitReader(rand.Reader, 3), 24); err == nil {
		t.Error("short reader: no error")
	}
}

func TestAStuckReaderEndsInAnError(t *testing.T) {
	// Always the first character: never all four classes.
	if _, err := StorageBoxPassword(constReader(0)); err == nil {
		t.Error("no error from a reader that always returns zero")
	}
}

func TestBadArguments(t *testing.T) {
	if _, err := FromAlphabet(rand.Reader, -1, Alnum); err == nil {
		t.Error("negative length: no error")
	}
	if _, err := FromAlphabet(rand.Reader, 1, ""); err == nil {
		t.Error("empty alphabet: no error")
	}
}

// Exact, not statistical: fed every byte value equally often, an unbiased
// sampler returns every character equally often. byte%62 would return the
// first 256%62 = 8 characters once more per 256 bytes than the rest.
func TestNoModuloBias(t *testing.T) {
	for _, alphabet := range []string{Alnum, StorageBoxAlphabet} {
		p, err := FromAlphabet(&cycleReader{}, 62*68*4, alphabet)
		if err != nil {
			t.Fatal(err)
		}
		counts := map[rune]int{}
		for _, r := range p {
			counts[r]++
		}
		if len(counts) != len(alphabet) {
			t.Fatalf("%d of %d characters seen", len(counts), len(alphabet))
		}
		want := len(p) / len(alphabet)
		for r, c := range counts {
			if c != want {
				t.Errorf("alphabet of %d: %q drawn %d times, want %d", len(alphabet), r, c, want)
			}
		}
	}
}

// A loose check with the real source: 400 expected draws per character, and a
// failure needs one to land outside 200..600, which for a uniform source has a
// probability far below 1e-20.
func TestRoughlyUniformWithTheRealSource(t *testing.T) {
	p, err := FromAlphabet(rand.Reader, len(StorageBoxAlphabet)*400, StorageBoxAlphabet)
	if err != nil {
		t.Fatal(err)
	}
	counts := map[rune]int{}
	for _, r := range p {
		counts[r]++
	}
	for _, r := range StorageBoxAlphabet {
		if c := counts[r]; c < 200 || c > 600 {
			t.Errorf("%q drawn %d times, want about 400", r, c)
		}
	}
}
