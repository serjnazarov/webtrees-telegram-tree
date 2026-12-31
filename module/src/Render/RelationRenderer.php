<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Render;

use RuntimeException;

/**
 * Схема цепочки родства: общий предок сверху, две ветви вниз к A и B.
 * Рисуется напрямую через GD (см. GdCanvas), без SVG/Imagick.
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
    public function render(array $result, int $maxPixels = 2400, string $watermark = ''): array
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

        $outputW = (int) round($totalW * $scale);
        $outputH = (int) round($totalH * $scale);
        $canvas  = new GdCanvas(
            $outputW,
            $outputH,
            '#f4f7fb',
            $outputW / $totalW,
            $outputH / $totalH,
        );

        $commonY   = self::MARGIN;
        $lineColor = '#8a99a8';

        // Линии от общего предка к ветвям.
        if ($twoCols) {
            $midY = $commonY + self::BOX_H + self::GAP_Y / 2;
            $canvas->line(
                $centerX + self::BOX_W / 2,
                $commonY + self::BOX_H,
                $centerX + self::BOX_W / 2,
                $midY,
                $lineColor,
                1.6
            );
            $canvas->line(
                $leftX + self::BOX_W / 2,
                $midY,
                $rightX + self::BOX_W / 2,
                $midY,
                $lineColor,
                1.6
            );

            foreach ([$leftX, $rightX] as $colX) {
                $canvas->line(
                    $colX + self::BOX_W / 2,
                    $midY,
                    $colX + self::BOX_W / 2,
                    self::MARGIN + self::BOX_H + self::GAP_Y,
                    $lineColor,
                    1.6
                );
            }
        } else {
            $colX = $centerX;
            $canvas->line(
                $colX + self::BOX_W / 2,
                $commonY + self::BOX_H,
                $colX + self::BOX_W / 2,
                self::MARGIN + self::BOX_H + self::GAP_Y,
                $lineColor,
                1.6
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
                $canvas->line(
                    $colX + self::BOX_W / 2,
                    $y1,
                    $colX + self::BOX_W / 2,
                    $y2,
                    $lineColor,
                    1.6
                );
            }
        }

        // Общий предок.
        $this->box($canvas, $centerX, $commonY, $common, '#fff7e6', '#c8912a');

        // Ветви.
        foreach ($branches as $branch) {
            $path = $branch['path'];
            $x    = $branch['x'];

            foreach ($path as $i => $person) {
                $y = self::MARGIN + self::BOX_H + self::GAP_Y + $i * (self::BOX_H + self::GAP_Y);
                $this->box($canvas, $x, $y, $person, '#eaf3ff', '#2f6fb3');
            }
        }

        if ($watermark !== '') {
            $canvas->watermark($watermark);
        }

        $path = $canvas->save();

        return [
            'path'   => $path,
            'width'  => $canvas->width(),
            'height' => $canvas->height(),
        ];
    }

    /**
     * @param array<string,mixed> $person
     */
    private function box(GdCanvas $canvas, float $x, float $y, array $person, string $fill, string $stroke): void
    {
        $canvas->roundedRect($x, $y, self::BOX_W, self::BOX_H, 7, $fill, $stroke, 1.7);

        $name  = (string) ($person['name'] ?? '');
        $lines = GdCanvas::wrap($name, self::BOX_W - 20, self::FONT_NAME, 3);
        $lineH = self::FONT_NAME + 2;
        $startY = $y + 20;
        $index  = 0;

        foreach ($lines as $line) {
            $canvas->text(
                $line,
                $x + self::BOX_W / 2,
                $startY + $index * $lineH,
                self::FONT_NAME,
                '#12212e',
                'middle'
            );
            $index++;
        }

        $dates = (string) ($person['dates'] ?? '');

        if ($dates !== '') {
            $canvas->text(
                $dates,
                $x + self::BOX_W / 2,
                $startY + $index * $lineH,
                self::FONT_DATE,
                '#5a6b7a',
                'middle'
            );
        }
    }
}
