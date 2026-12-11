# Fraktberäkning Woo (GENIO-FRAKT) 2.0

Eget WooCommerce-fraktsätt, **Genio Frakt**, som räknar frakt per fraktklass.

## Beräkning (kombinationsorder)

- Varje klass har ett **startpris** (första vara) och ett **styckpris** (följande vara).
- Vid blandade klasser debiteras **den dyraste klassens startpris en gång**. Alla övriga varor kostar **sitt eget styckpris**.
- Klasser markerade **Skickas separat** (t.ex. långgods/pall) får alltid eget startpris.
- Totalen kapas vid **Max fraktkostnad** (0 = inget tak).
- Priserna anges **inkl. moms**. Momsen räknas ut baklänges med WooCommerce fraktmomssats.

Exempel med standardpriserna (FK1 79/19, FK2 129/29, FK3 179/39, FK4 249/0, tak 249):

| Kundvagn | Frakt |
|---|---|
| 1×FK2 + 1×FK1 | 129 + 19 = 148 |
| 1×FK3 + 2×FK1 | 179 + 19 + 19 = 217 |
| FK4 + valfritt | 249 (tak) |

## Fraktklass per produkt

1. **Lås fraktklass** (kryssruta under Frakt på produkten): rörs aldrig automatiskt.
2. **Kategorimatchning** (WooCommerce → Genio Frakt → Kategorimatchning): underkategorier ärver från närmaste mappade förälder. Har produkten flera kategorier vinner den dyraste klassen.
3. Ingen matchning: befintlig klass lämnas orörd.
4. I kassan: saknar varan giltig klass används **reservklassen** (standard: dyraste aktiva klassen). En vara blir aldrig fraktfri av misstag.

Klassen sätts när en produkt sparas, när dess kategorier ändras (även via synk) och i bakgrunden (Action Scheduler) när mappningen sparas.
Fliken **Rapport** listar produkter som saknar aktiv klass.

## För utvecklare

Filtret `genio_frakt_cart_item_class` väljer fraktklass per varukorgsrad, t.ex. en egen klass för prenumerationer:

```php
add_filter('genio_frakt_cart_item_class', function ($slug, $cart_item, $package) {
    // $package['recurring_cart_key'] finns när WooCommerce Subscriptions räknar återkommande frakt.
    return $slug;
}, 10, 3);
```

Klassen måste vara aktiv under WooCommerce → Genio Frakt.

## Ändringar

- **2.0.2** – Varning på sidan Genio Frakt (och i WooCommerce-loggen `genio-frakt`) när ingen momssats har kryssrutan "Frakt", vilket gör att frakten får 0 % moms.
- **2.0.1** – Tar bort varningen `Undefined array key "line_total"` när ett annat tillägg begär frakt direkt efter "köp" i produktlistan. Nytt filter `genio_frakt_cart_item_class`.
- **2.0.0** – Eget fraktsätt, kategorimatchning, priser inkl. moms.

## Installation / uppgradering från 1.x

1. Installera/uppdatera pluginet. Priserna från 1.x migreras automatiskt.
2. **WooCommerce → Inställningar → Frakt → [zon]**: lägg till fraktsättet *Genio Frakt* och ta bort eller avaktivera det gamla fraktsättet (t.ex. Fast pris) som 1.x skrev över.
3. Lägg till *Hämta själv* (Local pickup) i samma zon om kunden ska kunna hämta.
4. **WooCommerce → Genio Frakt**: kontrollera priser, mappa kategorier och kör omklassning.

## Ny version

1. Höj `Version:` i pluginhuvudet och `GENIO_FRAKT_VERSION` i `fraktberakning-woo/fraktberakning-woo.php` i en pull request. CI kör tester och kontrollerar att versionsnumren matchar.
2. När den mergas till `main` kör GitHub Action **Release** testerna, hämtar Plugin Update Checker (låst version), bygger `fraktberakning-woo.zip` och skapar releasen `v<version>` automatiskt. Samma version släpps aldrig två gånger.
3. Den kan också startas för hand under Actions > Release > Run workflow.
4. WordPress visar uppdateringen under Tillägg.

Tester: `php tests/test-calculator.php`
