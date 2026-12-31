<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Render;

use Nazarov\Webtrees\Module\TelegramTree\Services\FontLocator;
use RuntimeException;

/**
 * Небольшой набор примитивов для растровых картинок модуля.
 *
 * Раньше схемы собирались в SVG и растеризовались через Imagick; на некоторых
 * хостингах его SVG-рендер ломается на тексте, а PHP Imagick ещё и течёт
 * нативным RSS при каждой отрисовке текста. Поэтому здесь всё рисуется сразу
 * средствами GD: фигуры — truecolor-примитивами, подписи — FreeType.
 *
 * Координаты всех методов — логические (как в старом SVG); на выходе они
 * умножаются на scaleX/scaleY и сдвигаются на originX/originY.
 */
final class GdCanvas
{
    /**
     * GD/FreeType трактует размер шрифта как пункты (96 dpi): 15 даёт ~20 px.
     * Логические размеры в рендерах заданы в пикселях, поэтому переводим 72/96.
     */
    private const PT_TO_PX = 0.75;

    private \GdImage $image;

    private bool $destroyed = false;

    /** @var array<string,int> */
    private array $colors = [];

    private string $font;

    private string $boldFont;

    /**
     * @param float $originX сдвиг логических координат по X (например, margin)
     * @param float $originY сдвиг логических координат по Y
     */
    public function __construct(
        private readonly int $width,
        private readonly int $height,
        string $background = '#ffffff',
        private readonly float $scaleX = 1.0,
        private readonly float $scaleY = 1.0,
        private readonly float $originX = 0.0,
        private readonly float $originY = 0.0,
    ) {
        if (!extension_loaded('gd') || !function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) {
            throw new RuntimeException('Расширение PHP GD с FreeType не установлено.');
        }

        $font = FontLocator::path();

        if ($font === '' || !is_file($font)) {
            throw new RuntimeException('Не найден шрифт DejaVu Sans.');
        }

        $this->font     = $font;
        $boldPath       = preg_replace('/\.ttf$/i', '-Bold.ttf', $font) ?? '';
        $this->boldFont = ($boldPath !== '' && is_file($boldPath)) ? $boldPath : $font;

        $image = imagecreatetruecolor($width, $height);

        if ($image === false) {
            throw new RuntimeException('Не удалось создать изображение.');
        }

        $this->image = $image;
        imageantialias($this->image, true);
        imagefilledrectangle($this->image, 0, 0, $width - 1, $height - 1, $this->color($background));
    }

    public function __destruct()
    {
        if (!$this->destroyed) {
            imagedestroy($this->image);
            $this->destroyed = true;
        }
    }

    public function width(): int
    {
        return $this->width;
    }

    public function height(): int
    {
        return $this->height;
    }

    public function line(float $x1, float $y1, float $x2, float $y2, string $color, float $width = 1.0): void
    {
        imagesetthickness($this->image, max(1, (int) round($width * $this->avgScale())));
        imageline($this->image, $this->px($x1), $this->py($y1), $this->px($x2), $this->py($y2), $this->color($color));
    }

    /**
     * @param list<array{0:float,1:float}> $points
     */
    public function polyline(array $points, string $color, float $width = 1.0): void
    {
        if (count($points) < 2) {
            return;
        }

        imagesetthickness($this->image, max(1, (int) round($width * $this->avgScale())));

        $colorId = $this->color($color);
        $prev    = $points[0];

        for ($i = 1, $n = count($points); $i < $n; $i++) {
            $next = $points[$i];
            imageline($this->image, $this->px($prev[0]), $this->py($prev[1]), $this->px($next[0]), $this->py($next[1]), $colorId);
            $prev = $next;
        }
    }

    public function roundedRect(
        float $x,
        float $y,
        float $w,
        float $h,
        float $radius,
        string $fill,
        string $stroke = '',
        float $strokeWidth = 0.0,
    ): void {
        $left   = $this->px($x);
        $top    = $this->py($y);
        $right  = $this->px($x + $w);
        $bottom = $this->py($y + $h);

        if ($right <= $left || $bottom <= $top) {
            return;
        }

        $r = max(0, (int) round($radius * min($this->scaleX, $this->scaleY)));
        $r = min($r, intdiv($right - $left, 2), intdiv($bottom - $top, 2));

        if ($r <= 0) {
            imagefilledrectangle($this->image, $left, $top, $right, $bottom, $this->color($fill));

            if ($stroke !== '' && $strokeWidth > 0) {
                $this->line($x, $y, $x + $w, $y, $stroke, $strokeWidth);
                $this->line($x + $w, $y, $x + $w, $y + $h, $stroke, $strokeWidth);
                $this->line($x + $w, $y + $h, $x, $y + $h, $stroke, $strokeWidth);
                $this->line($x, $y + $h, $x, $y, $stroke, $strokeWidth);
            }

            return;
        }

        $points = $this->roundedRectPoints($left, $top, $right, $bottom, $r);

        // PHP 8.1+ принимает у polygon плоский список координат; вложенные
        // пары PHP 8.3 трактует как две точки и заливка молча пропадает.
        $flat = [];

        foreach ($points as $point) {
            $flat[] = (int) round($point[0]);
            $flat[] = (int) round($point[1]);
        }

        imagefilledpolygon($this->image, $flat, $this->color($fill));

        if ($stroke !== '' && $strokeWidth > 0) {
            $this->strokeClosedPolygon($points, $stroke, $strokeWidth);
        }
    }

    /**
     * @param list<array{0:float,1:float}> $points closed automatically? no — caller passes points
     */
    public function polygon(array $points, string $color, float $strokeWidth = 1.0): void
    {
        if (count($points) < 2) {
            return;
        }

        $points[] = $points[0];
        $this->polyline($points, $color, $strokeWidth);
    }

    public function text(
        string $text,
        float $x,
        float $y,
        float $fontSize,
        string $fill,
        string $anchor = 'start',
        bool $bold = false,
    ): void {
        if ($text === '') {
            return;
        }

        $font   = $bold ? $this->boldFont : $this->font;
        $sizePx = max(1, (int) round($fontSize * $this->scaleY * self::PT_TO_PX));
        $xPx    = $this->px($x);
        $yPx    = $this->py($y);

        if ($anchor !== 'start') {
            $width = self::measurePx($text, $sizePx, $font);

            if ($anchor === 'middle') {
                $xPx -= (int) round($width / 2);
            } elseif ($anchor === 'end') {
                $xPx -= $width;
            }
        }

        imagettftext($this->image, $sizePx, 0, $xPx, $yPx, $this->color($fill), $font, $text);
    }

    /**
     * Текст с подгонкой размера под ширину: если не влезает, чуть уменьшаем
     * кегль, а в крайнем случае обрезаем с многоточием.
     */
    public function textFitted(
        string $text,
        float $x,
        float $y,
        float $fontSize,
        string $fill,
        float $maxWidth,
        string $anchor = 'start',
        bool $bold = false,
        float $minRatio = 0.7,
    ): void {
        if ($text === '') {
            return;
        }

        $font = $bold ? $this->boldFont : $this->font;
        $size = $fontSize;
        $min  = $fontSize * $minRatio;

        while ($size > $min) {
            $width = self::measurePx($text, max(1, (int) round($size * $this->scaleY * self::PT_TO_PX)), $font) / max(0.0001, $this->scaleY);

            if ($width <= $maxWidth) {
                break;
            }

            $size -= 1.0;
        }

        $sizePx = max(1, (int) round($size * $this->scaleY * self::PT_TO_PX));
        $width  = self::measurePx($text, $sizePx, $font) / max(0.0001, $this->scaleY);

        if ($width > $maxWidth) {
            $trimmed = $text;

            while ($trimmed !== '' && self::measurePx($trimmed . '…', $sizePx, $font) / max(0.0001, $this->scaleY) > $maxWidth) {
                $trimmed = mb_substr($trimmed, 0, mb_strlen($trimmed) - 1);
            }

            $text = $trimmed . '…';
        }

        $this->text($text, $x, $y, $size, $fill, $anchor, $bold);
    }

    /**
     * Полупрозрачная подпись в правом нижнем углу готовой картинки.
     *
     * Размер и отступы считаются в пикселях итогового холста, а не в
     * логических координатах рендера: иначе на схеме с масштабом 2 подпись
     * вырастает вдвое, а на сжатой схеме — превращается в пылинку.
     */
    public function watermark(string $text): void
    {
        $text = preg_replace('/[\r\n\t]+/u', ' ', $text) ?? $text;
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        if ($text === '') {
            return;
        }

        $w = $this->width;
        $h = $this->height;
        $margin   = max(6, (int) round(min($w, $h) * 0.012));
        $maxWidth = max(40, (int) floor($w * 0.45));
        $fontPx   = max(11, min(20, (int) round(min($w, $h) * 0.014)));
        $width    = self::measurePx($text, $fontPx, $this->font);

        while ($fontPx > 7 && $width > $maxWidth) {
            $fontPx--;
            $width = self::measurePx($text, $fontPx, $this->font);
        }

        if ($width > $maxWidth) {
            $trimmed = $text;

            while ($trimmed !== '' && self::measurePx($trimmed . '…', $fontPx, $this->font) > $maxWidth) {
                $trimmed = mb_substr($trimmed, 0, mb_strlen($trimmed) - 1);
            }

            $text  = $trimmed . '…';
            $width = self::measurePx($text, $fontPx, $this->font);
        }

        $color = imagecolorallocatealpha($this->image, 100, 116, 139, 64);
        $x     = max(0, $w - $margin - $width);
        $y     = max($fontPx, $h - $margin);

        imagettftext($this->image, $fontPx, 0, $x, $y, $color, $this->font, $text);
    }

    public function save(): string
    {
        $path = sys_get_temp_dir() . '/telegram-tree-' . bin2hex(random_bytes(6)) . '.png';

        if (imagepng($this->image, $path) !== true) {
            throw new RuntimeException('Не удалось сохранить PNG.');
        }

        imagedestroy($this->image);
        $this->destroyed = true;

        return $path;
    }

    /**
     * Перенос по словам с метриками FreeType.
     *
     * @return list<string>
     */
    public static function wrap(string $text, int $maxWidth, float $fontSize, int $maxLines = 3, bool $ellipsis = false): array
    {
        $fontPath = FontLocator::path();

        if ($fontPath === '') {
            return [mb_substr($text, 0, max(1, (int) ($maxWidth / max(1, $fontSize / 2))))];
        }

        $sizePx = max(1, (int) round($fontSize * self::PT_TO_PX));
        $words  = preg_split('/\s+/u', trim($text)) ?: [];
        $lines  = [];
        $current = '';

        foreach ($words as $word) {
            $candidate = $current === '' ? $word : $current . ' ' . $word;
            $width     = self::measurePx($candidate, $sizePx, $fontPath);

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

        // Одно длинное слово без пробелов (URL, двойная фамилия) режем по
        // ширине: иначе оно вылезает из бокса и наезжает на соседа.
        foreach ($lines as $index => $line) {
            if (self::measurePx($line, $sizePx, $fontPath) <= $maxWidth) {
                continue;
            }

            $trimmed = $line;

            while ($trimmed !== '' && self::measurePx($trimmed . '…', $sizePx, $fontPath) > $maxWidth) {
                $trimmed = mb_substr($trimmed, 0, mb_strlen($trimmed) - 1);
            }

            $lines[$index] = $trimmed . '…';
        }

        if ($ellipsis && count($lines) >= $maxLines && implode(' ', $lines) !== $text) {
            $last = $lines[$maxLines - 1];

            if (!str_ends_with($last, '…')) {
                while ($last !== '' && self::measurePx($last . '…', $sizePx, $fontPath) > $maxWidth) {
                    $last = mb_substr($last, 0, mb_strlen($last) - 1);
                }

                $lines[$maxLines - 1] = $last . '…';
            }
        }

        return $lines === [] ? [''] : array_slice($lines, 0, $maxLines);
    }

    private function px(float $value): int
    {
        return (int) round(($value + $this->originX) * $this->scaleX);
    }

    private function py(float $value): int
    {
        return (int) round(($value + $this->originY) * $this->scaleY);
    }

    private function avgScale(): float
    {
        return ($this->scaleX + $this->scaleY) / 2.0;
    }

    private function color(string $value): int
    {
        $value = strtolower(trim($value));

        if (isset($this->colors[$value])) {
            return $this->colors[$value];
        }

        if (preg_match('/^#([0-9a-f]{3})$/', $value, $m)) {
            $hex = $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2];
        } elseif (preg_match('/^#([0-9a-f]{6})$/', $value, $m)) {
            $hex = $m[1];
        } else {
            $hex = '000000';
        }

        $id = imagecolorallocate(
            $this->image,
            (int) hexdec(substr($hex, 0, 2)),
            (int) hexdec(substr($hex, 2, 2)),
            (int) hexdec(substr($hex, 4, 2)),
        );

        $this->colors[$value] = $id;

        return $id;
    }

    /**
     * Обводка уже пересчитанного в пиксели замкнутого многоугольника.
     *
     * @param list<array{0:float,1:float}> $points
     */
    private function strokeClosedPolygon(array $points, string $color, float $strokeWidth): void
    {
        $count = count($points);

        if ($count < 2) {
            return;
        }

        imagesetthickness($this->image, max(1, (int) round($strokeWidth * $this->avgScale())));
        $colorId = $this->color($color);

        for ($i = 0; $i < $count; $i++) {
            $a = $points[$i];
            $b = $points[($i + 1) % $count];
            imageline(
                $this->image,
                (int) round($a[0]),
                (int) round($a[1]),
                (int) round($b[0]),
                (int) round($b[1]),
                $colorId
            );
        }
    }

    /**
     * @return list<array{0:float,1:float}>
     */
    private function roundedRectPoints(int $left, int $top, int $right, int $bottom, int $r): array
    {
        $points = [];
        $corners = [
            [$right - $r, $top + $r, -90.0, 0.0],
            [$right - $r, $bottom - $r, 0.0, 90.0],
            [$left + $r, $bottom - $r, 90.0, 180.0],
            [$left + $r, $top + $r, 180.0, 270.0],
        ];

        foreach ($corners as [$cx, $cy, $from, $to]) {
            for ($i = 0; $i <= 6; $i++) {
                $angle    = deg2rad($from + ($to - $from) * $i / 6);
                $points[] = [$cx + $r * cos($angle), $cy + $r * sin($angle)];
            }
        }

        return $points;
    }

    private static function measurePx(string $text, int $sizePx, string $font): int
    {
        $box = imagettfbbox($sizePx, 0, $font, $text);

        if (!is_array($box)) {
            return (int) round(mb_strlen($text) * $sizePx * 0.6);
        }

        return (int) max(abs($box[2] - $box[0]), abs($box[4] - $box[6]));
    }
}
