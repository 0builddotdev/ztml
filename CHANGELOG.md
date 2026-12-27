# Changelog

Every version of the ztml spec and its conformance suite. The rules for version
numbers are in [SPEC.md §2](SPEC.md#2-versions). Engines keep their own changelogs.

Each entry says what a template author or engine author has to do. Changes that
can alter a result name the conformance cases that show it.

## 0.5.0 (2026-12-27)

New. All of it was an error before:

- Host filters `url`, `asset` and `t` (§10): hosts enable the subset of these
  three filters at compile time and supply their functions per render (never
  retained or constant-folded). Unenabled filters remain `unknown-filter`;
  missing render-time functions are host errors before rendering starts; extra
  render-time functions are ignored. Cases opt in via `"filters"` in
  `meta.json`: `filter-host/*`
- Host-returned errors (Go `error`, PHP `\Exception`) become `value-error` at
  the filter name while preserving the original cause (`Unwrap() error` in Go,
  `$previous` in PHP). Unrecoverable host faults (Go panics, PHP `\Error`) are
  never caught.
- Removed `route` from §5.5 ("Conventional host filters"); named routes belong
  to frameworks, and core ztml specifies only `url`, `asset` and `t` (§10).
- For engine authors: engines with a compile cache must include the
  deduplicated, sorted set of enabled host filter names in the cache key
  (§10.1).

## 0.4.0 (2026-12-26)

New. All of it was unchanged or an error before:

- Start-tag attribute plugins (§9): hosts can register plugins with `on`, `with`,
  `run` and `version` to rewrite attributes of a start tag. Static tags run at
  compile time; dynamic tags run at render time after `{{ }}`, `data-zt-bind` and
  `data-zt-class`. Cases opt in via `"plugins"` in `meta.json`: `plugin/*`
- `data-zt-bind:<name>` accepts a `list` or `map` when `<name>` (matched ASCII
  case-insensitively) is in a registered plugin's `on` list (§5.2, §9). Without
  plugins, lists and maps remain a `type-error`.
- For engine authors: engines with a compile cache require a non-empty plugin
  `version` and include each plugin's `on`, `with` and `version` in the cache
  key (§9.1).

## 0.3.0 (2026-12-24)

A second engine, in PHP, showed where the rules could be read in two ways. Templates that
work keep their result, except as listed under "Settled".

For engine authors, passing variables from the host (§4.2) now has rules that every engine
follows. The suite doesn't cover them:

- What can't be converted, such as a function, is an error that says where it is.
- An integer outside ±(2^53 - 1) is an error, instead of being rounded.
- A date with a time has one form, without fractions of a second.
- Types for large integers, such as Go's `big.Int`, follow the same rule as other integers.
- Deeply nested data or JSON must never crash the engine (§4.1).
- Data that contains itself is an error, and Go's nil slices and maps are empty, not `nil`.

New. All of it was an error before:

- `data-zt-once` renders an element only the first time (§5.7): `once/*`
- `data-zt-stack` and `data-zt-push` collect markup from anywhere in one place, such as
  scripts in the `<head>` (§5.7): `stack/*`, `push/*`
- For engine authors: what is pushed to a stack that isn't in the output goes to the
  host. A test case can have an `expected-stacks.json`.

Settled:

- A form feed isn't whitespace in a statement comment (§5.3): `statement-comment/form-feed-*`
- An unclosed string doesn't hide an earlier error (§4.5): `syntax/*-before-bad-string`
- `{{` where it isn't allowed is always `invalid-interpolation`, whatever follows it
  (§6.3): `interpolation-place/*-unclosed`, `interpolation-place/end-tag`
- An unsupported character reference outside a string is a `syntax-error` at its `&`
  (§6.4): `reference/unsupported-outside-string`
- A `syntax-error` in an argument is reported instead of `unknown-filter`, as it already
  was for `wrong-arity` (§5.4): `syntax/unknown-filter-with-bad-argument`
- `==` is one token, so in `@assign a == 1` the error is at its first character (§5.4):
  `assign/double-equals`
- `@props1` and `@props_x` are unknown statements (§5.3): `statement-comment/name-*`
- An error inside a special element doesn't hide an unclosed directive element before it
  (§5.2): `directive/unclosed-before-special-content-error`
- An element in the wrong place in a chain is an `invalid-directive`, also if its value is
  missing (§5.2): `directive/orphan-elsif-without-value`
- An expression can be nested 100 levels deep, and so can the JSON in a
  `data-zt-json-merge` (§5.4, §7.2): `syntax/nesting-*`, `json-merge/nesting-*`
- A byte order mark at the start of a file is ignored (§6): `*/byte-order-mark*`
- A file that isn't valid UTF-8 is a `syntax-error` (§6). In a Latin-1 file, a character
  such as `é` could hide a quote from the JavaScript check: `*/invalid-utf-8*`
- A mistake in the end tag after `data-zt-html` or `data-zt-stack` is reported where it is
  (§5.2, §5.7): `raw-html/mistake-in-end-tag*`, `stack/mistake-in-end-tag`
- Which variables a misplaced `data-zt-fill` sees, and that the first of several
  `data-zt-for` on a tag declares its variable. Both are errors anyway (§5.2, §5.6):
  `fill/outside-render-*`, `fill/inside-other-directive-sees-place`, `for/twice-*`
- Data that can't be read isn't a template error, and an engine may limit how deeply
  data is nested (§4.1). The suite doesn't cover this.

Fixed for security. All of them need unusual markup in the template itself, and are now
errors (§6.2):

- `</noscript` inside a comment, `style` or `script` of a `<noscript>`, and any `<` in an
  attribute value there. A browser ends the element there, so a printed value after it could run as JavaScript:
  `noscript/*`
- Markup inside a `style`, `script` or other raw text element of an `<svg>` or `<math>`,
  which a browser reads as real tags: `html/svg-*`, `html/math-*`
- `noscript`, `svg` and `math` elements without properly nested end tags, because browsers
  can end them somewhere else than ztml: `noscript/closed-by-parent`,
  `noscript/self-closing*`, `html/svg-closed-by-parent`
- `data-zt-render`, `data-zt-slot`, `data-zt-push` and `data-zt-stack` in `noscript`, `svg`
  and `math`, because the markup was checked for another place: `render/in-*`, `slot/in-*`
- `/>` inside a `foreignObject`, `desc` or a MathML element for text doesn't close an element
  anymore, except `svg` and `math`, because browsers read HTML there. Write `<path></path>`
  for an icon in a `foreignObject`: `*/self-closing-in-*`, `directive/svg-context`
- `<frameset>`, because browsers ignore most tags in it: `html/frameset*`

For template authors: `<script src>`, `<base href>` and `<link href>` load code from any
`https:` address, so keep untrusted data out of them (§8.3). This isn't new, but it wasn't
written down.

The other changes are clearer wording, and more tests for rules that were already clear:
units next to `{{ }}` and at the end of a file, `data-zt-else` after a loop without output,
missing end tags, `nil` as a filter argument, `<!--` and a `\` before `{{` in `on*` attributes,
the order of strings that look like numbers, markup inside `{{ }}` in a `title`, and the order
of errors.

## 0.2.0 (2026-12-23)

Templates that work in 0.1.0 give the same result. Everything new was an error
before.

- Blocks (§5.6): `data-zt-fragment`, `data-zt-snippet` and `data-zt-render`, which
  also renders other files
- Slots (§5.6): `data-zt-slot` and `data-zt-fill`
- Layouts: the `@layout` statement (§5.3)
- Defaults in `@props` and the `@assign` statement (§5.3)
- Global data in `$app` (§4.7)
- JSON in a `<script>`: `data-zt-json` and `data-zt-json-merge` (§7.2)
- New error codes `unknown-block`, `missing-input`, `unknown-input`, `unknown-slot`
  and `invalid-layout`. An error in another file than the template also has the path
  of that file (§3).

For engine authors: a test case can have an `app.json`, more `.html` files, and a
`block` in `meta.json`.

## 0.1.0 (2026-12-23)

The first version. Blocks, layouts and JSON `<script>` directives are not part of it.

- Values, lookups, missing values and output (§4)
- Error codes and positions (§3)
- `@props` (§5.3)
- HTML scanning (§6) and escaping, including URL, `style` and `on*` JavaScript event handler attributes (§8)
- Conditionals (`data-zt-if`, `data-zt-elsif`, `data-zt-else`, `data-zt-unless`), loops (`data-zt-for`), `data-zt-bind:<name>`, `data-zt-class`, `data-zt-html` and the whitespace unit rule (§5.2)
- Expressions (§5.4), core filters including `json` and `to_string` (§5.5, with Unicode 17.0 case mapping), and JSON serialization (§7.1)
