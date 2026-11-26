<?php
/**
 * Secrets without plain text in the database or in addresses: display tokens, display sessions, calendar subscriptions, the team link and password
 * reset tokens are stored only as their hash (Auth::tokenHash). The plain token
 * is in the answer that creates it and nowhere else; display and reset tokens
 * travel in the fragment, not in the query.
 */

declare(strict_types=1);

namespace Tests\Security;

use Tests\Support\ControllerAntwort;
use Tests\Support\EingabeSetzen;
use Tests\TestCase;

class TokenHashTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_SERVER['REMOTE_ADDR'] = '192.168.1.70';
        $_SERVER['REQUEST_METHOD'] = 'POST';
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_DISPLAY_SESSION'], $_GET['token']);
        parent::tearDown();
    }

    private function rufe(string $klasse, string $aktion, array $input = [], array $params = []): ControllerAntwort
    {
        $controller = match ($klasse) {
            'display_admin' => new class($this->db) extends \DisplayAdminController { use EingabeSetzen; },
            'display' => new class($this->db) extends \DisplayController { use EingabeSetzen; },
            'calendar' => new class($this->db) extends \CalendarController { use EingabeSetzen; },
            'team_link' => new class($this->db) extends \TeamLinkController { use EingabeSetzen; },
            'auth' => new class($this->db) extends \AuthController { use EingabeSetzen; },
        };
        $controller->setInput($input);
        return $this->antwort(fn() => $controller->$aktion($params));
    }

    // Display

    public function testDisplayTokenIsStoredAsHashAndShownOnlyOnCreation(): void
    {
        $this->alsBenutzer($this->createAdmin());
        $neu = $this->rufe('display_admin', 'createToken', ['name' => 'Pausenraum'])->nutzdaten();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $neu['token']);
        $this->assertStringEndsWith('/display.html#token=' . $neu['token'], $neu['url']);
        $this->assertSame([\Auth::tokenHash($neu['token'])], $this->db->query("SELECT token FROM display_tokens")->fetchAll(\PDO::FETCH_COLUMN));

        $liste = $this->rufe('display_admin', 'getTokens')->nutzdaten();
        $this->assertSame($neu['id'], $liste[0]['id']);
        $this->assertArrayNotHasKey('token', $liste[0]);
        $this->assertStringNotContainsString($neu['token'], json_encode($liste));
    }

    public function testDisplaySessionIsStoredAsHash(): void
    {
        $this->alsBenutzer($this->createAdmin());
        $token = $this->rufe('display_admin', 'createToken', ['name' => 'Pausenraum'])->nutzdaten()['token'];

        $anmeldung = $this->rufe('display', 'authenticate', ['token' => $token]);
        $this->assertSame(200, $anmeldung->status);
        $sitzung = $anmeldung->nutzdaten()['session_token'];
        $this->assertSame([\Auth::tokenHash($sitzung)], $this->db->query("SELECT session_token FROM display_sessions")->fetchAll(\PDO::FETCH_COLUMN));

        $_SERVER['HTTP_X_DISPLAY_SESSION'] = $sitzung;
        $this->assertSame(200, $this->rufe('display', 'getData')->status);
        // The stored hash itself is no session
        $_SERVER['HTTP_X_DISPLAY_SESSION'] = \Auth::tokenHash($sitzung);
        $this->assertSame(401, $this->rufe('display', 'getData')->status);
    }

    public function testDisplayTokenInTheQueryIsIgnored(): void
    {
        $this->alsBenutzer($this->createAdmin());
        $_GET['token'] = $this->rufe('display_admin', 'createToken', ['name' => 'Pausenraum'])->nutzdaten()['token'];

        $this->assertSame(400, $this->rufe('display', 'authenticate')->status);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM display_sessions")->fetchColumn());
    }

    // Calendar subscription

    public function testCalendarTokenIsStoredAsHashAndShownOnlyOnCreation(): void
    {
        $ma = $this->createMitarbeiter('Anna');
        $this->db->prepare("UPDATE employees SET calendar_feed_allowed = 1 WHERE id = ?")->execute([$ma['id']]);
        $this->alsBenutzer(['id' => 'u-anna', 'username' => 'anna', 'role' => 'employee', 'employee_id' => $ma['id']]);

        $this->assertSame(['active' => false, 'created_at' => null, 'last_access' => null], $this->rufe('calendar', 'getEmployeeTokenStatus')->nutzdaten());

        $url = $this->rufe('calendar', 'createEmployeeToken')->nutzdaten()['url'];
        $this->assertSame(1, preg_match('#/api\.php/calendar/([0-9a-f]{64})\.ics$#', $url, $treffer));
        $token = $treffer[1];
        $this->assertSame([\Auth::tokenHash($token)], $this->db->query("SELECT token FROM calendar_tokens WHERE active = 1")->fetchAll(\PDO::FETCH_COLUMN));

        $status = $this->rufe('calendar', 'getEmployeeTokenStatus')->nutzdaten();
        $this->assertTrue($status['active']);
        $this->assertStringNotContainsString($token, json_encode($status));

        $this->assertSame(200, $this->rufe('calendar', 'getICSFeed', [], ['token' => "$token.ics"])->status);
        $this->assertSame(404, $this->rufe('calendar', 'getICSFeed', [], ['token' => \Auth::tokenHash($token) . '.ics'])->status);

        // A new address replaces the old one
        $this->rufe('calendar', 'createEmployeeToken');
        $this->assertSame(404, $this->rufe('calendar', 'getICSFeed', [], ['token' => "$token.ics"])->status);
    }

    // Team link

    public function testTeamLinkIsStoredAsHashAndShownOnlyOnCreation(): void
    {
        $this->alsBenutzer($this->createAdmin());
        $this->assertSame(['active' => false], $this->rufe('team_link', 'getLink')->nutzdaten());

        $token = $this->rufe('team_link', 'renewLink')->nutzdaten()['token'];
        $this->assertSame(\Auth::tokenHash($token), $this->storedSetting('general', 'team_link_token'));
        $this->assertSame(['active' => true], $this->rufe('team_link', 'getLink')->nutzdaten());

        $_SERVER['REQUEST_METHOD'] = 'POST';
        // The token comes only from the request body, never from the path
        $this->assertSame(200, $this->rufe('team_link', 'publicWeek', ['token' => $token])->status);
        $this->assertSame(404, $this->rufe('team_link', 'publicWeek', [], ['token' => $token])->status);
        $this->assertSame(404, $this->rufe('team_link', 'publicWeek', ['token' => \Auth::tokenHash($token)])->status);
    }

    // Password reset

    public function testResetTokenIsCheckedOnlyFromTheBody(): void
    {
        $_GET['token'] = 'irgendwas';
        $antwort = $this->rufe('auth', 'validateResetToken');
        $this->assertSame(400, $antwort->status);
        $this->assertSame(t('auth.token_missing'), $antwort->fehler());
    }

    public function testResetMailCarriesTheTokenInTheFragment(): void
    {
        $empfangen = tempnam(sys_get_temp_dir(), 'ownshift-smtp-');
        $prozess = proc_open([PHP_BINARY, BASE_PATH . '/99-tests/Support/smtp-attrappe.php', $empfangen],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $leitungen);
        $this->assertIsResource($prozess);
        $port = (int)substr(strrchr(trim((string)fgets($leitungen[1])), ':'), 1);
        \Settings::save($this->db, 'mail', [
            'enabled' => '1', 'host' => '127.0.0.1', 'port' => (string)$port, 'encryption' => 'none',
            'from_email' => 'dienstplan@example.org', 'from_name' => 'Test',
        ]);
        \Settings::save($this->db, 'general', ['app_url' => 'https://plan.example.org']);
        $this->db->exec("INSERT INTO users (id, username, email, password_hash, role) VALUES ('u-rita', 'rita', 'rita@example.org', 'x', 'employee')");

        try {
            (new \Auth($this->db))->requestPasswordReset('rita');
        } finally {
            foreach ($leitungen as $leitung) {
                fclose($leitung);
            }
            proc_close($prozess);
        }

        $mail = (string)file_get_contents($empfangen);
        unlink($empfangen);
        $this->assertSame(1, preg_match('#https://plan\.example\.org/reset-password\.html\#token=([0-9a-f]{64})#', $mail, $treffer), $mail);
        $this->assertStringNotContainsString('reset-password.html?token=', $mail);
        $this->assertSame([\Auth::tokenHash($treffer[1])], $this->db->query("SELECT token FROM password_reset_tokens")->fetchAll(\PDO::FETCH_COLUMN));

        $this->assertSame(['username' => 'rita'], $this->rufe('auth', 'validateResetToken', ['token' => $treffer[1]])->nutzdaten());
    }
}
