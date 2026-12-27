// Package ztml is the Go implementation of the ztml template language.
// The rules are in ../SPEC.md; if this code disagrees with it, the code is wrong.
package ztml

import (
	"errors"
	"strings"
)

// SpecVersion is the version of the ztml spec that this engine implements
// (SPEC §2). It isn't the version of the engine itself.
const SpecVersion = "0.5.0-draft"

// Mode decides what happens to missing values and printed lists and maps
// (SPEC §4.6). The zero value is Strict.
type Mode int

const (
	Strict Mode = iota
	Lax
)

// Render runs the template with data, which is a map, a struct or a *Map. app holds
// the values of $app for this render. Both can be nil. SPEC §4.2 says how Go values
// are converted; a value that can't be is a *DataError. A mistake in the template is
// an *Error. If Options.Filters was non-empty when compiling, Render returns an
// error; use RenderWith instead.
func (t *Template) Render(data, app any, mode Mode) (Result, error) {
	return t.RenderWith(data, RenderOptions{App: app, Mode: mode})
}

// RenderBlock renders only the fragment or snippet with this name. inputs has
// the values of its inputs. If Options.Filters was non-empty when compiling,
// RenderBlock returns an error; use RenderWith with RenderOptions.Block instead.
func (t *Template) RenderBlock(name string, inputs, app any, mode Mode) (Result, error) {
	if err := checkHostFuncs(t.hostFilters, Funcs{}); err != nil {
		return Result{}, err
	}
	b := t.entry.blocks[name]
	if b == nil {
		return Result{}, errors.New("the template has no block " + name)
	}
	return render(b, inputs, app, mode, t.plugins, Funcs{})
}

// RenderWith renders the template (or a single block when opts.Block is set)
// with per-render host filter functions (SPEC §10).
func (t *Template) RenderWith(data any, opts RenderOptions) (Result, error) {
	if err := checkHostFuncs(t.hostFilters, opts.Funcs); err != nil {
		return Result{}, err
	}
	b := t.entry.body
	if opts.Block != "" {
		b = t.entry.blocks[opts.Block]
		if b == nil {
			return Result{}, errors.New("the template has no block " + opts.Block)
		}
	}
	return render(b, data, opts.App, opts.Mode, t.plugins, opts.Funcs)
}

// Result is the output of a render.
type Result struct {
	HTML string
	// Stacks is what data-zt-push added to stacks that aren't in the output, for
	// example because only a fragment was rendered. It is safe HTML too. Add it to
	// the response where it is needed, or it is lost.
	Stacks []Stack
}

// Stack is the content of one data-zt-stack.
type Stack struct{ Name, HTML string }

func render(b *block, data, app any, mode Mode, plugins []compiledPlugin, funcs Funcs) (Result, error) {
	values, err := bindMap("data", data)
	if err != nil {
		return Result{}, err
	}
	appValues, err := bindMap("app", app)
	if err != nil {
		return Result{}, err
	}
	r := &renderer{app: appValues, mode: mode, plugins: plugins, funcs: funcs, out: &strings.Builder{}, once: map[string]bool{}}
	if err := r.block(b, values, nil); err != nil {
		return Result{}, err
	}
	return r.result(), nil
}

type renderer struct {
	app     *Map
	mode    Mode
	plugins []compiledPlugin
	funcs   Funcs
	depth   int // how many data-zt-render and @layout are running
	out     *strings.Builder
	once    map[string]bool // the keys of data-zt-once that were rendered
	stacking
	environment
}

// binding is a variable with its value. Later ones hide earlier ones.
type binding struct {
	outer *binding
	name  string
	value any
}

func (r *renderer) set(name string, value any) { r.scope = &binding{r.scope, name, value} }

func (r *renderer) nodes(nodes []node) error {
	for _, n := range nodes {
		switch {
		case n.branches != nil:
			if err := r.branches(n.branches); err != nil {
				return err
			}
		case n.call != nil:
			if err := r.call(n.call); err != nil {
				return err
			}
		case n.slot != nil:
			if err := r.slot(n.slot); err != nil {
				return err
			}
		case n.push != nil:
			if err := r.push(n.push); err != nil {
				return err
			}
		case n.stack != nil:
			if err := r.stack(n.stack); err != nil {
				return err
			}
		case n.assign != "":
			value, err := n.expr.eval(r)
			if err != nil {
				return err
			}
			r.set(n.assign, value)
		case n.tag != nil:
			if err := r.startTag(n.tag); err != nil {
				return err
			}
		case n.json != nil:
			if err := r.jsonScript(n.json); err != nil {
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

func (r *renderer) variable(name string) (any, bool) {
	for b := r.scope; b != nil; b = b.outer {
		if b.name == name {
			return b.value, true
		}
	}
	return nil, false
}

func (r *renderer) fail(offset int, code, message string) error {
	return r.file.errorAt(offset, code, message)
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
