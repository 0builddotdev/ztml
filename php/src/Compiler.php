<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Compile (§3, §5.6): scan each file (§6), build its directive tree (§5.2) and
 * parse every expression (§5.4), all without any data. A template includes every
 * file it renders, loaded breadth-first; files may render each other. Compile
 * errors are ordered in two phases (§5.6): first each file's own errors in file
 * order, then the block-target checks (unknown-block, missing-input,
 * unknown-input, unknown-slot) and the file-run-into checks. The result holds no
 * data and can be rendered many times.
 */
final class Compiler
{
    /** Rank of the §5.6 step-2 codes at one position (earlier wins). */
    private const TARGET_RANK = [
        'unknown-block' => 0, 'missing-input' => 1, 'unknown-input' => 2,
        'unknown-slot' => 3, 'syntax-error' => 4,
    ];

    /**
     * Compile the entry template and every file it renders. $loader maps a file
     * path to its template text (or null when the file does not exist). With
     * $entryPath the entry is the file at that path (already loaded by the
     * caller) and a target naming it means the entry; without it the entry is a
     * pathless string that no target can name — "template" goes to the loader
     * like any other path (review M3). Without a loader no other file can be
     * read. With $cache, files that didn't change aren't compiled again; the
     * checks between files (step 2) always run.
     */
    public static function compile(Source $entrySrc, array $appKeys = [], ?callable $loader = null, ?string $entryPath = null, ?Cache $cache = null, array $plugins = [], array $filters = []): CompiledTemplate
    {
        [$pluginList, $pluginOnSet, $pluginSig] = PluginRunner::validateAll($plugins);
        $hostFilters = Filters::normalizeHostFilterNames($filters);
        $files = [];
        $order = [];
        $entry = self::cachedFile($entrySrc, $appKeys, $cache, $pluginList, $pluginOnSet, $pluginSig, $hostFilters);
        // '' is not a valid path, so a pathless entry can never be named by a
        // target; with a path, the entry is registered under it like any file.
        $entryKey = $entryPath ?? '';
        $entry['path'] = $entryPath ?? 'template';
        $files[$entryKey] = $entry;
        $order[] = $entryKey;

        // Breadth-first: the template, then the files its data-zt-renders and
        // @layout name from left to right (§5.6), then the files those name,
        // and so on. Each file counts once. An @layout stands before all
        // output, so its file comes before the renders' files (review M2).
        // Ordering by the position where each target is named keeps the
        // left-to-right rule even when an @layout is misplaced after output.
        $queue = [$entryKey];
        while ($queue !== []) {
            $path = array_shift($queue);
            $targets = [];
            foreach ($files[$path]['renders'] as $r) {
                $targets[] = ['off' => $r['start'], 'target' => $r['target']];
            }
            if ($files[$path]['layout'] !== null) {
                $targets[] = ['off' => $files[$path]['layout']['atOffset'], 'target' => $files[$path]['layout']['target']];
            }
            usort($targets, static function (array $a, array $b): int {
                return $a['off'] <=> $b['off'];
            });
            foreach ($targets as $tg) {
                $t = $tg['target'];
                if ($t['kind'] !== 'file') {
                    continue;
                }
                $fp = $t['path'];
                if (array_key_exists($fp, $files)) {
                    continue;
                }
                // A target naming the entry is already in $files (checked
                // above), so the loader is only asked for other files.
                $text = self::load($loader, $fp);
                if ($text === null) {
                    $files[$fp] = null; // missing file: skipped in step 1, unknown-block in step 2
                    continue;
                }
                $fd = self::cachedFile(new Source($text, $fp), $appKeys, $cache, $pluginList, $pluginOnSet, $pluginSig, $hostFilters);
                $fd['path'] = $fp;
                $files[$fp] = $fd;
                $order[] = $fp;
                $queue[] = $fp;
            }
        }

        // Step 1: each file's own errors, in file order. The first file with an
        // error decides; within a file the earliest position wins (§3).
        foreach ($order as $path) {
            $fd = $files[$path];
            if ($fd !== null && $fd['ownError'] !== null) {
                throw self::fileError($fd, $fd['ownError']);
            }
        }

        // Which files run into what follows them (§5.6): a file rendered as a whole
        // by a data-zt-render/@layout without a #block, or a file that has @layout.
        $renderedWhole = [];
        foreach ($order as $path) {
            $fd = $files[$path];
            if ($fd === null) {
                continue;
            }
            if ($fd['layout'] !== null || ($fd['hasPush'] ?? false)) {
                $renderedWhole[$path] = true;
            }
            $targets = [];
            foreach ($fd['renders'] as $r) {
                $targets[] = $r['target'];
            }
            if ($fd['layout'] !== null) {
                $targets[] = $fd['layout']['target'];
            }
            foreach ($targets as $t) {
                if ($t['kind'] === 'file' && $t['block'] === null
                    && isset($files[$t['path']]) && $files[$t['path']] !== null) {
                    $renderedWhole[$t['path']] = true;
                }
            }
        }

        // Step 2: block-target and file-run-into checks, in the same file order.
        foreach ($order as $path) {
            $fd = $files[$path];
            if ($fd === null) {
                continue;
            }
            $errs = [];
            foreach ($fd['renders'] as $r) {
                foreach (self::resolveRender($r, $files, $fd) as $e) {
                    $errs[] = $e;
                }
            }
            if ($fd['layout'] !== null) {
                foreach (self::resolveLayout($fd, $files) as $e) {
                    $errs[] = $e;
                }
            }
            if (isset($renderedWhole[$path])) {
                if ($fd['unclosedCommentOff'] !== null) {
                    $errs[] = ['code' => 'syntax-error', 'offset' => $fd['unclosedCommentOff'],
                        'message' => 'unclosed comment in a rendered file'];
                }
                if ($fd['trailingLessOff'] !== null) {
                    $errs[] = ['code' => 'syntax-error', 'offset' => $fd['trailingLessOff'],
                        'message' => 'file ends with "<" in text'];
                }
            }
            if ($errs !== []) {
                usort($errs, static function (array $a, array $b): int {
                    $c = $a['offset'] <=> $b['offset'];
                    if ($c !== 0) {
                        return $c;
                    }
                    return (self::TARGET_RANK[$a['code']] ?? 9) <=> (self::TARGET_RANK[$b['code']] ?? 9);
                });
                throw self::fileError($fd, $errs[0]);
            }
        }

        return new CompiledTemplate($files, $order, $appKeys, $entryKey, $pluginList, $hostFilters);
    }

    /**
     * Ask the host loader for a file's text (§5.6). The contract is string or
     * null; anything else (e.g. false from file_get_contents) is a TypeError
     * naming the path, not an engine-internal error (review M3).
     */
    public static function load(?callable $loader, string $path): ?string
    {
        if ($loader === null) {
            return null;
        }
        $text = $loader($path);
        if ($text !== null && !is_string($text)) {
            throw new \TypeError('the loader must return a string or null for path "' . $path . '", got ' . get_debug_type($text));
        }
        return $text;
    }

    /**
     * compileFile through the cache. The result depends only on the file's text
     * and $appKeys, so 'src' (which has the path) is left out of what is stored.
     * A file with an error of its own isn't stored.
     */
    private static function cachedFile(Source $src, array $appKeys, ?Cache $cache, array $plugins = [], array $pluginOnSet = [], array $pluginSig = [], array $hostFilters = []): array
    {
        $file = $cache?->get($src->text, $appKeys, $pluginSig, $hostFilters);
        if ($file === null) {
            $file = self::compileFile($src, $appKeys, $plugins, $pluginOnSet, $hostFilters);
            unset($file['src']);
            if ($file['ownError'] === null) {
                $cache?->set($src->text, $appKeys, $file, $pluginSig, $hostFilters);
            }
        }
        return ['src' => $src] + $file;
    }

    /**
     * Compile one file by itself (§5.6 step 1): scan, build the tree, parse every
     * expression. Returns the file data with its earliest own error (or null).
     */
    public static function compileFile(Source $src, array $appKeys = [], array $plugins = [], array $pluginOnSet = [], array $hostFilters = []): array
    {
        $valid = Utf8::validLength($src->text);
        if ($valid < strlen($src->text)) {
            // Such a file can't be read, and this is its only error (§6). The checks
            // for the whole set of files (§5.6) still see a file, an empty one.
            $file = self::compileFile(new Source('', $src->path), $appKeys, $plugins, $pluginOnSet, $hostFilters);
            $file['src'] = $src;
            $file['ownError'] = ['code' => 'syntax-error', 'offset' => $valid, 'message' => 'the file is not valid UTF-8'];
            return $file;
        }
        $scanner = new Scanner($src);
        $res = $scanner->scan();
        $builder = new TreeBuilder($src, $res['tokens'], $scanner, $res['props'], $res['aborted'], $res['breakOff'], $appKeys, $res['open'], $plugins, $pluginOnSet, $hostFilters);
        $tree = $builder->build();

        $errors = array_merge($res['errors'], $tree['errors']);
        usort($errors, [self::class, 'compareOwn']);

        // Organize slots by owner (block name, '' for the file) and fills by their
        // render/layout target, so the checks and the renderer can look them up.
        $slotsByOwner = [];
        foreach ($tree['slots'] as $s) {
            $owner = $s['owner'] ?? '';
            $sname = $s['name'] ?? '';
            $slotsByOwner[$owner][$sname][] = $s;
        }
        $blocks = $tree['blocks'];
        foreach ($blocks as $name => &$b) {
            $b['slots'] = $slotsByOwner[$name] ?? [];
        }
        unset($b);
        $fillsByTarget = [];
        foreach ($tree['fills'] as $f) {
            $key = $f['target'] === null ? 'layout' : (string) $f['target'];
            $fillsByTarget[$key][$f['name']] = $f;
        }
        return [
            'src' => $src, 'ast' => $tree['nodes'], 'props' => $tree['props'],
            'blocks' => $blocks, 'renders' => $tree['renders'],
            'slotsByOwner' => $slotsByOwner, 'fillsByTarget' => $fillsByTarget,
            'layout' => $tree['layout'],
            'hasPush' => $tree['hasPush'],
            'ownError' => $errors[0] ?? null, 'appKeys' => $appKeys,
            'unclosedCommentOff' => $res['unclosedCommentOff'], 'trailingLessOff' => $res['trailingLessOff'],
        ];
    }

    /** Order own errors by position, then the §3/§6.3/§5.2 same-position rules. */
    private static function compareOwn(array $a, array $b): int
    {
        $c = $a['offset'] <=> $b['offset'];
        if ($c !== 0) {
            return $c;
        }
        // At one {{ the place/safety check is decided before the content (§6.3,
        // §8.5; review A2/F2), so invalid-interpolation beats syntax-error.
        if ($a['code'] === 'invalid-interpolation' && $b['code'] === 'syntax-error') {
            return -1;
        }
        if ($b['code'] === 'invalid-interpolation' && $a['code'] === 'syntax-error') {
            return 1;
        }
        // Directive validity is checked before the directive's = and value
        // (§5.2; review H5), so invalid-directive beats a value syntax-error.
        if ($a['code'] === 'invalid-directive' && $b['code'] === 'syntax-error') {
            return -1;
        }
        if ($b['code'] === 'invalid-directive' && $a['code'] === 'syntax-error') {
            return 1;
        }
        return 0;
    }


    /**
     * Resolve one data-zt-render target (§5.6 step 2) and check its inputs, fills
     * and content. Returns the target errors (unknown-block / missing-input /
     * unknown-input / unknown-slot) with their positions.
     */
    private static function resolveRender(array $r, array $files, array $fd): array
    {
        $resolved = self::resolveTarget($r['target'], $files, $fd, $r['targetOff']);
        if (isset($resolved['error'])) {
            return [$resolved['error']];
        }
        $errs = self::checkInputs($r['inputs'], $resolved['inputs'], $r['targetOff']);
        $fills = $fd['fillsByTarget'][(string) $r['start']] ?? [];
        foreach (self::checkSlotsFills($fills, $resolved['slots'], $r['targetOff'], $r['contentEmpty']) as $e) {
            $errs[] = $e;
        }
        return $errs;
    }

    /** Resolve a file's @layout target and check its inputs, fills and content. */
    private static function resolveLayout(array $fd, array $files): array
    {
        $layout = $fd['layout'];
        $resolved = self::resolveTarget($layout['target'], $files, $fd, $layout['targetOff']);
        if (isset($resolved['error'])) {
            return [$resolved['error']];
        }
        $errs = self::checkInputs($layout['inputs'], $resolved['inputs'], $layout['targetOff']);
        $fills = $fd['fillsByTarget']['layout'] ?? [];
        foreach (self::checkSlotsFills($fills, $resolved['slots'], $layout['targetOff'], $layout['contentEmpty']) as $e) {
            $errs[] = $e;
        }
        return $errs;
    }

    /**
     * Resolve a target to its inputs and slots, or an unknown-block error. A local
     * name is a block in the same file; a path is a file, optionally #block.
     */
    private static function resolveTarget(array $t, array $files, array $fd, int $off): array
    {
        if ($t['kind'] === 'local') {
            if (!isset($fd['blocks'][$t['name']])) {
                return ['error' => self::terr('unknown-block', $off, 'unknown block: ' . $t['name'])];
            }
            $b = $fd['blocks'][$t['name']];
            return ['inputs' => self::blockInputs($b), 'slots' => $b['slots']];
        }
        if (!isset($files[$t['path']]) || $files[$t['path']] === null) {
            return ['error' => self::terr('unknown-block', $off, 'unknown file: ' . $t['path'])];
        }
        $tf = $files[$t['path']];
        if ($t['block'] !== null) {
            if (!isset($tf['blocks'][$t['block']])) {
                return ['error' => self::terr('unknown-block', $off, 'unknown block: ' . $t['block'])];
            }
            $b = $tf['blocks'][$t['block']];
            return ['inputs' => self::blockInputs($b), 'slots' => $b['slots']];
        }
        return ['inputs' => self::fileInputs($tf), 'slots' => $tf['slotsByOwner'][''] ?? []];
    }

    /** missing-input / unknown-input for the inputs passed to a target (§5.6). */
    private static function checkInputs(array $passed, array $inputs, int $off): array
    {
        $errs = [];
        $declared = [];
        $requiredMissing = false;
        foreach ($inputs as $in) {
            $declared[$in['name']] = true;
            if (!$in['hasDefault']) {
                $found = false;
                foreach ($passed as $p) {
                    if ($p['name'] === $in['name']) {
                        $found = true;
                        break;
                    }
                }
                if (!$found) {
                    $requiredMissing = true;
                }
            }
        }
        if ($requiredMissing) {
            $errs[] = self::terr('missing-input', $off, 'a required input is not passed');
        }
        foreach ($passed as $p) {
            if (!isset($declared[$p['name']])) {
                $errs[] = self::terr('unknown-input', $p['off'], 'unknown input: ' . $p['name']);
            }
        }
        return $errs;
    }

    /**
     * Check the fills and content against the target's slots (§5.6): a fill must
     * name a slot the block has (unknown-slot at the fill name), every slot with
     * that name must pass each input the fill declares (unknown-input), and
     * non-empty content needs an unnamed slot (unknown-slot at the target).
     */
    private static function checkSlotsFills(array $fills, array $slots, int $targetOff, bool $contentEmpty): array
    {
        $errs = [];
        foreach ($fills as $name => $f) {
            if (!isset($slots[$name])) {
                $errs[] = self::terr('unknown-slot', $f['nameOff'], 'unknown slot: ' . $name);
                continue;
            }
            foreach ($f['inputs'] as $in) {
                foreach ($slots[$name] as $slot) {
                    $passes = false;
                    foreach ($slot['inputs'] as $si) {
                        if ($si['name'] === $in['name']) {
                            $passes = true;
                            break;
                        }
                    }
                    if (!$passes) {
                        $errs[] = self::terr('unknown-input', $in['off'], 'slot does not pass input: ' . $in['name']);
                        break;
                    }
                }
            }
        }
        if (!$contentEmpty && !isset($slots[''])) {
            $errs[] = self::terr('unknown-slot', $targetOff, 'content supplied but the block has no unnamed slot');
        }
        return $errs;
    }

    /** The inputs of a fragment/snippet block: a fragment's in-place values are
     *  not defaults, a snippet's values are (§5.6). */
    private static function blockInputs(array $b): array
    {
        $out = [];
        foreach ($b['inputs'] as $in) {
            $out[] = ['name' => $in['name'],
                'hasDefault' => $b['kind'] === 'snippet' && $in['expr'] !== null];
        }
        return $out;
    }

    /** The inputs of a whole file: its @props declarations (§5.3). */
    private static function fileInputs(array $tf): array
    {
        $out = [];
        if ($tf['props'] !== null) {
            foreach ($tf['props']['decls'] as $d) {
                $out[] = ['name' => $d['name'], 'hasDefault' => $d['default'] !== null];
            }
        }
        return $out;
    }

    private static function terr(string $code, int $off, string $msg): array
    {
        return ['code' => $code, 'offset' => $off, 'message' => $msg];
    }

    /** Raise an error located in a file, carrying its path (§3). */
    private static function fileError(array $fd, array $err): ZtmlError
    {
        return $fd['src']->error($err['code'], $err['offset'], $err['message']);
    }
}

