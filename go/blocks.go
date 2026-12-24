package ztml

import (
	"regexp"
	"strings"
)

// Blocks: files, fragments and snippets, and data-zt-render (SPEC §5.6).

// maxDepth is how many data-zt-render may be running inside each other.
const maxDepth = 100

// block is markup with declared inputs. It sees no other variables.
type block struct {
	file   *file
	inputs []input
	slots  []*slot // those written in it, but not in a block inside it
	nodes  []node
}

// input is a declared input with its default value, or a value that a caller
// passes to one.
type input struct {
	name   string
	offset int
	value  expr // nil for a declared input without a default
}

// call renders a block with the values of its inputs.
type call struct {
	target *block // for data-zt-render, set by link
	args   []input
	fills  []*fill

	// These are for data-zt-render and @layout only. A fragment has them empty.
	path, name string // path is "" for a block in the same file
	offset     int    // where the target is written
}

func (c *call) isRender() bool { return c.path != "" || c.name != "" }

// ---- Parsing

var (
	blockName     = regexp.MustCompile(`^[A-Za-z_][A-Za-z0-9_-]*`)
	targetPattern = regexp.MustCompile(`^([A-Za-z0-9_-][A-Za-z0-9_.-]*(?:/[A-Za-z0-9_-][A-Za-z0-9_.-]*)*)(?:#([A-Za-z_][A-Za-z0-9_-]*))?$`)
)

func (p *parser) blockName() (string, error) {
	p.skipSpace()
	name := blockName.FindString(p.rest())
	if name == "" {
		return "", p.unexpected()
	}
	p.pos += len(name)
	return name, nil
}

// blockHeader reads a name and then a list of inputs. On an error it returns the
// inputs before it.
func (p *parser) blockHeader(list func() ([]input, error)) (name string, offset int, inputs []input, err error) {
	p.skipSpace()
	offset = p.pos
	if name, err = p.blockName(); err != nil || !p.accept(",") {
		return name, offset, nil, err
	}
	inputs, err = list()
	return name, offset, inputs, err
}

// renderCall reads the value of a data-zt-render.
func (p *parser) renderCall() (*call, error) {
	quote := p.peek() // skips spaces
	start := p.pos
	result := &call{offset: p.at(start)}
	var err error
	if quote == '"' || quote == '\'' {
		var target string
		if target, err = p.stringLiteral(); err != nil {
			return nil, err
		}
		match := targetPattern.FindStringSubmatch(target)
		if match == nil {
			return nil, p.fail(start, SyntaxError, "this isn't a valid path, such as 'ui/table' or 'ui/table#row'")
		}
		result.path, result.name = match[1], match[2]
	} else if result.name, err = p.blockName(); err != nil {
		return nil, err
	}
	if p.accept(",") {
		result.args, err = p.arguments()
	}
	return result, err
}

// declarations reads the inputs of a @props or data-zt-snippet, and declares
// each one for the defaults after it.
func (p *parser) declarations() ([]input, error) {
	return p.inputs(func(in *input, hasValue bool) error {
		var err error
		if hasValue {
			in.value, err = p.or()
		}
		if err == nil {
			p.c.declare(in.name)
		}
		return err
	})
}

// arguments reads the inputs that a data-zt-fragment or data-zt-render passes.
// A name alone passes the variable with that name.
func (p *parser) arguments() ([]input, error) {
	return p.inputs(func(in *input, hasValue bool) error {
		var err error
		if hasValue {
			in.value, err = p.or()
		} else {
			in.value = &postfixExpr{offset: p.at(in.offset), head: p.variable(in.name, in.offset)}
		}
		return err
	})
}

func (p *parser) inputs(value func(in *input, hasValue bool) error) ([]input, error) {
	var inputs []input
	seen := map[string]bool{}
	for {
		name, offset, err := p.name()
		if err != nil {
			return inputs, err
		}
		if seen[name] {
			return inputs, p.fail(offset, DuplicateDeclaration, name+" is already in this list")
		}
		seen[name] = true
		in := input{name: name, offset: offset}
		if err := value(&in, p.accept(":")); err != nil {
			return inputs, err
		}
		in.offset = p.at(offset)
		inputs = append(inputs, in)
		if !p.accept(",") {
			return inputs, nil
		}
	}
}

// ---- Compiling

// blockScope declares the inputs of a fragment, snippet or fill. For the first
// two, they are the only variables. outside is the scope around the element. It ignores
// errors, because directive reports them when it gets to the attribute.
func (c *compiler) blockScope(a attribute, outside *names) {
	c.scope = nil
	var inputs []input
	if a.quoted {
		p := c.directiveParser(a)
		list := p.names
		switch a.name {
		case "data-zt-fragment":
			list = p.arguments
		case "data-zt-snippet":
			list = p.declarations
		}
		_, _, inputs, _ = p.blockHeader(list)
	}
	c.scope = nil
	if a.name == "data-zt-fill" {
		c.scope = outside
		if c.caller != nil {
			c.scope = c.caller.scope
		}
	}
	for _, in := range inputs {
		c.declare(in.name)
	}
}

// define compiles the value of a data-zt-fragment or data-zt-snippet.
func (c *compiler) define(p *parser, d *directives, isSnippet bool) error {
	list := p.arguments
	if isSnippet {
		list = p.declarations
	}
	name, offset, inputs, err := p.blockHeader(list)
	if c.file.blocks[name] != nil { // name is "" if it has a mistake itself
		err = p.fail(offset, DuplicateDeclaration, "this file already has a block named "+name)
	}
	if err := p.finish(err); err != nil {
		return err
	}
	d.block = &block{file: c.file, inputs: inputs}
	d.isSnippet = isSnippet
	if !isSnippet {
		d.args = inputs
		d.block.inputs = nil
		for _, in := range inputs {
			d.block.inputs = append(d.block.inputs, input{name: in.name, offset: in.offset})
		}
	}
	c.file.blocks[name] = d.block
	return nil
}

// ---- Linking

// link finds the target of every data-zt-render in f, and checks its inputs.
func (f *file) link(files map[string]*file) error {
	var first *Error
	report := func(offset int, code, message string) {
		if first == nil || offset < first.offset {
			first = f.errorAt(offset, code, message)
		}
	}
	if f.runsOn && f.openEnd >= 0 {
		report(f.openEnd, SyntaxError, "this would run into the markup after it where this file is rendered")
	}
	for _, c := range f.calls {
		target := f
		if c.path != "" {
			target = files[c.path]
		}
		if target != nil {
			c.target = target.block(c.name)
		}
		if c.target == nil {
			report(c.offset, UnknownBlock, "there is no block "+strings.TrimPrefix(c.path+"#"+c.name, "#"))
			continue
		}
		for _, in := range c.target.inputs {
			if in.value == nil && !has(c.args, in.name) {
				report(c.offset, MissingInput, "the input "+in.name+" is missing")
			}
		}
		c.checkFills(report)
		for _, arg := range c.args {
			if !has(c.target.inputs, arg.name) {
				report(arg.offset, UnknownInput, "this block has no input "+arg.name)
			}
		}
	}
	if first != nil {
		return first
	}
	return nil
}

func has(inputs []input, name string) bool {
	for _, in := range inputs {
		if in.name == name {
			return true
		}
	}
	return false
}

// ---- Rendering

func (r *renderer) call(c *call) error {
	if c.isRender() {
		if r.depth == maxDepth {
			return r.fail(c.offset, LimitExceeded, "more than 100 blocks are rendered inside each other")
		}
		r.depth++
		defer func() { r.depth-- }()
	}
	values, err := r.arguments(c.args)
	if err != nil {
		return err
	}
	return r.block(c.target, values, &filled{c, r.environment})
}

func (r *renderer) arguments(args []input) (*Map, error) {
	values := NewMap()
	for _, arg := range args {
		value, err := arg.value.eval(r)
		if err != nil {
			return nil, err
		}
		values.Set(arg.name, value)
	}
	return values, nil
}

// block renders b with only its inputs as variables. Values without an input are
// ignored.
func (r *renderer) block(b *block, values *Map, from *filled) error {
	outer := r.environment
	defer func() { r.environment = outer }()
	r.environment = environment{file: b.file, filled: from}
	for _, in := range b.inputs {
		value, found := values.Get(in.name)
		if !found && in.value != nil {
			var err error
			if value, err = in.value.eval(r); err != nil {
				return err
			}
			found = true
		}
		if found {
			r.set(in.name, value)
		}
	}
	return r.nodes(b.nodes)
}
