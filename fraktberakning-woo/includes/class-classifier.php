<?php
/**
 * Matchar produkter mot fraktklasser via produktkategorier.
 *
 * Prioritet:
 *  1. Låst produkt (meta _genio_frakt_locked = yes) – rörs aldrig automatiskt.
 *  2. Kategorimatchning – närmaste mappade kategori uppåt i trädet. Har produkten flera
 *     kategorier vinner den dyraste klassen (så att frakten aldrig blir för låg).
 *  3. Ingen träff – befintlig klass lämnas orörd (t.ex. manuellt satt).
 *  4. Vid beräkning i kassan: saknar varan giltig klass används reservklassen.
 *
 * Klassen sparas som vanlig WooCommerce-fraktklass när produkten sparas/synkas, så kassan
 * bara behöver läsa den.
 */

defined('ABSPATH') || exit;

class Genio_Frakt_Classifier {

    const META_LOCK   = '_genio_frakt_locked';
    const BATCH_HOOK  = 'genio_frakt_reclassify_batch';
    const BATCH_GROUP = 'genio-frakt';
    const BATCH_SIZE  = 200;
    const STATUS_OPT  = 'genio_frakt_reclassify_status';

    /** @var bool Förhindrar att vår egen termändring triggar omklassning. */
    private static $busy = false;

    public static function init() {
        add_action('woocommerce_new_product', [__CLASS__, 'on_product_saved'], 20, 2);
        add_action('woocommerce_update_product', [__CLASS__, 'on_product_saved'], 20, 2);
        // Fångar synkar som sätter kategorier direkt med wp_set_object_terms utan WC-save.
        add_action('set_object_terms', [__CLASS__, 'on_terms_set'], 20, 4);
        add_action(self::BATCH_HOOK, [__CLASS__, 'run_batch'], 10, 1);
    }

    public static function on_product_saved($product_id, $product = null) {
        if ($product instanceof WC_Product && $product->get_meta(self::META_LOCK) === 'yes') {
            return;
        }
        self::apply((int) $product_id);
    }

    public static function on_terms_set($object_id, $terms, $tt_ids, $taxonomy) {
        if ($taxonomy !== 'product_cat' || get_post_type($object_id) !== 'product') {
            return;
        }
        self::apply((int) $object_id);
    }

    public static function is_locked($product_id) {
        // Pågående spara i produktredigeraren: formulärets värde gäller (meta är inte sparad än).
        if (is_admin() && isset($_POST['woocommerce_meta_nonce'], $_POST['post_ID']) && (int) $_POST['post_ID'] === (int) $product_id) {
            return isset($_POST[self::META_LOCK]);
        }
        return get_post_meta($product_id, self::META_LOCK, true) === 'yes';
    }

    /**
     * Klass enligt kategorimappningen, eller null om ingen kategori är mappad.
     *
     * @param int $product_id Huvudprodukt (inte variation).
     */
    public static function resolve_from_categories($product_id) {
        $settings = Genio_Frakt_Settings::get();
        $map      = $settings['category_map'];
        if (empty($map)) {
            return null;
        }
        $classes = Genio_Frakt_Settings::get_classes();
        $term_ids = function_exists('wc_get_product_term_ids')
            ? wc_get_product_term_ids($product_id, 'product_cat')
            : wp_get_post_terms($product_id, 'product_cat', ['fields' => 'ids']);

        $best = null;
        foreach ((array) $term_ids as $term_id) {
            $slug = self::nearest_mapped($term_id, $map);
            if ($slug === null || !isset($classes[$slug])) {
                continue;
            }
            if ($best === null || Genio_Frakt_Calculator::compare($classes[$slug], $classes[$best], $slug, $best) > 0) {
                $best = $slug;
            }
        }
        return $best;
    }

    /**
     * Går uppåt i kategoriträdet tills en mappad kategori hittas.
     */
    private static function nearest_mapped($term_id, array $map) {
        $chain = array_merge([(int) $term_id], array_map('intval', get_ancestors((int) $term_id, 'product_cat', 'taxonomy')));
        foreach ($chain as $id) {
            if (!empty($map[$id])) {
                return (string) $map[$id];
            }
        }
        return null;
    }

    /**
     * Sätter fraktklass på produkten enligt reglerna.
     *
     * @return bool true om klassen ändrades.
     */
    public static function apply($product_id) {
        if (self::$busy || $product_id <= 0 || get_post_type($product_id) !== 'product') {
            return false;
        }
        if (self::is_locked($product_id)) {
            return false;
        }
        $slug = self::resolve_from_categories($product_id);
        if ($slug === null) {
            return false;
        }

        $current = wp_get_object_terms($product_id, Genio_Frakt_Settings::TAXONOMY, ['fields' => 'slugs']);
        if (!is_wp_error($current) && count($current) === 1 && $current[0] === $slug) {
            return false;
        }

        self::$busy = true;
        $result     = wp_set_object_terms($product_id, $slug, Genio_Frakt_Settings::TAXONOMY, false);
        self::$busy = false;

        if (is_wp_error($result)) {
            return false;
        }
        if (function_exists('wc_delete_product_transients')) {
            wc_delete_product_transients($product_id);
        }
        return true;
    }

    // ===== Batch-omklassning via Action Scheduler =====

    public static function schedule_full_run() {
        if (!function_exists('as_enqueue_async_action')) {
            return false;
        }
        as_unschedule_all_actions(self::BATCH_HOOK, null, self::BATCH_GROUP);
        update_option(self::STATUS_OPT, [
            'running'   => true,
            'processed' => 0,
            'changed'   => 0,
            'started'   => time(),
            'finished'  => 0,
        ], false);
        as_enqueue_async_action(self::BATCH_HOOK, ['after_id' => 0], self::BATCH_GROUP);
        return true;
    }

    public static function run_batch($after_id = 0) {
        global $wpdb;
        $after_id = (int) $after_id;

        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts}
             WHERE post_type = 'product' AND post_status NOT IN ('trash','auto-draft') AND ID > %d
             ORDER BY ID ASC LIMIT %d",
            $after_id,
            self::BATCH_SIZE
        ));

        $status = get_option(self::STATUS_OPT, []);
        $status = wp_parse_args(is_array($status) ? $status : [], ['processed' => 0, 'changed' => 0]);

        foreach ($ids as $id) {
            if (self::apply((int) $id)) {
                $status['changed']++;
            }
            $status['processed']++;
        }

        if (count($ids) === self::BATCH_SIZE) {
            as_enqueue_async_action(self::BATCH_HOOK, ['after_id' => (int) end($ids)], self::BATCH_GROUP);
        } else {
            $status['running']  = false;
            $status['finished'] = time();
            Genio_Frakt_Settings::flush_shipping_cache();
        }
        update_option(self::STATUS_OPT, $status, false);
    }

    public static function get_status() {
        $s = get_option(self::STATUS_OPT, []);
        return is_array($s) ? $s : [];
    }
}
