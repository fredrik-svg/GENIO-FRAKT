<?php
/**
 * Fraktsättet "Genio Frakt" som läggs till per fraktzon i WooCommerce.
 * Påverkar inga andra fraktsätt (t.ex. Hämta själv / Local pickup).
 */

defined('ABSPATH') || exit;

class Genio_Frakt_Shipping_Method extends WC_Shipping_Method {

    public function __construct($instance_id = 0) {
        $this->id                 = 'genio_frakt';
        $this->instance_id        = absint($instance_id);
        $this->method_title       = __('Genio Frakt (fraktklasser)', 'fraktberakning-woo');
        $this->method_description = __('Frakt per fraktklass: dyraste klassens startpris + styckpris för övriga varor, med maxtak. Priser och kategorimatchning ställs in under WooCommerce → Genio Frakt.', 'fraktberakning-woo');
        $this->supports           = ['shipping-zones', 'instance-settings', 'instance-settings-modal'];
        $this->init();
    }

    public function init() {
        $this->instance_form_fields = [
            'title' => [
                'title'   => __('Namn i kassan', 'fraktberakning-woo'),
                'type'    => 'text',
                'default' => 'Hjemlevering',
            ],
            'tax_status' => [
                'title'   => __('Moms', 'fraktberakning-woo'),
                'type'    => 'select',
                'class'   => 'wc-enhanced-select',
                'default' => 'taxable',
                'options' => [
                    'taxable' => __('Momspliktig', 'fraktberakning-woo'),
                    'none'    => __('Ingen', 'fraktberakning-woo'),
                ],
            ],
        ];
        $this->title      = $this->get_option('title');
        $this->tax_status = $this->get_option('tax_status');
        add_action('woocommerce_update_options_shipping_' . $this->id, [$this, 'process_admin_options']);
    }

    /**
     * Summerar antal per fraktklass för paketet.
     *
     * @return array slug => antal
     */
    public static function lines_from_package(array $package) {
        $classes  = Genio_Frakt_Settings::get_classes();
        $fallback = null;
        $lines    = [];

        foreach ($package['contents'] ?? [] as $item) {
            $qty     = (int) ($item['quantity'] ?? 0);
            $product = $item['data'] ?? null;
            if ($qty < 1 || !$product instanceof WC_Product || !$product->needs_shipping()) {
                continue;
            }

            // 1. Fraktklass satt på produkten/variationen (variation ärver från huvudprodukt).
            $slug = strtolower((string) $product->get_shipping_class());

            // 2. Ingen giltig klass: försök med kategorimatchning i farten.
            if (!isset($classes[$slug])) {
                $parent_id = $product->get_parent_id() ?: $product->get_id();
                $slug      = (string) Genio_Frakt_Classifier::resolve_from_categories($parent_id);
            }

            /**
             * Låter andra tillägg välja klass för en rad, t.ex. en egen fraktklass för
             * prenumerationer. $package['recurring_cart_key'] finns när WooCommerce
             * Subscriptions räknar frakt för de återkommande ordrarna.
             *
             * @param string $slug    Klass enligt produkt/kategori ('' om ingen).
             * @param array  $item    Varukorgsraden.
             * @param array  $package Fraktpaketet.
             */
            $slug = (string) apply_filters('genio_frakt_cart_item_class', $slug, $item, $package);

            // 3. Fortfarande ingen: reservklass – en vara blir aldrig fraktfri av misstag.
            if (!isset($classes[$slug])) {
                if ($fallback === null) {
                    $fallback = (string) Genio_Frakt_Settings::get_fallback_class();
                }
                $slug = $fallback;
            }

            if ($slug === '' || !isset($classes[$slug])) {
                continue; // Inga aktiva klasser alls – felkonfiguration.
            }
            $lines[$slug] = ($lines[$slug] ?? 0) + $qty;
        }
        return $lines;
    }

    public function calculate_shipping($package = []) {
        $lines = self::lines_from_package($package);
        if (empty($lines)) {
            return;
        }

        $settings = Genio_Frakt_Settings::get();
        $result   = Genio_Frakt_Calculator::calculate($lines, Genio_Frakt_Settings::get_classes(), $settings['max_total']);
        $gross    = (float) $result['cost'];

        $rate = [
            'id'      => $this->get_rate_id(),
            'label'   => $this->title,
            'cost'    => $gross,
            'package' => $package,
        ];

        $tax_applies = wc_tax_enabled() && $this->tax_status === 'taxable';

        if (!empty($settings['prices_incl_tax']) && $tax_applies && $gross > 0) {
            // Inställda priser är inkl. moms. WooCommerce lagrar frakt exkl. moms, så dela upp.
            $tax_rates = WC_Tax::get_shipping_tax_rates();
            if (empty($tax_rates) && function_exists('wc_get_logger')) {
                // Vanligaste orsaken: momssatsen saknar kryssrutan "Frakt" i WooCommerce.
                wc_get_logger()->warning('Ingen momssats med "Frakt" hittades för kundens adress – frakten får 0 % moms.', ['source' => 'genio-frakt']);
            }
            $taxes = WC_Tax::calc_inclusive_tax($gross, $tax_rates);
            $rate['cost'] = $gross - array_sum($taxes);
            // Momsbefriad kund betalar nettobeloppet, precis som för produktpriser inkl. moms.
            $rate['taxes'] = $this->is_taxable() ? $taxes : false;
        }

        $this->add_rate(apply_filters('genio_frakt_rate', $rate, $result, $package, $this));
    }
}
