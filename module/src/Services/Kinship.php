<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Services;

use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;

/**
 * Степень родства двух персон: общий предок, расстояния в поколениях и
 * человекочитаемые термины.
 *
 * Ограничения: не выше 12 колен и 800 узлов на человека. Путь строится только
 * по видимым персонам (режим приватности).
 */
final class Kinship
{
    private const MAX_DEPTH = 12;
    private const MAX_NODES = 800;

    private string $lang;

    private function t(string $text, array $replace = []): string
    {
        return Lang::translate($this->lang, $text, $replace);
    }

    public function __construct(private Visibility $visibility, string $lang = Lang::EN)
    {
        $this->lang = Lang::normalize($lang);
    }

    /**
     * @return array<string,mixed>
     */
    public function relate(Tree $tree, string $xrefA, string $xrefB): array
    {
        $factory = Registry::individualFactory();
        $a       = $factory->make($xrefA, $tree);
        $b       = $factory->make($xrefB, $tree);

        if (!$a instanceof Individual || !$b instanceof Individual) {
            return ['ok' => false, 'reason' => 'missing', 'text' => $this->t('Не нашёл одну из выбранных персон в дереве.')];
        }

        if (!$this->visibility->canShowIndividual($a) || !$this->visibility->canShowIndividual($b)) {
            return ['ok' => false, 'reason' => 'hidden', 'text' => $this->t('Одна из персон скрыта настройками приватности.')];
        }

        $dataA = $this->personData($a);
        $dataB = $this->personData($b);

        if ($a->xref() === $b->xref()) {
            return [
                'ok'      => false,
                'reason'  => 'self',
                'text'    => $this->t('Это один и тот же человек: {name}.', ['name' => $dataA['name']]),
                'drawable' => false,
            ];
        }

        $spouseFamily = $this->spouseFamily($a, $b);

        if ($spouseFamily !== null) {
            $divorced = Marriage::divorceDateText($spouseFamily);

            if ($divorced !== '') {
                return [
                    'ok'       => false,
                    'reason'   => 'former_spouse',
                    'text'     => $this->t('{a} и {b} — бывшие супруги (развод {date}).', [
                        'a' => $dataA['name'], 'b' => $dataB['name'], 'date' => $divorced,
                    ]),
                    'drawable' => false,
                ];
            }

            return [
                'ok'       => false,
                'reason'   => 'spouse',
                'text'     => $this->t('{a} и {b} — супруги.', ['a' => $dataA['name'], 'b' => $dataB['name']]),
                'drawable' => false,
            ];
        }

        $blood = $this->bloodRelation($a, $b);

        if ($blood['found']) {
            $res             = $blood['data'];
            $res['a']        = $dataA;
            $res['b']        = $dataB;
            $res['drawable'] = true;
            $res['text']     = $this->bloodText($res);

            return $res;
        }

        $inlaw = $this->inlawRelation($a, $b);

        if ($inlaw !== null) {
            return $inlaw;
        }

        if ($blood['truncated']) {
            return [
                'ok'       => false,
                'reason'   => 'limit',
                'text'     => $this->t('Общего предка не нашёл: родство дальше 12 колен или дерево очень большое.'),
                'drawable' => false,
            ];
        }

        return [
            'ok'       => false,
            'reason'   => 'none',
            'text'     => $this->t('Общего предка в данных не нашлось — возможно, один из них приёмный или ветви не соединены в дереве.'),
            'drawable' => false,
        ];
    }

    /**
     * @return array{found:bool, truncated:bool, data:array<string,mixed>|null}
     */
    private function bloodRelation(Individual $a, Individual $b): array
    {
        $mapsA = $this->ancestorMap($a);
        $mapsB = $this->ancestorMap($b);
        $mapA  = $mapsA['map'];
        $mapB  = $mapsB['map'];
        $truncated = $mapsA['truncated'] || $mapsB['truncated'];

        $best = null;

        foreach ($mapA as $xref => $nodeA) {
            if (!isset($mapB[$xref])) {
                continue;
            }

            $dA    = (int) $nodeA['dist'];
            $dB    = (int) $mapB[$xref]['dist'];
            $score = $dA + $dB;

            if ($best === null
                || $score < $best['score']
                || ($score === $best['score'] && max($dA, $dB) < max($best['dA'], $best['dB']))) {
                $best = [
                    'common' => $nodeA['person'],
                    'dA'     => $dA,
                    'dB'     => $dB,
                    'score'  => $score,
                ];
            }
        }

        if ($best === null) {
            return ['found' => false, 'truncated' => $truncated, 'data' => null];
        }

        /** @var Individual $common */
        $common = $best['common'];
        $dA     = $best['dA'];
        $dB     = $best['dB'];

        $cData = $this->personData($common);
        $aSex  = $a->sex();
        $bSex  = $b->sex();
        $cSex  = $common->sex();

        if ($dA === 0) {
            // A — предок B.
            $termBForA = $this->descendantTerm($dB, $bSex);
            $termAForB = $this->ancestorTerm($dB, $aSex);
            $reason    = 'ancestor';
            $pathA     = [];
            $pathB     = $this->chainUp($b, $common->xref(), $mapB);
        } elseif ($dB === 0) {
            // B — предок A.
            $termAForB = $this->descendantTerm($dA, $aSex);
            $termBForA = $this->ancestorTerm($dA, $bSex);
            $reason    = 'ancestor';
            $pathA     = $this->chainUp($a, $common->xref(), $mapA);
            $pathB     = [];
        } else {
            $degree  = min($dA, $dB) - 1;
            $removed = abs($dA - $dB);

            if ($removed === 0) {
                $degree    = min($dA, $dB) - 1;
                $termBForA = $this->cousinTerm($degree, $bSex);
                $termAForB = $this->cousinTerm($degree, $aSex);
            } elseif ($dA < $dB) {
                // A ближе к общему предку — старшее поколение.
                $termAForB = $this->olderTerm($dA, $removed, $aSex);
                $termBForA = $this->youngerTerm($dA, $removed, $bSex);
            } else {
                $termBForA = $this->olderTerm($dB, $removed, $bSex);
                $termAForB = $this->youngerTerm($dB, $removed, $aSex);
            }

            $reason = 'blood';
            $pathA  = $this->chainUp($a, $common->xref(), $mapA);
            $pathB  = $this->chainUp($b, $common->xref(), $mapB);
        }

        return [
            'found'     => true,
            'truncated' => $truncated,
            'data'      => [
                'ok'            => true,
                'reason'        => $reason,
                'common'        => $cData,
                'path_a'        => array_map([$this, 'personData'], $pathA),
                'path_b'        => array_map([$this, 'personData'], $pathB),
                'dist_a'        => $dA,
                'dist_b'        => $dB,
                'term_a_for_b'  => $termAForB,
                'term_b_for_a'  => $termBForA,
            ],
        ];
    }

    /**
     * Свойство: один из супругов приходится кровным родственником второму.
     *
     * @return array<string,mixed>|null
     */
    private function inlawRelation(Individual $a, Individual $b): array|null
    {
        $nameA = PersonInfo::name($a);
        $nameB = PersonInfo::name($b);

        // Супруг(а) B — кровный родственник A.
        foreach ($this->spousesOf($b) as $spouse) {
            if ($spouse->xref() === $a->xref()) {
                continue;
            }

            $rel = $this->bloodRelation($a, $spouse);

            if ($rel['found'] && $rel['data'] !== null) {
                $term = (string) $rel['data']['term_b_for_a'];

                return [
                    'ok'       => true,
                    'reason'   => 'inlaw',
                    'text'     => $this->t('Кровного родства нет. {name_b} — супруг(а) {spouse}, который приходится вам как {term}.', [
                        'name_b' => $nameB,
                        'spouse' => PersonInfo::name($spouse),
                        'term'   => $term,
                    ]),
                    'drawable' => false,
                ];
            }
        }

        // Супруг(а) A — кровный родственник B.
        foreach ($this->spousesOf($a) as $spouse) {
            if ($spouse->xref() === $b->xref()) {
                continue;
            }

            $rel = $this->bloodRelation($b, $spouse);

            if ($rel['found'] && $rel['data'] !== null) {
                $term = (string) $rel['data']['term_b_for_a'];

                return [
                    'ok'       => true,
                    'reason'   => 'inlaw',
                    'text'     => $this->t('Кровного родства нет. {name_a} — супруг(а) {spouse}, который приходится вам ({name_b}) как {term}.', [
                        'name_a'   => $nameA,
                        'name_b'   => $nameB,
                        'spouse'   => PersonInfo::name($spouse),
                        'term'     => $term,
                    ]),
                    'drawable' => false,
                ];
            }
        }

        return null;
    }

    /**
     * @param array<string,mixed> $res
     */
    private function bloodText(array $res): string
    {
        $a     = (string) $res['a']['name'];
        $b     = (string) $res['b']['name'];
        $lines = [
            $this->t('{a} для {b} — {term}.', ['a' => $a, 'b' => $b, 'term' => $res['term_a_for_b']]),
            $this->t('{b} для {a} — {term}.', ['a' => $a, 'b' => $b, 'term' => $res['term_b_for_a']]),
        ];

        $common = $res['common'];

        if ($common['xref'] !== $res['a']['xref'] && $common['xref'] !== $res['b']['xref']) {
            $label = (string) $common['name'];
            if ((string) $common['dates'] !== '') {
                $label .= ' (' . $common['dates'] . ')';
            }

            $lines[] = $this->t('Общий предок: {label}.', ['label' => $label]);
        }

        $removed = abs((int) $res['dist_a'] - (int) $res['dist_b']);

        if ($removed > 1) {
            $lines[] = $this->t('Разница поколений: {n}.', ['n' => $removed]);
        }

        return implode("\n", $lines);
    }

    /**
     * @return array{map: array<string,array{person:Individual,dist:int}>, truncated:bool}
     */
    private function ancestorMap(Individual $start): array
    {
        $map       = [$start->xref() => ['person' => $start, 'dist' => 0]];
        $queue     = [$start];
        $head      = 0;
        $truncated = false;

        while ($head < count($queue)) {
            /** @var Individual $current */
            $current = $queue[$head++];
            $cx      = $current->xref();
            $cd      = $map[$cx]['dist'];

            if ($cd >= self::MAX_DEPTH) {
                continue;
            }

            foreach ($current->childFamilies() as $family) {
                if (!$family instanceof Family) {
                    continue;
                }

                foreach ([$family->husband(), $family->wife()] as $parent) {
                    if (!$parent instanceof Individual) {
                        continue;
                    }

                    $px = $parent->xref();

                    if (isset($map[$px])) {
                        continue;
                    }

                    if (!$this->visibility->canShowIndividual($parent)) {
                        continue;
                    }

                    if (count($map) >= self::MAX_NODES) {
                        $truncated = true;
                        continue;
                    }

                    $map[$px] = ['person' => $parent, 'dist' => $cd + 1];
                    $queue[]  = $parent;
                }
            }
        }

        return ['map' => $map, 'truncated' => $truncated];
    }

    /**
     * Цепочка от ребёнка общего предка вниз до персоны (без самого предка).
     *
     * @param array<string,array{person:Individual,dist:int}> $map
     *
     * @return list<Individual>
     */
    private function chainUp(Individual $start, string $commonXref, array $map): array
    {
        if ($start->xref() === $commonXref) {
            return [];
        }

        $path = $this->findUpPath($start, $commonXref, $map, []);

        return $path === null ? [] : array_reverse($path);
    }

    /**
     * Идём вверх от персоны к общему предку, перебирая обоих родителей.
     * Простой выбор «первого родителя» не годится: ветка отца может
     * закончиться раньше, а общий предок окажется по линии матери.
     *
     * @param array<string,array{person:Individual,dist:int}> $map
     * @param array<string,bool> $visited
     *
     * @return list<Individual>|null путь от текущей персоны вверх (без общего предка)
     */
    private function findUpPath(Individual $current, string $commonXref, array $map, array $visited): array|null
    {
        $visited[$current->xref()] = true;
        $dist = $map[$current->xref()]['dist'] ?? -1;

        if ($dist < 0) {
            return null;
        }

        foreach ($current->childFamilies() as $family) {
            if (!$family instanceof Family) {
                continue;
            }

            foreach ([$family->husband(), $family->wife()] as $parent) {
                if (!$parent instanceof Individual) {
                    continue;
                }

                $px = $parent->xref();

                if (isset($visited[$px]) || ($map[$px]['dist'] ?? -1) !== $dist + 1) {
                    continue;
                }

                if ($px === $commonXref) {
                    return [$current];
                }

                $rest = $this->findUpPath($parent, $commonXref, $map, $visited);

                if ($rest !== null) {
                    return array_merge([$current], $rest);
                }
            }
        }

        return null;
    }

    private function spouseFamily(Individual $a, Individual $b): Family|null
    {
        foreach ($a->spouseFamilies() as $family) {
            if (!$family instanceof Family) {
                continue;
            }

            foreach ([$family->husband(), $family->wife()] as $spouse) {
                if ($spouse instanceof Individual && $spouse->xref() === $b->xref()) {
                    return $family;
                }
            }
        }

        return null;
    }

    /**
     * @return list<Individual>
     */
    private function spousesOf(Individual $person): array
    {
        $result = [];

        foreach ($person->spouseFamilies() as $family) {
            if (!$family instanceof Family || Marriage::isDivorced($family)) {
                continue;
            }

            foreach ([$family->husband(), $family->wife()] as $spouse) {
                if ($spouse instanceof Individual
                    && $spouse->xref() !== $person->xref()
                    && $this->visibility->canShowIndividual($spouse)) {
                    $result[$spouse->xref()] = $spouse;
                }
            }
        }

        return array_values($result);
    }

    /**
     * @return array{xref:string,name:string,dates:string}
     */
    public function personData(Individual $person): array
    {
        return [
            'xref'  => $person->xref(),
            'name'  => PersonInfo::name($person),
            'dates' => PersonInfo::lifespan($person, $this->lang),
        ];
    }

    private static function genderSuffix(string $sex, string $male, string $female, string $unknown): string
    {
        return match ($sex) {
            'M'     => $male,
            'F'     => $female,
            default => $unknown,
        };
    }

    private function degreeStem(int $degree): string
    {
        return match ($degree) {
            1       => 'двоюродн',
            2       => 'троюродн',
            3       => 'четвероюродн',
            4       => 'пятиюродн',
            5       => 'шестиюродн',
            6       => 'семиюродн',
            7       => 'восьмиюродн',
            8       => 'девятиюродн',
            9       => 'десятиюродн',
            default => $degree . '-юродн',
        };
    }

    private function adjective(int $degree, string $sex): string
    {
        if ($degree <= 0) {
            return '';
        }

        return $this->degreeStem($degree) . self::genderSuffix($sex, 'ый', 'ая', 'ый/ая');
    }

    private function cousinTerm(int $degree, string $sex): string
    {
        if ($this->lang === Lang::EN) {
            if ($degree <= 0) {
                return self::genderSuffix($sex, 'brother', 'sister', 'sibling');
            }

            $ordinals = [
                1 => 'first', 2 => 'second', 3 => 'third', 4 => 'fourth', 5 => 'fifth',
                6 => 'sixth', 7 => 'seventh', 8 => 'eighth', 9 => 'ninth', 10 => 'tenth',
            ];

            return ($ordinals[$degree] ?? $degree . 'th') . ' cousin';
        }

        $who = self::genderSuffix($sex, 'брат', 'сестра', 'брат/сестра');

        if ($degree <= 0) {
            return $who;
        }

        return $this->adjective($degree, $sex) . ' ' . $who;
    }

    private function removedPhrase(int $removed): string
    {
        $words = [
            1 => 'once removed', 2 => 'twice removed', 3 => 'three times removed',
            4 => 'four times removed', 5 => 'five times removed', 6 => 'six times removed',
        ];

        return $words[$removed] ?? ($removed . ' times removed');
    }

    /**
     * Термин для старшего поколения (кто A приходится B, если A ближе к общему
     * предку): дядя, двоюродный дядя, двоюродный дед, двоюродный прадед и т.д.
     */
    private function olderTerm(int $small, int $removed, string $sex): string
    {
        if ($this->lang === Lang::EN) {
            if ($removed <= 1) {
                if ($small - 1 <= 0) {
                    return self::genderSuffix($sex, 'uncle', 'aunt', 'uncle/aunt');
                }

                return $this->cousinTerm($small - 1, $sex) . ' once removed (older generation)';
            }

            if ($small <= 1) {
                $prefix = str_repeat('great-', max(0, $removed - 2)) . 'great-';

                return $prefix . self::genderSuffix($sex, 'uncle', 'aunt', 'uncle/aunt');
            }

            return $this->cousinTerm($small, $sex) . ' ' . $this->removedPhrase($removed) . ' (older generation)';
        }

        if ($removed <= 1) {
            $who = self::genderSuffix($sex, 'дядя', 'тётя', 'дядя/тётя');

            return trim($this->adjective($small - 1, $sex) . ' ' . $who);
        }

        // Брат деда — двоюродный дед; двоюродный брат деда — троюродный дед;
        // брат прадеда — двоюродный прадед и т.д.
        $adj = $this->degreeStem(max(1, $small)) . self::genderSuffix($sex, 'ый', 'ая', 'ый/ая');
        $who = $this->ancestorTerm($removed, $sex);

        return trim($adj . ' ' . $who);
    }

    /**
     * Термин для младшего поколения: племянник, двоюродный племянник,
     * внучатый племянник, правнучатый племянник и т.д.
     */
    private function youngerTerm(int $small, int $removed, string $sex): string
    {
        $degree = max(0, $small - 1);

        if ($this->lang === Lang::EN) {
            if ($degree <= 0) {
                $who = self::genderSuffix($sex, 'nephew', 'niece', 'nephew/niece');

                if ($removed >= 2) {
                    $who = str_repeat('great-', max(0, $removed - 2)) . 'grand' . $who;
                }

                return $who;
            }

            if ($removed <= 0) {
                return $this->cousinTerm($degree, $sex);
            }

            return $this->cousinTerm($degree, $sex) . ' ' . $this->removedPhrase($removed) . ' (younger generation)';
        }

        $who    = self::genderSuffix($sex, 'племянник', 'племянница', 'племянник/племянница');

        if ($removed >= 2) {
            $prefix = str_repeat('пра', max(0, $removed - 2))
                . self::genderSuffix($sex, 'внучатый', 'внучатая', 'внучатый/внучатая');
            $who = $prefix . ' ' . $who;
        }

        return trim($this->adjective($degree, $sex) . ' ' . $who);
    }

    private function ancestorTerm(int $dist, string $sex): string
    {
        if ($this->lang === Lang::EN) {
            if ($dist <= 1) {
                return self::genderSuffix($sex, 'father', 'mother', 'parent');
            }

            return str_repeat('great-', max(0, $dist - 2))
                . 'grand' . self::genderSuffix($sex, 'father', 'mother', 'parent');
        }

        if ($dist <= 1) {
            return self::genderSuffix($sex, 'отец', 'мать', 'отец/мать');
        }

        $prefix = str_repeat('пра', $dist - 2);

        return $prefix . self::genderSuffix($sex, 'дед', 'бабушка', 'дед/бабушка');
    }

    private function descendantTerm(int $dist, string $sex): string
    {
        if ($this->lang === Lang::EN) {
            if ($dist <= 1) {
                return self::genderSuffix($sex, 'son', 'daughter', 'child');
            }

            return str_repeat('great-', max(0, $dist - 2))
                . 'grand' . self::genderSuffix($sex, 'son', 'daughter', 'child');
        }

        if ($dist <= 1) {
            return self::genderSuffix($sex, 'сын', 'дочь', 'сын/дочь');
        }

        $prefix = str_repeat('пра', $dist - 2);

        return $prefix . self::genderSuffix($sex, 'внук', 'внучка', 'внук/внучка');
    }
}
