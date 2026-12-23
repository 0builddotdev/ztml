# PHP engine status

Implements ztml spec **0.1.0**. Suite: 461 cases in 34 groups.

## Slices

1. **Done** — test runner, JSON decoder (§4.1), values, `{{ name }}`, `@props`,
   lookups, missing values, number output (§4.5 ECMAScript), errors with
   positions (§3), statement comments (§5.3), the HTML scanner (§6) and HTML
   escaping (§8.1). The full §5.4 expression *parser* is in place (compile
   checks: undeclared-variable, unknown-filter, wrong-arity, syntax); evaluation
   of comparisons/logic/ranges/collection literals/filters comes in slices 2–3.
2. Next — expressions (§5.4) evaluation: comparisons, `contains`, `empty`,
   logic, ranges, list/map literals.
3. Core filters (§5.5), including Unicode 17.0 case mapping (generated tables).
4. HTML scanner verification + escaping checks (§8.2–8.4: URL, CSS).
5. Conditions, loops, whitespace (§5.2).
6. `bind`, `class`, `html`, `json`, `on*` (§5.2, §7.1, §8.5).

## Exact pass count

**190 passed, 271 failed (461 cases).**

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

Also fully passing (scanner/escaping built early): `html` 28/28,
`interpolation-place` 9/9. Partial: `reference` 8/9 (the last needs logic,
slice 2), `compare` 4/6, `expr` 9/10, `filter` 7/13, `escape` 2/5,
`escape-url` 3/9, `escape-js` 3/35, `directive` 6/45, `if` 1/13, `logic` 1/4,
`filter-json` 1/3, `filter-string` 1/20. The rest fail because their features
are in later slices (filters, directives, loops, attribute directives).

No case is skipped; every case runs. Failures in later-slice groups are expected
at this boundary.

## Verified beyond the suite (slice 1)

- `Number::toString` matches 23 ECMAScript reference values (incl. `1e21`,
  `1e-7`, subnormal `5e-324`, max double, `-0`).
- JSON decoder: duplicate keys keep first position/last value; surrogate pairs
  combine; unpaired surrogates, `1e999`, `NaN`, trailing commas, bad escapes and
  invalid UTF-8 are rejected; integers decode to float; `-0` prints `0`.

## Next

Slice 2: expression evaluation (§5.4).
