package ztml

import (
	"regexp"
	"strings"
)

// jsScanner reads the JavaScript of an on* attribute up to each {{, to make sure
// that the value lands in code and not in a string or comment (SPEC §8.5).
//
// It refuses what it can't be sure about, such as a / that could be a division
// or the start of a regular expression.
type jsScanner struct {
	state   jsState
	quote   byte   // the quote that ends the string
	problem string // for jsRefused
}

type jsState int

const (
	jsCode jsState = iota
	jsString
	jsLineComment
	jsBlockComment
	jsRefused // no {{ }} is allowed from here on
)

var anyReference = regexp.MustCompile(strings.TrimPrefix(refPattern.String(), "^"))

// looseReference is an & that browsers may decode although SPEC §6.4 doesn't.
// It is matched against text whose supported references are blanked out.
var looseReference = regexp.MustCompile(`&(?:#|[A-Za-z][A-Za-z0-9]*;|(?:quot|lt|gt|amp|QUOT|LT|GT|AMP)(?:[^A-Za-z0-9=]|$))`)

// read reads src[from:to], the text before the next {{. It returns why a value
// can't be printed there, or "".
func (s *jsScanner) read(src string, from, to int) string {
	unsupported := anyReference.ReplaceAllStringFunc(src[from:to], func(ref string) string {
		if _, ok := reference(refPattern.FindStringSubmatch(ref)); ok {
			return " "
		}
		return ref
	})
	if looseReference.MatchString(unsupported) {
		s.refuse("write the & before this {{ }} as &amp;, or use a reference that ztml supports")
	}
	text := decode(src, from, to).src
	for i := 0; i < len(text) && s.state != jsRefused; {
		i += s.step(text[i:])
	}
	switch {
	case s.state == jsRefused:
		return s.problem
	case s.state == jsString:
		return "leave out the quotes around this {{ }}, because json adds its own"
	case s.state != jsCode:
		return "{{ }} can't be used in a JavaScript comment"
	case strings.HasSuffix(text, "-"):
		return "write a space after the -, because the value could be negative"
	}
	return ""
}

// step reads the start of text, and returns how many bytes that was.
func (s *jsScanner) step(text string) int {
	lineBreak := lineBreakLength(text)
	switch s.state {
	case jsString:
		switch {
		case text[0] == '\\' && len(text) > 1 && lineBreakLength(text[1:]) == 0:
			return 2
		case text[0] == s.quote:
			s.state = jsCode
		case lineBreak > 0:
			s.refuse("a JavaScript string before this {{ }} is never closed")
		}
	case jsLineComment:
		if lineBreak > 0 {
			s.state = jsCode
			return lineBreak
		}
	case jsBlockComment:
		if strings.HasPrefix(text, "*/") {
			s.state = jsCode
			return 2
		}
	case jsCode:
		switch {
		case text[0] == '\'' || text[0] == '"':
			s.state, s.quote = jsString, text[0]
		case strings.HasPrefix(text, "//"):
			s.state = jsLineComment
			return 2
		case strings.HasPrefix(text, "/*"):
			s.state = jsBlockComment
			return 2
		case text[0] == '/', text[0] == '`', strings.HasPrefix(text, "#!"), strings.HasPrefix(text, "<!--"), strings.HasPrefix(text, "-->"):
			s.refuse("{{ }} can't come after a division, regular expression, `template`, #! or HTML comment here, so call a function from a script instead")
		}
	}
	return 1
}

func (s *jsScanner) refuse(problem string) {
	if s.state != jsRefused {
		s.state, s.problem = jsRefused, problem
	}
}

// lineBreakLength is 0 if text doesn't start with a JavaScript line break.
func lineBreakLength(text string) int {
	for _, lineBreak := range []string{"\n", "\r", "\u2028", "\u2029"} {
		if strings.HasPrefix(text, lineBreak) {
			return len(lineBreak)
		}
	}
	return 0
}

// endsWithJSON is true for x | json, but not for (x | json).
func endsWithJSON(e expr) bool {
	f, ok := e.(*filterExpr)
	return ok && f.name == "json"
}
