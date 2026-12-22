package ztml

import "strings"

// Template is a compiled template. It is never modified after Compile, so it
// can be rendered from several goroutines at once.
type Template struct {
	src   string
	nodes []node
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
}

type compiler struct {
	src       string
	pos       int
	nodes     []node
	declared  map[string]bool
	hasProps  bool
	hasOutput bool // something other than whitespace and statements came before
}

// Compile parses a template. It reads the source once from left to right and
// stops at the first statement or {{ }} with an error.
func Compile(src string) (*Template, error) {
	c := &compiler{src: src, declared: map[string]bool{}}
	if err := c.document(); err != nil {
		return nil, err
	}
	return &Template{src: src, nodes: c.nodes}, nil
}

func (c *compiler) addText(from, to int) {
	if from >= to {
		return
	}
	text := c.src[from:to]
	c.nodes = append(c.nodes, node{text: text})
	if strings.Trim(text, whitespace) != "" {
		c.hasOutput = true
	}
}

// comment handles the comment at start.
func (c *compiler) comment(start int) error {
	bodyStart := start + len("<!--")
	bodyEnd, end := commentEnd(c.src, bodyStart)
	closed := bodyEnd >= 0
	if !closed {
		bodyEnd, end = len(c.src), len(c.src)
	}
	if !strings.HasPrefix(strings.TrimLeft(c.src[bodyStart:bodyEnd], whitespace), "@") {
		c.addText(start, end)
		c.pos = end
		return nil
	}
	if !closed {
		return errorAt(c.src, start, SyntaxError, "comment is never closed")
	}
	if start > 0 && c.src[start-1] == '<' {
		return errorAt(c.src, start, SyntaxError, "write &lt; for the < before this comment")
	}
	cutFrom, cutTo := wholeLines(c.src, start, end)
	c.trim(start - cutFrom)
	p := &parser{c: c, source: source{src: c.src}, pos: bodyStart, end: bodyEnd}
	if err := p.statement(); err != nil {
		return err
	}
	c.pos = cutTo
	return nil
}

// trim removes n characters from the end of the last text node.
func (c *compiler) trim(n int) {
	if n > 0 {
		last := &c.nodes[len(c.nodes)-1]
		last.text = last.text[:len(last.text)-n]
	}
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

// wholeLines widens [start, end) to its full lines, including the final line
// ending, if nothing but spaces and tabs shares those lines.
func wholeLines(src string, start, end int) (int, int) {
	lineStart := strings.LastIndexByte(src[:start], '\n') + 1
	if strings.Trim(src[lineStart:start], " \t") != "" {
		return start, end
	}
	rest := strings.TrimLeft(src[end:], " \t")
	lineEnd := len(src) - len(rest)
	switch {
	case rest == "":
		return lineStart, lineEnd
	case strings.HasPrefix(rest, "\n"):
		return lineStart, lineEnd + 1
	case strings.HasPrefix(rest, "\r\n"):
		return lineStart, lineEnd + 2
	}
	return start, end
}

// interpolation parses the {{ }} at start, in text that ends at limit.
func (c *compiler) interpolation(start, limit int) (node, int, error) {
	from := start + len("{{")
	text := decode(c.src, from, limit)
	end, closed := interpolationEnd(text.src, 0)
	if !closed {
		return node{}, 0, errorAt(c.src, start, SyntaxError, "{{ is never closed")
	}
	p := &parser{c: c, source: text, pos: 0, end: end}
	p.skipSpace()
	offset := p.at(p.pos)
	parsed, err := p.pipe()
	// Not peek() != 0, because the template itself can contain a NUL character.
	if p.skipSpace(); err == nil && p.pos < p.end {
		err = p.unexpected()
	}
	if err := p.earliest(err); err != nil {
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
