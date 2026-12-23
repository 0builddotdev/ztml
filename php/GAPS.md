# Spec gaps found while writing the PHP engine

Each entry names the spec section, the two possible readings, an example
template, and what the PHP engine does for now. These are reported, not guessed
silently (PORTING.md ground rule 2). The spec wins over the tests; none of these
change a released rule, they record places where the spec is silent or unclear.

## G1. Error code and position for invalid `data.json` (§4.1)

§4.1 says the JSON decoder must reject non-finite numbers, invalid UTF-8 and
unpaired surrogate escapes, but it names no error code or position for invalid
*data* (the §3 codes are for template compile/render errors).

- Reading A: data errors are outside the conformance surface; any clear error is
  fine.
- Reading B: data errors should reuse a §3 code and a position in the JSON text.

Example: `data.json` containing `"\ud800"`.

For now: `Json::decode` throws `ZtmlError` with code `syntax-error` and a
line:column in the JSON text (code points). No conformance case feeds invalid
data, so this does not affect the suite.

## G2. Maximum JSON nesting depth (§4.1)

The spec sets no limit on JSON nesting depth. An unbounded recursive decoder
can exhaust the PHP stack on hostile input.

- Reading A: accept any depth the host can handle.
- Reading B: a decoder may impose a documented limit and reject deeper input.

Example: `data.json` = 100000 nested `[`.

For now: `Json::decode` rejects nesting deeper than 1024 with `syntax-error`.
This is a documented host limit (README), not a language rule.

## G3. Which whitespace set in §5.3 (FF ambiguity)

§5.3 uses "whitespace" in three places without one definition:

1. "whose first non-whitespace character is `@`" (statement detection),
2. the separators allowed between `@props` names,
3. "only whitespace (spaces, tabs, CR and LF) ... may precede it" — this one
   *does* define its set, and it excludes FF (U+000C).

§6 defines HTML whitespace as TAB, LF, FF, CR, SPACE (includes FF).

- Reading A: (1) and (2) use the §6 set (FF counts as whitespace).
- Reading B: (1) and (2) use the §5.3 set (FF is not whitespace).

Example: `<!--\f@props x -->` — under A this is a statement comment; under B the
first non-whitespace character is FF, so it is an ordinary comment and is output.

For now: (1) and (2) use the §6 set (TAB LF FF CR SPACE); (3) uses the explicit
§5.3 set (space, tab, CR, LF — no FF). No conformance case exercises FF here.

## G4. Case sensitivity of `<![CDATA[` (§6.1)

§6.1 lists `<![CDATA[` as a syntax-error, written in upper case. HTML5 treats the
CDATA marker case-insensitively.

- Reading A: only the exact upper-case `<![CDATA[` is the error; `<![cdata[` is
  an ordinary declaration running to `>`.
- Reading B: the marker is matched without regard to ASCII case, like names.

Example: `<svg><![cdata[ a ]]></svg>`.

For now: Reading A — the exact upper-case string is matched (the spec writes it
that way and gives no case-insensitivity rule for it). The conformance case
`html/cdata` uses upper case.

## G5. What counts as "output" before `@props` (§5.3)

`@props` is invalid "after output". The spec does not say whether a construct
that *can* produce output but happens to produce none (e.g. `{{ nil }}`, or a
directive element removed at render time) counts as output at compile time.

- Reading A: any output-producing construct counts, regardless of its value
  (compile-time, data-independent).
- Reading B: only bytes actually emitted count (data-dependent).

Example: `{{ nil }}\n<!-- @props x -->`.

For now: Reading A — text with any non-whitespace byte, any interpolation,
ordinary comment, declaration or tag counts as output; whitespace-only text and
statement comments do not. This keeps the check a compile error (§3), independent
of data. No conformance case covers it.
