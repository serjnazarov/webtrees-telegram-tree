<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Render;

use Imagick;
use ImagickDraw;
use Nazarov\Webtrees\Module\TelegramTree\Services\FontLocator;
use RuntimeException;

/**
 * Рисует схему в SVG и конвертирует её в PNG через Imagick (librsvg).
 *
 * Почему свой SVG, а не HTML-графики webtrees: на хостинге нет headless-браузера,
 * а librsvg + DejaVu дают резкую кириллицу без внешних зависимостей.
 *
 * Координаты считаются в логических пикселях, в SVG умножаются на масштаб
 * (обычно 2x), чтобы на телефоне текст оставался резким.
 */
final class TreeRenderer
{
    private const BOX_W     = 210;
    private const BOX_H     = 64;
    private const GAP_X     = 14;
    private const GAP_Y     = 34;
    private const PAD       = 10;
    private const FONT_NAME = 15;
    private const FONT_DATE = 12;
    private const MARGIN    = 24;
    private const FONT_PATH = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';
    private const LINE      = '#8a99a8';

    /**
     * @param array{people: array<string,array{name:string,dates:string}>, rows: array<int,array<int,string>>, edges: list<array{from:string,to:string}>, truncated: bool} $chart
     *
     * @return array{path:string,width:int,height:int,count:int,scale:float,truncated:bool}
     */
    public function render(array $chart, int $maxPixels = 4000): array
    {
        if ($chart['people'] === []) {
            throw new RuntimeException('Нет данных для схемы.');
        }

        $rows      = $chart['rows'];
        $maxAncest = 0;
        $maxDesc   = 0;

        foreach (array_keys($rows) as $row) {
            $row       = (int) $row;
            $maxAncest = max($maxAncest, -$row);
            $maxDesc   = max($maxDesc, $row);
        }

        $colW  = self::BOX_W + self::GAP_X;
        $slotW = max(2 ** $maxAncest, 1) * $colW;

        [$positions, $contentWidth, $contentHeight] = $this->layout($chart, $maxAncest, $maxDesc, $colW, $slotW);

        $totalW = (int) ceil($contentWidth + self::MARGIN * 2);
        $totalH = (int) ceil($contentHeight + self::MARGIN * 2);

        $scale = min(2.0, ($maxPixels - 4) / max($totalW, $totalH, 1));
        // Нижняя граница — только чтобы совсем не размылось.
        $scale = max($scale, 0.35);

        // Жёсткий предел ImageMagick на этой машине — 16384 px по стороне.
        $hardLimit = 15000;

        if ($totalW * $scale > $hardLimit) {
            $scale = $hardLimit / $totalW;
        }

        if ($totalH * $scale > $hardLimit) {
            $scale = $hardLimit / $totalH;
        }

        $svg = $this->svg($chart, $positions, $totalW, $totalH, $scale);

        $image = new Imagick();
        $image->setBackgroundColor(new \ImagickPixel('#ffffff'));
        // Без setResolution(144): librsvg умножил бы растр на 144/96 = 1.5,
        // и заявленный масштаб 2x превратился бы в 3x.
        $image->readImageBlob($svg);
        $image->setImageFormat('png32');
        $image->stripImage();

        $path = sys_get_temp_dir() . '/telegram-tree-' . bin2hex(random_bytes(6)) . '.png';
        $image->writeImage($path);

        $width  = $image->getImageWidth();
        $height = $image->getImageHeight();
        $image->clear();

        return [
            'path'      => $path,
            'width'     => $width,
            'height'    => $height,
            'count'     => count($chart['people']),
            'scale'     => $scale,
            'truncated' => (bool) $chart['truncated'],
        ];
    }

    /**
     * @param array{rows: array<int,array<int,string>>, edges: list<array{from:string,to:string}>} $chart
     *
     * @return array{0: array<string,array{x:float,y:float}>, 1: float, 2: float}
     */
    private function layout(array $chart, int $maxAncest, int $maxDesc, float $colW, float $slotW): array
    {
        $rows     = $chart['rows'];
        $rowH     = self::BOX_H + self::GAP_Y;
        $pos      = [];
        $rootXref = isset($rows[0][0]) ? (string) $rows[0][0] : null;

        $rowOf = [];

        foreach ($rows as $row => $list) {
            foreach ($list as $xref) {
                $rowOf[(string) $xref] = (int) $row;
            }
        }

        // Родители в области предков: ребро идёт от родителя (ряд выше) к ребёнку.
        $parentsOf = [];

        foreach ($chart['edges'] as $edge) {
            $from = (string) $edge['from'];
            $to   = (string) $edge['to'];

            if (($rowOf[$to] ?? 0) <= 0 && ($rowOf[$from] ?? 0) < ($rowOf[$to] ?? 0)) {
                $parentsOf[$to][] = $from;
            }
        }

        // --- Потомки: листья слева направо, родитель по центру своих детей.
        $children = [];

        foreach ($chart['edges'] as $edge) {
            $children[$edge['from']][] = (string) $edge['to'];
        }

        $leaf    = 0;
        $descSet = [];

        $place = function (string $xref) use (&$place, &$pos, &$leaf, &$descSet, $children, $colW): float {
            $kids = [];

            foreach (($children[$xref] ?? []) as $kid) {
                if (!isset($pos[$kid])) {
                    $kids[] = $kid;
                }
            }

            if ($kids === []) {
                $center = $leaf * $colW + $colW / 2;
                $leaf++;
            } else {
                $xs = [];

                foreach ($kids as $kid) {
                    $xs[] = $place($kid);
                }

                $center = (min($xs) + max($xs)) / 2;
            }

            $pos[$xref]  = ['x' => $center - self::BOX_W / 2, 'y' => 0.0];
            $descSet[$xref] = true;

            return $center;
        };

        $rootCenter = 0.0;

        if ($rootXref !== null) {
            $rootCenter = $place($rootXref);
        }

        // --- Предки: родительская пара встаёт по центру над ребёнком.
        // Укладка с контурами: поддерево отца и поддерево матери сдвигаются
        // минимально, настолько, чтобы их боксы на каждом уровне не налезали
        // друг на друга. Тогда пара остаётся рядом, а не разъезжается на
        // километр из-за широкой ветви одного из супругов.
        if ($rootXref !== null && $parentsOf !== []) {
            $build = function (string $xref, array $stack) use (&$build, $parentsOf, $rowOf, $colW): array {
                $own     = $rowOf[$xref] ?? 0;
                $parents = [];

                foreach (($parentsOf[$xref] ?? []) as $parent) {
                    if (!in_array($parent, $stack, true) && ($rowOf[$parent] ?? 0) === $own - 1) {
                        $parents[] = $parent;
                    }
                }

                $result = [
                    'pos'   => [$xref => 0.0],
                    'cont'  => [0 => [-self::BOX_W / 2, self::BOX_W / 2]],
                    'depth' => 1,
                ];

                if ($parents === []) {
                    return $result;
                }

                if (count($parents) === 1) {
                    $one = $build($parents[0], [...$stack, $xref]);

                    foreach ($one['pos'] as $key => $value) {
                        $result['pos'][$key] = $value;
                    }

                    foreach ($one['cont'] as $level => $span) {
                        $result['cont'][$level + 1] = $span;
                    }

                    $result['depth'] = $one['depth'] + 1;

                    return $result;
                }

                $father = $build($parents[0], [...$stack, $xref]);
                $mother = $build($parents[1], [...$stack, $xref]);

                $shift = $colW / 2;
                $levels = min($father['depth'], $mother['depth']);

                for ($level = 0; $level < $levels; $level++) {
                    if (!isset($father['cont'][$level], $mother['cont'][$level])) {
                        continue;
                    }

                    $shift = max(
                        $shift,
                        ($father['cont'][$level][1] - $mother['cont'][$level][0] + self::GAP_X) / 2
                    );
                }

                foreach ($father['pos'] as $key => $value) {
                    $result['pos'][$key] = $value - $shift;
                }

                foreach ($mother['pos'] as $key => $value) {
                    $result['pos'][$key] = $value + $shift;
                }

                $result['pos'][$xref] = 0.0;

                for ($level = 0; $level < max($father['depth'], $mother['depth']); $level++) {
                    $a = isset($father['cont'][$level])
                        ? [$father['cont'][$level][0] - $shift, $father['cont'][$level][1] - $shift]
                        : null;
                    $b = isset($mother['cont'][$level])
                        ? [$mother['cont'][$level][0] + $shift, $mother['cont'][$level][1] + $shift]
                        : null;

                    if ($a !== null && $b !== null) {
                        $result['cont'][$level + 1] = [min($a[0], $b[0]), max($a[1], $b[1])];
                    } elseif ($a !== null) {
                        $result['cont'][$level + 1] = $a;
                    } else {
                        $result['cont'][$level + 1] = $b;
                    }
                }

                $result['depth'] = max($father['depth'], $mother['depth']) + 1;

                return $result;
            };

            $ancestors = $build($rootXref, []);

            foreach ($ancestors['pos'] as $xref => $offset) {
                $pos[(string) $xref] = [
                    'x' => $rootCenter + $offset - self::BOX_W / 2,
                    'y' => 0.0,
                ];
            }
        }

        // --- Y по рядам: 0 — выбранная персона, минус — вверх, плюс — вниз.
        foreach (array_keys($rows) as $row) {
            $row = (int) $row;
            $y   = ($maxAncest + $row) * $rowH;

            foreach (($rows[$row] ?? []) as $xref) {
                $xref = (string) $xref;

                if (isset($pos[$xref])) {
                    $pos[$xref]['y'] = (float) $y;
                }
            }
        }

        // --- Нормализация: содержимое начинается в 0, ширина считается по факту.
        $minX = INF;
        $maxX = -INF;

        foreach ($pos as $point) {
            $minX = min($minX, $point['x']);
            $maxX = max($maxX, $point['x'] + self::BOX_W);
        }

        if (!is_finite($minX)) {
            $minX = 0.0;
            $maxX = (float) self::BOX_W;
        }

        foreach ($pos as $xref => $point) {
            $pos[$xref]['x'] = $point['x'] - $minX;
        }

        $height = ($maxAncest + max($maxDesc, 0) + 1) * $rowH - self::GAP_Y;

        return [$pos, $maxX - $minX, max($height, (float) self::BOX_H)];
    }

    /**
     * @param array{people: array<string,array{name:string,dates:string}>, edges: list<array{from:string,to:string}>} $chart
     * @param array<string,array{x:float,y:float}> $pos
     */
    private function svg(array $chart, array $pos, int $totalW, int $totalH, float $scale): string
    {
        $parts   = [];
        $parts[] = sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d">',
            (int) ceil($totalW * $scale),
            (int) ceil($totalH * $scale),
            $totalW,
            $totalH
        );
        $parts[] = '<rect width="100%" height="100%" fill="#ffffff"/>';
        $parts[] = sprintf('<g transform="translate(%d,%d)">', self::MARGIN, self::MARGIN);

        // Линии рисуем под боксами.
        $svgRowOf = [];

        foreach ($chart['rows'] as $row => $list) {
            foreach ($list as $xref) {
                $svgRowOf[(string) $xref] = (int) $row;
            }
        }

        $svgParents = [];

        foreach ($chart['edges'] as $edge) {
            $from = (string) $edge['from'];
            $to   = (string) $edge['to'];

            if (($svgRowOf[$to] ?? 0) <= 0 && ($svgRowOf[$from] ?? 0) < ($svgRowOf[$to] ?? 0)) {
                $svgParents[$to][] = $from;
            }
        }

        // Предки: пара родителей соединяется горизонтальной чертой на уровне
        // чуть ниже боксов, и уже от её середины идёт спуск к ребёнку. Так линии
        // разных пар не встречаются на одной высоте и не путаются.
        foreach ($svgParents as $child => $parents) {
            $childPos = $pos[(string) $child] ?? null;

            if ($childPos === null) {
                continue;
            }

            $known = [];

            foreach ($parents as $parent) {
                if (isset($pos[$parent]) && !in_array($parent, $known, true)) {
                    $known[] = $parent;
                }
            }

            if ($known === []) {
                continue;
            }

            $childX = $childPos['x'] + self::BOX_W / 2;
            $childY = $childPos['y'];

            if (count($known) === 1) {
                $p    = $pos[$known[0]];
                $px   = $p['x'] + self::BOX_W / 2;
                $pBot = $p['y'] + self::BOX_H;
                $mid  = $pBot + ($childY - $pBot) / 2;

                $parts[] = sprintf(
                    '<polyline points="%.1f,%.1f %.1f,%.1f %.1f,%.1f %.1f,%.1f" fill="none" stroke="%s" stroke-width="1.5"/>',
                    $px,
                    $pBot,
                    $px,
                    $mid,
                    $childX,
                    $mid,
                    $childX,
                    $childY,
                    self::LINE
                );

                continue;
            }

            $a = $pos[$known[0]];
            $b = $pos[$known[1]];

            if ($a['x'] > $b['x']) {
                [$a, $b] = [$b, $a];
            }

            $ax   = $a['x'] + self::BOX_W / 2;
            $bx   = $b['x'] + self::BOX_W / 2;
            $aBot = $a['y'] + self::BOX_H;
            $bBot = $b['y'] + self::BOX_H;
            $bar  = min(max($aBot, $bBot) + 15, $childY - 4);

            $parts[] = sprintf('<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="%s" stroke-width="1.5"/>', $ax, $aBot, $ax, $bar, self::LINE);
            $parts[] = sprintf('<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="%s" stroke-width="1.5"/>', $bx, $bBot, $bx, $bar, self::LINE);
            $parts[] = sprintf('<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="%s" stroke-width="1.5"/>', $ax, $bar, $bx, $bar, self::LINE);
            $parts[] = sprintf('<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="%s" stroke-width="1.5"/>', $childX, $bar, $childX, $childY, self::LINE);
        }

        // Потомки: привычная лесенка через середину промежутка.
        foreach ($chart['edges'] as $edge) {
            if (($svgRowOf[(string) $edge['to']] ?? 0) <= 0) {
                continue;
            }

            $from = $pos[$edge['from']] ?? null;
            $to   = $pos[$edge['to']] ?? null;

            if ($from === null || $to === null) {
                continue;
            }

            $x1 = $from['x'] + self::BOX_W / 2;
            $y1 = $from['y'] + self::BOX_H;
            $x2 = $to['x'] + self::BOX_W / 2;
            $y2 = $to['y'];

            if (abs($y1 - $y2) < 2) {
                continue;
            }

            $mid = $y1 + ($y2 - $y1) / 2;

            $parts[] = sprintf(
                '<polyline points="%.1f,%.1f %.1f,%.1f %.1f,%.1f %.1f,%.1f" fill="none" stroke="%s" stroke-width="1.5"/>',
                $x1,
                $y1,
                $x1,
                $mid,
                $x2,
                $mid,
                $x2,
                $y2,
                self::LINE
            );
        }

        foreach ($pos as $xref => $point) {
            $person = $chart['people'][$xref] ?? null;

            if ($person === null) {
                continue;
            }

            $x = $point['x'];
            $y = $point['y'];

            $parts[] = sprintf(
                '<rect x="%.1f" y="%.1f" width="%d" height="%d" rx="6" fill="#f4f7fb" stroke="#3c4f63" stroke-width="1.6"/>',
                $x,
                $y,
                self::BOX_W,
                self::BOX_H
            );

            $lines  = $this->wrap($person['name'], self::BOX_W - self::PAD * 2, self::FONT_NAME, 3);
            $lineH  = self::FONT_NAME + 4;
            $startY = $y + 14;
            $index  = 0;

            foreach ($lines as $line) {
                $parts[] = sprintf(
                    '<text x="%.1f" y="%.1f" font-family="DejaVu Sans, sans-serif" font-size="%d" text-anchor="middle" fill="#12212e">%s</text>',
                    $x + self::BOX_W / 2,
                    $startY + $index * $lineH,
                    self::FONT_NAME,
                    $this->escape($line)
                );
                $index++;
            }

            if ($person['dates'] !== '') {
                $parts[] = sprintf(
                    '<text x="%.1f" y="%.1f" font-family="DejaVu Sans, sans-serif" font-size="%d" text-anchor="middle" fill="#5a6b7a">%s</text>',
                    $x + self::BOX_W / 2,
                    $startY + $index * $lineH,
                    self::FONT_DATE,
                    $this->escape($person['dates'])
                );
            }
        }

        $parts[] = '</g>';
        $parts[] = '</svg>';

        return implode("\n", $parts);
    }

    /**
     * Перенос по словам с настоящими метриками шрифта.
     *
     * @return list<string>
     */
    private function wrap(string $text, int $maxWidth, int $fontSize, int $maxLines): array
    {
        $fontPath = FontLocator::path();

        if ($fontPath === '') {
            return [mb_substr($text, 0, max(1, (int) ($maxWidth / max(1, $fontSize / 2))))];
        }

        $draw = new ImagickDraw();
        $draw->setFont($fontPath);
        $draw->setFontSize($fontSize);

        $metrics = new Imagick();
        $words   = preg_split('/\s+/u', $text) ?: [];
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

        if (count($lines) >= $maxLines && implode(' ', $lines) !== $text) {
            $last = $lines[$maxLines - 1];

            while ($last !== '' && (float) $metrics->queryFontMetrics($draw, $last . '…')['textWidth'] > $maxWidth) {
                $last = mb_substr($last, 0, mb_strlen($last) - 1);
            }

            $lines[$maxLines - 1] = $last . '…';
        }

        return $lines === [] ? [''] : array_slice($lines, 0, $maxLines);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
