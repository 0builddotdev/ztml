# ztml

**HTML templates that mean the same thing in every language.**

ztml is a server-side template language. It is defined by a
[specification](SPEC.md) and a [conformance suite](tests), not by one
program. Any language can implement it, and the same template with the same data
should produce the same HTML, byte for byte.

> **Status: early.** Spec version 0.2.0 is released.
> Values, expressions, filters, escaping, conditions, loops, attribute directives,
> fragments, partials, slots, layouts and JSON scripts work in the Go engine.
> The next 0.x version can still break templates, so don't use this in production.

## What it looks like

This works today:

```html
<!-- @props user, tags -->
<h1>Hello {{ user.name }}!</h1>
<p>Nickname: {{ user.nick? | default: "none" }}</p>
<p data-zt-if="tags contains 'admin'">You are an admin.</p>
<ul>
  <li data-zt-for="tag in tags">{{ tag }}</li>
</ul>
<p data-zt-if="tags == empty">No tags yet.</p>
```

With this data:

```json
{"user": {"name": "Ada"}, "tags": ["admin", "staff"]}
```

It prints:

```html
<h1>Hello Ada!</h1>
<p>Nickname: none</p>
<p>You are an admin.</p>
<ul>
  <li>admin</li>
  <li>staff</li>
</ul>
```

Attributes, classes and data for JavaScript work too:

```html
<a data-zt-bind:href="user.website?" data-zt-class="{ active: user.active }">Site</a>
<div data-zt-bind:data-user="user | json"></div>
<button onclick="follow({{ user.id | json }})">Follow</button>
```

If `user.website` is missing, the link has no `href`. The JSON is safe in both
places, and works with any JavaScript library or none.

Larger data fits better in a JSON script, which the browser never runs. You can also
write the fixed part as plain JSON, and let the server add to it:

```html
<script type="application/json" data-zt-json="user"></script>

<script type="application/json" data-zt-json-merge="{ series: sales }">
  { "type": "area", "height": 300 }
</script>
```

The server can also render one part of a page. This loop outputs every post:

```html
<li data-zt-for="post in posts" data-zt-fragment="post-row, post">
  {{ post.title }}
</li>
```

And because `post-row` declares what it needs, the server can render it on its own,
with only that post's data. Other files can use it too, or whole files with inputs:

```html
<ul data-zt-render="'posts/index#post-row', post: newest"></ul>
<div data-zt-render="'ui/card', title: 'Hello'"></div>
```

A page can put itself into a layout, and fill several places in it:

```html
<!-- @layout "layouts/app", title: "Posts" -->
<link data-zt-fill="head" rel="stylesheet" href="/posts.css">
<h1>Posts</h1>
```

The layout, `layouts/app.html`:

```html
<!-- @props title -->
<title>{{ title }}</title>
<template data-zt-slot="head"></template>
<main data-zt-slot></main>
```

## Try it

You need [Go](https://go.dev/dl/) 1.27 or newer. Save the template above as
`hello.html` and the data as `hello.json` in the `go/` folder, then run:

```sh
cd go
go run ./cmd/ztml hello.html hello.json
```

Now misspell `user.name` as `user.nmae`. You get an error with the exact line
and column instead of a silent blank. Add `-lax` before the file names to print
nothing for missing values instead, or `-block post-row` to render one fragment.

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

**This is the goal, not yet a fact.** There is only one engine so far, so
nothing has put the promise to the test.

No test suite can prove that two programs always agree, so we treat zero drift
as a rule to enforce, not a claim to make. This is how we get there:

- **The spec is in charge.** If an engine disagrees with the spec, the engine is
  wrong. That includes ours.
- **Templates only see JSON-shaped data.** No objects with methods and no
  language-specific types, so host languages have few ways to leak in.
- **Errors are specified too.** Engines must agree on the error code, line and
  column, not only on successful output.
- **Versions are frozen.** A released spec version never changes, not even to fix a
  mistake. Fixes get a new version, so "same version" always means the same rules.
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
- **Safe by default.** Printed values are escaped, and data can't add tags or
  `javascript:` links. [SPEC.md §8](SPEC.md#8-escaping) lists the limits.
- **Familiar where possible.** Filters and expressions follow Liquid, except
  where its behavior is surprising.

ztml doesn't run code from your backend language inside templates, doesn't render
in the browser, and isn't a drop-in replacement for Liquid.

## Versions

The spec and its tests share one version number. Each engine has its own, and
says which spec version it implements. To know if two engines should agree,
compare their spec versions.

| Stage | What you can rely on |
|---|---|
| **Draft** | Nothing yet. Any commit can change the rules. |
| **0.x** *(now)* | Engines on the same version should agree. The next 0.x can break templates. |
| **1.0 and later** | Templates keep their output until the next major version. The changelog lists the rare exceptions. |

Version 1.0 has to be earned: two engines, written independently in different
languages, must pass every test and agree on randomly generated templates.

The exact rules are in [SPEC.md §2](SPEC.md#2-versions), and changes are listed in
the [changelog](CHANGELOG.md).

## What's here

| Path | What it is |
|---|---|
| [SPEC.md](SPEC.md) | The language definition. The final word on every question. |
| [tests/](tests) | The conformance suite: a template, its data and the expected result |
| [VERSION](VERSION), [CHANGELOG.md](CHANGELOG.md) | The current spec version, and what changed in each one |
| [go/](go) | The first implementation, with a command-line tool |
| [PORTING.md](PORTING.md) | How to implement ztml in another language |

## Roadmap

1. Values, lookups and errors *(done)*
2. Expressions and filters *(done)*
3. Conditions, loops, escaping and attribute directives *(done, released as 0.1.0)*
4. Fragments, partials, slots and layouts *(done, released as 0.2.0)*
5. Safe server data for JavaScript, through JSON scripts *(done, released as 0.2.0)*
6. A second engine, in PHP, to test the zero-drift promise *(in progress)*
7. Version 1.0.0, once both engines agree
