<?php
/**
 * Account rules (api/services/AccountService.php): the last active admin
 * stays, and an employee and their account share one e-mail address.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\TestCase;

class AccountServiceTest extends TestCase
{
    private \AccountService $accounts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accounts = new \AccountService($this->db);
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours, active) VALUES ('ma-1', 'Erika', 40, 1)");
        $this->db->exec("INSERT INTO users (id, username, password_hash, role, active, employee_id) VALUES ('u-admin', 'admin', 'x', 'admin', 1, 'ma-1')");
        $this->db->exec("INSERT INTO users (id, username, password_hash, role, active, email) VALUES ('u-pl', 'planung', 'x', 'planner', 1, 'planung@firma.test')");
    }

    public function testLastAdminIsProtected(): void
    {
        $this->accounts->ensureAdminRemains('u-pl');
        $this->expectException(\RuleConflict::class);
        $this->accounts->ensureAdminRemains(null, 'ma-1');
    }

    public function testSecondAdminAllowsChange(): void
    {
        $this->db->exec("INSERT INTO users (id, username, password_hash, role, active) VALUES ('u-admin2', 'admin2', 'x', 'admin', 1)");
        $this->accounts->ensureAdminRemains('u-admin');
        $this->addToAssertionCount(1);
    }

    public function testSetEmailUpdatesEmployeeAndAccount(): void
    {
        $this->accounts->setEmail('ma-1', null, ' erika@firma.test ');
        $this->assertSame('erika@firma.test', $this->db->query("SELECT email FROM employees WHERE id = 'ma-1'")->fetchColumn());
        $this->assertSame('erika@firma.test', $this->db->query("SELECT email FROM users WHERE id = 'u-admin'")->fetchColumn());

        $this->accounts->setEmail('ma-1', null, '');
        $this->assertNull($this->db->query("SELECT email FROM users WHERE id = 'u-admin'")->fetchColumn());
    }

    public function testSetEmailRejectsInvalidAddress(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->accounts->setEmail('ma-1', null, 'keine-adresse');
    }

    public function testSetEmailRejectsAddressOfOtherAccount(): void
    {
        $this->expectException(\RuleConflict::class);
        $this->accounts->setEmail('ma-1', null, 'PLANUNG@firma.test');
    }

    /** An account (own one in the portal, or changed by an admin) must not take another employee's address */
    public function testAccountRejectsAddressOfOtherEmployee(): void
    {
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours, active, email) VALUES ('ma-2', 'Max', 40, 1, 'max@firma.test')");

        $this->expectException(\RuleConflict::class);
        $this->accounts->setEmail('ma-1', null, 'MAX@firma.test');
    }

    public function testAccountWithoutEmployeeRejectsAddressOfEmployee(): void
    {
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours, active, email) VALUES ('ma-2', 'Max', 40, 1, 'max@firma.test')");

        $this->expectException(\RuleConflict::class);
        $this->accounts->setEmail(null, 'u-pl', 'max@firma.test');
    }

    public function testOwnEmployeeAddressStaysAllowed(): void
    {
        $this->db->exec("UPDATE employees SET email = 'erika@firma.test' WHERE id = 'ma-1'");

        $this->accounts->setEmail('ma-1', null, 'Erika@firma.test');

        $this->assertSame('Erika@firma.test', $this->db->query("SELECT email FROM users WHERE id = 'u-admin'")->fetchColumn());
    }

    /** Employees without an account may still share an address (master data only) */
    public function testEmployeesWithoutAccountMayShareAnAddress(): void
    {
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours, active, email) VALUES ('ma-2', 'Max', 40, 1, 'familie@firma.test')");
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours, active) VALUES ('ma-3', 'Moritz', 40, 1)");

        $this->accounts->setEmail('ma-3', null, 'familie@firma.test');

        $this->assertSame('familie@firma.test', $this->db->query("SELECT email FROM employees WHERE id = 'ma-3'")->fetchColumn());
    }
}
