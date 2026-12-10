<?php

declare(strict_types=1);

namespace BookingWidget;

/** Checks everything a visitor sends. */
final class Input
{
    private const BIDI_AND_INVISIBLE = '/[\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}]/u';

    /**
     * @param array<mixed> $body decoded JSON
     * @param array<string, mixed> $config
     * @return array{service: array<string, mixed>, start: string, name: string, phone: string, note: string, lang: string, requestId: string}
     */
    public static function booking(array $body, array $config): array
    {
        $string = static function (string $key) use ($body): string {
            $value = $body[$key] ?? '';
            if (!is_string($value)) {
                throw new ApiError(400, 'invalid_input', $key);
            }
            return $value;
        };
        // "website" is a hidden field that people never see. Only automated form fillers write in it.
        if ($string('website') !== '') {
            throw new ApiError(400, 'invalid_input');
        }
        if (($body['consent'] ?? null) !== true) {
            throw new ApiError(400, 'invalid_input', 'consent');
        }
        $service = self::service($string('service'), $config);

        $start = $string('start');
        if (!preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/D', $start)) {
            throw new ApiError(400, 'invalid_input', 'start');
        }
        $name = self::line($string('name'));
        // Letters, marks, spaces and a few name characters only. This also keeps links and markup out.
        if (!preg_match('/^(?=.*\p{L}.*\p{L})[\p{L}\p{M} .\'’\-]{2,60}$/uD', $name) || self::hasLink($name)) {
            throw new ApiError(400, 'invalid_input', 'name');
        }
        $phone = Phone::toE164($string('phone'), $config['phone_country']);
        if ($phone === null) {
            throw new ApiError(400, 'invalid_input', 'phone');
        }
        $note = self::line($string('note'));
        // The note ends up in the owner's calendar, which turns addresses into links. Refuse them.
        $isTooLong = preg_match('/^.{0,300}$/uD', $note) !== 1;
        if ($isTooLong || preg_match('/[<>]/', $note) || self::hasLink($note)) {
            throw new ApiError(400, 'invalid_input', 'note');
        }
        $lang = $string('lang');
        if (!in_array($lang, ['ar', 'en'], true)) {
            throw new ApiError(400, 'invalid_input', 'lang');
        }
        $requestId = $string('requestId');
        if (!preg_match('/^[A-Za-z0-9-]{16,64}$/D', $requestId)) {
            throw new ApiError(400, 'invalid_input', 'requestId');
        }
        return compact('service', 'start', 'name', 'phone', 'note', 'lang', 'requestId');
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function service(string $id, array $config): array
    {
        foreach ($config['services'] as $service) {
            if ($service['id'] === $id) {
                return $service;
            }
        }
        throw new ApiError(400, 'invalid_input', 'service');
    }

    /**
     * True for anything a calendar or phone might turn into a link. It is strict on purpose: any
     * word.word is refused whatever the ending, because a list of endings is never complete.
     */
    private static function hasLink(string $text): bool
    {
        // Look past what hides an address: other full stop characters, marks and invisible characters.
        $plain = preg_replace('/[\p{M}\p{Cf}]/u', '', Phone::toLatinDigits($text)) ?? '';
        $plain = str_replace(['。', '．', '｡', '․', '﹒'], '.', $plain);
        return preg_match('~
              ://
            | www\.
            | [\p{L}\p{N}_-] \. (?: \p{L}{2} | xn-- )                  # name.ending, in any script
            | (?<!\d) \d{1,3} (?: \. \d{1,3} ){3} (?!\d)                # IPv4 address
            | (?: [0-9a-f]{0,4} : ){3} | ::[0-9a-f]                     # IPv6 address
            | (?<![a-z]) (?: javascript | vbscript | data | file | mailto | tel | sms | intent | market | whatsapp | tg | https? | ftp ) \s* : (?=\S)
        ~xiu', $plain) === 1;
    }

    /** One clean line: no control or direction-override characters, single spaces. */
    private static function line(string $value): string
    {
        $value = preg_replace(self::BIDI_AND_INVISIBLE, '', $value) ?? '';
        $value = preg_replace('/[\p{Cc}\s]+/u', ' ', $value) ?? '';
        return trim($value);
    }
}
