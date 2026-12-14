# Azure-Sync

Gleicht WordPress-Benutzer mit Microsoft Entra ID (ehemals Azure AD) über Microsoft Graph ab: anlegen, aktualisieren,
deaktivieren und reaktivieren. Entra ID ist die Quelle, das Plugin schreibt nie nach Entra ID zurück.

| | |
|---|---|
| Version | 0.1.0 |
| Schema-Version | 1 |
| WordPress | ab 6.7 |
| PHP | ab 8.2 |
| Benötigt | App-Registrierung in Entra ID mit der Anwendungsberechtigung `User.Read.All` (bei Gruppe zusätzlich `GroupMember.Read.All`) |
| Datenbank | MariaDB/MySQL (lokal SQLite über WordPress Studio) |
| Sprache | Deutsch |
| Dokumentation | [Architektur und DB-Schema](docs/architecture.md), [Schnittstellen](docs/api-spec.md), [Roadmap](docs/roadmap.md) |
| Quellcode | [github.com/hbaes/hbaes_azuresync](https://github.com/hbaes/hbaes_azuresync) |
| Lizenz | [GPL-2.0-or-later](https://www.gnu.org/licenses/gpl-2.0.html) |

## Funktionen

- **Abgleich:**
  - Benutzer aus Entra ID werden als WordPress-Benutzer angelegt. Vorname, Nachname, Anzeigename und E-Mail werden aktuell
    gehalten.
  - Bestehende Konten werden über die E-Mail-Adresse verknüpft statt doppelt angelegt.
  - Die Zuordnung läuft danach dauerhaft über die Entra-Objekt-ID. Sie übersteht also auch Namens- und E-Mail-Änderungen.
- **Gruppe (optional):** Statt aller Benutzer des Mandanten werden nur die Mitglieder einer Gruppe abgeglichen, auch die
  aus verschachtelten Gruppen.
- **Deaktivieren und Reaktivieren:**
  - Ist ein Konto in Entra ID gesperrt (oder fehlt es, wenn die Option aktiv ist), verliert der WordPress-Benutzer seine
    Rollen. Seine Anmeldung wird abgewiesen, und alle offenen Sitzungen werden beendet.
  - Wird das Konto in Entra ID wieder aktiv, bekommt er seine vorherigen Rollen zurück.
- **Auslöser:**
  - automatisch per WP-Cron (stündlich, zweimal täglich oder täglich),
  - im Backend per Button,
  - über WP-CLI,
  - bei jeder Anmeldung (nur der angemeldete Benutzer).
- **Probelauf:** Zeigt, was angelegt, geändert oder deaktiviert würde, ohne etwas zu ändern.
- **Protokoll:** Jeder Lauf wird mit Auslöser, Status, Zählern und Meldungen festgehalten. Einträge werden nach 90 Tagen
  gelöscht.
- **Schutzmechanismen:**
  - Administratoren werden nie deaktiviert.
  - Liefert Graph keine Benutzer (z. B. falsche Gruppe oder fehlende Berechtigung), wird niemand deaktiviert.
  - Parallele Läufe sind gesperrt.
  - Neue Benutzer und Profiländerungen lösen keine E-Mails aus.

**Nicht enthalten:** Anmeldung per Microsoft (SSO). Neue Benutzer erhalten ein zufälliges Passwort und setzen es über
„Passwort vergessen“, oder du kombinierst das Plugin mit einem SSO-Plugin. Weitere Einschränkungen stehen in der
[Roadmap](docs/roadmap.md).

## Installation

1. Repository in den Plugin-Ordner klonen und das Plugin aktivieren:

   ```powershell
   git clone https://github.com/hbaes/hbaes_azuresync.git wp-content\plugins\hbaes-azuresync
   studio wp plugin activate hbaes-azuresync      # auf einem Server: wp plugin activate …
   ```

   Die Aktivierung legt die Protokolltabelle an. Composer wird zur Laufzeit nicht benötigt.

2. **App-Registrierung in Entra ID** (Microsoft Entra Admin Center → *Anwendungen → App-Registrierungen*):
   1. *Neue Registrierung*. Ein Name genügt, eine Umleitungs-URI ist nicht nötig.
   2. *API-Berechtigungen → Berechtigung hinzufügen → Microsoft Graph → Anwendungsberechtigungen*: `User.Read.All`,
      bei Einschränkung auf eine Gruppe zusätzlich `GroupMember.Read.All`.
   3. *Administratorzustimmung erteilen*.
   4. *Zertifikate & Geheimnisse → Neuer geheimer Clientschlüssel*. Den **Wert** sofort kopieren, er wird nur einmal
      angezeigt.
   5. Aus der *Übersicht* die **Verzeichnis-ID (Mandant)** und die **Anwendungs-ID (Client)** notieren.

3. **Client-Secret in `wp-config.php` hinterlegen** (empfohlen, sonst landet es im Klartext in der Datenbank):

   ```php
   define( 'HBAES_AZURESYNC_CLIENT_SECRET', '…' );
   ```

4. **Einstellungen → Azure-Sync** öffnen und die folgenden Felder ausfüllen:
   - Mandanten-ID und Client-ID,
   - das Secret, falls es nicht in `wp-config.php` steht,
   - optional die Gruppen-ID, die Rolle für neue Benutzer, das Intervall und die Optionen.

5. **Probelauf** starten und das Ergebnis prüfen. Erst dann *Jetzt synchronisieren* bzw. den automatischen Abgleich
   einschalten.

> **Hinweis zu „Verknüpfte Benutzer deaktivieren, die in Entra ID fehlen“:** Diese Option ist standardmäßig aus. Mit
> Gruppen-ID bedeutet „fehlen“ auch „nicht (mehr) Mitglied der Gruppe“. Vor dem Einschalten einen Probelauf machen.

## Bedienung

**Backend:** *Einstellungen → Azure-Sync* enthält die Einstellungen, die Buttons *Jetzt synchronisieren* und
*Probelauf*, das Ergebnis des letzten Laufs und die letzten 20 Protokolleinträge. Zugriff haben nur Benutzer mit
`manage_options`.

**WP-CLI** (in WordPress Studio mit `studio wp`, auf einem Server mit `wp`):

```powershell
studio wp azuresync ausfuehren --probelauf     # was würde sich ändern?
studio wp azuresync ausfuehren                 # Abgleich (Alias: run); Exit-Code 1 bei Fehler
studio wp azuresync status                     # Konfiguration, nächster und letzter Lauf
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
Benutzern. **Die WordPress-Benutzer selbst bleiben bestehen.** Durch das Plugin deaktivierte Benutzer haben danach keine
Rolle und keine Anmeldesperre mehr. Ein reines Deaktivieren des Plugins stoppt nur den automatischen Abgleich, alle
Daten bleiben erhalten.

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

**Aufbau:** PSR-4-Klassen unter `src/` (Namespace `Hbaes\AzureSync\`) mit eigenem Autoloader, Einstieg ist
`Plugin::instanz()`. Details zu Klassen, Ablauf und Datenbankschema stehen in [docs/architecture.md](docs/architecture.md).

## Changelog

### 0.1.0

- Erste Version: Abgleich mit Entra ID über Microsoft Graph (anlegen, aktualisieren, verknüpfen, deaktivieren,
  reaktivieren), optional auf eine Gruppe beschränkt.
- Auslöser: WP-Cron, Backend mit Probelauf, WP-CLI und Anmeldung. Dazu Protokolltabelle und Anmeldesperre für
  deaktivierte Benutzer.
- Schutzmechanismen für Administratoren, leere Graph-Antworten und parallele Läufe.
- Integrationstests mit nachgebildetem Graph, phpcs-Konfiguration und Dokumentation in `docs/`.
