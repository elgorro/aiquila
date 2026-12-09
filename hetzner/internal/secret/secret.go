// SPDX-License-Identifier: MIT

// Package secret generates passwords from a cryptographically secure source.
// Every function takes the reader to draw from, so tests can inject one;
// callers pass crypto/rand.Reader.
package secret

import (
	"crypto/rand"
	"errors"
	"fmt"
	"io"
	"math/big"
	"strings"
)

const (
	lower  = "abcdefghijklmnopqrstuvwxyz"
	upper  = "ABCDEFGHIJKLMNOPQRSTUVWXYZ"
	digits = "0123456789"
	// storageBoxSpecials are special characters Hetzner's Storage Box password
	// policy allows that mean nothing to a shell, a CIFS credentials file or a
	// mount option: no quotes, %, \, !, *, ?, $, = or ,.
	storageBoxSpecials = "-_.+:~"

	// Alnum is letters and digits.
	Alnum = lower + upper + digits
	// StorageBoxAlphabet is what StorageBoxPassword draws from.
	StorageBoxAlphabet = Alnum + storageBoxSpecials

	// StorageBoxPasswordLength is the length StorageBoxPassword returns: inside
	// Hetzner's 12–128, and about 146 bits from a 68-character alphabet.
	StorageBoxPasswordLength = 24
)

// maxAttempts bounds StorageBoxPassword's redraws. A uniform 24-character draw
// misses a class with probability about 0.13, so 64 misses in a row mean a
// broken reader, not bad luck.
const maxAttempts = 64

// FromAlphabet returns n characters drawn uniformly and independently from
// alphabet (single-byte characters only). Each draw is crypto/rand.Int over
// len(alphabet), which rejects out-of-range values instead of reducing them
// modulo the length, so no character is more likely than another.
func FromAlphabet(r io.Reader, n int, alphabet string) (string, error) {
	if n < 0 {
		return "", fmt.Errorf("secret: negative length %d", n)
	}
	if alphabet == "" {
		return "", errors.New("secret: empty alphabet")
	}
	size := big.NewInt(int64(len(alphabet)))
	b := make([]byte, n)
	for i := range b {
		k, err := rand.Int(r, size)
		if err != nil {
			return "", fmt.Errorf("secret: read random source: %w", err)
		}
		b[i] = alphabet[k.Int64()]
	}
	return string(b), nil
}

// Password returns n random letters and digits.
func Password(r io.Reader, n int) (string, error) {
	return FromAlphabet(r, n, Alnum)
}

// StorageBoxPassword returns a password that meets Hetzner's Storage Box
// password policy: 12 to 128 characters from the allowed set, with at least
// one lower case letter, one upper case letter, one digit and one special
// character (https://docs.hetzner.cloud/reference/hetzner#tag/storage-boxes/password-policy).
// A draw that misses a class is discarded and redrawn whole, which keeps the
// result uniform over all passwords that meet the policy.
func StorageBoxPassword(r io.Reader) (string, error) {
	for range maxAttempts {
		p, err := FromAlphabet(r, StorageBoxPasswordLength, StorageBoxAlphabet)
		if err != nil {
			return "", err
		}
		if MeetsStorageBoxPolicy(p) {
			return p, nil
		}
	}
	return "", fmt.Errorf("secret: no policy-conforming password after %d draws; the random source is not random", maxAttempts)
}

// MeetsStorageBoxPolicy reports whether p has a lower case letter, an upper
// case letter, a digit and one of the special characters StorageBoxPassword
// uses, and a length Hetzner accepts. It does not check the breach list.
func MeetsStorageBoxPolicy(p string) bool {
	if len(p) < 12 || len(p) > 128 {
		return false
	}
	return strings.ContainsAny(p, lower) && strings.ContainsAny(p, upper) &&
		strings.ContainsAny(p, digits) && strings.ContainsAny(p, storageBoxSpecials)
}
