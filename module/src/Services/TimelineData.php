<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Services;

use Fisharebest\Webtrees\Date;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;

/**
 * События жизни персоны и её ближайшей семьи для хронологии (timeline).
 *
 * Берём только точечные события с датой:
 *  - сама персона: рождение, крещение, смерть, похороны/кремация;
 *  - её семьи (spouseFamilies): брак, развод, рождения детей.
 * Даты читаются по конкретным тегам, а не через getBirthDate()/getDeathDate():
 * в webtrees те включают крещение (BAPM/CHR) и похороны (BURI/CREM), из-за чего
 * «рождение» и «крещение» дублировались бы одной и той же датой.
 */
final class TimelineData
{
    public const MAX_EVENTS = 24;

    private Visibility $visibility;

    private string $lang;

    public function __construct(Settings $settings, string $lang = Lang::EN)
    {
        $this->visibility = new Visibility($settings);
        $this->lang       = Lang::normalize($lang);
    }

    /**
     * @return array{events: list<array{sort:int,year:int,month:int,day:int,kind:string,date:string,text:string}>, total:int, shown:int, omitted:int, min_year:int|null, max_year:int|null, enough:bool}
     */
    public function collect(Tree $tree, string $xref): array
    {
        $person = Registry::individualFactory()->make($xref, $tree);

        if (!$person instanceof Individual || !$this->visibility->canShowIndividual($person)) {
            return [
                'events'    => [],
                'total'     => 0,
                'shown'     => 0,
                'omitted'   => 0,
                'min_year'  => null,
                'max_year'  => null,
                'enough'    => false,
            ];
        }

        $all = [];

        $this->addPersonEvents($all, $person, $this->t('Рождение'), 'birth', 0);
        $this->addEventSet($all, $person, ['CHR', 'BAPM'], $this->t('Крещение'), 'baptism', 1);
        $this->addEventSet($all, $person, ['DEAT'], $this->t('Смерть'), 'death', 0);
        $this->addEventSet($all, $person, ['BURI', 'CREM'], $this->t('Похороны'), 'burial', 1);

        foreach ($person->spouseFamilies() as $family) {
            if (!$family instanceof Family || !$this->visibility->canShowFamily($family)) {
                continue;
            }

            $partner        = $this->partner($family, $person);
            $partnerVisible = $partner instanceof Individual && $this->visibility->canShowIndividual($partner);

            if ($partner === null) {
                // В семье записан только один супруг: брак/развод всё равно
                // принадлежит персоне, просто без имени партнёра.
                $this->addFamilyEvent(
                    $all,
                    $family,
                    $family->getAllMarriageDates(),
                    $this->t('Брак'),
                    'marriage',
                    2
                );

                $this->addFamilyEvent(
                    $all,
                    $family,
                    $family->getAllEventDates(Gedcom::DIVORCE_EVENTS),
                    $this->t('Развод'),
                    'divorce',
                    2
                );
            } elseif ($partnerVisible) {
                $partnerName = PersonInfo::name($partner);

                $this->addFamilyEvent(
                    $all,
                    $family,
                    $family->getAllMarriageDates(),
                    $this->t('Брак: {name}', ['name' => $partnerName]),
                    'marriage',
                    2
                );

                $this->addFamilyEvent(
                    $all,
                    $family,
                    $family->getAllEventDates(Gedcom::DIVORCE_EVENTS),
                    $this->t('Развод: {name}', ['name' => $partnerName]),
                    'divorce',
                    2
                );
            }

            foreach ($family->children() as $child) {
                if (!$child instanceof Individual || !$this->visibility->canShowIndividual($child)) {
                    continue;
                }

                $this->addEventSet(
                    $all,
                    $child,
                    ['BIRT'],
                    $this->t('Рождение ребёнка: {name}', ['name' => PersonInfo::name($child)]),
                    'child',
                    3
                );
            }
        }

        // Две записи FAM на одну пару дают одинаковые события — убираем дубли.
        $unique = [];

        foreach ($all as $event) {
            $key = $event['kind'] . '|' . $event['sort'] . '|' . $event['text'];

            if (!isset($unique[$key])) {
                $unique[$key] = $event;
            }
        }

        $all = array_values($unique);

        // Сортировка для отбора: сначала ключевые события, при равенстве — по дате.
        usort($all, static function (array $a, array $b): int {
            return [$a['priority'], $a['sort'], $a['order']] <=> [$b['priority'], $b['sort'], $b['order']];
        });

        $total   = count($all);
        $chosen  = array_slice($all, 0, self::MAX_EVENTS);

        // Показываем выбранные события в хронологическом порядке.
        usort($chosen, static function (array $a, array $b): int {
            return [$a['sort'], $a['order']] <=> [$b['sort'], $b['order']];
        });

        $events  = array_map(static function (array $event): array {
            unset($event['priority'], $event['order']);

            return $event;
        }, $chosen);

        $years = array_values(array_unique(array_map(static fn (array $e): int => $e['year'], $events)));
        sort($years);

        $minYear = $years === [] ? null : $years[0];
        $maxYear = $years === [] ? null : $years[count($years) - 1];

        return [
            'events'   => $events,
            'total'    => $total,
            'shown'    => count($events),
            'omitted'  => $total - count($events),
            'min_year' => $minYear,
            'max_year' => $maxYear,
            'enough'   => count($events) >= 2 && $minYear !== null && $maxYear !== null && $maxYear > $minYear,
        ];
    }

    /**
     * @param list<array<string,mixed>> $all
     */
    private function addPersonEvents(array &$all, Individual $person, string $text, string $kind, int $priority): void
    {
        $this->addEventSet($all, $person, ['BIRT'], $text, $kind, $priority);
    }

    /**
     * @param list<array<string,mixed>> $all
     * @param list<string> $tags
     */
    private function addEventSet(array &$all, Individual $person, array $tags, string $text, string $kind, int $priority): void
    {
        // Из нескольких записей одного события (например, двух BIRT) берём
        // первую датированную: для ленты важна дата, а не все варианты.
        foreach ($person->getAllEventDates($tags) as $date) {
            $parsed = $this->parseDate($date);

            if ($parsed !== null) {
                $this->push($all, $parsed, $kind, $text, $priority);
                break;
            }
        }
    }

    /**
     * @param list<array<string,mixed>> $all
     * @param list<Date> $dates
     */
    private function addFamilyEvent(array &$all, Family $family, array $dates, string $text, string $kind, int $priority): void
    {
        foreach ($dates as $date) {
            $parsed = $this->parseDate($date);

            if ($parsed !== null) {
                $this->push($all, $parsed, $kind, $text, $priority);
                break;
            }
        }
    }

    /**
     * @param list<array<string,mixed>> $all
     * @param array{year:int,month:int,day:int,date:string,sort:int} $parsed
     */
    private function push(array &$all, array $parsed, string $kind, string $text, int $priority): void
    {
        $all[] = [
            'year'     => $parsed['year'],
            'month'    => $parsed['month'],
            'day'      => $parsed['day'],
            'date'     => $parsed['date'],
            'sort'     => $parsed['sort'],
            'kind'     => $kind,
            'text'     => $text,
            'priority' => $priority,
            'order'    => count($all),
        ];
    }

    /**
     * @return array{year:int,month:int,day:int,date:string,sort:int}|null
     */
    private function parseDate(Date $date): array|null
    {
        if (!$date->isOK()) {
            return null;
        }

        $cal = $this->gregorian($date->minimumDate());
        $year  = (int) $cal->year();
        $month = (int) $cal->month();
        $day   = (int) $cal->day();

        if ($year <= 0) {
            return null;
        }

        $months = [1 => 'янв', 2 => 'фев', 3 => 'мар', 4 => 'апр', 5 => 'мая', 6 => 'июн',
            7 => 'июл', 8 => 'авг', 9 => 'сен', 10 => 'окт', 11 => 'ноя', 12 => 'дек'];

        if (Lang::normalize($this->lang) === Lang::EN) {
            $months = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'May', 6 => 'Jun',
                7 => 'Jul', 8 => 'Aug', 9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dec'];
        }

        $label = $this->pointLabel($year, $month, $day, $months);

        // Квалификаторы GEDCOM: не выдаём «около 1900» за точную дату.
        $prefix = match ($date->qual1) {
            'ABT', 'CAL', 'EST' => '~',
            'BEF', 'TO'         => '<',
            'AFT', 'FROM'       => '>',
            default             => '',
        };

        if ($date->qual2 !== '') {
            $prefix = '';
            $max    = $this->gregorian($date->maximumDate());
            $my     = (int) $max->year();
            $mm     = (int) $max->month();
            $md     = (int) $max->day();

            if ($my > 0 && $my === $year) {
                if ($day >= 1 && $month >= 1 && $md >= 1 && $mm >= 1) {
                    $label = sprintf('%02d.%02d–%02d.%02d.%d', $day, $month, $md, $mm, $year);
                } elseif ($month >= 1 && $mm >= 1) {
                    $label = $months[$month] . '–' . $months[$mm] . ' ' . $year;
                } else {
                    $label = (string) $year;
                }
            } elseif ($my > 0) {
                $label .= '–' . $this->pointLabel($my, $mm, $md, $months);
            }
        }

        return [
            'year'  => $year,
            'month' => $month,
            'day'   => $day,
            'date'  => $prefix . $label,
            'sort'  => $year * 10000 + max(0, $month) * 100 + max(0, $day),
        ];
    }

    /**
     * Пересчитать дату в григорианский календарь для оси и сортировки: иначе
     * ивритская/исламская дата даст год 5660 вместо 1900.
     */
    private function gregorian(object $calendarDate): object
    {
        try {
            if (method_exists($calendarDate, 'convertToCalendar')) {
                $converted = $calendarDate->convertToCalendar('gregorian');

                if ($converted->inValidRange()) {
                    return $converted;
                }
            }
        } catch (\Throwable) {
            // оставляем исходный календарь
        }

        return $calendarDate;
    }

    /**
     * @param array<int,string> $months
     */
    private function pointLabel(int $year, int $month, int $day, array $months): string
    {
        if ($month >= 1 && $month <= 12 && $day >= 1) {
            return sprintf('%02d.%02d.%d', $day, $month, $year);
        }

        if ($month >= 1 && $month <= 12) {
            return $months[$month] . ' ' . $year;
        }

        return (string) $year;
    }

    private function partner(Family $family, Individual $person): Individual|null
    {
        foreach ([$family->husband(), $family->wife()] as $spouse) {
            if ($spouse instanceof Individual && $spouse->xref() !== $person->xref()) {
                return $spouse;
            }
        }

        return null;
    }

    /**
     * @param array<string,string|int> $replace
     */
    private function t(string $text, array $replace = []): string
    {
        return Lang::translate($this->lang, $text, $replace);
    }
}
