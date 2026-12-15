# Owl Manager

WordPress-plugin för tävlingsanmälan i tyngdlyftning. Föreningar anmäler lyftare och domare till tävlingar och serieomgångar, betalar via WooCommerce och kan rätta sin anmälan tills arrangören låser den. Allt exporteras till en registreringsfil som går rakt in i OWLCMS.

## Funktioner

- Flera tävlingar öppna samtidigt, t.ex. hela serien för förbokning.
- Per tävling: typ, viktläge (viktklasser, klassfast, ungdom, fri invägning), pris per lyftare, sista anmälningsdag, maxantal och domarrabatt. Arrangören öppnar och låser ändringar själv.
- Föreningen loggar in, kryssar i vilka lag den betalat för och anmäler lyftare med licensnummer, startvikter, tävlingspers och coach.
- Licensnumret slås upp i STF:s licenslista medan man skriver. Utan licens går det att kryssa i "Licens beställd", lyftaren flaggas då.
- Domare anmäls kostnadsfritt och kontrolleras mot domarregistret. Lyftare som också dömer kan ge rabatt.
- Betalda platser: föreningen kan byta lyftare inom sina platser och köpa till fler i efterhand.
- Klubblogga laddas upp i föreningsprofilen och exporteras som zip för OWLCMS mapp `local/flags`.
- Frivillig presentation per lyftare: Instagram och låt att lyfta till. Exporteras som speakerlista.
- Länk till en WhatsApp-grupp som föreningarna uppmanas gå med i, allmän eller per tävling.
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
| Category | Viktklass, t.ex. `69` eller `+110` (tomt för klassfasta tävlingar) |
| Entry Total | Startvikt ryck + stöt |
| Best Snatch / Best Clean & Jerk / Best Total | Tävlingspers |
| Snatch decl. / C&J decl. | Startvikter |
| Additional Info 1 | `LICENS BESTÄLLD` och domarnummer |
| Additional Info 2 | Distrikt |
| Extra/Invited | `true` för utom tävlan och lyftare utan licens |

## Test

```
php tests/run.php
```
