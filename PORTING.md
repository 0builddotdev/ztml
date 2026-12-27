# Porting ztml

This guide is for anyone, human or AI agent, implementing ztml in another
language. It explains how to work. It defines no language rules: those are in
[SPEC.md](SPEC.md), and if this guide seems to disagree with it, the spec is
right.

## The ground rules

1. **Implement the spec, not another engine.** Read the Go code for ideas if you
   like, but don't copy its behavior as if it were a rule.
2. **Never guess.** If the spec is unclear, silent or contradicts itself, stop
   and report it. A guess that passes today's tests is where drift begins.
3. **Never change a test to make your engine pass.** If a test looks wrong,
   report it with the section of the spec it contradicts.
4. **Match exactly.** Output is compared byte for byte, including whitespace and
   the final newline.
5. **Passing the suite is necessary, not sufficient.** Your engine must follow
   the whole spec, including rules without a test.

## What you build

```
template ──► compile ──► render ──► HTML
                │           ▲  │
                ▼           │  ▼
          compile error   data  render error
                          mode
```

- **Compile** needs only the template, the files it renders and the registered
  keys of `$app`. It finds every compile error before any
  data is involved (§3).
- **Render** takes the compiled template, the data and the mode, `strict` or
  `lax` (§4.6). Strict is the default.
- **Host binding** turns your language's own values into ztml values (§4.2). The
  suite doesn't cover it, so document it and test it yourself. A depth limit alone
  doesn't stop data that contains itself: with two references to itself, there are
  2^1024 paths before the limit. Track what is being converted.

A compiled template should be safe to render many times, including concurrently.
Keep the data in each render, never in the template or in global state. With `$app`,
a mistake here shows one user's data to another, so test it with many renders at
the same time.

## Suggested order

Run the suite from the first day, and work through one group at a time.

1. **Test runner.** Get all cases to run and fail.
2. **JSON decoder and values** (§4.1). Most hidden drift starts here.
3. **Plain text, `{{ name }}` and `@props`** (§4.5, §5.3), with error positions
   from the start. They are hard to add later.
4. **Lookups, missing values and `?`** (§4.3)
5. **Number output** (§4.5)
6. **Expressions** (§5.4). The grammar maps well to one function per rule.
7. **Filters** (§5.5)
8. **HTML scanner** (§6). It decides where `{{ }}` is allowed.
9. **Escaping** (§8). Mistakes here are security holes.
10. **Conditions, loops and whitespace** (§5.2). Find the end tag of every
    directive element before you compile expressions: a missing one is reported at
    the start tag, which comes before any error inside the element.
11. **`bind`, `class`, `html` and `json`** (§5.2, §7.1, §8.5). Put start tags
    together when rendering, because the data decides which attributes are left.
12. **`@assign`, `$app` and blocks** (§4.7, §5.3, §5.6). Compile each file by itself
    first, and look up the targets of `data-zt-render` when all files are read:
    files can render each other.
13. **Slots and `@layout`** (§5.3, §5.6). Render a fill with the variables, the file
    and the slots of the place where it is written. Keep those three together, and
    restore all of them afterwards.
14. **JSON scripts** (§7.2). The JSON in the template needs a decoder that reports the
    position of a mistake. If you write one for §4.1, use it for both.
15. **Once and stacks** (§5.7). Keep the used keys and the pushed content in the render,
    never in the template. A stack can stand before its pushes, so remember where it is
    in the output and put its content in at the end.

## The conformance suite

Each case is a folder, `tests/<group>/<case>/`:

| File | Contents |
|---|---|
| `template.html` | The template |
| `data.json` | The data. Always a JSON object. |
| `app.json` | Optional. The values of `$app`. Its keys are the registered ones. |
| Other `.html` files | Files that the template renders. `ui/table.html` has the path `ui/table`. |
| `meta.json` | `mode` is `"strict"` or `"lax"`. If there is a `block`, render that fragment or snippet instead of the whole template. Optional `plugins` lists conformance test plugin names (§9.6) in registration order. Optional `filters` lists enabled host filter names (§10.5) from `"url"`, `"asset"` and `"t"`. |
| `expected.html` | The exact output, if the case succeeds |
| `expected-stacks.json` | Optional, next to `expected.html`. What was pushed to stacks that aren't in the output (§5.7). |
| `expected-error.txt` | The error as `code line:column`, if it fails. A path follows if the error is in another file: `code line:column ui/table`. |

A case has either `expected.html` or `expected-error.txt`. A runner does this:

```
for each case:
    data   = decode data.json with your ztml decoder
    app    = decode app.json, or an empty map
    result = compile template.html with the keys of app,
             then render it (or its block) with data, app and mode
    if result is an error:
        compare "code line:column" (+ " path") + newline with expected-error.txt
    else:
        compare the output with expected.html,
        and the stacks that are left with expected-stacks.json, or with none
```

Make sure your runner:

- reads files as raw bytes, because some cases contain CRLF line endings
- fails if it finds no cases
- fails if an error was expected and rendering succeeded, or the reverse
- decodes `data.json` with the decoder your users get, not a separate one

Error message text isn't compared. Make it helpful in your own way.

## Traps

These are places where a language's normal behavior differs from the spec.
**Don't trust a built-in until you have checked it against the spec.**

### In most languages

| Area | What goes wrong |
|---|---|
| Map order | The usual map or JSON type loses the key order |
| Numbers in JSON | Integers decode to an integer type. ztml has only doubles. |
| Number output | The default formatting isn't ECMAScript's |
| String length | The built-in length counts bytes or UTF-16 units, not code points |
| Truthiness | `0`, `""` or `[]` count as false |
| Equality | The language converts types before comparing, or compares by identity |
| Surrogates | The JSON decoder accepts or replaces unpaired ones such as `"\ud800"` |
| Error columns | Columns are counted in bytes instead of code points |
| Upper and lower case | The result depends on the locale, or on the Unicode version your language ships. §5.5 pins one version. |
| Rounding | Multiplying, rounding and dividing again rounds twice |
| Trimming | The built-in trim removes a different set of characters |
| Dates | The library accepts more formats than the spec, converts time zones or uses the locale |
| Regular expressions | `$` also matches before a final newline, or `\d` matches non-ASCII digits |
| Placeholder replacement | Looping over keys with repeated replace-all re-scans substituted values and depends on key order; scan the template text once left to right (§10.5) |

### HTML and escaping

- **Don't use an HTML parser library to read templates.** Parsers repair the HTML
  and lose the original bytes. Write the small scanner in §6.
- **Text can become markup after rendering.** In `<{{ x }}`, the `<` is text in the
  template, but the value could turn it into a tag. §6.3 forbids it. Removing a
  comment, directive element or `<template>` tag after a `<` has the same effect
  (§5.2, §5.3).
- **Removing an attribute can join its neighbors.** Without the space,
  `<img src=a data-zt-if="ok"/>` becomes `<img src=a/>`, which loads `a/`.
- **Browsers ignore some end tags.** After `<span><div><svg></span>`, a browser is still in
  the SVG. That is why `svg`, `math` and `noscript` need matching tags (§5.2).
- **`/>` doesn't always close an element in an SVG.** Browsers read the inside of a
  `foreignObject` or `desc` as HTML, where `<g/>` stays open. Keep one list of open
  elements, so that every check agrees on what is closed.
- **A byte that isn't UTF-8 can hide the one after it.** A decoder that trusts the first
  byte of a character skips a quote with it. Check the whole file before you scan it (§6).
- **Quotes can change.** `data-zt-class` always writes double quotes, so a `"` in
  `class='["*"]'` has to become `&#34;`.
- **Browsers decode `&#39` and `&quot` without the `;`.** In an `on*` attribute,
  that starts a JavaScript string you don't see (§8.5).
- **Don't make the `on*` check smarter.** Accepting a division or a template
  literal before a `{{` looks harmless, but a small mistake there runs data as
  code.
- **JSON encoders differ.** Many write `/` as `\/`, `\u000c` for `\f`, or leave
  `<` alone. §7.1 lists the exact escapes.
- **Merging must not change its input.** In a loop, `data-zt-json-merge` starts from
  the same JSON each time, and the data can be used again afterwards (§7.2).
- **Built-in escapers write different bytes,** such as `&quot;` or `&#039;`, or
  leave `'` alone. §8.1 lists the exact ones.
- **Check a URL after joining all its parts.** `{{ a }}{{ b }}` can form
  `javascript:` from two harmless values.
- **Browsers ignore tabs and newlines in a URL scheme,** so `java\nscript:` runs.
- **A rendered file can end in the middle of something.** An unclosed comment or a
  final `<` in it would swallow the markup after `data-zt-render` (§5.6).
- **Error columns point into the original template,** even after `&lt;` has been
  decoded inside an expression.
- **NUL can occur in a template.** Don't use it to mean "end of input".

To test your engine, render random templates twice, once with harmless and once
with hostile data. Parse both with a real HTML5 parser. The elements and attribute
names must be the same.

### Go

- A stack overflow ends the whole program, and `recover` can't stop it. Count the depth in
  every parser that calls itself.
- `s += string(ch)` in a loop copies the string each time. With 400 KB of input, that took
  20 seconds.
- `(?i)` in a regular expression also matches `ſ` for `s`.
- `map[string]any` loses the key order. Read tokens and build an ordered map.
- `encoding/json` replaces unpaired surrogates with U+FFFD without an error.
- `len(s)` counts bytes.
- `strconv` writes `1e-07`. ECMAScript writes `1e-7`.
- `strings.ToUpper("ß")` returns `ß`, because it maps one character to one
  character. The spec needs `SS`.
- `go test` can reuse an old result after you add conformance cases, because
  they are outside the Go module. Use `go test -count=1 ./...`.

### PHP

- `echo` prints `0.1 + 0.2` as `0.3` and `1e-7` as `1.0E-7` by default.
- `json_decode($json, true)` turns both `{}` and `[]` into the same empty array,
  so a map becomes a list. Decode to objects, or write your own decoder.
- An array turns the key `"10"` into the integer `10`. Convert it back when you
  output or compare keys. Merging with `array_merge` or `+` also loses the rules of
  §7.2.
- Integers decode to `int`. Convert them to `float`.
- `"0"` is falsy, and `==` converts types: `"1" == 1` is true.
- `strlen()` counts bytes.
- `round(1.005, 2)` returns `1.01` in PHP 8.4 and later. The spec needs `1`.
- `trim()` also removes NUL and leaves form feeds. Pass the characters yourself.

### JavaScript

- Objects move number-like keys to the front: `{"b":1,"10":2,"2":3}` is read back
  as `2, 10, b`. `JSON.parse` therefore can't be used for ztml data. Write a
  decoder that builds a `Map`.
- With plain objects, `user.constructor` finds an inherited property.
- `result["__proto__"] = value` on a plain object sets its prototype, and the key is
  lost. Use a `Map` for merging too.
- `"👍".length` is 2, and `<` compares strings by UTF-16 unit, which isn't code
  point order.
- `JSON.parse` accepts unpaired surrogates and turns `1e999` into `Infinity`.
- `Math.round(-2.5)` is `-2`. The spec rounds ties away from zero, to `-3`.
- `trim()` also removes non-ASCII spaces such as U+00A0.
- `encodeURIComponent` leaves `! ' ( ) *` as they are. The spec encodes them.
- `toUpperCase()` follows the Unicode version of the JavaScript engine, which may
  not be the one in the spec.
- Number output is the easy part: `String(n)` is already correct.

### Python

- `json` keeps integers exact at any size. Convert them to `float`.
- `str()` writes `3.0`, `1e-07` and `1e+16`. None of these match ECMAScript.
- `True == 1` is true.
- `json` accepts `NaN` and unpaired surrogates, and turns `1e999` into `inf`.
- `%` takes the sign of the divisor: `-7 % 3` is `2`. Use `math.fmod`.
- `upper()` and `lower()` follow the Unicode version of your Python release.

### Rust

These come from documentation and haven't been tried in a ztml port yet:

- `serde_json` sorts map keys unless you enable its `preserve_order` feature.
- `serde_json` may round floats slightly wrong unless you enable
  `float_roundtrip`.
- `serde_json` stores integers separately from floats. Convert them to `f64`.
- `{}` formatting for `f64` never uses an exponent, so `1e21` prints in full.
- `str::len()` counts bytes, and slicing by byte can panic. Use `chars()`.

If you find a trap that isn't listed, please add it.

## When two engines disagree

1. Find the rule in the spec.
2. **If the rule is clear,** the engine that breaks it has a bug. Fix it, and add
   a test if none caught it.
3. **If the rule is unclear or missing,** it's a bug in the spec. Agree on the
   rule, write it into SPEC.md, add a test, then update the engines. If the
   version is already released, this makes a new version (§2).

Don't settle it by what the most popular engine does.

Once your engine passes the suite, generate random templates and compare its
results with another engine. This finds differences nobody thought to test.

## Saying what you support

Your engine has its own version number. Separately, it states the one spec
version it implements (§2):

> Implements ztml spec 0.2.0. Passes all conformance cases.

- **Name one exact version**, never "0.1 or later". A newer version may have rules
  your engine doesn't know.
- **Make it readable by programs**, as a constant or function in your API, and
  test that it matches the `VERSION` file of the suite you run. In Go it is
  `ztml.SpecVersion`.
- **For a draft, add the commit**, because drafts change without a new number:
  "ztml spec 0.1.0-draft at commit `abc1234`".
- **When you move to a new spec version**, read the [changelog](CHANGELOG.md) and
  tell your users if their templates can give a different result.

If any case fails, list it. Don't describe an engine as conformant while it skips
cases.

The three host filters `url`, `asset` and `t` (§10) are the only host filters
in ztml and are portable across engines.

## Checklist

- [ ] Every case runs, and none are skipped
- [ ] The engine reports its spec version, and a test compares it with `VERSION`
- [ ] Compile errors are found without any data
- [ ] Error codes, lines and columns match
- [ ] The JSON decoder keeps key order and rejects what §4.1 says it must
- [ ] Host binding is documented and has its own tests
- [ ] Concurrent renders with different data don't affect each other
- [ ] Random input never crashes the compiler
- [ ] Every gap you found in the spec has been reported
