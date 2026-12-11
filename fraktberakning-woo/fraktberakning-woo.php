<?php
/**
 * Plugin Name: Fraktberäkning Woo (Genio Frakt)
 * Description: Eget WooCommerce-fraktsätt med fraktklasser (första/följande vara), dominerande klass vid kombinationsorder, maxtak, priser inkl. moms och automatisk klassning via produktkategorier. Auto-uppdatering via GitHub.
 * Version: 2.0.2
 * Author: Genio Reklambyrå
 * License: GPL2
 * Update URI: https://github.com/fredrik-svg/GENIO-FRAKT/
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 7.0
 * Text Domain: fraktberakning-woo
 */

defined('ABSPATH') || exit;

define('GENIO_FRAKT_VERSION', '2.0.2');
define('GENIO_FRAKT_FILE', __FILE__);
define('GENIO_FRAKT_DIR', __DIR__);

// ======= Plugin Update Checker (läggs i vendor/ av release-workflowet) =======
$genio_frakt_puc = __DIR__ . '/vendor/yahnis-elsts/plugin-update-checker/plugin-update-checker.php';
if (file_exists($genio_frakt_puc)) {
    require_once $genio_frakt_puc;
    $genio_frakt_factory = class_exists('\YahnisElsts\PluginUpdateChecker\v5\PucFactory')
        ? '\YahnisElsts\PluginUpdateChecker\v5\PucFactory'
        : (class_exists('Puc_v4_Factory') ? 'Puc_v4_Factory' : null);
    if ($genio_frakt_factory) {
        $genio_frakt_updater = $genio_frakt_factory::buildUpdateChecker(
            'https://github.com/fredrik-svg/GENIO-FRAKT/',
            __FILE__,
            'fraktberakning-woo'
        );
        $genio_frakt_updater->setBranch('main');
        // Hämta zip från GitHub Releases (byggd med PUC inkluderad) i stället för källkoden.
        if (method_exists($genio_frakt_updater, 'getVcsApi')) {
            $genio_frakt_updater->getVcsApi()->enableReleaseAssets();
        }
    }
}

// HPOS + blockkassa: pluginet rör inga ordrar och använder standard-fraktsätt.
add_action('before_woocommerce_init', function () {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

add_action('plugins_loaded', function () {
    if (!class_exists('WooCommerce')) {
        return;
    }

    require_once GENIO_FRAKT_DIR . '/includes/class-calculator.php';
    require_once GENIO_FRAKT_DIR . '/includes/class-settings.php';
    require_once GENIO_FRAKT_DIR . '/includes/class-classifier.php';

    add_action('init', ['Genio_Frakt_Settings', 'maybe_migrate'], 20);
    Genio_Frakt_Classifier::init();

    // En ny rad i varukorgen saknar radtotaler tills WooCommerce räknat om korgen. Begär ett annat
    // tillägg frakt innan dess (t.ex. vid "köp" i produktlistan) ger WooCommerce varningen
    // 'Undefined array key "line_total"'. Startvärden tas bort när totalerna räknas.
    add_filter('woocommerce_add_cart_item', function ($cart_item) {
        if (!is_array($cart_item)) {
            return $cart_item;
        }
        return $cart_item + [
            'line_tax_data'     => ['subtotal' => [], 'total' => []],
            'line_subtotal'     => 0,
            'line_subtotal_tax' => 0,
            'line_total'        => 0,
            'line_tax'          => 0,
        ];
    }, 1);

    add_action('woocommerce_shipping_init', function () {
        require_once GENIO_FRAKT_DIR . '/includes/class-shipping-method.php';
    });
    add_filter('woocommerce_shipping_methods', function ($methods) {
        $methods['genio_frakt'] = 'Genio_Frakt_Shipping_Method';
        return $methods;
    });

    if (is_admin()) {
        require_once GENIO_FRAKT_DIR . '/includes/class-admin.php';
        Genio_Frakt_Admin::init();
    }
});
