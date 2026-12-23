# PHP engine status

Implements ztml spec **0.1.0**. Suite: 461 cases in 34 groups.

**Slice 5 complete and committed.** Slices 1–5 are done; the working tree is
clean. Conditions, loops and whitespace (§5.2) now work on a tree AST. The
`data-zt-html` render path came along with the tree (raw-html is fully green).
Slice 6 is next: `bind`, `class`, and the §8.5 JavaScript check for `on*`
attributes (the `json` filter / §7.1 already landed in slice 3).

## Slices

1. **Done** — test runner, JSON decoder (§4.1), values, `{{ name }}`, `@props`,
   lookups, missing values, number output (§4.5 ECMAScript), errors with
   positions (§3), statement comments (§5.3), the HTML scanner (§6) and HTML
   escaping (§8.1).
2. **Done** — expressions (§5.4) evaluation: comparisons, `contains`, `empty`,
   logic with short-circuit, ranges, list/map literals, pipe structure.
3. **Done** — core filters (§5.5): all 40 filters, nil propagation, exact
   `round` via bcmath, `modulo` via fmod, `date`, `json` (§7.1), and Unicode
   17.0 case mapping from generated tables (`php/tools/gen_unicode.php`).
4. **Done** — escaping checks (§8.2–8.4): attribute classification, URL scheme
   check, CSS check.
5. **Done** — conditions, loops, whitespace (§5.2) on a tree AST:
   - `TreeBuilder` turns the scanner's flat tokens into a tree: directive
     elements, sibling chains, proper-nesting checks, svg/math self-close
     context, the whitespace "unit" rule (with the chain inline rule), and
     start-tag attribute stripping (the "kept attribute or tag name" rule).
   - `Directives` parses/validates directive attributes at compile time:
     control-flow combinations, bind/class/html target and element rules,
     `<template>` extra-attribute and unwrapping checks, character-reference
     decoding (§6.4) and the `{{`-outside-string check.
   - `ForClause` parses `identifier in pipe_expr {for_param}`; loop scope
     (collection/limit/offset in the enclosing scope, the loop variable and
     `forloop` for the other attributes and content), `forloop` map,
     offset→limit→reversed, and `for … else`.
   - `Renderer` walks the tree: chains pick the first truthy branch, loops
     repeat the unit, templates unwrap by removing the opening/closing tag
     units from inside the element unit.
   - `data-zt-html` renders raw string content (ordinary elements and
     `<template>`), so `raw-html` is fully green.
6. Next — `bind`, `class`, and the §8.5 JavaScript check for `on*` (§5.2, §8.5).

## Exact pass count

**412 passed, 49 failed (461 cases).**

Slice-5 groups:

| group | passed |
|---|---|
| if | 13/13 |
| for | 21/21 |
| whitespace | 7/7 |
| directive | 43/45 |
| raw-html | 12/12 |

The two `directive` failures (`eval-order-attr-before-body`,
`eval-order-static-class-before-attr`) need `bind`/`class` evaluation, so they
belong to slice 6. All slice-1…4 groups still pass (no regressions).

Remaining failures, all slice 6: `bind` 13/22, `class` 5/13, `escape-js` 6/35,
`escape` 4/5 (only `event-handler` left), and the 2 `directive` eval-order cases.

No case is skipped; every case runs.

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

Slice 6: `bind`, `class`, and the §8.5 JavaScript check for `on*` attributes.
Then the beyond-suite tests (host binding, re-render, random input) and review.