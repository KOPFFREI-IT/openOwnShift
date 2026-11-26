<?php
/**
 * Liste erlaubter IP-Adressen: Adressen, Netze (IPv4 und IPv6) und
 * Platzhalter; ungültige Einträge erlauben nichts.
 */

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IpListeTest extends TestCase
{
    public static function treffer(): array
    {
        return [
            'Adresse' => ['192.168.1.5', '192.168.1.5', true],
            'andere Adresse' => ['192.168.1.5', '192.168.1.6', false],
            'IPv4-Netz' => ['192.168.1.0/24', '192.168.1.77', true],
            'außerhalb des Netzes' => ['192.168.1.0/24', '192.168.2.1', false],
            'Präfix nicht auf Bytegrenze' => ['10.0.0.0/12', '10.15.255.255', true],
            'knapp außerhalb' => ['10.0.0.0/12', '10.16.0.0', false],
            'Präfix 0' => ['0.0.0.0/0', '203.0.113.5', true],
            'IPv6-Adresse' => ['2001:db8::5', '2001:0db8:0:0::5', true],
            'IPv6-Netz' => ['fd00::/8', 'fd12:3456::1', true],
            'IPv6 außerhalb' => ['fd00::/8', '2001:db8::5', false],
            'IPv6 gegen IPv4-Netz' => ['192.168.1.0/24', '2001:db8::5', false],
            'IPv4 gegen IPv6-Netz' => ['::/0', '192.168.1.5', false],
            'IPv4 über IPv6-Socket' => ['192.168.1.0/24', '::ffff:192.168.1.9', true],
            'Platzhalter' => ['192.168.1.*', '192.168.1.200', true],
            'Platzhalter am Ende deckt den Rest' => ['10.*', '10.1.2.3', true],
            'Platzhalter fremdes Netz' => ['10.*', '11.1.2.3', false],
            'Liste' => ['10.0.0.1, 192.168.1.0/24', '192.168.1.3', true],
            // Ungültige Einträge geben nichts frei
            'Maske fehlt' => ['10.0.0.0/', '203.0.113.5', false],
            'Maske zu lang' => ['10.0.0.0/40', '10.0.0.1', false],
            'IPv6-Maske zu lang' => ['fd00::/129', 'fd00::1', false],
            'Unsinn' => ['abc', '203.0.113.5', false],
            'ungültige Client-Adresse' => ['0.0.0.0/0', 'unbekannt', false],
        ];
    }

    #[DataProvider('treffer')]
    public function testEnthaelt(string $liste, string $ip, bool $erwartet): void
    {
        $this->assertSame($erwartet, \IpList::contains($liste, $ip));
    }

    public static function eintraege(): array
    {
        return [
            ['192.168.1.5, 192.168.1.0/24, 10.0.0.*, 10.*, fd00::/8, 2001:db8::1', null],
            ['', null],
            ['192.168.1.0/24, 10.0.0.0/', '10.0.0.0/'],
            ['10.0.0.0/40', '10.0.0.0/40'],
            ['fd00::/129', 'fd00::/129'],
            ['192.168.1.256', '192.168.1.256'],
            ['192.*.1', '192.*.1'],
            ['192.168.300.*', '192.168.300.*'],
            ['beliebig', 'beliebig'],
        ];
    }

    #[DataProvider('eintraege')]
    public function testUngueltigerEintrag(string $liste, ?string $erwartet): void
    {
        $this->assertSame($erwartet, \IpList::firstInvalidEntry($liste));
    }
}
