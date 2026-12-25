# AVP-PvH Members Plugin

WordPress plugin for AVP Philips van Horne to manage members, camp participation, and fees, integrated with OpenLDAP and Authelia.

## Features

- **OAuth2 Login:** Members link a Google or personal Microsoft account once. The website recognises the account by its OpenID Connect issuer and subject, including when a different alias is used.
- **SSO Password Login:** Authelia username+password login via "Inloggen met wachtwoord" using a 1FA SSO callback (`/avpvh-sso/`).
- **Verified login aliases (opt-in):** Extra confirmed addresses also work with the same Authelia password; the primary address stays the destination for mailing lists and account messages. Setup and rollback: [README-login-aliases.md](README-login-aliases.md).
- **Step-Up 2FA:** Normal member access requires only 1FA (OAuth or password). Stepping up to administrative areas (`/wp-admin/**`) triggers Authelia two-factor authentication (TOTP/WebAuthn).
- **Auto-login via proxy header:** When an Authelia session is active, `HTTP_REMOTE_USER` is trusted for automatic WP session setup.
- **Identity Management:** OpenLDAP (`ou=avpvh,dc=nl`) is the single source of truth for identity (emails, user IDs, groups). Fast local SQL JOINs via the `pvh_avm_directory_users` cache table.
- **Access Control:** Bypasses post passwords for active members; shows notices to ex-members.
- **Admin UI:** Member list, detail views, fee management, and roles/delegation in the WordPress backend.
- **Deleting an activity:** *Activiteiten → Activiteit verwijderen* deletes an activity only when nothing refers to it: no participants, and nothing reported by other plugins through the `avpvh_activity_delete_blockers` filter (`fn(array $reasons, int $activity_id): array`, add one readable reason per kind of data; avpvh-bookkeeping reports its rates, fee items, transactions and payment requests). While avpvh-bookkeeping is active without that filter, deleting is blocked. Afterwards `avpvh_activity_deleted` fires with the id and the old row.
- **Ledenbeheer list:** Sorting and filtering sit under the column headers (text filters, or tri-state checklists for Status, Contributie and Kenmerken), with a search box that also matches recorded name variants and a *Kolommen* menu whose choice is remembered per browser. It is the same component as avpvh-bookkeeping's tables (`assets/sortable-table.js`). Links can pre-fill filters: `?page=avpvh-members&f_status=Bezoeker`, `&f_last_name=…`, `&s=…`. After every filter change the table dispatches an `avpvh-table-filtered` event (`detail: {visible, total}`) for page-specific extras such as footer totals. Other plugins use it through the registered handles `avpvh-sortable-table` (script and style, front end and admin).
- **Login attempts (*Loginpogingen*):** separate steps show accepted passwords, accepted or rejected second factors, and the website login result. Click the login name to see that account’s steps. Only `success` (*Website-login gelukt*) means WordPress created a session; `password_ok` and `second_factor_ok` are Authelia authentication steps and can also belong to another connected site. A stopped flow is visible without labelling every missing website login as a failure. The separate docker-scripts `authelia-login-attempts.py` cron job imports Authelia’s accepted and rejected steps every 15 minutes; deploy its flow-aware version after plugin 1.0.164 / schema 2.46. Authelia is shared by all sites: with the target URL in each row (`request_uri`), only steps for this site's domain (or a subdomain) are kept; a step without a target URL (a login on the portal page itself) is kept only for a member. Copies of other sites' steps imported before that are removed. Its v2 checkpoint backfills the last 30 days once, retaining existing rows through unique `external_id` values. Storage errors leave the checkpoint unchanged. Failed website hand-overs are logged as `no_member` or `no_account`. A conflict between the current WordPress session and LDAP login is logged as `identity_mismatch` before both sessions end. A known login name is retained for these events even if the contact email fails syntax, DNS or disposable-domain checks; invalid email fields are left empty. Names link to the member profile for users with Ledenbeheer; authentication history keeps the existing Loginpogingen permission.
- **Page permissions:** Which roles see Ledenbeheer, Activiteiten, Loginpogingen and DMARC-rapporten, and who manages the mailing lists, is a matrix on *Paginarechten*, editable by the voorzitter and the IT-beheerder (directory group `it-beheer`). Defaults keep the original rules (secretaris/penningmeester for members, secretaris for activities) plus the IT-beheerder everywhere, and the bestuur for mailing lists; DMARC-rapporten is IT-beheerder only by default. *Ledenbeheer: oude adressen* (secretaris and IT-beheerder by default) decides who sees ended addresses: without it Ledendetail shows the current and future address only, and the address handlers refuse an ended one; Leden samenvoegen (with Adressen opschonen) also needs it, since it shows both records' whole history. That screen shows the report that `dmarc-reports.py` (docker-scripts) publishes as a page (ID in option `avpvh_dmarc_page_id`); the page's own URL redirects to it, or to the home page for anyone else. Instellingen, Leden samenvoegen and Rollen & delegatie keep fixed rules.
- **Student status review** is under *Ledenbeheer → Studentstatus controleren*. Active members younger than 26 with a known birth date or year are listed from the current contribution or camp student rate’s minimum age. The reference date is January 1 for contributions and the start date for camp. A student rate without a lower bound uses the adult bracket. Activities without a student rate are ignored. Existing students and explicit bookkeeping decisions for this year are excluded. Confirming a non-student persists until an administrator changes the profile. This review does not change fees or yearly accounting records.
- **Birth date and birthplace:** entered and seen in Ledenbeheer (Ledendetail and the profile in admin mode); the person sees their own on their profile and may keep less there: remove the birthplace, and from 26 (certainly, so with only a year from the year after) shorten the date to the year or remove it. Below 26 the exact date is needed for the contribution and the student review; no birth date counts as adult. Not in the ledenlijst, mailing lists or to housemates.
- **Mailing delivery for members without email** uses a current partner's address, then a parent's. An address supplied with a book order still takes priority for that order. The first eligible link in registration order wins within each group. Deceased or excluded contacts are skipped. Newsletters require both people to have opted in. Delivery never changes a profile or redirects security messages.
- **Mailings:** *AV-PvH Leden → Mailings* sends an e-mail to one or more mailing lists (*Verzendlijsten*), one mail per person, never BCC. Mail goes out through the site account (FluentSMTP); recipients see the sender name "AV Philips van Horne" and replies go to info@, unless a list sets its own name, its own reply address or "geen antwoorden" (Reply-To no-reply@, which has no mailbox, and a footer line that replies are not read). The sending address per list is one FluentSMTP has a connection for (default: the reply address if the site can send from it, otherwise FluentSMTP's default); the page only offers those. Per mailing, one copy ("[Kopie] …", with a line naming the lists, the number of recipients and the sender) goes to each list's reply address (info@ for "geen antwoorden"), so the group's mailbox shows what the site sent; a list can switch this off. The book lists reply to boek@. A mailing is a draft first (rich text, or an uploaded `.html` file), with a preview, a test mail to yourself and a confirmation with the number of recipients. Sending fixes the recipients in `avm_mailing_recipients` and goes out in batches of 20 (the first in the request, the rest via WP-Cron, resumed when the page is opened); per recipient the archive keeps the address, sent or failed and the error. No open or click tracking. A mailing list is a selection from the member administration: the union of its sources (directory group, kenmerk, status, activity, book-order choice from avpvh-bookkeeping, or one picked person), optionally only certain statuses, minus excluded people. Nobody is typed in by address. The bestuur (Paginarechten *Mailings: verzendlijsten beheren*) creates and manages every list; per list, owner groups change its sources, exclusions and senders, and sender groups send to it and see who is on it (names only; owners also see the addresses). A newsletter list only reaches people with the newsletter box ticked on their profile, whatever its sources; each newsletter mail says how to stop it. Classes: `AVPVH_Mailing_Lists` (storage, who a list reaches), `AVPVH_Mailing_List_Sources`, `AVPVH_Mailing_List_Rights`, `AVPVH_Mailings` (drafts, recipients), `AVPVH_Mailing_Sender` (batches), `AVPVH_Mailing_Mail`, and the admin page `AVPVH_Mailings_Admin` with `AVPVH_Mailing_Lists_Admin`.

## Architecture

```
Browser ──► nginx ──auth_request──► Authelia ──LDAP──► OpenLDAP (ou=avpvh,dc=nl)
                 └── HTTP_REMOTE_USER header ────────► WordPress
                                                           └── avpvh-members plugin
                                                                 ├── pvh_avm_directory_users (read cache)
                                                                 └── pvh_avm_* tables (business data)
```

### Authentication flows

| Flow | When | Factor Level |
|------|------|--------------|
| Google / Microsoft OAuth2 | Member logs in via `/avpvh-login/` using a linked personal account | 1FA |
| Authelia (wachtwoord) | Member logs in via Authelia with username + password via `/avpvh-sso/` | 1FA |
| Proxy header (auto-login) | Authelia session active; `HTTP_REMOTE_USER` passed by nginx to WordPress | 1FA or 2FA |
| Step-Up 2FA | Member accesses `/wp-admin/**` or admin tools | 2FA (TOTP/WebAuthn) |

### Connecting Google and Microsoft accounts

On the main members site, version 1.0.168 upgrades the schema to 2.48.
Existing login addresses remain intact. Each account needs a one-time link,
including accounts used before the upgrade. Existing records have no provider
subject from which to reconstruct that link. No bulk mail or automatic
email-based linking takes place.

- Signed in, open **Mijn profiel → Inlog-e-mailadressen** and choose
  **Google koppelen** or **Microsoft koppelen** next to a verified address.
  Select your own provider account. You can unlink either provider separately.
- Alternatively, sign in with Google or Microsoft. At first sign-in enter
  the address registered with the association, correcting the suggested
  address if necessary. Enter the eight-digit code sent to that mailbox in
  the initiating browser within ten minutes. A wrong code consumes the
  challenge. Start over to request another. Requests are limited to five per
  IP, address and provider account in a 15-minute window.
- If an account is already linked to another member, the website cannot
  transfer it. A member must remove an old link before replacing it. Removing
  an address removes its links. A member merge transfers its identity rows.
- A member can never remove their own primary address: make another address
  primary first. A member administrator (the secretary) can remove any
  address, the primary one included, for example a wrong one. Another
  address of the member then becomes primary (a confirmed one first) and
  the directory's contact address follows it; with no address left, the
  directory gets the `@avpvh.local` placeholder. Username and password still
  log in. Only an alias must go before the address it belongs to. An unconfirmed address (one an administrator added) has a
  **Bevestigen** button that sends the usual one-hour confirmation link.
  Member administrators can send that link from the member's e-mail block
  (**Vraag om bevestiging**); a link they request is valid for seven days.
  Confirming keeps the address's login method.
- A contact address an administrator types in also appears in the member's
  own list right away, unconfirmed, instead of only after their next login.
- Per address the member can pick it for club mail or for the newsletter
  (`use_for_club`, `use_for_newsletter`; `AVPVH_DB::set_mail_choice()`).
  `AVPVH_Mailing_Lists::address_for($member_id, 'club'|'newsletter')` gives
  the pick, otherwise the primary address, otherwise a partner's or parent's.
  Mailing lists use the pick for their kind (newsletter lists the newsletter
  pick, all others the club pick). The member picks in *Mijn gegevens*
  (**Waar gaat de mail heen?**, confirmed addresses only); member
  administrators pick on the profile's admin block and in Ledendetail,
  unconfirmed addresses included. Other plugins ask
  `avpvh_mbrs_mail_address($member_id, 'club'|'newsletter')` (same shape as
  `avpvh_member_mail_recipient()`, which stays for club mail). A newsletter list's owners can download
  its recipients as a CSV for Mailchimp (**Exporteer voor Mailchimp**:
  Email Address, First Name, Last Name).
- A member administrator can mark an address as wrong (**Onjuist…**, with an
  optional reason) and take the mark away again (**Toch juist**). The member
  sees it struck through, with the reason. No mail goes to it: mailing lists
  skip it (or fall back to a partner or parent), and change notices leave it
  out. Logging in with it still works. A wrong address cannot be made
  primary; a wrong primary address stays primary until another one is. When
  the member confirms it again through the usual link, the mark goes.

The address lookup, per-address throttle and delivery run after the browser
response on PHP-FPM. Other PHP environments need a working WP-Cron runner
for the single-use delivery event. The ten-minute deadline starts when the
code is requested. The code form never checks the delivery status.

Members can add separately confirmed aliases to each of their three login
addresses. An alias and its parent share the same member. A one-time email
link and a confirmation button are required before the alias is reserved.
The unique email index covers both kinds of address. Directory contact
addresses are checked as well. Remove aliases before removing their parent.
Aliases cannot become primary addresses. Profile requests use the same
deferred mail delivery as account linking, with an hour to confirm.

Each address or confirmed alias can carry one Google and one Microsoft
account. The nullable unique columns `google_subject` and `microsoft_subject`
store SHA-256 digests of the canonical issuer, a zero byte and the exact
case-sensitive subject. Google issuer variants share a canonical spelling.
The historical `provider` field does not confer access. A provider alias
does not consume another email slot, become an LDAP alias or change the
member's contact address. The optional LDAP alias feature continues to
mirror independently verified registered addresses only.

A provider sign-in awaiting verification appears as `oauth_pending` when
the provider supplies an email hint. A completed login records the registered
address. Unlinked addresses are never used as WordPress user selectors.
Retain the Microsoft client ID when rotating secrets. A different app
registration may issue different subjects and require relinking. No new
provider scopes are needed. Tenant sites retain their own sign-in policy.

### Authelia access control

- `/wp-admin/**` → `two_factor`
- `/avpvh-sso/` → `one_factor` (SSO callback for password login)
- Everything else → `bypass` (WordPress plugin handles access)

### WordPress and blogger access

- A member's WordPress user exists for the session only (role `subscriber`).
  Whatever role is stored, members get no content capabilities
  (`AVPVH_Access::filter_member_capabilities()`); WP admins are untouched.
- The directory group `bloggers` gives contributor-level rights: own draft
  posts only, no publishing, media or pages. The profile page links
  bloggers to blog management. The account menu shows *Blog toevoegen* for
  logged-in users with writing rights and opens a new post directly.
- wp-admin is only for WP admins, bloggers, bestuur and whoever sees a
  plugin admin page (`AVPVH_Roles::current_user_needs_wp_admin()`); others
  are sent to the home page. admin-post/AJAX stay open for front-end forms.

### Security boundaries

REST single items, comments (including submissions), collections and canonical
redirects follow the same content permissions on the main site and tenants.
Administrative REST, AJAX and admin-post actions require a session with verified
2FA; explicit frontend actions retain their own nonce and target checks.
Companion plugins can register frontend exceptions with
`avpvh_mbrs_2fa_frontend_ajax_actions` and
`avpvh_mbrs_2fa_frontend_admin_post_actions`; only add actions that enforce
self-service scope themselves. Application Passwords and authenticated XML-RPC
are disabled on both modes.

OAuth replaces the incoming browser's WordPress session and ends its Authelia
session. Tenant member download links also require the issuing member's current
session and access on each download; e-mail links follow the current share list.
Share e-mail guessing is limited per IP and per share.

New private-media JWTs expire after 15 minutes. The session watchdog refreshes
through WordPress, checking current membership, within the original eight-hour
session boundary. Existing eight-hour JWTs are accepted during migration and
retain their original expiry at OpenResty. Publishing media is still a one-way
operation: moving a previously public page behind an access boundary cannot
revoke copies or old public URLs. DMARC and document-search pages never promote
new uploads to public storage.

### Household and paying for family

`AVPVH_DB::get_manageable_members()` decides who may edit someone's data:
housemates at a board-confirmed shared address, and a parent for a minor
child. `get_extended_household()` adds those people's current partners.

Paying is wider. `get_payment_family()` (public: `avpvh_mbrs_payment_family()`,
used for avpvh-bookkeeping's "Betaal ook voor") adds a member's active children
of any age at any address, and those children's current partners. It gives no
right to edit or see more. An adult child living elsewhere can stop a parent
paying along under Relaties on their profile ("Niet meer"), and so can a
child's partner for themselves. Each side of a relationship has its own
flag (`payment_opt_out_member`, `payment_opt_out_related`). The board can
change it on Ledendetail, and each change is logged as `payment_opt_out`.

### Rechtspreker tenant sites

With `wp-content/avpvh-tenant.php` (or the constant `AVPVH_TENANT_CONFIG`)
the plugin runs as a generic login layer for a Rechtspreker tenant such as
VP40-42 instead of the AVP-PvH member system: Authelia login, local users
per directory account, `administrator` for the tenant's own or an ancestor
admin group, `subscriber` for the member group, and members-only pages.
Optionally members also log in with Google or Microsoft (`oauth` plus a
read-only `directory` in the tenant file): the verified address must match
one directory account, and this route never gives more than `subscriber`.
Private files under `uploads/private/` are checked by the plugin for
nginx's `auth_request` (`/avpvh-file-auth/`), so both logins open them.
No AVP module or table is loaded. Design, configuration and rollout:
`PLAN-rsp-tenant-admin-sso.md`; tests: `scripts/test-tenant-*.php` and
`scripts/tenant-e2e/run.sh` (Docker); server check:
`includes/tenant/healthcheck.php`. Setting up a site step by step:
`TENANT-SETUP.md` (and the `tenant-site` skill in `.claude/skills/`).

## Login page (`/avpvh-login/`)

The `/avpvh-login/` page is bypassed by Authelia. The plugin renders a login screen with:
- Explanation of which email address to use
- "Inloggen met Google" (if configured)
- "Inloggen met Microsoft" (if configured)
- "Inloggen met wachtwoord" → Authelia 1FA portal, returning to `/avpvh-sso/`

## Setup

1. Register a Google OAuth2 app at Google Cloud Console (External, add test users or verify).
   - Redirect URI: `https://www.avphilipsvanhorne.nl/wp-json/avpvh/v1/oauth/google/callback`
2. Register a Microsoft OAuth2 app at portal.azure.com.
   - Redirect URI: `https://www.avphilipsvanhorne.nl/wp-json/avpvh/v1/oauth/microsoft/callback`
3. Enter client IDs and secrets in **WP Admin → AVP-PvH Leden → Instellingen**.
4. Import members using `scripts/import-avpvh-members.py`.

### Address dates in member imports

**AV-PvH Leden → Adresvragen** lists people with overlapping address periods
or an address marked incorrect. Click a named question to expand that person's
complete address history, oldest first; the affected rows are highlighted.
The edit link opens Ledendetail directly at the expanded Adreshistorie section.
The page requires both Ledenbeheer and Ledenbeheer: oude adressen. Names and
questions come from current database records; resolved cases disappear.

In Ledendetail → Adreshistorie, **Adres onjuist** marks a known error, with
an optional explanation (for example, an unreadable street or postcode).
The original fields remain stored. Unmarked does not mean verified.
Marked addresses are omitted from the ledenlijst and do not grant household
rights; the profile shows a warning. Saving an unchanged profile keeps the
mark; a corrected address gets a new row. Address cleanup skips marked rows,
and merging members retains them separately with their explanation.

Membership-administration addresses without a start date use **2025-01-01**,
including newly created members in `reconcile-members.py`. An optional
`adres_begindatum` / `Begindatum adres` column preserves an explicit date.
An invalid date stops the import instead of silently using the default.
Reconciliation selects the latest currently valid address and preserves it
when its start date is later than the spreadsheet address. Future address
changes and historical end dates are preserved.

For legacy member addresses with NULL or zero start dates, use
`scripts/backfill-imported-address-dates.php`. Its header documents the
dry-run snapshot and apply commands. Keep the snapshot outside Git; it is
also the backup of the original dates. Visitors are excluded. Apply checks
that the snapshot still matches, changes only `valid_from`, verifies all
other address data and rolls back on failure.

### Name aliases, address overlaps and privacy check

These run with `wp eval-file`; each header documents its options.

- `scripts/import-member-name-aliases.php` adds name variants in bulk from
  the ignored `scripts/member-name-aliases.local.json`. Dry-run by default;
  `AVPVH_ALIAS_APPLY=1` saves through the same code as Ledendetail →
  Naamvarianten.
- `scripts/report-address-overlaps.php` lists members with more than one
  current address (IDs and counts only), split into spelling-only
  duplicates and real conflicts.
- `scripts/check-no-member-names.php` scans the source tree (and with
  `AVPVH_PRIVACY_SCAN_GIT_HISTORY=1` the commit messages) for official
  member names and aliases. Matches are reported as hashes, never names.

`scripts/promote-scrubbed-main.sh` force-pushes a privacy-rewritten branch
to `main`, temporarily lifting branch protection. Only the repository owner
runs it; it asks for typed confirmation.

### Camp participation imports

The camp workbook has its own fixed `totaal inschrijvingen` grid and is not
processed by the configurable generic sheet importer in **Activiteit
betalingen**. These two camp-specific scripts accept either an overview
workbook or the camp archive directory. Always run a dry-run before writing
production data.

```bash
# Import/update participation records from the newest workbook in a directory.
python3 scripts/import-avpvh-camps.py /path/to/exports/ --latest --dry-run
python3 scripts/import-avpvh-camps.py /path/to/exports/ --latest

# Refresh the display snapshot from the newest .xlsx export in a directory.
python3 scripts/sync-kamp-overzicht.py /path/to/exports/ --dry-run
python3 scripts/sync-kamp-overzicht.py /path/to/exports/
```

`import-avpvh-camps.py` exits with status 2 when names remain unmatched or
ambiguous, after reporting them for manual review.

Participants who are not in the member administration can be added as
Bezoeker (status `visitor`, name only, no login):

```bash
# 1. Dry-run that also writes the unmatched people (Git-ignored *.local.* file).
python3 scripts/import-avpvh-camps.py /path/to/Opgravingen/ --dry-run \
    --unmatched-out camp-unmatched.local.json   # written to scripts/
# 2. Review the file: fix the proposed first name / tussenvoegsel / last name,
#    clear "review": true, set "alias_of": <member id> for anyone who already
#    exists under another spelling (recorded as a Naamvariant of that person),
#    and "create": false for entries that are not a person.
# 3. Create them (dry-run first), in the WP-CLI container. Mount the
#    checkout's scripts/ read-only: never copy the names file into
#    wp-content, which is web-reachable. The container user must be able to
#    read the file (mode 644 in a folder only you can enter).
cd /opt/docker/scripts
docker compose run -T --rm --no-deps -v "$OLDPWD/scripts:/camp:ro" \
    -e AVPVH_CAMP_VISITORS_FILE=/camp/camp-unmatched.local.json \
    wpcli-pvh wp eval-file /camp/create-camp-visitors.php
docker compose run -T --rm --no-deps -v "$OLDPWD/scripts:/camp:ro" \
    -e AVPVH_CAMP_VISITORS_FILE=/camp/camp-unmatched.local.json \
    -e AVPVH_CAMP_VISITORS_APPLY=1 \
    wpcli-pvh wp eval-file /camp/create-camp-visitors.php
cd -
# 4. Import again: the new Bezoekers now match.
python3 scripts/import-avpvh-camps.py /path/to/Opgravingen/ --dry-run
python3 scripts/import-avpvh-camps.py /path/to/Opgravingen/
```

The 2010 camp only has the volunteer register for the authorities
(`gegevens vrijwilligers`). Pass that workbook itself as the source: the
import reads Naam, Voornaam, Begindatum and Einddatum (each night "n", the
last day "on"), never the national ID or identity card numbers. With
`--details-out`, the address, birth date and birthplace of the people it
recognised go to a second local file, which `apply-register-details.php`
applies: birth date and birthplace only where empty, the address as an old
address valid during the camp unless it is already known; differences are
reported, never overwritten. The file is written with mode 600 (it holds
personal data); like the names file, make it readable for the container's
step and delete it afterwards.

```bash
python3 scripts/import-avpvh-camps.py "/path/to/2010 Plaats/gegevens vrijwilligers.xlsx" \
    --dry-run --unmatched-out register-unmatched.local.json \
    --details-out register-details.local.json
cd /opt/docker/scripts
docker compose run -T --rm --no-deps -v "$OLDPWD/scripts:/camp:ro" \
    -e AVPVH_REGISTER_DETAILS_FILE=/camp/register-details.local.json \
    wpcli-pvh wp eval-file /camp/apply-register-details.php   # add -e AVPVH_REGISTER_DETAILS_APPLY=1 to write
cd -
rm scripts/register-details.local.json
```

`create-camp-visitors.php` uses the same `create_person()` as *Nieuwe
persoon* (directory account with a placeholder address, member row), skips
anyone whose name or a recorded variant already matches, and prints entry
numbers and member ids, never names. Ambiguous names (two people with the
same name) stay manual. It reads names from column
D, the day grid from E-T, and nawacht/notes/diet from W-Z. Camps up to 2014
predate that sheet: their `Inschrijving` sheet (header `VOORNAAM & ACHTERNAAM`)
is read instead, and an archive camp folder without an overview falls back to
its top-level workbooks named `*inschrijvingen*` or `*algemeen*`. An import replaces
that participant's day-by-day attendance for the camp. Names are matched on the
official name and on the recorded name variants (Naamvarianten). The camp is
the year's existing Kamp activity, whatever its name (with several, the one
named after the place); a new one is named after the place only (folder
`2021 Goeblange III` gives `Goeblange`), with the folder as kenmerk and the
grid's first and last day as dates. The overview option
name is derived from the campaign year (for example
`avpvh_kamp_2026_overzicht`); use `--year` or `--option-name` when the year
cannot be inferred correctly.

## Deploy

```bash
# Plugin — vanaf je werkstation; deployt `git archive HEAD` (zie DEPLOY.md)
scripts/deploy.sh

# Authelia config
sudo cp ~/03-src/avpvh-members/config/authelia-configuration.local.yml /opt/docker/volumes/authelia/config/configuration.yml
docker compose -f /opt/docker/scripts/docker-compose.yml restart authelia
```

## Development Workflow

- Never commit or push directly to `main`.
- Create a feature branch: `git checkout -b <type>/<short-description>`.
- Push to origin and open a PR.
