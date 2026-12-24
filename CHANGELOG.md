# PeopleDisplay Changelog

> Automatisch gegenereerd — niet handmatig bewerken.

## v2.24.8 — 2026-12-23

- Nieuw: demostand voor demo.peopledisplay.nl. Wordt alleen aangezet met een regel in admin/db_config.php van die server; op elke andere installatie (en in elke back-up of update) verandert er niets
- Nieuw: demo_start.php, een keuzepagina met vier kaarten (Medewerker, Infoscherm, Redacteur, Beheerder). Eén tik en je bent ingelogd als het bijbehorende demo-account, ook handig op een telefoon. Je kunt er rechtstreeks naartoe linken vanaf de website (demo_start.php?rol=beheerder)
- Nieuw: in de demo staan e-mail versturen, bestanden uploaden, wachtwoorden en gebruikers wijzigen, tweestapsverificatie, licentie, back-up, kiosk-tokens, cron-sleutel en externe bronnen (nieuws, agenda, weer) uit. De knoppen blijven zichtbaar; je krijgt de melding "Niet beschikbaar in de demo"
- Nieuw: in de demo staat onderin een klein balkje met een link om een andere rol te kiezen, en zijn IP-adressen in het auditlog afgeschermd. Wie er online is, is in de demo niet te zien

## v2.24.7 — 2026-12-15

- Opgelost: de koppelcode op het scherm (scherm.php) liep bij 1920×1080 over twee regels. De code blijft nu op één regel en past zich aan de schermgrootte aan
- Opgelost: bij Beheer → Media kon een SuperAdmin de opslaglimiet niet opslaan, omdat het veld "Standaard per locatie" alleen stappen van 10 MB toestond terwijl de standaard 1024 MB is; de browser blokkeerde dan het opslaan. Elke hele waarde vanaf 10 MB mag nu
- Opgelost: op de pagina Einddatum voor sub-statussen bleven de tellers Actief en Verlopen leeg zolang er geen medewerkers met een einddatum waren; ze tonen nu 0
- Opgelost: bij het weer op Beheer → Infoscherm stond een losse "?>" voor de temperatuur

## v2.24.6 — 2026-12-14

- Opgelost: Wachtwoord vergeten werkte niet in Chrome en Edge: het formulier meldde altijd dat de pagina verlopen was, omdat die browsers bij een pagina zonder referrer als herkomst "null" meesturen en de herkomstcontrole dat afkeurde. De controle behandelt "null" nu als niet meegestuurd; het CSRF-token blijft de bescherming. Dit geldt voor het aanvragen van de link (forgot_password.php) en voor het kiezen van het nieuwe wachtwoord (password_reset.php)
- Opgelost: in het bewerkvenster van een gebruiker ontbrak de knop "2FA resetten (telefoon kwijt)", ook als de gebruiker 2FA aan had, omdat de pagina de 2FA-status niet meekreeg. De knop staat er weer, en bij een kiosk-account verschijnt weer de kioskmelding bij de 2FA-keuze

## v2.24.5 — 2026-12-13

- Opgelost: de overzichtspagina (en een paar andere pagina's) laadden hun script en stijlblad zonder versienummer, waardoor de browser na een update nog de oude kopie kon gebruiken en het blok Bezoekers binnen uit 2.24.3 niet verscheen. overzicht.js, overzicht-style.css, style.css (overzicht), index-refresh.js, wifi-auto-checkin.js, employee-onboarding.js en badge_render.js krijgen nu het versienummer mee, zoals app.js al deed; een update wordt daardoor direct opgehaald

## v2.24.4 — 2026-12-13

- Opgelost: een apparaat dat PeopleDisplay al eens had geopend bleef het script van de overzichtspagina (overzicht.js) uit de cache van de browser gebruiken, ook na een update. Daardoor verscheen het blok Bezoekers binnen uit 2.24.3 daar niet. De service worker haalt scripts en stijlbladen nu eerst via het netwerk op (alleen zonder verbinding komt de laatste kopie uit de cache) en ruimt de oude cache op. Na deze update werkt dat na één keer herladen vanzelf; handmatig de browser leegmaken is niet nodig

## v2.24.3 — 2026-12-13

- Nieuw: de overzichtspagina (Overzicht Aanwezigen) toont nu ook de bezoekers die binnen zijn, in een groen blok Bezoekers binnen met naam, bedrijf, locatie en tijdstip van inchecken, plus een teller met 👥 in de kop. Voorheen stonden bezoekers wel op het aanmeldscherm maar niet in het overzicht, dat dan 'Niemand aanwezig' meldde
- Verbeterd: zoeken (op naam of bedrijf) en het filter Locatie gelden ook voor bezoekers; de filters Status, BHV en Afdeling gelden alleen voor medewerkers, dus bezoekers verdwijnen dan uit de lijst. Namen en bedrijven van bezoekers worden veilig getoond
- Verbeterd: de handleiding (Overzicht) en de schermafbeelding zijn bijgewerkt

## v2.24.2 — 2026-12-13

- Opgelost (beveiliging): een Admin zonder het recht Kiosk tokens kon via de pagina-API een kiosk token maken voor elk account, ook een SuperAdmin, en daarmee zonder wachtwoord en 2FA als dat account inloggen. De API controleert nu het recht Kiosk tokens en de licentiefunctie, en je kunt alleen tokens zien, maken, wijzigen of verwijderen van accounts met dezelfde rol als jij of lager. Elke wijziging komt in de audit log (zonder de token zelf). Bestaande tokens blijven werken: controleer de lijst
- Opgelost: foutmeldingen van de kiosk-token-API (met paden en databasetekst) werden aan de bezoeker getoond; nu niet meer. Een beheerder zonder het juiste recht krijgt bij een API-aanroep nu een nette foutmelding in plaats van een omleiding
- Opgelost: de knop Licentie Deactiveren op de licentiepagina was nog een gewone link en werkte niet meer sinds 2.23.1. Het is nu een knop met een bevestigingsvraag
- Verbeterd: de back-up controleert dat het verzoek van de eigen website komt, schrijft elke back-up in de audit log, schrijft de database rij voor rij weg (grote databases lopen niet meer vast op het geheugen), geeft het tijdelijke ZIP-bestand een onvoorspelbare naam en ruimt het altijd op, ook als de download wordt afgebroken. De herstelinstructies in de back-up noemen nu de juiste bestanden en restore.php
- Verbeterd: de einddatum van een extra status (Pauze, Thuiswerken, Vakantie) wordt gecontroleerd: een lege, ongeldige, verlopen of meer dan twee jaar verre datum wordt geweigerd. Het automatisch terugzetten van een verlopen status en het wijzigen van de Sub-Status Datum Settings komen in de audit log, en de knopnamen daar worden veilig getoond
- Verbeterd: op de pagina Onthoud-mij sessies (SuperAdmin) controleren de verwijderknoppen de herkomst van het verzoek en komt elke verwijdering in de audit log
- Verwijderd: admin/update_install.php, een niet gelinkte zelfinstaller die een ZIP van een adres uit version.json downloadde en bestanden overschreef. Updates installeer je met FTP, zoals in de handleiding. Het bestand wordt bij de eerste aanroep na de update vanzelf opgeruimd
- Verbeterd: de handleiding (kiosk tokens, back-up, extra statussen, licentie en updates) is bijgewerkt

## v2.24.1 — 2026-12-12

- Opgelost: de knop Import op de pagina Medewerkers beheren deed niets, omdat het importvenster zelf in de pagina ontbrak. Het venster is terug
- Verbeterd: de CSV-export van medewerkers bevat nu ook e-mailadres en telefoonnummer, gebruikt een puntkomma als scheidingsteken (zodat Nederlandse Excel de kolommen goed toont) en alle actieve medewerkers
- Verbeterd (veiliger): de CSV-import koppelt een rij aan een medewerker via employee_id (anders via naam, alleen als die maar één keer voorkomt) en past alleen de kolommen aan die in het bestand staan. Een lege cel laat de bestaande waarde staan, en status en actief worden nooit gewijzigd. Voorheen werden functie, afdeling, locatie, foto, notities en BHV leeggemaakt als de kolom ontbrak. Bestanden met puntkomma, komma of tab en met de Windows-tekenset van Excel worden herkend
- Nieuw: de CSV-import laat eerst zien wat er zou veranderen (Controleren) en slaat pas op na bevestiging, in één keer of helemaal niet. De import houdt zich nu ook aan de licentielimiet voor medewerkers, controleert e-mailadressen en controleert ook of het verzoek van de eigen website komt
- Nieuw: op de pagina Gebruikers vervangt E-maildomein vervangen het domein van de e-mailadressen van alle gebruikersaccounts in één keer, met een controle vooraf, zonder accounts met een hogere rol dan jij, en met regels in de audit log
- Verbeterd: de medewerkerslijst is compacter (kleinere rijen, functie achter de naam, knoppen Bewerken en Verwijderen naast elkaar), zodat er meer medewerkers in beeld passen
- Opgelost: de login-pagina schreef elke keer een paar meldingen in het logboek bij het laden van de e-mailinstellingen voor Wachtwoord vergeten
- Verbeterd: de handleiding (CSV en e-maildomein) legt de nieuwe werkwijze uit, met een voorbeeld om alle e-mailadressen aan te passen

## v2.24.0 — 2026-12-12

- Nieuw: Wachtwoord vergeten? op het inlogscherm. Je vult je gebruikersnaam of e-mailadres in en krijgt een e-mail met een link om zelf een nieuw wachtwoord te kiezen. De link werkt één keer en één uur lang. Na het wijzigen ben je op alle apparaten uitgelogd en krijg je een bevestigingsmail; staat tweestapsverificatie aan, dan wordt daar nog steeds om gevraagd. Het antwoord is altijd hetzelfde, ook als de gebruiker niet bestaat, en het aantal aanvragen per gebruiker en per adres is beperkt
- Nieuw: de aanvraag en de wijziging staan in de audit log
- Let op: de gebruiker heeft een e-mailadres nodig in zijn profiel, de e-mail van PeopleDisplay moet werken (geen testmodus) en de link werkt alleen op een domeinnaam waarmee een Admin of SuperAdmin eerder is ingelogd. Na een verhuizing naar een nieuw domein moet een beheerder dus eerst één keer inloggen, anders is de knop er niet
- Verbeterd: de handleiding legt uit hoe wachtwoord vergeten werkt

## v2.23.2 — 2026-12-12

- Opgelost (beveiliging): de rollen Medewerker Beheerder en Gebruiker Beheerder hebben geen tabblad Rechten, en geen ingestelde rechten werd behandeld als alles toegestaan. Zij konden daardoor via de URL alle beheerpagina's openen (Gebruikers, Locaties, Audit log, Kiosk tokens, Systeemconfiguratie en meer) en zichzelf of een ander tot Admin maken. Nu mag een Medewerker Beheerder alleen medewerkers beheren, badges maken en bulk acties gebruiken, en een Gebruiker Beheerder daarnaast ook gebruikers. Online gebruikers is alleen voor Admin en SuperAdmin
- Opgelost (beveiliging): in Gebruikersbeheer kun je geen gebruiker meer aanmaken, wijzigen, verwijderen of de 2FA van resetten met een hogere rol dan je eigen, en geen hogere rol toekennen (een Admin kan geen SuperAdmin aanmaken, een Gebruiker Beheerder geen Admin). Dat geldt ook voor de acties 2FA verplicht stellen en Wachtwoord wijzigen verplichten voor meerdere rollen
- Verbeterd: de handleiding (rollen) legt uit wat elke rol mag en dat de twee beheerrollen geen tabblad Rechten hebben

## v2.23.1 — 2026-12-12

- Opgelost (beveiliging, belangrijk): er bestonden twee verschillende versies van de functie requireAdmin(). De oude versie in includes/auth.php gaf alleen false terug en werd het eerst geladen, waardoor de pagina's Medewerkers beheren, Naam weergave en Groepen migreren en de API voor Bulk acties zonder in te loggen te openen en te gebruiken waren (bijvoorbeeld alle medewerkers op UIT zetten). Er is nu één versie, die het verzoek stopt: een pagina stuurt door naar het inlogscherm of de voorpagina, een API antwoordt met een JSON-fout
- Opgelost (beveiliging): de API voor Bulk acties controleert nu ook het recht Bulk acties en dat het verzoek van de eigen website komt; het recht op de pagina zelf was al zo
- Opgelost (beveiliging): een groep verwijderen en de licentie deactiveren gingen via een gewone link (GET) die van buitenaf aan te roepen was; de licentie kon zelfs door elke ingelogde gebruiker worden gedeactiveerd. Nu alleen een POST vanaf de eigen website, de groep verwijdering komt in de audit log, en de licentieknop is er alleen voor Admin en SuperAdmin en vraagt om bevestiging. De kiosk token API en de sub-status tot-datum accepteren wijzigingen ook alleen nog via POST vanaf de eigen website
- Opgelost (beveiliging): elke beheerpagina registreerde zelf nog een IP-adres uit een header die de bezoeker kan instellen en maakte een door een beheerder uitgelogde sessie weer actief; dat gebruikt nu dezelfde regels als de rest (alleen het adres dat de server ziet, een uitgelogde sessie blijft uitgelogd)
- Opgeruimd (beveiliging): 21 bestanden die nergens meer worden aangeroepen zijn uit het product gehaald en worden bij het eerste bezoek na de update van de server verwijderd: oude API's voor medewerkers, gebruikers en wachtwoorden zonder audit log, een openbare diagnosepagina, het oude configuratiebeheer met back-upscripts en de oude pagina's voor medewerker bewerken en verwijderen
- Verbeterd: bij een databasefout of andere onverwachte fout krijgt de bezoeker nog maar een algemene melding; de details staan in het serverlog. Gebruikersbeheer stuurt geen debuggegevens meer mee, en als de controle op beheerrechten zelf mislukt, krijg je nu geen toegang in plaats van wel

## v2.23.0 — 2026-12-12

- Opgelost (beveiliging): bij Online gebruikers kon iemand die kan inloggen eigen tekst als IP-adres laten tonen, omdat het adres uit headers kwam die de bezoeker zelf instelt en niet werd veiliggesteld. Het IP-adres is nu altijd het adres zoals de server het ziet, alles op de pagina wordt veilig getoond en de knop Uitloggen gebruikt geen tekst uit de database meer
- Opgelost: uitloggen forceren werkte maar half. De controle-ping maakte een uitgelogde sessie na een minuut weer actief, en elke beheerrol mocht iedereen uitloggen. Nu blijft een uitgelogde sessie uitgelogd, het vraagt het recht Gebruikers beheren, een POST vanaf de eigen website en een rol die niet boven die van jezelf staat. De sessiebestanden worden ook op het adres van de eigen sessiemap gezocht
- Opgelost: wie een kwartier niets deed werd uitgelogd zodra een beheerder de lijst Online gebruikers opende. De lijst logt niemand meer uit; wie stil is verdwijnt alleen uit de lijst. De controle bij elke pagina kijkt nu naar de eigen sessie, niet naar een willekeurige sessie van dezelfde gebruiker
- Verbeterd: browser en apparaat worden beter herkend (Edge en Opera werden Chrome genoemd, een iPad Mobile, een Android-tablet Desktop), de controle-ping geeft geen databasetekst meer terug en controleert niet meer elke minuut of de tabel bestaat. Oude sessies worden na 30 dagen verwijderd. De pagina Online gebruikers is alleen voor beheerders met het recht Gebruikers beheren
- Nieuw: de audit log legt veel meer vast. Naast verwijderen en herstellen van medewerkers ook toevoegen en bewerken (per veld), CSV-import, gewone statuswijzigingen (IN, UIT, subknoppen en locatie), gebruikers (aanmaken, wijzigen, rol, rechten, 2FA, wachtwoordwijziging zonder het wachtwoord, verwijderen, uitloggen door een beheerder) en locaties en afdelingen (toevoegen, wijzigen met oude en nieuwe waarde, verwijderen)
- Verbeterd: bij wifi-inchecken en wifi-uitchecken staat bij Door nu de ingelogde gebruiker in plaats van Systeem. Gebruikers, locaties en afdelingen worden met hun naam getoond, de tellers bovenaan volgen de gekozen periode en zoekopdracht, je ziet IP-adres en apparaat bij elke regel, je kunt zoeken op gebruikersnaam en de regels exporteren naar CSV. De pagina heet nu Audit log
- Verbeterd: de audit log ruimt zichzelf op. Statuswijzigingen worden 90 dagen bewaard, alle andere regels 2 jaar (dagelijkse taak Automatisch verwijderen, en af en toe bij gebruik van het beheer). De regel MIGRATION kwam bij elk bezoek aan het dashboard en komt nu één keer per versie
- Opgelost (beveiliging): een gebruiker verwijderen ging via een gewone link (GET) die van buitenaf aan te roepen was, en je kon je eigen account verwijderen. Nu alleen een POST vanaf de eigen website, en niet voor jezelf
- Opgelost: wifi-inchecken op een andere locatie voor medewerkers met toestemming om van locatie te wisselen werkte alleen als Alle was gekozen; het formulier bewaart de nummers van de locaties en die werden niet herkend

## v2.22.0 — 2026-12-12

- Verbeterd: het wifi-inchecken is opnieuw opgebouwd. De server stelt zelf vast op welk IP-adres de telefoon zit; de telefoon geeft niets meer door en er wordt niets meer naar een externe dienst (ipify) gestuurd. Hierdoor kan niemand zich meer voordoen als aanwezig op een locatie, en de locatiecontrole is niet meer openbaar
- Opgelost: automatisch uitchecken werkte niet op een iPhone en ook niet als de telefoon op een ander wifi-netwerk zat. De app kijkt nu bij de server of de telefoon nog op de locatie is, telt 2 minuten af en checkt dan uit. Is er geen internet of kan de server het niet beoordelen, dan gebeurt er niets, dus een haperende verbinding checkt niemand meer uit
- Opgelost: uitchecken via wifi werkte anders dan de gewone UIT-knop. Nu wordt de subknop gewist (bijvoorbeeld thuiswerken) en gaat de medewerker terug naar zijn eigen locatie. Wie een subknop actief heeft, wordt niet automatisch uitgecheckt. Ongeldige invoer wordt geweigerd en er verschijnt geen databasetekst meer
- Opgelost: accounts die in het beheer aan een medewerker zijn gekoppeld kregen nooit wifi-inchecken; alleen de koppeling op de telefoon zelf werd gebruikt. Nu werken beide. Met Ik blijf ingecheckt wordt er een uur niet uitgecheckt (voorheen herstartte de aftelling na 30 seconden), en één mislukte controle schakelt de functie niet meer uit
- Nieuw: een medewerker wordt ingecheckt op zijn eigen locatie. Alleen als bij de medewerker Locatie wisselen is toegestaan voor die locatie (of Alle), wordt hij ingecheckt op de locatie waar hij is. Passen meerdere locaties bij hetzelfde IP-adres, dan beslist de volgorde van de locaties in plaats van toeval
- Nieuw: bij Locaties staat bovenaan Uw IP-adres nu, met de locatie waar het bij hoort, en onder de invulvelden de koppeling Gebruik mijn huidige IP. Naast IPv4-adressen kun je ook netwerken (82.123.45.0/24) en IPv6 invullen. Het formulier controleert dit op de server (geldig adres, begin kleiner dan eind) en waarschuwt als twee locaties hetzelfde IP-adres hebben. De knop Test IP Match is vervangen
- Verbeterd: de app maakt de naam in de inchecken-vraag veilig op, de testfuncties en voorbeeldgegevens zijn uit de productiecode verwijderd, en get_employee.php schrijft niet meer naar de database bij elke aanroep

## v2.21.1 — 2026-12-12

- Nieuw: de e-mails aan bezoekers hebben een duidelijke groene knop Inchecken of Uitchecken in plaats van een lange link. Onder de knop staat de link nog een keer en de mail heeft ook een tekstversie voor mailprogramma's zonder opmaak. De mail is ondertekend met de naam van de organisatie
- Nieuw: bij een bezoek over meerdere dagen staat in de bevestigingsmail, op het aanmeldformulier en op de pagina's na het in- en uitchecken duidelijk dat de bezoeker elke dag opnieuw in- en uitcheckt met dezelfde knop. In de uitcheckmail staat een link om de volgende dag weer in te checken, en de contactpersoon leest dat het een meerdaags bezoek is
- Nieuw: bij Bezoeker Emails vul je de gegevens van je eigen organisatie in voor de privacyverklaring: naam, adres, e-mailadres en telefoonnummer. De verklaring noemt die organisatie als verantwoordelijke en vermeldt dat PeopleDisplay alleen de software is. De voorbeeldgegevens (privacy@uwbedrijf.nl en een telefoonnummer) zijn verdwenen; zijn de gegevens niet ingevuld, dan ziet een bezoeker een neutrale tekst en zie jij als beheerder een melding bij de privacyverklaring en bij Bezoekers
- Verbeterd: de privacyverklaring toonde als datum steeds de datum van vandaag en sprak van een versleutelde database. De datum is weggehaald en de tekst zegt nu wat klopt (een database die alleen met een wachtwoord toegankelijk is)

## v2.21.0 — 2026-12-11

- Opgelost: Bulk acties, Bezoekers Reset gaf een databasefout en checkte niemand uit. Alle bezoekers die nog binnen zijn worden nu op vertrokken gezet
- Opgelost: het fallback-adres bij Bezoeker Emails werd nergens gebruikt. Heeft de contactpersoon geen e-mailadres, dan krijgt dat adres nu de melding, met de naam van de contactpersoon erin. De contactpersoon wordt voortaan gevonden op voornaam en achternaam zoals in de keuzelijst
- Opgelost: inchecken en uitchecken via de e-maillink en de nachtelijke auto-checkout legden geen tijd vast, waardoor bij Bezoekers binnen een streepje stond. Nu worden de aankomst- en vertrektijd altijd bewaard en blijft de verwachte tijd staan
- Opgelost: een bezoek over meerdere dagen werd bewaard met de dag van aanmelden als bezoekdatum. De bezoekdatum is nu de eerste dag, het beheer toont de periode en laat het bezoek op elke dag van de periode zien. De bezoeker checkt elke dag opnieuw in (met dezelfde link of op het aanmeldscherm) en staat de volgende dag weer bij de verwachte bezoekers; de nachtelijke cronjob checkt iedereen uit, ook meerdaagse bezoekers en wie van een eerdere dag nog binnen stond
- Opgelost: bezoekersgegevens werden 7 dagen na de aanmelding gewist. Wie zich meer dan een week vooruit aanmeldde, was dus al weg op de dag van het bezoek. Nu wordt 7 dagen na het (laatste) bezoek gewist, ook de e-maillogregels. De privacyverklaring en de handleidingen zeggen dat nu ook
- Verbeterd: de e-maillink om in te checken werkt alleen nog op de dag van het bezoek en maar één keer (geen dubbele mails meer bij twee keer klikken). De link om uit te checken vraagt eerst om een bevestiging, zodat een mailprogramma dat de link vooraf opent niemand uitcheckt, en geeft de juiste melding als je nog niet bent ingecheckt
- Verbeterd: het aanmeldformulier voor bezoekers controleert de invoer (geldig e-mailadres en telefoonnummer, datum niet in het verleden, locatie en contactpersoon uit de lijst, maximale lengtes) en toont geen databasefouten meer. Het blijft gevuld na een fout, registreert niet dubbel bij vernieuwen en meldt het als de bevestigingsmail niet verstuurd kon worden. Tegen misbruik: een verborgen veld voor robots, maximaal 5 aanmeldingen per e-mailadres per 24 uur en 200 per uur in totaal
- Verbeterd: e-mails aan bezoekers tonen de tijd zonder seconden, de links worden veilig opgebouwd (geldige hostnaam, http alleen voor lokaal testen), het onderwerp is één regel en wordt goed gecodeerd (namen met é of ï komen niet meer vervormd aan) en het e-maillogboek (email_log) werkt weer: er wordt alleen ontvanger, onderwerp en status in bewaard
- Verbeterd: het aanmeldscherm toont de inchecktijd bij Bezoekers binnen ook op iPad en iPhone (daar stond Invalid Date), de contactpersoon krijgt een melding bij inchecken via het aanmeldscherm, en de twee bezoekers-API's accepteren alleen verzoeken van de eigen website, vragen om de licentie en de uitvoering en geven geen databasetekst meer terug
- Verbeterd: bij Bezoekers beheren staat een CSRF-code op de knoppen, na een wijziging ga je terug naar de lijst (vernieuwen doet niets opnieuw), een bezoek annuleer je met de knop ✕, het filter op datum toont ook meerdaagse bezoeken, er is een melding als er bezoekers van een eerdere dag nog binnen staan en de tabel schuift op een telefoon. De pagina bestaat niet in de uitvoering Alleen infoscherm
- Opgelost: de openbare lijst met contactpersonen op het bezoekersformulier schreef bij elke aanroep naar de database en liet medewerkers met de status Overleg weg. Nu wordt er niets geschreven en staan alle actieve medewerkers van de locatie in de lijst

## v2.20.0 — 2026-12-11

- Nieuw: de badge generator is volledig vernieuwd. Je ziet een echte voorvertoning van de badge (voor- en achterkant, per medewerker door te bladeren) en de PDF en de PNG's hebben nu precies dezelfde opmaak. De vier sjablonen (Professional, Colorful, Minimalist en Emergency) zijn opnieuw ontworpen
- Nieuw: een eigen kleur voor de badge (kleurkiezer en voorgestelde kleuren, met Standaard om terug te gaan), een logo, de afdeling op de badge, het medewerker-ID leesbaar bij de code en keuze tussen een QR-code, een streepjescode of allebei. De kleur van de tekst past zich aan, zodat ook een lichte kleur leesbaar blijft
- Nieuw: keuze tussen 10 badges per A4 (netjes gecentreerd, met snijmarkeringen) of 1 badge per pagina voor een kaartprinter, en een achterkant met titel en tekst. Bij 10 per A4 staan de achterkanten gespiegeld, zodat dubbelzijdig printen (omslaan over de lange zijde) goed uitkomt. De PNG's zijn 300 dpi en komen in een ZIP-bestand
- Nieuw: de lijst met medewerkers heeft zoeken, filters op locatie en afdeling, en knoppen voor Alles in de lijst, Niets en Alleen BHV'ers. De pagina onthoudt je keuzes
- Opgelost: onder elke badge in de PDF stond een schuin streepje, het sjabloon Emergency zette op elke badge BHV MEDEWERKER (ook bij iemand die geen BHV'er is), de badges stonden niet gecentreerd op het papier, foto's werden vervormd en lange namen liepen buiten de badge
- Opgelost: de knop PDF maken bleef na een download uitgeschakeld, de voorvertoning kwam niet overeen met de PDF en de PNG-download had een andere, minder scherpe opmaak. Namen met bijzondere tekens konden in de lijst als code worden uitgevoerd; ook dat is dicht
- Verbeterd: de badge generator controleert nu ook het recht Badges (voorheen alleen de rol), laadt geen onderdelen meer van een externe server (alles staat lokaal), schrijft geen logboek meer in de webmap, controleert het logo en haalt foto's van andere servers alleen op bij openbare adressen met een tijdslimiet
- Opgelost: bij het scannen van een badge (in- of uitchecken) verscheen een databasefout (Unknown column changed_at) en werd de medewerker niet in- of uitgecheckt. De scanner schrijft nu in het auditlogboek zonder die kolom, met het IP-adres en de browser erbij. Dezelfde fout zat in de bulkacties en in Gebruiker uitloggen forceren; daar werd de regel in het auditlogboek stilletjes niet opgeslagen. Ook die schrijven nu wel
- Verwijderd: de oude, niet meer gebruikte pagina badges_manage.php en het onderdeel generate_badge_png.php. De handleidingen (Nederlands en Engels) en de technische documentatie beschrijven de nieuwe badge generator

## v2.19.1 — 2026-12-11

- Opgelost: bij een gebruiker met het vinkje Alleen infoscherm waren nog vijf onderdelen met medewerkergegevens rechtstreeks bereikbaar: alle medewerkers ophalen, één medewerker ophalen, de status en de tijdelijke status wijzigen en het IN/UIT-bord. Die geven nu ook een melding. Het openbare bezoekersformulier blijft gewoon werken
- Verbeterd: de beheerders- en gebruikershandleiding (Nederlands en Engels, PDF en Word) beschrijven het vinkje Alleen infoscherm, en de beheerdershandleiding heeft een vraag over een lege medewerkerskaart met het diagnose-logboek. De technische documentatie beschrijft hoe de sessie wordt gestart

## v2.19.0 — 2026-12-11

- Nieuw: het vinkje Alleen infoscherm bij een gebruiker met de rol Gebruiker (Gebruikers beheren, tabblad Infoscherm). Handig voor een locatie die het infoscherm los van het aanmelden gebruikt, in dezelfde installatie. Zo iemand kan, volgens zijn infoscherm-rechten en locaties, schermen koppelen en berichten, nieuws en huisstijl beheren, maar ziet het aanmeldscherm, Overzicht, de scanner en het IN/UIT-bord niet
- Nieuw: voor zo'n gebruiker zijn ook de medewerkergegevens zelf afgesloten (de medewerkers-API en het wijzigen van een status geven een melding), niet alleen de knoppen. Na het inloggen komt hij op de welkomstpagina of direct op het infoscherm

## v2.18.5 — 2026-12-10

- Verbeterd: de sessie wordt nu op één plek gestart (nieuw bestand includes/session_boot.php) en alle pagina's en API's gebruiken die. De sessiecookie krijgt daardoor overal dezelfde instellingen: Secure bij HTTPS, HttpOnly, SameSite Lax, 30 dagen bij Blijf ingelogd en zonder Domain-attribuut. Voorheen kregen pagina's die de sessie zelf startten alleen de standaardinstellingen van de server
- Opgelost: de sessiecontrole van de beginpagina (check_session.php), de heartbeat, de gebruikerspresentatie, het afdelingenbeheer, de volgorde van locaties en het beheer van functiesleutels loggen nu eerst opnieuw in met Blijf ingelogd voordat ze je afwijzen. Zo werd een beginpagina die lang openstond ten onrechte uitgelogd
- Verbeterd: als de server zegt dat de sessie niet meer geldig is, herlaadt de app zichzelf één keer in plaats van vier keer hetzelfde te proberen. De waakhond ziet ook de melding Gegevens worden geladen als een nog lege lijst

## v2.18.4 — 2026-12-10

- Opgelost: na het terugkomen in de app bleef de medewerkerskaart soms leeg tot je naar Overzicht ging en weer terug. De oorzaak: sommige toestellen hadden twee sessiecookies met dezelfde naam, waarvan PHP de verlopen koos. De hoofdpagina logde dan netjes opnieuw in, maar het ophalen van de instellingen (get-config.php) kreeg een 401. De sessiecookie wordt nu overal op dezelfde manier gezet en de oude dubbele cookie wordt eenmalig per toestel opgeruimd
- Opgelost: get-config.php kijkt nu pas of je ingelogd bent nadat het automatisch inloggen met Blijf ingelogd is geprobeerd, net als de andere pagina's

## v2.18.3 — 2026-12-10

- Opgelost: na het terugkomen in de app (bijvoorbeeld op een telefoon die even sliep) bleef de medewerkerskaart soms leeg tot je naar Overzicht ging en weer terug. De oorzaak was een aanvraag naar de server die bleef hangen (een verbinding die tijdens het slapen stuk ging): de pagina wachtte er eindeloos op. Aanvragen bij het opstarten hebben nu een tijdslimiet van enkele seconden en worden daarna opnieuw geprobeerd
- Nieuw: als de lijst na het opstarten toch leeg blijft, laadt de app zichzelf eenmalig opnieuw
- Nieuw: een diagnose-logboek. Tik vijf keer snel op de tekst Laatst ververst onderaan het scherm om te zien wat de app bij het opstarten deed, met een knop om het te kopiëren. Handig om een probleem op een telefoon uit te zoeken

## v2.18.2 — 2026-12-09

- Opgelost: na het terugkomen in de app (bijvoorbeeld op een telefoon die even sliep of waar de app was gesloten) bleef het scherm soms leeg: geen medewerkerskaart, geen profiel, alleen de knoppen en filters. Als het netwerk net na het wakker worden nog niet klaar was, mislukte het starten stilletjes. Nu probeert de app het automatisch opnieuw en staat er "Gegevens worden geladen" in plaats van een wit vlak
- Verbeterd: de automatische verversing (elke 30 seconden) start nu altijd, ook als het starten van de pagina de eerste keer mislukte

## v2.18.1 — 2026-12-09

- Opgelost: in Gebruikers beheren deed het potlood soms niets meer na zoeken of filteren (op groep, rol of Alleen actieve users); je moest de pagina verversen. Dat is niet meer nodig. Bij een trage server of verlopen sessie staat er nu een melding met de knop Opnieuw proberen
- Opgelost: de lijst startte op naam Z naar A en toonde ook inactieve gebruikers terwijl Alleen actieve users aanstond; de opgeslagen filters worden nu meteen toegepast en de lijst start op naam A naar Z
- Verbeterd: Gebruikers beheren is compacter en werkt op een telefoon. Elke gebruiker is een kaart die helemaal in beeld past (niet meer links en rechts scrollen), met een keuzelijst om te sorteren en een teller van het aantal getoonde gebruikers
- Verbeterd: het bewerkscherm van een gebruiker is kleiner en moderner, en de balk met Annuleren en Opslaan blijft bovenaan in beeld, ook bij lange tabbladen en op een telefoon
- Verbeterd: namen, e-mailadressen en locaties worden in het bewerkscherm veilig getoond (geen opmaakcode meer uit een naam), en dubbel klikken op Opslaan kan niet meer

## v2.18.0 — 2026-12-04

- Nieuw: bij de uitvoering Alleen infoscherm is een gewone gebruiker een schermaccount: na het inloggen gaat hij meteen naar het infoscherm van zijn locaties (Gebruikers › Features › Zichtbare locaties). Voorheen kwam hij op het welkomstscherm zonder manier om het infoscherm te tonen
- Nieuw: tegel Infoscherm tonen op het welkomstscherm, in beide uitvoeringen, en een knop Menu op het infoscherm (verschijnt als je de muis beweegt of het scherm aanraakt) om terug te gaan
- Verbeterd: 's nachts heet het weer Helder of Overwegend helder in plaats van Onbewolkt of Overwegend zonnig

## v2.17.2 — 2026-12-02

- Opgelost: met een gekoppelde medewerkerskaart bleef het aanmeldscherm soms leeg als de app of tablet een paar uur open had gestaan; je moest dan via Overzicht terug. Het scherm haalt de kaart nu meteen op zodra het weer in beeld komt, laadt opnieuw na meer dan een uur weg of als de inlog verlopen is, en toont zolang 'Je kaart wordt geladen…'

## v2.17.1 — 2026-12-01

- Opgelost: een video bleef zwart en werd overgeslagen als de map uploads/media met de hand (bijvoorbeeld via FTP) was aangemaakt. PeopleDisplay zet de toestemming voor video's in die map nu zelf goed

## v2.17.0 — 2026-12-01

- Nieuw: weerbron MET Norway (Yr) voor het infoscherm, nu de standaard. Gratis, ook voor commercieel gebruik, met bronvermelding. Het scherm toont de verwachting voor het huidige uur en vijf dagen met de verwachte neerslag in millimeters
- Verbeterd: bij Buienradar en Open-Meteo staat nu duidelijk dat ze alleen gratis zijn voor niet-commercieel gebruik, met een waarschuwing op het tabblad Weer
- Verbeterd: Zoek plaats gebruikt voor Nederland PDOK (open data van de overheid) en daarbuiten OpenStreetMap
- Gebruiksvoorwaarden versie 1.1 in de installer: nieuw artikel over de inhoud van het infoscherm (de organisatie is zelf verantwoordelijk voor berichten, foto's, video's en gekoppelde bronnen), en duidelijker hoe de voorwaarden zich verhouden tot de open-source Starter-uitvoering

## v2.16.0 — 2026-12-01

- Nieuw: fotoreportage op het infoscherm. Zet tot 20 foto's in één reportage; ze vloeien op het scherm in elkaar over, met de titel en het fotonummer linksonder. Seconden per foto en titel aan of uit zijn in te stellen
- Nieuw: posters, video's en fotoreportages kunnen over het hele scherm, dus ook over de kop met klok, de zijbalk en de nieuwsbalk (optie Over het hele scherm)
- Nieuw: Redacteurshandleiding (Nederlands en Engels), een korte handleiding voor wie alleen berichten op het infoscherm zet
- Verbeterd: foto's die uit een reportage worden gehaald of bij een verwijderd bericht horen, worden meteen van de server verwijderd en tellen niet meer mee voor de opslag

## v2.15.0 — 2026-11-30

- Nieuw: een gekoppeld scherm bewaart posters, foto's, het logo en geüploade video's in de browser. Valt het internet weg, dan blijven die gewoon in beeld; YouTube en Vimeo worden zolang overgeslagen
- Nieuw: een gekoppeld scherm dat zonder internet opnieuw opstart, toont de laatst bekende inhoud in plaats van een foutmelding van de browser
- Verbeterd: zonder verbinding probeert een scherm het elke minuut opnieuw, zodat het snel weer bijgewerkt is; en het herlaadt zichzelf nooit meer tijdens een storing
- Opgelost: de app ruimde oude bestanden in de browser (service worker) niet op door een fout in de code
- Nieuw in de beheerdershandleiding: welke speler kies je (Raspberry Pi, Fire TV, Android-tv-box, Windows, smart-tv) en hoe stel je hem in

## v2.14.0 — 2026-11-30

- Nieuw: afspeellijsten (tabblad Afspeellijsten). Zet berichten, posters en video's in een lijst zoals Kantine of Wachtkamer, in je eigen volgorde, en kies bij Schermen welk scherm welke lijst toont. Schermen zonder lijst tonen zoals altijd alles van hun locaties
- Nieuw: per scherm nieuwsdia's, weerdia, agendadia en nieuwsbalk aan of uit (naast Vandaag jarig en BHV aanwezig), onder Onderdelen bij Schermen
- Nieuw: QR-code op een bericht of poster: vul een link in en de QR-code staat rechtsonder op de dia, met een korte tekst zoals Scan mij. De code wordt op de eigen server gemaakt
- Nieuw: openingstijden per locatie (bij Schermen). Buiten de openingstijden toont een scherm een rustig zwart beeld met klok en logo; een kiosk met medewerkerskaarten doet niet mee
- Opgelost: bij het hernoemen van een locatie gaan ook afspeellijsten en openingstijden mee

## v2.13.0 — 2026-11-30

- Nieuw: soorten op het infoscherm: Bericht, Poster (één afbeelding over het hele scherm, staand of liggend, met een vervaagde achtergrond) en Video
- Nieuw: video via een link van YouTube of Vimeo, of een korte eigen video (MP4 of WEBM, maximaal 50 MB). Video's spelen altijd zonder geluid; een eigen video speelt tot het einde. Langere video's: gebruik YouTube of Vimeo
- Nieuw: planning per bericht, poster of video: op welke dagen en tussen welke tijden het te zien is (bijv. het lunchmenu ma-vr 11:00-14:00). Het scherm houdt de planning zelf bij
- Nieuw: knop 👁️ bij elk bericht: bekijk alleen dat bericht op een voorbeeldscherm, ook buiten de periode en planning
- Gewijzigd: geüploade video's staan in uploads/media en zitten niet in de back-up; ze tellen mee voor de opslag van de locatie en staan bij Media

## v2.12.0 — 2026-11-30

- Nieuw: de pagina Media (dashboard en tabblad bij Infoscherm) met alle geüploade afbeeldingen, logo's en foto's: grootte, wie het uploadde, voor welke locaties en waar het gebruikt wordt
- Nieuw: opslag per locatie met een meter, standaard 1 GB per locatie; de SuperAdmin past de limiet aan, ook per locatie. Vanaf 80% een melding op het dashboard, bij 100% kan er voor die locatie niets meer bij
- Nieuw: ongebruikte bestanden opruimen, altijd met een lijst om te bevestigen. Een bestand dat nog gebruikt wordt, kan niet worden verwijderd
- Verbeterd: afbeeldingen voor het infoscherm worden bij het uploaden verkleind (maximaal 1920 pixels), logo's en profielfoto's ook; uploads tot 15 MB
- Verbeterd: een vervangen profielfoto, medewerkersfoto of logo wordt meteen verwijderd als niets anders hem gebruikt
- Beveiliging: profielfoto's worden op inhoud gecontroleerd, een foto-adres moet met https:// beginnen, en twee oude profielfoto-API's die bestanden konden verwijderen zijn weggehaald
- Opgelost: bij het hernoemen van een locatie volgen ook de huisstijl van die locatie en de gekoppelde schermen de nieuwe naam

## v2.11.0 — 2026-11-28

- Nieuw: een tv, mediaspeler of tablet koppelen zonder gebruikersaccount. Open op het scherm /scherm.php, er verschijnt een code; vul die in bij Infoscherm > Schermen, geef het scherm een naam en kies de locaties. Het scherm blijft gekoppeld, ook na een herstart
- Nieuw: bij Infoscherm > Schermen een lijst met gekoppelde schermen: online of offline, laatst gezien, soort speler, huisstijl, jarig en BHV per scherm, voorbeeld, bewerken en ontkoppelen
- Nieuw: de uitvoering Alleen infoscherm, voor bijvoorbeeld een praktijk, winkel of restaurant. Te kiezen bij de installatie of door de SuperAdmin bij Systeemconfiguratie. Het aanmeldscherm, medewerkers, bezoekers, badges en BHV verdwijnen dan uit de menu's; er wordt niets verwijderd
- Ongewijzigd: bestaande installaties blijven de volledige uitvoering en bestaande schermaccounts werken zoals voorheen

## v2.10.1 — 2026-11-28

- Verbeterd: het infoscherm gaat verder waar het de vorige keer was. Een kiosk opent het infoscherm na elke aanmelding opnieuw; voorheen begon het dan steeds bij de eerste dia, zodat de rest zelden in beeld kwam
- Nieuw: bij Infoscherm > Weergave kies je de volgorde van de dia's: op volgorde (verder waar het scherm was) of willekeurig (elke ronde anders)

## v2.10.0 — 2026-11-28

- Nieuw: tabblad 📺 Infoscherm bij Gebruikers met alle infoscherm-rechten op één plek: per onderdeel aan te vinken (Berichten, Nieuws, Weer, Agenda, Huisstijl, Schermen, Weergave, Koppelingen) en voor alle of voor gekozen locaties, met snelkeuzes Redacteur, Hoofdredacteur en Beheerder infoscherm. Werkt bij elke rol, ook bij een gewone gebruiker, zonder andere beheerrechten
- Nieuw: iedereen met infoscherm-rechten gebruikt dezelfde pagina Infoscherm en ziet alleen zijn eigen tabbladen en locaties; wat ook voor andere locaties geldt staat er met Alleen lezen bij
- Nieuw: achter elk bericht en elke bron staat op hoeveel infoschermen het te zien is, en bij het kiezen van locaties hoeveel schermen er per locatie zijn
- Nieuw: het tabblad Schermen toont de locaties van elk scherm (of Alle locaties) en een tabel met wat een scherm met één, meer of alle locaties laat zien, ook voor kiosks en multifunctionele gebouwen
- Gewijzigd: het admin-recht Infoscherm beheren is vervangen door de nieuwe rechten. Bestaande admins en redacteuren houden wat ze hadden; de pagina Infoscherm-berichten verwijst door naar de nieuwe pagina

## v2.9.0 — 2026-11-27

- Nieuw: tabblad Huisstijl bij Infoscherm. Stel voor de hele organisatie en per locatie (bijvoorbeeld per school) een logo, titel, hoofdkleur, accentkleur, achtergrondkleuren en lettertype in, met een voorbeeld en een controle of de tekst goed leesbaar blijft
- Nieuw: berichtkleuren Huisstijl en Accent: elk scherm toont het bericht in de kleuren van zijn eigen huisstijl. Nieuwe berichten krijgen standaard Huisstijl
- Nieuw: bij een bericht kies je waar de afbeelding staat (links, rechts, boven of over de hele dia), of hij de ruimte vult of helemaal zichtbaar is, en hoe groot hij is (30-70%), met een schets in het formulier. Liggende foto's hoeven niet meer afgekapt te worden
- Nieuw: tabblad Infoscherm bij Gebruikers: kies per gebruiker de rechten Berichten plaatsen en Huisstijl aanpassen, en voor welke locaties. Zo kan bijvoorbeeld een directeur de huisstijl van de eigen school instellen zonder de andere scholen te kunnen wijzigen
- Nieuw: bij Infoscherm > Schermen kies je per scherm welke huisstijl het gebruikt. Automatisch: een scherm met één locatie krijgt de huisstijl van die locatie, anders die van de organisatie
- Gewijzigd: de titel bovenaan het infoscherm staat nu bij Huisstijl in plaats van bij Weergave; de bestaande titel wordt automatisch overgenomen

## v2.8.2 — 2026-11-26

- Verbeterd: het inlogscherm toont het echte versienummer (was altijd v2.0) en werkt dat bij elke update vanzelf bij
- Nieuw: onderaan het gebruikersmenu (klik op je foto of initialen) staat het versienummer, zodat ook gebruikers zonder beheerrechten zien welke versie draait
- Verbeterd: na een update laadt het aanmeldscherm altijd de nieuwe app.js en style.css (geen oude versie meer uit de browsercache)
- Beveiliging: het oude, nergens gelinkte bestand admin/features_manage.php wordt na de update automatisch verwijderd; opslaan op die pagina wiste bijna alle instellingen van een gebruiker

## v2.8.1 — 2026-11-26

- Nieuw: bij Infoscherm > Schermen kies je per scherm of Vandaag jarig en BHV aanwezig getoond worden: Standaard (volgt Weergave), Aan of Uit. Zo kan het ene scherm de jarigen tonen en het andere niet
- Een scherm toont altijd alleen de jarigen en BHV'ers van de eigen locaties; dat staat nu ook in de uitleg bij Schermen

## v2.8.0 — 2026-11-26

- Nieuw: blok 'BHV aanwezig' in de zijbalk van het infoscherm met het aantal ingecheckte BHV'ers op de locatie(s) van het scherm, desgewenst met namen (voornaam en voorletter). Is er niemand, dan kleurt het blok rood. Aan te zetten bij Infoscherm > Weergave
- Nieuw: dia 'Vandaag jarig' en een melding in de nieuwsbalk. Alleen voor medewerkers bij wie een verjaardag (dag en maand, zonder jaar) is ingevuld bij Medewerkers; vanwege de privacy alleen met hun toestemming. Ook in de CSV-import en -export
- Nieuw: knop Voorbeeld per scherm bij Infoscherm > Schermen: zie precies wat een schermaccount toont, met de berichten, het nieuws, het weer en de BHV'ers van zijn locaties
- Verbeterd: de CSV-export werkt zonder waarschuwing op PHP 8.4

## v2.7.0 — 2026-11-25

- Nieuw: Website zonder feed bij Infoscherm > Nieuws. PeopleDisplay haalt de nieuwspagina van een website zelf op en neemt titel, korte tekst, afbeelding, datum en link over. Met 'Zoek berichten' zie je wat er gevonden wordt en kies je de juiste lijst; heeft de site toch een (verborgen) feed, zoals elke WordPress-site, dan wordt die voorgesteld
- Nieuw: voor lastige pagina's kun je de berichten zelf aanwijzen met eenvoudige CSS-selectors, met een testknop
- Nieuw: bij Gebruikers heeft een admin een eigen tabblad Rechten (met Alles aan / Alles uit) in plaats van een lijst onderaan Features
- Werkt niet voor pagina's achter een inlog, sociale media en sites die hun inhoud met JavaScript opbouwen; dat wordt bij 'Zoek berichten' gemeld

## v2.6.1 — 2026-11-25

- Verbeterd: een lang bericht op het infoscherm past nu altijd in beeld. Is de tekst te lang voor het scherm, dan wordt hij vanzelf kleiner, zodat de titel en 'Belangrijk' altijd zichtbaar blijven, ook op kleinere of staande schermen
- Nieuw: onder de tekst van een bericht staat een tekenteller met advies (met afbeelding ongeveer 250 tekens, zonder ongeveer 450), bij Beheer > Infoscherm en op de pagina Infoscherm-berichten

## v2.6.0 — 2026-11-24

- Nieuw: berichten, nieuwsbronnen, weerplaatsen, agenda's en koppelingen op het infoscherm gelden voor één, meer of alle locaties (vinkjes in plaats van één keuze). Bestaande instellingen worden automatisch overgenomen; een nieuwe locatienaam gaat automatisch mee
- Nieuw: berichtenredacteur voor het infoscherm — bijvoorbeeld receptie of conciërge plaatst en wijzigt berichten alleen voor de eigen locaties, via de knop 'Infoscherm-berichten' op het welkomstscherm. Aanzetten bij Gebruikers > Features. Berichten voor alle locaties blijven bij de beheerder en zijn voor de redacteur alleen te lezen
- Nieuw: Teams en de Berichten-API kunnen meer locaties meegeven ('locaties A, B' in Teams, "locations": [...] in de API)
- Beveiliging: elke installatie heeft een eigen geheime sleutel voor cronjobs (cron-job.org) in plaats van één gedeelde sleutel. De nieuwe pagina Beheer > Automatische taken toont alle cronjobs met de juiste links. De oude sleutel werkt na de update nog 30 dagen; het dashboard waarschuwt zolang een cronjob hem gebruikt
- Beveiliging: cron_reset_expired_sub_status.php controleert nu ook de sleutel bij een aanroep via internet; het logbestand van cron_endpoint.php staat in logs/

## v2.5.1 — 2026-11-24

- Opgelost: een agenda met veel geschiedenis (bijvoorbeeld een Google-agenda die al jaren loopt) gaf 'Bestand is te groot'. Agenda's tot 50 MB worden nu regel voor regel gelezen en oude afspraken worden daarbij direct overgeslagen, zodat het weinig geheugen kost; reeksen die al jaren lopen worden snel doorgerekend

## v2.5.0 — 2026-11-24

- Nieuw: Agenda op het infoscherm — koppel een agenda uit Outlook/Microsoft 365 of Google Agenda via een iCal-link (.ics). Afspraken staan in de zijbalk en één keer per ronde als agendadia; terugkerende, verplaatste en geannuleerde afspraken worden goed getoond, privé-afspraken niet
- Nieuw: Teams-koppeling — collega's zetten een bericht op het infoscherm door in een Teams-kanaal '@Infoscherm Titel' te typen (met 'tot vrijdag', 'belangrijk', 'lijst', 'stop 12', 'help'). Gratis, zonder Power Automate; werkt via een uitgaande webhook van Teams
- Nieuw: Berichten-API — eigen systemen en scripts plaatsen, wijzigen en verwijderen berichten met een eigen sleutel per koppeling (api/infoscreen_push.php)
- Nieuw: tabbladen Agenda en Koppelingen bij Infoscherm; bij Berichten staat of een bericht via Teams of de API kwam en van wie
- Beveiliging: van een API-sleutel wordt alleen een hash bewaard, het Teams-beveiligingstoken staat versleuteld, Teams-berichten worden op hun handtekening gecontroleerd en elke koppeling mag maximaal 120 berichten per uur plaatsen

## v2.4.0 — 2026-11-23

- Nieuw: Infoscherm — toon eigen berichten (met afbeelding, kleur, periode en locatie), nieuws uit RSS-feeds en het weer (Buienradar of Open-Meteo) op uw schermen, met datum, tijd en een nieuwsbalk. Beschikbaar in alle pakketten, ook Starter. Beheer via Dashboard → Infoscherm
- Nieuw: per scherm kiezen wat er bij inactiviteit verschijnt: Google Slides, het Infoscherm, of Google Slides met weer, mededelingen en nieuwsbalk eromheen. Een aanraking sluit het infoscherm weer
- Nieuw: een scherm dat alleen het infoscherm toont, via infoscherm.php of kiosk_login.php?token=…&page=infoscherm
- Nieuw: cronjob cron/cron_infoscreen.php (of cron_endpoint.php?action=infoscreen_refresh) om nieuws en weer elke 15 minuten bij te werken; zonder cronjob gebeurt dat zodra een scherm gegevens opvraagt
- Opgelost: de wachttijd voordat de presentatie start gebruikt nu de ingestelde seconden bij de gebruiker (stond vast op 60 seconden)
- Opgelost: de installatiewizard kon een nieuwe installatie niet afronden door commentaar in install.sql
- Beveiliging: gebruikersbeheer stuurt de wachtwoord-hash van een gebruiker niet meer naar de browser

## v2.3.1 — 2026-11-22

- Nieuw: tweestapsverificatie instellen werkt nu ook op een telefoon of tablet, waar je de QR-code niet op hetzelfde apparaat kunt scannen. Op een telefoon staat nu de knop 'Open in je authenticator-app' (voegt het account direct toe in Google Authenticator, Microsoft Authenticator, Authy of 1Password) en de knop 'Sleutel kopiëren' om de sleutel in de app te plakken. De QR-code blijft op een computer gewoon bovenaan staan en is op een telefoon met één tik alsnog te tonen
- Verbeterd: op de instelpagina van 2FA staat naast de QR-code een knop 'Sleutel kopiëren' in plaats van alleen de sleutel om over te typen

## v2.3.0 — 2026-11-21

- Nieuw: tweestapsverificatie (2FA) met een authenticator-app (Google Authenticator, Microsoft Authenticator, Authy, 1Password e.d.). Gebruikers stellen het zelf in via hun profiel of via de pagina Tweestapsverificatie: QR-code scannen, een code invullen en 10 herstelcodes bewaren. Bij het inloggen is na het wachtwoord een code uit de app nodig
- Nieuw: in Gebruikers beheren staat bij elke gebruiker het vinkje 'Tweestapsverificatie (2FA) verplicht' en met de knop '2FA verplichten' zet je dit in één keer aan voor gekozen rollen. Verplichte gebruikers krijgen 7 dagen uitstel; daarna moeten ze 2FA instellen om verder te kunnen. Kiosk- en tabletaccounts doen nooit mee
- Nieuw: 'Dit apparaat 30 dagen vertrouwen' bij het invullen van de code: op dat apparaat is dan 30 dagen geen code nodig. Dit staat los van 'Ingelogd blijven' en omzeilt 2FA niet: wie alleen 'ingelogd blijven' kiest, moet na uitloggen weer een code invullen. Vertrouwde apparaten kun je in het 2FA-scherm in één keer afmelden
- Nieuw: beheerders kunnen 2FA van een gebruiker resetten (telefoon kwijt en geen herstelcodes meer). Als noodoplossing werkt het bestand twofa_uit.txt in de hoofdmap op de server (via FTP aan te maken): zolang dat bestand er staat, is voor niemand een code nodig en toont het inlogscherm een waarschuwing
- Nieuw: wie 2FA nog moet instellen krijgt binnen het uitstel hooguit eens per 24 uur een herinnering, en direct na een verplichte wachtwoordwijziging; in Gebruikers beheren staat bij kiosk-accounts 'kiosk: geen 2FA'
- Beveiliging: de geheime sleutel van elke gebruiker staat versleuteld in de database (sleutelbestand data/twofa_key.php, dat bij de server hoort en niet in updates zit), herstelcodes worden alleen als hash bewaard en werken één keer, en een afgekeken code werkt niet nog eens. Foute codes tellen mee voor de automatische blokkade; een wachtwoordwijziging meldt alle vertrouwde apparaten af
- Fix: onder 'Wachtwoord wijzigen' op de profielpagina stond nog 'minimaal 8 karakters' terwijl het minimum 10 tekens is

## v2.2.0 — 2026-11-21

- Nieuw: verplicht een nieuw wachtwoord. In Gebruikers beheren staat nu per gebruiker het vinkje 'Gebruiker moet bij de eerstvolgende inlog een nieuw wachtwoord kiezen', en met de knop 'Wachtwoord wijzigen verplichten' zet je dit in één keer aan voor alle gebruikers van gekozen rollen (kiosk- en tabletaccounts worden overgeslagen). De gebruiker kiest zelf een nieuw wachtwoord voordat hij verder kan; wie al is ingelogd krijgt dit binnen 5 minuten
- Nieuw: automatische blokkade na te veel foute inlogpogingen (5 pogingen met dezelfde gebruikersnaam vanaf hetzelfde adres, daarna 15 minuten, bij herhaling langer tot maximaal 24 uur). Alle inlogpogingen worden 90 dagen bewaard (nieuwe tabel login_attempts)
- Nieuw: een nieuw wachtwoord moet minimaal 10 tekens zijn (was 8), overal waar een wachtwoord wordt ingesteld
- Nieuw: in Gebruikers beheren staat bij elke gebruiker wanneer die voor het laatst is ingelogd
- Beveiliging: bij het opslaan in Gebruikers beheren werd alles wat in het formulier stond, ook een nieuw wachtwoord, in leesbare tekst in een logbestand op de server gezet (users_manage_debug.log). Dat loggen is verwijderd en het oude logbestand wordt bij de update automatisch opgeruimd
- Beveiliging: bij elke inlog krijgt de sessie een nieuw ID (tegen sessie-overname); de cookies voor de sessie en voor 'ingelogd blijven' zijn alleen via HTTPS, niet leesbaar voor scripts en niet te gebruiken vanaf andere websites; een onverwachte fout bij inloggen toont geen interne foutmelding meer
- Fix: het tijdstip van de laatste inlog werd op sommige installaties niet bewaard (kolom last_login ontbrak); die wordt nu automatisch aangemaakt

## v2.1.18 — 2026-11-20

- Fix: bij een gebruiker die aan een medewerkerskaart is gekoppeld, toonde de locatiekeuze (Check-in op andere locatie) een verouderde lijst: een niet meer bestaande locatie (TEST) stond erin en een nieuwe locatie ontbrak. De lijst komt nu altijd uit de locaties in beheer

## v2.1.17 — 2026-11-20

- Beveiliging: in het BHV-overzicht (e-mail versturen) is de vaste keuze emailadres@email.com verwijderd. Voorheen ging het overzicht met namen, functies en BHV-status naar dat voorbeeldadres als je niets veranderde; nu vul je zelf een e-mailadres in

## v2.1.16 — 2026-11-18

- Beveiliging: de status van een medewerker wijzigen (aanmeldscherm en WiFi-incheck) kan alleen nog via POST vanaf de eigen website. Voorheen kon dat via een gewone link (GET), die een andere website of e-mail kon laten uitvoeren met de sessie van een ingelogde gebruiker
- Let op na het updaten: laat kiosk- en displayschermen één keer verversen (F5), zodat ze de nieuwe app.js laden

## v2.1.15 — 2026-11-18

- Beveiliging: het tijdelijke script reset_password.php (waarmee zonder inloggen elk wachtwoord kon worden gewijzigd) is uit het product gehaald en wordt bij het eerste verzoek na de update automatisch van de server verwijderd
- Beveiliging: email-proxy.php (BHV-overzicht per e-mail) vereist nu inloggen, alleen POST, een verzoek vanaf de eigen website en maximaal 10 e-mails per 10 minuten; voorheen kon iedereen via dit bestand e-mails laten versturen
- Beveiliging: de API's voor medewerkers, bezoekers, locaties, filters en knopnamen (o.a. employees_api, update_employee_status, get_employee, get_all_employees, get_todays_visitors, get_visitors_inside) geven alleen nog gegevens aan ingelogde gebruikers (gewone inlog of kiosk-inlog)
- Beveiliging: het bezoekersformulier geeft bij het kiezen van een contactpersoon geen e-mailadressen en statussen van medewerkers meer prijs
- Opgeruimd: ongebruikte en onbeveiligde bestanden verwijderd (admin/api/features_update, features, users_list, proxy, get-config en get_button_config, api/send_visitor_notification, de verouderde pagina user_permissions, mobile-status-view.js); oude hulpscripts zoals license_debug.php en db_check.php worden bij de update automatisch opgeruimd als ze nog op de server staan
- Nieuw in de tests: controle dat elke API inlog vraagt en dat er geen tijdelijke of debugscripts in het product komen

## v2.1.14 — 2026-11-13

- Fix: medewerkers exporteren\/importeren als CSV gaf ‘Unauthorized’ voor de rollen Medewerker Beheerder en Gebruiker Beheerder — werkt nu voor elke rol die de medewerkersbeheerpagina mag gebruiken (ook Admin en SuperAdmin)

## v2.1.13 — 2026-11-13

- Fix: foto uploaden/wijzigen bij een medewerker gaf ‘Geen rechten’ voor de rollen Medewerker Beheerder en Gebruiker Beheerder — werkt nu voor elke rol die de medewerkersbeheerpagina mag gebruiken (ook Admin en SuperAdmin)

## v2.1.12 — 2026-11-04

- Fix: een gekoppelde medewerkerskaart (Account → gekoppelde medewerker) werkte alleen voor rol User — werkt nu voor elke rol, ook Medewerker Beheerder, Gebruiker Beheerder, Admin en SuperAdmin
- Gekoppelde accounts landen na inloggen voortaan altijd direct op de eigen kaart in plaats van het dashboard of de locatieweergave; de Admin Dashboard-knop blijft gewoon bereikbaar

## v2.1.11 — 2026-11-04

- Nieuw: gebruikers kunnen gekoppeld worden aan hun eigen medewerkerskaart — toont bij inloggen automatisch alleen die kaart met IN/UIT-status, in plaats van de locatieweergave (werkt alleen voor rol User)
- Nieuw: foto-upload met automatische compressie bij medewerker toevoegen en bewerken
- Verbeterd: ‘Nieuwe Medewerker Toevoegen’ en het bewerkformulier in Medewerkers Beheren herontworpen naar compacte, overzichtelijke blokken (Basisgegevens, Organisatie, Foto, Zichtbaarheid, Opmerkingen)
- Verbeterd: filterbalk in Medewerkers Beheren omgezet naar compacte responsive layout
- Documentatie: gebruikers- en beheerdershandleiding (NL/EN) bijgewerkt met de nieuwe instellingen

## v2.1.10 — 2026-10-22

- Fix: install.php sloeg na het accepteren van de voorwaarden de licentiestap over en opende de databasestap met een foutmelding — elke stap wordt nu apart verwerkt
- Fix: installatie toont het juiste versienummer en aantal tabellen
- Fix: Bezoekers beheren toont weer naam, tijd en contactpersoon van bezoekers
- Fix: tijd van verwachte en binnen-zijnde bezoekers op het aanmeldscherm (stond op --:--)
- Fix: installatie-ZIP bevat de map tmp/badge_photos (stap 1 van de installatie gaf LET OP)
- Nieuw: gebruikers-, beheerders- en installatiehandleiding in het Nederlands en Engels (PDF en Word), met screenshots

## v2.1.9 — 2026-10-22

- Onderhoud: versienummers gelijkgetrokken (version.json, version.php en installer)
- Fix: installatie-wizard gebruikt nu hetzelfde, actuele databaseschema als install.php (home_locatie en continuity-kolommen zaten er nog niet in)
- Opgeruimd: ongebruikt voorbeeldbestand includes/config.json verwijderd
- Intern: ontwikkeldocumentatie, controles en deploy-script toegevoegd — geen functionele wijzigingen voor gebruikers

## v2.1.8 — 2026-09-16

- Fix: license_log tabel wordt nu automatisch aangemaakt op oudere installaties waar die ontbrak
- Fix: medewerkerkaarten met minimale featurebeheer-instellingen zijn niet langer onnodig groot
- Verbeterd: strakkere IN/UIT-knoppen en minder ruimte rond afdeling, locatie en Pion-knop

## v2.1.7 — 2026-09-16

- Nieuw: continuity-sleutel voor Unlimited- en Corporate-licenties — licentie blijft werken na verhuizing naar een ander domein of andere hosting
- Nieuw: restore.php — volledige back-up (database + bestanden) zelf terugzetten op een nieuwe omgeving
- Fix: licenties vielen in sommige gevallen terug op de Starter-limieten
- Fix: syntaxfout en ontbrekende inlogcontrole in de config-back-up hulpmiddelen

## v2.1.6 — 2026-07-18

- Nieuw: instelbare standaard sorteervolgorde voor medewerkerkaarten, met optionele sorteerknop
- Nieuw: instelbaar zoomniveau voor de kaarten, met optionele +/- knoppen
- Nieuw: zoekfilters op het aanmeldscherm worden na 1 minuut inactiviteit gewist
- Fix: update-melding biedt nu de kleine delta-update aan in plaats van de volledige installatie

## v2.1.5 — 2026-06-02

- Nieuw: schermen en PWA controleren elke 5 minuten (en bij terugkeer naar de app) of er een nieuwe versie is en herladen automatisch
- Nieuw: api/app-version.php
- Geen databasewijzigingen

## v2.1.4 — 2026-05-31

- Fix: medewerker die via de Pion op een andere locatie incheckte, kwam na uitchecken niet terug op zijn vaste locatie
- Nieuw: veld home_locatie — uitchecken zet de medewerker terug op de thuislocatie
- Migratie draait automatisch bij de eerste admin-login

## v2.1.3 — 2026-05-15

- Nieuw: IN/UIT-bord weergave — gesplitst scherm, status wisselen door op de naam te klikken, BHV-badges, filters op locatie en afdeling, sorteren, volledig scherm en automatisch verversen elke 30 seconden
- Per gebruiker aan te zetten via featurebeheer
- Geen databasewijzigingen

## v2.1.2 — 2026-05-06

- Nieuw: back-upmodule (database, bestanden of volledig) via admin/backup.php, met tegel op het dashboard

## v2.1.1 — 2026-04-16

- Fix: Header staat nu altijd vast bovenaan tijdens scrollen — sorteerknop altijd zichtbaar
- Fix: Locatiemenu plakt direct onder de vaste header bij scrollen
- Nieuw: Instelbare admin rechten per feature — SuperAdmin bepaalt wat een admin mag
- Nieuw: Admins kunnen per functie worden beperkt (locaties, kiosk, badges, audit log etc.)
- Fix: auth_helper.php include volgorde gecorrigeerd in alle admin pagina's

## v2.0.18 — 2026-03-26

- Fix: Foto op medewerkerkaart kan nu weer uitgezet worden via featurebeheer
- Fix: Locatie pion staat nu netjes onder de profielfoto in plaats van over de naam
- Fix: Locatie pion toont nu altijd actuele locaties inclusief nieuw toegevoegde locaties
- Fix: Medewerker reset correct naar originele locatie bij uitchecken
- Fix: Safari/iOS service worker redirect fout opgelost — niet meer onterecht uitgelogd
- Fix: Audit log werkt nu correct op alle servers
- Nieuw: Bezoekersregistratie formulier link toegevoegd aan admin dashboard

## v2.0.17 — 2026-03-25

- Fix: Locatie pion toont nu altijd actuele locaties uit de database
- Fix: Nieuwe locaties verschijnen direct in de locatiekeuze bij inchecken
- Fix: Medewerker reset correct naar originele locatie bij uitchecken
- Fix: Safari/iOS service worker redirect fout opgelost — niet meer onterecht uitgelogd
- Nieuw: Bezoekersregistratie formulier link toegevoegd aan admin dashboard
- Fix: Audit log werkt nu correct op alle servers

## v2.0.16 — 2026-03-23

- Verbetering: Filters blijven bewaard na opslaan in medewerkers- en gebruikersbeheer
- Verbetering: Filterbalk kleurt groen als er een filter actief is
- Fix: Paginas in admin beheer laden altijd vers na een wijziging — geen Ctrl+R meer nodig
- Fix: Update banner op dashboard blijft weg na wegklikken — ook na herladen
- Fix: Versienummer in footer van dashboard klopt nu altijd

## v2.0.15 — 2026-03-22

- Verbetering: PNG badge export volledig herschreven naar client-side Canvas — werkt nu op alle hosting omgevingen
- Fix: QR code en barcode staan niet meer over elkaar heen op de badge
- Fix: Logo wordt nu correct weergegeven op de badge header
- Verbetering: Tekst en profielfoto op badge zijn groter en beter leesbaar
- Fix: changelog_url blijft bewaard bij elke nieuwe update build

## v2.0.14 — 2026-03-22

- Fix: PNG badge export ZIP was leeg — tijdelijke bestanden worden nu correct opgeruimd na ZIP aanmaken

## v2.0.13 — 2026-03-22

- Bugfix: Uitgeschakelde Export als PNG knop ingeschakeld

## v2.0.12 — 2026-03-20

- Fix: Admin paginas worden niet meer gecached door de browser — geen Ctrl+R meer nodig na wijzigingen
- Nieuw: Badge export als PNG — individuele badge afbeeldingen per medewerker in ZIP bestand met QR/barcode

## v2.0.11 — 2026-03-20

- Fix: Fatale PHP fouten door dubbele functiedeclaraties in auth.php opgelost

## v2.0.10 — 2026-03-19

- Fix: HTTP 500 op users_manage en employees_manage opgelost — migraties draaien nu automatisch op alle adminpaginas

## v2.0.9 — 2026-03-19

- Fix: Fatale PHP fout in db.php opgelost waardoor de volledige site onbereikbaar was na de PWA sessie-fix

## v2.0.6 — 2026-03-18

- Gebruikersgroepen toegevoegd in gebruikersbeheer — admins kunnen gebruikers indelen in groepen per locatie

## v2.0.5 — 2026-03-16

- Fix: BHV Overzicht sluitknop toegevoegd voor kiosk mode gebruik

## v2.0.4 — 2026-03-16

- Kleine aanpassingen in update bestanden

## v2.0.3 — 2026-03-16

- Cache probleem gefixt
- Changelog bestand opnieuw aangemaakt met automatische koppeling

## v2.0.2 — 2026-03-16

- Fix: Sluitknop toegevoegd aan BHV overzicht voor kiosk modus
- Fix: BHV footer-knop gewijzigd van link naar popup-venster
- Fix: CSS footer-btn genormaliseerd voor button-elementen

## v2.0.0 — 2026-03-09

- Nieuw: Licentiesysteem met Starter, Professional en Business tiers
- Nieuw: 8-staps webinstaller met EULA-acceptatie en licentiesleutelvalidatie
- Nieuw: Automatisch updatecontrolesysteem via admin.peopledisplay.nl
- Nieuw: Bezoekersbeheer met e-mailmeldingen en token-gebaseerde in-/uitcheck
- Nieuw: Kiosk-modus met token-gebaseerde aanmelding
- Nieuw: Auditlog voor alle statuswijzigingen van medewerkers
- Nieuw: CSV import/export voor medewerkers
- Nieuw: Badge- en ID-kaartgeneratie (PDF via TCPDF)
- Nieuw: WiFi auto-inchecken op basis van IP-bereik
- Nieuw: PWA-ondersteuning — installeerbaar als app op mobiel/tablet
- Nieuw: Presentatiemodus met automatische start Google Slides
- Nieuw: Rol-gebaseerde toegang (superadmin, admin, gebruiker)
- Fix: Statusupdates blijven nu bewaard na paginanavigatie
- Fix: PHP-waarschuwingen corrumpeerden geen API JSON-antwoorden meer
- Fix: UI-kaarten bevriezen niet meer na statusupdate
- Fix: Auditlog HTTP 500 opgelost (created_at kolom)
- Fix: Redirect-loop op dashboard opgelost

## v1.0 — 2025-01-01

- Eerste release: basis medewerker IN/UIT registratie
- Beheerpaneel met meerdere locaties
- Initiele implementatie op Strato hosting

