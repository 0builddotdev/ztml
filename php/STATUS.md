# PHP engine status

**Complete for spec 0.4.0-draft.** Every
conformance case passes: **1211 passed, 0 failed (1211 cases)** — no case is
skipped. Beyond the suite: engine tests **294 passed, 0 failed**, review
regression tests **154 passed, 0 failed**. No known bugs are open. The older
record below is kept as history.

## Composer package, `Views` and `Cache` (done, by `claude`)

At the user's request. No rule or result changed.

- `composer.json` (now in the repository root) packages `0builddotdev/ztml` with PSR-4 autoloading from `php/src/`. The class `Ztml` moved to `src/`;
  `ztml.php` is only the autoloader for use without Composer.
- `Views` renders a folder of templates. `Cache` stores each compiled file as PHP code,
  named by a hash of its text, the `$app` keys and the engine's files. The checks between
  files always run. The engine tests read every template of the suite back from it.
- The message of a `ZtmlError` names the file, because a framework's error page shows only
  the message.

## Bug fixes and the rules of `8f398fe` (done, by `claude`)

Written by `claude` instead of `qwen`, because the user wanted all open bugs closed for
the release (2026-12-24). They follow SPEC.md and the bug report, not the Go code.

- **New rules.** Which elements `/>` closes (§5.2), `<frameset>` (§6.2), files that aren't
  UTF-8 (PHP-3, §6), mistakes in the end tag after `data-zt-html` and `data-zt-stack`, the
  variables of a misplaced `data-zt-fill`, and several `data-zt-for` on one tag.
- **PHP-1:** objects with numeric property names bind like arrays with such keys.
- **PHP-5:** numbers are printed by PHP's own shortest form, `sprintf('%.*H', -1, …)`.
- **PHP-6:** the text filters no longer make an array with one string per character.
- **PHP-7:** `data-zt-class` doesn't repeat classes when there is no `class`.
- **PHP-8:** an unsupported reference in a directive is reported at its `&`.
- **PHP-10:** compiling takes time in proportion to the size. The scanner keeps one stack
  of open elements that knows what each one is in, declarations are looked up by name, and
  removed lines are only compared with the text they overlap.
- **PHP-12:** long JSON strings are read in parts, a property that can only be set has its
  own message, and the README shows how to keep compiled templates.

Compared with the Go engine on about 150,000 random templates: no difference. 606,000 numbers
print the same as in V8. 40,000 random SVG and MathML templates with hostile data: none
runs the data in PHP's HTML5 parser. 28 shapes of big templates: twice the size takes
about twice the time.

## Spec rules at `e6dd533` — U1–U5 (done)

A second Go review found more spec gaps, fixed in `e6dd533` with 32 new cases
(1097 in all). PHP was at 1071/1097; the 26 failures were all the new rules. One
commit per step, the whole suite run after each; no previously passing case changed
(the commit itself changed `directive/svg-context`, `directive/svg-closed-by-parent`
and `html/math-svg-foreign-object-style`).

- **U1 (`7d935ec`) — matching end tags (§5.2, §6.2).** `noscript`, `svg` and `math`
  and every non-void, non-self-closing element inside them need matching, properly
  nested end tags, exactly as in directive elements: the tree builder's strict
  nesting extends to their contents and the EOF check reports the earliest unclosed
  one. `<noscript/>` is a `syntax-error` at the `/` everywhere. The scanner's
  open-element stack now uses the same self-close rule as the tree builder
  (`Scanner::selfClosesIn`), so a `<div/>` no longer looks closed and an end tag can
  no longer pop a `noscript`/`svg` around it and turn off the §6.2 checks (review
  PHP-2). A special/`noscript` self-close sets `breakOff` so the error at the `/` is
  not hidden by the EOF check (review PHP-9). Suite 1071 → **1081**.
- **U2 (`8a08d9b`) — raw text and moved markup (§6.2, §5.7).** Markup in a raw text
  element is an error anywhere inside an open `svg`/`math`, also in a `foreignObject`
  (`Scanner::anySvgMathOpen`, not the self-close context a `foreignObject` resets).
  `data-zt-render`/`slot`/`push`/`stack` are an `invalid-directive` on or anywhere
  inside an open `noscript`/`svg`/`math`, also in a `foreignObject`; the place check
  now covers render and slot too. Suite 1081 → **1090**.
- **U3 (`0ddeec3`) — nesting limit 100 (§4.1, §5.4, §7.2).** `Expr` counts open `(`,
  `[`, `{` and `not` (values, groups, ranges, lookups) and reports the 101st at its
  first character while parsing; `JsonScript` counts the body's `{` as level 1.
  Verified 3 MB of `[` in `decodeJson` is a `ZtmlDataError` (limit 1024) in ~0.07s and
  60,000 nested brackets/lookups and a 3 MB merge body are `syntax-error`s — none
  crash PHP (review PHP-11). Suite 1090 → **1094**.
- **U4 (`c208b0e`) — byte order mark (§6).** `Source` strips a leading U+FEFF where
  each file's `Source` is built, so it is not output and columns skip it — for the
  entry and every rendered file. Suite 1094 → **1097** (whole suite passes).
- **U5 (`4c4a5d7`) — own checks.** `uniq` was quadratic (pairwise `Value::equals`,
  review PHP-4): it now uses a hash set on `Value::identity`, a canonical byte key
  equal exactly when `equals()` is (maps order-independent, lists order-dependent,
  −0 == 0). 50,000 maps ~0.5s. Measured the 1 MB attribute/URL values and 10,000
  `{{ x }}&amp;` text: all linear. Added engine tests for those bounds, for an
  attribute without a value in a `<noscript>` (kept, interpolations still processed),
  and for `</ſcript>` (U+017F): ASCII case folding only, so it is content inside
  `script`/`style`, never the end tag; standalone it is `</` + a non-letter, a
  `syntax-error` (§6.1). Suite stays **1097**.

After U1–U5: suite **1097/1097**, engine **173/173**, review **154/154**.
`SPEC_COMMIT` set to `e6dd533`; README and STATUS updated, GAPS G2 revised. The
review tests that encoded the pre-`e6dd533` T2/U1 behavior were updated to the new
spec (the new conformance cases confirm the new answers), not skipped.

The other points of the security review were fixed later, see the section above.

## Security fixes — T1/T2 (done)

Two gaps a reviewer found in the spec itself, fixed in `56a9fc4` with ten new
cases (1065 in all). One commit each, the whole suite run after each; no
previously passing case changed (the spec changed what `noscript/other-names`
tests).

- **T1 (`45cb22d`) — `<` in an attribute inside `<noscript>` (§6.2).** With
  JavaScript on, a printed value could complete the `</noscript` end tag
  (`title="</{{ x }}"`). Now any `<` written outside `{{ }}` in a non-directive
  attribute value inside an open `noscript` is a `syntax-error` at that `<`
  (quoted and unquoted); inside `{{ }}` nothing is checked anymore. The scanner
  collects the value's interpolations first, then looks for a `<` in the gaps
  between them (`findLessOutsideInterps`); a `<` read before a `{{` that breaks an
  unquoted value is reported too. Directive values and statement comments stay
  exempt; `noscript`'s own start-tag attributes are not inside it yet. The
  `</noscript` checks for special content, comments and declarations are unchanged.
- **T2 (`b1b48b1`) — `foreignObject` in `<math>` (§5.2).** A `foreignObject` only
  resets to the HTML content model when the innermost open `svg` or `math` around
  it is `svg`; in `math` browsers don't know it, so it is transparent there. The
  "in SVG or MathML" context now reflects this in all three places it is used:
  self-closing tags (`TreeBuilder::precompute`, still O(1) per start tag via a
  parallel svg/math stack), raw text (§6.2, `Scanner::inSvgMath`) and the
  push/stack place rule (§5.7, the start-token `inSvgMath`).

Seven edge cases the suite does not cover (unquoted `<` before `{{`, static
`&lt;`, `<` only inside `{{ }}`, top-level `foreignObject`, push in a math/svg
`foreignObject`, nested `math>svg>foreignObject`) are regression tests in
`php/tests/review.php` (128 → **135**).

After the fixes: suite **1065/1065**, engine **149/149**, review **135/135**.
`SPEC_COMMIT` set to `56a9fc4`; README and STATUS updated. No new GAPS entries.

## Review fixes — R1/R2/R3 (done)

Three points from the last review, one commit each, the whole suite run after
each; no previously passing case or test changed.

- **R1 (`8f1f457`) — data of one host object showed up as another (§4.2).**
  `Host::bindShared` memoized finished objects by `spl_object_id` without holding
  them. PHP reuses that id once an object is freed, and the temporary object a
  `jsonSerialize()` returns is freed right after it is bound, so the next object
  inherited the first one's value (`[U(Ada), U(Bob), U(Eve)]` → Ada, Ada, Ada).
  `HostState` now holds every object it keys by id for the whole conversion,
  covering the memo and the cycle-detection path alike (the only `spl_object_id`
  use in the engine). Engine tests 135 → **141**: the repro, 60 fresh objects,
  nested `jsonSerialize` at two levels, several fresh leaves per call, a cycle
  through a temporary still caught, a shared object still binds once. The four
  data-corruption tests were verified to fail without the fix.
- **R2 (`e5609a2`) — a `data-zt-stack` body wasn't checked without its end tag
  (§5.7).** The check now uses the same raw-byte scan as `data-zt-html`, run
  before children are parsed, so the first non-whitespace character is a
  `syntax-error` there also when the end tag is missing. The two new cases
  (`stack/not-empty-before-broken-tag`, `stack/not-empty-wrong-end-tag`) pass at
  `syntax-error 1:29`; on a clean EOF the unclosed element at 1:1 wins (§3),
  exactly as for `data-zt-html`. Engine tests 141 → **147**.
- **R3 (`6d0d0e9`) — many pushes to one stack were quadratic (§5.7).** `addPush`
  appends in place with `.=` instead of copying the whole stack per push.
  20,000 pushes of a 200-byte chunk: ~4s → ~0.12s. Engine tests 147 → **149**:
  the exact bytes collect in order and the render takes less than a second.

After the fixes: suite **1055/1055**, engine **149/149**, review **128/128**.
`SPEC_COMMIT` set to `5c1f090`; README, STATUS and the settled GAPS entries
(HB1, HB2, F1) updated.

## Step 5 — finish (done)

- Engine tests: one compiled template (files + `$app` + once + push/stack) rendered
  twice with different data gives independent results — once keys and stack content
  do not stay in the template. The random-template test now includes
  once/push/stack fragments and renders with `renderResult`, never raising a PHP
  error or warning.
- `SPEC_COMMIT` set to `f56beae` (the last commit that changed SPEC.md or tests/).
- `php/README.md` updated: 1053 cases, the `renderResult`/`RenderResult` API, a
  §5.7 once/push/stack section, and the runner's `expected-stacks.json` check.

After step 5: suite **1053/1053**, engine **135/135**, review **128/128**.

## Step 6 — review (done)

`php/GAPS.md` gains "Audit of §4.2, §5.7 and §6.2": for each new rule, whether it is
clear or can be read in two ways. Most rules are clear and pinned by the suite; the
two §4.2 readings are HB1/HB2. Findings from hunting for unsafe/surprising output:
**F1** — `data-zt-html` raw output inside `<noscript>` bypasses the §6.2 compile
check (the directive exemption's "not output" rationale fails for content-setting
directives); a concrete template compiles and would run a script in a browser. The
engine follows the spec as written; the gap is reported, not silently patched.
**F2** — left-over stacks are rendered HTML (host context responsibility). **F3** —
the stack placeholder uses a 128-bit per-render nonce (implementation choice).

After step 6: suite **1053/1053**, engine **135/135**, review **128/128** (unchanged).

## Step 1 — host binding §4.2 (done)

Rewrote `Host.php` for the rewritten §4.2 (the suite doesn't cover it; engine
tests do). New `HostState.php` carries the per-bind path state.

- **Errors say where they are** (`posts[1].author`, `["first name"]`, `[0]`, "the
  top level"); a value that can't convert is a `ZtmlDataError`, never `nil`/`{}`/text.
- **Integers outside ±(2^53 − 1)** are an error, not rounded (JSON text still rounds).
- **Dates** use `Y-m-d\TH:i:sP`: whole seconds, the value's zone, `+00:00` for UTC;
  a year outside 0000–9999 is an error.
- **Enums**: backed → its value (int value still obeys the integer rule); any other
  enum is an error. **Other Traversable** (generators, iterators), **Closure** and
  **resources** are errors. **Object with no public properties** is an error unless
  `stdClass`; an uninitialized public typed property is an error (GAPS HB1).
- **Cycles** are caught by tracking the current path — objects by `spl_object_id`,
  arrays by a temporary path-scoped marker planted through a reference — not by a
  depth limit alone (two self-references would be 2^1024 paths). The same
  object/array in several places is allowed and binds once (memoized). The
  `MAX_DEPTH` 1024 limit still guards deep finite data.
- **`jsonSerialize()` results are bound and checked** like any value (cycles,
  integers, UTF-8, closures…). `ZtmlList`/`ZtmlMap` inputs are re-bound too.
- Row precedence follows the table order (GAPS HB2). README host-binding section
  rewritten; engine tests grew 79 → **121**.

After step 1: suite **920 passed, 133 failed (1053)** — no previously passing case
changed; engine **121/121**; review **117/117**. The 133 failures are the new
§6.2 / once / push / stack rules (steps 2–4).

## Step 2 — markup browsers read differently §6.2 (done)

The scanner now keeps the file's open-element stack (`openStack`: a readable,
non-void, non-self-closing start tag pushes; an end tag pops to the nearest match)
and applies the two §6.2 security rules, which look only at the file itself:

- **`<noscript>`:** `</noscript` (ASCII case-insensitive) followed by whitespace,
  `/` or `>` is a `syntax-error` at its `<` when it stands in a non-directive
  attribute value (quoted or unquoted), the content of a special element (raw text
  *and* text-only), or an ordinary comment or declaration — while a `noscript` is
  open. Directive values and statement comments are exempt (not output). Applies
  to the text as written, also inside `{{ }}`. noscript's own start-tag attributes
  are not "inside an open noscript" yet, so they are safe.
- **`<svg>`/`<math>`:** in a raw text element whose innermost open
  svg/math/foreignObject is svg or math (foreignObject resets to HTML), any markup
  start (`<` + letter, `/`, `!` or `?`) in its content is a `syntax-error` at the
  `<`. Coexists with the raw-text `{{`/`<!--` checks; earliest position wins.

Groups `noscript` 13/13 and `html` 36/36. The §6.2 examples and edge cases
(text-only content, own attribute, case, directive exemption, plural name, closed
noscript, foreignObject reset, nested svg, `<`+space/quote) are regression tests in
`php/tests/review.php` (117 → **128**).

After step 2: suite **932 passed, 121 failed (1053)** — no previously passing case
changed; engine **121/121**; review **128/128**. The 121 failures are the new
once / push / stack rules (steps 3–4).

## Step 3 — `data-zt-once` §5.7 / §5.2 (done)

Registered `data-zt-once` (Scanner, TreeBuilder `isDirectiveToken`, Directives).
Its value is a single `block_name` (`Blocks::parseOnce`, trimmed, case-sensitive);
empty/invalid/unquoted/no-value/`{{`/more-than-a-key errors mirror the other
name directives. Combination checks (§5.2): once conflicts with
fragment/snippet/fill/slot and a repeated once (reported at the later directive);
it combines with control-flow, class, bind, html, render and json.

Rendering (§5.2 evaluation step 3, after the loop and condition): the Renderer
keeps a per-render `onceUsed` key set (a new Renderer is made for each host render
of a template or block, so nothing stays in the template). In `renderElementBody`,
a used key removes the element's unit and evaluates nothing on it or in it; the
first render marks the key (even with empty output). Because the check sits after
the condition/loop and inside the branch body, a skipped element's branch still
counts as taken, so a following `elsif`/`else` is not rendered; in a loop only the
first passing iteration renders. Compile errors in a repeated element are still
reported (compile is data-independent).

Group `once` 38/38. Engine tests added for per-render freshness (re-render), marking
on empty output, skipped evaluation, and across-files sharing (121 → **125**).

After step 3: suite **970 passed, 83 failed (1053)** — no previously passing case
changed; engine **125/125**; review **128/128**. The 83 failures are the new
push / stack rules (step 4).

## Step 4 — `data-zt-push` / `data-zt-stack` §5.7 / §5.2 (done)

Registered push/stack (Scanner, TreeBuilder, Directives); their value is a single
`block_name` (`Blocks::parseKeyName`, shared with once). Combinations (§5.2): both
only on `<template>`; stack conflicts with any other directive, push with any
directive other than control-flow and once; repeats invalid — all at the later
directive. Place (§5.7/§6.2): invalid inside an open `<noscript>` or where the
innermost svg/math/foreignObject is svg/math — the scanner records `inNoscript` /
`inSvgMath` on each start token for this. A stack's body must be whitespace (§6);
any other character (also `{{`) is a `syntax-error` there. A file with a push is
subject to the §5.6 file-run-into checks (unclosed comment / trailing `<`), like a
file with `@layout` (`hasPush`).

Rendering: a push renders its unit with the variables of its place (as if only
`data-zt-if="true"`) and appends it to the stack, outputting nothing here; a nested
push completes first. A first-rendered stack claims its name and leaves a unique
placeholder (128-bit random nonce) standing for its unit; after the whole render
the placeholder is replaced by every push to that name (also pushes after it, in
other files, in slots). A later stack outputs nothing. A stack reached while a push
is running is a render `invalid-directive`. A push counts as content for the
unnamed-slot emptiness/`unknown-slot` rules (§5.6).

**Host API (design choice, §5.7 "stacks that aren't in the output").** New
`RenderResult` (`output` + `stacks` as an ordered `ZtmlMap`), returned by
`Ztml::renderResult` / `CompiledTemplate::renderResult`. Left-over stacks (pushed
but never rendered) are listed in the order they first got non-empty content,
empty-only stacks left out. `render()` still returns a plain string when nothing is
left over, but throws `LogicException` rather than drop left-over stacks silently.
The conformance runner uses `renderResult`, reads `expected-stacks.json`, and fails
if stacks are left without that file. On a render error there is no output/stacks.

Groups `stack` 44/44 and `push` 39/39. Engine tests added for the host API,
left-over order, stack-in-push render error and per-render freshness (125 → **132**).

After step 4: suite **1053 passed, 0 failed (1053)** — every case passes, no
previously passing case changed; engine **132/132**; review **128/128**.









**Complete for spec 0.3.0-draft at commit `4a88624`.** Slices 1–9 are done and
every conformance case passes: **913 passed, 0 failed (913 cases in 44 groups)** —
no case is skipped. `main` is merged into `php` (merge `a9d9924`); the five cases
it added over the 908-case suite all pass after review 5. Beyond the suite:
engine tests **79 passed, 0 failed**, review regression tests **117 passed,
0 failed**.

**Review 5 (`ztml-php-review.md`, M1/M2/M3) is applied** (see below), one commit
per part, the whole suite run after each: M1 `b4eb274` (912/913), M2 `457aee2`
(913/913), M3 `13d841f` (913/913). Every M example is a regression test in
`php/tests/review.php` or `php/tests/engine/run.php`. No previously passing case
changed.

**Version note.** `SPEC_VERSION` is `0.3.0-draft` with `SPEC_COMMIT = 4a88624`
(the last `main` commit merged, per PORTING.md "Saying what you support" for a
draft). It matches the worktree's `VERSION`, so the engine test "SPEC_VERSION
matches VERSION file" passes.

**Earlier work (record).** Slices 1–6 implemented spec 0.1.0 (461 cases, all
passing at the time); the 0.3.0-draft audit is in `php/GAPS.md` ("Audit of
0.3.0-draft"). Reviews 1–4 (F/E/B/C/A/D, G/H, J/K, L) are applied in full, each
part committed separately with the whole suite run after; their examples are
regression tests in `php/tests/review.php`. PHP warnings are turned into
exceptions in all three test runners so they cannot stay hidden.

## Slices

1. **Done** — test runner, JSON decoder (§4.1), values, `{{ name }}`, `@props`,
   lookups, missing values, number output (§4.5 ECMAScript), errors with
   positions (§3), statement comments (§5.3), the HTML scanner (§6) and HTML
   escaping (§8.1).
2. **Done** — expressions (§5.4): comparisons, `contains`, `empty`, logic with
   short-circuit, ranges, list/map literals, pipes.
3. **Done** — core filters (§5.5): all 40, nil propagation, exact `round` via
   bcmath, `modulo` via fmod, `date`, `json` (§7.1), Unicode 17.0 case mapping
   from generated tables (`php/tools/gen_unicode.php`).
4. **Done** — escaping checks (§8.2–8.4): attribute classification, URL scheme
   check (compile-time prefix + render-time whole value), CSS check.
5. **Done** — conditions, loops, whitespace (§5.2) on a tree AST
   (`TreeBuilder`, `Directives`, `ForClause`): directive elements, sibling
   chains, proper nesting, svg/math self-close context, the unit rule (with the
   chain inline rule), start-tag stripping, `for`/`forloop` scope, `<template>`
   unwrapping, and `data-zt-html` raw content.
6. **Done** — `bind`, `class`, and the §8.5 JavaScript check (`JsCheck`):
   - `bind`/`class` are assembled at render time (`Renderer::renderStartPlan`)
     because the data decides which attributes remain: boolean-attribute
     spacing, the removed-run whitespace rule, class token merging/dedup with
     the static `class`, and the §8.3 URL check on bound URL attributes.
   - `JsCheck` validates every `{{ }}` in an `on*` attribute: a small JS lexer
     (strings, line/block comments, code) rejects interpolation inside strings
     or comments or after a backtick, non-comment `/`, `#!`, `<!--`/`-->`, or a
     `-` directly before; unsafe raw character references are rejected; and the
     expression must end in a top-level `| json`.

## Exact pass count (0.1.0, slices 1–6 — historical)

**461 passed, 0 failed (461 cases).** Every group is fully green; no case is
skipped. (Current count at the top: 913/913 at spec 0.3.0-draft `4a88624`.)

Beyond the suite, `php/tests/engine/run.php` passes 43 checks:
- `SPEC_VERSION` matches the `VERSION` file.
- Host binding (§4.2): list/map order, int→float, bool/null/string, DateTime,
  JsonSerializable, object public properties, nested values, and rejection of
  invalid UTF-8 and non-finite numbers.
- Review C1–C4: empty data is an empty map at the top level (nested `[]` stays a
  list); map keys/property names are checked for valid UTF-8; self-referential
  structures are stopped at a depth limit; invalid data and invalid JSON throw
  `ZtmlDataError`, not a template error.
- One compiled template rendered twice with different data (and a loop with
  `forloop`) gives correct, independent results — no data stays in the template.
- 3000 random templates and 1500 random byte strings never cause a PHP error or
  warning (a strict error handler turns any warning/notice into a failure).

`php/tests/review.php` passes 49 checks: every example from the review (F1–F3,
E1–E7, B1, A1–A4) as a byte/error regression test, plus a few adjacent cases.

## Verified beyond the suite (slice 1)

- `Number::toString` matches 23 ECMAScript reference values (incl. `1e21`,
  `1e-7`, subnormal `5e-324`, max double, `-0`).
- JSON decoder: duplicate keys keep first position/last value; surrogate pairs
  combine; unpaired surrogates, `1e999`, `NaN`, trailing commas, bad escapes and
  invalid UTF-8 are rejected; integers decode to float; `-0` prints `0`.
- `round` is exact: `1.005 | round: 2` → `1`, `35.855 | round: 2` → `35.85`,
  ties away from zero (`2.5` → `3`, `-2.5` → `-3`).
- Unicode 17.0 mappings verified: `ɤ` (U+0264) → `Ɤ` (U+A7CB), `꟎` (U+A7CE) →
  `꟏` (U+A7CF) (both new in 17.0), final sigma, `İ` → `i̇`, `ß` → `SS`.

## Review fixes (applied, one commit per part)

- **F1** — `<!--`/`-->` in `on*` code before a `{{` is refused (the lexer's
  look-ahead read the current char, not the next). Security hole closed.
- **E1–E7** — unit coverage reaches raw parts inside adjacent text nodes; the
  whole-line unit flag is correct at EOF; `for … else` depends on `L`, not on
  output; effective self-close and a full open-element EOF check; `nil` vs an
  absent optional filter argument; `<{{` in `title`/`textarea`; else placement,
  loop scope and valueless-`for` errors.
- **B1** — URL/`style` interpolations evaluate and print left to right.
- **C1–C6** — host API: empty top-level array is a map; key UTF-8 checks; depth
  limit; `ZtmlDataError`; documented; engine tests.
- **F2/F3** — partial interpolations and attribute metadata survive a broken
  value/tag; `data-zt-html` content checked on raw bytes; same-position
  `invalid-interpolation` wins.
- **A1–A4** — earliest error wins past unclosed constructs; `{{` in an end tag;
  unsupported references outside strings; unknown statement name before place.
- **D** — GAPS.md: G1 settled by C4; A1/A2/A3 recorded as unclear wording.

## Review 2 (`ztml-php-review.md`, commit `7f0e7ee`)

Applied in the review's order: G1 (security) first, then G2, then H1–H4. One
commit per part, whole suite run after each, every example added to
`php/tests/review.php`. H5 is clarified in 0.3.0-draft and is handled after the
spec merge (step 4), not here.

- **G1** — a `\` before `{{` in an `on*` string no longer hides the interpolation:
  `JsCheck` now detects an interpolation once the lexer reaches *or passes* its
  start offset (`>=`, not `===`), so any `{{` is found whatever precedes it, and
  it throws if any interpolation ends up unchecked (fail safe).
- **G2** — strings order by code point, not as numbers: `Renderer::evalCmp` and
  `Filters::sortList` now use `strcmp`, not PHP's `<=>` (which compares two
  numeric strings numerically).
- **H1** — in `title`/`textarea`, markup ends the text even inside `{{ }}`: the
  interpolation region is bounded at the next markup start (so `<b` before the
  `}}` leaves the `{{` unclosed), and aborting on markup now emits the parts
  collected so far so an earlier interpolation error can win by position.
- **H2** — errors before the break-off point now win:
  - The scanner tracks `breakOff` (the file broke off inside a tag, comment,
    declaration or special element that could not be read to its end). The EOF
    unclosed-directive-element check now runs even when aborted, unless
    `breakOff` is set — so `<b data-zt-if="true">{{` reports the unclosed element
    at its `<`, while `<b data-zt-if="true">t<i` still reports the unreadable tag.
  - An unquoted attribute value that breaks off at `{{` (or is empty) now keeps
    its attribute metadata, so directive place/combination checks still run
    (`data-zt-if` repeat, `data-zt-else` with `=`).
  - The first `else` attribute gives an else element its placement position
    (matching the first if/unless/elsif), so a repeated `else` reports at the
    first one.
- **H3** — the `on*` `| json` rule needs a complete expression: an unclosed or
  syntactically broken interpolation is a `syntax-error`, not
  `invalid-interpolation` (the place check still applies to it).
- **H4** — a filter's name/arity note is reported only once all its arguments
  parse cleanly: the scanner records the first decode-error offset of an
  interpolation, and a filter whose argument span contains that offset does not
  report `unknown-filter`/`wrong-arity`, so the argument error wins. A decode
  error in the input or in another filter's arguments does not suppress this
  filter's note (an earlier real arity error still wins). Applied to
  interpolations, directive values and `for` clauses alike.

## Review 3 (`ztml-php-review.md`, commit `09ffe12`)

Applied in the review's order. Every J example is a regression test in
`php/tests/review.php` (now 93 checks). Whole suite run after: still 537/907, no
previously passing case changed.

- **J1** — an element that *does* have its end tag is no longer reported as
  unclosed. After a broken `{{` in text, or an error inside a special element that
  has its end tag, the scanner now keeps reading tokens to the end of the file
  (instead of stopping), so the end tags after the error are seen and the earliest
  error wins (§5.2, §3). `Scanner::textParts` no longer aborts on an unclosed
  interpolation; `Scanner::specialContent` records the content error, consumes the
  special element's end tag and continues. Without the end tag, `syntax-error 1:1`
  (the unclosed directive element) still stands.
- **J2** — `data-zt-elsif` + `data-zt-else` on one element that follows no chain is
  reported at the `elsif` (the first elsif/else attribute, left to right), not the
  later `else`. `TreeBuilder::buildElementNode` picks the placement position from
  the first elsif/else attribute; the else-first order and repeated-else cases are
  unchanged.
- **J3** — an unsupported reference in a string that is also unclosed later:
  `Scanner::unclosedInterp` now carries `decodeErrorOff`, so a filter whose
  argument span contains the decode error still suppresses its `wrong-arity` /
  `unknown-filter` note (§5.4) and the earlier `syntax-error` at the string wins.
- **K** — compile is now linear in nesting depth and sibling count:
  - `Scanner::unit` uses `Source::lineStartOf` (binary search over precomputed line
    starts) instead of copying the prefix with `substr` (O(n²) with no newlines).
  - `TreeBuilder::precompute` tracks the innermost svg/math/foreignObject with an
    incremental context stack instead of scanning the whole open-element stack per
    start tag (O(n²) for deep nesting).
  - `TreeBuilder::applyCoverage` clips raw nodes with an advancing pointer over the
    sorted coverage instead of re-scanning it from the start per raw node (O(n²)
    for many siblings).
  - `array_splice` on the open-element stacks replaced with `array_pop` loops.
  20,000 nested directive elements: ~10s → ~1s; 8,000 `data-zt-if` lines: ~1.3s →
  ~0.4s (and ~2× per doubling, i.e. linear).

## Review 4 (`ztml-php-review.md`, L1/L2)

Applied after merging `main` (step 1). Whole suite run after: still 581/908, no
previously passing case changed. Both examples are regression tests in
`php/tests/review.php` (now 100 checks).

- **L1** — `{{` in an unquoted directive value (§5.2, §6.3): the "must be quoted"
  rule has the exception "without `{{`". The scanner now marks the attribute
  (`interpOff`) when an unquoted value breaks at a `{{`; `Directives` then adds no
  `syntax-error` at the value start, so the scanner's `invalid-interpolation` at the
  `{{` stands. `<b data-zt-if=x{{ 1 }}>` is `invalid-interpolation 1:16` (was
  `syntax-error 1:15`); `<b data-zt-if=b'{{ 1 }}'>` is `invalid-interpolation 1:17`.
  An unquoted value *without* `{{` is still a `syntax-error` at its first character;
  `data-zt-else=` with a `{{` is still a `syntax-error` at the `=`.
- **L2** — `data-zt-elsif` + `data-zt-else` after a loop (§5.2, §3): the element's
  branch identity (`condKind`) is now the first elsif/else attribute, matching
  `branchAttrOff` (J2). An elsif+else element after a `for` is an elsif for
  placement, so "elsif can't follow a loop" is reported at the elsif
  (`invalid-directive 1:31`), earlier than the elsif+else combination at the else
  (was `1:52`). Such a combination is always a compile error, so no valid render
  changes.

## Review 5 (`ztml-php-review.md`, M1/M2/M3)

Applied after merging `main` (step 1, merge `a9d9924`: five new cases, 913 total;
910 passed before the fixes — the two duplicate-name cases already passed). One
commit per part, whole suite run after each, every example added to
`php/tests/review.php` (new `checkFiles` helper: entry + file map + expected
loader calls) or the engine tests.

- **M1** (`b4eb274`) — a line break at the end of a render/layout path is a
  `syntax-error` at the opening quote, before the loader is called (§5.6).
  PCRE's `$` also matches before a final LF; the path-name and block-name
  patterns in `Blocks.php` now anchor with `\z`. The `hex4` patterns in
  `Json.php`/`JsonScript.php` and the JsonScript number-token pattern are safe
  today (fixed-length substr / token charset) but are anchored too. Suite
  912/913 (only M2 remained); review 107.
- **M2** (`457aee2`) — files are ordered by where they are named, left to right
  (§5.6): `Compiler::compile` sorts each file's render and `@layout` targets by
  position (render element start, `@layout` `atOffset`) instead of adding the
  layout after the renders, so the layout's file is checked first. The position
  order also keeps the left-to-right rule for a misplaced `@layout`. Suite
  913/913 — all cases pass; review 111.
- **M3** (`13d841f`) — the host decides the entry's path (§5.6). New
  `Ztml::compileFile($path, $loader, $appKeys)` takes the entry from the loader
  and registers it under that path: a target naming it renders the entry, and
  errors in it carry it (a site file named `template` is just a file).
  `Ztml::compile` keeps a pathless entry no target can name — `'template'` goes
  to the loader like any other path (internal entry key `''`). Loader contract:
  string|null, else a `TypeError` naming the path; a missing entry is a
  `RuntimeException`; an invalid entry path is an `InvalidArgumentException`
  (`Blocks::validFilePath`, shared with `splitPath`). The runner compiles each
  case as the path `template` via `compileFile`. Suite 913/913; review 117;
  engine 79 (entry from loader, self-render, error path, loader `false`, missing
  entry, invalid paths, re-render with different data; the random block test
  also exercises `compileFile`). README updated for the new API.

## Slice 7 — part 1 (`$app`, `@props` defaults, `@assign`)

- **`$app` (§4.7):** the lexer accepts `$` only when directly followed by the whole
  word `app`; the primary then requires `.` and a key. A key not registered is
  `undeclared-variable` at the `$`; `$app` alone / `$app[…]` / `$app?` are
  `syntax-error` at the offending token. Registered keys are passed to
  `Ztml::compile($template, $appKeys)`; values are supplied per render via
  `Ztml::render($t, $data, $mode, $app)`. A registered key without a value is nil,
  never missing; lookups follow §4.3. The app map lives only in the per-render
  `Renderer`, never in the compiled template.
- **`@props` defaults (§5.3):** `declaration = identifier [":" no_pipe_expr]`.
  `Expr::parseProps` parses the list; each default sees only the names before it
  (a scope override) plus `$app`. Defaults are evaluated in order at render, only
  when the caller did not supply the input; a supplied nil stays nil.
- **`@assign` (§5.3):** `Expr::parseAssign` parses `name = expr` (name not
  `forloop`/reserved; the expr does not see the name). The declaration is added to
  the running scope, which is threaded **by reference**: a directive element copies
  the scope (so assigns are confined to its content), an ordinary element shares it
  (so assigns leak out). Rendering mirrors this with a by-reference running scope.
  Statement comments now end a sibling chain (§5.2).
- Statement-comment expressions are **not** reference-decoded (§6.4); `rawChars`
  splits code points without decoding.
- API: `Ztml::compile` gained `$appKeys`, `Ztml::render` gained `$app` (both
  optional, so all 0.1.0 calls are unchanged). The runner reads `app.json`.

## Step 4 — new cases for features already implemented (0.3.0-draft)

- **H5 / §5.3 statement comments:** whitespace in a statement comment is now
  space/tab/CR/LF only (a form feed before the `@` makes it an ordinary comment;
  a form feed between parts is not skipped), and the statement name is read as a
  whole `word`, so `@props1` / `@props_x` are unknown statements (`syntax-error`
  at the `@`). `Scanner::stmtWs` is the §5.3 set; HTML tag scanning still uses the
  §6 set (with FF).
- **H5 / §5.2 chain placement before value:** at one attribute name an
  `invalid-directive` (combination or chain placement) now wins over a value
  `syntax-error`, so `<b data-zt-elsif></b>` is `invalid-directive 1:4`. A
  non-orphan `elsif` without a value is still a `syntax-error`.
- The other H5 items were already covered by G1–G4 (special-content error vs
  unclosed element, `unknown-filter` after all arguments parse).
- Every H5 example is a regression test in `php/tests/review.php` (83 checks).
- Still failing here only because they need slice 7: `statement-comment/
  form-feed-in-statement` (uses `@assign`) and the 11 `props` default/`@assign`
  cases.

### G2 audit: every place PHP could compare/convert a string on its own

Searched all of `php/src` for `<=>`, `sort`/`usort`/`uasort`/`uksort`,
`strnatcmp`/`strcasecmp`, `in_array`/`array_search`, loose `==`/`!=`, `min`/`max`,
and `(int)`/`(float)`/`intval`/`floatval`/`settype` casts:

- The only two string-ordering comparisons were `evalCmp` and `sortList` (fixed).
- Every other `usort` comparator orders **integers** (byte offsets, unit ranges,
  event starts, list indices): `TreeBuilder` (5), `Compiler` error offsets,
  `Renderer` regions, and the `sortList` tie-break on the original index.
- All `in_array` calls are strict (`true`) against fixed literal lists (directive
  names, reserved words, entity names); no `array_search`, no plain `sort`.
- `Value::equals` uses `===` for strings and numbers — no coercion.
- Loose `==` appears only on **floats** (`Number` `-0`, `abs`, `modulo`/`divided_by`
  divisor, `sum`), never on strings.
- `min`/`max` operate only on integer offsets/counts/indices, never ztml strings.
- `(int)`/`(float)` casts are on ztml numbers (float) for indices/precision, or on
  parsed numeric text (number literals, JSON, date fields, host int→float); the
  list-index cast is guarded by `is_float`. No string is silently coerced.

## Slice 7 — part 2 (blocks: fragments, snippets, `data-zt-render` with files)

**Done.** `data-zt-fragment`, `data-zt-snippet`, `data-zt-render` with files (§5.6).
Test groups `fragment` (36), `snippet` (15), `render` (60) and the last 3 `app`
cases all pass. Implementation notes (the design below was followed):

- **Multi-file compile.** `Compiler::compile` compiles the entry, then loads the
  files its renders name **breadth-first** (each once; files may render each other,
  and the entry is reachable as the path `template`). `Compiler::compileFile`
  compiles one file by itself. Two-phase error order (§5.6): step 1 each file's own
  errors in file order; step 2 `unknown-block`/`missing-input`/`unknown-input`/
  `unknown-slot` and the file-run-into checks, in the same order. `ZtmlError` and
  `Source` carry the file path; the runner compares `toConformance()` (path suffix).
- **Scope isolation.** A fragment/snippet's content and non-control-flow attributes
  see only its inputs + `$app` + inside declarations (`Directives` returns
  `blockDecls`; `TreeBuilder` uses it for the content and static attributes). The
  for/if/elsif/unless and the fragment's own input values see the outer scope.
  Snippet defaults see only earlier snippet inputs. The first fragment/snippet
  decides the block scope; inputs before a syntax-error still count.
- **Fragment inputs have no default** (the argument value is the in-place value
  only): `data-zt-render` must pass them (`missing-input`), and a host render leaves
  an unsupplied one missing. Snippet inputs use their defaults.
- **Render.** A fragment renders in place (its unit) with its inputs; a snippet
  outputs nothing where written; `data-zt-render` sets the content to the target's
  output (template unwrapping applies), with only the passed inputs + `$app`. Depth
  limit 100 active renders, checked at the target before its inputs.
- **Path security.** `Blocks::splitPath` validates the path (relative, `/`-separated
  names `[A-Za-z0-9_.-]+` not starting with `.`, optional `#block`) before any file
  is read; the runner's loader also confines reads to the case folder (realpath).
- **`block` meta** renders that fragment/snippet alone with the data as inputs,
  ignoring its condition. **`unknown-slot`** for non-whitespace content with no slot
  (slots themselves are slice 8). A file rendered as a whole may not end in an
  unclosed comment or a `<` in text.

Design notes from reading the cases and §5.6 (kept as the record):

- **Compile model must become multi-file.** Compile the entry template, collect its
  fragments/snippets into a block registry (name → element + inputs + body), then
  resolve every `data-zt-render` target. A target `name` is a local block;
  `'path'` is a file; `'path#block'` a block in a file. Files are loaded
  **breadth-first** and each compiled on its own; files can render each other
  (`render/files-render-each-other`, `render/recursive`). Compile-error order is
  §5.6: a file's own errors before its targets' errors, breadth-first across files
  (`render/file-order-breadth-first`, `render/file-errors-before-targets`,
  `render/own-errors-before-targets`). An error in another file is reported with
  that file's path (`ZtmlError` needs a file/path field; the runner appends it).
- **Target grammars (§5.6):** `fragment`/`snippet` = `name { "," argument }`;
  `render` = `target { "," argument }`; `argument` = `word [ ":" no_pipe_expr ]`
  (shorthand `word` passes the caller's same-named value). Inputs are declared for
  the block body only; a fragment's condition/other attributes stay in the outer
  scope (`fragment/condition-is-outside`, `fragment/condition-cannot-see-input`,
  `fragment/loop-variable-not-visible`, `fragment/forloop-not-visible`); a
  fragment's inputs see the loop vars (`fragment/forloop-as-input`). Inputs cannot
  see each other (`fragment/inputs-cannot-see-each-other`); defaults see earlier
  inputs (`snippet/default-sees-earlier-input`) but not the outside
  (`snippet/default-cannot-see-outside`). Duplicate input names →
  `duplicate-declaration`; two blocks with one name → `duplicate-declaration`.
- **Checks:** `unknown-block` (target not found, incl. case-sensitive,
  `render/local-name-is-not-a-file`), `missing-input` (no default, not passed;
  checked before `unknown-slot`), `unknown-input` (passed but not declared).
  Fragment/snippet combos: at most one of fragment/snippet/fill; snippet/fill with
  control-flow → `invalid-directive`; fragment may combine with for/if. render on
  void/special element or with html/slot → `invalid-directive`.
- **Path security (§5.6):** a file path is relative, `/`-separated, confined to the
  template folder; reject absolute, `..`, `.`, `//`, leading `.`, `\`, spaces,
  empty, empty block (`render/path-*` all `syntax-error` at the target). The runner
  must supply the case folder as the file root and load other `.html` files by path.
- **Render:** a fragment renders in place (its unit) with its inputs; a snippet
  outputs nothing where defined; `data-zt-render` sets the element content to the
  rendered target (template unwrapping applies). Block body renders with only its
  inputs + `$app` (caller names not visible, `render/caller-names-not-visible`).
  Depth limit 100 nested block renders, counting **active** renders only
  (`render/depth-100/101`, `render/depth-counts-active-only`), checked before inputs
  (`render/depth-checked-before-inputs`); `limit-exceeded` at the target.
- **`block` meta:** when `meta.json` has `block`, render that fragment/snippet alone
  with the data as its inputs (ignoring its condition,
  `fragment/on-its-own-ignores-condition`), using its unit
  (`fragment/inline-unit-on-its-own`, `snippet/ordinary-element-keeps-unit`).
- **`unknown-slot`:** content supplied to a block with no slot
  (`render/with-content`); whitespace-only content is allowed
  (`render/with-whitespace-content`). Full slots/fills are slice 8.
- A rendered file that ends mid-construct is a compile error in that file
  (`render/file-ends-with-less-than`, `render/unclosed-comment-in-file`), except an
  open end is allowed after a block (`render/open-end-allowed-for-block`).

## Slice 8 — slots, fills and `@layout` (done)

**Done.** Groups `slot` (39), `fill` (32), `layout` (31) all pass. Implementation:
- **Caller context.** The Renderer carries a `caller` (fills, content, scope, file,
  outer). `renderWithCaller` sets it while rendering a target; a slot looks up the
  caller's fill by name (or the unnamed content). Fills/content are rendered in the
  caller's scope/file with `caller.outer` active, so a block can pass on its own
  slots (forwarded) and a fill can itself be a slot. In-place fragments and host
  renders clear the caller (slots not filled).
- **Slot ownership / fill placement.** `TreeBuilder` keeps a block stack (slot
  owner = innermost fragment/snippet or the file) and a directive stack (a fill's
  innermost directive ancestor must be the render, else the file needs `@layout`).
- **Fill scope.** A fill sees the scope around its render element (or the `@layout`),
  not the running content scope — content `@assign`s and the fill's own loop are
  invisible to it. The first of fragment/snippet/fill decides the tag's scope.
- **Checks.** `unknown-slot` at the fill name / at the target for content;
  `unknown-input` when a slot doesn't pass a fill input (every slot with the name);
  `duplicate-declaration` for two fills of one slot. Slot values evaluate only when
  filled, all left to right; the fallback renders without them.
- **`@layout`** wraps the whole file (also via `data-zt-render`), not a host block;
  whitespace before it is dropped; it counts toward the depth limit and the
  file-run-into check.

Design notes (kept as the record):
- `data-zt-slot` (none/unnamed or `slot = block_name { "," argument }`) belongs to the
  innermost fragment/snippet around it (or on its element), else the file. A block
  may have several slots with one name. Filled → the fill's output replaces the
  element content (slot values evaluated first, left to right); else the fallback
  content renders and the values aren't evaluated. Slots are never filled for a host
  render or an in-place fragment.
- `data-zt-fill` (`fill = block_name { "," identifier }`) supplies an element for a
  slot; the innermost directive element around it must be the `data-zt-render` one,
  else the file must have `@layout`. Outputs once per slot render with its unit;
  unit removed where written. Two fills for one slot → `duplicate-declaration`;
  `unknown-slot` if the block lacks it; `unknown-input` if a slot doesn't pass a
  declared fill input. Fills/content see the caller scope (not the block).
- The unnamed slot gets the render element's content / after-`@layout` content minus
  fill units; empty (whitespace/statements/snippets/fills) → fallback.
- `@layout` (`layout = string { "," argument }`) renders a block around the file; at
  most one, only whitespace/`@props`/`@assign` before it; arguments see names declared
  before it; everything after is slot content. Applies whenever the whole file is
  rendered (also by `data-zt-render`), not for a fragment/snippet of the file.
- Keep the caller's variables + file + slots together while rendering a fill, and
  restore all afterwards (PORTING.md step 13). The depth limit counts `@layout` too;
  a slot render keeps its fill running.
- The block registry already stores `slots => []`; fill it in `TreeBuilder` and use
  it in `Compiler::resolveRender` (unknown-slot / unknown-input) and the Renderer.

## Slice 9 — JSON scripts (done)

**Done.** Groups `json-script` (44) and `json-merge` (70) all pass. Implementation:
- `data-zt-json`/`data-zt-json-merge` are content-setting directives allowed only on
  a `<script>` with exactly one `type` attribute whose raw value (before reference
  decoding, ASCII-case-insensitive) is one of the four JSON types; the check uses
  only attributes read before a tag syntax error and runs before the value.
- `data-zt-json` serializes any value with `Json::encode` (§7.1, not HTML-escaped);
  its body must be empty/whitespace (`{{` → invalid-interpolation, `<!--`/other →
  syntax-error at the first offending byte).
- `data-zt-json-merge` parses its body at compile time with `JsonScript::parseBody`
  (one JSON object; token rule for bare words/numbers, errors at the token / opening
  quote / end-tag `<`; `{{`/`<!--` are errors even in strings), then applies
  `JsonScript::mergePatch` (RFC 7396) to the value (map/nil) at render and encodes.
  The merge never mutates the body, so a loop starts fresh each iteration.
- The scanner skips its raw-text `{{`/`<!--` check for JSON scripts (the body parser
  finds the earliest error) and records the special-content end so a body error wins
  over a malformed end tag.

Design notes (kept as the record):
- `data-zt-json` / `data-zt-json-merge` on a `<script>` with exactly one `type`
  attribute whose value (before reference decoding, ASCII-case-insensitive) is
  `application/json`, `application/ld+json`, `importmap` or `speculationrules`;
  otherwise `invalid-directive` at the directive. Both are content-setting (at most
  one of html/render/slot/json/json-merge; not on void/special).
- `data-zt-json`: any value, `nil` → `null`; body must be empty/whitespace (else
  `syntax-error`, `{{` → `invalid-interpolation`). Output §7.1 JSON, not HTML-escaped.
- `data-zt-json-merge`: value must be map/nil (else `type-error`); body is one JSON
  object parsed at compile with the §4.1 decoder (positions per §7.2); apply an
  RFC 7396 merge patch (nil removes, map recurses, lists replace, keys keep position).
  The body decoder must report `syntax-error` at the offending token / opening quote /
  end-tag `<`; `<!--` and `{{` are errors even in strings.
- Reuse the §4.1 JSON decoder for the body; the merge must not mutate its input
  (a loop starts from the same body each time).

## Step 6 — spec version + engine tests (done)

All 908 cases pass, so `SPEC_VERSION` moved to `0.3.0-draft` (`SPEC_COMMIT =
72df2ad`) and the engine tests were extended to files (loader, block-in-file, files
rendering each other, path validation before loading, error path), `$app`
(per-render values with no leak, nil for a registered key without a value,
unregistered key rejected), blocks (fragment in place + local render, snippet by
name, host block render), slots (named fill + unnamed content, fallback), JSON
scripts (`data-zt-json` escaping, merge loop starting fresh), re-rendering one
compiled template (blocks + files + `$app`) twice with different data, and 4000
random block/slot/JSON templates with a loader that never raise a PHP error or
warning. Engine tests: **63 passed, 0 failed**. Review tests: 100 passed.

## Next

Nothing pending.
