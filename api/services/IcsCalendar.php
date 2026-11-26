<?php
/**
 * Calendar file in iCalendar format (RFC 5545). The only place that writes
 * ICS text: texts are escaped and long lines folded here, callers pass plain
 * text only.
 */
class IcsCalendar {
    private const TIMEZONE = 'Europe/Berlin';

    /** @var list<string> */
    private array $events = [];

    /**
     * @param string $name calendar name (X-WR-CALNAME)
     * @param bool $feed deliver as a subscribed feed (refresh interval for calendar apps)
     */
    public function __construct(private string $name, private bool $feed = false) {
    }

    /**
     * Event with times (local time Europe/Berlin).
     */
    public function event(
        string $uid,
        DateTimeInterface $start,
        DateTimeInterface $end,
        string $title,
        string $description = '',
        string $location = '',
        ?string $reminder = null
    ): void {
        $lines = [
            'BEGIN:VEVENT',
            'UID:' . self::escape($uid),
            'DTSTAMP:' . gmdate('Ymd\THis\Z'),
            'DTSTART;TZID=' . self::TIMEZONE . ':' . $start->format('Ymd\THis'),
            'DTEND;TZID=' . self::TIMEZONE . ':' . $end->format('Ymd\THis'),
            'SUMMARY:' . self::escape($title),
        ];
        if ($description !== '') {
            $lines[] = 'DESCRIPTION:' . self::escape($description);
        }
        if ($location !== '') {
            $lines[] = 'LOCATION:' . self::escape($location);
        }
        $lines[] = 'STATUS:CONFIRMED';
        $lines[] = 'TRANSP:OPAQUE';
        if ($reminder !== null) {
            array_push($lines,
                'BEGIN:VALARM',
                'TRIGGER:-PT1H',
                'ACTION:DISPLAY',
                'DESCRIPTION:' . self::escape($reminder),
                'END:VALARM'
            );
        }
        $lines[] = 'END:VEVENT';
        $this->events[] = self::lines($lines);
    }

    /**
     * All-day entry from $from up to and including $to (Y-m-d); does not block time.
     */
    public function allDay(string $uid, string $from, string $to, string $title, string $description = ''): void {
        $end = (new DateTimeImmutable($to))->modify('+1 day');
        $lines = [
            'BEGIN:VEVENT',
            'UID:' . self::escape($uid),
            'DTSTAMP:' . gmdate('Ymd\THis\Z'),
            'DTSTART;VALUE=DATE:' . (new DateTimeImmutable($from))->format('Ymd'),
            'DTEND;VALUE=DATE:' . $end->format('Ymd'),
            'SUMMARY:' . self::escape($title),
        ];
        if ($description !== '') {
            $lines[] = 'DESCRIPTION:' . self::escape($description);
        }
        $lines[] = 'STATUS:CONFIRMED';
        $lines[] = 'TRANSP:TRANSPARENT';
        $lines[] = 'END:VEVENT';
        $this->events[] = self::lines($lines);
    }

    public function count(): int {
        return count($this->events);
    }

    public function text(): string {
        $header = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//OwnShift//Dienstplan//DE',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:' . self::escape($this->name),
            'X-WR-TIMEZONE:' . self::TIMEZONE,
        ];
        if ($this->feed) {
            $header[] = 'REFRESH-INTERVAL;VALUE=DURATION:PT15M';
            $header[] = 'X-PUBLISHED-TTL:PT15M';
        }
        return self::lines($header)
            . self::lines(self::TIMEZONE_BERLIN)
            . implode('', $this->events)
            . "END:VCALENDAR\r\n";
    }

    /**
     * Escapes plain text for a property value: backslash, semicolon and
     * comma are escaped, line breaks become \n.
     */
    public static function escape(string $value): string {
        $value = str_replace(['\\', ';', ','], ['\\\\', '\\;', '\\,'], $value);
        return str_replace(["\r\n", "\r", "\n"], '\\n', $value);
    }

    /**
     * Joins lines with CRLF and folds them to at most 75 bytes without
     * splitting UTF-8 characters.
     *
     * @param list<string> $lines
     */
    private static function lines(array $lines): string {
        $output = '';
        foreach ($lines as $line) {
            $limit = 75;
            while (strlen($line) > $limit) {
                $part = mb_strcut($line, 0, $limit, 'UTF-8');
                $output .= $part . "\r\n ";
                $line = substr($line, strlen($part));
                $limit = 74; // continuation lines start with a space
            }
            $output .= $line . "\r\n";
        }
        return $output;
    }

    private const TIMEZONE_BERLIN = [
        'BEGIN:VTIMEZONE',
        'TZID:Europe/Berlin',
        'BEGIN:DAYLIGHT',
        'TZOFFSETFROM:+0100',
        'TZOFFSETTO:+0200',
        'TZNAME:CEST',
        'DTSTART:19700329T020000',
        'RRULE:FREQ=YEARLY;BYDAY=-1SU;BYMONTH=3',
        'END:DAYLIGHT',
        'BEGIN:STANDARD',
        'TZOFFSETFROM:+0200',
        'TZOFFSETTO:+0100',
        'TZNAME:CET',
        'DTSTART:19701025T030000',
        'RRULE:FREQ=YEARLY;BYDAY=-1SU;BYMONTH=10',
        'END:STANDARD',
        'END:VTIMEZONE',
    ];
}
