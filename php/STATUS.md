# PHP engine status

Implements ztml spec **0.1.0**. Suite: 461 cases in 34 groups.

**All 461 conformance cases pass. Slices 1–6 are complete and committed.** The
beyond-suite engine tests (host binding, re-render, random input) also pass. The
engine is ready for review by the claude agent. Blocks, slots, layouts and JSON
script directives are version 0.2.0 and are deliberately not implemented.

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

## Exact pass count

**461 passed, 0 failed (461 cases).** Every group is fully green; no case is
skipped.

Beyond the suite, `php/tests/engine/run.php` passes 23 checks:
- `SPEC_VERSION` matches the `VERSION` file.
- Host binding (§4.2): list/map order, int→float, bool/null/string, DateTime,
  JsonSerializable, object public properties, nested values, and rejection of
  invalid UTF-8 and non-finite numbers.
- One compiled template rendered twice with different data (and a loop with
  `forloop`) gives correct, independent results — no data stays in the template.
- 3000 random templates and 1500 random byte strings never cause a PHP error or
  warning (a strict error handler turns any warning/notice into a failure).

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

## Next

Review by the claude agent. No further implementation is planned for 0.1.0.