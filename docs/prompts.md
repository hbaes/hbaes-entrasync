# Prompts

Alle Eingaben an Claude Code bei der Entwicklung des Plugins, wörtlich und chronologisch, nach Sitzungen gegliedert.
Die erste Fassung des Plugins (0.1.0) war beim Start von Claude Code in diesem Ordner schon vorhanden. Bis
2.0.0 lag das Plugin im Ordner `hbaes-azuresync`. Antworten, Werkzeugausgaben und Systemhinweise sind nicht enthalten,
doppelt protokollierte Eingaben (fortgesetzte Sitzung) nur einmal. Zeiten in Ortszeit. E-Mail-Adresse und Gruppen-ID sind durch Platzhalter ersetzt.
Stand: 2026-12-18, 162 Eingaben.

## 2026-12-14 – Sitzung 40f41605 (Ordner `hbaes-azuresync`)

**13:06**

> /init

**13:06**

> 1

**13:20**

> lege die architectur aus  docs\architecture.md, die roadmap nach docs\roadmap.md, die api specifications nach docs\api-spec.md

**13:23**

> eigenes git-repository

**13:24**

> git remote https://github.com/hbaes/hbaes_azuresync.git

**13:25**

> erstelle eine README.md für das Plugin

**13:26**

> ja bitte

**13:35**

> führe composer lint aus

**13:42**

> Graph-Fehler 403: Insufficient privileges to complete the operation.

**13:46**

> ja bitte

**13:48**

> recht ist gesetzt

**13:54**

> welche felder werden gesynced?

**13:57**

> füge entra-properties hinzu: Telefon, Position (jobTitle), Abteilung, Manager, Adresse, Telefon, und nimm das Profilfoto als WordPress Profilbild.

**14:07**

> snychronisiere alle Microsoft 365

**14:08**

> stop

**14:08**

> snychronisiere alle gruppen lokal. erzeuge Rollen dafür mit Präfix Azure:

**14:28**

> trage abhängigkeit zu members plugin ein

**14:29**

> ja bitte

**14:31**

> teile die einstellungs seite auf. Protokoll auf eigenen tab, Synchronisierungseinstellungen auf einen Tab, Konfiguration auf einen tab.
> Protokoll benötigt cleanup schedule nach 3 monaten
> aktuell ist AlleBenutzer (/Gruppe) eingetragen als Benutzerfilter
> Implementiere für benutzer eine white/blacklist sowie für die Gruppen eiune White/Blacklist. jede kann mehrere einträge haben, auch %*

**14:44**

> beim syncen der gruppen synchronisiere die gruppenmitgliedschaften mit den vorhandenen Benutzern.

**15:49**

> ja bitte

**15:58**

> version 1.0

**16:00**

> ja bitte

**16:01**

> erstelle ein GitHub-Release für v1.0.0

**16:02**

> hänge eine installierbare ZIP an das Release an

**16:03**

> installiere die ZIP auf einer Testsite

**16:07**

> implementiere offene punkte

**16:25**

> erstelle ein GitHub-Release für v2.0.0

**17:54**

> Berechtigungen (`User.Read.All`, ggf. `GroupMember.Read.All`) sind erteilt

**17:55**

> ja bitte

**18:03**

> Sicherheitsgruppe ist angelegt, Gruppen-ID eintragen

**18:07**

> es belibt bei der sicherheitsgruppe <Objekt-ID der Sicherheitsgruppe>

**18:07**

> ja bitte

**18:08**

> offener punkt

**18:10**

> sind entfernt

**18:10**

> ja bitte

**18:11**

> Redirect-URI ist eingetragen

**18:23**

> http://localhost:8882/wp-login.php es kommt weisse seite nach anmeldung

**18:29**

> ja bitte

**19:45**

> Anmeldung mit Microsoft funktioniert jetzt

**19:46**

> ja bitte

## 2026-12-14 – Sitzung 008ff3e9 (Ordner `hbaes-azuresync`)

**19:49**

> /clear

**19:49**

> offene punkte

**19:52**

> bestehende rollen sollen beim Abgleich angepasst werden.
> neue Übersetzung ins Englische
> deaktivierte Benutzer ohne Rollen löschen, wenn kein Content von Ihnen existiert.

**20:03**

> erst nach 30 Tagen deaktiviert

**20:06**

> ja bitte

**20:11**

> Graph E-Mail als Mailsystem umsetzen

**20:31**

> Mail.Send ist hinzugefügt

**20:33**

> RBAC for Applications?

**20:47**

> ja bitte so umgesetzt

**20:51**

> ja bitte committen

**21:21**

> Testmail jetzt nochmal senden

**21:22**

> ja

**21:22**

> offene punkte

**21:26**

> Retry bei 429 mit Retry-After umsetzen
> deaktivierte Benutzer sollen gesperrt werden
> bitte die Löschfrist als Feld im Tab Synchronisierung anlegen.
> erstelle eine mapping tabelle oder zuordnungsliste in der man Entra-Gruppe zu WordPress-Rolle mappen kann.
> vorhandene rollen anpassen.
> ertelle Gutenberg Block mit allen Profilfeldern als einzelner Sub-Block zur Auswahl.
> Protokolliere die Anzahl der nicht geänderten Benutzer beim Sync

**06:03**

> ja bitte committen und push

**06:10**

> ins Log noch wem Rollen entzogen wurden also generell mehr details

**06:20**

> ja bitte committen und push

**06:24**

> offene punkte

**06:38**

> bitte umsetzen: 1, 2, 3, 5, 6 und zusätzliich alle mail aktionen ins Log. eventuell split der logfiles AzureSync und Mail

**07:39**

> details zu 1

**07:40**

> Mail.ReadWrite als Anwendungsberechtigung erteilen und per RBAC for Applications

**07:41**

> bitte in readme mitaufnehmen

**07:44**

> ja bitte

**07:48**

> ja bitte

**07:48**

> erledigt 1, 2. 3 geht nicht weil studio nur http läuft

**07:49**

> an <E-Mail-Adresse> senden

**07:52**

> ja bitte

**07:53**

> offene punkte

**07:55**

> implementiere 2, 3, 4, 5, des weiteren ein gutenberg block mit Liste oder tabelle der Entra-Profil-Daten nach filter. eventuell mit Detail button um zum einzelnen profil zu kommen

**08:18**

> ja bitte

## 2026-12-15 – Sitzung e8578d71 (Ordner `hbaes-azuresync`)

**10:28**

> open topics

**10:29**

> ja beide bitte

**10:58**

> ja bitte

**10:59**

> ja bitte pushen

**10:59**

> teste die Profilliste im Browser

**11:45**

> ja bitte committen und pushen

**11:47**

> bitte E-Mail in die Prfil blöcke (Liste, Block) mitaufnehmen.
> Abteilung als 1:n feld, kommagetrennt behandeln

**11:55**

> Hallo

**11:55**

> ja bitte

**11:56**

> zeige die abteilungen in der Profilübersicht wahlweise als liste

**11:59**

> ja bitte

**13:47**

> kann man die lifetime des App Secret auslesen und in den einstellungen anzeigen lassen?

**13:50**

> 1 bis 5. was meinst du bei a

**13:51**

> ja, mit Application.Read.All umsetzen, berechtigung schon in entra gesetzt

**15:02**

> ja bitte

**15:08**

> open topics

**15:10**

> Immer CC und BCC umsetzen

**15:27**

> ja bitte

**15:28**

> open topics

**15:43**

> Erinnerungsmail zum Secret-Ablauf umsetzen

**16:03**

> ja bitte

**16:03**

> open topics

**16:04**

> Login-Fenster schöner machen

**16:14**

> ja bitte

**16:15**

> erlaube ein hintergrundbild als alternative für den login screen

**16:20**

> ja bitte

**16:21**

> erstelle bitte auch einen gutenberg block für den Login. gruppiere alle Plugin blöcke in einer Gruppe

**16:28**

> ja bitte

**16:30**

> open topics

**16:32**

> Fehlermeldung im Anmeldeblock anzeigen umsetzen

**16:37**

> ja bitte

**16:39**

> open topics

**16:39**

> 4

**16:51**

> ja bitte

**16:52**

> open topics

**16:53**

> Gespeicherte Mails mit Tab und Popup umsetzen, 30 Tage

**17:40**

> ja bitte

**17:41**

> open topics

**17:42**

> 1,2,3,4,5

**17:59**

> ja bitte

**18:04**

> wie kann smtp testmail getestet werden?

**18:07**

> ja bitte, SMTP-Testmail-Knopf einbauen, die mail ging nach dem graph 404 fehler nicht gesendet werden. beim SMTP Alle Zertifikate akzeptieren einbauen

**18:13**

> ja bitte

**18:15**

> neuer versuch email zuzustellen verwendt smtp nicht ?

**18:20**

> Über Azure-Sync bitte als eigenen Tab

**18:23**

> Split die Seite Konfiguration: Neu Entra - alles was Entra Konfiguration betrifft, 2. Seite SSO

**18:27**

> ja bitte

**23:31**

> resume

**23:33**

> open topics

**23:34**

> SMTP sofort bei vorübergehenden Fehlern als Option einbauen

**06:04**

> ja bitte

**06:05**

> open topics

**06:41**

> Nachlauf für Einzelabgleich umsetzen

**07:01**

> ja bitte

**07:19**

> open topics

**07:20**

> Entsperr-Befehl für gesperrte Benutzer umsetzen

**07:41**

> ja bitte

**07:42**

> open topics

## 2026-12-17 – Sitzung 5a7248e6 (Ordner `hbaes-azuresync`)

**06:29**

> open topics

**06:30**

> erstelle readme.txt nach wordpress.org vorgaben

**06:33**

> ja, README korrigieren und committen. hbaes ist mein GitHub-Name, Sprache englisch, ändere Namen, erstelle Screenshots

**07:11**

> ja bitte

**07:23**

> ja bitte screenshots neu aufnehmen

**07:28**

> Redirect-URI anpassen erledigt
> Lösche die Datenbank sicherung

**07:29**

> push es und benenne das repository um in hbaes-entrasync

**07:30**

> ja

**07:30**

> erstelle ein Release 2.0.0 auf GitHub

## 2026-12-17 – Sitzung c8b253a4 (Ordner `hbaes-entrasync`)

**08:02**

> split plugin. alle mail functionalität in neues plugin hbaes-entra-graphmail

**10:17**

> ja bitte

**10:19**

> bitte neue screenshots machen

**12:42**

> ja bitte

**12:43**

> push und lege ein neues repository an bitte

**12:44**

> ja bitte

**12:48**

> im graphmail: einstellung "Verbidnung" an 2. Stelle. Bitte umbenennen "Entra ID" ? und a nerste Stelle.
> Dazu auch alle felder für den Ablauf des Client Secret hinzufügen bitte

**13:52**

> ja bitte

## 2026-12-18 – Sitzung 4eb7b253 (Ordner `hbaes-entrasync`)

**06:54**

> offene punkte

**06:55**

> 4

**07:07**

> ja

**07:09**

> ja

**07:10**

> offene punkte

**07:11**

> 5, bei 2 +französisch, niederländisch, italienisch

**09:22**

> ja

**09:24**

> offene punkte

**09:24**

> 2 und 3 wie vorgeschlagen

**09:39**

> ja

**09:41**

> offene punkte

**09:42**

> ja bitte

**09:46**

> für ko-fi link: https://ko-fi.com/hbaes71900 und Bye Me A Coffee link: https://buymeacoffee.com/hbaes in readme.rd und readme.txt hinzu

**09:48**

> ja

**09:49**

> neues github release

**09:55**

> speichere alle promts nach docs
