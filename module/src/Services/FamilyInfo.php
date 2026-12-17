<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Services;

use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Individual;

/**
 * Ближайшие родственники персоны (родители, братья/сёстры, супруги, дети)
 * с учётом режима приватности.
 */
final class FamilyInfo
{
    public function __construct(private Visibility $visibility)
    {
    }

    /**
     * @return list<Individual>
     */
    public function parents(Individual $person): array
    {
        $result = [];

        foreach ($person->childFamilies() as $family) {
            if (!$family instanceof Family) {
                continue;
            }

            foreach ([$family->husband(), $family->wife()] as $parent) {
                if ($parent instanceof Individual) {
                    $this->add($result, $parent);
                }
            }
        }

        return array_values($result);
    }

    /**
     * @return list<Individual>
     */
    public function siblings(Individual $person): array
    {
        $result = [];

        foreach ($person->childFamilies() as $family) {
            if (!$family instanceof Family) {
                continue;
            }

            foreach ($family->children() as $child) {
                if ($child instanceof Individual && $child->xref() !== $person->xref()) {
                    $this->add($result, $child);
                }
            }
        }

        return array_values($result);
    }

    /**
     * Супруг(и) со статусом: даты брака и развода (если есть).
     *
     * @return list<array{person:Individual,married:string,divorced:string}>
     */
    public function spouseLinks(Individual $person): array
    {
        $result = [];

        foreach ($person->spouseFamilies() as $family) {
            if (!$family instanceof Family) {
                continue;
            }

            $married  = Marriage::marriageDateText($family);
            $divorced = Marriage::divorceDateText($family);

            foreach ([$family->husband(), $family->wife()] as $spouse) {
                if (!$spouse instanceof Individual
                    || $spouse->xref() === $person->xref()
                    || !$this->visibility->canShowIndividual($spouse)) {
                    continue;
                }

                $key = $spouse->xref();

                // Если у пары две записи семьи — предпочитаем текущий брак.
                if (isset($result[$key]) && $result[$key]['divorced'] === '' && $divorced !== '') {
                    continue;
                }

                $result[$key] = [
                    'person'   => $spouse,
                    'married'  => $married,
                    'divorced' => $divorced,
                ];
            }
        }

        return array_values($result);
    }

    /**
     * @return list<Individual>
     */
    public function spouses(Individual $person): array
    {
        $result = [];

        foreach ($person->spouseFamilies() as $family) {
            if (!$family instanceof Family) {
                continue;
            }

            foreach ([$family->husband(), $family->wife()] as $spouse) {
                if ($spouse instanceof Individual && $spouse->xref() !== $person->xref()) {
                    $this->add($result, $spouse);
                }
            }
        }

        return array_values($result);
    }

    /**
     * @return list<Individual>
     */
    public function children(Individual $person): array
    {
        $result = [];

        foreach ($person->spouseFamilies() as $family) {
            if (!$family instanceof Family) {
                continue;
            }

            foreach ($family->children() as $child) {
                if ($child instanceof Individual) {
                    $this->add($result, $child);
                }
            }
        }

        return array_values($result);
    }

    /**
     * Подписи списка персон: «ФИО (годы)», не больше $limit, с пометкой об остатке.
     *
     * @param list<Individual> $people
     */
    public function listLabels(array $people, int $limit = 8, string $lang = Lang::EN): string
    {
        $labels = [];

        foreach (array_slice($people, 0, $limit) as $person) {
            $labels[] = PersonInfo::label($person, $lang);
        }

        $text = implode("\n• ", $labels);

        if (count($people) > $limit) {
            $text .= "\n" . Lang::translate($lang, '… и ещё {n}', ['n' => count($people) - $limit]);
        }

        return $text;
    }

    /**
     * @param array<string,Individual> $result
     */
    private function add(array &$result, Individual $person): void
    {
        if (!isset($result[$person->xref()]) && $this->visibility->canShowIndividual($person)) {
            $result[$person->xref()] = $person;
        }
    }
}
