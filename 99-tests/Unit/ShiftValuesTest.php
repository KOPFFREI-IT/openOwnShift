<?php
/**
 * Values of a shift (api/services/ShiftValues.php) and the warning about
 * planned shifts (ShiftConflictService::warning).
 */

declare(strict_types=1);

namespace Tests\Unit;

use Tests\TestCase;

class ShiftValuesTest extends TestCase
{
    private function message(array $values, string $prefix = ''): ?string
    {
        try {
            \ShiftValues::check($values, $prefix);
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }
        return null;
    }

    public function testValidValuesPass(): void
    {
        $this->assertNull($this->message([
            'start_time' => '08:00', 'end_time' => '16:30', 'required_staff' => '2',
            'breaks' => [['start_time' => '12:00', 'end_time' => '12:30'], ['start_time' => '', 'end_time' => '']],
            'weekdays' => [1, 2, 7],
        ]));
        $this->assertNull($this->message([]));
    }

    public function testInvalidValues(): void
    {
        $this->assertSame(t('common.times_invalid'), $this->message(['start_time' => '<b>8</b>']));
        $this->assertSame(t('common.required_staff_invalid'), $this->message(['required_staff' => -1]));
        $this->assertSame(t('common.breaks_invalid'), $this->message(['breaks' => ['12:00']]));
        $this->assertSame(t('common.weekdays_invalid'), $this->message(['weekdays' => '1,8']));
        $this->assertSame(t('common.times_invalid'), $this->message(['override_end_time' => '25:00'], 'override_'));
    }

    public function testConflictWarningGroupsByWeek(): void
    {
        $this->assertNull(\ShiftConflictService::warning([], 'x'));
        $warning = \ShiftConflictService::warning([
            ['date' => '2026-01-05', 'week' => 2, 'year' => 2026, 'shift_name' => 'Früh'],
            ['date' => '2026-01-06', 'week' => 2, 'year' => 2026, 'shift_name' => 'Spät'],
            ['date' => '2026-01-12', 'week' => 3, 'year' => 2026, 'shift_name' => 'Früh'],
        ], 'Hinweis', ['employee_id' => 'ma-1']);
        $this->assertSame('shift_conflict', $warning['kind']);
        $this->assertSame(['KW 2/2026', 'KW 3/2026'], $warning['affected_weeks']);
        $this->assertSame(3, $warning['shift_count']);
        $this->assertSame('ma-1', $warning['employee_id']);
    }
}
