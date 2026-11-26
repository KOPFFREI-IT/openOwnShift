<?php
/**
 * Benachrichtigungen zu Urlaubsanträgen: Empfänger, Inhalt und die Schalter
 * mail_on_* in den Urlaubseinstellungen.
 */

declare(strict_types=1);

namespace Tests\Integration;

use Tests\TestCase;

class NotificationServiceTest extends TestCase
{
    /** @var list<array{an: string, betreff: string, text: string}> */
    private array $gesendet = [];
    private \NotificationService $service;
    private int $antragId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setting('mail', 'notify_leave', 'urlaub@firma.test');

        $ma = $this->createMitarbeiter('Erika Muster');
        $this->db->prepare("UPDATE employees SET email = 'erika@firma.test' WHERE id = ?")->execute([$ma['id']]);
        $this->db->prepare("
            INSERT INTO absences (employee_id, type_id, start_date, end_date, days, status)
            VALUES (?, 'vacation', '2026-07-06', '2026-07-10', 5, 'requested')
        ")->execute([$ma['id']]);
        $this->antragId = (int)$this->db->lastInsertId();

        $gesendet = &$this->gesendet;
        $mail = new class($this->db, $gesendet) extends \EmailService {
            private array $ziel;
            public function __construct(\PDO $db, array &$ziel) { $this->ziel = &$ziel; }
            public function sendEmail($toEmail, $toName, $subject, $body) {
                $this->ziel[] = ['an' => $toEmail, 'betreff' => $subject, 'text' => $body];
                return ['success' => true];
            }
        };
        $this->service = new \NotificationService($this->db, $mail);
    }

    private function schalter(string $key, string $wert): void
    {
        $this->setting('leave', $key, $wert);
    }

    public function testNeuerAntragGehtAnDieUrlaubsadresseMitDetails(): void
    {
        $this->service->notifyRequestSubmitted($this->antragId);

        $this->assertCount(1, $this->gesendet);
        $this->assertSame('urlaub@firma.test', $this->gesendet[0]['an']);
        $this->assertSame('Neuer Antrag: Urlaub', $this->gesendet[0]['betreff']);
        $this->assertStringContainsString('Mitarbeiter: Erika Muster', $this->gesendet[0]['text']);
        $this->assertStringContainsString('Zeitraum: 06.07.2026 - 10.07.2026', $this->gesendet[0]['text']);
        $this->assertStringContainsString('Anzahl: 5 Tage', $this->gesendet[0]['text']);
    }

    public function testAblehnungGehtAnDenMitarbeiterMitBegruendung(): void
    {
        $this->service->notifyRequestDecided($this->antragId, false, 'Inventur');

        $this->assertSame('erika@firma.test', $this->gesendet[0]['an']);
        $this->assertSame('Antrag abgelehnt: Urlaub', $this->gesendet[0]['betreff']);
        $this->assertStringContainsString('Begründung: Inventur', $this->gesendet[0]['text']);
    }

    public function testAbgeschalteteBenachrichtigungWirdNichtGesendet(): void
    {
        $this->schalter('mail_on_request', '0');
        $this->schalter('mail_on_approval', '0');

        $this->service->notifyRequestSubmitted($this->antragId);
        $this->service->notifyRequestDecided($this->antragId, true);
        $this->service->notifyRequestDecided($this->antragId, false);

        $this->assertSame(['Antrag abgelehnt: Urlaub'], array_column($this->gesendet, 'betreff'));
    }

    public function testOhneUrlaubsadresseGehtKeineMailAnDieVerwaltung(): void
    {
        $this->setting('mail', 'notify_leave', null);

        $this->service->notifyRequestSubmitted($this->antragId);
        $this->service->notifyCancellationRequested($this->antragId);

        $this->assertSame([], $this->gesendet);
    }

    public function testStornoGenehmigt(): void
    {
        $this->service->notifyCancellationApproved($this->antragId);

        $this->assertSame('Stornierung genehmigt: Urlaub', $this->gesendet[0]['betreff']);
        $this->assertStringContainsString('wieder gutgeschrieben', $this->gesendet[0]['text']);
    }

    public function testTexteNennenDenAbwesenheitstyp(): void
    {
        $this->db->exec("UPDATE absences SET type_id = 'special_leave', days = 1.5 WHERE id = {$this->antragId}");

        $this->service->notifyRequestSubmitted($this->antragId);
        $this->service->notifyRequestDecided($this->antragId, true);
        $this->service->notifyCancellationApproved($this->antragId);

        $this->assertSame(
            ['Neuer Antrag: Sonderurlaub', 'Antrag genehmigt: Sonderurlaub', 'Stornierung genehmigt: Sonderurlaub'],
            array_column($this->gesendet, 'betreff')
        );
        $this->assertStringContainsString('Ihr Antrag (Sonderurlaub) wurde genehmigt', $this->gesendet[1]['text']);
        $this->assertStringNotContainsString('Urlaubsantrag', implode(' ', array_column($this->gesendet, 'text')));
        $this->assertStringContainsString('Anzahl: 1,5 Tage', $this->gesendet[0]['text']);
        // Sonderurlaub hat kein Kontingent: nichts wird gutgeschrieben
        $this->assertStringNotContainsString('gutgeschrieben', $this->gesendet[2]['text']);
    }

    public function testFehlenderSchalterGiltAlsEingeschaltet(): void
    {
        $this->setting('leave', 'mail_on_approval', null);

        $this->service->notifyRequestDecided($this->antragId, true);

        $this->assertSame(['Antrag genehmigt: Urlaub'], array_column($this->gesendet, 'betreff'));
    }
}
