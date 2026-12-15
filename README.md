# Azure-Sync

Gleicht WordPress-Benutzer mit Microsoft Entra ID (ehemals Azure AD) über Microsoft Graph ab: anlegen, aktualisieren,
deaktivieren und reaktivieren. Entra ID ist die Quelle, das Plugin schreibt nie nach Entra ID zurück. Optional
versendet es alle E-Mails von WordPress über Microsoft Graph aus einem Exchange-Online-Postfach.

| | |
|---|---|
| Version | 1.5.0 |
| Schema-Version | 3 |
| WordPress | ab 6.8 |
| PHP | ab 8.2 |
| Benötigt | Plugin [Members](https://wordpress.org/plugins/members/) (mehrere Rollen je Benutzer, Rechte für die Azure-Rollen) |
| Entra ID | App-Registrierung in Entra ID mit der Anwendungsberechtigung `User.Read.All` (für Gruppen zusätzlich `GroupMember.Read.All`, für den Mailversand `Mail.Send`), für SSO die Redirect-URI und die delegierten Berechtigungen `openid`, `profile`, `email` |
| Datenbank | MariaDB/MySQL (lokal SQLite über WordPress Studio) |
| Sprache | Deutsch, Englisch (`en_US`) |
| Dokumentation | [Architektur und DB-Schema](docs/architecture.md), [Schnittstellen](docs/api-spec.md), [Roadmap](docs/roadmap.md) |
| Quellcode | [github.com/hbaes/hbaes_azuresync](https://github.com/hbaes/hbaes_azuresync) |
| Lizenz | [GPL-2.0-or-later](https://www.gnu.org/licenses/gpl-2.0.html) |

## Funktionen

- **Abgleich:**
  - Benutzer aus Entra ID werden als WordPress-Benutzer angelegt. Vorname, Nachname, Anzeigename und E-Mail werden aktuell
    gehalten.
  - Bestehende Konten werden über die E-Mail-Adresse verknüpft statt doppelt angelegt.
  - Die Zuordnung läuft danach dauerhaft über die Entra-Objekt-ID. Sie übersteht also auch Namens- und E-Mail-Änderungen.
  - Hat ein verknüpfter Benutzer keine Rolle außer Azure-Rollen, bekommt er die Standardrolle.
- **Rollenzuordnung Entra-Gruppe → WordPress-Rolle:** Auf dem Tab *Synchronisierung* gibt es eine Tabelle mit je einer
  Gruppe (Auswahl aus den Gruppen in Entra ID) und einer Rolle. Mitglieder (auch über verschachtelte Gruppen) bekommen
  die Rolle, beim Austritt wird sie entzogen. Wer keine zugeordnete Rolle hat, bekommt die Standardrolle. Von Hand
  vergebene andere Rollen, Azure-Rollen und Administratoren bleiben unverändert. Ohne Zuordnung werden vorhandene Rollen
  nicht angepasst.
- **Profilfelder:** Position, Abteilung, Telefon, Mobiltelefon, Adresse (Straße, PLZ, Ort, Bundesland, Land) und
  Manager werden übernommen. Sie stehen schreibgeschützt im Benutzerprofil unter „Microsoft Entra ID“, der Manager mit
  Link auf sein WordPress-Konto.
- **Block „Entra-Profil“:** Zeigt das Profil eines Benutzers im Frontend, standardmäßig das des Beitragsautors oder das
  eines gewählten Benutzers. Jede Angabe (Name, Foto, Position, Abteilung, Telefon, Mobiltelefon, Adresse, Manager) ist
  ein eigener Unterblock, den man einfügt, verschiebt oder entfernt, optional mit Beschriftung. Telefonnummern werden als
  `tel:`-Links ausgegeben. Deaktivierte Benutzer und leere Angaben erscheinen nicht.
- **Profilfoto als Profilbild** (Prüfung bei Graph höchstens alle 6 Stunden, einstellbar): Das Foto aus Entra ID wird als WordPress-Profilbild (Avatar) verwendet, also überall,
  wo WordPress Avatare zeigt (Kommentare, Autorenboxen, Backend). Es wird auf 256×256 zugeschnitten und nur neu geladen,
  wenn es sich in Entra ID geändert hat. Abschaltbar in den Einstellungen.
- **Gruppen als Rollen:** Jede Gruppe aus Entra ID (Sicherheitsgruppen, Microsoft-365-Gruppen, Verteilerlisten) wird
  als WordPress-Rolle „Azure: <Gruppenname>“ angelegt, **ohne Rechte**. Mitglieder (auch über verschachtelte Gruppen)
  bekommen die Rolle zusätzlich zu ihrer Hauptrolle. Umbenannte Gruppen benennen die Rolle um, gelöschte Gruppen
  entfernen sie. Rechte für diese Rollen vergibst du bei Bedarf im Plugin [Members](https://wordpress.org/plugins/members/),
  das mehrere Rollen je Benutzer auch im Profil anzeigt. Die Mitgliedschaften werden beim vollständigen Abgleich, mit
  dem Button *Nur Gruppen abgleichen* (`studio wp azuresync gruppen`) und bei jeder Anmeldung für den angemeldeten
  Benutzer abgeglichen.
- **Vorhandene Konten zuordnen:** Bestehende WordPress-Konten werden über die E-Mail, eine feste *Kontenzuordnung*
  (`wp-benutzername = upn`) oder optional über den Benutzernamen mit Entra ID verknüpft. Mit der Option *Neue Benutzer
  anlegen* aus gleicht das Plugin nur vorhandene Konten ab.
- **Gruppe (optional):** Statt aller Benutzer des Mandanten werden nur die Mitglieder einer Gruppe abgeglichen, auch die
  aus verschachtelten Gruppen.
- **Deaktivieren und Reaktivieren:**
  - Ist ein Konto in Entra ID gesperrt (oder fehlt es, wenn die Option aktiv ist), verliert der WordPress-Benutzer seine
    Rollen. Seine Anmeldung wird abgewiesen (auch über Anwendungspasswörter), und alle offenen Sitzungen werden beendet.
  - Wird das Konto in Entra ID wieder aktiv, bekommt er seine vorherigen Rollen zurück.
  - Optional werden Benutzer gelöscht, die seit Ablauf der *Löschfrist* (Standard 30 Tage, einstellbar 1–365) deaktiviert
    sind und keine Beiträge (alle Typen und Status) und keine Kommentare haben. Die Option ist standardmäßig aus.
- **Anmeldung mit Microsoft (SSO):** Button „Mit Microsoft anmelden“ auf der Anmeldeseite (OpenID Connect mit PKCE),
  die Passwortanmeldung bleibt bestehen. Fehlt das WordPress-Konto, wird es nach denselben Regeln wie beim Abgleich
  angelegt bzw. verknüpft.
- **E-Mail über Microsoft Graph:** Alle Mails von WordPress und Plugins (`wp_mail()`) gehen über Graph aus einem
  Exchange-Online-Postfach statt über den Server, mit Empfängern, Cc, Bcc, HTML und Anhängen (zusammen bis 3 MB).
  Absender ist immer das Postfach, eine abweichende Absenderadresse (z. B. aus einem Kontaktformular) wird zur
  Antwortadresse. Optional landen die Mails in *Gesendete Elemente*. Scheitert der Versand, gibt es keinen Rückfall auf
  den Server, der Fehler steht im Protokoll. Mit Button *Testmail senden*.
- **Auslöser:**
  - automatisch per WP-Cron (stündlich, zweimal täglich oder täglich),
  - im Backend per Button,
  - über WP-CLI,
  - bei jeder Anmeldung (nur der angemeldete Benutzer).
- **Probelauf:** Zeigt, was angelegt, geändert, deaktiviert oder gelöscht würde, ohne etwas zu ändern.
- **Protokoll:** Jeder Lauf wird mit Auslöser, Status, Zählern (auch der Zahl unveränderter Benutzer) und Meldungen
  festgehalten. Dazu kommen Einzelheiten: wer angelegt, aktualisiert (mit Grund, z. B. „Nachname, Foto, Rollen“),
  deaktiviert, reaktiviert oder gelöscht wurde und wem welche Rollen bzw. Azure-Rollen zugewiesen oder entzogen wurden. Einträge werden nach 3 Monaten automatisch gelöscht (täglicher Cron).
- **Drosselung:** Antwortet Graph mit 429 (zu viele Anfragen) oder 503, wartet das Plugin die verlangte Zeit
  (`Retry-After`, höchstens 30 Sekunden, sonst 2, 4, 8 Sekunden) und versucht es bis zu dreimal erneut. Bei 504 nur für
  Abfragen, nicht beim Mailversand.
- **White-/Blacklists für Benutzer und Gruppen:** Mehrere Einträge mit Platzhaltern `*` oder `%`, z. B. `*#EXT#*`
  (Gäste), `raum-*` oder `*@firma.de`. Benutzer werden mit UPN, E-Mail und Anzeigename verglichen, Gruppen mit Name
  und Objekt-ID. Ist eine Whitelist gefüllt, kommen nur passende Einträge durch, die Blacklist hat immer Vorrang.
- **Schutzmechanismen:**
  - Administratoren werden nie deaktiviert.
  - Liefert Graph keine Benutzer (z. B. falsche Gruppe oder fehlende Berechtigung), wird niemand deaktiviert.
  - Parallele Läufe sind gesperrt.
  - Neue Benutzer und Profiländerungen lösen keine E-Mails aus.

**Datenschutz:** Profilfotos liegen unter `wp-content/uploads/hbaes-azuresync/fotos/` und sind wie alle Avatare
öffentlich abrufbar (nicht erratbarer Dateiname). Wer Fotos von Beschäftigten auf einer öffentlichen Seite zeigt, braucht
dafür eine Rechtsgrundlage. Telefon, Adresse und Manager erscheinen nur im Backend-Profil und dort, wo du sie mit dem
Block *Entra-Profil* selbst einfügst.

**Passwörter:** Neue Benutzer erhalten ein zufälliges Passwort. Sie melden sich mit Microsoft (SSO) an oder setzen das
Passwort über „Passwort vergessen“. Weitere Einschränkungen stehen in der [Roadmap](docs/roadmap.md).

## Installation

1. Plugin [Members](https://wordpress.org/plugins/members/) installieren und aktivieren. Ohne Members lässt sich
   Azure-Sync nicht aktivieren (`Requires Plugins`).
2. Repository in den Plugin-Ordner klonen und das Plugin aktivieren:

   ```powershell
   studio wp plugin install members --activate    # auf einem Server: wp plugin install …
   git clone https://github.com/hbaes/hbaes_azuresync.git wp-content\plugins\hbaes-azuresync
   studio wp plugin activate hbaes-azuresync      # auf einem Server: wp plugin activate …
   ```

   Die Aktivierung legt die Protokolltabelle an. Composer wird zur Laufzeit nicht benötigt.

3. **App-Registrierung in Entra ID** (Microsoft Entra Admin Center → *Anwendungen → App-Registrierungen*):
   1. *Neue Registrierung*. Ein Name genügt, eine Umleitungs-URI ist nicht nötig.
   2. *API-Berechtigungen → Berechtigung hinzufügen → Microsoft Graph → **Anwendungsberechtigungen*** (nicht
      „Delegiert“): `User.Read.All`, für Gruppen (Einschränkung oder Gruppen als Rollen) zusätzlich
      `GroupMember.Read.All`. Mehr braucht der Abgleich nicht, auch nicht für Manager und Profilfotos (Mailversand:
      siehe Schritt 7). Schreibrechte wie `User.ReadWrite.All` sind unnötig.
   3. *Administratorzustimmung erteilen*.
   4. *Zertifikate & Geheimnisse → Neuer geheimer Clientschlüssel*. Den **Wert** sofort kopieren, er wird nur einmal
      angezeigt.
   5. Aus der *Übersicht* die **Verzeichnis-ID (Mandant)** und die **Anwendungs-ID (Client)** notieren.

4. **Client-Secret in `wp-config.php` hinterlegen** (empfohlen, sonst landet es im Klartext in der Datenbank):

   ```php
   define( 'HBAES_AZURESYNC_CLIENT_SECRET', '…' );
   ```

5. **Einstellungen → Azure-Sync** öffnen:
   - Tab *Konfiguration*: Mandanten-ID, Client-ID und das Secret, falls es nicht in `wp-config.php` steht.
   - Tab *Synchronisierung*: optional Gruppen-ID, Benutzer-White-/Blacklist, Standardrolle, Intervall, Optionen,
     Löschfrist, Rollenzuordnung sowie Gruppen als Rollen mit Gruppen-White-/Blacklist.

6. **Optional SSO:** Auf dem Tab *Konfiguration* die angezeigte Redirect-URI kopieren und in der App-Registrierung unter
   *Authentifizierung → Plattform hinzufügen → Web* eintragen. Unter *API-Berechtigungen* die delegierten Berechtigungen
   `openid`, `profile` und `email` hinzufügen (meist schon vorhanden). Dann *SSO* einschalten.

7. **Optional E-Mail über Graph:** In der App-Registrierung die Anwendungsberechtigung `Mail.Send` hinzufügen und die
   Administratorzustimmung erteilen. `Mail.Send` erlaubt der App, als **jedes** Postfach des Mandanten zu senden. In
   Exchange Online deshalb auf das Absenderpostfach beschränken (*RBAC for Applications*, früher *Application Access
   Policy*). Dann auf dem Tab *E-Mail* den Versand einschalten, das Postfach eintragen, speichern und eine Testmail
   senden.

8. **Probelauf** starten und das Ergebnis prüfen. Erst dann *Jetzt synchronisieren* bzw. den automatischen Abgleich
   einschalten.

> **Hinweis zu „Verknüpfte Benutzer deaktivieren, die in Entra ID fehlen“:** Diese Option ist standardmäßig aus. Mit
> Gruppen-ID bedeutet „fehlen“ auch „nicht (mehr) Mitglied der Gruppe“, ebenso „durch White-/Blacklist ausgeschlossen“.
> Schließen die Listen alle Benutzer aus, wird niemand deaktiviert. Vor dem Einschalten einen Probelauf machen.

## Bedienung

**Backend:** *Einstellungen → Azure-Sync* hat vier Tabs: *Konfiguration* (Zugangsdaten, SSO), *Synchronisierung*
(Einstellungen, Listen, Buttons *Jetzt synchronisieren* und *Probelauf*), *E-Mail* (Versand über Graph, Testmail) und
*Protokoll* (die letzten 50 Einträge). Zugriff haben nur Benutzer mit `manage_options`.

**Block:** Im Editor *Entra-Profil* einfügen (Suche „Entra“ oder „Profil“). In der Seitenleiste wählt man den
Benutzer, leer bedeutet „Autor des Beitrags“ (auch in Vorlagen wie *Einzelner Beitrag*). Vorbelegt sind Foto, Name,
Position und Telefon, weitere Angaben fügt man über den Block-Inserter im Profil hinzu. Der Editor zeigt Platzhalter,
die echten Werte erscheinen im Frontend.

**WP-CLI** (in WordPress Studio mit `studio wp`, auf einem Server mit `wp`):

```powershell
studio wp azuresync ausfuehren --probelauf     # was würde sich ändern?
studio wp azuresync ausfuehren                 # Abgleich (Alias: run); Exit-Code 1 bei Fehler
studio wp azuresync gruppen [--probelauf]      # nur Gruppenrollen und Rollenzuordnung der vorhandenen Benutzer
studio wp azuresync status                     # Konfiguration, nächster und letzter Lauf, E-Mail-Versand
studio wp azuresync testmail ich@firma.de      # Testmail über Graph
studio wp azuresync protokoll --anzahl=50 --format=csv
```

**Status eines Laufs:**

| Status | Bedeutung |
|---|---|
| `erfolg` | Ohne Fehler durchgelaufen |
| `teilweise` | Durchgelaufen, einzelne Benutzer mit Fehler oder Graph lieferte keine Benutzer |
| `fehler` | Anmeldung oder Abfrage bei Microsoft gescheitert, es wurde nichts geändert |
| `uebersprungen` | Es lief bereits ein anderer Abgleich |

Häufige Fehlermeldungen und ihre Ursachen stehen in [docs/api-spec.md](docs/api-spec.md#fehlermeldungen).

**Für Entwickler:** Nach jedem Abgleich wird die Action `hbaes_azuresync_abgeschlossen` ausgelöst (Ergebnis-Array und
Auslöser). Alle Hooks und PHP-Dienste stehen in [docs/api-spec.md](docs/api-spec.md).

## Deinstallation

Beim Löschen über das Backend entfernt das Plugin seine Tabelle, Optionen, das Token und die Verknüpfungsdaten an den
Benutzern. **Die WordPress-Benutzer selbst bleiben bestehen.** Ausnahme: Ist *Deaktivierte Benutzer löschen* an, werden
Benutzer, die seit Ablauf der Löschfrist deaktiviert sind und weder Beiträge noch Kommentare haben, vorher gelöscht.
Die übrigen deaktivierten Benutzer werden **gesperrt**, weil die Anmeldesperre des Plugins mit ihm verschwindet: Sie
bekommen ein zufälliges Passwort und die E-Mail-Adresse `deaktiviert-<ID>@azuresync.invalid` (kein „Passwort vergessen“
möglich), Sitzungen und Anwendungspasswörter werden gelöscht. Inhalte und Name bleiben erhalten. Ein reines Deaktivieren
des Plugins stoppt nur den automatischen Abgleich, alle Daten bleiben erhalten.

## Entwicklung

Entwickelt mit [WordPress Studio](https://wordpress.studio/) (lokal SQLite, PHP 8.2). Hinweise für Claude Code stehen in
[CLAUDE.md](CLAUDE.md).

**Tests:** Integrationstests gegen die laufende Studio-Seite. Microsoft Graph wird dabei nachgebildet, es gibt keine
echten Aufrufe an Entra ID. Die echten Einstellungen bleiben unangetastet, und alle Testdaten (`aztest_…`) werden am Ende
entfernt. Ausführen in PowerShell aus dem Plugin-Ordner:

```powershell
.\tests\alle-tests.ps1                         # alle Tests, Exit-Code 1 bei Fehlern
.\tests\alle-tests.ps1 -Muster 'test_sync*'    # einzelne Tests
```

**Coding Standards:** WordPress Coding Standards (WPCS 3) über PHP_CodeSniffer, konfiguriert in `phpcs.xml.dist`:

```powershell
composer install
composer lint        # prüfen
composer lint:fix    # automatisch korrigierbare Befunde beheben
```

**Übersetzungen:** Quellsprache Deutsch, Vorlage `languages/hbaes-azuresync.pot`, Englisch in
`languages/hbaes-azuresync-en_US.po`. Nach Textänderungen die Vorlage neu erzeugen, die `.po` abgleichen, neue Texte
übersetzen und die `.mo` kompilieren (aus dem Site-Ordner):

```powershell
studio wp i18n make-pot wp-content\plugins\hbaes-azuresync wp-content\plugins\hbaes-azuresync\languages\hbaes-azuresync.pot --exclude=tests,docs,vendor
studio wp i18n update-po wp-content\plugins\hbaes-azuresync\languages\hbaes-azuresync.pot wp-content\plugins\hbaes-azuresync\languages
studio wp i18n make-mo wp-content\plugins\hbaes-azuresync\languages
studio wp i18n make-json wp-content\plugins\hbaes-azuresync\languages\hbaes-azuresync-en_US.po
```

Der letzte Befehl erzeugt die JSON-Übersetzung für das Editor-Skript des Blocks (`blocks/profil/index.js`). Er entfernt
die Texte, die nur im Skript vorkommen, aus der `.po`. Deshalb läuft er nach `make-mo`, `update-po` holt sie beim
nächsten Mal wieder aus der Vorlage. Die
Textdomain muss dort als String in jedem `__()` stehen, sonst findet `make-pot` die Texte nicht. Der Block braucht
keinen Build-Schritt (kein JSX, Abhängigkeiten in `index.asset.php`).

**Aufbau:** PSR-4-Klassen unter `src/` (Namespace `Hbaes\AzureSync\`) mit eigenem Autoloader, Einstieg ist
`Plugin::instanz()`. Details zu Klassen, Ablauf und Datenbankschema stehen in [docs/architecture.md](docs/architecture.md).

## Changelog

### 1.5.0

- Protokoll mit Einzelheiten je Lauf, auch im Probelauf und beim Einzelabgleich: angelegte, aktualisierte (mit
  geänderten Feldern bzw. Foto/Rollen), deaktivierte (Grund: in Entra ID deaktiviert oder fehlt) und reaktivierte
  Benutzer, zugewiesene und entzogene Rollen (Rollenzuordnung, Standardrolle) und Azure-Rollen sowie angelegte,
  umbenannte und gelöschte Azure-Rollen. Je Zeile höchstens 100 Einträge, Meldung höchstens 60 000 Bytes.
- Ergebnis eines Abgleichs mit neuem Schlüssel `details` (Backend-Hinweis und WP-CLI bleiben kurz).

### 1.4.0

- Rollenzuordnung Entra-Gruppe → WordPress-Rolle (Tabelle auf dem Tab *Synchronisierung*): zugeordnete Rollen werden
  vergeben und entzogen, ohne zugeordnete Rolle gilt die Standardrolle. Wirkt beim Abgleich, beim Gruppenabgleich und bei
  der Anmeldung. Administratoren, Azure-Rollen und von Hand vergebene andere Rollen bleiben unverändert.
- Block *Entra-Profil* mit Unterblöcken je Profilfeld (Autor des Beitrags oder gewählter Benutzer).
- Wiederholung bei Drosselung durch Graph (429, 503, bei Abfragen auch 504) mit `Retry-After`, höchstens dreimal.
- Löschfrist als Feld auf dem Tab *Synchronisierung* (1–365 Tage, Standard 30).
- Deaktivierte Benutzer: Anwendungspasswörter werden abgewiesen. Bei der Deinstallation werden übrige deaktivierte
  Benutzer gesperrt (zufälliges Passwort, unbrauchbare E-Mail, keine Sitzungen und Anwendungspasswörter).
- Protokoll speichert die Zahl unveränderter Benutzer (Spalte `unveraendert`, Schema-Version 3).

### 1.3.0

- E-Mail-Versand über Microsoft Graph (`sendMail`, Anwendungsberechtigung `Mail.Send`): neuer Tab *E-Mail* mit
  Absenderpostfach, *Gesendete Elemente* (Standard an) und Testmail, WP-CLI `azuresync testmail`. Fehler landen im
  Protokoll (Auslöser `mail`), kein Rückfall auf den Server.
- Benötigt WordPress 6.8 (`WP_PHPMailer`).

### 1.2.0

- Verknüpfte Benutzer ohne Rolle (außer Azure-Rollen) bekommen beim Abgleich die Standardrolle, auch bei der Anmeldung.
- Neue Option *Deaktivierte Benutzer löschen* (standardmäßig aus): löscht Benutzer, die seit mindestens 30 Tagen
  deaktiviert sind und weder Rolle noch Beiträge noch Kommentare haben, bei jedem vollständigen Abgleich und bei der
  Deinstallation. Der Zeitpunkt der Deaktivierung steht im Meta `hbaes_azuresync_deaktiviert_seit`. Bei früher
  deaktivierten Benutzern beginnt die Frist mit dem ersten Lauf. Filter `hbaes_azuresync_hat_inhalte` und
  `hbaes_azuresync_loeschfrist`.
- Protokoll mit neuer Spalte `geloescht` (Schema-Version 2), Ergebnis und WP-CLI mit Zähler `geloescht`.
- Englische Übersetzung (`en_US`).

### 1.1.1

- SSO: Nach der Anmeldung ohne `redirect_to` blieb die Seite weiß (leeres Ziel, keine Weiterleitung). Ziel jetzt wie bei
  `wp-login.php`: Backend, ohne `edit_posts` das Profil, ohne `read` die Startseite.
- Tests räumen ihre SSO-Protokolleinträge auf.

### 1.1.0

- Anmeldung mit Microsoft (SSO, OpenID Connect mit PKCE): Button auf der Anmeldeseite, Passwortanmeldung bleibt.
  Fehlende Konten werden nach den Regeln des Abgleichs angelegt bzw. verknüpft.
- Profilfotos werden höchstens alle 6 Stunden bei Graph geprüft (einstellbar, 0 = bei jedem Lauf).
- Übersetzungsvorlage `languages/hbaes-azuresync.pot`, Textdomain wird geladen.

### 1.0.0

- Erste stabile Version. Umfang wie 0.5.0: Benutzerabgleich mit Profilfeldern und Profilfoto, Gruppen als Rollen,
  White-/Blacklists, Kontenzuordnung, eigener Gruppenabgleich, Gruppenrollen bei der Anmeldung, Einstellungsseite mit
  Tabs und Protokoll mit Aufbewahrung von 3 Monaten.
- Schnittstellen (Optionen, Hooks, WP-CLI, PHP-Dienste in [api-spec.md](docs/api-spec.md)) gelten ab jetzt als stabil.
  Inkompatible Änderungen gibt es nur mit einer neuen Hauptversion.

### 0.5.0

- Eigener Gruppenabgleich (Buttons *Nur Gruppen abgleichen* / *Probelauf (nur Gruppen)*, `studio wp azuresync gruppen`).
- Gruppenrollen werden auch bei der Anmeldung für den angemeldeten Benutzer abgeglichen (`transitiveMemberOf`).
- Vorhandene Konten zuordnen: Kontenzuordnung `wp-benutzername = UPN/E-Mail/Objekt-ID`, optional über den Benutzernamen.
- Option *Neue Benutzer anlegen* (aus = nur vorhandene Konten abgleichen).

### 0.4.0

- Einstellungsseite mit Tabs: Konfiguration, Synchronisierung, Protokoll. Jeder Tab speichert nur seine Felder.
- White-/Blacklists für Benutzer und Gruppen, mehrere Einträge, Platzhalter `*` und `%`.
- Protokoll wird täglich aufgeräumt, Aufbewahrung 3 Monate (vorher 90 Tage und nur nach Cron-Abgleichen).

### 0.3.0

- Abhängigkeit zum Plugin Members (`Requires Plugins: members`).
- Alle Entra-Gruppen als WordPress-Rollen „Azure: <Gruppenname>“ ohne Rechte, transitiv den verknüpften Benutzern
  zusätzlich zugewiesen. Umbenennen und Löschen von Gruppen wird nachgezogen. Neue Option „Gruppen als Rollen“.
- Zusammenfassung des Gruppenabgleichs als Hinweis in Backend, WP-CLI und Protokoll.
- Reaktivierung stellt nur noch Rollen wieder her, die es noch gibt.

### 0.2.0

- Zusätzliche Profilfelder aus Entra ID: Position, Abteilung, Telefon, Mobiltelefon, Adresse und Manager. Sie werden als
  Benutzer-Metas gespeichert und im Benutzerprofil angezeigt.
- Profilfoto aus Entra ID als WordPress-Profilbild: zugeschnitten auf 256×256, nur bei Änderung neu geladen, beim
  Löschen des Benutzers mitgelöscht. Neue Option „Profilfoto … verwenden“.
- Graph-Abfragen laden den Manager per `$expand` mit (dadurch 100 statt 999 Benutzer je Seite).
- Bei 403 wird das zwischengespeicherte Token verworfen. Die Meldung nennt die wahrscheinliche Ursache.

### 0.1.0

- Erste Version: Abgleich mit Entra ID über Microsoft Graph (anlegen, aktualisieren, verknüpfen, deaktivieren,
  reaktivieren), optional auf eine Gruppe beschränkt.
- Auslöser: WP-Cron, Backend mit Probelauf, WP-CLI und Anmeldung. Dazu Protokolltabelle und Anmeldesperre für
  deaktivierte Benutzer.
- Schutzmechanismen für Administratoren, leere Graph-Antworten und parallele Läufe.
- Integrationstests mit nachgebildetem Graph, phpcs-Konfiguration und Dokumentation in `docs/`.
