// Package ztml is the Go implementation of the ztml template language.
// The rules are in ../SPEC.md; if this code disagrees with it, the code is wrong.
package ztml

import "strings"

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
	if err := r.nodes(t.nodes); err != nil {
		return "", err
	}
	return r.out.String(), nil
}

type renderer struct {
	src  string
	data *Map
	mode Mode
	loop *iteration // the innermost loop, or nil
	out  strings.Builder
}

func (r *renderer) nodes(nodes []node) error {
	for _, n := range nodes {
		switch {
		case n.branches != nil:
			if err := r.branches(n.branches); err != nil {
				return err
			}
		case n.tag != nil:
			if err := r.startTag(n.tag); err != nil {
				return err
			}
		case n.raw:
			if err := r.rawHTML(n); err != nil {
				return err
			}
		case n.parts != nil:
			text, err := r.attribute(n)
			if err != nil {
				return err
			}
			r.out.WriteString(text)
		case n.expr != nil:
			printed, err := r.print(n)
			if err != nil {
				return err
			}
			r.out.WriteString(htmlEscaper.Replace(printed.text))
		default:
			r.out.WriteString(n.text)
		}
	}
	return nil
}

// variable looks in the loops first, from the inside out, and then in the data.
func (r *renderer) variable(name string) (any, bool) {
	for l := r.loop; l != nil; l = l.outer {
		switch name {
		case l.name:
			return l.item, true
		case "forloop":
			return l.forloop, true
		}
	}
	return r.data.Get(name)
}

func (r *renderer) fail(offset int, code, message string) error {
	return errorAt(r.src, offset, code, message)
}

type printed struct {
	text     string // not escaped yet
	isString bool
}

// print evaluates an {{ expression }} and turns the result into text.
func (r *renderer) print(n node) (printed, error) {
	value, err := n.expr.eval(r)
	if err != nil {
		return printed{}, err
	}
	text, ok := toText(value)
	if !ok && r.mode == Strict {
		return printed{}, r.fail(n.offset, NotPrintable, "a list or map can't be printed")
	}
	_, isString := value.(string)
	return printed{text, isString}, nil
}

// toText turns a value into text. It returns false for lists and maps.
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
