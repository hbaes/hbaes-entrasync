# Roadmap

Alle Aufgaben des Plugins „Sync for Microsoft Entra ID“: erledigte nach Version, danach die offenen.
Stand: Version 3.3.1.

## Erledigt

### 0.1.0 – Grundgerüst und Benutzerabgleich

- [x] Plugin-Grundgerüst (Header, Konstanten, eigener PSR-4-Autoloader, Singleton, Aktivierung/Deaktivierung/Uninstall)
- [x] Einstellungen über die Settings API: Mandant, Client-ID, Secret, Gruppe, Standardrolle, Intervall, Optionen
- [x] Client-Secret wahlweise aus `HBAES_ENTRASYNC_CLIENT_SECRET` in `wp-config.php`
- [x] Graph-Client mit Client-Credentials-Flow, Token-Cache und Paging
- [x] Einschränkung auf (verschachtelte) Mitglieder einer Gruppe
- [x] Abgleich: anlegen, aktualisieren, über E-Mail verknüpfen, deaktivieren, reaktivieren (gemerkte Rollen)
- [x] Fehlende Benutzer optional deaktivieren
- [x] Schutz: Administratoren nie deaktivieren, keine Deaktivierung bei leerer Graph-Antwort, Sperre gegen parallele Läufe
- [x] Anmeldesperre für deaktivierte Benutzer, Sitzungen beim Deaktivieren beenden
- [x] Auslöser: WP-Cron, Button und Probelauf im Backend, WP-CLI (`ausfuehren`, `status`, `protokoll`), Abgleich bei der Anmeldung
- [x] Protokolltabelle mit Aufbewahrung von 90 Tagen (ab 0.4.0: 3 Monate, täglicher Cron)
- [x] Integrationstests mit gemocktem Graph (`tests/`, `alle-tests.ps1`)
- [x] phpcs-Konfiguration (WPCS 3) und Composer-Skripte
- [x] Dokumentation: `README.md`, `CLAUDE.md`, `docs/architecture.md`, `docs/api-spec.md`, `docs/roadmap.md`

### 0.2.0 – Profilfelder und Profilfoto

- [x] Profilfelder Position, Abteilung, Telefon, Mobiltelefon, Adresse und Manager als Benutzer-Metas
- [x] Schreibgeschützter Abschnitt „Microsoft Entra ID“ im Benutzerprofil, Manager mit Link auf sein Konto
- [x] Profilfoto als Avatar (`pre_get_avatar_data`), 256×256, Download nur bei geändertem ETag, Option zum Abschalten
- [x] Foto wird beim Löschen des Benutzers und bei der Deinstallation entfernt
- [x] Tests für Profilfelder und Profilfoto (`tests/test_profil.php`)

### 0.3.0 – Gruppen als Rollen

- [x] Alle Entra-Gruppen als Rollen `entra_<Objekt-ID>` / „Entra: <Gruppenname>“ ohne Rechte
- [x] Transitive Mitgliedschaft, Zuweisung zusätzlich zur Hauptrolle, Entzug bei Austritt
- [x] Umbenennen und Löschen von Gruppen nachziehen, leere Gruppenliste löscht nichts
- [x] Tests (`tests/test_gruppen.php`), Testlauf rührt echte Entra-Rollen nicht an
- [x] Erster echter Abgleich: 114 Benutzer angelegt, 53 Gruppen als Rollen, 655 Zuweisungen
- [x] Abhängigkeit zum Plugin Members (`Requires Plugins: members`)

### 0.4.0 – Tabs, White-/Blacklists, Protokoll-Aufräumen

- [x] Einstellungsseite mit Tabs Konfiguration, Synchronisierung, Protokoll (jeder Tab speichert nur seine Felder)
- [x] White-/Blacklists für Benutzer (UPN, E-Mail, Anzeigename) und Gruppen (Name, Objekt-ID), Platzhalter `*` und `%`
- [x] Schutz: Listen, die alles ausschließen, deaktivieren keine Benutzer und löschen keine Rollen
- [x] Täglicher Cron löscht Protokolleinträge älter als 3 Monate
- [x] Tests (`tests/test_muster.php`, `tests/test_listen.php`)

### 0.5.0 – Gruppenmitgliedschaften und vorhandene Konten

- [x] Eigener Gruppenabgleich (Admin-Buttons, `studio wp entrasync gruppen`)
- [x] Gruppenrollen beim Einzelabgleich nach der Anmeldung (`transitiveMemberOf`)
- [x] Zuordnung vorhandener Konten über Kontenzuordnung und optional über den Benutzernamen
- [x] Option „Neue Benutzer anlegen“
- [x] Tests (`tests/test_zuordnung.php`)

### 1.0.0 – Erste stabile Version

- [x] Umfang von 0.1.0 bis 0.5.0, Schnittstellen in `docs/api-spec.md` gelten als stabil (Semantic Versioning)

### 1.1.0 – SSO, Foto-Intervall, Übersetzungsvorlage

- [x] Anmeldung mit Microsoft (OpenID Connect, Authorization-Code-Flow mit PKCE), Button neben dem Passwortformular
- [x] Fehlende Konten bei der SSO-Anmeldung nach den Abgleichregeln anlegen bzw. verknüpfen
- [x] Profilfoto höchstens alle 6 Stunden prüfen (einstellbar)
- [x] Übersetzungsvorlage `languages/hbaes-entrasync.pot`, Textdomain laden
- [x] Tests (`tests/test_sso.php`)

### 1.1.1 – Korrektur SSO

- [x] Weiße Seite nach der SSO-Anmeldung ohne `redirect_to` behoben (`Sso::ziel()`)
- [x] Tests räumen Protokolleinträge mit Auslöser `sso` auf

### 1.2.0 – Rollen ergänzen, deaktivierte Benutzer löschen, Englisch

- [x] Verknüpfte Benutzer ohne Rolle (außer Entra-Rollen) bekommen beim Abgleich und bei der Anmeldung die Standardrolle
- [x] Option „Deaktivierte Benutzer löschen“ (ohne Beiträge und Kommentare), beim Abgleich und bei der Deinstallation
- [x] Löschfrist: erst nach 30 Tagen Deaktivierung (Meta `hbaes_entrasync_deaktiviert_seit`, Filter `hbaes_entrasync_loeschfrist`)
- [x] Protokollspalte `geloescht` (Schema-Version 2)
- [x] Englische Übersetzung `languages/hbaes-entrasync-en_US.po/.mo`
- [x] Tests (`tests/test_rollen_loeschen.php`)

### 1.3.0 – E-Mail über Microsoft Graph

- [x] `wp_mail()` über Graph (`sendMail`, Anwendungsberechtigung `Mail.Send`) statt `mail()`/SMTP, per `pre_wp_mail` und `GraphMailer`
- [x] Absender immer das Postfach, abweichende From-Adresse als Reply-To, „Gesendete Elemente“ einstellbar
- [x] Fehler: `wp_mail()` liefert `false`, Protokoll mit Auslöser `mail` (ohne Inhalt), kein Rückfall auf den Server
- [x] Tab *E-Mail* mit Testmail, WP-CLI `entrasync testmail`
- [x] WordPress ab 6.8 (`WP_PHPMailer`)
- [x] Tests (`tests/test_mail.php`)

### 1.4.0 – Rollenzuordnung, Profilblock, Drosselung

- [x] Rollenzuordnung Entra-Gruppe → WordPress-Rolle (Tabelle mit Gruppenauswahl auf dem Tab *Synchronisierung*)
- [x] Vorhandene Rollen anpassen: zugeordnete Rollen vergeben und entziehen, sonst Standardrolle, von Hand vergebene
      andere Rollen, Entra-Rollen und Administratoren bleiben
- [x] Block *Entra-Profil* mit Unterblock je Profilfeld (Autor des Beitrags oder gewählter Benutzer)
- [x] Wiederholung bei 429/503 (Abfragen auch 504) mit `Retry-After`, höchstens dreimal, höchstens 30 s Wartezeit
- [x] Löschfrist als Feld auf der Einstellungsseite (1–365 Tage)
- [x] Deaktivierte Benutzer: Anwendungspasswörter abweisen, bei der Deinstallation sperren (Passwort, E-Mail,
      Sitzungen, Anwendungspasswörter)
- [x] Protokollspalte `unveraendert` (Schema-Version 3)
- [x] Tests (`tests/test_drosselung.php`, `test_rollenzuordnung.php`, `test_sperre.php`, `test_block.php`)

### 1.5.0 – Protokoll mit Einzelheiten

- [x] Einzelheiten im Protokoll: wer angelegt, aktualisiert (mit Grund), deaktiviert (mit Grund), reaktiviert, wem welche
      Rollen und Entra-Rollen zugewiesen bzw. entzogen wurden, welche Entra-Rollen angelegt, umbenannt, gelöscht wurden
- [x] Meldung bis 60 000 Bytes statt 10 000 Zeichen, je Detailzeile höchstens 100 Einträge
- [x] Tests (`test_rollenzuordnung.php`, `test_gruppen.php`, `test_synchronisierung.php`)

### 1.6.0 – Mail-Protokoll, große Anhänge, SSO-Signatur und Abmeldung

- [x] Eigenes Mail-Protokoll (Tabelle, Tab, WP-CLI) für jede gesendete und gescheiterte Mail, ohne Inhalt (Schema-Version 4)
- [x] Anhänge über 3 MB bis 150 MB per Entwurf und Upload-Session (`Mail.ReadWrite`)
- [x] Drosselung: Abbruch statt langem Warten, Nachlauf per WP-Cron
- [x] SSO: Signatur des ID-Tokens über JWKS prüfen, Abmeldung in beide Richtungen (RP-initiiert und Front-Channel)
- [x] Rollenzuordnung: Hinweis im Benutzerprofil und Spalte in der Benutzerliste
- [x] Block: Vorschau mit echten Werten im Editor (REST-Route)
- [x] Tests (`test_mail.php`, `test_drosselung.php`, `test_sso.php`, `test_block.php`, `test_rollenzuordnung.php`)

### 1.7.0 – Gesperrte Rollen, Neuinstallation, Profilliste

- [x] Verwaltete Rollen und Entra-Rollen in der Rollenauswahl des Profils gesperrt, beim Speichern geschützt
- [x] Deinstallation: Spur an gesperrten Benutzern, Neuinstallation verknüpft und reaktiviert sie statt Duplikaten,
      WP-CLI `entrasync gesperrte`
- [x] Nachlauf nach Drosselung auch für den reinen Gruppenabgleich
- [x] Britisches Englisch (`en_GB`)
- [x] Block *Entra-Profilliste* (Tabelle/Karten, feste Filter, Suche und Auswahl für Besucher, Detailseite über
      `?profil=`), Sichtbarkeit für beide Blöcke
- [x] Tests (`test_profilliste.php`, `test_sperre.php`, `test_rollenzuordnung.php`, `test_drosselung.php`)

### 1.8.0 – Rollenschutz überall, Profilliste mit Seiten

- [x] Gesperrte Rollen auch gegen Massenaktionen, WP-CLI und Code geschützt (`Rollenschutz`, Filter
      `update_user_metadata`), Ausweg über `Rollenschutz::frei()` und Filter `hbaes_entrasync_rollenschutz`
- [x] Profilliste: Suche und Auswahl serverseitig über alle Einträge (GET-Parameter je Block, ohne JavaScript als
      Formular), Seiten mit Seitenlinks (`proSeite`), Nachladen ohne Neuladen in `view.js`
- [x] Tests (`test_rollenzuordnung.php`, `test_profilliste.php`)

### 1.8.1 – Korrektur Profilliste

- [x] PHP-Warnung bei der Auswahlliste *Ort* behoben, im Browser (Edge headless) getestet: Blättern, Suche, Auswahl,
      Neuladen, ohne JavaScript

### 1.9.0 – E-Mail in den Profilblöcken, mehrere Abteilungen

- [x] Feld *E-Mail* im Profilblock und in der Profilliste (`mailto:`, `antispambot()`, keine Sperradressen)
- [x] Abteilung als 1:n-Feld (kommagetrennt): Filter, Auswahl und Editor-Vorschläge je Abteilung
- [x] Tests (`test_block.php`, `test_profilliste.php`)

### 1.10.0 – Abteilungen als Liste

- [x] Option „Mehrere Abteilungen als Liste“ im Profil-Unterblock und in der Profilliste
- [x] Tests (`test_block.php`, `test_profilliste.php`)

### 1.11.0 – Ablauf des Client-Secrets

- [x] Ablaufdatum aus Entra ID (`Application.Read.All`), verwendetes Secret über `hint`, Anzeige auf dem Tab
      *Konfiguration*, Warnung im Backend ab 30 Tagen, WP-CLI `status`, Datum von Hand als Ausweichlösung
- [x] `Application.Read.All` in Entra ID erteilt, Ablauf mit dem echten Mandanten gelesen
- [x] Tests (`test_secret.php`)

### 1.12.0 – Immer CC und BCC

- [x] *Immer CC* und *Immer BCC* für jede Mail über Graph (Tab *E-Mail*), ohne doppelte Empfänger, im Mail-Protokoll
- [x] Tests (`test_mail.php`)

### 1.13.0 – Erinnerungsmail zum Secret-Ablauf

- [x] Ab 14 Tagen vor Ablauf täglich an einstellbare Adressen (leer = Administrator-Adresse), ab 7 Tagen auch an alle
      Administratoren, nach Ablauf weiter täglich, höchstens eine Mail je Tag, abschaltbar
- [x] Tests (`test_secret.php`)

### 1.14.0 – Anmeldeseite

- [x] Button „Mit Microsoft anmelden“ im Stil von Microsoft oben, Benutzername und Passwort aufklappbar
- [x] Logo der Website, Hintergrund- und Akzentfarbe einstellbar
- [x] Tests (`test_loginseite.php`), im Browser (Edge headless) geprüft: zugeklappt, aufklappen, `?passwort=1`,
      Fehlversuch, ohne JavaScript

### 1.15.0 – Hintergrundbild der Anmeldeseite

- [x] Hintergrundbild aus der Mediathek als Alternative zur Farbe, Links unter dem Kasten auf heller Fläche
- [x] Akzentfarbe färbt den Microsoft-Button nicht mehr
- [x] Tests (`test_loginseite.php`), im Browser (Edge headless) mit Bild und Akzentfarbe geprüft

### 1.16.0 – Block „Entra-Anmeldung“, Blockkategorie

- [x] Block *Entra-Anmeldung*: Microsoft-Button, Passwort aufklappbar/immer/nie, Ziel, Ansicht für Angemeldete
- [x] Alle Blöcke in der Kategorie „Sync for Microsoft Entra ID“
- [x] Tests (`test_anmeldeblock.php`), im Browser (Edge headless) geprüft: Besucheransicht, Aufklappen, Rücksprung,
      Kategorie und Vorschau im Editor

### 1.17.0 – Fehlermeldung im Anmeldeblock

- [x] Fehlversuche (leer, falsch, deaktiviert) zurück auf die Seite mit dem Block, feste Meldung im Block
- [x] Tests (`test_anmeldeblock.php`), im Browser (Edge headless) geprüft: falsches Passwort, leere Felder, Erfolg

### 1.18.0 – Zusammenfassung per E-Mail

- [x] Täglich oder wöchentlich zur gewählten Uhrzeit: Abgleiche, Benutzeränderungen, Mails, Ablauf des Secrets
- [x] Nur bei Ereignissen, Empfänger einstellbar, WP-CLI `entrasync bericht` (Vorschau, `--senden`)
- [x] Tests (`test_bericht.php`)

### 1.19.0 – Nicht zugestellte Mails

- [x] Nicht zugestellte Mails 30 Tage verschlüsselt gespeichert (Inhalt und Anhänge bis 5 MB, AES-256-GCM)
- [x] Tab *Nicht zugestellt* mit Ansicht im Popup (Layout wie ein Lesebereich), erneut senden per Klick, verwerfen
- [x] Tests (`test_ablage.php`), im Browser (Edge headless) geprüft: Liste, Popup, Schließen, Verwerfen, Nonce

### 1.20.0 – Neue Optik, Wiederholung, SMTP

- [x] Einstellungsseite mit Statusübersicht, Karten und Schaltern, Abschnitt „Über Sync for Microsoft Entra ID“
- [x] Zusammenfassung: Option „Nur bei Problemen senden“
- [x] Automatische Wiederholung nicht zugestellter Mails (1–5 Versuche, 1–60 Minuten Abstand, nur vorübergehende Fehler)
- [x] SMTP als Ausweichweg nach allen Wiederholungen bzw. sofort bei dauerhaften Fehlern, Passwort verschlüsselt
- [x] Tests (`test_wiederholung.php`, `test_bericht.php`), im Browser (Edge headless) geprüft: alle Tabs, Status, Schalter

### 1.20.1 – SMTP-Testmail, Zertifikate

- [x] Knopf „SMTP-Testmail senden“ und `testmail --smtp`
- [x] SMTP: „Alle Zertifikate akzeptieren“, Hinweis bei Verbindungsfehlern mit TLS
- [x] Fehlertexte im Protokoll ohne doppelte HTML-Maskierung
- [x] Tests (`test_wiederholung.php`), mit dem echten SMTP-Server geprüft (Verbindung und Anmeldung, ohne Versand)

### 1.20.2 – Erneut senden per SMTP

- [x] „Erneut senden“ nutzt den SMTP-Ausweichweg, wenn Graph scheitert oder aus ist
- [x] „Über Sync for Microsoft Entra ID“ als eigener Tab
- [x] Tab *Konfiguration* geteilt in *Entra ID* und *SSO*
- [x] Tests (`test_wiederholung.php`)

### 1.20.3 – SMTP sofort

- [x] Option „SMTP auch bei vorübergehenden Fehlern sofort verwenden“
- [x] Tests (`test_wiederholung.php`)

### 1.21.0 – Nachlauf für den Einzelabgleich

- [x] Einzelabgleich wartet bei Drosselung höchstens 10 s, bei Abbruch Nachlauf je Benutzer (Cron
      `hbaes_entrasync_nachlauf_benutzer`), WP-CLI `status` zeigt ihn
- [x] Tests (`test_drosselung.php`)

### 1.22.0 – Entsperren ohne Plugin

- [x] Skript `werkzeuge/entsperren.php` (auflisten, alle oder einzelne, Mail „Passwort zurücksetzen“, Probelauf)
- [x] Tests (`test_entsperren.php`), ohne Plugin (`--skip-plugins`) aufgerufen

### 2.0.0 – Neuer Name „Sync for Microsoft Entra ID“

- [x] Umbenannt (Marke von Microsoft nur nach „for“, Vorgabe von wordpress.org), neue Bezeichner: Ordner und Textdomain
      `hbaes-entrasync`, Präfix `hbaes_entrasync_`, Konstanten `HBAES_ENTRASYNC_*`, Namespace `Hbaes\EntraSync`,
      Blöcke `hbaes-entrasync/…`, WP-CLI `entrasync`, Gruppen-Rollen `entra_…` / „Entra: …“
- [x] Migration der Daten aus 1.x (`Migration`, Schema-Version 7): Optionen, Crons, Tabellen, Metas, Rollen samt
      Zuweisungen, Block-Markup, Sperradressen, Fotoordner
- [x] `readme.txt` nach den Vorgaben von wordpress.org mit Screenshots
- [x] Zeitpunkte in der Oberfläche im Format der Site (`Einstellungsseite::zeitpunkt()`, `zeitpunkt_utc()`, `zeitpunkt_kurz()`)
- [x] Tests (`test_migration.php`)

### 3.0.0 – Mailversand als eigenes Plugin

- [x] E-Mail über Graph, Mail-Protokoll, nicht zugestellte Mails, Wiederholung und SMTP in das Plugin
      `hbaes-entra-graphmail` ausgelagert (dort Roadmap und Doku)
- [x] Übernahme der Daten durch das neue Plugin, Hinweis im Backend bis dahin
- [x] Zusammenfassung bleibt hier (Tab *Zusammenfassung*), Mails per Filter `hbaes_entrasync_bericht_mails`
- [x] Tests (`test_mailhinweis.php`, `test_bericht.php`), echte Daten lokal übernommen und verglichen
- [x] Screenshots in `.wordpress-org/` neu aufgenommen (Demo-Daten)

### 3.1.0 – Drosselung ohne Warten im Vordergrund

- [x] Wartezeit bei Drosselung je Auslöser (`Synchronisierung::wartezeit()`): Anmeldung und SSO-Erstanmeldung 0 s
      (sofort Abbruch, Nachlauf je Benutzer), Backend (Button, Secret-Ablauf) 10 s, Gruppenvorschläge 0 s,
      Hintergrund (Cron, CLI, Nachlauf) weiter 60 s. `EINZEL_WARTEZEIT` entfällt
- [x] Tests (`test_drosselung.php`)

### 3.2.0 – Schlanke Profilliste, weitere Sprachen

- [x] Profilliste: feste Filter liefern nur IDs, Suche, Auswahl, Sortierung und Seiten laufen auf einem schlanken Index
      (`Profilliste::index()`), vollständige Benutzerobjekte nur für die angezeigte Seite
- [x] Tests (`test_profilliste.php`)
- [x] Übersetzungen Französisch (`fr_FR`), Niederländisch (`nl_NL`) und Italienisch (`it_IT`), JSON der Editor-Skripte
      aus Kopien der `.po` (sonst gehen die Skript-Texte bei `make-json` verloren)

### 3.3.0 – Button im Hintergrund, Entsperr-Skript gesichert

- [x] Button „Jetzt synchronisieren“ (auch Probelauf und nur Gruppen) als einmaliger WP-Cron
      (`Synchronisierung::hintergrund_starten()`), die Seite kehrt sofort zurück und zeigt das Ergebnis per `fetch()`,
      sobald es da ist. Im Hintergrund gilt das Budget von 60 s bei Drosselung
- [x] Deinstallation kopiert `werkzeuge/entsperren.php` nach `uploads/hbaes-entrasync-entsperren/`, wenn gesperrte
      Benutzer übrig bleiben (`Plugin::entsperren_sichern()`)
- [x] Tests (`test_hintergrund.php`)

### 3.3.1 – Korrektur Statusübersicht

- [x] Kachel *Client-Secret* zeigt den Ablauf zuverlässig: Stand nur bei geändertem Mandanten, Client oder Secret
      verwerfen (`SecretAblauf::bei_aenderung()`), auf dem Tab *Entra ID* vor der Statusübersicht abfragen
- [x] Tests (`test_secret.php`)

## Offen

- [ ] (keine offenen Wünsche)



### Inbetriebnahme 1.6.0

- [x] `Mail.ReadWrite` per RBAC for Applications nur für das Absenderpostfach zuweisen (Rolle `Application Mail.ReadWrite`
      mit dem Bereich von `Mail.Send`), nicht in Entra ID erteilen
- [x] Testmail mit Anhang über 3 MB (Upload-Session) erfolgreich (4 MB, 4,3 s)
- [x] Redirect-URI nach Abmeldung in der App-Registrierung eingetragen
- [ ] Front-Channel-Logout-URL eintragen, sobald die Site über HTTPS läuft (Studio lokal nur HTTP, Entra ID verlangt
      HTTPS). Bis dahin wirkt nur die Richtung WordPress → Microsoft

### Inbetriebnahme E-Mail

- [x] `Mail.Send` in Entra ID erteilt, erste Testmail über Graph erfolgreich
- [x] `Mail.Send` per RBAC for Applications in Exchange Online auf das Absenderpostfach beschränkt, Erteilung in Entra ID entfernt
- [x] Testmail nach der Exchange-Einschränkung erfolgreich gesendet

### Inbetriebnahme

- [x] App-Registrierung in Entra ID anlegen und Berechtigungen erteilen (`User.Read.All`, ggf. `GroupMember.Read.All`)
- [x] Erster Probelauf gegen den echten Mandanten (116 Benutzer, 114 würden angelegt)
- [x] Sicherheitsgruppe für die WordPress-Benutzer anlegen und als Gruppen-ID eintragen („Alle Benutzer“, 116 Mitglieder)
- [x] Überflüssige App-Berechtigungen `User.ReadWrite.All` und `Group.Read.All` entfernt (Token enthält nur noch `User.Read.All`, `GroupMember.Read.All`)
- [x] Ersten echten Abgleich ausführen
- [x] `composer lint` ausgeführt und alle Befunde behoben (mit PHP 8.2 aus „Local“, siehe `CLAUDE.md`)
- [x] App-Berechtigung korrigiert (`User.Read.All` als Anwendungsberechtigung mit Administratorzustimmung)
- [x] Token wird bei 403 verworfen, damit eine nachträgliche Zustimmung sofort wirkt
- [x] Eigenes Git-Repository (Branch `main`)
- [x] Remote auf GitHub (`hbaes/hbaes_entrasync`)

### Bekannte Einschränkungen


- [ ] Erinnerungsmail nach Ablauf des Secrets: Läuft der Versand über Graph Mail mit denselben Zugangsdaten, scheitert er.
      Abhilfe ist dessen SMTP-Ausweichweg, ohne ihn sind die Mails vor dem Ablauf die wichtigen
- [ ] Nach der Deinstallation sind übrige deaktivierte Benutzer gesperrt. Entsperren ohne Neuinstallation geht mit
      `werkzeuge/entsperren.php` (ab 1.22.0), die Deinstallation legt eine Kopie unter
      `uploads/hbaes-entrasync-entsperren/` ab (den Ordner danach löschen)
- [ ] Drosselung: Hintergrundläufe (Cron, CLI, Nachlauf und der Button, ab 3.3.0 per WP-Cron) warten bis 60 s je
      Vorgang, der Tab *Entra ID* bis 10 s. Anmeldung und SSO warten nicht. Ist WP-Cron abgeschaltet
      (`DISABLE_WP_CRON`), startet der Button-Lauf erst mit dem nächsten System-Cron
- [ ] Profilliste: Suche, Auswahl und Seiten laden im Hintergrund die ganze Seite (kein eigener Endpunkt). Der schlanke
      Index (ab 3.2.0) wird je Aufruf neu gebildet (zwei Abfragen je 1000 Benutzer, Suche und Sortierung in PHP),
      Benutzerobjekte gibt es nur für die angezeigte Seite. Kein Cache, weil ohne persistenten Object Cache keine
      verlässliche Invalidierung möglich ist
- [ ] Front-Channel-Logout ruft Microsoft nur über HTTPS auf, lokal (`http://localhost`) ist er nicht testbar. Er beendet
      nur Sitzungen, die per SSO mit `sid` entstanden sind, Passwort-Sitzungen bleiben
