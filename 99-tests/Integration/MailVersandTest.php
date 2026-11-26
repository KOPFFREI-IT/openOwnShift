<?php
/**
 * Mailversand: eine SMTP-Verbindung für alle Mails einer Anfrage, eine kurze
 * Zeitgrenze statt der 300 Sekunden von PHPMailer, und jede Mail geht nur an
 * ihren eigenen Empfänger.
 */

declare(strict_types=1);

namespace Tests\Integration;

use EmailService;
use ReflectionProperty;
use Tests\TestCase;

class MailVersandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Ein Port, auf dem niemand lauscht: der Versand scheitert sofort
        \Settings::save($this->db, 'mail', [
            'enabled' => '1', 'host' => '127.0.0.1', 'port' => '9', 'encryption' => 'none',
            'from_email' => 'dienstplan@example.org', 'from_name' => 'Test',
        ]);
    }

    public function testEineVerbindungMitKurzerZeitgrenzeFuerAlleMails(): void
    {
        $service = new EmailService($this->db);
        $this->assertFalse($service->sendEmail('a@example.org', 'A', 'Betreff', 'Text')['success']);
        $mailer = (new ReflectionProperty(EmailService::class, 'mailer'))->getValue($service);
        $this->assertFalse($service->sendEmail('b@example.org', 'B', 'Betreff', 'Text')['success']);

        $this->assertSame($mailer, (new ReflectionProperty(EmailService::class, 'mailer'))->getValue($service));
        $this->assertSame(15, $mailer->Timeout);
        $this->assertTrue($mailer->SMTPKeepAlive);
        $this->assertSame([['b@example.org', 'B']], $mailer->getToAddresses());
        $this->assertSame(15, $mailer->getSMTPInstance()->Timelimit, 'Auch beim Lesen gilt die kurze Zeitgrenze');
    }

    /** Ein vollständiger Versand über die mitgelieferte PHPMailer-Version gegen einen kleinen SMTP-Server */
    public function testMailKommtMitBetreffTextUndEmpfaengerAn(): void
    {
        $empfangen = tempnam(sys_get_temp_dir(), 'ownshift-smtp-');
        $prozess = proc_open([PHP_BINARY, BASE_PATH . '/99-tests/Support/smtp-attrappe.php', $empfangen],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $leitungen);
        $this->assertIsResource($prozess);
        $port = (int)substr(strrchr(trim((string)fgets($leitungen[1])), ':'), 1);
        \Settings::save($this->db, 'mail', ['port' => (string)$port]);

        try {
            $service = new EmailService($this->db);
            $ergebnis = $service->sendEmail('anna@example.org', 'Anna Ärmel', 'Dienstplan für KW 20', "Hallo Anna,\nder Plan steht.");
            unset($service); // beendet die gehaltene Verbindung (QUIT)
        } finally {
            foreach ($leitungen as $leitung) {
                fclose($leitung);
            }
            proc_close($prozess);
        }

        $this->assertTrue($ergebnis['success'], $ergebnis['error'] ?? '');
        $mail = (string)file_get_contents($empfangen);
        unlink($empfangen);
        $this->assertStringContainsString('MAIL FROM:<dienstplan@example.org>', $mail);
        $this->assertStringContainsString('RCPT TO:<anna@example.org>', $mail);
        $this->assertStringContainsString('Subject: =?UTF-8?', $mail, 'Umlaute im Betreff sind kodiert');
        $this->assertStringContainsString('der Plan steht.', quoted_printable_decode($mail));
        $this->assertStringContainsString('X-Mailer: PHPMailer ' . \PHPMailer\PHPMailer\PHPMailer::VERSION, $mail);
    }
}
