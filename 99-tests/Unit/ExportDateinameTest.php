<?php
/**
 * Dateinamen der Kalender-Exporte: lesbar statt "Ay_e_Demir.ics", ohne
 * Zeichen, die in Dateinamen oder ZIP-Archiven Ärger machen.
 */

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[RequiresPhpExtension('intl')]
class ExportDateinameTest extends TestCase
{
    public static function namen(): array
    {
        return [
            ['Ayşe Demir', 'Ayse_Demir'],
            ['Jürgen Groß', 'Juergen_Gross'],
            ['José Muñoz', 'Jose_Munoz'],
            ['Łukasz Øberg', 'Lukasz_Oberg'],
            ['../../etc/passwd', 'etc_passwd'],
            ['李', 'mitarbeiter'],
        ];
    }

    #[DataProvider('namen')]
    public function testDateiname(string $name, string $erwartet): void
    {
        $this->assertSame($erwartet, (new ReflectionMethod(\ExportController::class, 'fileName'))->invoke(null, $name));
    }
}
