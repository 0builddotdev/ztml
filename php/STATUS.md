# PHP engine status

Implements ztml spec **0.1.0**. Suite: 461 cases in 34 groups.

**Stopped at the slice 4 boundary for context budget.** Slices 1–4 are complete
and committed; the working tree is clean. Slice 5 (conditions, loops,
whitespace) is the next work: it needs a tree AST (directive elements, sibling
chains, `for`/`forloop`, the element unit rule, nesting and svg/math context
checks, attribute stripping, `<template>` unwrapping). The §5.2 rules and all
`directive`/`if`/`for`/`whitespace` cases have been read; the current flat AST
(raw/interp/attrvalue) must become a tree. Slice 6 then adds `bind`, `class`,
`html`, `json` and the §8.5 JavaScript check.

## Slices

1. **Done** — test runner, JSON decoder (§4.1), values, `{{ name }}`, `@props`,
   lookups, missing values, number output (§4.5 ECMAScript), errors with
   positions (§3), statement comments (§5.3), the HTML scanner (§6) and HTML
   escaping (§8.1). The full §5.4 expression *parser* is in place (compile
   checks: undeclared-variable, unknown-filter, wrong-arity, syntax); evaluation
   of comparisons/logic/ranges/collection literals/filters comes in slices 2–3.
2. **Done** — expressions (§5.4) evaluation: comparisons (`==`, `!=`, ordering),
   `contains`, `empty`, logic (`not`/`and`/`or` with short-circuit), ranges
   (safe-integer bounds, 10000 limit), list/map literals (duplicate keys keep
   first position/last value), and the pipe evaluation structure. Filter
   *application* is slice 3.
3. **Done** — core filters (§5.5): all 40 filters, nil propagation, type-before-
   value checks, ASCII-only trimming, exact `round` via bcmath on the double's
   exact decimal value, `modulo` via fmod, `date` (strict ISO-8601, no TZ
   conversion), `json` (§7.1), and Unicode 17.0 case mapping (downcase/upcase/
   capitalize + final sigma) from generated tables. Generator committed at
   `php/tools/gen_unicode.php`; tables at `php/src/unicode_tables.php`.
4. **Done** — escaping checks (§8.2–8.4): attribute classification, URL scheme
   check (compile-time prefix + render-time whole value, template '&' vs data
   '&', `about:invalid#ztml`), CSS check (`ztml-invalid`). Scanner verified
   (`html`, `interpolation-place` fully pass). §8.5 JavaScript check is slice 6.
5. Next — conditions, loops, whitespace (§5.2).
6. `bind`, `class`, `html`, `json`, `on*` (§5.2, §7.1, §8.5).

## Exact pass count

**307 passed, 154 failed (461 cases).**

Slice-1 groups all pass:

| group | passed |
|---|---|
| lookup | 12/12 |
| missing | 29/29 |
| number | 7/7 |
| optional | 8/8 |
| output | 10/10 |
| props | 14/14 |
| size | 4/4 |
| statement-comment | 7/7 |
| syntax | 13/13 |

Also fully passing: `html` 28/28, `interpolation-place` 9/9, `compare` 10/10,
`contains` 6/6, `logic` 4/4, `reference` 9/9, `expr` 19/19, `range` 6/6,
`filter` 13/13, `filter-string` 20/20, `filter-math` 17/17, `filter-list` 18/18,
`filter-date` 12/12, `filter-json` 3/3, `escape-url` 9/9, `escape-css` 1/1.
Remaining failures are all in later slices: JavaScript escaping (`escape` 4/5 —
only `event-handler` left, `escape-js` 5/35, both §8.5 slice 6), directives
(`directive` 8/45, `if` 1/13, `for` 0/21, `whitespace` 0/7), and attribute
directives (`bind` 1/22, `class` 0/13, `raw-html` 0/12).

No case is skipped; every case runs. Failures in later-slice groups are expected
at this boundary.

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

Slice 5: conditions, loops and whitespace (§5.2) — directive elements, sibling
chains, `for`/`forloop`, the unit rule for elements, and nesting checks.
