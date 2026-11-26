# OwnShift – Benutzerhandbuch

Stand: Version 1.0.0 (November 2026)

Dieses Handbuch beschreibt die Bedienung von OwnShift für Administratoren, Planer, Urlaubsverwalter und Mitarbeiter. Die Prüfungen zu Arbeitszeit, Pausen, Ruhezeiten und Urlaub sind Hinweise für die Planung und ersetzen keine arbeitsrechtliche Prüfung. Die Installation beschreibt die README im Quelltext (englisch); Updates, Datenschutz, Datensicherung und Betrieb stehen in `BETREIBERHANDBUCH.md`.

OwnShift besteht aus vier Oberflächen:

- **Planungsoberfläche** (`index.php`) für Administratoren, Planer und Urlaubsverwalter
- **Mitarbeiterportal** (`employee.html`) für alle Mitarbeiter
- **Display** (`display.html`) als Anzeige für einen Bildschirm im Betrieb
- **Wochenplan-Link** (`woche.html`) zeigt den freigegebenen Plan ohne Anmeldung (siehe 4.11)

Beschriftungen in **Fettschrift** entsprechen den Beschriftungen in der Oberfläche. Die Bezeichnung der Schichtleitung („Schichtleitung“, „SL“, „Schichtleitungen“) lässt sich unter **System > Rollen** ändern; Formulare zeigen dann die eigene Bezeichnung.

---

## 1. Anmelden und Konto

### Anmeldung

- **Benutzername oder E-Mail** und **Passwort** eingeben, dann **Anmelden**.
- **Angemeldet bleiben**: Die Anmeldung bleibt nach dem Schließen des Browsers erhalten. Ohne Haken endet sie mit dem Schließen des Browsers.
- Ist die Zwei-Faktor-Anmeldung (2FA) eingeschaltet, folgt ein zweites Feld **2FA-Code**. Dort den Code aus der Authenticator-App oder einen Backup-Code eingeben. Jeder Code gilt nur einmal.
- Nach mehreren fehlgeschlagenen Versuchen von derselben Adresse wird die Anmeldung für einige Minuten gesperrt. Die Meldung sagt nicht, ob Benutzername oder Passwort falsch war.
- Nach einer festgelegten Zeit (Einstellung unter **System > Sicherheit**, Standard 8 Stunden) endet die Sitzung und man muss sich neu anmelden.

### Passwort vergessen

Auf der Anmeldeseite **Passwort vergessen?** wählen und Benutzername oder E-Mail eingeben. Ist eine E-Mail-Adresse hinterlegt, kommt ein Link zum Setzen eines neuen Passworts. Führt eine Adresse zu mehreren Konten (z. B. aus älteren Daten), kommt keine Mail. Ohne eingerichteten E-Mail-Versand fehlt der Link auf der Anmeldeseite. In beiden Fällen setzt ein Administrator das Passwort neu (Mitarbeiter-Dialog, **🔑 Passwort**).

### Erzwungener Passwortwechsel

Wurde ein Konto mit „Passwort beim ersten Login ändern“ angelegt oder das Passwort vom Administrator zurückgesetzt, verlangt OwnShift nach der Anmeldung ein neues Passwort. Danach geht es direkt in die Anwendung. Ein Passwortwechsel beendet alle anderen Sitzungen des Benutzers.

### Wohin führt die Anmeldung?

| Rolle | Startseite |
|---|---|
| Administrator, Planer, Bereichsleitung | Planungsoberfläche, Reiter **Planung** |
| Urlaubsverwalter | Planungsoberfläche, Reiter **Urlaub** |
| Mitarbeiter | Mitarbeiterportal |

Ist ein Konto mit Planungsrechten zugleich mit einem Mitarbeiter verknüpft, zeigt die Kopfzeile der Planungsoberfläche **Zum Mitarbeiter-Portal**, das Portal umgekehrt **Zur Planung**.

### Mein Konto (Planungsoberfläche)

Ein Klick auf den eigenen Namen oben rechts öffnet **Mein Konto**:

- **Passwort ändern**: aktuelles Passwort, neues Passwort und Bestätigung.
- **Zwei-Faktor-Authentifizierung (2FA)**: einrichten (QR-Code scannen oder manuellen Schlüssel eintippen, dann Bestätigungscode eingeben), Backup-Codes neu erzeugen oder 2FA abschalten. Für neue Backup-Codes und zum Abschalten sind Passwort **und** ein aktueller Code aus der App (oder ein Backup-Code) nötig.
- **Angemeldete Geräte**: alle aktuell angemeldeten Sitzungen mit Gerät, Adresse, letzter Aktivität und Anmeldezeit. **Abmelden** beendet eine andere Sitzung, **Alle anderen abmelden** alle außer der aktuellen („Dieses Gerät“).

Mitarbeiter finden dieselben Funktionen im Portal unter **Mein Profil** (siehe Abschnitt 14).

### Datenbank-Update

Nach einem Programm-Update kann ein Datenbank-Update ausstehen. OwnShift leitet dann auf die Update-Seite um. Nur Administratoren können das Update dort starten; der Assistent lädt vorher eine vollständige Sicherung herunter (siehe `BETREIBERHANDBUCH.md`); alle anderen sehen einen Wartungshinweis, bis das Update erledigt ist.

---

## 2. Rollen

| Rolle | Wo | Was |
|---|---|---|
| **Administrator** | Planungsoberfläche | Alles, auch **System** (Einstellungen), Benutzerkonten ändern, Passwörter zurücksetzen, Mitarbeiter anonymisieren, Urlaubs-Einstellungen. |
| **Planer** | Planungsoberfläche | Planung, Berichte, Mitarbeiter, Bereiche, Abwesenheiten, Urlaub, Vorlagen, Regeln, Kommunikation. Kein Zugriff auf **System**. Kann neue Mitarbeiter mit Konto anlegen (nicht als Administrator), aber bestehende Konten nicht ändern. |
| **Urlaubsverwalter** | Planungsoberfläche, nur Reiter **Urlaub** | Urlaubsanträge und Stornierungen entscheiden, Kontingente anlegen und bearbeiten, Urlaubssperren pflegen. |
| **Bereichsleitung** | Planungsoberfläche, Reiter **Planung**, **Berichte**, **Mitarbeiter**, **Abwesenheiten**, **Urlaub** | Verantwortet die ihr zugeordneten Bereiche: Schichten planen und Mitarbeiter ihrer Bereiche einteilen, die Woche für ihre Bereiche freigeben, Urlaubsanträge ihrer Mitarbeiter entscheiden, Abwesenheiten eintragen, Mitarbeiter ihrer Bereiche bearbeiten (ohne Status und Jahresurlaub) und den Monatsbericht ihrer Bereiche sehen. Andere Bereiche sieht sie nicht. Vergeben wird die Rolle von Administratoren im Mitarbeiter-Dialog. |
| **Mitarbeiter** | Mitarbeiterportal | Eigene Schichten, Dienstplan freigegebener Wochen, eigene Abwesenheiten, Urlaubsanträge, Ankündigungen, Profil. |

Der Zugang zum Display ist davon getrennt (PIN, Kiosk-Token oder Anmeldung als Planer/Administrator, siehe Abschnitt 15).

---

## 3. Planungsoberfläche: Aufbau

### Kopfzeile

Links Logo und App-Name, daneben die Reiter:

**Planung**, **Berichte**, **Mitarbeiter**, **Bereiche**, **Abwesenheiten**, **Urlaub**, **Vorlagen**, **Regeln**, **Kommunikation** und das Zahnrad-Symbol **System**.

- **System** sehen nur Administratoren, **Berichte** auch Planer und Bereichsleitungen.
- Bereichsleitungen sehen **Planung**, **Berichte**, **Mitarbeiter**, **Abwesenheiten** und **Urlaub**.
- Urlaubsverwalter sehen nur **Urlaub**.
- Am Reiter **Urlaub** zeigt eine rote Zahl die offenen Anträge.

Rechts: eigener Name (öffnet **Mein Konto**), gegebenenfalls **Zum Mitarbeiter-Portal**, und **Abmelden**.

### Weitere Elemente

- Nach einem Update erscheint oben ein Hinweis **OwnShift wurde auf Version … aktualisiert!** mit dem Link **Was ist neu?**.
- Die Versionsnummer in der Fußzeile öffnet das Änderungsprotokoll.
- Ist die Aufbewahrungsfrist der Datenpflege überschritten, erinnert Administratoren ein Hinweis an die Bereinigung (siehe **System > Datenpflege**).

---

## 4. Planung

Hier entstehen die Schichten einer Kalenderwoche (KW) und werden mit Mitarbeitern besetzt. Schichten gehören immer zu einer bestimmten KW und einem Wochentag.

### 4.1 Woche und Tag wählen

- **Jahr** und **KW** über die Auswahlfelder oben, **Heute** springt zur aktuellen Woche.
- Die **KW-Leiste** zeigt alle Wochen des Jahres; die Farbe gibt an, wie weit die Woche besetzt ist. Die Pfeile ◀ ▶ blättern in der Leiste, an den Enden geht es ins Vor- bzw. Folgejahr.
- Die **Tageszeile** zeigt die sieben Tage der Woche, z. B. „Mo, 5.10 - 1/2“: 1 von 2 Schichten des Tages ist vollständig besetzt. Feiertage und Betriebsferien sind dort markiert.

### 4.2 Ansicht

- Ohne **Wochen-Modus** zeigt die Planung den in der Tageszeile gewählten Tag.
- Mit **Wochen-Modus** zeigt sie die ganze Woche. Der Knopf daneben (☰ / ▤) wechselt zwischen horizontaler Ansicht (Bereiche als Zeilen, Tage nebeneinander) und vertikaler Ansicht (Tage untereinander).
- Tagesnotizen, Wochennotizen und Termine aus **Kommunikation** erscheinen über den Schichten.

### 4.3 Filter (rechts in der Aktionsleiste)

- **Unterbesetzt**: nur Schichten, die nicht vollständig besetzt sind.
- **Ohne Schichtleitung**: nur Schichten, die eine Schichtleitung brauchen und keine haben.
- **Konflikte**: nur Schichten, bei denen ein zugewiesener Mitarbeiter abwesend ist.

In Klammern steht jeweils die Zahl der Treffer in den angezeigten Tagen und Bereichen. Ein Filter ohne Treffer ist ausgegraut und lässt sich nicht wählen.
- **Alle Bereiche**: Auswahl einzelner Bereiche, mit **Alle** und **Zurücksetzen**. Der Bereichsfilter gilt auch für die Wochenübersicht (4.9).

### 4.4 Schichtkarten

Jeder Bereich hat eine Karte in seiner Farbe. Eine Schicht zeigt Name, Zeit, Pausen und die Besetzung („MA: 1/2“, bei Bedarf „SL: 0/1“). Der Rahmen zeigt den Status: rot = niemand eingeteilt, orange = unter- oder überbesetzt bzw. Schichtleitung fehlt, grün = vollständig besetzt.

- **TEAM**: Für jeden benötigten Platz gibt es ein Auswahlfeld. Mitarbeiter auswählen = zuweisen, **×** = Zuweisung entfernen. Hinter dem Namen stehen Hinweise, z. B. ⛔ abwesend, 🚫 harte Einschränkung (Verfügbarkeitsregel, kein Arbeitstag, Feiertag, zwingende Qualifikation), ⏰ Zeitkonflikt mit einer anderen Schicht, ⚠️ nicht für den Bereich qualifiziert, 🔄 bereits in dieser Schicht. Für Team und Schichtleitung gilt dasselbe: Abwesenheit, fehlende zwingende Qualifikation und Zeitkonflikte (auch mit einer Nachtschicht des Vortags) sperren die Zuweisung; die Mitarbeiterauswahl bietet solche Personen gar nicht erst an. Kein vertraglicher Arbeitstag, Feiertag oder eine harte Verfügbarkeitsregel erlauben die Zuweisung nur als **Ausnahme** (z. B. Vertretung): Die Auswahl zeigt „nur als Ausnahme“, nach ausdrücklicher Bestätigung wird zugewiesen und die Ausnahme im Protokoll vermerkt. Alle anderen Hinweise lassen sich nach Rückfrage übergehen. Automatische Zuweisung, Schnellerstellung und das Kopieren einer Woche machen keine Ausnahmen. Bei Wochenendschichten stehen die Mitglieder des Wochenend-Pools oben, sortiert danach, wer am längsten nicht am Wochenende gearbeitet hat.
- **SCHICHTLEITUNG**: erscheint, wenn die Schicht eine Schichtleitung braucht. Auswahl wie beim Team.
- **⊕ Zeitvariante hinzufügen**: legt eine zeitlich verschobene Variante derselben Schicht an (z. B. 30 Minuten früher, eine Stunde länger, halbtags oder eigene Zeiten). Schicht und Varianten bilden eine Gruppe; die Gruppe hat eigene Knöpfe zum Bearbeiten, für weitere Varianten und zum Löschen der ganzen Gruppe.
- **✏️ Mitarbeiter zuweisen**: öffnet den Dialog **Schicht bearbeiten** (4.6).
- **🗑️ Schicht löschen**: löscht die Schicht an diesem Wochentag der KW samt Zuweisungen (mit Rückfrage).

Bei Zuweisungen prüft OwnShift Abwesenheiten, Verfügbarkeitsregeln, Arbeitstage, Feiertage und die Arbeitszeitregeln (**System > Arbeitszeit**). Weiche Hinweise erlauben die Zuweisung, bei Warnungen fragt OwnShift nach.

### 4.5 Schicht(en) erstellen

**Schicht(en) erstellen** öffnet **Neue Schicht erstellen**:

- **Bereich**, **Schichtname**, **Von**, **Bis**, **Benötigte Helfer**
- **Braucht** *Schichtleitung*
- **Qualifikation erforderlich** (nur sichtbar, wenn Qualifikationen angelegt sind; siehe Abschnitt 7)
- **Pausen (optional)**: mit **+ Pause hinzufügen** konkrete Pausenzeiten festlegen. Brutto-, Pausen- und Netto-Arbeitszeit werden angezeigt, ebenso ein Hinweis, wenn die Mindestpause nach Arbeitszeitgesetz fehlt.
- **Wochentage**: einzeln oder per **Mo-Fr**, **Alle**, **Keine**.
- **Wiederkehrende Schicht**: legt eine Schichtvorlage an und erzeugt die Schichten für mehrere Wochen.
  - **Wiederholungsmuster**: **Wöchentlich** oder **Alle** 2/3/4 **Wochen**
  - **Zeitraum** von KW/Jahr bis KW/Jahr, oder per **Rest des Jahres**, **Nächstes Jahr**, **Nächste 12 Wochen**
  - **Vorhandene Schichten überspringen**, **Feiertage ausschließen** (an halben Feiertagen nur Schichten ab der Uhrzeit unter **Halbe Feiertage frei ab**)
  - Die **Vorschau** nennt die Zahl der Schichten, die entstehen.
- **Mitarbeiter zuweisen (optional)**: Schichtleitung und Team gleich mit eintragen. Standardmäßig stehen nur für den Bereich qualifizierte Personen zur Wahl (**Alle … anzeigen** hebt das auf). Zuweisungen gelten nur für die gerade angezeigte Woche.

Ohne **Wiederkehrende Schicht** entstehen die Schichten an den gewählten Wochentagen der angezeigten KW.

### 4.6 Dialog „Schicht bearbeiten“

Öffnet sich über ✏️ an einer Schicht.

- **Schichtdetails**: **Schichtname**, **Von**, **Bis**, **Soll-Besetzung**, **Braucht** *Schichtleitung*, **Qualifikation erforderlich**, **Pausen (optional)**; übernehmen mit **Änderungen speichern**.
- **Mitarbeiter zuweisen**: Liste der passenden Mitarbeiter mit Verfügbarkeit und geplanten bzw. freien Wochenstunden; ein Klick weist zu oder entfernt.
- **Schicht löschen**, **← Vorherige Schicht**, **Nächste Schicht →**, **Schließen**.

### 4.7 Auto-Planer

**Auto-Planer** schlägt Besetzungen für offene Plätze der angezeigten KW vor.

1. **Analyse** zeigt offene Team- und Schichtleitungs-Positionen sowie verfügbare Mitarbeiter und Schichtleitungen.
2. **Optionen**: **Wochenstunden-Balance priorisieren**, **Weiche Konflikte als Warnung (nicht blockieren)**, **Maximale Wochenauslastung** (Schieberegler). Unter **Bereiche** die Bereiche wählen.
3. **Vorschläge generieren**: Tabelle mit Tag, Schicht, Bereich, Typ, Vorschlag und Status. Je Zeile mit ✓ übernehmen oder ✗ überspringen. **Stunden-Balance nach Zuweisung** zeigt, wer danach unter-, im oder über dem Soll liegt.
4. **… Zuweisungen speichern** trägt die übernommenen Vorschläge ein.

### 4.8 Menü „Vorlagen“

- **Aktuelle Woche als Template speichern**: speichert die Schichtstruktur der Woche (Zeiten, Bereiche, Soll-Besetzung, Pausen) unter einem Namen, optional als Favorit. Zuweisungen werden nicht gespeichert.
- **Letzte Woche kopieren (Quick)**: übernimmt die Schichten der Vorwoche ohne Mitarbeiter.
- **Aus anderer Woche importieren...**: Quelle **Letzte Woche (Quick)**, **Bestimmte Woche** oder **Bestimmter Tag** (mit optionalem Ziel-Tag). Optionen: **Nur Schicht-Struktur kopieren (empfohlen)**, **Mitarbeiter-Zuweisungen mitkopieren** (inkl. Schichtleitung), **Vorhandene Schichten im Ziel vorher löschen**.
- **Templates**: gespeicherte Wochen-Templates, Favoriten oben. Ein Klick öffnet **Template laden** mit Ziel-KW und Jahr; mit **Vorhandene Schichten vorher löschen** wird die Zielwoche ersetzt, sonst werden die Schichten ergänzt.
- **→ Vorlagen verwalten** öffnet den Reiter **Vorlagen**.

### 4.9 Wochenübersicht (Seitenleiste)

Der Reiter am rechten Bildschirmrand öffnet die **Wochenübersicht** der angezeigten KW:

- Suche, **Sortierung** (Auslastung, Name, Stunden, Schichten), **Abwesende ausblenden**, **100%+ ausblenden**
- Gruppen **Mitarbeiter** und *Schichtleitungen* mit Schichtanzahl, Wochenstunden (geplant/Soll) und Monatsstunden. Das Soll berücksichtigt Abwesenheiten und Feiertage. Das Monats-Soll ist Stunden je Arbeitstag mal Arbeitstage des Monats.
- Ein Klick auf eine Person öffnet **Mitarbeiter Details** mit Wochen- und Monatsstunden, ihren Schichten der Woche (Konflikte markiert, einzeln entfernbar) und den weiteren Schichten im Monat.

### 4.10 KW freigeben

Mitarbeiter sehen eine Woche im Portal, im Kalender-Abo, im Display und in Exporten erst nach der Freigabe. Die Freigabe gilt je Bereich: Administratoren und Planer geben alle Bereiche frei, eine Bereichsleitung nur ihre. Mitarbeiter sehen die Schichten der Bereiche, die freigegeben sind.

- **KW freigeben**: Fehlen Besetzungen, zeigt OwnShift vorher eine Warnliste (**Trotzdem freigeben**). Ist unter **System > Kalender** „E-Mail-Benachrichtigung bei Freigabe“ eingeschaltet, erhalten die eingeplanten Mitarbeiter eine E-Mail.
- **Teilweise freigegeben (x/y)**: Ein Teil der Bereiche ist freigegeben (z. B. von einer Bereichsleitung). Ein Klick gibt die übrigen frei.
- **Freigegeben**: Ein Klick bietet **Bearbeiten** an. Die Woche bleibt für Mitarbeiter sichtbar; Änderungen werden gesammelt.
- Jede Änderung an einer freigegebenen Woche wird ebenfalls gesammelt. Der Knopf zeigt dann **Erneut freigeben**.
- **Erneut freigeben** zeigt die Änderungen seit der letzten Freigabe und die betroffenen Mitarbeiter (mit **Alle** / **Keine** wählbar). **Freigeben & Benachrichtigen** gibt die Woche erneut frei und schickt den gewählten Personen eine E-Mail. Mitarbeiter ohne E-Mail-Adresse werden genannt und müssen selbst informiert werden.

Wichtig: Änderungen an einer freigegebenen Woche sind für Mitarbeiter sofort sichtbar. Zurückgehalten wird nur die E-Mail-Benachrichtigung.

### 4.11 Exportieren

**Exportieren** bietet für die angezeigte KW:

- **Schichtnamen anzeigen**, **Bereichsfarben anzeigen** (Optionen für die PDF-Exporte)
- **PDF: Mitarbeiter**, **PDF: Nach Bereichen**, **PDF: Timeline-Ansicht**: öffnen eine Druckansicht in einem neuen Fenster; der Druckdialog startet automatisch. Als PDF speichern über den Druckdialog des Browsers.
- **Kalender-Export (ICS)**: Mitarbeiter wählen oder **Alle geplanten Mitarbeiter (ZIP)**, dann **Download** oder **Per E-Mail senden** (an die hinterlegte Adresse; setzt den E-Mail-Versand voraus).
- **Link fürs Team (ohne Anmeldung)** (Administratoren und Planer): **Link erzeugen** liefert eine Adresse mit QR-Code, z. B. zum Weiterleiten per Messenger oder zum Aushängen. Wer den Link öffnet, sieht den freigegebenen Plan einer Woche (mit Blättern) ohne Anmeldung: Schichten mit gekürzten Namen, keine Abwesenheiten. **Kopieren**, **Ansehen**, **Neuen Link erzeugen** (der bisherige gilt dann nicht mehr) und **Abschalten**. Die Adresse ist nur direkt nach dem Erzeugen sichtbar; später zeigt der Dialog nur, dass ein Link eingeschaltet ist. Bei Verlust einen neuen erzeugen.

---

## 5. Berichte (Administratoren, Planer und Bereichsleitungen)

Eine Bereichsleitung sieht die Zahlen ihrer Bereiche und ihrer Mitarbeiter.

**Monatsberichte** für den gewählten Monat (◀ ▶, Monat, Jahr, **Aktueller Monat**):

- **Monatszahlen**: verplante und verfügbare Mitarbeiterstunden, Mitarbeiter-Auslastung, Schicht-Besetzung, Zuweisungen gesamt (eingeplante Personen je Schicht und Tag, Team und Schichtleitung derselben Person zählen einmal), Abwesenheitstage (aufgeteilt nach den angelegten Abwesenheitstypen)
- **Am meisten ausgelastet**, **Am wenigsten ausgelastet**
- **Alle Mitarbeiter im Detail** (aufklappbar): Schichten, Vertragsstunden, Abwesenheit, Verfügbar (SOLL), Geplant (IST), Auslastung

Der Bericht zeigt alle aktiven Mitarbeiter und zusätzlich inaktive oder anonymisierte, die im Monat eingeplant oder abwesend waren. Sie werden wie aktive gerechnet und mit „(inaktiv)“ gekennzeichnet, damit die Summen zu den Bereichen passen.
- **Bereichs-Auslastung** (aufklappbar)

**📊 Jahr** schaltet auf die Jahresübersicht mit Diagramm und einer Karte je Monat (Zuweisungen, geplante Stunden, MA-Auslastung, Bereichs-Auslastung, Abwesenheiten). Ein Klick auf eine Monatskarte öffnet den Monatsbericht. Einen Export der Berichte gibt es nicht.

---

## 6. Mitarbeiter

**Mitarbeiter & Benutzer verwalten** listet alle Mitarbeiter mit Wochenstunden, E-Mail, qualifizierten Bereichen, Arbeitstagen, Benutzername, Rolle, letzter Anmeldung (Login-Status) und Status.

- Suche und Filter: Bereich (auch **Ohne Bereich**), **Alle (MA/SL)** / **Nur Schichtleitung** / **Nur Mitarbeiter**, Account-Rolle (auch **Ohne Account**), Vollzeit/Teilzeit, **Inaktive anzeigen**, **Zurücksetzen**.
- Je Zeile **Bearbeiten** und **Löschen**. Löschen entfernt den Mitarbeiter mit allen Zuweisungen, Abwesenheiten, Urlaubsdaten und Regeln unwiderruflich; zukünftige Zuweisungen werden vorher aufgelistet. Wer Auswertungen behalten will, setzt den Mitarbeiter stattdessen inaktiv oder anonymisiert ihn.

### Dialog „Mitarbeiter hinzufügen“ / „Mitarbeiter bearbeiten“

**Mitarbeiter-Daten**

- **Name**, **Verfügbare Stunden/Woche** (Stunden und Minuten)
- **E-Mail-Adresse** (für Kalenderversand, Benachrichtigungen und Anmeldung per E-Mail). Mitarbeiter mit Benutzerkonto brauchen eine eigene Adresse, die kein anderes Konto und kein anderer Mitarbeiter hat; Mitarbeiter ohne Konto dürfen sich eine Adresse teilen.
- **Geburtsdatum** (optional, für die Geburtstagsanzeige im Display)
- **Qualifiziert für folgende Bereiche**
- **Qualifikationen** (nur sichtbar, wenn welche angelegt sind): ankreuzen, optional mit Ablaufdatum („abgelaufen“ wird markiert). Nach dem Ablaufdatum gilt die Qualifikation in der Planung als fehlend.
- **Ist** *Schichtleitung*: Person kann als Schichtleitung eingeteilt werden.
- **Mitarbeiter ist aktiv**: Inaktive erscheinen nicht mehr in Auswahllisten; bestehende Schichten bleiben.
- **Arbeitstage (vertragliche Regelung)** mit **Alle auswählen**, **Nur Werktage**, **Keine**. **Harte Einschränkung** blockiert Zuweisungen an anderen Tagen, sonst gibt es nur einen Hinweis.
- **Feiertags-Verfügbarkeit**: **An Feiertagen verfügbar**, optional mit **Harte Einschränkung**.
- **Jahresurlaub (Tage)**: leer = Standard aus den Urlaubs-Einstellungen (bei weniger festen Arbeitstagen anteilig, falls eingestellt). Geänderte Arbeitstage gelten für den Anspruch des laufenden Jahres erst ab dem Tag der Änderung (nach Kalendertagen anteilig), ein geänderter Jahresurlaub für das ganze Jahr. Beim Bearbeiten zeigt der Dialog zusätzlich die Urlaubskontingente des Jahres.

**Benutzer-Account**

- Beim Anlegen: **Ohne Benutzer-Account anlegen** oder **Benutzername**, **Initial-Passwort** (die Anforderungen werden angezeigt), **Benutzer muss Passwort beim ersten Login ändern**, **Einladungs-E-Mail mit Zugangsdaten senden** (vorausgewählt je nach **System > E-Mail > Einladungen**) und **Rolle** (**Mitarbeiter**, **Planer**, **Urlaubsverwalter**, **Bereichsleitung**, **Administrator**; die beiden letzten vergeben nur Administratoren).
- Bei **Bereichsleitung** erscheint **Verantwortete Bereiche** (vorgewählt sind die Bereiche des Mitarbeiters); mindestens ein Bereich ist nötig.
- Beim Bearbeiten eines Mitarbeiters ohne Konto kann ein Konto nachträglich angelegt werden.
- Ist ein Konto vorhanden, ist der Benutzername fest; die Rolle kann nur ein Administrator ändern.

**Schnellaktionen** oben im Dialog (nur beim Bearbeiten): **⏰ Verfügbarkeiten** (Regeln, siehe Abschnitt 11), **🔑 Passwort** (neues Passwort setzen, nur Administratoren), **📧 Einladung** (Zugangsdaten erneut senden), **📅 Abwesenheit** (Abwesenheit eintragen).

Eine Bereichsleitung bearbeitet nur Mitarbeiter ihrer Bereiche; Status, Jahresurlaub, Kontingente und Benutzerkonten bleiben Administratoren und Planern vorbehalten, ebenso Anlegen und Löschen. Die E-Mail-Adresse ändert sie nur bei Mitarbeitern ohne Benutzerkonto.

**🔒 Anonymisieren** (nur Administratoren): löscht Name, E-Mail und Geburtsdatum unwiderruflich (ein anonymisierter Mitarbeiter lässt sich danach weder bearbeiten noch reaktivieren, noch bekommt er ein Konto), deaktiviert das Konto, beendet alle Sitzungen und löscht Verfügbarkeiten und Regeln, alle Abwesenheiten und Urlaubskontingente, Kalender-Abos und Rückmeldungen zu Events. Nur die Dienstplan-Zuweisungen bleiben für Auswertungen erhalten. Wer Abwesenheiten oder Urlaubskonten aufbewahren muss, exportiert sie vorher.

---

## 7. Bereiche

**Bereiche / Abteilungen verwalten** listet die Bereiche mit ihren Mitarbeitern. Suche, Filter (mit/ohne Mitarbeiter, mehr als x Mitarbeiter, mit/ohne Schichtleitung) und Sortierung; je Zeile **Bearbeiten** und **Löschen**.

**Bereich hinzufügen** / bearbeiten hat vier Reiter:

- **Grunddaten**: **Bereichs-Name / Abteilung** und **Farbe** (Farbe der Karten in der Planung, im Portal und im Display).
- **Mitarbeiter**: wer für den Bereich qualifiziert ist; mit Suche, Filter, **Alle auswählen**, **Alle Schichtleitung zuweisen**, **Alle Vollzeit (>30h) zuweisen**.
- **WE-Pool**: Mitarbeiter, die bei Wochenendschichten in den Team-Auswahlfeldern zuerst angeboten werden.
- **Nacht-Pool**: Mitarbeiter für Nachtschichten. Bei Nachtschichten stehen sie in der Team-Auswahl oben, zuerst wer am längsten keinen Nachtdienst hatte.

Zur Auswahl für die Pools stehen Mitarbeiter des Bereichs, die laut ihren harten Verfügbarkeitsregeln mindestens einen ganzen Samstag oder Sonntag bzw. eine Nacht der kommenden Woche arbeiten dürfen. Ob eine einzelne Schicht passt, prüft die Planung bei der Zuweisung.

Was als Wochenend- oder Nachtschicht gilt, legt **System > Schichterkennung** fest.

### Qualifikationen

Unter den Bereichen stehen die **Qualifikationen** (z. B. Ersthelfer, Staplerschein) mit Zahl der Mitarbeiter. **Qualifikation hinzufügen** / bearbeiten: **Name**, **Beschreibung (optional)**, **Zwingend**, **Aktiv**. Löschen entfernt die Qualifikation bei allen Mitarbeitern; Schichten verlangen sie danach nicht mehr. Inaktive Qualifikationen stehen bei neuen Schichten nicht mehr zur Wahl.

Zugeordnet werden sie im Mitarbeiterdialog, verlangt an einer Schicht über **Qualifikation erforderlich** (Schnellerstellung, Schicht bearbeiten, Schichten generieren). Die Planung zeigt die verlangte Qualifikation an der Schicht. Fehlt sie einer Person (nicht zugeordnet oder abgelaufen), erscheint ein Hinweis in Auswahl, Mitarbeiterliste und automatischer Zuweisung; bei einer **zwingenden** Qualifikation ist die Zuweisung gesperrt, auch für die Schichtleitung und beim Kopieren einer Woche mit Mitarbeitern.

---

## 8. Abwesenheiten

**Abwesenheiten verwalten** listet alle Abwesenheiten mit Mitarbeiter, Typ, Zeitraum, Tagen, Status und Notiz.

- Filter: Mitarbeiter, Typ, Zeitraum (**Diese Woche**, **Dieser Monat**, **Kommend**, **Vergangen**, **Benutzerdefiniert...**), Zeit-Status (**Laufend**, **Geplant**, **Abgelaufen**), Antragsstatus (Standard **Aktive**; außerdem **Genehmigt**, **Beantragt**, **Storno angefragt**, **Abgelehnt**, **Storniert**, **Alle**), Sortierung, **Zurücksetzen**. Über der Tabelle steht die Summe der Tage.
- **Abwesenheit hinzufügen**: **Mitarbeiter**, **Abwesenheitstyp**, **Von (Datum)**, **Bis (Datum)**, bei Typen mit halben Tagen **Erster Tag nur halb** / **Letzter Tag nur halb**, **Notiz (optional)**. Eine Vorschau zeigt die berechneten Abwesenheitstage (nach den Arbeitstagen des Mitarbeiters); bei Überschneidung mit einer bestehenden Abwesenheit ist Speichern nicht möglich. So eingetragene Abwesenheiten gelten sofort als genehmigt und erscheinen im Protokoll.
- Je Zeile **Bearbeiten** und **Löschen**.

Standard-Typen: Urlaub, Abwesend, Elternzeit, Fortbildung, Sonstiges, Sonderurlaub, Überstundenabbau, Betriebsferien. Typen und ihre Beantragbarkeit werden unter **Urlaub > Einstellungen** gepflegt. Abwesende Mitarbeiter sind in der Planung markiert; ihr Soll sinkt entsprechend.

---

## 9. Urlaub

Der Reiter hat fünf Unterreiter. Administratoren und Planer sehen alle, Urlaubsverwalter alle außer **Betriebsferien**; einige Aktionen sind Administratoren vorbehalten (unten vermerkt). Eine Bereichsleitung sieht nur **Urlaubsanträge**, und zwar die der Mitarbeiter ihrer Bereiche.

### Urlaubsanträge

- **Offene Urlaubsanträge**: Name, Typ, Zeitraum, Tage, halbe Tage, Sonderurlaub-Grund (mit Hinweis auf einen nötigen Nachweis), Vertretung, Kommentar und Antragsdatum. Darunter eine Übersicht der Schichten der Person und der Abwesenheiten der Kollegen im Zeitraum.
  - **✓ Genehmigen**: Die Tage werden zur Abwesenheit und erscheinen in der Planung. OwnShift warnt, wenn die Person in dem Zeitraum bereits eingeplant ist oder das Kontingent überzogen wird.
  - **✕ Ablehnen**: mit optionalem Grund.
  - Bei Stornierungswünschen: **✓ Storno genehmigen** (die nicht genommenen Tage werden dem Kontingent gutgeschrieben; ein begonnener Urlaub endet gestern) oder **✕ Storno ablehnen**.
- **Bearbeitete Urlaube**: genehmigte, abgelehnte und stornierte (inkl. manuell eingetragener), filterbar nach Jahr, Monat und KW.

Entscheidungen werden protokolliert; Entscheidungen in eigener Sache sind im Protokoll hervorgehoben.

### Kontingente

- Tabelle je Mitarbeiter und Typ: Anspruch, Übertrag, Genommen, Geplant, Verfügbar. Für das laufende und künftige Jahre stehen alle aktiven Mitarbeiter darin (fehlende Kontingente werden mit dem Anspruch aus den Mitarbeiterdaten angelegt). **Bearbeiten** ändert Jahresanspruch und Übertrag Vorjahr. **Anspruch von Hand gesetzt** schützt den Anspruch vor geänderten Mitarbeiterdaten.
- **Übertrag Vorjahr**: Der Resturlaub des Vorjahres (Anspruch + Übertrag − genommen, geplant und beantragt − verfallen) steht von selbst als Übertrag im neuen Jahr; einen Jahreswechsel gibt es nicht. Ist das Vorjahr überzogen (z. B. ein bewusst genehmigter Vorgriff oder Betriebsferien mit Urlaubsabzug), wird die Überziehung als negativer Übertrag mitgenommen und mit dem Anspruch verrechnet: 3 Tage überzogen ergeben im Folgejahr „Übertrag −3“ (in der Liste mit „Vorgriff“), verfügbar sind dann Anspruch − 3. Ein negativer Übertrag verfällt nie; die Verfallsfrist gilt nur für positiven Resturlaub. Ist das Folgejahr ebenfalls überzogen, geht der Rest so weiter ins nächste Jahr. Wie positiver Resturlaub geht auch ein Vorgriff nur über ein Jahr weiter, in dem die Person Abwesenheiten, Einsätze oder ein gespeichertes Kontingent hat; ein Jahr ganz ohne Daten beendet ihn. Von Planern direkt eingetragener Urlaub wird nicht gegen das Kontingent geprüft und kann ein Folgejahr ohne Warnung ins Minus bringen. Wird im Vorjahr nachträglich Urlaub gebucht, storniert oder ein Antrag abgelehnt, ändert sich der Übertrag sofort. Fehlt das Kontingent des Vorjahres, gilt der Anspruch aus den Mitarbeiterdaten, sofern der Mitarbeiter im Vorjahr Abwesenheiten oder Einsätze hatte. Von Hand lässt sich auch ein negativer Übertrag eintragen (bis −366). Ein geänderter Übertrag gilt als **von Hand gesetzt** (in der Liste „von Hand“) und folgt dem Vorjahr nicht mehr, bis der Haken **Übertrag von Hand gesetzt** wieder entfernt wird. Im Modus „Manuell verwalten“ gibt es nur von Hand gesetzte Überträge. Die Datenbereinigung schreibt den Übertrag in das erste verbleibende Jahr (das Kalenderjahr des Stichtags) fest, bevor sie ältere Daten löscht, auch einen Übertrag von 0 oder einen negativen; kein verbleibendes Konto ändert sich dadurch. Solche Überträge stehen in der Liste mit „festgeschrieben“; ändert jemand den Wert, gilt er als von Hand gesetzt.
- **Geänderte Urlaubseinstellungen** (Verfallsmodus, Verfallsfrist, Standard-Anspruch, anteiliger Anspruch, Berechnungstage) gelten ab dem laufenden Jahr. Für die abgeschlossenen Jahre sichert OwnShift vorher die bisherigen Regeln (im Protokoll „Bisherige Urlaubsregeln gesichert“ mit den Jahren); dort gelten sie weiter, auch für nachträglich gebuchten oder stornierten Urlaub, der sich wie sonst auf den Übertrag ins Folgejahr auswirkt. Der Anspruch des laufenden und späterer Jahre folgt sofort der neuen Regel, außer er ist von Hand oder nach geänderten Mitarbeiterdaten anteilig angepasst; ändert sich dadurch der Anspruch gespeicherter Konten, nennt eine Rückfrage vor dem Speichern deren Anzahl, und die Meldung danach, wie viele angepasst wurden. Verfallsmodus und Verfallsfrist gelten ab dem Übertrag ins nächste Jahr; der Übertrag ins laufende Jahr verfällt noch nach der bisherigen Regel.
- **Anträge und Folgejahre**: Ein Urlaubsantrag verringert den Resturlaub und damit den Übertrag in die folgenden Jahre. Ist ein Folgejahr schon gebucht und geriete es dadurch ins Minus, lehnt die Prüfung den Antrag ab („… wäre damit um X Tag(e) überzogen“); die Genehmigung eines solchen Antrags warnt mit dem betroffenen Jahr. Das gilt auch für den Vorgriff selbst: Genehmigt jemand bewusst mehr Urlaub, als verfügbar ist, steht im Folgejahr entsprechend weniger zur Verfügung, und Anträge dort werden abgelehnt, sobald sie den verbleibenden Rest übersteigen. Im Mitarbeiterportal steht der Vorgriff beim Kontingent („Vorgriff aus 2026: 3 Tage“).
- **+ Kontingent hinzufügen**: Mitarbeiter, Jahr, Urlaubstage.
- **Resturlaub verfallen**: Nach Ablauf der Verfallsfrist zeigt der Hinweis, wie viel Übertrag automatisch verfallen ist (**Details anzeigen**).

Genommen, Geplant und Beantragt ergeben sich immer aus den Abwesenheiten: Genehmigte Abwesenheiten, die vorbei sind, zählen als genommen, laufende und künftige als geplant, offene Anträge als beantragt. Löscht die Datenbereinigung alte Abwesenheiten, bleiben ihre genommenen Tage im Konto erhalten, aufgeteilt in Tage vor und nach dem Verfall des Übertrags nach dem damaligen Verfallsdatum. Wird das Verfallsdatum dieses Jahres danach von Hand verschoben, ändert sich diese Aufteilung nicht mit (bekannte Einschränkung).

### Urlaubssperren

**+ Neue Sperre**: **Von Datum**, **Bis Datum**, **Bezeichnung**, **Typ**: **Sperre** (Anträge in dem Zeitraum sind nicht möglich) oder **Warnung** (nur Hinweis). Sperren gelten für alle Bereiche.

### Betriebsferien (nur Administratoren und Planer)

**+ Neue Betriebsferien**: **Bezeichnung**, **Von**, **Bis**, **Zählt als Urlaubstage (wird vom Kontingent abgezogen)**, **Gilt für alle Mitarbeiter** oder Auswahl einzelner Mitarbeiter (mit Schnellauswahl nach Bereich). Betriebsferien sind in der Planung markiert und stehen im Kalender-Abo der betroffenen Mitarbeiter. Tage, an denen jemand schon eine genehmigte Abwesenheit hat, bleiben ausgespart; wer den ganzen Zeitraum abwesend ist, wird als übersprungen genannt. Wird nur die Bezeichnung oder der Urlaubsabzug geändert, bleiben die Einträge der Mitarbeiter unverändert. Ein geänderter Zeitraum oder Personenkreis legt die Einträge ab heute neu an; vergangene (auch von Hand geänderte) bleiben und werden nur auf den neuen Zeitraum gekürzt, hinzugekommene vergangene Tage werden ergänzt. Wird ein ausgesparter Urlaub später storniert, gekürzt oder gelöscht, bekommen die frei gewordenen Tage den Eintrag der Betriebsferien. Zählen die Betriebsferien als Urlaubstage, nennt die Vorschau die Mitarbeiter, deren Urlaubskonto dadurch ins Minus gerät, mit dem Jahr; das kann auch ein schon gebuchtes Folgejahr sein, weil weniger Resturlaub übertragen wird. Gespeichert wird dann erst nach einer Rückfrage. Betriebsferien dauern höchstens 366 Tage. Ist keine Vorschau möglich (z. B. Zeitraum zu lang, oder kurz nicht, weil gleichzeitig viel gespeichert wird), steht der Grund an ihrer Stelle.

### Einstellungen

Speichern der Urlaubs-Einstellungen ist Administratoren vorbehalten.

- **Genehmigung**: **Auto-Genehmigung aktivieren (wenn keine Konflikte)**, optional **Nur wenn keine Schicht geplant** und **Nur wenn Kontingent ausreicht**. Standardmäßig aus.
- **Eigene Anträge und das eigene Urlaubskonto bearbeiten**: gilt für alle, die selbst ein Mitarbeiterprofil haben. **Nur Admins** (Standard): Planung, Bereichsleitung und Urlaubsverwaltung können eigene Anträge und Stornierungen nicht entscheiden, das eigene Urlaubskonto (auch Jahresurlaub und Arbeitstage in den eigenen Stammdaten) nicht ändern, keine Betriebsferien für eine Auswahl mit sich selbst anlegen und eigene Abwesenheiten jeden Typs (auch Krankheit) nicht direkt eintragen, ändern oder löschen; das macht eine zweite Person. **Niemand** schließt auch Admins ein. **Alle** erlaubt es allen mit der passenden Rolle. Eigene Anträge zeigen dann ausgegraute Knöpfe mit Hinweis und zählen nicht zu den offenen Anträgen am Reiter. Entscheidungen in eigener Sache stehen immer gekennzeichnet im Änderungsprotokoll.
- **Resturlaub**: **Verfallsmodus** (**Verfall nach X Monaten** oder **Manuell verwalten**) und **Verfall nach Monaten**.
- **Urlaubsberechnung – Berechnungstage**: welche Wochentage als Urlaubstage zählen. Bei Mitarbeitern mit harten Arbeitstagen gilt die Schnittmenge (wer Mo/Mi/Sa arbeitet, verbraucht bei Mo–Fr für einen Samstag keinen Urlaubstag). Sonderfall: Liegt keiner der harten Arbeitstage auf einem Berechnungstag (z. B. eine Wochenendkraft mit Sa/So bei Mo–Fr), zählen die festen Arbeitstage selbst. Dann kostet jeder feste Arbeitstag im Antrag einen Urlaubstag (Feiertage wie üblich nicht), auch bei Betriebsferien.
- **Standard-Werte**: **Standard-Jahresurlaub (Tage)** und **Urlaubsanspruch bei weniger Arbeitstagen anteilig berechnen**. Anteilig heißt wie im Bundesurlaubsgesetz: Standard × feste Arbeitstage pro Woche, die Berechnungstage sind, ÷ Berechnungstage. Wer an Mo/Mi/Fr arbeitet, bekommt bei 30 Tagen Standard 18 Tage; wer fünf kurze Tage arbeitet, den vollen Anspruch. Im Sonderfall oben zählen alle festen Arbeitstage: Sa/So bei Mo–Fr ergibt 30 × 2 ÷ 5 = 12 Tage. Ohne harte Arbeitstage gilt der volle Anspruch, weil dann jeder Berechnungstag als Urlaubstag zählt.
- **Antragsfristen**: **Antragsfrist für laufendes Jahr aktivieren** mit Stichtag. Danach ist Urlaub für das laufende Jahr nicht mehr beantragbar, für Folgejahre schon.
- **E-Mail-Benachrichtigungen**: **Bei neuem Antrag (an Planer)**, **Bei Genehmigung (an Mitarbeiter)**, **Bei Ablehnung (an Mitarbeiter)**, **Bei Stornierungen**. Empfänger für neue Anträge ist die Adresse unter **System > E-Mail > Benachrichtigungs-Empfänger**.
- **Mitarbeiterportal**: **Mitarbeiter sehen den Teamkalender**; **Stornierung genehmigter Urlaube** (Mitarbeiter können sie beantragen oder nur die Urlaubsverwaltung storniert) mit **Beantragen bis Tage vor Beginn** (0 = bis zum letzten Urlaubstag).
- **Beantragbare Abwesenheitstypen** (bearbeiten nur Administratoren und Planer): je Typ **Aktiv**/**Inaktiv** schalten, ob Mitarbeiter ihn selbst beantragen können (Urlaub immer). **+ Neuer Typ** bzw. Bearbeiten:
  - **Name**, **Farbe**, **Von Mitarbeitern beantragbar**, **Vorlaufzeit (Tage)** (die Datumsauswahl im Portal beginnt danach)
  - **Muss genehmigt werden**: sonst gilt ein Antrag sofort als genehmigt
  - **Halbe Tage erlaubt**: erster und letzter Tag lassen sich als halbe Tage beantragen bzw. eintragen
  - **Vertretung muss angegeben werden**: der Antrag braucht eine Vertretung aus den eigenen Bereichen, die im Zeitraum selbst nicht abwesend ist
  - **Eigenes Jahreskontingent** mit **Tage pro Jahr** (z. B. Bildungsurlaub; bei Teilzeit anteilig wie der Urlaub). Den Urlaub selbst regeln die Urlaubseinstellungen.
  - **Höchstens gleichzeitig abwesend** je Bereich und insgesamt: Ein Antrag, der an einem Tag darüber läge, wird abgelehnt
- **Sonderurlaub-Gründe** (bearbeiten nur Administratoren und Planer): **+ Neuer Grund** mit **Bezeichnung**, **Tage** (fester Anspruch in Arbeitstagen), **Von Mitarbeitern selbst beantragbar**, **Nachweis erforderlich (Hinweis beim Beantragen)** und **Aktiv**.

---

## 10. Vorlagen

**Vorlagen verwalten** mit zwei Bereichen:

- **Wochen-Templates**: gespeicherte Wochenstrukturen (angelegt in der Planung über **Vorlagen > Aktuelle Woche als Template speichern**). Je Template **Anwenden** (Ziel-KW wählen), **Vorschau** (Schichten, Stunden, benötigte Mitarbeiter und Schichtleitungen), **Favorit** / **Kein Favorit**, **Löschen**.
- **Wiederkehrende Schichten**: Schichtvorlagen, die beim Erstellen mit **Wiederkehrende Schicht** entstanden sind. Je Vorlage **Weiter generieren** (Zeitraum, Zeiten, Wochentage und Bereich anpassbar), **Aktivieren** / **Deaktivieren**, **Löschen**. **Schichten generieren** erzeugt Schichten aus einer Vorlage oder neu, optional **Als wiederkehrende Vorlage speichern**. Bereits vorhandene Schichten werden auf Wunsch übersprungen und gemeldet.

---

## 11. Regeln

**Verfügbarkeitsregeln verwalten** listet die Regeln aller Mitarbeiter. Regeln sind Hinweise für die Planung: Ein Mitarbeiter kann trotz Regel eingeplant werden (etwa wenn er einspringt).

- Filter: Mitarbeiter, Typ, Härte, Status, Suche in der Beschreibung, **Nur aktuell gültig**, **Zurücksetzen**.
- Je Regel Status-Knopf **✓ Aktiv** / **✗ Inaktiv**, **Bearbeiten**, **Löschen**.
- **+ Neue Regel** (Mitarbeiter wählen) bzw. **⏰ Verfügbarkeiten** im Mitarbeiter-Dialog:
  - **Regel-Typ**: **Wochentag** (z. B. nie montags) oder **Wochentag + Zeitraum** (z. B. freitags nur bis 14:00, auch über Mitternacht)
  - **Wochentage**, bei Zeitraum **Von (Uhrzeit)** und **Bis (Uhrzeit)**
  - **Verfügbarkeit**: **NICHT verfügbar zu dieser Zeit** oder **NUR verfügbar zu dieser Zeit**
  - **Härte**: **Hart (MUSS - Warnung bei Verletzung)** oder **Weich (SOLL - Hinweis bei Verletzung)**
  - **Beschreibung / Grund**, optional **Gültig von** / **Gültig bis**, **Regel ist aktiv**

Mitarbeiter sehen ihre aktiven Regeln im Portal unter **Abwesenheiten**.

---

## 12. Kommunikation

**Kommunikation & Ankündigungen** listet alle Nachrichten mit Typ, Titel, Kategorie bzw. Datum, Bereich, Sichtbarkeit und Erstellungsdatum. Filter nach Typ, Bereich und Sichtbarkeit, Suche; je Nachricht **Bearbeiten** und **Löschen**.

**+ Neue Nachricht**:

- **Typ**
  - **Ankündigung**: mit **Kategorie** (Information, Termin, Wichtig, Warnung), **Gültig ab**, **Gültig bis** und **Als Popup nach Login anzeigen**. Erscheint im Portal unter **Ankündigungen**; als Popup beim nächsten Öffnen des Portals, bis die Person sie bestätigt.
  - **Tagesnotiz** (**Datum**), **Wochennotiz** (**KW**, **Jahr**): erscheinen in der Planung, im Portal (**Meine Schichten**, **Dienstplan**) und im Display.
  - **Event** (**Datum**, **Von**, **Bis**, **Ort**, **Rückmeldung erbitten**): erscheint in der Planung und im Portal am jeweiligen Tag; das Display zeigt das nächste Event oben rechts. Mit **Rückmeldung erbitten** sagen Mitarbeiter im Portal bis zum Eventtag zu, ab oder „vielleicht“; die Liste zeigt die Zahl der Zusagen, ein Klick darauf alle Rückmeldungen samt „Keine Rückmeldung“.
- **Titel**, **Inhalt**, **Farbe**
- **Bereich (optional)**: leer = für alle sichtbar
- **Im Display anzeigen**, **Im Mitarbeiter-Portal anzeigen**, **Oben anpinnen**, **Priorität** (höher = weiter oben)

---

## 13. System (nur Administratoren)

Das Zahnrad öffnet **Einstellungen** mit zwölf Unterreitern.

### Erste Schritte (Einrichtungsassistent)

Solange er nicht durchlaufen wurde, steht oben unter **System** (Zahnrad) der Kasten **Erste Schritte** mit **Assistent starten**. Der Assistent fragt nacheinander:

1. **Betrieb**: Name des Betriebs, **Bundesland**, ob die Feiertage des Bundeslands für dieses und das nächste Jahr eingetragen werden sollen (Import wie unter **Feiertage**, braucht eine Internetverbindung des Servers) und ob an Feiertagen gearbeitet wird. Feiertage, die nur in einem Teil des Bundeslands oder nur an Schulen gelten (z. B. Augsburger Friedensfest, Buß- und Bettag in Bayern), trägt der Assistent nicht ein; er nennt sie am Ende, und sie lassen sich unter **System > Feiertage > Feiertage importieren** einzeln übernehmen.
2. **Bereiche**: einer pro Zeile, **+ Bereich**.
3. **Mitarbeiter**: Name, Wochenstunden, E-Mail (optional) und bei mehreren Bereichen **Alle Bereiche** oder ein Bereich; leere Zeilen zählen nicht.
4. **Fertig**: Zusammenfassung, **Einrichten**. Angelegt wird erst hier; danach verschwindet der Kasten.

Schichten legt der Assistent nicht an: dafür **Schicht(en) erstellen** in der Planung (4.5) oder Schichtvorlagen (10). Zugänge zum Portal entstehen im Reiter **Mitarbeiter**.

### Rollen

**Rollenbezeichnungen** für die Schichtleitung: Singular, Kurzform, Plural (Vorgabe „Schichtleitung“, „SL“, „Schichtleitungen“; z. B. „Teamleitung“, „TL“, „Teamleitungen“). Nach dem Speichern lädt die Seite neu.

### Schichterkennung

- **Erkennung aktiv**: Hauptschalter für die Markierungen in der Planung sowie Wochenend- und Nacht-Pool.
- **Wochenend-Erkennung**: **Samstag als Wochenende zählen** (optional **Nur Schichten ab** Uhrzeit), **Sonntag als Wochenende zählen**
- **Nachtschicht-Erkennung**: **Schicht startet nach** / **Schicht endet vor**

### Feiertage

- **An Feiertagen wird bei uns gearbeitet**: Wenn aus, warnt OwnShift bei Zuweisungen an Feiertagen.
- **Soll-Stunden bei Feiertagen anteilig reduzieren** (unabhängig von der Option darüber): Feiertage an Arbeitstagen werden in den Berichten von den Soll-Stunden abgezogen, auch wenn an ihnen gearbeitet wird (Beispiel: 40 Std. je Woche mit einem Feiertag ergeben 32 Std. Soll).
- **Halbe Feiertage frei ab** (Vorgabe 12:00): An halben Feiertagen wie Heiligabend oder Silvester gelten Schichten ab dieser Uhrzeit als Feiertagsarbeit (Warnungen bei der Zuweisung, „Feiertage ausschließen“ beim Generieren), frühere als normale Arbeit.
- **Unser Bundesland**: Bundesweite Feiertage gelten immer, regionale nur für das gewählte Bundesland; ohne Auswahl gar keine regionalen.
- **Feiertag hinzufügen**: **Datum**, **Name**, **Bundesland**, **Wiederkehrend (jährlich)**, **Halber Feiertag** (z. B. 24.12., 31.12.: ein halber Arbeitstag; Urlaub zählt dort einen halben Tag, Schichten ab der Uhrzeit unter **Halbe Feiertage frei ab** gelten als Feiertagsarbeit, frühere als normale Arbeit), **Feiertag ist aktiv**.
- **Feiertage importieren**: Jahr und Bundesland wählen, **Vorschau laden**, dann **Ausgewählte importieren** (Daten von feiertage-api.de). Schon vorhandene Feiertage, auch wiederkehrende aus einem anderen Jahr und deaktivierte, legt der Import nicht erneut an. Feiertage mit einem Hinweis von feiertage-api.de (gilt nur in einzelnen Gemeinden, nur schulfrei) zeigt die Vorschau mit diesem Hinweis und ohne Haken; ausgewählt werden sie nur für das gewählte Jahr eingetragen, nicht als wiederkehrend. Regionale Feiertage wie Fronleichnam kommen nur so ins System: Fehlen sie für das eingestellte Bundesland im laufenden oder nächsten Jahr, steht über der Liste ein Hinweis.
- Tabelle mit Filter nach Jahr und Bundesland, je Zeile Bearbeiten und Löschen.

### Kalender

- **Kalender-Einstellungen** für das Kalender-Abo der Mitarbeiter: **Eigene Abwesenheiten im Kalender anzeigen**, **Kollegen in Schicht-Details anzeigen**, **Schichtleitung in Schicht-Details anzeigen**, **Vergangene Wochen anzeigen** (1 bis 12 Wochen), **Mitarbeiter sehen im Portal** (den ganzen freigegebenen Dienstplan oder nur Schichten und Kollegen ihrer Bereiche; gilt für Dienstplan und Team-Urlaubskalender), **Ankündigungen im Portal-Archiv** (letzter Monat bis letzte 24 Monate), **E-Mail-Benachrichtigung bei Freigabe** (Vorgabe beim Freigeben einer Woche; anfangs aus). Die Schalter für Kollegen und Schichtleitung gelten auch für die Anzeige im Portal.
- **Freigegebene Kalenderwochen**: je Jahr mit Status (**Aktiv** oder **Bearbeitung**), Anzahl der freigegebenen Bereiche und Knopf **Bearbeiten** bzw. **Freigeben**.
- **Kalender-Abonnements**: wer das Abo nutzt und wann zuletzt abgerufen wurde. **Widerrufen** macht die bisherige Adresse ungültig (eine neue erzeugt der Mitarbeiter im Portal), **Sperren** schließt den Mitarbeiter vom Abo aus, **Freigeben** hebt das wieder auf.

Kalender-Abo, Kalenderdatei, ZIP-Export und Kalender per E-Mail enthalten dieselben Angaben: Schichten (auch als Schichtleitung) mit Pausen, Feiertage des eingestellten Bundeslands, Betriebsferien (nur für betroffene Mitarbeiter) und je nach Einstellung Kollegen, Schichtleitung und eigene Abwesenheiten. Es erscheinen nur freigegebene Wochen.

### Display

- **Display-URL** mit **Kopieren**.
- **Zugang & Sicherheit**: **Erlaubte IP-Adressen** (einzelne IPs, CIDR, Platzhalter) und **PIN-Code** (6 bis 8 Ziffern). Die PIN funktioniert nur von erlaubten IP-Adressen; ohne IP-Liste ist nur Anmeldung oder Kiosk-Token möglich. **Zugangs-Einstellungen speichern**.
- **Anzeige-Einstellungen**: **Standard-Modus** (**Wer ist im Haus?**, **Heute-Übersicht**, **Wochen-Übersicht**), **Theme**, **Auto-Refresh (Sekunden)**, **Ansichten wechseln (Sekunden)** (wechselt automatisch zwischen Im Haus, Heute und Woche; 0 = aus; ein Modus in der Kiosk-Adresse hat Vorrang), **Auto-Scroll** mit Geschwindigkeit und Pause, **Widgets** (**Uhrzeit anzeigen**, **Datum anzeigen**, **Geburtstage anzeigen**, **Feiertags-Countdown**, **Abwesende anzeigen** mit **Nur Namen** / **Mit Abwesenheitstyp** / **Nicht anzeigen**).
- **Kiosk-Tokens**: **Neuen Token erstellen** fragt einen Namen und kopiert die Display-Adresse mit Token in die Zwischenablage. Die Adresse ist nur in diesem Moment sichtbar; bei Verlust einen neuen Token erstellen und den alten deaktivieren. Je Token **Deaktivieren** bzw. **Aktivieren**.

### Arbeitszeit

Prüfungen nach Arbeitszeitgesetz, jeweils einzeln einschaltbar: **Pausenhinweise** (Mindestpause bei über 6 und über 9 Stunden), **Ruhezeit-Prüfung** (Mindest-Ruhezeit zwischen Schichten), **Tagesarbeitszeit-Prüfung**, **Wochenarbeitszeit-Prüfung**. **Auf Standard zurücksetzen** stellt die gesetzlichen Werte wieder her.

### E-Mail

- **E-Mail-Versand (SMTP)**: **E-Mail-Versand aktivieren**, Server, Port, Verschlüsselung, Benutzername, Passwort, Absender-Adresse und -Name. **Einstellungen speichern**, **Test-E-Mail senden**.
- **Einladungen**: ob die Einladungs-E-Mail bei neuen Benutzerkonten vorausgewählt ist (wird sofort gespeichert).
- **Adresse für Links in E-Mails**: Adresse der Anwendung, auf die Einladungen, „Passwort vergessen“ und Benachrichtigungen verlinken (mit `http://` oder `https://`). OwnShift übernimmt sie bei der ersten Anmeldung eines Administrators aus dessen Browser; nach einem Umzug auf eine neue Adresse hier ändern. Leer gelassen, wird sie bei der nächsten Admin-Anmeldung neu übernommen.
- **Benachrichtigungs-Empfänger**: Adresse für **Urlaubsanträge & Stornierungen** und Adresse der **Dienstplanung**. Die Dienstplanung erhält eine Mail, wenn eine neue Abwesenheit (genehmigter Antrag, eingetragene Abwesenheit, Betriebsferien) bereits geplante künftige Schichten betrifft; leer lassen schaltet die Mail ab. Über Änderungen an freigegebenen Wochen werden betroffene Mitarbeiter an ihre eigene Adresse benachrichtigt.

### Branding

**App-Name**, **Primärfarbe** (mit **Standard**), **Logo hochladen** / **Logo entfernen** (PNG, JPG, SVG, WebP, höchstens 2 MB), **Favicon neu generieren** (aus dem Logo), Live-Vorschau, **Einstellungen speichern**. App-Name, Farbe und Logo erscheinen in Planungsoberfläche, Portal, Anmeldung und Display; der App-Name außerdem in E-Mails.

**Adresse des Quelltexts**: Link „Quelltext“ neben dem Lizenzhinweis auf Anmeldeseite, Fußzeile und im Portal. Ab Werk zeigt er auf das unveränderte openOwnShift; wer OwnShift geändert hat, trägt hier die Adresse der geänderten Fassung ein (siehe `BETREIBERHANDBUCH.md`, Abschnitt 5.7). Leer: kein Link.

**Einfache Ansicht**: für Betriebe, die nur einen Dienstplan brauchen. Ausgeblendet werden die Reiter Berichte, Abwesenheiten, Urlaub, Regeln und Kommunikation, in der Planung Auto-Planer, Varianten und die Filter „Ohne Schichtleitung“ und „Konflikte“, im Mitarbeiter-Dialog alles außer Name, Stunden, E-Mail, Bereichen, Arbeitstagen und Zugang, im Portal Urlaub, Abwesenheiten, Ankündigungen und das Monats-Soll. Die Daten bleiben erhalten; nach dem Ausschalten ist alles wieder sichtbar.

### Backup

**Backup herunterladen** lädt die komplette Datenbank herunter. Die Seite beschreibt außerdem, wie ein Backup per FTP/SFTP zurückgespielt wird (Einzelheiten im `BETREIBERHANDBUCH.md`).

### Sicherheit

- **Session-Timeout**: **Session-Gültigkeit** von 1 bis 24 Stunden (gilt für neue Anmeldungen) und **Abmelden nach Leerlauf** (nie, 15 Minuten bis 4 Stunden ohne Aktivität; gilt sofort für alle Sitzungen).
- **Passwort- & Login-Sicherheit**: **Minimale Passwortlänge**, **Max. Login-Versuche vor Sperrung**, **Sperrdauer (Minuten)**.
- **Zwei-Faktor-Authentifizierung (2FA)**: Übersicht aller Benutzer mit 2FA-Status; 2FA kann für einzelne Benutzer zurückgesetzt werden, wenn App und Backup-Codes verloren sind.

### Datenpflege

- Datenbankgröße, ältester Dienstplan, letzte Bereinigung; **Backup herunterladen**.
- **Aufbewahrungsfrist** (6 bis 120 Monate) mit **Frist speichern**: Bei Überschreitung erscheint eine Erinnerung.
- **Daten löschen die älter sind als …**: **Vorschau laden** zeigt die betroffenen Datensätze; **Betroffene Daten exportieren (CSV)**, **Ausgewählte Daten bereinigen**. **Dienstpläne & Zuweisungen** löscht die Schichten der Wochen vor der Frist samt ihren Zuweisungen und Schichtleitungen. Stammdaten (Mitarbeiter, Bereiche, Schicht- und Wochenvorlagen) und das Protokoll bleiben erhalten; jede Bereinigung wird protokolliert.

### Protokoll

**Aktivitätsprotokoll** aller sicherheitsrelevanten Aktionen (Anmeldungen, Benutzer- und Rechteänderungen, Urlaubsentscheidungen, direkt eingetragene Abwesenheiten, Kontingentänderungen u. a.). Entscheidungen in eigener Sache sind farbig hervorgehoben.

- Kennzahlen (gesamt, heute, 7 und 30 Tage), Filter nach **Zeitraum**, **Aktion** und **Suche**, **Filtern**, **CSV Export**, Blättern mit **Zurück** / **Weiter**.
- **Aufbewahrung & Bereinigung**: **Protokoll führen** (ausschalten nur nach Rückfrage; das Ausschalten selbst wird noch protokolliert), eigene **Aufbewahrungsfrist**, **Einstellungen speichern**, **Alte Einträge bereinigen**. Ältere Einträge löscht OwnShift zusätzlich einmal täglich automatisch. Die Löschung wird selbst dauerhaft protokolliert.

---

## 14. Mitarbeiterportal

Das Portal zeigt oben die Reiter **Meine Schichten**, **Dienstplan**, **Abwesenheiten**, **Urlaub**, **Ankündigungen** (mit Zahl der ungelesenen) und **Mein Profil** sowie **Abmelden**. Auf schmalen Bildschirmen liegen die Reiter hinter dem Menü-Symbol.

Über allen Reitern stehen vier Kacheln:

- **Diese Woche**: Stunden und Anzahl Schichten der angezeigten Woche
- **Dieser Monat**: geplante Stunden freigegebener Wochen im Vergleich zum Soll („Nur geplant, nicht erfasst“)
- **Nächste Schicht**: die nächste eigene Schicht ab jetzt (diese und nächste Woche, soweit freigegeben)
- **Verfügbare Stunden**: vertragliche Wochenstunden

Hinweis im Portal: Die Angaben zeigen die Planung; verbindlich sind die offiziellen Unterlagen des Betriebs.

### Meine Schichten

- Wochenwahl mit **←** / **→**, Auswahlfeld „KW … / Jahr“ (mit Jahreswechsel) und **Heute**.
- Für jeden Tag die eigenen Schichten mit Zeit, Bereich, Schichtleitung und Kollegen (soweit freigeschaltet), dazu Notizen und Events (bei erbetener Rückmeldung mit **Zusagen**, **Vielleicht**, **Absagen**). Tage mit Abwesenheit sind rot markiert.
- Nicht freigegebene Wochen zeigen **Woche noch nicht freigegeben**.

### Dienstplan

Der vollständige Plan einer freigegebenen Woche: je Tag nach Bereichen, getrennt in **Früh** (Beginn vor 12 Uhr) und **Spät**. Eigene Einträge tragen einen Stern (★), fehlende Besetzung steht als **Nicht besetzt**. Namen von Kollegen und Schichtleitung erscheinen nur, wenn der Administrator das unter **System > Kalender** erlaubt. Dort lässt sich auch einstellen, dass Mitarbeiter nur die Bereiche sehen, denen sie angehören.

### Abwesenheiten

- **Meine Verfügbarkeitsregeln**: die aktiven Regeln aus Abschnitt 11.
- **Meine Abwesenheiten**: anstehende Abwesenheiten mit Typ, Zeitraum und Notiz; offene Anträge sind als **Beantragt** bzw. **Storno angefragt** gekennzeichnet.

### Urlaub

- **Mein Urlaubskontingent**: je Typ „x von y Tagen noch beantragbar“ mit Genommen, Geplant und Beantragt, darunter eine Vorschau auf das nächste Jahr.
- **+ Urlaub beantragen** öffnet **Abwesenheit beantragen**:
  - **Art der Abwesenheit**: Urlaub und die vom Betrieb freigegebenen Typen
  - bei Sonderurlaub **Grund für Sonderurlaub**; das Ende wird aus dem festen Anspruch berechnet (Feiertage berücksichtigt)
  - **Von**, **Bis**, bei Typen mit halben Tagen **Erster Tag nur halb** / **Letzter Tag nur halb**, **Vertretung** (Pflicht, wenn der Typ es verlangt), **Kommentar** (bei Urlaub Pflicht, mindestens 3 Zeichen)
  - Vor dem Absenden prüft OwnShift den Antrag nach denselben Regeln wie beim Beantragen und zeigt Arbeitstage, Restkontingent und Hinweise (z. B. Urlaubssperre, geplante Schichten). Bei Urlaub über den Jahreswechsel zählen die Tage bis 31.12. für das alte, die übrigen für das neue Jahr.
  - **Beantragen**
- **Team-Kalender** (wenn die Urlaubsverwaltung ihn freigibt): genehmigte Abwesenheiten aller Kollegen im laufenden Jahr (oder nur der Kollegen aus den eigenen Bereichen, wenn das unter **System > Kalender** so eingestellt ist). Nicht selbst beantragbare Typen (z. B. Krankheit) erscheinen nur als „Abwesend“.
- **Meine Urlaubsanträge** mit Status (**Beantragt**, **Genehmigt**, **Storno angefragt**, **Abgelehnt**, **Storniert**):
  - offener Antrag: **Stornieren** zieht ihn zurück
  - eigener genehmigter Antrag (nicht Betriebsferien oder Einträge der Planung), solange die Einstellungen es erlauben: **Stornierung beantragen** (optional mit Grund); die Urlaubsverwaltung entscheidet. Hat der Urlaub schon begonnen, endet er bei Genehmigung gestern; die genommenen Tage bleiben gebucht
- Ist die Antragsfrist für das laufende Jahr abgelaufen, erscheint ein Hinweis.

### Ankündigungen

Alle Ankündigungen, ungelesene markiert. Neue Ankündigungen mit Popup erscheinen beim Öffnen des Portals unter **Neue Ankündigungen**; **Verstanden** markiert sie als gelesen.

### Mein Profil

- **Meine Informationen**: Name, E-Mail (mit **Ändern** selbst änderbar), Wochenstunden, Bereiche, Arbeitstage; **Passwort ändern** führt auf eine eigene Seite.
- **Kalender-Abonnement**: **Kalender-URL erzeugen** liefert die persönliche Adresse mit **Kopieren** und einer Kurzanleitung für Google Calendar, Outlook und Apple Calendar. Die Adresse ist nur in diesem Moment sichtbar und nicht weiterzugeben; danach zeigt das Profil nur, dass das Abo eingerichtet ist. **Neue Kalender-URL erzeugen** ersetzt sie (die bisherige gilt dann nicht mehr). Es erscheinen nur freigegebene Wochen.
- **Zwei-Faktor-Authentifizierung (2FA)**: **2FA aktivieren** (QR-Code scannen, Code eingeben, danach die Backup-Codes sichern). Ist 2FA an: **Neue Backup-Codes generieren** und **2FA deaktivieren**, beides mit Passwort und aktuellem Code.
- **Angemeldete Geräte**: wie unter **Mein Konto** (Abschnitt 1).

---

## 15. Display

Das Display zeigt den Dienstplan auf einem Bildschirm im Betrieb, etwa im Aufenthaltsraum.

### Zugang

- **PIN**: nur von IP-Adressen, die unter **System > Display** erlaubt sind, und nur, wenn eine PIN gesetzt ist. Eingabe über das Ziffernfeld, mit **OK** bestätigen (nach acht Ziffern wird sofort geprüft). Nach 10 falschen Eingaben in 15 Minuten oder 30 am Tag ist die PIN für diese Adresse gesperrt (bis zu 24 Stunden); bis dahin geht es mit einem Display-Token oder mit Benutzername und Passwort weiter.
- **Anmeldung**: von anderen Adressen fragt das Display nach Benutzername und Passwort. Zugelassen sind nur Planer und Administratoren ohne 2FA und ohne ausstehenden Passwortwechsel.
- **Kiosk-Token**: die unter **System > Display > Kiosk-Tokens** erzeugte Adresse öffnet das Display ohne Eingabe.

### Anzeige

- Kopf: Uhrzeit, Datum und KW (abschaltbar), rechts Geburtstage, das nächste Event und der nächste Feiertag (je nach Einstellung).
- Unten links: Abwesende des Tages (je nach Einstellung) und der Zeitpunkt der letzten Aktualisierung.
- Unten rechts die Knöpfe:
  - 👥 **Wer ist im Haus?**: wer gerade arbeitet, getrennt nach Schichtleitungen und Mitarbeitern, mit Schicht und Ende
  - 📋 **Heute**: alle Schichten des Tages nach Bereichen
  - 📅 **Woche**: Wochenplan mit ◀ ▶ und **Heute** zum Blättern
  - ⛶ **Vollbild**
  - 🌓 **Theme wechseln** (hell, dunkel, automatisch)

Das Display zeigt nur freigegebene Wochen; sonst erscheint „Diese Woche ist noch nicht freigegeben“. Tages- und Wochennotizen sowie gültige Ankündigungen mit **Im Display anzeigen** erscheinen als Hinweis über der Anzeige; Einträge eines Bereichs nur auf einem Display für diesen Bereich. Die Daten werden automatisch im eingestellten Abstand aktualisiert.

---

## Häufige Fragen

**Warum sehen Mitarbeiter ihre Schichten nicht?**
Die Woche ist für ihren Bereich noch nicht freigegeben. In der Planung **KW freigeben** wählen (bei **Teilweise freigegeben** fehlen einzelne Bereiche).

**Ich habe eine freigegebene Woche geändert. Bekommen die Mitarbeiter das mit?**
Die Änderung ist sofort im Portal und im Kalender-Abo sichtbar. Eine E-Mail geht erst raus, wenn Sie **Erneut freigeben** wählen und die betroffenen Personen benachrichtigen.

**Wie lege ich eine Schicht für jede Woche an?**
**Schicht(en) erstellen**, Wochentage wählen, **Wiederkehrende Schicht** anhaken und den Zeitraum festlegen. Später lassen sich unter **Vorlagen > Wiederkehrende Schichten** mit **Weiter generieren** weitere Wochen erzeugen.

**Wie übernehme ich die Schichten der Vorwoche?**
In der Planung **Vorlagen > Letzte Woche kopieren (Quick)** (ohne Mitarbeiter) oder **Aus anderer Woche importieren...** (wahlweise mit Zuweisungen).

**Wie beantragt ein Mitarbeiter Urlaub?**
Im Portal **Urlaub > + Urlaub beantragen**.

**Wie zieht ein Mitarbeiter einen Antrag zurück?**
Offene Anträge im Portal unter **Urlaub > Meine Urlaubsanträge** mit **Stornieren**. Für bereits genehmigten Urlaub **Stornierung beantragen**; die Planung entscheidet im Reiter **Urlaub**.

**Wie ändere ich mein Passwort?**
Im Portal **Mein Profil > Passwort ändern**, in der Planungsoberfläche über den eigenen Namen oben rechts (**Mein Konto**).

**Ich habe mein Passwort vergessen.**
Auf der Anmeldeseite **Passwort vergessen?**. Ohne hinterlegte E-Mail-Adresse oder ohne eingerichteten E-Mail-Versand setzt ein Administrator das Passwort im Mitarbeiter-Dialog über **🔑 Passwort** neu.

**Wie abonniere ich meinen Dienstplan im Kalender?**
Im Portal **Mein Profil > Kalender-URL erzeugen**, Adresse kopieren und in der Kalender-App als Abonnement hinzufügen.

**Die Authenticator-App ist weg. Was nun?**
Mit einem Backup-Code anmelden. Fehlen auch die, setzt ein Administrator 2FA unter **System > Sicherheit** zurück.

**Warum zählt ein regionaler Feiertag nicht?**
Regionale Feiertage gelten nur für das Bundesland unter **System > Feiertage > Unser Bundesland**. Ist keines gewählt, zählen nur bundesweite Feiertage.

**Wie lösche ich die Daten eines ausgeschiedenen Mitarbeiters?**
Im Mitarbeiter-Dialog **🔒 Anonymisieren** (nur Administratoren): Personendaten werden entfernt, die Zuweisungen bleiben für Auswertungen. **Löschen** in der Liste entfernt dagegen alles.
