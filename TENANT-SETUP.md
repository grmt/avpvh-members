# Een WordPress-site afschermen met avpvh-members (tenant)

Kort recept om een site op de gedeelde stack (nginx, Authelia, OpenLDAP,
een WordPress- en WP-CLI-container per site) een login met groepen te
geven. Alles is configuratie: de plugin hoeft er niet voor te veranderen.
Achtergrond en ontwerp: `PLAN-rsp-tenant-admin-sso.md`.

## Wat je krijgt

- Inloggen via Authelia (gebruikersnaam en wachtwoord, beheerders met
  2FA), en desgewenst met Google of Microsoft. Accounts en groepen staan
  in OpenLDAP; WordPress maakt de lokale gebruiker bij de eerste login.
- Afgeschermde pagina's (met alles eronder) alleen voor de juiste groepen.
  Voor wie geen toegang heeft, staan ze niet in menu's, Navigation-blokken,
  paginalijsten, zoekresultaten, REST, feeds of de sitemap; wie ze direct
  opent, gaat naar de login of krijgt een 403.
- Beheerdersrechten alleen voor de beheergroep, en pas na 2FA.
- Privébestanden in `uploads/private/` via nginx' `auth_request`.

## 1. Stack (server, docker-scripts)

In `/opt/docker/scripts` (repo docker-scripts), met akkoord als het een
live site is:

```bash
./rechtspreker-tenant.sh create <naam> [--parent <ouder>] --members-only
```

Op een bestaande site voegt hetzelfde commando de afscherming toe. Het
maakt de OU en groepen in OpenLDAP (`<naam>-leden`, de beheergroep), de
Authelia-regel, de nginx-vhost (wp-admin en privébestanden achter de
controle), het tenantbestand `wp-content-<code>/avpvh-tenant.php` en
installeert de plugin (nog inactief). Opties en voorbeelden: het script
zonder argumenten. Google/Microsoft daarna met `./rechtspreker-tenant.sh oauth
<naam>` en `README-tenant-oauth.md`.

## 2. Tenantbestand

Het script zet een werkend bestand neer. Pas daarna aan wat per site
verschilt (alle sleutels: `includes/tenant/class-tenant-config.php`):

```php
'members_only_pages' => [
    'leden',                          // voor content_groups (standaard de ledengroep)
    'brief-aan-x' => ['groep-x'],     // eigen groepen (vanaf 1.0.181)
],
'navigation_refs'    => 'header',     // of menu_locations => ['primary']
'plugin_locale'      => 'nl_NL',
'local_login'        => false,        // true: wp-login.php met wachtwoord voor noodaccounts
```

Slugs zijn paginanamen (`post_name`). Een pagina onder meerdere genoemde
pagina's vraagt een groep van elk. Geen geheimen in dit bestand als het
kan: `client_secret_file` en `bind_password_file` wijzen naar
`/run/secrets/…`.

## 3. Accounts en groepen (OpenLDAP)

- Mensen: `inetOrgPerson` onder `ou=people,<OU van de site>` met `uid`
  (kleine letters), `mail` (het eerste adres houdt WordPress aan), `cn`,
  `sn`, `displayName`.
- Toegang: `member:` in `cn=<naam>-leden` en in de groepen van pagina's
  met eigen groepen. Wie in een paginagroep zit maar niet in de
  ledengroep, kan niet inloggen.
- Beheer: alleen in de beheergroep wie de site mag wijzigen.
- Wachtwoord: laat de persoon het zelf instellen met "wachtwoord vergeten"
  in Authelia (Authelia mailt de link). Zonder wachtwoord kan iemand nog
  wel met Google of Microsoft inloggen, op een adres dat in `mail` staat.
  Microsoft 365-werkaccounts geven vaak geen geverifieerd adres mee en
  worden dan geweigerd.

## 4. Controleren en aanzetten

```bash
cd /opt/docker/scripts
docker compose run -T --rm --no-deps wpcli-<code> wp eval-file \
  wp-content/plugins/avpvh-members/includes/tenant/healthcheck.php
docker compose run -T --rm --no-deps wpcli-<code> wp plugin activate avpvh-members
```

De healthcheck toont de configuratie, per afgeschermde pagina de gevonden
ID's en groepen, de directory en de OAuth-geheimen. Daarna met testaccounts
(of een privévenster): anoniem op een afgeschermde pagina → login; lid →
pagina; lid zonder de paginagroep → 403 en niet in het menu; beheerder →
wp-admin pas na 2FA.

## 5. Een bestaande site overzetten

- Afscherming van een andere plugin (Content Control, wachtwoorden op
  pagina's) vervangen door `members_only_pages`, en die plugin pas
  uitzetten als stap 4 klopt.
- Bestaande WordPress-gebruikers: maak hun LDAP-account aan; bij de eerste
  login wordt een bestaande lokale gebruiker nooit stilzwijgend
  overgenomen. Koppelen kan met
  `wp user meta add <id> avpvh_directory_subject <tenant_id>/<uid>`.
- Lokale wachtwoorden werken niet meer, tenzij `local_login` aan staat.
- Noodrem: `wp plugin deactivate avpvh-members` in de WP-CLI-container.
