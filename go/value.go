package ztml

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"math"
	"strconv"
	"strings"
	"unicode/utf16"
	"unicode/utf8"
)

// A value (SPEC §4.1) is held in an `any` and is always one of:
//
//	nil, bool, float64, string, []any, *Map

// Map is a string-keyed map that remembers insertion order.
type Map struct {
	keys   []string
	values map[string]any
}

func NewMap() *Map {
	return &Map{values: map[string]any{}}
}

func (m *Map) Set(key string, value any) {
	if _, exists := m.values[key]; !exists {
		m.keys = append(m.keys, key)
	}
	m.values[key] = value
}

func (m *Map) Get(key string) (any, bool) {
	value, ok := m.values[key]
	return value, ok
}

func (m *Map) Len() int { return len(m.keys) }

// Keys returns the keys in insertion order.
func (m *Map) Keys() []string { return append([]string(nil), m.keys...) }

// DecodeJSON reads a JSON object as template data. Unlike json.Unmarshal into a
// map[string]any, it keeps the order of the keys.
func DecodeJSON(data []byte) (*Map, error) {
	if !utf8.Valid(data) {
		return nil, errors.New("JSON is not valid UTF-8")
	}
	if hasUnpairedSurrogate(data) {
		return nil, errors.New(`JSON has an unpaired surrogate escape, such as \ud800`)
	}
	dec := json.NewDecoder(bytes.NewReader(data))
	dec.UseNumber()
	value, err := decodeValue(dec)
	if err != nil {
		return nil, err
	}
	if _, err := dec.Token(); err != io.EOF {
		return nil, errors.New("unexpected content after the JSON value")
	}
	m, ok := value.(*Map)
	if !ok {
		return nil, errors.New("template data must be a JSON object")
	}
	return m, nil
}

// hasUnpairedSurrogate looks for \u escapes that are half of a UTF-16 pair.
// encoding/json would silently replace them.
func hasUnpairedSurrogate(data []byte) bool {
	for i := 0; i < len(data); i++ {
		if data[i] != '\\' {
			continue
		}
		unit, ok := unicodeEscape(data[i:])
		if !ok {
			i++ // another escape, such as \n or \\
			continue
		}
		i += len(`\u0000`) - 1
		if !utf16.IsSurrogate(unit) {
			continue
		}
		next, _ := unicodeEscape(data[i+1:])
		if utf16.DecodeRune(unit, next) == utf8.RuneError {
			return true
		}
		i += len(`\u0000`)
	}
	return false
}

// unicodeEscape reads an escape such as \u00e9 at the start of data.
func unicodeEscape(data []byte) (rune, bool) {
	if len(data) < 6 || data[0] != '\\' || data[1] != 'u' {
		return 0, false
	}
	unit, err := strconv.ParseUint(string(data[2:6]), 16, 16)
	return rune(unit), err == nil
}

func decodeValue(dec *json.Decoder) (any, error) {
	token, err := dec.Token()
	if err != nil {
		return nil, err
	}
	switch token := token.(type) {
	case json.Number:
		f, err := strconv.ParseFloat(token.String(), 64)
		if err != nil {
			return nil, fmt.Errorf("number %s is too large", token)
		}
		return f, nil
	case json.Delim:
		if token == '[' {
			list := []any{}
			for dec.More() {
				item, err := decodeValue(dec)
				if err != nil {
					return nil, err
				}
				list = append(list, item)
			}
			_, err := dec.Token() // the closing ]
			return list, err
		}
		m := NewMap()
		for dec.More() {
			key, err := dec.Token()
			if err != nil {
				return nil, err
			}
			value, err := decodeValue(dec)
			if err != nil {
				return nil, err
			}
			m.Set(key.(string), value)
		}
		_, err := dec.Token() // the closing }
		return m, err
	}
	return token, nil // nil, bool or string
}

// lookup finds key in value (SPEC §4.3). The second result is false when the
// value is missing. dot is true for `a.key` and false for `a[key]`.
func lookup(value, key any, dot bool) (any, bool) {
	switch key := key.(type) {
	case string:
		if m, ok := value.(*Map); ok {
			if found, ok := m.Get(key); ok {
				return found, true
			}
		}
		if dot {
			return builtin(value, key)
		}
	case float64:
		list, ok := value.([]any)
		if !ok || key != math.Trunc(key) {
			return nil, false
		}
		if key < 0 {
			key += float64(len(list))
		}
		if key >= 0 && key < float64(len(list)) {
			return list[int(key)], true
		}
	}
	return nil, false
}

// builtin gives the properties that only work with a dot: size, first, last.
func builtin(value any, name string) (any, bool) {
	if name == "size" {
		return size(value)
	}
	if list, ok := value.([]any); ok && len(list) > 0 {
		switch name {
		case "first":
			return list[0], true
		case "last":
			return list[len(list)-1], true
		}
	}
	return nil, false
}

// size counts code points, items or keys. Other values have no size.
func size(value any) (any, bool) {
	switch value := value.(type) {
	case string:
		return float64(utf8.RuneCountInString(value)), true
	case []any:
		return float64(len(value)), true
	case *Map:
		return float64(value.Len()), true
	}
	return nil, false
}

// truthy: only nil and false are falsy (SPEC §4.4).
func truthy(value any) bool {
	return value != nil && value != false
}

// emptyWord stands for the word `empty` in a comparison. It is never a value
// that a template can store or print.
type emptyWord struct{}

// equal implements == (SPEC §5.4). Different types are never equal.
func equal(a, b any) bool {
	if a == (emptyWord{}) {
		a, b = b, a
	}
	if b == (emptyWord{}) {
		n, ok := size(a)
		return a == (emptyWord{}) || ok && n == 0.0
	}
	switch a := a.(type) {
	case []any:
		b, ok := b.([]any)
		if !ok || len(a) != len(b) {
			return false
		}
		for i := range a {
			if !equal(a[i], b[i]) {
				return false
			}
		}
		return true
	case *Map:
		b, ok := b.(*Map)
		if !ok || a.Len() != b.Len() {
			return false
		}
		for _, key := range a.keys {
			other, ok := b.Get(key)
			if !ok || !equal(a.values[key], other) {
				return false
			}
		}
		return true
	}
	switch b.(type) {
	case []any, *Map:
		return false
	}
	return a == b
}

// formatNumber follows ECMAScript Number::toString (SPEC §4.5).
func formatNumber(f float64) string {
	if f == 0 {
		return "0" // also covers -0
	}
	if abs := math.Abs(f); abs >= 1e-6 && abs < 1e21 {
		return strconv.FormatFloat(f, 'f', -1, 64)
	}
	// Go writes at least two exponent digits (1e-07); ECMAScript doesn't.
	mantissa, exponent, _ := strings.Cut(strconv.FormatFloat(f, 'e', -1, 64), "e")
	return mantissa + "e" + exponent[:1] + strings.TrimLeft(exponent[1:], "0")
}
