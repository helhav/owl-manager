# Owl Manager

WordPress-plugin för tävlingsanmälan i tyngdlyftning. Föreningar anmäler lyftare och domare till tävlingar och serieomgångar, betalar via WooCommerce och kan rätta sin anmälan tills arrangören låser den. Allt exporteras till en registreringsfil som går rakt in i OWLCMS.

## Funktioner

- Flera tävlingar öppna samtidigt, t.ex. hela serien för förbokning.
- Per tävling: typ, viktläge (viktklasser, ingen viktklass, ungdom, får väga över), pris per lyftare, sista anmälningsdag, maxantal och domarrabatt. Arrangören öppnar och låser ändringar själv, och anmälan stängs automatiskt vid midnatt (sajtens tidszon) efter sista anmälningsdagen. Föreningarna kan fortfarande se sin anmälan och betala det som redan är anmält.
- Föreningen loggar in, kryssar i vilka lag den betalat för och anmäler lyftare med licensnummer, startvikter, tävlingspers och coach.
- Licensnumret slås upp i STF:s licenslista medan man skriver. Utan licens går det att kryssa i "Licens beställd", lyftaren flaggas då.
- Domare anmäls kostnadsfritt och kontrolleras mot domarregistret. Lyftare som också dömer kan ge rabatt.
- Betalda platser: föreningen kan byta lyftare inom sina platser och köpa till fler i efterhand.
- Klubblogga laddas upp i föreningsprofilen och exporteras som zip för OWLCMS mapp `local/flags`.
- Länk till en WhatsApp-grupp som föreningarna uppmanas gå med i, allmän eller per tävling.
- Körschema per tävling: grupper med invägnings- och starttider, klovare per förening och domarschema med roller per grupp. Föreningarna ser sina grupper och pass under Mina anmälningar när körschemat är publicerat.
- Mall per tävlingstyp: kryssa i "Spara som mall" på en tävling, så får nästa tävling av samma typ samma pris, plats, viktklasser och körschemainställningar.
- Lagtyper, tävlingstyper, viktklasser och kopplingen förening–distrikt ändras under Inställningar.

## Installation

1. Lägg mappen `owl-manager/` i `wp-content/plugins/` och aktivera pluginet.
2. Skapa en sida med kortkoden `[owl_tavlingar]` och välj den under Tävlingsanmälan → Inställningar.
3. Läs in `tavlingslicens_ÅÅÅÅ.xlsx` från STF under Tävlingsanmälan → Licenser och domare.
4. Aktivera WooCommerce och en betalmetod, t.ex. WooPayments, om tävlingarna kostar pengar. Föreningarna hittar då sina anmälningar under Mitt konto → Mina anmälningar. Utan WooCommerce kan sidan `[owl_mina_anmalningar]` användas.

## Export till OWLCMS

Knappen Ladda ner OWLCMS-fil på tävlingen ger en Excelfil i samma format som OWLCMS egen registreringsfil. Läs in den via Förbered tävling → Ladda upp en ifylld registreringsfil. Filen är provläst i OWLCMS 68.0.5.

| Kolumn | Innehåll |
|---|---|
| Membership # | Licensnummer, eller `INGEN LICENS` |
| Category | Viktklass, t.ex. `69` eller `+110` (tomt när tävlingen saknar viktklass, t.ex. serien) |
| Entry Total | Startvikt ryck + stöt |
| Best Snatch / Best Clean & Jerk / Best Total | Tävlingspers |
| Snatch decl. / C&J decl. | Startvikter |
| Additional Info 1 | `LICENS BESTÄLLD` och domarnummer |
| Additional Info 2 | Distrikt |
| Extra/Invited | `true` för utom tävlan och lyftare utan licens |

## Körschema

Under Tävlingsanmälan → Körschema väljer man tävling och fyller i när första gruppen startar.

- **Föreslå grupper** delar in lyftarna per kön efter anmäld total, lägst först, i jämnt stora grupper (F1, M1, F2 ...). Tiderna räknas fram från första defileringen och antal lyftare. Varje grupp har defilering, och tävlingen startar 10 minuter senare (ställbart). Från en grupps start till nästa grupps start går antal lyftare × minuter per lyftare (normalt 9), där paus och defilering ingår. Invägningen räknas från tävlingsstarten, och starttiden i OWLCMS-filen är tävlingsstarten. Startlistan och Excel-filen visar både defilering och start som cirka-tider. Allt går att ändra för hand efteråt, och sparade tider skrivs bara över med Räkna om tider.
- **Föreslå klovare** fördelar klovarpassen jämnt mellan föreningarna. Helst klovar en förening efter att den tävlat, annars med minst en grupp emellan före sin egen. Gruppen direkt före den egna och den egna gruppen tas bara om inget annat finns. Föreningar med många lyftare sent klovar i början. Klovartabellen visar hur många lyftare varje förening har i varje grupp.
- **Föreslå domare** fyller tomma roller bland anmälda domare och lyftare med domarnummer. Ingen dömer en grupp där hen lyfter, ingen har två roller vid flaket i samma grupp och huvuddomaren tas från högsta domarkategorin (K1, K2, F, D). Grupper med samma invägningstid får samma invägningsdomare.

OWLCMS-filen får då ett andra blad, Sessions, med grupper, tider och funktionärer i OWLCMS egna kolumner, och lyftarna får sin grupp i kolumnen Session. Provläst i OWLCMS 68.0.5: grupper, tider, domare och gruppindelning kommer in. Körschemat kan också laddas ner som Excel med flikarna Körschema, Domare, Klovare, Lyftare och Kontakter.

## Dubbelanmälan

En lyftare kan bara vara anmäld en gång per tävling. Försöker en annan anmälan lägga till samma person stoppas den med ett besked om vilken förening och vem som redan har anmält lyftaren. Lyftare känns igen på licensnummer, och utan licens på namn och födelseår. Domare känns igen på domarnummer, även lyftare som dömer. Flera konton från samma förening går bra så länge de anmäler olika personer. Arrangören stoppas inte, och under Anmälda > Lyftare märks dubbletter med "Dubblett, anmäld även av …".

## Verifikat för bokföringen

Under Anmälda finns knappen Verifikat för bokföringen. Den ger en Excel-fil per tävling med tre blad: Verifikat (intäkt, återbetalt, avgift till Stripe och netto, totalt och per konto), Betalningar (en rad per order med datum, ordernummer, förening, antal lyftare, inbetalt, avgift, netto, betalsätt, konto och fakturerat belopp) och Per förening (anmälda lyftare, betalda platser, obetalda och betalt belopp). Intäkten är det som faktiskt kom in, så en plusgirofaktura som betalats med fel belopp räknas med det inbetalda och flaggas. Konton: Stripe (förbundets konto), WooPayments (Stripe) och Plusgiro (Nordea). Avgiften hämtas från betalväxeln på varje order. Kolumnen Tävlade fylls i för hand efter tävlingen.

Med Mejla verifikat skickas samma fil som bilaga. Skriv en adress, till exempel kassörens, och låt Spara adressen till nästa gång vara ikryssad. Nästa gång räcker det att kryssa i den sparade adressen. Glöm markerade tar bort sparade adresser.

Rullgardinen med tävlingar under Anmälda visar öppna tävlingar först, närmast i tid överst. Sedan kommer låsta, dolda och till sist avslutade. Sidan öppnas på den närmaste öppna tävlingen.

## Faktura via Stripe

Föreningar kan välja Faktura i kassan i stället för kort. Fakturan skapas i förbundets eget Stripe-konto och skickas av Stripe med förbundets logga. Ordern ligger som Väntar tills fakturan är betald. Då meddelar Stripe sajten och anmälan får sina betalda platser automatiskt. Stripes avgift kommer med i verifikatet.

Förfallodagen är betaltiden från anmälan, inställd per tävling (standard 10 dagar), men aldrig senare än sista anmälningsdag. Obetalda fakturor syns under Anmälda > Föreningar med förfallodag och en länk för att skicka fakturan igen. Föreningen ser fakturan under Mina anmälningar. Platser som redan ligger på en obetald faktura faktureras inte igen när föreningen ändrar sin anmälan.

Inställningar: WooCommerce > Inställningar > Betalningar > Faktura (Stripe). Fyll i en hemlig nyckel från Stripe och signeringsnyckeln för en webhook till `/wp-json/owlm/v1/stripe` med händelserna invoice.paid, invoice.voided och invoice.marked_uncollectible. Betalsättet visas bara när varukorgen bara innehåller tävlingsanmälningar.

## Mejl till anmälda föreningar

Under Anmälda finns fliken Skicka mejl. Där väljer du vilka föreningar som ska få mejlet, alla är förvalda, och skriver ämne och meddelande. Varje förening får ett eget mejl till kontaktpersonen och kontot som anmälde, så ingen ser de andras adresser. {förening}, {kontaktperson}, {tävling} och {antal} byts mot rätt uppgifter. Svar går till sajtens e-postadress. Skickade mejl listas under formuläret. I testläget sparas mejlen i stället för att skickas.

## Föreningskonton

Föreningen loggar in eller skapar konto direkt på anmälningssidan. Förening är obligatorisk och väljs ur listan under Föreningar och distrikt i inställningarna, med "Annan förening" som reserv. Stavningen rättas till listans namn, utan att gå via wp-login eller WooCommerce. Inloggad ser man en rad överst med Mina anmälningar och Logga ut. Mina anmälningar finns på anmälningssidan med `?owlm_mina=1`.

Varje gång en anmälan sparas får föreningen ett mejl med lyftarna och en länk tillbaka till anmälan. Båda delarna går att slå av under Owl Manager → Inställningar. Inloggning har en spärr per IP och kontoskapandet en dold fälla för robotar.

## STF:s licensfiler

Både tävlingslicenserna och domarlicenserna kan laddas upp precis som STF skickar dem, under Register. Från tävlingslicenserna hämtas distriktet för varje lyftare, och föreningar som saknas i föreningslistan läggs till. Domarfilen i OWLCMS-format läses med namn, domarnummer, nivå, förening och distrikt.

## Sök lyftare i licenslistan

Varje ny lyftare i formuläret har en sökruta. Man skriver minst tre bokstäver av namnet och kan filtrera på förening, som är förvald på den egna. Väljer man en träff fylls licensnummer, namn, kön, födelsedatum och förening i. Träfflistan visar bara födelseår, högst tio träffar och har en spärr mot för många sökningar. Utan träff visas en uppmaning att ansöka om licens och knappen Fyll i för hand, som kryssar i Licens beställd.

Domare som föreningen anmäler har samma sökruta mot domarregistret. Där söker man på förnamn, efternamn eller förening, och en träff fyller i domarnummer och namn. Om en lista inte är inläst säger sökrutan det tydligt.

## Anmälda

Sidan Anmälda har tre flikar per tävling. Föreningar visar kontaktuppgifter, lag och betalning. Lyftare och Domare listar alla med förening och har Ändra, Ta bort och Lägg till. Arrangören kan lägga in lyftare och domare åt en förening som inte har anmält sig själv. Lyftare kan hämta sina uppgifter från licenslistan, på licensnummer eller namn och födelsedatum, och knappen Kontrollera alla mot licenslistan sätter Licens OK på alla som finns där. En borttagen lyftare lämnar sin betalda plats kvar hos föreningen.

## Ta bort anmälningar

Under Anmälda > Föreningar kan arrangören ta bort en förenings hela anmälan, en i taget via Ta bort anmälan eller flera på en gång med kryssrutorna. Lyftarna och domarna i anmälan tas bort. Betalningar i WooCommerce rörs inte och återbetalas där vid behov.

## Föreningskonton

Under Owl → Föreningskonton finns alla konton som föreningar har skapat, med förening, e-post, när kontot skapades och vilka anmälningar det har. Markera ett eller flera konton och tryck Ta bort. Kontot försvinner tillsammans med alla sina anmälningar, lyftare och domare. Administratörer och ditt eget konto kan inte tas bort här. Ordrar i WooCommerce ligger kvar.

## Lyftare som också dömer

När en förening väljer en lyftare som finns i domarregistret, med samma namn och samma förening, kommer en blå ruta med frågan om personen ska döma. Svarar föreningen ja fylls domarnumret i. Både lyftare som dömer och anmälda domare väljer Hela dagen, Bara förmiddag eller Bara eftermiddag, och domare kan lägga till en kommentar om tiden.

Körschemat följer valet. Förmiddag är grupper som startar före ett klockslag som ställs in per tävling, normalt 12.00. En domare som lyfter dömer aldrig sin egen grupp och normalt inte heller gruppen före. Gruppen direkt efter den egna går bra. Ingen får två pass som överlappar i tid. Invägningen räknas som ett pass på en timme (ställbart), och en grupp räknas från defileringen tills nästa grupp defilerar. En domare som tävlar får inte heller väga in medan hen själv vägs in eller lyfter. Grupper med samma invägningstid delar invägningspasset. Finns ingen ledig domare lämnas rollen tom och sidan säger hur många som är tomma. Krockar som skrivs in för hand blir röda och visas som varning. Det går att stänga av under körschemats inställningar.

## Tävlings-PB och senaste startvikter

PB i ryck, stöt och total hämtas från STF:s resultatportal (tavling.tyngdlyftning.com) med knappen Hämta PB och senaste startvikter, per lyftare eller för alla. Lyftaren hittas på licensnummer, annars på namn och födelseår. Ett lägre PB i anmälan skrivs över, ett högre lämnas. Under startvikterna visas öppningsförsöken från lyftarens senaste tävling, med namn och datum, och Använd fyller i dem. Under Anmälda finns knappen Hämta tävlings-PB från resultatportalen för hela tävlingen. Portalens adress går att ändra under Inställningar. Svaren sparas några timmar och senaste lyftarlistan finns kvar om portalen inte svarar.

## Översikt över anmälda

Listan över anmälda (knappen Anmälda på tävlingen) visar antal per förening och lyftarna per kön, sorterade på anmäld total, med startvikter och tävlings-PB. Födelseår och kontaktuppgifter visas inte. Listan sorteras på total, ryck, stöt, förening eller namn. Sorterad på startvikt byter raderna färg var tionde lyftare (antalet ställs in per tävling) som en ungefärlig bild av grupperna. När körschemat är publicerat blir sidan en startlista med en tabell per grupp och tider. Stängs av per tävling under Översikt över anmälda.

## Rekordhållare i översikten

Översikten över anmälda märker lyftare som innehar svenskt rekord (SR) eller distriktsrekord (DR), med kategori, viktklass, vilka lyft samt datum och tävling där rekordet sattes. Rekorden hämtas från STF:s resultatportal (`/api/records`) för senior, junior, ungdom och masters 35–90, i de viktklasser som gäller nu. Distriktsrekord hämtas för lyftarens distrikt från licenslistan, annars föreningens distrikt. Lyftarna matchas mot portalen på licensnummer, annars namn och födelseår. Svaren sparas i 12 timmar och senaste lyckade svar används om portalen inte svarar. Ett svenskt rekord visas inte en gång till som distriktsrekord.

## Max antal lyftare

Varje tävling har en inställning för hur många lyftare som får plats totalt, 0 betyder ingen gräns. Kortet visar hur många platser som är kvar och byter till Fullt när de är slut. Då försvinner knappen Anmäl lyftare för föreningar som inte har anmält. Föreningar som redan anmält kan ändra sina lyftare och ta bort, men inte lägga till fler. Kontrollen görs både i formuläret och när anmälan sparas. Arrangören påverkas inte av gränsen och kan alltid lägga till lyftare under Anmälda. Gränsen följer med i mallen per tävlingstyp. Den gamla inställningen Max lyftare per förening finns kvar.

## Lunch till domarna

Domare och lyftare som dömer väljer lunch och kryssar i allergier när föreningen anmäler dem. Lunchalternativen och allergierna ställer du in per tävling under Lunch till domarna, ett alternativ per rad. Standard är Kyckling, Lax, Vegetariskt och Veganskt, med Gluten och Laktos att kryssa i. Det finns också en ruta för andra allergier. Under Anmälda, fliken Domare, syns antal per lunch och vilka som har allergier. Domarfilen har kolumnerna Lunch och Allergier och ett eget blad Lunch att beställa från.

## Testläge och testtävlingar

Under Owl → Testläge slår du på testläget. Då skickas inga mejl alls från sajten. De sparas i en logg på samma sida så att du ser vad föreningarna och domarna hade fått. En gul ruta i adminfältet visar att testläget är på.


## Genvägar och förhandsgranskning

- **Förhandsgranska** finns på varje tävling: i en ruta till höger när du redigerar, under namnet i tävlingslistan och i WordPress egen förhandsgranskning. Sidan visar kortet och formuläret som föreningarna ser dem när tävlingen är öppen, även om den är dold eller ett utkast. Bara administratörer ser den, och det går inte att spara därifrån.
- **Owl-menyn** i det svarta adminfältet har länkar till anmälningssidan, tävlingarna, Anmälda, Körschema, Register, Inställningar och WooCommerce. Filtret `owlm_shortcuts` kan ändra länkarna.
- **Rutan Tävlingsanmälan** på Adminpanelen visar kommande tävlingar med läge och antal anmälda.

## Test

```
php tests/run.php
```

## Faktura till plusgiro

Betalsättet **Faktura (plusgiro)** (`owlm_plusgiro`) ger föreningen en faktura att betala till förbundets plusgiro. Fakturan ska betalas nästa bankdag (helger och svenska röda dagar räknas inte). Fakturanumret är `ANM-` plus ordernumret, så att det skiljs från kassörens egna nummerserie. Fakturan visas direkt efter köpet, kommer med i orderbekräftelsen och kan skrivas ut eller sparas som PDF.

Pricka av betalningarna under **Tävlingsanmälan › Plusgiro**:

1. Ladda ner kontohändelserna som CSV i Nordea Business.
2. Ladda upp filen. Sajten letar upp `ANM-nummer` i meddelandet och jämför beloppet.
3. Rader där både fakturanummer och belopp stämmer prickas av direkt vid inläsningen. Fel belopp, nummer utan `ANM` och okända nummer visas för granskning och väntar på att du godkänner.
   Har föreningen skrivit fel eller inget nummer väljer du rätt faktura i rullgardinen på raden. Ett förslag med samma belopp och liknande föreningsnamn är förvalt men aldrig förkryssat.
4. Rader som inte gäller anmälningar, till exempel bidrag, tar du bort ur listan. De visas inte igen i senare filer. Ångra under Visa alla.
Betalar en förening flera fakturor på en gång, med alla nummer i meddelandet (till exempel `ANM-12 och 13`), prickas alla av när summan stämmer. Annars väljer du flera fakturor i listan på raden. Beloppet fördelas på fakturorna i tur och ordning.
5. Rött betyder pengar som ska tillbaka: **Betald två gånger** (fakturan var redan betald) och **Makulerad faktura** (anmälan är borttagen). En överbetalning visas under Fel belopp med hur mycket som ska tillbaka. Gör återbetalningen i banken och ta bort raden ur listan.

Under listan över obetalda fakturor finns historiken över betalda plusgirofakturor, med betalningsdag, fakturerat och inbetalt belopp.

Samma fil eller överlappande perioder kan laddas upp igen. Rader som redan är hanterade känns igen och räknas inte två gånger. Utbetalningar hoppas över. Plusgirobetalningar kommer med i verifikatet med betalningsdagen från banken.

Plusgironumret och organisationsnumret fylls i under WooCommerce › Betalningar › Faktura (plusgiro). Organisationsnumret visas under avsändaren på fakturan.

En faktura som betalats på annat sätt markeras som betald för hand i listan över obetalda (datum och belopp). Längst ner på sidan ställs påminnelsen in: ett mejl klockan 07.30 på bankdagar när någon plusgirofaktura har förfallit, dagligen eller första bankdagen i veckan.

## Obetalda anmälningar, återbetalningar och borttagna anmälningar

Mejlet Anmälan sparad säger tydligt om anmälan inte är betald än, hur mycket som saknas och har en betallänk (`?owlm_betala=<anmälan>`) som lägger de obetalda platserna i kassan. Finns en obetald faktura står den i stället, med länk. Mina anmälningar har samma knapp.

Klockan 09.00 varje dag får föreningar med obetalda lyftare en påminnelse: första gången två dagar efter att anmälan sparades, sedan en gång i veckan, högst tre gånger. Bara öppna tävlingar före sista anmälningsdag. Dolda tävlingar, testtävlingar, arrangörens egna anmälningar och anmälningar som sparades innan funktionen installerades påminns aldrig.

Domarrabatten gäller lyftare som har domarnummer. En rabatt som ligger på en obetald faktura kan inte ges en gång till, och den kommer tillbaka om fakturan makuleras eller en betald order återbetalas helt.

När en betald order återbetalas, helt eller delvis, tas motsvarande betalda platser bort från anmälan. När en anmälan tas bort makuleras obetalda ordrar och fakturor för den, så att de inte ligger kvar och utlöser påminnelser.

## Swish via Stripe

Betalsättet Swish (Stripe) skickar föreningen till Stripes betalsida, där Swish-appen öppnas i mobilen och en QR-kod visas på datorn. När betalningen är klar markeras ordern betald, både när föreningen kommer tillbaka till sajten och via webhooken. Återbetalning görs från ordern i WooCommerce.

- Använder nyckeln och webhooken under Faktura (Stripe). Lägg till händelsen `checkout.session.completed` på webhooken.
- Nyckeln behöver även Checkout Sessions (skriva), PaymentIntents (läsa) och Refunds (skriva).
- Swish måste vara öppnat för kontot i Stripe innan betalsättet slås på. Belopp 3–150 000 kr, bara SEK.
