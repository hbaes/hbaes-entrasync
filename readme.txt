=== Sync for Microsoft Entra ID ===
Contributors: hbaes
Donate link: https://ko-fi.com/hbaes71900
Tags: azure, entra-id, microsoft-graph, single-sign-on, user-sync
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.2
Requires Plugins: members
Stable tag: 3.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Syncs WordPress users with Microsoft Entra ID (Azure AD) via Microsoft Graph: users, roles, profile fields, photos and SSO.

== Description ==

Sync for Microsoft Entra ID keeps your WordPress users in line with Microsoft Entra ID (formerly Azure AD). Entra ID is the source of truth: the plugin creates, updates, deactivates and reactivates WordPress accounts, but it never writes anything back to Entra ID. To send WordPress e-mail through Microsoft Graph as well, use the separate plugin Graph Mail for Microsoft Entra ID.

= User synchronisation =

* Creates WordPress users from Entra ID and keeps first name, last name, display name and e-mail up to date.
* Links existing accounts by e-mail, a fixed account mapping or (optionally) the user name instead of creating duplicates. After that, accounts are matched permanently by the Entra object ID.
* Limit the sync to the (nested) members of one group, or filter users with white- and blacklists (wildcards `*` and `%`).
* Deactivates users who are disabled in Entra ID (or missing, if enabled): roles are removed, logins and application passwords are rejected, all sessions end. Reactivation restores the previous roles.
* Optionally deletes users who have been deactivated longer than a grace period (1–365 days) and own no posts or comments.
* Triggers: WP-Cron (hourly, twice daily, daily), a button in the admin, WP-CLI and every login (for the user logging in).
* Dry run shows what would change without changing anything.

= Roles =

* **Role mapping:** map Entra groups to WordPress roles. Members get the role, leavers lose it. Manually assigned other roles, Entra roles and administrators stay untouched.
* **Groups as roles:** every Entra group becomes a role "Entra: <group name>" without capabilities, assigned in addition to the main role. Renamed and deleted groups are followed.
* Roles managed by the sync are locked in the profile, in bulk actions, WP-CLI and code, so manual changes cannot drift.

= Profile fields and photo =

* Job title, department, phone, mobile, address and manager are stored as user meta and shown read-only in the user profile.
* The Entra profile photo is used as the WordPress avatar (256×256, downloaded only when it changed).

= Blocks =

* **Entra profile:** shows a user's profile (post author or chosen user), each field as its own inner block.
* **Entra profile list:** table or cards of linked users with fixed filters, visitor search, drop-down filters, pagination and a detail page.
* **Entra login:** "Sign in with Microsoft" button and password form on any page.

= Single sign-on =

* "Sign in with Microsoft" on the login page (OpenID Connect, authorization code flow with PKCE, ID token signature checked against the tenant keys). Password login stays available.
* Missing accounts are created or linked with the same rules as the sync.
* Optional sign-out in both directions (WordPress → Microsoft and front-channel logout).
* Login page styling: site logo, background colour or image, accent colour.

= Summary e-mail =

* Optional daily or weekly summary of sync runs, changed users and the client secret expiry. With Graph Mail for Microsoft Entra ID it also covers e-mail delivery.

= Safeguards =

* Administrators are never deactivated.
* If Graph returns no users, or the lists exclude everyone, nobody is deactivated.
* Parallel runs are locked; throttling (429/503) is retried with `Retry-After` and rescheduled instead of blocking.
* New users and profile changes do not trigger e-mails.
* Warning and reminder e-mail before the client secret expires.

= WP-CLI =

`wp entrasync ausfuehren [--probelauf]`, `gruppen`, `status`, `protokoll`, `bericht`, `gesperrte`.

= Languages =

The source language of the plugin is German. English (en_US, en_GB), French (fr_FR), Dutch (nl_NL) and Italian (it_IT) translations are included.

= Support the development =

If the plugin is useful to you, you can support its development with a coffee:

* Ko-fi: https://ko-fi.com/hbaes71900
* Buy Me a Coffee: https://buymeacoffee.com/hbaes

== External services ==

This plugin connects to Microsoft services. Without them it does nothing. All connections are made from your server, only after you have entered a tenant ID, client ID and client secret.

**Microsoft identity platform (login.microsoftonline.com)**

* Purpose: obtaining access tokens for Microsoft Graph, single sign-on and sign-out, and downloading the tenant's public signing keys.
* Data sent: tenant ID, client ID, client secret, requested scopes; for single sign-on the authorization code, PKCE verifier and redirect URI. The browser of a user who signs in with Microsoft is redirected there.
* When: at every sync and single sign-on, and when a cached token or key expires.

**Microsoft Graph (graph.microsoft.com)**

* Purpose: reading users, groups, group memberships, profile photos and the expiry date of the app's client secret. Nothing is written.
* Data sent: the access token, object IDs of users and groups.
* When: at every sync (cron, button, WP-CLI, login) and once a day for the secret expiry check.

Microsoft terms of use: https://www.microsoft.com/legal/terms-of-use
Microsoft privacy statement: https://privacy.microsoft.com/privacystatement

== Installation ==

1. Install and activate the plugin [Members](https://wordpress.org/plugins/members/). The plugin cannot be activated without it.
2. Upload the plugin folder to `/wp-content/plugins/` or install it through the Plugins screen, then activate it.
3. In the Microsoft Entra admin center, create an app registration. Under *API permissions → Microsoft Graph → Application permissions* add `User.Read.All` (and `GroupMember.Read.All` for groups, optionally `Application.Read.All` for the secret expiry date). Grant admin consent and create a client secret.
4. Recommended: put the secret into `wp-config.php` instead of the database: `define( 'HBAES_ENTRASYNC_CLIENT_SECRET', '…' );`
5. Go to *Settings → Sync for Microsoft Entra ID*, enter tenant ID and client ID on the *Entra ID* tab and adjust the *Synchronisation* tab.
6. Run a dry run, check the result, then run the first sync or enable the schedule.

Single sign-on: copy the redirect URI from the *SSO* tab into the app registration (*Authentication → Web*) and enable SSO.

E-mail through Microsoft Graph: install the separate plugin Graph Mail for Microsoft Entra ID. It uses the credentials of this plugin unless you enter its own.

== Frequently Asked Questions ==

= Does the plugin change anything in Entra ID? =

No. It only reads from Entra ID.

= Where did the e-mail features go? =

Since 3.0.0 they are a separate plugin, Graph Mail for Microsoft Entra ID. When activated, it takes over the settings, the SMTP password, the mail log and undelivered mail automatically. Until then WordPress sends e-mail through the server and a notice in the admin reminds you.

= Why does it require the Members plugin? =

Users can have several roles (main role plus Entra roles). WordPress core shows only one role per user; Members shows all of them and lets you grant capabilities to the Entra roles.

= How do new users sign in? =

New users get a random password. They sign in with Microsoft (SSO) or set a password via "Lost your password?".

= What happens if Graph returns an error or no users? =

The run ends with status "error" or "partial" and nothing is deactivated. Throttled runs are rescheduled automatically.

= What happens when I delete the plugin? =

Its tables, options, user meta, photos and Entra roles are removed. WordPress users stay. Deactivated users are locked (random password, unusable e-mail address) because the plugin's login block disappears; a later reinstall restores them, and `werkzeuge/entsperren.php` unlocks them without the plugin (uninstall copies it to `wp-content/uploads/hbaes-entrasync-entsperren/` when locked users remain).

= Where is the client secret stored? =

Preferably in `wp-config.php` (constant `HBAES_ENTRASYNC_CLIENT_SECRET`). If entered in the settings, it is stored in an option without autoload and never displayed again.

== Screenshots ==

1. Synchronisation settings with status overview, user filters and options.
2. Connection to Microsoft Entra ID with the expiry date of the client secret.
3. Log of every sync run with details on who was created, updated or deactivated.
4. Read-only Entra ID profile fields and managed roles in the user profile.
5. Profile list block with search and department and city filters.
6. "Sign in with Microsoft" on the login page.
7. Daily or weekly summary by e-mail.

== Changelog ==

= 3.3.1 =
* Fix: The status overview often showed "Expiry unknown" for the client secret although the Entra ID tab knew the date. The stored expiry is now only discarded when the tenant, client ID or secret change, not when other tabs are saved.

= 3.3.0 =
* The "Synchronise now" buttons (including dry run and groups only) run in the background via WP-Cron. The page returns immediately and shows the result as soon as it is available.
* Uninstall copies the unlock script to wp-content/uploads/hbaes-entrasync-entsperren/ when locked users remain.

= 3.2.0 =
* New translations: French (fr_FR), Dutch (nl_NL) and Italian (it_IT).
* Profile list block scales better: search, filters, sorting and paging work on a lightweight index, full user objects are only loaded for the visible page.

= 3.1.0 =
* Throttling by Microsoft Graph no longer delays sign-in: login and first sign-in with Microsoft never wait, a follow-up run for that user is scheduled instead (first sign-in with Microsoft shows "temporarily unavailable").
* "Synchronize now" and the client secret check in the admin wait at most 10 seconds, then a follow-up run is scheduled. Cron, WP-CLI and follow-up runs still wait up to 60 seconds.
* Group suggestions on the *Synchronization* tab never wait for Graph.

= 3.0.0 =
* Breaking: sending e-mail through Microsoft Graph (mail log, undelivered mail, retries, SMTP fallback) moved to the separate plugin Graph Mail for Microsoft Entra ID. Without it WordPress sends e-mail through the server again.
* Graph Mail takes over the mail settings, SMTP password, mail log and undelivered mail when it is activated. Until then they are kept, and a notice in the admin reminds you.
* The summary e-mail stays in this plugin (new tab *Summary*).
* Removed: `wp entrasync testmail` and `wp entrasync mailprotokoll` (now `wp graphmail testmail` and `wp graphmail protokoll`).

= 2.0.0 =
* Renamed from "Azure-Sync" to "Sync for Microsoft Entra ID".
* New identifiers: folder and text domain `hbaes-entrasync`, prefix `hbaes_entrasync_`, constants `HBAES_ENTRASYNC_*`, blocks `hbaes-entrasync/…`, WP-CLI command `wp entrasync`, group roles `entra_…` / "Entra: …".
* Existing data (settings, logs, user meta, roles and their assignments, blocks in content, scheduled events, profile photos) is migrated automatically on first load.
* Breaking: the old hooks, constants and the `wp azuresync` command are gone. The single sign-on redirect URIs changed (`action=entrasync_sso`, `action=entrasync_abmelden`) and must be updated in the app registration.
* Upgrading from 1.x: the new version installs into its own folder. On activation it deactivates a still active 1.x and shows a notice; the old entry can then be deleted under Plugins.
* Dates and times in the admin (logs, undelivered mail, status overview) use the site's date and time format.

= 1.22.0 =
* New: script `werkzeuge/entsperren.php` unlocks users locked during uninstall without the plugin.

= 1.21.0 =
* Throttling at login waits at most 10 seconds and reschedules a follow-up run for that user only.

= 1.20.3 =
* New option: use SMTP immediately on temporary Graph errors.

= 1.20.2 =
* "Resend" uses the SMTP fallback if Graph fails or is disabled.
* New tabs *Entra ID*, *SSO* and *About*.

= 1.20.1 =
* SMTP test mail button and `testmail --smtp`, option to accept all certificates.

= 1.20.0 =
* New settings page design with status overview.
* Automatic retries for undelivered mail, SMTP fallback, summary "only on problems".

= 1.19.0 =
* Undelivered mail is stored encrypted for 30 days and can be viewed, resent or discarded.

= 1.18.0 =
* Daily or weekly summary e-mail.

= 1.17.0 =
* Login block shows error messages on the same page.

= 1.16.0 =
* New block "Entra login", block category "Azure-Sync" (since 2.0.0 "Sync for Microsoft Entra ID").

= 1.15.0 =
* Background image for the login page.

= 1.14.0 =
* Login page styling: logo, colours, Microsoft button on top.

= 1.13.0 =
* Reminder e-mail before the client secret expires.

= 1.12.0 =
* Always CC / always BCC for mail via Graph.

= 1.11.0 =
* Client secret expiry date and admin warning.

= 1.10.0 =
* Several departments shown as a list.

= 1.9.0 =
* E-mail field in the profile blocks, department as multi-value field.

= 1.8.0 =
* Role lock for bulk actions, WP-CLI and code; profile list with server-side search and pagination.

= 1.7.0 =
* Locked roles in the profile, restore after reinstall, profile list block, British English.

= 1.6.0 =
* Mail log, attachments up to 150 MB, SSO signature check and sign-out in both directions.

= 1.5.0 =
* Detailed log entries (who was changed and why).

= 1.4.0 =
* Role mapping, profile block, throttling retries, grace period for deletion.

= 1.3.0 =
* E-mail via Microsoft Graph.

= 1.2.0 =
* Default role for linked users without role, delete deactivated users, English translation.

= 1.1.0 =
* Single sign-on with Microsoft, photo check interval, translation template.

= 1.0.0 =
* First stable release.

== Upgrade Notice ==

= 3.0.0 =
Sending e-mail through Microsoft Graph is now a separate plugin. Install and activate Graph Mail for Microsoft Entra ID, otherwise WordPress sends e-mail through the server again. Settings and mail log are taken over automatically.

= 2.0.0 =
Renamed plugin with new identifiers. Install it next to 1.x and activate it: 1.x is deactivated and its data is migrated automatically. Rename HBAES_AZURESYNC_* constants in wp-config.php, update the SSO redirect URIs in Entra ID and replace `wp azuresync` with `wp entrasync` in scripts.
