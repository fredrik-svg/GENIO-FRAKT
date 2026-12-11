<?php
/**
 * Ren fraktberäkning utan WordPress-beroenden (testbar fristående).
 *
 * Modell "B":
 *  - Kombinerbara klasser: den klass med högst startpris ("dominerande") debiteras sitt
 *    startpris en gång. Alla övriga varor – oavsett klass – kostar sitt eget styckpris.
 *  - Klasser markerade "skickas separat" debiteras alltid eget startpris + styckpris.
 *  - Summan kapas vid maxbeloppet (0 = inget tak).
 *
 * Alla belopp är bruttobelopp (inkl. moms) – momsuppdelning görs i fraktsättet.
 */

defined('ABSPATH') || defined('GENIO_FRAKT_TESTING') || exit;

class Genio_Frakt_Calculator {

    /**
     * @param array $lines   [ 'klass-slug' => antal, ... ]
     * @param array $classes [ 'klass-slug' => ['first' => float, 'additional' => float, 'separate' => bool, 'enabled' => bool], ... ]
     * @param float $max_total Tak för total fraktkostnad, 0 = inget tak.
     * @return array ['cost' => float, 'lead' => ?string, 'breakdown' => array]
     */
    public static function calculate(array $lines, array $classes, $max_total = 0.0) {
        $combined  = [];
        $separate  = [];
        $breakdown = [];

        foreach ($lines as $slug => $qty) {
            $qty = (int) $qty;
            if ($qty < 1 || !isset($classes[$slug]) || empty($classes[$slug]['enabled'])) {
                continue;
            }
            if (!empty($classes[$slug]['separate'])) {
                $separate[$slug] = $qty;
            } else {
                $combined[$slug] = $qty;
            }
        }

        $cost = 0.0;

        // Separata sändningar.
        foreach ($separate as $slug => $qty) {
            $c     = $classes[$slug];
            $line  = (float) $c['first'] + ($qty - 1) * (float) $c['additional'];
            $cost += $line;
            $breakdown[] = ['class' => $slug, 'qty' => $qty, 'type' => 'separate', 'cost' => $line];
        }

        // Kombinerade: hitta dominerande klass (högst startpris, därefter högst styckpris, därefter slug).
        $lead = null;
        foreach ($combined as $slug => $qty) {
            if ($lead === null || self::compare($classes[$slug], $classes[$lead], $slug, $lead) > 0) {
                $lead = $slug;
            }
        }

        if ($lead !== null) {
            $cost       += (float) $classes[$lead]['first'];
            $breakdown[] = ['class' => $lead, 'qty' => 1, 'type' => 'first', 'cost' => (float) $classes[$lead]['first']];

            foreach ($combined as $slug => $qty) {
                $extra = $qty - ($slug === $lead ? 1 : 0);
                if ($extra < 1) {
                    continue;
                }
                $line  = $extra * (float) $classes[$slug]['additional'];
                $cost += $line;
                $breakdown[] = ['class' => $slug, 'qty' => $extra, 'type' => 'additional', 'cost' => $line];
            }
        }

        $max_total = (float) $max_total;
        $capped    = false;
        if ($max_total > 0 && $cost > $max_total) {
            $cost   = $max_total;
            $capped = true;
        }

        return [
            'cost'      => round($cost, 2),
            'lead'      => $lead,
            'capped'    => $capped,
            'breakdown' => $breakdown,
        ];
    }

    /**
     * Jämför två klasser för att avgöra vilken som dominerar. >0 om $a dominerar.
     */
    public static function compare(array $a, array $b, $slug_a = '', $slug_b = '') {
        $fa = (float) $a['first'];
        $fb = (float) $b['first'];
        if ($fa !== $fb) {
            return $fa > $fb ? 1 : -1;
        }
        $aa = (float) $a['additional'];
        $ab = (float) $b['additional'];
        if ($aa !== $ab) {
            return $aa > $ab ? 1 : -1;
        }
        return strcmp((string) $slug_b, (string) $slug_a); // deterministiskt
    }
}
