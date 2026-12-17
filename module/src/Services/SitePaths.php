<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Services;

/**
 * Пути для файлов поллера с хэшем сайта.
 *
 * sys_get_temp_dir() на шаред-хостинге общий для всех сайтов аккаунта, поэтому
 * имена lock/stop/log обязаны различаться между тестом и продом.
 */
final class SitePaths
{
    public static function hash(string $moduleDir): string
    {
        $real = realpath($moduleDir);

        return substr(md5($real === false ? $moduleDir : $real), 0, 12);
    }

    public static function tempFile(string $moduleDir, string $suffix): string
    {
        return sys_get_temp_dir() . '/telegram-tree-' . self::hash($moduleDir) . '-' . $suffix;
    }

    /**
     * Старое имя без хэша: нужно только чтобы не столкнуться с поллером,
     * запущенным до обновления кода.
     */
    public static function legacyTempFile(string $suffix): string
    {
        return sys_get_temp_dir() . '/telegram-tree-' . $suffix;
    }
}
