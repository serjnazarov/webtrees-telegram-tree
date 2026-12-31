<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Render;

use Nazarov\Webtrees\Module\TelegramTree\Services\Lang;
use RuntimeException;

/**
 * Хронология жизни: горизонтальная ось лет, точки событий и подписи-выноски
 * над/под осью. Рисуется на GD (GdCanvas), без SVG/Imagick.
 */
final class TimelineRenderer
{
    private const W       = 1600;
    private const MARGIN  = 40;
    private const HEADER  = 96;
    private const LABEL_W = 250;
    private const LANE_H  = 76;
    private const MAX_AREA = 8_000_000;

    /** @var array<string,string> */
    private const KIND_COLORS = [
        'birth'     => '#2e8b57',
        'baptism'   => '#2a8c8c',
        'marriage'  => '#2f6fb3',
        'divorce'   => '#a35656',
        'death'     => '#3c4f63',
        'burial'    => '#6b7280',
        'child'     => '#a45c94',
    ];

    /**
     * @param array{events: list<array{year:int,month:int,day:int,kind:string,date:string,text:string}>, omitted?:int, total?:int, label?:string} $timeline
     *
     * @return array{path:string,width:int,height:int,count:int,scale:float,omitted:int}
     */
    public function render(array $timeline, int $maxPixels = 4000, string $lang = Lang::EN, string $watermark = ''): array
    {
        $events = is_array($timeline['events'] ?? null) ? $timeline['events'] : [];

        if ($events === []) {
            throw new RuntimeException('Нет событий для хронологии.');
        }

        $lang  = Lang::normalize($lang);
        $minY  = null;
        $maxY  = null;

        foreach ($events as $event) {
            $year = (int) $event['year'];
            $minY = $minY === null ? $year : min($minY, $year);
            $maxY = $maxY === null ? $year : max($maxY, $year);
        }

        if ($minY === null || $maxY === null) {
            throw new RuntimeException('Нет дат для хронологии.');
        }

        if ($maxY <= $minY) {
            $maxY = $minY + 1;
        }

        $pad  = max(1, (int) round(($maxY - $minY) * 0.04));
        $from = $minY - $pad;
        $to   = $maxY + $pad;
        $plotW = self::W - self::MARGIN * 2;

        $step = $this->tickStep($to - $from);

        // Раскладываем подписи по «дорожкам» над и под осью: жадный алгоритм,
        // каждая следующая подпись пробует ближайшие свободные дорожки по очереди.
        $items  = [];
        $lanes  = ['above' => [], 'below' => []];

        foreach ($events as $event) {
            $year  = (int) $event['year'];
            $month = (int) ($event['month'] ?? 0);
            $day   = (int) ($event['day'] ?? 0);

            if ($month > 0) {
                $dayFrac = $day > 0 ? ($day - 0.5) / 30.5 : 0.5;
                $frac    = $year + (($month - 1) + $dayFrac) / 12.0;
            } else {
                $frac = $year + 0.5;
            }

            $x    = self::MARGIN + ($frac - $from) / max(1, $to - $from) * $plotW;

            $text = (string) ($event['text'] ?? '');
            $lines = GdCanvas::wrap($text, self::LABEL_W - 20, 13, 2, true);
            $boxH  = 34 + count($lines) * 17 + 4;

            $cx = min(max($x, self::MARGIN + self::LABEL_W / 2), self::W - self::MARGIN - self::LABEL_W / 2);

            $placed = null;

            for ($k = 0; $k < 10 && $placed === null; $k++) {
                foreach (['above', 'below'] as $side) {
                    if (!isset($lanes[$side][$k])) {
                        $lanes[$side][$k] = [];
                    }

                    if ($this->fits($lanes[$side][$k], $cx)) {
                        $lanes[$side][$k][] = $cx;
                        $placed = [$side, $k];
                        break;
                    }
                }
            }

            if ($placed === null) {
                $side = count($lanes['above']) <= count($lanes['below']) ? 'above' : 'below';
                $k    = max(1, count($lanes[$side]));
                $lanes[$side][$k][] = $cx;
                $placed = [$side, $k];
            }

            $items[] = [
                'x'     => $x,
                'cx'    => $cx,
                'side'  => $placed[0],
                'lane'  => $placed[1],
                'boxH'  => $boxH,
                'lines' => $lines,
                'kind'  => (string) ($event['kind'] ?? 'birth'),
                'date'  => (string) ($event['date'] ?? ''),
                'text'  => $text,
            ];
        }

        $topLanes    = $lanes['above'] === [] ? 0 : max(array_keys($lanes['above'])) + 1;
        $bottomLanes = $lanes['below'] === [] ? 0 : max(array_keys($lanes['below'])) + 1;

        $axisY = self::HEADER + $topLanes * self::LANE_H + 24;
        $totalH = (int) max(
            450,
            $axisY + 40 + $bottomLanes * self::LANE_H + 28
        );

        $scale = min(
            2.0,
            max(1, $maxPixels - 4) / max(self::W, $totalH, 1),
            sqrt(self::MAX_AREA / max(self::W * $totalH, 1))
        );

        $outputW = max(1, (int) floor(self::W * $scale));
        $outputH = max(1, (int) floor($totalH * $scale));
        $canvas  = new GdCanvas($outputW, $outputH, '#ffffff', $outputW / self::W, $outputH / $totalH);

        $title = (string) ($timeline['label'] ?? '');
        $canvas->textFitted($title, self::MARGIN, 54, 28, '#12212e', self::W - self::MARGIN * 2, 'start', true, 0.65);

        $subtitle = Lang::translate($lang, 'Хронология жизни · событий: {n}', ['n' => count($events)]);

        if ((int) ($timeline['omitted'] ?? 0) > 0) {
            $subtitle .= ' · ' . Lang::translate($lang, 'показаны {a} из {b}', [
                'a' => count($events),
                'b' => count($events) + (int) $timeline['omitted'],
            ]);
        }

        $canvas->text($subtitle, self::MARGIN, 82, 15, '#5a6b7a');

        // Ось и засечки; подписи лет — позже, поверх выносок.
        $canvas->line(self::MARGIN, $axisY, self::W - self::MARGIN, $axisY, '#8a99a8', 2.0);

        $firstTick = (int) (ceil($from / $step) * $step);
        $tickLabels = [];
        $tickCount  = 0;

        for ($tick = $firstTick; $tick <= $to && $tickCount < 40; $tick += $step) {
            $tx = self::MARGIN + ($tick - $from) / max(1, $to - $from) * $plotW;
            $canvas->line($tx, $axisY - 6, $tx, $axisY + 6, '#8a99a8', 1.5);
            $tickLabels[] = [$tx, (string) $tick];
            $tickCount++;
        }

        // Сначала все выноски, затем боксы (линия не должна перечёркивать чужой
        // текст), и только потом точки поверх оси.
        foreach ($items as $item) {
            $lane     = (int) $item['lane'];
            $cx       = (float) $item['cx'];
            $boxH     = (int) $item['boxH'];
            $boxBottom = $item['side'] === 'above'
                ? $axisY - 18 - $lane * self::LANE_H
                : null;
            $boxY = $item['side'] === 'above'
                ? (int) $boxBottom - $boxH
                : $axisY + 44 + $lane * self::LANE_H;
            $anchorY = $item['side'] === 'above' ? (int) $boxBottom : $boxY;

            $canvas->line((float) $item['x'], (float) $axisY, (float) $item['x'], (float) $anchorY, '#c3ceda', 1.2);

            if (abs($cx - $item['x']) > 4) {
                $canvas->line((float) $item['x'], (float) $anchorY, $cx, (float) $anchorY, '#c3ceda', 1.2);
            }
        }

        foreach ($items as $item) {
            $kindColor = self::KIND_COLORS[$item['kind']] ?? '#5a6b7a';
            $lane      = (int) $item['lane'];
            $cx        = (float) $item['cx'];
            $boxX      = $cx - self::LABEL_W / 2;
            $boxH      = (int) $item['boxH'];
            $boxY      = $item['side'] === 'above'
                ? $axisY - 18 - $lane * self::LANE_H - $boxH
                : $axisY + 44 + $lane * self::LANE_H;

            $canvas->roundedRect($boxX, $boxY, self::LABEL_W, $boxH, 7, '#ffffff', '#d7e0ea', 1.2);
            $canvas->text($item['date'], $boxX + 10, $boxY + 19, 13, $kindColor, 'start', true);

            $lineY = $boxY + 36;

            foreach ($item['lines'] as $line) {
                $canvas->text($line, $boxX + 10, $lineY, 13, '#12212e');
                $lineY += 17;
            }
        }

        foreach ($items as $item) {
            $kindColor = self::KIND_COLORS[$item['kind']] ?? '#5a6b7a';
            $canvas->roundedRect((float) $item['x'] - 6, $axisY - 6, 12, 12, 6, $kindColor, '#ffffff', 1.6);
        }

        foreach ($tickLabels as [$tx, $label]) {
            $canvas->text($label, (float) $tx, $axisY + 22, 13, '#5a6b7a', 'middle');
        }

        if ($watermark !== '') {
            $canvas->watermark($watermark);
        }

        $path = $canvas->save();

        return [
            'path'    => $path,
            'width'   => $canvas->width(),
            'height'  => $canvas->height(),
            'count'   => count($events),
            'scale'   => $scale,
            'omitted' => (int) ($timeline['omitted'] ?? 0),
        ];
    }

    private function tickStep(float $span): int
    {
        $span = max(1.0, $span);

        for ($pow = 0; $pow <= 9; $pow++) {
            $base = 10 ** $pow;

            foreach ([1, 2, 5] as $mult) {
                $step = (int) ($base * $mult);

                if ($step > 0 && $span / $step <= 10) {
                    return $step;
                }
            }
        }

        return (int) max(1.0, ceil($span / 10));
    }

    /**
     * @param list<float> $used занятые центры подписей в дорожке
     */
    private function fits(array $used, float $cx): bool
    {
        foreach ($used as $other) {
            if (abs($other - $cx) < self::LABEL_W + 8) {
                return false;
            }
        }

        return true;
    }
}
