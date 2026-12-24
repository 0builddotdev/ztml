package ztml

import (
	"regexp"
	"slices"
	"strings"
)

// The HTML scanner (SPEC §6). It splits the template into text, comments and
// tags, which compile.go then turns into nodes.

const htmlSpace = "\t\n\f\r "

// markupStart is a < that starts a tag or comment. Any other < is text.
var markupStart = regexp.MustCompile(`<[A-Za-z/!?]`)

// Elements whose content isn't ordinary HTML (SPEC §6.2). The pattern finds the
// end of the content.
var (
	rawElements  = endTagPatterns("iframe", "noembed", "noframes", "script", "style", "xmp")
	textElements = endTagPatterns("textarea", "title")
)

// htmlInGraphics are the elements of an <svg> or <math> whose content browsers can
// read as HTML. There, /> closes nothing (SPEC §5.2).
var htmlInGraphics = map[string]bool{
	"foreignobject": true, "desc": true, "mi": true, "mo": true, "mn": true, "ms": true,
	"mtext": true, "annotation-xml": true,
}

func endTagPatterns(names ...string) map[string]*regexp.Regexp {
	patterns := map[string]*regexp.Regexp{}
	for _, name := range names {
		patterns[name] = endTagPattern(name)
	}
	return patterns
}

// endTagPattern doesn't use (?i), which would also match ſ for an s.
func endTagPattern(name string) *regexp.Regexp {
	pattern := "</"
	for _, ch := range name {
		pattern += "[" + string(ch) + strings.ToUpper(string(ch)) + "]"
	}
	return regexp.MustCompile(pattern + `[\t\n\f\r />]`)
}

func (c *compiler) fail(offset int, code, message string) error {
	return errorAt(c.src, offset, code, message)
}

// token is one piece of the template. The tokens cover the source without gaps.
type token struct {
	kind       tokenKind
	start, end int
	tag        *tag // for a startTag, and for the content of a special element
	noscript   bool // it is inside a <noscript>
}

type tokenKind int

const (
	textToken    tokenKind = iota
	contentToken           // the inside of a special element, such as <script>
	commentToken           // a statement comment; other comments are otherToken
	startTagToken
	otherToken // output unchanged
)

// scanner splits the template into tokens and finds the end tag of every
// directive element. It knows nothing about expressions.
type scanner struct {
	*compiler
	open      []openElement
	openNames map[string]int // how many of the open elements have this name
	strict    int            // how many of the open elements are strict
}

type openElement struct {
	tag      *tag
	noscript bool // it is a <noscript> or inside one
	html     bool // it is in htmlInGraphics or inside one that is
}

// scan stops at the first tag or comment that can't be read. The tokens before
// it are still compiled, because they may contain an earlier error.
func (s *scanner) scan() error {
	for pos := 0; pos < len(s.src); {
		next := s.nextMarkup(pos, len(s.src))
		if next > pos {
			s.add(token{kind: textToken, start: pos, end: next})
		}
		if next == len(s.src) {
			break
		}
		if err := s.markup(next); err != nil {
			return err
		}
		pos = s.tokens[len(s.tokens)-1].end
	}
	for _, e := range s.open {
		if e.tag.isStrict() {
			return s.fail(e.tag.start, SyntaxError, "<"+e.tag.name+"> has no end tag")
		}
	}
	return nil
}

func (s *scanner) add(t token) {
	t.noscript = len(s.open) > 0 && s.open[len(s.open)-1].noscript
	s.tokens = append(s.tokens, t)
}

// noscriptEnd finds the end tag that a browser with JavaScript sees. For it, the
// inside of a <noscript> is raw text (SPEC §6.2).
var noscriptEnd = endTagPattern("noscript")

// checkNoscript reports a </noscript> in src[from:to], a part of a <noscript> that
// isn't an end tag here. err is another error in that part, or nil. The first of
// them counts.
func (c *compiler) checkNoscript(from, to int, err error) error {
	found := noscriptEnd.FindStringIndex(c.src[from:to])
	if found == nil || err != nil && err.(*Error).offset <= from+found[0] {
		return err
	}
	return c.fail(from+found[0], SyntaxError, "this would end the <noscript> in a browser")
}

// nextMarkup returns the position of the first markup in src[from:to], or to.
func (c *compiler) nextMarkup(from, to int) int {
	if found := markupStart.FindStringIndex(c.src[from:to]); found != nil {
		return from + found[0]
	}
	return to
}

// nextInterpolation returns the position of the first {{ in src[from:to], or -1.
func (c *compiler) nextInterpolation(from, to int) int {
	if i := strings.Index(c.src[from:to], "{{"); i >= 0 {
		return from + i
	}
	return -1
}

// markup adds the comment, declaration or tag at start.
func (s *scanner) markup(start int) error {
	rest := s.src[start:]
	switch {
	case strings.HasPrefix(rest, "<!--"):
		return s.comment(start)
	case strings.HasPrefix(rest, "<![CDATA["):
		return s.fail(start, SyntaxError, "CDATA sections aren't supported")
	case rest[1] == '!' || rest[1] == '?':
		length := strings.IndexByte(rest, '>')
		if length < 0 {
			return s.fail(start, SyntaxError, "this is never closed")
		}
		s.add(token{kind: otherToken, start: start, end: start + length + 1})
		return nil
	case rest[1] == '/':
		return s.endTag(start)
	}
	return s.startTag(start)
}

func (s *scanner) comment(start int) error {
	bodyStart := start + len("<!--")
	bodyEnd, end := commentEnd(s.src, bodyStart)
	closed := bodyEnd >= 0
	if !closed {
		bodyEnd, end = len(s.src), len(s.src)
	}
	kind := otherToken
	if strings.HasPrefix(strings.TrimLeft(s.src[bodyStart:bodyEnd], whitespace), "@") {
		if !closed {
			return s.fail(start, SyntaxError, "comment is never closed")
		}
		kind = commentToken
	}
	s.add(token{kind: kind, start: start, end: end})
	return nil
}

func (s *scanner) endTag(start int) error {
	nameStart := start + len("</")
	if nameStart == len(s.src) || !isASCIILetter(s.src[nameStart]) {
		return s.fail(start, SyntaxError, "this end tag has no name")
	}
	nameEnd := s.skipUntil(nameStart, htmlSpace+"/>")
	end := s.skip(nameEnd, htmlSpace)
	if brace := s.nextInterpolation(nameStart, nameEnd); brace >= 0 {
		return s.fail(brace, InvalidInterpolation, "{{ }} can't be used in a tag name")
	}
	switch {
	case end == len(s.src):
		return s.fail(start, SyntaxError, "this tag is never closed")
	case strings.HasPrefix(s.src[end:], "{{"):
		return s.fail(end, InvalidInterpolation, "{{ }} can't be used in an end tag")
	case s.src[end] != '>':
		return s.fail(end, SyntaxError, "an end tag can't have attributes")
	}
	if err := s.close(start, asciiLower(s.src[nameStart:nameEnd])); err != nil {
		return err
	}
	s.add(token{kind: otherToken, start: start, end: end + 1})
	return nil
}

// close matches the end tag at start to an open element. Inside a strict element it
// has to be the innermost one. Elsewhere, as in ordinary HTML, it may
// leave elements such as <p> unclosed, or match nothing.
func (s *scanner) close(start int, name string) error {
	if s.strict > 0 {
		t := s.open[len(s.open)-1].tag
		if t.name != name {
			message := "expected </" + t.name + "> before </" + name + ">"
			if t.slash >= 0 {
				message += ", because /> doesn't close a <" + t.name + "> here"
			}
			return s.fail(start, SyntaxError, message)
		}
		if t.isDirective() {
			t.endTag = len(s.tokens)
		}
		if t.isStrict() {
			s.strict--
		}
		s.pop()
		return nil
	}
	if s.openNames[name] > 0 {
		for s.pop() != name {
		}
	}
	return nil
}

func (s *scanner) push(e openElement) {
	s.open = append(s.open, e)
	s.openNames[e.tag.name]++
}

// pop removes the innermost open element and returns its name.
func (s *scanner) pop() string {
	last := len(s.open) - 1
	name := s.open[last].tag.name
	s.open = s.open[:last]
	s.openNames[name]--
	return name
}

var voidElements = map[string]bool{
	"area": true, "base": true, "br": true, "col": true, "embed": true, "hr": true, "img": true,
	"input": true, "link": true, "meta": true, "source": true, "track": true, "wbr": true,
}

func (s *scanner) startTag(start int) error {
	t := &tag{start: start}
	var parent openElement
	if len(s.open) > 0 {
		parent = s.open[len(s.open)-1]
		t.inNoscript = parent.noscript
		t.inGraphic = parent.tag.isGraphic()
	}
	err := s.scanTag(t)
	index := len(s.tokens)
	s.add(token{kind: startTagToken, start: start, end: t.end, tag: t})
	if t.name == "frameset" {
		return s.fail(start, SyntaxError, "<frameset> can't be used, because browsers ignore most tags in it")
	}
	if err != nil {
		return err
	}
	if voidElements[t.name] {
		t.endTag = index
		return nil
	}

	special := rawElements[t.name]
	if special == nil {
		special = textElements[t.name]
	}
	if t.slash >= 0 {
		closesItself := false
		switch t.name {
		case "svg", "math":
			closesItself = true
		case "template", "foreignobject", "noscript":
		default:
			closesItself = t.inGraphic && !parent.html && special == nil
		}
		if closesItself {
			t.endTag = index
			return nil
		}
		if special != nil || t.isDirective() || t.name == "noscript" {
			return s.fail(t.slash, SyntaxError, "<"+t.name+"> needs a separate end tag here")
		}
	}
	s.push(openElement{t, parent.noscript || t.name == "noscript", parent.html || htmlInGraphics[t.name]})
	if t.isStrict() {
		s.strict++
	}
	if special != nil {
		found := special.FindStringIndex(s.src[t.end:])
		if found == nil {
			return s.fail(start, SyntaxError, "<"+t.name+"> has no end tag")
		}
		s.add(token{kind: contentToken, start: t.end, end: t.end + found[0], tag: t})
	}
	return nil
}

// ---- Start tags

type tag struct {
	name       string // in lower case
	attributes []attribute
	start, end int
	nameEnd    int
	slash      int  // where the / of a final /> is, or -1
	inNoscript bool // it is somewhere inside a <noscript>
	inGraphic  bool // it is somewhere inside an <svg> or <math>, also in a <foreignObject>
	endTag     int  // for a directive element: the index of its last token
}

func (t *tag) isDirective() bool {
	return slices.ContainsFunc(t.attributes, attribute.isDirective)
}

// isGraphic returns whether what is in t is somewhere inside an <svg> or <math>.
func (t *tag) isGraphic() bool { return t.inGraphic || t.name == "svg" || t.name == "math" }

// isStrict returns whether t needs an end tag, and so does everything in it. For the
// ones without directives, ztml and browsers could otherwise disagree about where they
// end (SPEC §6.2).
func (t *tag) isStrict() bool {
	return t.isDirective() || t.name == "noscript" || t.name == "svg" || t.name == "math"
}

type attribute struct {
	name                 string // in lower case
	start, nameEnd, end  int
	equals               int // where the = is, or -1
	quoted               bool
	valueStart, valueEnd int  // without the quotes; equal if there is no value
	broken               bool // the value has an error that scanTag returned
}

// isDirective is false for an unknown data-zt- name, which is always an error.
func (a attribute) isDirective() bool {
	switch a.name {
	case "data-zt-class", "data-zt-html", "data-zt-fragment", "data-zt-snippet", "data-zt-render",
		"data-zt-slot", "data-zt-fill", "data-zt-json", "data-zt-json-merge",
		"data-zt-once", "data-zt-push", "data-zt-stack":
		return true
	}
	return a.isControlFlow() || strings.HasPrefix(a.name, bindPrefix)
}

func (a attribute) isControlFlow() bool {
	switch a.name {
	case "data-zt-if", "data-zt-elsif", "data-zt-else", "data-zt-unless", "data-zt-for":
		return true
	}
	return false
}

func (a attribute) isJSON() bool { return a.name == "data-zt-json" || a.name == "data-zt-json-merge" }

// scanTag reads a start tag into t. It stops at the first problem, and t then
// holds the attributes before it.
func (c *compiler) scanTag(t *tag) error {
	nameStart := t.start + len("<")
	pos := c.skipUntil(nameStart, htmlSpace+"/>")
	t.name = asciiLower(c.src[nameStart:pos])
	t.nameEnd, t.slash = pos, -1
	t.end, t.endTag = len(c.src), len(c.src)
	if brace := c.nextInterpolation(nameStart, pos); brace >= 0 {
		return c.fail(brace, InvalidInterpolation, "{{ }} can't be used in a tag name")
	}
	for {
		pos = c.skip(pos, htmlSpace+"/")
		if pos == len(c.src) {
			return c.unclosed(t)
		}
		if c.src[pos] == '>' {
			if c.src[pos-1] == '/' && !t.endsWithValue(pos) {
				t.slash = pos - 1
			}
			t.end = pos + 1
			return nil
		}
		var err error
		if pos, err = c.scanAttribute(t, pos); err != nil {
			return err
		}
	}
}

// endsWithValue tells <title a=b/>, where the / belongs to the value, from
// <title a="b"/>.
func (t *tag) endsWithValue(pos int) bool {
	n := len(t.attributes)
	return n > 0 && t.attributes[n-1].valueEnd == pos
}

// scanAttribute reads the attribute at start and returns where it ends.
func (c *compiler) scanAttribute(t *tag, start int) (int, error) {
	pos := start
	for ; pos < len(c.src) && strings.IndexByte(htmlSpace+"/>=", c.src[pos]) < 0; pos++ {
		if strings.HasPrefix(c.src[pos:], "{{") {
			return 0, c.fail(pos, InvalidInterpolation, "{{ }} only works inside a quoted attribute value")
		}
		if strings.IndexByte(`"'<`, c.src[pos]) >= 0 {
			return 0, c.fail(pos, SyntaxError, "this character can't be used here in a tag")
		}
	}
	if pos == start {
		return 0, c.fail(pos, SyntaxError, "there is no attribute name before this =")
	}
	a := attribute{name: asciiLower(c.src[start:pos]), start: start, nameEnd: pos, end: pos, equals: -1}

	equals := c.skip(pos, htmlSpace)
	if equals == len(c.src) || c.src[equals] != '=' {
		t.attributes = append(t.attributes, a)
		return pos, nil
	}
	a.equals = equals
	pos = c.skip(equals+1, htmlSpace)
	if pos == len(c.src) {
		return 0, c.unclosed(t)
	}
	switch quote := c.src[pos]; quote {
	case '>':
		// The attribute itself still counts: it may be an unknown directive.
		a.broken = true
		t.attributes = append(t.attributes, a)
		return 0, c.fail(pos, SyntaxError, "the attribute value is missing")
	case '"', '\'':
		a.quoted = true
		a.valueStart = pos + 1
		a.valueEnd = c.skipUntil(a.valueStart, string(quote))
		if a.valueEnd == len(c.src) {
			return 0, c.unclosed(t)
		}
		pos = a.valueEnd + 1
	default:
		a.valueStart = pos
		a.valueEnd = c.skipUntil(pos, htmlSpace+">")
		if brace := c.nextInterpolation(a.valueStart, a.valueEnd); brace >= 0 {
			if less := strings.IndexByte(c.src[pos:brace], '<'); less >= 0 && t.inNoscript && !strings.HasPrefix(a.name, "data-zt-") {
				return 0, c.lessInNoscript(pos + less)
			}
			a.broken = true
			a.valueStart, a.valueEnd = 0, 0 // treat it as an attribute without a value
			t.attributes = append(t.attributes, a)
			return 0, c.fail(brace, InvalidInterpolation, "put quotes around this attribute value")
		}
		pos = a.valueEnd
	}
	a.end = pos
	t.attributes = append(t.attributes, a)
	return pos, nil
}

func (c *compiler) unclosed(t *tag) error {
	return c.fail(t.start, SyntaxError, "this tag is never closed")
}

// lessInNoscript is the error for a < in an attribute value inside a <noscript>. A
// browser with JavaScript sees no attributes there, only text until the next
// </noscript, and printed values could complete one (SPEC §6.2).
func (c *compiler) lessInNoscript(offset int) error {
	return c.fail(offset, SyntaxError, "write &lt; for a < in an attribute inside <noscript>")
}

// isEndTag returns whether an end tag of the element name starts at pos. It may have a
// mistake after the name.
func (c *compiler) isEndTag(pos int, name string) bool {
	rest, found := strings.CutPrefix(c.src[pos:], "</")
	return found && len(rest) > len(name) && asciiLower(rest[:len(name)]) == name &&
		strings.IndexByte(htmlSpace+"/>", rest[len(name)]) >= 0
}

// ---- Characters

// skip returns the first position from pos whose character isn't in set.
func (c *compiler) skip(pos int, set string) int {
	for pos < len(c.src) && strings.IndexByte(set, c.src[pos]) >= 0 {
		pos++
	}
	return pos
}

// skipUntil returns the first position from pos whose character is in set.
func (c *compiler) skipUntil(pos int, set string) int {
	for pos < len(c.src) && strings.IndexByte(set, c.src[pos]) < 0 {
		pos++
	}
	return pos
}

func isASCIILetter(ch byte) bool { return isLetter(ch) && ch != '_' }

// asciiLower leaves non-ASCII letters alone, as HTML does.
func asciiLower(s string) string {
	return strings.Map(func(ch rune) rune {
		if 'A' <= ch && ch <= 'Z' {
			return ch + 'a' - 'A'
		}
		return ch
	}, s)
}
