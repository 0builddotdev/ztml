package ztml

import (
	"slices"
	"strings"
	"testing"
)

func TestPluginCompileTimeVsRenderTime(t *testing.T) {
	calls := 0
	p := Plugin{
		On:      []string{"data-box"},
		With:    []string{"class", "style"},
		Version: "1",
		Run: func(tag string, attrs *Map) *Map {
			calls++
			return runBoxPlugin(tag, attrs)
		},
	}

	// Ordinary static tag: runs once at compile time, 0 times at render time.
	calls = 0
	tmpl, err := (Options{Plugins: []Plugin{p}}).Compile(`<div data-box="p=4"></div>`)
	if err != nil {
		t.Fatal(err)
	}
	if calls != 1 {
		t.Fatalf("compile-time calls = %d, want 1", calls)
	}
	for range 3 {
		res, err := tmpl.Render(nil, nil, Strict)
		if err != nil {
			t.Fatal(err)
		}
		if res.HTML != `<div class="p" style="--p: 4;"></div>` {
			t.Fatalf("got %q", res.HTML)
		}
	}
	if calls != 1 {
		t.Fatalf("total calls after 3 renders = %d, want 1", calls)
	}

	// Static plugin attr alongside dynamic unwatched attr: still compile-time!
	calls = 0
	tmpl, err = (Options{Plugins: []Plugin{p}}).Compile(`<!-- @props id --><div id="{{ id }}" data-box="p=4"></div>`)
	if err != nil {
		t.Fatal(err)
	}
	if calls != 1 {
		t.Fatalf("mixed unwatched compile calls = %d, want 1", calls)
	}
	res, err := tmpl.Render(map[string]any{"id": "a"}, nil, Strict)
	if err != nil {
		t.Fatal(err)
	}
	if res.HTML != `<div id="a" class="p" style="--p: 4;"></div>` {
		t.Fatalf("got %q", res.HTML)
	}
	if calls != 1 {
		t.Fatalf("mixed unwatched total calls = %d, want 1", calls)
	}

	// Directive element with static plugin attr: still compile-time!
	calls = 0
	tmpl, err = (Options{Plugins: []Plugin{p}}).Compile(`<!-- @props show --><div data-zt-if="show" data-box="p=4"></div>`)
	if err != nil {
		t.Fatal(err)
	}
	if calls != 1 {
		t.Fatalf("directive static compile calls = %d, want 1", calls)
	}
	res, err = tmpl.Render(map[string]any{"show": false}, nil, Strict)
	if err != nil || res.HTML != "" {
		t.Fatalf("got %q, %v", res.HTML, err)
	}
	res, err = tmpl.Render(map[string]any{"show": true}, nil, Strict)
	if err != nil || res.HTML != `<div class="p" style="--p: 4;"></div>` {
		t.Fatalf("got %q, %v", res.HTML, err)
	}
	if calls != 1 {
		t.Fatalf("directive static total calls = %d, want 1", calls)
	}

	// Dynamic watched attr: 0 calls at compile time, runs per render when triggered.
	calls = 0
	tmpl, err = (Options{Plugins: []Plugin{p}}).Compile(`<!-- @props show, v --><div data-zt-if="show" data-zt-bind:data-box="v"></div>`)
	if err != nil {
		t.Fatal(err)
	}
	if calls != 0 {
		t.Fatalf("dynamic compile calls = %d, want 0", calls)
	}
	if _, err := tmpl.Render(map[string]any{"show": false, "v": "p=4"}, nil, Strict); err != nil {
		t.Fatal(err)
	}
	if calls != 0 {
		t.Fatalf("falsy data-zt-if calls = %d, want 0", calls)
	}
	if _, err := tmpl.Render(map[string]any{"show": true, "v": false}, nil, Strict); err != nil {
		t.Fatal(err)
	}
	if calls != 0 {
		t.Fatalf("falsy data-zt-bind calls = %d, want 0", calls)
	}
	res, err = tmpl.Render(map[string]any{"show": true, "v": "p=4"}, nil, Strict)
	if err != nil || res.HTML != `<div class="p" style="--p: 4;"></div>` {
		t.Fatalf("got %q, %v", res.HTML, err)
	}
	if calls != 1 {
		t.Fatalf("dynamic render calls = %d, want 1", calls)
	}
}

func TestPluginIsolation(t *testing.T) {
	var seenKeys []string
	p := Plugin{
		On:   []string{"data-u"},
		With: []string{"class"},
		Run: func(tag string, attrs *Map) *Map {
			seenKeys = attrs.Keys()
			return attrs
		},
	}
	_, err := (Options{Plugins: []Plugin{p}}).Compile(`<a id="x" href="/y" data-secret="z" class="c" data-u="p=1"></a>`)
	if err != nil {
		t.Fatal(err)
	}
	if !slices.Equal(seenKeys, []string{"class", "data-u"}) {
		t.Fatalf("plugin saw keys %v, want [class data-u]", seenKeys)
	}
}

func TestPluginValidationErrors(t *testing.T) {
	noop := func(string, *Map) *Map { return NewMap() }
	badConfigs := []struct {
		name string
		p    Plugin
	}{
		{"empty on", Plugin{Run: noop}},
		{"nil run", Plugin{On: []string{"data-u"}}},
		{"empty name", Plugin{On: []string{""}, Run: noop}},
		{"space in name", Plugin{On: []string{"data u"}, Run: noop}},
		{"reserved prefix on", Plugin{On: []string{"data-zt-foo"}, Run: noop}},
		{"reserved prefix with", Plugin{On: []string{"data-u"}, With: []string{"DATA-ZT-BAR"}, Run: noop}},
		{"equals in name", Plugin{On: []string{"a=b"}, Run: noop}},
		{"slash in name", Plugin{On: []string{"a/b"}, Run: noop}},
		{"quote in name", Plugin{On: []string{`a"b`}, Run: noop}},
		{"invalid utf8", Plugin{On: []string{"\xff"}, Run: noop}},
	}
	for _, tc := range badConfigs {
		t.Run(tc.name, func(t *testing.T) {
			if _, err := (Options{Plugins: []Plugin{tc.p}}).Compile(`<div></div>`); err == nil {
				t.Fatalf("expected error for %s", tc.name)
			}
		})
	}

	// Returning an undeclared attribute.
	p1 := Plugin{
		On: []string{"data-u"},
		Run: func(string, *Map) *Map {
			m := NewMap()
			m.Set("onclick", "alert(1)")
			return m
		},
	}
	if _, err := (Options{Plugins: []Plugin{p1}}).Compile(`<div data-u="1"></div>`); err == nil || !strings.Contains(err.Error(), "undeclared") {
		t.Fatalf("expected undeclared attribute error, got %v", err)
	}

	// Returning an invalid value type.
	p2 := Plugin{
		On: []string{"data-u"},
		Run: func(string, *Map) *Map {
			m := NewMap()
			m.Set("data-u", 42.0)
			return m
		},
	}
	if _, err := (Options{Plugins: []Plugin{p2}}).Compile(`<div data-u="1"></div>`); err == nil || !strings.Contains(err.Error(), "invalid value type") {
		t.Fatalf("expected invalid value type error, got %v", err)
	}

	// Returning a modified map/list is a host error (SPEC §9.4).
	p3 := Plugin{
		On: []string{"data-u"},
		Run: func(string, *Map) *Map {
			m := NewMap()
			modified := NewMap()
			modified.Set("a", false)
			m.Set("data-u", modified)
			return m
		},
	}
	tmpl3, err := (Options{Plugins: []Plugin{p3}}).Compile(`<!-- @props x --><div data-zt-bind:data-u="x"></div>`)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := tmpl3.Render(map[string]any{"x": map[string]any{"a": true}}, nil, Strict); err == nil || !strings.Contains(err.Error(), "invalid value type") {
		t.Fatalf("expected invalid value type error for modified map, got %v", err)
	}
}

func TestPluginDuplicateWith(t *testing.T) {
	drop := Plugin{
		On:   []string{"data-drop"},
		With: []string{"class"},
		Run:  func(string, *Map) *Map { return NewMap() },
	}
	tmpl, err := (Options{Plugins: []Plugin{drop}}).Compile(`<p class="a" class="b" data-drop></p>`)
	if err != nil {
		t.Fatal(err)
	}
	if res, err := tmpl.Render(nil, nil, Strict); err != nil || res.HTML != `<p></p>` {
		t.Fatalf("drop duplicate with: got %q, %v", res.HTML, err)
	}

	edit := Plugin{
		On:   []string{"data-edit"},
		With: []string{"class"},
		Run: func(_ string, attrs *Map) *Map {
			out := NewMap()
			if c, ok := attrs.Get("class"); ok {
				out.Set("class", c.(string)+" x")
			}
			return out
		},
	}
	tmpl, err = (Options{Plugins: []Plugin{edit}}).Compile(`<p class="a" class="b" data-edit></p>`)
	if err != nil {
		t.Fatal(err)
	}
	if res, err := tmpl.Render(nil, nil, Strict); err != nil || res.HTML != `<p class="a x" class="b"></p>` {
		t.Fatalf("edit duplicate with: got %q, %v", res.HTML, err)
	}
}
