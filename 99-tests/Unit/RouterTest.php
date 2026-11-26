<?php
/**
 * Routing: Zuordnung von Methode und Pfad, Parameter, Reihenfolge der Routen,
 * Middleware vor dem Controller (api/core/Router.php).
 */

declare(strict_types=1);

namespace Tests\Unit;

use Tests\TestCase;

class RouterTestController
{
    /** @var list<string> */
    public static array $aufrufe = [];

    public function liste($params = []): \ApiResponse
    {
        self::$aufrufe[] = 'liste';
        return \ApiResponse::json('liste');
    }

    public function variante($params = []): \ApiResponse
    {
        self::$aufrufe[] = 'variante';
        return \ApiResponse::json('variante');
    }

    public function einzeln($params = []): \ApiResponse
    {
        self::$aufrufe[] = 'einzeln';
        if (($params['id'] ?? null) === 'verboten') {
            throw new \ApiError(\ApiResponse::json(['error' => 'verboten'], 403));
        }
        return \ApiResponse::json($params);
    }
}

class RouterTestMiddleware
{
    public function handle(): void
    {
        RouterTestController::$aufrufe[] = 'middleware';
    }
}

class RouterTest extends TestCase
{
    private \Router $router;

    protected function setUp(): void
    {
        parent::setUp();
        RouterTestController::$aufrufe = [];
        $this->router = new \Router();
        $this->router->get('/schichten', RouterTestController::class, 'liste');
        $this->router->get('/schichten/variante', RouterTestController::class, 'variante');
        $this->router->get('/schichten/{id}', RouterTestController::class, 'einzeln', [RouterTestMiddleware::class]);
        $this->router->get('/year/{year}/week/{week}', RouterTestController::class, 'einzeln');
    }

    public function testExakterPfad(): void
    {
        $this->assertSame('liste', $this->router->dispatch('GET', '/schichten')->body);
    }

    public function testFesteRouteVorParameterRoute(): void
    {
        $this->assertSame('variante', $this->router->dispatch('GET', '/schichten/variante')->body);
    }

    public function testParameterWerdenAusDemPfadGelesen(): void
    {
        $this->assertSame(['id' => '42'], $this->router->dispatch('GET', '/schichten/42')->body);
        $this->assertSame(['year' => '2026', 'week' => '7'], $this->router->dispatch('GET', '/year/2026/week/7')->body);
    }

    public function testParameterUmfasstKeinenSchraegstrich(): void
    {
        $antwort = $this->router->dispatch('GET', '/schichten/42/extra');
        $this->assertSame(404, $antwort->status);
        $this->assertSame(['error' => ['code' => 'not_found', 'message' => 'Endpunkt nicht gefunden']], $antwort->body);
    }

    public function testFalscheMethodeFindetKeineRoute(): void
    {
        $this->assertSame(404, $this->router->dispatch('POST', '/schichten')->status);
        $this->assertSame([], RouterTestController::$aufrufe);
    }

    public function testMiddlewareLaeuftVorDemController(): void
    {
        $this->router->dispatch('GET', '/schichten/42');

        $this->assertSame(['middleware', 'einzeln'], RouterTestController::$aufrufe);
    }

    public function testFehlerantwortDerAktionWirdZurueckgegeben(): void
    {
        $antwort = $this->router->dispatch('GET', '/schichten/verboten');

        $this->assertSame(403, $antwort->status);
        $this->assertSame(['error' => 'verboten'], $antwort->body);
    }
}
