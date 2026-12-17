<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Services;

/**
 * Small translation catalog for bot messages and admin UI.
 *
 * Catalogs live in resources/langs/{en,ru}.php. Bot strings use Russian source
 * text as the key (en.php maps it to English, ru.php keeps it as is), so the
 * module can serve both languages without depending on webtrees I18N state.
 */
final class Lang
{
    public const EN = 'en';
    public const RU = 'ru';

    /** @var array<string,array<string,string>> */
    private static array $catalogues = [];

    public static function normalize(string|null $code): string
    {
        return str_starts_with(strtolower((string) $code), self::RU) ? self::RU : self::EN;
    }

    /**
     * @return array<string,string>
     */
    public static function catalog(string $lang): array
    {
        $lang = self::normalize($lang);

        if (!isset(self::$catalogues[$lang])) {
            $file = dirname(__DIR__, 2) . '/resources/langs/' . $lang . '.php';
            $data = is_file($file) ? require $file : [];

            self::$catalogues[$lang] = is_array($data) ? $data : [];
        }

        return self::$catalogues[$lang];
    }

    /**
     * @param array<string,string|int> $replace placeholders like {name}
     */
    public static function translate(string $lang, string $text, array $replace = []): string
    {
        $lang    = self::normalize($lang);
        $catalog = self::catalog($lang);
        $result  = (string) ($catalog[$text] ?? $text);

        if ($replace !== []) {
            $pairs = [];
            foreach ($replace as $key => $value) {
                $pairs['{' . $key . '}'] = (string) $value;
            }
            $result = strtr($result, $pairs);
        }

        return $result;
    }

    /**
     * Current language for a web request / admin page based on webtrees locale.
     */
    public static function current(): string
    {
        $locale = class_exists(\Fisharebest\Webtrees\I18N::class)
            ? \Fisharebest\Webtrees\I18N::languageTag()
            : (string) (getenv('LANG') ?: self::EN);

        return self::normalize($locale);
    }
}
