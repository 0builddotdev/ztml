package ztml

import (
	"strings"
	"unicode"
)

// Case mapping (SPEC §5.5) is Unicode's full mapping. Go's strings.ToUpper and
// ToLower only map one character to one character, so the exceptions are here.

func upcase(s string) string {
	var out strings.Builder
	for _, ch := range s {
		if special, ok := specialUpper[ch]; ok {
			out.WriteString(special)
		} else {
			out.WriteRune(unicode.ToUpper(ch))
		}
	}
	return out.String()
}

func downcase(s string) string {
	var out strings.Builder
	chars := []rune(s)
	for i, ch := range chars {
		switch {
		case ch == 'İ':
			out.WriteString("i\u0307")
		case ch == 'Σ' && isFinalSigma(chars, i):
			out.WriteRune('ς')
		default:
			out.WriteRune(unicode.ToLower(ch))
		}
	}
	return out.String()
}

func capitalize(s string) string {
	for i := range s {
		if i > 0 { // the start of the second character
			return upcase(s[:i]) + downcase(s[i:])
		}
	}
	return upcase(s)
}

// isFinalSigma reports whether the Σ at position i ends a word.
func isFinalSigma(chars []rune, i int) bool {
	return casedNext(chars, i, -1) && !casedNext(chars, i, +1)
}

// casedNext looks from i in one direction, skips characters that casing
// ignores, and reports whether the next one is a cased letter.
func casedNext(chars []rune, i, direction int) bool {
	for i += direction; i >= 0 && i < len(chars); i += direction {
		if !isCaseIgnorable(chars[i]) {
			return isCased(chars[i])
		}
	}
	return false
}

func isCased(ch rune) bool {
	return unicode.In(ch, unicode.Lower, unicode.Upper, unicode.Title,
		unicode.Other_Lowercase, unicode.Other_Uppercase)
}

// wordPunctuation has the Word_Break values MidLetter, MidNumLet and
// Single_Quote, which count as case-ignorable.
const wordPunctuation = "'.:\u00b7\u0387\u055f\u05f4\u2018\u2019\u2024\u2027\ufe13\ufe52\ufe55\uff07\uff0e\uff1a"

func isCaseIgnorable(ch rune) bool {
	return unicode.In(ch, unicode.Mn, unicode.Me, unicode.Cf, unicode.Lm, unicode.Sk) ||
		strings.ContainsRune(wordPunctuation, ch)
}
