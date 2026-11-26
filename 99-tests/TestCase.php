<?php
/**
 * Basis-TestCase für alle Tests
 * Stellt gemeinsame Funktionalität bereit
 */

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use PDO;

abstract class TestCase extends BaseTestCase
{
    protected PDO $db;
    
    protected function setUp(): void
    {
        parent::setUp();
        $this->db = resetTestDb();
        \Registry::set('db', $this->db);
        \Registry::set('auth', new \Auth($this->db));
    }
    
    protected function tearDown(): void
    {
        \Registry::set('currentUser', null);
        // Der Mailversand setzt je Mail eine Zeitgrenze (EmailService); sie gälte
        // sonst für den ganzen restlichen Testlauf
        set_time_limit(0);
        parent::tearDown();
    }
    
    /**
     * Erstellt einen Admin-User
     */
    protected function createAdmin(): array
    {
        return createTestAdmin($this->db);
    }
    
    /**
     * Erstellt einen Mitarbeiter
     */
    protected function createMitarbeiter(string $name = 'Test Mitarbeiter'): array
    {
        return createTestMitarbeiter($this->db, $name);
    }
    
    /**
     * Erstellt einen Bereich
     */
    protected function createBereich(string $name = 'Test Bereich'): array
    {
        return createTestBereich($this->db, $name);
    }
    
    /**
     * Erstellt eine Schicht
     */
    protected function createSchicht(string $areaId, array $options = []): array
    {
        return createTestSchicht($this->db, $areaId, $options);
    }
    
    /**
     * Erstellt eine Dienstplan-Zuweisung
     */
    protected function createZuweisung(int $jahr, int $kw, string $employeeId, string $schichtId, string $datum): int
    {
        return createTestZuweisung($this->db, $jahr, $kw, $employeeId, $schichtId, $datum);
    }
    
    /**
     * Führt eine Controller-Aktion aus und liefert ihre Antwort, auch eine
     * Fehlerantwort (ApiError).
     */
    protected function antwort(callable $aktion): Support\ControllerAntwort
    {
        try {
            $antwort = $aktion();
        } catch (\ApiError $fehler) {
            $antwort = $fehler->response;
        }
        if (!$antwort instanceof \ApiResponse) {
            $this->fail('Controller hat keine Antwort zurückgegeben');
        }
        return Support\ControllerAntwort::aus($antwort);
    }

    /**
     * Setzt den angemeldeten Benutzer, wie es die AuthMiddleware tut.
     */
    protected function alsBenutzer(array $user): void
    {
        \Registry::set('currentUser', $user);
    }

    /**
     * Entfernt die von den Migrationen angelegten Standard-Feiertage, damit
     * Tagesberechnungen nur die im Test selbst angelegten Feiertage sehen.
     */
    protected function ohneFeiertage(): void
    {
        $this->db->exec('DELETE FROM public_holidays');
    }

    /** Sets a setting directly (without validation); null removes it, so the default applies */
    protected function setting(string $section, string $key, ?string $value): void
    {
        if ($value === null) {
            $this->db->prepare("DELETE FROM settings WHERE section = ? AND key = ?")->execute([$section, $key]);
            return;
        }
        $this->db->prepare("INSERT OR REPLACE INTO settings (section, key, value) VALUES (?, ?, ?)")
            ->execute([$section, $key, $value]);
    }

    /** Stored value of a setting, false if none is stored */
    protected function storedSetting(string $section, string $key): string|false
    {
        $stmt = $this->db->prepare("SELECT value FROM settings WHERE section = ? AND key = ?");
        $stmt->execute([$section, $key]);
        return $stmt->fetchColumn();
    }

    /**
     * Urlaubskonto aus den Abwesenheiten (ohne Archiv gelöschter Altdaten)
     *
     * @return array{requested: float, planned: float, taken: float}
     */
    protected function konto(string $maId, int $jahr, string $typ = 'vacation'): array
    {
        $v = (new \LeaveAllowanceService($this->db))->usage([$maId], $jahr)["$maId|$typ|$jahr"] ?? [];
        return [
            'requested' => round((float)($v['requested'] ?? 0), 2),
            'planned' => round((float)($v['planned'] ?? 0), 2),
            'taken' => round((float)($v['taken'] ?? 0), 2),
        ];
    }

    /**
     * Assertiert dass ein Array bestimmte Keys hat
     */
    protected function assertArrayHasKeys(array $keys, array $array): void
    {
        foreach ($keys as $key) {
            $this->assertArrayHasKey($key, $array, "Array sollte Key '$key' enthalten");
        }
    }
    
    /**
     * Assertiert dass ein Datum im korrekten Format ist
     */
    protected function assertValidDateFormat(string $date, string $format = 'Y-m-d'): void
    {
        $d = \DateTime::createFromFormat($format, $date);
        $this->assertNotFalse($d, "Datum '$date' sollte Format '$format' haben");
        $this->assertEquals($date, $d->format($format));
    }
}
