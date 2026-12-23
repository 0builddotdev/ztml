package ztml

import (
	"math"
	"strconv"
	"strings"
	"unicode/utf8"
)

// A value (SPEC §4.1) is held in an `any` and is always one of:
//
//	nil, bool, float64, string, []any, *Map

// Map is a string-keyed map that remembers insertion order. Use it as data when the
// order of the keys matters: a Go map has none.
type Map struct {
	keys   []string
	values map[string]any
}

func NewMap() *Map {
	return &Map{values: map[string]any{}}
}

// Set accepts every value that Render does.
func (m *Map) Set(key string, value any) {
	if m.values == nil { // for a Map that NewMap didn't make
		m.values = map[string]any{}
	}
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
