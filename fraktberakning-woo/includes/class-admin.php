<?php
/**
 * Adminsida (WooCommerce → Genio Frakt) och låsning per produkt.
 */

defined('ABSPATH') || exit;

class Genio_Frakt_Admin {

    const SLUG = 'genio-frakt';
    const CAP  = 'manage_woocommerce';

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu'], 60);
        add_action('admin_init', [__CLASS__, 'handle_post']);
        add_action('woocommerce_product_options_shipping', [__CLASS__, 'product_field']);
        add_action('woocommerce_admin_process_product_object', [__CLASS__, 'product_save']);
        add_filter('plugin_action_links_' . plugin_basename(GENIO_FRAKT_FILE), [__CLASS__, 'action_links']);
    }

    public static function menu() {
        add_submenu_page(
            'woocommerce',
            __('Genio Frakt', 'fraktberakning-woo'),
            __('Genio Frakt', 'fraktberakning-woo'),
            self::CAP,
            self::SLUG,
            [__CLASS__, 'render']
        );
    }

    public static function action_links($links) {
        array_unshift($links, '<a href="' . esc_url(self::url()) . '">' . esc_html__('Inställningar', 'fraktberakning-woo') . '</a>');
        return $links;
    }

    private static function url($tab = 'prices', $args = []) {
        return add_query_arg(array_merge(['page' => self::SLUG, 'tab' => $tab], $args), admin_url('admin.php'));
    }

    // ===== Spara =====

    public static function handle_post() {
        if (empty($_POST['genio_frakt_action']) || !current_user_can(self::CAP)) {
            return;
        }
        $action = sanitize_key(wp_unslash($_POST['genio_frakt_action']));
        check_admin_referer('genio_frakt_' . $action);

        $settings = Genio_Frakt_Settings::get();

        switch ($action) {
            case 'prices':
                $classes = [];
                $posted  = isset($_POST['classes']) && is_array($_POST['classes']) ? wp_unslash($_POST['classes']) : [];
                foreach (self::wc_classes() as $term) {
                    $p = $posted[$term->slug] ?? [];
                    $classes[$term->slug] = [
                        'first'      => self::money($p['first'] ?? 0),
                        'additional' => self::money($p['additional'] ?? 0),
                        'separate'   => empty($p['separate']) ? 0 : 1,
                        'enabled'    => empty($p['enabled']) ? 0 : 1,
                    ];
                }
                $settings['classes']         = $classes;
                $settings['max_total']       = self::money($_POST['max_total'] ?? 0);
                $settings['fallback_class']  = sanitize_title(wp_unslash($_POST['fallback_class'] ?? ''));
                $settings['prices_incl_tax'] = empty($_POST['prices_incl_tax']) ? 0 : 1;
                Genio_Frakt_Settings::update($settings);
                $msg = 'saved';
                break;

            case 'categories':
                $map    = [];
                $posted = isset($_POST['category_map']) && is_array($_POST['category_map']) ? wp_unslash($_POST['category_map']) : [];
                foreach ($posted as $term_id => $slug) {
                    $slug = sanitize_title($slug);
                    if ($slug !== '') {
                        $map[(int) $term_id] = $slug;
                    }
                }
                $settings['category_map'] = $map;
                Genio_Frakt_Settings::update($settings);
                $msg = Genio_Frakt_Classifier::schedule_full_run() ? 'saved_reclass' : 'saved';
                break;

            case 'reclassify':
                $msg = Genio_Frakt_Classifier::schedule_full_run() ? 'reclass' : 'noas';
                break;

            case 'test':
                // Hanteras i render() – ingen redirect.
                return;

            default:
                return;
        }

        $tab = sanitize_key(wp_unslash($_POST['tab'] ?? 'prices'));
        wp_safe_redirect(self::url($tab, ['msg' => $msg]));
        exit;
    }

    private static function money($value) {
        $value = wc_format_decimal(is_scalar($value) ? (string) $value : '0');
        return max(0.0, (float) $value);
    }

    /** @return WP_Term[] */
    private static function wc_classes() {
        $terms = get_terms(['taxonomy' => Genio_Frakt_Settings::TAXONOMY, 'hide_empty' => false]);
        return is_wp_error($terms) ? [] : $terms;
    }

    // ===== Rendering =====

    public static function render() {
        if (!current_user_can(self::CAP)) {
            return;
        }
        $tab  = sanitize_key($_GET['tab'] ?? 'prices');
        $tabs = [
            'prices'     => __('Priser & klasser', 'fraktberakning-woo'),
            'categories' => __('Kategorimatchning', 'fraktberakning-woo'),
            'report'     => __('Rapport', 'fraktberakning-woo'),
        ];
        if (!isset($tabs[$tab])) {
            $tab = 'prices';
        }

        echo '<div class="wrap"><h1>' . esc_html__('Genio Frakt', 'fraktberakning-woo') . '</h1>';
        self::notices();
        echo '<nav class="nav-tab-wrapper">';
        foreach ($tabs as $key => $label) {
            printf('<a href="%s" class="nav-tab %s">%s</a>', esc_url(self::url($key)), $tab === $key ? 'nav-tab-active' : '', esc_html($label));
        }
        echo '</nav>';

        call_user_func([__CLASS__, 'tab_' . $tab]);

        printf('<hr/><p><em>%s %s</em></p></div>', esc_html__('Version', 'fraktberakning-woo'), esc_html(GENIO_FRAKT_VERSION));
    }

    private static function notices() {
        $msgs = [
            'saved'         => __('Inställningar sparade.', 'fraktberakning-woo'),
            'saved_reclass' => __('Kategorimatchning sparad. Produkterna klassas om i bakgrunden.', 'fraktberakning-woo'),
            'reclass'       => __('Omklassning startad i bakgrunden.', 'fraktberakning-woo'),
            'noas'          => __('Action Scheduler saknas – omklassning kunde inte startas.', 'fraktberakning-woo'),
        ];
        $msg = sanitize_key($_GET['msg'] ?? '');
        if (isset($msgs[$msg])) {
            printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', $msg === 'noas' ? 'error' : 'success', esc_html($msgs[$msg]));
        }

        $has_method = false;
        $zones      = WC_Shipping_Zones::get_zones();
        $zones[]    = ['shipping_methods' => (new WC_Shipping_Zone(0))->get_shipping_methods()];
        foreach ($zones as $zone) {
            foreach ($zone['shipping_methods'] as $m) {
                if ($m->id === 'genio_frakt' && $m->is_enabled()) {
                    $has_method = true;
                    break 2;
                }
            }
        }
        if (!$has_method) {
            printf(
                '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
                esc_html__('Fraktsättet "Genio Frakt" är inte tillagt i någon aktiv fraktzon ännu.', 'fraktberakning-woo'),
                esc_url(admin_url('admin.php?page=wc-settings&tab=shipping')),
                esc_html__('Gå till fraktzoner', 'fraktberakning-woo')
            );
        }

        self::shipping_tax_notice();
    }

    /**
     * Varnar när ingen momssats för butikens land har kryssrutan "Frakt". WooCommerce tar bara
     * med sådana satser för frakt, så utan den blir momsen på frakten 0 %.
     */
    private static function shipping_tax_notice() {
        if (!wc_tax_enabled()) {
            return;
        }
        $tax_class = get_option('woocommerce_shipping_tax_class', 'inherit');
        if ($tax_class === 'inherit') {
            $tax_class = ''; // Standard – den klass varorna normalt har.
        }
        $rates = WC_Tax::find_shipping_rates([
            'country'   => WC()->countries->get_base_country(),
            'state'     => WC()->countries->get_base_state(),
            'postcode'  => WC()->countries->get_base_postcode(),
            'city'      => WC()->countries->get_base_city(),
            'tax_class' => $tax_class,
        ]);
        if (!empty($rates)) {
            return;
        }
        printf(
            '<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
            esc_html(sprintf(
                /* translators: %s: landskod, t.ex. NO */
                __('Frakten får 0 %% moms: ingen momssats för %s har kryssrutan "Frakt" ikryssad. Kryssa i "Frakt" på standardsatsen (t.ex. 25 %%).', 'fraktberakning-woo'),
                WC()->countries->get_base_country()
            )),
            esc_url(admin_url('admin.php?page=wc-settings&tab=tax&section=' . ($tax_class === '' ? 'standard' : sanitize_title($tax_class)))),
            esc_html__('Gå till momssatser', 'fraktberakning-woo')
        );
    }

    private static function form_open($action, $tab) {
        echo '<form method="post">';
        wp_nonce_field('genio_frakt_' . $action);
        printf('<input type="hidden" name="genio_frakt_action" value="%s"/><input type="hidden" name="tab" value="%s"/>', esc_attr($action), esc_attr($tab));
    }

    private static function tab_prices() {
        $settings = Genio_Frakt_Settings::get();
        $terms    = self::wc_classes();
        $currency = get_woocommerce_currency_symbol();

        self::form_open('prices', 'prices');
        echo '<h2>' . esc_html__('Fraktklasser', 'fraktberakning-woo') . '</h2>';
        printf(
            '<p>%s <a href="%s">%s</a></p>',
            esc_html__('Klasserna hämtas från WooCommerce fraktklasser.', 'fraktberakning-woo'),
            esc_url(admin_url('admin.php?page=wc-settings&tab=shipping&section=classes')),
            esc_html__('Hantera fraktklasser', 'fraktberakning-woo')
        );

        echo '<table class="widefat striped" style="max-width:900px"><thead><tr>';
        foreach ([__('Aktiv', 'fraktberakning-woo'), __('Fraktklass', 'fraktberakning-woo'), __('Första vara', 'fraktberakning-woo'), __('Följande vara', 'fraktberakning-woo'), __('Skickas separat', 'fraktberakning-woo')] as $h) {
            echo '<th>' . esc_html($h) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($terms as $t) {
            $c    = $settings['classes'][$t->slug] ?? ['first' => 0, 'additional' => 0, 'separate' => 0, 'enabled' => 0];
            $name = 'classes[' . esc_attr($t->slug) . ']';
            echo '<tr>';
            printf('<td><input type="checkbox" name="%s[enabled]" value="1" %s/></td>', $name, checked(!empty($c['enabled']), true, false));
            printf('<td><strong>%s</strong><br/><code>%s</code></td>', esc_html($t->name), esc_html($t->slug));
            printf('<td><input type="number" step="0.01" min="0" name="%s[first]" value="%s" style="width:100px"/> %s</td>', $name, esc_attr($c['first']), esc_html($currency));
            printf('<td><input type="number" step="0.01" min="0" name="%s[additional]" value="%s" style="width:100px"/> %s</td>', $name, esc_attr($c['additional']), esc_html($currency));
            printf('<td><input type="checkbox" name="%s[separate]" value="1" %s/></td>', $name, checked(!empty($c['separate']), true, false));
            echo '</tr>';
        }
        echo '</tbody></table>';
        echo '<p class="description">' . esc_html__('Kombinerade klasser: den klass med högst startpris debiteras sitt startpris en gång, övriga varor kostar sitt eget styckpris. "Skickas separat" ger alltid eget startpris (t.ex. långgods/pall).', 'fraktberakning-woo') . '</p>';

        echo '<table class="form-table">';
        printf(
            '<tr><th>%s</th><td><input type="number" step="0.01" min="0" name="max_total" value="%s"/> %s<p class="description">%s</p></td></tr>',
            esc_html__('Max fraktkostnad', 'fraktberakning-woo'),
            esc_attr($settings['max_total']),
            esc_html($currency),
            esc_html__('0 = inget tak.', 'fraktberakning-woo')
        );

        echo '<tr><th>' . esc_html__('Reservklass', 'fraktberakning-woo') . '</th><td><select name="fallback_class">';
        printf('<option value="">%s</option>', esc_html__('— Dyraste aktiva klassen —', 'fraktberakning-woo'));
        foreach ($terms as $t) {
            printf('<option value="%s" %s>%s</option>', esc_attr($t->slug), selected($settings['fallback_class'], $t->slug, false), esc_html($t->name));
        }
        echo '</select><p class="description">' . esc_html__('Används för varor som varken har fraktklass eller matchande kategori.', 'fraktberakning-woo') . '</p></td></tr>';

        printf(
            '<tr><th>%s</th><td><label><input type="checkbox" name="prices_incl_tax" value="1" %s/> %s</label></td></tr>',
            esc_html__('Priser inkl. moms', 'fraktberakning-woo'),
            checked(!empty($settings['prices_incl_tax']), true, false),
            esc_html__('Beloppen ovan är vad kunden betalar. Momsen räknas ut baklänges med fraktmomssatsen.', 'fraktberakning-woo')
        );
        echo '</table>';
        submit_button(__('Spara inställningar', 'fraktberakning-woo'));
        echo '</form>';

        self::test_box($terms);
    }

    private static function test_box(array $terms) {
        $classes = Genio_Frakt_Settings::get_classes();
        $qtys    = [];
        $result  = null;
        if (($_POST['genio_frakt_action'] ?? '') === 'test' && check_admin_referer('genio_frakt_test')) {
            foreach ((array) wp_unslash($_POST['qty'] ?? []) as $slug => $q) {
                $qtys[sanitize_title($slug)] = max(0, (int) $q);
            }
            $result = Genio_Frakt_Calculator::calculate($qtys, $classes, Genio_Frakt_Settings::get()['max_total']);
        }

        echo '<h2>' . esc_html__('Testa beräkning', 'fraktberakning-woo') . '</h2>';
        self::form_open('test', 'prices');
        echo '<p>';
        foreach ($terms as $t) {
            if (!isset($classes[$t->slug])) {
                continue;
            }
            printf('<label style="margin-right:16px">%s <input type="number" min="0" name="qty[%s]" value="%d" style="width:60px"/></label>', esc_html($t->name), esc_attr($t->slug), (int) ($qtys[$t->slug] ?? 0));
        }
        echo '</p>';
        submit_button(__('Räkna', 'fraktberakning-woo'), 'secondary', 'submit', false);
        echo '</form>';

        if ($result !== null) {
            echo '<table class="widefat" style="max-width:600px;margin-top:12px"><tbody>';
            $labels = [
                'first'      => __('startpris (dominerande)', 'fraktberakning-woo'),
                'additional' => __('styckpris', 'fraktberakning-woo'),
                'separate'   => __('separat sändning', 'fraktberakning-woo'),
            ];
            foreach ($result['breakdown'] as $row) {
                printf('<tr><td>%s × %d – %s</td><td style="text-align:right">%s</td></tr>', esc_html(strtoupper($row['class'])), (int) $row['qty'], esc_html($labels[$row['type']]), wp_kses_post(wc_price($row['cost'])));
            }
            if ($result['capped']) {
                printf('<tr><td colspan="2"><em>%s</em></td></tr>', esc_html__('Maxtaket tillämpat', 'fraktberakning-woo'));
            }
            printf('<tr><th>%s</th><th style="text-align:right">%s</th></tr>', esc_html__('Totalt inkl. moms', 'fraktberakning-woo'), wp_kses_post(wc_price($result['cost'])));
            echo '</tbody></table>';
        }
    }

    private static function tab_categories() {
        $settings = Genio_Frakt_Settings::get();
        $classes  = Genio_Frakt_Settings::get_classes();
        $terms    = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false, 'orderby' => 'name']);
        $terms    = is_wp_error($terms) ? [] : $terms;

        // Bygg hierarkisk ordning.
        $children = [];
        foreach ($terms as $t) {
            $children[(int) $t->parent][] = $t;
        }
        $ordered = [];
        $walk    = function ($parent, $depth) use (&$walk, &$ordered, $children) {
            foreach ($children[$parent] ?? [] as $t) {
                $ordered[] = [$t, $depth];
                $walk((int) $t->term_id, $depth + 1);
            }
        };
        $walk(0, 0);

        $status = Genio_Frakt_Classifier::get_status();
        if (!empty($status['running'])) {
            printf('<div class="notice notice-info inline"><p>%s</p></div>', esc_html(sprintf(__('Omklassning pågår: %1$d produkter genomgångna, %2$d ändrade.', 'fraktberakning-woo'), $status['processed'], $status['changed'])));
        } elseif (!empty($status['finished'])) {
            printf('<p><em>%s</em></p>', esc_html(sprintf(__('Senaste omklassning: %1$s – %2$d produkter, %3$d ändrade.', 'fraktberakning-woo'), wp_date('Y-m-d H:i', $status['finished']), $status['processed'], $status['changed'])));
        }

        echo '<p>' . esc_html__('Välj fraktklass per kategori. Underkategorier ärver från närmaste mappade förälder. Har en produkt flera kategorier vinner den dyraste klassen. Produkter med "Lås fraktklass" påverkas inte.', 'fraktberakning-woo') . '</p>';

        self::form_open('categories', 'categories');
        echo '<table class="widefat striped" style="max-width:800px"><thead><tr><th>' . esc_html__('Kategori', 'fraktberakning-woo') . '</th><th>' . esc_html__('Produkter', 'fraktberakning-woo') . '</th><th>' . esc_html__('Fraktklass', 'fraktberakning-woo') . '</th></tr></thead><tbody>';
        foreach ($ordered as [$t, $depth]) {
            $current = $settings['category_map'][(int) $t->term_id] ?? '';
            echo '<tr>';
            printf('<td>%s%s</td><td>%d</td>', str_repeat('&mdash; ', $depth), esc_html($t->name), (int) $t->count);
            printf('<td><select name="category_map[%d]"><option value="">%s</option>', (int) $t->term_id, esc_html($depth ? __('— ärv —', 'fraktberakning-woo') : __('— ingen —', 'fraktberakning-woo')));
            foreach ($classes as $slug => $c) {
                printf('<option value="%s" %s>%s</option>', esc_attr($slug), selected($current, $slug, false), esc_html(strtoupper($slug)));
            }
            echo '</select></td></tr>';
        }
        echo '</tbody></table>';
        submit_button(__('Spara och klassa om produkter', 'fraktberakning-woo'));
        echo '</form>';

        self::form_open('reclassify', 'categories');
        submit_button(__('Klassa om alla produkter nu', 'fraktberakning-woo'), 'secondary');
        echo '</form>';
    }

    private static function tab_report() {
        $classes  = Genio_Frakt_Settings::get_classes();
        $term_ids = [];
        foreach (array_keys($classes) as $slug) {
            $term = get_term_by('slug', $slug, Genio_Frakt_Settings::TAXONOMY);
            if ($term) {
                $term_ids[] = (int) $term->term_id;
            }
        }

        $q = new WP_Query([
            'post_type'      => 'product',
            'post_status'    => ['publish', 'private'],
            'posts_per_page' => 100,
            'fields'         => 'ids',
            'orderby'        => 'title',
            'order'          => 'ASC',
            'tax_query'      => [[
                'taxonomy' => Genio_Frakt_Settings::TAXONOMY,
                'field'    => 'term_id',
                'terms'    => $term_ids ?: [0],
                'operator' => 'NOT IN',
            ]],
        ]);

        $fallback = Genio_Frakt_Settings::get_fallback_class();
        printf(
            '<h2>%s</h2><p>%s</p>',
            esc_html(sprintf(__('Produkter utan aktiv fraktklass: %d', 'fraktberakning-woo'), $q->found_posts)),
            esc_html(sprintf(__('Dessa saknar klass på produktnivå. I kassan försöker de matchas via kategori, annars används reservklassen (%s).', 'fraktberakning-woo'), strtoupper((string) $fallback)))
        );

        if ($q->found_posts) {
            echo '<table class="widefat striped" style="max-width:1000px"><thead><tr><th>' . esc_html__('Produkt', 'fraktberakning-woo') . '</th><th>' . esc_html__('SKU', 'fraktberakning-woo') . '</th><th>' . esc_html__('Kategorier', 'fraktberakning-woo') . '</th><th>' . esc_html__('Klass via kategori', 'fraktberakning-woo') . '</th></tr></thead><tbody>';
            foreach ($q->posts as $id) {
                $product = wc_get_product($id);
                if (!$product) {
                    continue;
                }
                $resolved = Genio_Frakt_Classifier::resolve_from_categories($id);
                printf(
                    '<tr><td><a href="%s">%s</a></td><td>%s</td><td>%s</td><td>%s</td></tr>',
                    esc_url(get_edit_post_link($id)),
                    esc_html($product->get_name()),
                    esc_html($product->get_sku()),
                    wp_kses_post(wc_get_product_category_list($id)),
                    $resolved ? esc_html(strtoupper($resolved)) : '<span style="color:#b32d2e">' . esc_html__('reserv', 'fraktberakning-woo') . '</span>'
                );
            }
            echo '</tbody></table>';
            if ($q->found_posts > 100) {
                echo '<p><em>' . esc_html__('Visar de första 100.', 'fraktberakning-woo') . '</em></p>';
            }
        }

        $locked = new WP_Query([
            'post_type'      => 'product',
            'post_status'    => 'any',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_key'       => Genio_Frakt_Classifier::META_LOCK,
            'meta_value'     => 'yes',
        ]);
        printf('<p>%s</p>', esc_html(sprintf(__('Produkter med låst fraktklass: %d', 'fraktberakning-woo'), $locked->found_posts)));
    }

    // ===== Produktredigering =====

    public static function product_field() {
        global $product_object;
        $id = $product_object instanceof WC_Product ? $product_object->get_id() : 0;

        echo '<div class="options_group">';
        woocommerce_wp_checkbox([
            'id'          => Genio_Frakt_Classifier::META_LOCK,
            'label'       => __('Lås fraktklass', 'fraktberakning-woo'),
            'description' => __('Skriv inte över fraktklassen automatiskt via kategorimatchning.', 'fraktberakning-woo'),
            'value'       => $id && Genio_Frakt_Classifier::is_locked($id) ? 'yes' : 'no',
        ]);
        if ($id) {
            $auto = Genio_Frakt_Classifier::resolve_from_categories($id);
            printf(
                '<p class="form-field"><label>%s</label>%s</p>',
                esc_html__('Klass enligt kategori', 'fraktberakning-woo'),
                $auto ? esc_html(strtoupper($auto)) : esc_html__('ingen matchning', 'fraktberakning-woo')
            );
        }
        echo '</div>';
    }

    public static function product_save($product) {
        $product->update_meta_data(Genio_Frakt_Classifier::META_LOCK, isset($_POST[Genio_Frakt_Classifier::META_LOCK]) ? 'yes' : 'no');
    }
}
