<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Render;

use DOMDocument;
use DOMElement;
use DOMNode;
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
        [$shapesSvg, $texts, $viewBox] = self::extractTexts($svg);

        $image = new Imagick();
        $image->setBackgroundColor(new \ImagickPixel($background));
        // setResolution(144) не вызываем: librsvg умножил бы растр на 1.5.
        $image->readImageBlob($shapesSvg);
        $image->setImageFormat('png32');

        $width  = $image->getImageWidth();
        $height = $image->getImageHeight();

        if ($texts !== [] && $width > 0 && $height > 0) {
            [$scaleX, $scaleY] = self::outputScale($width, $height, $viewBox);
            $fontPath = FontLocator::path();

            foreach ($texts as $text) {
                self::drawText($image, $text, $scaleX, $scaleY, $fontPath);
            }
        }

        $image->stripImage();

        $path = sys_get_temp_dir() . '/telegram-tree-' . bin2hex(random_bytes(6)) . '.png';

        if ($image->writeImage($path) !== true) {
            $image->clear();
            throw new RuntimeException('Не удалось сохранить PNG.');
        }

        $image->clear();

        return ['path' => $path, 'width' => $width, 'height' => $height];
    }

    /**
     * ImageMagick's SVG renderer on shared hosts draws only the first <text>
     * element (and drops the rest of the SVG). So we remove text nodes before
     * rasterizing shapes and draw every text item ourselves with ImagickDraw.
     *
     * @return array{0:string,1:list<array{text:string,x:float,y:float,size:float,fill:string,anchor:string,bold:bool}>,2:array{0:float,1:float,2:float,3:float}|null}
     */
    private static function extractTexts(string $svg): array
    {
        $previous = libxml_use_internal_errors(true);
        $dom      = new DOMDocument();

        if (!@$dom->loadXML($svg, LIBXML_NONET)) {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            return [$svg, [], null];
        }

        $viewBox = null;
        $vb      = trim($dom->documentElement?->getAttribute('viewBox') ?? '');

        if ($vb !== '') {
            $parts = preg_split('/[\s,]+/', $vb) ?: [];

            if (count($parts) === 4) {
                $viewBox = [(float) $parts[0], (float) $parts[1], (float) $parts[2], (float) $parts[3]];
            }
        }

        $texts     = [];
        $textNodes = [];

        foreach ($dom->getElementsByTagName('*') as $node) {
            if ($node->localName !== 'text') {
                continue;
            }

            $textNodes[] = $node;
            $text        = trim($node->textContent);

            if ($text === '') {
                continue;
            }

            [$tx, $ty, $sx, $sy] = self::nodeTransform($node);
            $x  = (float) ($node->getAttribute('x') !== '' ? $node->getAttribute('x') : 0);
            $y  = (float) ($node->getAttribute('y') !== '' ? $node->getAttribute('y') : 0);
            $fs = (float) preg_replace('/[^0-9.]+/', '', $node->getAttribute('font-size') ?: '16');
            $fs = $fs > 0 ? $fs : 16.0;

            $texts[] = [
                'text'   => $text,
                'x'      => $tx + $x * $sx,
                'y'      => $ty + $y * $sy,
                'size'   => $fs * $sy,
                'fill'   => self::color($node->getAttribute('fill'), '#12212e'),
                'anchor' => strtolower(trim($node->getAttribute('text-anchor'))) ?: 'start',
                'bold'   => strtolower(trim($node->getAttribute('font-weight'))) === 'bold',
            ];
        }

        foreach ($textNodes as $node) {
            $node->parentNode?->removeChild($node);
        }

        $root    = $dom->documentElement;
        $shapes  = $root !== null ? (string) $dom->saveXML($root) : $svg;
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return [$shapes, $texts, $viewBox];
    }

    /**
     * @return array{0:float,1:float,2:float,3:float} translate x/y and scale x/y
     */
    private static function nodeTransform(DOMNode $node): array
    {
        $tx = 0.0;
        $ty = 0.0;
        $sx = 1.0;
        $sy = 1.0;
        $transforms = [];

        for ($current = $node; $current instanceof DOMElement; $current = $current->parentNode) {
            $value = trim($current->getAttribute('transform'));

            if ($value !== '') {
                $transforms[] = $value;
            }
        }

        foreach (array_reverse($transforms) as $value) {
            if (preg_match_all('/(translate|scale|matrix)\s*\(([^)]*)\)/i', $value, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    $args = array_map('floatval', preg_split('/[\s,]+/', trim($m[2])) ?: []);

                    if ($m[1] === 'translate') {
                        $tx += ($args[0] ?? 0.0) * $sx;
                        $ty += ($args[1] ?? 0.0) * $sy;
                    } elseif ($m[1] === 'scale') {
                        $sx *= $args[0] ?? 1.0;
                        $sy *= $args[1] ?? ($args[0] ?? 1.0);
                    } elseif ($m[1] === 'matrix' && count($args) >= 6) {
                        $tx += $args[4] * $sx;
                        $ty += $args[5] * $sy;
                        $sx *= $args[0];
                        $sy *= $args[3];
                    }
                }
            }
        }

        return [$tx, $ty, $sx, $sy];
    }

    /**
     * @param array{0:float,1:float,2:float,3:float}|null $viewBox
     *
     * @return array{0:float,1:float}
     */
    private static function outputScale(int $width, int $height, array|null $viewBox): array
    {
        if ($viewBox !== null && $viewBox[2] > 0 && $viewBox[3] > 0) {
            return [$width / $viewBox[2], $height / $viewBox[3]];
        }

        return [1.0, 1.0];
    }

    private static function color(string $value, string $default): string
    {
        $value = trim($value);

        if ($value === '' || strtolower($value) === 'none' || str_starts_with(strtolower($value), 'url(')) {
            return $default;
        }

        return $value;
    }

    /**
     * @param array{text:string,x:float,y:float,size:float,fill:string,anchor:string,bold:bool} $text
     */
    private static function drawText(Imagick $image, array $text, float $scaleX, float $scaleY, string $fontPath): void
    {
        $draw = new ImagickDraw();

        if ($fontPath !== '') {
            $boldPath = preg_replace('/\.ttf$/i', '-Bold.ttf', $fontPath) ?? '';
            $font = ($text['bold'] && $boldPath !== '' && is_file($boldPath)) ? $boldPath : $fontPath;
            $draw->setFont($font);
        }

        $size = max(1.0, $text['size'] * $scaleY);
        $draw->setFontSize($size);
        $draw->setFillColor(new \ImagickPixel($text['fill']));

        $x = $text['x'] * $scaleX;
        $y = $text['y'] * $scaleY;

        if ($text['anchor'] !== 'start') {
            $metrics = $image->queryFontMetrics($draw, $text['text']);
            $textW   = (float) ($metrics['textWidth'] ?? 0.0);

            if ($text['anchor'] === 'middle') {
                $x -= $textW / 2;
            } elseif ($text['anchor'] === 'end') {
                $x -= $textW;
            }
        }

        $image->annotateImage($draw, $x, $y, 0, $text['text']);
        $draw->clear();
    }
}
