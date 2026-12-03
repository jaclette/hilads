<?php

declare(strict_types=1);

/**
 * Daily Challenge rules shared by the API, the admin and the cron.
 *
 * - Live city: a city is live only when the admin forced it live
 *   (cities.force_live). AUDIT Q2: no activity threshold in V1.
 * - Local: a proof is local when the user declared themselves a local
 *   (users.mode = 'local') AND posts in their own city. users.home_city is free
 *   text that normally holds the exact city name; when it is empty we trust the
 *   declared mode. AUDIT Q3.
 */
final class DailyRules
{
    /** @var string[]|null city channel ids ('city_N'), per request */
    private static ?array $liveIds = null;

    /** Live city channel ids ('city_N'). Cached 60 s across requests. */
    public static function liveCityIds(): array
    {
        if (self::$liveIds !== null) {
            return self::$liveIds;
        }
        $cached = PHP_SAPI !== 'cli' ? Cache::get('daily_live_cities_v1') : null;
        if ($cached !== null) {
            return self::$liveIds = $cached;
        }
        $ids = Database::pdo()
            ->query("SELECT channel_id FROM cities WHERE force_live ORDER BY channel_id")
            ->fetchAll(PDO::FETCH_COLUMN);
        self::$liveIds = array_values(array_map('strval', $ids));
        if (PHP_SAPI !== 'cli') {
            Cache::set('daily_live_cities_v1', self::$liveIds, 60);
        }
        return self::$liveIds;
    }

    /** $cityId is a channel id ('city_N'). */
    public static function isLive(?string $cityId): bool
    {
        return $cityId !== null && in_array($cityId, self::liveCityIds(), true);
    }

    /** Drop the cached live list (after an admin switch). */
    public static function forgetLiveCities(): void
    {
        self::$liveIds = null;
        if (PHP_SAPI !== 'cli') {
            @unlink(sys_get_temp_dir() . '/hilads_cache_' . md5('daily_live_cities_v1'));
        }
    }

    /**
     * A "local" here: local mode, and a home city that is this city, picked from
     * our list ($homeCityId, 'city_N') or typed (users.home_city) as any of the
     * names the city goes by ("Saigon" for Ho Chi Minh City). No home city typed:
     * local wherever they are. $cityId ('city_N') finds the city's other names,
     * else it is looked up by $cityName.
     */
    public static function isLocalFor(?string $mode, ?string $homeCity, ?string $cityName,
                                      ?string $cityId = null, ?string $homeCityId = null): bool
    {
        if ($mode !== 'local' || $cityName === null || trim($cityName) === '') {
            return false;
        }
        if ($homeCityId !== null && $cityId !== null && $homeCityId === $cityId) {
            return true;
        }
        $home = trim((string) $homeCity);
        if ($home === '') {
            return true;
        }
        $want = self::nameKey($home);
        foreach (self::cityNames($cityName, $cityId) as $name) {
            if ($name !== '' && self::nameKey($name) === $want) {
                return true;
            }
        }
        return false;
    }

    /** Every name a city goes by: its name, its short name (Saigon), its local short names, its aliases. */
    private static function cityNames(string $cityName, ?string $cityId): array
    {
        try {
            if ($cityId === null) {
                $cityId = CityRepository::findChannelIdByName($cityName);
            }
            $city = $cityId !== null && preg_match('/^city_(\d+)$/', $cityId, $m) ? CityRepository::findById((int) $m[1]) : null;
        } catch (\Throwable) {
            $city = null;   // no city table at hand (unit tests, a DB hiccup): the name itself
        }
        if ($city === null) {
            return [$cityName];
        }
        return array_map('strval', array_merge(
            [$cityName, (string) $city['name'], (string) ($city['short_name'] ?? '')],
            array_values($city['short_name_i18n'] ?? []),
            $city['aliases'] ?? [],
        ));
    }

    public static function isValidTimezone(string $tz): bool
    {
        static $ids = null;
        $ids ??= array_flip(DateTimeZone::listIdentifiers());
        return isset($ids[$tz]);
    }

    /**
     * How two city names are compared (2026-12-01): accents removed (Saïgon = Saigon, Hồ Chí Minh = Ho Chi Minh,
     * São Paulo = Sao Paulo, Köln = Koln), case ignored, apostrophes dropped (Xi'an = Xian), and every run of
     * spaces, hyphens or other punctuation made one separator (Saint-Étienne = Saint  Etienne). slug() below
     * turned an accent into a separator ("sa-gon"), so a typed "Saïgon" never matched Saigon.
     * Letters outside Latin (Thai, Cyrillic, CJK) are kept as they are, so they still compare exactly.
     */
    public static function nameKey(string $name): string
    {
        $s = mb_strtolower(strtr(trim($name), self::LATIN), 'UTF-8');
        $s = (string) preg_replace("/['’`ʼ]/u", '', $s);
        return trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '-', $s), '-');
    }

    // 514 Latin letters with accents (Latin-1, Latin Extended-A/B, Vietnamese) to plain letters,
    // generated from Unicode's decompositions (no intl extension on the server).
    private const LATIN = [
        'À'=>'A','Á'=>'A','Â'=>'A','Ã'=>'A','Ä'=>'A','Å'=>'A','Æ'=>'AE','Ç'=>'C','È'=>'E','É'=>'E','Ê'=>'E','Ë'=>'E',
        'Ì'=>'I','Í'=>'I','Î'=>'I','Ï'=>'I','Ð'=>'D','Ñ'=>'N','Ò'=>'O','Ó'=>'O','Ô'=>'O','Õ'=>'O','Ö'=>'O','Ø'=>'O',
        'Ù'=>'U','Ú'=>'U','Û'=>'U','Ü'=>'U','Ý'=>'Y','Þ'=>'TH','ß'=>'ss','à'=>'a','á'=>'a','â'=>'a','ã'=>'a','ä'=>'a',
        'å'=>'a','æ'=>'ae','ç'=>'c','è'=>'e','é'=>'e','ê'=>'e','ë'=>'e','ì'=>'i','í'=>'i','î'=>'i','ï'=>'i','ð'=>'d',
        'ñ'=>'n','ò'=>'o','ó'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ø'=>'o','ù'=>'u','ú'=>'u','û'=>'u','ü'=>'u','ý'=>'y',
        'þ'=>'th','ÿ'=>'y','Ā'=>'A','ā'=>'a','Ă'=>'A','ă'=>'a','Ą'=>'A','ą'=>'a','Ć'=>'C','ć'=>'c','Ĉ'=>'C','ĉ'=>'c',
        'Ċ'=>'C','ċ'=>'c','Č'=>'C','č'=>'c','Ď'=>'D','ď'=>'d','Đ'=>'D','đ'=>'d','Ē'=>'E','ē'=>'e','Ĕ'=>'E','ĕ'=>'e',
        'Ė'=>'E','ė'=>'e','Ę'=>'E','ę'=>'e','Ě'=>'E','ě'=>'e','Ĝ'=>'G','ĝ'=>'g','Ğ'=>'G','ğ'=>'g','Ġ'=>'G','ġ'=>'g',
        'Ģ'=>'G','ģ'=>'g','Ĥ'=>'H','ĥ'=>'h','Ħ'=>'H','ħ'=>'h','Ĩ'=>'I','ĩ'=>'i','Ī'=>'I','ī'=>'i','Ĭ'=>'I','ĭ'=>'i',
        'Į'=>'I','į'=>'i','İ'=>'I','ı'=>'i','Ĵ'=>'J','ĵ'=>'j','Ķ'=>'K','ķ'=>'k','Ĺ'=>'L','ĺ'=>'l','Ļ'=>'L','ļ'=>'l',
        'Ľ'=>'L','ľ'=>'l','Ŀ'=>'L','ŀ'=>'l','Ł'=>'L','ł'=>'l','Ń'=>'N','ń'=>'n','Ņ'=>'N','ņ'=>'n','Ň'=>'N','ň'=>'n',
        'Ŋ'=>'N','ŋ'=>'n','Ō'=>'O','ō'=>'o','Ŏ'=>'O','ŏ'=>'o','Ő'=>'O','ő'=>'o','Œ'=>'OE','œ'=>'oe','Ŕ'=>'R','ŕ'=>'r',
        'Ŗ'=>'R','ŗ'=>'r','Ř'=>'R','ř'=>'r','Ś'=>'S','ś'=>'s','Ŝ'=>'S','ŝ'=>'s','Ş'=>'S','ş'=>'s','Š'=>'S','š'=>'s',
        'Ţ'=>'T','ţ'=>'t','Ť'=>'T','ť'=>'t','Ŧ'=>'T','ŧ'=>'t','Ũ'=>'U','ũ'=>'u','Ū'=>'U','ū'=>'u','Ŭ'=>'U','ŭ'=>'u',
        'Ů'=>'U','ů'=>'u','Ű'=>'U','ű'=>'u','Ų'=>'U','ų'=>'u','Ŵ'=>'W','ŵ'=>'w','Ŷ'=>'Y','ŷ'=>'y','Ÿ'=>'Y','Ź'=>'Z',
        'ź'=>'z','Ż'=>'Z','ż'=>'z','Ž'=>'Z','ž'=>'z','ſ'=>'s','Ơ'=>'O','ơ'=>'o','Ư'=>'U','ư'=>'u','Ǎ'=>'A','ǎ'=>'a',
        'Ǐ'=>'I','ǐ'=>'i','Ǒ'=>'O','ǒ'=>'o','Ǔ'=>'U','ǔ'=>'u','Ǖ'=>'U','ǖ'=>'u','Ǘ'=>'U','ǘ'=>'u','Ǚ'=>'U','ǚ'=>'u',
        'Ǜ'=>'U','ǜ'=>'u','Ǟ'=>'A','ǟ'=>'a','Ǡ'=>'A','ǡ'=>'a','Ǧ'=>'G','ǧ'=>'g','Ǩ'=>'K','ǩ'=>'k','Ǫ'=>'O','ǫ'=>'o',
        'Ǭ'=>'O','ǭ'=>'o','ǰ'=>'j','Ǵ'=>'G','ǵ'=>'g','Ǹ'=>'N','ǹ'=>'n','Ǻ'=>'A','ǻ'=>'a','Ȁ'=>'A','ȁ'=>'a','Ȃ'=>'A',
        'ȃ'=>'a','Ȅ'=>'E','ȅ'=>'e','Ȇ'=>'E','ȇ'=>'e','Ȉ'=>'I','ȉ'=>'i','Ȋ'=>'I','ȋ'=>'i','Ȍ'=>'O','ȍ'=>'o','Ȏ'=>'O',
        'ȏ'=>'o','Ȑ'=>'R','ȑ'=>'r','Ȓ'=>'R','ȓ'=>'r','Ȕ'=>'U','ȕ'=>'u','Ȗ'=>'U','ȗ'=>'u','Ș'=>'S','ș'=>'s','Ț'=>'T',
        'ț'=>'t','Ȟ'=>'H','ȟ'=>'h','Ȧ'=>'A','ȧ'=>'a','Ȩ'=>'E','ȩ'=>'e','Ȫ'=>'O','ȫ'=>'o','Ȭ'=>'O','ȭ'=>'o','Ȯ'=>'O',
        'ȯ'=>'o','Ȱ'=>'O','ȱ'=>'o','Ȳ'=>'Y','ȳ'=>'y','Ḁ'=>'A','ḁ'=>'a','Ḃ'=>'B','ḃ'=>'b','Ḅ'=>'B','ḅ'=>'b','Ḇ'=>'B',
        'ḇ'=>'b','Ḉ'=>'C','ḉ'=>'c','Ḋ'=>'D','ḋ'=>'d','Ḍ'=>'D','ḍ'=>'d','Ḏ'=>'D','ḏ'=>'d','Ḑ'=>'D','ḑ'=>'d','Ḓ'=>'D',
        'ḓ'=>'d','Ḕ'=>'E','ḕ'=>'e','Ḗ'=>'E','ḗ'=>'e','Ḙ'=>'E','ḙ'=>'e','Ḛ'=>'E','ḛ'=>'e','Ḝ'=>'E','ḝ'=>'e','Ḟ'=>'F',
        'ḟ'=>'f','Ḡ'=>'G','ḡ'=>'g','Ḣ'=>'H','ḣ'=>'h','Ḥ'=>'H','ḥ'=>'h','Ḧ'=>'H','ḧ'=>'h','Ḩ'=>'H','ḩ'=>'h','Ḫ'=>'H',
        'ḫ'=>'h','Ḭ'=>'I','ḭ'=>'i','Ḯ'=>'I','ḯ'=>'i','Ḱ'=>'K','ḱ'=>'k','Ḳ'=>'K','ḳ'=>'k','Ḵ'=>'K','ḵ'=>'k','Ḷ'=>'L',
        'ḷ'=>'l','Ḹ'=>'L','ḹ'=>'l','Ḻ'=>'L','ḻ'=>'l','Ḽ'=>'L','ḽ'=>'l','Ḿ'=>'M','ḿ'=>'m','Ṁ'=>'M','ṁ'=>'m','Ṃ'=>'M',
        'ṃ'=>'m','Ṅ'=>'N','ṅ'=>'n','Ṇ'=>'N','ṇ'=>'n','Ṉ'=>'N','ṉ'=>'n','Ṋ'=>'N','ṋ'=>'n','Ṍ'=>'O','ṍ'=>'o','Ṏ'=>'O',
        'ṏ'=>'o','Ṑ'=>'O','ṑ'=>'o','Ṓ'=>'O','ṓ'=>'o','Ṕ'=>'P','ṕ'=>'p','Ṗ'=>'P','ṗ'=>'p','Ṙ'=>'R','ṙ'=>'r','Ṛ'=>'R',
        'ṛ'=>'r','Ṝ'=>'R','ṝ'=>'r','Ṟ'=>'R','ṟ'=>'r','Ṡ'=>'S','ṡ'=>'s','Ṣ'=>'S','ṣ'=>'s','Ṥ'=>'S','ṥ'=>'s','Ṧ'=>'S',
        'ṧ'=>'s','Ṩ'=>'S','ṩ'=>'s','Ṫ'=>'T','ṫ'=>'t','Ṭ'=>'T','ṭ'=>'t','Ṯ'=>'T','ṯ'=>'t','Ṱ'=>'T','ṱ'=>'t','Ṳ'=>'U',
        'ṳ'=>'u','Ṵ'=>'U','ṵ'=>'u','Ṷ'=>'U','ṷ'=>'u','Ṹ'=>'U','ṹ'=>'u','Ṻ'=>'U','ṻ'=>'u','Ṽ'=>'V','ṽ'=>'v','Ṿ'=>'V',
        'ṿ'=>'v','Ẁ'=>'W','ẁ'=>'w','Ẃ'=>'W','ẃ'=>'w','Ẅ'=>'W','ẅ'=>'w','Ẇ'=>'W','ẇ'=>'w','Ẉ'=>'W','ẉ'=>'w','Ẋ'=>'X',
        'ẋ'=>'x','Ẍ'=>'X','ẍ'=>'x','Ẏ'=>'Y','ẏ'=>'y','Ẑ'=>'Z','ẑ'=>'z','Ẓ'=>'Z','ẓ'=>'z','Ẕ'=>'Z','ẕ'=>'z','ẖ'=>'h',
        'ẗ'=>'t','ẘ'=>'w','ẙ'=>'y','ẞ'=>'SS','Ạ'=>'A','ạ'=>'a','Ả'=>'A','ả'=>'a','Ấ'=>'A','ấ'=>'a','Ầ'=>'A','ầ'=>'a',
        'Ẩ'=>'A','ẩ'=>'a','Ẫ'=>'A','ẫ'=>'a','Ậ'=>'A','ậ'=>'a','Ắ'=>'A','ắ'=>'a','Ằ'=>'A','ằ'=>'a','Ẳ'=>'A','ẳ'=>'a',
        'Ẵ'=>'A','ẵ'=>'a','Ặ'=>'A','ặ'=>'a','Ẹ'=>'E','ẹ'=>'e','Ẻ'=>'E','ẻ'=>'e','Ẽ'=>'E','ẽ'=>'e','Ế'=>'E','ế'=>'e',
        'Ề'=>'E','ề'=>'e','Ể'=>'E','ể'=>'e','Ễ'=>'E','ễ'=>'e','Ệ'=>'E','ệ'=>'e','Ỉ'=>'I','ỉ'=>'i','Ị'=>'I','ị'=>'i',
        'Ọ'=>'O','ọ'=>'o','Ỏ'=>'O','ỏ'=>'o','Ố'=>'O','ố'=>'o','Ồ'=>'O','ồ'=>'o','Ổ'=>'O','ổ'=>'o','Ỗ'=>'O','ỗ'=>'o',
        'Ộ'=>'O','ộ'=>'o','Ớ'=>'O','ớ'=>'o','Ờ'=>'O','ờ'=>'o','Ở'=>'O','ở'=>'o','Ỡ'=>'O','ỡ'=>'o','Ợ'=>'O','ợ'=>'o',
        'Ụ'=>'U','ụ'=>'u','Ủ'=>'U','ủ'=>'u','Ứ'=>'U','ứ'=>'u','Ừ'=>'U','ừ'=>'u','Ử'=>'U','ử'=>'u','Ữ'=>'U','ữ'=>'u',
        'Ự'=>'U','ự'=>'u','Ỳ'=>'Y','ỳ'=>'y','Ỵ'=>'Y','ỵ'=>'y','Ỷ'=>'Y','ỷ'=>'y','Ỹ'=>'Y','ỹ'=>'y',
    ];

    /** Same slug rule as the city URLs (resolveCityBySlug). */
    public static function slug(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
    }

    /**
     * A city's URL slug with its accents folded ("San José" → "san-jose", SEO audit 2026-12-03). The plain slug()
     * dropped accented letters ("san-jos"); lookups accept both (citySlugMatches), the prerender 301s the old one.
     */
    public static function citySlug(string $name): string
    {
        $ascii = class_exists('Normalizer')
            ? (string) preg_replace('/\p{Mn}+/u', '', (string) Normalizer::normalize($name, Normalizer::FORM_D))
            : strtr($name, ['à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ç' => 'c', 'è' => 'e', 'é' => 'e',
                            'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n', 'ò' => 'o', 'ó' => 'o',
                            'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y']);
        // Without intl: the Vietnamese vowels too ("Đà Nẵng" → "da-nang"), then the letters with no decomposition.
        foreach (['a' => 'ạảãàáâậầấẩẫăặằắẳẵ', 'e' => 'ẹẻẽèéêệềếểễ', 'i' => 'ịỉĩìí', 'o' => 'ọỏõòóôộồốổỗơợờớởỡ',
                  'u' => 'ụủũùúưựừứửữ', 'y' => 'ỳýỵỷỹ'] as $plain => $marked) {
            foreach (mb_str_split($marked) as $ch) {
                $ascii = str_replace([$ch, mb_strtoupper($ch)], $plain, $ascii);
            }
        }
        $ascii = strtr($ascii, ['đ' => 'd', 'Đ' => 'D', 'ø' => 'o', 'Ø' => 'O', 'ł' => 'l', 'Ł' => 'L', 'ß' => 'ss']);
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii)), '-');
    }

    /** A URL slug names this city: the folded slug or the older one (links already out there). */
    public static function citySlugMatches(string $name, string $slug): bool
    {
        return $slug !== '' && (self::citySlug($name) === $slug || self::slug($name) === $slug);
    }
}
