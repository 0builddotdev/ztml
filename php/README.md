# ztml for PHP

A PHP engine for the [ztml](../README.md) template language, written from
[SPEC.md](../SPEC.md) alone. It implements **ztml spec 0.1.0**
(`Ztml\Ztml::SPEC_VERSION`).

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

Ztml::SPEC_VERSION;                   // "0.1.0"
Ztml::decodeJson($jsonString);        // the ztml JSON decoder (§4.1)
```

`ZtmlError` carries `->errorCode` (the §3 code), `->errorLine`, `->errorColumn`
(1-based, columns count code points), and `->toCodeLineColumn()` returning
`"code line:column"`. (`errorLine`/`errorColumn` are named so because PHP's
`Exception` already declares `$line`.)

`Ztml::render` accepts any host value and binds it (§4.2); it must bind to a map.
`CompiledTemplate::render(ZtmlMap $data, string $mode)` renders already-bound
ztml data.

## Host binding (§4.2, PHP)

`Ztml\Host::bind` converts PHP values to ztml values:

| PHP | ztml |
|---|---|
| `array` with `array_is_list` true | `list` |
| any other `array` | `map` (keys cast to string, insertion order kept) |
| `JsonSerializable` | the bound result of `jsonSerialize()` |
| `DateTimeInterface` | ISO-8601 string (`DateTimeInterface::ATOM`) |
| other object | `map` of its public properties |
| `int` | `number` (float) |
| `float` | `number`; non-finite rejected |
| `string` | `string`; invalid UTF-8 rejected |
| `null`, `bool` | `nil`, `bool` |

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
decoder users get), compares output bytes or the `"code line:column"` error
form, fails if it finds no cases, prints passed/failed counts per group, and
exits non-zero if any case fails.

Beyond the suite, engine tests cover host binding, re-rendering one compiled
template with different data, and random input that must never raise a PHP
error or warning:

```sh
php php/tests/engine/run.php
```

## Layout

| Path | What |
|---|---|
| `ztml.php` | public API + autoloader |
| `src/` | engine, small files by topic, comments name spec sections |
| `tests/run.php` | conformance runner |
| `tests/engine/` | engine tests beyond the suite (host binding, re-render, random) |
| `tools/` | committed generators (Unicode tables) |
| `STATUS.md` | progress, exact pass counts |
| `GAPS.md` | spec gaps found |
