<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Render;

use Imagick;
use ImagickDraw;
use Nazarov\Webtrees\Module\TelegramTree\Services\FontLocator;
use RuntimeException;

/**
 * Общие примитивы для новых рендеров (схема родства, инфографика):
 * перенос текста по метрикам шрифта, экранирование XML и SVG -> PNG через Imagick.
 */
final class SvgCanvas
{
    public const FONT_PATH = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';

    public static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /**
     * Перенос по словам с настоящими метриками шрифта.
     *
     * @return list<string>
     */
    public static function wrap(string $text, int $maxWidth, int $fontSize, int $maxLines = 3): array
    {
        $fontPath = FontLocator::path();

        if ($fontPath === '') {
            return [mb_substr($text, 0, max(1, (int) ($maxWidth / max(1, $fontSize / 2))))];
        }

        $draw    = new ImagickDraw();
        $draw->setFont($fontPath);
        $draw->setFontSize($fontSize);
        $metrics = new Imagick();
        $words   = preg_split('/\s+/u', trim($text)) ?: [];
        $lines   = [];
        $current = '';

        foreach ($words as $word) {
            $candidate = $current === '' ? $word : $current . ' ' . $word;
            $width     = (float) $metrics->queryFontMetrics($draw, $candidate)['textWidth'];

            if ($width <= $maxWidth || $current === '') {
                $current = $candidate;
                continue;
            }

            $lines[] = $current;
            $current = $word;

            if (count($lines) === $maxLines) {
                break;
            }
        }

        if ($current !== '' && count($lines) < $maxLines) {
            $lines[] = $current;
        }

        $metrics->clear();
        $draw->clear();

        return $lines === [] ? [''] : array_slice($lines, 0, $maxLines);
    }

    /**
     * @return array{path:string,width:int,height:int}
     */
    public static function rasterize(string $svg, string $background = '#ffffff'): array
    {
        $image = new Imagick();
        $image->setBackgroundColor(new \ImagickPixel($background));
        // setResolution(144) не вызываем: librsvg умножил бы растр на 1.5.
        $image->readImageBlob($svg);
        $image->setImageFormat('png32');
        $image->stripImage();

        $path = sys_get_temp_dir() . '/telegram-tree-' . bin2hex(random_bytes(6)) . '.png';

        if ($image->writeImage($path) !== true) {
            $image->clear();
            throw new RuntimeException('Не удалось сохранить PNG.');
        }

        $width  = $image->getImageWidth();
        $height = $image->getImageHeight();
        $image->clear();

        return ['path' => $path, 'width' => $width, 'height' => $height];
    }
}
