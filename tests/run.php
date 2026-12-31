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
 * @return array{0:\GdImage,1:int,2:int}
 */
function openPng(string $path): array
{
    $img = imagecreatefrompng($path);

    if ($img === false) {
        throw new RuntimeException('Не удалось открыть PNG: ' . $path);
    }

    return [$img, imagesx($img), imagesy($img)];
}

/**
 * @return array{changed:int,minX:int,minY:int,maxX:int,maxY:int,w:int,h:int,samples:list<array{0:array{int,int,int},1:array{int,int,int}}>}
 */
function diffPng(string $a, string $b): array
{
    [$ia, $wa, $ha] = openPng($a);
    [$ib, $wb, $hb] = openPng($b);

    if ($wa !== $wb || $ha !== $hb) {
        imagedestroy($ia);
        imagedestroy($ib);

        return ['changed' => -1, 'minX' => 0, 'minY' => 0, 'maxX' => 0, 'maxY' => 0, 'w' => $wa, 'h' => $ha, 'samples' => []];
    }

    $changed = 0;
    $minX = PHP_INT_MAX;
    $minY = PHP_INT_MAX;
    $maxX = -1;
    $maxY = -1;
    $samples = [];

    for ($y = 0; $y < $ha; $y++) {
        for ($x = 0; $x < $wa; $x++) {
            $pa = imagecolorat($ia, $x, $y);
            $pb = imagecolorat($ib, $x, $y);

            if ($pa !== $pb) {
                $changed++;
                $minX = min($minX, $x);
                $minY = min($minY, $y);
                $maxX = max($maxX, $x);
                $maxY = max($maxY, $y);

                if (count($samples) < 5) {
                    $samples[] = [
                        [($pa >> 16) & 0xFF, ($pa >> 8) & 0xFF, $pa & 0xFF],
                        [($pb >> 16) & 0xFF, ($pb >> 8) & 0xFF, $pb & 0xFF],
                    ];
                }
            }
        }
    }

    imagedestroy($ia);
    imagedestroy($ib);

    return compact('changed', 'minX', 'minY', 'maxX', 'maxY', 'samples') + ['w' => $wa, 'h' => $ha];
}

function hasColor(string $path, array $rgb, int $minCount = 1): bool
{
    [$img, $w, $h] = openPng($path);
    $count = 0;

    for ($y = 0; $y < $h && $count < $minCount; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $c = imagecolorat($img, $x, $y);

            if ([($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF] === $rgb) {
                $count++;

                if ($count >= $minCount) {
                    break;
                }
            }
        }
    }

    imagedestroy($img);

    return $count >= $minCount;
}

function uniqueColors(string $path): int
{
    [$img, $w, $h] = openPng($path);
    $seen = [];

    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $seen[imagecolorat($img, $x, $y)] = true;
        }
    }

    imagedestroy($img);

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

/** Схема потомков с парой. */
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

/** Звезда: корень и $count детей в одном ряду. */
function starChart(int $count): array
{
    $chart = [
        'people' => ['ROOT' => ['name' => 'Корень Родоначальник', 'dates' => '1800–1870']],
        'rows' => [0 => ['ROOT'], 1 => []],
        'edges' => [],
        'truncated' => false,
        'spouses' => [],
    ];

    for ($i = 0; $i < $count; $i++) {
        $id = 'K' . $i;
        $chart['people'][$id] = ['name' => 'Потомок Номер ' . $i, 'dates' => '1850–1920'];
        $chart['rows'][1][] = $id;
        $chart['edges'][] = ['from' => 'ROOT', 'to' => $id];
    }

    return $chart;
}

function timelineData(): array
{
    return [
        'events' => [
            ['year' => 1900, 'month' => 5, 'day' => 10, 'kind' => 'birth', 'date' => '10.05.1900', 'text' => 'Рождение'],
            ['year' => 1925, 'month' => 8, 'day' => 12, 'kind' => 'marriage', 'date' => 'авг 1925', 'text' => 'Брак: Анна Ивановна'],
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

    $translucent = false;

    foreach ($diff['samples'] as [$before, $after]) {
        // Полупрозрачный серый поверх белого светлее исходного цвета (100,116,139).
        if ($after[0] > 150 && $after[1] > 150 && $after[2] > 150) {
            $translucent = true;
        }
    }

    check($translucent, 'водяной знак полупрозрачный (альфа-блендинг)');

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

    $canvas = new GdCanvas(40, 30, '#ffffff');
    $canvas->watermark('nazarovfamily.ru');
    $tiny = $canvas->save();
    $tmp[] = $tiny;
    check(openPng($tiny)[1] === 40, 'крошечный холст не ломается');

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

    // Широкая звезда: 24 ребёнка в один ряд — холст должен уложиться в лимит.
    $wideFile = $renderer->render(starChart(24), 1200);
    $tmp[] = $wideFile['path'];
    check($wideFile['width'] <= 1200 && $wideFile['height'] <= 1200, 'широкая схема укладывается в maxPixels');
    check($wideFile['width'] > 1000, 'широкая схема действительно широкая и ужата');
    check($wideFile['width'] * $wideFile['height'] <= 8_000_000, 'площадь холста в пределах лимита');

    // 399 детей при maxPixels=800: нижний порог масштаба раньше ломал лимит.
    $huge = $renderer->render(starChart(399), 800);
    $tmp[] = $huge['path'];
    check($huge['width'] <= 800 && $huge['height'] <= 800, '399 потомков при maxPixels=800 не превышают лимит');

    $single = $renderer->render([
        'people' => ['I1' => ['name' => 'Один Человек', 'dates' => '1900–1980']],
        'rows' => [0 => ['I1']],
        'edges' => [],
        'truncated' => false,
        'spouses' => [],
    ], 4000);
    $tmp[] = $single['path'];
    check($single['width'] > 0 && $single['height'] > 0, 'один человек без связей рисуется');

    $pairs = $renderer->render(spousesChart(), 4000);
    $tmp[] = $pairs['path'];
    check(hasColor($pairs['path'], [247, 244, 238], 100), 'бокс супруга нарисован своим цветом');
    check(uniqueColors($pairs['path']) > 20, 'схема с парой содержит текст');

    // Коллизии: цикл в рёбрах не должен вешать рендер.
    $cyclic = [
        'people' => [
            'A' => ['name' => 'Цикл Первый', 'dates' => '1900'],
            'B' => ['name' => 'Цикл Второй', 'dates' => '1920'],
        ],
        'rows' => [0 => ['A'], 1 => ['B']],
        'edges' => [['from' => 'A', 'to' => 'B'], ['from' => 'B', 'to' => 'A']],
        'truncated' => false,
        'spouses' => [],
    ];
    $cycled = $renderer->render($cyclic, 4000);
    $tmp[] = $cycled['path'];
    check($cycled['width'] > 0, 'цикл в рёбрах не ломает укладку');

    echo "RelationRenderer\n";

    $relResult = [
        'common' => ['name' => 'Иванов Пётр Сергеевич', 'dates' => '1900–1975'],
        'path_a' => [['name' => 'Иванов Алексей Петрович', 'dates' => '1930–2000']],
        'path_b' => [['name' => 'Петрова Мария Петровна', 'dates' => '1935']],
    ];
    $rel = (new RelationRenderer())->render($relResult, 2400);
    $tmp[] = $rel['path'];
    check(hasColor($rel['path'], [255, 247, 230], 100), 'бокс общего предка залит цветом');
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
    $statsTiny = (new StatsRenderer())->render(statsData(), 100, 'ru');
    $tmp[] = $statsTiny['path'];
    check(max($statsTiny['width'], $statsTiny['height']) <= 100, 'статистика уважает крошечный maxPixels');

    set_error_handler(static function (int $severity, string $message): bool {
        throw new ErrorException($message, 0, $severity);
    });

    try {
        $statsEmpty = (new StatsRenderer())->render([], 2400, 'ru');
        $tmp[] = $statsEmpty['path'];
        $noWarning = true;
    } catch (Throwable $e) {
        $noWarning = false;
        echo '  (предупреждение/ошибка: ' . $e->getMessage() . ")\n";
    } finally {
        restore_error_handler();
    }

    check($noWarning, 'пустая статистика рисуется без предупреждений PHP');

    echo "TimelineRenderer\n";

    $tl = (new TimelineRenderer())->render(timelineData(), 4000, 'ru', 'nazarovfamily.ru');
    $tmp[] = $tl['path'];
    check($tl['width'] <= 4000 && $tl['height'] <= 4000, 'хронология в пределах maxPixels');
    check($tl['count'] === 5, 'счётчик событий = 5');
    check(uniqueColors($tl['path']) > 20, 'хронология содержит цвета и текст');

    $tlNoWm = (new TimelineRenderer())->render(timelineData(), 4000, 'ru');
    $tmp[] = $tlNoWm['path'];
    check(diffPng($tlNoWm['path'], $tl['path'])['changed'] > 30, 'водяной знак на хронологии');

    $tlEn = (new TimelineRenderer())->render(timelineData(), 4000, 'en');
    $tmp[] = $tlEn['path'];
    check($tlEn['width'] > 0 && $tlEn['height'] > 0, 'английская хронология рисуется');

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

    $one = [
        'events' => [
            ['year' => 1999, 'month' => 0, 'day' => 0, 'kind' => 'birth', 'date' => '1999', 'text' => 'Рождение'],
        ],
        'omitted' => 0, 'total' => 1, 'label' => 'Одно событие',
    ];
    $singleTl = (new TimelineRenderer())->render($one, 4000, 'ru');
    $tmp[] = $singleTl['path'];
    check($singleTl['width'] > 0, 'одно событие рисуется');

    $threw = false;

    try {
        (new TimelineRenderer())->render(['events' => [], 'total' => 0, 'omitted' => 0], 4000, 'ru');
    } catch (RuntimeException) {
        $threw = true;
    }

    check($threw, 'пустая хронология бросает исключение');

    // Очень длинное слово без пробелов не должно вылезать за пределы холста.
    $longWord = [
        'events' => [
            ['year' => 2000, 'month' => 1, 'day' => 1, 'kind' => 'birth', 'date' => '01.01.2000', 'text' => str_repeat('Оченьдлинноесловобезпробелов', 5)],
            ['year' => 2010, 'month' => 1, 'day' => 1, 'kind' => 'death', 'date' => '01.01.2010', 'text' => 'Смерть'],
        ],
        'omitted' => 0, 'total' => 2, 'label' => 'Длинное слово',
    ];
    $longFile = (new TimelineRenderer())->render($longWord, 4000, 'ru');
    $tmp[] = $longFile['path'];
    check($longFile['width'] <= 4000 && $longFile['height'] <= 4000, 'длинное слово не ломает хронологию');

    // 24 события в узком диапазоне: все подписи умещаются на холсте.
    $denseEvents = [];

    for ($i = 0; $i < 24; $i++) {
        $denseEvents[] = [
            'year' => 1950 + intdiv($i, 2), 'month' => ($i % 12) + 1, 'day' => 10,
            'kind' => ['child', 'marriage', 'baptism'][$i % 3],
            'date' => '10.' . sprintf('%02d', ($i % 12) + 1) . '.' . (1950 + intdiv($i, 2)),
            'text' => 'Событие номер ' . $i . ' с длинным описанием',
        ];
    }

    $dense = (new TimelineRenderer())->render(['events' => $denseEvents, 'omitted' => 3, 'total' => 27, 'label' => 'Плотная хронология'], 4000, 'ru');
    $tmp[] = $dense['path'];
    check($dense['width'] <= 4000 && $dense['height'] <= 4000, '24 события: холст в пределах лимита');
    check($dense['omitted'] === 3, 'хронология возвращает число скрытых событий');
    check($dense['height'] > 450, 'плотная хронология выше базовой (дорожки подписей)');

    echo "Локализация\n";

    $ru = require __DIR__ . '/../module/resources/langs/ru.php';
    $en = require __DIR__ . '/../module/resources/langs/en.php';
    $ruKeys = array_keys($ru);
    $enKeys = array_keys($en);
    sort($ruKeys);
    sort($enKeys);
    check($ruKeys === $enKeys, 'каталоги ru.php и en.php содержат одинаковые ключи (' . count($ruKeys) . ')');
} finally {
    foreach ($tmp as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

echo "\n{$checks} проверок, провалов: {$failures}\n";

exit($failures === 0 ? 0 : 1);
