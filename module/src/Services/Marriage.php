<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Services;

use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Gedcom;

/**
 * Даты брака и развода из GEDCOM-записи семьи.
 *
 * webtrees хранит развод в тех же фактах, что и остальные события, поэтому
 * берём его через getAllEventDates(Gedcom::DIVORCE_EVENTS), а не по сырому тексту.
 */
final class Marriage
{
    public static function marriageDateText(Family $family): string
    {
        foreach ($family->getAllMarriageDates() as $date) {
            if ($date->isOK()) {
                return $date->minimumDate()->format('%d.%m.%Y');
            }
        }

        return '';
    }

    public static function divorceDateText(Family $family): string
    {
        foreach ($family->getAllEventDates(Gedcom::DIVORCE_EVENTS) as $date) {
            if ($date->isOK()) {
                return $date->minimumDate()->format('%d.%m.%Y');
            }
        }

        return '';
    }

    public static function isDivorced(Family $family): bool
    {
        return $family->getAllEventDates(Gedcom::DIVORCE_EVENTS) !== [];
    }
}
