<?php
/**
 * Prüf- und Ausgabehilfen aus api/helpers/functions.php, die Werte für HTML und
 * CSV absichern.
 */

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class EingabeHilfenTest extends TestCase
{
    public function testFarbe(): void
    {
        $this->assertSame('#1a2B3c', color_from_input(' #1a2B3c '));
        $this->assertSame('#abc', color_from_input('#abc'));
        $this->assertSame('#3b82f6', color_from_input('red'));
        $this->assertSame('#3b82f6', color_from_input('#fff" onmouseover="x'));
        $this->assertSame('#000000', color_from_input(null, '#000000'));
    }

    public function testUhrzeit(): void
    {
        $this->assertTrue(is_time('00:00'));
        $this->assertTrue(is_time('23:59'));
        $this->assertFalse(is_time('24:00'));
        $this->assertFalse(is_time('8:00'));
        $this->assertFalse(is_time('08:00<img>'));
        $this->assertFalse(is_time(800));
        $this->assertFalse(is_time("08:00\n"));
    }

    public function testId(): void
    {
        $this->assertTrue(is_id('ma-paula'));
        $this->assertTrue(is_id('id_1763503084245_vtq093h5z'));
        $this->assertFalse(is_id("x');alert(1);('"));
        $this->assertFalse(is_id(''));
        $this->assertFalse(is_id(str_repeat('a', 65)));
        $this->assertFalse(is_id("ma-paula\n"));
    }

    public function testCsvZelleVerhindertFormeln(): void
    {
        $this->assertSame('"\'=HYPERLINK(""x"")"', csv_cell('=HYPERLINK("x")'));
        $this->assertSame('"\'@SUMME(A1)"', csv_cell('@SUMME(A1)'));
        $this->assertSame('"Paula ""PP"" Portal"', csv_cell('Paula "PP" Portal'));
        $this->assertSame('""', csv_cell(null));
    }

    public function testListeAusAnfrage(): void
    {
        $this->assertSame(['a', 'b'], list_from_query(' a, ,b'));
        $this->assertSame(['a', 'b'], list_from_query(['a', ' b ', '']));
        $this->assertSame(['a'], list_from_query(['a', ['verschachtelt']]));
        $this->assertNull(list_from_query(null));
        $this->assertNull(list_from_query(''));
        $this->assertNull(list_from_query([]));
    }

    public function testDatum(): void
    {
        $this->assertTrue(is_date('2028-02-29'));
        $this->assertFalse(is_date('2027-02-29'));
        $this->assertFalse(is_date('2026-13-45'));
        $this->assertFalse(is_date('2026-1-5'));
        $this->assertFalse(is_date(['2026-01-05']));
    }

    public function testIsoWochenImJahr(): void
    {
        $this->assertSame(53, iso_weeks_in_year(2026));
        $this->assertSame(52, iso_weeks_in_year(2027));
    }
}
