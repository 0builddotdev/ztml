package ztml

import (
	"path/filepath"
	"strings"
	"testing"
)

// FuzzCompile checks that no template crashes the compiler, and that a template
// with nothing for ztml to do is output byte for byte (SPEC §6).
//
//	go test -fuzz FuzzCompile -fuzztime 20s .
func FuzzCompile(f *testing.F) {
	templates, _ := filepath.Glob("../tests/*/*/template.html")
	for _, file := range templates {
		f.Add(string(read(f, filepath.Dir(file), "template.html")))
	}
	data, err := DecodeJSON([]byte(`{"x": "\"'<>&javascript:"}`))
	if err != nil {
		f.Fatal(err)
	}
	f.Fuzz(func(t *testing.T, src string) {
		tmpl, err := Compile(src)
		if err != nil {
			return
		}
		output, err := tmpl.Render(data, nil, Lax)
		hasWork := strings.Contains(src, "{{") || strings.Contains(src, "<!--") || strings.Contains(strings.ToLower(src), "data-zt-")
		want := strings.TrimPrefix(src, "\ufeff")
		if err == nil && !hasWork && output.HTML != want {
			t.Errorf("got  %q\nwant %q", output, want)
		}
	})
}
