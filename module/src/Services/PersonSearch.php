<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Services;

use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;

/**
 * Поиск персоны по введённой строке.
 *
 * База маленькая (сотни записей), поэтому честнее и предсказуемее прогнать все
 * записи дерева и посчитать балл, чем строить SQL с LIKE: так работают ё/е,
 * регистр, порядок слов и «часть фамилии».
 *
 * Баллы (по убыванию):
 *   1000  полное совпадение «фамилия имя отчество»
 *    800  строка начинается с запроса (префикс фамилии или ФИО)
 *    600  все слова запроса — префиксы слов в имени (любой порядок)
 *    400  запрос встречается как подстрока
 *    200  все слова запроса встречаются где угодно
 */
final class PersonSearch
{
    private const MAX_SCAN = 20000;

    private string $lang;

    public function __construct(private Settings $settings, string $lang = Lang::EN)
    {
        $this->lang = Lang::normalize($lang);
    }

    /**
     * @return array{items: list<array{xref:string,label:string,score:int}>, total:int}
     */
    public function search(Tree $tree, string $query, int $limit = 5): array
    {
        $needle = self::normalize($query);

        if ($needle === '') {
            return ['items' => [], 'total' => 0];
        }

        $tokens = explode(' ', $needle);
        $factory = Registry::individualFactory();
        $visibility = new Visibility($this->settings);

        $rows = DB::table('individuals')
            ->where('i_file', '=', $tree->id())
            ->select(['i_id', 'i_gedcom'])
            ->limit(self::MAX_SCAN)
            ->get();

        $found = [];

        foreach ($rows as $row) {
            $individual = $factory->make((string) $row->i_id, $tree, (string) $row->i_gedcom);

            if (!$individual instanceof Individual || !$visibility->canShowIndividual($individual)) {
                continue;
            }

            $haystack = self::normalize(PersonInfo::name($individual));
            $score    = self::score($haystack, $needle, $tokens);

            if ($score > 0) {
                $score += self::fieldBonus(self::normalize(PersonInfo::fullSurname($individual)),
                    self::normalize(PersonInfo::givenName($individual)), $tokens);
            }

            if ($score > 0) {
                $found[] = [
                    'xref'  => $individual->xref(),
                    'label' => PersonInfo::label($individual, $this->lang),
                    'score' => $score,
                ];
            }
        }

        usort($found, static fn (array $a, array $b): int => $b['score'] <=> $a['score'] ?: strcmp($a['label'], $b['label']));

        return [
            'items' => array_slice($found, 0, $limit),
            'total' => count($found),
        ];
    }

    /**
     * @param list<string> $tokens
     */
    private static function score(string $haystack, string $needle, array $tokens): int
    {
        if ($haystack === $needle) {
            return 1000;
        }

        if (str_starts_with($haystack, $needle)) {
            return 800;
        }

        $allPrefixes = true;
        $allInside   = true;

        foreach ($tokens as $token) {
            $isPrefix = false;

            foreach (explode(' ', $haystack) as $word) {
                if ($word !== '' && str_starts_with($word, $token)) {
                    $isPrefix = true;
                    break;
                }
            }

            $allPrefixes = $allPrefixes && $isPrefix;
            $allInside   = $allInside && str_contains($haystack, $token);
        }

        if ($allPrefixes) {
            return 600;
        }

        if (str_contains($haystack, $needle)) {
            return 400;
        }

        return $allInside ? 200 : 0;
    }

    /**
     * Фамилия и первое слово имени весят больше отчества: «Пётр» должен находить
     * Петра, а не Ивана Петровича.
     *
     * @param list<string> $tokens
     */
    private static function fieldBonus(string $surname, string $given, array $tokens): int
    {
        $bonus      = 0;
        $givenWords = explode(' ', $given);

        foreach ($tokens as $token) {
            foreach (explode(' ', $surname) as $word) {
                if ($word !== '' && str_starts_with($word, $token)) {
                    $bonus += 50;
                }
            }

            if (isset($givenWords[0]) && $givenWords[0] !== '' && str_starts_with($givenWords[0], $token)) {
                $bonus += 30;
            }
        }

        return $bonus;
    }

    /**
     * Регистр, ё→е, дефисы и лишние пробелы — чтобы «Пётр-Иванов» и «петр иванов» совпадали.
     */
    public static function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value), 'UTF-8');
        $value = str_replace(['ё', 'ъ', 'ь'], ['е', '', ''], $value);
        $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? $value;

        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }
}
