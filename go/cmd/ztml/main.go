// Command ztml renders a template with a JSON file and prints the result.
//
//	go run ./cmd/ztml [-lax] template.html data.json
package main

import (
	"errors"
	"flag"
	"fmt"
	"os"

	"ztml"
)

func main() {
	lax := flag.Bool("lax", false, "print nothing for missing values instead of failing")
	version := flag.Bool("version", false, "print the ztml spec version and exit")
	flag.Usage = func() {
		fmt.Fprintln(os.Stderr, "usage: ztml [-lax] template.html data.json")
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
	output, err := render(flag.Arg(0), flag.Arg(1), *lax)
	if err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
	fmt.Print(output)
}

func render(templateFile, dataFile string, lax bool) (string, error) {
	src, err := os.ReadFile(templateFile)
	if err != nil {
		return "", err
	}
	raw, err := os.ReadFile(dataFile)
	if err != nil {
		return "", err
	}
	data, err := ztml.DecodeJSON(raw)
	if err != nil {
		return "", fmt.Errorf("%s: %w", dataFile, err)
	}
	mode := ztml.Strict
	if lax {
		mode = ztml.Lax
	}
	tmpl, err := ztml.Compile(string(src))
	if err == nil {
		var output string
		if output, err = tmpl.Render(data, mode); err == nil {
			return output, nil
		}
	}
	if e := (*ztml.Error)(nil); errors.As(err, &e) {
		return "", fmt.Errorf("%s:%w", templateFile, err)
	}
	return "", err
}
