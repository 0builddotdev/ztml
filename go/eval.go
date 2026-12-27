package ztml

import (
	"math"
	"strings"
)

// expr is a parsed expression. Expressions never change after parsing.
type expr interface {
	eval(r *renderer) (any, error)
}

type literal struct{ value any }

func (e literal) eval(*renderer) (any, error) { return e.value, nil }

type listExpr struct{ items []expr }

func (e *listExpr) eval(r *renderer) (any, error) {
	return evalAll(r, e.items)
}

// evalAll evaluates from left to right and stops at the first error.
func evalAll(r *renderer, exprs []expr) ([]any, error) {
	values := make([]any, len(exprs))
	for i, e := range exprs {
		var err error
		if values[i], err = e.eval(r); err != nil {
			return nil, err
		}
	}
	return values, nil
}

type mapExpr struct {
	keys   []string
	values []expr // values[i] belongs to keys[i]
}

func (e *mapExpr) eval(r *renderer) (any, error) {
	values, err := evalAll(r, e.values)
	if err != nil {
		return nil, err
	}
	m := NewMap()
	for i, key := range e.keys {
		m.Set(key, values[i])
	}
	return m, nil
}

// variable is only ever the head of a postfixExpr, which looks the name up
// itself because it has to tell a missing value from nil.
type variable struct{ name string }

func (e variable) eval(r *renderer) (any, error) {
	value, _ := r.variable(e.name)
	return value, nil
}

// appValue is $app.key. It is nil if the host didn't supply it, and never missing.
type appValue struct{ key string }

func (e appValue) eval(r *renderer) (any, error) {
	value, _ := r.app.Get(e.key)
	return value, nil
}

// postfixExpr is a value followed by lookups, such as user.posts[0]?.title.
type postfixExpr struct {
	offset   int
	head     expr
	optional bool // the head is followed by ?
	steps    []step
}

type step struct {
	key      expr
	dot      bool // .key rather than [key]
	optional bool // the step is followed by ?
}

func (e *postfixExpr) eval(r *renderer) (any, error) {
	value, err := e.head.eval(r)
	if err != nil {
		return nil, err
	}
	found := true
	if v, ok := e.head.(variable); ok {
		_, found = r.variable(v.name)
	}
	if !found && !e.optional && r.mode == Strict {
		return nil, r.fail(e.offset, MissingValue, "this variable was not supplied")
	}
	if value == nil && e.optional {
		return nil, nil
	}
	for _, s := range e.steps {
		key, err := s.key.eval(r)
		if err != nil {
			return nil, err
		}
		value, found = lookup(value, key, s.dot)
		if !found && !s.optional && r.mode == Strict {
			return nil, r.fail(e.offset, MissingValue, "a value in this path is missing")
		}
		if value == nil && s.optional {
			return nil, nil
		}
	}
	return value, nil
}

const maxRangeLength = 10000

const maxSafeInteger = 1<<53 - 1

func isSafeInteger(value any) (float64, bool) {
	f, ok := value.(float64)
	return f, ok && f == math.Trunc(f) && math.Abs(f) <= maxSafeInteger
}

type rangeExpr struct {
	offset     int // where the .. is
	start, end expr
}

func (e *rangeExpr) eval(r *renderer) (any, error) {
	bounds, err := evalAll(r, []expr{e.start, e.end})
	if err != nil {
		return nil, err
	}
	start, startOK := isSafeInteger(bounds[0])
	end, endOK := isSafeInteger(bounds[1])
	if !startOK || !endOK {
		return nil, r.fail(e.offset, TypeError, "range bounds must be whole numbers")
	}
	if end-start+1 > maxRangeLength {
		return nil, r.fail(e.offset, LimitExceeded, "range has more than 10000 items")
	}
	list := []any{}
	for n := start; n <= end; n++ {
		list = append(list, n)
	}
	return list, nil
}

type notExpr struct{ operand expr }

func (e *notExpr) eval(r *renderer) (any, error) {
	value, err := e.operand.eval(r)
	return !truthy(value), err
}

// logicExpr is `and` or `or`. The right side is skipped when the left side
// already decides the result: false for `and`, true for `or`.
type logicExpr struct {
	left, right expr
	stopOn      bool
}

func (e *logicExpr) eval(r *renderer) (any, error) {
	left, err := e.left.eval(r)
	if err != nil || truthy(left) == e.stopOn {
		return e.stopOn, err
	}
	right, err := e.right.eval(r)
	return truthy(right), err
}

type compareExpr struct {
	op          string
	offset      int // where the operator is
	left, right expr
}

func (e *compareExpr) eval(r *renderer) (any, error) {
	sides, err := evalAll(r, []expr{e.left, e.right})
	if err != nil {
		return nil, err
	}
	left, right := sides[0], sides[1]
	var result, ok bool
	switch e.op {
	case "==":
		return equal(left, right), nil
	case "!=":
		return !equal(left, right), nil
	case "contains":
		result, ok = contains(left, right)
	default:
		result, ok = order(e.op, left, right)
	}
	if !ok {
		return nil, r.fail(e.offset, TypeError, e.op+" doesn't work with these types")
	}
	return result, nil
}

// contains returns ok = false for unsupported types.
func contains(value, wanted any) (result, ok bool) {
	switch value := value.(type) {
	case nil:
		return false, true
	case []any:
		for _, item := range value {
			if equal(item, wanted) {
				return true, true
			}
		}
		return false, true
	case string, *Map:
		if wanted == nil {
			return false, true
		}
		text, ok := wanted.(string)
		if !ok {
			return false, false
		}
		if m, isMap := value.(*Map); isMap {
			_, found := m.Get(text)
			return found, true
		}
		return strings.Contains(value.(string), text), true
	}
	return false, false
}

// order handles < <= > >=. It returns ok = false for unsupported types.
func order(op string, left, right any) (result, ok bool) {
	switch left := left.(type) {
	case float64:
		if right, ok := right.(float64); ok {
			return compare(op, left, right), true
		}
	case string:
		// Go compares strings by UTF-8 bytes, which is code point order.
		if right, ok := right.(string); ok {
			return compare(op, left, right), true
		}
	}
	return false, false
}

func compare[T float64 | string](op string, a, b T) bool {
	switch op {
	case "<":
		return a < b
	case "<=":
		return a <= b
	case ">":
		return a > b
	}
	return a >= b
}

type filterExpr struct {
	name       string
	offset     int // where the filter name is
	input      expr
	filter     filter
	hostFilter bool
	args       []expr
}

func (e *filterExpr) eval(r *renderer) (any, error) {
	input, err := e.input.eval(r)
	if err != nil {
		return nil, err
	}
	args, err := evalAll(r, e.args)
	if err != nil {
		return nil, err
	}
	if e.hostFilter {
		if input == nil {
			return nil, nil
		}
		return r.evalHostFilter(e.name, e.offset, input, args)
	}
	if input == nil && !e.filter.takesNil {
		return nil, nil
	}
	result, err := e.filter.apply(input, args)
	if err != nil {
		code := TypeError
		if _, ok := err.(valueError); ok {
			code = ValueError
		}
		return nil, r.fail(e.offset, code, err.Error())
	}
	return result, nil
}
