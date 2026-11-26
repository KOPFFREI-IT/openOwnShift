<?php
/**
 * Unit Tests: Log-Rotation im ErrorHandler
 *
 * Ohne Rotation wüchse logs/api-errors.log auf Shared Hosting unbegrenzt.
 */

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase as BaseTestCase;
use ReflectionMethod;
use ErrorHandler;

class ErrorHandlerRotationTest extends BaseTestCase
{
    private string $logFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logFile = sys_get_temp_dir() . '/ehrot_' . uniqid() . '.log';
    }

    protected function tearDown(): void
    {
        foreach (glob(dirname($this->logFile) . '/' . basename($this->logFile, '.log') . '*.log') as $f) {
            @unlink($f);
        }
        @unlink($this->logFile);
        parent::tearDown();
    }

    private function invokeRotate(int $maxBytes, int $keep = 3): void
    {
        // setAccessible() ist seit PHP 8.1 wirkungslos und in 8.5 deprecated -
        // private Methoden sind ohnehin per Reflection invokebar.
        $m = new ReflectionMethod(ErrorHandler::class, 'rotateIfNeeded');
        $m->invoke(null, $this->logFile, $maxBytes, $keep);
    }

    private function rotated(int $n): string
    {
        return substr($this->logFile, 0, -4) . '.' . $n . '.log';
    }

    public function testDoesNotRotateBelowThreshold(): void
    {
        file_put_contents($this->logFile, str_repeat('x', 100));
        $this->invokeRotate(1000);
        $this->assertFileExists($this->logFile);
        $this->assertFileDoesNotExist($this->rotated(1));
    }

    public function testRotatesWhenOverThreshold(): void
    {
        file_put_contents($this->logFile, str_repeat('x', 200));
        $this->invokeRotate(100);

        // Original wurde zu .1.log rotiert
        $this->assertFileDoesNotExist($this->logFile, 'Original muss weggerollt sein');
        $this->assertFileExists($this->rotated(1));
        $this->assertSame(200, filesize($this->rotated(1)));

        // Rotierte Datei behält die .log-Endung (für .htaccess-Schutz)
        $this->assertStringEndsWith('.log', $this->rotated(1));
    }

    public function testKeepsLimitedNumberOfGenerations(): void
    {
        // Drei Rotationen mit keep=2 -> maximal .1.log und .2.log, .3.log darf nicht existieren
        for ($round = 1; $round <= 3; $round++) {
            file_put_contents($this->logFile, "round{$round}");
            $this->invokeRotate(1, 2); // maxBytes=1 erzwingt Rotation bei jedem Aufruf
        }

        $this->assertFileExists($this->rotated(1));
        $this->assertFileExists($this->rotated(2));
        $this->assertFileDoesNotExist($this->rotated(3), 'Es dürfen nur $keep Generationen behalten werden');

        // Neueste Rotation (.1) enthält die zuletzt geschriebene Runde
        $this->assertSame('round3', file_get_contents($this->rotated(1)));
        $this->assertSame('round2', file_get_contents($this->rotated(2)));
    }
}
