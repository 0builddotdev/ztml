# ztml

**HTML templates that give the same output in every language.**

ztml is a server-side template language. Templates are plain `.html` files, data is
your own variables, and a [spec](SPEC.md) with [1,244 tests](tests) defines every result. Switch
backends and keep your views.

```html
<!-- @props user, posts -->
<h1>Hello {{ user.name }}</h1>
<ul data-zt-if="posts != empty">
  <li data-zt-for="post in posts">{{ post.title | upcase }}</li>
</ul>
<p data-zt-else>No posts yet.</p>
```

## What it solves

| Problem | ztml |
|---|---|
| **Templates are locked to one language.** Changing the backend means rewriting every view. | One language, defined by a spec. Any backend can implement it. |
| **Ports drift apart.** The same template gives different results in each one. | The tests fix the output byte for byte, and also each error with its line and column. |
| **Custom syntax needs custom tools.** | It's HTML: attributes, comments and `{{ }}`. Your editor already understands it. |
| **Rendering part of a page is awkward.** Sometimes you need one row, not the whole page. | Mark any element as a fragment and render only that. No extra file. |
| **Passing data to JavaScript is unsafe.** | JSON scripts and the `json` filter, escaped so that data can't break out. |
| **Typos turn into blank spots.** | Unknown names and missing values are errors. Mark optional values with `?`. |

**The goal:** same template, same data, same spec version, same output. Any
difference is a bug.

## Install

### PHP (Composer / Packagist)

Requires PHP 8.5+ and `ext-bcmath`.

```sh
composer require 0builddotdev/ztml
```

Without Composer, `require 'php/ztml.php';` from a clone works too.

### Go

Requires Go 1.27+.

```sh
go get github.com/0builddotdev/ztml/go
```

## Quick start

With [Go](https://go.dev/dl/) 1.27 or newer, save the template above as `hello.html`
in the `go/` folder, and this as `hello.json`:

```json
{"user": {"name": "Ada"}, "posts": [{"title": "First"}]}
```

```sh
cd go
go run ./cmd/ztml hello.html hello.json
```

```html
<h1>Hello Ada</h1>
<ul>
  <li>FIRST</li>
</ul>
```

| Option | Effect |
|---|---|
| `-block name` | Render only that fragment or snippet |
| `-root folder` | Where paths such as `'ui/card'` start |
| `-app app.json` | Values for `$app` |
| `-lax` | Print nothing for missing values |

From Go code (after `go get github.com/0builddotdev/ztml/go`):

```go
type Post struct {
	ID    int    `json:"id"`
	Title string `json:"title"`
}

options := ztml.Options{Files: os.DirFS("views"), AppKeys: []string{"user"}}
page, err := options.CompileFile("posts/index") // views/posts/index.html

posts := []Post{{1, "First"}}
app := map[string]any{"user": user} // for $app

out, err := page.Render(map[string]any{"posts": posts}, app, ztml.Strict) // the whole page
fmt.Println(out.HTML)

out, err = page.RenderBlock("post-row", map[string]any{"post": posts[0]}, app, ztml.Strict) // one fragment
fmt.Println(out.HTML, out.Stacks)
```

Compile once and render as often as you like, also at the same time. Structs, slices,
maps, pointers and `time.Time` all work, and anything that can't be used is an error that
says where it is. For data that is already JSON, use `ztml.DecodeJSON`. Data can be nested
up to 1,024 levels deep.

From PHP 8.5 code, in any framework or none:

```php
$views = new Ztml\Views('/app/views', '/app/cache/ztml', ['user' => $user]); // 'user' is for $app

echo $views->render('posts/index', ['posts' => $posts]);                    // the whole page
echo $views->render('posts/index', ['post' => $posts[0]], block: 'post-row'); // one fragment
```

It's a Composer package. How to install it, use it in CodeIgniter 4 and keep compiled
templates is in the [PHP README](php/README.md).

## Guide

### Values

Every file declares the names it uses. A name with a value has a default.

```html
<!-- @props user, size: "md" -->
<!-- @assign full = user.first | append: " " | append: user.last -->
<p class="{{ size }}">{{ full }}, {{ user.nick? | default: "no nickname" }}</p>
```

| Write | To get |
|---|---|
| `user.name`, `user["first name"]` | A key |
| `posts[0]`, `posts[-1]`, `posts.first`, `posts.last` | An item |
| `posts.size` | Number of items, keys or characters |
| `user.nick?`, `user?.name` | `nil` instead of an error if it's missing |
| `$app.user` | A global value from the host, without declaring it |

- Types are `nil`, `bool`, `number`, `string`, `list` and `map`. Dates are ISO strings,
  and large IDs should be strings too.
- Only `nil` and `false` are falsy. `0`, `""` and `[]` are truthy: compare with `empty`.
- `@assign` lasts until the end of the directive element around it. It can't change a
  variable outside a loop, so use `sum` for totals.

### Expressions

| | |
|---|---|
| Compare | `==` `!=` `<` `<=` `>` `>=` `contains` |
| Combine | `and` `or` `not` |
| Literals | `"text"` `'text'` `1.5` `true` `false` `nil` `[1, 2]` `{ key: value }` `(1..5)` |
| Filters | `value \| filter: arg1, arg2 \| next` |

- There is no `+` or `-`: use filters such as `plus`.
- Types are never converted: `"1" == 1` is false, and `"1" | plus: 1` is an error.
- Inside a list, map or arguments, put filters in parentheses: `[(x | size), y]`.
- Write a space after `<` in `{{ a < b }}`, and between the braces in
  `{ a: { b: 1 } }`.

### Conditions and loops

```html
<p data-zt-if="user.admin">Admin</p>
<p data-zt-elsif="user.editor">Editor</p>
<p data-zt-else>Reader</p>
<p data-zt-unless="user.verified">Please confirm your email.</p>

<template data-zt-for="post in posts limit: 10 offset: 0 reversed">
  <h2>{{ forloop.index }}. {{ post.title }}</h2>
  <p>{{ post.text }}</p>
</template>
<p data-zt-else>No posts yet.</p>
```

- `<template>` with a directive outputs only its content.
- Only whitespace can stand between an element and its `elsif` or `else`.
- `forloop` has `index`, `index0`, `first`, `last` and `length`.
- Looping over a map gives `[key, value]` pairs.
- `for` and `if` on one element: the condition is checked for each item.
- Elements with directives, and the elements inside them, need their end tags,
  except void ones such as `<img>`. The same goes for `<svg>`, `<math>` and `<noscript>`.

### Attributes and content

```html
<a href="/users/{{ user.id }}" title="{{ user.name }}">Profile</a>
<input data-zt-bind:value="user.email?" data-zt-bind:disabled="user.locked">
<li class="item" data-zt-class="{ active: user.active }">…</li>
<article data-zt-html="post.html"></article>
```

- `data-zt-bind` leaves the attribute out for `nil` and `false`, and writes only its
  name for `true`.
- `data-zt-class` takes a map, and adds each class whose value is truthy.
- `data-zt-html` isn't escaped. Never give it untrusted data.
- `{{ }}` works in text and quoted attribute values, but not in directives, `<script>`
  or `<style>`.

### Fragments, snippets and files

```html
<!-- a fragment: output here, and can be rendered alone -->
<li data-zt-for="post in posts" data-zt-fragment="post-row, post">{{ post.title }}</li>

<!-- a snippet: output only where it is used -->
<b data-zt-snippet="badge, text, color: 'gray'" class="{{ color }}">{{ text }}</b>

<p data-zt-render="badge, text: 'New'"></p>
<div data-zt-render="'ui/card', title: 'Hello'"></div>
<ul data-zt-render="'posts/index#post-row', post: newest"></ul>
```

- All three see only their inputs and `$app`, so they work the same everywhere.
- `post` alone is short for `post: post`.
- A path is quoted and starts at the root folder. `#name` picks one block in that file.
- Rendering, slots and stacks don't work inside `<svg>`, `<math>` and `<noscript>`. For an
  icon, put the whole `<svg>` in its file.

### Slots and layouts

A slot is a place that the caller fills. The unnamed slot gets everything else.

`layouts/app.html`:

```html
<!-- @props title -->
<title>{{ title }}</title>
<template data-zt-slot="head"></template>
<main data-zt-slot>Nothing here.</main>
```

A page that uses it:

```html
<!-- @layout "layouts/app", title: "Posts" -->
<link data-zt-fill="head" rel="stylesheet" href="/posts.css">
<h1>Posts</h1>
```

Put `@props` first in a file and `@layout` right after it. Only `@assign` can stand
between them: ordinary comments count as output.

Fills also work inside a `data-zt-render` element. A slot can hand data back:
`data-zt-slot="row, item: post"` is filled by `data-zt-fill="row, item"`.

### Stacks and once

A component can add its script to the `<head>`, however deep in the page it is:

```html
<!-- in the layout -->
<head>
  <template data-zt-stack="scripts"></template>
</head>

<!-- in ui/date-picker.html -->
<template data-zt-push="scripts" data-zt-once="date-picker">
  <script src="/date-picker.js"></script>
</template>
<input class="date">
```

- `data-zt-once` renders an element only the first time, so ten date pickers add one
  script. It works without a stack too.
- When you render only a fragment, there is no `<head>`. Your code then gets what was
  pushed in `out.Stacks`, and can add it to the response.
- Name them freely, but a misspelled stack name isn't an error: its content also ends up in
  `out.Stacks`.

### Data for JavaScript

```html
<script id="user" type="application/json" data-zt-json="user"></script>

<script type="application/json" data-zt-json-merge="{ series: sales, height: nil }">
  { "type": "area", "height": 300 }
</script>

<div data-zt-bind:data-user="user | json"></div>
<button onclick="follow({{ user.id | json }})">Follow</button>
```

- Read a JSON script with `JSON.parse(document.getElementById("user").textContent)`.
- `data-zt-json-merge` changes the JSON written in the script. Maps are merged, `nil`
  removes a key, and anything else replaces the old value.
- In `on*` attributes, every `{{ }}` must end with `| json`.

### Filters

| For | Filters |
|---|---|
| Text | `append` `prepend` `capitalize` `upcase` `downcase` `strip` `lstrip` `rstrip` `remove` `replace` `split` `truncate` `truncatewords` `slice` `size` `url_encode` |
| Numbers | `plus` `minus` `times` `divided_by` `modulo` `abs` `ceil` `floor` `round` |
| Lists | `first` `last` `join` `map` `where` `sort` `sum` `uniq` `reverse` `concat` `compact` `slice` `size` |
| Any value | `default` `json` `to_string` |
| Dates | `date`, such as `"2026-12-23" \| date: "%-d %B %Y"` |

`default` replaces only `nil`. Most others pass `nil` through. Arguments and edge cases
are in [SPEC.md §5.5](SPEC.md#55-core-filters).

### Links, assets and translations

Enable any of the three host filters (`url`, `asset`, `t`) at compile time and
supply their functions per render ([SPEC.md §10](SPEC.md#10-host-filters)).
Build dynamic paths with `join: '/'` and `url_encode` before `| url`:

```html
<link rel="stylesheet" href="{{ '/app.css' | asset }}">
<a href="{{ ['/posts', (post.slug | url_encode)] | join: '/' | url }}">{{ 'Read' | t }}</a>
<p>{{ 'Welcome back, :name!' | t: { name: user.name } }}</p>
```

Keys and placeholder style (`:name` or `{name}`) come from the app's `t` function,
not from ztml.

In Go, set `Options.Filters` and render with `RenderWith` (once `Options.Filters`
is set, calling `Render` or `RenderBlock` returns an error):

```go
options := ztml.Options{Files: os.DirFS("views"), Filters: []string{"url", "asset", "t"}}
page, err := options.CompileFile("posts/index")

out, err := page.RenderWith(data, ztml.RenderOptions{
	App:  app,
	Mode: ztml.Strict,
	Funcs: ztml.Funcs{
		URL:   urlFn,
		Asset: assetFn,
		T:     tFn,
	},
})
```

`Funcs.T` receives numbers as `float64` (`fmt.Sprint` prints `1000000` as
`1e+06`, so use `strconv.FormatFloat(n, 'f', -1, 64)` in a custom `T` function).

In PHP, pass `filters: ['url' => $urlFn, 'asset' => $assetFn, 't' => $tFn]` to
`new Ztml\Views(...)` (or filter names at compile time and callables at render
time via `Ztml::compile` / `compileFile` / `render` / `renderResult`).

### Escaping

Printed values are escaped for the place they are in: text, attributes, URLs, `style`
and `on*`. Data can't add tags or `javascript:` links. Keep untrusted data out of
the places that ztml can't check:

- `data-zt-html`
- `importmap` and `speculationrules` scripts
- attributes that a JavaScript library runs as code, such as `x-data`
- URLs that load code: `src` or `href` of `<script>`, and `href` of `<base>` and `<link>`.
  Any `https:` address is allowed there.

The exact rules are in [SPEC.md §8](SPEC.md#8-escaping).

### Plugins

Hosts can register pure start-tag attribute plugins (`ztml.Plugin` in Go, `Ztml\Plugin`
in PHP) to rewrite attributes without adding template syntax. Static tags run at compile
time; dynamic tags run at render time after `{{ }}`, `data-zt-bind` and `data-zt-class`.
The exact rules are in [SPEC.md §9](SPEC.md#9-plugins).

## Engines

| Engine | Spec version | Tests |
|---|---|---|
| [Go](go) | 0.5.0-draft | 1,244 of 1,244 |
| [PHP](php) | 0.5.0-draft | 1,244 of 1,244 |

To write one for your language, start with [PORTING.md](PORTING.md).

The spec and its tests share one [version](VERSION). A released version never changes.
Before 1.0, a minor version can change results, and the [changelog](CHANGELOG.md) says
which.

## License

[MIT](LICENSE)
