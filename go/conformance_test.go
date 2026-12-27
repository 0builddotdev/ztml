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
	var meta struct {
		Mode, Block string
		Plugins     []string
		Filters     []string
	}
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
	result, err := renderCase(t, dir, meta.Block, meta.Plugins, meta.Filters, data, mode)
	got := result.HTML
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

	// Without expected-stacks.json, every stack has to be in the output.
	left, wantLeft := NewMap(), NewMap()
	for _, s := range result.Stacks {
		left.Set(s.Name, s.HTML)
	}
	if source, err := os.ReadFile(filepath.Join(dir, "expected-stacks.json")); err == nil {
		if wantLeft, err = DecodeJSON(source); err != nil {
			t.Fatal(err)
		}
	}
	if got, want := toJSON(left), toJSON(wantLeft); got != want {
		t.Errorf("got the stacks %s\nwant %s", got, want)
	}
}

func renderCase(t *testing.T, dir, block string, pluginNames, filterNames []string, data *Map, mode Mode) (Result, error) {
	options := Options{Files: os.DirFS(dir), Filters: filterNames}
	for _, name := range pluginNames {
		p, ok := testPlugin(name)
		if !ok {
			t.Fatalf("unknown test plugin %q", name)
		}
		options.Plugins = append(options.Plugins, p)
	}
	app := NewMap()
	if source, err := os.ReadFile(filepath.Join(dir, "app.json")); err == nil {
		if app, err = DecodeJSON(source); err != nil {
			t.Fatal(err)
		}
		options.AppKeys = app.Keys()
	}
	tmpl, err := options.CompileFile("template")
	if err != nil {
		return Result{}, err
	}
	if len(filterNames) > 0 {
		return tmpl.RenderWith(data, RenderOptions{
			App:   app,
			Mode:  mode,
			Block: block,
			Funcs: testHostFuncs(),
		})
	}
	if block != "" {
		return tmpl.RenderBlock(block, data, app, mode)
	}
	return tmpl.Render(data, app, mode)
}

// testHostFuncs returns the conformance test host filters defined in SPEC §10.5.
func testHostFuncs() Funcs {
	return Funcs{
		URL: func(path string) (string, error) {
			if path == "!error" {
				return "", errors.New("url failed")
			}
			if strings.HasPrefix(path, "/") {
				return "https://example.test" + path, nil
			}
			if strings.Contains(path, ":") {
				return path, nil
			}
			return "https://example.test/" + path, nil
		},
		Asset: func(path string) (string, error) {
			if path == "!error" {
				return "", errors.New("asset failed")
			}
			if strings.HasPrefix(path, "/") {
				return "/static" + path + "?v=1", nil
			}
			return "/static/" + path + "?v=1", nil
		},
		T: func(text string, params *Map) (string, error) {
			if text == "!error" {
				return "", errors.New("t failed")
			}
			var out strings.Builder
			for i := 0; i < len(text); {
				if text[i] == ':' && i+1 < len(text) && isLetter(text[i+1]) {
					j := i + 2
					for j < len(text) && (isLetter(text[j]) || isDigit(text[j])) {
						j++
					}
					name := text[i+1 : j]
					if params != nil {
						if v, ok := params.Get(name); ok {
							if s, ok := toText(v); ok {
								out.WriteString(s)
								i = j
								continue
							}
						}
					}
					out.WriteString(text[i:j])
					i = j
					continue
				}
				out.WriteByte(text[i])
				i++
			}
			return out.String(), nil
		},
	}
}

// testPlugin returns the conformance test plugins defined in SPEC §9.6.
func testPlugin(name string) (Plugin, bool) {
	switch name {
	case "box":
		return Plugin{
			On:      []string{"data-box", "data-flag"},
			With:    []string{"class", "style"},
			Version: "1",
			Run:     runBoxPlugin,
		}, true
	case "mark":
		return Plugin{
			On:      []string{"data-mark"},
			With:    []string{"data-box", "data-seen"},
			Version: "1",
			Run:     runMarkPlugin,
		}, true
	}
	return Plugin{}, false
}

func runBoxPlugin(tag string, attrs *Map) *Map {
	out := NewMap()
	for _, k := range attrs.Keys() {
		if k == "class" || k == "style" {
			v, _ := attrs.Get(k)
			out.Set(k, v)
		}
	}
	if boxVal, hasBox := attrs.Get("data-box"); hasBox {
		var classes, styles []string
		addString := func(s string) {
			for _, tok := range strings.Split(s, " ") {
				if tok == "" {
					continue
				}
				if k, v, hasEq := strings.Cut(tok, "="); hasEq {
					classes = append(classes, k)
					styles = append(styles, "--"+k+": "+v+";")
				} else {
					classes = append(classes, tok)
				}
			}
		}
		switch v := boxVal.(type) {
		case bool:
			if v {
				classes = append(classes, "box")
			}
		case string:
			addString(v)
		case []any:
			for _, item := range v {
				switch it := item.(type) {
				case string:
					addString(it)
				case float64:
					classes = append(classes, formatNumber(it))
				}
			}
		case *Map:
			for _, k := range v.Keys() {
				ev, _ := v.Get(k)
				switch val := ev.(type) {
				case bool:
					if val {
						classes = append(classes, k)
					}
				case string:
					if val != "" {
						classes = append(classes, k)
						styles = append(styles, "--"+k+": "+val+";")
					}
				case float64:
					classes = append(classes, k)
					styles = append(styles, "--"+k+": "+formatNumber(val)+";")
				}
			}
		}
		if len(classes) > 0 {
			joined := strings.Join(classes, " ")
			if existing, ok := out.Get("class"); ok {
				if es, ok := existing.(string); ok && es != "" {
					joined = es + " " + joined
				}
			}
			out.Set("class", joined)
		}
		if len(styles) > 0 {
			joined := strings.Join(styles, " ")
			if existing, ok := out.Get("style"); ok {
				if es, ok := existing.(string); ok && es != "" {
					joined = joined + " " + es
				}
			}
			out.Set("style", joined)
		}
	}
	if flagVal, hasFlag := attrs.Get("data-flag"); hasFlag {
		if tag == "z-widget" {
			if m, ok := flagVal.(*Map); ok {
				var parts []string
				for _, k := range m.Keys() {
					ev, _ := m.Get(k)
					if s, ok := ev.(string); ok && s != "" {
						parts = append(parts, k+": "+s)
					}
				}
				if len(parts) > 0 {
					out.Set("data-flag", strings.Join(parts, "; "))
				}
			} else if flagVal == true {
				out.Set("data-flag", true)
			} else if s, ok := flagVal.(string); ok && s != "" {
				out.Set("data-flag", s)
			}
		} else if flagVal != "" {
			out.Set("data-flag", flagVal)
		}
	}
	// Ensure output key order: existing kept keys first (in input order),
	// then newly added class, then newly added style.
	ordered := NewMap()
	for _, k := range attrs.Keys() {
		if k == "data-box" {
			continue
		}
		if v, ok := out.Get(k); ok {
			ordered.Set(k, v)
		}
	}
	for _, k := range []string{"class", "style"} {
		if _, had := ordered.Get(k); !had {
			if v, ok := out.Get(k); ok {
				ordered.Set(k, v)
			}
		}
	}
	return ordered
}

func runMarkPlugin(tag string, attrs *Map) *Map {
	markVal, hasMark := attrs.Get("data-mark")
	out := NewMap()
	for _, k := range attrs.Keys() {
		if k == "data-box" && hasMark && markVal == "-" {
			continue
		}
		if k == "data-box" || k == "data-seen" {
			v, _ := attrs.Get(k)
			out.Set(k, v)
		}
	}
	if !hasMark || markVal == "-" {
		return out
	}
	if s, ok := markVal.(string); ok && s != "" {
		out.Set("data-box", s)
		out.Set("data-seen", tag)
	} else if markVal == true {
		out.Set("data-seen", true)
	}
	return out
}

func compileAndRender(src string, data *Map, mode Mode) (Result, error) {
	tmpl, err := Compile(src)
	if err != nil {
		return Result{}, err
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
