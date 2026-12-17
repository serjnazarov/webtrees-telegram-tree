<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Services;

use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;

/**
 * Агрегированная статистика по дереву для /stats. Только обезличенные числа
 * (кроме имени самого долгожителя — и то с учётом режима приватности).
 */
final class Stats
{
    private const CHUNK = 1000;

    public function __construct(private Visibility $visibility)
    {
    }

    /**
     * @return array<string,mixed>
     */
    public function collect(Tree $tree): array
    {
        $persons  = 0;
        $males    = 0;
        $females  = 0;
        $living   = 0;
        $deceased = 0;
        $birthMin = null;
        $birthMax = null;
        $withBirth = 0;
        $lifespans = [];
        $longest   = null;

        /** @var array<string,array{name:string,count:int}> $surnames */
        $surnames = [];
        /** @var array<string,array{name:string,count:int}> $places */
        $places = [];

        $factory = Registry::individualFactory();
        $offset  = 0;

        while (true) {
            $rows = DB::table('individuals')
                ->where('i_file', '=', $tree->id())
                ->select(['i_id', 'i_gedcom'])
                ->orderBy('i_id')
                ->limit(self::CHUNK)
                ->offset($offset)
                ->get();

            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $row) {
                $person = $factory->make((string) $row->i_id, $tree, (string) $row->i_gedcom);

                if (!$person instanceof Individual || !$this->visibility->canShowIndividual($person)) {
                    continue;
                }

                $persons++;

                match ($person->sex()) {
                    'M'     => $males++,
                    'F'     => $females++,
                    default => null,
                };

                $birthDate = $person->getBirthDate();
                $deathDate = $person->getDeathDate();

                if ($deathDate->isOK()) {
                    $deceased++;
                } else {
                    $living++;
                }

                $name = PersonInfo::name($person);

                $surname = trim(PersonInfo::surname($person));

                if ($surname !== '') {
                    $key = mb_strtolower($surname);

                    if (!isset($surnames[$key])) {
                        $surnames[$key] = ['name' => $surname, 'count' => 0];
                    }
                    $surnames[$key]['count']++;
                }

                if ($birthDate->isOK()) {
                    $birthYear = $birthDate->minimumDate()->year();

                    if ($birthYear > 0) {
                        $withBirth++;
                        $birthMin = $birthMin === null ? $birthYear : min($birthMin, $birthYear);
                        $birthMax = $birthMax === null ? $birthYear : max($birthMax, $birthYear);

                        if ($deathDate->isOK()) {
                            $deathYear = $deathDate->minimumDate()->year();

                            if ($deathYear >= $birthYear && $deathYear > 0) {
                                $years = $deathYear - $birthYear;
                                $lifespans[] = $years;

                                if ($longest === null || $years > $longest['years']) {
                                    $longest = ['years' => $years, 'name' => $name];
                                }
                            }
                        }
                    }
                }

                $place = $person->getBirthPlace();

                if ($place instanceof \Fisharebest\Webtrees\Place) {
                    $placeName = trim($place->gedcomName());
                    $placeName = trim(explode(',', $placeName)[0]);

                    if ($placeName !== '') {
                        $key = mb_strtolower($placeName);

                        if (!isset($places[$key])) {
                            $places[$key] = ['name' => $placeName, 'count' => 0];
                        }
                        $places[$key]['count']++;
                    }
                }
            }

            if ($rows->count() < self::CHUNK) {
                break;
            }

            $offset += self::CHUNK;
        }

        $familyFactory = Registry::familyFactory();
        $families      = 0;
        $largest       = 0;
        $offset        = 0;

        while (true) {
            $rows = DB::table('families')
                ->where('f_file', '=', $tree->id())
                ->select(['f_id', 'f_gedcom'])
                ->orderBy('f_id')
                ->limit(self::CHUNK)
                ->offset($offset)
                ->get();

            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $row) {
                $family = $familyFactory->make((string) $row->f_id, $tree, (string) $row->f_gedcom);

                if (!$family instanceof Family || !$this->visibility->canShowFamily($family)) {
                    continue;
                }

                $families++;
                $largest = max($largest, $family->numberOfChildren());
            }

            if ($rows->count() < self::CHUNK) {
                break;
            }

            $offset += self::CHUNK;
        }

        $topSurnames = array_values($surnames);
        usort($topSurnames, static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcmp($a['name'], $b['name']));

        $topPlaces = array_values($places);
        usort($topPlaces, static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcmp($a['name'], $b['name']));

        $avgLifespan = $lifespans === [] ? null : (int) round(array_sum($lifespans) / count($lifespans));

        return [
            'tree_title'       => $tree->title(),
            'persons'          => $persons,
            'males'            => $males,
            'females'          => $females,
            'unknown_sex'      => max(0, $persons - $males - $females),
            'living'           => $living,
            'deceased'         => $deceased,
            'families'         => $families,
            'with_birth'       => $withBirth,
            'birth_min'        => $birthMin,
            'birth_max'        => $birthMax,
            'avg_lifespan'     => $avgLifespan,
            'lifespan_count'   => count($lifespans),
            'longest_lifespan' => $longest,
            'largest_family'   => $largest,
            'top_surnames'     => array_slice($topSurnames, 0, 5),
            'top_places'       => array_slice($topPlaces, 0, 5),
            'distinct_surnames' => count($surnames),
            'distinct_places'  => count($places),
            'generated_at'     => time(),
        ];
    }
}
