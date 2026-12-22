# Changelog

Every version of the ztml spec and its conformance suite. The rules for version
numbers are in [SPEC.md §2](SPEC.md#2-versions). Engines keep their own changelogs.

Each entry says what a template author or engine author has to do. Changes that
can alter a result name the conformance cases that show it.

## 0.1.0-draft (not released)

The first version. Planned for release when conditions, loops and escaping work.

- Values, lookups, missing values and output (§4)
- Error codes and positions (§3)
- `@props` (§5.3)
- HTML scanning (§6) and escaping, including URL and `style` attributes (§8)
- Conditionals (`data-zt-if`, `data-zt-elsif`, `data-zt-else`, `data-zt-unless`), loops (`data-zt-for`) and the whitespace unit rule (§5.2)
- Expressions (§5.4) and core filters (§5.5), with Unicode 17.0 case mapping
