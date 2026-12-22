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
}

type compiler struct {
	src       string
	nodes     []node
	declared  map[string]bool
	hasProps  bool
	hasOutput bool // something other than whitespace and statements came before
}

// Compile parses a template. It reads the source once from left to right and
// stops at the first statement or {{ }} with an error.
func Compile(src string) (*Template, error) {
	c := &compiler{src: src, declared: map[string]bool{}}
	pos := 0
	for pos < len(src) {
		next := pos + indexOrEnd(src[pos:], "{{", "<!--")
		if next == len(src) {
			c.addText(pos, next)
			break
		}
		var err error
		if src[next] == '{' {
			c.addText(pos, next)
			pos, err = c.interpolation(next)
		} else {
			pos, err = c.comment(pos, next)
		}
		if err != nil {
			return nil, err
		}
	}
	return &Template{src: src, nodes: c.nodes}, nil
}

// indexOrEnd returns the first index of a or b in s, or len(s).
func indexOrEnd(s, a, b string) int {
	first := len(s)
	for _, needle := range []string{a, b} {
		if i := strings.Index(s, needle); i >= 0 && i < first {
			first = i
		}
	}
	return first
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

// comment handles the comment at start, and the plain text between textStart
// and start. It returns the position to continue from.
func (c *compiler) comment(textStart, start int) (int, error) {
	bodyStart := start + len("<!--")
	length := strings.Index(c.src[bodyStart:], "-->")
	body := c.src[bodyStart:]
	if length >= 0 {
		body = body[:length]
	}
	isStatement := strings.HasPrefix(strings.TrimLeft(body, whitespace), "@")

	if !isStatement {
		end := len(c.src)
		if length >= 0 {
			end = bodyStart + length + len("-->")
		}
		c.addText(textStart, end)
		return end, nil
	}

	if length < 0 {
		return 0, errorAt(c.src, start, SyntaxError, "comment is never closed")
	}
	bodyEnd := bodyStart + length
	cutFrom, cutTo := wholeLines(c.src, start, bodyEnd+len("-->"))
	c.addText(textStart, cutFrom)
	p := &parser{c: c, pos: bodyStart, end: bodyEnd}
	if err := p.statement(); err != nil {
		return 0, err
	}
	return cutTo, nil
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

func (c *compiler) interpolation(start int) (int, error) {
	bodyStart := start + len("{{")
	end, closed := interpolationEnd(c.src, bodyStart)
	if !closed {
		return 0, errorAt(c.src, start, SyntaxError, "{{ is never closed")
	}
	p := &parser{c: c, pos: bodyStart, end: end}
	p.skipSpace()
	offset := p.pos
	parsed, err := p.pipe()
	if err == nil && p.peek() != 0 {
		err = p.unexpected()
	}
	if err := p.earliest(err); err != nil {
		return 0, err
	}
	c.nodes = append(c.nodes, node{expr: parsed, offset: offset})
	c.hasOutput = true
	return end + len("}}"), nil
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
