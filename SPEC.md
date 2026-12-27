# ztml specification

The current version is in [VERSION](VERSION) (§2). Section numbers follow the
project plan where it has a matching section, so some numbers aren't used.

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

## 2. Versions

This document and the conformance suite share one version number, in the file
[VERSION](VERSION). Engines have their own version numbers, and state which spec
version they implement.

**For one released spec version, the same template, data and mode must give the
same result in every engine:** the same output, or the same error code, line and
column. Any difference is a bug in an engine or a gap in this document.

- **A released version never changes.** Its rules and expected results are
  frozen, and even a correction is a new version.
- **A version ending in `-draft` isn't released.** It can change at any commit, so
  the promise above doesn't apply to it. To refer to a draft, name the commit.
- **Everything a result depends on is part of the version**, including the
  Unicode version (§5.5).

Version numbers have the form `MAJOR.MINOR.PATCH`:

| Change | Before 1.0.0 | From 1.0.0 |
|---|---|---|
| Clearer wording, or more tests for a rule that was already clear | PATCH | PATCH |
| A new feature that only affects templates that were errors before | MINOR | MINOR |
| Settling a rule that could be read in two ways | MINOR | MINOR, listed in the changelog as "Settled" |
| Any other change to a result | MINOR | MAJOR |

So before 1.0.0, a new MINOR version can break templates. From 1.0.0, a template
that renders keeps its output until the next MAJOR version, except where a
"Settled" entry says otherwise.

A version can be released when every rule in it has a test, an engine passes the
whole suite, and someone other than the author has reviewed each rule. Version
1.0.0 also needs two engines, written independently in different languages, that
pass the suite and agree on randomly generated templates.

## 3. Errors

A **compile error** depends only on the template, the files it renders, the
registered keys of `$app` (§4.7), the registered plugins (§9) and the enabled
host filters (§10). A **render error** depends on
the data. Compile errors are reported before any rendering starts.

| Code | Kind | Position | Raised when |
|---|---|---|---|
| `syntax-error` | compile | First character of the offending token (including a closing `-->`, `}}`, quote, `)`, `]` or `}` encountered where another token was expected; for an invalid or unclosed string, number, comment or interpolation, its opening quote, first character, `<!--` or `{{`). For directives, HTML and JSON scripts, the position given in §5.2, §6 and §7.2. | A directive, statement comment, expression, HTML tag or JSON script violates the syntax (§5.2, §5.3, §5.4, §6, §7.2) |
| `invalid-interpolation` | compile | The `{{` | `{{ }}` is used where it isn't allowed or where its value can't be written safely (§5.2, §6, §8) |
| `unknown-directive` | compile | First character of the attribute name | An attribute name starts with `data-zt-` but isn't a directive (§5.2, §6.2) |
| `invalid-directive` | compile | First character of the offending attribute name | A directive is repeated, conflicts with another attribute or directive on the same element, or isn't valid on its element or in its position (§5.2, §5.7, §6.2, §7.2, §8). A `data-zt-stack` inside a running `data-zt-push` is a render error with this code. |
| `invalid-props` | compile | The `@` of the offending `@props` | `@props` appears after output or `@assign`, or a file has more than one `@props` (§5.3) |
| `invalid-layout` | compile | The `@` of the offending `@layout` | `@layout` appears after output, or a file has more than one `@layout` (§5.3) |
| `duplicate-declaration` | compile | First character of the repeated name | A list of inputs has the same name more than once (§5.3, §5.6), a file has two blocks with the same name, or a slot is filled twice (§5.6) |
| `undeclared-variable` | compile | First character of the variable name, or the `$` | An expression references a variable name that isn't declared (§5.2, §5.3, §5.6), or a key of `$app` that isn't registered (§4.7) |
| `unknown-filter` | compile | First character of the filter name | A filter call names a filter that isn't defined (§5.4, §5.5, §10) |
| `wrong-arity` | compile | First character of the filter name | A filter call passes fewer or more arguments than the filter accepts (§5.4, §5.5, §10) |
| `unknown-block` | compile | First character of the target, or its opening quote | `data-zt-render` or `@layout` names a file or block that doesn't exist (§5.6) |
| `missing-input` | compile | First character of the target, or its opening quote | `data-zt-render` or `@layout` doesn't pass an input that has no default (§5.6) |
| `unknown-input` | compile | First character of the input's name | `data-zt-render` or `@layout` passes an input that the block doesn't declare, or `data-zt-fill` names an input that the slot doesn't pass (§5.6) |
| `unknown-slot` | compile | First character of the slot's name in `data-zt-fill`. For content outside of any `data-zt-fill`, the target as for `unknown-block`. | Markup is supplied for a slot that the block doesn't have (§5.6) |
| `missing-value` | render | First character of the postfix expression whose lookup was missing | An unmarked value is missing in strict mode (§4.3) |
| `type-error` | render | The operator (`<`, `<=`, `>`, `>=`, `contains`), `..` for a range, first character of the filter name, or first character of the offending expression in a directive | An operator, range, filter or directive receives a value of an unsupported type (§5.2, §5.4, §5.5, §7.2, §10) |
| `value-error` | render | First character of the filter name, or first character of the offending `limit` or `offset` expression in `data-zt-for` | A filter argument or result, a host filter failure, or a `data-zt-for` `limit` or `offset`, is outside its valid domain, such as division by zero, numeric overflow, a negative loop bound, an invalid date or an unknown date format directive (§5.2, §5.5, §10) |
| `limit-exceeded` | render | The `..` of the range, or the target of a `data-zt-render` or `@layout`, as for `unknown-block` | A range exceeds the maximum length (§5.4), or too many blocks are rendered inside each other (§5.6) |
| `not-printable` | render | First character of the top-level expression inside `{{ }}` | A list or map is printed in strict mode (§4.5) |

Every error has a code, the path of the file it is in (§5.6), and a line and a
column in the original text of that file, measured before any comments or
directives are removed. Lines and columns start at 1, a line ends at each LF, and
columns count code points. Message text is up to the implementation.

When a file has several compile errors, the one with the earliest position is
reported. For example, `{{ usr. }}` with `usr` undeclared is an
`undeclared-variable` error, not a `syntax-error`. When a template renders other
blocks, some checks and files come before others (§5.6). When rendering, the first
error reached is reported.

In a conformance test, `expected-error.txt` holds the reported error as
`code line:column`:

```
missing-value 2:7
```

If the error is in another file than `template.html`, a space and the path of that
file follow: `missing-value 2:7 ui/table`.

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
| `string` | A sequence of Unicode scalar values (code points other than surrogates U+D800..U+DFFF), encoded as valid UTF-8 on input and output. |
| `list` | An ordered sequence of values. |
| `map` | String keys to values, in insertion order. |

- Dates are not a type. They are ISO-8601 strings, and print like any other string.
- A number that a double can't represent exactly is rounded to the nearest
  double, ties to even. Integers beyond ±2^53 can change this way, so pass large
  IDs as strings.
- Numbers are finite. NaN, infinities and numbers too large for a double aren't
  JSON-shaped data, so host binding and JSON decoders must reject them.
- Host binding and JSON decoders must reject invalid UTF-8 and unpaired UTF-16
  surrogate escapes (`\uD800`..`\uDFFF`), also in keys.
- Data that is rejected isn't one of the errors in §3, which are only about
  templates. How it is reported is up to the implementation. An implementation may
  also reject data that is nested too deeply, and must document its limit. Deep
  nesting must never crash it, also in JSON text.
- Map order is observable, so a `data.json` decoder must preserve it. Common
  decoders don't: Go's `map[string]any` loses the order, and JavaScript objects
  move integer-like keys to the front. If a map or JSON object sets a key that
  is already present, the key keeps its first position and takes the last value.
- Values have no methods, getters or lazy behavior.

### 4.2 Host binding

A host passes its own variables. Each implementation converts them to the types above,
and must document and test that. The conformance suite only covers JSON.

These rules hold for every host:

- **What can't be converted is an error** that says where it is in the data. It never
  becomes `nil`, `{}` or text. This includes functions, closures, generators, resources,
  streams and channels, and objects whose fields are all hidden. As in §4.1, it isn't a
  template error.
- **An integer outside ±(2^53 - 1) is an error**, because the nearest double can be
  another integer, and so another ID. Pass it as a string. This includes types for large
  integers, such as Go's `big.Int`. In JSON text, such numbers are rounded (§4.1).
- **A date with a time** has the form `2026-12-23T18:30:00+08:00`: whole seconds (a
  fraction is dropped), in the time zone of the value, and `+00:00` for UTC. A year
  outside 0000 to 9999 is an error.
- **Data can't contain itself.** The same object in several places is allowed.

| Host | Mapping |
|---|---|
| Go | Struct → map: exported fields in field order, named by the `zt` tag, else the `json` tag, else the field. Options such as `omitempty` have no effect, and `-` leaves the field out. Fields of embedded structs are included as in `encoding/json`, and are `nil` if the embedded pointer is. Slice or array → list; a nil slice is `[]`. Go map → map with sorted keys; a nil map is `{}`. `time.Time` → date with a time. `big.Int` → an integer. `json.Number` → a number, and an integer if it has only digits and a sign. Other types with `MarshalJSON` or `MarshalText` → its result, also if the method needs a pointer. A struct that only has it from an embedded type is an error, unless that is its only field. Nil pointer or interface → `nil`. `[]byte` is an error. |
| PHP | Array for which `array_is_list` is true → list; any other array → map. `DateTimeInterface` → date with a time. `JsonSerializable` → its result. Backed enum → its value; any other enum is an error. Other `Traversable` is an error. Other object → map of its public properties; without any, it is an error unless it is a `stdClass`. A typed public property without a value is an error. If a value fits several of these, the first one in this list counts. |
| JS/TS | Plain objects, arrays and primitives map directly. `Date` → date with a time, in UTC. `undefined` → `nil`. Other object with `toJSON` → its result. |

### 4.3 Lookup

A postfix expression (§5.4) evaluates a primary value (such as a declared name)
followed by any number of lookups, from left to right:

| Form | Example | Result |
|---|---|---|
| Dot | `user.name` | The value of that key in a map, or a built-in property. After `.`, the key matches `[A-Za-z_][A-Za-z0-9_]*`, including words reserved as variable names (§5.3). |
| Bracket, string key | `user["first name"]`, `user['first name']`, `i18n[locale]` | The value of that key in a map |
| Bracket, integer key | `posts[0]`, `posts[-1]`, `posts[i]` | The item of a list when the key is a number with zero fractional part (`0`-based; negative indexes count from the end, so `-1` is the last item) |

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

A bracket's key expression is evaluated before the lookup it belongs to, so if
both would fail, the error is that of the inner expression.

| Mode | An unmarked missing value |
|---|---|
| `strict` (default) | is a `missing-value` error |
| `lax` | is `nil`, and further lookups on it are missing in turn |

A key that is present with the value `null` is not missing. Its value is `nil`
in both modes.

#### Optional steps (`?`)

The primary or any lookup step in a postfix expression may be followed by `?`
(`user?`, `user.nick?`, `posts[0]?`, `user.address?.city`, `(a)[0]?`):

- If the value at a step marked with `?` is missing or `nil`, the whole postfix
  expression evaluates to `nil` in both modes, and later steps in that postfix
  expression aren't evaluated (compile errors in skipped brackets, such as
  `undeclared-variable`, are still reported at compile time).
- If the value at a marked step is present and not `nil`, evaluation continues
  with the next step; a later unmarked step that is missing still raises
  `missing-value` in strict mode.
- `?` never permits an undeclared name.

### 4.4 Truthiness and `empty`

Only `nil` and `false` are falsy. Every other value is truthy, including `""`,
`0`, `[]` and `{}`.

`empty` equals `""`, `[]` and `{}`, and nothing else.

### 4.5 Output

`{{ expr }}` writes the value of an expression (§5.4). Spaces, tabs, CR and LF
around tokens are ignored. The interpolation ends at the first `}}` that isn't
inside a string literal, so nested maps need a space between their closing
braces: `{ a: { b: 1 } }`. If the text or attribute value it is in ends first
(§6.1), the interpolation is unclosed, which is an error at the `{{`. If that is
because a string literal in it is unclosed (§5.4), the error is at the string
instead, and an earlier error in the expression still comes first (§3):
`{{ usr" }}` with `usr` undeclared is an `undeclared-variable` error.

| Value | Output |
|---|---|
| string | The string, escaped for its context (§8) |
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

### 4.7 Global data (`$app`)

`$app` holds values that every file and block can use without declaring them,
such as the signed-in user: `{{ $app.user?.name }}`.

- **It is the only global.** `$app` must be followed by `.` and a key, as in
  `$app.user` (§5.4). It isn't a value by itself, so `{{ $app | json }}` and
  `$app["user"]` are errors.
- **The host registers the keys** before a template is compiled. Any other key is
  an `undeclared-variable` error at the `$`, in both modes.
- **The host supplies the values for each render.** A registered key without a
  value is `nil`, and never missing. Lookups on it follow §4.3: if `$app.user` is
  `nil`, `$app.user.name` is missing, and `$app.user?.name` is `nil`.
- An engine must not keep these values after the render, because the next one can
  be for another user.
- `$app` is separate from the data. A key `"$app"` in the data has no effect on it.

In a conformance test, `app.json` holds the values, and its keys are the
registered ones. Without that file, no key is registered.

## 5. Syntax

### 5.2 Directives

A **directive** is an attribute on a start tag with one of the names below
(compared without regard to ASCII case, §6). A **directive element** is an
element whose start tag carries at least one directive. Every directive is
removed from the output, or replaced by the attribute it binds.

| Directive | Value | Meaning |
|---|---|---|
| `data-zt-if` | `expr` | Renders the element when `expr` is truthy (§4.4) |
| `data-zt-elsif` | `expr` | Next branch after `data-zt-if` or `data-zt-elsif` |
| `data-zt-else` | none | Fallback branch after `data-zt-if`, `data-zt-elsif` or `data-zt-for` |
| `data-zt-unless` | `expr` | Renders the element when `expr` is falsy (§4.4) |
| `data-zt-for` | `for_clause` | Repeats the element for each item of a sequence |
| `data-zt-bind:<name>` | `expr` | Sets or omits attribute `<name>` |
| `data-zt-class` | `expr` | Adds classes from a map of truthy entries |
| `data-zt-html` | `expr` | Sets the element's content as raw, unescaped HTML |
| `data-zt-json` | `expr` | Sets the content of a JSON `<script>` (§7.2) |
| `data-zt-json-merge` | `expr` | Changes the JSON written in a `<script>` (§7.2) |
| `data-zt-fragment` | `fragment` (§5.6) | Makes the element a block, and renders it here too |
| `data-zt-snippet` | `snippet` (§5.6) | Makes the element a block, and outputs nothing here |
| `data-zt-render` | `render` (§5.6) | Sets the element's content by rendering a file or block |
| `data-zt-slot` | none, or `slot` (§5.6) | Sets the element's content to what the caller of the block supplies |
| `data-zt-fill` | `fill` (§5.6) | Supplies the element for a slot, and outputs nothing here |
| `data-zt-once` | `block_name` (§5.7) | Renders the element only the first time |
| `data-zt-push` | `block_name` (§5.7) | Adds the content of a `<template>` to a stack, and outputs nothing here |
| `data-zt-stack` | `block_name` (§5.7) | Outputs everything that is pushed to a stack |

An attribute name starting with `data-zt-bind:` (including `data-zt-bind:` with
an empty `<name>`) is a `data-zt-bind` directive; `data-zt-bind` without `:` is
not. Any other attribute name that starts with `data-zt-` is an
`unknown-directive` error, and doesn't make its element a directive element.

#### Attribute syntax and combinations

- `data-zt-else` takes no `=` or value; an `=` after it is a `syntax-error` at
  the `=`.
- `data-zt-slot` may have no `=` and value. Otherwise it follows the next rule.
- Every other directive above must have a `"`- or `'`-quoted value (§6.2).
  Omitting `=` and the value is a `syntax-error` at the first character of the
  attribute name; an unquoted value (without `{{`, §6.3) is a `syntax-error` at
  the first character of the value. Target-name, element and combination rules
  below that don't depend on the directive's expression, and whether the element is
  in the right place in a sibling chain, are checked before the directive's `=` and
  value.
- Character references inside directive values are decoded once before parsing
  (§6.4). Because a directive value is already an expression, `{{` outside a
  string literal in a directive value is an `invalid-interpolation` error at the
  first `{` (or its `&` if decoded from a character reference).
- **Control-flow combinations:** on a single start tag, at most one
  `data-zt-for` may combine with at most one of `data-zt-if` or
  `data-zt-unless`, in either attribute order (`data-zt-for` always wraps
  `data-zt-if` / `data-zt-unless`, so the condition is tested on each
  iteration). Repeating a control-flow directive, combining `data-zt-if` with
  `data-zt-unless`, or combining `data-zt-elsif` or `data-zt-else` with any
  other control-flow directive (`for`, `if`, `unless`, `elsif`, `else`) is an
  `invalid-directive` error at the later control-flow directive in left-to-right
  order.
- **Attribute, content and block combinations:** all other directives may appear
  in any attribute order, alone or alongside any valid control-flow directives
  above (including `data-zt-elsif` and `data-zt-else`), subject to these
  `invalid-directive` errors:
  - `data-zt-bind:<name>` when `<name>` is empty, starts with `data-zt-`
    (without regard to ASCII case), or isn't allowed for `data-zt-bind` in §8.2.
  - `data-zt-bind:<name>` or `data-zt-class` on `<template>`.
  - `data-zt-html`, `data-zt-render` or `data-zt-slot` on an element that has no
    end tag (void elements and self-closing tags in `<svg>` or `<math>`) or on a
    special element (§6.2).
  - More than one of `data-zt-html`, `data-zt-render` and `data-zt-slot` (reported
    at the later directive in left-to-right order).
  - More than one of `data-zt-fragment`, `data-zt-snippet` and `data-zt-fill`, or
    `data-zt-snippet` or `data-zt-fill` together with a control-flow directive
    (reported at the later directive in left-to-right order).
  - `data-zt-fill` in a place where §5.6 doesn't allow it.
  - `data-zt-push` or `data-zt-stack` on an element other than `<template>`, or in a
    place where §5.7 doesn't allow it.
  - `data-zt-stack` together with any other directive, or `data-zt-push` together with
    any directive other than a control-flow directive or `data-zt-once` (reported at the
    later directive).
  - `data-zt-once` together with `data-zt-fragment`, `data-zt-snippet`, `data-zt-fill` or
    `data-zt-slot` (reported at the later directive).
  - `data-zt-json` or `data-zt-json-merge` on an element where §7.2 doesn't allow it,
    or both on one element (reported at the later directive).
  - Repeating `data-zt-class`, `data-zt-html`, `data-zt-json`,
    `data-zt-json-merge`, `data-zt-fragment`, `data-zt-snippet`,
    `data-zt-render`, `data-zt-slot`, `data-zt-fill`, `data-zt-once`,
    `data-zt-push`, `data-zt-stack`, or `data-zt-bind:<name>` for the same `<name>` (without regard to ASCII case), or
    combining `data-zt-class` with `data-zt-bind:class` (reported at the later
    directive in left-to-right order).
  - `data-zt-bind:<name>` on a start tag that also has a static `<name>`
    attribute (without regard to ASCII case), or `data-zt-class` on a start tag
    that has more than one static `class` attribute (reported at the directive).
- A directive element's start tag directly after a `<` in text is a
  `syntax-error` at the `<` of that start tag, because removing or unwrapping it
  could turn the earlier `<` into a tag.

#### Elements, `<template>` and nesting

- **Void elements** (`area`, `base`, `br`, `col`, `embed`, `hr`, `img`, `input`,
  `link`, `meta`, `source`, `track`, `wbr`) never have content or an end tag. A
  `/` before `>` on a void start tag is allowed.
- **Self-closing tags in `<svg>` and `<math>`:** a start tag with `/` directly
  before `>` (outside an attribute value) closes itself, and has no content or
  end tag, if it is `svg` or `math`, or if it is inside an open `svg` or `math`. Except
  for `svg` and `math`, this doesn't apply to:
  - anything inside an open `foreignObject`, `desc`, `mi`, `mo`, `mn`, `ms`, `mtext` or
    `annotation-xml`. Browsers read what is in these as HTML, where the `/` means
    nothing (§6.2). So an icon in a `foreignObject` needs `<path></path>`.
  - `template`, `foreignObject`, `noscript` and the special elements of §6.2
- **Open elements:** an element is open from its start tag to its end tag.
  Where tags don't have to match (see the next point), an end tag closes
  the innermost open element with its name and everything opened inside that
  element. If there is none, it closes nothing.
- **Explicit end tags and nesting:** every other directive element, and every
  other non-void, non-self-closing element opened inside a directive element,
  must have a matching, properly nested end tag. The same goes for a `noscript`, `svg` or
  `math` element and every such element inside it, also without directives (§6.2):
  - On a non-void directive element where `/` doesn't self-close above
    (including `<template>` everywhere), `/` directly before `>` (outside an
    attribute value) is a `syntax-error` at that `/`.
  - Inside one of these elements, an end tag whose name doesn't match the
    innermost open element (including an end tag for a void element) is a
    `syntax-error` at the `<` of that end tag.
  - Reaching the end of the file before the end tag of a directive element, `noscript`,
    `svg` or `math` is a `syntax-error` at the `<` of the start tag of the earliest one
    that is unclosed. This isn't checked if the file has an end tag that doesn't match as
    above, or a tag, comment, declaration or special element that can't be read
    to its end or breaks a rule for tokens or tags (§5.2, §6.1, §6.2, or `{{` in
    a tag outside a quoted attribute value in §6.3), because the tags after it
    are unknown. It is still checked after an error inside a special element that has
    its end tag, such as `<!--` in a `script`, and after an unclosed `{{` in text.
- **Ordinary elements vs `<template>`:**
  - On an ordinary element, keeping or repeating it outputs the element itself.
    A directive that emits an attribute where it stands (`data-zt-bind:<name>`
    when not omitted, and `data-zt-class` when there is no static `class`
    attribute and at least one class is produced) replaces its own attribute
    text. Every other directive in the start tag is removed: consecutive removed
    directives are removed together, with the whitespace and `/` between them.
    The whitespace and `/` between them and the kept attribute or tag name
    before them are removed too, but only if whitespace or `>` follows the
    removed run directly. Otherwise they stay, because they keep two parts of
    the tag apart: `<img src=a.png data-zt-if="ok"/>` becomes `<img src=a.png />`.
  - On `<template>` with a directive, any non-directive attribute is a
    `syntax-error` at the first character of its name (an unknown `data-zt-*`
    name is still `unknown-directive`). Keeping or repeating the `<template>`
    outputs only its unwrapped contents (see *Whitespace* below). A `<` in text
    directly before its end tag is a `syntax-error` at the `<` of that end tag,
    because what comes next could turn it into a tag. A `<template>` without
    directives is an ordinary element and is output unchanged.

#### Whitespace ("unit" rule)

The **unit** of a construct spanning `[start, end)` in the original template
widens `[start, end)` to whole lines when nothing else shares those lines:

- Let `lineStart` be the position after the last LF before `start` (or `0` if
  there is none), and skip any spaces (`U+0020`) and tabs (`U+0009`) after `end`.
- If only spaces and tabs lie in `[lineStart, start)`, and the position after
  those trailing spaces and tabs is at an LF (`\n`), a CRLF (`\r\n`) or the end
  of the file, the unit starts at `lineStart` and ends right after that LF or
  CRLF (or at the end of the file).
- Otherwise the unit is `[start, end)` itself, and surrounding spaces, tabs and
  line endings are untouched.
- In a chain (see *Conditionals*), if any branch element's unit is `[start, end)`
  itself, every branch element in that chain has `[start, end)` as its unit.
  The text around a chain is then the same whichever branch is rendered.

Units apply uniformly:

- **Statement comments (§5.3):** removing a statement comment removes its unit.
- **Ordinary directive elements:** the construct spans from the `<` of the start
  tag to the `>` of the end tag (or the `>` of the start tag when void or
  self-closing). Removing the element removes its unit; keeping it outputs its
  unit once; repeating it `k` times outputs its unit `k` times (`0` times
  removes its unit).
- **Directive `<template>` elements:** the element spans from the `<` of
  `<template` to the `>` of `</template>`. Removing it (`false` condition or `0`
  iterations) removes its element unit. Keeping it (`1` time) or repeating it
  (`k >= 1` times) outputs its element unit `1` or `k` times, with both the
  opening `<template ...>` tag's unit and the closing `</template>` tag's unit
  removed from inside it. Any part of those two that lies outside the element's
  own unit stays.

#### Conditionals (`if`, `elsif`, `else`, `unless`)

- `data-zt-if="expr"` evaluates `expr` (§5.4). It may be followed by zero or
  more sibling elements with `data-zt-elsif="expr"`, and then optionally one
  sibling element with `data-zt-else`.
- Branches are tested in order: the first branch whose `expr` is truthy (§4.4),
  or the `data-zt-else` branch when all earlier branches were falsy, is
  rendered; later `data-zt-elsif` expressions and unchosen branch bodies aren't
  evaluated at render time (compile errors in every branch are still reported at
  compile time). Every unchosen branch has its unit removed.
- `data-zt-unless="expr"` evaluates `expr`; it renders the element when `expr`
  is falsy and removes its unit when `expr` is truthy. `data-zt-unless` can't be
  followed by `data-zt-elsif` or `data-zt-else`.
- **Sibling chains:** `data-zt-elsif` may only follow a sibling element that has
  `data-zt-if` (without `data-zt-for`) or `data-zt-elsif`. `data-zt-else` may
  only follow a sibling element that has `data-zt-if` (without `data-zt-for`),
  `data-zt-elsif`, or `data-zt-for` (without `data-zt-if` or `data-zt-unless`).
  Only whitespace (§6) may appear between consecutive elements of a chain, and
  any whitespace between their units is omitted from the output; any text,
  `{{ }}`, comment, declaration or other tag ends the chain. Any other
  `data-zt-elsif` or `data-zt-else` is an `invalid-directive` error. Branches in
  a chain don't need to have the same tag name.

#### Loops (`for` and `for … else`)

```ebnf
for_clause = identifier "in" pipe_expr { for_param } ;
for_param  = "limit" ":" no_pipe_expr
           | "offset" ":" no_pipe_expr
           | "reversed" ;
```

- The loop variable `identifier` (§5.3) can't be `forloop` (`syntax-error` at
  `forloop`). `limit`, `offset` and `reversed` may appear in any order, at most
  once each; repeating one is a `syntax-error` at the repeated keyword.
- **Scope:** the collection `pipe_expr` and any `limit` or `offset` expressions
  are compiled and evaluated in the enclosing scope. Once `<identifier> in` has
  been parsed, `<identifier>` and `forloop` are declared for `data-zt-if` /
  `data-zt-unless`, every other attribute on that start tag (including
  attributes written before `data-zt-for`), and the element's content, shadowing
  any outer variable of the same name until the element's end tag. If the element
  is a fragment, only its conditions and its `data-zt-fragment` see them (§5.6).
  A following
  `data-zt-else` sibling is outside the loop and doesn't see them. If a start tag has
  more than one `data-zt-for`, which is an error, only the first one declares them.
- **Evaluation:**
  1. Evaluate the collection `pipe_expr`:
     - `list`: its items in order.
     - `map`: a 2-item `list` `[key, value]` for each entry, in map insertion
       order (§4.1).
     - `nil`: an empty sequence.
     - `string`, `number` or `bool`: raises `type-error` at the first character
       of the collection expression.
  2. Evaluate any `limit` and `offset` expressions from left to right as
     written. Each must evaluate to a safe integer (§5.5), else `type-error` at
     the first character of that parameter's expression; if `< 0`, raises
     `value-error` at the same position.
  3. Apply `offset` first (dropping the first `min(n, offset)` items), then
     `limit` (keeping at most the first `min(remaining, limit)` items), then
     `reversed` (reversing the selected slice).
- **Iterations and `forloop`:** let `L` be the length of the selected slice:
  - If `L == 0`, the loop element's unit is removed, and a following
    `data-zt-else` sibling (if any) is rendered.
  - If `L >= 1`, any following `data-zt-else` sibling has its unit removed, and
    the loop element's unit is rendered for `i = 0, ..., L - 1` with
    `<identifier>` bound to item `i` and `forloop` bound to a fresh `map` (§4.1)
    having these five keys in order:
    - `index`: `i + 1`
    - `index0`: `i`
    - `first`: `true` when `i == 0`, else `false`
    - `last`: `true` when `i == L - 1`, else `false`
    - `length`: `L`

    If the element also has `data-zt-if` or `data-zt-unless`, that condition is
    evaluated on each iteration before any other attribute on the start tag or
    the element's content; iterations where the condition fails produce no
    output (and don't change `L` or `forloop` on other iterations).

#### Attribute binding (`bind`)

`data-zt-bind:<name>="expr"` binds attribute `<name>` on an ordinary element,
where `<name>` is the slice of the directive's attribute name after the first
`:`, keeping the exact ASCII case written in the template.

When the element is rendered, `expr` (§5.4) is evaluated:
- `nil` or `false`: the attribute is omitted (removed as above).
- `true`: outputs the boolean attribute `<name>` (with no `=` or value). If
  the next character output in the start tag isn't whitespace (§6), `/` or
  `>`, a single space (`U+0020`) is written after `<name>` so it doesn't join
  the following attribute.
- `string` or `number`: formats the value as in §4.5 (`string` unchanged,
  `number` via `Number::toString`), applies any URL check required by §8.2 and
  §8.3, escapes the text with §8.1, and outputs `<name>="<escaped>"`. (`""`
  and `0` are truthy, so they output `<name>=""` and `<name>="0"`.)
- `list` or `map`: allowed when `<name>` (matched without regard to ASCII case)
  is in a registered plugin's `on` list (§9); otherwise raises `type-error` at
  the first character of `expr`, in both `strict` and `lax` modes.

#### Classes (`class`)

`data-zt-class="expr"` adds CSS class tokens to an ordinary element:

- When the element is rendered, `expr` (§5.4) must evaluate to a `map` or `nil`;
  any other type raises `type-error` at the first character of `expr`.
- Class tokens are collected in order without duplicates:
  1. If the start tag has a static `class` attribute (matched without regard to
     ASCII case), its rendered value (empty when it has no `=`; otherwise its
     literal text and §8.1-escaped `{{ }}` parts) is split on runs of whitespace
     (§6) to form the initial token list, keeping only the first occurrence of
     each token. A `"` in its literal text is written as `&#34;`, because the
     output is always in double quotes: `class='["*"]'`. Tokens are compared as
     they are written in the output.
  2. If `expr` evaluated to a `map`, for each entry in map insertion order
     (§4.1) whose value is truthy (§4.4), the entry's key is split on runs of
     whitespace (§6), each piece is escaped with §8.1, and any piece not already
     in the token list is appended.
- Output:
  - If the start tag has a static `class` attribute, that attribute is replaced
    in place by `<class-name>="<tokens>"` (using the static attribute's written
    name and joining tokens with a single space `U+0020`, so zero tokens give
    `class=""`), and `data-zt-class` is removed.
  - Otherwise, if at least one token was collected, `data-zt-class` is replaced
    in place by `class="<tokens>"`.
  - Otherwise, `data-zt-class` is removed and no `class` attribute is output.

#### Raw HTML (`html`)

`data-zt-html="expr"` sets an element's content to trusted, unescaped HTML:

- Between the start tag and end tag of an element carrying `data-zt-html`, only
  whitespace (§6) may appear; any other character
  (including `<` or `{{`) is a `syntax-error` at that character. The end tag also ends
  the content if there is a mistake after its name, and only that mistake is reported:
  in `<p data-zt-html="x"></p y>`, it is the `y` (§6.2).
- When the element is rendered, `expr` (§5.4) must evaluate to a `string` or
  `nil`; `bool`, `number`, `list` or `map` raises `type-error` at the first
  character of `expr`, in both `strict` and `lax` modes.
- On an ordinary element, the start tag (without removed directives), the raw
  `string` (or nothing for `nil`), and the end tag are output, replacing any
  whitespace that stood between the start tag and end tag.
- On a `<template>` element, the unwrapped element unit is output as under
  *Whitespace*, with the raw `string` (or nothing for `nil`) replacing the slice
  between the opening `<template ...>` tag's unit and the closing `</template>`
  tag's unit.

#### Evaluation order on one element

At render time, directives and attributes on one element are evaluated in this
order:

1. `data-zt-for` (collection, then `limit` and `offset` as written).
2. `data-zt-if`, `data-zt-unless` or `data-zt-elsif`. When the branch isn't
   taken (or an iteration's condition fails), nothing after step 2 is evaluated.
   For a `data-zt-snippet` or `data-zt-fill`, nothing at all is evaluated here.
3. `data-zt-once`. If its key was used before, nothing after step 3 is evaluated (§5.7).
4. The inputs of `data-zt-fragment`, from left to right (§5.6).
5. Kept attributes on the start tag in left-to-right output order: each kept
   static attribute evaluates its `{{ }}` interpolations left to right (a static
   `class` attribute on an element with `data-zt-class` evaluates `data-zt-class`
   immediately afterwards), and each `data-zt-bind:<name>` (and `data-zt-class`
   when there is no static `class` attribute) is evaluated at its own position.
6. Any render-time plugins (§9) run on the tag's attributes after step 5.
7. `data-zt-html`, `data-zt-json`, `data-zt-json-merge`, `data-zt-render`,
   `data-zt-slot`, or the element's child content from left to right.

### 5.3 Statement comments

A statement comment is an HTML comment (§6.1) whose first non-whitespace character is
`@`. It never appears in the output: removing it removes its unit (§5.2). In this
section, whitespace means spaces, tabs, CR and LF. A form feed isn't whitespace here,
so a comment with one before the `@` is an ordinary comment.

The `@` must be followed directly by the name of a statement defined in this
section. The name is a whole `word` (§5.4), so `@props1` isn't `@props`. Anything
else is a `syntax-error` at the `@`, wherever the comment stands. Whitespace between
the parts of a statement is ignored.

Any other HTML comment is output unchanged, and `{{ }}` inside it isn't
evaluated.

A statement comment directly after a `<` is a `syntax-error` at its `<!--`,
because removing it could turn that `<` into the start of a tag.

#### `@props`

```html
<!-- @props user, posts -->
```

```ebnf
props       = declaration { "," declaration } ;
declaration = identifier [ ":" no_pipe_expr ] ;
```

`@props` declares the inputs of a file, as one or more names separated by commas.
A name with a value, such as `compact: false`, has a default:

- An identifier matches `[A-Za-z_][A-Za-z0-9_]*`, excluding the reserved words
  `true`, `false`, `nil`, `empty`, `and`, `or`, `not`, `contains` and `in`.
- Every file must declare every name it uses, pages included. Using a name that
  isn't declared is an `undeclared-variable` error in both modes, even if the
  caller supplied it. Extra keys supplied by the caller that the file doesn't
  declare are ignored.
- A file that uses no names needs no `@props`.
- **Defaults:** when the caller doesn't supply an input that has a default, its
  value is that of the default expression. A supplied `nil` stays `nil`. Defaults
  are evaluated in order before the file is rendered, and only when they are
  needed. They see `$app` and the names before them in the list, not their own
  name or later ones.
- A file may contain at most one `@props`, and only whitespace and `@layout` may
  precede it; breaking either rule is an `invalid-props` error. Whether something
  else before it has any output doesn't matter: `{{ nil }}` isn't allowed either.
- Names are declared from the `@props` onward. A name used before it is an
  `undeclared-variable` error.
- Declaring the same name more than once in `@props` is a
  `duplicate-declaration` error. An empty `@props`, trailing comma, reserved
  word or invalid token is a `syntax-error`.

#### `@assign`

```html
<!-- @assign total = items | map: "price" | sum -->
```

`@assign name = expr` evaluates `expr` (§5.4) where it stands and stores the value
in a variable:

- `name` is an identifier (as for `@props`), but not `forloop` (`syntax-error` at
  `forloop`).
- The variable is declared after the statement, until the end tag of the innermost
  directive element around it, or the end of the file. Elements without directives
  don't matter. `expr` itself doesn't see it.
- It hides any variable with the same name, such as an input or a loop variable,
  and doesn't change it. So a value assigned inside a loop is gone in the next
  iteration and after the loop.

#### `@layout`

```html
<!-- @layout "layouts/app", title: "Posts" -->
```

```ebnf
layout = string { "," argument } ;
```

`@layout` renders another block around the file, which works like putting the rest
of the file inside a `data-zt-render` with the same target and inputs (§5.6):

- The string is a target as in §5.6, and each `argument` passes an input. The
  layout sees nothing else of the file.
- A file may contain at most one `@layout`. Only whitespace, `@props` and `@assign`
  may precede it. Breaking either rule is an `invalid-layout` error.
- The arguments see the names declared before the `@layout`, so put it after
  `@props` and `@assign` to use them there.
- Everything after the `@layout` is the content for the slots of the layout.
  Whitespace before it isn't output.
- It applies whenever the whole file is rendered, also by `data-zt-render`. A
  fragment or snippet of the file is rendered without it.

### 5.4 Expressions

#### Grammar

```ebnf
expr         = pipe_expr ;
pipe_expr    = or_expr { "|" filter } ;
no_pipe_expr = or_expr ;

filter       = word [ ":" no_pipe_expr { "," no_pipe_expr } ] ;

or_expr      = and_expr { "or" and_expr } ;
and_expr     = not_expr { "and" not_expr } ;
not_expr     = "not" not_expr | comp_expr ;

comp_expr    = postfix_expr [ ( "==" | "!=" | "<" | "<=" | ">" | ">=" | "contains" ) postfix_expr ]
             | postfix_expr ( "==" | "!=" ) "empty"
             | "empty" ( "==" | "!=" ) postfix_expr
             | "empty" ( "==" | "!=" ) "empty" ;

postfix_expr = primary [ "?" ] { ( "." word | "[" pipe_expr "]" ) [ "?" ] } ;

primary      = identifier
             | "$app" "." word
             | "nil" | "true" | "false"
             | number | string
             | list_lit | map_lit
             | "(" pipe_expr [ ".." pipe_expr ] ")" ;

list_lit     = "[" [ no_pipe_expr { "," no_pipe_expr } [ "," ] ] "]" ;
map_lit      = "{" [ map_entry { "," map_entry } [ "," ] ] "}" ;
map_entry    = ( word | string ) ":" no_pipe_expr ;
```

Inside any comma-separated list (`list_lit`, `map_lit`, filter arguments, and
directive or statement argument lists), each item is a `no_pipe_expr`, so a
filter chain there must be wrapped in parentheses: `[(x | size), y]`. An
unparenthesized `|` in a comma list is a `syntax-error` at `|`.

**Nesting:** at most 100 of `(`, `[`, `{` and `not` can be open inside each other in one
expression, whether they are values, groups, ranges or lookups. One more is a
`syntax-error` at its first character. A `not` is open until the end of its operand.

#### Lexical tokens

- **`word` and `identifier`:** `word` matches `[A-Za-z_][A-Za-z0-9_]*`.
  `identifier` is a `word` that isn't reserved (§5.3). Keyword operators and
  literals (`true`, `false`, `nil`, `empty`, `and`, `or`, `not`, `contains`,
  `in`) match only whole words.
- **Operators** are read as long as possible: `==` is always one token, also where only
  `=` or nothing fits, as in `@assign a == 1`.
- **`$app`** (§4.7) is `$` followed directly by the whole word `app`. Any other
  `$` outside a string is a `syntax-error`.
- **`number`:** an optional `-` followed by `0` or `[1-9][0-9]*`, an optional
  fraction `.` followed by `[0-9]+`, and an optional exponent (`e` or `E`,
  optional `+` or `-`, and `[0-9]+`). `.` is part of the number only when the
  character after it is `[0-9]`, so `(1..5)` tokenizes as `1`, `..`, `5`.
  Leading zeros such as `01` or `-01`, a bare `-` not followed by a digit, an
  incomplete exponent such as `1e` or `1e+`, or a value that overflows a finite
  IEEE-754 double are each a `syntax-error` at the first character of the token.
- **`string`:** text enclosed in `"..."` or `'...'`, supporting the escapes
  `\\`, `\"`, `\'`, `\n` (U+000A), `\r` (U+000D) and `\t` (U+0009). A string is
  unclosed if a CR, an LF or the end of the text it is in (§4.5) comes before its
  closing quote, even after a backslash. An unclosed string, any other backslash
  escape, or an unsupported character reference (§6.4) is a `syntax-error` at the
  opening quote.

#### Literals, grouping and ranges

- **`nil`, `true`, `false`, `number`, `string`:** evaluate to the corresponding
  value (§4.1).
- **`list_lit`:** evaluates its items from left to right and produces a `list`.
- **`map_lit`:** evaluates entries from left to right and produces a `map`. A
  `word` key is treated as that string (including reserved words such as
  `{ empty: true, in: "Oslo" }`). Duplicate keys follow §4.1: first position
  kept, last value wins.
- **Grouping `(expr)`:** evaluates `expr`.
- **Ranges `(start..end)`:** evaluates `start`, then `end`, and produces a
  `list` of integer numbers:
  - Both bounds must be numbers with zero fractional part within safe integer
    range (`±(2^53 - 1)`, i.e. `±9007199254740991`); otherwise it is a
    `type-error` at `..`.
  - If `start > end`, the result is `[]`.
  - If `end - start + 1 > 10000`, it is a `limit-exceeded` error at `..`.
  - Otherwise the result is `[start, start + 1, ..., end]`.

#### Comparisons and `contains`

Comparisons are non-associative (`1 < 2 < 3` is a `syntax-error` at the second
`<`) and evaluate left to right.

- **`empty`:** may appear only as an operand of `==` or `!=`; anywhere else,
  `empty` is a `syntax-error` at `empty`. `empty` equals `""`, `[]`, `{}` (§4.4)
  and `empty` itself, and nothing else.
- **`==` and `!=`:** `a != b` is `not (a == b)`. Values of different types are
  never equal. Equal-type rules:
  - `nil == nil` is `true`.
  - `bool`: equal when both are `true` or both are `false`.
  - `number`: IEEE-754 numeric equality (`3 == 3.0` and `-0 == 0` are `true`).
  - `string`: identical sequence of code points (no Unicode normalization).
  - `list`: same length and `a[i] == b[i]` for every index.
  - `map`: same set of keys and `a[k] == b[k]` for every key, regardless of key
    order.
- **`<`, `<=`, `>`, `>=`:** defined only when both operands are `number`s
  (IEEE-754 numeric order, with `-0` equal to `0`) or both are `string`s
  (lexicographical order by Unicode code point, equivalently UTF-8 byte order).
  Any other operand types raise a `type-error` at the operator.
- **`contains`:** for `a contains b`:
  - `a` is a `string`: if `b` is a `string`, `true` when `b` is a contiguous
    substring of `a` (`""` is a substring of every string), else `false`; if `b`
    is `nil`, `false`; any other `b` raises `type-error` at `contains`.
  - `a` is a `list`: `true` when any item `x` in `a` satisfies `x == b`, else
    `false`.
  - `a` is a `map`: if `b` is a `string`, `true` when `b` is a key in `a`, else
    `false`; if `b` is `nil`, `false`; any other `b` raises `type-error` at
    `contains`.
  - `a` is `nil`: `false`.
  - `a` is `bool` or `number`: raises `type-error` at `contains`.

#### Logical operators (`not`, `and`, `or`)

Logical operators test truthiness (§4.4) and always return a `bool`:

- `not x`: `true` if `x` is falsy, `false` if `x` is truthy.
- `a and b`: evaluates `a`; if `a` is falsy, returns `false` without evaluating
  `b`; otherwise evaluates `b` and returns `true` if `b` is truthy, else `false`.
- `a or b`: evaluates `a`; if `a` is truthy, returns `true` without evaluating
  `b`; otherwise evaluates `b` and returns `true` if `b` is truthy, else `false`.

Compile errors in a skipped right-hand operand are still reported at compile
time.

#### Filters

Filters chain from left to right: `x | f | g` is `(x | f) | g`.

- Naming a filter that isn't defined in §5.5 or enabled in §10 is an `unknown-filter` error.
- Passing fewer or more arguments than the filter accepts is a `wrong-arity`
  error.
- Both are checked only once all arguments have been parsed, so a `syntax-error` in
  an argument is reported instead.
- To evaluate `input | name: arg1, arg2`, evaluate `input`, then evaluate each
  argument from left to right, then apply the filter.

### 5.5 Core filters

#### Common rules

- **No type coercion:** every filter checks the types of its input and arguments
  and raises `type-error` at the filter name on any mismatch (including when a
  safe integer—a `number` with zero fractional part within `±(2^53 - 1)`—is
  required and a fractional or unsafe number is given). An argument with the value
  `nil` isn't left out: `items | join: nil` is a `type-error`. All types, including
  those of list items, are checked before any `value-error` is raised.
- **`nil` propagation:** for every filter except `default` and `json`, when the
  input value is `nil`, the filter returns `nil` immediately after its arguments
  have been evaluated, without checking argument types or values.
- **Finite numbers:** any arithmetic filter (`divided_by`, `minus`, `modulo`,
  `plus`, `round`, `sum`, `times`) whose result isn't a finite IEEE-754 double
  (such as division or modulo by `0`, or overflow to `±Infinity`) raises
  `value-error` at the filter name.
- **ASCII whitespace:** in `lstrip`, `rstrip`, `strip` and `truncatewords`,
  whitespace means the six ASCII characters U+0009 (TAB), U+000A (LF), U+000B
  (VT), U+000C (FF), U+000D (CR) and U+0020 (SPACE), and no others (such as
  U+00A0 or U+FEFF).
- **Unicode case mapping:** `downcase`, `upcase` and `capitalize` use the
  default, locale-independent full case mapping of Unicode 17.0 (Unicode Standard
  §3.13), and no other version. This includes unconditional multi-character
  mappings such as `ß` → `SS` and `İ` → `i` + U+0307.
- **Final sigma:** in `downcase`, `Σ` becomes `ς` when both of these hold, and `σ`
  otherwise. "Next to" skips every code point with the property `Case_Ignorable`,
  even if it is also `Cased`:
  - the code point next to it on the left exists and is `Cased`
  - the code point next to it on the right doesn't exist or isn't `Cased`

#### Filter definitions

| Filter | Arguments | Behavior |
|---|---|---|
| `abs` | none (0) | Input: `number`. Returns `\|input\|` (`-0` becomes `0`). |
| `append` | `suffix` (1) | Input, `suffix`: `string`. Returns `input` followed by `suffix`. |
| `capitalize` | none (0) | Input: `string`. If empty, returns `""`; otherwise returns `upcase` of the first code point followed by `downcase` of the remaining code points, treated as a string of their own. |
| `ceil` | none (0) | Input: `number`. Returns the smallest integer `>= input`. |
| `compact` | none (0) | Input: `list`. Returns a new list with all `nil` items removed, keeping the order of other items. |
| `concat` | `other` (1) | Input, `other`: `list`. Returns a new list with the items of `input` followed by the items of `other`. |
| `date` | `format` (1) | Input, `format`: `string`. Parses an ISO-8601 date/time and formats it (see `date` below). |
| `default` | `fallback` (1) | Input, `fallback`: any. If input is `nil`, returns `fallback`; otherwise returns input unchanged (does not replace `false`, `0`, `""`, `[]` or `{}`). |
| `divided_by` | `divisor` (1) | Input, `divisor`: `number`. Returns `input / divisor` (`value-error` if `divisor == 0` or non-finite). |
| `downcase` | none (0) | Input: `string`. Returns the Unicode full lowercase form of `input`. |
| `first` | none (0) | Input: `list`. Returns the first item, or `nil` when the list is empty. |
| `floor` | none (0) | Input: `number`. Returns the largest integer `<= input`. |
| `join` | `[sep]` (0 or 1) | Input: `list`; `sep`: `string` (default `" "`). Formats each item as in §4.5 without HTML escaping (`string` as-is, `number` via `Number::toString`, `bool` as `"true"`/`"false"`, `nil` as `""`; a `list` or `map` item raises `type-error`) and joins them with `sep`. |
| `json` | none (0) | Input: any (including `nil`). Serializes `input` to a JSON string (§7.1). |
| `last` | none (0) | Input: `list`. Returns the last item, or `nil` when the list is empty. |
| `lstrip` | none (0) | Input: `string`. Removes leading ASCII whitespace. |
| `map` | `key` (1) | Input: `list` of `map`s; `key`: `string` (any non-`map` item raises `type-error`). Returns a list of `item[key]` for each item (`nil` when `key` isn't in `item`; built-in properties aren't used). |
| `minus` | `n` (1) | Input, `n`: `number`. Returns `input - n`. |
| `modulo` | `divisor` (1) | Input, `divisor`: `number`. Returns the exact remainder of truncated division, whose sign follows `input`, as computed by C `fmod` and ECMAScript `%`. Evaluating `input - trunc(input / divisor) * divisor` in floating point isn't equivalent. `value-error` if `divisor == 0`. |
| `plus` | `n` (1) | Input, `n`: `number`. Returns `input + n`. |
| `prepend` | `prefix` (1) | Input, `prefix`: `string`. Returns `prefix` followed by `input`. |
| `remove` | `old` (1) | Input, `old`: `string`. Removes every non-overlapping occurrence of `old` (when `old` is `""`, returns `input` unchanged). |
| `replace` | `old, new` (2) | Input, `old`, `new`: `string`. Replaces every non-overlapping occurrence of `old` in `input` with `new`; when `old` is `""`, inserts `new` before each code point and at the end. |
| `reverse` | none (0) | Input: `list`. Returns a new list with items in reverse order. |
| `round` | `[precision]` (0 or 1) | Input: `number`; `precision`: safe integer (default `0`; `type-error` if not a safe integer, `value-error` if outside `-100..100`). Rounds the exact mathematical value of the IEEE-754 double `input` to the nearest multiple of `10^(-precision)` (ties away from zero), then converts to the nearest double (ties to even). |
| `rstrip` | none (0) | Input: `string`. Removes trailing ASCII whitespace. |
| `size` | none (0) | Input: `string`, `list` or `map`. Returns the number of code points, items or keys (ignoring any map key named `size`). |
| `slice` | `offset [, length]` (1 or 2) | Input: `string` (code points) or `list` (items); `offset`, `length` (default `1`): safe integers. Let `n` be input length and `start = offset < 0 ? n + offset : offset`. If `start < 0`, `start >= n` or `length <= 0`, returns `""` or `[]`; else returns `[start, min(n, start + length))`. |
| `sort` | `[key]` (0 or 1) | Input: `list` (every item must be a `map` when `key` is given); `key`: `string`. Stable ascending sort by `item` (0 args) or `item[key]` (`nil` if absent, 1 arg). All non-`nil` sort keys must be `number`s (numeric order) or all `string`s (code-point order), else `type-error`. `nil` sort keys sort last. |
| `split` | `sep` (1) | Input, `sep`: `string`. When `sep` is `""`, returns a list of single-code-point strings (`""` gives `[]`). Otherwise splits at each non-overlapping occurrence of `sep`, keeping empty segments (`k` occurrences give `k + 1` strings, so `"" \| split: ","` gives `[""]`). |
| `strip` | none (0) | Input: `string`. Removes leading and trailing ASCII whitespace. |
| `sum` | `[key]` (0 or 1) | Input: `list`; `key`: `string`. Adds numbers from left to right starting at `0`: with 0 args, every item must be a `number`; with 1 arg, every item must be a `map` whose `item[key]` is a present `number` (missing, `nil` or non-number raises `type-error`). An empty list returns `0`. |
| `times` | `n` (1) | Input, `n`: `number`. Returns `input * n`. |
| `to_string` | none (0) | Input: `string`, `number` or `bool` (`list` or `map` raises `type-error`). Formats `input` as in §4.5 without HTML escaping (`string` unchanged, `number` via `Number::toString`, `bool` as `"true"` or `"false"`). |
| `truncate` | `length [, ellipsis]` (1 or 2) | Input: `string`; `length`: safe integer; `ellipsis`: `string` (default `"..."`). If `input`'s code-point length `<= length`, returns `input`; else returns the first `max(0, length - ellipsis.size)` code points of `input` followed by `ellipsis`. |
| `truncatewords` | `words [, ellipsis]` (1 or 2) | Input: `string`; `words`: safe integer; `ellipsis`: `string` (default `"..."`). Splits `input` into words separated by runs of ASCII whitespace (ignoring leading and trailing whitespace). If word count `<= max(0, words)`, returns `input` unchanged; else joins the first `max(0, words)` words with `" "` and appends `ellipsis`. |
| `uniq` | none (0) | Input: `list`. Keeps the first occurrence of each distinct item under `==` (§5.4), in original order. |
| `upcase` | none (0) | Input: `string`. Returns the Unicode full uppercase form of `input`. |
| `url_encode` | none (0) | Input: `string`. Encodes UTF-8 bytes using uppercase `%XX`, leaving only RFC 3986 unreserved characters (`A–Z`, `a–z`, `0–9`, `-`, `_`, `.`, `~`) unescaped (space becomes `%20`). |
| `where` | `key [, value]` (1 or 2) | Input: `list` of `map`s; `key`: `string` (any non-`map` item raises `type-error`); `value`: any. Let `v` be `item[key]` (`nil` if absent). Keeps items in order where `v` is truthy (§4.4, 1 arg) or `v == value` (§5.4, 2 args). |

#### `date` input and format directives

`date` accepts proleptic Gregorian calendar dates in either of two forms (any
other input string, including `"now"` or an invalid calendar date such as
`"2026-02-29"`, raises `value-error`):

1. **Date only:** `YYYY-MM-DD` (4-digit year `0000`..`9999`, month `01`..`12`,
   valid day `01`..`31`), treated as `00:00:00` with offset `+00:00`.
2. **Date and time:** `YYYY-MM-DD` followed by `T`, `t` or a single space `' '`,
   then `HH:MM:SS` (`HH` `00`..`23`, `MM` `00`..`59`, `SS` `00`..`59`), an
   optional fraction `.` followed by `1` to `9` digits, and an optional offset
   (`Z`, `z`, `+HH:MM` or `-HH:MM` with `HH` `00`..`23` and `MM` `00`..`59`;
   omitted offset and `-00:00` have offset `+00:00`).

Formatting uses the wall-clock fields and numeric offset directly as written in
the input string, with **no time zone conversion** and English month/weekday
names only:

| Directive | Output |
|---|---|
| `%%` | Literal `%` |
| `%Y` | 4-digit year, zero-padded (`0000`..`9999`) |
| `%y` | 2-digit year (`00`..`99`) |
| `%m` | Month, zero-padded (`01`..`12`) |
| `%-m` | Month, unpadded (`1`..`12`) |
| `%B` | Full month name (`January`..`December`) |
| `%b` | Abbreviated month name (`Jan`..`Dec`) |
| `%d` | Day of month, zero-padded (`01`..`31`) |
| `%-d` | Day of month, unpadded (`1`..`31`) |
| `%e` | Day of month, space-padded (` 1`..`31`) |
| `%A` | Full weekday name (`Sunday`..`Saturday`) |
| `%a` | Abbreviated weekday name (`Sun`..`Sat`) |
| `%w` | Weekday number (`0` = Sunday .. `6` = Saturday) |
| `%u` | ISO weekday number (`1` = Monday .. `7` = Sunday) |
| `%j` | Day of year, zero-padded (`001`..`366`) |
| `%H` | Hour (24-hour), zero-padded (`00`..`23`) |
| `%-H` | Hour (24-hour), unpadded (`0`..`23`) |
| `%I` | Hour (12-hour), zero-padded (`01`..`12`; `0` and `12` format as `12`) |
| `%-I` | Hour (12-hour), unpadded (`1`..`12`) |
| `%M` | Minute, zero-padded (`00`..`59`) |
| `%S` | Second, zero-padded (`00`..`59`) |
| `%p` | `AM` (`00:00`..`11:59`) or `PM` (`12:00`..`23:59`) |
| `%P` | `am` or `pm` |
| `%z` | Offset as `±HHMM` (`+0000` when offset is zero) |
| `%:z` | Offset as `±HH:MM` (`+00:00` when offset is zero) |
| `%F` | Equivalent to `%Y-%m-%d` |
| `%T` | Equivalent to `%H:%M:%S` |
| `%R` | Equivalent to `%H:%M` |

Any other `%` sequence (including a trailing `%` at the end of `format`) raises
`value-error` at `date`.

#### Host filters

The three host-supplied filters `url`, `asset` and `t` are specified in §10.
Without being enabled at compile time, calling them raises `unknown-filter`.

### 5.6 Blocks

A **block** is markup with declared inputs. It can be rendered by name, and there
are three kinds:

| Kind | Made with | Is output where it is written |
|---|---|---|
| File | The file itself, with `@props` | |
| Fragment | `data-zt-fragment` | yes |
| Snippet | `data-zt-snippet` | no |

```html
<!-- @props posts, current -->
<ul>
  <li data-zt-for="post in posts"
      data-zt-fragment="post-row, post, active: post.id == current">
    {{ post.title }} <b data-zt-if="active">(open)</b>
  </li>
</ul>
```

A server can render this page, or only `post-row` with one `post` and `active`.

#### Isolation

**A block sees its inputs, `$app` and what is declared inside it, and nothing
else.** Variables around a fragment or snippet, in the file that renders a block,
or from a loop (`forloop` too) aren't declared in it.

On the element of a fragment or snippet, this applies to its content and to all
of its attributes, also those before the directive. The exceptions are
`data-zt-for`, `data-zt-if`, `data-zt-elsif`, `data-zt-unless` and
`data-zt-fragment`: they are outside the block, and see what the element would see
without the fragment.

If the directive's value has a `syntax-error` or a repeated name, the inputs
before it still count as declared. If the element has several of these directives,
the first one decides. Both only matter for which error is the earliest (§3).

#### `data-zt-fragment` and `data-zt-snippet`

```ebnf
block_name = ( "A".."Z" | "a".."z" | "_" ) { "A".."Z" | "a".."z" | "0".."9" | "_" | "-" } ;
fragment   = block_name { "," argument } ;
snippet    = block_name { "," declaration } ;
argument   = identifier [ ":" no_pipe_expr ] ;
```

- **Fragment:** each `argument` declares an input, and gives the value it has when
  the fragment is output where it is written. The value is used only there, and
  isn't a default. A name alone stands for the variable with that name: `post` is
  short for `post: post`.
- **Snippet:** each `declaration` (§5.3) declares an input, with a default if it
  has a value. Defaults work as in `@props`.
- Block names are case-sensitive and belong to the whole file, wherever the block
  is written. A block can be rendered before the place where it is written. Two
  blocks in a file with the same name are a `duplicate-declaration` error.
- **Output:** rendering the block outputs its element once, with the whitespace
  that the element's unit has where it is written (§5.2). Conditions and loops on
  the element itself aren't part of the block. A snippet's unit is removed from
  the place where it is written.

#### `data-zt-render`

```ebnf
render = ( block_name | string ) { "," argument } ;
```

`data-zt-render` puts the output of a block where `data-zt-html` would put its
string (§5.2): between the tags of an ordinary element, or in place of a
`<template>`. The output isn't escaped again.

| Target | Renders |
|---|---|
| `post-row` | The fragment or snippet with that name in the same file |
| `'ui/table'` | The file with that path |
| `'ui/table#row'` | The fragment or snippet `row` in that file |

- **A path** is one or more names separated by `/`. A name has one or more of
  `[A-Za-z0-9_.-]`, and doesn't start with `.`. Any other string is a
  `syntax-error` at its opening quote. The target is never an expression.
- **The host decides which file a path stands for.** Paths always start at the
  same place, and not at the file they are written in. In a conformance test, the
  path `ui/table` is the file `ui/table.html` in the folder of the case, so the
  template itself is `template`.
- **Inputs:** every input without a default must be passed (`missing-input`), and
  only declared ones can be (`unknown-input`). The values are evaluated from left
  to right where `data-zt-render` is written, before any defaults of the block.
- **Content** inside the element is supplied to the slots of the block, as described
  below.
- **Depth:** blocks may render themselves and each other. At most 100
  `data-zt-render` and `@layout` can be running inside each other. While a slot is
  rendered, the one that fills it is still running. One more is a `limit-exceeded`
  error at its target, before its inputs are evaluated. A fragment that is output
  where it is written doesn't count.
- **A file must not run into what follows it.** If a file has an `@layout` or a
  `data-zt-push`, or is
  rendered as a whole by any `data-zt-render` or `@layout`, an ordinary comment in
  it that is never closed (§6.1) is a `syntax-error` at its `<!--`, and a `<` in
  text as its last character is a `syntax-error` at that `<`.

#### Slots (`data-zt-slot` and `data-zt-fill`)

```ebnf
slot = block_name { "," argument } ;
fill = block_name { "," identifier } ;
```

A slot is a place in a block for markup from its caller, and can hand data back:

```html
<!-- ui/table.html -->
<!-- @props rows -->
<table>
  <tr data-zt-for="row in rows"><template data-zt-slot="row, item: row"></template></tr>
</table>

<!-- the caller -->
<template data-zt-render="'ui/table', rows: users">
  <template data-zt-fill="row, item"><td>{{ item.name }}</td></template>
</template>
```

**In the block, `data-zt-slot`** has a name and the values that it passes, each an
`argument` as in `data-zt-fragment`. Without `=` and a value (§5.2) it is the
**unnamed slot**.

- A slot belongs to the innermost fragment or snippet around it (or on its element),
  or else to the file. Only the caller of that block can fill it. A block may have
  several slots with the same name.
- If the slot is filled, the fill's output replaces the element's content, in the
  same place as the string of `data-zt-html` (§5.2). The slot's values are evaluated
  first, from left to right.
- Otherwise the element's own content is rendered as usual, as a fallback, and the
  values aren't evaluated. Slots are never filled when a host renders the block, or
  when a fragment is output where it is written.

**In the caller, `data-zt-fill`** supplies its element for the slot with that name,
and declares the inputs that it uses from the slot.

- The innermost directive element around it must be the one with `data-zt-render`.
  If there is none around it, the file must have an `@layout`, and the fill is for
  the layout. Anywhere else it is an `invalid-directive` error at the directive.
- It outputs the element once for each time the slot is rendered, with the
  whitespace of its unit, as a snippet does. Its unit is removed from the place where
  it is written.
- Two fills for the same slot in one `data-zt-render` or `@layout` are a
  `duplicate-declaration` error at the later name.
- The block must have a slot with that name (`unknown-slot`), and every slot with
  that name must pass each input that the fill declares (`unknown-input`). A slot
  can pass more than a fill declares.

**The unnamed slot** gets the rest: what is between the tags of the `data-zt-render`
element, or after the `@layout`, without the units of the fills. The two tags are
treated as for `data-zt-html`: on `<template>`, their units aren't part of it.

- It counts as empty if there is nothing in it but whitespace (§6), statement
  comments, snippets and fills. A `data-zt-push` (§5.7) is content. The slot then renders its fallback, and nothing in
  the content is evaluated.
- If it isn't empty, the block must have an unnamed slot. If not, that is an
  `unknown-slot` error at the target.
- A `<` in text directly before the end tag of a `data-zt-render` element is a
  `syntax-error` at the `<` of that end tag, because the content moves to another
  place.

**Fills and content see the place where they are written**, not the block that they
are rendered in: the variables around the `data-zt-render` element, including its
loop, and for a layout the inputs of the file and each `@assign` before the
`@layout`. A slot inside them belongs to the block they are written in, so a block
can pass on its own slots.

- A fill also sees its inputs, in its content and in all attributes of its start tag
  (including inputs before a `syntax-error` or repeated name; if the tag also has
  `data-zt-fragment` or `data-zt-snippet`, the first of those directives decides the
  tag's scope). They hide other variables with the same name. Conditions and loops on
  the same tag are an error (§5.2). They don't see these inputs, and a loop variable
  from there isn't declared in the fill. A fill in a place where it isn't allowed sees
  its inputs and the variables around its element. This only matters for which error is
  the earliest (§3).
- An `@assign` in the content is visible in the rest of the content (§5.3), but not
  in fills.

#### The order of compile errors

Compiling a template includes every file it renders, directly or through other
files, also in branches that are never taken. The files are ordered: first the
template, then the files named by its `data-zt-render`s and `@layout` from left to
right, then
those named by the first of these files, and so on. Each file counts once.

1. Each file in this order is checked by itself. The first file with an error
   decides the reported error. Files that don't exist are skipped here.
2. If there was none, these checks follow for each file in the same order:
   `unknown-block`, `missing-input`, `unknown-input`, `unknown-slot`, and the two
   errors for a file that runs into what follows it.

In both steps, the earliest error in a file is the one that counts (§3), and at
the same position the earlier code in the list above.

#### Rendering a block from the host

A host can render a file, or one fragment or snippet of it, with a map of values.
For the inputs of a fragment or snippet, the same rules hold as for the inputs of
a file (§4.3, §5.3): one that isn't supplied and has no default is missing, and
other keys are ignored. Nothing outside the block is evaluated, but errors anywhere
in its file are still reported when it is compiled.

In a conformance test, `"block": "post-row"` in `meta.json` renders that block of
`template.html` with the values in `data.json`.

### 5.7 Stacks and once

A component often needs something elsewhere in the page, such as a script in the
`<head>`, and only once:

```html
<!-- layouts/app.html -->
<head>
  <template data-zt-stack="scripts"></template>
</head>

<!-- ui/date-picker.html -->
<template data-zt-push="scripts" data-zt-once="date-picker">
  <script src="/date-picker.js"></script>
</template>
<input class="date">
```

The names of stacks and the keys of `data-zt-once` are a `block_name` (§5.6), are
case-sensitive, and are shared by all files. A name that is used nowhere else isn't an
error.

#### `data-zt-once`

- The first time that an element with a key is rendered, the key is marked as used, and
  then the element is rendered as usual. Any later element with that key, also in
  another file, has its unit removed, and nothing else on it or in it is evaluated.
- It comes after the loop and the condition on the same element (§5.2). If a condition is
  false, the key isn't used. If an element is skipped because of its key, its branch was
  still taken, so a following `data-zt-elsif` or `data-zt-else` isn't rendered.
- "Once" is once for each time that the host renders a template or a block. A response
  with only a part of the page doesn't know what the page already has.

#### `data-zt-push`

- When it is reached, its content is rendered with the variables of that place, and
  added to the end of the stack instead of to the output. What is added is what the
  `<template>` would output there with only `data-zt-if="true"`, which includes its unit
  (§5.2). At the place itself, the unit is removed.
- It is added when its content is complete. So a push inside another one is added first,
  and isn't part of the outer one.
- Pushes are added in the order in which they are rendered. A layout is rendered before
  the content of its slots, and a fill is rendered where its slot is, once for each time.

#### `data-zt-stack`

- Between its tags, only whitespace (§6) is allowed. Any other character is a
  `syntax-error` at that character, also if the end tag is missing. A mistake in the
  end tag is reported as for `data-zt-html` (§5.2).
- The first `data-zt-stack` with a name that is rendered outputs everything that is
  pushed to that name in the whole render, also after it. This replaces its unit. If
  nothing is pushed, its unit is removed.
- Any later one with the same name outputs nothing, and its unit is removed.
- One that is reached while a `data-zt-push` is being rendered is an `invalid-directive`
  error at the directive. This is a render error, because the two can be in different
  files.

#### Where they are allowed

Markup that moves to another place must mean the same there, so `data-zt-push` and
`data-zt-stack` can't be used inside `noscript`, `svg` and `math` (§6.2).

#### Stacks that aren't in the output

If something is pushed to a stack that isn't rendered, the host gets it next to the
output, with the name of the stack. An engine must not drop it silently. This happens when
the host renders a single block, or when a name is misspelled. The stacks are in the
order in which they first got content that isn't empty, and a stack with only empty
content is left out. If there is an error, the host gets no stacks and no output.

In a conformance test, `expected-stacks.json` has these stacks as an object, with their
content by name. Without that file, there must be none.

## 6. HTML

A template is split into HTML tokens first. Expressions are read afterwards, and
only inside the tokens where §6.3 allows them. Everything that ztml doesn't
remove or replace is output byte for byte, including the case of names, quotes
and whitespace.

In this section, whitespace means TAB, LF, FF, CR and SPACE, "letter" means
`[A-Za-z]`, and element and attribute names are compared without regard to ASCII
case.

A file must be valid UTF-8. If it isn't, that is a `syntax-error` at the first byte that
isn't part of a valid character, and no other error in that file is reported, also if it
comes before.

A byte order mark (U+FEFF) as the first character of a file isn't part of the template. It
isn't output, and columns are counted without it. Anywhere else, U+FEFF is an ordinary
character.

### 6.1 Tokens

`<` starts markup when the next character is a letter, `/`, `!` or `?`. Any other
`<` is text. **Text** runs until the next markup or the end of the file.

This also applies inside `{{ }}`: `{{ a < b }}` is an expression, but in
`{{ a <b }}` the text ends at `<b`, so the interpolation is unclosed. Write a
space after `<`, or `&lt;` (§6.4).

| Markup | Starts with | Ends |
|---|---|---|
| Comment | `<!--` | At the first `-->` or `--!>` after it. `<!-->` and `<!--->` are complete comments. If the file ends first, an ordinary comment runs to the end of the file, and a statement comment is unclosed (§5.3). |
| Declaration, such as `<!doctype html>` | `<!` or `<?`, unless it is a comment | At the first `>` |
| End tag | `</` and a letter | At its `>` (§6.2) |
| Start tag | `<` and a letter | At its `>` (§6.2) |

- Comments and declarations are output unchanged, except for statement comments
  (§5.3). `{{ }}` inside them isn't evaluated.
- These are a `syntax-error` at the `<`: a declaration without a `>`, a
  `<![CDATA[` (in upper case only, as in HTML), and `</` followed by anything but a letter.

### 6.2 Tags

A tag name runs until whitespace, `/` or `>`.

**End tags** have only whitespace between the name and the `>`. Anything else is
a `syntax-error` at that character.

**Start tags** have any number of attributes after the name. Whitespace and `/`
between attributes are skipped. An attribute is a name, optionally followed by
`=` and a value, with optional whitespace around the `=`:

- A name runs until whitespace, `/`, `>` or `=`. It can't be empty or contain
  `"`, `'` or `<`.
- A value starting with `"` or `'` runs until the next one of the same character,
  even inside `{{ }}`. Use the other kind of quote in the expression:
  `title="{{ user['name'] }}"`.
- Any other value is unquoted. It runs until whitespace or `>`, and can't be
  empty.

A character that breaks one of these rules is a `syntax-error` at that character.
If the file ends inside a tag or a quoted value, it is a `syntax-error` at the
`<` of the tag. Only the first problem that is reached in a tag, from left to
right, counts. The expressions in the attribute values before it are still
checked, and the error with the earliest position is reported (§3).

An attribute whose name starts with `data-zt-` is a directive (§5.2). A name that
§5.2 doesn't define is an `unknown-directive` error.

Start and end tags only have to match in directive elements, `noscript`, `svg` and `math`
(§5.2).

#### Elements with special content

| Kind | Elements | Content |
|---|---|---|
| Raw text | `iframe`, `noembed`, `noframes`, `script`, `style`, `xmp` | Output unchanged, except with the directives of §7.2. `<!--` inside it is a `syntax-error` at the `<`. |
| Text only | `textarea`, `title` | Text, which may contain `{{ }}`. Markup inside it is a `syntax-error` at the `<`. Write `&lt;` instead. |

A start tag of these elements, or of `noscript`, with `/` directly before `>` (outside an
attribute value) is a `syntax-error` at that `/`. Otherwise, for these elements, if the start tag has no
syntax error, its content ends at the first `</` that is followed by the
element's name and then whitespace, `/` or `>`; without one, it is a
`syntax-error` at the `<` of the start tag.

#### Content that browsers read differently

In three places, a browser doesn't split the page into tags as this section does. Markup
that looks like text here could then run there, so it is an error. These rules look only
at the file itself and its open elements (§5.2).

- **In `<noscript>`:** with JavaScript on, its content is raw text until the first
  `</noscript`. So inside an open `noscript` element, `</noscript` followed by whitespace,
  `/` or `>` is a `syntax-error` at its `<` if it stands in the
  content of a special element, or in a comment or declaration. Letter case doesn't
  matter. In an attribute value there, any `<` outside `{{ }}` is a `syntax-error`,
  because a printed value could complete the end tag: `title="</{{ x }}"`. Write `&lt;`.
  None of this applies to statement comments, or to the values of directives. What `data-zt-html` outputs isn't
  checked here either: its value has to be trusted.
- **In `<svg>` and `<math>`:** the raw text elements above aren't special in SVG and
  MathML. So anywhere inside an open `svg` or `math` element, also in a `foreignObject`, a
  `<` followed by a letter, `/`, `!` or `?` in the content of such an element is a
  `syntax-error` at that `<`.
- **In `<frameset>`:** browsers ignore most tags in this obsolete element, so a `<style>`
  isn't special there either. Every `<frameset>` start tag is a `syntax-error` at its `<`.

ztml and browsers also have to agree on where a `noscript`, `svg` or `math` ends. That is
why their tags must match, and why `/>` doesn't close what browsers read as HTML (§5.2). A
browser ignores the `</span>` in `<span><div><svg></span>`, for example, and is still in
the SVG after it.

Markup from another place isn't checked for the place where it is output. So
`data-zt-render`, `data-zt-slot`, `data-zt-push` and `data-zt-stack` are an
`invalid-directive` error on or anywhere inside an open `noscript`, `svg` or `math`
element, also in a `foreignObject`. To reuse an icon, put its whole `<svg>` in the file or
snippet.

```html
<noscript><style>a::after { content: "</noscript><script>" }</style></noscript>
<svg><style>a::after { content: "<img src=x onerror=run()>" }</style></svg>
```

### 6.3 Where `{{ }}` is allowed

- in text, including the content of text-only elements
- in quoted attribute values, except directives (§5.2) and those that §8 excludes

In these places, `{{` is an `invalid-interpolation` error:

- in a tag, anywhere outside a quoted attribute value: in names, between
  attributes and in unquoted values
- in a directive attribute value, outside a string literal (§5.2)
- in raw text
- in text, directly after a `<`, because the value could turn it into a tag. This
  includes the content of text-only elements.

The same goes for the places that §8 excludes. What follows such a `{{` doesn't
matter: it is this error even if the interpolation is unclosed or has a mistake in it,
or if the place would be a `syntax-error` for any other character, as in `</p {{ x }}>`.

`{{` always means an interpolation in the places where it is allowed. To output a
literal `{{`, write `&#123;&#123;`.

### 6.4 Character references in expressions

Inside `{{ }}` and `data-zt-*` attribute values (§5.2), these character
references stand for their character everywhere, including as operators, quotes
and (in `{{ }}`) the closing `}}`:

- `&lt;`, `&gt;`, `&amp;`, `&quot;` and `&apos;`, in lower case
- `&#n;` with decimal digits, and `&#xn;` or `&#Xn;` with hexadecimal digits,
  unless `n` is `0`, `0x80`..`0x9F`, a surrogate or above `0x10FFFF`

So `{{ a &lt; b }}` and `data-zt-if="a &lt; b"` compare, and
`title="{{ x | default: &quot;none&quot; }}"` has a string argument. References
are decoded once: `&amp;lt;` is the text `&lt;`.

Any other `&name;` (a letter, then letters or digits), and a number excluded
above, is unsupported. In a string it is a `syntax-error` at the opening quote, and
anywhere else in an expression it is a `syntax-error` at its `&`.
For example, write `&#160;` for `&nbsp;`. Any other `&` is an ordinary character,
so `"Tom & Jerry"` and `"?a=1&b=2"` work.

Error positions refer to the template as written. A decoded character has the
position of its `&`.

References outside `{{ }}` and `data-zt-*` attribute values are output
unchanged. References in statement comments aren't decoded, because HTML doesn't
decode them there either.

## 7. Server data for JavaScript

### 7.1 JSON serialization

The `json` filter (§5.5) and JSON scripts (§7.2) serialize any ztml value
(§4.1) to a compact UTF-8 JSON string with no extra whitespace:

| Value | JSON output |
|---|---|
| `nil` | `null` |
| `bool` | `true` or `false` |
| `number` | The result of ECMAScript `Number::toString` with radix 10 (§4.5) |
| `string` | `"` followed by each code point encoded as UTF-8, with the escapes below, followed by `"` |
| `list` | `[` followed by each item serialized in order and separated by `,`, followed by `]` |
| `map` | `{` followed by each entry in map insertion order (§4.1) as `<key>:<value>` and separated by `,`, followed by `}` |

Inside a JSON string, these code points are escaped and every other code point
is written unchanged as UTF-8:

| Code point | Escape |
|---|---|
| `"` (`U+0022`) | `\"` |
| `\` (`U+005C`) | `\\` |
| Backspace (`U+0008`) | `\b` |
| Tab (`U+0009`) | `\t` |
| Line feed (`U+000A`) | `\n` |
| Form feed (`U+000C`) | `\f` |
| Carriage return (`U+000D`) | `\r` |
| Any other control character (`U+0000`..`U+001F`) | `\u00xx` with lowercase hexadecimal digits |
| `&` (`U+0026`) | `\u0026` |
| `<` (`U+003C`) | `\u003c` |
| `>` (`U+003E`) | `\u003e` |
| Line separator (`U+2028`) | `\u2028` |
| Paragraph separator (`U+2029`) | `\u2029` |

Escaping `<`, `>`, `&`, `U+2028` and `U+2029` makes every serialized value a
valid JavaScript literal and prevents `</script>` or `<!--` from appearing in
the output. One key is special in JavaScript: in code, `{"__proto__": …}` sets the
prototype of that object instead of a property. `JSON.parse` doesn't do this.

When `| json` is printed by `{{ }}` or bound by `data-zt-bind:<name>`,
the resulting JSON string is then HTML-escaped as usual (§8.1), turning its `"`
and `'` characters into `&#34;` and `&#39;`.

### 7.2 JSON scripts

A `<script>` with one of the types below holds data that the browser doesn't run as
JavaScript. Two directives put values in it:

```html
<script id="users" type="application/json" data-zt-json="users"></script>

<script type="application/json" data-zt-json-merge="{ chart: { series: series } }">
  {
    "chart": { "type": "area", "height": 300 }
  }
</script>
```

- `data-zt-json` outputs the value as the content.
- `data-zt-json-merge` outputs the JSON that is written in the script (the **body**),
  with the changes in the value.

Both write JSON as in §7.1. It isn't HTML-escaped, because it never contains `<` or
`&`. It replaces everything between the start tag and the end tag, including
whitespace.

#### Where they are allowed

The element must be a `<script>` with exactly one `type` attribute. Its value must be
one of these, compared without regard to ASCII case and before decoding character
references:

- `application/json`
- `application/ld+json`
- `importmap`
- `speculationrules`

Otherwise it is an `invalid-directive` error at the directive. The `type` can stand
before or after it. If the start tag has a syntax error (§6.2), only the attributes
that were read before that error count.

An import map chooses which scripts the browser loads, and speculation rules choose
which pages it loads in advance. ztml doesn't check the URLs in either, so untrusted
data must never be passed to them.

#### `data-zt-json`

- Any value is allowed, and `nil` is output as `null`.
- The body must be empty or whitespace (§6). Any other character is a `syntax-error`
  at that character, except `{{`, which is an `invalid-interpolation` error as in all
  raw text (§6.3).

#### `data-zt-json-merge`

**The value** must be a map or `nil`. Any other type is a `type-error` at the first
character of the expression. The changes in it are applied to the body as in a JSON
Merge Patch (RFC 7396). To apply a map of changes to a map:

- A key whose change is `nil` is removed, if it is there.
- If the change is a map, it is applied to the value of that key in the same way. If
  that value isn't a map or the key is new, it is applied to an empty map. So a new
  map never has a key with the value `nil`, at any depth of maps.
- Any other change replaces the value, or adds the key. Lists are replaced as a whole,
  and what is in them isn't changed.
- Keys that stay keep their position. New keys follow in the order of the changes.

If the value itself is `nil`, there are no changes. A `null` in the body stays,
unless a change removes or replaces it.

**The body** must be one JSON object (RFC 8259), with optional JSON whitespace (TAB,
LF, CR and SPACE) around it. It is read into the values of §4.1, so a repeated key
or a large number gives the result described there. It is checked at compile time:

- A run of ASCII letters, digits, `_`, `.`, `+` and `-` outside a string is one token.
  It must be a JSON number, `true`, `false` or `null`.
- A mistake is a `syntax-error` at the first character of the token that is wrong or
  doesn't fit. For a string that is never closed or has a mistake in it, such as a
  line break, an unknown escape or an unpaired surrogate, that is its opening quote.
  A number that is too large for a double is a mistake too, and so is a `{` or `[` inside
  100 others, counting the one of the body.
- If the body ends too early, or is empty, it is a `syntax-error` at the `<` of the
  end tag.
- As in all raw text, `<!--` and `{{` are errors (§6.2, §6.3), also inside a string.
  Write `\u003c!--` and `{\u007b`. A `{{` is an `invalid-interpolation` error, also if
  it is a mistake in the JSON at the same position.

## 8. Escaping

### 8.1 HTML escaping

Every value printed by `{{ }}`, every `string` or `number` attribute value bound
by `data-zt-bind:<name>` (§5.2), and every class token added by `data-zt-class`
(§5.2) is escaped, in text and attribute values alike:

| Character | Output |
|---|---|
| `&` | `&amp;` |
| `<` | `&lt;` |
| `>` | `&gt;` |
| `"` | `&#34;` |
| `'` | `&#39;` |

Every other character is output unchanged. Values are always escaped, even if
they already contain character references: `&amp;` becomes `&amp;amp;`. Only
`data-zt-html` (§5.2) writes unescaped HTML, and untrusted data must never be
passed to it.

### 8.2 Attributes that need more

HTML escaping isn't enough where the browser reads an attribute as code, a
document, a URL or styles. Names are matched without regard to ASCII case, and
the first row that matches applies:

| Attribute | On | `{{ }}` in its value | `data-zt-bind:<name>` |
|---|---|---|---|
| Any name starting with `on` | every element | Checked as JavaScript (§8.5) | `invalid-directive` |
| `srcdoc` | every element | `invalid-interpolation` | `invalid-directive` |
| `by`, `from`, `to`, `values` | `animate`, `set` | `invalid-interpolation` | `invalid-directive` |
| `action`, `formaction`, `href`, `src`, `xlink:href` | every element | Checked as a URL (§8.3) | Checked as a URL (§8.3) |
| `data` | `object` | Checked as a URL (§8.3) | Checked as a URL (§8.3) |
| `style` | every element | Checked as CSS (§8.4) | `invalid-directive` |
| Any other | every element | HTML escaping only | HTML escaping only |

A static attribute value without `{{ }}` is never checked or changed.

ztml doesn't hardcode attributes from third-party JavaScript libraries. To pass
server data to JavaScript through `data-*` attributes, serialize it with
`| json` (§7.1), such as `data-zt-bind:data-user="user | json"` (read with
`JSON.parse(el.dataset.user)`), or use a JSON `<script>` (§7.2). Don't write
unserialized data into attributes that client code evaluates as JavaScript; an
implementation may allow the host to register additional JavaScript attributes
checked under §8.5 outside the conformance suite.

### 8.3 URLs

This check stops data from choosing a dangerous scheme such as `javascript:`. It
doesn't encode anything: use `url_encode` for data that is one part of a URL.

To find the **scheme** of a value, skip all characters up to U+0020 at its start,
and every TAB, LF and CR anywhere. Then read letters, ASCII digits, `+`, `-` and
`.` until another character or the end:

- If that character is `:`, the scheme is the text before it, in lower case.
- If it is an `&` written in the template, the scheme is unclear, because a
  character reference could stand for a `:`.
- Otherwise there is no scheme.

First, at compile time, for an attribute with `{{ }}`, this is applied to the
text before the first `{{`:

- If the scheme is `javascript` or unclear, it is an `invalid-interpolation`
  error at that `{{`.
- If it has another scheme, or reaches a character that rules one out, the author
  has chosen the kind of URL. The value needs no further check, so
  `href="sms:{{ phone }}"` and `src="data:image/png;base64,{{ image }}"` work.
- If the text ends before that is decided, the value is checked when rendering.

When rendering, for an attribute with `{{ }}` (with every `{{ }}` replaced by
what it prints) or a `string` or `number` bound by `data-zt-bind:<name>`
(treated entirely as printed data, so `&` is an ordinary character), it is
applied to the whole value before HTML escaping. If the scheme is unclear, or
isn't `http`, `https`, `mailto` or `tel`, the whole attribute value is output as
`about:invalid#ztml`. This isn't an error, because one bad link in the data
shouldn't take down the page.

This only stops a scheme from running code. Some URLs load code by themselves, and any
`https:` address is enough for that. Untrusted data must never decide where these lead:

- `src` of `<script>`, and `href` or `xlink:href` of a `<script>` in SVG
- `href` of `<base>`, which moves every relative URL in the page
- `href` of `<link>`, such as for a stylesheet

Data in a path, as in `src="/js/{{ version | url_encode }}.js"`, can't lead to another
site.

### 8.4 CSS

In a `style` attribute, a printed string may contain only ASCII letters, digits,
spaces and `.`, `#`, `%`, `_` and `-`. A string with any other character is output
as `ztml-invalid`, which makes browsers ignore that declaration. Other values need
no check.

So `style="width: {{ percent }}%"` and `style="color: {{ color }}"` work, but data
can't add declarations, functions or URLs. Write those in the template:
`rgb({{ r }}, {{ g }}, {{ b }})`.

### 8.5 JavaScript

In an HTML event handler attribute (`on*`, such as `onclick` or `onsubmit`),
every `{{ expr }}` must stand for a complete JavaScript value serialized as JSON:

- **Position:** a `{{` is an `invalid-interpolation` error unless the template
  text before it leaves the browser in plain code. This is checked at each `{{`,
  before its `expr` is parsed, by reading the text from the start of the
  attribute value with character references decoded (§6.4). Each earlier
  `{{ }}` counts as a complete value. The text consists of:
  - **Strings:** from `'` or `"` to the next one of the same character. `\` skips
    the character after it.
  - **Line comments:** from `//` to a line break.
  - **Block comments:** from `/*` to `*/`.
  - **Code:** everything else.

  Line breaks are LF, CR, U+2028 and U+2029. The `{{` is an error if any of
  these comes before it:
  - a string or comment that hasn't ended
  - a line break in a string, even after a `\`
  - in code: a `` ` ``, a `/` that doesn't start a comment, `#!`, `<!--` or `-->`
  - in code: a `-` directly before the `{{`, because a negative number would turn
    it into `--`. Write a space between them.
  - in the template text before decoding character references (§6.4): an
    unsupported character reference (§6.4), `&#` that doesn't start a supported
    one, or `&quot`, `&lt`, `&gt` or `&amp` (all lower or all upper case) that
    isn't followed by `;`, a letter, a digit or `=`. Browsers decode some of
    these without the `;`.
- **`| json`:** the last filter of `expr` must be `json`, and it can't be inside
  parentheses: `{{ (x | json) }}` is an error. This is checked only once `expr`
  has been parsed without a `syntax-error` (otherwise the earliest error in
  `expr` is reported, §3); a missing `| json` is an `invalid-interpolation`
  error at the `{{`.

Telling a division from a regular expression, or finding the end of a template
literal, takes a full JavaScript parser. A mistake there would let data run as
code, so those are errors instead. They are allowed after the last `{{ }}`, and in
attributes without `{{ }}`. For anything longer, call a function that is defined
in a script: `onclick="save({{ id | json }})"`.

## 9. Plugins

A host may register **plugins** that rewrite the attributes of HTML start tags.
Without registered plugins, nothing in this section runs and templates behave
exactly as in §1–§8.

### 9.1 Registration

A plugin consists of:

- `on`: a non-empty list of trigger attribute names.
- `with`: an optional list of additional attribute names the plugin may read and
  write.
- `run(tag, attrs) -> newAttrs`: a pure function taking the tag name and an
  ordered map of attributes, and returning a new ordered map of attributes.
- `version`: a string identifying the plugin's behavior. Engines that cache
  compiled templates must require a non-empty `version` (an empty `version` is a
  host error) and include each plugin's `on`, `with` and `version` in the cache
  key so updating a plugin invalidates stale compiled templates.

All names in `on` and `with` are matched without regard to ASCII case
(normalized to ASCII lowercase). Every name must be non-empty, valid UTF-8,
contain no HTML whitespace (§6), `/`, `>`, `=`, `"`, `'` or `<`, and must not
start with `data-zt-` (matched without regard to ASCII case). Invalid plugin
registration is a host error, not a template error.

### 9.2 Scope and order

- Plugins run on HTML start tags only. They never run on directive `<template>`
  elements (which aren't output), nor inside `data-zt-html` output or HTML
  comments, and they never see the content of special elements (§6.2); the start
  tags of special elements are handled like any other start tag.
- A plugin never sees attributes outside `on ∪ with` and never sees `data-zt-*`
  directives.
- A duplicate static attribute whose ASCII-lowercase name is in any registered
  plugin's `on` list is an `invalid-directive` compile error at the first
  character of the second attribute's name.
- For duplicate static attributes in `with` (and not in `on`), only the first
  occurrence is visible to plugins; later duplicates are left alone unless a
  plugin removes the first one, in which case all later duplicates with that
  ASCII-lowercase name are removed too (with §5.2 gap stripping).
- Plugins run in registration order. A plugin `p` runs on a tag if and only if
  at least one attribute in `p.on` is currently present on the tag (after any
  earlier plugins have run).

### 9.3 Input values

In the literal text (outside `{{ }}`) of any static attribute in `watched`
(§9.5) on a start tag with relevant plugins, an unsupported character reference
(§6.4: an unsupported `&name;` or an excluded numeric reference `&#n;` /
`&#xn;`) is a `syntax-error` at its `&`, even if the plugin wouldn't run at
render time. Plain `&` or `&#` that doesn't form an unsupported reference stays
literal.

When plugin `p` runs:

- `tag` is the element name in ASCII lowercase.
- `attrs` is an ordered map (§4.1) keyed by ASCII-lowercase attribute name,
  containing only the currently present attributes in `p.on ∪ p.with`, in their
  current order on the tag:
  - A static attribute without `=` has value `true`.
  - A static attribute with a value and no `{{ }}` has a `string` value with
    character references (§6.4) decoded once.
  - A static attribute with `{{ }}` is evaluated and checked under §8.2–§8.5
    first, then decoded once under §6.4 into a plain `string`.
  - A `class` attribute produced or modified by `data-zt-class` (§5.2) is passed
    as the merged class `string` decoded once under §6.4 (omitted when there is
    no static `class` attribute and zero tokens).
  - A `data-zt-bind:<name>` attribute (§5.2):
    - `nil` or `false` omits the attribute (it isn't in `attrs` and doesn't
      trigger `on`).
    - `true` passes `true`.
    - `string` passes the string (after any §8.3 URL check if it is a URL
      attribute).
    - `number` passes the string formatted by `Number::toString` (§4.5).
    - `list` or `map` is passed directly. This is allowed only when `<name>`
      (ASCII lowercase) is in some registered plugin's `on` list; otherwise
      `data-zt-bind:<name>` raises `type-error` (§5.2). `data-zt-bind` still
      forbids §8.2 `on*`, `srcdoc`, `style`, and `animate`/`set` targets at
      compile time.

In hosts without a separate ordered-map type (such as PHP, which passes plain
arrays), an empty map or a map whose keys are `"0"`, `"1"`, `"2"`, … in order
may look like a list to a plugin, and integer-like string keys may arrive as
integers.

### 9.4 Output values, escaping and placement

The map returned by `run` may contain only keys in `p.on ∪ p.with` (matched
without regard to ASCII case) and only values of type `string`, `bool` or `nil`
— except that a plugin may return a `list` or `map` if it is equal by content
(and key order for maps) to the input value of that same attribute, so a later
plugin can receive it. Anything else is a host error.

If any attribute still holds a `list` or `map` after the last plugin runs on the
tag, it raises the `type-error` of §5.2 at the first character of its `expr`.

For each attribute in `p.on ∪ p.with`:

- Missing key, `nil`, or `false` removes the attribute from the tag.
- `true` outputs the boolean attribute `<name>` (no `=` or value). If the next
  character output in the start tag isn't HTML whitespace (§6), `/` or `>`, a
  single space (`U+0020`) is written after `<name>`, as in `data-zt-bind` (§5.2).
- `string` outputs `<name>="<escaped>"`, escaped with §8.1 HTML escaping (`&`,
  `<`, `>`, `"`, `'`). **No §8.3 URL check or §8.4 CSS check is applied to plugin
  output.** Untrusted data must never be passed to attributes handled by a
  plugin that writes into `style`, URLs or event handlers.
- **Unchanged value:** if an existing attribute is returned with the exact same
  type and value it had on input, its original attribute text is preserved
  verbatim (keeping quotes and formatting).
- **Changed existing attribute:** stays in its original position, keeping its
  original written attribute name (ASCII case preserved) and leading gap.
- **New attribute:** an attribute present in the output with a `string` or
  `true` value that wasn't already on the tag is placed at the **anchor** — the
  first currently present attribute whose ASCII-lowercase name is in `p.on` —
  in output key order, using the lowercase key name:
  - If the anchor is removed, the first new attribute takes the anchor's slot
    and leading gap; subsequent new attributes each get a single space (`U+0020`).
  - If the anchor is kept, all new attributes are inserted immediately after the
    anchor, each with a single leading space (`U+0020`).
- **Removed attribute:** attributes removed with no replacement follow §5.2's
  gap-stripping rule.

### 9.5 Compile-time vs render-time

Because plugins must be pure (the same `(tag, attrs)` always produces the same
result), engines run them once at compile time whenever possible:

1. Compute the potentially relevant plugins for a start tag in registration
   order: start `present` with all static non-directive attribute names (ASCII
   lowercase), all `data-zt-bind:<name>` targets (ASCII lowercase), and
   `"class"` if `data-zt-class` is present. For each plugin `p`, if
   `p.on ∩ present` is non-empty, mark `p` as relevant and add `p.on ∪ p.with`
   to `present`.
2. Let `watched` be the union of `p.on ∪ p.with` over all relevant plugins.
3. If no attribute in `watched` on the tag has `{{ }}`, `data-zt-bind:<name>`,
   or (for `class`) `data-zt-class`, run the relevant plugins once at compile
   time. Otherwise run them at render time after `{{ }}`, `data-zt-bind` and
   `data-zt-class` have been evaluated (§5.2).

### 9.6 Conformance test plugins

To test plugin behavior across engines without depending on any specific host
library, conformance cases opt in via `"plugins": [...]` in `meta.json` (an
array of plugin names in registration order; omitted means no plugins). Two test
plugins are defined:

#### `box`

- `on`: `["data-box", "data-flag"]`
- `with`: `["class", "style"]`
- `version`: `"1"`

Behavior:

1. Start with an output map containing existing `class` and `style` from `attrs`
   (if present), in input order.
2. If `data-box` is present (it is always omitted from the output), collect
   `classes` and `styles` lists:
   - `true`: add class `"box"`.
   - `string`: split on ASCII space (`U+0020`), skipping empty pieces. For each
     token, if it contains `=`, split at the first `=` into `(k, v)`, add class
     `k` and style `--k: v;`; otherwise add class `token`.
   - `list`: for each item, if `string`, process it as a `string`; if `number`,
     add class `Number::toString(item)`; ignore `nil` and `false`.
   - `map`: for each `(k, v)` in insertion order:
     - `v === true`: add class `k`.
     - `v` is a non-empty `string`: add class `k` and style `--k: v;`.
     - `v` is a `number`: add class `k` and style `--k: <Number::toString(v)>;`.
     - `false`, `nil` or `""`: skip.
   - If `classes` is non-empty: if existing `class` is a non-empty `string`, set
     `class` to `existing + " " + join(classes, " ")`; else set `class` to
     `join(classes, " ")`.
   - If `styles` is non-empty: let `s = join(styles, " ")`. If existing `style`
     is a non-empty `string`, set `style` to `s + " " + existing`; else set
     `style` to `s`.
3. If `data-flag` is present:
   - If `tag == "z-widget"`:
     - If `data-flag` is a `map`: collect `k: v` for each entry in insertion
       order where `v` is a non-empty `string`, and join with `"; "`. If
       non-empty, set `data-flag` to that string; else omit it.
     - Else if `data-flag === true`: keep `data-flag: true`.
     - Else if `data-flag === ""`: omit `data-flag`.
     - Else if `data-flag` is a non-empty `string`: keep `data-flag` unchanged.
     - Else: omit `data-flag`.
   - Else:
     - If `data-flag === ""`: omit `data-flag`.
     - Else: keep `data-flag` unchanged (a `list` or `map` therefore reaches
       §9.4's `type-error` unless a later plugin consumes it).
4. Output key order: existing kept keys first (in input order), then newly added
   `class` (if new), then newly added `style` (if new).

#### `mark`

- `on`: `["data-mark"]`
- `with`: `["data-box", "data-seen"]`
- `version`: `"1"`

Behavior:

1. Start with an output map containing existing `data-box` and `data-seen` from
   `attrs` (if present), in input order. `data-mark` is always omitted.
2. If `data-mark === "-"`: remove `data-box` from the output map (if present).
3. Else if `data-mark` is a non-empty `string`: set `data-box` to that string and
   `data-seen` to `tag`.
4. Else if `data-mark === true`: set `data-seen` to `true`.

## 10. Host filters

A host may enable up to three filters—`url`, `asset` and `t`—whose behavior is
supplied per render by the host application. When none are enabled, templates
behave exactly as in §1–§9.

### 10.1 Enabled filters

Only three host filters exist:

| Filter | Input | Arguments | Result |
|---|---|---|---|
| `url` | `string` (path) | none (0) | `string` (full URL) |
| `asset` | `string` (file path) | none (0) | `string` (public asset URL) |
| `t` | `string` (text or key) | optional `map` of scalars (0 or 1) | `string` (translated text) |

- Enabling any name outside `url`, `asset` and `t` at compile time is a **host
  error** (not a template error). Duplicate names are allowed and deduplicated.
- Calling a host filter that isn't enabled is an `unknown-filter` compile error
  (§5.4); passing the wrong number of arguments to an enabled host filter is a
  `wrong-arity` compile error (§5.4).
- Enabled host filters work everywhere a core filter works (text and attribute
  `{{ }}`, directives, `@props` defaults, `@assign`, fragments, snippets, slots,
  fills, `@layout` and rendered files) without declaring anything.
- Engines with a compile cache must include the deduplicated, sorted set of
  enabled host filter names in the cache key.

### 10.2 Per-render functions

- Which host filters exist is fixed when compiling. Their functions are
  supplied for each render and must never be kept afterwards or constant-folded
  at compile time.
- If a host filter is enabled at compile time and its function is missing at
  render time, that is a **host error before rendering starts**, even if the
  filter is never reached (or not used in the template).
- A function supplied at render time for a host filter that wasn't enabled at
  compile time is **ignored**, so a host can pass one set of functions to every
  template.

### 10.3 Evaluation and types

Host filters follow §5.5's common evaluation rules:

- Evaluate the input, then arguments from left to right.
- If the input is `nil`, return `nil` immediately without checking argument
  types or calling the host function.
- Otherwise:
  - A non-`string` input to `url`, `asset` or `t` is a `type-error` at the
    filter name before calling the host.
  - A non-`map` argument to `t` (including `nil`) is a `type-error` at `t`
    before calling the host.
  - Any `list` or `map` value inside `t`'s parameter map is a `type-error` at
    `t` before calling the host. Only scalar values (`string`, `number`, `bool`
    and `nil`) are allowed.
  - Numbers stay numbers (not pre-formatted to strings) so plural or ICU hosts
    can inspect them directly.
  - When `t`'s argument is omitted, the host receives an empty map/array.

### 10.4 Return value, escaping and errors

- The host function must return a valid UTF-8 `string`. A non-string return or
  invalid UTF-8 is a **host error** (not a template error).
- The returned `string` is an ordinary ztml string and is escaped or checked for
  its HTML context under §8 (HTML §8.1, URL §8.3, CSS §8.4 and JS §8.5). `url`
  and `asset` don't make untrusted URLs safe when the host function passes full
  URLs (`https://`, `//`) through unchanged.
- A returned error (a Go `error` or a thrown PHP `\Exception`) becomes a
  `value-error` at the filter name, preserving the original cause
  (`Unwrap() error` in Go, `$previous` in PHP). Unrecoverable host faults (Go
  panics, PHP `\Error`s) are never caught.

### 10.5 Conformance test host filters

Conformance cases opt in via `"filters": [...]` in `meta.json` (an array of
names from `"url"`, `"asset"` and `"t"`; omitted means none). Three
deterministic test functions are defined:

- **`url(path)`**:
  - If `path == "!error"`, fail with an error.
  - If `path` starts with `"/"`, return `"https://example.test" + path`.
  - Else if `path` contains `":"`, return `path` unchanged (so tests can check
    §8.3 URL handling for `javascript:` and passthrough for `https://...`).
  - Else return `"https://example.test/" + path`.
- **`asset(path)`**:
  - If `path == "!error"`, fail with an error.
  - If `path` starts with `"/"`, return `"/static" + path + "?v=1"`.
  - Else return `"/static/" + path + "?v=1"`.
- **`t(text, params)`**:
  - If `text == "!error"`, fail with an error.
  - Scan `text` left to right in a **single pass** (never re-scanning
    replacement text): whenever `:` is immediately followed by a maximal ASCII
    identifier `[A-Za-z_][A-Za-z0-9_]*` (`name`), if `name` is present in
    `params` (even when its value is `nil`), emit `params[name]` formatted per
    §4.5 (`string` as-is, `number` via ECMAScript `Number::toString`, `bool` as
    `"true"` or `"false"`, `nil` as `""`) and advance past `:` + `name`;
    otherwise emit `:` + `name` unchanged and advance past it. All other
    characters (including `:` not followed by `[A-Za-z_]`) are emitted
    unchanged.
