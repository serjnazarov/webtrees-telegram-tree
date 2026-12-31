<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Render;

use RuntimeException;

/**
 * Рисует схему напрямую через GD (см. GdCanvas), без SVG/Imagick.
 *
 * Почему свой рендер, а не HTML-графики webtrees: на хостинге нет headless-браузера,
 * а GD + DejaVu дают резкую кириллицу без внешних зависимостей и без утечек
 * нативного RSS, которые были у PHP Imagick при каждой отрисовке текста.
 *
 * Координаты считаются в логических пикселях, в растре умножаются на масштаб
 * (обычно 2x), чтобы на телефоне текст оставался резким.
 */
final class TreeRenderer
{
    private const BOX_W     = 210;
    private const BOX_H     = 78;
    private const GAP_X     = 14;
    private const GAP_Y     = 34;
    private const PAIR_GAP  = 8;
    private const PAD       = 10;
    private const FONT_NAME = 15;
    private const FONT_DATE = 12;
    private const MARGIN    = 24;
    private const LINE      = '#8a99a8';
    private const SPOUSE_FILL   = '#f7f4ee';
    private const SPOUSE_STROKE = '#8a7a5c';

    /** Предел площади холста в пикселях (truecolor ≈ 4 байта на пиксель). */
    private const MAX_AREA = 8_000_000;

    /**
     * @param array{people: array<string,array{name:string,dates:string}>, rows: array<int,array<int,string>>, edges: list<array{from:string,to:string}>, truncated: bool, spouses?: array<string,string>} $chart
     *
     * @return array{path:string,width:int,height:int,count:int,scale:float,truncated:bool}
     */
    public function render(array $chart, int $maxPixels = 4000, string $watermark = ''): array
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

        $pairs = isset($chart['spouses']) && is_array($chart['spouses']) && $chart['spouses'] !== [];
        $colW  = $pairs
            ? (self::BOX_W * 2 + self::PAIR_GAP + self::GAP_X)
            : (self::BOX_W + self::GAP_X);

        [$positions, $contentWidth, $contentHeight] = $this->layout($chart, $maxAncest, $maxDesc, $colW, $pairs);

        $totalW = (int) ceil($contentWidth + self::MARGIN * 2);
        $totalH = (int) ceil($contentHeight + self::MARGIN * 2);

        // Жёстко держим итоговый холст в пределах max_pixels по стороне и
        // разумной площади: раньше нижняя граница масштаба 0.35 могла выдать
        // холст 15000 px и съесть память на хостинге с лимитом 128 МБ.
        $scale = min(
            2.0,
            max(1, $maxPixels - 4) / max($totalW, $totalH, 1),
            sqrt(self::MAX_AREA / max($totalW * $totalH, 1))
        );

        [$path, $width, $height] = $this->draw($chart, $positions, $totalW, $totalH, $scale, $watermark);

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
     * @param array{rows: array<int,array<int,string>>, edges: list<array{from:string,to:string}>, spouses?: array<string,string>} $chart
     *
     * @return array{0: array<string,array{x:float,y:float}>, 1: float, 2: float}
     */
    private function layout(array $chart, int $maxAncest, int $maxDesc, float $colW, bool $pairs = false): array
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
            // Карта, а не список: дублирующая запись FAM даёт два одинаковых ребра.
            $children[(string) $edge['from']][(string) $edge['to']] = true;
        }

        $leaf     = 0;
        $descSet  = [];
        $visiting = [];

        $place = function (string $xref) use (&$place, &$pos, &$leaf, &$descSet, &$visiting, $children, $colW, $pairs): float {
            $visiting[$xref] = true;
            $kids = [];

            foreach (array_keys($children[$xref] ?? []) as $kid) {
                $kid = (string) $kid;

                if ($kid !== $xref && !isset($pos[$kid]) && !isset($visiting[$kid])) {
                    $kids[] = $kid;
                }
            }

            if ($kids === []) {
                // В режиме пар слот шире: человек встаёт в левую половину,
                // супруг — справа, поэтому центр слота — центр бокса человека.
                $center = $leaf * $colW + ($pairs ? self::BOX_W / 2 : $colW / 2);
                $leaf++;
            } else {
                $xs = [];

                foreach ($kids as $kid) {
                    $xs[] = $place($kid);
                }

                $center = (min($xs) + max($xs)) / 2;
            }

            unset($visiting[$xref]);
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

        foreach ($pos as $xref => $point) {
            $right = $point['x'] + self::BOX_W;

            if ($pairs && isset($chart['spouses'][(string) $xref])) {
                $right += self::PAIR_GAP + self::BOX_W;
            }

            $minX = min($minX, $point['x']);
            $maxX = max($maxX, $right);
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
     * @param array{people: array<string,array{name:string,dates:string}>, rows: array<int,array<int,string>>, edges: list<array{from:string,to:string}>, spouses?: array<string,string>} $chart
     * @param array<string,array{x:float,y:float}> $pos
     *
     * @return array{0:string,1:int,2:int}
     */
    private function draw(array $chart, array $pos, int $totalW, int $totalH, float $scale, string $watermark = ''): array
    {
        $outputW = max(1, (int) floor($totalW * $scale));
        $outputH = max(1, (int) floor($totalH * $scale));
        $canvas  = new GdCanvas(
            $outputW,
            $outputH,
            '#ffffff',
            $outputW / max(1, $totalW),
            $outputH / max(1, $totalH),
            self::MARGIN,
            self::MARGIN
        );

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

                $canvas->polyline(
                    [
                        [$px, $pBot],
                        [$px, $mid],
                        [$childX, $mid],
                        [$childX, $childY],
                    ],
                    self::LINE,
                    1.5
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

            $canvas->line($ax, $aBot, $ax, $bar, self::LINE, 1.5);
            $canvas->line($bx, $bBot, $bx, $bar, self::LINE, 1.5);
            $canvas->line($ax, $bar, $bx, $bar, self::LINE, 1.5);
            $canvas->line($childX, $bar, $childX, $childY, self::LINE, 1.5);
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

            $canvas->polyline(
                [
                    [$x1, $y1],
                    [$x1, $mid],
                    [$x2, $mid],
                    [$x2, $y2],
                ],
                self::LINE,
                1.5
            );
        }

        foreach ($pos as $xref => $point) {
            $xref   = (string) $xref;
            $person = $chart['people'][$xref] ?? null;

            if ($person === null) {
                continue;
            }

            $x = $point['x'];
            $y = $point['y'];

            $this->personBox($canvas, $x, $y, $person);

            $spouseXref = isset($chart['spouses'][$xref]) ? (string) $chart['spouses'][$xref] : '';
            $spouse     = $spouseXref !== '' ? ($chart['people'][$spouseXref] ?? null) : null;

            if (is_array($spouse)) {
                $sx = $x + self::BOX_W + self::PAIR_GAP;

                // Черта брака между боксами пары.
                $canvas->line(
                    $x + self::BOX_W,
                    $y + self::BOX_H / 2,
                    $sx,
                    $y + self::BOX_H / 2,
                    self::LINE,
                    1.5
                );

                $this->personBox($canvas, $sx, $y, $spouse, self::SPOUSE_FILL, self::SPOUSE_STROKE);
            }
        }

        if ($watermark !== '') {
            $canvas->watermark($watermark);
        }

        $path = $canvas->save();

        return [$path, $canvas->width(), $canvas->height()];
    }

    /**
     * @param array{name:string,dates:string} $person
     */
    private function personBox(
        GdCanvas $canvas,
        float $x,
        float $y,
        array $person,
        string $fill = '#f4f7fb',
        string $stroke = '#3c4f63'
    ): void {
        $canvas->roundedRect($x, $y, self::BOX_W, self::BOX_H, 6, $fill, $stroke, 1.6);

        $lines  = GdCanvas::wrap($person['name'], self::BOX_W - self::PAD * 2, self::FONT_NAME, 3, true);
        $lineH  = self::FONT_NAME + 2;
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

        if ($person['dates'] !== '') {
            $canvas->text(
                $person['dates'],
                $x + self::BOX_W / 2,
                $startY + $index * $lineH,
                self::FONT_DATE,
                '#5a6b7a',
                'middle'
            );
        }
    }
}
