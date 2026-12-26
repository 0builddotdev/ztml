// Command ztml renders a template with a JSON file and prints the result.
//
//	go run ./cmd/ztml [-lax] [-root folder] [-app app.json] [-block name] template.html data.json
package main

import (
	"errors"
	"flag"
	"fmt"
	"os"
	"path/filepath"
	"strings"

	ztml "github.com/0builddotdev/ztml/go"
)

var (
	lax     = flag.Bool("lax", false, "print nothing for missing values instead of failing")
	root    = flag.String("root", "", "the folder that paths such as 'ui/table' start in (default: the template's folder)")
	appFile = flag.String("app", "", "a JSON file with the values of $app")
	block   = flag.String("block", "", "render only the fragment or snippet with this name")
	version = flag.Bool("version", false, "print the ztml spec version and exit")
)

func main() {
	flag.Usage = func() {
		fmt.Fprintln(os.Stderr, "usage: ztml [options] template.html data.json")
		flag.PrintDefaults()
	}
	flag.Parse()
	if *version {
		fmt.Println("ztml spec", ztml.SpecVersion)
		return
	}
	if flag.NArg() != 2 {
		flag.Usage()
		os.Exit(2)
	}
	output, err := render(flag.Arg(0), flag.Arg(1))
	if err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
	fmt.Print(output.HTML)
	for _, s := range output.Stacks {
		fmt.Fprintf(os.Stderr, "not in the output, because there is no stack %s:\n%s\n", s.Name, s.HTML)
	}
}

func render(templateFile, dataFile string) (ztml.Result, error) {
	data, err := readJSON(dataFile)
	if err != nil {
		return ztml.Result{}, err
	}
	app := ztml.NewMap()
	if *appFile != "" {
		if app, err = readJSON(*appFile); err != nil {
			return ztml.Result{}, err
		}
	}
	folder := *root
	if folder == "" {
		folder = filepath.Dir(templateFile)
	}
	path, err := relative(folder, templateFile)
	if err != nil {
		return ztml.Result{}, err
	}
	path, isHTML := strings.CutSuffix(filepath.ToSlash(path), ".html")
	if !isHTML || strings.HasPrefix(path, "../") {
		return ztml.Result{}, errors.New(templateFile + " must be an .html file in " + folder)
	}

	options := ztml.Options{Files: os.DirFS(folder), AppKeys: app.Keys()}
	tmpl, err := options.CompileFile(path)
	if err != nil {
		return ztml.Result{}, err
	}
	mode := ztml.Strict
	if *lax {
		mode = ztml.Lax
	}
	if *block != "" {
		return tmpl.RenderBlock(*block, data, app, mode)
	}
	return tmpl.Render(data, app, mode)
}

// relative is filepath.Rel, but also works if only one of the paths is absolute.
func relative(folder, file string) (string, error) {
	folder, err := filepath.Abs(folder)
	if err != nil {
		return "", err
	}
	if file, err = filepath.Abs(file); err != nil {
		return "", err
	}
	return filepath.Rel(folder, file)
}

func readJSON(file string) (*ztml.Map, error) {
	raw, err := os.ReadFile(file)
	if err != nil {
		return nil, err
	}
	data, err := ztml.DecodeJSON(raw)
	if err != nil {
		return nil, fmt.Errorf("%s: %w", file, err)
	}
	return data, nil
}
