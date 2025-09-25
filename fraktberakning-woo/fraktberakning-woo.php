<?php
/**
 * Plugin Name: Fraktberäkning Woo
 * Description: WooCommerce-frakt med fraktklasser FK1–FK4 (första/följande vara) och maxkostnad. Redigerbara priser i admin. Auto-uppdatering via GitHub.
 * Version: 1.3.1
 * Author: FraktOptimering AB
 * License: GPL2
 * Update URI: https://github.com/fredrik-svg/GENIO-FRAKT/
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Text Domain: fraktberakning-woo
 */

defined('ABSPATH') || exit;

if (!defined('FRAKTBERAKNING_WOO_VERSION')) {
    define('FRAKTBERAKNING_WOO_VERSION', '1.3.1');
}

// ======= Plugin Update Checker (PUC) bootstrap =======
// Workflow lägger in PUC via git clone i denna sökväg:
$maybe_puc = __DIR__ . '/vendor/yahnis-elsts/plugin-update-checker/plugin-update-checker.php';
if (file_exists($maybe_puc)) {
    require_once $maybe_puc;
    $updateChecker = Puc_v4_Factory::buildUpdateChecker(
        'https://github.com/fredrik-svg/GENIO-FRAKT/',
        __FILE__,
        'fraktberakning-woo'
    );
    $updateChecker->setBranch('main');
}

// ======= Fraktlogik =======
add_filter('woocommerce_package_rates', 'fraktberakning_woo_anpassad_frakt', 10, 2);

function fraktberakning_woo_anpassad_frakt($rates, $package) {
    $shipping_classes = [
        'fk1' => [
            'first' => floatval(get_option('frakt_fk1_first', 79)),
            'additional' => floatval(get_option('frakt_fk1_additional', 19))
        ],
        'fk2' => [
            'first' => floatval(get_option('frakt_fk2_first', 129)),
            'additional' => floatval(get_option('frakt_fk2_additional', 29))
        ],
        'fk3' => [
            'first' => floatval(get_option('frakt_fk3_first', 179)),
            'additional' => floatval(get_option('frakt_fk3_additional', 39))
        ],
        'fk4' => [
            'first' => floatval(get_option('frakt_fk4_first', 249)),
            'additional' => 0
        ]
    ];

    $class_counts = [];
    $total_shipping_cost = 0;

    foreach ($package['contents'] as $item) {
        if (empty($item['quantity']) || !$item['data']->needs_shipping()) continue;

        $shipping_class = $item['data']->get_shipping_class();
        $shipping_class = strtolower((string)$shipping_class);

        if (!isset($shipping_classes[$shipping_class])) continue;

        if (!isset($class_counts[$shipping_class])) {
            $class_counts[$shipping_class] = 0;
        }

        $class_counts[$shipping_class] += (int)$item['quantity'];
    }

    foreach ($class_counts as $class => $qty) {
        $costs = $shipping_classes[$class];
        if ($qty <= 1 || $costs['additional'] == 0) {
            $total_shipping_cost += $costs['first'];
        } else {
            $total_shipping_cost += $costs['first'] + ($qty - 1) * $costs['additional'];
        }
    }

    $max_cost = floatval(get_option('frakt_max_total', 249));
    $total_shipping_cost = min($total_shipping_cost, $max_cost);

    foreach ($rates as $rate_id => $rate) {
        $rates[$rate_id]->cost = $total_shipping_cost;
        if (!empty($rates[$rate_id]->taxes)) {
            foreach ($rates[$rate_id]->taxes as &$tax) {
                $tax = 0;
            }
        }
    }

    return $rates;
}

// ======= Adminmeny =======
add_action('admin_menu', 'fraktberakning_woo_admin_menu');
function fraktberakning_woo_admin_menu() {
    add_menu_page(
        __('Fraktberäkning Woo', 'fraktberakning-woo'),
        __('Fraktberäkning', 'fraktberakning-woo'),
        'manage_options',
        'fraktberakning-woo',
        'fraktberakning_woo_admin_page',
        'dashicons-cart',
        56
    );
}

// ======= Adminsida =======
function fraktberakning_woo_admin_page() {
    if (isset($_POST['frakt_settings_saved']) && check_admin_referer('frakt_settings_save')) {
        $fields = [
            'frakt_fk1_first','frakt_fk1_additional',
            'frakt_fk2_first','frakt_fk2_additional',
            'frakt_fk3_first','frakt_fk3_additional',
            'frakt_fk4_first',
            'frakt_max_total'
        ];
        foreach ($fields as $key) {
            if (isset($_POST[$key])) {
                update_option($key, floatval(wp_unslash($_POST[$key])));
            }
        }
        echo '<div class="updated"><p>' . esc_html__('Inställningar sparade.', 'fraktberakning-woo') . '</p></div>';
    }

    ?>
    <div class="wrap">
        <h1><?php echo esc_html__('Fraktinställningar', 'fraktberakning-woo'); ?></h1>
        <form method="post">
            <?php wp_nonce_field('frakt_settings_save'); ?>

            <table class="form-table">
                <?php for ($i = 1; $i <= 4; $i++):
                    $slug = 'fk' . $i;
                    $first = get_option('frakt_' . $slug . '_first', $i===1?79:($i===2?129:($i===3?179:249)));
                    $additional = ($i < 4) ? get_option('frakt_' . $slug . '_additional', $i===1?19:($i===2?29:39)) : 0;
                    ?>
                    <tr>
                        <th colspan="2"><strong><?php echo esc_html(sprintf(__('Fraktklass FK%d', 'fraktberakning-woo'), $i)); ?></strong></th>
                    </tr>
                    <tr>
                        <th><?php echo esc_html__('Första vara', 'fraktberakning-woo'); ?></th>
                        <td><input type="number" step="1" min="0" name="frakt_<?php echo esc_attr($slug); ?>_first" value="<?php echo esc_attr($first); ?>" /></td>
                    </tr>
                    <?php if ($i < 4): ?>
                    <tr>
                        <th><?php echo esc_html__('Följande vara', 'fraktberakning-woo'); ?></th>
                        <td><input type="number" step="1" min="0" name="frakt_<?php echo esc_attr($slug); ?>_additional" value="<?php echo esc_attr($additional); ?>" /></td>
                    </tr>
                    <?php endif; ?>
                <?php endfor; ?>

                <tr>
                    <th><?php echo esc_html__('Max fraktkostnad', 'fraktberakning-woo'); ?></th>
                    <td><input type="number" step="1" min="0" name="frakt_max_total" value="<?php echo esc_attr(get_option('frakt_max_total', 249)); ?>" /></td>
                </tr>
            </table>

            <p><input type="submit" class="button-primary" value="<?php echo esc_attr__('Spara inställningar', 'fraktberakning-woo'); ?>" /></p>
            <input type="hidden" name="frakt_settings_saved" value="1" />
        </form>

        <hr/>
        <p><em><?php echo esc_html__('Version', 'fraktberakning-woo'); ?>: <?php echo esc_html(FRAKTBERAKNING_WOO_VERSION); ?></em></p>
        <p><?php echo esc_html__('Auto-uppdateringar via GitHub är aktiverade utan Composer.', 'fraktberakning-woo'); ?></p>
    </div>
    <?php
}
