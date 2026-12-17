# Plan: één inlog- en toegangslaag voor alle sites

## Status

Voorstel, nog niets gebouwd. Besluit van de eigenaar (2026-12-17): dit
moet gebeuren.

## Doel

- **Eén code-pad en één infrastructuur** voor inloggen en toegang op
  elke site: Authelia, OpenLDAP, Google/Microsoft, de inlogpagina, de
  tweede stap voor beheerders, en de afscherming van pagina's, de hele
  site en bestanden.
- **Multi-tenant is geen aparte modus.** Een site hoort bij de stack en
  vindt haar plek in de boom zelf; subtenants volgen uit de
  domeinstructuur.
- **AVPVH is geen multi-tenant site.** Het is één site op dezelfde
  inlogcode, zonder ouder en zonder subtenants. De ledenadministratie
  (huishoudens, minderjarigen zonder login, AVG-toestemming,
  bestuursrollen) is een laag erbovenop, geen tweede inlogroute.

## Hoe het nu zit

| | AVPVH (volledige ledenmodus) | tenantsites (`includes/tenant/`) |
|---|---|---|
| Aan | geen tenantbestand | `wp-content/avpvh-tenant.php` |
| Inloggen | nginx geeft `Remote-User` door, de plugin vertrouwt die header (`auto_login_from_proxy_header`) | de plugin vraagt Authelia zelf (authz-probe) |
| Google/Microsoft | gekoppeld op het unieke account-ID van de provider, bevestigd met een code (`AVPVH_OAuth_Links`) | op het geverifieerde e-mailadres, plus extra inlogadressen |
| Inlogpagina | WordPress-pagina in het thema | losse pagina zonder thema |
| Afscherming | ledensectie, bestuurssectie, `uploads/private/` | `members_only_pages`, `members_only_site`, file-auth |
| Boom | n.v.t. | `ancestors` en `ancestor_admin_groups` met de hand in het tenantbestand |

De infrastructuur is al gedeeld (één OpenLDAP, één Authelia, één
nginx). De splitsing zit alleen in de plugin. Ze leidde tot verschillen
die niemand wilde: een andere inlogpagina, een andere manier van koppelen,
en de 403 op plaatjes van rsp (1.0.185).

## Besluiten (voorgesteld)

### 1. De boom volgt uit het domein, LDAP is de bron

De domeinen volgen de boom nu al (namen van subtenants hier als
voorbeeld):

    rechtspreker.nl
    ├── a.rechtspreker.nl
    ├── b.rechtspreker.nl
    │   └── c.b.rechtspreker.nl
    └── vve.rechtspreker.nl            (alleen een niveau in LDAP, geen site)
        └── vp40-42.vve.rechtspreker.nl
    avphilipsvanhorne.nl               (eigen boom, geen subtenants)

- Een site zoekt met haar eigen domein (`canonical_host`, nooit de
  `Host`-header) haar knoop in LDAP. Elke tenant-OU draagt haar domein(en)
  (bijv. `associatedDomain`).
- **De ouders volgen uit de DN** (`ou=a,ou=rechtspreker,dc=nl`), niet uit
  het domein zelf. Normaal zijn die gelijk. Het domein is alleen de manier
  om je knoop te vinden, dus een subtenant met een eigen domein (bijv.
  `voorbeeld.nl`) kan ook.
- **Geen vinkje "multi-tenant" in wp-admin.** Wie onder wie valt,
  bepaalt wie beheerder van wie is. Als een WordPress-beheerder van een
  subtenant een andere ouder kon kiezen, kon die zichzelf rechten geven.
  De boom hoort daarom in LDAP (infra), niet in de site.
- De healthcheck toont de afgeleide boom. Een domein zonder knoop, of een
  domein dat niet bij zijn DN past, is een fout.

### 2. `auth.<topdomein>` per topdomein, één Authelia

- Eén Authelia-instantie, één portal en één sessiecookie per topdomein:
  `auth.rechtspreker.nl` voor alles onder rechtspreker.nl,
  `auth.avphilipsvanhorne.nl` voor AVPVH. Dat is nu al zo.
- Alle sites onder één topdomein delen daardoor vanzelf de sessie
  (één keer inloggen voor rechtspreker.nl en al zijn subtenants). De toegang blijft per site
  van de groepen afhangen.
- De plugin leidt `authelia_url` (`https://auth.<topdomein>`) en de naam
  van de sessiecookie af. Een nieuw topdomein vraagt infra: DNS,
  certificaat, de `auth.`-vhost en een cookie-domein in Authelia.

### 3. Wat in het bestand blijft, wat een instelling wordt

- **Stackbreed, één keer per server** (bijv. één gedeeld bestand of
  wp-config-constanten): LDAP-adres, bind-DN, pad naar het
  wachtwoordbestand, Authelia-authz-adres, OAuth-client-ID's en de paden
  naar de secrets. Secrets blijven buiten WordPress.
- **Afgeleid**: tenant-ID, ouders, beheergroepen (`<id>-admins` bij
  conventie), ledengroep, Authelia-URL, cookie.
- **Instellingen in wp-admin** (alleen voor een beheerder met de tweede
  stap): de hele site alleen voor leden, welke pagina's voor welke
  groepen, het ledenbeheer (extra inlogadressen). Dit wilde de eigenaar
  eerder al ("waarom is die vlag niet een vinkje").
- Een waarde in het bestand gaat voor en zet de instelling vast, als
  noodrem.

### 4. Koppelen aan Google/Microsoft op het account-ID, overal

Het AVPVH-model (`AVPVH_OAuth_Links`) wordt het model voor alle sites. De
eerste koppeling mag via het e-mailadres in LDAP of een bevestigd extra
inlogadres; daarna telt het account-ID. Een nieuw Gmail-adres breekt de
koppeling dan niet meer.

### 5. Toegangsniveau erven

Een subtenant volgt standaard het niveau van de ouder (de hele site alleen
voor leden, ja of nee) en mag dat per site strenger of opener zetten.
Beheerders erven mee, leden blijven per site (zoals nu).

## Fasering

Elke fase is een eigen PR met eigen uitrol. AVPVH komt als laatste.

1. **Gedeelde inlogpagina.** Eén component voor de knoppen, teksten en
   foutmeldingen, gebruikt door beide modi. Op tenantsites zonder thema,
   op AVPVH in het thema. Laag risico.
2. **Stackconfig en afgeleide boom.** De site vindt haar knoop in LDAP op
   domein. De healthcheck vergelijkt het afgeleide met het tenantbestand;
   het bestand wint nog. Infra: domeinen op de tenant-OU's.
3. **Bestand afslanken.** De afgeleide waarden worden leidend; de
   handgeschreven `ancestors`, groepen en Authelia-waarden verdwijnen uit
   de tenantbestanden.
4. **Instellingenscherm** voor de gedragsvlaggen (besluit 3).
5. **Koppelen op account-ID** voor tenantsites, met overzetting van de
   bestaande gebruikers (`avpvh_directory_subject` blijft).
6. **Toegangsniveau erven** (besluit 5).
7. **AVPVH op de gedeelde laag**, eerst op de testsite avpvh.nl:
   - Authelia-probe in plaats van de `Remote-User`-header. Dat haalt het
     risico van #41 (vervalste header) structureel weg.
   - De afscherming van ledensectie, bestuurssectie en
     `uploads/private/` op de gedeelde gates.
   - De bestaande Google/Microsoft-koppelingen blijven werken (zelfde
     tabel, zelfde ID's).
   - De ledenadministratie blijft, als laag voor gegevens en regels.
8. **Opruimen.** De dubbele inlogcode van de volledige modus verdwijnt.

## Risico's

- **AVPVH is live**, met leden die nu inloggen. Fase 7 eerst op avpvh.nl,
  met de e2e-test en een terugvalpad (vorige versie plus backup).
- **Een fout in de afgeleide boom** geeft verkeerde beheerrechten. Daarom
  eerst vergelijken (fase 2) en pas daarna vertrouwen (fase 3).
- **Wildcard-vhosts** (`*.rechtspreker.nl`): de site mag nooit de
  `Host`-header gebruiken om haar knoop te vinden (zie nginx-config #42).
- **Gedeelde sessie per topdomein**: een sessie op een subtenant geldt ook op de ouder.
  Dat is de bedoeling; de groepen beslissen. Uitloggen op één site logt
  overal uit.

## Open vragen

- **Testomgevingen** (`PLAN-dtap-environments.md`): avpvh.nl test voor
  avphilipsvanhorne.nl. Hoe vindt een testdomein de juiste knoop: een
  tweede `associatedDomain`, of een aparte test-OU?
- **`www.`**: altijd wegstrippen bij het zoeken, of `www.` als tweede
  domein op de knoop?
- **Wie maakt knopen aan** (LDAP-schrijfrechten): alleen infra, of ook
  een beheerder van de ouder vanuit wp-admin?
- **De verhuizing van de inhoud van rechtspreker.nl** naar een
  subtenant: voor of na fase 3?
