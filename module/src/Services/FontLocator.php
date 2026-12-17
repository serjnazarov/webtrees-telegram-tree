<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Services;

/**
 * Где взять шрифт DejaVu Sans: сначала системные пути (Linux-хостинги),
 * затем встроенная копия в module/fonts/DejaVuSans.ttf.
 *
 * Путь один для всех рендеров и для диагностики в админке, чтобы на другом
 * хостинге не оставаться с жёстко прописанным /usr/share/fonts/truetype/dejavu.
 */
final class FontLocator
{
    public static function path(): string
    {
        static $cached = null;

        if ($cached !== null) {
            return $cached;
        }

        $moduleDir = dirname(__DIR__, 2);

        $candidates = [
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            '/usr/share/fonts/dejavu/DejaVuSans.ttf',
            '/usr/share/fonts/dejavu-sans/DejaVuSans.ttf',
            '/usr/share/fonts/TTF/DejaVuSans.ttf',
            '/usr/local/share/fonts/DejaVuSans.ttf',
            '/usr/local/share/fonts/dejavu/DejaVuSans.ttf',
            $moduleDir . '/fonts/DejaVuSans.ttf',
        ];

        foreach ($candidates as $candidate) {
            if (is_readable($candidate)) {
                $cached = $candidate;

                return $cached;
            }
        }

        $cached = '';

        return $cached;
    }

    public static function bundledPath(): string
    {
        return dirname(__DIR__, 2) . '/fonts/DejaVuSans.ttf';
    }

    public static function isBundled(string $path): bool
    {
        return $path !== '' && realpath($path) === realpath(self::bundledPath());
    }

    public static function svgFamily(): string
    {
        return 'DejaVu Sans, sans-serif';
    }
}
