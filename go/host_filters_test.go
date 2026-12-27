package ztml

import (
	"errors"
	"fmt"
	"sync"
	"testing"
)

func TestHostFilterCompileValidation(t *testing.T) {
	// Unknown host filter name is a host error, not a *Error.
	for _, bad := range []string{"route", "custom", "", "URL"} {
		_, err := (Options{Filters: []string{bad}}).Compile(`ok`)
		if err == nil {
			t.Fatalf("expected error for invalid filter %q", bad)
		}
		var zerr *Error
		if errors.As(err, &zerr) {
			t.Fatalf("expected host error for %q, got *Error: %v", bad, zerr)
		}
	}

	// Duplicate names are allowed and deduplicated.
	tmpl, err := (Options{Filters: []string{"url", "t", "url"}}).Compile(`{{ '/a' | url }} {{ 'hi' | t }}`)
	if err != nil {
		t.Fatal(err)
	}
	res, err := tmpl.RenderWith(nil, RenderOptions{Funcs: testHostFuncs()})
	if err != nil {
		t.Fatal(err)
	}
	if res.HTML != "https://example.test/a hi" {
		t.Fatalf("got %q", res.HTML)
	}
}

func TestHostFilterMissingAndIgnoredFuncs(t *testing.T) {
	// Enabled filter missing at render time fails upfront even if unreachable.
	tmpl, err := (Options{Filters: []string{"url", "asset", "t"}}).Compile(`<p data-zt-if="false">{{ '/a' | url }}</p>`)
	if err != nil {
		t.Fatal(err)
	}
	for _, fn := range []struct {
		name string
		call func() (Result, error)
	}{
		{"Render", func() (Result, error) { return tmpl.Render(nil, nil, Strict) }},
		{"RenderBlock", func() (Result, error) { return tmpl.RenderBlock("nope", nil, nil, Strict) }},
		{"RenderWith missing URL", func() (Result, error) {
			f := testHostFuncs()
			f.URL = nil
			return tmpl.RenderWith(nil, RenderOptions{Funcs: f})
		}},
		{"RenderWith missing Asset", func() (Result, error) {
			f := testHostFuncs()
			f.Asset = nil
			return tmpl.RenderWith(nil, RenderOptions{Funcs: f})
		}},
		{"RenderWith missing T", func() (Result, error) {
			f := testHostFuncs()
			f.T = nil
			return tmpl.RenderWith(nil, RenderOptions{Funcs: f})
		}},
	} {
		_, err := fn.call()
		if err == nil {
			t.Fatalf("%s: expected error", fn.name)
		}
		var zerr *Error
		if errors.As(err, &zerr) {
			t.Fatalf("%s: expected host error, got *Error: %v", fn.name, zerr)
		}
	}

	// Extra funcs for non-enabled filters are ignored.
	tmpl2, err := (Options{Filters: []string{"t"}}).Compile(`{{ 'ok' | t }}`)
	if err != nil {
		t.Fatal(err)
	}
	res, err := tmpl2.RenderWith(nil, RenderOptions{Funcs: Funcs{
		URL:   func(string) (string, error) { panic("must not be called") },
		Asset: func(string) (string, error) { panic("must not be called") },
		T:     func(s string, _ *Map) (string, error) { return "T:" + s, nil },
	}})
	if err != nil {
		t.Fatal(err)
	}
	if res.HTML != "T:ok" {
		t.Fatalf("got %q", res.HTML)
	}
}

func TestHostFilterPerRenderAndConcurrent(t *testing.T) {
	tmpl, err := (Options{Filters: []string{"url", "t"}}).Compile(`{{ '/home' | url }} {{ 'hello' | t }}`)
	if err != nil {
		t.Fatal(err)
	}

	var wg sync.WaitGroup
	errs := make(chan error, 40)
	for i := range 40 {
		wg.Add(1)
		go func(id int) {
			defer wg.Done()
			prefix := fmt.Sprintf("https://s%d.test", id)
			greeting := fmt.Sprintf("hi-%d", id)
			res, err := tmpl.RenderWith(nil, RenderOptions{
				Funcs: Funcs{
					URL: func(p string) (string, error) { return prefix + p, nil },
					T:   func(s string, _ *Map) (string, error) { return greeting + ":" + s, nil },
				},
			})
			if err != nil {
				errs <- err
				return
			}
			want := prefix + "/home " + greeting + ":hello"
			if res.HTML != want {
				errs <- fmt.Errorf("goroutine %d: got %q, want %q", id, res.HTML, want)
			}
		}(i)
	}
	wg.Wait()
	close(errs)
	for err := range errs {
		t.Fatal(err)
	}
}

func TestHostFilterTParamsAndMutationSafety(t *testing.T) {
	var sawEmpty bool
	var sawFloat float64
	var sawFloatOK bool

	tmpl, err := (Options{Filters: []string{"t"}}).Compile(
		`<!-- @props m -->{{ 'a' | t }}|{{ 'b' | t: m }}|{{ m.count }}`,
	)
	if err != nil {
		t.Fatal(err)
	}
	data := map[string]any{"m": map[string]any{"count": 2}}
	res, err := tmpl.RenderWith(data, RenderOptions{
		Funcs: Funcs{
			T: func(text string, params *Map) (string, error) {
				if text == "a" {
					sawEmpty = params != nil && params.Len() == 0
					return "A", nil
				}
				v, _ := params.Get("count")
				sawFloat, sawFloatOK = v.(float64)
				params.Set("count", 999.0)
				return "B", nil
			},
		},
	})
	if err != nil {
		t.Fatal(err)
	}
	if !sawEmpty {
		t.Fatalf("expected empty non-nil *Map when arg omitted")
	}
	if !sawFloatOK || sawFloat != 2.0 {
		t.Fatalf("expected float64(2), got %v (ok=%v)", sawFloat, sawFloatOK)
	}
	if res.HTML != "A|B|2" {
		t.Fatalf("expected params mutation not to affect template data, got %q", res.HTML)
	}
}

func TestHostFilterErrorsAndInvalidUTF8(t *testing.T) {
	// Returned error becomes value-error preserving cause via Unwrap().
	sentinel := errors.New("boom")
	tmpl, err := (Options{Filters: []string{"url", "asset", "t"}}).Compile(`{{ '/a' | url }}`)
	if err != nil {
		t.Fatal(err)
	}
	f := testHostFuncs()
	f.URL = func(string) (string, error) { return "", sentinel }
	_, err = tmpl.RenderWith(nil, RenderOptions{Funcs: f})
	var zerr *Error
	if !errors.As(err, &zerr) {
		t.Fatalf("expected *Error, got %T: %v", err, err)
	}
	if zerr.Code != ValueError || zerr.Line != 1 || zerr.Column != 11 {
		t.Fatalf("unexpected error: %+v", zerr)
	}
	if !errors.Is(err, sentinel) {
		t.Fatalf("expected errors.Is(err, sentinel) to be true, Unwrap()=%v", zerr.Unwrap())
	}

	// Invalid UTF-8 returned by any host filter is a host error, not *Error.
	badUTF8 := string([]byte{0xff, 0xfe})
	for _, tc := range []struct {
		name string
		src  string
		fn   Funcs
	}{
		{"url", `{{ '/a' | url }}`, Funcs{URL: func(string) (string, error) { return badUTF8, nil }, Asset: testHostFuncs().Asset, T: testHostFuncs().T}},
		{"asset", `{{ '/a' | asset }}`, Funcs{URL: testHostFuncs().URL, Asset: func(string) (string, error) { return badUTF8, nil }, T: testHostFuncs().T}},
		{"t", `{{ 'a' | t }}`, Funcs{URL: testHostFuncs().URL, Asset: testHostFuncs().Asset, T: func(string, *Map) (string, error) { return badUTF8, nil }}},
	} {
		tmpl, err := (Options{Filters: []string{"url", "asset", "t"}}).Compile(tc.src)
		if err != nil {
			t.Fatal(err)
		}
		_, err = tmpl.RenderWith(nil, RenderOptions{Funcs: tc.fn})
		if err == nil {
			t.Fatalf("%s: expected error for invalid UTF-8", tc.name)
		}
		var ze *Error
		if errors.As(err, &ze) {
			t.Fatalf("%s: expected host error, got *Error: %v", tc.name, ze)
		}
	}

	// Panics are never recovered.
	defer func() {
		if r := recover(); r != "host-panic" {
			t.Fatalf("expected panic \"host-panic\", got %v", r)
		}
	}()
	f = testHostFuncs()
	f.URL = func(string) (string, error) { panic("host-panic") }
	_, _ = tmpl.RenderWith(nil, RenderOptions{Funcs: f})
}
