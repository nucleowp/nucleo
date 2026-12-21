<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Nucleo\Bindings\BindSlot;
use Nucleo\Blocks\DynamicRenderer;
use Nucleo\Blocks\IconSlot;
use Nucleo\Blocks\Node;
use Nucleo\Blocks\NodeValidator;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;
use Nucleo\Expr\Day;
use Nucleo\Messages\BlockMessages;
use Nucleo\Schema\ValidationError;

final class CalendarRenderer implements Renderer, DynamicRenderer, NodeValidator
{
    private const SERVICES = ['google', 'outlook', 'ics'];

    /** Campi del contenuto che descrivono l'evento o le etichette dei link. */
    private const FIELDS = ['title', 'start', 'end', 'location', 'description', 'url', 'googleLabel', 'outlookLabel', 'icsLabel'];

    public function render(Node $node, RenderContext $ctx): string
    {
        $class = trim($ctx->classes($node));
        $services = $this->services($node);
        $link = IconSlot::resolve('nc/calendar', $node->settings, 'link');
        $icon = self::text($link['name']);
        $iconEnd = $link['position'] === 'end';
        $content = [];
        $binds = [];
        $messages = BlockMessages::forNode($node);
        foreach (self::FIELDS as $key) {
            $value = self::text($node->content[$key] ?? null);
            $spec = $node->bind['content.' . $key] ?? null;
            // Un dato collegato che si legge solo nella richiesta (layout, schede) arriva come segnaposto: la data
            // si interpreta al rendering, non qui.
            if (is_array($spec) && preg_match('/__NCB\d+__/', $value) === 1) {
                $binds[$key] = $spec;
                $value = '';
            }
            $content[$key] = $value;
        }

        if ($binds !== []) {
            return $ctx->slot('nc/calendar', [
                'class' => $class,
                'services' => $services,
                'content' => $content,
                'binds' => $binds,
                'icon' => $icon,
                'iconEnd' => $iconEnd,
                'messages' => $messages,
            ], '');
        }

        return $this->build($class, $services, $content, $icon, $iconEnd, $messages);
    }

    /**
     * Un format su start o end collegati deve dare una data che il blocco sa leggere: con un formato discorsivo
     * («25 dicembre 2026») il blocco non stampa nulla. Si prova il formato su una data d'esempio.
     */
    public function validateNode(array $node, string $path): array
    {
        $errors = [];
        foreach (['start', 'end'] as $key) {
            $format = $node['bind']["content.$key"]['format'] ?? null;
            if (!is_string($format)) {
                continue;
            }
            $sample = wp_date($format, (new DateTimeImmutable('2026-12-25 15:00', wp_timezone()))->getTimestamp());
            if (self::parseDate(is_string($sample) ? $sample : '', wp_timezone()) !== null) {
                continue;
            }
            $errors[] = new ValidationError(
                "$path/bind/content.$key/format",
                sprintf(/* translators: %s: date format */ __('nc/calendar cannot read the dates this format produces: %s', 'nucleo'), $format),
                $format,
                ['Y-m-d', 'Y-m-d H:i'],
                __('remove format: a date field of the model is read as it is saved', 'nucleo'),
                'calendar_date_format',
            );
        }

        return $errors;
    }

    public function renderSlot(array $data): string
    {
        $content = is_array($data['content'] ?? null) ? $data['content'] : [];
        foreach (is_array($data['binds'] ?? null) ? $data['binds'] : [] as $key => $spec) {
            if (!is_string($key) || !is_array($spec)) {
                continue;
            }
            $value = in_array($key, ['start', 'end'], true) ? self::dateText(BindSlot::value($spec)) : BindSlot::resolve($spec) ?? '';
            $content[$key] = $value !== '' ? $value : (is_string($spec['fallback'] ?? null) ? $spec['fallback'] : '');
        }
        $services = array_values(array_filter(
            is_array($data['services'] ?? null) ? $data['services'] : [],
            static fn (mixed $s): bool => is_string($s) && in_array($s, self::SERVICES, true),
        ));

        return $this->build(
            is_string($data['class'] ?? null) ? $data['class'] : '',
            $services,
            $content,
            is_string($data['icon'] ?? null) ? $data['icon'] : '',
            ($data['iconEnd'] ?? false) === true,
            is_array($data['messages'] ?? null) ? $data['messages'] : [],
        );
    }

    /**
     * I messages (google, outlook, icsLabel) danno i testi dei link quando il contenuto non ha un'etichetta.
     *
     * @param list<string> $services
     * @param array<mixed> $content
     * @param array<string,mixed> $messages
     */
    private function build(string $class, array $services, array $content, string $icon, bool $iconEnd, array $messages): string
    {
        $tz = wp_timezone();
        $title = self::text($content['title'] ?? null);
        $start = self::parseDate(self::text($content['start'] ?? null), $tz);
        if ($title === '' || $start === null) {
            return '';
        }

        [$startAt, $allDay] = $start;
        $parsedEnd = self::parseDate(self::text($content['end'] ?? null), $tz);
        $endAt = $parsedEnd === null ? null : $parsedEnd[0];
        if ($endAt === null || $endAt <= $startAt) {
            $endAt = $allDay ? $startAt->modify('+1 day') : $startAt->modify('+1 hour');
        }

        $location = self::text($content['location'] ?? null);
        $description = self::text($content['description'] ?? null);
        $url = self::text($content['url'] ?? null);
        $details = implode("\n", array_filter([$description, $url], static fn (string $v): bool => $v !== ''));
        $iconHtml = self::iconSpan($icon);

        $links = '';
        foreach ($services as $service) {
            $links .= match ($service) {
                'google' => $this->webLink('google', self::serviceLabel($content, $messages, 'googleLabel', 'google', __('Google Calendar', 'nucleo')), $this->googleUrl($title, $details, $location, $startAt, $endAt, $allDay), $iconHtml, $iconEnd),
                'outlook' => $this->webLink('outlook', self::serviceLabel($content, $messages, 'outlookLabel', 'outlook', __('Outlook', 'nucleo')), $this->outlookUrl($title, $details, $location, $startAt, $endAt, $allDay), $iconHtml, $iconEnd),
                default => $this->icsLink($title, self::serviceLabel($content, $messages, 'icsLabel', 'ics', __('Apple Calendar (.ics)', 'nucleo')), self::ics($title, $details, $location, $startAt, $endAt, $allDay), $iconHtml, $iconEnd),
            };
        }

        return '<div class="' . esc_attr($class) . '">' . $links . '</div>';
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

    private function webLink(string $service, string $label, string $href, string $icon, bool $iconEnd): string
    {
        return '<a class="nc-calendar__link nc-calendar__link--' . $service . '" href="' . esc_url($href) . '" target="_blank" rel="noopener">' . self::linkText($label, $icon, $iconEnd) . '</a>';
    }

    private function icsLink(string $title, string $label, string $ics, string $icon, bool $iconEnd): string
    {
        $href = 'data:text/calendar;charset=utf-8,' . rawurlencode($ics);
        $name = sanitize_title($title);
        $file = ($name !== '' ? $name : 'event') . '.ics';

        return '<a class="nc-calendar__link nc-calendar__link--ics" href="' . esc_attr($href) . '" download="' . esc_attr($file) . '">' . self::linkText($label, $icon, $iconEnd) . '</a>';
    }

    /** Span decorativo con lo svg dell'icona; vuoto se il nome non è un'icona nota. */
    private static function iconSpan(string $name): string
    {
        return IconSlot::span($name, 'nc-calendar__icon');
    }

    /** Testo del link con l'icona prima o dopo; senza icona resta il solo testo. */
    private static function linkText(string $label, string $icon, bool $iconEnd): string
    {
        return $iconEnd ? esc_html($label) . $icon : $icon . esc_html($label);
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

    /**
     * Data collegata come testo che parseDate legge: un campo date (Day) dà Y-m-d, cioè un giorno intero;
     * un campo datetime dà data, ora e fuso del sito. Il testo resta com'è.
     */
    private static function dateText(mixed $value): string
    {
        if ($value instanceof Day) {
            return $value->setTimezone(wp_timezone())->format('Y-m-d');
        }
        if ($value instanceof DateTimeImmutable) {
            return $value->setTimezone(wp_timezone())->format('Y-m-d\\TH:i:sP');
        }

        return is_string($value) ? $value : '';
    }

    private static function utc(DateTimeImmutable $at, string $format): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format($format);
    }

    /**
     * Testo di un servizio: content.messages.<chiave> vince sull'etichetta in content (alias), che vince sul sito.
     * L'alias resta letto da content come prima, così un'etichetta legata a un campo si risolve alla resa.
     * @param array<string,mixed> $content
     * @param array<string,mixed> $messages
     */
    private static function serviceLabel(array $content, array $messages, string $alias, string $key, string $default): string
    {
        $own = is_array($content['messages'] ?? null) ? self::text($content['messages'][$key] ?? null) : '';
        if ($own !== '') {
            return self::text(BlockMessages::pick($messages, $key) ?? $own);
        }

        return self::label($content, $alias, BlockMessages::pick($messages, $key) ?? $default);
    }

    /** @param array<mixed> $content */
    private static function label(array $content, string $key, string $default): string
    {
        $value = self::text($content[$key] ?? null);

        return $value !== '' ? $value : $default;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
