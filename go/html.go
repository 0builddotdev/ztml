package ztml

import (
	"regexp"
	"strings"
)

// The HTML scanner (SPEC §6). It splits the template into text, comments and
// tags, and copies them to the output unchanged. Only {{ }} and statement
// comments are replaced.

const htmlSpace = "\t\n\f\r "

// markupStart is a < that starts a tag or comment. Any other < is text.
var markupStart = regexp.MustCompile(`<[A-Za-z/!?]`)

// Elements whose content isn't ordinary HTML (SPEC §6.2). The pattern finds the
// end of the content.
var (
	rawElements  = endTagPatterns("iframe", "noembed", "noframes", "script", "style", "xmp")
	textElements = endTagPatterns("textarea", "title")
)

func endTagPatterns(names ...string) map[string]*regexp.Regexp {
	patterns := map[string]*regexp.Regexp{}
	for _, name := range names {
		patterns[name] = regexp.MustCompile(`(?i)</` + name + `[\t\n\f\r />]`)
	}
	return patterns
}

func (c *compiler) fail(offset int, code, message string) error {
	return errorAt(c.src, offset, code, message)
}

// document compiles the whole template. Each step moves c.pos forward.
func (c *compiler) document() error {
	for c.pos < len(c.src) {
		next := c.nextMarkup(c.pos, len(c.src))
		if err := c.text(c.pos, next); err != nil {
			return err
		}
		if c.pos = next; next == len(c.src) {
			break
		}
		if err := c.markup(next); err != nil {
			return err
		}
	}
	return nil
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

// text compiles src[from:to], which has no markup.
func (c *compiler) text(from, to int) error {
	for {
		start := c.nextInterpolation(from, to)
		if start < 0 {
			c.addText(from, to)
			return nil
		}
		if start > 0 && c.src[start-1] == '<' {
			return c.fail(start, InvalidInterpolation, "a value after < could turn into a tag, so write &lt; instead")
		}
		c.addText(from, start)
		n, end, err := c.interpolation(start, to)
		if err != nil {
			return err
		}
		c.nodes = append(c.nodes, n)
		c.hasOutput = true
		from = end
	}
}

// markup compiles the comment, declaration or tag at start.
func (c *compiler) markup(start int) error {
	rest := c.src[start:]
	switch {
	case strings.HasPrefix(rest, "<!--"):
		return c.comment(start)
	case strings.HasPrefix(rest, "<![CDATA["):
		return c.fail(start, SyntaxError, "CDATA sections aren't supported")
	case rest[1] == '!' || rest[1] == '?':
		length := strings.IndexByte(rest, '>')
		if length < 0 {
			return c.fail(start, SyntaxError, "this is never closed")
		}
		c.copyTo(start + length + 1)
		return nil
	case rest[1] == '/':
		return c.endTag(start)
	}
	return c.startTag(start)
}

// copyTo outputs the source from c.pos to end unchanged.
func (c *compiler) copyTo(end int) {
	c.addText(c.pos, end)
	c.pos = end
}

func (c *compiler) endTag(start int) error {
	nameStart := start + len("</")
	if nameStart == len(c.src) || !isASCIILetter(c.src[nameStart]) {
		return c.fail(start, SyntaxError, "this end tag has no name")
	}
	nameEnd := c.skipUntil(nameStart, htmlSpace+"/>")
	end := c.skip(nameEnd, htmlSpace)
	if brace := c.nextInterpolation(nameStart, nameEnd); brace >= 0 {
		return c.fail(brace, InvalidInterpolation, "{{ }} can't be used in a tag name")
	}
	switch {
	case end == len(c.src):
		return c.fail(start, SyntaxError, "this tag is never closed")
	case strings.HasPrefix(c.src[end:], "{{"):
		return c.fail(end, InvalidInterpolation, "{{ }} can't be used in an end tag")
	case c.src[end] != '>':
		return c.fail(end, SyntaxError, "an end tag can't have attributes")
	}
	c.copyTo(end + 1)
	return nil
}

func (c *compiler) startTag(start int) error {
	// The tag is scanned to its end first, because "this tag is never closed"
	// has an earlier position than any error inside it.
	t := &tag{start: start}
	scanErr := c.scanTag(t)
	if e, ok := scanErr.(*Error); ok && e.offset == start {
		return scanErr
	}
	contentEnd := -1
	endTag := rawElements[t.name]
	if endTag == nil {
		endTag = textElements[t.name]
	}
	if scanErr == nil && endTag != nil {
		found := endTag.FindStringIndex(c.src[t.end:])
		if found == nil {
			return c.fail(start, SyntaxError, "<"+t.name+"> has no end tag")
		}
		contentEnd = t.end + found[0]
	}

	for _, a := range t.attributes {
		if strings.HasPrefix(a.name, "data-zt-") {
			return c.fail(a.start, UnknownDirective, "there is no directive "+a.name)
		}
		if c.nextInterpolation(a.valueStart, a.valueEnd) < 0 {
			continue
		}
		c.copyTo(a.valueStart)
		if err := c.attributeValue(t.name, a); err != nil {
			return err
		}
		c.pos = a.valueEnd
	}
	if scanErr != nil {
		return scanErr
	}
	c.copyTo(t.end)

	switch {
	case rawElements[t.name] != nil:
		return c.rawContent(t, contentEnd)
	case textElements[t.name] != nil:
		return c.textContent(t, contentEnd)
	}
	return nil
}

// rawContent copies the content of an element such as <script>.
func (c *compiler) rawContent(t *tag, end int) error {
	brace := c.nextInterpolation(t.end, end)
	comment := strings.Index(c.src[t.end:end], "<!--")
	if comment >= 0 && (brace < 0 || t.end+comment < brace) {
		return c.fail(t.end+comment, SyntaxError, "<!-- can't be used in <"+t.name+">")
	}
	if brace >= 0 {
		return c.fail(brace, InvalidInterpolation, "{{ }} can't be used in <"+t.name+">")
	}
	c.copyTo(end)
	return nil
}

// textContent compiles the content of <title> or <textarea>.
func (c *compiler) textContent(t *tag, end int) error {
	markup := c.nextMarkup(t.end, end)
	if err := c.text(t.end, markup); err != nil {
		return err
	}
	if markup < end {
		return c.fail(markup, SyntaxError, "<"+t.name+"> can only contain text, so write &lt; instead")
	}
	c.pos = end
	return nil
}

// ---- Start tags

type tag struct {
	name       string // in lower case
	attributes []attribute
	start, end int
}

type attribute struct {
	name                 string // in lower case
	start                int
	valueStart, valueEnd int // without the quotes; equal if there is no value
}

// scanTag reads a start tag into t. It stops at the first problem, and t then
// holds the attributes before it.
func (c *compiler) scanTag(t *tag) error {
	nameStart := t.start + len("<")
	pos := c.skipUntil(nameStart, htmlSpace+"/>")
	t.name = asciiLower(c.src[nameStart:pos])
	if brace := c.nextInterpolation(nameStart, pos); brace >= 0 {
		return c.fail(brace, InvalidInterpolation, "{{ }} can't be used in a tag name")
	}
	for {
		pos = c.skip(pos, htmlSpace+"/")
		if pos == len(c.src) {
			return c.unclosed(t)
		}
		if c.src[pos] == '>' {
			isSpecial := rawElements[t.name] != nil || textElements[t.name] != nil
			if isSpecial && c.src[pos-1] == '/' && !t.endsWithValue(pos) {
				return c.fail(pos-1, SyntaxError, "<"+t.name+"> needs a separate end tag")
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
	a := attribute{name: asciiLower(c.src[start:pos]), start: start}

	equals := c.skip(pos, htmlSpace)
	if equals == len(c.src) || c.src[equals] != '=' {
		t.attributes = append(t.attributes, a)
		return pos, nil
	}
	pos = c.skip(equals+1, htmlSpace)
	if pos == len(c.src) {
		return 0, c.unclosed(t)
	}
	switch quote := c.src[pos]; quote {
	case '>':
		return 0, c.fail(pos, SyntaxError, "the attribute value is missing")
	case '"', '\'':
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
			// The attribute itself still counts: it may be an unknown directive.
			a.valueEnd = a.valueStart
			t.attributes = append(t.attributes, a)
			return 0, c.fail(brace, InvalidInterpolation, "put quotes around this attribute value")
		}
		pos = a.valueEnd
	}
	t.attributes = append(t.attributes, a)
	return pos, nil
}

func (c *compiler) unclosed(t *tag) error {
	return c.fail(t.start, SyntaxError, "this tag is never closed")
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
