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

For now (settled by review C4): invalid data is **not** a template error, so
`Json::decode`, `Host::bind` and `Ztml::render` throw a separate
`Ztml\ZtmlDataError` (a `RuntimeException`, no §3 code or template position).
For JSON input it also carries a line:column in the JSON text (code points) as
a convenience. The §3 codes are only about templates. No conformance case feeds
invalid data, so this does not affect the suite.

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
of data. No conformance case covers it. The slice 1–6 review confirmed this
reading (G5) and the upper-case-only CDATA reading (G4); both stay as they are
because 0.1.0 is frozen. G2's documented depth limit and G3's whitespace reading
also stay.

## A1. "only the string is an error" vs the earliest-error rule (§4.5, §3)

§4.5 says that when the text/attribute ends first and a string literal in the
interpolation is unclosed, "only the string is an error". It is unclear whether
this overrides §3's "the compile error with the earliest position is reported".

- Reading A: "only the string" just means the interpolation is not *also*
  reported as unclosed; §3 still reports the earliest error, including one
  inside the interpolation before the string.
- Reading B: the unclosed string is the only error reported for that
  interpolation, hiding any earlier error inside it.

Example: `{{ a" }}` with `a` undeclared — Reading A gives `undeclared-variable`
at `a` (1:4); Reading B gives `syntax-error` at the opening quote (1:5).

For now (review A1): Reading A. The interpolation's expression is still parsed
when it is unclosed, so an earlier error inside it wins. The same applies to a
tag that never ends: `<b title="{{ 1" x` is `syntax-error` at the `<` (1:1).

## A2. Two rules at one `{{` position (§6.3, §8.5, §3)

A `{{` can break two rules at the same offset: it stands where interpolation is
not allowed / not safe (`invalid-interpolation`), and it is unclosed or its
content is broken (`syntax-error`). The spec does not say which is reported when
both land on the same `{{`.

- Reading A: the place/safety check is decided *before* the content is parsed or
  whether it is closed (§8.5 "before its expr is parsed"), so
  `invalid-interpolation` wins at that position.
- Reading B: whichever error the scanner happens to record first wins.

Example: `<b onclick="/{{ 1">x</b>` — Reading A gives `invalid-interpolation`
at the `{{` (1:14); Reading B gives `syntax-error` there.

For now (review A2): Reading A. At equal offsets `invalid-interpolation` is
reported before `syntax-error`. This also covers `</p {{ 1 }}>` and
`<set by="{{ 1">`.

## A3. Unsupported references outside a string (§6.4)

§6.4 says an unsupported reference in an expression is a `syntax-error`, but it
does not say whether the reference disappears (so its neighbors join into one
token) or stands as a token that doesn't fit.

- Reading A: it is a token that doesn't fit; it must not disappear and join its
  neighbors. The error is a `syntax-error` at its `&`, unless something before
  it is wrong.
- Reading B: it decodes to nothing, so `e&nbsp;1` reads as the identifier `e1`.

Example: `<!-- @props e -->{{ e&nbsp;1 }}` — Reading A gives `syntax-error` at
the `&` (1:22); Reading B gives `undeclared-variable` at `e` (1:21) because it
reads `e1`.

For now (review A3): Reading A. Outside a string literal the unsupported
reference is kept as a character the expression lexer rejects at the `&`
position, so neighbors never join. Inside a string it stays a `syntax-error` at
the opening quote.
