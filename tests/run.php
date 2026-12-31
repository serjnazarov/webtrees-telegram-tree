<?php

declare(strict_types=1);

/**
 * Автономные проверки рендеров модуля telegram-tree (только PHP + GD,
 * webtrees и база не нужны).
 *
 * Запуск: php tests/run.php
 */

require __DIR__ . '/../module/autoload.php';

use Nazarov\Webtrees\Module\TelegramTree\Render\GdCanvas;
use Nazarov\Webtrees\Module\TelegramTree\Render\RelationRenderer;
use Nazarov\Webtrees\Module\TelegramTree\Render\StatsRenderer;
use Nazarov\Webtrees\Module\TelegramTree\Render\TimelineRenderer;
use Nazarov\Webtrees\Module\TelegramTree\Render\TreeRenderer;

$failures = 0;
$checks   = 0;

function check(bool $ok, string $label): void
{
    global $failures, $checks;

    $checks++;

    if ($ok) {
        echo "  ok   {$label}\n";
    } else {
        $failures++;
        echo "  FAIL {$label}\n";
    }
}

/**
 * @return array{w:int,h:int,pixels:array<int,array{int,int,int}>}
 */
function loadPng(string $path): array
{
    $img = imagecreatefrompng($path);

    if ($img === false) {
        throw new RuntimeException('Не удалось открыть PNG: ' . $path);
    }

    $w = imagesx($img);
    $h = imagesy($img);
    $pixels = [];

    for ($y = 0; $y < $h; $y++) {
        $row = [];
        for ($x = 0; $x < $w; $x++) {
            $rgb = imagecolorat($img, $x, $y);
            $row[$x] = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
        }
        $pixels[$y] = $row;
    }

    imagedestroy($img);

    return ['w' => $w, 'h' => $h, 'pixels' => $pixels];
}

/**
 * @return array{changed:int,maxX:int,maxY:int,minX:int,minY:int,w:int,h:int}
 */
function diffPng(string $a, string $b): array
{
    $pa = loadPng($a);
    $pb = loadPng($b);

    if ($pa['w'] !== $pb['w'] || $pa['h'] !== $pb['h']) {
        return ['changed' => -1, 'maxX' => 0, 'maxY' => 0, 'minX' => 0, 'minY' => 0, 'w' => $pa['w'], 'h' => $pa['h']];
    }

    $changed = 0;
    $minX = PHP_INT_MAX;
    $minY = PHP_INT_MAX;
    $maxX = -1;
    $maxY = -1;

    for ($y = 0; $y < $pa['h']; $y++) {
        for ($x = 0; $x < $pa['w']; $x++) {
            if ($pa['pixels'][$y][$x] !== $pb['pixels'][$y][$x]) {
                $changed++;
                $minX = min($minX, $x);
                $minY = min($minY, $y);
                $maxX = max($maxX, $x);
                $maxY = max($maxY, $y);
            }
        }
    }

    return compact('changed', 'minX', 'minY', 'maxX', 'maxY') + ['w' => $pa['w'], 'h' => $pa['h']];
}

function hasColor(string $path, array $rgb, int $minCount = 1): bool
{
    $p = loadPng($path);
    $count = 0;

    foreach ($p['pixels'] as $row) {
        foreach ($row as $px) {
            if ($px === $rgb) {
                $count++;
            }
        }
    }

    return $count >= $minCount;
}

function uniqueColors(string $path): int
{
    $p = loadPng($path);
    $seen = [];

    foreach ($p['pixels'] as $row) {
        foreach ($row as $px) {
            $seen[$px[0] . ',' . $px[1] . ',' . $px[2]] = true;
        }
    }

    return count($seen);
}

/** Минимальная схема: родители сверху, ребёнок снизу. */
function treeChart(): array
{
    return [
        'people' => [
            'I2' => ['name' => 'Иванов Пётр Сергеевич', 'dates' => '10.05.1900–20.02.1975'],
            'I1' => ['name' => 'Иванова Анна Ивановна', 'dates' => '12.03.1905–01.11.1980'],
            'I3' => ['name' => 'Иванов Алексей Петрович', 'dates' => '01.01.1930–05.05.2000'],
            'I4' => ['name' => 'Иванова Мария Алексеевна', 'dates' => '03.04.1935'],
        ],
        'rows' => [
            -1 => ['I2', 'I1'],
            0 => ['I3'],
            1 => ['I4'],
        ],
        'edges' => [
            ['from' => 'I2', 'to' => 'I3'],
            ['from' => 'I1', 'to' => 'I3'],
            ['from' => 'I3', 'to' => 'I4'],
        ],
        'truncated' => false,
        'spouses' => [],
    ];
}

/** Схема потомков с парами. */
function spousesChart(): array
{
    return [
        'people' => [
            'I10' => ['name' => 'Петров Василий Семёнович', 'dates' => '1950'],
            'I20' => ['name' => 'Петрова Елена Ивановна', 'dates' => '1952'],
            'I11' => ['name' => 'Петров Иван Васильевич', 'dates' => '1975'],
        ],
        'rows' => [
            0 => ['I10'],
            1 => ['I11'],
        ],
        'edges' => [
            ['from' => 'I10', 'to' => 'I11'],
        ],
        'truncated' => false,
        'spouses' => ['I10' => 'I20'],
    ];
}

function timelineData(): array
{
    return [
        'events' => [
            ['year' => 1900, 'month' => 5, 'day' => 10, 'kind' => 'birth', 'date' => '10.05.1900', 'text' => 'Рождение'],
            ['year' => 1925, 'month' => 8, 'day' => 12, 'kind' => 'marriage', 'date' => '08.1925', 'text' => 'Брак: Анна Ивановна'],
            ['year' => 1928, 'month' => 6, 'day' => 6, 'kind' => 'child', 'date' => '06.1928', 'text' => 'Рождение ребёнка: Пётр'],
            ['year' => 1930, 'month' => 0, 'day' => 0, 'kind' => 'child', 'date' => '1930', 'text' => 'Рождение ребёнка: Мария'],
            ['year' => 1975, 'month' => 2, 'day' => 20, 'kind' => 'death', 'date' => '20.02.1975', 'text' => 'Смерть'],
        ],
        'omitted' => 0,
        'total'   => 5,
        'label'   => 'Иванов Пётр Сергеевич, 10.05.1900–20.02.1975',
    ];
}

function statsData(): array
{
    return [
        'tree_title' => 'Тестовое дерево',
        'persons' => 120, 'males' => 60, 'females' => 58, 'unknown_sex' => 2,
        'living' => 70, 'deceased' => 50, 'families' => 40, 'with_birth' => 100,
        'birth_min' => 1850, 'birth_max' => 2020,
        'avg_lifespan' => 62, 'lifespan_count' => 40,
        'longest_lifespan' => ['years' => 99, 'name' => 'Иванов Иван'],
        'largest_family' => 7,
        'top_surnames' => [['name' => 'Иванов', 'count' => 20]],
        'top_places' => [['name' => 'Москва', 'count' => 15]],
    ];
}

$tmp = [];

try {
    echo "GdCanvas / watermark\n";

    $canvas = new GdCanvas(400, 300, '#ffffff');
    $plain = $canvas->save();
    $tmp[] = $plain;

    $canvas = new GdCanvas(400, 300, '#ffffff');
    $canvas->watermark('nazarovfamily.ru');
    $marked = $canvas->save();
    $tmp[] = $marked;

    $diff = diffPng($plain, $marked);
    check($diff['changed'] > 50, 'водяной знак меняет пиксели');
    check($diff['minX'] > 150 && $diff['minY'] > 150, 'водяной знак только в правом нижнем углу');
    check($diff['maxX'] < 400 && $diff['maxY'] < 300, 'водяной знак внутри холста');

    $canvas = new GdCanvas(400, 300, '#ffffff');
    $canvas->watermark("a\r\nb\tc");
    $multi = $canvas->save();
    $tmp[] = $multi;
    check(diffPng($plain, $multi)['changed'] > 20, 'переносы/табы в тексте не ломают подпись');

    $canvas = new GdCanvas(400, 300, '#ffffff');
    $canvas->watermark(str_repeat('очень длинная подпись сайта ', 6));
    $long = $canvas->save();
    $tmp[] = $long;
    check(diffPng($plain, $long)['changed'] > 20, 'длинная подпись уменьшается/обрезается и рисуется');

    $canvas = new GdCanvas(400, 300, '#ffffff');
    $canvas->watermark('   ');
    $empty = $canvas->save();
    $tmp[] = $empty;
    check(diffPng($plain, $empty)['changed'] === 0, 'пустой водяной знак не меняет картинку');

    echo "TreeRenderer\n";

    $renderer = new TreeRenderer();
    $base = $renderer->render(treeChart(), 4000);
    $tmp[] = $base['path'];
    check($base['width'] <= 4000 && $base['height'] <= 4000, 'базовая схема в пределах 4000 px');
    check($base['count'] === 4, 'счётчик персон = 4');
    check(uniqueColors($base['path']) > 20, 'в схеме есть текст и цвета');

    $wm = $renderer->render(treeChart(), 4000, 'nazarovfamily.ru');
    $tmp[] = $wm['path'];
    $wdiff = diffPng($base['path'], $wm['path']);
    check($wdiff['changed'] > 50, 'водяной знак на схеме меняет пиксели');
    check($wdiff['minX'] > $wdiff['w'] / 2, 'водяной знак на схеме справа');
    check($wdiff['minY'] > $wdiff['h'] / 2, 'водяной знак на схеме снизу');

    // Широкая схема: 24 человека в одном ряду — раньше масштаб 0.35 мог
    // выдать холст больше maxPixels и съесть память.
    $wide = [
        'people' => [], 'rows' => [0 => [], 1 => [], 2 => []], 'edges' => [],
        'truncated' => true, 'spouses' => [],
    ];
    for ($i = 0; $i < 24; $i++) {
        $id = 'X' . $i;
        $wide['people'][$id] = ['name' => 'Персона Номер ' . $i, 'dates' => '1900–1980'];
        $wide['rows'][0][] = $id;
    }
    $wideFile = $renderer->render($wide, 1200);
    $tmp[] = $wideFile['path'];
    check($wideFile['width'] <= 1200 && $wideFile['height'] <= 1200, 'широкая схема укладывается в maxPixels');
    check($wideFile['width'] * $wideFile['height'] <= 8_000_000, 'площадь холста в пределах лимита');

    $pairs = $renderer->render(spousesChart(), 4000);
    $tmp[] = $pairs['path'];
    check(hasColor($pairs['path'], [247, 244, 238], 100), 'бокс супруга нарисован своим цветом');
    check(uniqueColors($pairs['path']) > 20, 'схема с парой содержит текст');

    echo "RelationRenderer\n";

    $relResult = [
        'common' => ['name' => 'Иванов Пётр Сергеевич', 'dates' => '1900–1975'],
        'path_a' => [['name' => 'Иванов Алексей Петрович', 'dates' => '1930–2000']],
        'path_b' => [['name' => 'Петрова Мария Петровна', 'dates' => '1935']],
    ];
    $rel = (new RelationRenderer())->render($relResult, 2400);
    $tmp[] = $rel['path'];
    $relWm = (new RelationRenderer())->render($relResult, 2400, 'nazarovfamily.ru');
    $tmp[] = $relWm['path'];
    check(diffPng($rel['path'], $relWm['path'])['changed'] > 30, 'водяной знак на схеме родства');

    echo "StatsRenderer\n";

    $stats = (new StatsRenderer())->render(statsData(), 2400, 'ru');
    $tmp[] = $stats['path'];
    $statsWm = (new StatsRenderer())->render(statsData(), 2400, 'ru', 'nazarovfamily.ru');
    $tmp[] = $statsWm['path'];
    check($stats['width'] === 1400 && $stats['height'] === 900, 'статистика 1400×900 по умолчанию');
    check(diffPng($stats['path'], $statsWm['path'])['changed'] > 30, 'водяной знак на статистике');
    $statsSmall = (new StatsRenderer())->render(statsData(), 800, 'ru');
    $tmp[] = $statsSmall['path'];
    check(max($statsSmall['width'], $statsSmall['height']) <= 800, 'статистика уважает maxPixels');

    echo "TimelineRenderer\n";

    $tl = (new TimelineRenderer())->render(timelineData(), 4000, 'ru', 'nazarovfamily.ru');
    $tmp[] = $tl['path'];
    check($tl['width'] <= 4000 && $tl['height'] <= 4000, 'хронология в пределах maxPixels');
    check($tl['count'] === 5, 'счётчик событий = 5');
    check(uniqueColors($tl['path']) > 20, 'хронология содержит цвета и текст');

    $tlEn = (new TimelineRenderer())->render(timelineData(), 4000, 'en');
    $tmp[] = $tlEn['path'];
    check($tlEn['width'] > 0 && $tlEn['height'] > 0, 'английская хронология рисуется');

    // События в одном году и на краях диапазона.
    $sameYear = [
        'events' => [
            ['year' => 2000, 'month' => 1, 'day' => 1, 'kind' => 'birth', 'date' => '01.01.2000', 'text' => 'Рождение'],
            ['year' => 2000, 'month' => 12, 'day' => 31, 'kind' => 'marriage', 'date' => '31.12.2000', 'text' => 'Брак: Иван'],
        ],
        'omitted' => 0, 'total' => 2, 'label' => 'Один год',
    ];
    $same = (new TimelineRenderer())->render($sameYear, 4000, 'ru');
    $tmp[] = $same['path'];
    check($same['width'] > 0 && $same['height'] > 0, 'два события одного года не делят на ноль');

    // 24 события в узком диапазоне — все подписи должны уместиться на холсте.
    $denseEvents = [];
    for ($i = 0; $i < 24; $i++) {
        $denseEvents[] = [
            'year' => 1950 + intdiv($i, 2), 'month' => ($i % 12) + 1, 'day' => 10,
            'kind' => $i % 2 === 0 ? 'child' : 'marriage',
            'date' => '10.' . sprintf('%02d', ($i % 12) + 1) . '.' . (1950 + intdiv($i, 2)),
            'text' => 'Событие номер ' . $i . ' с длинным описанием',
        ];
    }
    $dense = (new TimelineRenderer())->render(['events' => $denseEvents, 'omitted' => 3, 'total' => 27, 'label' => 'Плотная хронология'], 4000, 'ru');
    $tmp[] = $dense['path'];
    check($dense['width'] <= 4000 && $dense['height'] <= 4000, '24 события: холст в пределах лимита');
    check($dense['omitted'] === 3, 'хронология возвращает число скрытых событий');
    check($dense['height'] > 520, 'плотная хронология выше базовой (дорожки подписей)');
} finally {
    foreach ($tmp as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

echo "\n{$checks} проверок, провалов: {$failures}\n";

exit($failures === 0 ? 0 : 1);
