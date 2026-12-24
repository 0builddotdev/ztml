<?php

declare(strict_types=1);

/**
 * Loads ztml without Composer: require this file, then use Ztml\Views or
 * Ztml\Ztml. With Composer it isn't needed.
 */

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'Ztml\\')) {
        return;
    }
    $name = substr($class, 5);
    $file = __DIR__ . '/src/' . $name . '.php';
    if (is_file($file)) {
        require $file;
    }
});
