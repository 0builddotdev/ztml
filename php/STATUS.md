# PHP engine status

Implements ztml spec **0.1.0**. Suite: 461 cases in 34 groups.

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
3. Next — core filters (§5.5), including Unicode 17.0 case mapping (generated
   tables).
4. HTML scanner verification + escaping checks (§8.2–8.4: URL, CSS).
5. Conditions, loops, whitespace (§5.2).
6. `bind`, `class`, `html`, `json`, `on*` (§5.2, §7.1, §8.5).

## Exact pass count

**219 passed, 242 failed (461 cases).**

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
`contains` 6/6, `logic` 4/4, `reference` 9/9. Partial (remaining cases need
filters, slice 3): `expr` 16/19, `range` 5/6, `filter` 7/13, `filter-json` 1/3,
`filter-string` 1/20. Later-slice groups still failing: `escape` 2/5,
`escape-url` 3/9, `escape-js` 3/35, `directive` 6/45, `if` 1/13, and the
filter/loop/attribute-directive groups.

No case is skipped; every case runs. Failures in later-slice groups are expected
at this boundary.

## Verified beyond the suite (slice 1)

- `Number::toString` matches 23 ECMAScript reference values (incl. `1e21`,
  `1e-7`, subnormal `5e-324`, max double, `-0`).
- JSON decoder: duplicate keys keep first position/last value; surrogate pairs
  combine; unpaired surrogates, `1e999`, `NaN`, trailing commas, bad escapes and
  invalid UTF-8 are rejected; integers decode to float; `-0` prints `0`.

## Next

Slice 3: core filters (§5.5), with Unicode 17.0 case-mapping tables generated
from the official data files and the generator committed.
