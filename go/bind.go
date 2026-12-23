package ztml

import (
	"encoding"
	"encoding/json"
	"fmt"
	"maps"
	"math"
	"math/big"
	"reflect"
	"regexp"
	"runtime"
	"slices"
	"strconv"
	"strings"
	"sync"
	"time"
	"unicode/utf8"
)

// Host binding: Go values become ztml values (SPEC §4.2).

// maxDataDepth is how deeply data can be nested (SPEC §4.1).
const maxDataDepth = 1024

// maxInteger is the largest integer for which no other integer becomes the same
// float64.
const maxInteger = 1<<53 - 1

// DataError says which part of the data for a template can't be used. It is a
// mistake in the Go code that renders the template, and not in the template.
type DataError struct {
	Path    string // such as data.posts[1].author
	Message string
}

func (e *DataError) Error() string { return e.Path + ": " + e.Message }

// bindMap converts the data of a render, which has to be a map or struct.
func bindMap(name string, value any) (*Map, error) {
	b := &binder{path: []string{name}, open: map[origin]bool{}}
	bound, err := b.value(reflect.ValueOf(value))
	if err != nil {
		return nil, err
	}
	switch bound := bound.(type) {
	case nil:
		return NewMap(), nil
	case *Map:
		return bound, nil
	}
	return nil, b.fail("has to be a map or struct, not %T", value)
}

type binder struct {
	path []string
	open map[origin]bool // what is being converted now, to find cycles
}

// origin is the identity of a pointer, map or slice.
type origin struct {
	kind   reflect.Type
	to     uintptr
	length int
}

func (b *binder) fail(format string, args ...any) error {
	return &DataError{strings.Join(b.path, ""), fmt.Sprintf(format, args...)}
}

// inside converts a part of the value that is being converted.
func (b *binder) inside(step string, v reflect.Value) (any, error) {
	if len(b.path) > maxDataDepth {
		return nil, b.fail("is nested too deeply")
	}
	b.path = append(b.path, step)
	value, err := b.value(v)
	b.path = b.path[:len(b.path)-1]
	return value, err
}

var (
	mapType       = reflect.TypeFor[Map]()
	byteType      = reflect.TypeFor[byte]()
	timeType      = reflect.TypeFor[time.Time]()
	bigIntType    = reflect.TypeFor[big.Int]()
	numberType    = reflect.TypeFor[json.Number]()
	jsonMarshaler = reflect.TypeFor[json.Marshaler]()
	textMarshaler = reflect.TypeFor[encoding.TextMarshaler]()
)

func (b *binder) value(v reflect.Value) (any, error) {
	if !v.IsValid() {
		return nil, nil
	}
	switch v.Kind() {
	case reflect.Interface:
		return b.value(v.Elem())
	case reflect.Pointer:
		if v.IsNil() {
			return nil, nil
		}
		return b.once(v, 0, func() (any, error) {
			if v.Type().Elem() == mapType {
				return b.ordered(v.Interface().(*Map))
			}
			if t := v.Type().Elem(); t != timeType && t != bigIntType {
				if value, ok, err := b.marshaled(v); ok {
					return value, err
				}
			}
			return b.value(v.Elem())
		})
	}
	switch v.Type() {
	case timeType:
		return b.time(v.Interface().(time.Time))
	case bigIntType:
		n := v.Interface().(big.Int)
		if n.CmpAbs(big.NewInt(maxInteger)) > 0 {
			return nil, b.tooLarge(&n)
		}
		return float64(n.Int64()), nil
	case numberType:
		return b.number(v.String())
	case mapType:
		return nil, b.fail("is a ztml.Map: use a pointer to it")
	}
	if value, ok, err := b.marshaled(v); ok {
		return value, err
	}

	switch v.Kind() {
	case reflect.Bool:
		return v.Bool(), nil
	case reflect.String:
		return b.text(v.String())
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64:
		if n := v.Int(); n >= -maxInteger && n <= maxInteger {
			return float64(n), nil
		}
		return nil, b.tooLarge(v)
	case reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64, reflect.Uintptr:
		if n := v.Uint(); n <= maxInteger {
			return float64(n), nil
		}
		return nil, b.tooLarge(v)
	case reflect.Float32:
		// The shortest decimal, so that float32(0.1) is 0.1 and not 0.10000000149011612.
		f, _ := strconv.ParseFloat(strconv.FormatFloat(v.Float(), 'g', -1, 32), 64)
		return b.finite(f)
	case reflect.Float64:
		return b.finite(v.Float())
	case reflect.Slice, reflect.Array:
		if v.Kind() == reflect.Slice && v.Type().Elem() == byteType {
			return nil, b.fail("is bytes: convert it to a string first")
		}
		if v.Kind() == reflect.Array || v.Len() == 0 {
			return b.list(v)
		}
		return b.once(v, v.Len(), func() (any, error) { return b.list(v) })
	case reflect.Map:
		return b.once(v, 0, func() (any, error) { return b.sorted(v) })
	case reflect.Struct:
		return b.structure(v)
	}
	return nil, b.fail("is a %s, which can't be used in a template", v.Type())
}

// once converts what v refers to, unless v is inside itself.
func (b *binder) once(v reflect.Value, length int, convert func() (any, error)) (any, error) {
	ref := origin{v.Type(), v.Pointer(), length}
	if b.open[ref] {
		return nil, b.fail("contains itself")
	}
	b.open[ref] = true
	defer delete(b.open, ref)
	return convert()
}

// marshaled uses the methods of a type that knows its own JSON or text.
func (b *binder) marshaled(v reflect.Value) (value any, ok bool, err error) {
	if !v.CanInterface() {
		return nil, false, nil
	}
	has := func(t reflect.Type) bool { return t.Implements(jsonMarshaler) || t.Implements(textMarshaler) }
	if t := v.Type(); v.Kind() != reflect.Pointer && !has(t) && has(reflect.PointerTo(t)) {
		// The methods need a pointer. A copy works for every value.
		pointer := reflect.New(t)
		pointer.Elem().Set(v)
		v = pointer
	}
	if s, ok := borrowed(v); ok {
		if s.NumField() > 1 {
			return nil, true, b.fail("is a %s, which embeds a type with MarshalJSON or MarshalText. That hides its other fields, so give the embedded type a field name", s.Type())
		}
		if field := s.Field(0); field.CanInterface() || field.Kind() == reflect.Pointer && field.IsNil() {
			value, err = b.value(field)
			return value, true, err
		}
	}
	switch {
	case v.Type().Implements(jsonMarshaler):
		text, err := safely(v.Interface().(json.Marshaler).MarshalJSON)
		if err != nil {
			return nil, true, b.fail("%v", err)
		}
		if !utf8.Valid(text) {
			return nil, true, b.fail("gives JSON that isn't valid UTF-8")
		}
		value, mistake := parseJSON(string(text), maxDataDepth-len(b.path)+1)
		if mistake != nil {
			return nil, true, b.fail("gives invalid JSON: %s", mistake.message)
		}
		return value, true, nil
	case v.Type().Implements(textMarshaler):
		text, err := safely(v.Interface().(encoding.TextMarshaler).MarshalText)
		if err != nil {
			return nil, true, b.fail("%v", err)
		}
		value, err := b.text(string(text))
		return value, true, err
	}
	return nil, false, nil
}

// borrowed returns the struct in v if its MarshalJSON or MarshalText comes from an
// embedded field. Such a method only knows that field, and panics if it is a nil
// pointer or interface.
func borrowed(v reflect.Value) (reflect.Value, bool) {
	s := v
	if s.Kind() == reflect.Pointer {
		s = s.Elem()
	}
	if s.Kind() != reflect.Struct {
		return s, false
	}
	if borrows, known := borrowsMethod(s.Type()); known {
		return s, borrows
	}
	// Compare the results. A method that only calls the one of a field looks the same.
	for f, field := range s.Fields() {
		if !f.Anonymous || !field.CanInterface() {
			continue
		}
		if (field.Kind() == reflect.Pointer || field.Kind() == reflect.Interface) && field.IsNil() {
			if field.Type().Implements(jsonMarshaler) || field.Type().Implements(textMarshaler) {
				if _, panicked := marshal(v); panicked {
					return s, true
				}
			}
			continue
		}
		if inner, _ := marshal(field); inner != "" {
			if outer, _ := marshal(v); outer == inner {
				return s, true
			}
		}
	}
	return s, false
}

// borrowsMethod returns whether the MarshalJSON of the struct t, or else its
// MarshalText, comes from an embedded field. Reflection doesn't tell, but the compiler
// generates such a method, so it has no source file. known is false if there is no such
// method, or if another function is found in its place, which inlining can cause.
func borrowsMethod(t reflect.Type) (borrows, known bool) {
	name, _, isGeneric := strings.Cut(t.Name(), "[")
	if isGeneric {
		name += "[...]"
	}
	// The methods of a pointer include generated ones for those of the value, so the
	// value comes first.
	pointer := reflect.PointerTo(t)
	receiver := name
	method, ok := t.MethodByName("MarshalJSON")
	if !ok {
		if method, ok = pointer.MethodByName("MarshalJSON"); ok {
			receiver = "(*" + name + ")"
		}
	}
	if !ok {
		method, ok = t.MethodByName("MarshalText")
	}
	if !ok {
		if method, ok = pointer.MethodByName("MarshalText"); !ok {
			return false, false
		}
		receiver = "(*" + name + ")"
	}
	f := runtime.FuncForPC(method.Func.Pointer())
	if f == nil {
		return false, false
	}
	if file, _ := f.FileLine(f.Entry()); file == "<autogenerated>" {
		return true, true
	}
	return false, f.Name() == t.PkgPath()+"."+receiver+"."+method.Name
}

// marshal returns the JSON or text that v gives, or "" if it has neither.
func marshal(v reflect.Value) (text string, panicked bool) {
	var out []byte
	var err error
	switch value := v.Interface().(type) {
	case json.Marshaler:
		out, err = safely(value.MarshalJSON)
	case encoding.TextMarshaler:
		out, err = safely(value.MarshalText)
	}
	_, panicked = err.(panicError)
	return string(out), panicked
}

// panicError is a panic in a method of the host.
type panicError struct{ value any }

func (e panicError) Error() string { return fmt.Sprintf("can't be converted: panic: %v", e.value) }

// safely calls a MarshalJSON or MarshalText, and turns a panic into an error.
func safely(method func() ([]byte, error)) (out []byte, err error) {
	defer func() {
		if value := recover(); value != nil {
			out, err = nil, panicError{value}
		}
	}()
	return method()
}

func (b *binder) text(s string) (any, error) {
	if !utf8.ValidString(s) {
		return nil, b.fail("isn't valid UTF-8")
	}
	return s, nil
}

func (b *binder) time(t time.Time) (any, error) {
	if t.Year() < 0 || t.Year() > 9999 {
		return nil, b.fail("is a date in the year %d, but years have four digits", t.Year())
	}
	return t.Format("2006-01-02T15:04:05-07:00"), nil
}

func (b *binder) finite(f float64) (any, error) {
	if math.IsNaN(f) || math.IsInf(f, 0) {
		return nil, b.fail("is %v, which isn't a number in a template", f)
	}
	return f, nil
}

func (b *binder) tooLarge(n any) error {
	return b.fail("is %v, which is too large to stay exact: pass it as a string", n)
}

var integer = regexp.MustCompile(`^-?[0-9]+$`)

func (b *binder) number(s string) (any, error) {
	f, err := strconv.ParseFloat(s, 64)
	if err != nil || !jsonNumber.MatchString(s) {
		return nil, b.fail("is a json.Number, but %q isn't a number that a template can use", s)
	}
	if integer.MatchString(s) && math.Abs(f) > maxInteger {
		return nil, b.tooLarge(s)
	}
	return f, nil
}

func (b *binder) list(v reflect.Value) (any, error) {
	list := make([]any, v.Len())
	for i := range list {
		item, err := b.inside(fmt.Sprintf("[%d]", i), v.Index(i))
		if err != nil {
			return nil, err
		}
		list[i] = item
	}
	return list, nil
}

// set converts the value of one key. source says where it comes from, if that
// isn't the key.
func (b *binder) set(m *Map, key, source string, v reflect.Value) error {
	if !utf8.ValidString(key) {
		return b.fail("has the key %q, which isn't valid UTF-8", key)
	}
	step := "." + source
	if !simpleKey.MatchString(source) {
		step = "[" + strconv.Quote(source) + "]"
	}
	value, err := b.inside(step, v)
	if err == nil {
		m.Set(key, value)
	}
	return err
}

var simpleKey = regexp.MustCompile(`^[\p{L}_][\p{L}\p{N}_]*$`)

// ordered copies a Map, because Set also accepts values that need converting.
func (b *binder) ordered(from *Map) (any, error) {
	m := NewMap()
	for _, key := range from.keys {
		if err := b.set(m, key, key, reflect.ValueOf(from.values[key])); err != nil {
			return nil, err
		}
	}
	return m, nil
}

// sorted converts a Go map. It has no order, so the keys are sorted.
func (b *binder) sorted(v reflect.Value) (any, error) {
	values := map[string]reflect.Value{}
	for _, k := range v.MapKeys() {
		key, err := b.key(k)
		if err != nil {
			return nil, err
		}
		if _, exists := values[key]; exists {
			return nil, b.fail("has two keys that are both written as %q", key)
		}
		values[key] = v.MapIndex(k)
	}
	m := NewMap()
	for _, key := range slices.Sorted(maps.Keys(values)) {
		if err := b.set(m, key, key, values[key]); err != nil {
			return nil, err
		}
	}
	return m, nil
}

func (b *binder) key(k reflect.Value) (string, error) {
	for k.Kind() == reflect.Interface || k.Kind() == reflect.Pointer && k.Type().Elem() == timeType {
		if k.IsNil() {
			return "", b.fail("has a nil key")
		}
		k = k.Elem()
	}
	switch {
	case k.Kind() == reflect.String:
		return k.String(), nil
	case k.Kind() == reflect.Pointer && k.IsNil():
		return "", b.fail("has a nil key")
	case k.Type() == timeType:
		key, err := b.time(k.Interface().(time.Time))
		if err != nil {
			return "", err
		}
		return key.(string), nil
	}
	if text, ok := k.Interface().(encoding.TextMarshaler); ok {
		key, err := safely(text.MarshalText)
		if err != nil {
			return "", b.fail("has a key with an error: %v", err)
		}
		return string(key), nil
	}
	if k.CanInt() || k.CanUint() {
		return fmt.Sprintf("%d", k.Interface()), nil
	}
	return "", b.fail("has keys of type %s, but keys have to be strings or integers", k.Type())
}

func (b *binder) structure(v reflect.Value) (any, error) {
	fields := structFields(v.Type())
	if len(fields) == 0 && v.NumField() > 0 {
		return nil, b.fail("is a %s, which has no exported fields", v.Type())
	}
	m := NewMap()
	for _, f := range fields {
		// The error is nil or says that an embedded pointer is nil. The field is nil then.
		value, _ := v.FieldByIndexErr(f.index)
		if err := b.set(m, f.name, f.goName, value); err != nil {
			return nil, err
		}
	}
	return m, nil
}

// ---- Fields of a struct

type structField struct {
	name   string
	goName string
	index  []int
	tagged bool
}

var structFieldCache sync.Map // reflect.Type to []structField

// structFields gives the fields of a struct in order, with those of embedded
// structs. As in encoding/json, if several have the same name, the least deeply
// embedded one counts, then the one with a tag. If that leaves more than one,
// none of them counts.
func structFields(t reflect.Type) []structField {
	if cached, ok := structFieldCache.Load(t); ok {
		return cached.([]structField)
	}
	all := collectFields(t, nil, map[reflect.Type]bool{})
	byName := map[string][]structField{}
	for _, f := range all {
		byName[f.name] = append(byName[f.name], f)
	}
	fields := slices.DeleteFunc(all, func(f structField) bool {
		for _, other := range byName[f.name] {
			if slices.Equal(f.index, other.index) {
				continue
			}
			if len(other.index) < len(f.index) || len(other.index) == len(f.index) && (other.tagged || !f.tagged) {
				return true
			}
		}
		return false
	})
	structFieldCache.Store(t, fields)
	return fields
}

func collectFields(t reflect.Type, index []int, around map[reflect.Type]bool) []structField {
	if around[t] {
		return nil // a struct that embeds itself: the outer one hides these fields
	}
	around[t] = true
	defer delete(around, t)

	var fields []structField
	for i := range t.NumField() {
		f := t.Field(i)
		at := append(slices.Clone(index), i)
		tag, ok := f.Tag.Lookup("zt")
		if !ok {
			tag = f.Tag.Get("json")
		}
		if tag == "-" {
			continue
		}
		name, _, _ := strings.Cut(tag, ",")

		embedded := f.Type
		if embedded.Kind() == reflect.Pointer {
			embedded = embedded.Elem()
		}
		if f.Anonymous && name == "" && embedded.Kind() == reflect.Struct && embedded != timeType && embedded != mapType {
			fields = append(fields, collectFields(embedded, at, around)...)
			continue
		}
		if !f.IsExported() {
			continue
		}
		if name == "" {
			fields = append(fields, structField{f.Name, f.Name, at, false})
		} else {
			fields = append(fields, structField{name, f.Name, at, true})
		}
	}
	return fields
}
