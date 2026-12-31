<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Services;

use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;

/**
 * Сбор данных для схемы: кто в какое колено попадает и кто с кем соединён.
 *
 * Структура результата:
 *   people[xref] = ['name' => 'Фамилия Имя Отчество', 'dates' => 'дд.мм.гггг–дд.мм.гггг']
 *   rows         = [-3 => [xref, ...], -2 => [...], 0 => [person], 1 => [...]]  (0 — выбранная персона,
 *                  отрицательные — предки вверх, положительные — потомки вниз)
 *   edges        = [['from' => xref родителя, 'to' => xref ребёнка], ...]
 *   truncated    = true, если упёрлись в лимит людей
 */
final class ChartData
{
    public const MAX_PEOPLE = 400;

    /** Глубина «всё, что есть» — честный верхний предел, который пишем в подписи. */
    public const MAX_ALL_DEPTH = 12;

    private Visibility $visibility;

    private string $lang;

    public function __construct(private Settings $settings, string $lang = Lang::EN)
    {
        $this->visibility = new Visibility($settings);
        $this->lang       = Lang::normalize($lang);
    }

    /**
     * @return array{people: array<string,array{name:string,dates:string}>, rows: array<int,list<string>>, edges: list<array{from:string,to:string}>, truncated: bool, spouses: array<string,string>}
     */
    public function build(Tree $tree, string $xref, string $type, int $depth, bool $withSpouses = false): array
    {
        $factory = Registry::individualFactory();
        $root    = $factory->make($xref, $tree);

        if (!$root instanceof Individual || !$this->visibility->canShowIndividual($root)) {
            return ['people' => [], 'rows' => [], 'edges' => [], 'truncated' => false, 'spouses' => []];
        }

        $people = [];
        $rows   = [];
        $edges  = [];
        $seen   = [];
        $limit  = self::MAX_PEOPLE;
        $trunc  = false;

        // 1 — добавлен, 2 — уже был, 0 — упёрлись в лимит.
        $add = function (Individual $person) use (&$people, &$seen, $limit, &$trunc): int {
            $xref = $person->xref();

            if (isset($seen[$xref])) {
                return 2;
            }

            if (count($seen) >= $limit) {
                $trunc = true;

                return 0;
            }

            $seen[$xref]   = true;
            $visible       = $this->visibility->canShowIndividual($person);
            $people[$xref] = [
                'name'  => $visible ? PersonInfo::name($person) : Lang::translate($this->lang, 'Скрыто'),
                'dates' => $visible ? PersonInfo::lifespan($person, $this->lang) : '',
            ];

            return 1;
        };

        $add($root);
        $rows[0][] = $root->xref();

        if ($type === 'ancestors' || $type === 'hourglass') {
            $this->collectAncestors($root, $depth, $add, $edges, $rows, $trunc);
        }

        if ($type === 'descendants' || $type === 'hourglass') {
            $this->collectDescendants($root, $depth, $add, $edges, $rows, $trunc);
        }

        // Супруги добавляются только к корню и потомкам (строки 0 и ниже):
        // у предков супруг — это второй родитель, он уже нарисован парой.
        $spouses = [];

        if ($withSpouses && ($type === 'descendants' || $type === 'hourglass')) {
            $primaries = [];

            foreach ($rows as $row => $list) {
                if ((int) $row < 0) {
                    continue;
                }

                foreach ($list as $item) {
                    $primaries[] = (string) $item;
                }
            }

            $spouses = $this->attachSpouses($tree, $factory, $seen, $add, $trunc, array_values(array_unique($primaries)));
        }

        ksort($rows);

        return [
            'people'    => $people,
            'rows'      => $rows,
            'edges'     => $edges,
            'truncated' => $trunc,
            'spouses'   => $spouses,
        ];
    }

    /**
     * Подобрать каждому человеку схемы одного супруга для типа «потомки с
     * супругами». Правила выбора (детерминированные):
     *  1) семьи с детьми важнее бездетных; чем больше детей — тем выше;
     *  2) среди равных — неразведённый брак важнее разведённого;
     *  3) затем более ранняя дата брака; без даты — в конце;
     *  4) при полном равенстве — порядок семей в GEDCOM.
     * Скрытые в respect-режиме супруги и семьи не показываются вовсе; супруг,
     * который сам уже есть в схеме как кровный потомок, второй раз не рисуется.
     *
     * @param array<string,bool> $seen уже добавленные в схему персоны
     * @param callable(Individual):int $add
     * @param list<string> $primaries xref персон, к которым можно добавить супруга
     * @return array<string,string> xref человека => xref супруга
     */
    private function attachSpouses(
        Tree $tree,
        object $factory,
        array &$seen,
        callable $add,
        bool &$trunc,
        array $primaries
    ): array {
        $spouses = [];

        foreach ($primaries as $personXref) {
            $person = $factory->make((string) $personXref, $tree);

            if (!$person instanceof Individual) {
                continue;
            }

            $best       = null;
            $bestRank   = null;
            $bestPerson = null;

            foreach ($person->spouseFamilies() as $family) {
                if (!$family instanceof Family || !$this->visibility->canShowFamily($family)) {
                    continue;
                }

                $husband = $family->husband();
                $wife    = $family->wife();
                $spouse  = null;

                if ($husband instanceof Individual && $husband->xref() === $person->xref()) {
                    $spouse = $wife;
                } elseif ($wife instanceof Individual && $wife->xref() === $person->xref()) {
                    $spouse = $husband;
                }

                if (!$spouse instanceof Individual || $spouse->xref() === $person->xref()) {
                    continue;
                }

                $spouseXref = $spouse->xref();

                // У пары бывает две записи семьи — берём лучшую из них.
                if (isset($seen[$spouseXref]) || !$this->visibility->canShowIndividual($spouse)) {
                    continue;
                }

                $childCount = 0;

                foreach ($family->children() as $child) {
                    if ($child instanceof Individual && $this->visibility->canShowIndividual($child)) {
                        $childCount++;
                    }
                }

                $marriageDates = $family->getAllMarriageDates();
                $marriage      = $marriageDates[0] ?? null;
                $marriageKey   = $marriage instanceof \Fisharebest\Webtrees\Date
                    ? (int) $marriage->minimumDate()->year * 10000
                        + (int) $marriage->minimumDate()->month * 100
                        + (int) $marriage->minimumDate()->day
                    : PHP_INT_MAX;

                // Развод без даты тоже развод: getAllEventDates() оставил бы его за бортом.
                $divorced = count($family->facts(Gedcom::DIVORCE_EVENTS, false, null, true)) > 0;

                $rank = [
                    $childCount > 0 ? 0 : 1,
                    -$childCount,
                    $divorced ? 1 : 0,
                    $marriageKey,
                ];

                if ($bestRank === null || $rank < $bestRank) {
                    $bestRank   = $rank;
                    $best       = $spouseXref;
                    $bestPerson = $spouse;
                }
            }

            if ($best === null || !$bestPerson instanceof Individual) {
                continue;
            }

            $added = $add($bestPerson);

            if ($added === 0) {
                $trunc = true;
                continue;
            }

            // $seen теперь по ссылке: если супруг уже занят другой парой
            // (или пришёл из схемы как потомок), второй раз его не рисуем.
            if ($added !== 1) {
                continue;
            }

            $spouses[(string) $personXref] = $best;
        }

        return $spouses;
    }

    /**
     * Предки по номерам Соса-Страдоница: 1 — сам, 2/3 — отец/мать, 4..7 — деды.
     *
     * @param callable(Individual,int):bool $add
     * @param list<array{from:string,to:string}> $edges
     */
    private function collectAncestors(Individual $root, int $depth, callable $add, array &$edges, array &$rows, bool &$trunc): void
    {
        $queue     = [[1, $root]];
        $processed = 0;

        while ($queue !== []) {
            [$sosa, $person] = array_shift($queue);
            $generation      = (int) floor(log($sosa, 2));

            $processed++;

            if ($processed > self::MAX_PEOPLE * 2) {
                $trunc = true;
                break;
            }

            if ($generation >= $depth) {
                continue;
            }

            /** @var Family|null $family */
            $family = $person->childFamilies()->first();

            if (!$family instanceof Family) {
                continue;
            }

            foreach ([$family->husband(), $family->wife()] as $index => $parent) {
                if (!$parent instanceof Individual) {
                    continue;
                }

                $parentSosa = $sosa * 2 + $index;

                $added = $add($parent);

                if ($added === 0) {
                    break;
                }

                $edges[] = ['from' => $parent->xref(), 'to' => $person->xref()];

                if ($added === 1) {
                    // Слот в пирамиде: предок 2^g+k стоит на месте k из 2^g.
                    $rows[-($generation + 1)][$parentSosa - 2 ** ($generation + 1)] = $parent->xref();
                }

                $queue[] = [$parentSosa, $parent];
            }
        }
    }

    /**
     * Потомки: обход в ширину, чтобы ребёнок не попал в два колена.
     *
     * @param callable(Individual,int):bool $add
     * @param list<array{from:string,to:string}> $edges
     */
    private function collectDescendants(Individual $root, int $depth, callable $add, array &$edges, array &$rows, bool &$trunc): void
    {
        $frontier = [$root];

        for ($generation = 0; $generation < $depth && $frontier !== []; $generation++) {
            $next = [];

            foreach ($frontier as $person) {
                foreach ($person->spouseFamilies() as $family) {
                    if (!$family instanceof Family) {
                        continue;
                    }

                    foreach ($family->children() as $child) {
                        if (!$child instanceof Individual) {
                            continue;
                        }

                        $added = $add($child);

                        if ($added === 0) {
                            $trunc = true;
                            break 2;
                        }

                        // Ребёнок мог быть добавлен раньше (брак между ветвями) —
                        // ребро всё равно полезно, дублей в rows не появляется.
                        $edges[] = ['from' => $person->xref(), 'to' => $child->xref()];

                        if ($added === 1) {
                            $rows[$generation + 1][] = $child->xref();
                        }
                        $next[$child->xref()] = $child;
                    }
                }
            }

            $frontier = array_values($next);
        }
    }
}
