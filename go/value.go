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
	switch value := value.(type) {
	case string:
		if name == "size" {
			return float64(utf8.RuneCountInString(value)), true
		}
	case *Map:
		if name == "size" {
			return float64(value.Len()), true
		}
	case []any:
		switch {
		case name == "size":
			return float64(len(value)), true
		case name == "first" && len(value) > 0:
			return value[0], true
		case name == "last" && len(value) > 0:
			return value[len(value)-1], true
		}
	}
	return nil, false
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
