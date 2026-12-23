package ztml

import (
	"errors"
	"fmt"
	"regexp"
	"strconv"
	"strings"
	"unicode/utf16"
	"unicode/utf8"
)

// JSON input and output (SPEC §4.1, §7). encoding/json isn't used: it loses the
// order of keys, accepts unpaired surrogates, doesn't say where a mistake is, and
// writes some escapes and numbers differently.

// ---- Writing

func toJSON(value any) string {
	var out strings.Builder
	writeJSON(&out, value)
	return out.String()
}

func writeJSON(out *strings.Builder, value any) {
	switch value := value.(type) {
	case nil:
		out.WriteString("null")
	case string:
		writeJSONString(out, value)
	case []any:
		out.WriteByte('[')
		for i, item := range value {
			if i > 0 {
				out.WriteByte(',')
			}
			writeJSON(out, item)
		}
		out.WriteByte(']')
	case *Map:
		out.WriteByte('{')
		for i, key := range value.keys {
			if i > 0 {
				out.WriteByte(',')
			}
			writeJSONString(out, key)
			out.WriteByte(':')
			writeJSON(out, value.values[key])
		}
		out.WriteByte('}')
	default: // a bool or number
		text, _ := toText(value)
		out.WriteString(text)
	}
}

var jsonEscapes = map[rune]string{
	'"': `\"`, '\\': `\\`, '\b': `\b`, '\t': `\t`, '\n': `\n`, '\f': `\f`, '\r': `\r`,
}

func writeJSONString(out *strings.Builder, s string) {
	out.WriteByte('"')
	for _, ch := range s {
		if escape, ok := jsonEscapes[ch]; ok {
			out.WriteString(escape)
		} else if ch < ' ' || strings.ContainsRune("&<>\u2028\u2029", ch) {
			fmt.Fprintf(out, `\u%04x`, ch)
		} else {
			out.WriteRune(ch)
		}
	}
	out.WriteByte('"')
}

// ---- Reading

// DecodeJSON reads a JSON object as template data. Unlike json.Unmarshal into a
// map[string]any, it keeps the order of the keys.
func DecodeJSON(data []byte) (*Map, error) {
	if !utf8.Valid(data) {
		return nil, errors.New("JSON is not valid UTF-8")
	}
	src := string(data)
	m, err := parseJSONObject(src, maxDataDepth)
	if err != nil {
		e := errorAt(src, err.offset, SyntaxError, err.message)
		return nil, fmt.Errorf("%d:%d: %s", e.Line, e.Column, e.Message)
	}
	return m, nil
}

type jsonError struct {
	offset  int
	message string
}

type jsonParser struct {
	src    string
	pos    int
	levels int        // how many more lists and objects can be opened inside each other
	err    *jsonError // the first mistake; everything after it is ignored
}

// parseJSONObject reads src, which has to be one JSON object with at most this many
// levels of lists and objects.
func parseJSONObject(src string, levels int) (*Map, *jsonError) {
	p := &jsonParser{src: src, levels: levels}
	if p.next() != '{' {
		p.fail("expected a JSON object")
		return nil, p.err
	}
	m, _ := p.value().(*Map)
	if p.err == nil && p.next() != 0 {
		p.fail("unexpected content after the JSON object")
	}
	return m, p.err
}

// parseJSON reads src, which has to be one JSON value of any type.
func parseJSON(src string, levels int) (any, *jsonError) {
	p := &jsonParser{src: src, levels: levels}
	value := p.value()
	if p.err == nil && p.next() != 0 {
		p.fail("unexpected content after the JSON value")
	}
	return value, p.err
}

func (p *jsonParser) fail(message string) {
	if p.err == nil {
		p.err = &jsonError{p.pos, message}
	}
}

// next skips whitespace and returns the next character without reading it, or 0
// at the end. A NUL in src gives U+FFFD, which fits nowhere either.
func (p *jsonParser) next() rune {
	for p.pos < len(p.src) && strings.IndexByte(" \t\n\r", p.src[p.pos]) >= 0 {
		p.pos++
	}
	if p.pos == len(p.src) {
		return 0
	}
	if ch := p.src[p.pos]; ch != 0 {
		return rune(ch)
	}
	return utf8.RuneError
}

func (p *jsonParser) accept(ch rune) bool {
	if p.err != nil || p.next() != ch {
		return false
	}
	p.pos++
	return true
}

func (p *jsonParser) expect(ch rune) {
	if !p.accept(ch) {
		p.fail("expected " + string(ch) + " in this JSON")
	}
}

func (p *jsonParser) value() any {
	switch ch := p.next(); ch {
	case '{', '[':
		if p.levels == 0 {
			p.fail("this JSON is nested too deeply")
			return nil
		}
		p.levels--
		defer func() { p.levels++ }()
		if ch == '{' {
			return p.object()
		}
		return p.list()
	case '"':
		return p.string()
	}
	return p.word()
}

func (p *jsonParser) object() *Map {
	m := NewMap()
	p.expect('{')
	if p.accept('}') {
		return m
	}
	for p.err == nil {
		if p.next() != '"' {
			p.fail("expected a key in double quotes")
			break
		}
		key := p.string()
		p.expect(':')
		if p.err == nil {
			m.Set(key, p.value())
		}
		if !p.accept(',') {
			p.expect('}')
			break
		}
	}
	return m
}

func (p *jsonParser) list() []any {
	list := []any{}
	p.expect('[')
	if p.accept(']') {
		return list
	}
	for p.err == nil {
		list = append(list, p.value())
		if !p.accept(',') {
			p.expect(']')
			break
		}
	}
	return list
}

var (
	jsonWord   = regexp.MustCompile(`^[A-Za-z0-9_.+-]+`)
	jsonNumber = regexp.MustCompile(`^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?$`)
)

// word reads a number, true, false or null.
func (p *jsonParser) word() any {
	word := jsonWord.FindString(p.src[p.pos:])
	var value any
	switch word {
	case "":
		p.fail("expected a JSON value")
	case "null":
	case "true", "false":
		value = word == "true"
	default:
		number, err := strconv.ParseFloat(word, 64)
		if !jsonNumber.MatchString(word) {
			p.fail(word + " isn't valid JSON")
		} else if err != nil {
			p.fail("the number " + word + " is too large")
		}
		value = number
	}
	if p.err == nil {
		p.pos += len(word)
	}
	return value
}

var jsonUnescapes = map[byte]byte{
	'"': '"', '\\': '\\', '/': '/', 'b': '\b', 'f': '\f', 'n': '\n', 'r': '\r', 't': '\t',
}

// string reads the string at the current position. Any mistake in it is reported
// at its opening quote.
func (p *jsonParser) string() string {
	var out strings.Builder
	for i := p.pos + 1; i < len(p.src); i++ {
		switch ch := p.src[i]; {
		case ch == '"':
			p.pos = i + 1
			return out.String()
		case ch < ' ':
			p.fail("write a line break or other control character in a JSON string as an escape, such as \\n")
			return ""
		case ch != '\\':
			out.WriteByte(ch)
		default:
			decoded, length := jsonEscape(p.src[i:])
			if length == 0 {
				p.fail("this JSON string has an invalid escape")
				return ""
			}
			out.WriteRune(decoded)
			i += length - 1
		}
	}
	p.fail("this JSON string is never closed")
	return ""
}

// jsonEscape reads the escape at the start of s. length is 0 if it isn't valid.
func jsonEscape(s string) (decoded rune, length int) {
	unit, ok := unicodeEscape(s)
	switch {
	case !ok:
		if len(s) > 1 && jsonUnescapes[s[1]] != 0 {
			return rune(jsonUnescapes[s[1]]), 2
		}
		return 0, 0
	case !utf16.IsSurrogate(unit):
		return unit, 6
	}
	next, _ := unicodeEscape(s[6:])
	if pair := utf16.DecodeRune(unit, next); pair != utf8.RuneError {
		return pair, 12
	}
	return 0, 0
}

// unicodeEscape reads an escape such as \u00e9 at the start of s.
func unicodeEscape(s string) (rune, bool) {
	if len(s) < 6 || s[:2] != `\u` {
		return 0, false
	}
	unit, err := strconv.ParseUint(s[2:6], 16, 16)
	return rune(unit), err == nil
}
