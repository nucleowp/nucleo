<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Nucleo\Blocks\Node;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;

final class CalendarRenderer implements Renderer
{
    private const SERVICES = ['google', 'outlook', 'ics'];

    public function render(Node $node, RenderContext $ctx): string
    {
        $tz = wp_timezone();
        $title = self::text($node->content['title'] ?? null);
        $start = self::parseDate(self::text($node->content['start'] ?? null), $tz);
        if ($title === '' || $start === null) {
            return '';
        }

        [$startAt, $allDay] = $start;
        $parsedEnd = self::parseDate(self::text($node->content['end'] ?? null), $tz);
        $endAt = $parsedEnd === null ? null : $parsedEnd[0];
        if ($endAt === null || $endAt <= $startAt) {
            $endAt = $allDay ? $startAt->modify('+1 day') : $startAt->modify('+1 hour');
        }

        $location = self::text($node->content['location'] ?? null);
        $description = self::text($node->content['description'] ?? null);
        $url = self::text($node->content['url'] ?? null);
        $details = implode("\n", array_filter([$description, $url], static fn (string $v): bool => $v !== ''));

        $links = '';
        foreach ($this->services($node) as $service) {
            $links .= match ($service) {
                'google' => $this->webLink('google', self::label($node, 'googleLabel', __('Google Calendar', 'nucleo')), $this->googleUrl($title, $details, $location, $startAt, $endAt, $allDay)),
                'outlook' => $this->webLink('outlook', self::label($node, 'outlookLabel', __('Outlook', 'nucleo')), $this->outlookUrl($title, $details, $location, $startAt, $endAt, $allDay)),
                default => $this->icsLink($title, self::label($node, 'icsLabel', __('Apple Calendar (.ics)', 'nucleo')), self::ics($title, $details, $location, $startAt, $endAt, $allDay)),
            };
        }

        return '<div class="' . esc_attr(trim($ctx->classes($node))) . '">' . $links . '</div>';
    }

    /** @return list<string> servizi nell'ordine delle impostazioni, senza duplicati e senza valori ignoti */
    private function services(Node $node): array
    {
        $raw = $node->settings['services'] ?? ['google', 'ics'];
        $services = [];
        foreach (is_array($raw) ? $raw : [] as $service) {
            if (is_string($service) && in_array($service, self::SERVICES, true) && !in_array($service, $services, true)) {
                $services[] = $service;
            }
        }

        return $services;
    }

    private function webLink(string $service, string $label, string $href): string
    {
        return '<a class="nc-calendar__link nc-calendar__link--' . $service . '" href="' . esc_url($href) . '" target="_blank" rel="noopener">' . esc_html($label) . '</a>';
    }

    private function icsLink(string $title, string $label, string $ics): string
    {
        $href = 'data:text/calendar;charset=utf-8,' . rawurlencode($ics);
        $name = sanitize_title($title);
        $file = ($name !== '' ? $name : 'event') . '.ics';

        return '<a class="nc-calendar__link nc-calendar__link--ics" href="' . esc_attr($href) . '" download="' . esc_attr($file) . '">' . esc_html($label) . '</a>';
    }

    private function googleUrl(string $title, string $details, string $location, DateTimeImmutable $start, DateTimeImmutable $end, bool $allDay): string
    {
        $dates = $allDay
            ? $start->format('Ymd') . '/' . $end->format('Ymd')
            : self::utc($start, 'Ymd\THis\Z') . '/' . self::utc($end, 'Ymd\THis\Z');

        return 'https://calendar.google.com/calendar/render?action=TEMPLATE'
            . '&text=' . rawurlencode($title)
            . '&dates=' . $dates
            . '&details=' . rawurlencode($details)
            . '&location=' . rawurlencode($location);
    }

    private function outlookUrl(string $title, string $details, string $location, DateTimeImmutable $start, DateTimeImmutable $end, bool $allDay): string
    {
        $startParam = $allDay ? $start->format('Y-m-d') : self::utc($start, 'Y-m-d\TH:i:s\Z');
        $endParam = $allDay ? $end->format('Y-m-d') : self::utc($end, 'Y-m-d\TH:i:s\Z');

        return 'https://outlook.live.com/calendar/0/deeplink/compose?path=' . rawurlencode('/calendar/action/compose')
            . '&rru=addevent'
            . '&subject=' . rawurlencode($title)
            . '&startdt=' . $startParam
            . '&enddt=' . $endParam
            . ($allDay ? '&allday=true' : '')
            . '&body=' . rawurlencode($details)
            . '&location=' . rawurlencode($location);
    }

    private static function ics(string $title, string $details, string $location, DateTimeImmutable $start, DateTimeImmutable $end, bool $allDay): string
    {
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        $host = is_string($host) && $host !== '' ? $host : 'localhost';

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Nucleo//Add to calendar//EN',
            'BEGIN:VEVENT',
            'UID:' . md5($title . '|' . $start->format('U')) . '@' . $host,
            'DTSTAMP:' . gmdate('Ymd\THis\Z'),
            $allDay
                ? 'DTSTART;VALUE=DATE:' . $start->format('Ymd')
                : 'DTSTART:' . self::utc($start, 'Ymd\THis\Z'),
            $allDay
                ? 'DTEND;VALUE=DATE:' . $end->format('Ymd')
                : 'DTEND:' . self::utc($end, 'Ymd\THis\Z'),
            'SUMMARY:' . self::icsText($title),
        ];
        if ($location !== '') {
            $lines[] = 'LOCATION:' . self::icsText($location);
        }
        if ($details !== '') {
            $lines[] = 'DESCRIPTION:' . self::icsText($details);
        }
        $lines[] = 'END:VEVENT';
        $lines[] = 'END:VCALENDAR';

        $folded = array_map(self::fold(...), $lines);

        return implode("\r\n", $folded) . "\r\n";
    }

    /** Escapa il testo ICS: barra rovesciata, punto e virgola, virgola e a capo. */
    private static function icsText(string $value): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $value);
    }

    /** Ripiega una riga a 75 ottetti; non spezza i caratteri UTF-8. */
    private static function fold(string $line): string
    {
        $out = [];
        $first = true;
        while ($line !== '') {
            $prefix = $first ? '' : ' ';
            $limit = $first ? 75 : 74;
            if (strlen($line) <= $limit) {
                $out[] = $prefix . $line;
                break;
            }
            $cut = $limit;
            while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
                $cut--;
            }
            $out[] = $prefix . substr($line, 0, $cut);
            $line = substr($line, $cut);
            $first = false;
        }

        return implode("\r\n", $out);
    }

    /**
     * Accetta Y-m-d (tutto il giorno), Y-m-d H:i o Y-m-d\TH:i con secondi e offset opzionali, timestamp unix.
     * Senza offset vale il fuso del sito.
     *
     * @return array{0:DateTimeImmutable,1:bool}|null istante e tutto il giorno
     */
    private static function parseDate(string $value, DateTimeZone $tz): ?array
    {
        if ($value === '') {
            return null;
        }

        try {
            if (preg_match('/^-?\d+$/', $value) === 1) {
                return [new DateTimeImmutable('@' . $value), false];
            }

            $pattern = '/^(\d{4})-(\d{2})-(\d{2})(?:[T ](?:2[0-3]|[01]\d):[0-5]\d(?::[0-5]\d)?(?:Z|[+-](?:2[0-3]|[01]\d):?[0-5]\d)?)?$/i';
            if (preg_match($pattern, $value, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return null;
            }

            return [new DateTimeImmutable($value, $tz), strlen($value) === 10];
        } catch (Exception) {
            return null;
        }
    }

    private static function utc(DateTimeImmutable $at, string $format): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format($format);
    }

    private static function label(Node $node, string $key, string $default): string
    {
        $value = self::text($node->content[$key] ?? null);

        return $value !== '' ? $value : $default;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
