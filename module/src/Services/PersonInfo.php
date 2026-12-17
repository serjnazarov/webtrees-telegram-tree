<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Services;

use Fisharebest\Webtrees\Individual;

/**
 * Человекочитаемые подписи персоны: ФИО и даты жизни.
 *
 * webtrees 2.2 отдаёт имена массивом полей (surn/givn/fullNN), а не объектами,
 * а fullName() возвращает HTML со span-ами — поэтому собираем строку сами.
 */
final class PersonInfo
{
    /**
     * «Фамилия Имя Отчество» — отчество в русской традиции лежит внутри givn,
     * поэтому достаточно surn + givn.
     */
    public static function name(Individual $individual): string
    {
        $names = $individual->getAllNames();
        $first = is_array($names) && isset($names[0]) && is_array($names[0]) ? $names[0] : [];

        // Поле surname — полная фамилия, как в NAME: «Иванова (Петрова)».
        // Поле surn — только основная (из 2 SURN, часто девичья), поэтому если
        // брать его, замужние женщины теряют фамилию по мужу и не находятся по ней.
        $surn = trim((string) ($first['surname'] ?? ''));

        if ($surn === '') {
            $surn = trim((string) ($first['surn'] ?? ''));
        }

        $givn = trim((string) ($first['givn'] ?? ''));

        if ($surn === '' && $givn === '') {
            // Запасной путь: HTML-версия без тегов.
            return trim(html_entity_decode(strip_tags($individual->fullName()), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        return trim($surn . ' ' . $givn);
    }

    /**
     * Даты жизни в формате дд.мм.гггг.
     *
     * «09.07.1909–21.03.1975», «род. 09.07.1983», «ум. 21.03.1975» или пусто.
     */
    public static function lifespan(Individual $individual, string $lang = Lang::EN): string
    {
        // isOK() живёт на Date, а format()/minimumDate() — на календарной дате.
        $birthDate = $individual->getBirthDate();
        $deathDate = $individual->getDeathDate();

        $birthText = $birthDate->isOK() ? $birthDate->minimumDate()->format('%d.%m.%Y') : '';
        $deathText = $deathDate->isOK() ? $deathDate->minimumDate()->format('%d.%m.%Y') : '';

        return match (true) {
            $birthText !== '' && $deathText !== '' => $birthText . '–' . $deathText,
            $birthText !== ''                     => Lang::translate($lang, 'род. ') . $birthText,
            $deathText !== ''                     => Lang::translate($lang, 'ум. ') . $deathText,
            default                               => '',
        };
    }

    /**
     * Подпись для кнопки: «Фамилия Имя Отчество, 09.07.1909–21.03.1975».
     */
    public static function label(Individual $individual, string $lang = Lang::EN): string
    {
        $name = self::name($individual);
        $life = self::lifespan($individual, $lang);

        return $life === '' ? $name : $name . ', ' . $life;
    }

    /**
     * Фамилия целиком, как в NAME: «Иванова (Петрова)». Для поиска по обеим
     * фамилиям (по мужу и девичьей).
     */
    public static function fullSurname(Individual $individual): string
    {
        $names = $individual->getAllNames();
        $first = is_array($names) && isset($names[0]) && is_array($names[0]) ? $names[0] : [];

        $surname = trim((string) ($first['surname'] ?? ''));

        return $surname !== '' ? $surname : trim((string) ($first['surn'] ?? ''));
    }

    public static function surname(Individual $individual): string
    {
        $names = $individual->getAllNames();
        $first = is_array($names) && isset($names[0]) && is_array($names[0]) ? $names[0] : [];

        return trim((string) ($first['surn'] ?? ''));
    }

    public static function givenName(Individual $individual): string
    {
        $names = $individual->getAllNames();
        $first = is_array($names) && isset($names[0]) && is_array($names[0]) ? $names[0] : [];

        return trim((string) ($first['givn'] ?? ''));
    }

    public static function sex(Individual $individual): string
    {
        return $individual->sex();
    }
}
