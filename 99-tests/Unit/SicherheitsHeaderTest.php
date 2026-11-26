<?php
/**
 * Sicherheits-Header in public/.htaccess: HSTS gilt nur für den Host der
 * Installation. Mit includeSubDomains erzwänge eine Installation unter der
 * Firmendomain ein Jahr lang HTTPS für alle Subdomains der Firma.
 * X-XSS-Protection wird nicht eingeschaltet: Der alte XSS-Filter der Browser
 * ist abgeschafft und ließ sich selbst für Angriffe nutzen; die CSP schützt.
 */

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class SicherheitsHeaderTest extends TestCase
{
    public function testHstsGiltNurFuerDiesenHost(): void
    {
        $htaccess = (string)file_get_contents(BASE_PATH . '/public/.htaccess');

        $this->assertMatchesRegularExpression('/^\s*Header set Strict-Transport-Security "max-age=\d+"\s*$/m', $htaccess);
        $this->assertStringNotContainsStringIgnoringCase('includeSubDomains"', $htaccess);
    }

    public function testKeinXssFilterDerBrowser(): void
    {
        $htaccess = (string)file_get_contents(BASE_PATH . '/public/.htaccess');

        $this->assertDoesNotMatchRegularExpression('/X-XSS-Protection "(?!0")/i', $htaccess);
    }
}
