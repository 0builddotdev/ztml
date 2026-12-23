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

## Audit of 0.3.0-draft

Second-reader audit of `git diff v0.2.0 main -- SPEC.md CHANGELOG.md` (the
0.3.0-draft changes), as SPEC.md §2 asks. Verdict on each "Settled" rule: is it
the best reading or merely one that is easy for an engine, is it clear enough to
build from, and does it close what I reported? I agree with all nine; notes and
one observation follow. None of my reported gaps is left open.

1. **Form feed isn't whitespace in a statement comment (§5.3).** Best reading.
   §5.3 used "whitespace" three times; the "only whitespace may precede @props"
   rule already named a set without FF, so excluding FF everywhere in §5.3 makes
   the section self-consistent. Clear: "a comment with one before the `@` is an
   ordinary comment" is directly buildable. Closes **G3** (Reading B). Observation,
   not disagreement: this is a deliberate narrowing relative to §6 (whose HTML
   whitespace includes FF); the spec now says so explicitly, which is what was
   missing. The PHP engine must switch its §5.3 whitespace set to space/tab/CR/LF.

2. **An unclosed string doesn't hide an earlier error (§4.5).** Best reading — it
   is just §3's earliest-position rule applied inside an unclosed interpolation.
   Clear, with a worked example (`{{ usr" }}` → `undeclared-variable`). Closes
   **A1** (Reading A). The engine already does this.

3. **`{{` where it isn't allowed is always `invalid-interpolation` (§6.3).** Best
   reading: place is decided before content, so what follows the `{{` is
   irrelevant. Clear ("even if the interpolation is unclosed or has a mistake in
   it"). Closes **A2** (Reading A). The engine already does this, and it does not
   conflict with H3 (an *allowed* place with a broken/unclosed expression is a
   `syntax-error`, not a place error).

4. **Unsupported reference outside a string is `syntax-error` at its `&` (§6.4).**
   Best reading: consistent with "a decoded character has the position of its
   `&`" and with the reference being a token that doesn't fit rather than
   vanishing. Clear. Closes **A3** (Reading A). The engine already does this.

5. **`syntax-error` in an argument beats `unknown-filter` (§5.4).** Best reading —
   it generalizes the existing `wrong-arity` rule and follows §3. Clear ("Both are
   checked only once all arguments have been parsed"). Extends **H4** to
   `unknown-filter`. The engine already does this (per-filter argument span).

6. **`@props1` / `@props_x` are unknown statements (§5.3).** Best reading: the
   name is a whole `word` (§5.4), consistent with tokenization everywhere else;
   reading only letters would misread `@props1` as `@props`. Clear. New fix needed
   in the PHP engine (it currently reads letters only). No earlier gap — this is a
   newly settled ambiguity.

7. **Error inside a special element doesn't hide an unclosed directive (§5.2).**
   Best reading — §3 earliest-position; the directive's `<` always precedes the
   special element inside it. The qualifier "that has its end tag" is the load-
   bearing part and is clear enough: a special element *without* its end tag is a
   break-off and still suppresses the check. Closes **H2b**. The engine already
   does this (`breakOff`).

8. **Wrong place in a chain is `invalid-directive` even with a missing value
   (§5.2).** Best reading: placement doesn't depend on the expression, so it is
   checked before `=`/value, like the combination rules. Clear. New fix needed in
   the PHP engine (`<b data-zt-elsif></b>` must be `invalid-directive`, not
   `syntax-error`). No earlier gap.

9. **Rejected data isn't a template error; depth may be limited (§4.1).** Best
   reading: data is outside the §3 template-error surface. Clear ("How it is
   reported is up to the implementation", "must document its limit"). Closes
   **G1** and **G2**. The added "also in keys" for unpaired surrogates is clear;
   the engine's decoder/host binding must reject them in keys too (to verify).

**Other wording changes (not "Settled").** §5.3 `@props` now says "only whitespace
and `@layout` may precede it" and "Whether something else before it has any output
doesn't matter: `{{ nil }}` isn't allowed either" — this confirms **G5** (Reading
A, compile-time, data-independent). §6.1 now writes `<![CDATA[` "in upper case
only, as in HTML", which explicitly settles **G4** (Reading A). Both match what the
engine already does.

**Still open:** none of G1–G5 or A1–A3. G4, previously left as a reading because
0.1.0 was frozen, is now explicit in the spec text.

**Disagreements:** none. Every settled rule is the reading I would choose, and each
is now stated clearly enough to implement without guessing. The only judgment call
is #1 (excluding FF), which is a reasonable policy choice now made explicit rather
than a forced consequence of §6; I note it but do not object.

## HB1. Uninitialized typed public properties (§4.2)

The PHP row says "Other object → map of its public properties; without any, it is
an error unless it is a `stdClass`." It does not say what a *declared public typed
property that was never initialized* binds to. `get_object_vars()` omits such a
property (reading it would throw), so it is invisible to the obvious implementation.

- Reading A: go by `get_object_vars()`. An uninitialized property is simply not
  there, so it is silently dropped; an object whose only public properties are
  uninitialized counts as "without any" and is an error.
- Reading B: a declared public property is still a public property. One with no
  value can't be converted, so it is an error that says where it is (the spirit of
  "what can't be converted is an error … it never becomes `nil`, `{}` or text").

Example: host data `new Post()` where `class Post { public string $title; public
int $views = 0; }` and `$title` was never set, rendered by `{{ post.views }}`.
Reading A binds `{views: 0}` (title gone); Reading B is a data error at `post.title`.

For now: **Reading B** — an uninitialized public property is a `ZtmlDataError`
naming its path (`post.title`). It never silently disappears. No conformance case
covers host objects, so this does not affect the suite.

## HB2. Row precedence: a backed enum that is also JsonSerializable (§4.2)

The PHP row lists `JsonSerializable → its result` *before* `Backed enum → its
value`. An enum may implement `JsonSerializable`, so both rows can match one value
and the spec does not say which wins. (The same question arises for a
`DateTimeInterface` that implements `JsonSerializable`, and for a `Traversable`
that implements `JsonSerializable` — the word "other" before `Traversable`/`object`
suggests those rows only apply when no earlier row matched.)

- Reading A: the table is ordered; the first matching row wins, so
  `jsonSerialize()` is used even for a backed enum.
- Reading B: "Backed enum → its value" is absolute for enums; the enum row wins
  over `JsonSerializable`.

Example: `enum E: int implements JsonSerializable { case A = 1; public function
jsonSerialize(): mixed { return 'custom'; } }` rendered by `{{ e }}`. Reading A
prints `custom`; Reading B prints `1`.

For now: **Reading A** — rows are tried in table order (DateTimeInterface,
JsonSerializable, enum, Traversable, other object), so `jsonSerialize()` wins. This
also makes "other Traversable"/"other object" read naturally as "not matched above".
No conformance case covers host enums, so this does not affect the suite.
