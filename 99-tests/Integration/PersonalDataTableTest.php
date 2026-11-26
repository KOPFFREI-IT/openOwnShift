<?php
/**
 * BETREIBERHANDBUCH 1.2 lists every table with personal data: each table of
 * the schema with a column that names or points to a person (employee, user,
 * e-mail, IP address, "…_by") appears there. A new table with such a column
 * fails until the operator handbook names it.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\TestCase;

class PersonalDataTableTest extends TestCase
{
    private const PERSONAL_COLUMN = '/^(employee_id|user_id|username|email|ip|ip_address|user_agent|birth_date|two_factor_secret|code_hash|[a-z]+_by)$/';

    /** Tables whose matching column holds no lasting personal data, with the reason */
    private const EXEMPT = [
        'migration_lock' => 'locked_by holds the IP address only while an update runs; the row is deleted afterwards',
    ];

    public function testOperatorHandbookNamesEveryTableWithPersonalData(): void
    {
        $handbook = (string)file_get_contents(BASE_PATH . '/BETREIBERHANDBUCH.md');
        preg_match('/### 1\.2 .*?(?=\n### )/s', $handbook, $section);
        $this->assertNotEmpty($section, 'Section 1.2 of the operator handbook');

        $missing = [];
        $tables = $this->db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $columns = $this->db->query('PRAGMA table_info(' . $this->db->quote($table) . ')')->fetchAll(\PDO::FETCH_COLUMN, 1);
            if (!isset(self::EXEMPT[$table]) && preg_grep(self::PERSONAL_COLUMN, $columns) && !str_contains($section[0], "`$table`")) {
                $missing[] = $table;
            }
        }
        $this->assertSame([], $missing, 'Tables with personal data missing in BETREIBERHANDBUCH.md 1.2');
    }
}
