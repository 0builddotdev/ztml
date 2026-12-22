# ztml specification

Status: draft. Written so far: §3 (errors), §4 (values) and the parts of §5.3
(statement comments) they need. Section numbers follow the project plan where
it has a matching section.

## 1. Rules for this document

- "Must" marks a requirement on every implementation.
- This document wins over the plan, the tests and any implementation. If one of
  them disagrees with it, that one is wrong.
- Each rule is written in one place. Other sections link to it and don't
  restate it.
- Every rule has a conformance test as soon as the features it needs are
  specified.
- A section isn't finished while it has an open question.
- If you find a gap or a conflict, stop and report it. Don't guess, and don't
  copy what an existing implementation does.

## 3. Errors

A **compile error** depends only on the template. A **render error** depends on
the data. Compile errors are reported before any rendering starts.

| Code | Kind | Position | Raised when |
|---|---|---|---|
| `syntax-error` | compile | First character of the offending token (for an invalid or unclosed string, comment or interpolation, its opening quote, `<!--` or `{{`; when a token is missing before `-->` or `}}`, that closing delimiter) | A statement comment or path violates the syntax (§4.3, §5.3) |
| `invalid-props` | compile | The `@` of the offending `@props` | `@props` appears after output, or a file has more than one `@props` (§5.3) |
| `duplicate-declaration` | compile | First character of the repeated name | `@props` declares the same name more than once (§5.3) |
| `undeclared-variable` | compile | First character of the path | A path starts with a name that isn't declared (§5.3) |
| `missing-value` | render | First character of the path that caused it | An unmarked value is missing in strict mode (§4.3) |
| `not-printable` | render | First character of the path | A list or map is printed in strict mode (§4.5) |

Every error has a code, a line and a column in the original template, measured
before any comments or directives are removed. Lines and columns start at 1, a
line ends at each LF, and columns count code points. Message text is up to the
implementation.

When a template has several compile errors, the one with the earliest position is
reported. For example, `{{ usr. }}` with `usr` undeclared is an
`undeclared-variable` error, not a `syntax-error`. When rendering, the first
error reached is reported.

In a conformance test, `expected-error.txt` holds the reported error as
`code line:column`:

```
missing-value 2:7
```

## 4. Values

### 4.1 Data model

A template only ever sees JSON-shaped data. Anything that can't be serialized to
JSON (functions, connections, objects with behavior) can't reach a template.
In a conformance test, `data.json` is the render context.

| Type | Definition |
|---|---|
| `nil` | The absence of a value. JSON `null`. |
| `bool` | `true` or `false`. |
| `number` | An IEEE-754 double. There is no separate integer type: `3` and `3.0` are the same value. |
| `string` | A sequence of Unicode code points, encoded as UTF-8 on input and output. |
| `list` | An ordered sequence of values. |
| `map` | String keys to values, in insertion order. |

- Dates are not a type. They are ISO-8601 strings, and print like any other string.
- A number that a double can't represent exactly is rounded to the nearest
  double, ties to even. Integers beyond ±2^53 can change this way, so pass large
  IDs as strings.
- Numbers are finite. NaN, infinities and numbers too large for a double aren't
  JSON-shaped data, so host binding must reject them.
- Map order is observable, so a `data.json` decoder must preserve it. Common
  decoders don't: Go's `map[string]any` loses the order, and JavaScript objects
  move integer-like keys to the front.
- Values have no methods, getters or lazy behavior.

### 4.2 Host binding

Each implementation converts host values to the types above, and must document
and test that conversion. The conformance suite doesn't cover it.

| Host | Mapping |
|---|---|
| Go | Struct → map: exported fields in field order, named by the `zt` tag, else the `json` tag. Slice → list. `map[string]T` → map with sorted keys. `time.Time` → ISO-8601 string. Nil pointer → `nil`. |
| PHP | Array for which `array_is_list` is true → list; any other array → map. `JsonSerializable` → its result. `DateTimeInterface` → ISO-8601 string. Other object → map of its public properties. |
| JS/TS | Plain objects, arrays and primitives map directly. `Date` → ISO-8601 string. `undefined` → `nil`. |

### 4.3 Lookup

A path is a declared name (§5.3) followed by any number of lookups, evaluated
left to right:

| Form | Example | Result |
|---|---|---|
| Dot | `user.name` | The value of that key in a map, or a built-in property. After `.`, the key matches `[A-Za-z_][A-Za-z0-9_]*`, including words reserved as variable names (§5.3). |
| Bracket, string key | `user["first name"]`, `user['first name']`, `i18n[locale]` | The value of that key in a map |
| Bracket, integer key | `posts[0]`, `posts[-1]`, `posts[i]` | The item of a list when the key is a number with zero fractional part (`0`-based; negative indexes count from the end, so `-1` is the last item) |

Until §5.4 specifies full expressions, the key inside `[...]` may be:

- a string literal in `"..."` or `'...'`, supporting the escapes `\\`, `\"`,
  `\'`, `\n`, `\r` and `\t` (any other backslash escape or unclosed string is a
  `syntax-error`)
- an integer literal (optional `-` followed by one or more ASCII digits)
- another path

Built-in properties, available with a dot only:

| Property | On | Result |
|---|---|---|
| `.size` | string | Number of code points. Not bytes, UTF-16 units or grapheme clusters. |
| `.size` | list, map | Number of items or keys |
| `.first`, `.last` | list with at least one item | The first or last item |

As in Liquid, a key in the map wins over a built-in property: for
`{"size": "XL"}`, `product.size` is `XL`.

#### Missing values

**A lookup that the tables above don't give a value for is missing.** There are
no other cases. For example, all of these are missing:

- a key that isn't in the map
- an index out of range, in either direction, or a number with a fractional part
  such as `1.5`
- any lookup on `nil`, a number or a bool
- `.first` or `.last` on an empty list, a string, or a map without that key
- `name[0]` on a string, `tags["a"]` on a list, `user[0]` on a map
- `tags["size"]` on a list, because built-in properties need a dot

A declared name that the caller didn't supply is missing too.

A bracket key that is a path is evaluated before the lookup it belongs to, so if
both would fail, the error is that of the inner path.

| Mode | An unmarked missing value |
|---|---|
| `strict` (default) | is a `missing-value` error |
| `lax` | is `nil`, and further lookups on it are missing in turn |

A key that is present with the value `null` is not missing. Its value is `nil`
in both modes.

#### Optional steps (`?`)

The declared name or any lookup step in a path may be followed by `?`
(`user?`, `user.nick?`, `posts[0]?`, `user.address?.city`):

- If the value at a step marked with `?` is missing or `nil`, the whole path
  evaluates to `nil` in both modes, and later steps in that path aren't
  evaluated (compile errors in skipped brackets, such as `undeclared-variable`,
  are still reported at compile time).
- If the value at a marked step is present and not `nil`, evaluation continues
  with the next step; a later unmarked step that is missing still raises
  `missing-value` in strict mode.
- `?` never permits an undeclared name.

### 4.4 Truthiness and `empty`

Only `nil` and `false` are falsy. Every other value is truthy, including `""`,
`0`, `[]` and `{}`.

`empty` equals `""`, `[]` and `{}`, and nothing else.

### 4.5 Output

`{{ path }}` writes a value. Spaces, tabs, CR and LF around tokens are ignored.
The interpolation ends at the first `}}` that isn't inside a string literal. If
the file ends first, outside a string literal, the interpolation is unclosed.

| Value | Output |
|---|---|
| string | The string, escaped for its context (§8, not yet written) |
| number | The result of ECMAScript `Number::toString` with radix 10 |
| bool | `true` or `false` |
| `nil` | Nothing |
| list, map | `strict`: a `not-printable` error, even when empty. `lax`: nothing. |

Examples of number output:

| Number | Output |
|---|---|
| `3.0` | `3` |
| `1.50` | `1.5` |
| `-0` | `0` |
| `0.000001` | `0.000001` |
| `0.0000001` | `1e-7` |

### 4.6 Modes

A render runs in `strict` or `lax` mode, and `strict` is the default. The modes
differ in exactly two places: unmarked missing values (§4.3) and printing a list
or map (§4.5).

## 5. Syntax

### 5.3 Statement comments

A statement comment is an HTML comment whose first non-whitespace character is
`@`. It never appears in the output:

- If only spaces and tabs share its line or lines, those lines are removed
  completely, including the final line ending (LF or CRLF).
- Otherwise only the comment is removed, and the text around it is unchanged.

The `@` must be followed directly by the name of a statement defined in this
section. Anything else is a `syntax-error` at the `@`.

Any other HTML comment is output unchanged, and `{{ }}` inside it isn't
evaluated.

#### `@props`

```html
<!-- @props user, posts -->
```

`@props` declares the names a file receives, as one or more identifiers
separated by commas:

- An identifier matches `[A-Za-z_][A-Za-z0-9_]*`, excluding the reserved words
  `true`, `false`, `nil`, `empty`, `and`, `or`, `not`, `contains` and `in`.
- Every file must declare every name it uses, pages included. Using a name that
  isn't declared is an `undeclared-variable` error in both modes, even if the
  caller supplied it. Extra keys supplied by the caller that the file doesn't
  declare are ignored.
- A file that uses no names needs no `@props`.
- A file may contain at most one `@props`, and only whitespace (spaces, tabs, CR
  and LF) and other statement comments may precede it; breaking either rule is
  an `invalid-props` error.
- Names are declared from the `@props` onward. A name used before it is an
  `undeclared-variable` error.
- Declaring the same name more than once in `@props` is a
  `duplicate-declaration` error. An empty `@props`, trailing comma, reserved
  word or invalid token is a `syntax-error`.
