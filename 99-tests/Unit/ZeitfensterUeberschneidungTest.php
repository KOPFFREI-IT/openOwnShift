<?php
/**
 * Verfügbarkeitsregeln mit Zeitfenstern über Mitternacht und Schichten, die
 * in den Folgetag reichen (Klasse Verfuegbarkeitsregeln: Pools und Prüfung von
 * Zuweisungen). Die Fälle in Support/verfuegbarkeitsregeln-faelle.json prüft
 * planung-pruefungen.spec.js ebenso gegen das Frontend.
 */

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ZeitfensterUeberschneidungTest extends TestCase
{
    private static function regel(array $felder): array
    {
        return $felder + ['active' => 1, 'strictness' => 'hard', 'only_available' => 0, 'start_time' => null, 'end_time' => null,
            'valid_from' => null, 'valid_until' => null, 'description' => null];
    }

    public static function faelle(): iterable
    {
        $gruppen = json_decode((string)file_get_contents(__DIR__ . '/../Support/verfuegbarkeitsregeln-faelle.json'), true);
        foreach ($gruppen as $gruppe) {
            foreach ($gruppe['faelle'] as [$datum, $von, $bis, $verstoesse, $beschreibung]) {
                yield "{$gruppe['name']}: $beschreibung" => [self::regel($gruppe['regel']), $datum, $von, $bis, $verstoesse];
            }
        }
    }

    #[DataProvider('faelle')]
    public function testRegel(array $regel, string $datum, string $von, string $bis, int $verstoesse): void
    {
        $this->assertCount($verstoesse, \AvailabilityRules::violations([$regel], $datum, $von, $bis)['hard']);
    }

    public function testWeicheRegelUndText(): void
    {
        $nurWerktags = self::regel(['kind' => 'weekday', 'weekdays' => '1,2,3,4,5', 'only_available' => 1, 'strictness' => 'soft']);
        $this->assertSame(['hard' => [], 'soft' => ['Verfügbarkeitsregel Montag, Dienstag, Mittwoch, Donnerstag, Freitag']],
            \AvailabilityRules::violations([$nurWerktags], '2026-10-10', '08:00', '16:00'));

        $abends = self::regel(['kind' => 'time_window', 'weekdays' => '6', 'start_time' => '18:00', 'end_time' => '23:00', 'description' => 'Studium']);
        $this->assertSame(['Verfügbarkeitsregel Samstag: 18:00 - 23:00 Uhr (Studium)'],
            \AvailabilityRules::violations([$abends], '2026-10-10', '16:00', '20:00')['hard']);
    }
}
