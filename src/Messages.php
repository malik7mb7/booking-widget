<?php

declare(strict_types=1);

namespace BookingWidget;

/** Text written into the calendar event and into WhatsApp links. */
final class Messages
{
    private const AR_DAYS = ['الأحد', 'الإثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
    private const AR_MONTHS_STANDARD = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];
    private const AR_MONTHS = ['كانون الثاني', 'شباط', 'آذار', 'نيسان', 'أيار', 'حزيران', 'تموز', 'آب', 'أيلول', 'تشرين الأول', 'تشرين الثاني', 'كانون الأول'];

    private const REMINDER = [
        'ar' => 'مرحباً {name}، نذكّركم بموعدكم لدى {business} يوم {date} الساعة {time} ({service}). إذا رغبتم في تغيير الموعد، يرجى الرد على هذه الرسالة.',
        'en' => 'Hello {name}, this is a reminder of your appointment with {business} on {date} at {time} ({service}). To change it, please reply to this message.',
    ];

    private const CONFIRM = [
        'ar' => 'مرحباً، حجزت موعداً: {service} يوم {date} الساعة {time} باسم {name}.',
        'en' => 'Hello, I booked an appointment: {service} on {date} at {time}, under the name {name}.',
    ];

    private const LABELS = [
        'ar' => ['title' => 'حجز عبر الموقع', 'service' => 'الخدمة', 'name' => 'الاسم', 'phone' => 'الهاتف', 'note' => 'ملاحظة', 'reminder' => 'لإرسال تذكير عبر واتساب، افتح الرابط ثم اضغط إرسال:'],
        'en' => ['title' => 'Booked on the website', 'service' => 'Service', 'name' => 'Name', 'phone' => 'Phone', 'note' => 'Note', 'reminder' => 'To send a WhatsApp reminder, open this link and press send:'],
    ];

    /** $months: 'levant' (كانون الثاني، شباط) or 'standard' (يناير، فبراير), from the arabic_months setting. */
    public static function date(\DateTimeImmutable $time, string $lang, string $months = 'levant'): string
    {
        if ($lang === 'en') {
            return $time->format('l j F Y');
        }
        $names = $months === 'standard' ? self::AR_MONTHS_STANDARD : self::AR_MONTHS;
        return self::AR_DAYS[(int) $time->format('w')] . ' ' . $time->format('j') . ' '
            . $names[(int) $time->format('n') - 1] . ' ' . $time->format('Y');
    }

    public static function whatsappLink(string $e164, string $text): string
    {
        return 'https://wa.me/' . ltrim($e164, '+') . '?text=' . rawurlencode($text);
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $booking
     */
    private static function fill(string $template, array $config, array $booking, \DateTimeImmutable $start, string $lang): string
    {
        return strtr($template, [
            '{name}' => $booking['name'],
            '{business}' => $config['business']['name'][$lang],
            '{service}' => $booking['service']['name'][$lang],
            '{date}' => self::date($start, $lang, $config['arabic_months'] ?? 'levant'),
            '{time}' => $start->format('H:i'),
        ]);
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $booking
     * @return array{summary: string, description: string}
     */
    public static function event(array $config, array $booking, \DateTimeImmutable $start): array
    {
        $owner = $config['owner_language'];
        $labels = self::LABELS[$owner];
        $service = $booking['service']['name'][$owner];
        $template = $config['reminder_message'][$booking['lang']] ?? self::REMINDER[$booking['lang']];
        $reminder = self::fill($template, $config, $booking, $start, $booking['lang']);
        $lines = [
            $labels['title'],
            $labels['service'] . ': ' . $service,
            $labels['name'] . ': ' . $booking['name'],
            $labels['phone'] . ': ' . $booking['phone'],
        ];
        if ($booking['note'] !== '') {
            $lines[] = $labels['note'] . ': ' . $booking['note'];
        }
        $lines[] = '';
        $lines[] = $labels['reminder'];
        $lines[] = self::whatsappLink($booking['phone'], $reminder);
        return ['summary' => $service . ' - ' . $booking['name'], 'description' => implode("\n", $lines)];
    }

    /**
     * The link the visitor may use to message the business after booking.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $booking
     */
    public static function confirmationLink(array $config, array $booking, \DateTimeImmutable $start): ?string
    {
        if ($config['business']['whatsapp'] === '') {
            return null;
        }
        $text = self::fill(self::CONFIRM[$booking['lang']], $config, $booking, $start, $booking['lang']);
        return self::whatsappLink($config['business']['whatsapp'], $text);
    }
}
