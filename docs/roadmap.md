# Roadmap

Alle Aufgaben des Plugins „Azure-Sync“: erledigte nach Version, danach die offenen.
Stand: Version 0.1.0.

## Erledigt

### 0.1.0 – Grundgerüst und Benutzerabgleich

- [x] Plugin-Grundgerüst (Header, Konstanten, eigener PSR-4-Autoloader, Singleton, Aktivierung/Deaktivierung/Uninstall)
- [x] Einstellungen über die Settings API: Mandant, Client-ID, Secret, Gruppe, Standardrolle, Intervall, Optionen
- [x] Client-Secret wahlweise aus `HBAES_AZURESYNC_CLIENT_SECRET` in `wp-config.php`
- [x] Graph-Client mit Client-Credentials-Flow, Token-Cache und Paging
- [x] Einschränkung auf (verschachtelte) Mitglieder einer Gruppe
- [x] Abgleich: anlegen, aktualisieren, über E-Mail verknüpfen, deaktivieren, reaktivieren (gemerkte Rollen)
- [x] Fehlende Benutzer optional deaktivieren
- [x] Schutz: Administratoren nie deaktivieren, keine Deaktivierung bei leerer Graph-Antwort, Sperre gegen parallele Läufe
- [x] Anmeldesperre für deaktivierte Benutzer, Sitzungen beim Deaktivieren beenden
- [x] Auslöser: WP-Cron, Button und Probelauf im Backend, WP-CLI (`ausfuehren`, `status`, `protokoll`), Abgleich bei der Anmeldung
- [x] Protokolltabelle mit Aufbewahrung von 90 Tagen
- [x] Integrationstests mit gemocktem Graph (`tests/`, `alle-tests.ps1`)
- [x] phpcs-Konfiguration (WPCS 3) und Composer-Skripte
- [x] Dokumentation: `README.md`, `CLAUDE.md`, `docs/architecture.md`, `docs/api-spec.md`, `docs/roadmap.md`

## Offen

### Inbetriebnahme

- [ ] App-Registrierung in Entra ID anlegen und Berechtigungen erteilen (`User.Read.All`, ggf. `GroupMember.Read.All`)
- [ ] Erster Probelauf gegen den echten Mandanten, Ergebnis prüfen
- [x] `composer lint` ausgeführt und alle Befunde behoben (mit PHP 8.2 aus „Local“, siehe `CLAUDE.md`)
- [ ] App-Berechtigung korrigieren: Der erste echte Lauf scheiterte mit 403, weil das Token keine Rolle enthielt.
      `User.Read.All` als Anwendungsberechtigung mit Administratorzustimmung erteilen
- [x] Token wird bei 403 verworfen, damit eine nachträgliche Zustimmung sofort wirkt
- [x] Eigenes Git-Repository (Branch `main`)
- [x] Remote auf GitHub (`hbaes/hbaes_azuresync`)

### Bekannte Einschränkungen von 0.1.0

- [ ] Keine Anmeldung per Microsoft (SSO): Neue Benutzer haben ein zufälliges Passwort und müssen „Passwort vergessen“ nutzen
- [ ] Nur eine Standardrolle für alle neuen Benutzer, keine Zuordnung Entra-Gruppe → WordPress-Rolle
- [ ] Bestehende Rollen werden beim Abgleich nicht angepasst, nur beim Anlegen und Reaktivieren gesetzt
- [ ] Keine Übersetzungsdatei (`languages/*.pot`), Texte sind direkt deutsch
- [ ] Uninstall lässt deaktivierte Benutzer ohne Rolle zurück
- [ ] Die Anzahl unveränderter Benutzer wird nicht protokolliert
