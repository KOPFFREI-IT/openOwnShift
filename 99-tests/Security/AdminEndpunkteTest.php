<?php
/**
 * Audit-Log und Datenbereinigung sind Admin-Funktionen: Jede öffentliche
 * Controller-Methode muss ohne Anmeldung 401 und für andere Rollen 403 liefern.
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class AdminEndpunkteTest extends TestCase
{
    /**
     * @return array<string, array{object}>
     */
    private function controller(): array
    {
        return [
            'AuditLog' => new class($this->db) extends \AuditLogController { use EingabeSetzen; },
            'DataCleanup' => new class($this->db) extends \DataCleanupController { use EingabeSetzen; },
        ];
    }

    /**
     * @return list<string>
     */
    private function endpunkte(object $controller): array
    {
        $klasse = (new \ReflectionObject($controller))->getParentClass();
        $methoden = [];
        foreach ($klasse->getMethods(\ReflectionMethod::IS_PUBLIC) as $methode) {
            if ($methode->getDeclaringClass()->getName() === $klasse->getName() && !$methode->isConstructor()) {
                $methoden[] = $methode->getName();
            }
        }
        return $methoden;
    }

    public function testOhneAnmeldungAntwortetJederEndpunktMit401(): void
    {
        foreach ($this->controller() as $name => $controller) {
            foreach ($this->endpunkte($controller) as $endpunkt) {
                $antwort = $this->antwort(fn() => $controller->$endpunkt([]));
                $this->assertSame(401, $antwort->status, "{$name}::{$endpunkt}");
            }
        }
    }

    public function testNurAdminsErhaltenZugriff(): void
    {
        foreach (['planner', 'leave_manager', 'area_manager', 'employee'] as $rolle) {
            $this->alsBenutzer(['id' => "u-{$rolle}", 'username' => $rolle, 'role' => $rolle, 'employee_id' => null]);
            foreach ($this->controller() as $name => $controller) {
                foreach ($this->endpunkte($controller) as $endpunkt) {
                    $antwort = $this->antwort(fn() => $controller->$endpunkt([]));
                    $this->assertSame(403, $antwort->status, "{$name}::{$endpunkt} als {$rolle}");
                }
            }
        }
    }
}
