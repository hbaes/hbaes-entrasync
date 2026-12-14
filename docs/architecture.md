# Architektur

Technische Übersicht über das Plugin „Azure-Sync“ mit dem vollständigen Datenbankschema.
Stand: Version 1.0.0, Schema-Version 1. Die Schnittstellen stehen in [api-spec.md](api-spec.md).

## Inhalt

1. [Überblick](#überblick)
2. [Klassen](#klassen)
3. [Ablauf eines Abgleichs](#ablauf-eines-abgleichs)
4. [Zuordnung und Zustände eines Benutzers](#zuordnung-und-zustände-eines-benutzers)
5. [Schutzmechanismen](#schutzmechanismen)
6. [Datenbank](#datenbank)
   - [Grundsätze](#grundsätze)
   - [hbaes_azuresync_protokoll](#hbaes_azuresync_protokoll)
   - [Benutzer-Metadaten](#benutzer-metadaten)
   - [Profilfotos (Dateien)](#profilfotos-dateien)
   - [Optionen und Transients](#optionen-und-transients)
   - [Schema-Versionen](#schema-versionen)
7. [Lebenszyklus des Plugins](#lebenszyklus-des-plugins)

## Überblick

Das Plugin liest Benutzer aus Microsoft Entra ID (Azure AD) über Microsoft Graph und gleicht sie mit den
WordPress-Benutzern ab. Die Richtung ist **einseitig**: Entra ID ist die Quelle, nach Entra ID wird nie geschrieben.

```
 Auslöser                         Dienste                                 Daten
┌──────────────────────┐
│ WP-Cron              │──┐
│ Admin (admin-post)   │──┤      ┌──────────────────┐   ┌─────────────┐   ┌───────────────────────────┐
│ WP-CLI (azuresync)   │──┼────▶ │ Synchronisierung │──▶│ GraphClient │──▶│ Microsoft Graph (HTTPS)   │
│ wp_login (Ereignisse)│──┘      └──────────────────┘   └─────────────┘   └───────────────────────────┘
└──────────────────────┘                │   │                │
                                        │   │                └──▶ Transient (Token)
                                        │   └──▶ Protokoll ──▶ {prefix}hbaes_azuresync_protokoll
                                        ├──▶ wp_users / wp_usermeta (Benutzer, Rollen, Verknüpfung, Profilfelder)
                                        └──▶ Profilfoto ──▶ uploads/hbaes-azuresync/fotos/ ──▶ get_avatar()
```

## Klassen

PSR-4 unter `src/`, Namespace `Hbaes\AzureSync\`. Eigener Autoloader in `src/autoload.php` (kein Composer zur Laufzeit).

| Klasse | Aufgabe |
|---|---|
| `Plugin` | Singleton. Erzeugt alle Dienste per Konstruktor-Injektion und stellt sie als `readonly`-Eigenschaften bereit. `starten()` registriert die Hooks, dazu kommen `aktivieren()`, `deaktivieren()`, `cron_planen()` und `deinstallieren()` |
| `Einstellungen` | Liest die Option `hbaes_azuresync_einstellungen` (mit Standardwerten). `bereinigen()` ist der Sanitize-Callback. Das Secret kommt aus der Konstante oder aus der Option |
| `GraphClient` | Client-Credentials-Flow, Token-Cache, `benutzer_abrufen()` (mit Paging, Manager per `$expand`), `benutzer_holen()`, `foto_etag()`, `foto_laden()`, `normalisieren()` |
| `GraphFehler` | `RuntimeException` für Anmelde-, Verbindungs- und API-Fehler. Code = HTTP-Status (0 bei Verbindungsfehlern) |
| `Synchronisierung` | Vollständiger Abgleich (`ausfuehren()`), Einzelabgleich (`benutzer_aktualisieren()`), Sperre |
| `Protokoll` | Schema per `dbDelta()`, Einträge schreiben, lesen und aufräumen |
| `Profilfelder` | Zusätzliche Felder (Telefon, Mobiltelefon, Position, Abteilung, Adresse, Manager) als Benutzer-Metas speichern. Schreibgeschützter Abschnitt „Microsoft Entra ID“ im Benutzerprofil (nur Backend) |
| `Profilfoto` | Profilfoto bei geändertem ETag laden, prüfen, auf 256×256 zuschneiden und speichern. Avatar über `pre_get_avatar_data`, Aufräumen bei `delete_user` |
| `Gruppen` | Alle Entra-Gruppen als Rollen `azure_<Objekt-ID>` / „Azure: <Gruppenname>“ ohne Rechte. Zuweisung an verknüpfte Benutzer (transitiv) zusätzlich zur Hauptrolle, Rollen gelöschter Gruppen entfernen |
| `Ereignisse` | Anmeldesperre (`authenticate`) und Abgleich nach `wp_login` |
| `Cli` | WP-CLI-Befehl `azuresync` |
| `Muster` | White-/Blacklists: Mustervergleich mit `*`/`%`, `zugelassen()`, Bereinigung der Listen |
| `Admin\Einstellungsseite` | *Einstellungen → Azure-Sync* mit den Tabs Konfiguration, Synchronisierung (Formular über die Settings API, Buttons) und Protokoll. Wird nur bei `is_admin()` geladen |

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
6. **Gruppen als Rollen** (nur wenn `gruppen_als_rollen` aktiv ist), siehe [Gruppen als Rollen](#gruppen-als-rollen).
   Ein Graph-Fehler hier macht den Lauf nur `teilweise`, der Benutzerabgleich bleibt gültig.
7. **Status bestimmen**: `erfolg`, `teilweise` (Fehler bei einzelnen Benutzern) oder `fehler` (`GraphFehler`, nichts
   geändert).
8. **Sperre lösen** (`finally`), **Protokolleintrag schreiben** und die Action `hbaes_azuresync_abgeschlossen` auslösen.

Im **Probelauf** laufen alle Schritte, nur ohne Schreibzugriffe auf Benutzer. Die Zähler zeigen, was passieren würde.

`benutzer_aktualisieren( $benutzer, $ausloeser )` gleicht nur einen bereits verknüpften Benutzer ab (über
`GET /users/{id}`). Graph-Fehler werden geschluckt. Bei 404 wird der Benutzer deaktiviert, wenn `fehlende_deaktivieren`
aktiv ist. Ein Protokolleintrag entsteht nur, wenn sich etwas geändert hat.

## Zuordnung und Zustände eines Benutzers

**Zuordnung** eines Entra-Eintrags zu einem WP-Benutzer:

1. über das Meta `hbaes_azuresync_objekt_id` = Entra-Objekt-ID,
2. sonst über die **Kontenzuordnung** aus den Einstellungen (`wp-benutzername = UPN, E-Mail oder Objekt-ID`),
3. sonst über die E-Mail-Adresse,
4. sonst (nur mit Option `login_zuordnen`) über den Benutzernamen: WP-Login = UPN oder Teil des UPN vor dem @. Passen
   zwei verschiedene Konten, wird keines zugeordnet.

Verknüpft wird in 2–4 nur, wenn der WP-Benutzer noch keine Objekt-ID hat. Die Objekt-ID wird dann gespeichert (nicht im
Probelauf). Ab dann gilt das Konto als verknüpft: Name, E-Mail, Profilfelder und Gruppenrollen kommen aus Entra ID, die
vorhandenen Rollen bleiben.

**Entscheidung** je Eintrag (Rückgabewert = Zähler im Ergebnis):

| WP-Benutzer gefunden? | Entra `accountEnabled` | WP deaktiviert? | Aktion |
|---|---|---|---|
| nein | `false` | – | `unveraendert` (wird nicht angelegt) |
| nein | `true` | – | `angelegt`. Ohne gültige E-Mail gibt es einen Fehler. Ist `benutzer_anlegen` aus: `unveraendert` plus Hinweis „nicht angelegt“ |
| ja | `false` | nein | `deaktiviert` (Administratoren: `unveraendert`) |
| ja | `false` | ja | `unveraendert` |
| ja | `true` | ja | `reaktiviert` (Profil, Profilfelder und Foto werden zusätzlich aktualisiert) |
| ja | `true` | nein | `aktualisiert`, wenn sich Name, E-Mail, ein Profilfeld oder das Foto unterscheidet, sonst `unveraendert` |

**Anlegen**: Login aus dem UPN (`sanitize_user( …, true )`, max. 55 Zeichen, bei Kollision `-2`, `-3` …), zufälliges
Passwort mit 32 Zeichen, Rolle = `standardrolle`. Es wird keine E-Mail verschickt.

**Profil**: `first_name` ← `givenName`, `last_name` ← `surname`, `display_name` ← `displayName` (nur wenn nicht leer),
`user_email` ← `mail` bzw. UPN (nur wenn gültig und nicht von einem anderen Benutzer belegt). Die Benachrichtigung
„E-Mail geändert“ ist während des Abgleichs abgeschaltet.

**Profilfelder** (bei jedem Abgleich aktiver Benutzer, auch direkt nach dem Anlegen). Leere Werte in Entra ID löschen das
Meta:

| Entra ID (Graph) | Feld | Meta-Schlüssel |
|---|---|---|
| `jobTitle` | Position | `hbaes_azuresync_position` |
| `department` | Abteilung | `hbaes_azuresync_abteilung` |
| `businessPhones` (alle, mit „, “ verbunden) | Telefon | `hbaes_azuresync_telefon` |
| `mobilePhone` | Mobiltelefon | `hbaes_azuresync_mobiltelefon` |
| `streetAddress` | Straße | `hbaes_azuresync_strasse` |
| `postalCode` | PLZ | `hbaes_azuresync_plz` |
| `city` | Ort | `hbaes_azuresync_ort` |
| `state` | Bundesland | `hbaes_azuresync_bundesland` |
| `country` | Land | `hbaes_azuresync_land` |
| `manager.id` | Manager (Objekt-ID) | `hbaes_azuresync_manager_objekt_id` |
| `manager.displayName` | Manager | `hbaes_azuresync_manager_name` |

Der Manager wird als Objekt-ID gespeichert, nicht als WordPress-ID. Sein WordPress-Konto wird erst bei der Anzeige über
`hbaes_azuresync_objekt_id` gesucht. So ist es egal, in welcher Reihenfolge Benutzer und Manager angelegt werden.

**Profilfoto** (nur wenn `profilfoto_uebernehmen` aktiv ist):

1. `GET /users/{id}/photo` liefert das ETag (`@odata.mediaEtag`). 404 (`ImageNotFound`) heißt „kein Foto“: Ein
   vorhandenes Foto wird dann gelöscht.
2. Ist das ETag gleich dem gespeicherten und die Datei vorhanden, passiert nichts. So kommt je Benutzer und Lauf nur eine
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

**Deaktivieren**: Rollen in `hbaes_azuresync_vorherige_rollen` merken, alle Rollen entziehen, `hbaes_azuresync_deaktiviert`
= 1 setzen und alle Sitzungen beenden (`WP_Session_Tokens::destroy_all()`).

**Reaktivieren**: Die gemerkten Rollen werden wiederhergestellt, ohne gemerkte Rollen gilt die `standardrolle`. Danach
werden beide Metas gelöscht.

## Gruppen als Rollen

1. `GET /groups` liefert alle Gruppen (Sicherheitsgruppen, Microsoft-365-Gruppen, Verteilerlisten).
2. Je Gruppe liefert `GET /groups/{id}/transitiveMembers/microsoft.graph.user` die Objekt-IDs der Mitglieder, auch die
   aus verschachtelten Gruppen. Mitglieder ohne WordPress-Konto werden ignoriert.
3. Je Gruppe gibt es eine Rolle mit dem Slug `azure_<Objekt-ID ohne Bindestriche>` und dem Namen „Azure: <Gruppenname>“,
   **ohne Capabilities**. Wird die Gruppe umbenannt, ändert sich nur der Name (direkt in `wp_user_roles`, WordPress hat
   dafür keine API), der Slug bleibt.
4. Verknüpfte, nicht deaktivierte Benutzer bekommen ihre Azure-Rollen **zusätzlich** zur Hauptrolle, fehlende werden
   entzogen. Rollen ohne Präfix `azure_` werden nie verändert.
5. Rollen, deren Gruppe es nicht mehr gibt, werden allen Benutzern entzogen und gelöscht. Liefert Graph keine Gruppen,
   passiert nichts (Warnung, Status `teilweise`).

Kosten: eine Abfrage für die Gruppenliste plus eine je Gruppe (plus Paging).

**Nur Gruppenabgleich** (`Synchronisierung::gruppen_ausfuehren()`, Button bzw. `studio wp azuresync gruppen`): dieselben
Schritte 1–5 für die vorhandenen, verknüpften Benutzer, ohne Benutzerabfrage. Es werden keine Benutzer angelegt,
aktualisiert oder deaktiviert. Gleiche Sperre wie der vollständige Abgleich, ein Protokolleintrag mit dem Hinweis
„Nur Gruppenabgleich.“.

**Bei der Anmeldung** (Einzelabgleich, wenn `gruppen_als_rollen` aktiv ist): `GET /users/{id}/transitiveMemberOf/microsoft.graph.group`
liefert die Gruppen des Benutzers (eine Abfrage plus Paging). Nach der Gruppen-White-/Blacklist werden fehlende
Azure-Rollen angelegt und zugewiesen und nicht mehr passende entzogen. Umbenannt oder gelöscht werden Rollen nur beim
vollständigen bzw. Gruppenabgleich. Graph-Fehler werden geschluckt.

Mehrere Rollen je Benutzer zeigt der WordPress-Kern nicht an. Speichert man ein Profil über den Kern-Dialog mit nur
einer Rollenauswahl, gehen die Azure-Rollen bis zum nächsten Abgleich verloren. Das Members-Plugin zeigt alle Rollen als
Checkboxen an. Rechte für Azure-Rollen vergibt man dort.

## Schutzmechanismen

| Risiko | Schutz |
|---|---|
| Administratoren sperren sich aus | Benutzer mit Rolle `administrator` oder Super-Admin werden nie deaktiviert. `administrator` ist als Standardrolle nicht erlaubt |
| Falsche Gruppe oder fehlende Berechtigung liefert 0 Benutzer | Dann gibt es keine Deaktivierung fehlender Benutzer, Status `teilweise` mit Hinweis |
| Parallele Läufe (Cron + Admin + CLI) | Sperre `hbaes_azuresync_sperre` über `add_option()` (atomar). Nach 15 Minuten gilt sie als verwaist und wird übernommen |
| Duplikate bei bestehenden Konten | Kontenzuordnung, E-Mail und optional Benutzername verknüpfen bestehende Konten. Ein schon verknüpftes Konto wird nie umgehängt, ein mehrdeutiger Benutzername nie zugeordnet |
| Anmeldung hängt von Graph ab | Der Einzelabgleich nach `wp_login` schluckt Graph-Fehler |
| Deaktivierte melden sich trotzdem an | `authenticate` (Priorität 100) gibt `WP_Error`, bestehende Sitzungen sind beendet, ohne Rolle gibt es keine Rechte |
| Secret in der Datenbank | Die Konstante `HBAES_AZURESYNC_CLIENT_SECRET` hat Vorrang, die Option hat Autoload aus, das Feld wird nie vorbelegt |
| Abgleich löscht echte Rollen | Es werden nur Rollen mit dem Präfix `azure_` angefasst, leere Gruppenliste löscht nichts. Tests sehen per Filter nur `azure_aztest…` |
| Azure-Rollen schalten Rechte frei | Azure-Rollen werden ohne Capabilities angelegt, Rechte gibt es nur, wenn man sie selbst vergibt |
| Abgelaufenes oder widerrufenes Token | Bei HTTP 401 wird der Token-Transient gelöscht, der nächste Aufruf meldet sich neu an |

## Datenbank

### Grundsätze

- Ganzzahlen als `INT` (kein `BIGINT`), keine `UNSIGNED`-Attribute (`.claude/rules/database.md`).
- Feldnamen auf Deutsch.
- Zeitpunkte in **UTC** (`current_time( 'mysql', true )`). Die Anzeige im Backend rechnet mit `get_date_from_gmt()` um.
- Lokal läuft die Tabelle über die SQLite-Integration von Studio. Das Schema ist MariaDB-/MySQL-kompatibel (`dbDelta()`).
- Alle Abfragen mit dynamischen Werten laufen über `$wpdb->prepare()`, Tabellennamen über `%i`.

### hbaes_azuresync_protokoll

Ein Eintrag je Abgleich bzw. je geändertem Einzelabgleich.

| Feld | Typ | Bedeutung |
|---|---|---|
| `id` | `INT NOT NULL AUTO_INCREMENT` | Primärschlüssel |
| `zeitpunkt` | `DATETIME NOT NULL` | Ende des Laufs (UTC) |
| `ausloeser` | `VARCHAR(20) NOT NULL DEFAULT ''` | `cron`, `admin`, `cli`, `login`, `test` |
| `status` | `VARCHAR(20) NOT NULL DEFAULT ''` | `erfolg`, `teilweise`, `fehler`, `uebersprungen` |
| `angelegt` | `INT NOT NULL DEFAULT 0` | Anzahl angelegter Benutzer |
| `aktualisiert` | `INT NOT NULL DEFAULT 0` | Anzahl aktualisierter Benutzer |
| `deaktiviert` | `INT NOT NULL DEFAULT 0` | Anzahl deaktivierter Benutzer |
| `reaktiviert` | `INT NOT NULL DEFAULT 0` | Anzahl reaktivierter Benutzer |
| `probelauf` | `TINYINT NOT NULL DEFAULT 0` | 1 = Probelauf, nichts geändert |
| `meldung` | `TEXT NULL` | Fehler bzw. Hinweise, zeilenweise (max. 10 000 Zeichen) |

Indizes: `PRIMARY KEY (id)`, `KEY zeitpunkt (zeitpunkt)`.

Aufbewahrung: Der tägliche Cron `hbaes_azuresync_protokoll_aufraeumen` löscht Einträge, die älter als 3 Monate sind
(`Protokoll::AUFBEWAHRUNG_MONATE`). Er läuft unabhängig vom Sync-Intervall und wird bei `init` nachgeplant, falls er fehlt.
Die Zahl der unveränderten Benutzer wird nicht gespeichert.

### Benutzer-Metadaten

| Meta-Schlüssel | Wert | Gesetzt bei |
|---|---|---|
| `hbaes_azuresync_objekt_id` | Entra-Objekt-ID (GUID) | Anlegen oder Verknüpfen über die E-Mail |
| `hbaes_azuresync_deaktiviert` | `1` | Deaktivieren (gelöscht beim Reaktivieren) |
| `hbaes_azuresync_vorherige_rollen` | Array der Rollen-Slugs | Deaktivieren (gelöscht beim Reaktivieren) |
| `hbaes_azuresync_<feld>` | Text (11 Profilfelder, siehe oben) | Abgleich aktiver Benutzer, leer → gelöscht |
| `hbaes_azuresync_foto` | Pfad relativ zum Upload-Basisordner | Foto gespeichert (gelöscht, wenn es in Entra ID fehlt) |
| `hbaes_azuresync_foto_etag` | ETag aus Graph | wie `hbaes_azuresync_foto` |

### Profilfotos (Dateien)

- Ordner: `wp-content/uploads/hbaes-azuresync/fotos/` mit einer `index.php` gegen Verzeichnisauflistung.
- Dateiname: `<Benutzer-ID>-<20 Zufallszeichen>.<jpg|png|gif|webp|avif>`. Die URL ist öffentlich, damit der Avatar
  überall angezeigt werden kann, soll aber nicht über die Benutzer-ID erratbar sein.
- Je Benutzer gibt es genau eine Datei. Ein neues Foto bekommt einen neuen Namen, so veralten auch Browser-Caches nicht.
- Beim Löschen eines WordPress-Benutzers (`delete_user`) wird sein Foto mitgelöscht.

### Optionen und Transients

| Name | Art | Inhalt |
|---|---|---|
| `hbaes_azuresync_einstellungen` | Option (Autoload aus) | Einstellungen als Array, siehe [api-spec.md](api-spec.md#optionen) |
| `hbaes_azuresync_schema_version` | Option | Installierte Schema-Version |
| `hbaes_azuresync_sperre` | Option (Autoload aus) | Unix-Zeit des Sperrbeginns, existiert nur während eines Laufs |
| `hbaes_azuresync_token_<md5(mandant\|client)>` | Transient | Graph-Zugriffstoken, Laufzeit `expires_in − 120 s` (mind. 60 s) |
| `hbaes_azuresync_ergebnis_<user_id>` | Transient (60 s) | Ergebnis des letzten Button-Laufs für den Hinweis im Backend |

### Schema-Versionen

| Version | Änderung |
|---|---|
| 1 | Tabelle `hbaes_azuresync_protokoll` |

Bei jeder Schemaänderung muss `Protokoll::SCHEMA_VERSION` erhöht werden. Bei `plugins_loaded` wird sie mit der Option
`hbaes_azuresync_schema_version` verglichen und `dbDelta()` nachgezogen, weil der Aktivierungs-Hook bei Updates nicht läuft.

## Lebenszyklus des Plugins

Das Plugin setzt **Members** voraus (Header `Requires Plugins: members`, ab WordPress 6.5). WordPress verhindert das
Aktivieren ohne Members und das Deaktivieren von Members, solange Azure-Sync aktiv ist. Im Code wird Members nicht
aufgerufen: Die Azure-Rollen sind normale WordPress-Rollen. Members macht sie im Profil als mehrere Rollen sichtbar und
bearbeitbar und vergibt Rechte an sie.

| Ereignis | Wirkung |
|---|---|
| Aktivierung | Tabelle anlegen, Option ohne Autoload anlegen, Cron je nach Intervall und täglichen Aufräum-Cron planen |
| `plugins_loaded` | Schema-Version prüfen, ggf. `dbDelta()` |
| Einstellungen gespeichert | `cron_planen()`: Cron mit neuem Intervall neu planen oder entfernen (`aus`) |
| Deaktivierung | Beide Crons entfernen, alle Daten bleiben |
| Deinstallation (`uninstall.php`) | Beide Crons, Token-Transient, Tabelle, Optionen, alle Benutzer-Metas des Plugins, den Fotoordner und alle Azure-Rollen löschen. **Die WP-Benutzer bleiben bestehen.** Deaktivierte Benutzer haben danach keine Rolle und keine Anmeldesperre mehr |
