# Architektur

Technische Übersicht über das Plugin „Sync for Microsoft Entra ID“ mit dem vollständigen Datenbankschema.
Stand: Version 2.0.0, Schema-Version 7. Die Schnittstellen stehen in [api-spec.md](api-spec.md).

## Inhalt

1. [Überblick](#überblick)
2. [Klassen](#klassen)
3. [Ablauf eines Abgleichs](#ablauf-eines-abgleichs)
4. [Zuordnung und Zustände eines Benutzers](#zuordnung-und-zustände-eines-benutzers)
   - [Rollenzuordnung](#rollenzuordnung)
5. [Gruppen als Rollen](#gruppen-als-rollen)
6. [Anmeldung mit Microsoft (SSO)](#anmeldung-mit-microsoft-sso)
7. [E-Mail-Versand über Graph](#e-mail-versand-über-graph)
8. [Übersetzungen](#übersetzungen)
9. [Schutzmechanismen](#schutzmechanismen)
10. [Datenbank](#datenbank)
   - [Grundsätze](#grundsätze)
   - [hbaes_entrasync_protokoll](#hbaes_entrasync_protokoll)
   - [hbaes_entrasync_mail_protokoll](#hbaes_entrasync_mail_protokoll)
   - [Benutzer-Metadaten](#benutzer-metadaten)
   - [Profilfotos (Dateien)](#profilfotos-dateien)
   - [Optionen und Transients](#optionen-und-transients)
   - [Schema-Versionen](#schema-versionen)
11. [Lebenszyklus des Plugins](#lebenszyklus-des-plugins)

## Überblick

Das Plugin liest Benutzer aus Microsoft Entra ID (Azure AD) über Microsoft Graph und gleicht sie mit den
WordPress-Benutzern ab. Die Richtung ist **einseitig**: Entra ID ist die Quelle, nach Entra ID wird nie geschrieben.

```
 Auslöser                         Dienste                                 Daten
┌──────────────────────┐
│ WP-Cron              │──┐
│ Admin (admin-post)   │──┤      ┌──────────────────┐   ┌─────────────┐   ┌───────────────────────────┐
│ WP-CLI (entrasync)   │──┼────▶ │ Synchronisierung │──▶│ GraphClient │──▶│ Microsoft Graph (HTTPS)   │
│ wp_login (Ereignisse)│──┘      └──────────────────┘   └─────────────┘   └───────────────────────────┘
└──────────────────────┘                │   │                │
                                        │   │                └──▶ Transient (Token)
                                        │   └──▶ Protokoll ──▶ {prefix}hbaes_entrasync_protokoll
                                        ├──▶ wp_users / wp_usermeta (Benutzer, Rollen, Verknüpfung, Profilfelder)
                                        └──▶ Profilfoto ──▶ uploads/hbaes-entrasync/fotos/ ──▶ get_avatar()
```

## Klassen

PSR-4 unter `src/`, Namespace `Hbaes\EntraSync\`. Eigener Autoloader in `src/autoload.php` (kein Composer zur Laufzeit).

| Klasse | Aufgabe |
|---|---|
| `Plugin` | Singleton. Erzeugt alle Dienste per Konstruktor-Injektion und stellt sie als `readonly`-Eigenschaften bereit. `starten()` registriert die Hooks, dazu kommen `aktivieren()`, `deaktivieren()`, `cron_planen()` und `deinstallieren()` |
| `Einstellungen` | Liest die Option `hbaes_entrasync_einstellungen` (mit Standardwerten). `bereinigen()` ist der Sanitize-Callback. Das Secret kommt aus der Konstante oder aus der Option |
| `GraphClient` | Client-Credentials-Flow, Token-Cache, `benutzer_abrufen()` (mit Paging, Manager per `$expand`), `benutzer_holen()`, `foto_etag()`, `foto_laden()`, `normalisieren()` |
| `GraphFehler` | `RuntimeException` für Anmelde-, Verbindungs- und API-Fehler. Code = HTTP-Status (0 bei Verbindungsfehlern) |
| `Synchronisierung` | Vollständiger Abgleich (`ausfuehren()`), Einzelabgleich (`benutzer_aktualisieren()`), Sperre |
| `Protokoll` | Schema per `dbDelta()`, Einträge schreiben, lesen und aufräumen |
| `Profilfelder` | Zusätzliche Felder (Telefon, Mobiltelefon, Position, Abteilung, Adresse, Manager) als Benutzer-Metas speichern. Schreibgeschützter Abschnitt „Microsoft Entra ID“ im Benutzerprofil (nur Backend) mit „Verwaltete Rollen“ (Rollenzuordnung, Entra-Rollen), Spalte *Entra ID* in der Benutzerliste. Bestimmt die gesperrten Rollen und sperrt sie in der Rollenauswahl (Members) |
| `Profilfoto` | Profilfoto bei geändertem ETag laden, prüfen, auf 256×256 zuschneiden und speichern. Avatar über `pre_get_avatar_data`, Aufräumen bei `delete_user` |
| `Gruppen` | Alle Entra-Gruppen als Rollen `entra_<Objekt-ID>` / „Entra: <Gruppenname>“ ohne Rechte. Zuweisung an verknüpfte Benutzer (transitiv) zusätzlich zur Hauptrolle, Rollen gelöschter Gruppen entfernen |
| `Ereignisse` | Anmeldesperre (`authenticate`, Anwendungspasswörter über `wp_authenticate_application_password_errors`) und Abgleich nach `wp_login` |
| `Profilblock` | Registriert die dynamischen Blöcke `hbaes-entrasync/profil` und `…/profilfeld` aus `blocks/` und rendert sie (Benutzer aus Attribut oder Beitragsautor, Feldwerte aus `Profilfelder`, Foto über `get_avatar()`). REST-Route `hbaes-entrasync/v1/profil` für die Vorschau im Editor. Benutzer aus `?profil=<ID>` (Detailseite), Sichtbarkeit |
| `Profilliste` | Block `hbaes-entrasync/profilliste`: verknüpfte, aktive Benutzer als Tabelle oder Karten, feste Filter (`WP_User_Query`), Suche, Auswahl und Seiten für Besucher (serverseitig über GET-Parameter, `view.js` ohne Neuladen), Details-Button. REST-Route `hbaes-entrasync/v1/filterwerte` für den Editor |
| `Bericht` | Zusammenfassung per E-Mail: Abgleichs- und Mail-Protokoll eines Zeitraums (ohne Tests und Probeläufe), Benutzer aus den Protokoll-Einzelheiten, Ablauf des Secrets. Eigener Cron `hbaes_entrasync_bericht` (täglich bzw. wöchentlich zur eingestellten Stunde), gesendet nur bei Ereignissen, im Mail-Protokoll mit Auslöser `bericht` |
| `SecretAblauf` | Ablauf des Client-Secrets: Secrets der App über Graph (`Application.Read.All`), das verwendete erkannt am `hint` (erste drei Zeichen), Stand im Transient, täglich über den Aufräum-Cron erneuert, sonst Datum von Hand (`secret_ablauf`). Warnung (`admin_notices`) ab 30 Tagen, liest dabei nur den gespeicherten Stand. Erinnerungsmail (`erinnern()`, im Aufräum-Cron nach der Abfrage) ab 14 Tagen an `secret_erinnerung_an` bzw. `admin_email`, ab 7 Tagen auch an alle Administratoren, höchstens eine je Tag |
| `Rollenschutz` | Hält die gesperrten Rollen (`Profilfelder::gesperrte_rollen()`) beim Schreiben der Capabilities fest (`update_user_metadata`): Profil, Massenaktionen, WP-CLI und Code. Eigene Änderungen des Plugins über `Rollenschutz::frei()` |
| `Anmeldeblock` | Block `hbaes-entrasync/anmeldung` („Entra-Anmeldung“): Microsoft-Button und `wp_login_form()` auf beliebigen Seiten, Ansicht für Angemeldete. Die Anmeldung läuft über `wp-login.php` (`login_form_login`, `wp_signon()`), Fehlversuche führen mit festem Fehlercode zurück auf die Seite mit dem Block |
| `Loginseite` | Erscheinungsbild von `wp-login.php`: Logo der Website (`login_headerurl`, `login_headertext`, CSS), Hintergrundfarbe oder -bild, Akzentfarbe, CSS des Microsoft-Buttons und der zugeklappten Passwortanmeldung (Inline-Stylesheet bei `login_enqueue_scripts`) |
| `Sso` | Anmeldung mit Microsoft (OpenID Connect, Authorization-Code-Flow mit PKCE): Button auf `wp-login.php`, Start, Rückruf, Prüfung des ID-Tokens (Claims und Signatur), Abmeldung in beide Richtungen |
| `Cli` | WP-CLI-Befehl `entrasync` |
| `Muster` | White-/Blacklists: Mustervergleich mit `*`/`%`, `zugelassen()`, Bereinigung der Listen |
| `Mailversand` | E-Mail-Versand über Graph: setzt bei `pre_wp_mail` die globale PHPMailer-Instanz auf `GraphMailer`, baut die Graph-Nachricht, wählt `sendMail` oder Upload-Session, schreibt jede Mail ins Mail-Protokoll, Testmail |
| `MailProtokoll` | Tabelle `hbaes_entrasync_mail_protokoll`: Einträge schreiben, lesen und aufräumen |
| `GraphMailer` | Unterklasse von `WP_PHPMailer` (ab WordPress 6.8). `postSend()` ruft `Mailversand::senden()` statt `mail()`/SMTP |
| `Tresor` | Verschlüsselung gespeicherter Daten mit AES-256-GCM (OpenSSL), vorher komprimiert. Schlüssel aus `HBAES_ENTRASYNC_SCHLUESSEL`, sonst aus den Salts (`wp_salt( 'auth' )`, `wp_salt( 'secure_auth' )`) abgeleitet. Format `v1:` + Base64 (IV, Tag, Chiffre) |
| `SmtpVersand` | SMTP als Ausweichweg: eigene PHPMailer-Instanz (ohne `phpmailer_init`) aus dem gespeicherten Inhalt, Server, Port, STARTTLS/SSL/keine, Anmeldung. Passwort aus `HBAES_ENTRASYNC_SMTP_PASSWORT` oder verschlüsselt (`Tresor`) aus der Option. Filter `hbaes_entrasync_smtp_versand` vor dem Verbindungsaufbau |
| `Migration` | Einmalige Übernahme der Daten aus Version 1.x (Präfix `hbaes_azuresync_`, Rollen `azure_…`), siehe [Lebenszyklus](#lebenszyklus-des-plugins) |
| `Admin\Ueber` | Abschnitt „Über Sync for Microsoft Entra ID“ (Version, Autor, Quellcode, Voraussetzungen, Lizenz aus dem Plugin-Kopf, Funktionen) als eigener Tab *Über* (ab 1.20.2) |
| `Admin\NichtZugestellt` | Tab *Nicht zugestellt*: Liste, Popup (`<dialog>`) mit der Ansicht (`admin-post.php`, iframe), Erneut senden, Verwerfen |
| `Admin\Einstellungsseite` | *Einstellungen → Sync for Microsoft Entra ID* mit den Tabs Entra ID (Schlüssel `konfiguration`), SSO, Synchronisierung (Formulare über die Settings API, Buttons), E-Mail (Versand, Testmail), Protokoll, Mail-Protokoll, Nicht zugestellt und Über. Statusübersicht über den Tabs. Wird nur bei `is_admin()` geladen |

## Ablauf eines Abgleichs

`Synchronisierung::ausfuehren( $ausloeser, $probelauf )`:

1. **Sperre setzen.** Ist sie schon gesetzt, endet der Lauf mit Status `uebersprungen` und einem Protokolleintrag.
2. **Benutzer abrufen** (`GraphClient::benutzer_abrufen()`). Ohne Gruppe kommen alle Benutzer des Mandanten, sonst die
   transitiven Mitglieder der Gruppe, jeweils mit Profilfeldern und Manager (`$expand=manager`). Wegen `$expand` liefert
   Graph höchstens 100 Benutzer je Seite. Weitere Seiten kommen über `@odata.nextLink`, höchstens 1000 Seiten.
3. **White-/Blacklist anwenden** (`Einstellungen::benutzer_zugelassen()`, verglichen mit UPN, E-Mail und Anzeigename).
   Ausgeschlossene Einträge gelten im weiteren Ablauf als „nicht in Entra ID“. Die Zahl landet als Hinweis im Ergebnis.
4. **Jeden Eintrag abgleichen** (siehe nächster Abschnitt). Ein Fehler bei einem Benutzer bricht den Lauf nicht ab, er
   landet im Ergebnis unter `fehler`.
5. **Fehlende deaktivieren** (nur wenn die Option `fehlende_deaktivieren` aktiv ist): Verknüpfte WP-Benutzer, deren
   Objekt-ID in der gefilterten Antwort fehlt, werden deaktiviert. Ist die gefilterte Liste leer (Graph liefert nichts
   oder die Listen schließen alle aus), wird dieser Schritt übersprungen.
6. **Deaktivierte löschen** (nur wenn die Option `deaktivierte_loeschen` aktiv ist,
   `Synchronisierung::deaktivierte_loeschen()`): Verknüpfte Benutzer, die seit Ablauf der Löschfrist deaktiviert sind
   (`loeschfrist_tage`, Standard 30, Meta `hbaes_entrasync_deaktiviert_seit`, Filter `hbaes_entrasync_loeschfrist`), keine Rolle haben
   und keine Inhalte (`hat_inhalte()`: Beiträge aller Typen und Status oder Kommentare, Filter
   `hbaes_entrasync_hat_inhalte`), werden mit `wp_delete_user()` gelöscht. Administratoren und Super-Admins nie. Fehlt
   der Zeitpunkt (deaktiviert vor 1.2.0), wird er jetzt gesetzt, die Frist beginnt also erst mit diesem Lauf. Zähler
   `geloescht`, die Login-Namen stehen als Hinweis im Ergebnis.
7. **Gruppen als Rollen** (nur wenn `gruppen_als_rollen` aktiv ist), siehe [Gruppen als Rollen](#gruppen-als-rollen).
   Ein Graph-Fehler hier macht den Lauf nur `teilweise`, der Benutzerabgleich bleibt gültig.
8. **Status bestimmen**: `erfolg`, `teilweise` (Fehler bei einzelnen Benutzern) oder `fehler` (`GraphFehler`, nichts
   geändert).
9. **Sperre lösen** (`finally`), **Protokolleintrag schreiben** (alle Zähler einschließlich `unveraendert`, dazu die
   Einzelheiten, siehe [Protokoll-Einzelheiten](#protokoll-einzelheiten)) und die Action
   `hbaes_entrasync_abgeschlossen` auslösen.

Vor Schritt 4 holt der Abgleich bei eingetragener [Rollenzuordnung](#rollenzuordnung) die Mitglieder jeder zugeordneten
Gruppe (`transitiveMembers`). Jede Graph-Anfrage wiederholt `GraphClient` bei Drosselung (429, 503, bei `GET` auch 504)
bis zu dreimal und wartet dabei nach `Retry-After` (sonst 2, 4, 8 s).

**Drosselung und Nachlauf:** Verlangt Graph mehr als 30 s (`MAX_WARTEZEIT`) oder würde die Wartezeit eines Vorgangs
60 s überschreiten (`MAX_WARTEZEIT_GESAMT`, Filter `hbaes_entrasync_drosselung_budget`, zurückgesetzt mit
`wartezeit_zuruecksetzen()` zu Beginn jedes Abgleichs, Einzelabgleichs und jeder Mail), wirft `GraphClient` sofort einen
`GraphFehler` mit `wiederholen_nach()` (Retry-After, mindestens 60 s). Der Abgleich endet dann mit `fehler` bzw.
`teilweise` (Rollenzuordnung, Gruppen). Bei den Auslösern `cron`, `admin`, `cli` und `nachlauf` und nicht im Probelauf
plant `Synchronisierung::nachlauf_planen()` einen einmaligen Cron `hbaes_entrasync_nachlauf` (frühestens nach einer
Minute, nur einer zugleich), der den Abgleich mit Auslöser `nachlauf` wiederholt. Hinweis im Ergebnis: „Graph drosselt:
Nachlauf geplant für … UTC.“ Der reine Gruppenabgleich plant entsprechend `hbaes_entrasync_nachlauf_gruppen`
(Gruppenabgleich mit Auslöser `nachlauf`), außer ein vollständiger Nachlauf ist schon geplant, der die Gruppen abdeckt.
Der Einzelabgleich (`benutzer_aktualisieren()`) wartet höchstens `Synchronisierung::EINZEL_WARTEZEIT` (10 s). Bricht er
beim Benutzer oder bei seinen Gruppen ab, plant er bei den Auslösern `login` und `nachlauf`
(`EINZEL_NACHLAUF_AUSLOESER`) mit `benutzer_nachlauf_planen()` den Cron `hbaes_entrasync_nachlauf_benutzer` mit der
Benutzer-ID (einer je Benutzer, entfällt bei geplantem vollständigem Nachlauf), der `benutzer_nachlauf()` aufruft.

Im **Probelauf** laufen alle Schritte, nur ohne Schreibzugriffe auf Benutzer. Die Zähler zeigen, was passieren würde.

`benutzer_aktualisieren( $benutzer, $ausloeser )` gleicht nur einen bereits verknüpften Benutzer ab (über
`GET /users/{id}`). Graph-Fehler werden geschluckt. Bei 404 wird der Benutzer deaktiviert, wenn `fehlende_deaktivieren`
aktiv ist. Ein Protokolleintrag entsteht nur, wenn sich etwas geändert hat.

## Zuordnung und Zustände eines Benutzers

**Zuordnung** eines Entra-Eintrags zu einem WP-Benutzer:

1. über das Meta `hbaes_entrasync_objekt_id` = Entra-Objekt-ID,
2. sonst über die **Kontenzuordnung** aus den Einstellungen (`wp-benutzername = UPN, E-Mail oder Objekt-ID`),
3. sonst über die E-Mail-Adresse,
4. sonst (nur mit Option `login_zuordnen`) über den Benutzernamen: WP-Login = UPN oder Teil des UPN vor dem @. Passen
   zwei verschiedene Konten, wird keines zugeordnet.

Verknüpft wird in 2–4 nur, wenn der WP-Benutzer noch keine Objekt-ID hat. Die Objekt-ID wird dann gespeichert (nicht im
Probelauf). Ab dann gilt das Konto als verknüpft: Name, E-Mail, Profilfelder und Gruppenrollen kommen aus Entra ID.
Vorhandene Rollen ändert nur die Rollenzuordnung.

**Entscheidung** je Eintrag (Rückgabewert = Zähler im Ergebnis):

| WP-Benutzer gefunden? | Entra `accountEnabled` | WP deaktiviert? | Aktion |
|---|---|---|---|
| nein | `false` | – | `unveraendert` (wird nicht angelegt) |
| nein | `true` | – | `angelegt`. Ohne gültige E-Mail gibt es einen Fehler. Ist `benutzer_anlegen` aus: `unveraendert` plus Hinweis „nicht angelegt“ |
| ja | `false` | nein | `deaktiviert` (Administratoren: `unveraendert`) |
| ja | `false` | ja | `unveraendert` |
| ja | `true` | ja | `reaktiviert` (Profil, Profilfelder und Foto werden zusätzlich aktualisiert) |
| ja | `true` | nein | `aktualisiert`, wenn sich Name, E-Mail, ein Profilfeld, das Foto oder eine Rolle (Hauptrolle, Rollenzuordnung) ändert, sonst `unveraendert` |

**Hauptrolle** (ohne Rollenzuordnung): Hat ein aktiver, verknüpfter Benutzer keine Rolle außer Entra-Rollen (`entra_…`),
bekommt er die `standardrolle` (beim vollständigen Abgleich und beim Einzelabgleich). Vorhandene Rollen werden nicht
geändert oder entzogen. Die Zahl steht als Hinweis im Ergebnis.

### Rollenzuordnung

Option `rollenzuordnung`: Zeilen Entra-Gruppe (Objekt-ID) → WordPress-Rolle. Sobald sie eine Zeile enthält, ersetzt sie
die Regel „Hauptrolle“ (`Synchronisierung::rollen_anpassen()`):

- **Verwaltete Rollen** sind alle zugeordneten Rollen und die `standardrolle`. Nur diese werden vergeben oder entzogen.
  Andere Rollen (von Hand vergeben, z. B. `contributor`), Entra-Rollen und `administrator` bleiben unverändert.
- **Soll** sind die zugeordneten Rollen aller Gruppen, in denen der Benutzer (transitiv) Mitglied ist.
- Ist das Soll leer, bekommt der Benutzer die `standardrolle`, außer er hat schon eine nicht verwaltete Rolle. Dann
  behält er nur die Standardrolle, falls er sie schon hat.
- Administratoren, Super-Admins und deaktivierte Benutzer werden übersprungen. `administrator` und Entra-Rollen lassen
  sich nicht zuordnen (`Einstellungen::zuordenbare_rolle()`).
- **Sicherheitsnetz:** Kann Graph die Mitglieder einer zugeordneten Gruppe nicht liefern, gilt für diesen Lauf nur die
  Regel „Hauptrolle“ (nichts wird entzogen), Status `teilweise`.

Angewandt wird sie beim vollständigen Abgleich (Mitglieder je Gruppe), beim Gruppenabgleich (auch wenn
`gruppen_als_rollen` aus ist) und beim Einzelabgleich nach der Anmeldung (Gruppen des Benutzers über
`transitiveMemberOf`, eine Abfrage für Entra-Rollen und Zuordnung zusammen). Zähler als Hinweis „Rollenzuordnung: n
Rollen zugewiesen, m entzogen.“.

**Anlegen**: Login aus dem UPN (`sanitize_user( …, true )`, max. 55 Zeichen, bei Kollision `-2`, `-3` …), zufälliges
Passwort mit 32 Zeichen, Rolle = `standardrolle`. Es wird keine E-Mail verschickt.

**Profil**: `first_name` ← `givenName`, `last_name` ← `surname`, `display_name` ← `displayName` (nur wenn nicht leer),
`user_email` ← `mail` bzw. UPN (nur wenn gültig und nicht von einem anderen Benutzer belegt). Die Benachrichtigung
„E-Mail geändert“ ist während des Abgleichs abgeschaltet.

**Profilfelder** (bei jedem Abgleich aktiver Benutzer, auch direkt nach dem Anlegen). Leere Werte in Entra ID löschen das
Meta:

| Entra ID (Graph) | Feld | Meta-Schlüssel |
|---|---|---|
| `jobTitle` | Position | `hbaes_entrasync_position` |
| `department` | Abteilung (mehrere kommagetrennt möglich, `Profilfelder::MEHRFACH`) | `hbaes_entrasync_abteilung` |
| `businessPhones` (alle, mit „, “ verbunden) | Telefon | `hbaes_entrasync_telefon` |
| `mobilePhone` | Mobiltelefon | `hbaes_entrasync_mobiltelefon` |
| `streetAddress` | Straße | `hbaes_entrasync_strasse` |
| `postalCode` | PLZ | `hbaes_entrasync_plz` |
| `city` | Ort | `hbaes_entrasync_ort` |
| `state` | Bundesland | `hbaes_entrasync_bundesland` |
| `country` | Land | `hbaes_entrasync_land` |
| `manager.id` | Manager (Objekt-ID) | `hbaes_entrasync_manager_objekt_id` |
| `manager.displayName` | Manager | `hbaes_entrasync_manager_name` |

Der Manager wird als Objekt-ID gespeichert, nicht als WordPress-ID. Sein WordPress-Konto wird erst bei der Anzeige über
`hbaes_entrasync_objekt_id` gesucht. So ist es egal, in welcher Reihenfolge Benutzer und Manager angelegt werden.

**Profilfoto** (nur wenn `profilfoto_uebernehmen` aktiv ist):

0. Wurde das Foto vor weniger als `foto_intervall_stunden` geprüft (Meta `hbaes_entrasync_foto_geprueft`, Standard 6 h,
   Filter `hbaes_entrasync_foto_intervall`) und ist die Datei vorhanden, entfällt jede Abfrage. 0 = bei jedem Lauf.
1. `GET /users/{id}/photo` liefert das ETag (`@odata.mediaEtag`). 404 (`ImageNotFound`) heißt „kein Foto“: Ein
   vorhandenes Foto wird dann gelöscht.
2. Ist das ETag gleich dem gespeicherten und die Datei vorhanden, passiert nichts. So kommt je Benutzer und Prüfung nur eine
   kleine Abfrage zustande.
3. Sonst wird `GET /users/{id}/photo/$value` geladen (höchstens 5 MB). Es wird geprüft, ob es ein Bild ist (JPEG, PNG,
   GIF, WebP), dann wird es mit `wp_get_image_editor()` auf 256×256 zugeschnitten und gespeichert. Ändert die Site das
   Ausgabeformat (Filter `image_editor_output_format`, z. B. JPEG → AVIF durch `webp-uploads`), gilt die vom Editor
   geschriebene Datei.
4. Das vorherige Foto wird erst nach erfolgreichem Speichern gelöscht. Ein Fehler beim Foto landet im Ergebnis unter
   `fehler` („Profilfoto: …“), die Profilfelder sind dann bereits gespeichert.

`get_avatar()` liefert die Foto-URL über `pre_get_avatar_data` für Benutzer-ID, E-Mail, `WP_User`, `WP_Post`
(Autor) und `WP_Comment`. Ist die Option aus, wird das gespeicherte Foto ignoriert und der Standard-Avatar (Gravatar)
angezeigt.

**Deaktivieren**: Rollen in `hbaes_entrasync_vorherige_rollen` merken, alle Rollen entziehen, `hbaes_entrasync_deaktiviert`
= 1 und `hbaes_entrasync_deaktiviert_seit` = jetzt setzen und alle Sitzungen beenden (`WP_Session_Tokens::destroy_all()`).

**Reaktivieren**: Die gemerkten Rollen werden wiederhergestellt, ohne gemerkte Rollen gilt die `standardrolle`. Danach
werden die drei Metas gelöscht.

## Gruppen als Rollen

1. `GET /groups` liefert alle Gruppen (Sicherheitsgruppen, Microsoft-365-Gruppen, Verteilerlisten).
2. Je Gruppe liefert `GET /groups/{id}/transitiveMembers/microsoft.graph.user` die Objekt-IDs der Mitglieder, auch die
   aus verschachtelten Gruppen. Mitglieder ohne WordPress-Konto werden ignoriert.
3. Je Gruppe gibt es eine Rolle mit dem Slug `entra_<Objekt-ID ohne Bindestriche>` und dem Namen „Entra: <Gruppenname>“,
   **ohne Capabilities**. Wird die Gruppe umbenannt, ändert sich nur der Name (direkt in `wp_user_roles`, WordPress hat
   dafür keine API), der Slug bleibt.
4. Verknüpfte, nicht deaktivierte Benutzer bekommen ihre Entra-Rollen **zusätzlich** zur Hauptrolle, fehlende werden
   entzogen. Rollen ohne Präfix `entra_` werden nie verändert.
5. Rollen, deren Gruppe es nicht mehr gibt, werden allen Benutzern entzogen und gelöscht. Liefert Graph keine Gruppen,
   passiert nichts (Warnung, Status `teilweise`).

Kosten: eine Abfrage für die Gruppenliste plus eine je Gruppe (plus Paging).

**Gesperrte Rollen:** Bei verknüpften, aktiven Benutzern (keine Administratoren) gelten als gesperrt die
verwalteten Rollen der Rollenzuordnung (`Einstellungen::verwaltete_rollen()`) und, wenn `gruppen_als_rollen` an ist, alle
Entra-Rollen (`Profilfelder::gesperrte_rollen()`). Ein Inline-Skript deaktiviert ihre Checkboxen in der Rollenauswahl von
Members (`members_user_roles[]`) mit dem Zusatz „(aus Entra ID)“.

Serverseitig schützt `Rollenschutz` sie überall: Jede Rollenänderung von WordPress schreibt das Meta
`<prefix>capabilities`. Der Filter `update_user_metadata` vergleicht den neuen Wert mit dem gespeicherten Stand. Eine
entzogene gesperrte Rolle kommt zurück, eine neu vergebene fällt weg, alle anderen Änderungen bleiben. Das gilt für das
Profil (Kern und Members), Massenaktionen der Benutzerliste („Rolle ändern“, Members „Rolle hinzufügen/entfernen“),
WP-CLI und `set_role()`/`add_role()`/`remove_role()` aus Code. Weil gegen die Datenbank verglichen wird, kann auch ein
veraltetes `WP_User`-Objekt (Members ändert in einer Schleife am selben Objekt) den Schutz nicht überschreiben. Wird eine
gesperrte Rolle per „Rolle ändern in …“ ersetzt, bleibt sie, und die neue Rolle kommt nur dazu, wenn sie nicht gesperrt
ist. Eigene Änderungen (Abgleich, Gruppen, Deaktivieren, Reaktivieren) laufen über `Rollenschutz::frei()`, andere Plugins
können den Schutz mit dem Filter `hbaes_entrasync_rollenschutz` je Benutzer und Rolle abschalten.

**Nur Gruppenabgleich** (`Synchronisierung::gruppen_ausfuehren()`, Button bzw. `studio wp entrasync gruppen`): dieselben
Schritte 1–5 für die vorhandenen, verknüpften Benutzer, ohne Benutzerabfrage. Es werden keine Benutzer angelegt,
aktualisiert oder deaktiviert. Gleiche Sperre wie der vollständige Abgleich, ein Protokolleintrag mit dem Hinweis
„Nur Gruppenabgleich.“.

**Bei der Anmeldung** (Einzelabgleich, wenn `gruppen_als_rollen` aktiv ist): `GET /users/{id}/transitiveMemberOf/microsoft.graph.group`
liefert die Gruppen des Benutzers (eine Abfrage plus Paging). Nach der Gruppen-White-/Blacklist werden fehlende
Entra-Rollen angelegt und zugewiesen und nicht mehr passende entzogen. Umbenannt oder gelöscht werden Rollen nur beim
vollständigen bzw. Gruppenabgleich. Graph-Fehler werden geschluckt.

Mehrere Rollen je Benutzer zeigt der WordPress-Kern nicht an. Speichert man ein Profil über den Kern-Dialog mit nur
einer Rollenauswahl, gehen die Entra-Rollen bis zum nächsten Abgleich verloren. Das Members-Plugin zeigt alle Rollen als
Checkboxen an. Rechte für Entra-Rollen vergibt man dort.

## Anmeldung mit Microsoft (SSO)

Nur wenn `sso_aktiv` an ist und die Zugangsdaten vollständig sind. Die Passwortanmeldung bleibt daneben bestehen.

1. **Button** „Mit Microsoft anmelden“ (`login_form`) verlinkt auf `wp-login.php?action=entrasync_sso` (mit `redirect_to`).
   Ein Inline-Skript setzt ihn an den Anfang des Formulars. Die Body-Klasse `hbaes-entrasync-zu` (`login_body_class`,
   `Sso::passwort_zuklappen()`) klappt Benutzername und Passwort zu (nur mit JavaScript, Klasse `js`), außer bei POST
   (Fehlversuch), `entrasync_fehler`, `interim-login` und `?passwort=1`.
2. **Start** (`login_form_entrasync_sso` ohne `code`): `state`, `nonce` und PKCE-Verifier erzeugen, im Transient
   `hbaes_entrasync_sso_<state>` (10 min) mit dem Ziel speichern, Cookie `hbaes_entrasync_sso` = state setzen (HttpOnly,
   SameSite=Lax) und zu `/{mandant}/oauth2/v2.0/authorize` weiterleiten (`scope=openid profile email`,
   `code_challenge_method=S256`, `prompt=select_account`).
3. **Rückruf** (`code` bzw. `error` und `state`): Transient einmalig lesen und löschen, `state` mit dem Cookie vergleichen
   (Login-CSRF), Code mit Verifier und Client-Secret am Token-Endpunkt einlösen.
4. **ID-Token prüfen**: Signatur `RS256` mit dem Schlüssel `kid` aus
   `https://login.microsoftonline.com/{mandant}/discovery/v2.0/keys` (`GraphClient::signaturschluessel()`, n/e als PEM,
   Transient 1 Tag, bei unbekannter `kid` einmal neu geladen, andere Algorithmen abgelehnt). Dann `aud` = Client-ID,
   `iss` = `https://login.microsoftonline.com/{tid}/v2.0`, bei GUID-Mandant `tid` = Mandant, `exp`/`nbf` (±5 min),
   `nonce`, `oid` vorhanden.
5. **Konto** (`Synchronisierung::sso_benutzer()`): über `oid` = `hbaes_entrasync_objekt_id`. Fehlt es, wird der Benutzer
   aus Graph geholt und **wie beim Abgleich** verknüpft bzw. angelegt, aber nur, wenn er aktiv ist, die Gruppe
   (`gruppe_id`, transitiv) und die White-/Blacklist passiert und `benutzer_anlegen` an ist. Protokoll mit Auslöser `sso`.
   Deaktivierte Konten werden abgewiesen.
6. **Anmelden**: `wp_set_auth_cookie()`, Action `wp_login` (löst den Einzelabgleich samt Gruppenrollen aus), Filter
   `login_redirect`, Weiterleitung auf das geprüfte Ziel (`Sso::ziel()`). Ohne Ziel wie `wp-login.php`: Backend, ohne
   `edit_posts` das Profil, ohne `read` die Startseite. Die `sid` aus dem ID-Token wird am Benutzer (Meta
   `hbaes_entrasync_sso_sid`, höchstens 20) und in der neuen WordPress-Sitzung (`attach_session_information`, Schlüssel
   `hbaes_entrasync_sid`) gemerkt, dazu das Cookie `hbaes_entrasync_sso_sitzung` (Sitzungsende).

**Abmeldung** (Option `sso_abmelden`, Standard an):

- **WordPress → Microsoft:** Filter `logout_redirect` (Priorität 100). Nur wenn das Cookie `hbaes_entrasync_sso_sitzung`
  da ist (also per SSO angemeldet), geht es zu `/{mandant}/oauth2/v2.0/logout?post_logout_redirect_uri=…` und danach
  zurück auf `wp-login.php?loggedout=true` (`Sso::abmelde_ziel()`, als Redirect-URI eintragen). Der Host wird per
  `allowed_redirect_hosts` erlaubt. Passwort-Anmeldungen melden sich wie gewohnt ab.
- **Microsoft → WordPress (Front-Channel):** Microsoft ruft `wp-login.php?action=entrasync_abmelden&sid=…&iss=…`
  (`Sso::abmelde_uri()`) in einem iframe auf. `frontchannel_abmelden()` prüft `iss` (falls vorhanden, nur
  `login.microsoftonline.com`), sucht die Benutzer mit dieser `sid` und löscht nur die Sitzungen mit derselben `sid` aus
  `session_tokens`. Andere Sitzungen bleiben.

Fehler führen zurück auf `wp-login.php?entrasync_fehler=<code>` mit einem festen Text (`sso_status`, `sso_microsoft`,
`sso_token`, `sso_kein_konto`, `sso_deaktiviert`, `sso_nicht_verfuegbar`). Texte von Microsoft werden nie angezeigt.

Einrichtung in Entra ID: Redirect-URI und Redirect-URI nach Abmeldung (beide auf dem Tab *SSO*) unter
*Authentifizierung → Web* eintragen, die Front-Channel-Logout-URL im Feld dafür (nur HTTPS). Delegierte Berechtigungen
`openid`, `profile`, `email` (Standard, ohne Administratorzustimmung).

## E-Mail-Versand über Graph

Nur wenn `mail_aktiv` an ist, die Zugangsdaten vollständig sind und `mail_absender` eine gültige Adresse ist
(`Mailversand::aktiv()`). Benötigt `Mail.Send`, für Anhänge über 3 MB zusätzlich `Mail.ReadWrite`, beide per RBAC for
Applications als Exchange-Rolle nur für das Absenderpostfach (nicht in Entra ID erteilt).

1. **Einhängen:** Bei `pre_wp_mail` ersetzt `Mailversand::installieren()` die globale `$phpmailer` durch einen
   `GraphMailer` (bzw. setzt sie auf `null` zurück, wenn der Versand aus ist). Der Rückgabewert bleibt unverändert,
   `wp_mail()` läuft also normal weiter: Header, Empfänger, Inhalt, Zeichensatz, Anhänge, eingebettete Bilder und
   `phpmailer_init` anderer Plugins wie gewohnt.
2. **Versand:** `PHPMailer::send()` prüft die Nachricht (`preSend()`), dann ruft `GraphMailer::postSend()`
   `Mailversand::senden()` auf. Die Nachricht wird aus den Eigenschaften der Instanz gebaut und mit
   `POST /users/{mail_absender}/sendMail` verschickt (`saveToSentItems` = `mail_gesendete_speichern`).
3. **Absender:** `from` ist immer das Postfach. Name: `FromName`, aus „WordPress“ wird der Seitentitel (Exchange kann den
   Anzeigenamen des Postfachs verwenden). Weicht die From-Adresse vom Postfach ab und ist nicht der Standard
   `wordpress@…`, wird sie zum `replyTo`, sofern keins gesetzt ist.
4. **Immer CC/BCC:** Vor dem Bau der Nachricht ergänzt `Mailversand::immer_kopie()` die Adressen aus `mail_immer_cc`
   bzw. `mail_immer_bcc` über `addCC()`/`addBCC()`. PHPMailer überspringt Adressen, die schon Empfänger sind (To, Cc,
   Bcc). Die Kopien gelten für beide Verfahren und stehen im Mail-Protokoll.
5. **Inhalt:** `contentType` `HTML` bei `text/html`, sonst `Text`. To, Cc, Bcc und Reply-To aus PHPMailer. Eigene Header
   nur mit Präfix `X-` (`internetMessageHeaders`, Vorgabe von Graph). Anhänge als `fileAttachment`, eingebettete Bilder
   mit `isInline` und `contentId`. Bis 3 MB zusammen (`MAX_ANHAENGE_BYTES`, Graph lehnt Anfragen über 4 MB ab) in einer
   `sendMail`-Anfrage.
6. **Große Anhänge** (über 3 MB, zusammen höchstens 150 MB, `MAX_GESAMT_BYTES`), `GraphClient::mail_mit_upload_senden()`:
   Entwurf `POST /users/{postfach}/messages` ohne Anhänge, Anhänge unter 3 MB direkt
   (`POST /messages/{id}/attachments`), größere per `POST …/attachments/createUploadSession` und `PUT` in Teilen zu
   3,2 MB (`UPLOAD_TEIL`, Vielfaches von 320 KiB, mit `Content-Range`, ohne Token an die vorab berechtigte `uploadUrl`),
   dann `POST /messages/{id}/send`. Scheitert ein Schritt, wird der Entwurf gelöscht (`DELETE /messages/{id}`). Diese
   Mails liegen immer in *Gesendete Elemente*.
7. **Fehler:** `GraphFehler` oder zu große bzw. unlesbare Anhänge werden zu einer `PHPMailer\Exception`. `wp_mail()`
   liefert dann `false` und löst `wp_mail_failed` aus. Kein Rückfall auf `mail()`.
8. **Mail-Protokoll:** Jede Mail bekommt einen Eintrag in `hbaes_entrasync_mail_protokoll` (Status `gesendet` oder
   `fehler`, Verfahren `sendMail` oder `upload`, Empfänger, Betreff, Zahl und Größe der Anhänge, Dauer, Fehlertext), nie
   den Inhalt. Fehler vor dem Versand (z. B. ungültige Adresse) kommen über `wp_mail_failed` dazu („Vor dem Versand: …“),
   wenn der Versand über Graph aktiv ist. Die Testmail hat den Auslöser `test`, sonst `wp_mail`.
9. **Nicht zugestellt:** Scheitert `senden()`, speichert `Mailversand::ablage_packen()` die Mail im selben Eintrag (Spalte
   `inhalt`, verschlüsselt mit `Tresor`): die Graph-Nachricht ohne Anhänge, die Anhänge (zusammen bis 5 MB,
   `MAX_ABLAGE_BYTES`, sonst nur ihre Namen, dann nicht erneut sendbar) und `saveToSentItems`. Fehler vor dem Versand
   (`wp_mail_failed`) werden nicht gespeichert. Der Tab *Nicht zugestellt* listet die Einträge mit Inhalt. Die Ansicht
   (`admin-post.php?action=hbaes_entrasync_mail_ansehen`, Nonce, `manage_options`) ist ein eigenes Dokument im iframe
   des Popups mit strenger Content-Security-Policy, der HTML-Inhalt steht darin in einem iframe mit `sandbox=""`
   (keine Skripte, keine Formulare), eingebettete Bilder werden zu `data:`-URLs, externe Bilder nicht geladen.
   `erneut_senden()` schickt die gespeicherte Nachricht vom aktuellen Postfach (`sendMail` bzw. Upload-Session, scheitert
   Graph oder ist er aus, per SMTP, wenn eingerichtet), schreibt
   einen Eintrag mit Auslöser `erneut` und löscht bei Erfolg den Inhalt (Vermerk in der Meldung des alten Eintrags).
   `verwerfen()` löscht nur den Inhalt. Der tägliche Aufräum-Cron löscht Inhalte älter als 30 Tage
   (`MailProtokoll::ABLAGE_TAGE`), die Einträge bleiben 3 Monate.
10. **Automatische Wiederholung** (`mail_wiederholen`, Standard an): Ist der Fehler vorübergehend
    (`Mailversand::voruebergehend()`: 0 = Verbindung, 429, 500, 502, 503, 504 oder Abbruch wegen Drosselung) und der
    Inhalt vollständig gespeichert, setzt `senden()` `naechster_versuch` = jetzt + Abstand (`mail_wiederholen_minuten`,
    1–60, Standard 5) und plant den einmaligen Cron `hbaes_entrasync_mail_wiederholen` zum frühesten fälligen Versuch
    (`wiederholung_planen()`, auch nach jedem Lauf und im Aufräum-Cron). `wiederholen()` sendet fällige Mails über
    Graph (`gespeichert_senden()`), schreibt den ursprünglichen Eintrag fort (`versuche`, Meldung „Wiederholung n am …“,
    bei Erfolg Status `gesendet`, Inhalt `NULL`) und plant bei erneutem vorübergehendem Fehler den nächsten Versuch,
    bis `mail_wiederholungen` (1–5, Standard 3) erreicht ist. `wp_mail()` liefert für die ursprüngliche Mail trotzdem
    `false`.
11. **SMTP als Ausweichweg** (`smtp_aktiv`, `SmtpVersand`): Ohne geplante Wiederholung (dauerhafter Fehler, z. B.
    abgelaufenes Secret, oder Wiederholung aus) versucht `senden()` sofort SMTP, mit `smtp_sofort` auch bei
    vorübergehenden Fehlern (scheitert SMTP, bleibt die Wiederholung über Graph geplant). Klappt es, steht die Mail als
    `gesendet` mit Verfahren `smtp` und SMTP-Absender im Protokoll, `wp_mail()` liefert `true`. Sonst nach dem letzten
    gescheiterten Versuch in `wiederholen()`. Scheitert auch SMTP, bleibt die Mail im Tab *Nicht zugestellt* (Meldung
    mit beiden Fehlern). Ohne gespeicherte Anhänge (über 5 MB) gibt es keinen SMTP-Versand. Zertifikate werden
    geprüft, außer `smtp_alle_zertifikate` ist an (`verify_peer` und `verify_peer_name` aus). Die SMTP-Testmail
    (`Mailversand::smtp_testmail()`) geht direkt über `SmtpVersand`, ohne Graph, Auslöser `test`, Verfahren `smtp`.

`Mail.Send` als Anwendungsberechtigung erlaubt das Senden als jedes Postfach des Mandanten. Einschränken lässt sich das
nur in Exchange Online (RBAC for Applications bzw. Application Access Policy), nicht im Plugin.

## Übersetzungen

Quellsprache der Texte ist Deutsch, Textdomain `hbaes-entrasync`, `Domain Path: /languages`. Die Vorlage
`languages/hbaes-entrasync.pot` wird mit `studio wp i18n make-pot` erzeugt (siehe `CLAUDE.md`). Übersetzungen
(`hbaes-entrasync-<locale>.po/.mo`, vorhanden: `en_US`) lädt `load_plugin_textdomain()` bei `init`. Meldungen im Protokoll bleiben deutsch,
sie sind Daten und keine Oberfläche.

## Schutzmechanismen

| Risiko | Schutz |
|---|---|
| Administratoren sperren sich aus | Benutzer mit Rolle `administrator` oder Super-Admin werden nie deaktiviert. `administrator` ist als Standardrolle nicht erlaubt |
| Falsche Gruppe oder fehlende Berechtigung liefert 0 Benutzer | Dann gibt es keine Deaktivierung fehlender Benutzer, Status `teilweise` mit Hinweis |
| Parallele Läufe (Cron + Admin + CLI) | Sperre `hbaes_entrasync_sperre` über `add_option()` (atomar). Nach 15 Minuten gilt sie als verwaist und wird übernommen |
| Duplikate bei bestehenden Konten | Kontenzuordnung, E-Mail und optional Benutzername verknüpfen bestehende Konten. Ein schon verknüpftes Konto wird nie umgehängt, ein mehrdeutiger Benutzername nie zugeordnet |
| Anmeldung hängt von Graph ab | Der Einzelabgleich nach `wp_login` schluckt Graph-Fehler |
| Deaktivierte melden sich trotzdem an | `authenticate` (Priorität 100) und `wp_authenticate_application_password_errors` geben `WP_Error`, bestehende Sitzungen sind beendet, ohne Rolle gibt es keine Rechte |
| Deaktivierte melden sich nach der Deinstallation wieder an | `deaktivierte_sperren()`: zufälliges Passwort, E-Mail `deaktiviert-<ID>@entrasync.invalid` (kein „Passwort vergessen“), Sitzungen und Anwendungspasswörter gelöscht. Administratoren nie |
| Rollenzuordnung entzieht Rechte falsch | Nur zugeordnete Rollen und die Standardrolle werden verwaltet, `administrator` ist nicht zuordenbar, Administratoren werden übersprungen. Fehlen Mitgliederdaten, wird nichts entzogen |
| Drosselung durch Graph bricht den Lauf ab | Bis zu drei Wiederholungen mit `Retry-After` (höchstens 30 s). `sendMail` wird bei 504 nicht wiederholt (keine doppelten Mails) |
| Secret in der Datenbank | Die Konstante `HBAES_ENTRASYNC_CLIENT_SECRET` hat Vorrang, die Option hat Autoload aus, das Feld wird nie vorbelegt |
| Benutzer mit Inhalten oder nur vorübergehend Gesperrte werden gelöscht | Gelöscht werden nur verknüpfte Benutzer, die seit Ablauf der Löschfrist (1–365 Tage, Standard 30) deaktiviert sind, ohne Rolle, ohne Beiträge (alle Typen und Status) und ohne Kommentare, nur mit der Option `deaktivierte_loeschen` (standardmäßig aus). Administratoren nie. Tests sehen per Filter nur Objekt-IDs `aztest-…` |
| Abgleich löscht echte Rollen | Es werden nur Rollen mit dem Präfix `entra_` angefasst, leere Gruppenliste löscht nichts. Tests sehen per Filter nur `entra_aztest…` |
| Entra-Rollen schalten Rechte frei | Entra-Rollen werden ohne Capabilities angelegt, Rechte gibt es nur, wenn man sie selbst vergibt |
| Login-CSRF und Replay beim SSO | `state` im Cookie und in einem einmal verwendbaren Transient, `nonce` im ID-Token, PKCE (S256), Ziel nur über `wp_validate_redirect()` |
| Fremde App oder fremder Mandant beim SSO | `aud`, `iss` und (bei GUID-Mandant) `tid` werden geprüft, das Token kommt nur vom mandantenspezifischen Token-Endpunkt |
| SSO umgeht Filter | Neue Konten per SSO nur mit denselben Regeln wie beim Abgleich (Gruppe, White-/Blacklist, „Neue Benutzer anlegen“), deaktivierte Konten werden abgewiesen |
| Abgelaufenes oder widerrufenes Token | Bei HTTP 401 wird der Token-Transient gelöscht, der nächste Aufruf meldet sich neu an |
| Mail-Versand als beliebiges Postfach | Absender ist immer das eingestellte Postfach, fremde From-Adressen werden nur Reply-To. `Mail.Send` zusätzlich in Exchange Online auf das Postfach beschränken |
| SMTP-Passwort in der Datenbank | Nur verschlüsselt (`Tresor`), nie angezeigt oder protokolliert, Konstante `HBAES_ENTRASYNC_SMTP_PASSWORT` hat Vorrang |
| Doppelte Mails durch Wiederholung | Wiederholt werden nur Mails, die Graph abgelehnt hat (kein POST-Retry bei 504 im Client), je Eintrag höchstens `mail_wiederholungen` Versuche, nach Erfolg wird der Inhalt gelöscht |
| Mails gehen still verloren | Graph-Fehler machen `wp_mail()` zu `false` (`wp_mail_failed`), jede Mail steht im Mail-Protokoll (Empfänger, Betreff, kein Inhalt) |
| Halbe Mails bei großen Anhängen | Der Entwurf wird erst nach allen Anhängen gesendet und bei jedem Fehler gelöscht |
| Gespeicherte Mailinhalte in der Datenbank | Nur nicht zugestellte Mails, höchstens 30 Tage, verschlüsselt (AES-256-GCM, Schlüssel nicht in der Datenbank). Ansicht nur mit `manage_options` und Nonce, Inhalt ohne Skripte, Formulare und externe Bilder |
| Gefälschtes ID-Token | Signatur RS256 mit dem Schlüssel des Mandanten (JWKS), andere Algorithmen und unbekannte Schlüssel werden abgelehnt |
| Fremde beenden Sitzungen per Front-Channel-Logout | Nur mit der geheimen `sid` aus dem ID-Token, nur Sitzungen mit genau dieser `sid`, `iss` nur von `login.microsoftonline.com` |
| Lange Drosselung blockiert Cron oder Backend | Abbruch bei Retry-After über 30 s bzw. mehr als 60 s Wartezeit je Vorgang, Nachlauf per WP-Cron |

## Datenbank

### Grundsätze

- Ganzzahlen als `INT` (kein `BIGINT`), keine `UNSIGNED`-Attribute (`.claude/rules/database.md`).
- Feldnamen auf Deutsch.
- Zeitpunkte in **UTC** (`current_time( 'mysql', true )`). Die Anzeige im Backend rechnet mit `get_date_from_gmt()` um.
- Lokal läuft die Tabelle über die SQLite-Integration von Studio. Das Schema ist MariaDB-/MySQL-kompatibel (`dbDelta()`).
- Alle Abfragen mit dynamischen Werten laufen über `$wpdb->prepare()`, Tabellennamen über `%i`.

### hbaes_entrasync_protokoll

Ein Eintrag je Abgleich bzw. je geändertem Einzelabgleich.

| Feld | Typ | Bedeutung |
|---|---|---|
| `id` | `INT NOT NULL AUTO_INCREMENT` | Primärschlüssel |
| `zeitpunkt` | `DATETIME NOT NULL` | Ende des Laufs (UTC) |
| `ausloeser` | `VARCHAR(20) NOT NULL DEFAULT ''` | `cron`, `admin`, `cli`, `nachlauf`, `login`, `sso`, `test` (bis 1.5.0 auch `mail` für Versandfehler) |
| `status` | `VARCHAR(20) NOT NULL DEFAULT ''` | `erfolg`, `teilweise`, `fehler`, `uebersprungen` |
| `angelegt` | `INT NOT NULL DEFAULT 0` | Anzahl angelegter Benutzer |
| `aktualisiert` | `INT NOT NULL DEFAULT 0` | Anzahl aktualisierter Benutzer |
| `deaktiviert` | `INT NOT NULL DEFAULT 0` | Anzahl deaktivierter Benutzer |
| `reaktiviert` | `INT NOT NULL DEFAULT 0` | Anzahl reaktivierter Benutzer |
| `geloescht` | `INT NOT NULL DEFAULT 0` | Anzahl gelöschter Benutzer (deaktiviert, ohne Inhalte) |
| `unveraendert` | `INT NOT NULL DEFAULT 0` | Anzahl unveränderter Benutzer |
| `probelauf` | `TINYINT NOT NULL DEFAULT 0` | 1 = Probelauf, nichts geändert |
| `meldung` | `TEXT NULL` | Fehler, Hinweise, dann Einzelheiten, zeilenweise (max. 60 000 Bytes, `Protokoll::MAX_MELDUNG_BYTES`, sonst gekürzt mit „… (gekürzt)“) |

Indizes: `PRIMARY KEY (id)`, `KEY zeitpunkt (zeitpunkt)`.

#### Protokoll-Einzelheiten

Jeder Lauf sammelt Einzelheiten (`Synchronisierung::detail()`, Entra-Rollen aus `Gruppen`, Schlüssel `details`) und
schreibt sie nach Fehlern und Hinweisen in `meldung`, je Art eine Zeile „Art (Anzahl): Eintrag; Eintrag …“ (höchstens
`Synchronisierung::MAX_DETAILS` = 100 Einträge, sonst „… und n weitere“). Benutzer erscheinen mit ihrem Login, im
Probelauf neue Benutzer mit dem UPN.

| Art | Eintrag |
|---|---|
| `Angelegt` | Login (Probelauf: UPN) |
| `Reaktiviert` | Login |
| `Aktualisiert` | Login mit Grund: `Vorname`, `Nachname`, `Anzeigename`, `E-Mail`, `Profilfelder`, `Foto`, `Rollen` |
| `Deaktiviert` | Login mit Grund `(in Entra ID deaktiviert)` oder `(fehlt in Entra ID)` |
| `Standardrolle ergänzt` | `login: rolle` |
| `Rollen zugewiesen` / `Rollen entzogen` | `login: rolle, rolle` (Rollenzuordnung) |
| `Entra-Rollen zugewiesen` / `Entra-Rollen entzogen` | `login: Entra: Gruppe, …` |
| `Entra-Rollen angelegt` / `… umbenannt` / `… gelöscht` | Rollenname, beim Umbenennen `alt → neu` |

Gelöschte Benutzer stehen weiter als Hinweis „Gelöscht (…): login, …“. Backend-Hinweis und WP-CLI zeigen nur Fehler und
Hinweise, die Einzelheiten stehen nur im Protokoll.

Aufbewahrung: Der tägliche Cron `hbaes_entrasync_protokoll_aufraeumen` löscht Einträge, die älter als 3 Monate sind
(`Protokoll::AUFBEWAHRUNG_MONATE`). Er läuft unabhängig vom Sync-Intervall und wird bei `init` nachgeplant, falls er fehlt.
Einträge vor Schema-Version 3 haben bei `unveraendert` den Wert 0.

### hbaes_entrasync_mail_protokoll

Ein Eintrag je Mail über Graph (ab Version 1.6.0, Klasse `MailProtokoll`).

| Feld | Typ | Bedeutung |
|---|---|---|
| `id` | `INT NOT NULL AUTO_INCREMENT` | Primärschlüssel |
| `zeitpunkt` | `DATETIME NOT NULL` | Ende des Versands (UTC) |
| `ausloeser` | `VARCHAR(20) NOT NULL DEFAULT ''` | `wp_mail`, `test` (Testmail), `bericht` (Zusammenfassung) oder `erneut` (erneut gesendete Mail) |
| `status` | `VARCHAR(20) NOT NULL DEFAULT ''` | `gesendet`, `fehler` |
| `verfahren` | `VARCHAR(20) NOT NULL DEFAULT ''` | `sendMail`, `upload` (Entwurf mit Upload-Session), `smtp` (Ausweichweg) bzw. leer bei Fehlern vor dem Versand |
| `absender` | `VARCHAR(190) NOT NULL DEFAULT ''` | Absenderpostfach |
| `empfaenger` | `TEXT NULL` | Empfänger, dazu `Cc: …` und `Bcc: …` |
| `betreff` | `VARCHAR(255) NOT NULL DEFAULT ''` | Betreff (gekürzt) |
| `anhaenge` | `INT NOT NULL DEFAULT 0` | Anzahl der Anhänge (inkl. eingebetteter Bilder) |
| `groesse` | `INT NOT NULL DEFAULT 0` | Größe aller Anhänge in Bytes |
| `dauer_ms` | `INT NOT NULL DEFAULT 0` | Dauer des Versands in Millisekunden |
| `meldung` | `TEXT NULL` | Fehlertext bzw. Hinweis, nie der Inhalt |
| `versuche` | `INT NOT NULL DEFAULT 0` | Anzahl automatischer Wiederholungen |
| `naechster_versuch` | `DATETIME NULL` | Nächste automatische Wiederholung (UTC), `NULL` = keine |
| `inhalt` | `LONGTEXT NULL` | Nur bei nicht zugestellten Mails: Nachricht und Anhänge als JSON, komprimiert und verschlüsselt (`Tresor`). Nach 30 Tagen, nach erneutem Senden oder Verwerfen `NULL` |

Indizes: `PRIMARY KEY (id)`, `KEY zeitpunkt (zeitpunkt)`, `KEY naechster_versuch (naechster_versuch)`. Aufbewahrung wie beim Abgleichsprotokoll (3 Monate, derselbe
tägliche Cron).

### Benutzer-Metadaten

| Meta-Schlüssel | Wert | Gesetzt bei |
|---|---|---|
| `hbaes_entrasync_objekt_id` | Entra-Objekt-ID (GUID) | Anlegen oder Verknüpfen über die E-Mail |
| `hbaes_entrasync_deaktiviert` | `1` | Deaktivieren (gelöscht beim Reaktivieren) |
| `hbaes_entrasync_deaktiviert_seit` | Unix-Zeit der Deaktivierung | Deaktivieren bzw. erster Löschlauf bei Altbestand (gelöscht beim Reaktivieren) |
| `hbaes_entrasync_vorherige_rollen` | Array der Rollen-Slugs | Deaktivieren (gelöscht beim Reaktivieren) |
| `hbaes_entrasync_<feld>` | Text (11 Profilfelder, siehe oben) | Abgleich aktiver Benutzer, leer → gelöscht |
| `hbaes_entrasync_foto` | Pfad relativ zum Upload-Basisordner | Foto gespeichert (gelöscht, wenn es in Entra ID fehlt) |
| `hbaes_entrasync_foto_etag` | ETag aus Graph | wie `hbaes_entrasync_foto` |
| `hbaes_entrasync_foto_geprueft` | Unix-Zeit der letzten Foto-Prüfung | jede Foto-Prüfung (nicht im Probelauf) |
| `hbaes_entrasync_sso_sid` | `sid` von Microsoft (mehrfach, höchstens 20) | SSO-Anmeldung mit `sid`, gelöscht beim Front-Channel-Logout |
| `session_tokens` (Kern) | Schlüssel `hbaes_entrasync_sid` je Sitzung | SSO-Anmeldung (`attach_session_information`) |
| `hbaes_entrasync_gesperrt_objekt_id` | Entra-Objekt-ID | Deinstallation (`deaktivierte_sperren()`), **bleibt nach der Deinstallation**, gelöscht beim Wiederherstellen |
| `hbaes_entrasync_gesperrt_email` | Ursprüngliche E-Mail-Adresse | wie oben |
| `hbaes_entrasync_gesperrt_rollen` | Gemerkte Rollen (Array) | wie oben |
| `hbaes_entrasync_gesperrt_seit` | Unix-Zeit der Deaktivierung | wie oben |

### Profilfotos (Dateien)

- Ordner: `wp-content/uploads/hbaes-entrasync/fotos/` mit einer `index.php` gegen Verzeichnisauflistung.
- Dateiname: `<Benutzer-ID>-<20 Zufallszeichen>.<jpg|png|gif|webp|avif>`. Die URL ist öffentlich, damit der Avatar
  überall angezeigt werden kann, soll aber nicht über die Benutzer-ID erratbar sein.
- Je Benutzer gibt es genau eine Datei. Ein neues Foto bekommt einen neuen Namen, so veralten auch Browser-Caches nicht.
- Beim Löschen eines WordPress-Benutzers (`delete_user`) wird sein Foto mitgelöscht.

### Optionen und Transients

| Name | Art | Inhalt |
|---|---|---|
| `hbaes_entrasync_einstellungen` | Option (Autoload aus) | Einstellungen als Array, siehe [api-spec.md](api-spec.md#optionen) |
| `hbaes_entrasync_schema_version` | Option | Installierte Schema-Version |
| `hbaes_entrasync_migriert` | Option (Autoload aus) | Version, mit der die Daten aus 1.x übernommen wurden (`Migration`) |
| `hbaes_entrasync_alt_deaktiviert` | Option (Autoload aus) | Merker für den einmaligen Hinweis, dass eine aktive 1.x deaktiviert wurde (`Migration::hinweis()`) |
| `hbaes_entrasync_sperre` | Option (Autoload aus) | Unix-Zeit des Sperrbeginns, existiert nur während eines Laufs |
| `hbaes_entrasync_token_<md5(mandant\|client)>` | Transient | Graph-Zugriffstoken, Laufzeit `expires_in − 120 s` (mind. 60 s) |
| `hbaes_entrasync_ergebnis_<user_id>` | Transient (60 s) | Ergebnis des letzten Button-Laufs für den Hinweis im Backend |
| `hbaes_entrasync_sso_<state>` | Transient (10 min) | SSO: nonce, PKCE-Verifier und Ziel, beim Rückruf gelöscht |
| `hbaes_entrasync_testmail_<user_id>` | Transient (60 s) | Ergebnis der Testmail für den Hinweis auf dem Tab *E-Mail* |
| `hbaes_entrasync_gruppenliste` | Transient (1 h, leer 5 min) | Gruppen aus Entra ID (Objekt-ID → Name) für die Auswahl der Rollenzuordnung |
| `hbaes_entrasync_sso` | Cookie (10 min) | SSO: state, bindet den Rückruf an den Browser |
| `hbaes_entrasync_sso_sitzung` | Cookie (Sitzung) | SSO: per Microsoft angemeldet, Abmeldung auch bei Microsoft |
| `hbaes_entrasync_jwks_<md5(mandant)>` | Transient (1 Tag) | Signaturschlüssel des Mandanten (kid → PEM) |
| `hbaes_entrasync_secret_<md5(mandant\|client)>` | Transient (2 Tage, nach 1 Tag neu abgefragt) | Secrets der App (`name`, `hinweis`, `start`, `ende`), Fehlertext, Zeitpunkt. Gelöscht beim Speichern der Einstellungen |
| `hbaes_entrasync_secret_erinnert` | Option (Autoload aus) | Datum (JJJJ-MM-TT, Zeitzone der Site) der letzten Erinnerungsmail zum Secret-Ablauf, nur gesetzt, wenn der Versand klappte |
| `hbaes_entrasync_nachlauf` | Cron (einmalig) | Nachlauf nach Drosselung |
| `hbaes_entrasync_nachlauf_gruppen` | Cron (einmalig) | Nachlauf nach Drosselung im reinen Gruppenabgleich |
| `hbaes_entrasync_nachlauf_benutzer` | Cron (einmalig, Argument Benutzer-ID) | Einzelabgleich nach Drosselung bei der Anmeldung |
| `hbaes_entrasync_bericht` | Cron (täglich bzw. wöchentlich) | Zusammenfassung per E-Mail, nur bei `bericht_intervall` ≠ `aus` |
| `hbaes_entrasync_mail_wiederholen` | Cron (einmalig) | Nächste fällige automatische Wiederholung einer nicht zugestellten Mail |

### Schema-Versionen

| Version | Änderung |
|---|---|
| 1 | Tabelle `hbaes_entrasync_protokoll` |
| 2 | Spalte `geloescht` (Version 1.2.0) |
| 3 | Spalte `unveraendert` (Version 1.4.0) |
| 4 | Tabelle `hbaes_entrasync_mail_protokoll` (Version 1.6.0) |
| 5 | Spalte `inhalt` im Mail-Protokoll (Version 1.19.0) |
| 6 | Spalten `versuche` und `naechster_versuch` im Mail-Protokoll (Version 1.20.0) |
| 7 | Tabellen umbenannt von `hbaes_azuresync_…` in `hbaes_entrasync_…` (Version 2.0.0, `Migration`) |

Bei jeder Schemaänderung muss `Protokoll::SCHEMA_VERSION` erhöht werden. Bei `plugins_loaded` wird sie mit der Option
`hbaes_entrasync_schema_version` verglichen und `dbDelta()` nachgezogen, weil der Aktivierungs-Hook bei Updates nicht läuft.

## Lebenszyklus des Plugins

Das Plugin setzt **Members** voraus (Header `Requires Plugins: members`, ab WordPress 6.5). WordPress verhindert das
Aktivieren ohne Members und das Deaktivieren von Members, solange Sync for Microsoft Entra ID aktiv ist. Im Code wird Members nicht
aufgerufen: Die Entra-Rollen sind normale WordPress-Rollen. Members macht sie im Profil als mehrere Rollen sichtbar und
bearbeitbar und vergibt Rechte an sie.

| Ereignis | Wirkung |
|---|---|
| Update von 1.x („Azure-Sync“) | `Migration::bei_bedarf()` (Aktivierung und `plugins_loaded`, Priorität 5, einmal je Site, Merker `hbaes_entrasync_migriert`). Vorher wird eine aktive 1.x (`hbaes-azuresync/hbaes-azuresync.php`, auch netzwerkweit) still mit `deactivate_plugins()` deaktiviert, ohne ihren Deaktivierungs-Hook (der die zu übernehmenden Crons löschen würde); Hinweis einmal per `admin_notices` (Merker `hbaes_entrasync_alt_deaktiviert`). Bei `plugins_loaded` folgt die Migration dann erst im nächsten Aufruf, weil die 1.x in diesem noch geladen ist; bei der Aktivierung sofort. Die Migration: Optionen `hbaes_azuresync_*` umbenennen (Transients und alte Schema-Version löschen), Cron-Ereignisse umhängen, Rollen `azure_…`/„Azure: …“ in `entra_…`/„Entra: …“ umbenennen, Metas umbenennen, `"azure_` in Capabilities und gemerkten Rollen ersetzen, Fotopfad und `sid` in `session_tokens` anpassen, Sperradressen `@azuresync.invalid` → `@entrasync.invalid`, Block-Markup in `post_content`, Fotoordner umbenennen, alten Eintrag aus `active_plugins` entfernen. Tabellen: neu per `dbDelta()`, Zeilen per `INSERT … SELECT`, alte löschen (die SQLite-Integration kennt kein `RENAME TABLE`). Alte und neue Präfixe sind gleich lang, serialisierte Werte bleiben gültig. Hat eine neue Tabelle schon Einträge, bleibt die alte stehen und der Merker wird nicht gesetzt. Der Schlüssel des `Tresor` wird weiter aus `hbaes-azuresync-tresor` abgeleitet, damit gespeicherte Inhalte lesbar bleiben |
| Aktivierung | Beide Tabellen anlegen, Option ohne Autoload anlegen, Cron je nach Intervall und täglichen Aufräum-Cron planen |
| `plugins_loaded` | Schema-Version prüfen, ggf. `dbDelta()` |
| Einstellungen gespeichert | `cron_planen()`: Cron mit neuem Intervall neu planen oder entfernen (`aus`) |
| Deaktivierung | Alle Crons (Abgleich, Aufräumen, Nachläufe, Zusammenfassung, Mail-Wiederholung) entfernen, alle Daten bleiben |
| Deinstallation (`uninstall.php`) | Alle Crons, Token-, JWKS- und Secret-Transient, beide Tabellen, Optionen, alle Benutzer-Metas des Plugins, den Fotoordner und alle Entra-Rollen löschen. **Die WP-Benutzer bleiben bestehen**, außer mit der Option `deaktivierte_loeschen`: Dann werden seit Ablauf der Löschfrist deaktivierte Benutzer ohne Inhalte vorher gelöscht. Übrige deaktivierte Benutzer werden gesperrt (`deaktivierte_sperren()`: zufälliges Passwort, E-Mail `deaktiviert-<ID>@entrasync.invalid`, keine Sitzungen und Anwendungspasswörter), weil die Anmeldesperre des Plugins wegfällt. Sie behalten die Metas `hbaes_entrasync_gesperrt_*` (Spur) |
| Neuinstallation | Der Abgleich findet gesperrte Benutzer über `hbaes_entrasync_gesperrt_objekt_id` (`Synchronisierung::gesperrte()`) und stellt sie wieder her (`wiederherstellen()`): Objekt-ID, ursprüngliche E-Mail (nur wenn noch `deaktiviert-<ID>@entrasync.invalid` gesetzt und frei), Deaktivierung mit Zeitpunkt und gemerkten Rollen. Danach gilt die normale Entscheidung (reaktivieren, wenn aktiv). Detail „Wiederhergestellt“ |
| Entsperren ohne Plugin | `werkzeuge/entsperren.php` per `wp eval-file` (nur WP-CLI, nicht bei aktivem Plugin): ursprüngliche E-Mail (nur wenn noch die Sperradresse gesetzt und die Adresse frei ist), gemerkte Rollen ohne `entra_…` und `administrator` (sonst `default_role`), Metas `hbaes_entrasync_gesperrt_*` löschen, optional `retrieve_password()`. Gleiche Meta-Schlüssel wie `Synchronisierung::META_GESPERRT_*` (geprüft in `test_entsperren.php`) |
