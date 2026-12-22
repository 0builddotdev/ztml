package ztml

import (
	"testing"
	"unicode"
)

// A newer Go could bring a newer Unicode version, and so change upcase and
// downcase without any change here. SPEC §5.5 allows only 17.0.
func TestUnicodeVersion(t *testing.T) {
	if unicode.Version != "17.0.0" {
		t.Errorf("Go uses Unicode %s, but SPEC §5.5 requires 17.0", unicode.Version)
	}
}
