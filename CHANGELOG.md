# Changelog

Every version of the ztml spec and its conformance suite. The rules for version
numbers are in [SPEC.md §2](SPEC.md#2-versions). Engines keep their own changelogs.

Each entry says what a template author or engine author has to do. Changes that
can alter a result name the conformance cases that show it.

## 0.2.0-draft (not released)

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
  and `invalid-layout`. An error in
  another file than the template also has the path of that file (§3).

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
