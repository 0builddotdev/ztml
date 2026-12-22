package ztml

import (
	"slices"
	"strings"
)

// Directive elements, conditions and loops (SPEC §5.2).

// branch is one element of an if/elsif/else or for/else chain. A lone element is
// a chain of one.
type branch struct {
	loop   *loop
	cond   expr // nil if there is none
	negate bool // data-zt-unless
	nodes  []node
}

type loop struct {
	name       string
	collection operand
	params     []loopParam // limit and offset, in the order they are written
	reversed   bool
}

type loopParam struct {
	name  string
	value operand
}

// operand is an expression whose value the loop checks itself.
type operand struct {
	expr   expr
	offset int // where it starts in the source, for errors
}

// ---- Compiling

// role says what an element can be in a chain. It comes from the first
// directive; any that don't fit with it are errors.
type role struct{ isBranch, takesElsif, takesElse bool }

func roleOf(t *tag) role {
	has := map[string]bool{}
	first := ""
	for _, a := range t.attributes {
		if a.isControlFlow() {
			has[a.name] = true
			if first == "" {
				first = a.name
			}
		}
	}
	isLoop := has["data-zt-for"]
	switch {
	case first == "data-zt-else":
		return role{isBranch: true}
	case first == "data-zt-elsif", has["data-zt-if"] && !isLoop:
		return role{isBranch: first == "data-zt-elsif", takesElsif: true, takesElse: true}
	}
	return role{takesElse: isLoop && !has["data-zt-if"] && !has["data-zt-unless"]}
}

// element is a directive element with the part of the source that it stands for.
type element struct {
	*tag
	first              int // index of its start tag
	unitStart, unitEnd int
}

// chain compiles the directive element at tokens[i] and the branches after it.
// It returns the index of the last token it used.
func (c *compiler) chain(i int) (int, error) {
	elements := c.chainElements(i)
	last := elements[len(elements)-1]
	c.copyTo(elements[0].unitStart)
	c.hasOutput = true

	outer := c.nodes
	var branches []branch
	for n, e := range elements {
		c.nodes, c.pos = nil, e.unitStart
		b, err := c.branch(e, n > 0)
		if err != nil {
			return 0, err
		}
		b.nodes = c.nodes
		branches = append(branches, b)
	}
	c.nodes = append(outer, node{branches: branches})
	c.pos = last.unitEnd
	return last.endTag, nil
}

// chainElements finds the elements that belong together, starting at tokens[i].
func (c *compiler) chainElements(i int) []element {
	var elements []element
	allAlone := true // on their own lines
	for {
		t := c.tokens[i].tag
		e := element{tag: t, first: i, unitStart: t.start, unitEnd: len(c.src)}
		if t.endTag < len(c.tokens) {
			end := c.tokens[t.endTag].end
			var alone bool
			e.unitStart, e.unitEnd, alone = wholeLines(c.src, t.start, end)
			allAlone = allAlone && alone
		}
		elements = append(elements, e)

		i = t.endTag + 1
		if i < len(c.tokens) && c.tokens[i].kind == textToken &&
			strings.Trim(c.src[c.tokens[i].start:c.tokens[i].end], htmlSpace) == "" {
			i++
		}
		if i >= len(c.tokens) || c.tokens[i].kind != startTagToken {
			break
		}
		before, next := roleOf(t), roleOf(c.tokens[i].tag)
		if !next.isBranch || !before.takesElse || next.takesElsif && !before.takesElsif {
			break
		}
	}
	if !allAlone {
		for n, e := range elements {
			elements[n].unitStart = e.start
			if e.endTag < len(c.tokens) {
				elements[n].unitEnd = c.tokens[e.endTag].end
			}
		}
	}
	return elements
}

// branch compiles one element into c.nodes. follows is true when it comes after
// another branch, as elsif and else have to.
func (c *compiler) branch(e element, follows bool) (branch, error) {
	if e.start > 0 && c.src[e.start-1] == '<' {
		return branch{}, c.fail(e.start, SyntaxError, "write &lt; for the < before this tag")
	}
	b := branch{}
	directives := &directives{branch: &b, follows: follows}
	depth := len(c.loops)
	// The loop variable is known in the whole tag, even before data-zt-for.
	for _, a := range e.attributes {
		if a.name == "data-zt-for" && a.quoted {
			if name, ok := c.loopVariable(a); ok {
				directives.loopName = name
				c.loops = append(c.loops, name)
			}
			break
		}
	}

	isTemplate := e.name == "template"
	if isTemplate {
		tagStart, tagEnd, _ := wholeLines(c.src, e.start, e.end)
		c.copyTo(max(tagStart, e.unitStart))
		if _, err := c.startTag(e, directives); err != nil {
			return b, err
		}
		c.pos = tagEnd // the tag itself isn't output
	} else {
		c.copyTo(e.start)
		tag, err := c.startTag(e, directives)
		if err != nil {
			return b, err
		}
		c.nodes = append(c.nodes, node{tag: tag})
		c.pos = e.end
	}

	if directives.html != nil {
		if err := c.rawHTML(e, *directives.html); err != nil {
			return b, err
		}
	} else if err := c.block(e.first+1, min(e.endTag, len(c.tokens))); err != nil {
		return b, err
	}
	c.loops = c.loops[:depth]
	if isTemplate && e.endTag < len(c.tokens) {
		end := c.tokens[e.endTag]
		if c.src[end.start-1] == '<' {
			return b, c.fail(end.start, SyntaxError, "write &lt; for the < before this tag")
		}
		tagStart, tagEnd, _ := wholeLines(c.src, end.start, end.end)
		c.copyTo(tagStart)
		c.pos = tagEnd
	}
	c.copyTo(e.unitEnd)
	return b, nil
}

// directives collects what the directives of one start tag say.
type directives struct {
	*branch
	follows  bool
	loopName string   // "" if data-zt-for has no valid variable
	seen     []string // the conditions and loops so far

	bind  *operand // the data-zt-bind that was compiled last
	class *operand
	html  *operand
}

// directive checks one directive and compiles its value.
func (c *compiler) directive(a attribute, d *directives) error {
	if a.isControlFlow() {
		d.seen = append(d.seen, a.name)
	}

	switch {
	case a.name == "data-zt-else":
		if a.equals >= 0 {
			return c.fail(a.equals, SyntaxError, "data-zt-else has no value")
		}
		return nil
	case a.broken:
		return nil // scanTag has reported it
	case a.equals < 0:
		return c.fail(a.start, SyntaxError, a.name+" needs a value")
	case !a.quoted:
		return c.fail(a.valueStart, SyntaxError, "put quotes around this value")
	}

	p := c.directiveParser(a)
	if a.name == "data-zt-for" {
		// The clause itself is outside the loop.
		inside := c.loops
		if d.loopName != "" {
			c.loops = c.loops[:len(c.loops)-1]
		}
		var err error
		d.loop, err = p.loop()
		c.loops = inside
		return p.finish(err)
	}

	value, err := p.operand(p.pipe)
	switch a.name {
	case "data-zt-class":
		d.class = &value
	case "data-zt-html":
		d.html = &value
	case "data-zt-if", "data-zt-elsif", "data-zt-unless":
		d.cond = value.expr
		d.negate = a.name == "data-zt-unless"
	default:
		d.bind = &value
	}
	return p.finish(err)
}

// allows returns whether this condition or loop fits with the ones before it.
func (d *directives) allows(name string) bool {
	if len(d.seen) == 0 {
		return name != "data-zt-elsif" && name != "data-zt-else" || d.follows
	}
	isCondition := func(name string) bool { return name == "data-zt-if" || name == "data-zt-unless" }
	return len(d.seen) == 1 &&
		(isCondition(name) && d.seen[0] == "data-zt-for" || name == "data-zt-for" && isCondition(d.seen[0]))
}

func (c *compiler) directiveParser(a attribute) *parser {
	text := decode(c.src, a.valueStart, a.valueEnd)
	p := &parser{c: c, source: text, end: len(text.src)}
	if brace := bracesOutsideString(text.src); brace >= 0 {
		p.report(brace, InvalidInterpolation, "this is already an expression, so leave out the {{ }}")
	}
	return p
}

func bracesOutsideString(src string) int {
	var quote byte // 0 when outside a string
	for i := 0; i < len(src); i++ {
		switch ch := src[i]; {
		case quote == 0 && strings.HasPrefix(src[i:], "{{"):
			return i
		case quote == 0 && (ch == '"' || ch == '\''):
			quote = ch
		case quote != 0 && (ch == '\n' || ch == '\r'):
			return -1
		case quote != 0 && ch == '\\':
			if i+1 < len(src) && src[i+1] != '\n' && src[i+1] != '\r' {
				i++
			}
		case ch == quote:
			quote = 0
		}
	}
	return -1
}

// loopVariable reads the start of a data-zt-for. It returns false if that part
// has an error.
func (c *compiler) loopVariable(a attribute) (string, bool) {
	name, err := c.directiveParser(a).loopStart()
	return name, err == nil
}

func (p *parser) loopStart() (string, error) {
	name, offset, err := p.name()
	if err != nil {
		return "", err
	}
	if name == "forloop" {
		return "", p.fail(offset, SyntaxError, "forloop can't be used as the loop variable")
	}
	if !p.keyword("in") {
		return "", p.unexpected()
	}
	return name, nil
}

// loop reads the value of a data-zt-for.
func (p *parser) loop() (*loop, error) {
	name, err := p.loopStart()
	if err != nil {
		return nil, err
	}
	l := &loop{name: name}
	if l.collection, err = p.operand(p.pipe); err != nil {
		return nil, err
	}
	seen := map[string]bool{}
	for {
		p.skipSpace()
		start := p.pos
		word := p.word()
		isParam := word == "limit" || word == "offset" || word == "reversed"
		if !isParam || seen[word] {
			p.pos = start // finish reports anything that is left
			return l, nil
		}
		seen[word] = true
		if word == "reversed" {
			l.reversed = true
			continue
		}
		if err := p.expect(":"); err != nil {
			return nil, err
		}
		value, err := p.operand(p.or)
		if err != nil {
			return nil, err
		}
		l.params = append(l.params, loopParam{word, value})
	}
}

func (p *parser) operand(parse func() (expr, error)) (operand, error) {
	p.skipSpace()
	offset := p.at(p.pos)
	parsed, err := parse()
	return operand{parsed, offset}, err
}

// ---- Rendering

// iteration is one round of a loop.
type iteration struct {
	outer   *iteration
	name    string
	item    any
	forloop *Map
}

// branches renders the first branch that applies.
func (r *renderer) branches(branches []branch) error {
	for _, b := range branches {
		if b.loop != nil {
			items, err := r.items(b.loop)
			if err != nil {
				return err
			}
			if len(items) > 0 {
				return r.repeat(b, items)
			}
			continue
		}
		if done, err := r.branch(b); done || err != nil {
			return err
		}
	}
	return nil
}

// branch renders b if its condition holds, and returns whether it did.
func (r *renderer) branch(b branch) (bool, error) {
	if b.cond != nil {
		value, err := b.cond.eval(r)
		if err != nil || truthy(value) == b.negate {
			return false, err
		}
	}
	return true, r.nodes(b.nodes)
}

func (r *renderer) repeat(b branch, items []any) error {
	outer := r.loop
	defer func() { r.loop = outer }()
	for i, item := range items {
		forloop := NewMap()
		forloop.Set("index", float64(i+1))
		forloop.Set("index0", float64(i))
		forloop.Set("first", i == 0)
		forloop.Set("last", i == len(items)-1)
		forloop.Set("length", float64(len(items)))
		r.loop = &iteration{outer: outer, name: b.loop.name, item: item, forloop: forloop}
		if _, err := r.branch(b); err != nil {
			return err
		}
	}
	return nil
}

// items evaluates a data-zt-for up to the list of items to repeat for.
func (r *renderer) items(l *loop) ([]any, error) {
	value, err := l.collection.expr.eval(r)
	if err != nil {
		return nil, err
	}
	var items []any
	switch value := value.(type) {
	case nil:
	case []any:
		items = value
	case *Map:
		for _, key := range value.keys {
			items = append(items, []any{key, value.values[key]})
		}
	default:
		return nil, r.fail(l.collection.offset, TypeError, "only a list or map can be looped over")
	}

	offset, limit := 0, len(items)
	for _, param := range l.params {
		value, err := param.value.expr.eval(r)
		if err != nil {
			return nil, err
		}
		n, ok := isSafeInteger(value)
		if !ok {
			return nil, r.fail(param.value.offset, TypeError, param.name+" must be a whole number")
		}
		if n < 0 {
			return nil, r.fail(param.value.offset, ValueError, param.name+" can't be negative")
		}
		count := int(min(n, float64(len(items))))
		if param.name == "offset" {
			offset = count
		} else {
			limit = count
		}
	}
	items = items[offset:]
	items = items[:min(limit, len(items))]
	if l.reversed {
		items = slices.Clone(items)
		slices.Reverse(items)
	}
	return items, nil
}
