// Package ztml is the Go implementation of the ztml template language.
// The rules are in ../SPEC.md; if this code disagrees with it, the code is wrong.
package ztml

import (
	"html"
	"strings"
)

// SpecVersion is the version of the ztml spec that this engine implements
// (SPEC §2). It isn't the version of the engine itself.
const SpecVersion = "0.1.0-draft"

// Mode decides what happens to missing values and printed lists and maps
// (SPEC §4.6). The zero value is Strict.
type Mode int

const (
	Strict Mode = iota
	Lax
)

// Render runs the template with data. On error it returns no output.
func (t *Template) Render(data *Map, mode Mode) (string, error) {
	r := &renderer{src: t.src, data: data, mode: mode}
	var out strings.Builder
	for _, n := range t.nodes {
		if n.expr == nil {
			out.WriteString(n.text)
			continue
		}
		value, err := n.expr.eval(r)
		if err != nil {
			return "", err
		}
		text, ok := format(value)
		if !ok && mode == Strict {
			return "", r.fail(n.offset, NotPrintable, "a list or map can't be printed")
		}
		out.WriteString(text)
	}
	return out.String(), nil
}

type renderer struct {
	src  string
	data *Map
	mode Mode
}

func (r *renderer) fail(offset int, code, message string) error {
	return errorAt(r.src, offset, code, message)
}

// format turns a value into output. It returns false for lists and maps.
func format(value any) (string, bool) {
	text, ok := toText(value)
	if _, isString := value.(string); isString {
		// Provisional: SPEC §8 doesn't define the exact escapes yet, and
		// printing unescaped data would be unsafe in the meantime.
		text = html.EscapeString(text)
	}
	return text, ok
}

// toText is format without HTML escaping.
func toText(value any) (string, bool) {
	switch value := value.(type) {
	case nil:
		return "", true
	case bool:
		if value {
			return "true", true
		}
		return "false", true
	case float64:
		return formatNumber(value), true
	case string:
		return value, true
	}
	return "", false
}
