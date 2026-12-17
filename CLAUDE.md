# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Kontext

Eigenes WordPress-Plugin „Sync for Microsoft Entra ID“: gleicht WordPress-Benutzer mit Microsoft Entra ID (Azure AD) über Microsoft Graph
ab. Nur lesend gegenüber Entra ID. Setzt das Plugin **Members** voraus (`Requires Plugins: members`, nur für mehrere
Rollen je Benutzer und Rechtevergabe, im Code wird Members nicht aufgerufen). Allgemeine Studio-/WP-CLI- und Datenbankregeln stehen in der Root-`CLAUDE.md` →
`AGENTS.md` → `STUDIO.md` sowie `.claude/rules/`. Eigenes Git-Repository (Branch `main`); das Site-Repo ignoriert den Ordner.

## Befehle

`studio` gibt es nur in **PowerShell**, nicht in Git Bash. `php` und `composer` sind nicht im PATH. Die Zeile
„Parameterformat falsch - 65001.“ in der `studio`-Ausgabe ist harmlos.

```powershell
.\tests\alle-tests.ps1                              # alle tests/test_*.php, Exit-Code 1 bei Fehlern
.\tests\alle-tests.ps1 -Muster 'test_sync*'         # einzelne Tests
studio wp eval-file wp-content\plugins\hbaes-entrasync\tests\test_synchronisierung.php   # aus dem Site-Ordner
studio wp entrasync ausfuehren [--probelauf]        # Alias: run
studio wp entrasync status
studio wp entrasync protokoll [--anzahl=20] [--format=table|csv|json]
composer install; composer lint / composer lint:fix # WPCS 3 (phpcs.xml.dist), braucht PHP + Composer im PATH
```

**Lint auf diesem Rechner** (ohne PHP/Composer im PATH): PHP 8.2 aus „Local“ verwenden. Es hat keine `php.ini`, deshalb
müssen die Erweiterungen per `-d` geladen werden (`extension_dir=…\ext`, `openssl`, `mbstring`, `zip`, `curl`). Composer
liegt unter `${env:ProgramFiles(x86)}\Local\resources\extraResources\bin\composer\composer.phar`. `composer install`
**im Plugin-Ordner scheitert** („Could not delete … vendor/…“), weil ein Dateiwächter im Site-Ordner Dateien sperrt.
Deshalb `composer.json` und `composer.lock` in ein Verzeichnis außerhalb des Site-Ordners kopieren, dort installieren und
`vendor\squizlabs\php_codesniffer\bin\phpcs` bzw. `phpcbf` aus dem Plugin-Ordner aufrufen (liest `phpcs.xml.dist`).

```powershell
$dir = "$env:APPDATA\Local\lightning-services\php-8.2.29+0\bin\win64"
$a   = @('-d', "extension_dir=$dir\ext", '-d', 'extension=openssl', '-d', 'extension=mbstring', '-d', 'extension=zip', '-d', 'extension=curl')
& "$dir\php.exe" @a <werkzeuge>\vendor\squizlabs\php_codesniffer\bin\phpcs -s
```

## Architektur

Details stehen in den Dokumenten unten. Hier nur die Regeln, die man beim Ändern kennen muss:

- PSR-4 unter `src/` (Namespace `Hbaes\EntraSync\`) mit eigenem Autoloader `src/autoload.php`. Das Plugin läuft also
  ohne `vendor/`, Composer dient nur für phpcs. **Neue Klassen** werden in `Plugin::__construct()` erzeugt
  (Konstruktor-Injektion) und über `readonly`-Eigenschaften bereitgestellt. Hooks registriert `Plugin::starten()`,
  Admin-Code nur bei `is_admin()`.
- Alle HTTP-Aufrufe zu Entra ID laufen über `wp_remote_*()` in `GraphClient`. Nur so greift der Mock der Tests.
- Schutzregeln in `Synchronisierung`, die nicht aufgeweicht werden dürfen: Administratoren werden **nie** deaktiviert.
  Liefert Graph eine leere Liste, werden fehlende Benutzer **nicht** deaktiviert. Die Sperre `hbaes_entrasync_sperre`
  wird im `finally` gelöst. Gelöscht werden Benutzer nur mit der Option `deaktivierte_loeschen` und nur, wenn sie
  verknüpft und seit Ablauf der Löschfrist (`loeschfrist_tage`, 1–365) deaktiviert sind (`hbaes_entrasync_deaktiviert_seit`) und weder Rolle noch
  Beiträge (alle Typen und Status) noch Kommentare haben (`deaktivierte_loeschen()`, `hat_inhalte()`).
  Die Metas `hbaes_entrasync_gesperrt_*` (Spur gesperrter Benutzer) löscht die Deinstallation **nicht**, sonst legt eine
  Neuinstallation Duplikate an. `benutzer_finden()` stellt solche Benutzer über `wiederherstellen()` wieder her.
  Ohne Rollenzuordnung wird die Hauptrolle nur ergänzt, vorhandene Rollen werden nicht geändert. Bei der
  Deinstallation sperrt `deaktivierte_sperren()` übrige deaktivierte Benutzer, weil die Anmeldesperre wegfällt.
  `werkzeuge/entsperren.php` hebt das ohne Plugin wieder auf (eigenständig, kein Autoloader, eigene Kopie der
  Meta-Schlüssel, `test_entsperren.php` prüft, dass sie zu `META_GESPERRT_*` passen).
- Neue Benutzer und Profiländerungen verschicken keine E-Mails.
- Ablauf des Client-Secrets (`SecretAblauf`): Die Warnung bei `admin_notices` liest nur den Transient (`ablauf( false )`),
  nie Graph bei jedem Seitenaufruf. Abgefragt wird täglich im Aufräum-Cron und auf dem Tab *Entra ID*. Das
  verwendete Secret wird nur über die ersten drei Zeichen (`hint`) erkannt, das Secret selbst nie ausgeben oder
  speichern. Tests bilden den Hinweis aus `client_secret()` (auf dieser Site kommt es aus der Konstante). Die Erinnerungsmail
  (`erinnern()`) läuft im Aufräum-Cron, Merker `hbaes_entrasync_secret_erinnert`: `test_secret.php` sichert ihn und
  stellt ihn am Ende wieder her, weil auch der Cron-Aufruf im Test ihn setzt.
- Profilfelder: Ein neues Feld braucht einen Eintrag in `GraphClient::FELDER` (`$select`), in `normalisieren()` und in
  `Profilfelder::FELDER`. Speichern, Löschen und Deinstallation laufen dann automatisch. Der Manager wird als
  Objekt-ID gespeichert, nie als WordPress-ID. Die Abteilung ist ein 1:n-Feld (kommagetrennt, `Profilfelder::MEHRFACH`):
  Filter und Auswahl immer über `Profilfelder::werte_liste()`, nie über den Rohwert. Das Blockfeld `email` kommt aus
  `user_email` (kein Profilfeld) und wird nur mit `antispambot()` ausgegeben.
- Gruppen als Rollen: Das Plugin fasst nur Rollen mit dem Präfix `entra_` an (Slug aus der Objekt-ID der Gruppe,
  Name „Entra: …“). Entra-Rollen haben **keine Capabilities**, das bleibt so. Tests sehen per Filter
  `hbaes_entrasync_verwaltete_rollen` nur `entra_aztest…`, damit ein Testlauf keine echten Entra-Rollen löscht.
  Der Einzelabgleich (Anmeldung) legt fehlende Entra-Rollen an und weist zu/entzieht, **löscht und benennt aber nie
  um**. Das macht nur der vollständige bzw. der Gruppenabgleich, weil nur er alle Gruppen kennt.
- Rollenzuordnung (`rollen_anpassen()`): Verwaltet werden nur die zugeordneten Rollen und die Standardrolle,
  `administrator` und `entra_…` sind nicht zuordenbar, Administratoren und Deaktivierte werden übersprungen. Fehlen
  Mitgliederdaten (Graph-Fehler, `$gruppen` = `null`), wird nur ergänzt, **nie entzogen**. Das bleibt so. Tests nutzen
  Gruppen `aztest-g-…` und echte Rollen (`editor`, `author`) nur an `aztest_`-Benutzern. Es gibt bewusst kein
  Zurücksetzen beim Speichern eines Profils, aber verwaltete Rollen und (bei `gruppen_als_rollen`) Entra-Rollen sind
  gesperrt (`Profilfelder::gesperrte_rollen()`, Skript für Members). `Rollenschutz` korrigiert jedes Schreiben von
  `<prefix>capabilities` (Filter `update_user_metadata`) gegen den gespeicherten Stand, also auch Massenaktionen,
  WP-CLI und Code. **Jede eigene Rollenänderung des Plugins läuft über `Rollenschutz::frei()`**, sonst wird sie
  zurückgedreht (auch in Tests, die Rollen verknüpfter Benutzer von Hand setzen). Administratoren, Deaktivierte und
  Unverknüpfte sind ausgenommen.
- Drosselung: Wiederholungen nur in `GraphClient::roh_anfrage()`. POST bei 504 nie wiederholen (doppelte Mails). Über
  30 s Retry-After oder 60 s Budget je Vorgang wird abgebrochen (`GraphFehler::wiederholen_nach()`), nie länger
  blockiert. Jeder neue Vorgang ruft zuerst `GraphClient::wartezeit_zuruecksetzen()`. Einen Nachlauf
  (`Synchronisierung::nachlauf_planen()`, beim Gruppenabgleich mit `$nur_gruppen` den Hook
  `hbaes_entrasync_nachlauf_gruppen`) planen nur die Auslöser in `NACHLAUF_AUSLOESER`, nie `test` oder Probeläufe.
  Der Einzelabgleich wartet höchstens `EINZEL_WARTEZEIT` (10 s) und plant nur bei `EINZEL_NACHLAUF_AUSLOESER`
  (`login`, `nachlauf`) einen Nachlauf je Benutzer (`benutzer_nachlauf_planen()`, Cron mit Benutzer-ID, entfernen mit
  `wp_unschedule_hook()`, weil `wp_clear_scheduled_hook()` nur Ereignisse ohne Argumente trifft).
  Tests stellen die Wartezeit per Filter `hbaes_entrasync_drosselung_wartezeit` auf 0 (`bootstrap.php`, `az_drosseln`,
  `az_fehler` für Fehler je URL) und entfernen einen selbst geplanten Nachlauf wieder.
- Block (`Profilblock`, `blocks/`): kein Build-Schritt, kein JSX. Jeder Block steht in der Kategorie `hbaes-entrasync`
  (`Plugin::BLOCKKATEGORIE`) in seiner `block.json`. Block *Entra-Anmeldung* (`Anmeldeblock`, `blocks/anmeldung/`):
  zeigt in der Editor-Vorschau (REST, `context=edit`) immer die Besucheransicht, Ziele nur über
  `wp_validate_redirect()`. Anmeldungen aus dem Block (Feld `hbaes_entrasync_block`) verarbeitet
  `Anmeldeblock::anmelden()` bei `login_form_login` über `wp_signon()`, Fehlermeldungen nur als feste Codes in der Adresse. Neue Abhängigkeiten in `index.asset.php` eintragen. In
  `index.js` die Textdomain in jedem `__()` als String schreiben (sonst findet `make-pot` die Texte nicht), danach
  `make-json` laufen lassen. Deaktivierte Benutzer werden nie gerendert, ein neues Profilfeld braucht zusätzlich einen
  Eintrag in `Profilblock::FELDER`, der Variation in `index.js` und dem `enum` in `blocks/profilfeld/block.json`. Die
  Editor-Vorschau holt die Werte über die REST-Route (`Profilblock::vorschau()`, gleiche Ausgabe wie `render.php`,
  Berechtigung `edit_posts`, Beitragsautor nur mit `edit_post`). Block *Entra-Profilliste* (`Profilliste`,
  `blocks/profilliste/`): nur verknüpfte, nicht deaktivierte Benutzer, Feldwerte über `Profilblock::wert_html()`
  (escaped). Suche, Auswahl und Seite kommen als GET-Parameter je Block (`liste<n>_…`, Nummer in Reihenfolge der
  Ausgabe) und werden serverseitig ausgewertet. `view.js` lädt dieselbe Adresse im Hintergrund und tauscht
  `.hbaes-entrasync-profilliste-ergebnis` aus, es gibt bewusst keine öffentliche REST-Route (Sichtbarkeit und Attribute
  bleiben so serverseitig). Tests beschränken die Liste per Filter `hbaes_entrasync_profilliste_abfrage` auf
  `aztest_`-Benutzer und rufen vor jedem Rendern `Profilliste::nummer_zuruecksetzen()`. Detailseite: Profilblock mit `ausAdresse` liest `?profil=<ID>`, ungültig = keine Ausgabe.
- Zuordnung bestehender Konten (`Synchronisierung::kandidat()`): Kontenzuordnung → E-Mail → Benutzername (Option).
  Ein schon verknüpftes Konto wird nie umgehängt, ein mehrdeutiger Benutzername nie zugeordnet.
- White-/Blacklists (`Muster`): Ausgeschlossene Benutzer gelten wie „nicht in Entra ID“. Schließen die Listen **alle**
  Benutzer bzw. Gruppen aus, wird nichts deaktiviert bzw. gelöscht (Schutz gegen Tippfehler), das bleibt so.
- Einstellungsseite mit Tabs: Jedes Formular schickt `_tab` mit, `Einstellungen::bereinigen()` übernimmt nur die Felder
  aus `Einstellungen::TABS`. Eine neue Einstellung braucht einen Eintrag in `STANDARD`, in `bereinigen()` und in `TABS`.
- SSO (`Sso`): state (Cookie + einmaliger Transient), nonce und PKCE dürfen nicht wegfallen. Neue Konten per SSO
  entstehen nur über `Synchronisierung::sso_benutzer()`, also mit denselben Regeln wie beim Abgleich. Fehlertexte auf
  `wp-login.php` sind feste Texte zu Codes (`Sso::meldung()`), nie Text aus der URL. Testbar ohne Weiterleitungen über
  `start()`/`rueckruf()`, ID-Tokens baut `az_id_token()` in `tests/bootstrap.php`, signiert mit einem je Lauf erzeugten
  RSA-Schlüssel (`az_testschluessel()`, JWKS-Mock `az_jwks()`, kein privater Schlüssel im Repository). Die
  Signaturprüfung (nur `RS256`, Schlüssel aus JWKS) darf nicht wegfallen. Front-Channel-Logout beendet nur Sitzungen mit
  passender `sid` (`session_tokens`), nie alle Sitzungen eines Benutzers.
- Mailversand (`Mailversand`, `GraphMailer`): `pre_wp_mail` tauscht nur die globale `$phpmailer` aus und gibt den Wert
  unverändert zurück, damit `wp_mail()` und `phpmailer_init` normal laufen. Absender ist immer `mail_absender`, eine
  fremde From-Adresse wird nur Reply-To. Jede Mail (gesendet oder Fehler) kommt ins Mail-Protokoll (`MailProtokoll`,
  eigene Tabelle) **ohne Mailinhalt**, nie ins Abgleichsprotokoll. Einzige Ausnahme: Scheitert `senden()`, landet die
  Mail in der Spalte `inhalt`, nur über `Tresor` verschlüsselt (nie Klartext), höchstens 30 Tage
  (`MailProtokoll::ABLAGE_TAGE`, Aufräum-Cron), nach erneutem Senden oder Verwerfen wieder `NULL`. Listen lesen nie
  `inhalt` (`letzte()`, `nicht_zugestellt()`, `Bericht` mit fester Spaltenliste). Die Ansicht (`Admin\NichtZugestellt`)
  zeigt HTML nur im iframe mit `sandbox=""` unter strenger CSP. Wiederholt werden nur vorübergehende Fehler
  (`Mailversand::voruebergehend()`), SMTP (`SmtpVersand`) erst nach allen Versuchen bzw. sofort bei dauerhaften Fehlern
  (mit `smtp_sofort` auch bei vorübergehenden).
  Das SMTP-Passwort nur verschlüsselt speichern, nie ausgeben. Tests: `bootstrap.php` schaltet Wiederholung und SMTP
  aus und stellt den Cron `hbaes_entrasync_mail_wiederholen` am Ende wieder her, SMTP nur über den Filter
  `hbaes_entrasync_smtp_versand` (nie echte Verbindung).
- Einstellungsseite: Abschnitte als Karten (`.hbaes-entrasync-karte`), Styles nur in `assets/admin.css`, Status oben aus
  `Einstellungsseite::status_kacheln()` (nur gespeicherte Stände, nie Graph abfragen). Fehler führen zu `false`, nie zum Rückfall auf
  `mail()`. Über 3 MB Anhänge: Entwurf + Upload-Session (`mail_mit_upload_senden()`), bei Fehlern den Entwurf löschen.
  Tests: `sendMail` und gesendete Entwürfe landen im Mock in `$GLOBALS['az_mails']`, Entwürfe und Uploads in
  `az_entwuerfe`/`az_uploads`. Ohne aktiven `GraphMailer` blockiert `test_mail.php` jeden Versand, es gehen also keine
  echten Mails raus.
- Zusammenfassung (`Bericht`): liest nur die Protokolle, schreibt nichts. Eigener Cron `hbaes_entrasync_bericht`,
  `planen()` nur beim Speichern der Einstellungen bzw. wenn er fehlt, **nie in Tests** (würde den echten Cron ändern).
  Tests schreiben Einträge mit Zeitpunkt 2001 und löschen sie am Ende. Benutzer kommen aus den Protokoll-Einzelheiten
  („Art (n): a; b“), neue Arten dort ggf. in `Bericht::ARTEN` ergänzen.
- Übersetzungen: Quellsprache Deutsch, Englisch in `languages/hbaes-entrasync-en_US.po`, `en_GB` daraus abgeleitet (nur britische Schreibweise, danach
  `make-mo` und `make-json` auch für `en_GB`). Nach Textänderungen die `.pot`
  neu erzeugen, die `.po` abgleichen und neue Texte übersetzen, dann die `.mo` kompilieren (Befehle im README unter
  „Entwicklung“). Protokollmeldungen bleiben deutsch (Daten, keine Oberfläche).
- Profilfoto: Das Format der gespeicherten Datei ist nicht fest. Diese Site wandelt JPEG beim Speichern in AVIF um
  (`webp-uploads`, Filter `image_editor_output_format`), maßgeblich ist der Pfad aus `$editor->save()`. Fotos nur über
  `Profilfoto::datei()`/`pfad()` ansprechen.
- Protokoll-Einzelheiten: Jede neue Änderung an Benutzern oder Rollen mit `Synchronisierung::detail()` (bzw. in `Gruppen`
  über `$z['details']`) melden, damit im Protokoll steht, wen sie betrifft. Benutzer immer mit Login nennen, nie mit
  Mailinhalt oder Secrets.
- Umbenennung in 2.0.0 (vorher „Azure-Sync“, Präfix `hbaes_azuresync_`, Rollen `azure_`): `Migration` übernimmt alte
  Daten einmal je Site (Merker `hbaes_entrasync_migriert`). Alte und neue Präfixe sind absichtlich gleich lang, damit
  `REPLACE()` serialisierte Werte nicht zerstört. Tabellen nur per `dbDelta()` + `INSERT … SELECT` + `DROP` umziehen,
  `RENAME TABLE` kennt die SQLite-Integration nicht (`ALTER TABLE … RENAME` meldet dort Erfolg ohne Wirkung).
  `Tresor` leitet den Schlüssel weiter aus `hbaes-azuresync-tresor` ab, **nicht ändern**, sonst sind gespeicherte
  Mails und das SMTP-Passwort unlesbar.
- Zeitpunkte im Protokoll in UTC. **Bei jeder Schemaänderung `Protokoll::SCHEMA_VERSION` erhöhen** (wird bei
  `plugins_loaded` nachgezogen).
- Bei Änderungen an Schema, Schnittstellen oder Umfang die passende Datei in `docs/` mitpflegen.

Dokumente:

- Klassen, Ablauf, Zustände, Schutzmechanismen, DB-Schema, Optionen/Metas/Transients: @docs/architecture.md
- Schnittstellen (Backend-Seite, admin-post, WP-CLI, Hooks, Optionen, PHP-Dienste, Graph-Aufrufe, Fehlermeldungen): @docs/api-spec.md
- Erledigte und offene Aufgaben, bekannte Einschränkungen: @docs/roadmap.md

## Tests

Integrationstests gegen die laufende Studio-Seite, nur über WP-CLI und nur bei `wp_get_environment_type()` = `local`
bzw. `development`. Jedes Skript beginnt mit `require __DIR__ . '/bootstrap.php';` und gibt je Prüfung `OK …` oder
`FEHLER …` aus (`az_pruefen()`).

- **Kein echtes Entra ID**: `bootstrap.php` beantwortet Token- und Graph-Anfragen per `pre_http_request` aus
  `$GLOBALS['az_entra']` (Rohdaten wie von Graph, Helfer `az_entra_benutzer()`). `$GLOBALS['az_http_code']` simuliert
  Fehler.
- Die Einstellungen kommen per `pre_option_…`-Filter aus `$GLOBALS['az_einstellungen']`. **Die echte Option nie in
  Tests speichern.** „Fehlende deaktivieren“ ist per Filter `hbaes_entrasync_verknuepfte_benutzer` auf Objekt-IDs
  `aztest-…` beschränkt.
- Testdaten: Benutzer `aztest_…@example.test`, Abgleich mit Auslöser `test` (`az_sync()`). Das Sicherheitsnetz löscht
  am Skriptende nur diese Benutzer, die Protokolleinträge mit Auslöser `test` nach dem Start, das Test-Token und eine
  vom Test gesetzte Sperre.
