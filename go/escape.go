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
	unsafeAttribute // {{ }} isn't allowed
)

func kindOf(element, name string) attributeKind {
	switch {
	case strings.HasPrefix(name, "on"), name == "srcdoc":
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

// attributeValue compiles a quoted value that has at least one {{ }}.
func (c *compiler) attributeValue(element string, a attribute) error {
	first := c.nextInterpolation(a.valueStart, a.valueEnd)
	kind := kindOf(element, a.name)
	if kind == unsafeAttribute {
		return c.fail(first, InvalidInterpolation, "{{ }} isn't safe in "+a.name)
	}
	if kind == urlAttribute {
		var url schemeScanner
		url.read(c.src[a.valueStart:first], true)
		if url.state == schemeUnclear {
			return c.fail(first, InvalidInterpolation, "the start of this URL can't contain &")
		}
		if url.state == schemeFound && url.scheme == "javascript" {
			return c.fail(first, InvalidInterpolation, "{{ }} isn't safe in a javascript: URL")
		}
		if url.state != schemeUndecided {
			kind = plainAttribute // the author chose the kind of URL
		}
	}

	value := node{kind: kind}
	for pos := a.valueStart; pos < a.valueEnd; {
		start := c.nextInterpolation(pos, a.valueEnd)
		if start < 0 {
			start = a.valueEnd
		}
		if start > pos {
			value.parts = append(value.parts, node{text: c.src[pos:start]})
		}
		if pos = start; pos == a.valueEnd {
			break
		}
		part, end, err := c.interpolation(start, a.valueEnd)
		if err != nil {
			return err
		}
		value.parts = append(value.parts, part)
		pos = end
	}
	c.nodes = append(c.nodes, value)
	return nil
}

// schemeScanner finds the scheme of a URL, such as "https", the way browsers do
// (SPEC §8.3). The URL can be read in several pieces.
type schemeScanner struct {
	state  schemeState
	scheme string // in lower case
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
		case ch == '\t' || ch == '\n' || ch == '\r' || s.scheme == "" && ch <= ' ':
			// browsers skip these
		case isASCIILetter(ch) || isDigit(ch) || strings.IndexByte("+-.", ch) >= 0:
			s.scheme += asciiLower(string(ch))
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
		return s.scheme == "http" || s.scheme == "https" || s.scheme == "mailto" || s.scheme == "tel"
	}
	return true
}

var safeCSS = regexp.MustCompile(`^[A-Za-z0-9 .#%_-]*$`)

// attribute renders a value made by attributeValue.
func (r *renderer) attribute(value node) (string, error) {
	var out strings.Builder
	var url schemeScanner
	for _, part := range value.parts {
		if part.expr == nil {
			url.read(part.text, true)
			out.WriteString(part.text)
			continue
		}
		printed, err := r.print(part)
		if err != nil {
			return "", err
		}
		url.read(printed.text, false)
		if value.kind == styleAttribute && printed.isString && !safeCSS.MatchString(printed.text) {
			printed.text = refusedCSS
		}
		out.WriteString(htmlEscaper.Replace(printed.text))
	}
	if value.kind == urlAttribute && !url.isSafe() {
		return refusedURL, nil
	}
	return out.String(), nil
}
