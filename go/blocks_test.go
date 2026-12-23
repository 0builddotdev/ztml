package ztml

import (
	"fmt"
	"strings"
	"sync"
	"testing"
	"testing/fstest"
)

// $app belongs to one render. A template that kept it would show one user's data
// to another (SPEC §4.7).
func TestAppIsPerRender(t *testing.T) {
	files := fstest.MapFS{
		"page.html": {Data: []byte(`<!-- @props n --><p data-zt-render="'part', n"></p>`)},
		"part.html": {Data: []byte(`<!-- @props n -->{{ n }}={{ $app.user }}`)},
	}
	tmpl, err := Options{Files: files, AppKeys: []string{"user"}}.CompileFile("page")
	if err != nil {
		t.Fatal(err)
	}
	var wait sync.WaitGroup
	for i := range 200 {
		wait.Go(func() {
			data, app := NewMap(), NewMap()
			data.Set("n", float64(i))
			app.Set("user", fmt.Sprint(i))
			want := fmt.Sprintf("<p>%d=%d</p>", i, i)
			if got, err := tmpl.Render(data, app, Strict); err != nil || got.HTML != want {
				t.Errorf("got %q, %v, want %q", got, err, want)
			}
		})
	}
	wait.Wait()
}

func TestAppWithoutValue(t *testing.T) {
	files := fstest.MapFS{"page.html": {Data: []byte(`[{{ $app.user }}]`)}}
	tmpl, err := Options{Files: files, AppKeys: []string{"user"}}.CompileFile("page")
	if err != nil {
		t.Fatal(err)
	}
	if got, err := tmpl.Render(nil, nil, Strict); err != nil || got.HTML != "[]" {
		t.Errorf("got %q, %v", got, err)
	}
}

func TestErrorNamesTheFile(t *testing.T) {
	files := fstest.MapFS{
		"page.html":    {Data: []byte(`<p data-zt-render="'ui/part'"></p>`)},
		"ui/part.html": {Data: []byte("\n{{ x }}")},
	}
	_, err := Options{Files: files}.CompileFile("page")
	if err == nil || !strings.HasPrefix(err.Error(), "ui/part.html:2:4: undeclared-variable") {
		t.Errorf("got %v", err)
	}
}

func TestUnknownNames(t *testing.T) {
	if _, err := (Options{Files: fstest.MapFS{}}).CompileFile("nope"); err == nil {
		t.Error("a template that doesn't exist was compiled")
	}
	tmpl, err := Compile("hi")
	if err != nil {
		t.Fatal(err)
	}
	if _, err := tmpl.RenderBlock("nope", nil, nil, Strict); err == nil {
		t.Error("a block that doesn't exist was rendered")
	}
}
