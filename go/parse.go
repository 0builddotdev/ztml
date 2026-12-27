package ztml

import (
	"regexp"
	"strconv"
	"strings"
)

const whitespace = " \t\r\n"

var reservedWords = map[string]bool{
	"true": true, "false": true, "nil": true, "empty": true, "and": true,
	"or": true, "not": true, "contains": true, "in": true,
}

// parser reads the inside of one {{ }}, directive value or statement comment.
//
// The expression methods follow the grammar in SPEC §5.4, one method per rule,
// from the loosest binding to the tightest:
//
//	pipe > or > and > not > comparison > postfix > primary
type parser struct {
	c        *compiler
	source   // the text to read
	pos      int
	end      int    // where the closing }}, quote or --> is
	depth    int    // how many brackets and not are open
	reported *Error // the earliest error that didn't stop the parser
}

// maxNesting is how deeply an expression can be nested, and the JSON in a
// data-zt-json-merge (SPEC §5.4, §7.2).
const maxNesting = 100

// nested parses what is inside the bracket or not at start.
func (p *parser) nested(start int, parse func() (expr, error)) (expr, error) {
	if p.depth == maxNesting {
		return nil, p.fail(start, SyntaxError, "this expression is nested too deeply")
	}
	p.depth++
	defer func() { p.depth-- }()
	return parse()
}

// report records an error and lets parsing go on, because an error with an
// earlier position may still turn up. Syntax errors stop the parser instead.
func (p *parser) report(offset int, code, message string) {
	if p.reported == nil || p.at(offset) < p.reported.offset {
		p.reported = errorAt(p.c.src, p.at(offset), code, message)
	}
}

// earliest returns whichever comes first: the reported error or err.
func (p *parser) earliest(err error) error {
	if p.reported == nil {
		return err
	}
	if stopped, ok := err.(*Error); ok && stopped.offset < p.reported.offset {
		return err
	}
	return p.reported
}

// finish checks that nothing is left to read. err is the error so far.
func (p *parser) finish(err error) error {
	// Not peek() != 0, because the template itself can contain a NUL character.
	if p.skipSpace(); err == nil && p.pos < p.end {
		err = p.unexpected()
	}
	return p.earliest(err)
}

func (p *parser) fail(offset int, code, message string) error {
	return errorAt(p.c.src, p.at(offset), code, message)
}

// unexpected is the syntax error for the token at the current position.
func (p *parser) unexpected() error {
	if p.pos >= p.end {
		return p.fail(p.pos, SyntaxError, "something is missing here")
	}
	return p.fail(p.pos, SyntaxError, "unexpected "+strconv.QuoteRune([]rune(p.rest())[0]))
}

// ---- Tokens

func (p *parser) rest() string { return p.src[p.pos:p.end] }

func (p *parser) skipSpace() {
	for p.pos < p.end && strings.IndexByte(whitespace, p.src[p.pos]) >= 0 {
		p.pos++
	}
}

// peek returns the next character after whitespace, or 0 at the end.
func (p *parser) peek() byte {
	p.skipSpace()
	if p.pos >= p.end {
		return 0
	}
	return p.src[p.pos]
}

// accept consumes token if it comes next.
func (p *parser) accept(token string) bool {
	p.skipSpace()
	if !strings.HasPrefix(p.rest(), token) {
		return false
	}
	p.pos += len(token)
	return true
}

// expect is accept for a token that has to be there.
func (p *parser) expect(token string) error {
	if !p.accept(token) {
		return p.unexpected()
	}
	return nil
}

func isDigit(ch byte) bool { return '0' <= ch && ch <= '9' }

func isLetter(ch byte) bool {
	return ch == '_' || 'a' <= ch && ch <= 'z' || 'A' <= ch && ch <= 'Z'
}

// word reads [A-Za-z_][A-Za-z0-9_]*, or returns "" without moving.
func (p *parser) word() string {
	start := p.pos
	for p.pos < p.end {
		ch := p.src[p.pos]
		if !isLetter(ch) && (p.pos == start || !isDigit(ch)) {
			break
		}
		p.pos++
	}
	return p.src[start:p.pos]
}

// keyword consumes want if it is the whole next word.
func (p *parser) keyword(want string) bool {
	p.skipSpace()
	start := p.pos
	if p.word() == want {
		return true
	}
	p.pos = start
	return false
}

// name reads a variable name and returns it with its offset.
func (p *parser) name() (string, int, error) {
	p.skipSpace()
	start := p.pos
	name := p.word()
	if name == "" {
		return "", start, p.unexpected()
	}
	if reservedWords[name] {
		return "", start, p.fail(start, SyntaxError, name+" is a reserved word")
	}
	return name, start, nil
}

var numberPattern = regexp.MustCompile(`^-?(0|[1-9][0-9]*)(\.[0-9]+)?([eE][+-]?[0-9]+)?`)

func (p *parser) number() (float64, error) {
	start := p.pos
	match := numberPattern.FindStringSubmatch(p.rest())
	if match == nil {
		return 0, p.fail(start, SyntaxError, "- must be followed by a number")
	}
	p.pos += len(match[0])
	if p.pos < p.end {
		next := p.src[p.pos]
		if isDigit(next) {
			return 0, p.fail(start, SyntaxError, "a number can't start with 0")
		}
		if (next == 'e' || next == 'E') && match[3] == "" {
			return 0, p.fail(start, SyntaxError, "the exponent has no digits")
		}
	}
	f, err := strconv.ParseFloat(match[0], 64)
	if err != nil {
		return 0, p.fail(start, SyntaxError, "number is too large")
	}
	return f, nil
}

var escapes = map[byte]byte{'\\': '\\', '"': '"', '\'': '\'', 'n': '\n', 'r': '\r', 't': '\t'}

func (p *parser) stringLiteral() (string, error) {
	start := p.pos
	quote := p.src[start]
	var value strings.Builder
	for p.pos++; p.pos < p.end; p.pos++ {
		ch := p.src[p.pos]
		if ch == quote {
			p.pos++
			return value.String(), nil
		}
		if ch == '\n' || ch == '\r' {
			break
		}
		if p.unknownRef[p.pos] {
			return "", p.fail(start, SyntaxError, "use &lt; &gt; &amp; &quot; &apos; or a number such as &#160;")
		}
		if ch == '\\' {
			p.pos++
			if p.pos >= p.end {
				break
			}
			escaped, ok := escapes[p.src[p.pos]]
			if !ok {
				return "", p.fail(start, SyntaxError, "string has an invalid escape")
			}
			ch = escaped
		}
		value.WriteByte(ch)
	}
	return "", p.fail(start, SyntaxError, "string is never closed")
}

// ---- Statements (SPEC §5.3)

func (p *parser) statement() error {
	p.skipSpace()
	at := p.pos
	p.pos++ // the @
	switch name := p.word(); name {
	case "props":
		return p.props(at)
	case "layout":
		return p.layout(at)
	case "assign":
		return p.assign()
	default:
		return p.fail(at, SyntaxError, "unknown statement @"+name)
	}
}

func (p *parser) props(at int) error {
	switch {
	case p.c.hasProps:
		return p.fail(at, InvalidProps, "a file can have only one @props")
	case p.c.hasOutput:
		return p.fail(at, InvalidProps, "@props must come before any output")
	case p.c.hasAssign:
		return p.fail(at, InvalidProps, "@props must come before @assign")
	}
	p.c.hasProps = true
	inputs, err := p.declarations()
	p.c.file.body.inputs = inputs
	if p.c.layout != nil {
		p.c.layout.scope = p.c.scope
	}
	return p.finish(err)
}

func (p *parser) assign() error {
	name, offset, err := p.name()
	if err == nil && name == "forloop" {
		err = p.fail(offset, SyntaxError, "forloop can't be assigned")
	}
	// == is one token, so it isn't the = of the statement.
	p.skipSpace()
	if err == nil && (strings.HasPrefix(p.rest(), "==") || !p.accept("=")) {
		err = p.unexpected()
	}
	if err != nil {
		return err
	}
	value, err := p.pipe()
	if err := p.finish(err); err != nil {
		return err
	}
	p.c.nodes = append(p.c.nodes, node{assign: name, expr: value})
	p.c.declare(name)
	p.c.hasAssign = true
	return nil
}

// ---- Expressions (SPEC §5.4)

// pipe is an expression with optional filters. Lists of things separated by
// commas call or() instead, which is why a filter there needs parentheses.
func (p *parser) pipe() (expr, error) {
	left, err := p.or()
	for err == nil && p.accept("|") {
		left, err = p.filter(left)
	}
	return left, err
}

func (p *parser) filter(input expr) (expr, error) {
	p.skipSpace()
	offset := p.pos
	name := p.word()
	if name == "" {
		return nil, p.unexpected()
	}
	var args []expr
	if p.accept(":") {
		for {
			arg, err := p.or()
			if err != nil {
				return nil, err
			}
			args = append(args, arg)
			if !p.accept(",") {
				break
			}
		}
	}
	f, ok := filters[name]
	if ok {
		if len(args) < f.minArgs || len(args) > f.maxArgs {
			p.report(offset, WrongArity, name+" got the wrong number of arguments")
		}
		return &filterExpr{name: name, offset: p.at(offset), input: input, filter: f, args: args}, nil
	}
	if p.c.hostFilters[name] {
		arity := hostFilterArity[name]
		if len(args) < arity[0] || len(args) > arity[1] {
			p.report(offset, WrongArity, name+" got the wrong number of arguments")
		}
		return &filterExpr{name: name, offset: p.at(offset), input: input, hostFilter: true, args: args}, nil
	}
	p.report(offset, UnknownFilter, "there is no filter named "+name)
	return &filterExpr{name: name, offset: p.at(offset), input: input, filter: f, args: args}, nil
}

func (p *parser) or() (expr, error) {
	left, err := p.and()
	for err == nil && p.keyword("or") {
		var right expr
		right, err = p.and()
		left = &logicExpr{left: left, right: right, stopOn: true}
	}
	return left, err
}

func (p *parser) and() (expr, error) {
	left, err := p.not()
	for err == nil && p.keyword("and") {
		var right expr
		right, err = p.not()
		left = &logicExpr{left: left, right: right, stopOn: false}
	}
	return left, err
}

func (p *parser) not() (expr, error) {
	p.skipSpace()
	start := p.pos
	if p.keyword("not") {
		operand, err := p.nested(start, p.not)
		return &notExpr{operand}, err
	}
	return p.comparison()
}

func (p *parser) comparison() (expr, error) {
	p.skipSpace()
	start := p.pos
	leftIsEmpty := p.keyword("empty")
	var left expr = literal{emptyWord{}}
	if !leftIsEmpty {
		var err error
		if left, err = p.postfix(); err != nil {
			return nil, err
		}
	}

	op, opOffset := p.operator()
	isEquality := op == "==" || op == "!="
	if leftIsEmpty && !isEquality {
		return nil, p.fail(start, SyntaxError, "empty only works with == and !=")
	}
	if op == "" {
		return left, nil
	}

	p.skipSpace()
	start = p.pos
	var right expr = literal{emptyWord{}}
	if !p.keyword("empty") {
		var err error
		if right, err = p.postfix(); err != nil {
			return nil, err
		}
	} else if !isEquality {
		return nil, p.fail(start, SyntaxError, "empty only works with == and !=")
	}
	return &compareExpr{op: op, offset: p.at(opOffset), left: left, right: right}, nil
}

// operator consumes a comparison operator, or returns "" without moving.
func (p *parser) operator() (string, int) {
	p.skipSpace()
	offset := p.pos
	if p.keyword("contains") {
		return "contains", offset
	}
	for _, op := range []string{"==", "!=", "<=", ">=", "<", ">"} {
		if p.accept(op) {
			return op, offset
		}
	}
	return "", offset
}

func (p *parser) postfix() (expr, error) {
	p.skipSpace()
	result := &postfixExpr{offset: p.at(p.pos)}
	var err error
	if result.head, err = p.primary(); err != nil {
		return nil, err
	}
	result.optional = p.accept("?")
	for {
		var next step
		switch {
		case p.peek() == '.' && !strings.HasPrefix(p.rest(), ".."):
			p.pos++
			p.skipSpace()
			key := p.word()
			if key == "" {
				return nil, p.unexpected()
			}
			next = step{key: literal{key}, dot: true}
		case p.accept("["):
			key, err := p.nested(p.pos-1, p.pipe)
			if err != nil {
				return nil, err
			}
			if err := p.expect("]"); err != nil {
				return nil, err
			}
			next = step{key: key}
		default:
			return result, nil
		}
		next.optional = p.accept("?")
		result.steps = append(result.steps, next)
	}
}

func (p *parser) primary() (expr, error) {
	switch ch := p.peek(); {
	case ch == '"' || ch == '\'':
		value, err := p.stringLiteral()
		return literal{value}, err
	case ch == '-' || isDigit(ch):
		value, err := p.number()
		return literal{value}, err
	case ch == '[':
		return p.nested(p.pos, p.list)
	case ch == '{':
		return p.nested(p.pos, p.mapLiteral)
	case ch == '(':
		return p.nested(p.pos, p.group)
	case ch == '$':
		return p.app()
	case p.keyword("nil"):
		return literal{nil}, nil
	case p.keyword("true"):
		return literal{true}, nil
	case p.keyword("false"):
		return literal{false}, nil
	}
	name, offset, err := p.name()
	if err != nil {
		return nil, err
	}
	return p.variable(name, offset), nil
}

func (p *parser) variable(name string, offset int) variable {
	if !p.c.isDeclared(name) {
		p.report(offset, UndeclaredVariable, name+" is not declared here")
	}
	return variable{name}
}

// app reads $app.key. The key has to be written out, so that a host can find out
// which ones a template uses.
func (p *parser) app() (expr, error) {
	start := p.pos
	p.pos++ // the $
	if p.word() != "app" {
		p.pos = start
		return nil, p.unexpected()
	}
	if p.peek() != '.' || strings.HasPrefix(p.rest(), "..") {
		return nil, p.unexpected()
	}
	p.pos++
	p.skipSpace()
	key := p.word()
	if key == "" {
		return nil, p.unexpected()
	}
	if !p.c.appKeys[key] {
		p.report(start, UndeclaredVariable, "the host has not registered $app."+key)
	}
	return appValue{key}, nil
}

func (p *parser) list() (expr, error) {
	p.pos++ // the [
	list := &listExpr{}
	for !p.accept("]") {
		item, err := p.or()
		if err != nil {
			return nil, err
		}
		list.items = append(list.items, item)
		if !p.accept(",") {
			return list, p.expect("]")
		}
	}
	return list, nil
}

func (p *parser) mapLiteral() (expr, error) {
	p.pos++ // the {
	m := &mapExpr{}
	for !p.accept("}") {
		var key string
		var err error
		if ch := p.peek(); ch == '"' || ch == '\'' {
			key, err = p.stringLiteral()
		} else if key = p.word(); key == "" {
			err = p.unexpected()
		}
		if err == nil {
			err = p.expect(":")
		}
		if err != nil {
			return nil, err
		}
		value, err := p.or()
		if err != nil {
			return nil, err
		}
		m.keys = append(m.keys, key)
		m.values = append(m.values, value)
		if !p.accept(",") {
			return m, p.expect("}")
		}
	}
	return m, nil
}

// group is (expression) or a range (start..end).
func (p *parser) group() (expr, error) {
	p.pos++ // the (
	inner, err := p.pipe()
	if err != nil {
		return nil, err
	}
	p.skipSpace()
	offset := p.pos
	if p.accept("..") {
		end, err := p.pipe()
		if err != nil {
			return nil, err
		}
		inner = &rangeExpr{offset: p.at(offset), start: inner, end: end}
	}
	return inner, p.expect(")")
}
