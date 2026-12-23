package ztml

import (
	"errors"
	"fmt"
	"math"
	"math/big"
	"slices"
	"strings"
)

// filter is a core filter (SPEC §5.5). An error from apply becomes an error at
// the filter's name: a value-error if it is a valueError, else a type-error.
type filter struct {
	minArgs, maxArgs int
	takesNil         bool // otherwise a nil input gives nil without calling apply
	apply            applyFunc
}

type applyFunc func(input any, args []any) (any, error)

// valueError means the types are right, but a value isn't allowed.
type valueError string

func (e valueError) Error() string { return string(e) }

var filters = map[string]filter{
	"default": {minArgs: 1, maxArgs: 1, takesNil: true, apply: filterDefault},
	"size":    {apply: filterSize},
	"json":    {takesNil: true, apply: func(input any, _ []any) (any, error) { return toJSON(input), nil }},

	// Numbers
	"abs":        {apply: onNumber(math.Abs)},
	"ceil":       {apply: onNumber(math.Ceil)},
	"floor":      {apply: onNumber(math.Floor)},
	"plus":       {minArgs: 1, maxArgs: 1, apply: onNumbers(func(a, b float64) float64 { return a + b })},
	"minus":      {minArgs: 1, maxArgs: 1, apply: onNumbers(func(a, b float64) float64 { return a - b })},
	"times":      {minArgs: 1, maxArgs: 1, apply: onNumbers(func(a, b float64) float64 { return a * b })},
	"divided_by": {minArgs: 1, maxArgs: 1, apply: onNumbers(func(a, b float64) float64 { return a / b })},
	"modulo":     {minArgs: 1, maxArgs: 1, apply: onNumbers(math.Mod)},
	"round":      {maxArgs: 1, apply: filterRound},

	// Strings
	"append":     {minArgs: 1, maxArgs: 1, apply: onStrings(func(s, suffix string) any { return s + suffix })},
	"prepend":    {minArgs: 1, maxArgs: 1, apply: onStrings(func(s, prefix string) any { return prefix + s })},
	"remove":     {minArgs: 1, maxArgs: 1, apply: onStrings(filterRemove)},
	"split":      {minArgs: 1, maxArgs: 1, apply: onStrings(filterSplit)},
	"replace":    {minArgs: 2, maxArgs: 2, apply: filterReplace},
	"upcase":     {apply: onString(upcase)},
	"downcase":   {apply: onString(downcase)},
	"capitalize": {apply: onString(capitalize)},
	"strip":      {apply: onString(func(s string) string { return strings.Trim(s, asciiSpace) })},
	"lstrip":     {apply: onString(func(s string) string { return strings.TrimLeft(s, asciiSpace) })},
	"rstrip":     {apply: onString(func(s string) string { return strings.TrimRight(s, asciiSpace) })},
	"url_encode": {apply: onString(urlEncode)},
	"to_string":  {apply: filterToString},
	"date":       {minArgs: 1, maxArgs: 1, apply: filterDate},

	"truncate":      {minArgs: 1, maxArgs: 2, apply: onTruncate(truncate)},
	"truncatewords": {minArgs: 1, maxArgs: 2, apply: onTruncate(truncateWords)},

	// Lists
	"slice":   {minArgs: 1, maxArgs: 2, apply: filterSlice}, // also strings
	"first":   {apply: onList(func(list []any) any { value, _ := builtin(list, "first"); return value })},
	"last":    {apply: onList(func(list []any) any { value, _ := builtin(list, "last"); return value })},
	"reverse": {apply: onList(filterReverse)},
	"compact": {apply: onList(filterCompact)},
	"uniq":    {apply: onList(filterUniq)},
	"concat":  {minArgs: 1, maxArgs: 1, apply: filterConcat},
	"join":    {maxArgs: 1, apply: filterJoin},
	"map":     {minArgs: 1, maxArgs: 1, apply: filterMap},
	"where":   {minArgs: 1, maxArgs: 2, apply: filterWhere},
	"sort":    {maxArgs: 1, apply: filterSort},
	"sum":     {maxArgs: 1, apply: filterSum},
}

// ---- Type checks

var (
	errNeedsNumber  = errors.New("this filter needs a number")
	errNeedsInteger = errors.New("this filter needs a whole number")
	errNeedsString  = errors.New("this filter needs a string")
	errNeedsList    = errors.New("this filter needs a list")
	errNeedsMaps    = errors.New("every item of the list must be a map")
)

func onNumber(f func(float64) float64) applyFunc {
	return func(input any, _ []any) (any, error) {
		n, ok := input.(float64)
		if !ok {
			return nil, errNeedsNumber
		}
		return f(n), nil
	}
}

func onNumbers(f func(a, b float64) float64) applyFunc {
	return func(input any, args []any) (any, error) {
		a, ok1 := input.(float64)
		b, ok2 := args[0].(float64)
		if !ok1 || !ok2 {
			return nil, errNeedsNumber
		}
		return finite(f(a, b))
	}
}

func onString(f func(string) string) applyFunc {
	return func(input any, _ []any) (any, error) {
		s, ok := input.(string)
		if !ok {
			return nil, errNeedsString
		}
		return f(s), nil
	}
}

func onStrings(f func(s, arg string) any) applyFunc {
	return func(input any, args []any) (any, error) {
		s, ok1 := input.(string)
		arg, ok2 := args[0].(string)
		if !ok1 || !ok2 {
			return nil, errNeedsString
		}
		return f(s, arg), nil
	}
}

func onList(f func([]any) any) applyFunc {
	return func(input any, _ []any) (any, error) {
		list, ok := input.([]any)
		if !ok {
			return nil, errNeedsList
		}
		return f(list), nil
	}
}

// onTruncate checks the arguments that truncate and truncatewords share.
func onTruncate(f func(s string, limit int, ellipsis string) string) applyFunc {
	return func(input any, args []any) (any, error) {
		s, ok := input.(string)
		if !ok {
			return nil, errNeedsString
		}
		limit, ok := isSafeInteger(args[0])
		if !ok {
			return nil, errNeedsInteger
		}
		ellipsis := "..."
		if len(args) > 1 {
			if ellipsis, ok = args[1].(string); !ok {
				return nil, errNeedsString
			}
		}
		n := -1
		if limit >= 0 {
			n = int(min(limit, float64(len(s))))
		}
		return f(s, n, ellipsis), nil
	}
}

// finite rejects results that can't be a ztml number, such as 1 / 0.
func finite(n float64) (any, error) {
	if math.IsInf(n, 0) || math.IsNaN(n) {
		return nil, valueError("the result is not a finite number")
	}
	return n, nil
}

// field reads key from every item of a list of maps. A missing key gives nil.
func field(input, key any) (list, values []any, err error) {
	list, ok := input.([]any)
	if !ok {
		return nil, nil, errNeedsList
	}
	name, ok := key.(string)
	if !ok {
		return nil, nil, errNeedsString
	}
	values = make([]any, len(list))
	for i, item := range list {
		m, ok := item.(*Map)
		if !ok {
			return nil, nil, errNeedsMaps
		}
		values[i], _ = m.Get(name)
	}
	return list, values, nil
}

// itemsOrField is for filters with an optional key. Without one, the values are
// the items themselves.
func itemsOrField(input any, args []any) (list, values []any, err error) {
	if len(args) > 0 {
		return field(input, args[0])
	}
	list, ok := input.([]any)
	if !ok {
		return nil, nil, errNeedsList
	}
	return list, list, nil
}

// ---- Any type

func filterDefault(input any, args []any) (any, error) {
	if input == nil {
		return args[0], nil
	}
	return input, nil
}

func filterSize(input any, _ []any) (any, error) {
	n, ok := size(input)
	if !ok {
		return nil, errors.New("size needs a string, list or map")
	}
	return n, nil
}

func filterToString(input any, _ []any) (any, error) {
	text, ok := toText(input)
	if !ok {
		return nil, errors.New("to_string can't be used on a list or map, but json can")
	}
	return text, nil
}

// ---- Numbers

// filterRound works on the exact value of the number. Multiplying by 100 and
// dividing again would round twice and turn 1.005 into 1.01.
func filterRound(input any, args []any) (any, error) {
	n, ok := input.(float64)
	if !ok {
		return nil, errNeedsNumber
	}
	precision := 0.0
	if len(args) > 0 {
		if precision, ok = isSafeInteger(args[0]); !ok {
			return nil, errNeedsInteger
		}
	}
	if math.Abs(precision) > 100 {
		return nil, valueError("the precision must be between -100 and 100")
	}

	power := new(big.Int).Exp(big.NewInt(10), big.NewInt(int64(math.Abs(precision))), nil)
	scale := new(big.Rat).SetInt(power)
	if precision < 0 {
		scale.Inv(scale)
	}
	scaled := new(big.Rat).SetFloat64(math.Abs(n))
	scaled.Mul(scaled, scale)

	// Rounding half up is floor(x + 1/2). The sign was removed above.
	scaled.Add(scaled, big.NewRat(1, 2))
	whole := new(big.Int).Quo(scaled.Num(), scaled.Denom())
	result, _ := new(big.Rat).Quo(new(big.Rat).SetInt(whole), scale).Float64()
	return finite(math.Copysign(result, n))
}

// ---- Strings

// asciiSpace is the whitespace for strip and truncatewords (SPEC §5.5).
const asciiSpace = "\t\n\v\f\r "

func filterRemove(s, old string) any {
	if old == "" {
		return s
	}
	return strings.ReplaceAll(s, old, "")
}

func filterReplace(input any, args []any) (any, error) {
	s, ok1 := input.(string)
	old, ok2 := args[0].(string)
	replacement, ok3 := args[1].(string)
	if !ok1 || !ok2 || !ok3 {
		return nil, errNeedsString
	}
	return strings.ReplaceAll(s, old, replacement), nil
}

func filterSplit(s, sep string) any {
	list := []any{}
	for _, part := range strings.Split(s, sep) { // "" splits into characters
		list = append(list, part)
	}
	return list
}

func truncate(s string, limit int, ellipsis string) string {
	chars := []rune(s)
	if len(chars) <= limit {
		return s
	}
	return string(chars[:max(0, limit-len([]rune(ellipsis)))]) + ellipsis
}

func truncateWords(s string, limit int, ellipsis string) string {
	limit = max(0, limit)
	words := strings.FieldsFunc(s, func(ch rune) bool { return strings.ContainsRune(asciiSpace, ch) })
	if len(words) <= limit {
		return s
	}
	return strings.Join(words[:limit], " ") + ellipsis
}

func urlEncode(s string) string {
	var out strings.Builder
	for i := range len(s) {
		ch := s[i]
		if isLetter(ch) || isDigit(ch) || strings.IndexByte("-.~", ch) >= 0 { // isLetter includes _
			out.WriteByte(ch)
		} else {
			fmt.Fprintf(&out, "%%%02X", ch)
		}
	}
	return out.String()
}

func filterDate(input any, args []any) (any, error) {
	s, ok1 := input.(string)
	layout, ok2 := args[0].(string)
	if !ok1 || !ok2 {
		return nil, errNeedsString
	}
	d, ok := parseDate(s)
	if !ok {
		return nil, valueError("this is not a valid ISO-8601 date")
	}
	return d.format(layout)
}

// ---- Lists. The input is never changed, because the data is shared.

func filterSlice(input any, args []any) (any, error) {
	list, isList := input.([]any)
	s, isString := input.(string)
	if !isList && !isString {
		return nil, errors.New("slice needs a string or list")
	}
	offset, ok := isSafeInteger(args[0])
	length := 1.0
	if ok && len(args) > 1 {
		length, ok = isSafeInteger(args[1])
	}
	if !ok {
		return nil, errNeedsInteger
	}
	if isList {
		from, to := sliceBounds(len(list), offset, length)
		return slices.Clone(list[from:to]), nil
	}
	chars := []rune(s)
	from, to := sliceBounds(len(chars), offset, length)
	return string(chars[from:to]), nil
}

func sliceBounds(n int, offset, length float64) (from, to int) {
	start := offset
	if offset < 0 {
		start = float64(n) + offset
	}
	if start < 0 || start >= float64(n) || length <= 0 {
		return 0, 0
	}
	from = int(start)
	if length >= float64(n-from) {
		return from, n
	}
	return from, from + int(length)
}

func filterReverse(list []any) any {
	result := slices.Clone(list)
	slices.Reverse(result)
	return result
}

func filterCompact(list []any) any {
	result := []any{}
	for _, item := range list {
		if item != nil {
			result = append(result, item)
		}
	}
	return result
}

func filterUniq(list []any) any {
	result := []any{}
	seen := map[any]bool{}
	for _, item := range list {
		if key := identity(item); !seen[key] {
			seen[key] = true
			result = append(result, item)
		}
	}
	return result
}

// identity returns a key for a Go map. Two values have the same one if they are
// equal: for a list or map it is the JSON with sorted keys, because their order
// doesn't matter for ==.
func identity(value any) any {
	type composite string // never the same as a string
	switch value.(type) {
	case []any, *Map:
		var out strings.Builder
		writeSorted(&out, value)
		return composite(out.String())
	}
	return value
}

func writeSorted(out *strings.Builder, value any) {
	switch value := value.(type) {
	case []any:
		out.WriteByte('[')
		for _, item := range value {
			writeSorted(out, item)
			out.WriteByte(',')
		}
		out.WriteByte(']')
	case *Map:
		out.WriteByte('{')
		for _, key := range slices.Sorted(slices.Values(value.keys)) {
			writeJSONString(out, key)
			out.WriteByte(':')
			writeSorted(out, value.values[key])
			out.WriteByte(',')
		}
		out.WriteByte('}')
	default:
		writeJSON(out, value)
	}
}

func filterConcat(input any, args []any) (any, error) {
	a, ok1 := input.([]any)
	b, ok2 := args[0].([]any)
	if !ok1 || !ok2 {
		return nil, errNeedsList
	}
	return slices.Concat(a, b), nil
}

func filterJoin(input any, args []any) (any, error) {
	list, ok := input.([]any)
	if !ok {
		return nil, errNeedsList
	}
	sep := " "
	if len(args) > 0 {
		if sep, ok = args[0].(string); !ok {
			return nil, errNeedsString
		}
	}
	parts := make([]string, len(list))
	for i, item := range list {
		if parts[i], ok = toText(item); !ok {
			return nil, errors.New("join can't print a list or map")
		}
	}
	return strings.Join(parts, sep), nil
}

func filterMap(input any, args []any) (any, error) {
	_, values, err := field(input, args[0])
	if err != nil {
		return nil, err
	}
	return values, nil
}

func filterWhere(input any, args []any) (any, error) {
	list, values, err := field(input, args[0])
	if err != nil {
		return nil, err
	}
	result := []any{}
	for i, item := range list {
		keep := truthy(values[i])
		if len(args) > 1 {
			keep = equal(values[i], args[1])
		}
		if keep {
			result = append(result, item)
		}
	}
	return result, nil
}

func filterSort(input any, args []any) (any, error) {
	list, keys, err := itemsOrField(input, args)
	if err != nil {
		return nil, err
	}
	// Set nil keys aside: they go last, in their original order.
	type entry struct{ item, key any }
	var entries []entry
	var withoutKey []any
	for i, item := range list {
		if keys[i] == nil {
			withoutKey = append(withoutKey, item)
			continue
		}
		entries = append(entries, entry{item, keys[i]})
		// Comparing with the first key also checks that all types match.
		if _, ok := order("<", keys[i], entries[0].key); !ok {
			return nil, errors.New("sort needs all numbers or all strings")
		}
	}
	slices.SortStableFunc(entries, func(a, b entry) int {
		if less, _ := order("<", a.key, b.key); less {
			return -1
		}
		if more, _ := order(">", a.key, b.key); more {
			return 1
		}
		return 0
	})
	result := make([]any, 0, len(list))
	for _, e := range entries {
		result = append(result, e.item)
	}
	return append(result, withoutKey...), nil
}

func filterSum(input any, args []any) (any, error) {
	_, values, err := itemsOrField(input, args)
	if err != nil {
		return nil, err
	}
	total := 0.0
	for _, value := range values {
		n, ok := value.(float64)
		if !ok {
			return nil, errors.New("sum needs a number in every item")
		}
		total += n
	}
	return finite(total)
}
