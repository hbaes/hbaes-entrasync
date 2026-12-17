# Sync for Microsoft Entra ID

Gleicht WordPress-Benutzer mit Microsoft Entra ID (ehemals Azure AD) über Microsoft Graph ab: anlegen, aktualisieren,
deaktivieren und reaktivieren. Entra ID ist die Quelle, das Plugin schreibt nie nach Entra ID zurück. Optional
versendet es alle E-Mails von WordPress über Microsoft Graph aus einem Exchange-Online-Postfach.

| | |
|---|---|
| Version | 2.0.0 |
| Schema-Version | 7 |
| WordPress | ab 6.8 |
| PHP | ab 8.2 |
| Benötigt | Plugin [Members](https://wordpress.org/plugins/members/) (mehrere Rollen je Benutzer, Rechte für die Entra-Rollen) |
| Entra ID | App-Registrierung in Entra ID mit der Anwendungsberechtigung `User.Read.All` (für Gruppen zusätzlich `GroupMember.Read.All`, für den Ablauf des Secrets `Application.Read.All`), für den Mailversand `Mail.Send` und für Anhänge über 3 MB `Mail.ReadWrite`, beide als Exchange-Rolle auf das Absenderpostfach beschränkt (siehe [Installation](#installation), Schritt 7), für SSO die Redirect-URI und die delegierten Berechtigungen `openid`, `profile`, `email` |
| Datenbank | MariaDB/MySQL (lokal SQLite über WordPress Studio) |
| Sprache | Deutsch, Englisch (`en_US`, `en_GB`) |
| Dokumentation | [Architektur und DB-Schema](docs/architecture.md), [Schnittstellen](docs/api-spec.md), [Roadmap](docs/roadmap.md) |
| Quellcode | [github.com/hbaes/hbaes-entrasync](https://github.com/hbaes/hbaes-entrasync) |
| Lizenz | [GPL-2.0-or-later](https://www.gnu.org/licenses/gpl-2.0.html) |

## Funktionen

- **Ablauf des Client-Secrets:** Der Tab *Entra ID* zeigt, wann das verwendete Secret abläuft (aus Entra ID mit
  `Application.Read.All`, sonst von Hand eingetragen). Ab 30 Tagen vorher erscheint im Backend eine Warnung für
  Administratoren, ein abgelaufenes Secret wird als Fehler gemeldet. Abgefragt wird einmal täglich.
- **Abgleich:**
  - Benutzer aus Entra ID werden als WordPress-Benutzer angelegt. Vorname, Nachname, Anzeigename und E-Mail werden aktuell
    gehalten.
  - Bestehende Konten werden über die E-Mail-Adresse verknüpft statt doppelt angelegt.
  - Die Zuordnung läuft danach dauerhaft über die Entra-Objekt-ID. Sie übersteht also auch Namens- und E-Mail-Änderungen.
  - Hat ein verknüpfter Benutzer keine Rolle außer Entra-Rollen, bekommt er die Standardrolle.
- **Rollenzuordnung Entra-Gruppe → WordPress-Rolle:** Auf dem Tab *Synchronisierung* gibt es eine Tabelle mit je einer
  Gruppe (Auswahl aus den Gruppen in Entra ID) und einer Rolle. Mitglieder (auch über verschachtelte Gruppen) bekommen
  die Rolle, beim Austritt wird sie entzogen. Wer keine zugeordnete Rolle hat, bekommt die Standardrolle. Von Hand
  vergebene andere Rollen, Entra-Rollen und Administratoren bleiben unverändert. Ohne Zuordnung werden vorhandene Rollen
  nicht angepasst. Im Benutzerprofil („Verwaltete Rollen“) und in der Spalte *Entra ID* der Benutzerliste steht, welche
  Rollen der Abgleich setzt. In der Rollenauswahl des Profils (Members) sind diese Rollen und die Entra-Rollen gesperrt
  („aus Entra ID“). Auch beim Speichern, über Massenaktionen der Benutzerliste, WP-CLI oder Code (`set_role()`) lassen
  sie sich nicht vergeben oder entziehen, nur der Abgleich ändert sie. Andere Rollen bleiben frei.
- **Profilfelder:** Position, Abteilung, Telefon, Mobiltelefon, Adresse (Straße, PLZ, Ort, Bundesland, Land) und
  Manager werden übernommen. Sie stehen schreibgeschützt im Benutzerprofil unter „Microsoft Entra ID“, der Manager mit
  Link auf sein WordPress-Konto.
- **Block „Entra-Profil“:** Zeigt das Profil eines Benutzers im Frontend, standardmäßig das des Beitragsautors oder das
  eines gewählten Benutzers. Jede Angabe (Name, Foto, Position, Abteilung, Telefon, Mobiltelefon, E-Mail, Adresse,
  Manager) ist ein eigener Unterblock, den man einfügt, verschiebt oder entfernt, optional mit Beschriftung.
  Telefonnummern werden als `tel:`-Links ausgegeben, die E-Mail-Adresse als `mailto:`-Link (gegen Adresssammler
  kodiert). Mehrere Abteilungen (kommagetrennt) gelten als einzelne Werte und lassen sich wahlweise als Liste
  (Aufzählung) statt mit Komma anzeigen, auch in der Profilliste. Deaktivierte Benutzer und leere Angaben erscheinen nicht. Der Editor zeigt die echten Werte
  als Vorschau (REST-Route, nur für Benutzer mit `edit_posts`). Mit „Benutzer aus der Adresse“ dient er als
  Detailseite der Profilliste (`?profil=<ID>`). Sichtbar für alle Besucher oder nur für angemeldete.
- **Block „Entra-Profilliste“:** Tabelle oder Karten der verknüpften, aktiven Benutzer mit wählbaren Angaben. Feste
  Filter im Editor (Abteilungen, Orte, WordPress-Rolle, Entra-Gruppe), Sortierung und Höchstzahl. Für Besucher ein
  Suchfeld und Auswahllisten (Abteilung, Ort, Position). Gefiltert wird auf dem Server über alle Einträge, mit
  JavaScript ohne Neuladen, ohne JavaScript als normales Formular. Optional Seiten („Einträge je Seite“) mit Links zum
  Blättern und ein Button „Details“ zu einer Seite mit dem Block *Entra-Profil*. Sichtbar für alle oder nur für
  angemeldete Besucher.
- **Block „Entra-Anmeldung“:** Anmeldung auf einer beliebigen Seite: Button „Mit Microsoft anmelden“ (bei aktivem SSO)
  und Benutzername/Passwort (aufklappbar, immer sichtbar oder gar nicht), wahlweise mit „Angemeldet bleiben“ und
  eigenem Ziel nach der Anmeldung (sonst dieselbe Seite). Bei falschem Passwort bleibt man auf der Seite, der Block zeigt
  die Fehlermeldung. Angemeldete sehen ihren Namen und „Abmelden“ (oder nichts).
- **Blockkategorie „Sync for Microsoft Entra ID“:** Alle Blöcke des Plugins stehen im Inserter in einer eigenen Gruppe.
- **Profilfoto als Profilbild** (Prüfung bei Graph höchstens alle 6 Stunden, einstellbar): Das Foto aus Entra ID wird als WordPress-Profilbild (Avatar) verwendet, also überall,
  wo WordPress Avatare zeigt (Kommentare, Autorenboxen, Backend). Es wird auf 256×256 zugeschnitten und nur neu geladen,
  wenn es sich in Entra ID geändert hat. Abschaltbar in den Einstellungen.
- **Gruppen als Rollen:** Jede Gruppe aus Entra ID (Sicherheitsgruppen, Microsoft-365-Gruppen, Verteilerlisten) wird
  als WordPress-Rolle „Entra: <Gruppenname>“ angelegt, **ohne Rechte**. Mitglieder (auch über verschachtelte Gruppen)
  bekommen die Rolle zusätzlich zu ihrer Hauptrolle. Umbenannte Gruppen benennen die Rolle um, gelöschte Gruppen
  entfernen sie. Rechte für diese Rollen vergibst du bei Bedarf im Plugin [Members](https://wordpress.org/plugins/members/),
  das mehrere Rollen je Benutzer auch im Profil anzeigt. Die Mitgliedschaften werden beim vollständigen Abgleich, mit
  dem Button *Nur Gruppen abgleichen* (`studio wp entrasync gruppen`) und bei jeder Anmeldung für den angemeldeten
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
- **Anmeldeseite:** Logo der Website statt des WordPress-Logos, Hintergrundfarbe oder -bild und Akzentfarbe einstellbar. Mit SSO
  steht „Mit Microsoft anmelden“ (im Stil von Microsoft) oben, Benutzername und Passwort sind darunter aufklappbar
  (offen nach einem Fehlversuch, ohne JavaScript und mit `?passwort=1`).
- **Anmeldung mit Microsoft (SSO):** Button „Mit Microsoft anmelden“ auf der Anmeldeseite (OpenID Connect mit PKCE),
  die Passwortanmeldung bleibt bestehen. Fehlt das WordPress-Konto, wird es nach denselben Regeln wie beim Abgleich
  angelegt bzw. verknüpft. Die Signatur des ID-Tokens wird mit den Schlüsseln des Mandanten geprüft (JWKS). Optional
  Abmeldung in beide Richtungen: Abmelden in WordPress meldet auch bei Microsoft ab, Abmelden bei Microsoft beendet die
  WordPress-Sitzung (Front-Channel-Logout).
- **E-Mail über Microsoft Graph:** Alle Mails von WordPress und Plugins (`wp_mail()`) gehen über Graph aus einem
  Exchange-Online-Postfach statt über den Server, mit Empfängern, Cc, Bcc, HTML und Anhängen (bis 3 MB direkt, bis
  150 MB als Entwurf mit Upload-Session).
  Absender ist immer das Postfach, eine abweichende Absenderadresse (z. B. aus einem Kontaktformular) wird zur
  Antwortadresse. Optional landen die Mails in *Gesendete Elemente*, feste Adressen bekommen auf Wunsch jede Mail als
  Kopie (*Immer CC*) bzw. Blindkopie (*Immer BCC*). Scheitert der Versand, gibt es keinen Rückfall auf
  den Server. Jede Mail steht im eigenen *Mail-Protokoll* (Empfänger, Betreff, Anhänge, Verfahren, Dauer, Fehler, nie
  der Inhalt). Mit Button *Testmail senden*.
- **Nicht zugestellte Mails:** Scheitert der Versand über Graph, bleibt die Mail samt Inhalt und Anhängen (zusammen bis
  5 MB) 30 Tage verschlüsselt gespeichert (AES-256-GCM). Der Tab *Nicht zugestellt* zeigt sie in einer Liste, *Ansehen*
  öffnet sie in einem Popup im Stil eines Mailprogramms (Betreff, Absender, Empfänger, Fehler, Anhänge, Inhalt ohne
  Skripte und externe Bilder). *Erneut senden* schickt sie vom aktuellen Absenderpostfach, *Verwerfen* löscht den
  Inhalt. Der Eintrag im Mail-Protokoll bleibt.
- **Automatische Wiederholung:** Bei vorübergehenden Fehlern von Graph (429, 500, 502, 503, 504, Verbindung) wird eine
  nicht zugestellte Mail bis zu 5-mal (einstellbar, Standard 3) im festen Abstand von 1–60 Minuten (Standard 5) per
  WP-Cron erneut gesendet. Dauerhafte Fehler werden nicht wiederholt.
- **SMTP als Ausweichweg:** Frei einstellbarer SMTP-Server (STARTTLS, SSL/TLS oder ohne, mit oder ohne Anmeldung). Er
  springt ein, wenn Graph eine Mail auch nach allen Wiederholungen nicht zustellt, bei dauerhaften Fehlern (z. B.
  abgelaufenes Client-Secret) sofort, auf Wunsch (`smtp_sofort`) auch bei vorübergehenden Fehlern sofort. Das Passwort wird verschlüsselt gespeichert oder kommt aus
  `HBAES_ENTRASYNC_SMTP_PASSWORT` in `wp-config.php`. Für Server mit selbstsigniertem oder nicht zum Namen passendem
  Zertifikat gibt es „Alle Zertifikate akzeptieren“. Der Knopf „SMTP-Testmail senden“ (bzw.
  `studio wp entrasync testmail <an> --smtp`) prüft den Ausweichweg direkt, ohne Graph.
- **Zusammenfassung per E-Mail:** Täglich oder wöchentlich (montags) zur gewählten Uhrzeit: Abgleiche (Läufe, Zähler,
  Fehler), angelegte, deaktivierte, reaktivierte und gelöschte Benutzer, gesendete und gescheiterte Mails und der
  Ablauf des Client-Secrets. Gesendet wird nur, wenn im Zeitraum etwas passiert ist, auf Wunsch nur bei Problemen
  (Abgleich mit Fehler, gescheiterte Mail, Secret läuft bald ab). Empfänger einstellbar (leer =
  Administrator-Adresse), Vorschau mit `studio wp entrasync bericht`.
- **Auslöser:**
  - automatisch per WP-Cron (stündlich, zweimal täglich oder täglich),
  - im Backend per Button,
  - über WP-CLI,
  - bei jeder Anmeldung (nur der angemeldete Benutzer).
- **Probelauf:** Zeigt, was angelegt, geändert, deaktiviert oder gelöscht würde, ohne etwas zu ändern.
- **Protokoll:** Jeder Lauf wird mit Auslöser, Status, Zählern (auch der Zahl unveränderter Benutzer) und Meldungen
  festgehalten. Dazu kommen Einzelheiten: wer angelegt, aktualisiert (mit Grund, z. B. „Nachname, Foto, Rollen“),
  deaktiviert, reaktiviert oder gelöscht wurde und wem welche Rollen bzw. Entra-Rollen zugewiesen oder entzogen wurden. Einträge werden nach 3 Monaten automatisch gelöscht (täglicher Cron).
- **Drosselung:** Antwortet Graph mit 429 (zu viele Anfragen) oder 503, wartet das Plugin die verlangte Zeit
  (`Retry-After`, sonst 2, 4, 8 Sekunden) und versucht es bis zu dreimal erneut. Bei 504 nur für Abfragen, nicht beim
  Mailversand. Verlangt Graph mehr als 30 Sekunden oder wurde in einem Vorgang schon 60 Sekunden gewartet, bricht das
  Plugin ab statt zu blockieren. Ein Abgleich per Cron, Button oder WP-CLI plant dann einen **Nachlauf** nach der
  verlangten Zeit. Der Einzelabgleich bei der Anmeldung wartet höchstens 10 Sekunden und plant bei einem Abbruch
  einen Nachlauf nur für diesen Benutzer.
- **White-/Blacklists für Benutzer und Gruppen:** Mehrere Einträge mit Platzhaltern `*` oder `%`, z. B. `*#EXT#*`
  (Gäste), `raum-*` oder `*@firma.de`. Benutzer werden mit UPN, E-Mail und Anzeigename verglichen, Gruppen mit Name
  und Objekt-ID. Ist eine Whitelist gefüllt, kommen nur passende Einträge durch, die Blacklist hat immer Vorrang.
- **Schutzmechanismen:**
  - Administratoren werden nie deaktiviert.
  - Liefert Graph keine Benutzer (z. B. falsche Gruppe oder fehlende Berechtigung), wird niemand deaktiviert.
  - Parallele Läufe sind gesperrt.
  - Neue Benutzer und Profiländerungen lösen keine E-Mails aus.

**Datenschutz:** Profilfotos liegen unter `wp-content/uploads/hbaes-entrasync/fotos/` und sind wie alle Avatare
öffentlich abrufbar (nicht erratbarer Dateiname). Wer Fotos von Beschäftigten auf einer öffentlichen Seite zeigt, braucht
dafür eine Rechtsgrundlage. Telefon, Adresse und Manager erscheinen nur im Backend-Profil und dort, wo du sie mit dem
Block *Entra-Profil* selbst einfügst.

**Passwörter:** Neue Benutzer erhalten ein zufälliges Passwort. Sie melden sich mit Microsoft (SSO) an oder setzen das
Passwort über „Passwort vergessen“. Weitere Einschränkungen stehen in der [Roadmap](docs/roadmap.md).

## Installation

1. Plugin [Members](https://wordpress.org/plugins/members/) installieren und aktivieren. Ohne Members lässt sich
   Sync for Microsoft Entra ID nicht aktivieren (`Requires Plugins`).
2. Repository in den Plugin-Ordner klonen und das Plugin aktivieren:

   ```powershell
   studio wp plugin install members --activate    # auf einem Server: wp plugin install …
   git clone https://github.com/hbaes/hbaes-entrasync.git wp-content\plugins\hbaes-entrasync
   studio wp plugin activate hbaes-entrasync      # auf einem Server: wp plugin activate …
   ```

   Die Aktivierung legt die Protokolltabelle an. Composer wird zur Laufzeit nicht benötigt.

3. **App-Registrierung in Entra ID** (Microsoft Entra Admin Center → *Anwendungen → App-Registrierungen*):
   1. *Neue Registrierung*. Ein Name genügt, eine Umleitungs-URI ist nicht nötig.
   2. *API-Berechtigungen → Berechtigung hinzufügen → Microsoft Graph → **Anwendungsberechtigungen*** (nicht
      „Delegiert“): `User.Read.All`, für Gruppen (Einschränkung oder Gruppen als Rollen) zusätzlich
      `GroupMember.Read.All`. Mehr braucht der Abgleich nicht, auch nicht für Manager und Profilfotos (Mailversand:
      siehe Schritt 7). Schreibrechte wie `User.ReadWrite.All` sind unnötig. Optional `Application.Read.All`: Dann
      zeigt das Plugin das Ablaufdatum des Secrets an und warnt vorher (liest nur Metadaten der App-Registrierungen,
      keine Secrets). Ohne sie trägt man das Datum auf dem Tab *Entra ID* von Hand ein.
   3. *Administratorzustimmung erteilen*.
   4. *Zertifikate & Geheimnisse → Neuer geheimer Clientschlüssel*. Den **Wert** sofort kopieren, er wird nur einmal
      angezeigt.
   5. Aus der *Übersicht* die **Verzeichnis-ID (Mandant)** und die **Anwendungs-ID (Client)** notieren.

4. **Client-Secret in `wp-config.php` hinterlegen** (empfohlen, sonst landet es im Klartext in der Datenbank):

   ```php
   define( 'HBAES_ENTRASYNC_CLIENT_SECRET', '…' );
   ```

   Optional ein eigener Schlüssel für gespeicherte, nicht zugestellte Mails (sonst aus den Salts abgeleitet; ändern sich
   Schlüssel bzw. Salts, sind gespeicherte Inhalte nicht mehr lesbar):

   ```php
   define( 'HBAES_ENTRASYNC_SCHLUESSEL', '…langer Zufallstext…' );
   define( 'HBAES_ENTRASYNC_SMTP_PASSWORT', '…' ); // optional, für den SMTP-Ausweichweg
   ```

5. **Einstellungen → Sync for Microsoft Entra ID** öffnen:
   - Tab *Entra ID*: Mandanten-ID, Client-ID und das Secret, falls es nicht in `wp-config.php` steht.
   - Tab *Synchronisierung*: optional Gruppen-ID, Benutzer-White-/Blacklist, Standardrolle, Intervall, Optionen,
     Löschfrist, Rollenzuordnung sowie Gruppen als Rollen mit Gruppen-White-/Blacklist.

6. **Optional SSO:** Auf dem Tab *SSO* die angezeigte Redirect-URI kopieren und in der App-Registrierung unter
   *Authentifizierung → Plattform hinzufügen → Web* eintragen. Unter *API-Berechtigungen* die delegierten Berechtigungen
   `openid`, `profile` und `email` hinzufügen (meist schon vorhanden). Dann *SSO* einschalten. Für die Abmeldung in
   beide Richtungen zusätzlich die *Redirect-URI nach Abmeldung* als weitere Redirect-URI (Web) und die
   *Front-Channel-Logout-URL* unter *Authentifizierung* eintragen (beide stehen auf dem Tab, die Logout-URL nur mit
   HTTPS).

7. **Optional E-Mail über Graph:** Die App braucht `Mail.Send` (Senden) und für Anhänge über 3 MB `Mail.ReadWrite`
   (Entwurf und Upload-Session). Als Anwendungsberechtigung in Entra ID gelten beide für **jedes** Postfach des
   Mandanten. Deshalb vergibt man sie mit *RBAC for Applications* in Exchange Online nur für das Absenderpostfach und
   **nicht** in Entra ID: Entra ID und Exchange addieren ihre Rechte, eine Erteilung in Entra ID hebt die Beschränkung
   also auf. Fehlt `Mail.ReadWrite`, scheitern nur Mails mit großen Anhängen (Eintrag im Mail-Protokoll, Verfahren
   `upload`). Ablauf in PowerShell mit dem Modul `ExchangeOnlineManagement`, als Exchange-Administrator:

   ```powershell
   Connect-ExchangeOnline

   # Einmalig: Service Principal der App in Exchange anlegen.
   # AppId = Client-ID, ObjectId = Objekt-ID der Unternehmensanwendung (nicht der App-Registrierung).
   New-ServicePrincipal -AppId <Client-ID> -ObjectId <Objekt-ID der Unternehmensanwendung> -DisplayName "Sync for Microsoft Entra ID"

   # Einmalig: Bereich, der nur das Absenderpostfach umfasst.
   New-ManagementScope -Name "Sync for Microsoft Entra ID Absender" -RecipientRestrictionFilter "PrimarySmtpAddress -eq 'absender@firma.de'"

   # Rollen auf diesen Bereich beschränkt zuweisen.
   New-ManagementRoleAssignment -App <Client-ID> -Role "Application Mail.Send"      -CustomResourceScope "Sync for Microsoft Entra ID Absender"
   New-ManagementRoleAssignment -App <Client-ID> -Role "Application Mail.ReadWrite" -CustomResourceScope "Sync for Microsoft Entra ID Absender"

   # Prüfen: beim Absenderpostfach InScope = True, bei jedem anderen Postfach False.
   Test-ServicePrincipalAuthorization -Identity <Client-ID> -Resource absender@firma.de
   Test-ServicePrincipalAuthorization -Identity <Client-ID> -Resource anderes-postfach@firma.de
   ```

   Gibt es Service Principal und Bereich schon (z. B. von `Mail.Send`), reicht die Zeile mit `Application
   Mail.ReadWrite`. Den Namen des Bereichs zeigt `Get-ManagementRoleAssignment -RoleAssignee <Client-ID> | Format-Table
   Name, Role, CustomResourceScope`. In der App-Registrierung unter *API-Berechtigungen* dürfen danach weder `Mail.Send`
   noch `Mail.ReadWrite` als Anwendungsberechtigung stehen. Neue Zuweisungen wirken nach 30 Minuten bis 2 Stunden.

   Dann auf dem Tab *E-Mail* den Versand einschalten, das Postfach eintragen, speichern und eine Testmail senden. Die
   Testmail hat keinen Anhang, sie prüft nur `Mail.Send`.

8. **Probelauf** starten und das Ergebnis prüfen. Erst dann *Jetzt synchronisieren* bzw. den automatischen Abgleich
   einschalten.

> **Hinweis zu „Verknüpfte Benutzer deaktivieren, die in Entra ID fehlen“:** Diese Option ist standardmäßig aus. Mit
> Gruppen-ID bedeutet „fehlen“ auch „nicht (mehr) Mitglied der Gruppe“, ebenso „durch White-/Blacklist ausgeschlossen“.
> Schließen die Listen alle Benutzer aus, wird niemand deaktiviert. Vor dem Einschalten einen Probelauf machen.

## Bedienung

**Backend:** *Einstellungen → Sync for Microsoft Entra ID* zeigt oben eine Statusübersicht (Verbindung, Client-Secret, letzter Abgleich,
E-Mail, nicht zugestellte Mails, jeweils mit Link zum passenden Tab), die Einstellungen stehen in Karten. Es gibt acht Tabs: *Entra ID* (Zugangsdaten, Ablauf des Secrets, Erinnerung), *SSO* (Anmeldung mit Microsoft,
Abmeldung, Anmeldeseite),
*Synchronisierung* (Einstellungen, Listen, Buttons *Jetzt synchronisieren* und *Probelauf*), *E-Mail* (Versand über
Graph, Testmail, Zusammenfassung), *Protokoll* (die letzten 50 Abgleiche), *Mail-Protokoll* (die letzten 50 Mails),
*Nicht zugestellt* (gespeicherte, nicht zugestellte Mails: ansehen, erneut senden, verwerfen) und *Über* (Version,
Autor, Quellcode, Voraussetzungen, Lizenz, Funktionen). Zugriff haben nur Benutzer mit `manage_options`.

**Block:** Im Editor *Entra-Profil* einfügen (Suche „Entra“ oder „Profil“). In der Seitenleiste wählt man den
Benutzer, leer bedeutet „Autor des Beitrags“ (auch in Vorlagen wie *Einzelner Beitrag*). Vorbelegt sind Foto, Name,
Position und Telefon, weitere Angaben fügt man über den Block-Inserter im Profil hinzu. Der Editor zeigt die echten
Werte, leere Angaben als Platzhalter.

**Profilliste mit Detailseite:** Eine Seite (z. B. „Profil“) mit dem Block *Entra-Profil* anlegen, die gewünschten
Angaben einfügen und in der Seitenleiste „Benutzer aus der Adresse (?profil=)“ einschalten. Auf einer zweiten Seite den
Block *Entra-Profilliste* einfügen, Darstellung, Angaben und Filter wählen und unter „Detailseite und Sichtbarkeit“ die
erste Seite auswählen. Name und Button „Details“ verlinken dann auf `…/profil/?profil=<ID>`. Ohne gültigen Parameter
(unbekannt, nicht verknüpft, deaktiviert) zeigt die Detailseite nichts.

**WP-CLI** (in WordPress Studio mit `studio wp`, auf einem Server mit `wp`):

```powershell
studio wp entrasync ausfuehren --probelauf     # was würde sich ändern?
studio wp entrasync ausfuehren                 # Abgleich (Alias: run); Exit-Code 1 bei Fehler
studio wp entrasync gruppen [--probelauf]      # nur Gruppenrollen und Rollenzuordnung der vorhandenen Benutzer
studio wp entrasync status                     # Konfiguration, nächster und letzter Lauf, E-Mail-Versand
studio wp entrasync testmail ich@firma.de      # Testmail über Graph
studio wp entrasync protokoll --anzahl=50 --format=csv
studio wp entrasync mailprotokoll --anzahl=50  # gesendete und gescheiterte Mails (ohne Inhalt)
studio wp entrasync gesperrte                  # nach einer Neuinstallation: gesperrte Benutzer auflisten
studio wp entrasync gesperrte --alle           # … bzw. alle (oder einzelne Logins) wiederherstellen
```

**Status eines Laufs:**

| Status | Bedeutung |
|---|---|
| `erfolg` | Ohne Fehler durchgelaufen |
| `teilweise` | Durchgelaufen, einzelne Benutzer mit Fehler oder Graph lieferte keine Benutzer |
| `fehler` | Anmeldung oder Abfrage bei Microsoft gescheitert, es wurde nichts geändert |
| `uebersprungen` | Es lief bereits ein anderer Abgleich |

Häufige Fehlermeldungen und ihre Ursachen stehen in [docs/api-spec.md](docs/api-spec.md#fehlermeldungen).

**Für Entwickler:** Nach jedem Abgleich wird die Action `hbaes_entrasync_abgeschlossen` ausgelöst (Ergebnis-Array und
Auslöser). Alle Hooks und PHP-Dienste stehen in [docs/api-spec.md](docs/api-spec.md).

## Deinstallation

Beim Löschen über das Backend entfernt das Plugin seine Tabelle, Optionen, das Token und die Verknüpfungsdaten an den
Benutzern. **Die WordPress-Benutzer selbst bleiben bestehen.** Ausnahme: Ist *Deaktivierte Benutzer löschen* an, werden
Benutzer, die seit Ablauf der Löschfrist deaktiviert sind und weder Beiträge noch Kommentare haben, vorher gelöscht.
Die übrigen deaktivierten Benutzer werden **gesperrt**, weil die Anmeldesperre des Plugins mit ihm verschwindet: Sie
bekommen ein zufälliges Passwort und die E-Mail-Adresse `deaktiviert-<ID>@entrasync.invalid` (kein „Passwort vergessen“
möglich), Sitzungen und Anwendungspasswörter werden gelöscht. Inhalte und Name bleiben erhalten. Ein reines Deaktivieren
des Plugins stoppt nur den automatischen Abgleich, alle Daten bleiben erhalten.

Damit eine spätere Neuinstallation diese Benutzer nicht doppelt anlegt, bleibt bei ihnen eine **Spur** erhalten
(Metas `hbaes_entrasync_gesperrt_*`: Objekt-ID, ursprüngliche E-Mail-Adresse, Rollen, Deaktivierungszeitpunkt). Der
erste Abgleich nach der Neuinstallation verknüpft sie wieder, setzt die E-Mail-Adresse zurück und reaktiviert sie, wenn
sie in Entra ID aktiv sind (Protokoll „Wiederhergestellt“). Von Hand geht das mit `studio wp entrasync gesperrte`.
Datenschutz: Die ursprüngliche E-Mail-Adresse bleibt dafür in der Benutzer-Meta gespeichert. Wer das nicht möchte,
löscht diese Metas nach der Deinstallation (`wp user meta delete <ID> hbaes_entrasync_gesperrt_email`) oder die Benutzer.

**Entsperren ohne Neuinstallation:** Das Skript `werkzeuge/entsperren.php` läuft ohne das Plugin. Weil die
Deinstallation den Plugin-Ordner löscht, die Datei **vorher** an einen anderen Ort kopieren (z. B. in den Site-Ordner)
oder später aus dem Repository laden. Es setzt die ursprüngliche E-Mail-Adresse (nur wenn sie noch frei ist) und die
gemerkten Rollen zurück (ohne Entra-Rollen, sonst die Standardrolle der Site) und löscht die Spur. Das Passwort bleibt
zufällig, mit `mail` bekommen die Benutzer die WordPress-Mail „Passwort zurücksetzen“.

```powershell
studio wp eval-file entsperren.php                    # gesperrte Benutzer auflisten
studio wp eval-file entsperren.php alle probelauf     # nur anzeigen, was passieren würde
studio wp eval-file entsperren.php alle mail          # alle entsperren und Mail „Passwort zurücksetzen“ senden
studio wp eval-file entsperren.php max anna           # einzelne entsperren
```

Solange Sync for Microsoft Entra ID aktiv ist, verweigert das Skript die Arbeit (dann übernimmt `studio wp entrasync gesperrte`).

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

**Übersetzungen:** Quellsprache Deutsch, Vorlage `languages/hbaes-entrasync.pot`, Englisch in
`languages/hbaes-entrasync-en_US.po`. Die britische Fassung `en_GB` entsteht aus `en_US` (nur Schreibweise, z. B.
*synchronise*, *colour*) und wird danach genauso mit `make-mo` und `make-json` übersetzt. Nach Textänderungen die Vorlage neu erzeugen, die `.po` abgleichen, neue Texte
übersetzen und die `.mo` kompilieren (aus dem Site-Ordner):

```powershell
studio wp i18n make-pot wp-content\plugins\hbaes-entrasync wp-content\plugins\hbaes-entrasync\languages\hbaes-entrasync.pot --exclude=tests,docs,vendor
studio wp i18n update-po wp-content\plugins\hbaes-entrasync\languages\hbaes-entrasync.pot wp-content\plugins\hbaes-entrasync\languages
studio wp i18n make-mo wp-content\plugins\hbaes-entrasync\languages
studio wp i18n make-json wp-content\plugins\hbaes-entrasync\languages\hbaes-entrasync-en_US.po
studio wp eval-file wp-content\plugins\hbaes-entrasync\tests\en_gb_erzeugen.php     # en_GB aus en_US
studio wp i18n make-json wp-content\plugins\hbaes-entrasync\languages\hbaes-entrasync-en_GB.po
studio wp eval-file wp-content\plugins\hbaes-entrasync\tests\en_gb_erzeugen.php     # .po wieder vollständig
studio wp i18n make-mo wp-content\plugins\hbaes-entrasync\languages\hbaes-entrasync-en_GB.po
```

Die `make-json`-Befehle erzeugen die JSON-Übersetzung für die Editor-Skripte der Blöcke (`blocks/profil/index.js`, `blocks/profilliste/index.js`, `blocks/anmeldung/index.js`). Er entfernt
die Texte, die nur im Skript vorkommen, aus der `.po`. Deshalb läuft er nach `make-mo`, `update-po` holt sie beim
nächsten Mal wieder aus der Vorlage. Die
Textdomain muss dort als String in jedem `__()` stehen, sonst findet `make-pot` die Texte nicht. Der Block braucht
keinen Build-Schritt (kein JSX, Abhängigkeiten in `index.asset.php`).

**Aufbau:** PSR-4-Klassen unter `src/` (Namespace `Hbaes\EntraSync\`) mit eigenem Autoloader, Einstieg ist
`Plugin::instanz()`. Details zu Klassen, Ablauf und Datenbankschema stehen in [docs/architecture.md](docs/architecture.md).

**Screenshots für wordpress.org** liegen in `.wordpress-org/screenshot-<n>.png` (Reihenfolge und Beschriftung im
Abschnitt *Screenshots* der `readme.txt`). Sie sind nur mit Demo-Daten aufgenommen (Mandant „contoso“, erfundene
Benutzer) und gehören ins `assets/`-Verzeichnis des SVN-Repositorys, nicht ins Plugin-Paket (`export-ignore`).

## Changelog

### 2.0.0

- Neuer Name „Sync for Microsoft Entra ID“ (vorher „Azure-Sync“). Microsoft-Marken sind auf wordpress.org nur nach
  „for“ erlaubt.
- Neue Bezeichner: Ordner und Textdomain `hbaes-entrasync`, Präfix `hbaes_entrasync_` (Optionen, Metas, Tabellen,
  Hooks, Crons), Konstanten `HBAES_ENTRASYNC_*`, Namespace `Hbaes\EntraSync`, Blöcke `hbaes-entrasync/…`, WP-CLI
  `entrasync`, Gruppen-Rollen `entra_…` / „Entra: …“.
- Die Daten aus 1.x werden beim ersten Laden automatisch übernommen (Klasse `Migration`, Schema-Version 7):
  Einstellungen, beide Protokolle, Benutzer-Metas, Rollen samt Zuweisungen und Rechten, Blöcke in Seiten und Vorlagen,
  geplante Crons, Sperradressen und Profilfotos.
- **Nicht kompatibel:** Die alten Hooks, Konstanten und `wp azuresync` gibt es nicht mehr. Beim Update
  `HBAES_AZURESYNC_*` in `wp-config.php` in `HBAES_ENTRASYNC_*` umbenennen und in der App-Registrierung die
  Redirect-URIs (`action=entrasync_sso`) und die Front-Channel-Logout-URL (`action=entrasync_abmelden`) neu eintragen.
  Für Benutzer, die eine Deinstallation von 1.x gesperrt hat, gilt das Skript `werkzeuge/entsperren.php` aus 1.x.
- **Update von 1.x:** Die ZIP installiert in den neuen Ordner `hbaes-entrasync` neben die alte Version. Beim
  Aktivieren deaktiviert 2.0.0 eine noch aktive 1.x still (ohne deren Deaktivierungs-Hook, die Crons übernimmt die
  Migration) und zeigt einmal einen Hinweis. Wird die 1.x später wieder aktiviert, schaltet 2.0.0 sie beim nächsten
  Seitenaufruf ab. Der alte Eintrag kann danach unter *Plugins* gelöscht werden; dessen Deinstallation findet nach der
  Übernahme nur noch leere alte Bezeichner.
- Zeitpunkte in der Oberfläche (Protokolle, Nicht zugestellt, Statuskacheln, nächster Lauf) im Datums- und Zeitformat
  der Site statt fest „TT.MM.JJJJ HH:MM“.
- `readme.txt` nach den Vorgaben von wordpress.org mit Screenshots.

### 1.22.0

- Skript `werkzeuge/entsperren.php`: entsperrt nach der Deinstallation gesperrte Benutzer ohne das Plugin
  (E-Mail-Adresse und Rollen zurück, Spur löschen, optional Mail „Passwort zurücksetzen“, Probelauf).

### 1.21.0

- Drosselung beim Einzelabgleich (Anmeldung): höchstens 10 Sekunden Wartezeit statt 60, bei einem Abbruch ein
  Nachlauf nur für diesen Benutzer (Cron `hbaes_entrasync_nachlauf_benutzer`, frühestens nach einer Minute, einer je
  Benutzer, entfällt, wenn ein vollständiger Nachlauf geplant ist). `studio wp entrasync status` zeigt die geplanten
  Einzel-Nachläufe.

### 1.20.3

- Option „SMTP auch bei vorübergehenden Fehlern sofort verwenden“ (`smtp_sofort`): Die Mail geht ohne Wartezeit per
  SMTP raus und `wp_mail()` meldet Erfolg, erst wenn auch SMTP scheitert, folgen die Wiederholungen über Graph.

### 1.20.2

- „Erneut senden“ im Tab *Nicht zugestellt* nutzt jetzt auch den SMTP-Ausweichweg, wenn Graph scheitert oder der
  Versand über Graph aus ist.
- „Über Sync for Microsoft Entra ID“ ist ein eigener Tab *Über* statt eines Abschnitts auf dem Tab *Konfiguration*.
- Der Tab *Konfiguration* ist geteilt: *Entra ID* (Zugangsdaten, Ablauf des Secrets, Erinnerung) und *SSO* (Anmeldung
  mit Microsoft, Abmeldung, Anmeldeseite). Jeder Tab speichert nur seine Felder, die Adresse `tab=konfiguration` gilt
  weiter für *Entra ID*.

### 1.20.1

- Knopf „SMTP-Testmail senden“ auf dem Tab *E-Mail* und `studio wp entrasync testmail <an> --smtp`: Testmail direkt
  über SMTP, ohne Graph, mit Eintrag im Mail-Protokoll.
- SMTP: Option „Alle Zertifikate akzeptieren“ (`smtp_alle_zertifikate`), Hinweis zum Zertifikat bei
  Verbindungsfehlern mit TLS.
- Fehlertexte von Graph stehen im Mail- und Abgleichsprotokoll als Klartext (vorher z. B. `&#039;` statt `'`).

### 1.20.0

- Neue Optik der Einstellungsseite: Statusübersicht über den Tabs, Abschnitte als Karten, Schalter statt Checkboxen,
  Speichern-Leiste bleibt sichtbar (`assets/admin.css`). Abschnitt „Über Sync for Microsoft Entra ID“ auf dem Tab *Konfiguration*.
- Zusammenfassung per E-Mail: Option „Nur bei Problemen senden“ (`bericht_nur_fehler`).
- Automatische Wiederholung nicht zugestellter Mails bei vorübergehenden Graph-Fehlern (Cron
  `hbaes_entrasync_mail_wiederholen`, Spalten `versuche` und `naechster_versuch`, Schema-Version 6).
- SMTP als Ausweichweg nach allen Wiederholungen bzw. sofort bei dauerhaften Fehlern (neue Klasse `SmtpVersand`,
  Passwort verschlüsselt oder aus `HBAES_ENTRASYNC_SMTP_PASSWORT`). WP-CLI `status` zeigt Wiederholung und SMTP.

### 1.19.0

- Nicht zugestellte Mails: Inhalt und Anhänge (bis 5 MB) 30 Tage verschlüsselt gespeichert (AES-256-GCM, Schlüssel aus
  `HBAES_ENTRASYNC_SCHLUESSEL` oder den Salts, neue Klasse `Tresor`). Neuer Tab *Nicht zugestellt* mit Ansicht im Popup,
  *Erneut senden* (Auslöser `erneut` im Mail-Protokoll) und *Verwerfen*. Spalte `inhalt` im Mail-Protokoll
  (Schema-Version 5), Aufräumen im täglichen Cron.

### 1.18.0

- Zusammenfassung per E-Mail (Tab *E-Mail*): aus, täglich oder wöchentlich zu einer Uhrzeit, an einstellbare
  Adressen. Inhalt aus Abgleichs- und Mail-Protokoll (ohne Tests und Probeläufe) und Ablauf des Secrets, nur bei
  Ereignissen. Neue Klasse `Bericht`, Cron `hbaes_entrasync_bericht`, WP-CLI `entrasync bericht [--senden]`.

### 1.17.0

- Block *Entra-Anmeldung*: Fehlgeschlagene Anmeldungen (leere Felder, falscher Benutzername oder falsches Passwort,
  deaktiviertes Konto) führen zurück auf die Seite mit dem Block, der eine feste Fehlermeldung zeigt und die
  Passwortanmeldung aufklappt. Die Anmeldung läuft weiter über `wp-login.php` und `wp_signon()`.

### 1.16.0

- Neuer Block *Entra-Anmeldung* (`hbaes-entrasync/anmeldung`): Microsoft-Button, Benutzername und Passwort
  (aufklappbar über `<details>`, immer oder nie), „Angemeldet bleiben“, Ziel nach der Anmeldung, Ansicht für
  Angemeldete. Die Vorschau im Editor zeigt die Ansicht für Besucher. Neue Klasse `Anmeldeblock`.
- Alle Blöcke des Plugins in der eigenen Blockkategorie „Sync for Microsoft Entra ID“ (`block_categories_all`).

### 1.15.0

- Anmeldeseite: Hintergrundbild aus der Mediathek als Alternative zur Hintergrundfarbe (`login_hintergrundbild`), füllt
  die Seite, Links unter dem Anmeldekasten auf einer hellen Fläche.
- Korrektur: Die Akzentfarbe färbte auch die Schrift des Buttons „Mit Microsoft anmelden“.

### 1.14.0

- Anmeldeseite: Button „Mit Microsoft anmelden“ im Stil von Microsoft (Logo, weiß mit grauem Rand) oben im Formular,
  Benutzername und Passwort darunter aufklappbar. Offen nach einem Fehlversuch, nach SSO-Fehlern, im Anmeldedialog,
  ohne JavaScript und mit `?passwort=1`.
- Logo der Website (sonst Website-Icon) statt des WordPress-Logos, verlinkt auf die Startseite (`login_logo`).
- Hintergrund- und Akzentfarbe der Anmeldeseite (`login_hintergrund`, `login_akzent`), Textfarben passend hell oder
  dunkel. Neue Klasse `Loginseite`.

### 1.13.0

- Erinnerungsmail zum Ablauf des Client-Secrets: ab 14 Tagen vor Ablauf täglich an einstellbare Adressen (leer =
  Administrator-Adresse der Site), ab 7 Tagen zusätzlich an alle Administratoren, nach Ablauf weiter täglich, bis ein
  neues Secret eingetragen ist. Abschaltbar auf dem Tab *Entra ID* (`secret_erinnerung`, `secret_erinnerung_an`).

### 1.12.0

- E-Mail: *Immer CC* und *Immer BCC* auf dem Tab *E-Mail* (`mail_immer_cc`, `mail_immer_bcc`, je höchstens 20
  Adressen). Die Adressen bekommen jede Mail über Graph zusätzlich, auch die Testmail. Wer schon Empfänger ist, wird
  nicht doppelt eingetragen. Das Mail-Protokoll nennt sie mit.

### 1.11.0

- Ablauf des Client-Secrets: Datum und Resttage auf dem Tab *Entra ID* (aus Entra ID über
  `GET /applications(appId=…)`, Anwendungsberechtigung `Application.Read.All`, das verwendete Secret erkannt an den
  ersten drei Zeichen), weitere Secrets der App aufklappbar, Link „Jetzt prüfen“.
- Warnung im Backend ab 30 Tagen vor Ablauf (Filter `hbaes_entrasync_secret_warntage`), Fehler nach Ablauf.
- Ohne `Application.Read.All`: Hinweis auf die fehlende Berechtigung, Ablaufdatum von Hand (`secret_ablauf`).
- `studio wp entrasync status` zeigt den Ablauf.

### 1.10.0

- Abteilungen wahlweise als Liste: Option „Mehrere Abteilungen als Liste“ im Unterblock *Abteilung* (`alsListe`) und
  in der *Entra-Profilliste* (`abteilungAlsListe`). Mehrere Abteilungen erscheinen dann als Aufzählung
  (`<ul class="hbaes-entrasync-abteilungen">`), eine einzelne bleibt Text.

### 1.9.0

- Neues Feld *E-Mail* im Block *Entra-Profil* (Unterblock) und als Spalte der *Entra-Profilliste*: Adresse des
  WordPress-Kontos (aus Entra ID abgeglichen), als `mailto:`-Link (abschaltbar), mit `antispambot()` kodiert. Die
  Sperradresse `…@entrasync.invalid` wird nie ausgegeben.
- Abteilung mit mehreren, kommagetrennten Werten: Fester Filter und Auswahl für Besucher prüfen jede Abteilung
  einzeln, Auswahllisten und Editor-Vorschläge zeigen sie einzeln. Feste Filter mit der ganzen Angabe passen weiter.

### 1.8.1

- Profilliste: PHP-Warnung „Undefined array key ort“ bei der Auswahlliste *Ort* behoben (fehlende Bezeichnung,
  seit 1.7.0). Test prüft das Rendern jetzt auf PHP-Warnungen.

### 1.8.0

- Gesperrte Rollen (Rollenzuordnung, Entra-Rollen) sind jetzt überall geschützt, nicht nur im Profil: Massenaktionen
  des Kerns und von Members, WP-CLI und Code (`set_role()`, `add_role()`, `remove_role()`) können sie nicht mehr ändern
  (Klasse `Rollenschutz`, Filter `hbaes_entrasync_rollenschutz`).
- Profilliste: Suche und Auswahl laufen auf dem Server über alle Einträge (GET-Parameter je Block, ohne JavaScript als
  Formular), optional mit Seiten (`proSeite`) und Seitenlinks. Die Grenze von 1000 Einträgen gilt nur noch ohne Seiten.

### 1.7.0

- Rollenzuordnung: Verwaltete Rollen (zugeordnete und Standardrolle) und Entra-Rollen sind in der Rollenauswahl des
  Profils gesperrt und werden beim Speichern geschützt. Administratoren und deaktivierte Benutzer sind ausgenommen.
- Deinstallation: Gesperrte Benutzer behalten eine Spur. Eine Neuinstallation verknüpft sie wieder statt sie doppelt
  anzulegen, setzt die E-Mail-Adresse zurück und reaktiviert sie bei Bedarf. WP-CLI `entrasync gesperrte`.
- Drosselung: Nachlauf auch für den reinen Gruppenabgleich (Cron `hbaes_entrasync_nachlauf_gruppen`).
- Neuer Block *Entra-Profilliste* (Tabelle oder Karten, feste Filter, Suche und Auswahl für Besucher, Details-Button).
- Block *Entra-Profil*: Benutzer aus der Adresse (`?profil=<ID>`) und Sichtbarkeit (alle / nur angemeldete).
- Britisches Englisch (`en_GB`).

### 1.6.0

- Eigenes Mail-Protokoll (Tabelle `hbaes_entrasync_mail_protokoll`, Schema-Version 4, Tab *Mail-Protokoll*, WP-CLI
  `entrasync mailprotokoll`): jede gesendete und gescheiterte Mail mit Empfängern, Betreff, Anhängen, Verfahren und
  Dauer, nie mit Inhalt. Auch Fehler vor dem Versand (`wp_mail_failed`). Das Abgleichsprotokoll enthält keine Mails mehr.
- Anhänge über 3 MB bis 150 MB: Entwurf, Upload-Session in Teilen, Senden (`Mail.ReadWrite`, per RBAC for Applications auf das Absenderpostfach beschränkt).
  Scheitert ein Schritt, wird der Entwurf gelöscht.
- Drosselung: Bei `Retry-After` über 30 s oder mehr als 60 s Wartezeit je Vorgang Abbruch statt Blockieren, danach
  Nachlauf per WP-Cron (Hook `hbaes_entrasync_nachlauf`, Filter `hbaes_entrasync_drosselung_budget`).
- SSO: Signaturprüfung des ID-Tokens (RS256, Schlüssel des Mandanten aus JWKS, Cache 1 Tag, neu laden bei unbekannter
  Schlüssel-ID). Abmeldung in beide Richtungen (Option *Abmeldung in beide Richtungen*, Standard an): WordPress → Microsoft
  per `logout_redirect`, Microsoft → WordPress per Front-Channel-Logout mit `sid`.
- Rollenzuordnung: Hinweis „Verwaltete Rollen“ im Benutzerprofil und Spalte *Entra ID* in der Benutzerliste.
- Block *Entra-Profil*: Vorschau mit echten Werten im Editor (REST-Route `hbaes-entrasync/v1/profil`).

### 1.5.0

- Protokoll mit Einzelheiten je Lauf, auch im Probelauf und beim Einzelabgleich: angelegte, aktualisierte (mit
  geänderten Feldern bzw. Foto/Rollen), deaktivierte (Grund: in Entra ID deaktiviert oder fehlt) und reaktivierte
  Benutzer, zugewiesene und entzogene Rollen (Rollenzuordnung, Standardrolle) und Entra-Rollen sowie angelegte,
  umbenannte und gelöschte Entra-Rollen. Je Zeile höchstens 100 Einträge, Meldung höchstens 60 000 Bytes.
- Ergebnis eines Abgleichs mit neuem Schlüssel `details` (Backend-Hinweis und WP-CLI bleiben kurz).

### 1.4.0

- Rollenzuordnung Entra-Gruppe → WordPress-Rolle (Tabelle auf dem Tab *Synchronisierung*): zugeordnete Rollen werden
  vergeben und entzogen, ohne zugeordnete Rolle gilt die Standardrolle. Wirkt beim Abgleich, beim Gruppenabgleich und bei
  der Anmeldung. Administratoren, Entra-Rollen und von Hand vergebene andere Rollen bleiben unverändert.
- Block *Entra-Profil* mit Unterblöcken je Profilfeld (Autor des Beitrags oder gewählter Benutzer).
- Wiederholung bei Drosselung durch Graph (429, 503, bei Abfragen auch 504) mit `Retry-After`, höchstens dreimal.
- Löschfrist als Feld auf dem Tab *Synchronisierung* (1–365 Tage, Standard 30).
- Deaktivierte Benutzer: Anwendungspasswörter werden abgewiesen. Bei der Deinstallation werden übrige deaktivierte
  Benutzer gesperrt (zufälliges Passwort, unbrauchbare E-Mail, keine Sitzungen und Anwendungspasswörter).
- Protokoll speichert die Zahl unveränderter Benutzer (Spalte `unveraendert`, Schema-Version 3).

### 1.3.0

- E-Mail-Versand über Microsoft Graph (`sendMail`, Anwendungsberechtigung `Mail.Send`): neuer Tab *E-Mail* mit
  Absenderpostfach, *Gesendete Elemente* (Standard an) und Testmail, WP-CLI `entrasync testmail`. Fehler landen im
  Protokoll (Auslöser `mail`), kein Rückfall auf den Server.
- Benötigt WordPress 6.8 (`WP_PHPMailer`).

### 1.2.0

- Verknüpfte Benutzer ohne Rolle (außer Entra-Rollen) bekommen beim Abgleich die Standardrolle, auch bei der Anmeldung.
- Neue Option *Deaktivierte Benutzer löschen* (standardmäßig aus): löscht Benutzer, die seit mindestens 30 Tagen
  deaktiviert sind und weder Rolle noch Beiträge noch Kommentare haben, bei jedem vollständigen Abgleich und bei der
  Deinstallation. Der Zeitpunkt der Deaktivierung steht im Meta `hbaes_entrasync_deaktiviert_seit`. Bei früher
  deaktivierten Benutzern beginnt die Frist mit dem ersten Lauf. Filter `hbaes_entrasync_hat_inhalte` und
  `hbaes_entrasync_loeschfrist`.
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
- Übersetzungsvorlage `languages/hbaes-entrasync.pot`, Textdomain wird geladen.

### 1.0.0

- Erste stabile Version. Umfang wie 0.5.0: Benutzerabgleich mit Profilfeldern und Profilfoto, Gruppen als Rollen,
  White-/Blacklists, Kontenzuordnung, eigener Gruppenabgleich, Gruppenrollen bei der Anmeldung, Einstellungsseite mit
  Tabs und Protokoll mit Aufbewahrung von 3 Monaten.
- Schnittstellen (Optionen, Hooks, WP-CLI, PHP-Dienste in [api-spec.md](docs/api-spec.md)) gelten ab jetzt als stabil.
  Inkompatible Änderungen gibt es nur mit einer neuen Hauptversion.

### 0.5.0

- Eigener Gruppenabgleich (Buttons *Nur Gruppen abgleichen* / *Probelauf (nur Gruppen)*, `studio wp entrasync gruppen`).
- Gruppenrollen werden auch bei der Anmeldung für den angemeldeten Benutzer abgeglichen (`transitiveMemberOf`).
- Vorhandene Konten zuordnen: Kontenzuordnung `wp-benutzername = UPN/E-Mail/Objekt-ID`, optional über den Benutzernamen.
- Option *Neue Benutzer anlegen* (aus = nur vorhandene Konten abgleichen).

### 0.4.0

- Einstellungsseite mit Tabs: Konfiguration, Synchronisierung, Protokoll. Jeder Tab speichert nur seine Felder.
- White-/Blacklists für Benutzer und Gruppen, mehrere Einträge, Platzhalter `*` und `%`.
- Protokoll wird täglich aufgeräumt, Aufbewahrung 3 Monate (vorher 90 Tage und nur nach Cron-Abgleichen).

### 0.3.0

- Abhängigkeit zum Plugin Members (`Requires Plugins: members`).
- Alle Entra-Gruppen als WordPress-Rollen „Entra: <Gruppenname>“ ohne Rechte, transitiv den verknüpften Benutzern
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
