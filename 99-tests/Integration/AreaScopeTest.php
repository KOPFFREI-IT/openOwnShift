<?php
/**
 * Area access (api/core/AreaScope.php): an area manager reaches only the
 * areas assigned to them and the employees in them, other roles everything.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\TestCase;

class AreaScopeTest extends TestCase
{
    private string $kasse;
    private string $lager;
    private string $annaKasse;
    private string $bodoLager;
    private array $manager = ['id' => 'u-bl', 'username' => 'leitung', 'role' => 'area_manager', 'employee_id' => null];
    private array $planner = ['id' => 'u-pl', 'username' => 'planung', 'role' => 'planner', 'employee_id' => null];

    protected function setUp(): void
    {
        parent::setUp();
        $this->kasse = $this->createBereich('Kasse')['id'];
        $this->lager = $this->createBereich('Lager')['id'];
        $this->annaKasse = $this->createMitarbeiter('Anna')['id'];
        $this->bodoLager = $this->createMitarbeiter('Bodo')['id'];
        \EmployeeAreas::set($this->db, $this->annaKasse, [$this->kasse]);
        \EmployeeAreas::set($this->db, $this->bodoLager, [$this->lager]);
        $this->db->exec("INSERT INTO users (id, username, password_hash, role) VALUES ('u-bl', 'leitung', 'x', 'area_manager')");
        $this->db->prepare("INSERT INTO user_areas (user_id, area_id) VALUES ('u-bl', ?)")->execute([$this->kasse]);
    }

    /** @return array{0: int, 1: string} status and code of the ApiError */
    private function error(callable $call): array
    {
        try {
            $call();
        } catch (\ApiError $e) {
            return [$e->response->status, $e->response->body['error']['code']];
        }
        $this->fail('No error');
    }

    public function testAllowedAreas(): void
    {
        $this->assertSame([$this->kasse], (new \AreaScope($this->db, $this->manager))->allowedAreas());
        $this->assertNull((new \AreaScope($this->db, $this->planner))->allowedAreas());
    }

    public function testAreasInScope(): void
    {
        $scope = new \AreaScope($this->db, $this->manager);
        $this->assertSame([$this->kasse], $scope->areasInScope());
        $this->assertSame([$this->kasse], $scope->areasInScope([$this->kasse]));
        $this->assertSame([403, 'forbidden'], $this->error(fn() => $scope->areasInScope([$this->lager])));
        $all = (new \AreaScope($this->db, $this->planner))->areasInScope();
        sort($all);
        $expected = [$this->kasse, $this->lager];
        sort($expected);
        $this->assertSame($expected, $all);
    }

    public function testSqlConditions(): void
    {
        $params = [];
        $sql = (new \AreaScope($this->db, $this->manager))->employeeSql('m.id', $params);
        $stmt = $this->db->prepare("SELECT m.id FROM employees m WHERE 1" . $sql);
        $stmt->execute($params);
        $this->assertSame([$this->annaKasse], $stmt->fetchAll(\PDO::FETCH_COLUMN));

        $params = [];
        $this->assertSame('', (new \AreaScope($this->db, $this->planner))->areaSql('id', $params));
        $this->assertSame([], $params);

        $ohne = ['id' => 'u-x', 'role' => 'area_manager'];
        $params = [];
        $this->assertSame(' AND 0', (new \AreaScope($this->db, $ohne))->areaSql('id', $params));
    }

    public function testRequireEmployeeAndShift(): void
    {
        $scope = new \AreaScope($this->db, $this->manager);
        $scope->requireEmployee($this->annaKasse);
        $this->assertSame([403, 'forbidden'], $this->error(fn() => $scope->requireEmployee($this->bodoLager)));
        $this->assertSame([404, 'not_found'], $this->error(fn() => $scope->requireEmployee('gibt-es-nicht')));

        $shift = $this->createSchicht($this->lager);
        $this->assertSame([403, 'forbidden'], $this->error(fn() => $scope->requireShift($shift['id'])));
        $this->assertSame([404, 'not_found'], $this->error(fn() => $scope->requireShift('999999')));
        (new \AreaScope($this->db, $this->planner))->requireShift($shift['id']);
        $this->addToAssertionCount(1);
    }

    public function testOwnEmployeeId(): void
    {
        $this->assertSame($this->annaKasse, (new \AreaScope($this->db, ['id' => 'u', 'role' => 'employee', 'employee_id' => $this->annaKasse]))->ownEmployeeId());
        $this->assertSame([400, 'invalid_input'], $this->error(fn() => (new \AreaScope($this->db, $this->planner))->ownEmployeeId()));
    }

    public function testAreaIdsFromInput(): void
    {
        $this->assertSame([], \AreaScope::areaIdsFromInput($this->db, null));
        $this->assertSame([$this->kasse], \AreaScope::areaIdsFromInput($this->db, [$this->kasse, $this->kasse]));
        $this->assertSame([400, 'invalid_input'], $this->error(fn() => \AreaScope::areaIdsFromInput($this->db, 'kasse')));
        $this->assertSame([400, 'invalid_input'], $this->error(fn() => \AreaScope::areaIdsFromInput($this->db, ['gibt-es-nicht'])));
        $this->assertSame([400, 'invalid_input'], $this->error(fn() => \AreaScope::requireAreaExists($this->db, 'gibt-es-nicht')));
    }
}
