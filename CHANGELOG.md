# Changelog Zeplanix Flow

## 0.15.5 (WordPress.org-review AUTOPREREVIEW 15 december 2026)

- `Core\Req::post( $types )`: de enige plek die `$_POST` leest; elk veld opgeschoond (standaard `sanitize_textarea_field`,
  ook geneste lijsten via `map_deep`; `url`, `email`, `int`, `key`, `json`, `secret` per veld). Alle 21 handlers die de hele
  `$_POST` doorgaven, gebruiken het nu. `Requests::submit` controleert de nonce met een opgeschoonde waarde.
- `Core\Req::files( $field )`: geüploade bestanden per element genormaliseerd (aanvraag, werkbon, import).
- `Core\Files::store`: `wp_handle_upload()` / `wp_handle_sideload()` met een tijdelijk `upload_dir`-filter naar de privémap,
  vaste willekeurige naam, alleen jpg/png/webp/pdf. Geen `move_uploaded_file()` meer.
- `Domain\Import`: `libxml_disable_entity_loader()` weg (DOCTYPE/ENTITY blijven geweigerd, `LIBXML_NONET`, geen `LIBXML_NOENT`).
- Menu zonder positie (niet meer tussen de kernitems).
- Korte beschrijving: "one file per customer job" (gelijk aan de lange beschrijving).

## 0.15.4 (F1 blok 2: afmelden voor reviewverzoeken, 12 december 2026)

Een reviewverzoek aan een bestaande klant is direct marketing (BE/NL): elke mail moet een eenvoudige manier geven om af te melden.
Schema 22: `contacts.review_optout_gmt`.
- `Domain\ReviewOptout`: sleutel = klantnummer + HMAC met het geheim van de site (niets bewaard); afmelden per e-mailadres (zoals
  de wachtlijst); vakje op de klantkaart (planner/eigenaar, `Crm::can_label` + `can_see`), audit `contact.review_optout`/`_optin`.
- `Front\ReviewStopPage`: `/?zflow=review-stop&zflow_k=…` toont alleen een knop (POST + nonce naar admin-post): een mailscanner die
  links opent, meldt niemand af. Snelheidsgrens op pagina en knop.
- `Automations::compose()` (review_request): afgemelde klant → overgeslagen met reden "De klant heeft zich afgemeld voor
  reviewverzoeken."; de mail krijgt de afmeldlink onderaan.
- 10 nieuwe teksten in nl_BE, nl_NL, fr_FR, de_DE, es_ES, it_IT.

## 0.15.3 (WordPress.org-scan: "Tested up to 7.1 < 7.2"; compatibiliteit WordPress 7.2, 12 december 2026)

WordPress 7.2 schoont HTML standaard op met de HTML-API (`default-filters.php`: `wp_kses_force_legacy_parser` = false). Die nieuwe
kses stopt bij elke `<noscript>`-starttag: op de boekings- en offertepagina vielen de melding "zet JavaScript aan" en de afsluitende
`</div>` van het blok weg, waardoor inhoud onder de shortcode binnen het Flow-blok kon vallen. Schema 21 (ongewijzigd).
- `Core\Kses::clean()`: elk noscript-blok apart door `wp_kses` (zonder noscript), plaatshouder met willekeurige sleutel, daarna terug.
  Een binnenkant die na opschonen nog "noscript" bevat, gaat weg (mXSS: noscript is ruwe tekst in een browser met scripts).
- readme: Tested up to 7.2.
- Tests: b26 (+8: controle op de controle op 7.2, DOM gelijk, oude = nieuwe kses, binnenkant, mXSS, genest, twee blokken, zonder
  noscript), wporg (+1: Tested up to ≥ de WordPress van de run), b22 (paginering aanvaardt `&#38;` van de nieuwe kses).

## 0.15.2 (Freemius-melding bij upload: geen uninstall.php, 11 december 2026)

Freemius weigert een plugin met `uninstall.php` in de hoofdmap: WordPress voert dan dat bestand uit en slaat de uninstall-hook van de
SDK over. Schema 21 (ongewijzigd).
- `uninstall.php` weg; dezelfde logica in **`Core\Uninstall::run()`** (tabellenlijst in `Uninstall::tables()`).
- Hoofdbestand: `zeplanix_flow_fs()->add_action( 'after_uninstall', [Uninstall, run] )`. Zonder SDK (`Core\FsOff`) wordt dat de gewone
  uninstall-hook van WordPress (`register_uninstall_hook`).
- Gedrag ongewijzigd: standaard blijft alles bewaard; wissen alleen met "Alle Flow-gegevens wissen bij verwijderen".
- Tests: verwijzingen naar `uninstall.php` → `includes/Core/Uninstall.php`; m2b wist via de echte `uninstall_plugin()` van WordPress;
  b28 deel 4 verwijdert via de echte Freemius-hook; mkrelease weigert een `uninstall.php`.

## 0.15.1 (kandidaat voor WordPress.org en Freemius = 0.15.1-b2 + checklist; Freemius: één code → gratis zip + Pro-zip, 11 december 2026)

VRAGEN #11 beantwoord (Freemius 47844, slug zeplanix-flow, publieke sleutel), eigenaar: "één code, 2 zips", proef 3 dagen blijft.
Schema 21 (ongewijzigd). Blokkade A (Pro-code in de gratis plugin) opgelost.
- **Freemius-SDK 2.13.5** in `vendor/freemius/` (zelfde versie als One Pro). `zeplanix_flow_fs()` in het hoofdbestand; zonder SDK of met
  `ZEPLANIX_FLOW_NO_FREEMIUS` (tests) `Core\FsOff`, nooit een fatale fout. Menu's Account/Prijzen onder Zeplanix Flow, geen support/contact.
- **Pro-code in `includes/Pro/`** (zelfde namespaces, autoloader valt terug): werkplek (6 klassen), push (Push, WebPush), e-mails → taken
  (MailIn ×2, Imap, MailParse), **Mollie** (was `Domain\Payments`), `Admin\ProSettings` (werkplek- en Mollie-velden). De kop
  `@fs_premium_only` sluit die map en de 4 werkplek-assets uit; Freemius maakt daaruit de gratis zip.
- **`Plugin::pro()`** = licentie of proef (`can_use_premium_code()`), testfilter `zeplanix_flow/pro` alleen in de Pro-zip; `Plugin::ws_on()`.
- **Gratis code zonder Pro-klassen:** `Domain\Payments` (gevel), `Domain\PushData` en `Domain\MailStore` (privacy en opruimen ook na
  een downgrade), `Front\Look` (iconen/bedrijfsnaam voor de gratis klantapp). Elke oproep naar Pro achter `class_exists`/`pro()`/`ws_on()`;
  `[zeplanix_flow_werkplek_knop]` geeft in de gratis zip niets.
- readme: Pro = aparte download; Freemius bij External services (opt-in).
- WordPress.org-checklist (skill wporg-review-klaar, One/Estate): geen doorverwijzing na activeren (`redirect_on_activation` = false,
  #15); `ctype_*` vervangen door `preg_match` (#9, ook in Pro); geen Mollie-webhook in de gratis zip.
- Tests: `b28-test.php` (31) + `tests/tools/fs-free-run.php`, `fs-strip.php` (nabootsing van de Freemius-processor), `mut-b28.py` (9/9),
  `mkrelease.sh … free-release`, `ZEPLANIX_FLOW_NO_FREEMIUS` in mkwp/mkwp-my/pg (`ZF_FS=1` = echte SDK); paden naar `includes/Pro/`.

## 0.15.1-b1 (bouwversie, WordPress.org-patronen deel 1: beheer, december 2026, niet gepubliceerd)

VRAGEN 45 = ja. Chassis van Zeplanix One (`zeplanix_get_arg()` / `zeplanix_view_url()`), in Flow als `Core\Req`. Schema 21 (ongewijzigd).
- **Beheer leest `$_GET` alleen na de nonce `_zxv`** (`Req::arg/int/key/has`). Ontbreekt of verloopt de nonce, dan toont het
  scherm de standaardweergave (lijst, vandaag), nooit een fout. Alle beheerlinks en redirects met een toestand krijgen de nonce
  via `Req::nav()`/`Req::page()`; zoek- en filterformulieren een verborgen veld `_zxv`; de paginering van Dossiers ook.
- **E-maillinks** (aanvraag, offerte aanvaard/geweigerd, werkbon, agenda-dag) ontstaan buiten de sessie en kunnen geen geldige
  nonce dragen: ze wijzen naar de beheerpagina met een anker `#zf-open-<soort>-<id>`; `admin.js` maakt er de link met de nonce
  van de ingelogde gebruiker van (`wp_localize_script` → `zeplanixFlowNav`).
- **Pdf- en bestandshandlers** (offerte, werkbon, klantkaart/stickers, bijlage): eerst `check_admin_referer()` met een vaste actie,
  pas daarna `id`/`v`/`f` lezen (LL 333). Rechten per object blijven in de handler en de domeinlaag.
- **Werkplek (stap 3):** leest `$_GET` alleen via `Req` na de nonce (weergave, melding, werkbon, klant, filters, dag, zoeken).
  Tabs en links in de werkplek dragen de nonce (`Workspace::url()`); het zoekformulier een verborgen `_zxv`. Routering via
  geregistreerde query-vars: `zeplanix_flow_ws` (zonder mooie links) en `zeplanix_flow_file` (manifest en service worker,
  vroeger `?zf=`). **Pushmeldingen** linken naar de werkplek met een anker `#zw-go:v=agenda&day=…`; `werkplek.js` maakt er met
  de nonce van de ingelogde gebruiker (`<body data-zw-nav>`) de echte link van, ook als de werkplek al openstaat (hashchange) en
  na inloggen (het anker gaat mee met het inlogformulier). Na uitloggen hoort de nonce van de melding bij "niet ingelogd".
- **mb_* met terugval (stap 4):** alle `mb_substr/mb_strlen/mb_strtolower/mb_strtoupper` via `Core\Str` (zonder mbstring:
  `_mb_substr`/`_mb_strlen` van WordPress en een vaste tabel voor letters met accent). `MailParse::to_utf8` werkt zonder mbstring
  (UTF-8 blijft, anders iconv of Windows-1252).
- **Werkbon:** JS-object `zeplanixFlowWo` (was `ZFW`); de werkbonpagina van de klant drukt script en teksten af via
  `wp_print_scripts()` (geen losse script-tag meer in `WorkorderPage`).
- **Geen losse script- of stijltags meer (stap 5):** eigen pagina's zonder thema (offerte, betaalverzoek, werkbon, klantomgeving,
  werkplek) drukken stijlen en scripts af via `Front\Standalone` (`wp_register_*` + `wp_print_*` met alleen de eigen handles: geen
  scripts van andere plugins). Eén klik op betaal- en klantpagina's via `assets/standalone.js`; import-autodoorgaan, foto kiezen
  en concepten bij uitval in `admin.js`; "Afspraak plannen" via `assets/plan-prefill.js` + `zeplanixFlowPlan`.
- **Werkplek:** `handle()` controleert eerst de nonce tegen een vaste lijst acties (inloggen, uitloggen, meldingen) en leest pas
  daarna `zfw_do`; een verlopen formulier geeft de melding "verlopen" (de meldingen-fetch een JSON-fout).
- **Werkbon:** `back` en `$_FILES` worden alleen nog in de handler gelezen, na `check_admin_referer()`.
- **Shortcodes door `wp_kses` (stap 6):** de 6 shortcodes geven hun HTML terug via `Core\Kses::clean()` (één vaste allowlist met
  formulieren, svg, canvas, `data-*` en aria-attributen; filter `zeplanix_flow/kses_ui`). De HTML van Flow blijft identiek.
- **CSS/JS alleen op eigen schermen** nagekeken en bewaakt (beheer en voorkant); alle selectors onder een eigen klasse.
- **Klantlinks zonder `$_GET` (stap 7, VRAGEN 47 = geen klantsites, oude links vervallen zonder doorverwijzing):**
  - Shortcodepagina's lezen geregistreerde query-vars (`Core\Qv`): `zflow_q` (offerte), `zflow_t` (afspraak beheren),
    `zflow_paid`, `zflow_m` (onderhoud), `zflow_plan`, `zflow_w`/`zflow_leave`/`zflow_stop` (wachtlijst), `zflow_ok`/`zflow_n`
    (aanvraag verstuurd). Een adres met alleen deze vars op de statische voorpagina blijft de voorpagina.
  - Klantpagina's zonder thema op een voorkantadres via `Front\Router`: `/?zflow=client|client-pdf|client-app|card|pay|
    workorder|workorder-pdf|quote|quote-pdf|ics|calendar&zflow_k=<token>` (vroeger admin-post.php met `k`, `c`, `key`, `zf_wo`,
    `zf_q`, `t`). Klantapp: scope = de site.
  - Formulieren (betalen, meerwerk, servicekaart) en AJAX van boeking, offerte en aanvraag: **nonce eerst en apart**, dan pas
    een veld; verlopen → 403 met terugknop. Vrije momenten, Mijn afspraak en de wachtlijst-acties posten met een verse nonce
    (`booking.js`: `nonced()`, één keer opnieuw bij code "nonce").
- Geen `$_GET`, `$_REQUEST` of `NonceVerification`-uitzondering meer buiten `Admin`, `Core\Req`, `Core\Files` en de Mollie-webhook.
  Nog niet in deze bouwversie: werkplekknop in header/menu van het thema (10b-5c, Pro, zie OVERDRACHT).

## 0.15.0 (releasekandidaat, december 2026, niet gepubliceerd)

Samenvoeging van de bouwversies 0.15.0-b4 tot en met 0.15.0-b21 (details per bouwversie hieronder, onder "Bouwnotities").
**Schema 15 → 21.** Upgrade vanaf 0.14.0 zonder handwerk: nieuwe tabellen voor pushmeldingen, import, middelen per boeking en
ontvangen e-mails, nieuwe kolommen voor taken (`tasks.i18n`) en offertes (`quotes.costs`). Bestaande gegevens blijven
ongewijzigd; een upgrade maakt geen meldingen en verstuurt geen mails. Nieuwe automatiseringen en het postvak staan uit.

### Werkplek (Pro)
- **Pushmeldingen** per toestel (b4): nieuwe of verplaatste afspraak voor de medewerker; nieuwe boeking, aanvraag en volledige
  betaling voor planner en eigenaar. Op het vergrendelscherm geen klantgegevens. Service worker alleen voor `push` en
  `notificationclick`, geen cache.
- **E-mails naar taken** (b17, schema 21): Flow leest één map van een postvak (IMAP, alleen lezen, zonder ext-imap) en maakt van
  elke nieuwe klantmail een taak bij het juiste dossier; automatische antwoorden, nieuwsbrieven, eigen mails en dubbels worden
  overgeslagen. Mail ook met de hand toe te voegen (.eml of plakken). Fouten zeggen wat je nakijkt (b20). Een mailtaak vervalt
  op het einde van vandaag (b18).

### Klanten en ingebruikname
- **Klantapp light** (b5): de klantomgeving als app op het beginscherm (manifest, geen service worker), "Wat staat er open",
  Bellen/E-mail, veelgestelde vragen.
- **Aan de slag en klanten importeren** uit CSV of Excel (b6), met voorbeeld per rij, geen overschrijvingen, hervatten en
  ongedaan maken.
- **Klantenlijst en klantenkaart in het gratis beheer** (b10–b11), met rechten R1 en een echte 403.

### Planning
- **Meerdere middelen per boeking** (b15, schema 20): een dienst kan tot 5 ruimtes of toestellen tegelijk nodig hebben.
  Verzetten neemt de middelen van de dienst van nu mee (bestaande fout hersteld).
- **Boekingspagina** (b16): een uitvaldag van een middel is gesloten, niet "volzet"; "net geboekt" staat in beeld.
- **Middel buiten gebruik → taak per getroffen afspraak** (b18–b19, b21), samengevoegd met afwezigheid; "Weer in gebruik";
  titel met de naam van het middel vooraan, reden met meervoud; conceptberichten aan de klant zonder interne namen.
- **"Afspraak plannen"** uit een aanvaarde offerte kiest de dienst uit de offerte (b13).

### Opvolging en cijfers
- **Statistieken** voor de eigenaar (b8): aanvragen, offertes, omzet uit werkbonnen, invulgraad, onderhoud.
- **Marge per opdracht** (b14, schema 19): interne kostprijs per offerteregel; begroot, werkelijk en verschil op het dossier;
  marge op de werkbon. Kostprijzen gaan nooit naar de klant en zijn alleen voor de eigenaar of wie het recht heeft.
- **Taken in de taal van de lezer** (b13, schema 18).

### Documenten
- **Pdf's in alle Europese talen** van Zeplanix met Noto Sans (b7, SIL OFL 1.1); documenten in de West-Europese tekenset
  blijven byte voor byte gelijk.
- **Stickervellen** voor servicekaarten (8 of 21 per A4, b13).

### Talen
- Frans, Duits, Spaans en Italiaans naast Nederlands (b12), met terugval voor regionale varianten.
- Tekstreview, neutraal Nederlands voor België én Nederland, Frans en Italiaans geslachtsneutraal (b20); eigen Belgische
  vertaling `nl_BE` naast `nl_NL` voor de vier woorden zonder neutrale vorm (b21).

### WordPress.org-voorbereiding
- `readme.txt` in het WordPress.org-formaat met de sectie "External services" (b9–b10); Plugin Check 2.1.0 zonder fouten of
  waarschuwingen; `translators:`-commentaar; herhaalbare release-zip zonder `tests/` (`tests/tools/mkrelease.sh`).

### Nog niet in deze kandidaat
- Gratis- en Pro-build via Freemius (`__premium_only`), echte Mollie-betaling en echte mail: na de proeven op echte toestellen
  en hosting (zie het overdrachtsdossier). Niet publiceren vóór die stappen.

## Bouwnotities 0.15.0-b4 … 0.15.0-b21 (intern, niet gepubliceerd)

### 0.15.0-b21 (december 2026, niet gepubliceerd)

Geen schemawijziging (schema 21). Antwoorden van de eigenaar op VRAGEN 40 en 43 (7/12).

- **Aparte Belgische vertaling (vraag 43):** `languages/zeplanix-flow-nl_BE.*` naast `nl_NL`. Ze verschillen alleen in vier
  woorden waarvoor geen neutrale vorm bestaat: overschrijving ↔ overboeking, voormiddag/namiddag ↔ ochtend/middag, bewaren ↔
  opslaan (alleen de handeling "save/store"; "bewaar deze mail", "blijft bewaard" en de bewaartermijn blijven in beide
  "bewaren") en voorschot ↔ aanbetaling ("het voorschot" → "de aanbetaling"). 54 teksten. `Plugin::lang_locale` kiest nu eerst
  een bestand waarmee de taal begint (nl_NL_formal → nl_NL, niet nl_BE), dan de hoofdvariant (fr_BE → fr_FR), dan een andere.
- **Meervoud in de reden van een toesteltaak (vraag 40):** "Hefbrug en Werkplaats zijn die dag buiten gebruik" (ook "… zijn
  die dag ook buiten gebruik" in de samengevoegde taak), in 5 talen. Het recept bewaart de namen als lijst (`['l' => namen]`,
  lijstwoorden van de WordPress-taal); een open taak van vóór b21 toont het enkelvoud zoals toen en krijgt bij de volgende scan
  het nieuwe recept.
- **Neutraal Nederlands (vraag 42, wat b20 miste):** "Goeiemorgen/-middag/-avond" → "Goedemorgen/-middag/-avond" (werkplek),
  "Vervaldag" → "Vervaldatum" (betaalverzoeken), "Ontwerp" → "Concept" (offerte in opmaak), in nl_NL en nl_BE.
- Test `ws2`: de vaste datum 2026-12-07 als "andere dag zonder afspraken" viel op 7/12/2026 samen met vandaag; nu een dag drie
  jaar terug (alleen de test).

### 0.15.0-b20 (december 2026, niet gepubliceerd)

Geen schemawijziging (schema 21), geen codepad gewijzigd: alleen teksten. Antwoorden van de eigenaar op VRAGEN 41 en 42 (6/12).

- **Tekstreview b14–b19 (vraag 41):** de review van ChatGPT op 83 teksten beoordeeld en deels overgenomen
  (`TEKSTREVIEW-b14-b19-BEOORDELING.md`). 7 Engelse brontekst gewijzigd: de foutmeldingen van de mailserver zeggen nu wat je
  moet nakijken (servernaam en poort, gebruikersnaam en wachtwoord, mapnaam), "Flow probeert het later opnieuw" waar Flow dat
  zelf doet, het wachtwoord dat niet veilig bewaard kan worden verwijst naar de webhost (OpenSSL), en de margekaart zegt "nog
  geen werkelijke cijfers". De fout bij het ophalen van een bericht staat op twee plaatsen in `Core/Imap.php` (beide aangepast).
  Daarnaast vertalingen verbeterd in nl, fr, de, es, it (o.a. fr "Marge par intervention", fr/es "%s (non utilisé)" / "(sin uso)"
  voor een middel dat niet actief is i.p.v. "hors service").
- **Frans geslachtsneutraal:** "%s est absent" / "ne pourra pas être présent" werd fout bij een vrouwelijke medewerker. Nu
  "n'est pas disponible" / "ne sera pas disponible" in 7 teksten (5 klantberichten, 2 interne taken), "(maladie, congé ou
  fermeture)" i.p.v. "(malade, …)".
- **Neutraal Nederlands (vraag 42):** Belgische vormen vervangen in heel Flow: "je kan" → "je kunt", "dat jou past" → "dat voor
  je uitkomt", "in de plaats" → "in plaats daarvan" / nieuwe zin, "afgewerkt" → "afgerond", "opladen" → "uploaden"/"toevoegen",
  "gsm" → "smartphone"/"telefoon"/"mobiel", "herstelling" → "reparatie", "aangerekend" → "in rekening gebracht", "teruggestort"
  → "terugbetaald", "op hetzelfde uur" → "op hetzelfde tijdstip". Bewust niet gewijzigd (geen woord dat in beide landen gewoon
  is): "overschrijving", "voormiddag/namiddag", "bewaren", "voorschot" (VRAGEN 43).
- Berichten aan de klant bij afwezigheid met een nieuw moment (nl, it) volgen nu dezelfde opbouw als het b19-bericht.

### 0.15.0-b19 (december 2026, niet gepubliceerd)

Geen schemawijziging (schema 21). Antwoorden van de eigenaar (VRAGEN.md, 6/12 19:3x UTC).

- **Titel toesteltaak met de naam van het middel vooraan:** "<middel> buiten gebruik: <dienst> op <moment>" (bij twee of meer
  middelen een lijst met de woorden van de WordPress-taal: "Hefbrug 2 en Werkplaats B buiten gebruik: …"). Geldt ook voor
  ruimtes. Nieuw lijsttype `['l' => namen]` in de taakrecepten (`wp_sprintf( '%l' )`); open taken krijgen de nieuwe titel bij de
  volgende scan.
- **Uitvalpagina (afwezigheid) bij een samengevoegde taak:** valt die dag ook een middel van de afspraak uit, dan vermelden de
  conceptberichten "Verplaatsen naar …" en "Klant laat kiezen" ook het toestel (OVERDRACHT b18 §4.2). `Tasks::down_names()`
  (publiek, alleen lezen). "Overdragen op hetzelfde moment" verschijnt dan niet (de engine ziet het middel als bezet).
- 1 tekst gewijzigd (titel) + 2 nieuwe teksten, in 5 talen. Tests: `tests/b19-test.php`, `tests/tools/mut-b19.py`.

### 0.15.0-b18 (december 2026, niet gepubliceerd)

Geen schemawijziging (schema 21). Antwoorden van de eigenaar op VRAGEN 32 en 39 (6/12, "ja"), plus de knopstijl uit
OVERDRACHT b17 §4.3.

- **Vraag 32 · lopende afspraken bij een uitgevallen middel.** Nieuwe taaksoort `resource_down` ("Ruimtes en toestellen"):
  per bevestigde of nog te betalen afspraak die nog niet begonnen is en een middel nodig heeft dat die dag buiten gebruik
  is, één taak "Toestel buiten gebruik: <dienst> op <moment>" (prioriteit hoog, uiterste datum = begin van de afspraak,
  reden met de namen van de middelen). Vervolgstap: "Klant een nieuw moment laten kiezen" met het conceptbericht open in de
  taak (aan te passen; `Booking::ask_new_time` met eigen bericht), of negeren met reden (bv. reservetoestel). Bij de klant
  gebeurt niets vanzelf. Een afspraak die nog op betaling wacht, krijgt de uitleg in plaats van het formulier. Alleen
  planner en eigenaar. Een tweede klik verstuurt niets dubbel.
- **Samengevoegd met afwezigheid (keuze eigenaar):** is de medewerker die dag ook afwezig, dan is het één taak (de
  afwezigheidstaak, met beide oorzaken in de reden en de bestaande uitvalpagina als vervolgstap), geen tweede. Die taak krijgt
  een eigen sleutel, zodat een eerder genegeerde afwezigheid de nieuwe oorzaak niet verbergt.
- **Team · "Weer in gebruik":** een middel dat vandaag buiten gebruik staat, toont dat nu als status met de knop "Weer in
  gebruik" (de uitvalrij van vandaag verdwijnt; de taken lossen vanzelf op). Een tweede klik op "Vandaag buiten gebruik"
  voegt geen tweede uitvalrij meer toe; een onbestaand of negatief id wordt geweigerd (LL 252). Na beide knoppen worden de
  taken meteen herberekend. Audit `resource_down` / `resource_up`.
- **Vraag 39 · mailtaak vandaag.** Een mailtaak vervalt op het einde van vandaag in de tijdzone van de site (23:59:59
  lokaal), niet meer "binnen 24 uur": een klantmail staat dezelfde dag in de lijst van de technieker op de werkplek.
- **Knopstijl:** `.zfa-btn.zfa-sub` (tweede knop) kreeg de ondertitelstijl van `.zfa-sub` (15 px, marge boven 6 px); nu
  `margin: 0; font-size: inherit` (zelfde grootte en hoogte als de knop ernaast, o.a. "Verbinding testen", "Afgehandeld").
- 8 nieuwe teksten in 5 talen. Tests: `tests/b18-test.php`, `tests/tools/mut-b18.py`, routes c6 en c7 uitgebreid.

### 0.15.0-b17 (december 2026, niet gepubliceerd)

**Schema 21** (tabel `mail_in`). **C7 · e-mails omzetten naar taken** (PLAN-C7.md; akkoord eigenaar 6/12 "bouw verder",
voorstellen VRAGEN 34–38 aanvaard). `Core/MailParse` (MIME zonder bibliotheek), `Core/Imap` (TLS, EXAMINE + BODY.PEEK, alleen
lezen, zonder ext-imap), `Domain/MailIn` (claimen, regels auto/list/own/bounce/known/unknown, doorgestuurd door de zaak,
koppelen met nummer alleen van dezelfde klant, gesprek, verantwoordelijke = medewerker van de eerstvolgende afspraak, rechten,
dossier maken, privacy, opruimen na 90 dagen), `Admin/MailIn` (postvak instellen en testen, mail toevoegen, mail in de taak),
taaksoorten `mail` en `mail_error` (fouttaak na 3 mislukte pogingen), 51 nieuwe teksten in 5 talen. Pro.

Na de testronde tegen een echte IMAP-server (Dovecot, `tests/tools/imap-check.php`) hersteld vóór oplevering:
- **Andere server, gebruiker of map terwijl het aan staat** hield het oude startpunt: de oude mails van de nieuwe map werden
  taken. Nu begint ook dan een nieuw startpunt (alleen wat vanaf dan binnenkomt).
- **Oude mails telden mee voor de 25 per run** en werden volledig opgehaald om ze daarna over te slaan: na een nieuw startpunt
  in een volle map kwam een nieuwe mail pas na vele runs binnen. Nu vraagt Flow per 500 mails alleen datum en grootte op
  (`Imap::meta`), slaat oude mails over zonder ze op te halen en telt alleen echte mails voor de begrenzing.
- **Een mail groter dan 256 KB met een korte tekst** (grote bijlage) werd niet als "ingekort" gemarkeerd; nu volgens
  `RFC822.SIZE`.
- **Een mail waarvan de taak niet gemaakt kon worden** (databasefout) of waarvan de verwerking halverwege stopte, bleef voor
  altijd "al verwerkt" zonder taak. Nu wordt zo'n rij bij de volgende run opnieuw verwerkt (een verse claim van een andere
  run, jonger dan 10 minuten, blijft een dubbel).
- `fetch()` telde dubbels als nieuwe mails; `Imap::cmd` leest een literal waarna de regel weer met een literal eindigt;
  `Imap::select` geeft `readonly` (de server bevestigt `[READ-ONLY]`).
- **Verbindingsfout in begrijpelijke taal** (LL 19). "Verbinding testen" en de fouttaak toonden de ruwe tekst van PHP of
  OpenSSL (`php_network_getaddresses: getaddrinfo … failed`); bij een certificaatfout geeft PHP `errno 0` en een lege tekst,
  dus stond er "(0)". `Imap::connect` vangt nu de waarschuwingen van de verbinding op en kiest een melding per soort: server
  niet gevonden, geen geldig certificaat voor die naam, geen verbinding op die poort. De technische tekst gaat alleen naar
  de audit (`mail_error`, bij elke test en bij de eerste mislukte poging van een reeks). 3 nieuwe teksten in 5 talen; de
  oude tekst "Could not connect securely to %1$s (%2$s)…" vervalt.
- **Tests:** `imap-wire.py` (TLS-server die de bytes van de client vastlegt): Dovecot aanvaardt niet-ASCII ook in een quoted
  string, dus of Flow een LOGIN met bijzondere tekens als literal `{n}` stuurt (RFC 3501), was tegen Dovecot niet te zien
  (mutatie 29 bleef groen). imap-check 53 → 60, c7-test 66 → 70, mut-c7 33 → 39 mutaties.
- **Meldingen van het mailblok in het blok zelf.** "Verbinding testen" en "Bewaren" sturen terug naar `#zf-mail`; een fout
  bovenaan de pagina viel daardoor buiten beeld (een bewaarfout was zo onzichtbaar), en een testfout stond er twee keer.
  Nu staan fout, "verbinding werkt" en "bewaard" in het blok (`zfme`/`zfmo`). Geen nieuwe teksten.
- **Route c7** voor het eerst gedraaid: 28/28 op PHP 8.3 en 7.4. Routes capp, imp, stats en cust: filters op `debug.log` en
  JS-fouten gelden nu ook voor de WordPress-build uit npm (waarschuwingen van `translation-install.php`/`update.php` zonder
  netwerk, JS-fouten alleen uit Flow, maandnaam in het Engels zonder kerntaalpakket).

### 0.15.0-b16 (december 2026, niet gepubliceerd)

**Geen schemawijziging** (blijft 20). Twee UX-fouten op de boekingspagina (gezien in route c6 van b15; akkoord eigenaar 6/12).
- **Uitvaldag = gesloten, niet "volzet".** `Booking::full_days` keek alleen naar de werkuren: een dag waarop een benodigd
  middel uitgevallen was ("Vandaag buiten gebruik"), had geen momenten en werd daarom als vol getoond, met wachtlijstknop,
  terwijl er die dag niets kan vrijkomen. Nu telt zo'n dag niet als vol (elke uitvalrij van een middel van de dienst, zoals
  in de motor); de pagina toont ze als niet te kiezen. Ontbreekt een benodigd middel, is het niet in gebruik of zijn de
  middelen of uitvaldagen onleesbaar, dan is geen enkele dag vol (dicht falen: geen wachtlijst op een dienst die niet kan).
  Een echt volle dag blijft vol (wachtlijst), ook naast een uitvaldag van een middel dat de dienst niet nodig heeft.
- **"Net geboekt" zichtbaar.** Na een 409 `taken` sprong de klant terug naar de uren, maar de melding stond alleen in het
  verborgen gegevensblad. Nu staat ze ook bovenaan de boekingspagina (`[data-notice]`, als waarschuwing met `role="alert"`).
  Een nieuw uur kiezen (of een andere dienst) haalt de melding en de oude fout in het gegevensblad weg; een eerdere
  infomelding (planlink, wachtlijst) komt terug.
- Geen nieuwe of gewijzigde teksten.

### 0.15.0-b15 (december 2026, niet gepubliceerd)

**Schema 20** (twee tabellen erbij: `service_resources`, `appointment_resources`). **C6 · meerdere middelen per boeking.**
- **Een dienst vraagt 0–5 middelen** (ruimte, toestel). Een moment is alleen vrij als **elk** middel op dat moment onder zijn
  capaciteit zit (EN-regel). "Eén van drie stoelen" blijft capaciteit 3 van één middel. Valt één middel uit (knop "Vandaag
  buiten gebruik") of is het niet meer actief, dan zijn er voor die dienst geen momenten.
- **Opslag:** koppeltabellen `service_resources (item_id, resource_id)` en `appointment_resources (appointment_id,
  resource_id)` zijn de bron van waarheid; de bezetting leest `appointment_resources`. `catalog.resource_id` en
  `appointments.resource_id` blijven bestaan en houden het kleinste id (oudere code, exports, terugkeer naar b14). Stap 20
  neemt de bestaande kolommen over (alle statussen, per blok van 200, idempotent).
- **Boeken en wachtlijst:** de middelen worden binnen de bestaande boekingsvergrendeling gelezen, gecontroleerd en met de
  afspraak in één transactie vastgelegd; faalt een koppelrij, dan wordt de hele boeking teruggedraaid. Dubbel versturen =
  één afspraak met al haar middelen.
- **Verzetten (bestaande fout hersteld):** `Booking::reschedule` controleerde met de middelen van de dienst van nu maar liet
  het oude middel op de afspraak staan; na een wijziging aan de dienst bleef het oude middel bezet en werd het nieuwe niet
  geregistreerd (dubbele boeking mogelijk). Verzetten schrijft nu de middelen van de dienst van nu, in dezelfde transactie.
  Een dienst wijzigen laat bestaande afspraken hun middelen houden tot ze verzet worden.
- **Dienstformulier:** vinkjes "Heeft een ruimte of toestel nodig" i.p.v. één keuzelijst, met de hint dat alle aangevinkte
  middelen tegelijk vrij moeten zijn. Een gekoppeld middel dat buiten gebruik ging, blijft zichtbaar en aangevinkt
  ("(niet in gebruik)"); vroeger haalde bewaren het stil weg (bestaande fout: de dienst werd dan boekbaar zonder dat
  middel). Meer dan 5, een onbekend of een nieuw inactief middel wordt geweigerd met een melding. Een oudere oproep van
  `Catalog::save` zonder middelveld wist niets.
- **Uitleg "waarom niet vrij"** noemt per middel de juiste naam (de motor geeft het middel-id mee).
- Motor (`Engine\Availability`): `resource_ids` (lijst); de oude `resource_id` blijft aanvaard.
- Nieuwe teksten (4, waarvan 1 meervoud) in nl, fr, de, es en it.
- Tests: nieuw `c6-test.php`, `engine-test` +14, `tools/mut-c6.py`, `tools/up-c6.php` (upgrade, alleen lezen), route
  `playground/route-c6.py`; inloghulp `playground/zflogin.py` in alle routes (LL 249).

### 0.15.0-b14 (december 2026, niet gepubliceerd)

**Schema 19** (één kolom erbij: `quotes.costs`). **C5 · marge per opdracht.**
- **Kostprijs per offerteregel (intern).** In de offerte-editor krijgt wie kostprijzen mag zien (`Access::can_see_costs`:
  eigenaar of recht `costs`) een kolom "Kostprijs per eenheid (intern)" en per keuze de kostprijs en marge (live). De
  kostprijs staat in een eigen kolom (`quotes.costs`, JSON: vingerafdruk van de regel → centen), **nooit** in het ontwerp of
  in een versie: hash, klantpagina, pdf, mail en privacy-export blijven ongewijzigd, en een kostprijs wijzigen vraagt geen
  nieuwe versie. Vingerafdruk = omschrijving, eenheid, prijs en dienst: herschikken (ook door een planner die de kolom niet
  ziet) houdt de kostprijs; een andere prijs of omschrijving is een andere regel. Kostprijzen van regels die nog in een
  verstuurde versie staan, blijven bewaard; de rest wordt opgeschoond. Bewaren zonder recht geeft 403 in de domeinlaag.
- **Begroot / werkelijk / verschil** (`Domain\Margin`, kaart "Marge per opdracht" in het dossier). Begroot = de aanvaarde
  offertes (aanvaarde, ongeschonden versie; ondertekende keuze: vaste regels + gekozen pakket + gekozen extra's), omzet excl.
  btw en kostprijs. Werkelijk = de niet geannuleerde werkbonnen (factureerbare regels zoals het werkbontotaal: afgevinkt
  werk, uren, materiaal, goedgekeurd meerwerk). Taakregels uit de offerte nemen de kostprijs **live** uit de offerte (ze
  hebben geen eigen kostprijs); uren gebruiken de uurkost, materiaal zijn eigen kostprijs. Regels zonder kostprijs tellen als
  0 en het scherm zegt hoeveel het er zijn; open werkbonnen maken "werkelijk" voorlopig. Planner en medewerker zien niets
  (`Margin::for_dossier` geeft null).
- **Werkbon:** naast "Kostprijs (intern)" nu "Marge (intern)" met procent; de kostprijs telt de offertekostprijs van de
  afgevinkte taakregels mee.
- Nieuwe teksten (16) in nl, fr, de, es en it.
- Tests: nieuw `c5-test.php` (63), `tools/mut-c5.py`, `tools/up-c5.php` (upgrade, alleen lezen), route `playground/route-c5.py`.

### 0.15.0-b13 (december 2026, niet gepubliceerd)

**Schema 18** (één kolom erbij: `tasks.i18n`). Kleine open punten E17, E18 en E20; E19 bestond al (zie onder).
- **E17 · taken in de taal van de lezer.** Een automatische melding bewaart naast haar tekst (taal van de zaak: terugval,
  export) een recept: sleutel + taalneutrale argumenten (nummer, naam, datum in UTC, dag, bedrag in centen, sjabloon).
  `Tasks::title()` / `Tasks::reason()` tonen het recept in de taal van wie kijkt: scherm Vandaag, dossierkaart, werkplek en
  privacy-export. Alle 15 regels en de twee automatiseringstaken ("klaar om te versturen", "niet verstuurd") zijn omgezet;
  de teksten (msgids) zijn dezelfde als vroeger, dus geen nieuwe vertalingen. Open meldingen van vóór de upgrade krijgen het
  recept bij de volgende controle (geen nieuwe meldingen); afgesloten taken en handmatige taken houden hun tekst. Een
  vertaling met te weinig plaatshouders valt terug op de opgeslagen tekst (geen fout op PHP 7.4 of 8).
- **E18 · "Afspraak plannen" kiest de dienst.** De planlink van een aanvaarde offerte opent de boekingspagina met de dienst
  vooraf gekozen: de eerste regel van de ondertekende keuze (pakket met de vaste regels, dan de gekozen extra's) die naar
  een online boekbare dienst verwijst (`Quotes::plan_item`). Geen dienst, niet aanvaard of aangetaste versie: de klant
  kiest zelf, zoals vroeger. Een onderhoudslink gaat voor. Terug naar de diensten kan altijd.
- **E20 · stickervellen.** Naast de tien kaarten van 85 × 55 mm (ongewijzigd, zelfde bytes) twee A4-stickervellen: 8 × 99,1 ×
  67,7 mm (2 × 4) en 21 × 63,5 × 38,1 mm (3 × 7), met de marges en steek van de gangbare voorgestanste vellen. QR-code met
  stille zone en tekst minstens 3 mm binnen elk etiket. Links "Stickers (pdf)" in het dossierblok; `&f=` uit een vaste lijst.
- **E19 · afsluitknop dossier**: bestond al sinds 0.9.0 (M6: `Dossiers::close/reopen/close_blockers`, 14 controles in
  `m6-test`). Niets gewijzigd.
- Nieuwe teksten (3) in nl, fr, de, es en it: naam van de vellen en "Stickers (pdf):".
- Tests: nieuw `e17-test.php`, `e18-test.php`, `e20-test.php`, `tools/mut-e17.py`, `mut-e18.py`, `mut-e20.py`.
  `stats-test` en `cust-test` eisten "schema blijft 17" (tegen LL 2): nu `>= 17`.

### 0.15.0-b12 (december 2026, niet gepubliceerd)

Geen schemawijziging (blijft 17). **M9c talen** (besluit eigenaar 5/12: 6 talen in totaal, niet de 17 van One Pro).
- **Nieuwe vertalingen** `languages/zeplanix-flow-{fr_FR,de_DE,es_ES,it_IT}.po/.mo/.l10n.php` (1755 teksten per taal) naast
  nl_NL. Aanspreekvorm: fr *vous*, de *du*, es *tú*, it *tu* (zoals de Nederlandse *je*). Vaste woordenlijst
  (`tests/tools/i18n-glossary.json`): dossier → dossier / Vorgang / expediente / pratica; werkbon → bon d'intervention /
  Arbeitsbericht / parte de trabajo / rapporto d'intervento; offerte → devis / Angebot / presupuesto / preventivo;
  werkplek → espace de travail / Arbeitsbereich / espacio de trabajo / area di lavoro; klantomgeving → espace client /
  Kundenbereich / área de cliente / area clienti.
- **Terugval**: `Plugin::lang_locale` vond al een vertaling van dezelfde taal; nu geldt dat ook voor fr_BE/fr_CA/fr_CH → fr_FR,
  de_AT/de_CH/de_DE_formal → de_DE, es_MX/es_AR/… → es_ES, it_CH → it_IT (ook na een taalwissel via `change_locale`).
- **Mollie**: `Payments::locale()` kent it_IT en valt per taal terug (es_MX → es_ES, fr_CA → fr_FR, onbekend → en_US).
- **Import**: taal Spaans/Italiaans (es_ES, it_IT), land Italië, Spaanse en Italiaanse kolomkoppen.
- **Engels nagelezen** (brontaal): 10 teksten bijgewerkt naar de nagelezen Nederlandse betekenis (klantomgeving zonder
  persoonsgegevens, servicekaart, onderhoudsreeks starten, uitnodiging onderhoud standaard uit, "the customer was there",
  servicekaart zonder "documents"); "e-mail" → "email" in 17 teksten. `_x( 'Cancel', 'discard a proposal' )` op het
  voorstel bij afwezigheid (los van "Cancel" van een afspraak).
- **Nederlands**: "het/dit onderhoudsreeks" → "de/deze onderhoudsreeks" (7 teksten); "klantpagina" → "klantomgeving"
  (2 teksten, zoals elders).
- **Gereedschap**: `tests/tools/i18n.py` meertalig (meervoudsregel en aanspreekvorm per taal); nieuw `tests/tools/i18n-lint.py`
  (plaatshouders, HTML, meervouden, regeleinden, woordenlijst, aanspreekvorm, ontbrekend/overbodig) en
  `tests/i18n-test.php` (bestanden, .mo = .l10n.php, dekking, sprintf per vertaling, terugval, schermen, Mollie, import).
- `tests/ws3-test.php`: "een taal zonder vertaling blijft" nu met pl_PL (fr_BE heeft sinds M9c een terugval).

### 0.15.0-b11 (december 2026, niet gepubliceerd)

Geen schemawijziging (blijft 17). **Samenvoeging van twee parallelle b10-lijnen** (besluit eigenaar, 5 december 2026,
13:45 UTC): lijn B (deze container, op de b9 van de eigenaar `f714cd57…`) is de basis; uit lijn A (de geplande sessie,
`zeplanix-flow-0.15.0-b10.zip` sha256 `233eec42…`, op een andere b9 `13b0c1e5…`) komt:
- **Echte 403 bij geweigerde toegang tot Klanten**: `Customers::guard()` op `load-{hook}` controleert het bereik en de
  klant vóór de beheerkop (in b10-B gaf `wp_die` na de kop status 200 met de weigertekst). De controle in `page()` blijft
  als tweede slot.
- `tests/wporg-test.php` (readme, koppen, ABSPATH-slot, CLI-slot op tests, phpcs-redenen, sqlcheck, release-zip) en
  `tests/tools/mut-wporg.py`; aangepast aan `mkrelease.sh`.
- CLI-slot in `tests/router.php` (alleen `php -S`, LL 144).
- **Plugincode = lijn A** (op het versienummer na): de 18 bestanden waarin A en B alleen in `phpcs:`-commentaar verschilden,
  nu met een reden (` -- `) achter elke uitzondering (vereist door `wporg-test`); `Admin/Workorders.php` zonder de extra
  `?>…<?php`-regel van b9-B (werkbon-HTML weer gelijk aan b8); `admin.css` met de twee regels uit A's schermcontrole
  (waarde-labels met hoofdletter, datum niet afbreken).
Verder: `mkrelease.sh` bouwt herhaalbaar (`LC_ALL=C sort`, `TZ=UTC`, geen mapregels); `cust-test` +6 controles
(load-haak, nieuwe medewerker zonder werk); `mut-cust` +3 mutaties (load-haak); route cust eist een echte 403;
`runall.sh`/`runall84.sh` met `wporg` en `cust`. Niet overgenomen (dubbel met lijn B): `release-zip.sh`,
`wporg-check.sh`, `tokcmp.php`.

### 0.15.0-b10 (december 2026, niet gepubliceerd)

Geen schemawijziging (blijft 17), geen nieuwe tabel. Upgrade zonder handwerk; geen mails of meldingen.

#### Klanten in het gratis beheer (#6a, besluit eigenaar VRAGEN.md 10)
- Nieuw submenu **Klanten** direct onder Dossiers, ook zonder Pro. Zoeken op naam, bedrijf, e-mail, telefoon (zoals je
  het typt), straat, postcode of gemeente; filter op label en gemeente; 50 per pagina met Vorige/Volgende.
  Geïmporteerde klanten zonder dossier staan er ook in; gewiste klanten niet.
- **Klantenkaart**: contactgegevens, vaste notitie, dossiers (met link naar het dossier), tijdlijn, notitie toevoegen
  (eventueel bij een dossier), labels wijzigen (planner en eigenaar), waarde per klant (alleen de eigenaar).
- Rechten (R1) in `Domain\Crm`, dezelfde regels als in de werkplek: een medewerker ziet alleen de klanten en het werk
  van zijn eigen afspraken en werkbonnen, zonder bedragen, aantallen dossiers of gemeentefilter, en wijzigt geen labels.
- Handler `zeplanix_flow_customer` (admin-post, nonce per klant, formuliersleutel: dubbel versturen = één notitie).
- `Crm::search()` kreeg een optionele `$offset` (bladeren).
- Dossier in het beheer: link **Klantenkaart openen**. Importresultaat: "Je vindt de nieuwe klanten onder Klanten" met
  een link (ook in de gratis versie).
- 13 nieuwe teksten (nl).
- `readme.txt`: klantenlijst bij de functies; **WhatsApp-link** van de klantenkaart in de werkplek vermeld bij de externe
  diensten (stond er in 0.15.0-b9 niet bij).
- Overgenomen uit de werkkopie `zeplanix-flow-0.15.0-b10-WIP.zip` (10:16 UTC, gebouwd op een andere 0.15.0-b9) en
  nagekeken op deze 0.15.0-b9.

#### Tests
- Nieuw `tests/cust-test.php` (suite), `tests/tools/mut-cust.py` (mutaties) en route `route-cust.py`.

### 0.15.0-b9 (december 2026, niet gepubliceerd)

Geen schemawijziging (blijft 17), geen gedragswijziging: de PHP-code is token voor token gelijk aan 0.15.0-b8, op
commentaar en witruimte na (één extra regel witruimte in de HTML van de werkbon in het beheer). Upgrade zonder handwerk.

#### WordPress.org-controle (M9b)
- **Plugin Check 2.1.0**: 0 fouten en 0 waarschuwingen op de release-zip (alle 29 statische controles; was 1377 fouten
  en 1285 waarschuwingen op 0.15.0-b8). Elke uitzondering staat als `phpcs:ignore`/`phpcs:disable` met een reden in de
  code: tabelnamen uit `Db::t()` (per bestand), uitvoer die met `esc_*` opgebouwd is (vaste SVG-iconen), alleen lezen
  van `$_GET` om te tonen (geen nonce nodig), eigen bestanden in de beveiligde uploadmap.
- Nieuw **`readme.txt`** in het WordPress.org-formaat (Engels): beschrijving, Pro-onderdelen, installatie, veelgestelde
  vragen, **externe diensten** (Mollie, pushdiensten, externe agenda, kaartlinks; telkens wat er verstuurd wordt en
  wanneer, met voorwaarden en privacybeleid) en de licentie van Noto Sans (SIL OFL 1.1).
- `translators:`-commentaar bij elke tekst met plaatshouders.
- **Release-zip zonder `tests/`** (`tests/tools/mkrelease.sh`): de setup-bestanden van de routes maken gebruikers met
  bekende wachtwoorden en horen niet op een site. Het script weigert de zip bij een testbestand, een verkeerde
  bestandssoort, een verschillende versie (kop, constante, Stable tag), een PHP-bestand dat rechtstreeks oproepbaar is
  of een syntaxfout. De ontwikkelzip met `tests/` blijft voor de overdracht.

#### Tests
- `tests/tools/sqlcheck.php` + `sqlcheck-safe.php`: elke SQL-oproep in `includes/` en `uninstall.php` gelezen met de
  tokenizer; 92 dynamische stukken nagekeken en met reden vastgelegd; iets nieuws → FOUT. Mutatietests:
  `tests/tools/mut-sql.sh` (11).
- `tests/tools/plugincheck-run.php` (Plugin Check zonder WP-CLI) en `plugincheck-phpcs.sh` (de phpcs-controles apart).
- `tests/tools/mut-release.sh`: 13 mutaties op `mkrelease.sh`.
- `push-test.php` zoekt `push-crypto.py` naast de test, niet in de geïnstalleerde plugin (de suite draait nu ook tegen
  een installatie uit de release-zip).

### 0.15.0-b8 (december 2026, niet gepubliceerd)

Geen schemawijziging (blijft 17). Upgrade zonder handwerk; geen mails of meldingen; niets wordt bewaard.

#### Statistieken (M9a)
- Nieuw scherm **Zeplanix Flow › Statistieken**, alleen voor de eigenaar (recht `zeplanix_flow_manage`; planner en
  medewerker zien het niet, ook niet via de domeinlaag). Per maand, kwartaal of jaar, met Vorige/Nu/Volgende en de
  vorige periode ter vergelijking.
- **Aanvragen**: nieuwe aanvragen via het formulier, waarvan met offerte en waarvan met akkoord.
- **Offertes**: voor het eerst verstuurd, akkoord (aantal en bedrag zonder btw van de gekozen optie en extra's),
  geweigerd, verlopen zonder antwoord, slaagkans (akkoord / akkoord + geweigerd + verlopen). Per offerte telt de laatste
  beslissing in de periode.
- **Omzet uit werkbonnen**: afgeronde werkbonnen in de periode, uit de vastgelegde versie (zonder en met btw, gemiddeld per
  werkbon, gewerkte uren). Een heropende werkbon telt pas weer mee als hij opnieuw afgerond is; geannuleerde nooit.
- **Invulgraad**: geboekte tijd binnen de werkuren / werkuren (weekrooster min afwezigheden en sluitingsdagen), per
  medewerker en samen; aantal afspraken en no-shows. Wachten op betaling, geannuleerd en vervallen tellen niet.
- **Onderhoud**: uitgevoerde onderhoudsbeurten, vervalt in de periode, vandaag te laat, actieve onderhoudsreeksen.
- **Laatste 12 maanden**: aanvragen, offertes akkoord, afgeronde werkbonnen en omzet per maand.
- Periodes in de tijdzone van de site (ook rond de zomertijd); bedragen in centen gerekend. Geen nieuwe tabel: alles uit
  de bestaande gegevens, alleen lezen.

#### Tests
- Nieuw `stats-test.php` (78 controles; kiest een jaar zonder gegevens, dus herhaalbaar op dezelfde database) en
  `tests/tools/mut-stats.py` (24 mutaties). `upgrade-m8-my.sh` draait na de upgrade `up-stats.php` (statistieken op de
  bestaande gegevens, nagekeken met eigen SQL) en de nieuwe test.

### 0.15.0-b7 (december 2026, niet gepubliceerd)

Geen schemawijziging (blijft 17). Upgrade zonder handwerk; geen mails of meldingen.

#### Pdf's in alle Europese talen van Zeplanix (D8)
- Offertes, werkbonnen en servicekaarten tonen nu ook Poolse, Tsjechische, Roemeense, Turkse, Kroatische, Griekse en
  Russische (en Oekraïense) letters correct. Vroeger werden die een "?" (Helvetica kent alleen West-Europese tekens).
- Daarvoor zit het lettertype **Noto Sans** (Google, SIL Open Font License 1.1, licentie in `assets/fonts/OFL.txt`) in de
  plugin, als deelverzameling (Latijn, Grieks, Cyrillisch; 2 × 92 kB). In elke pdf komen alleen de letters die dat
  document gebruikt (meestal 15–25 kB extra). Kopiëren en zoeken in de pdf werkt (ToUnicode).
- **Bestaande documenten blijven byte voor byte gelijk** zolang hun tekst in de West-Europese tekenset past (Nederlands,
  Frans, Duits, Engels, Spaans, Italiaans, Portugees, Zweeds, €, aanhalingstekens …): Flow gebruikt het nieuwe lettertype
  alleen als een document een teken bevat dat Helvetica niet kent en Noto Sans wel. Vastgelegde werkbon-pdf's worden nog
  altijd uit het bewaarde bestand geleverd.
- Tekst met losse accenten (bv. geplakt uit macOS: "e" + accent) wordt eerst samengevoegd ("é") als PHP de extensie intl
  heeft.
- Arabisch, Chinees en Japans staan nog niet in het lettertype: die tekens blijven "?" (zie de open vragen).
- Ontwikkelaars: filter `zeplanix_flow/pdf_fonts` (`array( 'regular' => pad, 'bold' => pad )`, TrueType met glyf-tabel)
  om een ander lettertype te gebruiken. Een onleesbaar of ongeschikt bestand → terug naar Helvetica, zonder fout.

#### Tests
- Nieuw `pdf-test.php` (lettertype, dekking per taal, byte voor byte gelijk aan 0.15.0-b6 via een testkopie van het oude
  `Core\Pdf` in een eigen proces, pdftotext/pdffonts/qpdf, subset en breedtes nagekeken met fontTools) en
  `tests/tools/mut-pdf.py` (17 mutaties). `runall84.sh` draait nu ook push, capp, imp en pdf.

### 0.15.0-b6 (december 2026, niet gepubliceerd)

Schema 16 → 17 (twee nieuwe tabellen voor de import). Upgrade zonder handwerk; bestaande gegevens blijven ongewijzigd; geen
meldingen of mails.

#### Aan de slag en klanten importeren (C4)
- **Aan de slag** (nieuw menu-item, alleen de eigenaar): wat staat er al klaar (bedrijfsnaam, diensten, team, klanten,
  IBAN, knoppen op de klantpagina, werkplek bij Pro), met een link naar elk onderdeel. Afgeleid uit je gegevens.
- **Klanten importeren** uit een CSV- of Excel-bestand (.xlsx), bijvoorbeeld een export uit je oude programma: Flow raadt
  de kolommen uit hun naam (Nederlands, Frans, Engels), je past aan wat niet klopt en ziet per rij wat er gaat gebeuren
  vóór er iets bewaard wordt. Csv uit Excel op Windows (Windows-1252, ;) en UTF-16 worden goed gelezen; oude .xls niet
  (uitleg om als .xlsx of CSV te bewaren). Voorbeeldbestand om te downloaden.
- **Niets overschreven:** een klant die al in Flow staat (zelfde e-mail of telefoon, ook in een andere schrijfwijze) blijft
  zoals hij is; zelfde naam en postcode = "mogelijk dubbel" en wordt alleen toegevoegd als je dat aanvinkt; twee keer in
  het bestand = alleen de eerste rij; geen naam of bedrijf = overgeslagen. Niets gaat stil verloren: een ongeldig
  e-mailadres of een tweede telefoon komt in de notitie van de klant.
- Excel liet de 0 vooraan een gsm-nummer weg (478123456): Flow zet ze terug (België en Nederland).
- Label voor alle nieuwe klanten (standaard "Import <datum>") en labels per rij; een bestaand label in een andere
  schrijfwijze wordt hergebruikt.
- **Eén keer per bestand**, dubbel tikken = één import, een import die door een time-out stopt gaat verder waar hij
  stopte. **Ongedaan maken** verwijdert de nieuwe klanten, behalve wie intussen een dossier, onderhoud, servicekaart of
  notitie kreeg of gewijzigd werd.
- Privacy: de inhoud van het bestand staat alleen tijdens het koppelen en het voorbeeld in de database (hoogstens 24 uur)
  en wordt gewist zodra de import klaar of geannuleerd is. Geen mails naar klanten.

#### Tests
- Nieuw `imp-test.php`; nieuwe route `route-imp.py` (Playground, nl_BE).

### 0.15.0-b5 (december 2026, niet gepubliceerd)

Geen schemawijziging (blijft 16). Upgrade zonder handwerk; nieuwe instellingen zijn leeg en tonen dan niets.

#### Klantapp light (klantomgeving als app, geen App Store)
- **Op het beginscherm:** de klantpagina (link uit de mails) heeft een eigen manifest en icoon en opent als app
  (iPhone: Delen › Zet op beginscherm; Android: Installeren). De link zelf is de sleutel: geen account, geen cookie,
  **geen service worker en niets in een cache** op het toestel van de klant. Werkt zonder JavaScript.
- **Wat staat er open** bovenaan: te betalen betaalverzoeken, een nieuw moment kiezen, een offerte of meerwerk dat op
  akkoord wacht, de betaling van een afspraak en onderhoud dat eraan komt, telkens met één knop. Niets open: "Niets te
  doen voor jou op dit moment."
- **Betalen met QR:** de knop Betalen opent de bestaande betaalpagina met de EPC-QR (E14) en online betalen.
- **Contact met één tik:** knoppen Bellen en Mailen met het nummer en adres uit Instellingen › Klantomgeving.
- **Veelgestelde vragen:** de eigenaar schrijft ze in Instellingen › Klantomgeving (vraag, antwoord, lege regel); de klant
  klapt ze open (ook zonder JavaScript).
- Eigen logo of site-icoon bovenaan, anders de beginletters van het bedrijf; nog steeds geen naam, e-mail of telefoon van
  de klant op de pagina.

#### Tests
- Nieuw `capp-test.php`; `ws2-test` faalde tussen 00:00 en 00:30 (sitetijd); `push-test` telt alleen de eigen gebruikers
  (tweede run op dezelfde database); `one-test` aanvaardt One Pro 2.7.1 of later; elke test stopt buiten de CLI.

### 0.15.0-b4 (december 2026, niet gepubliceerd)

Schema 15 → 16. Upgrade zonder handwerk; bestaande gegevens blijven ongewijzigd; een upgrade maakt geen meldingen.

#### Pushmeldingen in de werkplek (Pro, B4)
- **Meldingen per toestel:** in Meer zet je meldingen aan of uit op dit toestel, zie je je toestellen (verwijderen) en stuur
  je een testmelding. Uitloggen zet de meldingen van dat toestel uit.
- **Wie krijgt wat (R1):** een medewerker bij een nieuwe of verplaatste afspraak voor hem (ook "overgenomen door een
  collega"); planner en eigenaar bij een nieuwe boeking, een nieuwe aanvraag en een volledig betaald betaalverzoek. Wie
  zelf iets doet, krijgt daarover geen melding.
- **Privacy:** op het vergrendelscherm alleen dag, uur, dienst en gemeente; nooit een klantnaam, telefoonnummer, e-mail of
  straat. Een tik opent de werkplek op de juiste plaats.
- **Service worker alleen voor `push` en `notificationclick`** (besluit eigenaar 4/12): geen fetch-handler, geen cache.
- **iPhone:** meldingen alleen als de werkplek op het beginscherm staat (iOS 16.4+); de werkplek zegt dat zelf.
- **Techniek:** Web Push (VAPID ES256, aes128gcm) met openssl, zonder composer, PHP 7.4–8.4. Alleen bekende pushdiensten
  (Google, Mozilla, Apple, Microsoft). Wachtrij met één melding per voorval en ontvanger; verzenden aan het einde van het
  verzoek en door de planner; 404/410 ruimt het toestel op; drie pogingen; na 12 uur niet meer verstuurd; na 14 dagen
  opgeruimd. Een fout bij een melding laat een boeking, aanvraag of betaling nooit falen.
- **Privacy-hulpmiddelen van WordPress:** toestellen van een medewerker in de export; wissen haalt ze weg; een gewiste
  gebruiker verliest zijn toestellen.

## 0.14.0 (december 2026)

Schema 13 → 15. Upgrade zonder handwerk; bestaande gegevens blijven ongewijzigd. Nieuwe automatiseringen staan uit.

### Werkplek op de gsm (Pro)
- **Werkplek op je eigen website** (B1): eigen adres zonder wp-admin, inloggen met blokkering per gebruiker op een gedeeld
  adres, inlogknop in het menu of via `[zeplanix_flow_werkplek_knop]`. Je kunt de werkplek op het beginscherm zetten.
  Geen service worker en geen klantgegevens in een cache. Naast Zeplanix One Pro laat Flow de eigen knop en de blokkering
  aan One.
- **Vandaag:** taken (te laat en vandaag), de lopende klok, de volgende afspraak met reistijd. Afhandelen en uitstellen met
  één tik.
- **Agenda en werkbon ter plaatse** (B2):
  - werkbon: klok, uren, materiaal, extra werk met akkoord van de klant, foto's (ook in de pdf), handtekening met de
    vinger;
  - daarna het scherm "Na het afronden".
- **Klanten, mini-CRM** (B3a):
  - zoeken op naam, telefoon, e-mail of straat; filteren op label en gemeente;
  - klantenkaart met bellen, WhatsApp, e-mail en route, notities, opvolgen (taak), labels, dossiers met klantlink en
    QR-kaart, en een tijdlijn;
  - waarde per klant (alleen eigenaar).
- **Aanvragen en betalingen** (B3b, planner en eigenaar):
  - nieuwe aanvragen met bericht en foto's, "nog niet opgevolgd" of "opgevolgd", met een rood bolletje en een melding op
    Vandaag;
  - alle betaalverzoeken, te late bovenaan: herinneren, annuleren, overschrijving registreren (eigenaar);
  - betaalverzoek maken vanaf de klantenkaart.
- **Onderhoud koppelen op de gsm** (E15): bij "Onderhoud nodig" op Vandaag een met de hand geplande afspraak koppelen.
- **Rechten (R1):** een medewerker ziet alleen zijn eigen klanten en werk, zonder bedragen, aanvragen of betaalverzoeken.

### Klant
- **EPC-QR op de betaalpagina** (E14): overschrijven met één scan in de bankapp, met de gestructureerde mededeling en het
  restbedrag.
- **Herinnering vóór een offerte vervalt** (E16): nieuwe automatisering, standaard uit en eerst goedkeuren. Eén keer per
  versie en vervaldatum, nooit binnen twee dagen na een andere mail over dezelfde offerte.

### Beheer
- **Afspraak aan een onderhoudsreeks koppelen of loskoppelen** in het dossier (E15). Daarna geen melding en geen planlink
  meer.
- **Termijn per offerte** "Klant herinneren na (dagen)" (E16).
- Betaalverzoeken en de klantomgeving werken ook vanuit de werkplek, via dezelfde handlers (`back=werkplek`).

### Herstellingen
- Een Belgische site (nl_BE, ook nl_NL_formal) toonde Flow in het Engels. Nu in het Nederlands, ook na een taalwissel.
- **Beheer: dubbel versturen.** Een dubbelklik op een knop in het beheer verstuurt het formulier nog maar één keer
  (`assets/admin.js` op alle Flow-schermen). De server was al idempotent; nu ziet de gebruiker ook geen afgebroken
  laadbeurt meer. Bevestigingsvragen, zoekformulieren en csv-downloads werken zoals voorheen.
- **Betaalverzoek betaald of geannuleerd:** geen knop "Overschrijving registreren…" meer. In de plaats een onopvallende
  link "Toch nog een overschrijving ontvangen?" met uitleg en zonder voorgevuld bedrag: zo kan geld dat toch nog
  binnenkwam zichtbaar worden (Flow maakt dan een taak om terug te betalen of te verrekenen).

### Geverifieerd
- WordPress 6.5.5 en 7.1.5 (nl_BE), SQLite en MariaDB: 1367/1367 tests.
- Alle gsm-routes op PHP 8.3 en 7.4 met WordPress 7.1.5 nl_BE (bedragen als `€ 1.250,00`).
- Naast Zeplanix One 2.2.27 + One Pro 2.7.1: samenwerkingstest 20/20.
- Upgrades met gegevens op MariaDB vanaf 0.12.0 en 0.13.2: oude gegevens ongewijzigd, nieuwe automatisering uit, 0 runs.
- PHP 8.4 (php-wasm): `php -l` op alle bestanden, suite 1362/1367; de 5 andere controles vragen een apart proces of de
  exitcode van `exec()`, wat php-wasm niet ondersteunt (op PHP 8.3 groen).

### Bekend
- EPC-QR: nog met een echte Belgische bankapp te scannen.
- Fouten in One Pro om te melden: blokkering per IP-adres met dezelfde grens als per gebruiker; verbinding met Gravatar
  ondanks `WP_HTTP_BLOCK_EXTERNAL`.
