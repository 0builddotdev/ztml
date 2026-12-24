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

## G2. Maximum JSON nesting depth (§4.1) — settled in part by `e6dd533`

The spec set no limit on JSON nesting depth. An unbounded recursive decoder
can exhaust the PHP stack on hostile input.

- Reading A: accept any depth the host can handle.
- Reading B: a decoder may impose a documented limit and reject deeper input.

Example: `data.json` = 100000 nested `[`.

`e6dd533` settled the safety part: §4.1 now says an implementation *may* reject
deeply nested data and *must document its limit*, and that **deep nesting must never
crash it, also in JSON text**. The exact limit stays implementation-defined.

For now: `Json::decode` and `Host::bind` reject nesting deeper than 1024 with a
`ZtmlDataError` (a documented host limit, README), checked while recursing so the
stack never overflows. Verified: 3 MB of `[` is a `ZtmlDataError` in ~0.07s, no crash
(engine test). Separately, `e6dd533` made the *compile-time* nesting limit a language
rule: 100 for expressions (§5.4) and for a `data-zt-json-merge` body (§7.2),
implemented in U3 — that part is no longer a gap.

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

## G6. A template that isn't valid UTF-8 (§4.1, §6, §8.5) — settled in `8f398fe`

**Reading B:** §6 now says that such a file is a `syntax-error` at the first bad byte.

§4.1 requires *data* to be valid UTF-8, but the spec never says a *template* must
be. The scanner and the §3 position mapping work on bytes and count code points, so
they assume UTF-8. The security review (`.tmp/BUGS-php.md`, PHP-3) showed that a
non-UTF-8 byte can turn off the §8.5 JavaScript check: a leading byte such as `E9`
(Latin-1 `é`) is read as a 2-byte sequence and swallows the following quote, so the
check no longer knows where a JS string ends.

- Reading A: a template may be any bytes; non-UTF-8 is accepted and scanned as-is
  (columns then count bytes as if they were code points).
- Reading B: a template must be valid UTF-8; the first invalid byte is a
  `syntax-error` there (what the Go engine does, and the review's suggestion).

Example: a file saved as Latin-1, `<!-- @props x --><b onclick="f('café', '{{ x | json }}')">`
where `é` is the single byte `E9`. Under A it compiles and, with `x` = `');alert(1)//`,
a click runs `alert(1)`; under B it is a `syntax-error` at the `E9`.

For now: unchanged (reading A) — the engine still accepts a non-UTF-8 template. This
is a security hole the review flagged, but the spec is silent, so it is reported here
rather than guessed (hard rule 3); it needs a spec decision. No conformance case feeds
a non-UTF-8 template, so the suite is unaffected.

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

Settled (`5c1f090`): **Reading B** — the spec now says "A typed public property
without a value is an error." An uninitialized public property is a
`ZtmlDataError` naming its path (`post.title`); it never silently disappears. The
engine already did this. No conformance case covers host objects, so this does
not affect the suite.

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

Settled (`5c1f090`): **Reading A** — the spec now says "If a value fits several of
these, the first one in this list counts." Rows are tried in table order
(DateTimeInterface, JsonSerializable, enum, Traversable, other object), so
`jsonSerialize()` wins; "other Traversable"/"other object" read as "not matched
above". The engine already did this. No conformance case covers host enums, so
this does not affect the suite.

## Audit of §4.2, §5.7 and §6.2

Second-reader audit of the new rules (commits `27ef197`, `6816330`, `f56beae`),
written while implementing them independently from the spec. For each rule: is it
clear enough to build from, or can it be read in two ways? Findings from trying to
make a push, a stack or `data-zt-once` give unsafe or surprising output are at the
end. The engine implements the spec as written; the gaps below are reported, not
silently resolved (HB1/HB2 above are the §4.2 ones).

### §4.2 Host binding

- **Error that says where it is.** Clear. The example `posts[1].author` fixes the
  shape; the exact grammar for non-identifier keys and the root is implementation
  freedom (§4.1 "how it is reported is up to the implementation"). The engine uses
  `.name`, `["first name"]`, `[0]` and "the top level".
- **Integer outside ±(2^53 − 1).** Clear, boundary inclusive: `2^53 − 1` binds,
  `2^53` is an error; JSON *text* still rounds (§4.1). No two readings.
- **Date with a time.** Clear: whole seconds (fraction dropped, not rounded), the
  value's zone, `+00:00` for UTC, year 0000–9999. PHP `DateTimeInterface` always
  has a time, so the "with a time" form always applies; year 0 (`0000`) is in range.
- **Enums / Traversable / closures / resources.** Clear, except row precedence when
  one value matches two rows — see **HB2** (backed enum that is also
  `JsonSerializable`). A backed enum's int value still obeys the integer rule (the
  value is bound, not copied), which the spec implies but does not spell out.
- **Object with no public properties.** Clear, except an uninitialized typed public
  property — see **HB1** (the engine errors rather than silently drop it).
- **Data can't contain itself; same object in several places is allowed.** Clear.
  The spec does not say *how* to detect it; a depth limit alone is insufficient
  (two self-references give 2^depth paths), so the engine tracks the current path
  (objects by identity, arrays by a temporary marker). Not a gap — the requirement
  is unambiguous, only the method is left open.
- **`jsonSerialize()` result is checked.** Clear: "→ its result" plus "what can't be
  converted is an error" means the result is bound like any value (cycles, integers,
  UTF-8, closures all apply).

### §6.2 Markup browsers read differently

- **`<noscript>` places** (attribute value, special content, comment, declaration;
  case-insensitive `</noscript` + whitespace/`/`/`>`; also inside `{{ }}`). Clear.
- **noscript's own start-tag attributes.** Read one way: while the start tag is being
  read the element is not open yet, so `</noscript` in its own attribute is not
  "inside an open noscript" and is safe (a browser parses the start tag as a tag).
  The engine takes this reading; it matches browser behaviour. Could be read the
  other way, but this one is the safe and natural one.
- **Directive / statement-comment exemption.** See finding **F1** — the rationale
  "directives aren't output" is not true of `data-zt-html`/`data-zt-render`.
- **Open-element model.** The rules "look only at the file itself and its open
  elements (§5.2)". §5.2 does not define the stack for mismatched end tags; the
  engine pops to the nearest matching name (a stray end tag pops nothing). Minor
  freedom; every conformance case is well-formed, so it does not affect the suite.
- **`<svg>`/`<math>` raw-text rule.** Clear: only the *raw text* elements (not
  text-only, which already error on any markup); a `<` + letter/`/`/`!`/`?` is the
  trigger (`<` + space/quote is safe); `foreignObject` resets the context. No two
  readings.

### §5.7 Once, push and stack

- **once semantics** (first render marks the key even with empty output; later ones
  remove the unit and evaluate nothing; after the loop/condition; a skipped branch
  still counts as taken; fresh per host render; keys shared by all files). Clear,
  and the conformance cases pin each clause.
- **push content** ("what the `<template>` would output with only `data-zt-if=true`,
  which includes its unit"; nested push added first; render order; layout before
  slot content; fill rendered per slot render). Clear.
- **stack deferred fill** (first rendered wins; outputs every push in the whole
  render, also after it; later ones output nothing; body must be whitespace). Clear.
  The spec does not say *how* to output pushes that come later; the engine leaves a
  unique placeholder and fills it after the render (finding **F3**).
- **stack inside a running push** is a render `invalid-directive` (can be across
  files); a stack in a *skipped* push is never reached, so no error. Clear.
- **left-over stacks** (order of first non-empty content; empty-only left out; none
  on error). Clear. How the host receives them is left open — the engine's choice is
  `renderResult()` (finding **F2**).
- **push as unnamed-slot content** (§5.6): a push counts as content, so the slot is
  filled by it (it outputs nothing, pushes to its stack) and `unknown-slot` applies
  when the block has no unnamed slot. Clear once §5.6 and §5.7 are read together.

### Findings (unsafe or surprising output)

- **F1 — `data-zt-html` raw output inside `<noscript>` bypasses the §6.2 check.**
  The noscript rule exempts directive values because "directives … aren't output",
  but `data-zt-html` *is* output, raw. Template:
  `<noscript><p data-zt-html="'</noscript><script>x</script>'"></p></noscript>`.
  The engine compiles it (the `</noscript>` is in a directive value, exempt) and
  outputs `<noscript><p></noscript><script>x</script></p></noscript>`; with JavaScript
  on a browser ends the noscript at the first `</noscript` and runs the script. The
  engine follows the spec as written; the gap is the spec's blanket directive
  exemption, whose rationale does not hold for content-setting directives.
  `data-zt-json` is safe (JSON escapes `<` to `\u003c`); `data-zt-render` could carry
  `</noscript>` text from another file the same way (the rule looks only at the file
  itself). `data-zt-html` is for trusted HTML, so this is only a surprise when its
  value is taken to be checked by the noscript rule — it is not. Suggested fix:
  exempt only directives that produce no output, or also scan content-setting
  directive values / rendered content for `</noscript` when inside a noscript.
  **Settled (`5c1f090`):** §6.2 now states the trusted-HTML reading explicitly —
  the check "doesn't apply to statement comments, or to the values of directives.
  What `data-zt-html` outputs isn't checked here either: its value has to be
  trusted." So this is the spec's deliberate choice, not a bug to patch; the
  engine already follows it (no code change). `data-zt-html` is for trusted HTML.
- **F2 — left-over stacks are rendered HTML, not raw data.** `renderResult()->stacks`
  holds the already-rendered (escaped) push content. A host that inserts a left-over
  stack into a different context than it was rendered in must treat it as HTML; the
  engine cannot know the host's context. Not a bug, but worth stating: the engine
  returns markup, and §5.7's "must mean the same there" is the host's responsibility
  for left-over stacks. The engine never drops them silently (`render()` throws).
- **F3 — stack placeholder uniqueness.** A first-rendered stack leaves a placeholder
  in the output, replaced after the whole render. The placeholder wraps a 128-bit
  random per-render nonce, so a collision with template text or data is effectively
  impossible; a stack's collected content never contains another stack's placeholder
  (a stack inside a push is an error), so replacement is order-independent. This is
  an implementation choice the spec leaves open, not a gap.

No conformance case changed by these readings; all 1055 pass. HB1, HB2 and F1 are
now settled in the spec (`5c1f090`).

