<?php

namespace App\Support;

/**
 * Countries a project can target, and the location codes DataForSEO uses for them
 * (Google Ads geo targets: 2000 + the ISO 3166-1 numeric code, e.g. United Kingdom 826 -> 2826).
 * Generated from ISO 3166-1; tiny territories without search data are left out.
 */
final class Markets
{
    /** ISO code => [name, DataForSEO location code], sorted by name. */
    public const LIST = [
        'AF' => ['Afghanistan', 2004],
        'AL' => ['Albania', 2008],
        'DZ' => ['Algeria', 2012],
        'AS' => ['American Samoa', 2016],
        'AD' => ['Andorra', 2020],
        'AO' => ['Angola', 2024],
        'AI' => ['Anguilla', 2660],
        'AG' => ['Antigua and Barbuda', 2028],
        'AR' => ['Argentina', 2032],
        'AM' => ['Armenia', 2051],
        'AW' => ['Aruba', 2533],
        'AU' => ['Australia', 2036],
        'AT' => ['Austria', 2040],
        'AZ' => ['Azerbaijan', 2031],
        'BS' => ['Bahamas', 2044],
        'BH' => ['Bahrain', 2048],
        'BD' => ['Bangladesh', 2050],
        'BB' => ['Barbados', 2052],
        'BY' => ['Belarus', 2112],
        'BE' => ['Belgium', 2056],
        'BZ' => ['Belize', 2084],
        'BJ' => ['Benin', 2204],
        'BM' => ['Bermuda', 2060],
        'BT' => ['Bhutan', 2064],
        'BO' => ['Bolivia', 2068],
        'BA' => ['Bosnia and Herzegovina', 2070],
        'BW' => ['Botswana', 2072],
        'BR' => ['Brazil', 2076],
        'BN' => ['Brunei Darussalam', 2096],
        'BG' => ['Bulgaria', 2100],
        'BF' => ['Burkina Faso', 2854],
        'BI' => ['Burundi', 2108],
        'CV' => ['Cabo Verde', 2132],
        'KH' => ['Cambodia', 2116],
        'CM' => ['Cameroon', 2120],
        'CA' => ['Canada', 2124],
        'KY' => ['Cayman Islands', 2136],
        'CF' => ['Central African Republic', 2140],
        'TD' => ['Chad', 2148],
        'CL' => ['Chile', 2152],
        'CN' => ['China', 2156],
        'CO' => ['Colombia', 2170],
        'KM' => ['Comoros', 2174],
        'CG' => ['Congo', 2178],
        'CK' => ['Cook Islands', 2184],
        'CR' => ['Costa Rica', 2188],
        'HR' => ['Croatia', 2191],
        'CU' => ['Cuba', 2192],
        'CY' => ['Cyprus', 2196],
        'CZ' => ['Czechia', 2203],
        'CI' => ['Côte d\'Ivoire', 2384],
        'CD' => ['DR Congo', 2180],
        'DK' => ['Denmark', 2208],
        'DJ' => ['Djibouti', 2262],
        'DM' => ['Dominica', 2212],
        'DO' => ['Dominican Republic', 2214],
        'EC' => ['Ecuador', 2218],
        'EG' => ['Egypt', 2818],
        'SV' => ['El Salvador', 2222],
        'GQ' => ['Equatorial Guinea', 2226],
        'ER' => ['Eritrea', 2232],
        'EE' => ['Estonia', 2233],
        'SZ' => ['Eswatini', 2748],
        'ET' => ['Ethiopia', 2231],
        'FO' => ['Faroe Islands', 2234],
        'FJ' => ['Fiji', 2242],
        'FI' => ['Finland', 2246],
        'FR' => ['France', 2250],
        'PF' => ['French Polynesia', 2258],
        'GA' => ['Gabon', 2266],
        'GM' => ['Gambia', 2270],
        'GE' => ['Georgia', 2268],
        'DE' => ['Germany', 2276],
        'GH' => ['Ghana', 2288],
        'GI' => ['Gibraltar', 2292],
        'GR' => ['Greece', 2300],
        'GL' => ['Greenland', 2304],
        'GD' => ['Grenada', 2308],
        'GU' => ['Guam', 2316],
        'GT' => ['Guatemala', 2320],
        'GG' => ['Guernsey', 2831],
        'GN' => ['Guinea', 2324],
        'GW' => ['Guinea-Bissau', 2624],
        'GY' => ['Guyana', 2328],
        'HT' => ['Haiti', 2332],
        'HN' => ['Honduras', 2340],
        'HK' => ['Hong Kong', 2344],
        'HU' => ['Hungary', 2348],
        'IS' => ['Iceland', 2352],
        'IN' => ['India', 2356],
        'ID' => ['Indonesia', 2360],
        'IR' => ['Iran', 2364],
        'IQ' => ['Iraq', 2368],
        'IE' => ['Ireland', 2372],
        'IM' => ['Isle of Man', 2833],
        'IL' => ['Israel', 2376],
        'IT' => ['Italy', 2380],
        'JM' => ['Jamaica', 2388],
        'JP' => ['Japan', 2392],
        'JE' => ['Jersey', 2832],
        'JO' => ['Jordan', 2400],
        'KZ' => ['Kazakhstan', 2398],
        'KE' => ['Kenya', 2404],
        'KI' => ['Kiribati', 2296],
        'KW' => ['Kuwait', 2414],
        'KG' => ['Kyrgyzstan', 2417],
        'LA' => ['Laos', 2418],
        'LV' => ['Latvia', 2428],
        'LB' => ['Lebanon', 2422],
        'LS' => ['Lesotho', 2426],
        'LR' => ['Liberia', 2430],
        'LY' => ['Libya', 2434],
        'LI' => ['Liechtenstein', 2438],
        'LT' => ['Lithuania', 2440],
        'LU' => ['Luxembourg', 2442],
        'MO' => ['Macao', 2446],
        'MG' => ['Madagascar', 2450],
        'MW' => ['Malawi', 2454],
        'MY' => ['Malaysia', 2458],
        'MV' => ['Maldives', 2462],
        'ML' => ['Mali', 2466],
        'MT' => ['Malta', 2470],
        'MH' => ['Marshall Islands', 2584],
        'MR' => ['Mauritania', 2478],
        'MU' => ['Mauritius', 2480],
        'MX' => ['Mexico', 2484],
        'FM' => ['Micronesia', 2583],
        'MD' => ['Moldova', 2498],
        'MC' => ['Monaco', 2492],
        'MN' => ['Mongolia', 2496],
        'ME' => ['Montenegro', 2499],
        'MS' => ['Montserrat', 2500],
        'MA' => ['Morocco', 2504],
        'MZ' => ['Mozambique', 2508],
        'MM' => ['Myanmar', 2104],
        'NA' => ['Namibia', 2516],
        'NR' => ['Nauru', 2520],
        'NP' => ['Nepal', 2524],
        'NL' => ['Netherlands', 2528],
        'NC' => ['New Caledonia', 2540],
        'NZ' => ['New Zealand', 2554],
        'NI' => ['Nicaragua', 2558],
        'NE' => ['Niger', 2562],
        'NG' => ['Nigeria', 2566],
        'MK' => ['North Macedonia', 2807],
        'MP' => ['Northern Mariana Islands', 2580],
        'NO' => ['Norway', 2578],
        'OM' => ['Oman', 2512],
        'PK' => ['Pakistan', 2586],
        'PW' => ['Palau', 2585],
        'PS' => ['Palestine', 2275],
        'PA' => ['Panama', 2591],
        'PG' => ['Papua New Guinea', 2598],
        'PY' => ['Paraguay', 2600],
        'PE' => ['Peru', 2604],
        'PH' => ['Philippines', 2608],
        'PL' => ['Poland', 2616],
        'PT' => ['Portugal', 2620],
        'PR' => ['Puerto Rico', 2630],
        'QA' => ['Qatar', 2634],
        'RO' => ['Romania', 2642],
        'RU' => ['Russia', 2643],
        'RW' => ['Rwanda', 2646],
        'KN' => ['Saint Kitts and Nevis', 2659],
        'LC' => ['Saint Lucia', 2662],
        'VC' => ['Saint Vincent and the Grenadines', 2670],
        'WS' => ['Samoa', 2882],
        'SM' => ['San Marino', 2674],
        'ST' => ['Sao Tome and Principe', 2678],
        'SA' => ['Saudi Arabia', 2682],
        'SN' => ['Senegal', 2686],
        'RS' => ['Serbia', 2688],
        'SC' => ['Seychelles', 2690],
        'SL' => ['Sierra Leone', 2694],
        'SG' => ['Singapore', 2702],
        'SK' => ['Slovakia', 2703],
        'SI' => ['Slovenia', 2705],
        'SB' => ['Solomon Islands', 2090],
        'SO' => ['Somalia', 2706],
        'ZA' => ['South Africa', 2710],
        'KR' => ['South Korea', 2410],
        'SS' => ['South Sudan', 2728],
        'ES' => ['Spain', 2724],
        'LK' => ['Sri Lanka', 2144],
        'SD' => ['Sudan', 2729],
        'SR' => ['Suriname', 2740],
        'SE' => ['Sweden', 2752],
        'CH' => ['Switzerland', 2756],
        'SY' => ['Syria', 2760],
        'TW' => ['Taiwan', 2158],
        'TJ' => ['Tajikistan', 2762],
        'TZ' => ['Tanzania', 2834],
        'TH' => ['Thailand', 2764],
        'TL' => ['Timor-Leste', 2626],
        'TG' => ['Togo', 2768],
        'TO' => ['Tonga', 2776],
        'TT' => ['Trinidad and Tobago', 2780],
        'TN' => ['Tunisia', 2788],
        'TR' => ['Turkey', 2792],
        'TM' => ['Turkmenistan', 2795],
        'TC' => ['Turks and Caicos Islands', 2796],
        'TV' => ['Tuvalu', 2798],
        'UG' => ['Uganda', 2800],
        'UA' => ['Ukraine', 2804],
        'AE' => ['United Arab Emirates', 2784],
        'GB' => ['United Kingdom', 2826],
        'US' => ['United States', 2840],
        'UY' => ['Uruguay', 2858],
        'UZ' => ['Uzbekistan', 2860],
        'VU' => ['Vanuatu', 2548],
        'VE' => ['Venezuela', 2862],
        'VN' => ['Vietnam', 2704],
        'VG' => ['Virgin Islands, British', 2092],
        'VI' => ['Virgin Islands, U.S.', 2850],
        'YE' => ['Yemen', 2887],
        'ZM' => ['Zambia', 2894],
        'ZW' => ['Zimbabwe', 2716],
    ];

    /** Shown first in country pickers. */
    public const COMMON = ['LK', 'GB', 'US', 'AE', 'IN', 'AU', 'CA', 'SG', 'MV', 'DE', 'FR', 'NL', 'IE', 'SA', 'QA'];

    /** Languages DataForSEO's Google data supports, by its language code. */
    public const LANGUAGES = [
        'en' => 'English', 'si' => 'Sinhala', 'ta' => 'Tamil', 'hi' => 'Hindi', 'ar' => 'Arabic', 'de' => 'German',
        'fr' => 'French', 'es' => 'Spanish', 'it' => 'Italian', 'nl' => 'Dutch', 'pt' => 'Portuguese', 'sv' => 'Swedish',
        'da' => 'Danish', 'no' => 'Norwegian', 'fi' => 'Finnish', 'pl' => 'Polish', 'cs' => 'Czech', 'ro' => 'Romanian',
        'el' => 'Greek', 'tr' => 'Turkish', 'ru' => 'Russian', 'uk' => 'Ukrainian', 'he' => 'Hebrew', 'ja' => 'Japanese',
        'ko' => 'Korean', 'zh_CN' => 'Chinese (Simplified)', 'zh_TW' => 'Chinese (Traditional)', 'th' => 'Thai',
        'vi' => 'Vietnamese', 'id' => 'Indonesian', 'ms' => 'Malay', 'bn' => 'Bengali', 'ur' => 'Urdu',
    ];

    /** The usual search language for a country, used when a market is added without one. */
    private const DEFAULT_LANGUAGE = [
        'DE' => 'de', 'AT' => 'de', 'CH' => 'de', 'FR' => 'fr', 'BE' => 'nl', 'NL' => 'nl', 'ES' => 'es', 'MX' => 'es',
        'AR' => 'es', 'CO' => 'es', 'CL' => 'es', 'PE' => 'es', 'IT' => 'it', 'PT' => 'pt', 'BR' => 'pt', 'SE' => 'sv',
        'DK' => 'da', 'NO' => 'no', 'FI' => 'fi', 'PL' => 'pl', 'CZ' => 'cs', 'RO' => 'ro', 'GR' => 'el', 'TR' => 'tr',
        'RU' => 'ru', 'UA' => 'uk', 'IL' => 'he', 'JP' => 'ja', 'KR' => 'ko', 'CN' => 'zh_CN', 'TW' => 'zh_TW',
        'TH' => 'th', 'VN' => 'vi', 'ID' => 'id', 'SA' => 'ar', 'EG' => 'ar', 'JO' => 'ar', 'KW' => 'ar',
    ];

    /** @return array<string,string> ISO code => country name, common markets first */
    public static function countries(): array
    {
        $all = array_map(fn ($c) => $c[0], self::LIST);

        return array_intersect_key($all, array_flip(self::COMMON)) + $all;
    }

    public static function exists(string $country): bool
    {
        return isset(self::LIST[strtoupper($country)]);
    }

    public static function name(string $country): string
    {
        return self::LIST[strtoupper($country)][0] ?? strtoupper($country);
    }

    public static function locationCode(string $country): ?int
    {
        return self::LIST[strtoupper($country)][1] ?? null;
    }

    public static function defaultLanguage(string $country): string
    {
        return self::DEFAULT_LANGUAGE[strtoupper($country)] ?? 'en';
    }

    public static function languageName(string $language): string
    {
        return self::LANGUAGES[$language] ?? $language;
    }

    /**
     * Clean a list of extra markets: known countries only, no duplicates, not the main one.
     *
     * @param  list<array{country?:string, language?:string}>  $markets
     * @return list<array{country:string, language:string}>
     */
    public static function clean(array $markets, string $mainCountry, int $max = 5): array
    {
        $out = [];
        foreach ($markets as $m) {
            $c = strtoupper(trim((string) ($m['country'] ?? '')));
            if (! self::exists($c) || $c === strtoupper($mainCountry) || isset($out[$c])) {
                continue;
            }
            $l = (string) ($m['language'] ?? '');
            $out[$c] = ['country' => $c, 'language' => isset(self::LANGUAGES[$l]) ? $l : self::defaultLanguage($c)];
        }

        return array_slice(array_values($out), 0, $max);
    }
}
