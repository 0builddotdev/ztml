package ztml

import (
	"strconv"
	"strings"
)

// Template is a compiled template. It is never modified after Compile, so it
// can be rendered from several goroutines at once.
type Template struct {
	src   string
	nodes []node
}

// node is either literal text or, when path is set, a {{ path }}.
type node struct {
	text string
	path *path
}

// path is a declared name followed by lookups, such as user.posts[0]?.title.
type path struct {
	offset   int // where the path starts in the source, for errors
	name     string
	optional bool // the name is followed by ?
	steps    []step
}

type step struct {
	key      any   // a string or float64, unless keyPath is set
	keyPath  *path // for a[b.c]
	dot      bool  // .key rather than [key]
	optional bool  // the step is followed by ?
}

var reservedWords = map[string]bool{
	"true": true, "false": true, "nil": true, "empty": true, "and": true,
	"or": true, "not": true, "contains": true, "in": true,
}

type compiler struct {
	src       string
	nodes     []node
	declared  map[string]bool
	hasProps  bool
	hasOutput bool // something other than whitespace and statements came before
}

// Compile parses a template. It reads the source once from left to right and
// stops at the first error, which is also the one with the earliest position.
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
	parsed, err := p.path()
	if err != nil {
		return 0, err
	}
	if p.skipSpace(); p.pos < p.end {
		return 0, p.unexpected()
	}
	c.nodes = append(c.nodes, node{path: parsed})
	c.hasOutput = true
	return end + len("}}"), nil
}

// interpolationEnd finds the first }} outside a string literal. If the file
// ends inside a string, it reports closed with the end of the file, and the
// parser then reports the unclosed string.
func interpolationEnd(src string, pos int) (end int, closed bool) {
	var quote byte // 0 when outside a string
	for ; pos < len(src); pos++ {
		switch ch := src[pos]; {
		case quote != 0 && ch == '\\':
			pos++
		case quote != 0 && ch == quote:
			quote = 0
		case quote == 0 && (ch == '"' || ch == '\''):
			quote = ch
		case quote == 0 && strings.HasPrefix(src[pos:], "}}"):
			return pos, true
		}
	}
	return len(src), quote != 0
}

const whitespace = " \t\r\n"

// parser reads the inside of one {{ }} or statement comment.
type parser struct {
	c   *compiler
	pos int
	end int // where the closing }} or --> is
}

func (p *parser) skipSpace() {
	for p.pos < p.end && strings.IndexByte(whitespace, p.c.src[p.pos]) >= 0 {
		p.pos++
	}
}

// peek returns the next character after whitespace, or 0 at the end.
func (p *parser) peek() byte {
	p.skipSpace()
	if p.pos >= p.end {
		return 0
	}
	return p.c.src[p.pos]
}

// accept consumes the next character if it is ch.
func (p *parser) accept(ch byte) bool {
	if p.peek() != ch {
		return false
	}
	p.pos++
	return true
}

func (p *parser) fail(offset int, code, message string) error {
	return errorAt(p.c.src, offset, code, message)
}

// unexpected reports the token at the current position.
func (p *parser) unexpected() error {
	if p.pos >= p.end {
		return p.fail(p.pos, SyntaxError, "something is missing here")
	}
	return p.fail(p.pos, SyntaxError, "unexpected "+strconv.QuoteRune([]rune(p.c.src[p.pos:p.end])[0]))
}

func isWordChar(ch byte, first bool) bool {
	return ch == '_' || 'a' <= ch && ch <= 'z' || 'A' <= ch && ch <= 'Z' ||
		!first && '0' <= ch && ch <= '9'
}

// word reads [A-Za-z_][A-Za-z0-9_]*, or returns "" without moving.
func (p *parser) word() string {
	start := p.pos
	for p.pos < p.end && isWordChar(p.c.src[p.pos], p.pos == start) {
		p.pos++
	}
	return p.c.src[start:p.pos]
}

// name reads a variable name and returns it with its offset.
func (p *parser) name() (string, int, error) {
	p.skipSpace()
	start := p.pos
	name := p.word()
	if name == "" {
		return "", start, p.unexpected()
	}
	if reservedWords[name] {
		return "", start, p.fail(start, SyntaxError, name+" is a reserved word")
	}
	return name, start, nil
}

func (p *parser) statement() error {
	p.skipSpace()
	at := p.pos
	p.pos++ // the @
	if name := p.word(); name != "props" {
		return p.fail(at, SyntaxError, "unknown statement @"+name)
	}
	if p.c.hasProps {
		return p.fail(at, InvalidProps, "a file can have only one @props")
	}
	if p.c.hasOutput {
		return p.fail(at, InvalidProps, "@props must come before any output")
	}
	p.c.hasProps = true

	for {
		name, offset, err := p.name()
		if err != nil {
			return err
		}
		if p.c.declared[name] {
			return p.fail(offset, DuplicateDeclaration, name+" is already declared")
		}
		p.c.declared[name] = true
		if !p.accept(',') {
			break
		}
	}
	if p.skipSpace(); p.pos < p.end {
		return p.unexpected()
	}
	return nil
}

func (p *parser) path() (*path, error) {
	name, offset, err := p.name()
	if err != nil {
		return nil, err
	}
	if !p.c.declared[name] {
		return nil, p.fail(offset, UndeclaredVariable, name+" is not declared in @props")
	}
	result := &path{offset: offset, name: name, optional: p.accept('?')}
	for {
		var next step
		switch {
		case p.accept('.'):
			p.skipSpace()
			key := p.word()
			if key == "" {
				return nil, p.unexpected()
			}
			next = step{key: key, dot: true}
		case p.accept('['):
			if next, err = p.bracketKey(); err != nil {
				return nil, err
			}
			if !p.accept(']') {
				return nil, p.unexpected()
			}
		default:
			return result, nil
		}
		next.optional = p.accept('?')
		result.steps = append(result.steps, next)
	}
}

func (p *parser) bracketKey() (step, error) {
	switch ch := p.peek(); {
	case ch == '"' || ch == '\'':
		key, err := p.stringLiteral(ch)
		return step{key: key}, err
	case ch == '-' || '0' <= ch && ch <= '9':
		key, err := p.integerLiteral()
		return step{key: key}, err
	}
	keyPath, err := p.path()
	return step{keyPath: keyPath}, err
}

func (p *parser) integerLiteral() (float64, error) {
	start := p.pos
	if p.c.src[p.pos] == '-' {
		p.pos++
	}
	digits := p.pos
	for p.pos < p.end && '0' <= p.c.src[p.pos] && p.c.src[p.pos] <= '9' {
		p.pos++
	}
	if p.pos == digits {
		return 0, p.fail(start, SyntaxError, "- must be followed by digits")
	}
	// The only possible error is a number too large for a double. That gives
	// infinity, which as an index is simply out of range.
	f, _ := strconv.ParseFloat(p.c.src[start:p.pos], 64)
	return f, nil
}

var escapes = map[byte]byte{'\\': '\\', '"': '"', '\'': '\'', 'n': '\n', 'r': '\r', 't': '\t'}

func (p *parser) stringLiteral(quote byte) (string, error) {
	start := p.pos
	var value strings.Builder
	for p.pos++; p.pos < p.end; p.pos++ {
		ch := p.c.src[p.pos]
		if ch == quote {
			p.pos++
			return value.String(), nil
		}
		if ch == '\\' {
			p.pos++
			if p.pos >= p.end {
				break
			}
			escaped, ok := escapes[p.c.src[p.pos]]
			if !ok {
				return "", p.fail(start, SyntaxError, "string has an invalid escape")
			}
			ch = escaped
		}
		value.WriteByte(ch)
	}
	return "", p.fail(start, SyntaxError, "string is never closed")
}
