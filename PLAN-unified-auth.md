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
| Loginpogingen | eigen tabel en pagina; de importer zet er de stappen uit Authelia in | geen; alleen geslaagde website-logins, in Simple History (via `wp_login`) |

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

### 6. Loginpogingen op elke site

Nu heeft alleen AVPVH een pagina *Loginpogingen*. Op een tenantsite laadt
de plugin die niet, dus een beheerder van rechtspreker ziet geen
verkeerde wachtwoorden, 2FA-stappen of onbekende gebruikers. Tot 1.0.186
kwamen die ten onrechte bij AVPVH terecht; nu staan ze alleen in Authelia.

- **Tabel en pagina horen bij de gedeelde laag**, niet bij de ledenmodus.
  Elke site krijgt `<prefix>_avm_login_attempts` en de pagina, voor een
  beheerder met de tweede stap.
- **De site schrijft zelf** de uitkomst van de website-login (`success`,
  `no_account`, `identity_mismatch`), ook op het tenantpad
  (`AVPVH_Tenant_SSO`).
- **De importer verdeelt de stappen uit Authelia** (`authelia-login-attempts.py`,
  docker-scripts). Hij leest `request_uri`: dat is het adres van de site waarop
  iemand inlogt. Hij stuurt elke stap naar de site met het meest specifieke domein
  dat erbij past, dus `kb.rechtspreker.nl` en niet `rechtspreker.nl`.
  De lijst met sites en domeinen komt uit de boom (besluit 1).
- **Een beheerder van de ouder ziet ook de loginpogingen van de
  subtenants** (besluit van de eigenaar, 2026-12-18). Dat is nodig voor
  beheer en veiligheid. Het volgt dezelfde boom als de beheerrechten, en
  een beheerder van een subtenant ziet alleen zijn eigen site en wat
  eronder hangt, nooit de ouder.
- **De controle in de plugin wordt exact.** Nu accepteert AVPVH ook
  subdomeinen van het eigen domein (`is_own_site_step()`). Met sites
  onder sites moet het domein precies het eigen domein zijn, met of
  zonder `www.`.
- **Lege `request_uri`.** Normaal klik je op een site op *Inloggen*. De site
  stuurt je dan naar het portaal met het terugadres erbij
  (`auth.rechtspreker.nl/?rd=https://kb.rechtspreker.nl/...`), en Authelia
  bewaart dat terugadres. Ga je zelf naar `auth.rechtspreker.nl`, of kom je
  daar na een wachtwoordreset, dan is er geen terugadres. Authelia weet
  dan niet voor welke site de login is, en ook niet op welk portaal hij
  gebeurde. AVPVH bewaart zo'n stap nu alleen als de loginnaam van een lid
  is.
- **Het terugadres alsnog meegeven, via de browser.** De browser geeft de
  vorige pagina niet zomaar prijs. `document.referrer` (de `Referer`) is
  juist in deze gevallen leeg: een bladwijzer, een getypt adres of een link
  in een mail. Tussen sites geeft hij bovendien alleen het domein. Wat wel
  kan:
  - Een site zet een cookie op het topdomein (zoals de bestaande
    `WP_IDENTITY_COOKIE` in `AVPVH_Nav_Auth`), bijvoorbeeld
    `avpvh_last_site` met het adres van de site.
  - Het eigen script op het portaal (`authelia-custom.js`) leest dat cookie
    voordat er wordt ingelogd. Staat er geen `rd` in het adres, dan laadt
    het de pagina opnieuw met `?rd=<dat adres>`. Valt het cookie weg, dan
    gebruikt het het domein uit `document.referrer`.
  - Daarmee bewaart Authelia het terugadres in `request_uri`, en weet de
    importer de site. De persoon komt na het inloggen ook weer terug op
    de site waar die vandaan kwam, ook na een wachtwoordreset.
  - Veilig: Authelia accepteert alleen een `rd` binnen zijn eigen
    cookie-domeinen, dus een vervalst cookie kan nergens anders heen
    sturen.
  - **Strikt functioneel, dus zonder toestemming** (Telecommunicatiewet
    art. 11.7a: nodig voor een dienst waar de bezoeker om vraagt). Daarvoor
    geldt:
    - het dient alleen het inloggen: niet volgen of analyseren, niet naar
      derden, alleen naar de eigen domeinen;
    - het bevat alleen de site (`https://kb.rechtspreker.nl`), niet de
      pagina; na het inloggen kom je dan op de voorpagina van die site;
    - het is een sessiecookie, of geldt hooguit een paar uur;
    - het wordt pas gezet als het nodig is: bij een klik op *Inloggen* of
      een doorsturing naar het portaal, niet bij elk bezoek;
    - de privacyverklaring van elke site noemt het bij de functionele
      cookies, samen met het identiteitscookie.
    Dit is de lezing van de regels, geen juridisch advies; voor
    rechtspreker eventueel laten toetsen.
  - Ook de eigen links naar het portaal krijgen een `rd`. De link
    *Wachtwoord wijzigen* in het profiel (`AVPVH_Member_Profile_Form`) heeft
    er nu geen.
- **Terugval: de site afleiden uit het vorige bezoek.** Voor wie het cookie
  niet heeft (een eerste bezoek, cookies gewist, een andere browser). Wie een
  afgeschermde pagina
  opent zonder sessie, staat in de containerlog van Authelia (niveau
  `info`):

      Access to https://kb.rechtspreker.nl/... is not authorized ...
      redirect to https://auth.rechtspreker.nl/?rd=...  remote_ip=...

  Voor een stap zonder terugadres zoekt de importer de laatste zulke regel
  van hetzelfde IP-adres ervoor, binnen een venster (bijv. 60 minuten; een
  wachtwoordreset via de mail duurt langer dan een gewone login). Het
  domein uit die regel bepaalt de site. Hij leest de containerlog nu al
  voor de ingetypte namen. Zo'n stap wordt gemarkeerd als *afgeleid*,
  niet als zeker.
  - Dat werkt ook voor onbekende gebruikers, en dat is voor de veiligheid
    het belangrijkste geval.
  - Het is niet waterdicht. Een gedeeld IP-adres (thuis, kantoor) kan een
    verkeerde site geven, een IPv6-privacyadres kan tussendoor wisselen, en
    de log wordt na een tijd geroteerd. De importer draait elk kwartier,
    dus dat laatste is geen probleem zolang de rotatie langer duurt.
  - Wordt er geen regel gevonden, dan geldt de laatste terugval hieronder
    (open vragen).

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
7. **Loginpogingen op elke site** (besluit 6): tabel, pagina en het
   loggen van website-logins in de gedeelde laag; daarna de importer
   die per site verdeelt (docker-scripts). Kan los van fasen 3 tot en met 6,
   zodra fase 2 de lijst met sites en domeinen geeft.
8. **AVPVH op de gedeelde laag**, eerst op de testsite avpvh.nl:
   - Authelia-probe in plaats van de `Remote-User`-header. Dat haalt het
     risico van #41 (vervalste header) structureel weg.
   - De afscherming van ledensectie, bestuurssectie en
     `uploads/private/` op de gedeelde gates.
   - De bestaande Google/Microsoft-koppelingen blijven werken (zelfde
     tabel, zelfde ID's).
   - De ledenadministratie blijft, als laag voor gegevens en regels.
9. **Opruimen.** De dubbele inlogcode van de volledige modus verdwijnt.

## Risico's

- **AVPVH is live**, met leden die nu inloggen. Fase 8 eerst op avpvh.nl,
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
- **Loginpogingen zonder terugadres en zonder vorig bezoek** (besluit 6):
  bij welke site hoort zo'n stap? Voorstel: bij elke site waar de
  loginnaam lid of beheerder is. Een onbekende gebruiker zonder spoor
  heeft geen site. Die stap staat dan alleen in een stackbreed overzicht
  voor infra-beheer, of nergens.
- **De verhuizing van de inhoud van rechtspreker.nl** naar een
  subtenant: voor of na fase 3?
