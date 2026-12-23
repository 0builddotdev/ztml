# ztml for PHP

A PHP engine for the [ztml](../README.md) template language, written from
[SPEC.md](../SPEC.md) alone. It implements **ztml spec 0.3.0-draft at commit
`4a88624`** (`Ztml\Ztml::SPEC_VERSION` / `SPEC_COMMIT`) and passes all 913
conformance cases.

- PHP 8.5, `declare(strict_types=1)`.
- No Composer packages, no template or HTML parser library. The HTML scanner
  (§6) is written by hand so original bytes are preserved.
- Compile first, then render. All compile errors are found without any data; a
  compiled template holds no data and can be rendered many times, concurrently.

## Extensions

Core PHP is used (PCRE is always available). The `round` filter (§5.5) needs
exact decimal arithmetic on a double's exact value and uses **bcmath**.
`intl`/`mbstring` are deliberately *not* used for case mapping: §5.5 pins
Unicode 17.0, and the tables are generated from the official Unicode 17.0 data
files (generator committed under `php/tools`).

## Public API

```php
require 'php/ztml.php';               // registers the Ztml\ autoloader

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
// The entry path must be a valid §5.6 file path (no #block): an invalid path
// throws InvalidArgumentException, a missing entry file RuntimeException.

// $app (§4.7): register keys at compile, supply values per render.
$t = Ztml::compile($templateString, ['user']);
echo Ztml::render($t, $hostData, 'strict', ['user' => $currentUser]);

// Render one fragment/snippet of the entry with the data as its inputs (§5.6).
echo Ztml::render($t, $hostData, 'strict', [], 'post-row');

Ztml::SPEC_VERSION;                   // "0.3.0-draft"
Ztml::SPEC_COMMIT;                    // "4a88624" (the suite commit for a draft)
Ztml::decodeJson($jsonString);        // the ztml JSON decoder (§4.1)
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
| other object | `map` of its public properties; with none it is an error unless it is a `stdClass` |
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
- **Depth limit.** Binding recurses at most `Host::MAX_DEPTH` (1024) levels; a
  deeper finite value throws `ZtmlDataError`. `Json::decode` has the same
  documented nesting limit.

The conformance suite does not cover host binding; `php/tests/engine` tests it.

## Custom filters

Core ztml does not define `asset`, `route` or `t` (§5.5); calling them without
host registration raises `unknown-filter`. Templates using custom filters are
not portable. (Host filter registration is not implemented yet.)

## Running the conformance suite

```sh
php php/tests/run.php            # all groups
php php/tests/run.php lookup     # one group
```

The runner reads files as raw bytes, decodes `data.json` with `Ztml\Json` (the
decoder users get), compiles each case as the path `template` with
`Ztml::compileFile` (the entry comes from the case-folder loader, confined by a
realpath check), reads `app.json` for `$app` and `meta.json` for the mode and an
optional `block`, compares output bytes or the `"code line:column"` error form
(with a file path when the error is in another file), fails if it finds no cases,
prints passed/failed counts per group, and exits non-zero if any case fails.

Beyond the suite, engine tests cover host binding, files, the entry path and the
loader contract (`compileFile`, a site file named `template`, loader returning
`false`, missing entry, invalid entry paths), `$app`, blocks, slots and JSON
scripts, re-rendering one compiled template with different data, and random
input that must never raise a PHP error or warning:

```sh
php php/tests/engine/run.php
```

Regression tests for every example in the slice 1–6 review live in
`php/tests/review.php`:

```sh
php php/tests/review.php
```

All three runners turn PHP warnings/notices into exceptions so an engine bug
cannot hide behind a warning.

## Layout

| Path | What |
|---|---|
| `ztml.php` | public API + autoloader |
| `src/` | engine, small files by topic, comments name spec sections |
| `tests/run.php` | conformance runner |
| `tests/engine/` | engine tests beyond the suite (host binding, re-render, random) |
| `tests/review.php` | regression tests for the slice 1–6 review examples |
| `tools/` | committed generators (Unicode tables) |
| `STATUS.md` | progress, exact pass counts |
| `GAPS.md` | spec gaps found |
