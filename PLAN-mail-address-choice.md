# Plan: een eigen adres voor de nieuwsbrief en voor clubmail

Status: voorstel (2026-12-23). Nog niet gebouwd.

## Wat we willen

Een lid kiest zelf naar welk adres de **nieuwsbrief** gaat en naar welk adres
de **clubmail** gaat (ledenmails, activiteiten, betalingen). Dat mogen twee
verschillende adressen zijn, en allebei mogen ze afwijken van het adres waarmee
het lid inlogt.

Aanleiding: bij de aanmelding voor 50 jaar archeo gaven leden voor de
nieuwsbrief vaak een ander adres op dan het adres dat de site van hen kent.
Nu kan de site maar één adres per lid gebruiken, en moest de lijst voor
Mailchimp met de hand worden samengesteld.

## Hoe het nu zit

| Onderdeel | Nu |
|---|---|
| Hoofdadres | Staat in de directory (`mail` van het account). Is het inlogadres en het enige adres waar mail heen gaat. Leden zonder echt adres hebben `<uid>@avpvh.local`. |
| Extra adressen | `avm_member_identities`: maximaal 3 per lid (e-mail, Google, Microsoft), met `is_primary` en `verified_at`. Alleen gebruikt voor inloggen en herkennen. |
| Bevestigen | `AVPVH_Email_Identity` stuurt een bevestigingslink; na klikken krijgt het adres `verified_at`. |
| Mailinglijsten | `AVPVH_Mailing_Lists::resolve()` / `combine()` nemen `$member->email`; zonder eigen adres valt `mail_recipient()` terug op partner of ouder. Soort `newsletter` vereist het kenmerk `nieuwsbrief`. |
| Nieuwsbrief | Wordt door een vrijwilliger via Mailchimp verstuurd, met een met de hand gemaakte lijst. |

## Besluiten

1. **Twee keuzes per lid: clubmail en nieuwsbrief.** Elk wijst naar één van de
   eigen adressen van het lid (een rij in `avm_member_identities`). Niets
   gekozen betekent: het hoofdadres. Wie niets doet, merkt dus niets.
2. **Alleen bevestigde adressen.** Een adres kan pas voor mail gekozen worden als
   het `verified_at` heeft (of het hoofdadres is). Zo gaat mail nooit naar een
   tikfout of naar iemand anders. Een onbevestigd adres krijgt in het profiel een
   knop *bevestigen*, die de bestaande bevestigingsmail stuurt.
   Het bestuur mag in het beheer een onbevestigd adres kiezen (bijvoorbeeld een
   adres dat iemand in een formulier opgaf), maar het beheer laat dan zien dat het
   onbevestigd is.
3. **Het hoofdadres blijft het inlog- en directory-adres.** De keuzes veranderen
   niets aan inloggen of aan de directory.
4. **Mailchimp zolang de nieuwsbrief daar vandaan gaat.** De site levert de lijst:
   een nieuwsbrieflijst krijgt een CSV-export met de gekozen adressen, in de
   kolommen die Mailchimp verwacht. De voorkeur van de eigenaar is om op termijn
   vanaf de site zelf te versturen; de keuze van het adres werkt daar dan al voor
   (zie *Later*).
5. **Wie het adres weghaalt, valt terug op het hoofdadres.** Verwijdert een lid
   een gekozen adres, dan vervalt de keuze. De mail gaat dan weer naar het
   hoofdadres, niet nergens heen.

6. **Een lid beheert zijn eigen adressen** (besluit eigenaar 2026-12-23), zie
   *Adressen beheren*. Het primaire adres kan nooit verwijderd worden.
7. **Het bestuur mag om bevestiging vragen.** Bij een onbevestigd adres staat in
   het beheer een knop *Vraag om bevestiging*; die stuurt de bestaande
   bevestigingsmail naar dat adres.
8. **Gezinnen lopen via de bestaande terugval** op partner of ouder (besluit
   eigenaar 2026-12-23). Een adres blijft uniek per lid; een gezinsadres hoort bij
   één lid, de anderen krijgen hun mail via die terugval.

## Adressen beheren

Wat een lid in *Mijn gegevens* met zijn eigen adressen kan:

| Actie | Nu | Straks |
|---|---|---|
| Adres toevoegen | Kan, met bevestigingslink | Blijft zo |
| Onbevestigd adres bevestigen | Kan niet: een adres dat het bestuur toevoegde toont alleen *Niet geverifieerd* | Knop *Bevestigen*: stuurt de bevestigingsmail naar dat adres; na klikken krijgt het `verified_at` |
| Primair maken | Kan, alleen voor bevestigde adressen | Blijft zo |
| Verwijderen | Kan, ook het primaire adres als er nog een ander bevestigd adres is (`can_delete_identity()`) | Kan voor elk adres behalve het primaire. Wie het primaire adres kwijt wil, maakt eerst een ander adres primair. |

- `can_delete_identity()` krijgt de regel *nooit het primaire adres*, en
  `handle_remove_identity()` controleert dat ook (een vervalste POST mag het niet
  omzeilen). Tests voor beide.
- De bevestigingsknop gebruikt `AVPVH_Email_Identity` met dezelfde limiet
  (`MAILS_PER_HOUR`) en dezelfde vervaltijd als bij toevoegen, maar maakt geen
  nieuwe rij: hij zet `verified_at` op de bestaande.
- Het primaire adres komt soms alleen uit de directory, zonder rij in
  `avm_member_identities` (bijvoorbeeld als het bestuur het in het beheer
  invulde). `sync_primary_email_identity()` maakt die rij nu pas aan bij het
  eerste inloggen. Het beheer maakt hem voortaan meteen aan bij het opslaan van
  het adres, als *onbevestigd*, zodat het lid hem in *Mijn gegevens* ziet en kan
  bevestigen.

## Een adres als onjuist markeren

Besluit eigenaar 2026-12-24: een adres dat niet klopt (mail komt terug, het is
van iemand anders) krijgt een streep erdoor in plaats van te verdwijnen.

- **Wie:** het bestuur (`can_manage_members()`; een lid met verhoogde rechten
  alleen door een sitebeheerder), in *Ledendetail* en in het beheerblok op het
  profiel. Knop *Onjuist…* met een korte toelichting (optioneel), en
  *Toch juist* om de markering weg te halen. Aliassen krijgen geen mail en
  dus geen markering.
- **Wat het lid ziet:** het adres doorgestreept, met *Onjuist: <toelichting>*,
  en een knop *Bevestigen*. Wie op de bevestigingslink klikt, laat zien dat
  de mailbox werkt: de markering gaat dan weg. Het bestuur kan ook om
  bevestiging vragen.
- **Gevolg:** er gaat geen mail meer naartoe. Lijsten slaan het lid over met
  de reden *e-mailadres staat als onjuist gemarkeerd*, of vallen terug op
  partner of ouder; een partner of ouder met een onjuist adres is geen
  terugval. Meldingen over gewijzigde inloggegevens gaan er ook niet heen.
  Inloggen met het adres blijft werken.
- **Primair:** een onjuist primair adres blijft primair (en in de directory)
  tot er een ander adres primair wordt. Een onjuist adres kan zelf niet
  primair worden, en bij het verwijderen van het primaire adres kiest het
  beheer nooit een onjuist adres als opvolger.
- **Opslag:** kolommen `is_incorrect` en `incorrect_reason` op
  `avm_member_identities` (db 2.51), dezelfde namen als bij postadressen.
  Elke wijziging komt in de wijzigingslog (veld `email_incorrect`).
- Gebouwd in 1.0.194.

## Opslag

Twee kolommen op `avm_member_identities`: `use_for_club TINYINT` en
`use_for_newsletter TINYINT`, elk hooguit één keer `1` per lid (afgedwongen in de
code bij het opslaan, in één transactie: eerst de oude op `0`, dan de nieuwe op
`1`). Een kolom per keuze houdt de vraag "welk adres voor wat" bij het adres
zelf, zodat verwijderen van het adres de keuze vanzelf meeneemt (besluit 5).

Het hoofdadres staat niet altijd als rij in de tabel. Daarom: geen rij met `1`
betekent hoofdadres. `sync_primary_email_identity()` blijft zoals hij is.

Een db-versiesprong met `dbDelta`; bestaande rijen krijgen `0`.

## Waar het adres gekozen wordt

- **Mijn gegevens** (`AVPVH_Member_Profile_Sections`, het blok met
  inlogadressen): bij elk bevestigd adres twee keuzerondjes *clubmail* en
  *nieuwsbrief*, plus *hoofdadres* als standaard. Een korte uitleg erboven.
- **Beheer, ledendetail, tabblad Contact**: dezelfde keuzes, voor wie leden mag
  beheren (`can_manage_members()`), met de aantekening *onbevestigd* waar dat geldt.
- Elke wijziging komt in de wijzigingslog (`log_member_change()`, velden
  `mail_club` en `mail_newsletter`).

## Waar het adres gebruikt wordt

Eén functie bepaalt het adres: `AVPVH_Mailing_Lists::address_for(int $member_id,
string $purpose)` met `$purpose` `club` of `newsletter`. Zij geeft het gekozen
adres, anders het hoofdadres, anders de terugval op partner of ouder zoals nu.

- `resolve()` / `combine()`: lijsten van soort `newsletter` nemen
  `address_for(…, 'newsletter')`, alle andere `address_for(…, 'club')`. Het
  ontdubbelen per adres blijft.
- `mail_recipient()` wordt `address_for(…, 'club')`.
- Losse mails aan één lid in deze plugin (`AVPVH_Mailing_Mail`,
  profielformulier) gaan langs dezelfde functie. Inlog- en bevestigingsmails
  niet: die horen bij het inlogadres of het te bevestigen adres.
- **Andere plugins** (boekhouding stuurt betaalherinneringen en
  bestelbevestigingen): eerst nagaan waar die het adres vandaan halen. Ze krijgen
  een publieke functie `avpvh_mbrs_mail_address(int $member_id, string $purpose)`
  (prefix volgens de naamregels). Ombouwen daar is een aparte PR in die repo.

## Export voor Mailchimp

Op de pagina van een mailinglijst van soort `newsletter`: knop *Exporteer voor
Mailchimp* (CSV, UTF-8). Kolommen `Email Address`, `First Name`, `Last Name`.
Eén rij per adres, met de adressen uit `address_for(…, 'newsletter')`. De
overgeslagen leden (geen adres, overleden, uitgesloten) staan zoals nu op het
scherm, niet in de CSV. Alleen voor wie mailinglijsten mag beheren; nonce en
`Content-Disposition: attachment`.

Mailchimp kan uitschrijvingen niet terugmelden aan de site zolang er geen
koppeling is. Daarom staat bij de knop dat een uitschrijving in Mailchimp ook op
de site moet (het kenmerk *nieuwsbrief* uitzetten).

## Fasen

1. **Opslag en `address_for()`**, met tests (gekozen, onbevestigd in beheer,
   geen keuze, adres verwijderd, terugval op partner/ouder).
   Gebouwd in 1.0.195 (db 2.52): `AVPVH_DB::set_mail_choice()`,
   `mail_choices()` en `can_pick_for_mail()`; `mail_recipient()` is nu
   `address_for(…, 'club')`. Een keuze voor het primaire adres wist de keuze;
   een gekozen adres dat later als onjuist gemarkeerd wordt, telt niet meer.
   Bij de terugval op partner of ouder telt hun keuze voor dezelfde soort mail.
2. **Lijsten en losse mails** langs `address_for()`.
   Gebouwd in 1.0.196: `resolve()` neemt per lid de keuze voor de soort mail
   van de lijst (`purpose_of()`: nieuwsbrieflijst → nieuwsbrief, anders
   clubmail), ook bij de terugval op partner of ouder. Mailings, activiteiten
   en bestandsverzending lopen via `resolve()`, losse clubmail via
   `mail_recipient()`. Staat iemand op een clublijst én een nieuwsbrieflijst
   van dezelfde mailing, dan krijgt hij één mail, op het adres van de eerste
   lijst. Proefmails aan de verzender en inlog- en bevestigingsmails gaan niet
   langs de keuze.
3. **Adressen beheren**: primair adres niet verwijderbaar, knop *Bevestigen*
   voor het lid, *Vraag om bevestiging* voor het bestuur, rij voor het primaire
   adres bij opslaan in het beheer. Kan los van de rest en eerst.
   Gebouwd in 1.0.193; *onjuist markeren* in 1.0.194.
4. **Keuze in Mijn gegevens en in het beheer.**
   Gebouwd in 1.0.197: onder de adrestabel het blok *Waar gaat de mail heen?*
   met twee keuzelijsten (clubmail, nieuwsbrief), standaard het primaire adres.
   In *Mijn gegevens* alleen bevestigde adressen; in het beheerblok op het
   profiel en in Ledendetail ook onbevestigde, met *(onbevestigd)* erachter.
   Geen ander adres om te kiezen: geen blok. Wie de inlogadressen van het lid
   mag beheren, mag ook kiezen (ook een ouder voor een minderjarig kind).
   In plaats van keuzerondjes per adres: een keuzelijst per soort mail, zodat
   het geen formulier in de tabel wordt.
5. **CSV-export voor Mailchimp.**
   Gebouwd in 1.0.198: knop *Exporteer voor Mailchimp* op de pagina van een
   nieuwsbrieflijst, voor de eigenaars van de lijst. De ontvangers zoals de
   pagina ze toont (met de terugval op partner of ouder), rijen zonder echt
   adres niet. Achternaam met tussenvoegsel. Een cel die met = + - of @
   begint, krijgt een apostrof ervoor. Bestand `mailchimp-<lijst>-<datum>.csv`.
6. **Andere plugins**: inventaris en de publieke functie; ombouw in hun eigen repo.
   De publieke functie is gebouwd in 1.0.199:
   `avpvh_mbrs_mail_address(int $member_id, string $purpose = 'club')`, die
   `address_for()` aanroept. Een onbekende soort mail telt als clubmail. De
   oude `avpvh_member_mail_recipient()` blijft bestaan en is gelijk aan de
   variant voor clubmail. Zie *Inventaris andere plugins* hieronder.

## Inventaris andere plugins

Stand van 2026-12-25, `main` van elke repo.

**avpvh-bookkeeping**

Al via de keuze (`avpvh_member_mail_recipient()`):

- betaalherinneringen (`class-reminder-rules.php` `mail_recipient()`,
  gebruikt door `class-reminders.php`).

Nog rechtstreeks naar `$member->email`, het primaire adres. Zonder keuze,
zonder terugval op partner of ouder, en ook naar een adres dat als onjuist
gemarkeerd staat:

| Waar | Mail |
|---|---|
| `class-admin.php` `maybe_send_donation_emails()` | bedankje voor een gift |
| `class-admin.php` betaalverzoek (`payment_request`) | betaalverzoek voor een contributie- of activiteitspost |
| `class-admin.php` `send_penningmeester_mail()` | mail van de penningmeester aan een lid |
| `class-admin.php` `mail_credit_applied()` en `handle_donate_credit()` | tegoed verrekend of geschonken |
| `class-document-requests.php` | verzoek om een document |
| `class-disputes.php` `deliver()` | antwoord op een betwisting |

Ombouw: deze plekken vragen `avpvh_mbrs_mail_address($id, 'club')`, en
vallen terug op `$member->email` als de functie niet bestaat. Het log in
*Verzonden mails* bewaart het adres waar de mail echt heen ging. Bij een
terugval op partner of ouder noemt de mail het lid bij naam, zoals de
herinneringen al doen. Dit wordt een eigen PR in de boekhouding-repo, in de
sessie van die plugin.

Geen ombouw nodig: die mails gaan niet naar het adres van een lid.

- meldingen aan de penningmeester (functieadres);
- bestel- en congresbevestigingen (adres uit het bestelformulier);
- `order_lookup`;
- antwoord op een ingestuurde bon (het adres van de afzender);
- fotodeling (adres van de deling);
- salarisherinnering.

**avpvh-gallery**

- Fotoselectie klaar (`class-photo-shares-mail.php`): gaat naar het
  Google-account dat toegang tot de Drive-map heeft. Dat moet zo blijven:
  geen ombouw.

**avpvh-filelist**

- Verstuurt naar adressen die iemand intypt.
- Versturen naar een groep gaat via deze plugin (`AVPVH_Filelist_Send` en
  `resolve()`), dus via de keuze sinds 1.0.196.

**avpvh-find-and-view, avpvh-print-map, avpvh-print-website, avpvh-theme-fixes**

- Geen mail aan leden.

**avpvh-link-checker**

- Mailt alleen beheerders over kapotte links: geen ombouw.

Elke fase een eigen PR, met versiesprong. Eerst op pvh.

## Later

- **De nieuwsbrief vanaf de site versturen** in plaats van via Mailchimp. Dan
  nodig: een uitschrijflink in elke nieuwsbrief (zet het kenmerk uit), een
  `List-Unsubscribe`-kop, verzending in porties via de bestaande uitgestelde mail,
  en nagaan of de huidige mailroute (FluentSMTP via Workspace) de aantallen en de
  eisen van grote mailproviders aankan. Een eigen plan als het zover is.
- **Een koppeling met Mailchimp** (API) zodat uitschrijvingen vanzelf terugkomen.
  Alleen als versturen vanaf de site er niet komt.

## Open vragen

Geen. Beantwoord op 2026-12-23: gezinnen via de terugval (besluit 8); het
bestuur mag om bevestiging vragen (besluit 7).
