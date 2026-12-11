<?php

// Mobile numbers for Jordan, the Levant and the Gulf.
// Copied from arabic-kit (https://github.com/malik7mb7/arabic-kit, MIT, same author): php/src/Phone.php,
// reduced to what this project needs. Fix pattern bugs there first, then copy again.

declare(strict_types=1);

namespace BookingWidget;

final class Phone
{
    private const COUNTRIES = [
        'JO' => ['code' => '962', 'trunk' => true, 'mobile' => '/^7[789]\d{7}$/D'],
        'PS' => ['code' => '970', 'trunk' => true, 'mobile' => '/^5[69]\d{7}$/D'],
        'SY' => ['code' => '963', 'trunk' => true, 'mobile' => '/^9[3-9]\d{7}$/D'],
        'LB' => ['code' => '961', 'trunk' => true, 'mobile' => '/^(?:3\d{6}|(?:7[01689]|81)\d{6})$/D'],
        'SA' => ['code' => '966', 'trunk' => true, 'mobile' => '/^5\d{8}$/D'],
        'AE' => ['code' => '971', 'trunk' => true, 'mobile' => '/^5[024568]\d{7}$/D'],
        'KW' => ['code' => '965', 'trunk' => false, 'mobile' => '/^(?:41|[569]\d)\d{6}$/D'],
        'QA' => ['code' => '974', 'trunk' => false, 'mobile' => '/^[3567]\d{7}$/D'],
        'BH' => ['code' => '973', 'trunk' => false, 'mobile' => '/^(?:3\d|66)\d{6}$/D'],
        'OM' => ['code' => '968', 'trunk' => false, 'mobile' => '/^[79]\d{7}$/D'],
    ];

    /** @return list<string> */
    public static function countries(): array
    {
        return array_keys(self::COUNTRIES);
    }

    /** Arabic-Indic and Persian digits to 0-9 (from arabic-kit php/src/Text.php). */
    public static function toLatinDigits(string $text): string
    {
        $digits = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
        $arabic = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
        $persian = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        return str_replace($persian, $digits, str_replace($arabic, $digits, $text));
    }

    /**
     * Read a mobile number in any common form. $fallback is the country used for numbers
     * written without a country code. Returns E.164 (+962790000123) or null.
     */
    public static function toE164(string $input, string $fallback): ?string
    {
        $s = preg_replace('/[\s\-().\x{00A0}\x{200E}\x{200F}\x{202A}-\x{202E}]/u', '', self::toLatinDigits($input));
        if ($s === null) {
            return null;
        }
        $international = false;
        if (str_starts_with($s, '+')) {
            $s = substr($s, 1);
            $international = true;
        } elseif (str_starts_with($s, '00')) {
            $s = substr($s, 2);
            $international = true;
        }
        if (!preg_match('/^\d+$/D', $s)) {
            return null;
        }
        $nsn = $s;
        if ($international) {
            $country = null;
            foreach (self::COUNTRIES as $c => $info) {
                if (str_starts_with($s, $info['code'])) {
                    $country = $c;
                    break;
                }
            }
            if ($country === null) {
                return null;
            }
            $nsn = substr($s, 3);
        } else {
            $country = $fallback;
            if (!isset(self::COUNTRIES[$country])) {
                return null;
            }
            // Numbers are often written without + but with the country code: 962790000123.
            $code = self::COUNTRIES[$country]['code'];
            if (str_starts_with($nsn, $code) && !preg_match(self::COUNTRIES[$country]['mobile'], preg_replace('/^0/', '', $nsn))) {
                $nsn = substr($nsn, strlen($code));
            }
        }
        if (self::COUNTRIES[$country]['trunk'] && str_starts_with($nsn, '0')) {
            $nsn = substr($nsn, 1);
        }
        if (!preg_match(self::COUNTRIES[$country]['mobile'], $nsn)) {
            return null;
        }
        return '+' . self::COUNTRIES[$country]['code'] . $nsn;
    }
}
