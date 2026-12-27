package ztml

import (
	"fmt"
	"strings"
	"unicode/utf8"
)

// Error codes (SPEC §3).
const (
	SyntaxError          = "syntax-error"
	InvalidProps         = "invalid-props"
	InvalidLayout        = "invalid-layout"
	DuplicateDeclaration = "duplicate-declaration"
	UnknownDirective     = "unknown-directive"
	InvalidDirective     = "invalid-directive"
	InvalidInterpolation = "invalid-interpolation"
	UndeclaredVariable   = "undeclared-variable"
	UnknownFilter        = "unknown-filter"
	WrongArity           = "wrong-arity"
	MissingValue         = "missing-value"
	TypeError            = "type-error"
	ValueError           = "value-error"
	LimitExceeded        = "limit-exceeded"
	NotPrintable         = "not-printable"
	UnknownBlock         = "unknown-block"
	UnknownSlot          = "unknown-slot"
	UnknownInput         = "unknown-input"
	MissingInput         = "missing-input"
)

// Error is a compile or render error at a position in the original template.
// Line and Column start at 1, and Column counts code points.
type Error struct {
	File    string // the path of the template, or "" for Compile
	Code    string
	Line    int
	Column  int
	Message string

	offset int   // the same position as a byte offset
	cause  error // underlying error for host filter failures (SPEC §10.4)
}

func (e *Error) Unwrap() error { return e.cause }

func (e *Error) Error() string {
	file := ""
	if e.File != "" {
		file = e.File + ".html:"
	}
	return file + fmt.Sprintf("%d:%d: %s: %s", e.Line, e.Column, e.Code, e.Message)
}

// errorAt builds an Error from a byte offset in the template source.
func errorAt(src string, offset int, code, message string) *Error {
	before := src[:offset]
	lineStart := strings.LastIndexByte(before, '\n') + 1
	return &Error{
		Code:    code,
		Line:    strings.Count(before, "\n") + 1,
		Column:  utf8.RuneCountInString(before[lineStart:]) + 1,
		Message: message,
		offset:  offset,
	}
}
