<?php
/**
 * Prüft die Routentabelle in api/index.php: Anmeldepflicht, existierende
 * Controller-Methoden und dass keine Route von einer früheren verdeckt wird.
 */

declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\TestCase;

class RoutenTest extends TestCase
{
    /**
     * Routen ohne AuthMiddleware. Jede Ergänzung hier ist eine bewusste
     * Sicherheitsentscheidung.
     */
    private const OEFFENTLICH = [
        'POST /auth/login',
        'POST /auth/logout',
        'GET /auth/me',
        'POST /auth/forgot-password',
        'POST /auth/reset-password',
        'POST /auth/validate-reset-token',
        'GET /settings/branding',
        'GET /settings/password-requirements', // Hinweis auf der Seite "Passwort zurücksetzen"
        'GET /system/version',
        'GET /system/migrations',         // Anmeldeseite und Portal leiten bei ausstehendem Update weiter; Liste nur für Admins
        'GET /calendar/{token}',          // Kalender-Abo, eigenes Token im Pfad
        'GET /display/auth-info',         // Display: PIN-/Token-Anmeldung im Controller
        'POST /display/auth',
        'GET /display/data',
        'POST /team-link/view',          // Wochenplan-Link fürs Team, geheimes Token im Anfragekörper
    ];

    /** @var list<array{methode: string, pfad: string, controller: string, aktion: string, middleware: list<string>}> */
    private static array $routen;

    public static function setUpBeforeClass(): void
    {
        $quelle = file_get_contents(API_PATH . '/index.php');
        $anzahl = preg_match_all('/^\s*\$router->(get|post|put|delete)\(/m', $quelle);
        preg_match_all(
            "/^\s*\\\$router->(get|post|put|delete)\('([^']+)',\s*'(\w+)',\s*'(\w+)'(?:,\s*\[([^\]]*)\])?\);/m",
            $quelle,
            $treffer,
            PREG_SET_ORDER
        );
        self::assertSame($anzahl, count($treffer), 'Jede Routendefinition muss dem erwarteten Format folgen');

        self::$routen = array_map(fn(array $t) => [
            'methode' => strtoupper($t[1]),
            'pfad' => $t[2],
            'controller' => $t[3],
            'aktion' => $t[4],
            'middleware' => array_values(array_filter(array_map(
                fn(string $m) => trim($m, " '\""),
                explode(',', $t[5] ?? '')
            ))),
        ], $treffer);
    }

    public function testNurFreigegebeneRoutenSindOhneAnmeldung(): void
    {
        $ohneAnmeldung = [];
        foreach (self::$routen as $r) {
            if (!in_array('AuthMiddleware', $r['middleware'], true)) {
                $ohneAnmeldung[] = "{$r['methode']} {$r['pfad']}";
            }
        }

        $this->assertEqualsCanonicalizing(self::OEFFENTLICH, $ohneAnmeldung);
    }

    public function testControllerUndAktionenExistieren(): void
    {
        foreach (self::$routen as $r) {
            $this->assertTrue(
                class_exists($r['controller']) && method_exists($r['controller'], $r['aktion']),
                "{$r['methode']} {$r['pfad']} verweist auf {$r['controller']}::{$r['aktion']}, das es nicht gibt"
            );
        }
    }

    public function testKeineRouteWirdVonEinerFrueherenVerdeckt(): void
    {
        foreach (self::$routen as $i => $spaetere) {
            foreach (array_slice(self::$routen, 0, $i) as $fruehere) {
                if ($fruehere['methode'] !== $spaetere['methode']) {
                    continue;
                }
                $muster = '#^' . preg_replace('/\{[^}]+\}/', '[^/]+', trim($fruehere['pfad'], '/')) . '$#';
                $beispiel = preg_replace('/\{[^}]+\}/', 'x', trim($spaetere['pfad'], '/'));
                $this->assertDoesNotMatchRegularExpression(
                    $muster,
                    $beispiel,
                    "{$spaetere['methode']} {$spaetere['pfad']} wird nie erreicht, weil {$fruehere['pfad']} vorher passt"
                );
            }
        }
    }
}
