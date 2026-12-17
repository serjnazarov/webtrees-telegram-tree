<?php

declare(strict_types=1);

/**
 * Minimal PSR-4 autoloader for this module.
 *
 * Files are loaded only from this module's src/ directory; nothing outside is
 * touched. A class name that does not start with the module prefix is ignored,
 * so webtrees' own autoloader keeps working as usual.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'Nazarov\\Webtrees\\Module\\TelegramTree\\';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file     = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';

    if (is_file($file)) {
        require_once $file;
    }
});
