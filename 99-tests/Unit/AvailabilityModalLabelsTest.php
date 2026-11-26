<?php
/**
 * The availability rule dialog names the kind of rule and its strictness
 * (hard/soft) with different labels: screen readers and the form would
 * otherwise announce two fields with the same name.
 */

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class AvailabilityModalLabelsTest extends TestCase
{
    public function testRuleKindAndStrictnessHaveTheirOwnLabels(): void
    {
        $html = (string)file_get_contents(BASE_PATH . '/public/html/partials/components/modal-verfuegbarkeiten.html');
        $texts = require BASE_PATH . '/api/lang/de/ui_employees.php';

        $key = function (string $fieldId) use ($html): string {
            $this->assertSame(1, preg_match('/<label for="' . $fieldId . '"><\?= t_html\(\'ui_employees\.([a-z_]+)\'\) \?><\/label>/', $html, $match));
            return $match[1];
        };

        $this->assertNotSame($texts[$key('verf-typ')], $texts[$key('verf-regel-typ')]);
    }
}
