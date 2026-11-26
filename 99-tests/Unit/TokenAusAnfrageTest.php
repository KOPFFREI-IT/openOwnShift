<?php
/**
 * Bearer-Token aus der Anfrage. Unter PHP-FPM/FastCGI liefert getallheaders()
 * den Authorization-Header nicht; er kommt nur über $_SERVER an (von der
 * .htaccess weitergereicht, nach einem Rewrite mit REDIRECT_-Präfix).
 */

declare(strict_types=1);

namespace Tests\Unit;

use Auth;
use PHPUnit\Framework\TestCase;

class TokenAusAnfrageTest extends TestCase
{
    private array $serverVorher;

    protected function setUp(): void
    {
        $this->serverVorher = $_SERVER;
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverVorher;
    }

    public function testOhneHeaderKeinToken(): void
    {
        $this->assertNull(Auth::tokenFromRequest());
    }

    public function testHeaderAusServer(): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer abc123';
        $this->assertSame('abc123', Auth::tokenFromRequest());
    }

    public function testHeaderNachRewrite(): void
    {
        $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'bearer  def456 ';
        $this->assertSame('def456', Auth::tokenFromRequest());
    }

    public function testAndereVerfahrenWerdenIgnoriert(): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic dXNlcjpwYXNz';
        $this->assertNull(Auth::tokenFromRequest());

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer';
        $this->assertNull(Auth::tokenFromRequest());

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer a b';
        $this->assertNull(Auth::tokenFromRequest());
    }
}
