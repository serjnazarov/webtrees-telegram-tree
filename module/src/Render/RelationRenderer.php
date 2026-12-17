<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Render;

use RuntimeException;

/**
 * Схема цепочки родства: общий предок сверху, две ветви вниз к A и B.
 */
final class RelationRenderer
{
    private const BOX_W  = 230;
    private const BOX_H  = 78;
    private const GAP_X  = 34;
    private const GAP_Y  = 36;
    private const MARGIN = 26;
    private const FONT_NAME = 14;
    private const FONT_DATE = 11;

    /**
     * @param array<string,mixed> $result результат Kinship::relate()
     *
     * @return array{path:string,width:int,height:int}
     */
    public function render(array $result, int $maxPixels = 2400): array
    {
        if (!isset($result['common']) || !is_array($result['common'])) {
            throw new RuntimeException('Нет данных для схемы родства.');
        }

        $common = $result['common'];
        $pathA  = is_array($result['path_a'] ?? null) ? $result['path_a'] : [];
        $pathB  = is_array($result['path_b'] ?? null) ? $result['path_b'] : [];

        $lenA = count($pathA);
        $lenB = count($pathB);
        $rows = max($lenA, $lenB, 1);

        $twoCols = $lenA > 0 && $lenB > 0;
        $totalW  = $twoCols ? (self::MARGIN * 2 + self::BOX_W * 2 + self::GAP_X * 2) : (self::MARGIN * 2 + self::BOX_W);
        $totalH  = self::MARGIN * 2 + self::BOX_H + $rows * (self::BOX_H + self::GAP_Y);

        $scale = min(2.0, $maxPixels / max($totalW, $totalH, 1));
        $scale = max($scale, 0.4);

        $centerX = $twoCols ? self::MARGIN + self::BOX_W + self::GAP_X : self::MARGIN;
        $leftX   = self::MARGIN;
        $rightX  = self::MARGIN + self::BOX_W + self::GAP_X * 2;

        $parts   = [];
        $parts[] = sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d">',
            (int) round($totalW * $scale),
            (int) round($totalH * $scale),
            $totalW,
            $totalH
        );
        $parts[] = sprintf('<rect x="-2" y="-2" width="%d" height="%d" fill="#f4f7fb"/>', $totalW + 4, $totalH + 4);

        $commonY = self::MARGIN;
        $lineColor = '#8a99a8';

        // Линии от общего предка к ветвям.
        if ($twoCols) {
            $midY = $commonY + self::BOX_H + self::GAP_Y / 2;
            $parts[] = sprintf(
                '<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="%s" stroke-width="1.6"/>',
                $centerX + self::BOX_W / 2,
                $commonY + self::BOX_H,
                $centerX + self::BOX_W / 2,
                $midY,
                $lineColor
            );
            $parts[] = sprintf(
                '<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="%s" stroke-width="1.6"/>',
                $leftX + self::BOX_W / 2,
                $midY,
                $rightX + self::BOX_W / 2,
                $midY,
                $lineColor
            );

            foreach ([$leftX, $rightX] as $colX) {
                $parts[] = sprintf(
                    '<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="%s" stroke-width="1.6"/>',
                    $colX + self::BOX_W / 2,
                    $midY,
                    $colX + self::BOX_W / 2,
                    self::MARGIN + self::BOX_H + self::GAP_Y,
                    $lineColor
                );
            }
        } else {
            $colX = $centerX;
            $parts[] = sprintf(
                '<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="%s" stroke-width="1.6"/>',
                $colX + self::BOX_W / 2,
                $commonY + self::BOX_H,
                $colX + self::BOX_W / 2,
                self::MARGIN + self::BOX_H + self::GAP_Y,
                $lineColor
            );
        }

        $branches = [
            ['path' => $pathA, 'x' => $twoCols ? $leftX : $centerX],
            ['path' => $pathB, 'x' => $twoCols ? $rightX : $centerX],
        ];

        // Вертикальные связи внутри ветвей.
        foreach ($branches as $branch) {
            $path = $branch['path'];
            $colX = $branch['x'];

            for ($i = 0; $i < count($path) - 1; $i++) {
                $y1 = self::MARGIN + self::BOX_H + self::GAP_Y + $i * (self::BOX_H + self::GAP_Y) + self::BOX_H;
                $y2 = $y1 + self::GAP_Y;
                $parts[] = sprintf(
                    '<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="%s" stroke-width="1.6"/>',
                    $colX + self::BOX_W / 2,
                    $y1,
                    $colX + self::BOX_W / 2,
                    $y2,
                    $lineColor
                );
            }
        }

        // Общий предок.
        $parts[] = $this->box($centerX, $commonY, $common, '#fff7e6', '#c8912a');

        // Ветви.
        foreach ($branches as $branch) {
            $path = $branch['path'];
            $x    = $branch['x'];

            foreach ($path as $i => $person) {
                $y = self::MARGIN + self::BOX_H + self::GAP_Y + $i * (self::BOX_H + self::GAP_Y);
                $parts[] = $this->box($x, $y, $person, '#eaf3ff', '#2f6fb3');
            }
        }

        $parts[] = '</svg>';

        $file = SvgCanvas::rasterize(implode("\n", $parts));

        return [
            'path'   => $file['path'],
            'width'  => $file['width'],
            'height' => $file['height'],
        ];
    }

    /**
     * @param array<string,mixed> $person
     */
    private function box(float $x, float $y, array $person, string $fill, string $stroke): string
    {
        $parts   = [];
        $parts[] = sprintf(
            '<rect x="%.1f" y="%.1f" width="%d" height="%d" rx="7" fill="%s" stroke="%s" stroke-width="1.7"/>',
            $x,
            $y,
            self::BOX_W,
            self::BOX_H,
            $fill,
            $stroke
        );

        $name = (string) ($person['name'] ?? '');
        $lines = SvgCanvas::wrap($name, self::BOX_W - 20, self::FONT_NAME, 3);
        $lineH = self::FONT_NAME + 3;
        $startY = $y + 16;
        $index = 0;

        foreach ($lines as $line) {
            $parts[] = sprintf(
                '<text x="%.1f" y="%.1f" font-family="DejaVu Sans, sans-serif" font-size="%d" text-anchor="middle" fill="#12212e">%s</text>',
                $x + self::BOX_W / 2,
                $startY + $index * $lineH,
                self::FONT_NAME,
                SvgCanvas::esc($line)
            );
            $index++;
        }

        $dates = (string) ($person['dates'] ?? '');

        if ($dates !== '') {
            $parts[] = sprintf(
                '<text x="%.1f" y="%.1f" font-family="DejaVu Sans, sans-serif" font-size="%d" text-anchor="middle" fill="#5a6b7a">%s</text>',
                $x + self::BOX_W / 2,
                $startY + $index * $lineH,
                self::FONT_DATE,
                SvgCanvas::esc($dates)
            );
        }

        return implode("\n", $parts);
    }
}
