package ztml

import (
	"regexp"
	"strconv"
	"strings"
	"unicode/utf8"
)

// source is text for the parser. In {{ }} its character references are already
// decoded, so offsets says where each byte came from in the template.
type source struct {
	src        string
	offsets    []int        // nil when nothing was decoded
	base       int          // added to a position when offsets is nil
	unknownRef map[int]bool // positions of an & that starts an unsupported reference
}

func (s source) at(pos int) int {
	if s.offsets == nil {
		return s.base + pos
	}
	return s.offsets[pos]
}

var refPattern = regexp.MustCompile(`^&(?:#([0-9]+)|#[xX]([0-9A-Fa-f]+)|([A-Za-z][A-Za-z0-9]*));`)

var namedRefs = map[string]rune{"lt": '<', "gt": '>', "amp": '&', "quot": '"', "apos": '\''}

// decode reads src[from:to] and decodes its character references once.
func decode(src string, from, to int) source {
	text := src[from:to]
	if !strings.Contains(text, "&") {
		return source{src: text, base: from}
	}
	var out strings.Builder
	s := source{unknownRef: map[int]bool{}}
	// step is 0 when every byte of part comes from the same reference.
	write := func(part string, offset, step int) {
		for i := range len(part) {
			s.offsets = append(s.offsets, offset+i*step)
		}
		out.WriteString(part)
	}
	for i := 0; i < len(text); {
		match := []string(nil)
		if text[i] == '&' {
			match = refPattern.FindStringSubmatch(text[i:])
		}
		if match == nil {
			write(text[i:i+1], from+i, 1)
			i++
			continue
		}
		ch, ok := reference(match)
		if !ok {
			s.unknownRef[out.Len()] = true
			write(match[0], from+i, 1)
		} else {
			write(string(ch), from+i, 0)
		}
		i += len(match[0])
	}
	s.offsets = append(s.offsets, to)
	s.src = out.String()
	return s
}

func reference(match []string) (rune, bool) {
	if name := match[3]; name != "" {
		ch, ok := namedRefs[name]
		return ch, ok
	}
	digits, base := match[1], 10
	if digits == "" {
		digits, base = match[2], 16
	}
	n, err := strconv.ParseInt(digits, base, 32)
	ch := rune(n)
	if err != nil || n == 0 || 0x80 <= n && n <= 0x9f || !utf8.ValidRune(ch) {
		return 0, false
	}
	return ch, true
}

// firstUnsupportedRef returns the byte offset of the first character reference
// in src[from:to] that SPEC §6.4 calls unsupported, or -1 if there is none.
func firstUnsupportedRef(src string, from, to int) int {
	for i := from; i < to; {
		if src[i] != '&' {
			i++
			continue
		}
		match := refPattern.FindStringSubmatch(src[i:to])
		if match == nil {
			i++
			continue
		}
		if _, ok := reference(match); !ok {
			return i
		}
		i += len(match[0])
	}
	return -1
}
