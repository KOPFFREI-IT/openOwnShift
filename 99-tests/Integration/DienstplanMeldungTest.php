<?php
/**
 * Mail an die Dienstplanung (SMTP-Einstellung notify_schedule), wenn eine
 * neue Abwesenheit bereits geplante Schichten trifft: eingetragene und
 * genehmigte Abwesenheiten, Betriebsferien. Vergangene Schichten werden nicht
 * gemeldet, ebenso wenig unveränderte Zeiträume oder ein Auslöser, der selbst
 * die Planungsadresse hat.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\EingabeSetzen;
use Tests\Support\ControllerAntwort;
use Tests\TestCase;

class DienstplanMeldungTest extends TestCase
{
    /** @var list<array{an: string, betreff: string, text: string}> */
    private array $gesendet = [];
    private string $montag;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ohneFeiertage();
        $this->setting('mail', 'notify_schedule', 'planung@firma.test');
        $this->db->exec("INSERT INTO employees (id, name, weekly_hours, work_days)
            VALUES ('ma-1', 'Erika Muster', 40, '1,2,3,4,5')");
        $this->db->exec("INSERT INTO users (id, username, password_hash, role, email) VALUES ('admin-1', 'admin', 'x', 'admin', 'admin@firma.test')");

        $this->montag = date('Y-m-d', strtotime('monday next week'));
        $bereich = $this->createBereich('Station');
        $schicht = $this->createSchicht($bereich['id'], [
            'year' => (int)date('o', strtotime($this->montag)), 'week' => (int)date('W', strtotime($this->montag)), 'name' => 'Früh',
        ]);
        $this->createZuweisung((int)date('o', strtotime($this->montag)), (int)date('W', strtotime($this->montag)),
            'ma-1', (string)$schicht['id'], $this->montag);
    }

    private function controller(string $klasse): object
    {
        $gesendet = &$this->gesendet;
        $mail = new class($this->db, $gesendet) extends \EmailService {
            private array $ziel;
            public function __construct(\PDO $db, array &$ziel) { $this->ziel = &$ziel; }
            public function sendEmail($toEmail, $toName, $subject, $body) {
                $this->ziel[] = ['an' => $toEmail, 'betreff' => $subject, 'text' => $body];
                return ['success' => true];
            }
        };
        $dienst = new \NotificationService($this->db, $mail);
        $c = match ($klasse) {
            'abwesenheiten' => new class($this->db) extends \AbsencesController {
                use EingabeSetzen;
                public ?\NotificationService $dienst = null;
                protected function notifier(): \NotificationService { return $this->dienst; }
            },
            'vacation' => new class($this->db) extends \LeaveAdminController {
                use EingabeSetzen;
                public ?\NotificationService $dienst = null;
                protected function notifier(): \NotificationService { return $this->dienst; }
            },
            'antrag' => new class($this->db) extends \LeaveController {
                use EingabeSetzen;
                public ?\NotificationService $dienst = null;
                protected function notifier(): \NotificationService { return $this->dienst; }
            },
        };
        $c->dienst = $dienst;
        return $c;
    }

    private function alsAdmin(string $email = 'admin@firma.test'): void
    {
        $this->alsBenutzer(['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin', 'email' => $email]);
    }

    private function eintragen(string $von, string $bis): ControllerAntwort
    {
        $c = $this->controller('abwesenheiten');
        $c->setInput(['employee_id' => 'ma-1', 'type_id' => 'sick', 'start_date' => $von, 'end_date' => $bis]);
        return $this->antwort(fn() => $c->create());
    }

    public function testEingetrageneAbwesenheitMeldetGeplanteSchicht(): void
    {
        $this->alsAdmin();
        $antwort = $this->eintragen($this->montag, $this->montag);

        $this->assertSame(1, $antwort->nutzdaten()['warning']['shift_count']);
        $this->assertCount(1, $this->gesendet);
        $this->assertSame('planung@firma.test', $this->gesendet[0]['an']);
        $this->assertStringContainsString('Abwesenheit eingetragen', $this->gesendet[0]['text']);
        $this->assertStringContainsString('Erika Muster:', $this->gesendet[0]['text']);
        $this->assertStringContainsString(date('d.m.Y', strtotime($this->montag)) . ': Früh (Station), 08:00-16:00', $this->gesendet[0]['text']);
    }

    public function testOhneGeplanteSchichtKeineMail(): void
    {
        $this->alsAdmin();
        $dienstag = date('Y-m-d', strtotime($this->montag . ' +1 day'));
        $antwort = $this->eintragen($dienstag, $dienstag);

        $this->assertArrayNotHasKey('warning', $antwort->nutzdaten());
        $this->assertSame([], $this->gesendet);
    }

    public function testAusloeserMitPlanungsadresseBekommtKeineMail(): void
    {
        $this->alsAdmin('Planung@Firma.test');
        $antwort = $this->eintragen($this->montag, $this->montag);

        $this->assertArrayHasKey('warning', $antwort->nutzdaten(), 'Die Warnung in der Oberfläche bleibt');
        $this->assertSame([], $this->gesendet);
    }

    public function testVergangeneSchichtenWerdenNichtGemeldet(): void
    {
        $vorher = date('Y-m-d', strtotime('monday last week'));
        $this->createZuweisung((int)date('o', strtotime($vorher)), (int)date('W', strtotime($vorher)), 'ma-1',
            (string)$this->db->query("SELECT id FROM shifts LIMIT 1")->fetchColumn(), $vorher);
        $this->alsAdmin();
        $this->eintragen($vorher, $vorher);

        $this->assertSame([], $this->gesendet);
    }

    public function testAenderungOhneNeuenZeitraumMeldetNichtErneut(): void
    {
        $this->alsAdmin();
        $id = $this->eintragen($this->montag, $this->montag)->nutzdaten()['id'];
        $this->gesendet = [];

        $c = $this->controller('abwesenheiten');
        $c->setInput(['employee_id' => 'ma-1', 'type_id' => 'sick', 'start_date' => $this->montag,
            'end_date' => $this->montag, 'note' => 'Attest liegt vor']);
        $antwort = $this->antwort(fn() => $c->update(['id' => $id]));

        $this->assertArrayHasKey('warning', $antwort->nutzdaten());
        $this->assertSame([], $this->gesendet);
    }

    public function testGenehmigterAntragMeldetGeplanteSchicht(): void
    {
        $this->db->prepare("INSERT INTO absences (employee_id, type_id, start_date, end_date, days, status)
            VALUES ('ma-1', 'vacation', ?, ?, 1, 'requested')")->execute([$this->montag, $this->montag]);
        $id = (int)$this->db->lastInsertId();

        $this->alsAdmin();
        $c = $this->controller('vacation');
        $antwort = $this->antwort(fn() => $c->approve(['id' => $id]));

        $this->assertSame('shift_conflict', $antwort->nutzdaten()['warning']['kind']);
        $betreffe = array_column(array_filter($this->gesendet, fn($m) => $m['an'] === 'planung@firma.test'), 'betreff');
        $this->assertSame(['Abwesenheit betrifft geplante Schichten'], array_values($betreffe));
    }

    public function testAutomatischGenehmigterAntragWirdGemeldetUndProtokolliert(): void
    {
        $this->setting('leave', 'auto_approve', '1');
        $this->setting('leave', 'auto_approve_only_without_shift', '0');
        $this->db->exec("UPDATE absence_types SET lead_time_days = 0 WHERE id = 'vacation'");
        $this->db->exec("INSERT INTO users (id, username, password_hash, role, employee_id) VALUES ('u-erika', 'erika', 'x', 'employee', 'ma-1')");
        $this->alsBenutzer(['id' => 'u-erika', 'username' => 'erika', 'role' => 'employee', 'employee_id' => 'ma-1']);

        $c = $this->controller('antrag');
        $c->setInput(['type_id' => 'vacation', 'start_date' => $this->montag, 'end_date' => $this->montag, 'note' => 'Familienfeier']);
        $antwort = $this->antwort(fn() => $c->request([]));

        $this->assertTrue($antwort->nutzdaten()['auto_approved']);
        $this->assertSame('shift_conflict', $antwort->nutzdaten()['warning']['kind']);
        $this->assertCount(1, $this->gesendet);
        $this->assertSame('planung@firma.test', $this->gesendet[0]['an']);
        $this->assertStringContainsString('Abwesenheit automatisch genehmigt', $this->gesendet[0]['text']);
        $eintrag = $this->db->query("SELECT user_id, entity_id, new_data FROM audit_log WHERE action = 'request_auto_approve'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('u-erika', $eintrag['user_id']);
        $this->assertSame((string)$antwort->nutzdaten()['id'], $eintrag['entity_id']);
        $this->assertSame('ma-1', json_decode($eintrag['new_data'], true)['employee_id']);
    }
}
