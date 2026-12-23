package ztml

import (
	"slices"
	"strings"
)

// data-zt-stack, data-zt-push and data-zt-once (SPEC §5.7).

// stack is a place in the output for everything that is pushed to it.
type stack struct {
	name   string
	offset int
}

type push struct {
	name  string
	nodes []node
}

func isStacking(name string) bool { return name == "data-zt-push" || name == "data-zt-stack" }

// movesMarkup returns whether the directive outputs markup that is written, and so
// checked, in another place, or the other way around (SPEC §6.2).
func movesMarkup(name string) bool {
	return isStacking(name) || name == "data-zt-render" || name == "data-zt-slot"
}

// excludes returns whether the directive name never fits on one element with other.
func excludes(name string, other attribute) bool {
	switch name {
	case "data-zt-stack":
		return true
	case "data-zt-push":
		return !other.isControlFlow() && other.name != "data-zt-once"
	case "data-zt-once":
		switch other.name {
		case "data-zt-fragment", "data-zt-snippet", "data-zt-fill", "data-zt-slot":
			return true
		}
	}
	return false
}

// ---- Rendering

// stacking is the state of the stacks in one render. A stack can be written before
// anything is pushed to it, so result puts the content in at the end.
type stacking struct {
	pushing int                         // how many data-zt-push are running
	pushed  map[string]*strings.Builder // by stack
	order   []string                    // the stacks in pushed
	places  []place                     // the stacks in the output
}

type place struct {
	name string
	at   int // where it is in the output
}

func (r *renderer) push(p *push) error {
	outer := r.out
	defer func() { r.out = outer; r.pushing-- }()
	r.out = &strings.Builder{}
	r.pushing++
	if err := r.nodes(p.nodes); err != nil {
		return err
	}
	if html := r.out.String(); html != "" {
		if r.pushed == nil {
			r.pushed = map[string]*strings.Builder{}
		}
		if r.pushed[p.name] == nil {
			r.pushed[p.name] = &strings.Builder{}
			r.order = append(r.order, p.name)
		}
		r.pushed[p.name].WriteString(html)
	}
	return nil
}

func (r *renderer) stack(s *stack) error {
	if r.pushing > 0 {
		return r.fail(s.offset, InvalidDirective, "a data-zt-stack can't be rendered inside a data-zt-push")
	}
	if !slices.ContainsFunc(r.places, func(p place) bool { return p.name == s.name }) {
		r.places = append(r.places, place{s.name, r.out.Len()})
	}
	return nil
}

func (r *renderer) result() Result {
	html := r.out.String()
	if len(r.places) == 0 && len(r.order) == 0 {
		return Result{HTML: html}
	}
	var out strings.Builder
	done := 0
	for _, p := range r.places {
		out.WriteString(html[done:p.at])
		if content := r.pushed[p.name]; content != nil {
			out.WriteString(content.String())
			delete(r.pushed, p.name)
		}
		done = p.at
	}
	out.WriteString(html[done:])
	result := Result{HTML: out.String()}
	for _, name := range r.order {
		if content, left := r.pushed[name]; left {
			result.Stacks = append(result.Stacks, Stack{name, content.String()})
		}
	}
	return result
}
