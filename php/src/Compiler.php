<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Compile (§3): scan the template, parse every expression, and report the
 * compile error with the earliest position — all without any data. The result
 * is a CompiledTemplate that holds no data and can be rendered many times.
 */
final class Compiler
{
    public static function compile(Source $src): CompiledTemplate
    {
        $scanner = new Scanner($src);
        $res = $scanner->scan();
        $tokens = $res['tokens'];
        $errors = $res['errors'];
        $props = $res['props'];

        // Parse every interpolation (§5.4), attaching its AST and start offset.
        foreach ($tokens as &$token) {
            if ($token['kind'] === 'text') {
                foreach ($token['parts'] as &$part) {
                    if ($part['kind'] === 'interp') {
                        self::parseInterp($part, $props, $errors);
                    }
                }
                unset($part);
            } elseif ($token['kind'] === 'start') {
                foreach ($token['interps'] as &$interp) {
                    self::parseInterp($interp, $props, $errors);
                }
                unset($interp);
            }
        }
        unset($token);

        // Attribute escaping checks (§8.2–8.4): compile-time invalid-interpolation
        // and URL prefix decisions, plus attrvalue spans for render-time checks.
        foreach ($tokens as &$token) {
            if ($token['kind'] === 'start') {
                self::attributePass($token, $src, $errors);
            }
        }
        unset($token);

        if ($errors !== []) {
            usort($errors, static fn(array $a, array $b): int => $a['offset'] <=> $b['offset']);
            $first = $errors[0];
            throw $src->error($first['code'], $first['offset'], $first['message']);
        }

        // Statement comments are removed with their unit (§5.2, §5.3).
        $removed = [];
        foreach ($tokens as $token) {
            if ($token['kind'] === 'comment' && $token['statement']) {
                $removed[] = [$token['unitStart'], $token['unitEnd']];
            }
        }
        usort($removed, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        $ast = [];
        foreach ($tokens as $token) {
            switch ($token['kind']) {
                case 'text':
                    foreach ($token['parts'] as $part) {
                        if ($part['kind'] === 'raw') {
                            self::addRaw($ast, $part['start'], $part['end'], $removed);
                        } else {
                            $ast[] = self::interpNode($part);
                        }
                    }
                    break;
                case 'comment':
                    if (!$token['statement']) {
                        self::addRaw($ast, $token['start'], $token['end'], $removed);
                    }
                    break;
                case 'decl':
                case 'end':
                    self::addRaw($ast, $token['start'], $token['end'], $removed);
                    break;
                case 'start':
                    $events = [];
                    foreach ($token['spans'] as $span) {
                        $events[] = ['start' => $span['start'], 'end' => $span['end'], 'span' => $span];
                    }
                    foreach ($token['interps'] as $interp) {
                        if (!isset($token['consumed'][$interp['start']])) {
                            $events[] = ['start' => $interp['start'], 'end' => $interp['end'], 'interp' => $interp];
                        }
                    }
                    usort($events, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);
                    $cursor = $token['start'];
                    foreach ($events as $event) {
                        if ($event['start'] > $cursor) {
                            self::addRaw($ast, $cursor, $event['start'], $removed);
                        }
                        if (isset($event['span'])) {
                            $ast[] = [
                                'kind' => 'attrvalue', 'check' => $event['span']['check'],
                                'renderCheck' => $event['span']['renderCheck'], 'parts' => $event['span']['parts'],
                            ];
                        } else {
                            $ast[] = self::interpNode($event['interp']);
                        }
                        $cursor = $event['end'];
                    }
                    if ($cursor < $token['end']) {
                        self::addRaw($ast, $cursor, $token['end'], $removed);
                    }
                    break;
            }
        }
        return new CompiledTemplate($src, $ast, $props);
    }

    private static function parseInterp(array &$interp, ?array $props, array &$errors): void
    {
        $expr = new Expr($interp['chars'], $interp['offsets'], $interp['exprEnd'], $props);
        $r = $expr->parse();
        $interp['node'] = $r['node'];
        $interp['off'] = $r['startOff'];
        foreach ($r['errors'] as $e) {
            $errors[] = $e;
        }
    }

    private static function interpNode(array $interp): array
    {
        return [
            'kind' => 'interp', 'node' => $interp['node'], 'off' => $interp['off'],
            'attrName' => $interp['attrName'],
        ];
    }

    /**
     * Classify each attribute (§8.2), record compile-time invalid-interpolation
     * errors (§8.2 srcdoc/animate, §8.3 URL prefix), and build attrvalue spans
     * for URL/CSS render-time checks. Interpolations inside a span are marked
     * consumed so they are not also emitted flat.
     */
    private static function attributePass(array &$token, Source $src, array &$errors): void
    {
        $spans = [];
        $consumed = [];
        $text = $src->text;
        foreach ($token['attrs'] as $attr) {
            if (!$attr['hasEquals'] || $attr['quote'] === '') {
                continue;
            }
            $vs = $attr['valueStart'];
            $ve = $attr['valueEnd'];
            $attrInterps = [];
            foreach ($token['interps'] as $interp) {
                if ($interp['start'] >= $vs && $interp['end'] <= $ve) {
                    $attrInterps[] = $interp;
                }
            }
            if ($attrInterps === []) {
                continue;
            }
            $check = AttributeCheck::classify($attr['name'], $token['lname']);
            if ($check === 'srcdoc' || $check === 'animate') {
                $errors[] = ['code' => 'invalid-interpolation', 'offset' => $attrInterps[0]['start'],
                    'message' => '{{ }} not allowed in ' . $attr['name']];
                continue;
            }
            if ($check === 'url') {
                $first = $attrInterps[0];
                $prefix = substr($text, $vs, $first['start'] - $vs);
                $amps = [];
                for ($k = 0; $k < strlen($prefix); $k++) {
                    if ($prefix[$k] === '&') {
                        $amps[$k] = true;
                    }
                }
                $result = AttributeCheck::detectScheme($prefix, $amps);
                if (AttributeCheck::prefixInvalid($result)) {
                    $errors[] = ['code' => 'invalid-interpolation', 'offset' => $first['start'],
                        'message' => 'javascript or unclear URL scheme before {{ }}'];
                    continue;
                }
                $spans[] = [
                    'start' => $vs, 'end' => $ve, 'check' => 'url',
                    'renderCheck' => AttributeCheck::prefixNeedsRenderCheck($result),
                    'parts' => self::spanParts($vs, $ve, $attrInterps),
                ];
                foreach ($attrInterps as $interp) {
                    $consumed[$interp['start']] = true;
                }
            } elseif ($check === 'css') {
                $spans[] = [
                    'start' => $vs, 'end' => $ve, 'check' => 'css', 'renderCheck' => false,
                    'parts' => self::spanParts($vs, $ve, $attrInterps),
                ];
                foreach ($attrInterps as $interp) {
                    $consumed[$interp['start']] = true;
                }
            }
            // 'js' (§8.5) is handled in slice 6; 'none' stays flat HTML escaping.
        }
        $token['spans'] = $spans;
        $token['consumed'] = $consumed;
    }

    /** Raw runs and interpolations inside an attribute value span. */
    private static function spanParts(int $vs, int $ve, array $interps): array
    {
        $parts = [];
        $cursor = $vs;
        foreach ($interps as $interp) {
            if ($interp['start'] > $cursor) {
                $parts[] = ['kind' => 'raw', 'start' => $cursor, 'end' => $interp['start']];
            }
            $parts[] = $interp;
            $cursor = $interp['end'];
        }
        if ($cursor < $ve) {
            $parts[] = ['kind' => 'raw', 'start' => $cursor, 'end' => $ve];
        }
        return $parts;
    }

    /** Add raw bytes, subtracting any removed unit ranges. */
    private static function addRaw(array &$ast, int $a, int $b, array $removed): void
    {
        $cur = $a;
        foreach ($removed as [$rs, $re]) {
            if ($re <= $cur) {
                continue;
            }
            if ($rs >= $b) {
                break;
            }
            if ($rs > $cur) {
                $ast[] = ['kind' => 'raw', 'start' => $cur, 'end' => $rs];
            }
            $cur = max($cur, $re);
            if ($cur >= $b) {
                break;
            }
        }
        if ($cur < $b) {
            $ast[] = ['kind' => 'raw', 'start' => $cur, 'end' => $b];
        }
    }
}
