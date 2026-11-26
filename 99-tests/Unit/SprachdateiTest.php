<?php
/**
 * Language files (api/lang/de/*.php): every key in the code exists (passed to
 * t('…') or listed before the call), and every text is used. Keys are written
 * out in full (no keys built at runtime), so the check can find them.
 */

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class SprachdateiTest extends TestCase
{
    private const WURZEL = __DIR__ . '/../..';

    /** @return array<string, string> key => text */
    private function texte(): array
    {
        $texte = [];
        foreach (glob(self::WURZEL . '/api/lang/de/*.php') as $datei) {
            $bereich = basename($datei, '.php');
            $inhalt = require $datei;
            $this->assertIsArray($inhalt, "$bereich.php liefert kein Array");
            foreach ($inhalt as $schluessel => $text) {
                $this->assertIsString($text, "$bereich.$schluessel");
                $texte["$bereich.$schluessel"] = $text;
            }
        }
        return $texte;
    }

    /**
     * Keys in the code: with $nurAufrufe only those passed directly to t('…'),
     * otherwise every quoted string that looks like a key (also keys picked
     * from a list before the call).
     *
     * @return array<string, list<string>> key => places of use
     */
    private function verwendungen(bool $nurAufrufe = true): array
    {
        $dateien = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::WURZEL . '/api'));
        $treffer = [];
        $oberflaeche = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::WURZEL . '/public'));
        $quellen = array_merge(iterator_to_array($dateien), iterator_to_array($oberflaeche), array_map(fn($p) => new \SplFileInfo($p), array_merge(
            glob(self::WURZEL . '/tools/setup.php'),
            glob(self::WURZEL . '/exports/*.php')
        )));
        foreach ($quellen as $datei) {
            if (!in_array($datei->getExtension(), ['php', 'js', 'html'], true) || str_contains($datei->getPathname(), '/lang/')
                || str_contains($datei->getPathname(), '/js/lib/')) {
                continue;
            }
            // Aufrufe t()/tHtml()/t_html() und Markierungen data-i18n(-…)="…" in Seiten
            $muster = $nurAufrufe
                ? "/(?:\\b(?:t|tHtml|t_html)\\(\\s*'|data-i18n(?:-[a-z-]+)?=\")([a-z0-9_]+\\.[a-z0-9_.]+)['\"]/"
                : "/['\"]([a-z0-9_]+\\.[a-z0-9_.]+)['\"]/";
            preg_match_all($muster, file_get_contents($datei->getPathname()), $m);
            foreach ($m[1] as $schluessel) {
                $treffer[$schluessel][] = basename($datei->getPathname());
            }
        }
        return $treffer;
    }

    public function testJederVerwendeteSchluesselHatEinenText(): void
    {
        $fehlend = array_diff_key($this->verwendungen(), $this->texte());
        $this->assertSame([], array_map(fn($orte) => implode(', ', array_unique($orte)), $fehlend));
    }

    public function testAuchSchluesselInListenHabenEinenText(): void
    {
        $bereiche = array_map(fn($datei) => basename($datei, '.php'), glob(self::WURZEL . '/api/lang/de/*.php'));
        // Gleich aussehende Zeichenketten, die keine Schlüssel sind: Tabelle.Spalte im SQL, Dateinamen
        $keineSchluessel = ['employees.id', 'absences.start_date', 'messages.created_at'];
        $kandidaten = array_filter(array_keys($this->verwendungen(false)),
            fn($schluessel) => in_array(explode('.', $schluessel)[0], $bereiche, true) && !in_array($schluessel, $keineSchluessel, true)
                && !preg_match('/\\.(html|js|php|css|svg)$/', $schluessel));
        $this->assertSame([], array_values(array_diff($kandidaten, array_keys($this->texte()))));
    }

    public function testJederTextWirdVerwendet(): void
    {
        $unbenutzt = array_keys(array_diff_key($this->texte(), $this->verwendungen(false)));
        $this->assertSame([], $unbenutzt);
    }

    /** Eigenständige Seiten behalten den deutschen Text als Vorgabe; er muss dem in der Sprachdatei gleichen */
    public function testVorgabetexteDerSeitenGleichenDerSprachdatei(): void
    {
        $texte = $this->texte();
        $abweichend = [];
        foreach (glob(self::WURZEL . '/public/*.html') as $seite) {
            preg_match_all('/<([a-z0-9]+)[^>]*\\sdata-i18n="([a-z0-9_.]+)"[^>]*>(.*?)<\\/\\1>/s', file_get_contents($seite), $m, PREG_SET_ORDER);
            foreach ($m as [, , $schluessel, $inhalt]) {
                $vorgabe = trim(preg_replace('/\\s+/', ' ', html_entity_decode($inhalt, ENT_QUOTES, 'UTF-8')));
                if (($texte[$schluessel] ?? null) !== $vorgabe) {
                    $abweichend[] = basename($seite) . ": $schluessel";
                }
            }
        }
        $this->assertSame([], $abweichend);
    }

    public function testPlatzhalterWerdenErsetzt(): void
    {
        $this->assertSame('3 Schicht(en) im Dienstplan', t('areas.in_use_shifts', ['count' => 3]));
        $this->assertSame('gibt.es.nicht', t('gibt.es.nicht'));
        // Ein Wert, der selbst einen Platzhalter enthält, wird nicht noch einmal ersetzt
        $this->assertSame('{count} Schicht(en) im Dienstplan', t('areas.in_use_shifts', ['count' => '{count}']));
        $this->assertSame('Der Bereich wird noch verwendet: {count}. Bitte diese zuerst löschen oder einem anderen Bereich zuordnen.',
            t('areas.in_use', ['reasons' => '{count}', 'count' => 'geheim']));
    }
}
