<?php
/**
 * CORS in api/bootstrap.php: only the app's own origin (scheme, host and
 * port) gets Access-Control-Allow-Origin. Same host with another scheme or
 * port is a different origin.
 */

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class SameOriginTest extends TestCase
{
    public function testOwnOriginMatches(): void
    {
        $this->assertTrue(is_same_origin('https://plan.example.org', 'plan.example.org', true));
        $this->assertTrue(is_same_origin('http://localhost:8080', 'localhost:8080', false));
        // Default ports may be written out or not
        $this->assertTrue(is_same_origin('https://plan.example.org', 'plan.example.org:443', true));
        $this->assertTrue(is_same_origin('https://Plan.Example.org', 'plan.example.org', true));
    }

    public function testOtherSchemeOrPortDoesNotMatch(): void
    {
        $this->assertFalse(is_same_origin('http://plan.example.org', 'plan.example.org', true));
        $this->assertFalse(is_same_origin('https://plan.example.org', 'plan.example.org', false));
        $this->assertFalse(is_same_origin('https://plan.example.org:8443', 'plan.example.org', true));
        $this->assertFalse(is_same_origin('http://localhost:9999', 'localhost:8080', false));
    }

    public function testOtherHostOrInvalidOriginDoesNotMatch(): void
    {
        $this->assertFalse(is_same_origin('https://evil.example', 'plan.example.org', true));
        $this->assertFalse(is_same_origin('https://plan.example.org.evil.example', 'plan.example.org', true));
        $this->assertFalse(is_same_origin('null', 'plan.example.org', true));
        $this->assertFalse(is_same_origin('', 'plan.example.org', true));
        $this->assertFalse(is_same_origin('https://plan.example.org', '', true));
        $this->assertFalse(is_same_origin('https://plan.example.org/path', 'plan.example.org', true));
    }
}
