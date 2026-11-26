# OwnShift - Betreiberhandbuch

**Gilt für:** OwnShift ab Version 1.0.0
**Zielgruppe:** Administrator bzw. IT-Verantwortliche des Betreibers

Dieses Handbuch liegt jedem Installations- und Update-Paket im Ordner `docs/` bei, zusammen mit dem Benutzerhandbuch `HANDBUCH.md`. Der Ordner ist wie `api/` oder `data/` vom Web aus gesperrt. Die Installation beschreibt die README im Quelltext von OwnShift (englisch), Updates Abschnitt 4 dieses Handbuchs.

Die Hinweise zu Datenschutz und Recht beschreiben, was die Software tut. Sie sind ohne Gewähr und keine Rechtsberatung; ob der eigene Betrieb damit seine Pflichten erfüllt, prüft der Betreiber selbst.

---

## 1. Datenschutz & Löschverantwortung

### 1.1 Verantwortlichkeiten

Der **Betreiber** ist datenschutzrechtlich Verantwortlicher im Sinne von Art. 4 Nr. 7 DSGVO. Die Software stellt die technischen Mittel zur Verfügung, die organisatorische Umsetzung obliegt dem Betreiber.

### 1.2 Personenbezogene Daten in OwnShift

| Datenkategorie | Beispiele | Speicherort |
|---|---|---|
| Stammdaten | Name, E-Mail, Geburtsdatum, Wochenstunden, Arbeitstage, Jahresurlaub, Bereiche, Schichtleitung ja/nein | `employees`, `employee_areas` |
| Qualifikationen | Qualifikationen je Mitarbeiter mit Ablaufdatum | `employee_qualifications` |
| Verfügbarkeiten | Regeln, wann jemand (nicht) arbeiten kann, mit Beschreibung | `availability_rules` |
| Pools | Zugehörigkeit zu Wochenend- und Nachtschicht-Pools | `area_pools` |
| Benutzerkonten | Benutzername, E-Mail, Rolle, verantwortete Bereiche, Passwort (nur als Hash), letzte Anmeldung, Zähler fehlgeschlagener Anmeldungen und Sperre, 2FA-Geheimnis (verschlüsselt) | `users`, `user_areas` |
| Backup-Codes | Backup-Codes der Zwei-Faktor-Anmeldung (nur als Hash) | `user_backup_codes` |
| Dienstplandaten | Schichtzuweisungen, Wochenplanung, wer eine Woche freigegeben hat | `shifts`, `assignments`, `week_releases` |
| Änderungen am Plan | Änderungen an freigegebenen Wochen: betroffene Person, alter und neuer Wert, wer geändert hat | `schedule_changes` |
| Abwesenheiten und Urlaubsanträge | Urlaub, Abwesend-Einträge, Anträge mit Status und Notiz, wer beantragt und entschieden hat | `absences` |
| Betriebsferien und Urlaubssperren | betroffene Mitarbeiter, wer sie angelegt hat | `company_holidays`, `company_holiday_employees`, `leave_blackouts` |
| Kontingente | Urlaubsansprüche pro Jahr | `leave_allowances` |
| Kommunikation | Ankündigungen und Notizen (Text kann Namen enthalten, mit Verfasser), Lesebestätigungen, Zu- und Absagen zu Events | `messages`, `message_reads`, `event_responses` |
| Audit-Log | Wer hat wann was geändert, mit IP-Adresse und Browserkennung | `audit_log` |
| Sitzungen | Login-Tokens und Export-Tokens (nur als Hash), dazu IP-Adresse und Browserkennung der Anmeldung | `user_sessions`, `export_tokens` |
| Passwort-Reset | Reset-Tokens (nur als Hash) mit Benutzer, Ablauf und Verwendung | `password_reset_tokens` |
| Zugänge ohne Anmeldung | Tokens für Kalender-Abo, Wandanzeige und Team-Link (als Hash) sowie die Display-PIN (im Klartext), Sitzungen der Wandanzeige (als Hash, mit Benutzer bei Anmeldung per Passwort) | `calendar_tokens`, `display_tokens`, `display_sessions`, `settings` |
| Fehlversuche | IP-Adresse und Zeitpunkt fehlgeschlagener Anmeldungen, bei falschen Passwörtern in einer angemeldeten Sitzung (Passwort ändern) die Benutzer-ID; bei 2FA-Codes Benutzer und IP-Adresse | `login_attempts`, `two_factor_attempts` |
| Vorlagenläufe | wer eine Schichtvorlage angewendet hat | `shift_template_runs` |

### 1.3 Löschkonzept

**Automatisch gelöscht:**
- Abgelaufene Sitzungen, Export-Tokens und Passwort-Reset-Tokens (bei jeder Anmeldung)
- Fehlversuche bei der Anmeldung nach einem Tag (aufgeräumt bei der nächsten Prüfung, etwa der nächsten Anmeldung); Fehlversuche bei 2FA-Codes nach einem Tag (aufgeräumt bei der nächsten Code-Eingabe), die eines Benutzers sofort nach seiner nächsten richtigen Code-Eingabe
- Audit-Log-Einträge jenseits der Aufbewahrungsfrist (täglich, auch wenn das Protokoll ausgeschaltet ist)

**Manuell über System > Datenpflege:**
- Dienstpläne älter als X Monate (Schichten vergangener Wochen samt Zuweisungen; Schicht- und Wochenvorlagen bleiben)
- Abwesenheiten älter als X Monate
- Urlaubskontingente abgelaufener Jahre
- Nachrichten
- Änderungsprotokoll der Freigaben

**Wichtig:** Das Audit-Log wird nicht von der Datenbereinigung erfasst. Es hat eine eigene Aufbewahrungsfrist (Standard: 36 Monate): Einträge jenseits der Frist löscht OwnShift täglich automatisch, zusätzlich ist unter System > Protokoll eine gezielte Bereinigung möglich. Jede Bereinigung wird selbst im Audit-Log protokolliert; diese Einträge bleiben.

**Was die Löschfunktionen nicht erreichen:**
- Sicherungen: Die Sicherungen vor Updates in `data/backups/` (die letzten fünf) und heruntergeladene Sicherungen enthalten gelöschte Personen weiter. Sie müssen nach eigenen Fristen gelöscht werden.
- `logs/php-errors.log` und `logs/api-errors.log` können E-Mail-Adressen und Benutzernamen enthalten (z. B. bei fehlgeschlagenem Mailversand). Sie werden nur nach Größe rotiert, nicht nach Alter gelöscht.
- Nach dem Löschen einer Person bleiben Audit-Einträge ohne ihren Namen sowie Benutzernamen in Feldern anderer Datensätze (z. B. wer eine Woche freigegeben oder eine Nachricht erstellt hat).

### 1.4 Mitarbeiter löschen vs. anonymisieren

| Aktion | Auswirkung |
|---|---|
| **Deaktivieren** | Mitarbeiter nicht mehr planbar, Daten bleiben erhalten |
| **Anonymisieren** | Name wird durch einen Platzhalter („Anonymisiert_…“) ersetzt, E-Mail und Geburtsdatum gelöscht, Benutzerkonto deaktiviert. Gelöscht werden außerdem alle Abwesenheiten, Urlaubskontingente, Verfügbarkeiten und Regeln, Kalender-Tokens, Rückmeldungen zu Events und Pool-Zugehörigkeiten. Es bleiben nur die Schichtzuweisungen für Auswertungen. Wer Abwesenheiten oder Urlaubskonten aufbewahren muss, exportiert sie vorher |
| **Löschen** | Mitarbeiter und alle verknüpften Daten (Zuweisungen, Abwesenheiten, Kontingente, Benutzerkonto u. a.) werden entfernt |

**Empfehlung:** Ausgeschiedene Mitarbeiter zuerst **deaktivieren**, nach Ablauf der Aufbewahrungsfrist **anonymisieren** oder **löschen**. Bei Löschung gehen alle historischen Planungsdaten unwiederbringlich verloren.

### 1.5 Aufbewahrungsfristen (Empfehlung)

| Datenart | Empfohlene Frist | Einstellung |
|---|---|---|
| Dienstpläne, Abwesenheiten, Urlaubskontingente und weitere Planungsdaten | 24 Monate | Eine gemeinsame Frist unter **System > Datenpflege** (6 bis 120 Monate, ab Werk 24) |
| Audit-Log | 36 Monate | Eigene Frist unter **System > Protokoll** (6 bis 120 Monate) |
| Personenstammdaten | Bis Löschung/Anonymisierung | Manuell |

**Hinweis:** Der Betreiber ist verantwortlich für die Festlegung und Dokumentation der Aufbewahrungsfristen gemäß seiner betrieblichen Anforderungen und geltenden Gesetze.

---

## 2. Datenpflege-Anleitung

### 2.1 Regelmäßige Datenbereinigung

1. Navigieren zu **System > Datenpflege**
2. **Aufbewahrungsfrist** prüfen/anpassen (ab Werk 24 Monate)
3. **Vorschau laden** zeigt die betroffenen Datensätze je Kategorie
4. Optional: **Betroffene Daten exportieren (CSV)** als Archiv der zu löschenden Daten
5. Optional: **Backup herunterladen** (empfohlen)
6. **Ausgewählte Daten bereinigen** klicken und die Sicherheitsabfrage mit „BEREINIGEN“ bestätigen

**Empfohlener Rhythmus:** Halbjährlich oder jährlich

**Bekannte Einschränkung:** Gelöschter Urlaub bleibt im Urlaubskonto als genommen erhalten, aufgeteilt in Tage vor und nach dem Verfall des Übertrags, und zwar nach dem Verfallsdatum zum Zeitpunkt der Bereinigung. Wird das Verfallsdatum dieses Jahres danach von Hand verschoben, ändert sich diese Aufteilung nicht mit.

### 2.2 Automatische Erinnerung

Das System zeigt Admins einen Hinweis-Banner, wenn alte Daten die konfigurierte Aufbewahrungsfrist überschreiten. Wird er weggeklickt, erscheint er frühestens nach 24 Stunden wieder.

### 2.3 Audit-Log-Bereinigung

Das Audit-Log hat eine **separate** Aufbewahrungsfrist (System > Protokoll). Löschungen im Audit-Log werden selbst protokolliert und diese Meta-Einträge werden NIE gelöscht.

---

## 3. Sicherung und Wiederherstellung

### 3.1 Backup erstellen

**Option A - Über die Admin-UI:**
1. **System > Backup** > **Backup herunterladen**
2. Die `.db`-Datei wird als Download bereitgestellt

**Option B - Über das Dateisystem:**
1. `data/dienstplan.db` zusammen mit `data/dienstplan.db-wal` kopieren (falls vorhanden; die WAL-Datei enthält die jüngsten Änderungen)
2. Am besten zu einer Zeit, in der niemand arbeitet

**Schlüsseldateien einmal mitsichern:** `.2fa-key` und `.smtp-key` im Installationsverzeichnis (siehe 5.1) sind in keinem Datenbank-Backup enthalten (versteckte Dateien, im FTP-Programm ggf. einblenden). Sie entstehen bei der ersten Nutzung von 2FA bzw. SMTP und ändern sich danach nicht. Fehlen sie nach einer Wiederherstellung auf einem neuen Server, erzeugt OwnShift keine neuen, solange damit verschlüsselte Daten vorhanden sind: Codes aus Authenticator-Apps werden mit einer Fehlermeldung abgelehnt (Anmeldung nur noch mit Backup-Codes), der Mailversand meldet den fehlenden Schlüssel, und Administratoren sehen nach der Anmeldung eine Warnung (siehe 5.1). Ist `.2fa-key` vorhanden, aber leer, unvollständig (nicht genau 64 Hex-Zeichen) oder nicht lesbar, benutzt OwnShift sie nicht: Die Anmeldung mit Code aus der App meldet den Fehler, Backup-Codes gelten weiter; die gesicherte Datei zurücklegen. Werden die Schlüssel über Umgebungsvariablen gesetzt, diese entsprechend dokumentieren.

**Option C - Automatisch vor Migrations (Updates):**
- Vor jedem Datenbank-Update legt der Update-Assistent automatisch ein Backup unter `data/backups/` an (die letzten fünf bleiben erhalten)
- Im Update-Assistenten kann das Backup zusätzlich heruntergeladen werden

### 3.2 Wiederherstellungstest

**Ziel:** Sicherstellen, dass im Ernstfall ein Backup wiederhergestellt werden kann.

**Ablauf:**

1. **Backup erstellen** (wie oben beschrieben)
2. **Testumgebung vorbereiten:**
   - Neuen Ordner erstellen
   - Neuinstallations-Paket von OwnShift hochladen
   - Backup-Datei als `data/dienstplan.db` einfügen
   - Gesicherte `.2fa-key` und `.smtp-key` ins Installationsverzeichnis legen
3. **Testserver starten:**
   ```
   php -S localhost:8080 -t public
   ```
4. **Prüfungen durchführen:**
   - [ ] Login mit Admin-Account funktioniert (bei 2FA mit einem Code aus der App)
   - [ ] Mitarbeiter-Liste vollständig
   - [ ] Dienstpläne der letzten Wochen vorhanden
   - [ ] Urlaubsanträge und Kontingente korrekt
   - [ ] Audit-Log enthält Einträge
5. **Ergebnis dokumentieren:**
   - Datum des Tests
   - Backup-Datum
   - Ergebnis (OK / Probleme)
   - Dauer des Wiederherstellungsprozesses

**Empfohlener Rhythmus:** Einmal jährlich

### 3.3 Notfall-Wiederherstellung (Produktion)

1. **Zugriff sperren:** In der `.htaccess` im Hauptverzeichnis (zeigt die Domain auf `public/`, in `public/.htaccess`) ganz oben die Zeile `Require ip 203.0.113.10` mit Ihrer eigenen öffentlichen IP-Adresse einfügen. Dann erreicht nur noch Ihr Anschluss OwnShift. Ohne feste eigene Adresse stattdessen `Require all denied`; das sperrt auch Sie aus, bis Sie die Zeile in Schritt 4 entfernen
2. **Aktuelle defekte DB sichern:** `data/dienstplan.db` → `data/dienstplan_defekt_DATUM.db`
3. **Backup einspielen:** `data/dienstplan.db-wal` und `data/dienstplan.db-shm` der defekten Datenbank ebenfalls wegverschieben (sonst kann SQLite sie auf das Backup anwenden und es beschädigen), dann die Backup-Datei als `data/dienstplan.db` kopieren. Auf einem neuen Server zusätzlich `.2fa-key` und `.smtp-key` zurücklegen
4. **Browser aufrufen** (bei `Require all denied` die Zeile vorher entfernen): Bei ausstehenden Migrationen erscheint die Update-Seite
5. **Funktionstest** durchführen (Login, Daten prüfen)
6. **Sperre aufheben:** die in Schritt 1 eingefügte Zeile wieder entfernen, falls noch vorhanden

---

## 4. Update-Prozess

1. Update-Paket per FTP hochladen (vorhandene Dateien überschreiben), die Datei `api/config/version.php` zuletzt: An ihr erkennen geöffnete Seiten das Update und bieten das Neuladen an, das Display lädt von selbst neu. Datenbank und Sicherungen in `data/` bleiben unberührt; das Paket bringt dort nur `.htaccess` und die Prüfdatei `schutz-pruefung.txt` mit, die mit hochgeladen werden sollen (ohne sie kann OwnShift nicht vor einem offenen Datenverzeichnis warnen). Die Schlüsseldateien `.2fa-key` und `.smtp-key` sind nicht im Paket und bleiben erhalten. **Achtung:** Das Paket ersetzt alle mitgelieferten `.htaccess`-Dateien (im Hauptverzeichnis, in `public/`, `public/uploads/`, `data/` u. a.). Wer dort eigene Zeilen ergänzt hat (z. B. `SetEnv`, eine Weiterleitung auf HTTPS oder einen Zugriffsschutz), sichert sie vor dem Hochladen und trägt sie danach wieder ein
2. Als Admin anmelden: Bei ausstehenden Datenbank-Änderungen öffnet sich der Update-Assistent
3. Update starten; vorher wird automatisch ein Backup angelegt
4. Danach kurzer Funktionstest (Anmeldung, Planung, Mitarbeiterliste)

Manche Updates beenden alle Sitzungen, alle Benutzer melden sich dann einmal neu an. Das steht jeweils im Änderungsprotokoll („Was ist neu?").

Bis das Update ausgeführt ist, beantwortet die API keine fachlichen Anfragen. Alle anderen sehen einen Wartungshinweis; nur Admins können das Update ausführen, weil der Assistent vorher eine vollständige Datensicherung herunterlädt.

---

## 5. Sicherheitskonfiguration

### 5.1 Schlüssel für die Verschlüsselung

OwnShift verwendet zwei Verschlüsselungsschlüssel:

| Schlüssel | Zweck | Datei | Umgebungsvariable |
|---|---|---|---|
| SMTP-Key | E-Mail-Passwort verschlüsseln | `.smtp-key` | `OWNSHIFT_SMTP_KEY` |
| 2FA-Key | TOTP-Secrets verschlüsseln | `.2fa-key` | `OWNSHIFT_2FA_KEY` |

**Standard: Schlüsseldateien.** Ohne weitere Einstellung legt OwnShift die Dateien beim ersten Einrichten von 2FA bzw. beim ersten Speichern eines SMTP-Passworts im Programmordner an (neben `public/`, nicht im Web-Verzeichnis, zusätzlich per `.htaccess` gesperrt). Kein Update-Paket enthält oder überschreibt sie. Für übliches Webhosting ist nichts weiter zu tun, außer die Dateien einmal mitzusichern (3.1).

**Optional: Umgebungsvariablen.** Sie halten die Schlüssel ganz aus dem Programmordner heraus. Setzen Sie sie nur dort, wo kein Update sie überschreibt: in der Server- bzw. vHost-Konfiguration oder in den Umgebungsvariablen bzw. PHP-Einstellungen des Hosting-Panels, **nicht** in der `.htaccess` des Programmordners. Das Update-Paket ersetzt alle mitgelieferten `.htaccess`-Dateien (Abschnitt 4); ein dort gesetzter Schlüssel wäre nach dem Update verschwunden.

```apache
# Beispiel für die vHost-Konfiguration (Apache):
SetEnv OWNSHIFT_SMTP_KEY "eigener-geheimer-schluessel"
SetEnv OWNSHIFT_2FA_KEY "eigener-geheimer-schluessel"
```

Ist die Umgebungsvariable gesetzt, gilt sie, und die Datei wird nicht benutzt. Wer von der Datei auf die Umgebungsvariable wechselt, übernimmt den Inhalt der Datei als Wert der Variable; ein anderer Wert macht die gespeicherten 2FA-Geheimnisse und das SMTP-Passwort unlesbar.

**Wenn ein Schlüssel fehlt:** Sind Daten mit einem Schlüssel verschlüsselt, der nicht mehr da ist (Datei nicht zurückgelegt, Umgebungsvariable entfallen), erzeugt OwnShift keinen neuen Schlüssel, sondern meldet den Fehler, und Administratoren sehen nach der Anmeldung eine Warnung. Anmeldungen mit 2FA gehen dann nur mit Backup-Codes. Abhilfe: gesicherte Datei zurücklegen bzw. Variable wieder setzen. Ist der Schlüssel verloren, die Zwei-Faktor-Anmeldung der betroffenen Benutzer zurücksetzen (sie richten sie danach neu ein) und das SMTP-Passwort neu eingeben.

### 5.2 Passwort-Policy

Passwörter müssen erfüllen:
- Mindestlänge (Standard: 8 Zeichen, konfigurierbar)
- Mindestens 1 Großbuchstabe, 1 Kleinbuchstabe, 1 Zahl und 1 Sonderzeichen
- Darf nicht dem Benutzernamen entsprechen oder ihn enthalten (bei Benutzernamen ab 4 Zeichen)

### 5.3 Session-Sicherheit

- Sitzungen laufen automatisch ab (konfigurierbar, Standard: 8 Stunden)
- Konto-Sperre nach 5 fehlgeschlagenen Anmeldungen für 15 Minuten (beides konfigurierbar unter System > Sicherheit). Die Sperre lässt sich von außen auslösen: Wer einen Benutzernamen kennt, kann das Konto mit falschen Passwörtern für die Sperrzeit blockieren. Das ist eine bewusste Abwägung zugunsten des Schutzes vor dem Durchprobieren von Passwörtern. Für Administratoren daher Benutzernamen wählen, die nicht öffentlich bekannt sind, und 2FA einschalten. Die Sperre endet nach Ablauf der Sperrzeit oder sobald das Passwort neu gesetzt wird (durch einen Administrator oder über „Passwort vergessen“)
- Zusätzlich höchstens 20 fehlgeschlagene Anmeldungen je IP-Adresse in 15 Minuten (Anmeldung und Display-Passwort zusammen); die Anmeldung am Display mit Benutzername und Passwort sperrt schon ab 10 Fehlversuchen in diesem gemeinsamen Zähler. Falsche Display-PINs, ungültige Team-Links und Anfragen für „Passwort vergessen“ haben je einen eigenen Zähler und sperren die Anmeldung nicht; die Display-PIN lässt höchstens 10 Fehlversuche in 15 Minuten und 30 am Tag je Adresse zu. Teilen sich viele Geräte eine Adresse (Firmennetz hinter einem Router, Display im selben Netz), sperren Fehlversuche einzelner Personen die Anmeldung für alle an diesem Anschluss, bis 15 Minuten ohne weitere Fehlversuche vergangen sind. Die Sperre je Konto gilt davon unabhängig
- Ein Passwortwechsel beendet alle anderen Sitzungen des Benutzers
- Alle Tokens (Sitzungen, Export, Passwort-Reset, Kalender-Abo, Wandanzeige und deren Sitzungen, Team-Link) liegen nur als SHA-256-Hash in der Datenbank; ihre Adressen sind deshalb nur beim Erzeugen sichtbar. Die Display-PIN steht im Klartext (Administratoren sehen sie in den Einstellungen): Wer eine Sicherung der Datenbank besitzt, kennt sie, bis sie geändert wird
- Das Sitzungstoken wird im Header `Authorization` übertragen, nicht als Cookie; dadurch greifen CSRF-Angriffe über fremde Seiten nicht
- Optional Zwei-Faktor-Anmeldung (TOTP) je Benutzer: jeder Code gilt nur einmal (auch der Code, der die Einrichtung bestätigt), höchstens 5 Fehlversuche in 15 Minuten; Abschalten und neue Backup-Codes verlangen Passwort und Code

### 5.4 Export-Sicherheit

- Export-Tokens sind kurzlebig (fest 300 Sekunden)
- An den Export gebunden: Ein Token gilt nur für den Export-Pfad, für den es angefordert wurde (z. B. `export/employees/2026/48`), und alle Adressen, die mit diesem Pfad beginnen, mit den Rechten des anfordernden Benutzers; innerhalb der Gültigkeit kann es mehrfach verwendet werden
- Ein Token in der URL gilt nur für Exporte (`/export/…`) und nur als Export-Token, nie als Sitzungstoken
- Display und Kalender-Abo haben eigene, widerrufbare Zugangs-Tokens
- Der Wochenplan-Link fürs Team (`woche.html#…`, Planung > Exportieren) zeigt den freigegebenen Plan ohne Anmeldung jedem, der den Link kennt: Schichtnamen und -zeiten, Bereiche und gekürzte Namen der Eingeteilten, keine Abwesenheiten. Der Betreiber entscheidet, ob und an wen er ihn gibt; **Neuen Link erzeugen** macht den bisherigen sofort ungültig (z. B. wenn jemand den Betrieb verlässt), **Abschalten** sperrt ihn ganz. Der geheime Teil steht im Fragment der Adresse und geht nur im Anfragekörper der Datenabfrage (`POST api.php/team-link/view`) an den Server; er erscheint deshalb nicht in Zugriffsprotokollen
- Alle anderen API-Aufrufe erfordern Header-basierte Authentifizierung

### 5.5 Webserver

- Nur `public/` ist vom Web erreichbar. Die übrigen Verzeichnisse (`api/`, `data/`, `logs/`, `migrations/` u. a.) sperren zusätzlich eigene `.htaccess`-Dateien, falls der Hoster die Umleitung im Hauptverzeichnis nicht ausführt.
- Getestet mit Apache 2.4 und PHP-FPM sowie dem eingebauten PHP-Server. Unter PHP-FPM/FastCGI reicht `public/.htaccess` den Authorization-Header an PHP weiter (`mod_rewrite` oder `mod_setenvif` nötig); ohne ihn endet jede Anfrage nach der Anmeldung mit „Nicht angemeldet“.
- Hochgeladene Dateien (Logo) werden mit einer eigenen Sicherheitsrichtlinie ausgeliefert und nicht als Skript ausgeführt.
- Die Content-Security-Policy in `public/.htaccess` erlaubt nur Skripte aus eigenen Dateien. Wer die Oberfläche anpasst, darf keine Inline-Skripte oder `onclick`-Attribute verwenden.
- Diese Richtlinie und die übrigen Sicherheits-Header (u. a. `X-Frame-Options`, `X-Content-Type-Options`, HSTS) setzt Apache nur mit `mod_headers`. Ohne das Modul läuft die App, aber ohne diese zweite Schutzschicht. Prüfen lässt es sich in den Entwicklerwerkzeugen des Browsers: Die Antwort auf `index.php` muss den Header `Content-Security-Policy` enthalten.
- Fehlerdetails (Meldung, Datei, Stacktrace) zeigt die API nur mit der Umgebungsvariable `APP_ENV=development`, sonst nur eine Fehler-ID, die im Fehlerprotokoll `logs/api-errors.log` steht. Weitere Meldungen (z. B. fehlgeschlagene Migrationen, Mailversand) stehen in `logs/php-errors.log`. Stacktraces enthalten keine Argumente, also auch keine Passwörter. Eine Datei `error_log`, die manche Hoster neben das Skript legen, ist per `.htaccess` gesperrt.
- Voraussetzung ist SQLite ab 3.24 mit JSON-Funktionen; `setup.php` prüft das vor der Einrichtung. Mit SQLite vor 3.27 kopiert die Sicherung vor einem Update die Datei und entfällt, solange eine andere Anfrage liest (der Assistent lädt vorher trotzdem eine Sicherung herunter).
- **Adresse für Links in E-Mails** (Einladungen, „Passwort vergessen“, Benachrichtigungen): OwnShift übernimmt sie bei der ersten Anmeldung eines Administrators aus der Adresse, unter der dessen Browser die Anwendung aufruft, nie aus Anfragen ohne Anmeldung (sonst ließe sich ein Link auf eine fremde Domain erzeugen). Ändern unter **System > E-Mail > Adresse für Links in E-Mails**, z. B. nach einem Umzug oder wenn die erste Anmeldung über eine interne Adresse lief. Leer gelassen, wird sie bei der nächsten Admin-Anmeldung neu übernommen.
- `setup.php` entfernt sich nach der Einrichtung selbst. Bitte direkt nach dem Hochladen aufrufen, bis dahin könnte jeder mit der Adresse den ersten Administrator anlegen.
- Wertet der Webserver die `.htaccess`-Dateien nicht aus und zeigt die Domain nicht auf `public/`, sind Datenbank, Sicherungen und Schlüssel von außen abrufbar. OwnShift fragt nach der Anmeldung eines Administrators die Prüfdatei `data/schutz-pruefung.txt` ab und warnt, wenn sie ausgeliefert wird. Die Prüfung ersetzt keinen eigenen Test (Aufruf von `…/data/dienstplan.db` im Browser muss scheitern).
- **Adresse des Besuchers:** Drosselung von Fehlversuchen, Freigabe der Display-PIN und Audit-Log verwenden nur die Absenderadresse der Verbindung (`REMOTE_ADDR`), nie Header wie `X-Forwarded-For`, die sich fälschen lassen. Hinter einem Reverse-Proxy, Load-Balancer oder CDN (z. B. Cloudflare) ist das die Adresse des Proxys: Dann teilen sich alle Besucher einen Zähler (Fehlversuche weniger Personen sperren die Anmeldung für alle), eine für die Display-PIN freigegebene Adresse gilt für alle Besucher und das Audit-Log zeigt nur die Proxy-Adresse. Abhilfe ist, die echte Adresse im Webserver aus den Headern vertrauenswürdiger Proxys zu übernehmen (Apache `mod_remoteip` mit `RemoteIPHeader` und `RemoteIPTrustedProxy`, nginx `set_real_ip_from` und `real_ip_header`, bei Cloudflare deren veröffentlichte Adressbereiche). Ist das nicht möglich, die Display-PIN nicht verwenden, sondern Display-Tokens.
- **IPv6:** Gezählt wird je vollständiger Adresse. Ein Anschluss mit IPv6 hat meist ein ganzes Netz (/64 oder größer) und kann ständig neue Adressen verwenden; die Drosselung je Adresse bremst Angreifer über IPv6 deshalb kaum. Den Schutz tragen dann die Sperre je Konto, die Passwort-Policy und 2FA. Umgekehrt wechseln Geräte mit Datenschutz-Adressen ihre IPv6-Adresse regelmäßig; eine für die Display-PIN freigegebene einzelne IPv6-Adresse kann dadurch ungültig werden (Display-Tokens verwenden).

### 5.6 Externe Verbindungen

OwnShift lädt nichts von fremden Servern in den Browser (keine CDNs, keine Schriften, keine Analyse, keine Telemetrie). Der Server selbst verbindet sich nur in zwei Fällen nach außen:

- **Feiertagsimport:** Auf Knopfdruck eines Administrators oder Planers ruft der Server `feiertage-api.de` ab (übertragen werden Jahr und Bundesland, sichtbar ist die Adresse des Servers; keine Personendaten). Dazu braucht PHP `allow_url_fopen` und ausgehendes HTTPS.
- **E-Mail:** Versand über den vom Betreiber eingetragenen SMTP-Server.

### 5.7 Lizenz und Link zum Quelltext

OwnShift steht unter der GNU Affero General Public License, Version 3 (AGPL-3.0, Text in `LICENSE`), und wird ohne Gewährleistung bereitgestellt. Die Weiterentwicklung erfolgt ohne Zusage: Es gibt keinen Support und keine zugesagten Fehlerbehebungen oder Termine. Für Betrieb, Updates und Sicherheit der eigenen Installation ist der Betreiber selbst verantwortlich.

Anmeldeseite, Fußzeile der Planungsoberfläche und des Update-Assistenten sowie das Mitarbeiterportal nennen die Lizenz und verlinken den Quelltext. Die Adresse steht unter **System > Branding > Adresse des Quelltexts** (Einstellung `general.source_url`). Ab Werk zeigt sie auf das unveränderte openOwnShift (`https://github.com/KOPFFREI-IT/openOwnShift`).

Wer OwnShift ändert und die geänderte Fassung anderen über das Netz bereitstellt (z. B. den eigenen Mitarbeitern oder einem Kunden), muss diesen Nutzern den Quelltext genau dieser Fassung anbieten (AGPL § 13). Dazu die geänderte Fassung veröffentlichen und ihre Adresse dort eintragen. Ein leeres Feld blendet den Link aus; das passt nur, wo die AGPL kein Angebot verlangt, etwa bei einer unveränderten Kopie. Der Name „OwnShift“ und der Zusatz „by KOPFFREI.IT“ sind nicht mitlizenziert; geänderte Fassungen bitte als geändert kennzeichnen.

---

## 6. DSGVO-Hinweise für den Betreiber

### 6.1 Abwesenheitstypen

OwnShift liefert standardmäßig den Typ "Abwesend" (nicht "Krank"). Der Betreiber kann eigene Abwesenheitstypen konfigurieren. Die Wandanzeige zeigt ab Werk nur die Namen der Abwesenden; mit **System > Display > Abwesende anzeigen > Mit Abwesenheitstyp** sieht jeder vor dem Bildschirm auch den Typ.

**Warnung:** Die Erfassung von Gesundheitsdaten (z. B. Typ „Krank“ oder „Krankmeldung“) kann Art. 9 DSGVO auslösen und eine Datenschutz-Folgenabschätzung (DSFA) erfordern. Der Betreiber ist verantwortlich für die DSGVO-Konformität der konfigurierten Typennamen.

### 6.2 Datenschutz-Folgenabschätzung (DSFA)

Ob eine DSFA erforderlich ist, hängt von der konkreten Nutzung ab und ist vom Betreiber zu prüfen, insbesondere wenn besondere Kategorien personenbezogener Daten verarbeitet werden (z. B. ein Typ „Krank“).

### 6.3 Auskunftsrecht (Art. 15 DSGVO)

Bei Auskunftsersuchen eines Mitarbeiters (eine Export-Funktion für alle Daten einer Person gibt es nicht):
1. Stammdaten aus dem Mitarbeiter-Dialog (Reiter Mitarbeiter)
2. Schichten über den Export "Mitarbeiter" (Planung) bzw. das Kalender-Abo
3. Abwesenheiten und Kontingente aus den Reitern Abwesenheiten und Urlaub
4. Audit-Log-Einträge unter System > Protokoll nach der Person filtern

---

*Dieses Handbuch ist Bestandteil der OwnShift-Dokumentation.*
