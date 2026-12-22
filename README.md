# ztml

**HTML templates that mean the same thing in every language.**

ztml is a server-side template language. It is defined by a
[specification](SPEC.md) and a [conformance suite](tests), not by one
program. Any language can implement it, and the same template with the same data
should produce the same HTML, byte for byte.

> **Status: early draft.** Values, expressions, filters and `@props` work in the
> Go engine. Conditions, loops, layouts and fragments are designed but not built.
> The spec can still change, so don't use this in production.

## What it looks like

This works today:

```html
<!-- @props user, tags -->
<h1>Hello {{ user.name }}!</h1>
<p>Nickname: {{ user.nick? | default: "none" }}</p>
<p>Admin: {{ tags contains "admin" }}</p>
```

With this data:

```json
{"user": {"name": "Ada"}, "tags": ["admin", "staff"]}
```

It prints:

```html
<h1>Hello Ada!</h1>
<p>Nickname: none</p>
<p>Admin: true</p>
```

Control flow will use ordinary HTML attributes (planned, not built yet):

```html
<li data-zt-for="post in posts" data-zt-fragment="post-row, post">
  {{ post.title }}
</li>
<p data-zt-else>No posts yet.</p>
```

A server could then render `post-row` on its own, with only that post's data.

## Try it

You need [Go](https://go.dev/dl/) 1.27 or newer. Save the template above as
`hello.html` and the data as `hello.json` in the `go/` folder, then run:

```sh
cd go
go run ./cmd/ztml hello.html hello.json
```

Now misspell `user.name` as `user.nmae`. You get an error with the exact line
and column instead of a silent blank. Add `-lax` before the file names to print
nothing for missing values instead.

## The problem

**Templates are locked to one language.** Blade belongs to PHP, ERB to Ruby,
templ to Go. Change your backend and you rewrite every view, although the HTML
you want hasn't changed.

**Portable template languages drift.** Liquid was ported to many languages, but
for years its only definition was the Ruby implementation. The ports came to
disagree on details, and shared test suites arrived later.

**Templates need special tooling.** Custom syntax and file extensions need their
own highlighters, formatters and editor plugins.

**Rendering part of a page is an afterthought.** Tools like htmx ask the server
for one piece of a page. Many engines need a separate file for it, or render the
whole page to extract it.

**Passing server data to JavaScript is easy to get wrong.** Printing values into
a `<script>` risks injection and bugs.

## The vision: zero drift

> Same template, same JSON, same spec version: same output.
> Any difference is a bug.

Move from Go to Rust or PHP, and your templates come with you unchanged.

No test suite can prove that two programs always agree, so we treat zero drift
as a rule to enforce, not a claim to make. This is how we get there:

- **The spec is in charge.** If an engine disagrees with the spec, the engine is
  wrong. That includes ours.
- **Templates only see JSON-shaped data.** No objects with methods and no
  language-specific types, so host languages have few ways to leak in.
- **Errors are specified too.** Engines must agree on the error code, line and
  column, not only on successful output.
- **Every difference improves the spec.** When two engines disagree, we clarify
  the rule and add a test, so that the same drift can't return.

The promise covers the language itself. It doesn't cover custom filters or how
each engine turns its own objects into JSON-shaped data.

## Design principles

- **Templates are HTML.** Plain `.html` files that existing editors understand.
- **Mistakes are loud.** Misspelled names and missing values are errors by
  default. Mark a value as optional with `?`.
- **Files say what they need.** `@props` lists every name a template uses.
- **Few exceptions.** We prefer one rule that always holds over several that
  mostly do.
- **Familiar where possible.** Filters and expressions follow Liquid, except
  where its behavior is surprising.

ztml doesn't run code from your backend language inside templates, doesn't render
in the browser, and isn't a drop-in replacement for Liquid.

## What's here

| Path | What it is |
|---|---|
| [SPEC.md](SPEC.md) | The language definition. The final word on every question. |
| [tests/](tests) | The conformance suite: a template, its data and the expected result |
| [go/](go) | The first implementation, with a command-line tool |
| [PORTING.md](PORTING.md) | How to implement ztml in another language |

## Roadmap

1. Values, lookups and errors *(done)*
2. Expressions and filters *(done)*
3. Conditions, loops and escaping *(next)*
4. Fragments, partials, slots and layouts
5. Safe server data for JavaScript, through JSON scripts
6. A second engine, in PHP, to test the zero-drift promise
