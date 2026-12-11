<?php
/**
 * Inställningar, standardvärden och migrering från 1.x.
 */

defined('ABSPATH') || exit;

class Genio_Frakt_Settings {

    const OPTION     = 'genio_frakt_settings';
    const DB_VERSION = 'genio_frakt_db_version';
    const TAXONOMY   = 'product_shipping_class';

    /** @var array|null */
    private static $cache = null;

    public static function defaults() {
        return [
            'classes'         => [],   // slug => [first, additional, separate, enabled]
            'max_total'       => 249,  // 0 = inget tak
            'fallback_class'  => '',   // '' = dyraste aktiva klassen
            'category_map'    => [],   // product_cat term_id => klass-slug
            'prices_incl_tax' => 1,
        ];
    }

    public static function get() {
        if (self::$cache === null) {
            $stored      = get_option(self::OPTION, []);
            self::$cache = wp_parse_args(is_array($stored) ? $stored : [], self::defaults());
        }
        return self::$cache;
    }

    public static function update(array $settings) {
        $settings    = wp_parse_args($settings, self::defaults());
        update_option(self::OPTION, $settings, true);
        self::$cache = $settings;
        self::flush_shipping_cache();
    }

    /**
     * Aktiva klasser i det format kalkylatorn vill ha. Endast klasser som finns som fraktklass i WooCommerce.
     */
    public static function get_classes() {
        $settings = self::get();
        $out      = [];
        foreach ($settings['classes'] as $slug => $c) {
            if (empty($c['enabled'])) {
                continue;
            }
            $out[$slug] = [
                'first'      => (float) ($c['first'] ?? 0),
                'additional' => (float) ($c['additional'] ?? 0),
                'separate'   => !empty($c['separate']),
                'enabled'    => true,
            ];
        }
        return $out;
    }

    /**
     * Reservklass för varor som saknar giltig klass. Tom inställning = dyraste aktiva klassen,
     * så att en vara aldrig blir fraktfri av misstag.
     */
    public static function get_fallback_class() {
        $classes  = self::get_classes();
        $fallback = self::get()['fallback_class'];
        if ($fallback !== '' && isset($classes[$fallback])) {
            return $fallback;
        }
        $best = null;
        foreach ($classes as $slug => $c) {
            if ($best === null || Genio_Frakt_Calculator::compare($c, $classes[$best], $slug, $best) > 0) {
                $best = $slug;
            }
        }
        return $best;
    }

    /**
     * Tömmer WooCommerce fraktcache så att nya priser slår igenom direkt även i befintliga kundvagnar.
     */
    public static function flush_shipping_cache() {
        if (class_exists('WC_Cache_Helper')) {
            WC_Cache_Helper::get_transient_version('shipping', true);
        }
    }

    /**
     * Körs på init. Migrerar 1.x-inställningar (frakt_fk1_first m.fl.) en gång.
     */
    public static function maybe_migrate() {
        if (version_compare((string) get_option(self::DB_VERSION, '0'), '2.0.0', '>=')) {
            return;
        }
        if (!taxonomy_exists(self::TAXONOMY)) {
            return; // WooCommerce inte laddat ännu.
        }

        if (get_option(self::OPTION) === false) {
            $legacy = [
                1 => [79, 19],
                2 => [129, 29],
                3 => [179, 39],
                4 => [249, 0],
            ];
            $classes = [];
            foreach ($legacy as $i => $def) {
                $slug = 'fk' . $i;
                if (!term_exists($slug, self::TAXONOMY)) {
                    wp_insert_term('FK' . $i, self::TAXONOMY, ['slug' => $slug]);
                }
                $classes[$slug] = [
                    'first'      => (float) get_option('frakt_' . $slug . '_first', $def[0]),
                    'additional' => $i < 4 ? (float) get_option('frakt_' . $slug . '_additional', $def[1]) : 0.0,
                    'separate'   => 0,
                    'enabled'    => 1,
                ];
            }
            $settings              = self::defaults();
            $settings['classes']   = $classes;
            $settings['max_total'] = (float) get_option('frakt_max_total', 249);
            self::update($settings);
        }

        update_option(self::DB_VERSION, GENIO_FRAKT_VERSION, true);
    }
}
