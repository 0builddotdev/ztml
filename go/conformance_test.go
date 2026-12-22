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
	var meta struct{ Mode, Block string }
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
	got, err := renderCase(t, dir, meta.Block, data, mode)
	if e := (*Error)(nil); errors.As(err, &e) {
		expectedFile = "expected-error.txt"
		got = fmt.Sprintf("%s %d:%d", e.Code, e.Line, e.Column)
		if e.File != "template" {
			got += " " + e.File
		}
		got += "\n"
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

func renderCase(t *testing.T, dir, block string, data *Map, mode Mode) (string, error) {
	options := Options{Files: os.DirFS(dir)}
	app := NewMap()
	if source, err := os.ReadFile(filepath.Join(dir, "app.json")); err == nil {
		if app, err = DecodeJSON(source); err != nil {
			t.Fatal(err)
		}
		options.AppKeys = app.Keys()
	}
	tmpl, err := options.CompileFile("template")
	if err != nil {
		return "", err
	}
	if block != "" {
		return tmpl.RenderBlock(block, data, app, mode)
	}
	return tmpl.Render(data, app, mode)
}

func compileAndRender(src string, data *Map, mode Mode) (string, error) {
	tmpl, err := Compile(src)
	if err != nil {
		return "", err
	}
	return tmpl.Render(data, nil, mode)
}

func read(t testing.TB, dir, file string) []byte {
	t.Helper()
	content, err := os.ReadFile(filepath.Join(dir, file))
	if err != nil {
		t.Fatal(err)
	}
	return content
}
