# Ledenbeheer op tenantsites

Status: plan, nog niet gebouwd (2026-12-13).

## Doel

Een beheerder van een tenant (bijvoorbeeld VP40-42) moet de leden van die
vereniging kunnen beheren, zoals het bestuur dat op avpvh.nl doet. Beheerrecht
dat via een bovenliggende tenant komt (`rsp-admins`, `rsp-vve-admins`) telt
volledig mee. Het eerste dat moet werken: **een extra e-mailadres toevoegen
aan een lid**, zodat dat lid met Google of Microsoft kan inloggen.

## Besluiten

1. **Een persoon staat één keer vast, bij de hoogste tenant waar die bij hoort.**
   Een subtenant verwijst naar die persoon en legt alleen eigen afwijkingen
   vast. Bij verschil wint de subtenant, op de eigen site.
2. **Omvang: het ledendeel, zonder AVP-zaken.** Leden, inlogadressen,
   huishoudens/relaties, rollen en delegatie. Geen contributie, kampen of
   activiteiten.

## Hoe dat past bij de bestaande randvoorwaarden

`PLAN-rsp-tenant-admin-sso.md` legt vast:

- OpenLDAP is de identity source of truth;
- een site heeft nooit de databasecredentials van een parent of child;
- Rechtspreker-functies hangen niet af van de AVP-tabellen.

Daaruit volgt de verdeling:

| Gegeven | Waar | Wie wijzigt |
|---|---|---|
| Persoon: uid, naam, primair e-mailadres | OpenLDAP, in de OU van de hoogste tenant (`ou=rechtspreker`, `ou=vve`, `ou=vp40-42`) | beheerder van die tenant of een ancestor |
| Lidmaatschap van een tenant | OpenLDAP-groep `<tenant>-leden` | beheerder van die tenant of een ancestor |
| Afwijkingen per tenant: extra inlogadressen, weergavenaam, telefoon, notitie | eigen tabellen van de tenantsite | beheerder van die site |
| Huishoudens/relaties, rollen, delegatie | eigen tabellen van de tenantsite | beheerder van die site |

"De subtenant overschrijft" betekent dus: de site leest het LDAP-record en legt
de eigen afwijkingen eroverheen. Een subtenant wijzigt nooit het LDAP-record
van een persoon die hoger in de boom staat. Zo blijft het record van de parent
juist voor de parent en voor andere subtenants.

Beheerders van een ancestor beheren een subtenant op de site van die
subtenant. Ze worden daar al `administrator` via `ancestor_admin_groups`.
Beheer over sites heen, vanaf de parent-site, valt buiten dit plan.

De nieuwe tabellen zijn generiek: `<prefix>avm_tenant_*`, aangemaakt door de
tenant-bootstrap. Ze gebruiken geen `pvh_avm_*`-tabellen en geen
AVP-klassen.

## Fasering

### Fase 1: extra inlogadressen (geen LDAP-schrijfrechten nodig)

Gebouwd in 1.0.172 (`includes/tenant/class-tenant-login-addresses.php` en
`class-tenant-member-admin.php`).

- Opslag: één option per site, `avpvh_tenant_login_addresses` (niet
  autoload), met per adres (kleine letters, dus uniek) de `uid`, `added_by`
  en `added_at`. Het gaat per site om een handvol adressen; een eigen tabel
  zou een schema en migraties vragen zonder iets toe te voegen. Fase 3 kan
  alsnog naar `avm_tenant_*`-tabellen gaan als er meer bij komt.
- Een adres telt pas na de bevestigingslink naar dat adres (7 dagen geldig,
  als transient met een gehashte token). Een GET toont alleen een knop, zodat
  mailscanners niets bevestigen. Bij het bevestigen wordt opnieuw gecontroleerd
  of het adres nog vrij is en de persoon nog in de ledengroep zit.
- Scherm **Leden** in wp-admin van de tenant:
  - voor `manage_options`; de tenant-SSO geeft dat een directory-account
    alleen in een Authelia-sessie met 2FA, ook aan beheerders van een
    ancestor-tenant;
  - toont de leden uit de ledengroep, met naam, uid, primair adres, waar de
    persoon vaststaat (de OU's) en de extra adressen;
  - adressen van mensen die geen lid meer zijn staan apart, om op te ruimen.
- Een adres dat al bestaat wordt geweigerd: in LDAP (`mail`, ook als dat
  dubbel is) of als extra adres. Het lid krijgt bij toevoegen en verwijderen
  een melding op het primaire adres.
- De OAuth-login van de tenant zoekt eerst in LDAP op `mail`, en alleen als
  geen account het heeft bij de extra adressen. Een dubbel of mislukt
  LDAP-antwoord wordt niet overruled. De toegang volgt daarna nog steeds de
  LDAP-groepen: wie uit `<tenant>-leden` gaat, komt ook met een extra adres
  niet meer binnen, en een beheerder wordt ook zo naar Authelia (2FA)
  gestuurd.
- Een beheerder kan zo een adres van zichzelf aan een lid koppelen en als dat
  lid lezen. Dat kan een beheerder op de site toch al; het lid krijgt er wel
  een melding van.
- Tests: `scripts/test-tenant-member-admin.php` (rechten, toevoegen,
  bevestigen, uniciteit, verwijderen, login-fallback, intrekken via de groep),
  `scripts/test-tenant-directory.php` (groepsleden tegen OpenLDAP) en
  `scripts/tenant-e2e/run.sh` (het hele pad met WordPress, nep-Authelia en
  nep-Google).

### Fase 2: leden toevoegen en wijzigen in LDAP

- Per tenant een schrijfaccount, naar het patroon van `vve-admin`
  (docker-scripts PR #29). Een ACL beperkt het tot:
  - personen in de eigen OU en de OU's eronder;
  - de ledengroep en beheergroep van de tenant zelf en van de tenants eronder.
- Grenstests in docker-scripts, zoals bij `ou=avpvh`: geen toegang tot de
  parent of tot zusters.
- Het wachtwoord van het schrijfaccount komt als Docker-secret in de container,
  dus niet in de database of in de tenantconfig.
- Op het scherm Leden:
  - **nieuw lid**: een record in de eigen OU, plus lidmaatschap van de
    ledengroep. Het lid kiest zelf een wachtwoord via de resetflow van
    Authelia;
  - **wijzigen**: naam en primair adres, alleen als het record in de eigen OU
    of daaronder staat; anders alleen als afwijking op de eigen site;
  - **uit de vereniging**: verwijderen uit de ledengroep. Het record verwijderen
    gebeurt alleen bij de tenant waar de persoon vaststaat.
- Alle wijzigingen gaan naar een auditlog op de tenantsite.

### Fase 3: bestaande personen toevoegen en afwijkingen per tenant

- Zoeken in de OU's van de ancestors (lezen), en de gevonden persoon toevoegen
  aan de eigen ledengroep. Voorbeeld: de IT-beheerder van Rechtspreker wordt
  lid van VP40-42 zonder tweede record.
- Tabel `avm_tenant_member_overrides` (`uid`, `field`, `value`) voor
  weergavenaam, telefoon en notitie. De site toont de eigen waarde als die er
  is, anders de waarde uit LDAP.

### Fase 4: huishoudens, rollen en delegatie

- Generieke versies van relaties (partner, ouder/kind), rollen en delegatie,
  per tenantsite. Waar dat kan, overnemen van de AVP-code door de generieke
  kern los te maken; niet kopiëren.
- Pas starten als fase 1 tot en met 3 in gebruik zijn.

## Werk buiten deze repo

- **docker-scripts:** de schrijfaccounts, de ACL's en de grenstests (fase 2),
  en de secrets in de tenantcontainers.
- **Infrastructuur:** de database van VP40-42 staat nu in dezelfde database als
  avpvh.nl (`wpdb`, prefix `vp4042_`). Er staan ook oude `vp4042_avm_*`-tabellen
  van vóór de tenantmodus. Dat strookt niet met "geen gedeelde
  databasecredentials". Neem dit mee in het infrastructuurplan, los van dit
  plan.

## Uitrol

- Tenantsites zijn live. Elke deploy en elke ACL-wijziging gebeurt alleen na
  akkoord.
- Fase 1 staat aan op elke tenantsite met een directory, zonder serverwijziging.
  `'member_admin' => false` in het tenantbestand zet het per site uit.
  Toegang blijft de LDAP-groepen volgen: een extra adres hoort altijd bij een
  bestaand lid.

## Open punten

- ~~Bij fase 1 de bevestigingslink meteen meenemen?~~ Ja, zit in fase 1.
- Mag een tenantbeheerder ook beheerders aanwijzen (de beheergroep van de
  eigen tenant), of blijft dat bij de ancestor? Advies: alleen de ancestor.
