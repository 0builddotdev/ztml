# ztml for PHP

A PHP engine for the [ztml](https://github.com/0builddotdev/ztml) template language, written from
[SPEC.md](https://github.com/0builddotdev/ztml/blob/main/SPEC.md) alone. It implements **ztml spec 0.5.0-draft**
(`Ztml\Ztml::SPEC_VERSION`) and passes all 1244
conformance cases.

- PHP 8.5, `declare(strict_types=1)`.
- Works with any framework or none.
- No dependencies, also no template or HTML parser library. The HTML scanner (§6) is
  written by hand so original bytes are preserved.
- Compile first, then render. All compile errors are found without any data; a
  compiled template holds no data and can be rendered many times, concurrently.

## Install

The package is `0builddotdev/ztml` on [Packagist](https://packagist.org/packages/0builddotdev/ztml). Requires PHP 8.5+ and `ext-bcmath`.

```sh
composer require 0builddotdev/ztml
```

```php
require __DIR__ . '/vendor/autoload.php';

$views = new Ztml\Views(__DIR__ . '/views');
echo $views->render('home', ['name' => 'Ada']);
```

From a local clone:

```sh
composer config repositories.ztml path ../ztml
composer require 0builddotdev/ztml:@dev
```

Without Composer, `require 'php/ztml.php'` from a clone does the same.

## Render a folder of templates

```php
$views = new Ztml\Views(
    '/app/views',            // 'pages/home' is /app/views/pages/home.html
    '/app/writable/ztml',    // where compiled templates are kept
    ['user' => $user],       // $app, for every template
);

echo $views->render('pages/home', ['posts' => $posts]);
echo $views->render('pages/home', ['post' => $post], block: 'post-row'); // one fragment
```

A fourth argument, `'lax'`, prints nothing for missing values. `renderResult()` also
returns the stacks that weren't output (§5.7). In a server that stays running between
requests, make a new `Views` per request, because it holds the values of `$app`.

### CodeIgniter 4

Add a service to `app/Config/Services.php`:

```php
public static function ztml(bool $getShared = true): \Ztml\Views
{
    if ($getShared) {
        return static::getSharedInstance('ztml');
    }

    return new \Ztml\Views(APPPATH . 'Views', WRITEPATH . 'cache/ztml', [
        'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()],
    ]);
}
```

Then use it in a controller:

```php
return service('ztml')->render('posts/index', ['posts' => $posts]);
```

Templates are `.html` files, so they can stand next to your `.php` views.
`php spark cache:clear` also clears the compiled templates.

## Cache

PHP starts from nothing for each request, so without a cache every request compiles its
templates again. With a cache folder, each compiled file is stored as PHP code, which
OPcache keeps in memory. For a template of 17 KB, that is 0.3 ms instead of 11 ms.

- **You never have to clear it.** The name of a stored file is a hash of the template's
  text, the `$app` keys, each plugin's `on`/`with`/`version` (§9.1), the enabled
  host filter names (deduplicated and sorted, §10.1) and the engine. Whatever
  changes, the old file isn't used again.
- Old files stay in the folder. Delete the folder whenever you like, for example when you
  deploy.
- The folder holds PHP code that is run. Keep it outside the public folder, and let only
  your app write to it.
- Without OPcache the cache saves little: PHP then reads the stored code again each time.
  That is normal on the command line.
- Those 17 KB take about 1.3 MB of OPcache's memory (`opcache.memory_consumption`, 128 MB
  by default). A layout or component is stored once, however many pages use it.

For templates that aren't in a folder, give `Ztml::compileFile` a loader and a
`Ztml\Cache` (below).

## Extensions

Core PHP is used (PCRE is always available). The `round` filter (§5.5) needs
exact decimal arithmetic on a double's exact value and uses **bcmath**.
`intl`/`mbstring` are deliberately *not* used for case mapping: §5.5 pins
Unicode 17.0, and the tables are generated from the official Unicode 17.0 data
files (generator committed under `php/tools`).

## Public API

`Ztml\Views` is built on these steps:

```php
use Ztml\Ztml;
use Ztml\ZtmlError;

$t = Ztml::compile($templateString);  // compile errors thrown here, no data
echo Ztml::render($t, $hostData);     // strict mode (default)
echo Ztml::render($t, $hostData, 'lax');

// Files (§5.6): a loader maps a data-zt-render/@layout path to its template
// text, or null when the file does not exist. It must return a string or null
// — anything else (e.g. false from file_get_contents) throws a TypeError
// naming the path. Paths are validated before the loader is called, so a
// target can never reach outside the folder the loader confines itself to.
$t = Ztml::compile($templateString, [], fn(string $path) => $files[$path] ?? null);

// The entry of compile() is a pathless string: no target means it, so
// 'template' goes to the loader like any other path. To give the entry a path
// — so a target can name it (render the page itself) and errors in it carry
// its name — compile it from the loader with compileFile:
$t = Ztml::compileFile('pages/home', $loader);           // entry = $loader('pages/home')
$t = Ztml::compileFile('pages/home', $loader, ['user']); // with registered $app keys
$t = Ztml::compileFile('pages/home', $loader, ['user'], new Ztml\Cache($folder)); // and a cache
// The entry path must be a valid §5.6 file path (no #block): an invalid path
// throws InvalidArgumentException, a missing entry file RuntimeException.

// $app (§4.7): register keys at compile, supply values per render.
$t = Ztml::compile($templateString, ['user']);
echo Ztml::render($t, $hostData, 'strict', ['user' => $currentUser]);

// Render one fragment/snippet of the entry with the data as its inputs (§5.6).
echo Ztml::render($t, $hostData, 'strict', [], 'post-row');

// Stacks (§5.7): render() returns the output string. If a data-zt-push left a
// stack that no data-zt-stack rendered, render() throws LogicException rather
// than drop it silently — use renderResult() to get the output and those stacks:
$result = Ztml::renderResult($t, $hostData);   // Ztml\RenderResult
echo $result->output;                          // the output bytes
$result->stacks;                               // ZtmlMap name => content, in order
// (CompiledTemplate::renderResult is the already-bound-data equivalent.)

Ztml::SPEC_VERSION;                   // "0.5.0-draft"
Ztml::SPEC_COMMIT;                    // "bb973ab" (the last commit that changed the spec or suite)
Ztml::decodeJson($jsonString);        // the ztml JSON decoder (§4.1)

// Plugins (§9): rewrite start-tag attributes. `run` and a non-empty `version`
// are required so the cache invalidates automatically when a plugin changes.
$plugin = new Ztml\Plugin(
    on: ['data-u', 'cls', 'stl'],
    run: U\U::tag(...),
    version: U\U::VERSION . '+0build.' . U\U::OBUILD_VERSION,
    with: ['class', 'style'],
);
$views = new Ztml\Views('/app/views', '/app/writable/ztml', ['user' => $user], plugins: [$plugin]);
$t = Ztml::compile($templateString, [], null, [$plugin]);
$t = Ztml::compileFile('pages/home', $loader, ['user'], new Ztml\Cache($folder), [$plugin]);
```

`ZtmlError` carries `->errorCode` (the §3 code), `->errorLine`, `->errorColumn`
(1-based, columns count code points), `->errorPath` (the file the error is in:
the entry's path for `compileFile`, `"template"` for a pathless string entry),
`->toCodeLineColumn()` returning `"code line:column"`, and `->toConformance()`
which appends `" path"` when the path is not `template` — the conformance form,
where the entry is always `template` (the runner compiles every case as that
path). (`errorLine`/`errorColumn` are named so because PHP's `Exception` already
declares `$line`.)

Invalid **data** is not a template error: `Ztml::render`, `Ztml\Host::bind` and
`Ztml\Json::decode` throw a separate `Ztml\ZtmlDataError` (a `RuntimeException`,
no §3 code or template position). For JSON input it also exposes `->jsonLine`
and `->jsonColumn` in the JSON text. Catch `ZtmlError` for template compile/render
errors and `ZtmlDataError` for bad data.

`Ztml::render` accepts any host value and binds it (§4.2); it must bind to a map.
`CompiledTemplate::render(ZtmlMap $data, string $mode = 'strict', ?ZtmlMap $app =
null, ?string $block = null)` renders already-bound ztml data; `$block` renders only
that fragment/snippet of the entry.

## Host binding (§4.2, PHP)

`Ztml\Host::bind` converts PHP values to ztml values (§4.2). Rows are tried in
this order:

| PHP | ztml |
|---|---|
| `array` with `array_is_list` true | `list` |
| any other `array` | `map` (keys cast to string, insertion order kept) |
| `DateTimeInterface` | a date with a time: `2026-12-23T18:30:00+08:00` (whole seconds, the value's time zone, `+00:00` for UTC); a year outside 0000–9999 is an error |
| `JsonSerializable` | the bound result of `jsonSerialize()` (checked like any value) |
| backed enum | its value (an int value still obeys the integer rule below) |
| any other enum | error |
| other `Traversable` (generators, iterators, …) | error |
| `Closure`, resource | error |
| other object | `map` of its public properties; with none it is an error unless it is a `stdClass`; a declared public typed property without a value is an error |
| `int` | `number` (float); outside ±(2^53 − 1) it is an error, not rounded |
| `float` | `number`; non-finite rejected |
| `string` | `string`; invalid UTF-8 rejected |
| `null`, `bool` | `nil`, `bool` |

Details worth knowing:

- **Errors say where they are.** A value that can't be converted throws
  `ZtmlDataError` naming its location in the data, e.g. `posts[1].author`
  (map keys use `.name`, or `["first name"]` when not an identifier; list items
  use `[0]`; the root is "the top level"). It never becomes `nil`, `{}` or text.
- **Integers.** An integer outside ±(2^53 − 1) is an error because the nearest
  double could be another integer (another ID); pass large IDs as strings. In
  JSON *text* such numbers are rounded (§4.1), not rejected.
- **Empty containers.** `array_is_list` is true for `[]`, so a *nested* `[]`
  binds to a `list`. At the **top level** `Ztml::render` treats an empty array
  as an empty **map**, so `render($t)` and `render($t, [])` work. `new stdClass`
  binds to an empty map. To pass an empty map explicitly to
  `CompiledTemplate::render`, use `new Ztml\ZtmlMap()`.
- **Keys.** Array keys and object property names become map keys and are
  checked for valid UTF-8 like string values; an invalid key throws
  `ZtmlDataError`. Integer array keys are cast to string.
- **Cycles.** Data that contains itself is an error, detected by tracking the
  current path (objects by identity, arrays by a temporary marker), not by a
  depth limit alone — with two references back to itself there are 2^depth
  paths. The same object/array in several places is allowed and binds once.
  Every object remembered during a conversion is kept alive until it finishes,
  so PHP cannot reuse its `spl_object_id` for a later object (the temporary a
  `jsonSerialize()` returns is freed right after it is bound).
- **Depth limit.** Binding recurses at most `Host::MAX_DEPTH` (1024) levels; a
  deeper finite value throws `ZtmlDataError`. `Json::decode` has the same
  documented nesting limit.

The conformance suite does not cover host binding; `php/tests/engine` tests it.

## Once, push and stack (§5.7)

- **`data-zt-once="key"`** renders an element only the first time its key is used
  in a host render; later elements with that key have their unit removed and
  nothing on them or in them is evaluated. It comes after the loop and condition
  (§5.2): a false condition does not use the key, and a skipped element's branch
  still counts as taken (a following `elsif`/`else` is not rendered). Keys are
  `block_name`s, case-sensitive, shared by all files, and fresh per host render.
- **`data-zt-push="name"`** (on a `<template>`) renders its content with the
  variables of its place and adds it to the stack instead of the output; a nested
  push is added first. **`data-zt-stack="name"`** (on a `<template>`, body must be
  whitespace, even without its end tag) outputs everything pushed to that name in
  the whole render — also
  pushes after it, in other files and in slots — replacing its unit; the first
  rendered one wins, later ones output nothing. A stack reached inside a running
  push is a render `invalid-directive`.
- **Moved markup stays out of foreign/raw places (§6.2).** `data-zt-render`,
  `data-zt-slot`, `data-zt-push` and `data-zt-stack` are an `invalid-directive`
  **on or anywhere inside** an open `<noscript>`, `<svg>` or `<math>` element, also
  in a `foreignObject`: the markup was checked for the place it is written, not the
  place it is output. To reuse an icon, put its whole `<svg>` in the file or snippet.
- **Left-over stacks.** Something pushed to a stack that is never rendered (a host
  block render, or a misspelled name) is returned next to the output by
  `renderResult()`, by name in the order they first got non-empty content
  (empty-only stacks left out). `render()` throws `LogicException` rather than drop
  them silently; when none are left over it returns the plain output string. On a
  render error there is no output and no stacks.

## Template rules added at `e6dd533`

- **Matching end tags (§5.2, §6.2).** A `noscript`, `svg` or `math` element and
  every non-void element inside it that doesn't close itself needs a matching, properly
  nested end tag, exactly as in directive elements; a mismatched end tag and an
  unclosed one are `syntax-error`s. `<noscript/>` is a `syntax-error` at the `/`
  everywhere. Browsers can end these elements somewhere else than ztml, so the tags
  have to agree.
- **Raw text in SVG/MathML (§6.2).** The raw text elements (`script`, `style`, …)
  are not special inside an open `svg` or `math`, also in a `foreignObject`: a `<`
  that starts markup in their content is a `syntax-error`.
- **Nesting limit (§5.4, §7.2).** At most 100 of `(`, `[`, `{` and `not` may be open
  inside each other in one expression (values, groups, ranges and lookups all
  count); the 101st is a `syntax-error` at its first character. A
  `data-zt-json-merge` body counts its opening `{` as the first level and rejects a
  `{` or `[` inside 100 others. The limit is checked while parsing, so very deep
  input is an error, never a crash.
- **Byte order mark (§6).** A U+FEFF at the start of a file (also a rendered one) is
  ignored: not output, and columns are counted without it. Elsewhere it is ordinary.

## Template rules added at `8f398fe`

- **`/>` (§5.2).** It closes `svg` and `math`, and elements directly in their graphics or
  formulas. It doesn't close anything in a place where HTML can be inside them, such as a
  `foreignObject`, `desc` or `mtext`, because browsers read `/>` differently there.
- **`<frameset>` (§6.2)** is always a `syntax-error`. Browsers ignore most tags in it.
- **UTF-8 (§6).** A file that isn't valid UTF-8 is a `syntax-error` at the first bad byte.
- **End tags (§5.2, §5.7).** A mistake in the end tag after `data-zt-html` or
  `data-zt-stack` is reported at the mistake.

## Links, assets and translations (§10)

Core ztml provides three host-supplied filters: `url`, `asset` and `t`. Build
dynamic paths with `join: '/'` and `url_encode` before `| url`:

```html
<link rel="stylesheet" href="{{ '/app.css' | asset }}">
<a href="{{ ['/posts', (post.slug | url_encode)] | join: '/' | url }}">{{ 'Blog.read' | t }}</a>
<p>{{ 'Blog.welcome' | t: { name: user.name } }}</p>
```

Keys and placeholder style (`:name` or `{name}`) come from the app's `t` function,
not from ztml.

With `Ztml\Views`, pass `filters` last (after `plugins`):

```php
$views = new Ztml\Views('/app/views', '/app/writable/ztml', ['user' => $user], filters: [
    // site_url($path) would decode %2F and %26 in the path.
    'url' => static fn(string $path): string => rtrim(site_url(), '/') . $path,
    'asset' => static fn(string $path): string => base_url($path),
    't' => static fn(string $text, array $params): string => lang($text, $params),
]);
```

```php
// app/Language/en/Blog.php
return [
    'read' => 'Read',
    'welcome' => 'Welcome back, {name}!',
];
```

With the lower-level API, enable filter names when compiling and pass callables
on each render (functions are never retained or constant-folded; missing ones
fail before rendering starts, and extra ones for unenabled filters are ignored):

```php
$t = Ztml::compile($templateString, filters: ['url', 'asset', 't']);
echo Ztml::render($t, $hostData, filters: ['url' => $urlFn, 'asset' => $assetFn, 't' => $tFn]);
```

A thrown `\Exception` becomes a `ZtmlError` with code `value-error` preserving
the original via `$e->getPrevious()`; PHP `\Error`s are never caught. Other
custom filters (such as `route`) are not supported and raise `unknown-filter`.

## Running the conformance suite

```sh
php php/tests/run.php            # all groups
php php/tests/run.php lookup     # one group
```

The runner reads files as raw bytes, decodes `data.json` with `Ztml\Json` (the
decoder users get), compiles each case as the path `template` with
`Ztml::compileFile` (the entry comes from the case-folder loader, confined by a
realpath check), reads `app.json` for `$app` and `meta.json` for the mode and an
optional `block`, renders with `Ztml::renderResult`, compares output bytes or the
`"code line:column"` error form (with a file path when the error is in another
file), and compares the left-over stacks with `expected-stacks.json` — failing if
stacks are left without that file. It fails if it finds no cases, prints
passed/failed counts per group, and exits non-zero if any case fails.

Beyond the suite, engine tests cover host binding (§4.2), files, the entry path
and the loader contract, `$app`, blocks, slots, JSON scripts, `data-zt-once`,
`data-zt-push`/`data-zt-stack` and the `renderResult` API, re-rendering one
compiled template with different data (including once and stacks, so nothing stays
in the template), and random input with all directives that must never raise a PHP
error or warning. They also cover the `e6dd533` rules: the expression/json-merge
nesting limit and that very deep input (3 MB of `[`, 60,000 nested brackets) is an
error and never crashes PHP; 7 MB of text in the filters within 128 MB; numbers
with any `precision` setting; linear compile time for big templates; linear time for a 1 MB attribute/URL value, `uniq` on
50,000 maps and 10,000 `{{ x }}&amp;`; an attribute without a value in a
`<noscript>`; and `</ſcript>` (U+017F) not being an end tag:

```sh
php php/tests/engine/run.php
```

Regression tests for every example in the slice 1–6 review and the T1/T2, R1–R3 and
U1–U5 fixes live in `php/tests/review.php`:

```sh
php php/tests/review.php
```

All three runners turn PHP warnings/notices into exceptions so an engine bug
cannot hide behind a warning.

## Layout

| Path | What |
|---|---|
| `composer.json` | the package `0builddotdev/ztml` |
| `ztml.php` | autoloader for use without Composer |
| `src/` | public API (`Views.php`, `Ztml.php`, `Cache.php`) and engine, small files by topic, comments name spec sections |
| `tests/run.php` | conformance runner |
| `tests/engine/` | engine tests beyond the suite (host binding, re-render, random) |
| `tests/review.php` | regression tests for the slice 1–6 review examples |
| `tools/` | committed generators (Unicode tables) |
| `STATUS.md` | progress, exact pass counts |
| `GAPS.md` | spec gaps found |
