package ztml

import (
	"regexp"
	"strings"
)

// Escaping (SPEC §8).

var htmlEscaper = strings.NewReplacer("&", "&amp;", "<", "&lt;", ">", "&gt;", `"`, "&#34;", "'", "&#39;")

// What is output instead of an unsafe value.
const (
	refusedURL = "about:invalid#ztml"
	refusedCSS = "ztml-invalid"
)

// attributeKind is how an attribute value with {{ }} is checked (SPEC §8.2).
type attributeKind int

const (
	plainAttribute attributeKind = iota // HTML escaping is enough
	urlAttribute
	styleAttribute
	jsAttribute
	unsafeAttribute // data isn't allowed
)

func kindOf(element, name string) attributeKind {
	switch {
	case strings.HasPrefix(name, "on"):
		return jsAttribute
	case name == "srcdoc":
		return unsafeAttribute
	case element == "animate" || element == "set":
		switch name {
		case "by", "from", "to", "values":
			return unsafeAttribute
		}
	case element == "object" && name == "data":
		return urlAttribute
	}
	switch name {
	case "action", "formaction", "href", "src", "xlink:href":
		return urlAttribute
	case "style":
		return styleAttribute
	}
	return plainAttribute
}

// attributeValue compiles the value of a static attribute of t. When checkRefs
// is true, unsupported character references (§6.4) in its literal text are a
// syntax-error (§9.3).
func (c *compiler) attributeValue(t *tag, a attribute, checkRefs bool) (node, error) {
	first := c.nextInterpolation(a.valueStart, a.valueEnd)
	checkText := func(from, to int) error {
		less := -1
		if t.inNoscript {
			less = strings.IndexByte(c.src[from:to], '<')
		}
		ref := -1
		if checkRefs {
			ref = firstUnsupportedRef(c.src, from, to)
		}
		if less >= 0 && (ref < 0 || from+less < ref) {
			return c.lessInNoscript(from + less)
		}
		if ref >= 0 {
			return c.fail(ref, SyntaxError, "this character reference isn't supported here")
		}
		return nil
	}
	textEnd := first
	if first < 0 {
		textEnd = a.valueEnd
	}
	if err := checkText(a.valueStart, textEnd); err != nil {
		return node{}, err
	}
	kind := kindOf(t.name, a.name)
	if first < 0 {
		kind = plainAttribute // the author wrote all of it
	}
	if kind == unsafeAttribute {
		return node{}, c.fail(first, InvalidInterpolation, "{{ }} isn't safe in "+a.name)
	}
	if kind == urlAttribute {
		var url schemeScanner
		url.read(c.src[a.valueStart:first], true)
		if url.state == schemeUnclear {
			return node{}, c.fail(first, InvalidInterpolation, "the start of this URL can't contain &")
		}
		if url.state == schemeFound && string(url.scheme) == "javascript" {
			return node{}, c.fail(first, InvalidInterpolation, "{{ }} isn't safe in a javascript: URL")
		}
		if url.state != schemeUndecided {
			kind = plainAttribute // the author chose the kind of URL
		}
	}

	value := node{kind: kind}
	var js jsScanner
	for pos := a.valueStart; pos < a.valueEnd; {
		textStart, start := pos, c.nextInterpolation(pos, a.valueEnd)
		if start < 0 {
			start = a.valueEnd
		}
		if start > pos {
			if err := checkText(pos, start); err != nil {
				return node{}, err
			}
			value.parts = append(value.parts, node{text: c.src[pos:start]})
		}
		if pos = start; pos == a.valueEnd {
			break
		}
		if kind == jsAttribute {
			if problem := js.read(c.src, textStart, start); problem != "" {
				return node{}, c.fail(start, InvalidInterpolation, problem)
			}
		}
		part, end, err := c.interpolation(start, a.valueEnd, kind == jsAttribute)
		if err != nil {
			return node{}, err
		}
		value.parts = append(value.parts, part)
		pos = end
	}
	return value, nil
}

// schemeScanner finds the scheme of a URL, such as "https", the way browsers do
// (SPEC §8.3). The URL can be read in several pieces.
type schemeScanner struct {
	state  schemeState
	scheme []byte // in lower case
}

type schemeState int

const (
	schemeUndecided schemeState = iota // the URL ended too early to tell
	schemeFound
	schemeNone
	schemeUnclear // an & in the template could stand for a :
)

func (s *schemeScanner) read(text string, isTemplate bool) {
	for i := 0; i < len(text) && s.state == schemeUndecided; i++ {
		ch := text[i]
		switch {
		case ch == '\t' || ch == '\n' || ch == '\r' || len(s.scheme) == 0 && ch <= ' ':
			// browsers skip these
		case isASCIILetter(ch) || isDigit(ch) || strings.IndexByte("+-.", ch) >= 0:
			if 'A' <= ch && ch <= 'Z' {
				ch += 'a' - 'A'
			}
			s.scheme = append(s.scheme, ch)
		case ch == ':':
			s.state = schemeFound
		case ch == '&' && isTemplate:
			s.state = schemeUnclear
		default:
			s.state = schemeNone
		}
	}
}

func (s *schemeScanner) isSafe() bool {
	switch s.state {
	case schemeUnclear:
		return false
	case schemeFound:
		switch string(s.scheme) {
		case "http", "https", "mailto", "tel":
			return true
		}
		return false
	}
	return true
}

var safeCSS = regexp.MustCompile(`^[A-Za-z0-9 .#%_-]*$`)

// safeURL replaces a URL that data has given a dangerous scheme.
func safeURL(url string) string {
	var scheme schemeScanner
	if scheme.read(url, false); !scheme.isSafe() {
		return refusedURL
	}
	return url
}

// attribute renders a value made by attributeValue.
func (r *renderer) attribute(value node) (string, error) {
	var out strings.Builder
	var url schemeScanner
	isURL := value.kind == urlAttribute
	for _, part := range value.parts {
		if part.expr == nil {
			if isURL {
				url.read(part.text, true)
			}
			out.WriteString(part.text)
			continue
		}
		printed, err := r.print(part)
		if err != nil {
			return "", err
		}
		if isURL {
			url.read(printed.text, false)
		}
		if value.kind == styleAttribute && printed.isString && !safeCSS.MatchString(printed.text) {
			printed.text = refusedCSS
		}
		out.WriteString(htmlEscaper.Replace(printed.text))
	}
	if isURL && !url.isSafe() {
		return refusedURL, nil
	}
	return out.String(), nil
}
