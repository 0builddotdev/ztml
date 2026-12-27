package ztml

import "strings"

// Template is a compiled template. It is never modified after Compile, so it
// can be rendered from several goroutines at once.
type Template struct {
	entry       *file
	plugins     []compiledPlugin
	hostFilters map[string]bool
}

// node is either literal text or, when expr is set, an {{ expression }}.
type node struct {
	text   string
	expr   expr
	offset int // where the expression starts in the source, for errors

	// An attribute value with {{ }} is one node with parts, because it has to be
	// checked as a whole.
	parts []node
	kind  attributeKind

	tag *startTag // the start tag of a directive element
	raw bool      // data-zt-html: the value of expr is output unescaped

	json *jsonScript

	assign string // @assign: the variable that the value of expr is stored in
	call   *call  // a fragment, data-zt-render or @layout
	slot   *slot
	push   *push
	stack  *stack

	// The first branch that applies is rendered: if/elsif/else or for/else.
	branches []branch
}

type compiler struct {
	src         string
	tokens      []token
	pos         int // everything before this is compiled; the rest is copied later
	nodes       []node
	file        *file
	appKeys     map[string]bool
	plugins     []compiledPlugin
	pluginOn    map[string]bool
	hostFilters map[string]bool
	scope       *names // what is declared at the current position
	hasProps    bool
	hasAssign   bool

	owner     *block  // the block that a slot here belongs to
	caller    *caller // what a data-zt-fill here belongs to, or nil
	layout    *caller // the @layout of the file, or nil
	prelude   []node  // the @assign before @layout
	hasOutput bool    // something other than whitespace and statements came before
}

// names are the declared variables, from the last one back.
type names struct {
	outer *names
	name  string
}

func (c *compiler) declare(name string) { c.scope = &names{c.scope, name} }

func (c *compiler) isDeclared(name string) bool {
	for n := c.scope; n != nil; n = n.outer {
		if n.name == name {
			return true
		}
	}
	return false
}

// block compiles tokens[from:to]. Tokens that are output unchanged need no code
// here: the next copyTo includes them.
func (c *compiler) block(from, to int) error {
	for i := from; i < to; i++ {
		var err error
		switch t := c.tokens[i]; t.kind {
		case textToken:
			err = c.text(t.start, t.end)
		case contentToken:
			err = c.special(t)
		case otherToken: // an end tag is never in the way: it ends the <noscript> here too
			if t.noscript && c.src[t.start+1] != '/' {
				err = c.checkNoscript(t.start, t.end, nil)
			}
		case commentToken:
			err = c.statement(t)
		case startTagToken:
			if t.tag.isDirective() {
				i, err = c.chain(i)
			} else {
				err = c.attributes(t.tag)
			}
		}
		if err != nil {
			return err
		}
	}
	return nil
}

// copyTo outputs the source from c.pos to end unchanged.
func (c *compiler) copyTo(end int) {
	if end <= c.pos {
		return
	}
	text := c.src[c.pos:end]
	c.pos = end
	c.nodes = append(c.nodes, node{text: text})
	if strings.Trim(text, whitespace) != "" {
		c.hasOutput = true
	}
}

// text compiles the {{ }} in src[from:to], which has no markup.
func (c *compiler) text(from, to int) error {
	for {
		start := c.nextInterpolation(from, to)
		if start < 0 {
			return nil
		}
		if start > 0 && c.src[start-1] == '<' {
			return c.fail(start, InvalidInterpolation, "a value after < could turn into a tag, so write &lt; instead")
		}
		c.copyTo(start)
		n, end, err := c.interpolation(start, to, false)
		if err != nil {
			return err
		}
		c.nodes = append(c.nodes, n)
		c.hasOutput = true
		c.pos, from = end, end
	}
}

// special compiles the inside of an element such as <script> or <title>.
func (c *compiler) special(t token) error {
	err := c.specialContent(t)
	if t.noscript {
		err = c.checkNoscript(t.start, t.end, err)
	}
	return err
}

func (c *compiler) specialContent(t token) error {
	name := t.tag.name
	if textElements[name] != nil {
		markup := c.nextMarkup(t.start, t.end)
		if err := c.text(t.start, markup); err != nil {
			return err
		}
		if markup < t.end {
			return c.fail(markup, SyntaxError, "<"+name+"> can only contain text, so write &lt; instead")
		}
		return nil
	}
	brace := c.nextInterpolation(t.start, t.end)
	if markup := c.nextMarkup(t.start, t.end); t.tag.inGraphic && markup < t.end && (brace < 0 || markup < brace) {
		return c.fail(markup, SyntaxError, "in <svg> and <math>, browsers can read this as a tag, also in <"+name+">")
	}
	comment := strings.Index(c.src[t.start:t.end], "<!--")
	if comment >= 0 && (brace < 0 || t.start+comment < brace) {
		return c.fail(t.start+comment, SyntaxError, "<!-- can't be used in <"+name+">")
	}
	if brace >= 0 {
		return c.fail(brace, InvalidInterpolation, "{{ }} can't be used in <"+name+">")
	}
	return nil
}

// statement compiles a statement comment and removes it.
func (c *compiler) statement(t token) error {
	if t.start > 0 && c.src[t.start-1] == '<' {
		return c.fail(t.start, SyntaxError, "write &lt; for the < before this comment")
	}
	bodyStart := t.start + len("<!--")
	bodyEnd, _ := commentEnd(c.src, bodyStart)
	unitStart, unitEnd, _ := wholeLines(c.src, t.start, t.end)
	c.copyTo(unitStart)
	p := &parser{c: c, source: source{src: c.src}, pos: bodyStart, end: bodyEnd}
	if err := p.statement(); err != nil {
		return err
	}
	c.pos = unitEnd
	return nil
}

// commentEnd returns where the text of a comment ends and where the comment
// itself ends, as browsers see it.
func commentEnd(src string, pos int) (bodyEnd, end int) {
	for _, short := range []string{">", "->"} {
		if strings.HasPrefix(src[pos:], short) {
			return pos, pos + len(short)
		}
	}
	for i := pos; i < len(src); i++ {
		for _, closing := range []string{"-->", "--!>"} {
			if strings.HasPrefix(src[i:], closing) {
				return i, i + len(closing)
			}
		}
	}
	return -1, -1
}

// wholeLines returns the unit of [start, end) (SPEC §5.2). If nothing but spaces
// and tabs shares its lines, that is those full lines, including the final line
// ending, and alone is true.
func wholeLines(src string, start, end int) (unitStart, unitEnd int, alone bool) {
	lineStart := len(strings.TrimRight(src[:start], " \t"))
	if lineStart > 0 && src[lineStart-1] != '\n' {
		return start, end, false
	}
	rest := strings.TrimLeft(src[end:], " \t")
	lineEnd := len(src) - len(rest)
	switch {
	case rest == "":
		return lineStart, lineEnd, true
	case strings.HasPrefix(rest, "\n"):
		return lineStart, lineEnd + 1, true
	case strings.HasPrefix(rest, "\r\n"):
		return lineStart, lineEnd + 2, true
	}
	return start, end, false
}

// interpolation parses the {{ }} at start, in text that ends at limit.
func (c *compiler) interpolation(start, limit int, needsJSON bool) (node, int, error) {
	from := start + len("{{")
	// Decode only as much as it takes to find the }}, because a lot of text can follow.
	var text source
	end, closed := 0, false
	for size := 50; end == len(text.src); size *= 2 {
		to := min(from+size, limit)
		text = decode(c.src, from, to)
		if end, closed = interpolationEnd(text.src, 0); to == limit {
			break
		}
	}
	if !closed {
		return node{}, 0, errorAt(c.src, start, SyntaxError, "{{ is never closed")
	}
	p := &parser{c: c, source: text, pos: 0, end: end}
	p.skipSpace()
	offset := p.at(p.pos)
	parsed, err := p.pipe()
	if needsJSON && err == nil && p.peek() == 0 && p.pos == p.end && !endsWithJSON(parsed) {
		return node{}, 0, c.fail(start, InvalidInterpolation, "end this value with | json to use it in JavaScript")
	}
	if err := p.finish(err); err != nil {
		return node{}, 0, err
	}
	return node{expr: parsed, offset: offset}, text.at(end + len("}}")), nil
}

// interpolationEnd finds the first }} outside a string literal. For an unclosed
// string it returns the place where the string breaks off, and the parser then
// reports that string.
func interpolationEnd(src string, pos int) (end int, closed bool) {
	var quote byte // 0 when outside a string
	for ; pos < len(src); pos++ {
		switch ch := src[pos]; {
		case quote == 0 && (ch == '"' || ch == '\''):
			quote = ch
		case quote == 0 && strings.HasPrefix(src[pos:], "}}"):
			return pos, true
		case quote == 0:
			// an ordinary character
		case ch == '\n' || ch == '\r':
			return pos, true
		case ch == quote:
			quote = 0
		case ch == '\\' && pos+1 < len(src) && src[pos+1] != '\n' && src[pos+1] != '\r':
			pos++
		}
	}
	return len(src), quote != 0
}
