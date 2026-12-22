package ztml

import (
	"fmt"
	"strings"
)

// JSON output (SPEC §7.1). encoding/json isn't used, because it writes some
// escapes and numbers differently.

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
