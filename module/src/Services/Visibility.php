<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Services;

use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Individual;

/**
 * Единая точка проверки приватности для всех новых функций и поиска.
 *
 * Режим «respect» (по умолчанию) — уважает настройки приватности webtrees:
 * скрытые для гостя персоны и семьи не попадают в результаты. Режим «all» —
 * явная опция для закрытых семейных сайтов: бот работает с правами админа и
 * видит всех (доступ всё равно ограничен белым списком chat_id).
 */
final class Visibility
{
    public const MODE_ALL     = 'all';
    public const MODE_RESPECT = 'respect';

    public function __construct(private Settings $settings)
    {
    }

    public function respectsPrivacy(): bool
    {
        return $this->settings->privacyMode() === self::MODE_RESPECT;
    }

    public function canShowIndividual(Individual $person): bool
    {
        if (!$this->respectsPrivacy()) {
            return true;
        }

        try {
            return $person->canShow();
        } catch (\Throwable) {
            return false;
        }
    }

    public function canShowFamily(Family $family): bool
    {
        if (!$this->respectsPrivacy()) {
            return true;
        }

        try {
            return $family->canShow();
        } catch (\Throwable) {
            return false;
        }
    }
}
