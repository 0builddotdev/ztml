// Package ztml is the Go implementation of the ztml template language.
// The rules are in ../SPEC.md; if this code disagrees with it, the code is wrong.
package ztml

import (
	"html"
	"strings"
)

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
		if n.path == nil {
			out.WriteString(n.text)
			continue
		}
		value, err := r.eval(n.path)
		if err != nil {
			return "", err
		}
		text, ok := format(value)
		if !ok && mode == Strict {
			return "", errorAt(t.src, n.path.offset, NotPrintable, "a list or map can't be printed")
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

func (r *renderer) eval(p *path) (any, error) {
	value, found := r.data.Get(p.name)
	if !found && !p.optional && r.mode == Strict {
		return nil, errorAt(r.src, p.offset, MissingValue, p.name+" was not supplied")
	}
	if value == nil && p.optional {
		return nil, nil
	}
	for _, s := range p.steps {
		key := s.key
		if s.keyPath != nil {
			var err error
			if key, err = r.eval(s.keyPath); err != nil {
				return nil, err
			}
		}
		value, found = lookup(value, key, s.dot)
		if !found && !s.optional && r.mode == Strict {
			return nil, errorAt(r.src, p.offset, MissingValue, "a value in this path is missing")
		}
		if value == nil && s.optional {
			return nil, nil
		}
	}
	return value, nil
}

// format turns a value into output. It returns false for lists and maps.
func format(value any) (string, bool) {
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
		// Provisional: SPEC §8 doesn't define the exact escapes yet, and
		// printing unescaped data would be unsafe in the meantime.
		return html.EscapeString(value), true
	}
	return "", false
}
