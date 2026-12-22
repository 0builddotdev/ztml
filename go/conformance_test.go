package ztml

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// TestConformance runs every case in ../tests.
func TestConformance(t *testing.T) {
	cases, err := filepath.Glob("../tests/*/*")
	if err != nil || len(cases) == 0 {
		t.Fatalf("no conformance cases found (%v)", err)
	}
	for _, dir := range cases {
		name, _ := filepath.Rel("../tests", dir)
		t.Run(name, func(t *testing.T) { runCase(t, dir) })
	}
}

// TestSpecVersion fails when the spec has moved on and this engine hasn't.
func TestSpecVersion(t *testing.T) {
	if want := strings.TrimSpace(string(read(t, "..", "VERSION"))); SpecVersion != want {
		t.Errorf("SpecVersion is %q, but ../VERSION is %q", SpecVersion, want)
	}
}

func runCase(t *testing.T, dir string) {
	var meta struct{ Mode string }
	if err := json.Unmarshal(read(t, dir, "meta.json"), &meta); err != nil {
		t.Fatal(err)
	}
	modes := map[string]Mode{"strict": Strict, "lax": Lax}
	mode, ok := modes[meta.Mode]
	if !ok {
		t.Fatalf("unknown mode %q", meta.Mode)
	}
	data, err := DecodeJSON(read(t, dir, "data.json"))
	if err != nil {
		t.Fatal(err)
	}

	// An error is compared in the same form as expected-error.txt.
	expectedFile := "expected.html"
	got, err := compileAndRender(string(read(t, dir, "template.html")), data, mode)
	if e := (*Error)(nil); errors.As(err, &e) {
		expectedFile = "expected-error.txt"
		got = fmt.Sprintf("%s %d:%d\n", e.Code, e.Line, e.Column)
	} else if err != nil {
		t.Fatal(err)
	}

	want, readErr := os.ReadFile(filepath.Join(dir, expectedFile))
	if readErr != nil {
		t.Fatalf("got %q, but the case has no %s", got, expectedFile)
	}
	if got != string(want) {
		t.Errorf("got  %q\nwant %q", got, want)
	}
}

func compileAndRender(src string, data *Map, mode Mode) (string, error) {
	tmpl, err := Compile(src)
	if err != nil {
		return "", err
	}
	return tmpl.Render(data, mode)
}

func read(t testing.TB, dir, file string) []byte {
	t.Helper()
	content, err := os.ReadFile(filepath.Join(dir, file))
	if err != nil {
		t.Fatal(err)
	}
	return content
}
