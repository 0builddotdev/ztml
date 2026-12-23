package main

import (
	"os"
	"path/filepath"
	"testing"
)

func TestAbsoluteAndRelativePaths(t *testing.T) {
	folder := t.TempDir()
	t.Chdir(folder)
	for name, content := range map[string]string{"views/a.html": "<!-- @props x -->{{ x }}", "data.json": `{"x": 1}`} {
		if err := os.MkdirAll(filepath.Dir(name), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(name, []byte(content), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	absolute := filepath.Join(folder, "views")
	for _, test := range [][2]string{{absolute, "views/a.html"}, {"views", absolute + "/a.html"}, {"", "views/a.html"}, {"views", "views/a.html"}} {
		*root = test[0]
		if got, err := render(test[1], "data.json"); err != nil || got.HTML != "1" {
			t.Errorf("%v: got %q, %v", test, got.HTML, err)
		}
	}
}
