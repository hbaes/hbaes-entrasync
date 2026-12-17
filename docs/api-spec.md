# Schnittstellen (API-Spezifikation)

Alle Schnittstellen des Plugins „Sync for Microsoft Entra ID“ nach außen und zu Microsoft Graph.
Stand: Version 2.0.0. Das Datenbankschema steht in [architecture.md](architecture.md).

## Inhalt

1. [Überblick](#überblick)
2. [Seite im Backend](#seite-im-backend)
3. [Aktionen über admin-post.php](#aktionen-über-admin-postphp)
4. [WP-CLI](#wp-cli)
5. [Blöcke](#blöcke)
6. [WordPress-Hooks](#wordpress-hooks)
7. [Optionen](#optionen)
8. [Konstanten](#konstanten)
9. [Ergebnis eines Abgleichs](#ergebnis-eines-abgleichs)
10. [PHP-Dienste](#php-dienste)
11. [Microsoft Graph](#microsoft-graph)
12. [Fehlermeldungen](#fehlermeldungen)

## Überblick

Das Plugin hat **keine AJAX-Endpunkte und keine Shortcodes** und zwei REST-Routen für den Editor (Vorschau des
Profilblocks, Filterwerte der Profilliste, beide nur mit `edit_posts`). Öffentlich erreichbar sind nur der SSO-Rückruf und der Front-Channel-Logout auf `wp-login.php`.
Für das Frontend gibt es den dynamischen Block *Entra-Profil*.

| Art | Einstieg | Antwort |
|---|---|---|
| Seite | `wp-admin/options-general.php?page=hbaes-entrasync` (GET) | HTML |
| Einstellungen speichern | `wp-admin/options.php` (POST, Settings API, Gruppe `hbaes_entrasync`) | Redirect zurück |
| Abgleich starten | `wp-admin/admin-post.php` (POST, `action=hbaes_entrasync_ausfuehren`) | Redirect (302) zurück auf die Seite |
| Kommandozeile | `studio wp entrasync …` | Text/Tabelle |
| Zeitgesteuert | WP-Cron-Hook `hbaes_entrasync_cron` | – |
| Benutzerprofil | `wp-admin/profile.php` bzw. `user-edit.php`: Abschnitt „Microsoft Entra ID“ (nur lesend) | HTML |
| Anmeldung mit Microsoft | `wp-login.php?action=entrasync_sso` (GET): ohne `code` Start, mit `code`/`error` + `state` Rückruf | Redirect zu Microsoft bzw. ins Backend / zurück auf `wp-login.php?entrasync_fehler=<code>` |
| Avatar | `get_avatar()` / `get_avatar_url()` über `pre_get_avatar_data` | URL unter `uploads/hbaes-entrasync/fotos/` |
| Abmeldung | `wp-login.php?action=logout` (Filter `logout_redirect`, nur bei `sso_aktiv` und `sso_abmelden`) | Redirect zum Logout von Microsoft, zurück auf `wp-login.php?loggedout=true` |
| Front-Channel-Logout | `wp-login.php?action=entrasync_abmelden&sid=…&iss=…` (GET, Aufruf durch Microsoft im iframe) | leere Seite (200) |
| REST | `GET /wp-json/hbaes-entrasync/v1/profil?benutzer=<id>&beitrag=<id>` (`edit_posts`) | JSON `{ gefunden, felder, foto }` |
| REST | `GET /wp-json/hbaes-entrasync/v1/filterwerte` (`edit_posts`) | JSON `{ abteilungen, orte, positionen, rollen, gruppen }` |
| Detailseite | Seite mit Block *Entra-Profil* (`ausAdresse`) und `?profil=<Benutzer-ID>` | HTML |
| E-Mail-Versand | `wp_mail()` über `pre_wp_mail` (nur bei `mail_aktiv`) | `true` bzw. `false` + `wp_mail_failed`, Eintrag im Mail-Protokoll |
| Testmail | `wp-admin/admin-post.php` (POST, `action=hbaes_entrasync_testmail`) | Redirect (302) auf den Tab `mail` |
| Nicht zugestellte Mail ansehen | `wp-admin/admin-post.php?action=hbaes_entrasync_mail_ansehen&id=<id>&_wpnonce=…` (GET, im iframe des Popups) | HTML-Dokument (CSP, Inhalt im sandbox-iframe) |
| Erneut senden / Verwerfen | `wp-admin/admin-post.php` (POST, `action=hbaes_entrasync_mail_erneut` bzw. `…_mail_verwerfen`, `id`) | Redirect (302) auf den Tab `nichtzugestellt` |
| Ablauf des Secrets prüfen | `wp-admin/admin-post.php?action=hbaes_entrasync_secret_pruefen&_wpnonce=…` (GET) | Redirect (302) auf den Tab `konfiguration` |
| Block | `hbaes-entrasync/profil` mit Unterblöcken `hbaes-entrasync/profilfeld`, `hbaes-entrasync/profilliste`, `hbaes-entrasync/anmeldung` (serverseitig gerendert, Kategorie „Sync for Microsoft Entra ID“) | HTML |
| Erweiterung | Action `hbaes_entrasync_abgeschlossen`, Filter `hbaes_entrasync_verknuepfte_benutzer` | – |

Alle Backend-Zugriffe erfordern die Capability `manage_options` (die REST-Route `edit_posts`).

## Seite im Backend

**Einstellungen → Sync for Microsoft Entra ID** (`options-general.php?page=hbaes-entrasync&tab=<tab>`). Über den Tabs steht eine
Statusübersicht (`Einstellungsseite::status_kacheln()`: Verbindung, Client-Secret, letzter Abgleich, E-Mail, nicht
zugestellte Mails mit Stufe `ok`, `warnung`, `fehler` oder `neutral`, je ein Link zum Tab, liest nur gespeicherte Stände).
Die Formulare stehen in Karten (`.hbaes-entrasync-karte`), Stylesheet `assets/admin.css`. Acht Tabs:

| Tab | Inhalt |
|---|---|
| `konfiguration` | „Entra ID“: Mandanten-ID, Client-ID, Client-Secret mit Ablauf (Entra ID bzw. Datum von Hand, weitere Secrets der App, „Jetzt prüfen“), Erinnerung per E-Mail. Standard-Tab, solange die Zugangsdaten unvollständig sind |
| `sso` | SSO, Abmeldung in beide Richtungen mit Redirect-URI, Redirect-URI nach Abmeldung und Front-Channel-Logout-URL, Anmeldeseite (Logo, Hintergrundfarbe, Hintergrundbild aus der Mediathek, Akzentfarbe mit Farbauswahl) |
| `synchronisierung` | Buttons „Jetzt synchronisieren“ und „Probelauf“ (deaktiviert bei unvollständigen Zugangsdaten), Gruppen-ID, Benutzer-White-/Blacklist, Standardrolle, Intervall, Optionen, Löschfrist, Rollenzuordnung (Tabelle), Gruppen als Rollen mit Gruppen-White-/Blacklist |
| `mail` | Versand über Graph an/aus, Absenderpostfach, Gesendete Elemente, Immer CC, Immer BCC, Wiederholung und Ausweichweg (Wiederholung, Anzahl, Abstand, SMTP-Server, Port, Verschlüsselung, Anmeldung, Passwort, Absender), Zusammenfassung per E-Mail (Intervall, Uhrzeit, nur bei Problemen, Empfänger, nächster Termin), Button „Testmail senden“ (deaktiviert, solange `Mailversand::aktiv()` falsch ist), Button „SMTP-Testmail senden“ (deaktiviert, solange `SmtpVersand::aktiv()` falsch ist) |
| `protokoll` | Die letzten 50 Protokolleinträge und der nächste Aufräumtermin |
| `mailprotokoll` | Die letzten 50 Mails: Zeitpunkt, Status (Testmail und erneut gesendete markiert, Link zu gespeicherten), Empfänger, Betreff, Anhänge mit Größe, Verfahren, Dauer, Meldung |
| `nichtzugestellt` | „Nicht zugestellt (n)“: gespeicherte, nicht zugestellte Mails (Zeitpunkt, Empfänger, Betreff, Anhänge, Fehler) mit *Ansehen* (Popup), *Erneut senden* (Graph, sonst SMTP, deaktiviert, wenn keins von beiden eingerichtet ist) und *Verwerfen* (mit Rückfrage) |
| `ueber` | „Über Sync for Microsoft Entra ID“: Beschreibung, Version, Autor, Quellcode, Voraussetzungen, Lizenz (aus dem Plugin-Kopf) und Funktionen (`Admin\Ueber`) |

Jeder Tab ist ein eigenes Formular für dieselbe Option. Das versteckte Feld `_tab` sorgt dafür, dass
`Einstellungen::bereinigen()` nur die Felder dieses Tabs übernimmt (`Einstellungen::TABS`), alle anderen bleiben
gespeichert. Nach dem Button-Lauf geht es zurück auf den Tab `synchronisierung` mit einem einmaligen Hinweis zum
Ergebnis (Transient `hbaes_entrasync_ergebnis_<user_id>`).

Das Secret-Feld wird nie vorbelegt. Kommt das Secret aus der Konstante, wird statt des Felds ein Hinweis angezeigt.

**Rollenzuordnung:** Je Zeile ein Textfeld `rollenzuordnung[<i>][gruppe]` (Objekt-ID, Vorschläge per `<datalist>`) und
eine Auswahl `rollenzuordnung[<i>][rolle]` (alle Rollen außer `administrator` und `entra_…`). Neue Zeilen kommen aus
einem `<template>` (kleines Inline-Skript). Die Gruppenliste stammt aus `GET /groups` und wird eine Stunde im Transient
`hbaes_entrasync_gruppenliste` gehalten (bei Fehlern 5 Minuten leer). Ohne Graph werden die Gruppen aus den vorhandenen
Entra-Rollen abgeleitet.

**Benutzerprofil:** Bei verknüpften Benutzern zeigt das Profil (eigenes und fremdes) einen schreibgeschützten Abschnitt
„Microsoft Entra ID“ mit Position, Abteilung, Telefon, Mobiltelefon, Adresse und Manager. Der Manager ist auf sein Profil
verlinkt, wenn er ein WordPress-Konto hat und der Betrachter es bearbeiten darf (`edit_user`). Ist eine Rollenzuordnung
eingetragen, nennt die Zeile „Verwaltete Rollen“ die Rollen, die der Abgleich bei diesem Benutzer setzt, und die Zahl
seiner Entra-Rollen (Änderungen von Hand werden beim nächsten Abgleich überschrieben).

**Benutzerliste:** Spalte *Entra ID* (`manage_users_columns`, Schlüssel `hbaes_entrasync`): „verknüpft“ bzw.
„deaktiviert“, dazu „Rollen per Zuordnung: …“.

## Aktionen über admin-post.php

### `hbaes_entrasync_ausfuehren`

| Parameter | Pflicht | Bedeutung |
|---|---|---|
| `action` | ja | `hbaes_entrasync_ausfuehren` |
| `_wpnonce` | ja | Nonce zur Aktion `hbaes_entrasync_ausfuehren` |
| `probelauf` | nein | `1` = Probelauf |
| `nur_gruppen` | nein | `1` = nur Gruppenabgleich (Buttons „Nur Gruppen abgleichen“ / „Probelauf (nur Gruppen)“) |

Ablauf: Rechteprüfung (`manage_options`, sonst 403), `check_admin_referer()`, dann
`Synchronisierung::ausfuehren( 'admin', $probelauf )` bzw. `gruppen_ausfuehren( 'admin', $probelauf )`. Das Ergebnis wird 60 s im Transient gehalten, danach folgt der
Redirect auf die Einstellungsseite.

### `hbaes_entrasync_secret_pruefen`

GET mit `_wpnonce` (Link „Jetzt prüfen“ auf dem Tab *Entra ID*). Rechteprüfung (`manage_options`, sonst 403),
`check_admin_referer()`, dann `SecretAblauf::aktualisieren()` und Redirect auf den Tab `konfiguration`.

### `hbaes_entrasync_mail_ansehen`, `hbaes_entrasync_mail_erneut`, `hbaes_entrasync_mail_verwerfen`

| Parameter | Pflicht | Bedeutung |
|---|---|---|
| `action` | ja | Aktion (ansehen per GET, die anderen per POST) |
| `_wpnonce` | ja | Nonce zur jeweiligen Aktion |
| `id` | ja | ID im Mail-Protokoll |

Rechteprüfung (`manage_options`, sonst 403), `check_admin_referer()`. *Ansehen* gibt ein eigenständiges HTML-Dokument aus
(`NichtZugestellt::html()`, Header `Content-Security-Policy` ohne Skripte und externe Quellen, `X-Frame-Options:
SAMEORIGIN`). *Erneut senden* ruft `Mailversand::erneut_senden()`, *Verwerfen* `Mailversand::verwerfen()`, danach
Redirect auf den Tab `nichtzugestellt` mit einem Hinweis (Transient `hbaes_entrasync_ablage_<user_id>`, 60 s).

### `hbaes_entrasync_testmail`, `hbaes_entrasync_smtp_testmail`

| Parameter | Pflicht | Bedeutung |
|---|---|---|
| `action` | ja | `hbaes_entrasync_testmail` bzw. `hbaes_entrasync_smtp_testmail` |
| `_wpnonce` | ja | Nonce zur jeweiligen Aktion |
| `empfaenger` | ja | E-Mail-Adresse (`sanitize_email()`) |

Ablauf: Rechteprüfung (`manage_options`, sonst 403), `check_admin_referer()`, dann `Mailversand::testmail()` bzw.
`Mailversand::smtp_testmail()`. Das
Ergebnis wird 60 s im Transient `hbaes_entrasync_testmail_<user_id>` gehalten, danach folgt der Redirect auf den Tab
`mail`.

## WP-CLI

Befehl `entrasync`, registriert nur bei `WP_CLI`. In Studio immer mit `studio wp` aufrufen.

### `studio wp entrasync ausfuehren [--probelauf]`

Alias: `run`. Führt den vollständigen Abgleich mit dem Auslöser `cli` aus. Ausgabe: je Zähler eine Zeile, Fehler als
`Warning:`. Der Exit-Code ist 1 bei Status `fehler` oder `uebersprungen`, sonst 0 (auch bei `teilweise`).

```
angelegt:     2
aktualisiert: 0
deaktiviert:  0
reaktiviert:  0
geloescht:    0
unveraendert: 14
Success: Synchronisierung: erfolg
```

### `studio wp entrasync gruppen [--probelauf]`

Nur Gruppenabgleich mit dem Auslöser `cli`: Entra-Rollen, Zuweisungen und Rollenzuordnung der vorhandenen,
verknüpften Benutzer. Ausgabe: Hinweise, Fehler als `Warning:`. Exit-Code 1 bei `fehler` (z. B. `gruppen_als_rollen`
aus und Rollenzuordnung leer) oder `uebersprungen`.

### `studio wp entrasync status`

Zeigt, ob die Zugangsdaten vollständig sind, die Herkunft und den Ablauf des Secrets (`wp-config.php` oder Option), Gruppe,
Standardrolle, Listen, Rollenzuordnung, Löschen samt Löschfrist, Intervall, den nächsten Cron-Lauf und einen geplanten
Nachlauf (Ortszeit, auch Einzel-Nachläufe), SSO samt Abmeldung, den letzten Protokolleintrag (UTC) und den Stand des E-Mail-Versands.

### `studio wp entrasync testmail <an> [--smtp]`

Sendet eine Testmail über `wp_mail()` und Graph (`Mailversand::testmail()`), mit `--smtp` direkt über den
SMTP-Ausweichweg ohne Graph (`Mailversand::smtp_testmail()`). Exit-Code 1, wenn der Versand aus ist, die Adresse ungültig
ist oder Graph bzw. der SMTP-Server den Versand ablehnt (mit der Fehlermeldung).

### `studio wp entrasync bericht [--zeitraum=<taeglich|woechentlich>] [--senden]`

Zeigt die Zusammenfassung für die letzten 24 Stunden bzw. 7 Tage bis jetzt (Standard: eingestelltes Intervall, sonst
täglich) und ob sie gesendet würde. Mit `--senden` geht sie an die Empfänger, auch ohne Ereignisse. Exit-Code 1, wenn
es keine Empfänger gibt oder der Versand scheitert.

### `studio wp entrasync mailprotokoll [--anzahl=<n>] [--format=<format>]`

Gibt die letzten Einträge des Mail-Protokolls aus (Standard: 20, `table`). Formate: `table`, `csv`, `json`. Spalten:
`id`, `zeitpunkt`, `ausloeser`, `status`, `verfahren`, `absender`, `empfaenger`, `betreff`, `anhaenge`, `groesse`,
`dauer_ms`, `meldung`.

### `studio wp entrasync gesperrte [<login>...] [--alle] [--format=<format>]`

Benutzer, die bei einer früheren Deinstallation gesperrt wurden und noch nicht wieder verknüpft sind
(`Synchronisierung::gesperrte()`). Ohne Argumente eine Liste (`login`, `email`, `objekt_id`, `seit`; Formate `table`,
`csv`, `json`). Mit Logins bzw. `--alle` werden sie wiederhergestellt (`wiederherstellen()`): verknüpft, ursprüngliche
E-Mail-Adresse, weiterhin deaktiviert. Der nächste Abgleich reaktiviert sie, wenn sie in Entra ID aktiv sind. Exit-Code 1,
wenn ein Benutzer nicht wiederhergestellt werden konnte (z. B. Objekt-ID schon an einem anderen Konto).

### `studio wp eval-file entsperren.php [<login>...] [alle] [mail] [probelauf]`

Eigenständiges Skript `werkzeuge/entsperren.php` für die Zeit **nach** der Deinstallation (vorher kopieren, die
Deinstallation löscht den Plugin-Ordner). Läuft nur über WP-CLI und bricht ab, solange Sync for Microsoft Entra ID aktiv ist. Ohne
Argumente: Liste der gesperrten Benutzer (`login`, `email`, `rollen`, `seit`). Mit Logins bzw. `alle`: E-Mail-Adresse
und Rollen zurück, Spur löschen. `mail` sendet die Mail „Passwort zurücksetzen“ (`retrieve_password()`), `probelauf`
ändert nichts. Exit-Code 1, wenn ein Benutzer nicht entsperrt werden konnte (unbekannt, ursprüngliche Adresse vergeben
oder ungültig). Funktionen: `hbaes_entrasync_entsperren_gesperrte()`, `…_rollen()`, `…_benutzer()`, `…_ausfuehren()`.

### `studio wp entrasync protokoll [--anzahl=<n>] [--format=<format>]`

Gibt die letzten Protokolleinträge aus (Standard: 20, `table`). Formate: `table`, `csv`, `json`. Spalten: `id`,
`zeitpunkt`, `ausloeser`, `status`, `angelegt`, `aktualisiert`, `deaktiviert`, `reaktiviert`, `geloescht`,
`unveraendert`, `probelauf`, `meldung`.

## Blöcke

Dynamische Blöcke ohne Build-Schritt (`blocks/`, registriert über `block.json` bei `init` durch `Profilblock`, `Profilliste` und `Anmeldeblock`), alle in der Blockkategorie `hbaes-entrasync` („Sync for Microsoft Entra ID“, `Plugin::BLOCKKATEGORIE`, Filter `block_categories_all`). Der
Editor zeigt Platzhalter, die Ausgabe entsteht serverseitig in `render.php`. Gespeichert wird nur das Block-Markup mit
den Attributen, nie Profildaten.

| Block | Attribute | Kontext | Ausgabe |
|---|---|---|---|
| `hbaes-entrasync/profil` („Entra-Profil“) | `benutzerId` (int, 0 = Autor des Beitrags), `ausAdresse` (bool, Benutzer aus `?profil=<ID>`), `sichtbarkeit` (`alle`, `angemeldet`) | stellt `hbaes-entrasync/benutzerId` und `…/ausAdresse` bereit, nutzt `postId` | `<div class="wp-block-hbaes-entrasync-profil">` mit den Unterblöcken. Nichts, wenn es keinen Benutzer gibt, er deaktiviert ist oder alle Unterblöcke leer sind |
| `hbaes-entrasync/profilfeld` („Entra-Profilfeld“, nur innerhalb von `profil`) | `feld` (`name`, `foto`, `position`, `abteilung`, `telefon`, `mobiltelefon`, `email`, `adresse`, `manager`), `beschriftung` (bool), `groesse` (Foto 16–512 px, Standard 96), `verlinken` (Telefon als `tel:`-, E-Mail als `mailto:`-Link, Standard an), `alsListe` (mehrere Abteilungen als `<ul class="hbaes-entrasync-abteilungen">`, Standard aus) | nutzt `hbaes-entrasync/benutzerId`, `…/ausAdresse`, `postId` | `<div class="… hbaes-entrasync-feld-<feld>">`, optional mit `<span class="hbaes-entrasync-beschriftung">`. Nichts bei leerem Wert |

| `hbaes-entrasync/profilliste` („Entra-Profilliste“) | `darstellung` (`tabelle`, `karten`), `spalten` (Felder wie oben), `abteilungen`, `orte` (string[]), `rolle`, `gruppe` (Rollen-Slug bzw. `entra_…`), `sortierung` (`nachname`, `name`, `abteilung`, `position`, `ort`), `anzahl` (0 = alle), `proSeite` (Einträge je Seite, 0 = keine Seiten und höchstens 1000 Einträge, höchstens 100), `suche` (bool), `auswahl` (`abteilung`, `ort`, `position`), `detailseite` (Seiten-ID), `detailText`, `sichtbarkeit`, `fotoGroesse` (16–256, Standard 48), `verlinken`, `abteilungAlsListe` (wie `alsListe`) | – | `<div class="wp-block-hbaes-entrasync-profilliste hbaes-entrasync-profilliste-<darstellung>" data-liste="<n>" data-praefix="liste<n>_">` mit Formular `.hbaes-entrasync-profilliste-filter` (GET), Anzahl `.hbaes-entrasync-profilliste-anzahl` (`role="status"`), Ergebnis `.hbaes-entrasync-profilliste-ergebnis` mit `<table>` bzw. `<ul>` und Einträgen `.hbaes-entrasync-profilliste-eintrag` bzw. Hinweis „Keine Einträge gefunden.“ und Seitenlinks `.hbaes-entrasync-profilliste-seiten` |
| `hbaes-entrasync/anmeldung` („Entra-Anmeldung“) | `passwort` (`aufklappbar`, `immer`, `nie`; ohne SSO immer `immer`), `merken` (bool, „Angemeldet bleiben“, Standard an), `ziel` (Adresse auf der eigenen Site nach `wp_validate_redirect()`, leer = aktuelle Seite), `angemeldet` (`abmelden`, `nichts`) | – | Besucher: `<div class="wp-block-hbaes-entrasync-anmeldung">` mit `a.hbaes-entrasync-sso-button` (SSO-Start mit `redirect_to`, nur bei aktivem SSO), Trenner `.hbaes-entrasync-sso-trenner` und `wp_login_form()` (IDs je Block nummeriert, `hbaes-entrasync-anmeldung-<n>`) samt „Passwort vergessen?“ und den versteckten Feldern `hbaes_entrasync_block` (Nummer) und `hbaes_entrasync_zurueck` (Seite), bei `aufklappbar` in `<details class="hbaes-entrasync-anmeldung-passwort">`. Nach einem Fehlversuch `div.hbaes-entrasync-anmeldung-fehler` (`role="alert"`, `id="hbaes-entrasync-fehler-<n>"`) mit festem Text, Passwortanmeldung aufgeklappt. Angemeldet: „Angemeldet als …“ mit `wp_logout_url()` bzw. nichts. Vorschau im Editor (REST, `context=edit`): Ansicht für Besucher |

**Benutzer aus der Adresse:** Mit `ausAdresse` zeigt der Profilblock den Benutzer aus `?profil=<ID>` (Parameter
`Profilblock::PARAMETER`). Ist er unbekannt, nicht verknüpft oder deaktiviert, gibt der Block nichts aus. Ohne Parameter
gilt `benutzerId` bzw. der Autor. Die Liste verlinkt Name und Button „Details“ auf `get_permalink( detailseite )` mit
diesem Parameter (nur bei veröffentlichter Seite).

**Felder:** `email` ist die Adresse des WordPress-Kontos (`user_email`, beim Abgleich aus Entra ID übernommen), mit
`antispambot()` kodiert, ungültige Adressen und `…@entrasync.invalid` erscheinen nie. `abteilung` kann mehrere,
kommagetrennte Werte haben (`Profilfelder::MEHRFACH`), ausgegeben getrimmt und ohne Duplikate mit „, “ verbunden bzw.
mit `alsListe` (Profilliste: `abteilungAlsListe`) ab zwei Abteilungen als Aufzählung.

**Profilliste:** Feste Filter laufen in der Abfrage (`WP_User_Query`: verknüpft, nicht deaktiviert, Ort `IN`, Rolle
und Gruppe müssen beide passen), die Abteilungen danach in PHP: Es reicht, wenn eine Abteilung des Benutzers (oder seine
ganze Angabe, wie vor 1.9.0 gespeichert) im Filter steht. Auswahllisten und Editor-Vorschläge zeigen jede Abteilung
einzeln. Suche, Auswahl und Seite der Besucher kommen als GET-Parameter je Block, `<n>` ist die
Nummer des Blocks in der Reihenfolge der Ausgabe:

| Parameter | Bedeutung |
|---|---|
| `liste<n>_suche` | Suchtext (höchstens 100 Zeichen). Alle Wörter müssen in Name, Position, Abteilung oder Ort vorkommen, Groß-/Kleinschreibung und Akzente egal. Nur mit `suche` |
| `liste<n>_abteilung`, `liste<n>_ort`, `liste<n>_position` | Wert einer Auswahlliste, nur wenn das Feld in `auswahl` steht und der Wert vorkommt |
| `liste<n>_seite` | Seite (ab 1, zu große Werte = letzte Seite), nur mit `proSeite` |

Die Werte der Auswahllisten stammen aus allen Einträgen der festen Filter. Das Formular behält andere Parameter der
Adresse (z. B. `page_id`, andere Listen) als versteckte Felder, eine neue Suche beginnt auf Seite 1. Ohne JavaScript ist
es ein normales GET-Formular mit Seitenlinks. `view.js` lädt dieselbe Adresse mit `fetch()` (Suche nach 300 ms,
Auswahl und Seitenlinks sofort), ersetzt `.hbaes-entrasync-profilliste-ergebnis` und die Anzahl und schreibt die Adresse
mit `history.replaceState()`. Scheitert das Laden, wird die Adresse normal aufgerufen. Gespeichert werden nur Attribute.

**Vorschau im Editor:** `GET /wp-json/hbaes-entrasync/v1/profil` mit `benutzer` (ID) oder `beitrag` (ID, dann dessen
Autor, nur wenn der Betrachter den Beitrag bearbeiten darf). Berechtigung `edit_posts`. Antwort
`{ "gefunden": bool, "felder": { name, position, …, manager: HTML wie im Frontend }, "foto": Avatar-URL }`.
Deaktivierte Benutzer: `gefunden` = `false`. Das Skript nutzt `wp-api-fetch` und hält die Antworten je Benutzer im
Speicher.

Jedes Feld ist als Variation eingetragen und erscheint im Inserter einzeln. Unterstützt werden Farben, Abstände,
Ausrichtung und Typografie (Unterblock) aus den Block-Supports. Die Übersetzung des Editor-Skripts liegt als
`languages/hbaes-entrasync-<locale>-<md5>.json` vor.

## WordPress-Hooks

### Vom Plugin ausgelöst

| Hook | Art | Parameter | Wann |
|---|---|---|---|
| `hbaes_entrasync_abgeschlossen` | Action | `array $ergebnis`, `string $ausloeser` | Nach jedem vollständigen Abgleich (auch bei `fehler`, nicht bei `uebersprungen`) |
| `hbaes_entrasync_verwaltete_rollen` | Filter | `array<string,string> $rollen` (Slug → Name) | Vor dem Gruppenabgleich. Nur die zurückgegebenen Entra-Rollen werden umbenannt, entzogen oder gelöscht |
| `hbaes_entrasync_hat_inhalte` | Filter | `bool $inhalte`, `int $benutzer_id` | Vor dem Löschen eines deaktivierten Benutzers (`deaktivierte_loeschen`). `true` = hat Inhalte, wird nicht gelöscht |
| `hbaes_entrasync_loeschfrist` | Filter | `int $sekunden` (aus `loeschfrist_tage`, Standard 30 Tage) | Vor dem Löschen deaktivierter Benutzer. Mindestdauer seit der Deaktivierung |
| `hbaes_entrasync_drosselung_wartezeit` | Filter | `int $sekunden`, `int $code`, `int $versuch`, `string $url` | Vor jeder Wiederholung nach 429/503/504. Wartezeit (1–30 s), 0 = sofort wiederholen (Tests) |
| `hbaes_entrasync_drosselung_budget` | Filter | `int $sekunden` (Standard 60, Einzelabgleich 10) | Höchste Wartezeit je Vorgang (Abgleich, Einzelabgleich, Mail). Darüber Abbruch statt Warten |
| `hbaes_entrasync_nachlauf` | Cron-Action (einmalig) | – | Nach einem durch Drosselung abgebrochenen Abgleich (Auslöser `cron`, `admin`, `cli`, `nachlauf`). Abgleich mit Auslöser `nachlauf` |
| `hbaes_entrasync_nachlauf_gruppen` | Cron-Action (einmalig) | – | Wie oben nach einem abgebrochenen reinen Gruppenabgleich. Gruppenabgleich mit Auslöser `nachlauf` |
| `hbaes_entrasync_nachlauf_benutzer` | Cron-Action (einmalig) | `int $benutzer_id` | Nach einem durch Drosselung abgebrochenen Einzelabgleich (Auslöser `login`, `nachlauf`). Einzelabgleich mit Auslöser `nachlauf` |
| `hbaes_entrasync_rollenschutz` | Filter | `bool $schuetzen`, `WP_User $benutzer`, `string $rolle` | Bevor eine Änderung an einer gesperrten Rolle zurückgedreht wird. `false` = Änderung zulassen |
| `hbaes_entrasync_profilliste_abfrage` | Filter | `array $abfrage` (`WP_User_Query`-Argumente), `array $attribute` | Vor der Abfrage der Profilliste |
| `hbaes_entrasync_foto_intervall` | Filter | `int $sekunden` | Vor jeder Foto-Prüfung. Mindestabstand zwischen zwei Prüfungen (0 = immer) |
| `hbaes_entrasync_secret_warntage` | Filter | `int $tage` (Standard 30) | Ab wie vielen Tagen vor Ablauf des Client-Secrets im Backend gewarnt wird |
| `hbaes_entrasync_verknuepfte_benutzer` | Filter | `array<int,string> $zuordnung` (Benutzer-ID → Objekt-ID) | Vor „fehlende deaktivieren“. Nur die zurückgegebenen Benutzer werden geprüft |
| `hbaes_entrasync_cron` | Cron-Action | – | Je nach Intervall. Führt den Abgleich mit Auslöser `cron` aus |
| `hbaes_entrasync_mail_wiederholen` | Cron-Action (einmalig) | – | Zum nächsten fälligen Versuch. Sendet fällige nicht zugestellte Mails erneut (`Mailversand::wiederholen()`), danach ggf. SMTP |
| `hbaes_entrasync_smtp_versand` | Filter | `true\|string\|null $ergebnis`, `PHPMailer $mailer` | Vor dem SMTP-Verbindungsaufbau. `null` = normal senden, `true` = erledigt, Text = Fehler (Tests, eigene Transporte) |
| `hbaes_entrasync_bericht` | Cron-Action | – | Täglich bzw. wöchentlich (montags) zur Stunde `bericht_stunde` (Zeitzone der Site), neu geplant beim Speichern der Einstellungen. Sendet die Zusammenfassung des abgelaufenen Zeitraums (`Bericht::cron()`) |
| `hbaes_entrasync_protokoll_aufraeumen` | Cron-Action | – | Täglich. Löscht Protokolleinträge, die älter als 3 Monate sind, fragt den Ablauf des Secrets ab und sendet ggf. die Erinnerungsmail |

### Vom Plugin genutzt

| Hook | Priorität | Zweck |
|---|---|---|
| `plugins_loaded` | 10 | Schema-Version prüfen |
| `authenticate` | 100 | Deaktivierte Benutzer abweisen (`WP_Error` mit Code `hbaes_entrasync_deaktiviert`) |
| `wp_authenticate_application_password_errors` | 10 | Dasselbe für Anwendungspasswörter (REST, XML-RPC), die `authenticate` umgehen |
| `init` | 10 | Blöcke registrieren, Übersetzung des Editor-Skripts setzen |
| `pre_get_avatar_data` | 10 | Profilfoto als Avatar, wenn `profilfoto_uebernehmen` aktiv ist |
| `delete_user` | 10 | Profilfoto des gelöschten Benutzers entfernen |
| `show_user_profile`, `edit_user_profile` | 10 | Abschnitt „Microsoft Entra ID“ im Profil (nur Backend), Skript sperrt verwaltete Rollen in der Rollenauswahl |
| `update_user_metadata` | 10 | Gesperrte Rollen beim Schreiben von `<prefix>capabilities` festhalten (`Rollenschutz`, überall außer in `Rollenschutz::frei()`) |
| `wp_login` | 10 | Einzelabgleich, wenn `bei_login_aktualisieren` aktiv ist und die Zugangsdaten vollständig sind |
| `login_form`, `login_form_entrasync_sso`, `wp_login_errors`, `login_body_class` | 10 | SSO: Button, Start/Rückruf, Fehlermeldung, Passwortanmeldung zugeklappt (nur bei `sso_aktiv`) |
| `login_enqueue_scripts`, `login_headerurl`, `login_headertext` | 10 | Anmeldeseite: CSS (Button, Logo, Farben), Logo-Link und -Text (`login_logo`) |
| `admin_enqueue_scripts` | 10 | Farbauswahl (`wp-color-picker`) und Mediathek (`wp_enqueue_media()`) auf der Einstellungsseite |
| `attach_session_information` | 10 | SSO: `sid` von Microsoft in der neuen Sitzung merken |
| `logout_redirect` | 100 | Nach der Abmeldung zum Logout von Microsoft (nur bei SSO-Sitzung und `sso_abmelden`) |
| `login_form_entrasync_abmelden` | 10 | Front-Channel-Logout von Microsoft (nur bei `sso_abmelden`) |
| `rest_api_init` | 10 | REST-Routen `hbaes-entrasync/v1/profil` und `…/filterwerte` |
| `block_categories_all` | 10 | Blockkategorie „Sync for Microsoft Entra ID“ (`Plugin::blockkategorie()`) |
| `login_form_login` | 10 | Anmeldung aus dem Block *Entra-Anmeldung* (POST mit `hbaes_entrasync_block`): `wp_signon()`, bei Erfolg Ziel (`login_redirect`), sonst zurück auf die Seite mit `?entrasync_anmeldung=<code>&entrasync_block=<n>` |
| `manage_users_columns`, `manage_users_custom_column` | 10 | Spalte *Entra ID* in der Benutzerliste |
| `init` | 10 | Textdomain `hbaes-entrasync` aus `languages/` laden |
| `add_option_hbaes_entrasync_einstellungen`, `update_option_hbaes_entrasync_einstellungen` | 10 | Cron neu planen |
| `admin_menu`, `admin_init`, `admin_post_hbaes_entrasync_ausfuehren`, `admin_post_hbaes_entrasync_testmail` | 10 | Seite, Settings API, Button-Aktionen |
| `pre_wp_mail` | 10 | PHPMailer-Instanz durch `GraphMailer` ersetzen bzw. zurücksetzen (Rückgabewert unverändert) |
| `wp_mail_failed` | 10 | Fehler vor dem Versand ins Mail-Protokoll (nur wenn noch nicht protokolliert) |
| `send_email_change_email` | – | Während eines Profilabgleichs vorübergehend `false` |

## Optionen

Option `hbaes_entrasync_einstellungen` (Array, Autoload aus), bereinigt durch `Einstellungen::bereinigen()`:

| Schlüssel | Typ | Standard | Gültige Werte / Bereinigung |
|---|---|---|---|
| `mandant_id` | string | `''` | Mandanten-GUID oder Domäne (`contoso.onmicrosoft.com`). Erlaubt sind nur `A–Z a–z 0–9 . -` |
| `client_id` | string | `''` | GUID der App-Registrierung, sonst `''` |
| `client_secret` | string | `''` | Ein leeres Feld behält den gespeicherten Wert. Die Konstante hat Vorrang |
| `secret_ablauf` | string | `''` | Ablaufdatum des Secrets von Hand (`JJJJ-MM-TT`, ungültig = leer). Gilt nur, wenn Entra ID kein Datum liefert |
| `secret_erinnerung` | bool | `true` | Checkbox. Tägliche Erinnerungsmail ab 14 Tagen vor Ablauf des Secrets (`SecretAblauf::ERINNERUNG_TAGE`), ab 7 Tagen (`ADMIN_TAGE`) auch an alle Administratoren, nach Ablauf weiter täglich |
| `secret_erinnerung_an` | string[] | `[]` | Empfänger der Erinnerung (wie `mail_immer_cc` bereinigt). Leer = `admin_email` |
| `gruppe_id` | string | `''` | GUID einer Gruppe oder `''` (= alle Benutzer) |
| `standardrolle` | string | `subscriber` | Vorhandene Rolle außer `administrator`, sonst `subscriber`. Für neue Benutzer und verknüpfte Benutzer ohne Rolle außer Entra-Rollen bzw. (mit Rollenzuordnung) ohne zugeordnete Rolle |
| `rollenzuordnung` | array[] | `[]` | Zeilen `array( 'gruppe' => GUID klein, 'rolle' => Slug )`, höchstens 200. Rolle muss existieren, nicht `administrator`, nicht `entra_…`. Ungültige Zeilen werden verworfen (Hinweis), leere übersprungen, doppelte entfernt. Mehrere Rollen je Gruppe und mehrere Gruppen je Rolle sind erlaubt |
| `intervall` | string | `aus` | `aus`, `hourly`, `twicedaily`, `daily` |
| `fehlende_deaktivieren` | bool | `false` | Checkbox |
| `deaktivierte_loeschen` | bool | `false` | Checkbox. Benutzer, die seit Ablauf der Löschfrist deaktiviert sind und weder Rolle noch Beiträge noch Kommentare haben, beim vollständigen Abgleich und bei der Deinstallation löschen |
| `loeschfrist_tage` | int | `30` | 1–365, leer = 30. Mindestdauer der Deaktivierung vor dem Löschen (Filter `hbaes_entrasync_loeschfrist` kann sie ändern) |
| `bei_login_aktualisieren` | bool | `true` | Checkbox |
| `gruppen_als_rollen` | bool | `true` | Checkbox. Aus: keine Gruppenabfragen, vorhandene Entra-Rollen bleiben unverändert |
| `benutzer_anlegen` | bool | `true` | Checkbox. Aus: Entra-Benutzer ohne WP-Konto werden nicht angelegt |
| `login_zuordnen` | bool | `false` | Checkbox. Unverknüpfte WP-Konten auch über den Benutzernamen zuordnen (= UPN oder Teil vor dem @, nur eindeutig) |
| `kontenzuordnung` | string[] | `[]` | Zeilen `wp-benutzername = UPN, E-Mail oder Objekt-ID` (Ziel klein gespeichert), Vorrang vor der E-Mail |
| `benutzer_whitelist` | string[] | `[]` | Muster, verglichen mit UPN, E-Mail und Anzeigename. Leer = alle Benutzer |
| `benutzer_blacklist` | string[] | `[]` | Muster. Passende Benutzer werden ausgeschlossen, auch wenn sie in der Whitelist stehen |
| `gruppen_whitelist` | string[] | `[]` | Muster, verglichen mit Gruppenname und Objekt-ID. Leer = alle Gruppen |
| `gruppen_blacklist` | string[] | `[]` | Muster. Passende Gruppen bekommen keine Rolle, vorhandene Rollen werden entfernt |
| `foto_intervall_stunden` | int | `6` | 0–168. Profilfoto höchstens so oft bei Graph prüfen, 0 = bei jedem Lauf |
| `profilfoto_uebernehmen` | bool | `true` | Checkbox. Aus: keine Foto-Abfragen, gespeicherte Fotos werden nicht als Avatar verwendet |
| `sso_aktiv` | bool | `false` | Checkbox (Tab *SSO*). Button „Mit Microsoft anmelden“ auf `wp-login.php` |
| `sso_abmelden` | bool | `true` | Checkbox (Tab *SSO*). Abmeldung in beide Richtungen (WordPress → Microsoft, Front-Channel-Logout) |
| `login_logo` | bool | `true` | Checkbox. Logo der Website (sonst Website-Icon) statt des WordPress-Logos auf `wp-login.php`, verlinkt auf die Startseite |
| `login_hintergrund` | string | `''` | Hintergrundfarbe der Anmeldeseite (`sanitize_hex_color()`, klein, leer = WordPress) |
| `login_hintergrundbild` | int | `0` | Anhang-ID eines Bilds der Mediathek (sonst 0). Füllt die Seite (`cover`), die Hintergrundfarbe liegt darunter, Links unter dem Kasten auf heller Fläche |
| `login_akzent` | string | `''` | Akzentfarbe (Button „Anmelden“, Links, aktive Felder), Textfarbe automatisch hell oder dunkel |
| `mail_aktiv` | bool | `false` | Checkbox (Tab *E-Mail*). `wp_mail()` über Graph senden |
| `mail_absender` | string | `''` | Absenderpostfach (`sanitize_email()`, klein). Ohne gültige Adresse ist der Versand über Graph aus |
| `mail_gesendete_speichern` | bool | `true` | Checkbox. `saveToSentItems` beim Versand |
| `mail_immer_cc` | string[] | `[]` | Adressen, die jede Mail über Graph zusätzlich als Cc bekommen (auch die Testmail). Getrennt durch Komma, Semikolon, Leerzeichen oder Zeilenumbruch, klein, ohne Duplikate, höchstens 20 (`Einstellungen::MAX_IMMER_ADRESSEN`), ungültige werden verworfen (Hinweis). Schon vorhandene Empfänger werden nicht doppelt eingetragen |
| `mail_immer_bcc` | string[] | `[]` | Wie `mail_immer_cc`, als Bcc |
| `bericht_intervall` | string | `aus` | `aus`, `taeglich`, `woechentlich` (montags). Zusammenfassung per E-Mail |
| `bericht_stunde` | int | `7` | 0–23, Stunde in der Zeitzone der Site |
| `bericht_an` | string[] | `[]` | Empfänger der Zusammenfassung (wie `mail_immer_cc` bereinigt). Leer = `admin_email` |
| `bericht_nur_fehler` | bool | `false` | Checkbox. Nur senden, wenn es Probleme gab (Abgleich mit Fehler oder teilweise, gescheiterte Mail, Secret innerhalb der Warntage) |
| `mail_wiederholen` | bool | `true` | Checkbox. Nicht zugestellte Mails bei vorübergehenden Graph-Fehlern automatisch erneut senden |
| `mail_wiederholungen` | int | `3` | 1–5 (`Einstellungen::MAX_WIEDERHOLUNGEN`) |
| `mail_wiederholen_minuten` | int | `5` | 1–60, fester Abstand zwischen den Versuchen |
| `smtp_aktiv` | bool | `false` | Checkbox. SMTP als Ausweichweg |
| `smtp_host` | string | `''` | Hostname (nur `A–Z a–z 0–9 . -`, klein) |
| `smtp_port` | int | `587` | 1–65535 |
| `smtp_verschluesselung` | string | `tls` | `tls` (STARTTLS), `ssl` (SSL/TLS), `keine` |
| `smtp_benutzer` | string | `''` | Leer = ohne Anmeldung |
| `smtp_passwort` | string | `''` | Verschlüsselt (`Tresor`, `v1:…`). Leeres Feld behält, `smtp_passwort_loeschen` löscht. Die Konstante hat Vorrang |
| `smtp_absender` | string | `''` | Absenderadresse für SMTP, leer = `mail_absender` |
| `smtp_sofort` | bool | `false` | Checkbox. SMTP auch bei vorübergehenden Graph-Fehlern sofort versuchen (`wp_mail()` liefert dann `true`), scheitert SMTP, folgen die Wiederholungen |
| `smtp_alle_zertifikate` | bool | `false` | Checkbox. Zertifikat und Servernamen nicht prüfen (selbstsigniert, anderer Name). Verbindung bleibt verschlüsselt |

**Muster** (`Muster::passt()`): Ein Eintrag je Zeile, `*` oder `%` steht für beliebig viele Zeichen, Groß-/Kleinschreibung egal, sonst zählt der
ganze Wert. Im Formular sind die Listen Textfelder, gespeichert werden sie als Array
(getrimmt, ohne Leerzeilen und Duplikate, höchstens 500 Einträge zu je 200 Zeichen).

Die Zugangsdaten gelten als vollständig (`Einstellungen::vollstaendig()`), wenn `mandant_id`, `client_id` und das Secret
nicht leer sind.

Weitere Optionen und Transients: siehe [architecture.md](architecture.md#optionen-und-transients).

## Konstanten

| Konstante | Ort | Bedeutung |
|---|---|---|
| `HBAES_ENTRASYNC_CLIENT_SECRET` | `wp-config.php` | Client-Secret. Hat Vorrang vor der Option (empfohlen) |
| `HBAES_ENTRASYNC_SMTP_PASSWORT` | `wp-config.php` | Optional: Passwort für den SMTP-Ausweichweg, Vorrang vor der Option |
| `HBAES_ENTRASYNC_SCHLUESSEL` | `wp-config.php` | Optional: Schlüssel (beliebiger langer Text) für gespeicherte, nicht zugestellte Mails. Ohne ihn wird er aus den Salts abgeleitet. Wird er geändert, sind gespeicherte Inhalte nicht mehr lesbar |
| `HBAES_ENTRASYNC_VERSION` | Plugin | Plugin-Version |
| `HBAES_ENTRASYNC_FILE`, `HBAES_ENTRASYNC_DIR` | Plugin | Pfad der Hauptdatei bzw. des Plugin-Ordners |

## Ergebnis eines Abgleichs

Rückgabe von `Synchronisierung::ausfuehren()`. Dasselbe Array bekommt auch `hbaes_entrasync_abgeschlossen`:

```php
array(
	'status'       => 'erfolg',  // erfolg | teilweise | fehler | uebersprungen
	'angelegt'     => 0,
	'aktualisiert' => 0,
	'deaktiviert'  => 0,
	'reaktiviert'  => 0,
	'geloescht'    => 0,         // nur mit deaktivierte_loeschen
	'unveraendert' => 0,
	'fehler'       => array(),   // string[]: "upn: Meldung" bzw. allgemeine Meldungen
	'hinweise'     => array(),   // string[]: z. B. Zusammenfassung des Gruppenabgleichs (kein Fehler)
	'details'      => array(),   // string[]: Einzelheiten je Art, z. B. "Rollen entzogen (2): max: editor; anna: author" (ab 1.5.0)
	'gruppen'      => null,      // null oder array( 'gruppen', 'angelegt', 'umbenannt', 'geloescht', 'zugewiesen', 'entzogen' => int )
	'nur_gruppen'  => false,     // true bei gruppen_ausfuehren()
	'probelauf'    => false,
)
```

| Status | Bedeutung |
|---|---|
| `erfolg` | Ohne Fehler durchgelaufen |
| `teilweise` | Durchgelaufen, aber einzelne Benutzer mit Fehler oder leere Graph-Antwort |
| `fehler` | `GraphFehler` (Anmeldung, Verbindung, API, Drosselung). Es wurde nichts geändert |
| `uebersprungen` | Ein anderer Lauf hält die Sperre |

## PHP-Dienste

Zugriff über `\Hbaes\EntraSync\Plugin::instanz()`:

| Aufruf | Rückgabe | Beschreibung |
|---|---|---|
| `->synchronisierung->ausfuehren( string $ausloeser, bool $probelauf = false )` | `array` | Vollständiger Abgleich, siehe [Ergebnis](#ergebnis-eines-abgleichs) |
| `->synchronisierung->sso_benutzer( string $objekt_id )` | `WP_User\|WP_Error` | Konto für SSO (verknüpfen bzw. anlegen nach den Abgleichregeln). Fehler: `sso_kein_konto`, `sso_deaktiviert`, `sso_nicht_verfuegbar` |
| `->sso->start( string $ziel )` / `->sso->rueckruf( array $get, string $cookie )` | `array` / `array\|WP_Error` | SSO-Ablauf ohne Weiterleitungen und Cookies (für Tests) |
| `->sso->id_token_pruefen( string $jwt, string $nonce )` | `array\|WP_Error` | Claims prüfen |
| `Sso::redirect_uri()` | `string` | In Entra ID einzutragende Redirect-URI |
| `->secretablauf->ablauf( bool $abrufen = true )` | `?array` | Ablauf des verwendeten Secrets: `ende` (Unix-Zeit), `tage` (negativ = abgelaufen), `quelle` (`graph`, `manuell`), `name`. `null`, wenn unbekannt |
| `->secretablauf->erinnern()` / `->empfaenger( int $tage )` | `string[]` | Erinnerungsmail senden (höchstens eine je Tag, Option `hbaes_entrasync_secret_erinnert`), Empfänger zurück, leer wenn nichts zu tun war oder der Versand scheiterte / Empfänger zu einer Restlaufzeit |
| `->secretablauf->stand( bool $abrufen = true )` / `->aktualisieren()` / `->zuruecksetzen()` | `?array` / `array` / `void` | Gespeicherte Secrets (`secrets`, `fehler`, `zeit`), neu abfragen bzw. verwerfen |
| `->graph->secrets_abrufen()` | `array[]` | Secrets der eigenen App-Registrierung (`name`, `hinweis`, `start`, `ende`), nach Ablauf sortiert. Wirft `GraphFehler` |
| `Anmeldeblock::html( array $attribute )` / `::attribute( array $a )` / `::ziel( string $ziel )` / `::nummer_zuruecksetzen()` | `string` / `array` / `string` / `void` | Ausgabe des Blocks *Entra-Anmeldung*, bereinigte Attribute, Ziel nach der Anmeldung (eigene Site, sonst aktuelle Seite ohne alten Fehlercode), Nummerierung zurücksetzen (Tests) |
| `Anmeldeblock::verarbeiten( array $post )` / `::fehlercode( WP_Error $fehler )` / `::meldung( string $code )` | `string` / `string` / `string` | Anmeldung aus dem Block, Adresse für die Weiterleitung zurück (Ziel bzw. Seite mit Fehlercode) / Code `leer`, `falsch` (auch unbekannter Benutzer), `deaktiviert`, `fehler` / fester Text zum Code (leer bei unbekanntem) |
| `Sso::passwort_zuklappen( string $aktion )` | `bool` | Ob Benutzername und Passwort auf `wp-login.php` zugeklappt starten |
| `Loginseite::logo_url()` / `::hintergrundbild_url( int $bild )` / `->loginseite->css()` / `Loginseite::dunkel( string $farbe )` | `string` / `string` / `string` / `bool` | Logo (Website-Logo, sonst -Icon, sonst leer), Hintergrundbild (volle Größe, leer ohne gültiges Bild), CSS der Anmeldeseite, ob weißer Text auf der Farbe besser lesbar ist |
| `Sso::ziel( string $ziel, ?WP_User $benutzer )` | `string` | Ziel nach der SSO-Anmeldung, nie leer (Backend, Profil bzw. Startseite wie `wp-login.php`) |
| `->graph->code_einloesen( string $code, string $verifier, string $redirect_uri )` | `string` | ID-Token zu einem Autorisierungscode. Wirft `GraphFehler` |
| `->synchronisierung->gruppen_ausfuehren( string $ausloeser, bool $probelauf = false )` | `array` | Nur Gruppenabgleich, Ergebnis mit `nur_gruppen` = `true` |
| `->gruppen->benutzer_abgleichen( WP_User $benutzer, string $objekt_id, bool $probelauf, ?array $gruppen = null )` | `array` | Entra-Rollen eines Benutzers (`angelegt`, `zugewiesen`, `entzogen`, `details`). `$gruppen`: schon abgefragte Gruppen (sonst eigene Abfrage). Wirft `GraphFehler` |
| `->graph->benutzer_gruppen( string $objekt_id )` | `array` | Gruppen eines Benutzers (transitiv) |
| `->einstellungen->kontenzuordnung()` | `array` | Kontenzuordnung: Ziel (klein) → WP-Benutzername |
| `->einstellungen->rollenzuordnung()` | `array<string,string[]>` | Rollenzuordnung: Gruppen-ID (klein) → Rollen-Slugs |
| `Einstellungen::adressen_bereinigen( mixed $eingabe, string $feld = '' )` | `string[]` | Adressliste für Immer CC/BCC bereinigen, mit `$feld` Hinweis bei verworfenen Adressen |
| `Einstellungen::rollenzuordnung_bereinigen( mixed $wert )` / `::zuordenbare_rolle( string $rolle )` | `array` / `bool` | Bereinigung der Zuordnungszeilen bzw. ob eine Rolle zugeordnet werden darf |
| `->synchronisierung->benutzer_aktualisieren( WP_User $benutzer, string $ausloeser = 'login' )` | `string` | Einzelabgleich inkl. Gruppenrollen und Rollenzuordnung (`aktualisiert`, wenn sich nur Rollen ändern). Liefert `aktualisiert`, `deaktiviert`, `reaktiviert`, `unveraendert` oder `''` (nicht verknüpft bzw. Graph-Fehler) |
| `Synchronisierung::ist_deaktiviert( int $benutzer_id )` | `bool` | Ob der Benutzer durch das Plugin deaktiviert ist |
| `->synchronisierung->deaktivierte_loeschen( bool $probelauf )` | `string[]` | Seit mindestens `aktuelle_loeschfrist()` deaktivierte, verknüpfte Benutzer ohne Rolle und Inhalte löschen, Login-Namen zurück (unabhängig von der Option). Setzt fehlende Deaktivierungszeitpunkte |
| `->synchronisierung->deaktivierte_sperren()` | `string[]` | Bei der Deinstallation: deaktivierte, verknüpfte Benutzer (keine Administratoren) sperren. Zufälliges Passwort, E-Mail `gesperrte_email()`, Sitzungen und Anwendungspasswörter löschen, ohne Benachrichtigungen. Login-Namen zurück |
| `Synchronisierung::gesperrte( string $objekt_id = '' )` | `array<int,WP_User>` | Bei einer Deinstallation gesperrte, nicht wieder verknüpfte Benutzer (optional zu einer Objekt-ID) |
| `->synchronisierung->wiederherstellen( WP_User $benutzer )` | `bool` | Gesperrten Benutzer wieder verknüpfen (E-Mail zurück, deaktiviert mit gemerkten Rollen). `false`, wenn keine Spur da ist oder die Objekt-ID schon verknüpft ist |
| `->profilfelder->gesperrte_rollen( WP_User $benutzer )` | `string[]` | Gesperrte Rollen (verwaltete und Entra-Rollen, geschützt durch `Rollenschutz`), leer bei Administratoren, Deaktivierten und Unverknüpften |
| `Profilliste::html( array $attribute )` / `::benutzer( array $attribute )` | `string` / `WP_User[]` | Ausgabe bzw. Benutzer der festen Filter, sortiert und auf `anzahl` begrenzt (Attribute vorher mit `Profilliste::attribute()` bereinigen) |
| `Profilliste::eingaben( array $a, int $nummer, array $optionen )` / `::filtern( array $benutzer, array $eingaben )` | `array` / `WP_User[]` | Suche, Seite und Auswahl der Besucher aus `$_GET` bzw. Benutzer danach filtern |
| `Profilliste::parameter( int $nummer, string $name )` / `::nummer_zuruecksetzen()` | `string` / `void` | Name eines GET-Parameters (`liste<n>_<name>`) bzw. Nummerierung der Blöcke zurücksetzen (Tests) |
| `->migration->ausfuehren()` / `->migration->bei_bedarf()` | `array` / `void` | Daten aus 1.x übernehmen (Zähler je Schritt, `fertig`) bzw. nur, wenn der Merker `hbaes_entrasync_migriert` fehlt |
| `Admin\Einstellungsseite::zeitpunkt( int $zeit )` / `::zeitpunkt_utc( string $utc )` / `::zeitpunkt_kurz( int $zeit )` | `string` | Zeitpunkt im Datums- und Zeitformat der Site (aus UTC-DATETIME, Kurzform heute nur Uhrzeit) für die Oberfläche. CLI und Protokolltexte bleiben ISO/UTC |
| `Rollenschutz::frei( callable $aufruf )` | `mixed` | Rollenänderung ohne Rollenschutz ausführen (eigene Änderungen des Plugins) |
| `Profilliste::filterwerte()` | `array` | Auswahlwerte für den Editor |
| `Profilliste::detail_url( int $seite, int $benutzer_id )` | `string` | Adresse der Detailseite mit `?profil=` |
| `Profilblock::sichtbar( array $attribute )` | `bool` | Sichtbarkeit `alle` bzw. `angemeldet` |
| `Synchronisierung::gesperrte_email( int $benutzer_id )` | `string` | `deaktiviert-<ID>@entrasync.invalid` (Top-Level-Domain `.invalid` nach RFC 2606, nie zustellbar) |
| `->synchronisierung->aktuelle_loeschfrist()` | `int` | Löschfrist in Sekunden aus `loeschfrist_tage` (nach Filter) |
| `Synchronisierung::loeschfrist( int $tage = 30 )` | `int` | Löschfrist in Sekunden zu `$tage`, Filter `hbaes_entrasync_loeschfrist` |
| `Profilblock::benutzer( int $benutzer_id, array $kontext )` | `?WP_User` | Benutzer für den Block: gewählter Benutzer, sonst Autor aus `postId`, `null` bei deaktivierten |
| `Synchronisierung::hat_inhalte( int $benutzer_id )` | `bool` | Beiträge (alle Typen und Status) oder Kommentare vorhanden, Filter `hbaes_entrasync_hat_inhalte` |
| `->graph->benutzer_abrufen()` | `array[]` | Alle Benutzer bzw. Gruppenmitglieder, normalisiert. Wirft `GraphFehler` |
| `->graph->benutzer_holen( string $objekt_id )` | `?array` | Ein Benutzer, `null` bei 404. Wirft `GraphFehler` |
| `GraphClient::normalisieren( array $eintrag )` | `array` | Graph-Rohdaten ins interne Format |
| `->einstellungen->alle()` / `->wert( $schluessel )` | `array` / `mixed` | Einstellungen mit Standardwerten |
| `->einstellungen->client_secret()` / `->vollstaendig()` | `string` / `bool` | Secret (Konstante vor Option) bzw. Vollständigkeit |
| `->graph->foto_etag( string $objekt_id )` | `?string` | ETag des Profilfotos, `null` bei 404. Wirft `GraphFehler` |
| `->graph->foto_laden( string $objekt_id )` | `string` | Bilddaten (höchstens 5 MB). Wirft `GraphFehler` |
| `Profilfelder::wert( int $benutzer_id, string $feld )` | `string` | Gespeichertes Profilfeld (`position`, `abteilung`, `telefon` …, siehe [architecture.md](architecture.md#zuordnung-und-zustände-eines-benutzers)) |
| `Profilfelder::werte_liste( int $benutzer_id, string $feld )` / `::teilen( string $wert, string $feld )` | `string[]` | Werte als Liste: Felder aus `MEHRFACH` (Abteilung) an Kommas getrennt, getrimmt, ohne Duplikate, sonst der einzelne Wert |
| `Profilfelder::benutzer_zu_objekt_id( string $objekt_id )` | `?WP_User` | WordPress-Konto zu einer Objekt-ID, z. B. des Managers |
| `->profilfoto->datei( int $benutzer_id )` / `->pfad( string $relativ )` | `string` | Gespeichertes Foto (relativ zu uploads) bzw. absoluter Pfad |
| `->gruppen->abgleichen( array $verknuepft, bool $probelauf )` | `array` | Gruppenabgleich allein (`$verknuepft`: Benutzer-ID → Objekt-ID), Zähler plus `warnungen` und `details` (Art → Einträge). Wirft `GraphFehler` |
| `Synchronisierung::details_formatieren( array $details, array $reihenfolge = array() )` | `string[]` | Einzelheiten (Art → Einträge) als Protokollzeilen, höchstens `MAX_DETAILS` Einträge je Zeile |
| `Protokoll::meldung( array $ergebnis )` | `string` | Text der Spalte `meldung` (Fehler, Hinweise, Einzelheiten), höchstens `MAX_MELDUNG_BYTES` |
| `Gruppen::rollen_slug( string $objekt_id )` | `string` | Rollen-Slug `entra_…` zu einer Gruppe |
| `->gruppen->verwaltete_rollen()` | `array` | Vorhandene Entra-Rollen (Slug → Name), gefiltert |
| `->graph->gruppen_abrufen()` / `->gruppenmitglieder( string $gruppe_id )` | `array` | Alle Gruppen bzw. Objekt-IDs der (transitiven) Mitglieder |
| `->protokoll->letzte( int $anzahl = 20 )` | `object[]` | Protokolleinträge, neueste zuerst |
| `->protokoll->schreiben( string $ausloeser, array $ergebnis )` | `int` | Eintrag schreiben, gibt die ID zurück (0 bei Fehler) |
| `->bericht->daten( int $von, int $bis )` / `Bericht::mail( array $daten )` / `Bericht::hat_ereignisse( array $daten )` | `array` / `array` / `bool` | Daten eines Zeitraums (Läufe ohne `test`, `mail` und Probeläufe, Summen, Fehler, Benutzer aus den Einzelheiten, Mails ohne Auslöser `bericht`, Secret) / Betreff und Text / ob gesendet wird (Änderungen, Fehler, Mails, Secret innerhalb der Warntage) |
| `->bericht->senden( int $von, int $bis, bool $immer = false )` / `->empfaenger()` / `->planen()` | `string[]` / `string[]` / `void` | Zusammenfassung senden (Empfänger zurück, leer wenn nichts gesendet wurde) / Empfänger / Cron neu planen |
| `Bericht::naechster_termin( string $intervall, int $stunde, int $jetzt )` | `int` | Nächster Termin zur vollen Stunde (Zeitzone der Site, wöchentlich montags) |
| `->mailversand->mit_ausloeser( string $ausloeser, callable $aufruf )` | `mixed` | Aufruf (z. B. `wp_mail()`) mit eigenem Auslöser im Mail-Protokoll |
| `->mailversand->aktiv()` | `bool` | Versand über Graph an, Zugangsdaten vollständig und Absenderpostfach gültig |
| `->mailversand->testmail( string $an )` | `true\|string` | Testmail über `wp_mail()`, sonst die Fehlermeldung |
| `->mailversand->smtp_testmail( string $an )` | `true\|string` | Testmail direkt per SMTP (ohne Graph), Eintrag im Mail-Protokoll (Auslöser `test`, Verfahren `smtp`) |
| `->mailversand->nachricht( PHPMailer $mailer, string $postfach, bool $mit_anhaengen = true )` | `array` | Graph-Ressource `message` aus einer befüllten PHPMailer-Instanz. Wirft `RuntimeException` bei Anhängen über 3 MB (nur mit `$mit_anhaengen`) |
| `->graph->mail_mit_upload_senden( string $postfach, array $nachricht, array $anhaenge )` | `void` | Entwurf, Anhänge (direkt bzw. Upload-Session), senden, bei Fehler Entwurf löschen. `$anhaenge`: `name`, `typ`, `daten`, `inline`, `cid`. Wirft `GraphFehler` |
| `->mailprotokoll->schreiben( array $eintrag )` / `->letzte( int $anzahl = 50 )` | `int` / `object[]` | Mail-Protokoll schreiben bzw. lesen (neueste zuerst, ohne Inhalt, Feld `gespeichert`) |
| `->mailprotokoll->nicht_zugestellt( int $anzahl = 100 )` / `->anzahl_nicht_zugestellt()` / `->ablage( int $id )` / `->ablage_loeschen( int $id, string $zusatz = '' )` | `object[]` / `int` / `?object` / `bool` | Einträge mit gespeichertem Inhalt, ihre Zahl, ein Eintrag samt verschlüsseltem Inhalt, Inhalt löschen (Zusatz an die Meldung) |
| `->mailversand->ablage( int $id )` | `?array` | Entschlüsselter Inhalt: `nachricht` (Graph-Ressource ohne Anhänge), `anhaenge` (`name`, `typ`, `inline`, `cid`, `groesse`, `daten` Base64), `anhaenge_fehlen`, `anhaenge_namen`, `speichern`. `null`, wenn nicht vorhanden oder nicht lesbar |
| `->mailversand->erneut_senden( int $id )` / `->verwerfen( int $id )` | `true\|string` / `bool` | Gespeicherte Mail vom aktuellen Postfach erneut senden, bei Graph-Fehler oder Graph aus per SMTP (Fehlermeldung zurück) bzw. Inhalt verwerfen |
| `->mailversand->wiederholen()` / `->wiederholung_planen()` / `Mailversand::voruebergehend( Throwable $f )` | `int` / `int` / `bool` | Fällige Wiederholungen ausführen (zugestellte zurück) / Cron zum nächsten Versuch planen (Zeitpunkt, 0 = keiner) / ob ein Fehler vorübergehend ist |
| `->mailprotokoll->faellige( int $anzahl = 20 )` / `->naechste_wiederholung()` / `->ablage_aendern( int $id, array $felder, string $zusatz = '' )` | `int[]` / `int` / `bool` | Fällige IDs / frühester geplanter Versuch / Eintrag mit Inhalt ändern (status, verfahren, dauer_ms, inhalt, versuche, naechster_versuch) und Meldung ergänzen |
| `->smtp->aktiv()` / `->senden( array $daten )` / `->passwort()` / `->absender()` / `SmtpVersand::passwort_aus_konstante()` | `bool` / `true\|string` / `string` / `string` / `bool` | SMTP-Ausweichweg |
| `Bericht::hat_probleme( array $daten )` / `::hat_ereignisse( array $daten, bool $nur_fehler = false )` | `bool` | Probleme im Zeitraum / ob gesendet wird |
| `Tresor::verschluesseln( string $text )` / `::entschluesseln( string $gespeichert )` / `::verfuegbar()` / `::eigener_schluessel()` | `string` / `?string` / `bool` / `bool` | AES-256-GCM mit Schlüssel aus `HBAES_ENTRASYNC_SCHLUESSEL` bzw. den Salts. Leer bzw. `null` bei Fehlern |
| `NichtZugestellt::html( ?array $daten, ?object $zeile )` | `string` | Ansicht einer nicht zugestellten Mail als HTML-Dokument |
| `->graph->wartezeit_zuruecksetzen( int $budget = 60 )` | `void` | Wartezeit-Budget für einen neuen Vorgang zurücksetzen (Einzelabgleich: `Synchronisierung::EINZEL_WARTEZEIT`) |
| `Synchronisierung::benutzer_nachlauf_planen( int $benutzer_id, int $sekunden )` / `::benutzer_nachlaeufe()` / `->synchronisierung->benutzer_nachlauf( int $benutzer_id )` | `int` / `array<int,int>` / `void` | Einzel-Nachlauf planen (mindestens 60 s, einer je Benutzer, entfällt bei geplantem vollständigem Nachlauf, Zeitpunkt zurück) / geplante Einzel-Nachläufe (Benutzer-ID → Zeit) / Cron-Callback |
| `GraphFehler::wiederholen_nach()` | `int` | Sekunden bis zu einem neuen Versuch (nur bei Abbruch wegen Drosselung, sonst 0) |
| `Synchronisierung::nachlauf_planen( int $sekunden, bool $nur_gruppen = false )` | `int` | Nachlauf planen (mindestens 60 s, nur einer zugleich, mit `$nur_gruppen` den Gruppen-Nachlauf, ein geplanter vollständiger deckt ihn ab), Zeitpunkt zurück |
| `->graph->signaturschluessel( bool $neu = false )` | `array<string,string>` | Signaturschlüssel des Mandanten (kid → PEM), Cache 1 Tag. Wirft `GraphFehler` |
| `GraphClient::rsa_pem( string $n, string $e )` | `string` | Öffentlicher RSA-Schlüssel als PEM aus Modulus und Exponent (Binärdaten) |
| `->sso->abmelde_weiterleitung( string $ziel )` | `string` | Ziel nach der Abmeldung (Logout von Microsoft bei SSO-Sitzung) |
| `->sso->frontchannel_abmelden( string $sid, string $iss = '' )` | `int` | Sitzungen mit dieser `sid` beenden, Anzahl zurück |
| `Sso::abmelde_uri()` / `Sso::abmelde_ziel()` | `string` | Front-Channel-Logout-URL bzw. Rücksprung nach der Abmeldung (beide in Entra ID eintragen) |
| `Profilblock::vorschau( ?WP_User $benutzer )` | `array` | Daten für die Vorschau im Editor (`gefunden`, `felder`, `foto`) |
| `->einstellungen->verwaltete_rollen()` | `string[]` | Von der Rollenzuordnung verwaltete Rollen (zugeordnete und Standardrolle), leer ohne Zuordnung |
| `->profilfelder->verwaltete_rollen( WP_User $benutzer )` | `array` | `zuordnung` (Rollen per Zuordnung) und `entra` (Entra-Rollen) eines Benutzers |
| `->graph->mail_senden( string $postfach, array $nachricht, bool $speichern )` | `void` | `POST /users/{postfach}/sendMail`. Wirft `GraphFehler` |

Internes Benutzerformat (`normalisieren()`):

| Schlüssel | Quelle in Graph |
|---|---|
| `objekt_id` | `id` |
| `anzeigename` | `displayName` |
| `vorname` | `givenName` |
| `nachname` | `surname` |
| `email` | `mail`, sonst `userPrincipalName` (klein geschrieben) |
| `upn` | `userPrincipalName` (klein geschrieben) |
| `aktiv` | `accountEnabled` (Standard `true`) |
| `telefon` | `businessPhones` (alle, mit „, “ verbunden) |
| `mobiltelefon` | `mobilePhone` |
| `position` | `jobTitle` |
| `abteilung` | `department` |
| `strasse`, `plz`, `ort`, `bundesland`, `land` | `streetAddress`, `postalCode`, `city`, `state`, `country` |
| `manager_objekt_id`, `manager_name` | `manager.id`, `manager.displayName` (`$expand`) |

Alle Textfelder sind `''`, wenn sie in Entra ID leer sind.

## Microsoft Graph

**Anmeldung** (Client-Credentials-Flow):

```
POST https://login.microsoftonline.com/{mandant_id}/oauth2/v2.0/token
client_id, client_secret, scope=https://graph.microsoft.com/.default, grant_type=client_credentials
```

**Anmeldung mit Microsoft (SSO)** (Authorization-Code-Flow mit PKCE):

```
GET  https://login.microsoftonline.com/{mandant_id}/oauth2/v2.0/authorize
     client_id, response_type=code, response_mode=query, redirect_uri, scope=openid profile email,
     state, nonce, code_challenge, code_challenge_method=S256, prompt=select_account
POST https://login.microsoftonline.com/{mandant_id}/oauth2/v2.0/token
     client_id, client_secret, grant_type=authorization_code, code, code_verifier, redirect_uri, scope
```

**Abfragen** (Graph v1.0, Header `Authorization: Bearer …` und `ConsistencyLevel: eventual`, Timeout 20 s):

| Zweck | Anfrage |
|---|---|
| Alle Benutzer | `GET /v1.0/users?$select=<Felder>&$expand=manager($select=id,displayName)&$top=999` |
| Mitglieder einer Gruppe (transitiv) | `GET /v1.0/groups/{gruppe_id}/transitiveMembers/microsoft.graph.user?$select=<Felder>&$expand=…&$top=999` |
| Ein Benutzer | `GET /v1.0/users/{objekt_id}?$select=<Felder>&$expand=…` |
| Alle Gruppen | `GET /v1.0/groups?$select=id,displayName&$top=999` |
| Mitglieder einer Gruppe (Rollen) | `GET /v1.0/groups/{id}/transitiveMembers/microsoft.graph.user?$select=id&$top=999` |
| Gruppen eines Benutzers (Anmeldung) | `GET /v1.0/users/{objekt_id}/transitiveMemberOf/microsoft.graph.group?$select=id,displayName&$top=999` |
| ETag des Profilfotos | `GET /v1.0/users/{objekt_id}/photo` (404 `ImageNotFound` = kein Foto) |
| Profilfoto | `GET /v1.0/users/{objekt_id}/photo/$value` (nur bei geändertem ETag) |
| E-Mail senden | `POST /v1.0/users/{mail_absender}/sendMail` mit JSON `{ message, saveToSentItems }`, Antwort 202 |
| Entwurf (Anhänge über 3 MB) | `POST /v1.0/users/{mail_absender}/messages` (Antwort mit `id`) |
| Anhang bis 3 MB | `POST /v1.0/users/{mail_absender}/messages/{id}/attachments` (`fileAttachment`) |
| Upload-Session | `POST …/messages/{id}/attachments/createUploadSession` mit `AttachmentItem` (`attachmentType`, `name`, `size`, `contentType`, `isInline`, `contentId`), dann `PUT {uploadUrl}` je Teil mit `Content-Range`, ohne `Authorization` |
| Entwurf senden / löschen | `POST …/messages/{id}/send` (202) bzw. `DELETE …/messages/{id}` bei Fehlern |
| Secrets der eigenen App (Ablauf) | `GET /v1.0/applications(appId='{client_id}')?$select=passwordCredentials` (nur Metadaten: `displayName`, `hint`, `startDateTime`, `endDateTime`) |
| Signaturschlüssel (SSO) | `GET https://login.microsoftonline.com/{mandant_id}/discovery/v2.0/keys` (ohne Token) |
| Abmeldung (SSO) | Browser: `GET https://login.microsoftonline.com/{mandant_id}/oauth2/v2.0/logout?post_logout_redirect_uri=…` |

`<Felder>` = `id,displayName,givenName,surname,mail,userPrincipalName,accountEnabled,businessPhones,mobilePhone,jobTitle,department,streetAddress,postalCode,city,state,country`.

Mit `$expand` liefert Graph höchstens 100 Benutzer je Seite (`$top=999` wird gekürzt). Weitere Seiten werden über
`@odata.nextLink` geholt.

**Drosselung und vorübergehende Fehler:** Bei 429 und 503 (bei `GET` auch 504) wiederholt `GraphClient` die Anfrage
bis zu dreimal (`MAX_WIEDERHOLUNGEN`). Gewartet wird so lange, wie der Header `Retry-After` verlangt (Sekunden oder
HTTP-Datum), sonst 2, 4 und 8 Sekunden (Filter `hbaes_entrasync_drosselung_wartezeit`). Verlangt Graph mehr als 30 s
(`MAX_WARTEZEIT`) oder würde die Wartezeit des Vorgangs 60 s überschreiten (`MAX_WARTEZEIT_GESAMT`, Filter
`hbaes_entrasync_drosselung_budget`), bricht der Client sofort mit `GraphFehler` ab (`wiederholen_nach()`), der Abgleich
plant dann einen Nachlauf. `sendMail` und andere `POST` werden bei 504 nicht wiederholt, weil die Mail dann schon
verschickt sein kann. Bleibt der Fehler, wirft der Client `GraphFehler` mit dem Zusatz „(nach 3 Wiederholungen)“.

Die Rollenzuordnung braucht beim vollständigen Abgleich eine Abfrage `transitiveMembers` je zugeordneter Gruppe, bei
der Anmeldung keine zusätzliche (die Gruppen des Benutzers werden einmal geholt und für beides verwendet).

**Benötigte Anwendungsberechtigungen** (App-Registrierung, mit Administratorzustimmung):

| Berechtigung | Wann |
|---|---|
| `User.Read.All` | immer (Benutzer, Manager, Profilfotos) |
| `Application.Read.All` | optional, für das Ablaufdatum des Client-Secrets (liest Metadaten aller App-Registrierungen, keine Secrets, nichts schreibend). Ohne sie: Datum von Hand |
| `GroupMember.Read.All` | wenn `gruppe_id` gesetzt, `gruppen_als_rollen` aktiv oder eine Rollenzuordnung eingetragen ist |
| `openid`, `profile`, `email` (delegiert) | nur für SSO. Dazu die Redirect-URI unter *Authentifizierung → Web* eintragen |
| `ProfilePhoto.Read.All` | nur falls der Mandant Profilfotos mit `User.Read.All` nicht freigibt (Fehler 403 bei „Profilfoto: …“) |
| `Mail.Send` | nur bei `mail_aktiv`. Nicht in Entra ID erteilen (gilt dort für jedes Postfach), sondern per RBAC for Applications als Exchange-Rolle `Application Mail.Send` nur für das Absenderpostfach (Management Scope). Entra ID und Exchange addieren ihre Rechte |
| `Mail.ReadWrite` | nur für Anhänge über 3 MB (Entwurf und Upload-Session). Ebenso nur als Exchange-Rolle `Application Mail.ReadWrite` mit demselben Scope, nicht in Entra ID. Fehlt sie, scheitern nur diese Mails. Befehle im README (Installation, Schritt 7) |

## Fehlermeldungen

| Meldung | Ursache |
|---|---|
| `Zugangsdaten unvollständig (Mandant, Client-ID, Client-Secret).` | Einstellungen unvollständig |
| `Anmeldung an Entra ID fehlgeschlagen (<code>): <error_description>` | Falsche Mandanten-ID, Client-ID oder falsches Secret, abgelaufenes Secret |
| `Graph-Fehler 403: … – Der App fehlt die Anwendungsberechtigung …` | Das Token enthält keine passende Rolle (Claim `roles`): Die Berechtigung wurde als „delegiert“ statt als „Anwendung“ angelegt, oder die Administratorzustimmung fehlt. Das Token wird verworfen, der nächste Lauf holt ein neues |
| `Graph-Fehler <code>: <message>` | Andere API-Fehler, z. B. 404 bei falscher Gruppen-ID |
| `Graph-Fehler 429: … (nach 3 Wiederholungen)` | Graph drosselt auch nach drei Wiederholungen noch. Später erneut versuchen, ggf. das Intervall verlängern |
| `Rollenzuordnung: Graph-Fehler …: … – Rollen werden in diesem Lauf nur ergänzt, nicht angepasst.` | Mitglieder einer zugeordneten Gruppe nicht lesbar (Gruppe gelöscht, `GroupMember.Read.All` fehlt). Status `teilweise`, es wird keine Rolle entzogen |
| `Gruppen als Rollen ist ausgeschaltet und die Rollenzuordnung ist leer.` | Nur Gruppenabgleich ohne etwas zu tun (Status `fehler`) |
| `Rollenzuordnung: <n> ungültige Zeile(n) verworfen …` (Hinweis beim Speichern) | Gruppe keine Objekt-ID, Rolle unbekannt, `administrator` oder Entra-Rolle |
| `Graph-Fehler 403: … Mail.Send …` (Mail-Protokoll, Status `fehler`) | `Mail.Send` fehlt, keine Administratorzustimmung, oder eine Exchange-Zugriffsrichtlinie erlaubt das Postfach nicht |
| `Graph-Fehler 403: … Mail.ReadWrite …` (Mail-Protokoll, Verfahren `upload`) | Anhänge über 3 MB ohne `Mail.ReadWrite` bzw. ohne Freigabe für das Postfach. Der Entwurf wird gelöscht |
| `Graph-Fehler 404: …` (Mail-Protokoll) | Absenderpostfach gibt es nicht bzw. es hat keine Exchange-Online-Lizenz |
| `Anhänge sind größer als 150 MB (Grenze von Exchange Online).` (Mail-Protokoll) | Anhänge zu groß, die Mail wird nicht gesendet |
| `Vor dem Versand: …` (Mail-Protokoll) | `wp_mail()` scheiterte vor Graph, z. B. an einer ungültigen Adresse |
| `Graph-Fehler 429: Microsoft Graph drosselt die Anfragen (Retry-After <n> s, schon <m> s gewartet) – abgebrochen statt zu warten.` | Graph verlangt mehr als 30 s Pause oder das Budget von 60 s ist verbraucht. Bei Cron, Button und WP-CLI folgt ein Nachlauf |
| `Graph drosselt: Nachlauf geplant für <Zeit> UTC.` (Hinweis) | Der Abgleich wird zu diesem Zeitpunkt per Cron wiederholt |
| `Graph-Fehler 403: … Application.Read.All …` (Tab *Entra ID*, „Secret läuft ab“) | Ablaufdatum nicht lesbar. Berechtigung erteilen oder Datum von Hand eintragen |
| `Es läuft bereits eine Synchronisierung.` | Sperre gesetzt (Status `uebersprungen`) |
| `Graph lieferte keine Benutzer – Deaktivierung fehlender Benutzer übersprungen.` | Leere Antwort bei aktivem `fehlende_deaktivieren` |
| `<upn>: keine gültige E-Mail-Adresse` | Neuer Benutzer ohne verwertbare `mail` bzw. UPN |
| `<upn>: E-Mail-Adresse gehört bereits einem anderen Benutzer` | E-Mail-Änderung kollidiert mit einem anderen WP-Konto |
| `<upn>: Profilfoto: Profilfoto ist kein gültiges Bild …` | Graph lieferte keine Bilddaten (JPEG, PNG, GIF, WebP). Die Profilfelder sind trotzdem gespeichert |
| `<upn>: Profilfoto: Profilfoto ist größer als 5 MB.` | Foto zu groß, wird nicht übernommen |
| `<upn>: Profilfoto: Fotoordner kann nicht angelegt werden.` / `… kann nicht gespeichert werden.` | Keine Schreibrechte in `wp-content/uploads` |
| `Gruppen: Graph-Fehler 403: …` | `GroupMember.Read.All` fehlt. Benutzer sind abgeglichen, Rollen nicht (Status `teilweise`) |
| `Graph lieferte keine Gruppen – Entra-Rollen nicht verändert.` | Leere Gruppenliste, es wird nichts gelöscht |
| `White-/Blacklist schließt alle Benutzer aus – Deaktivierung fehlender Benutzer übersprungen.` | Kein Benutzer passiert die Listen (z. B. Tippfehler in der Whitelist), niemand wird deaktiviert |
| `White-/Blacklist schließt alle Gruppen aus – Entra-Rollen nicht verändert.` | Keine Gruppe passiert die Listen, es wird nichts gelöscht |
| `Die Anmeldung mit Microsoft ist abgelaufen oder ungültig. …` (`sso_status`) | SSO-Rückruf ohne gültigen state (älter als 10 min, schon verwendet, anderer Browser) |
| `Die Anmeldung bei Microsoft wurde abgebrochen oder abgelehnt.` (`sso_microsoft`) | Microsoft lieferte `error` (z. B. Abbruch, fehlende Zustimmung, falsche Redirect-URI) |
| `Die Antwort von Microsoft konnte nicht bestätigt werden.` (`sso_token`) | Code-Einlösung gescheitert oder ID-Token passt nicht (Signatur, Schlüssel nicht abrufbar, aud, iss, tid, exp, nonce) |
| `Für dieses Microsoft-Konto gibt es kein WordPress-Konto.` (`sso_kein_konto`) | Kein Konto und Anlegen nicht erlaubt (Filter, „Neue Benutzer anlegen“ aus, inaktiv) |
| `Microsoft Entra ID ist gerade nicht erreichbar. …` (`sso_nicht_verfuegbar`) | Graph-Fehler beim Anlegen per SSO |
| `Benutzername oder Passwort ist falsch.` / `Bitte Benutzername und Passwort eingeben.` (Block *Entra-Anmeldung*) | Fehlversuch im Block, zurück auf derselben Seite. Unbekannter Benutzer und falsches Passwort haben bewusst denselben Text |
| `Dieses Konto ist in Microsoft Entra ID deaktiviert.` | Anmeldeversuch eines deaktivierten Benutzers (`WP_Error` `hbaes_entrasync_deaktiviert`) |
