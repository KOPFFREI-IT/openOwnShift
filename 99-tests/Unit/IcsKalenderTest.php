<?php
/**
 * Format der Kalenderdateien: Escaping, Zeilenfaltung, ganztägige Einträge.
 */

declare(strict_types=1);

namespace Tests\Unit;

use DateTimeImmutable;
use IcsCalendar;
use PHPUnit\Framework\TestCase;

class IcsKalenderTest extends TestCase
{
    public function testSonderzeichenWerdenMaskiert(): void
    {
        $this->assertSame('a\\,b\\;c\\\\d\\ne\\nf', IcsCalendar::escape("a,b;c\\d\ne\r\nf"));
    }

    public function testZeilenumbruchImTitelErzeugtKeineNeueEigenschaft(): void
    {
        $kalender = new IcsCalendar('Test');
        $kalender->event(
            'uid-1',
            new DateTimeImmutable('2026-01-12 08:00'),
            new DateTimeImmutable('2026-01-12 16:00'),
            "Frühschicht\r\nATTENDEE:mailto:x@example.org"
        );

        $text = $kalender->text();

        $this->assertStringNotContainsString("\r\nATTENDEE", $text);
        $this->assertStringContainsString('SUMMARY:Frühschicht\\nATTENDEE:mailto:x@example.org', $this->entfalten($text));
    }

    public function testLangeZeilenWerdenOhneZerteilteUmlauteGefaltet(): void
    {
        $beschreibung = str_repeat('Größere Änderungen übernehmen, ', 10);
        $kalender = new IcsCalendar('Test');
        $kalender->event(
            'uid-1',
            new DateTimeImmutable('2026-01-12 08:00'),
            new DateTimeImmutable('2026-01-12 16:00'),
            'Schicht',
            $beschreibung
        );

        $text = $kalender->text();

        foreach (explode("\r\n", $text) as $zeile) {
            $this->assertLessThanOrEqual(75, strlen($zeile));
            $this->assertTrue(mb_check_encoding($zeile, 'UTF-8'), "Zeile zerteilt ein Zeichen: $zeile");
        }
        $this->assertStringContainsString('DESCRIPTION:' . IcsCalendar::escape($beschreibung), $this->entfalten($text));
    }

    public function testGanztaegigEndetAmFolgetagDesLetztenTags(): void
    {
        $kalender = new IcsCalendar('Test');
        $kalender->allDay('uid-1', '2026-12-30', '2027-01-02', 'Betriebsferien');

        $text = $kalender->text();

        $this->assertStringContainsString("DTSTART;VALUE=DATE:20261230\r\n", $text);
        $this->assertStringContainsString("DTEND;VALUE=DATE:20270103\r\n", $text);
        $this->assertStringContainsString("TRANSP:TRANSPARENT\r\n", $text);
    }

    public function testAboEnthaeltAktualisierungsintervall(): void
    {
        $this->assertStringContainsString('REFRESH-INTERVAL', (new IcsCalendar('Test', true))->text());
        $this->assertStringNotContainsString('REFRESH-INTERVAL', (new IcsCalendar('Test'))->text());
    }

    private function entfalten(string $text): string
    {
        return str_replace("\r\n ", '', $text);
    }
}
