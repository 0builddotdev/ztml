package ztml

import "strings"

// Slots, the markup that fills them, and layouts (SPEC §5.6).

// slot is a place in a block that a caller can fill. The unnamed slot has the
// name "".
type slot struct {
	name     string
	args     []input // what it hands to the fill
	fallback []node
}

// fill is what a caller puts in a slot. It sees the variables of the place where
// it is written, and its inputs.
type fill struct {
	name   string
	offset int
	inputs []input
	nodes  []node
}

// caller is a data-zt-render or @layout whose fills are being compiled.
type caller struct {
	call  *call
	scope *names // what its fills can see
}

func (c *call) fill(name string) *fill {
	for _, f := range c.fills {
		if f.name == name {
			return f
		}
	}
	return nil
}

// ---- Compiling

// slot reads the value of a data-zt-slot.
func (p *parser) slot() (*slot, error) {
	name, _, args, err := p.blockHeader(p.arguments)
	return &slot{name: name, args: args}, err
}

// fill reads the value of a data-zt-fill.
func (p *parser) fill() (*fill, error) {
	name, offset, inputs, err := p.blockHeader(p.names)
	return &fill{name: name, offset: p.at(offset), inputs: inputs}, err
}

// names reads the inputs of a data-zt-fill, which have no values.
func (p *parser) names() ([]input, error) {
	return p.inputs(func(in *input, hasValue bool) error {
		if hasValue {
			p.pos-- // back to the :
			return p.unexpected()
		}
		return nil
	})
}

// setContent makes nodes the content for the unnamed slot, unless there is
// nothing in it that could be output.
func (c *call) setContent(nodes []node) {
	for _, n := range nodes {
		isSpace := n.text != "" && strings.Trim(n.text, htmlSpace) == ""
		if !isSpace && n.assign == "" {
			c.fills = append(c.fills, &fill{offset: c.offset, nodes: nodes})
			return
		}
	}
}

// layout compiles an @layout. The rest of the file fills the slots of the layout.
func (p *parser) layout(at int) error {
	c := p.c
	switch {
	case c.layout != nil:
		return p.fail(at, InvalidLayout, "a file can have only one @layout")
	case c.hasOutput:
		return p.fail(at, InvalidLayout, "@layout must come before any output")
	}
	if quote := p.peek(); quote != '"' && quote != '\'' {
		return p.unexpected()
	}
	layout, err := p.renderCall()
	if err := p.finish(err); err != nil {
		return err
	}
	c.file.calls = append(c.file.calls, layout)
	c.layout = &caller{layout, c.scope}
	c.caller = c.layout
	for _, n := range c.nodes {
		if n.assign != "" {
			c.prelude = append(c.prelude, n)
		}
	}
	c.nodes = nil
	return nil
}

// ---- Linking

// checkFills reports fills that don't fit the slots of the target.
func (c *call) checkFills(report func(offset int, code, message string)) {
	for _, f := range c.fills {
		found := false
		for _, s := range c.target.slots {
			if s.name != f.name {
				continue
			}
			found = true
			for _, in := range f.inputs {
				if !has(s.args, in.name) {
					report(in.offset, UnknownInput, "the slot "+f.name+" doesn't pass "+in.name)
				}
			}
		}
		if !found && f.name == "" {
			report(f.offset, UnknownSlot, "this block has no unnamed slot for the content here")
		} else if !found {
			report(f.offset, UnknownSlot, "this block has no slot "+f.name)
		}
	}
}

// ---- Rendering

// environment is everything that depends on where markup is written.
type environment struct {
	file   *file // for errors
	scope  *binding
	filled *filled // what the caller of the current block supplied, or nil
}

// filled is a call with the environment that its fills are rendered in.
type filled struct {
	call *call
	environment
}

func (r *renderer) slot(s *slot) error {
	outer := r.environment
	defer func() { r.environment = outer }()
	var f *fill
	if r.filled != nil {
		f = r.filled.call.fill(s.name)
	}
	if f == nil {
		return r.nodes(s.fallback)
	}
	values, err := r.arguments(s.args)
	if err != nil {
		return err
	}
	r.environment = r.filled.environment
	for _, in := range f.inputs {
		value, _ := values.Get(in.name)
		r.set(in.name, value)
	}
	return r.nodes(f.nodes)
}
