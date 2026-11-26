<?php
/**
 * Typprüfung der Eingaben (api/core/Input.php): fehlende Felder ergeben den
 * Standardwert, falsche Typen 400 mit dem Feldnamen statt eines PHP-Fehlers.
 */

declare(strict_types=1);

namespace Tests\Unit;

use Tests\TestCase;

class InputTest extends TestCase
{
    private function fehler(callable $aufruf): array
    {
        try {
            $aufruf();
        } catch (\ApiError $e) {
            return [$e->response->status, $e->response->body['error']['code'], $e->response->body['error']['field'] ?? null];
        }
        $this->fail('Kein Fehler');
    }

    public function testTextAusSkalarenWerten(): void
    {
        $e = new \Input(['name' => 'Anna', 'zahl' => 5, 'an' => true, 'leer' => null]);
        $this->assertSame('Anna', $e->string('name'));
        $this->assertSame('5', $e->string('zahl'));
        $this->assertSame('1', $e->string('an'));
        $this->assertSame('', $e->string('leer'));
        $this->assertSame('x', $e->string('fehlt', 'x'));
        $this->assertNull($e->stringOrNull('fehlt'));
    }

    public function testListeStattTextIst400(): void
    {
        $e = new \Input(['name' => ['a'], 'obj' => ['a' => 1]]);
        $this->assertSame([400, 'invalid_input', 'name'], $this->fehler(fn() => $e->string('name')));
        $this->assertSame([400, 'invalid_input', 'obj'], $this->fehler(fn() => $e->stringOrNull('obj')));
    }

    public function testGanzeZahl(): void
    {
        $e = new \Input(['a' => 7, 'b' => '12', 'c' => '1.5', 'd' => 'x', 'e' => [1], 'f' => '', 'g' => '-3']);
        $this->assertSame(7, $e->int('a'));
        $this->assertSame(12, $e->int('b'));
        $this->assertSame(-3, $e->int('g'));
        $this->assertSame(4, $e->int('f', 4));
        $this->assertSame(9, $e->int('fehlt', 9));
        foreach (['c', 'd', 'e'] as $feld) {
            $this->assertSame([400, 'invalid_input', $feld], $this->fehler(fn() => $e->int($feld)), $feld);
        }
        $this->assertSame([400, 'invalid_input', 'a'], $this->fehler(fn() => $e->int('a', null, 1, 5)));
    }

    public function testDezimalzahl(): void
    {
        $e = new \Input(['a' => 7, 'b' => '7.5', 'c' => 2.25, 'd' => 'sieben']);
        $this->assertSame(7.0, $e->float('a'));
        $this->assertSame(7.5, $e->float('b'));
        $this->assertSame(2.25, $e->float('c'));
        $this->assertSame([400, 'invalid_input', 'd'], $this->fehler(fn() => $e->float('d')));
    }

    public function testSchalter(): void
    {
        $e = new \Input(['a' => true, 'b' => 0, 'c' => '1', 'd' => 'false', 'e' => 'ja', 'f' => [true]]);
        $this->assertTrue($e->bool('a'));
        $this->assertFalse($e->bool('b'));
        $this->assertTrue($e->bool('c'));
        $this->assertFalse($e->bool('d'));
        $this->assertTrue($e->bool('fehlt', true));
        $this->assertSame([400, 'invalid_input', 'e'], $this->fehler(fn() => $e->bool('e')));
        $this->assertSame([400, 'invalid_input', 'f'], $this->fehler(fn() => $e->bool('f')));
    }

    public function testDatum(): void
    {
        $e = new \Input(['a' => '2026-02-28', 'b' => '2026-02-30', 'c' => '28.02.2026', 'd' => '']);
        $this->assertSame('2026-02-28', $e->date('a'));
        $this->assertNull($e->date('d'));
        $this->assertSame([400, 'invalid_input', 'b'], $this->fehler(fn() => $e->date('b')));
        $this->assertSame([400, 'invalid_input', 'c'], $this->fehler(fn() => $e->date('c')));
    }

    public function testListenUndObjekte(): void
    {
        $e = new \Input(['ids' => ['a', 2], 'zahlen' => ['1', 2], 'obj' => ['x' => 1], 'text' => 'a', 'gemischt' => [['a']]]);
        $this->assertSame(['a', '2'], $e->stringList('ids'));
        $this->assertSame([1, 2], $e->intList('zahlen'));
        $this->assertSame([], $e->list('fehlt'));
        $this->assertSame(['x' => 1], $e->object('obj'));
        $this->assertSame([], $e->object('fehlt'));
        $this->assertSame([400, 'invalid_input', 'text'], $this->fehler(fn() => $e->list('text')));
        $this->assertSame([400, 'invalid_input', 'obj'], $this->fehler(fn() => $e->list('obj')));
        $this->assertSame([400, 'invalid_input', 'ids'], $this->fehler(fn() => $e->object('ids')));
        $this->assertSame([400, 'invalid_input', 'gemischt'], $this->fehler(fn() => $e->stringList('gemischt')));
        $this->assertSame([400, 'invalid_input', 'ids'], $this->fehler(fn() => $e->intList('ids')));
    }

    public function testWoche(): void
    {
        $this->assertSame([2026, 53], \Input::week('2026', '53'));
        $this->assertSame([2027, 1], \Input::week(2027, 1));
        $this->assertSame([400, 'invalid_input', 'week'], $this->fehler(fn() => \Input::week(2027, 53)));
        $this->assertSame([400, 'invalid_input', 'week'], $this->fehler(fn() => \Input::week(2026, 0)));
        $this->assertSame([400, 'invalid_input', 'year'], $this->fehler(fn() => \Input::week(1999, 10)));
        $this->assertSame([400, 'invalid_input', 'week'], $this->fehler(fn() => \Input::week(2026, 'x')));
        $this->assertSame([400, 'invalid_input', 'year'], $this->fehler(fn() => \Input::week(['2026'], 1)));

        // Ohne Angabe die laufende ISO-Woche (Jahr nach ISO, nicht nach Kalender)
        $heute = new \DateTimeImmutable();
        $this->assertSame([(int)$heute->format('o'), (int)$heute->format('W')], \Input::week(null, ''));
    }
}
