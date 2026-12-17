<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Services;

use DateTimeImmutable;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;

/**
 * Дни рождения, свадьбы и (опционально) дни памяти на заданном отрезке дат.
 */
final class Events
{
    private const CHUNK = 1000;

    private string $lang;

    public function __construct(
        private Settings $settings,
        private Visibility $visibility,
        string $lang = Lang::EN
    ) {
        $this->lang = Lang::normalize($lang);
    }

    /**
     * @return array{days: array<string, list<array{type:string,title:string,detail:string}>>, total:int}
     */
    public function collect(Tree $tree, DateTimeImmutable $from, DateTimeImmutable $to, bool $includeDeaths = false): array
    {
        $fromYmd = $from->format('Y-m-d');
        $toYmd   = $to->format('Y-m-d');
        $days    = [];
        $total   = 0;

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

                $isDead = $person->getDeathDate()->isOK();

                $this->addDateEvent(
                    $days,
                    $total,
                    $person->xref(),
                    'birth',
                    PersonInfo::name($person),
                    $person->getBirthDate(),
                    $fromYmd,
                    $toYmd,
                    fn (int $eventYear, int $sourceYear): string => $this->birthDetail($eventYear, $sourceYear, $isDead)
                );

                if ($includeDeaths) {
                    $this->addDateEvent(
                        $days,
                        $total,
                        $person->xref(),
                        'death',
                        PersonInfo::name($person),
                        $person->getDeathDate(),
                        $fromYmd,
                        $toYmd,
                        fn (int $eventYear, int $sourceYear): string => $this->anniversaryDetail($eventYear, $sourceYear, 'со дня смерти', 'день памяти')
                    );
                }
            }

            if ($rows->count() < self::CHUNK) {
                break;
            }

            $offset += self::CHUNK;
        }

        $familyFactory = Registry::familyFactory();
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

                // Годовщины разведённых браков не поздравляем.
                if (Marriage::isDivorced($family)) {
                    continue;
                }

                $spouses = [];

                foreach ([$family->husband(), $family->wife()] as $spouse) {
                    if ($spouse instanceof Individual) {
                        if (!$this->visibility->canShowIndividual($spouse)) {
                            $spouses = [];
                            break;
                        }
                        $spouses[] = PersonInfo::name($spouse);
                    }
                }

                if ($spouses === []) {
                    continue;
                }

                $this->addDateEvent(
                    $days,
                    $total,
                    '',
                    'wedding',
                    implode(Lang::translate($this->lang, ' и '), $spouses),
                    $family->getMarriageDate(),
                    $fromYmd,
                    $toYmd,
                    fn (int $eventYear, int $sourceYear): string => $this->anniversaryDetail($eventYear, $sourceYear, 'со дня свадьбы', 'годовщина свадьбы')
                );
            }

            if ($rows->count() < self::CHUNK) {
                break;
            }

            $offset += self::CHUNK;
        }

        ksort($days);

        foreach ($days as &$events) {
            usort($events, static function (array $a, array $b): int {
                $order = ['birth' => 0, 'wedding' => 1, 'death' => 2];

                return ($order[$a['type']] ?? 9) <=> ($order[$b['type']] ?? 9)
                    ?: strcmp($a['title'], $b['title']);
            });
        }
        unset($events);

        return ['days' => $days, 'total' => $total];
    }

    /**
     * Человекочитаемый текст событий (для /today и дайджеста).
     *
     * @param array{days: array<string, list<array{type:string,title:string,detail:string}>>, total:int} $collection
     */
    public static function format(array $collection, DateTimeImmutable $today, string $lang = Lang::EN, int $maxChars = 3800): string
    {
        if ($collection['days'] === []) {
            return '';
        }

        $lang      = Lang::normalize($lang);
        $todayYmd  = $today->format('Y-m-d');
        $tomorrow  = $today->modify('+1 day')->format('Y-m-d');
        $lines     = [];
        $weekdays  = [
            1 => Lang::translate($lang, 'пн'), 2 => Lang::translate($lang, 'вт'),
            3 => Lang::translate($lang, 'ср'), 4 => Lang::translate($lang, 'чт'),
            5 => Lang::translate($lang, 'пт'), 6 => Lang::translate($lang, 'сб'),
            7 => Lang::translate($lang, 'вс'),
        ];

        foreach ($collection['days'] as $ymd => $events) {
            $ts = strtotime($ymd . ' 12:00:00');

            if ($ymd === $todayYmd) {
                $label = Lang::translate($lang, 'Сегодня, {date}', ['date' => date('d.m', $ts)]);
            } elseif ($ymd === $tomorrow) {
                $label = Lang::translate($lang, 'Завтра, {date}', ['date' => date('d.m', $ts)]);
            } else {
                $label = date('d.m', $ts) . ', ' . ($weekdays[(int) date('N', $ts)] ?? '');
            }

            $lines[] = '';
            $lines[] = $label;

            foreach ($events as $event) {
                $icon    = match ($event['type']) {
                    'birth'   => '🎂',
                    'wedding' => '💍',
                    default   => '🕯',
                };
                $lines[] = $icon . ' ' . $event['title'] . ' — ' . $event['detail'];
            }
        }

        $text = ltrim(implode("\n", $lines));

        if (mb_strlen($text) > $maxChars) {
            $text = mb_substr($text, 0, $maxChars - 1) . '…';
        }

        return $text;
    }

    /**
     * Текст дайджеста с заголовком (используется и cron-рассылкой, и кнопкой).
     *
     * @param array{days: array<string, list<array{type:string,title:string,detail:string}>>, total:int} $collection
     */
    public static function formatDigest(array $collection, DateTimeImmutable $today, int $days, string $lang = Lang::EN): string
    {
        $lang = Lang::normalize($lang);
        $body = self::format($collection, $today, $lang);

        if ($body === '') {
            return '';
        }

        $header = $days > 1
            ? Lang::translate($lang, "📅 События на ближайшие {days} дн.\n\n", ['days' => $days])
            : Lang::translate($lang, "📅 События на сегодня\n\n");

        return $header . $body;
    }

    /**
     * @param array<string, list<array{type:string,title:string,detail:string}>> $days
     * @param callable(int,int):string $detail
     */
    private function addDateEvent(
        array &$days,
        int &$total,
        string $xref,
        string $type,
        string $title,
        \Fisharebest\Webtrees\Date $date,
        string $fromYmd,
        string $toYmd,
        callable $detail
    ): void {
        if (!$date->isOK()) {
            return;
        }

        $calendar = $date->minimumDate();
        $day      = $calendar->day();
        $month    = $calendar->month();
        $year     = $calendar->year();

        if ($month < 1 || $day < 1) {
            return;
        }

        $fromYear = (int) substr($fromYmd, 0, 4);
        $toYear   = (int) substr($toYmd, 0, 4);

        for ($eventYear = $fromYear; $eventYear <= $toYear; $eventYear++) {
            if (!checkdate($month, $day, $eventYear)) {
                continue;
            }

            $ymd = sprintf('%04d-%02d-%02d', $eventYear, $month, $day);

            if ($ymd < $fromYmd || $ymd > $toYmd) {
                continue;
            }

            $days[$ymd][] = [
                'type'   => $type,
                'title'  => $title,
                'detail' => $detail($eventYear, $year),
            ];
            $total++;
        }
    }

    private function birthDetail(int $eventYear, int $birthYear, bool $isDead): string
    {
        if ($birthYear <= 0 || $eventYear < $birthYear) {
            return Lang::translate($this->lang, 'день рождения');
        }

        $years = $eventYear - $birthYear;

        if ($years <= 0) {
            return Lang::translate($this->lang, 'день рождения');
        }

        $word = self::yearsWord($years, $this->lang);

        if ($isDead || $years >= 110) {
            return Lang::translate($this->lang, '{years} {word} со дня рождения', ['years' => $years, 'word' => $word]);
        }

        return Lang::translate($this->lang, 'исполняется {years} {word}', ['years' => $years, 'word' => $word]);
    }

    private function anniversaryDetail(int $eventYear, int $sourceYear, string $suffix, string $fallback): string
    {
        if ($sourceYear <= 0 || $eventYear < $sourceYear) {
            return Lang::translate($this->lang, $fallback);
        }

        $years = $eventYear - $sourceYear;

        if ($years <= 0) {
            return Lang::translate($this->lang, $fallback);
        }

        return Lang::translate($this->lang, '{years} {word} {suffix}', [
            'years'  => $years,
            'word'   => self::yearsWord($years, $this->lang),
            'suffix' => Lang::translate($this->lang, $suffix),
        ]);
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
}
