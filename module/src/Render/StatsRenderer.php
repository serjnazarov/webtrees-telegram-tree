<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Render;

use Nazarov\Webtrees\Module\TelegramTree\Services\Lang;

/**
 * PNG-инфографика для /stats: 9 плиток с ключевыми числами дерева.
 * Рисуется напрямую через GD (см. GdCanvas), без SVG/Imagick.
 */
final class StatsRenderer
{
    private const W = 1400;
    private const H = 900;
    private const MARGIN = 32;
    private const GAP = 18;
    private const HEADER_H = 108;

    /**
     * @param array<string,mixed> $stats результат Stats::collect()
     *
     * @return array{path:string,width:int,height:int}
     */
    public function render(array $stats, int $maxPixels = 2400, string $lang = Lang::EN, string $watermark = ''): array
    {
        $lang  = Lang::normalize($lang);
        $scale = min(1.0, max(1, $maxPixels) / max(self::W, self::H));
        $scale = max($scale, 1 / max(self::W, self::H));
        $canvas = new GdCanvas(
            max(1, (int) floor(self::W * $scale)),
            max(1, (int) floor(self::H * $scale)),
            '#eef2f7',
            $scale,
            $scale
        );

        $title = Lang::translate($lang, 'Дерево «{title}» в цифрах', ['title' => (string) ($stats['tree_title'] ?? '')]);
        $canvas->text($title, self::MARGIN, 62, 40, '#12212e', 'start', true);
        $canvas->text(
            Lang::translate($lang, 'Статистика webtrees · срез на {date}', ['date' => date('d.m.Y')]),
            self::MARGIN,
            95,
            20,
            '#5a6b7a'
        );

        $tileW = (int) floor((self::W - self::MARGIN * 2 - self::GAP * 2) / 3);
        $tileH = (int) floor((self::H - self::MARGIN * 2 - self::HEADER_H - self::GAP * 2) / 3);

        $persons   = (int) ($stats['persons'] ?? 0);
        $males     = (int) ($stats['males'] ?? 0);
        $females   = (int) ($stats['females'] ?? 0);
        $unknown   = (int) ($stats['unknown_sex'] ?? 0);
        $living    = (int) ($stats['living'] ?? 0);
        $deceased  = (int) ($stats['deceased'] ?? 0);
        $families  = (int) ($stats['families'] ?? 0);
        $withBirth = (int) ($stats['with_birth'] ?? 0);
        $birthMin  = $stats['birth_min'] ?? null;
        $birthMax  = $stats['birth_max'] ?? null;
        $longest   = is_array($stats['longest_lifespan'] ?? null) ? $stats['longest_lifespan'] : null;
        $largest   = (int) ($stats['largest_family'] ?? 0);
        $avgLife   = $stats['avg_lifespan'] ?? null;

        $sexSub = Lang::translate($lang, 'мужчин {m} · женщин {f}', ['m' => $males, 'f' => $females]);
        if ($unknown > 0) {
            $sexSub .= Lang::translate($lang, ' · без пола {n}', ['n' => $unknown]);
        }

        $tiles = [
            [
                'title' => Lang::translate($lang, 'ПЕРСОН'),
                'value' => (string) $persons,
                'sub'   => $sexSub,
            ],
            [
                'title' => Lang::translate($lang, 'СЕМЕЙ'),
                'value' => (string) $families,
                'sub'   => $largest > 0
                    ? Lang::translate($lang, 'самая большая — {n} детей', ['n' => $largest])
                    : Lang::translate($lang, 'нет данных о детях'),
            ],
            [
                'title' => Lang::translate($lang, 'ЖИВЫХ / УМЕРШИХ'),
                'value' => $living . ' / ' . $deceased,
                'sub'   => $persons > 0
                    ? Lang::translate($lang, 'доля известных дат смерти: {pct}%', ['pct' => (int) round($deceased * 100 / $persons)])
                    : '',
            ],
            [
                'title' => Lang::translate($lang, 'ГОДЫ РОЖДЕНИЯ'),
                'value' => ($birthMin !== null && $birthMax !== null) ? $birthMin . '–' . $birthMax : '—',
                'sub'   => Lang::translate($lang, 'с датой рождения: {n}', ['n' => $withBirth]),
            ],
            [
                'title' => Lang::translate($lang, 'СРЕДНЯЯ ЖИЗНЬ'),
                'value' => $avgLife !== null
                    ? $avgLife . ' ' . self::yearsWord((int) $avgLife, $lang)
                    : '—',
                'sub'   => Lang::translate($lang, 'по {n} персонам с обеими датами', ['n' => (int) ($stats['lifespan_count'] ?? 0)]),
            ],
            [
                'title' => Lang::translate($lang, 'ДОЛГОЖИТЕЛЬ'),
                'value' => $longest !== null
                    ? (int) $longest['years'] . ' ' . self::yearsWord((int) $longest['years'], $lang)
                    : '—',
                'sub'   => $longest !== null ? (string) $longest['name'] : Lang::translate($lang, 'нет полных дат'),
            ],
            [
                'title' => Lang::translate($lang, 'ТОП ФАМИЛИЙ'),
                'lines' => $this->listLines($stats['top_surnames'] ?? []),
            ],
            [
                'title' => Lang::translate($lang, 'МЕСТА РОЖДЕНИЯ'),
                'lines' => $this->listLines($stats['top_places'] ?? []),
            ],
            [
                'title' => Lang::translate($lang, 'ПОЛНОТА ДАННЫХ'),
                'value' => $persons > 0 ? (int) round($withBirth * 100 / $persons) . '%' : '—',
                'sub'   => Lang::translate($lang, '{a} из {b} персон с датой рождения', ['a' => $withBirth, 'b' => $persons]),
            ],
        ];

        $index = 0;

        foreach ($tiles as $tile) {
            $col = $index % 3;
            $row = intdiv($index, 3);
            $x   = self::MARGIN + $col * ($tileW + self::GAP);
            $y   = self::MARGIN + self::HEADER_H + $row * ($tileH + self::GAP);
            $this->tile($canvas, $x, $y, $tileW, $tileH, $tile);
            $index++;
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

    private static function yearsWord(int $n, string $lang = Lang::RU): string
    {
        $n = abs($n);

        if (Lang::normalize($lang) === Lang::EN) {
            return $n === 1 ? 'year' : 'years';
        }

        $mod100 = $n % 100;
        $mod10  = $n % 10;

        if ($mod100 >= 11 && $mod100 <= 14) {
            return 'лет';
        }

        return match ($mod10) {
            1       => 'год',
            2, 3, 4 => 'года',
            default => 'лет',
        };
    }

    /**
     * @param list<array{name:string,count:int}> $items
     *
     * @return list<string>
     */
    private function listLines(array $items): array
    {
        $lines = [];

        foreach (array_slice($items, 0, 5) as $i => $item) {
            $lines[] = ($i + 1) . '. ' . (string) $item['name'] . ' — ' . (int) $item['count'];
        }

        return $lines !== [] ? $lines : ['—'];
    }

    /**
     * @param array{title:string,value?:string,sub?:string,lines?:list<string>} $tile
     */
    private function tile(GdCanvas $canvas, int $x, int $y, int $w, int $h, array $tile): void
    {
        $canvas->roundedRect($x, $y, $w, $h, 12, '#ffffff', '#d7e0ea', 1.5);
        $canvas->text($tile['title'], $x + 22, $y + 34, 18, '#5a6b7a');

        if (isset($tile['value'])) {
            $canvas->textFitted($tile['value'], $x + 22, $y + 104, 52, '#12212e', $w - 44, 'start', true, 0.8);
        }

        if (isset($tile['sub']) && $tile['sub'] !== '') {
            $subLines = GdCanvas::wrap((string) $tile['sub'], $w - 44, 18, 2);

            foreach ($subLines as $i => $line) {
                $canvas->text(
                    $line,
                    $x + 22,
                    $y + $h - 26 - (count($subLines) - 1 - $i) * 22,
                    18,
                    '#5a6b7a'
                );
            }
        }

        if (isset($tile['lines'])) {
            $lineY = $y + 66;

            foreach ($tile['lines'] as $line) {
                $canvas->textFitted((string) $line, $x + 22, $lineY, 19, '#12212e', $w - 44, 'start', false, 0.75);
                $lineY += 28;
            }
        }
    }
}
