<?php
defined( 'ABSPATH' ) || exit;

/**
 * Plugin Name: Bulk Variations for WooCommerce
 * Plugin URI: https://checkoutpress.co
 * Description: WooCommerce bulk variations with global price adjustments.
 * Version: 1.1.8
 * Author: Checkout Press, LLC
 * Author URI: https://checkoutpress.co
 * WC requires at least: 4.0
 * WC tested up to: 10.7.0
 * Requires Plugins: woocommerce
 * License: GNU General Public License v3 or later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 */

use Automattic\WooCommerce\Utilities\FeaturesUtil;

/**
 * Declare compatibility with WooCommerce HPOS (High-Performance Order Storage)
 */
add_action('before_woocommerce_init', function() {
    if (class_exists(FeaturesUtil::class)) {
        FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});



/**
 * Enqueue main JavaScript to automatically switch and select variations
 */
function wcbv_enqueue_scripts() {
    wp_enqueue_script('wcbv-main', plugins_url('/assets/js/main.js', __FILE__), [], '1.1.8', true);
    wp_localize_script('wcbv-main', 'wcbvData', [
        'attribute' => get_option('wcbv_attribute', ''),
    ]);
}

add_action('wp_enqueue_scripts', 'wcbv_enqueue_scripts');



/**
 * Enqueue admin styles on the plugin's own page only
 */
function wcbv_enqueue_admin_styles($hook) {
    if ($hook !== 'woocommerce_page_wcbv') {
        return;
    }
    wp_enqueue_style('wcbv-admin', plugins_url('/assets/css/admin.css', __FILE__), [], '1.1.8');
}

add_action('admin_enqueue_scripts', 'wcbv_enqueue_admin_styles');



/**
 * Suppress all admin notices from other plugins and themes on our settings page.
 */
function wcbv_suppress_admin_notices() {
    $screen = get_current_screen();
    if (!$screen || $screen->id !== 'woocommerce_page_wcbv') {
        return;
    }
    remove_all_actions('admin_notices');
    remove_all_actions('all_admin_notices');
}

add_action('admin_notices', 'wcbv_suppress_admin_notices', 0);



/**
 * Get the absolute numeric value of a string as integer or float
 */
function wcbv_get_numeric($val) {
    if (is_numeric($val)) {
        return $val + 0;
    }

    return 0;
}



/**
 * Create a product variation for a defined variable product ID.
 *
 * @source https://stackoverflow.com/questions/47518280/create-programmatically-a-woocommerce-product-variation-with-new-attribute-value
 * @source https://stackoverflow.com/questions/42113840/auto-add-all-product-attributes-when-adding-a-new-product-in-woocommerce
 *
 * @since 1.0.0
 * @param int   $product_id | Post ID of the product parent variable product.
 * @param array $variation_data | The data to insert in the product.
 */
function wcbv_create_product_variation($product_id, $variation_data) {
    // Get the variable product object (parent)
    $product = wc_get_product($product_id);

    // Get pricing adjustment
    $ppa = $variation_data['pricing_adjustment'];

    $variation_post = [
        'post_title' => $product->get_name(),
        'post_name' => 'product-' . $product_id . '-variation',
        'post_status' => 'publish',
        'post_parent' => $product_id,
        'post_type' => 'product_variation',
        'guid' => $product->get_permalink(),
    ];

    // $defaultStock = $product->get_stock_quantity(); // sometimes this doesn't work
    $defaultStock = get_post_meta($product_id, '_stock', true);
    $defaultPrice = (float) $product->get_price();

    // Creating the product variation
    $variation_id = wp_insert_post($variation_post);

    // Get an instance of the WC_Product_Variation object
    $variation = new WC_Product_Variation($variation_id);

    // Iterating through the variations attributes
    foreach ($variation_data['attributes'] as $attribute => $term_name) {
        $taxonomy = 'pa_' . $attribute; // The attribute taxonomy

        // If taxonomy doesn't exists we create it
        if (!taxonomy_exists($taxonomy)) {
            register_taxonomy($taxonomy, 'product_variation', [
                'hierarchical' => false,
                'label' => ucfirst($attribute),
                'query_var' => true,
                'rewrite' => ['slug' => sanitize_title($attribute)]
            ]);
        }

        // Check if the Term name exist and if not we create it
        if (!term_exists($term_name, $taxonomy)) {
            wp_insert_term($term_name, $taxonomy);
        }

        $term_slug = get_term_by('name', $term_name, $taxonomy)->slug; // Get the term slug

        // Get the post Terms names from the parent variable product
        $post_term_names =  wp_get_post_terms($product_id, $taxonomy, ['fields' => 'names']);

        // Check if the post term exist and if not we set it in the parent variable product
        if (!in_array($term_name, $post_term_names)) {
            wp_set_post_terms($product_id, $term_name, $taxonomy, true);
        }

        // Set/save the attribute data in the product variation
        update_post_meta($variation_id, 'attribute_'.$taxonomy, $term_slug);
    }

    // Set/save all other data

    if (!empty($variation_data['sku'])) {
        $variation->set_sku($variation_data['sku']);
    }

    $product->set_manage_stock(true);

    if (is_numeric($ppa)) {
        $defaultPrice *= (1 + wcbv_get_numeric($ppa) / 100);
    }
    $variation->set_price($defaultPrice);
    $variation->set_regular_price($defaultPrice);

    $variation->set_manage_stock(true);
    $variation->set_stock_quantity($defaultStock);

    $variation->save(); // Save the data
}



function wcbv_menu_links() {
    add_submenu_page('woocommerce', 'Bulk Variations', 'Bulk Variations', 'manage_options', 'wcbv', 'wcbv_build_admin_page'); 
}

add_action('admin_menu', 'wcbv_menu_links');

function wcbv_build_admin_page() {
    $saved = false;

    if (isset($_POST['wcbv_save']) && check_admin_referer('wcbv_save_action', 'wcbv_nonce')) {
        $newShowName              = sanitize_text_field(wp_unslash($_POST['wcbv_variation'] ?? ''));
        $newAttributeName         = sanitize_title(wp_unslash($_POST['wcbv_attribute'] ?? ''));
        $newShowPricingAdjustment = sanitize_text_field(wp_unslash($_POST['wcbv_variation_adjustment'] ?? ''));

        $variation_data = [
            'attributes'        => [ $newAttributeName => $newShowName ],
            'pricing_adjustment' => $newShowPricingAdjustment,
        ];

        $loop = new WP_Query([
            'post_type'      => 'product',
            'posts_per_page' => -1,
        ]);

        if ($loop->have_posts()) {
            while ($loop->have_posts()) : $loop->the_post();
                wcbv_create_product_variation(get_the_ID(), $variation_data);
            endwhile;
        }

        $saved = true;
    }
    ?>

    <div class="wrap wcbv-wrap">

        <!-- Top bar -->
        <div class="wcbv-topbar">
            <div class="wcbv-topbar-brand">
                <div class="wcbv-topbar-icon">
                    <svg viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <rect x="1" y="1" width="6" height="6" rx="1.5" fill="currentColor" opacity=".7"/>
                        <rect x="9" y="1" width="6" height="6" rx="1.5" fill="currentColor"/>
                        <rect x="1" y="9" width="6" height="6" rx="1.5" fill="currentColor"/>
                        <rect x="9" y="9" width="6" height="6" rx="1.5" fill="currentColor" opacity=".7"/>
                    </svg>
                </div>
                <span class="wcbv-topbar-name">Bulk Variations for WooCommerce</span>
                <span class="wcbv-version-badge">v1.1.8</span>
            </div>
            <div class="wcbv-topbar-links">
                <a href="https://checkoutpress.co/docs" target="_blank" rel="noopener noreferrer">Docs</a>
                <a href="https://checkoutpress.co/support" target="_blank" rel="noopener noreferrer">Support</a>
            </div>
        </div>

        <?php if ($saved) : ?>
        <div class="wcbv-notice wcbv-notice-success" id="wcbv-notice">
            <span class="dashicons dashicons-yes-alt"></span>
            Variations added successfully to all products.
            <button type="button" class="wcbv-notice-close" id="wcbv-notice-close" aria-label="Dismiss">&times;</button>
        </div>
        <script>
        (function() {
            var notice = document.getElementById('wcbv-notice');
            var btn    = document.getElementById('wcbv-notice-close');
            function dismiss() {
                notice.style.transition = 'opacity .3s ease';
                notice.style.opacity    = '0';
                setTimeout(function() { notice.style.display = 'none'; }, 300);
            }
            btn.addEventListener('click', dismiss);
            setTimeout(dismiss, 5000);
        })();
        </script>
        <?php endif; ?>

        <div class="wcbv-layout">

            <!-- Main column -->
            <div class="wcbv-layout__main">

                <!-- Add variation card -->
                <div class="wcbv-card">
                    <div class="wcbv-card-head">
                        <span class="dashicons dashicons-plus-alt2"></span>
                        <h2>Add New Bulk Variation</h2>
                    </div>
                    <div class="wcbv-card-body">
                        <p style="font-size:13px;color:#646970;margin:0 0 20px;line-height:1.6;">
                            Add a new variation attribute to <strong>all</strong> variable products in your store at once.
                            Leave the price adjustment blank to keep existing prices unchanged.
                        </p>

                        <form method="post">
                            <?php wp_nonce_field('wcbv_save_action', 'wcbv_nonce'); ?>
                            <table class="wcbv-form-table">
                                <tbody>
                                    <tr>
                                        <th scope="row">
                                            <label for="wcbv_variation">Variation Name</label>
                                            <small>Displayed as the option label in the product variation selector.</small>
                                        </th>
                                        <td>
                                            <input type="text" id="wcbv_variation" name="wcbv_variation"
                                                value="<?php echo esc_attr(get_option('wcbv_variation')); ?>"
                                                placeholder="e.g. Opening Night">
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row">
                                            <label for="wcbv_attribute">Attribute Name</label>
                                            <small>Must match an <a href="<?php echo esc_url(admin_url('edit.php?post_type=product&page=product_attributes')); ?>">existing attribute</a> (e.g. <code>shows</code>).</small>
                                        </th>
                                        <td>
                                            <div class="wcbv-input-prefix">
                                                <span>pa_</span>
                                                <input type="text" id="wcbv_attribute" name="wcbv_attribute"
                                                    value="<?php echo esc_attr(get_option('wcbv_attribute')); ?>"
                                                    placeholder="shows"
                                                    style="border-radius:0 6px 6px 0 !important;">
                                            </div>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row">
                                            <label for="wcbv_variation_adjustment">Price Adjustment</label>
                                            <small>Optional. Positive or negative percentage applied to each product's base price.</small>
                                        </th>
                                        <td>
                                            <div class="wcbv-input-suffix">
                                                <input type="text" id="wcbv_variation_adjustment" name="wcbv_variation_adjustment"
                                                    value="<?php echo esc_attr(get_option('wcbv_variation_adjustment')); ?>"
                                                    placeholder="e.g. 10 or -20"
                                                    style="max-width:200px;">
                                                <span class="wcbv-suffix-label">%</span>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>

                            <div class="wcbv-form-actions" style="margin-top:16px;padding-top:16px;border-top:1px solid #f0f0f1;">
                                <input type="submit" name="wcbv_save" class="button button-primary" value="Apply to All Products">
                            </div>
                        </form>
                    </div>
                </div>

            </div><!-- /.wcbv-layout__main -->

            <!-- Sidebar -->
            <aside class="wcbv-layout__sidebar">

                <div class="wcbv-card">
                    <div class="wcbv-card-head">
                        <span class="dashicons dashicons-sos"></span>
                        <h2>Help &amp; resources</h2>
                    </div>
                    <div class="wcbv-quicklinks">
                        <a href="https://checkoutpress.co/docs" target="_blank" rel="noopener noreferrer" class="wcbv-quicklink-row">
                            <span>Documentation</span>
                            <svg width="12" height="12" viewBox="0 0 12 12" fill="none"><path d="M2.5 6h7M7 3.5l2.5 2.5L7 8.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </a>
                        <a href="https://checkoutpress.co/support" target="_blank" rel="noopener noreferrer" class="wcbv-quicklink-row">
                            <span>Support</span>
                            <svg width="12" height="12" viewBox="0 0 12 12" fill="none"><path d="M2.5 6h7M7 3.5l2.5 2.5L7 8.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </a>
                        <a href="https://wordpress.org/plugins/bulk-variations-for-woocommerce/" target="_blank" rel="noopener noreferrer" class="wcbv-quicklink-row">
                            <span>WordPress.org</span>
                            <svg width="12" height="12" viewBox="0 0 12 12" fill="none"><path d="M2.5 6h7M7 3.5l2.5 2.5L7 8.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </a>
                        <a href="<?php echo esc_url(admin_url('edit.php?post_type=product&page=product_attributes')); ?>" class="wcbv-quicklink-row">
                            <span>Manage Attributes</span>
                            <svg width="12" height="12" viewBox="0 0 12 12" fill="none"><path d="M2.5 6h7M7 3.5l2.5 2.5L7 8.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </a>
                    </div>
                </div>

                <!-- Shortcode reference card -->
                <div class="wcbv-card">
                    <div class="wcbv-card-head">
                        <span class="dashicons dashicons-shortcode"></span>
                        <h2>Shortcode</h2>
                    </div>
                    <div class="wcbv-card-body">
                        <div class="wcbv-shortcode-box">
                            <div class="wcbv-shortcode-box__icon">
                                <span class="dashicons dashicons-editor-code"></span>
                            </div>
                            <div class="wcbv-shortcode-box__text">
                                Use <code>[variations attribute="shows"]</code> on any page or post to display a grid of all
                                terms in that attribute. Each term links to <code>/?v=term-slug</code> and the selection is
                                remembered via cookie for 30 days.
                            </div>
                        </div>
                    </div>
                </div>

            </aside><!-- /.wcbv-layout__sidebar -->

        </div><!-- /.wcbv-layout -->

        <!-- Footer -->
        <div class="wcbv-page-footer">

            <div class="wcbv-page-footer__brand">
                <span>Made with</span>
                <svg class="wcbv-page-footer__heart" viewBox="0 0 16 16" fill="currentColor" width="13" height="13" aria-hidden="true">
                    <path d="M8 14s-6-3.84-6-8a4 4 0 0 1 6-3.46A4 4 0 0 1 14 6c0 4.16-6 8-6 8z"/>
                </svg>
                <span>by Checkout Press, LLC</span>
            </div>

            <nav class="wcbv-page-footer__links">
                <a href="https://checkoutpress.co" target="_blank" rel="noopener noreferrer">Website</a>
                <span class="wcbv-page-footer__sep" aria-hidden="true">/</span>
                <a href="https://checkoutpress.co/docs" target="_blank" rel="noopener noreferrer">Docs</a>
                <span class="wcbv-page-footer__sep" aria-hidden="true">/</span>
                <a href="https://checkoutpress.co/support" target="_blank" rel="noopener noreferrer">Support</a>
                <span class="wcbv-page-footer__sep" aria-hidden="true">/</span>
                <a href="https://checkoutpress.co/privacy" target="_blank" rel="noopener noreferrer">Privacy</a>
            </nav>

            <div class="wcbv-page-footer__social">
                <a href="https://x.com/checkoutpress" target="_blank" rel="noopener noreferrer" class="wcbv-page-footer__social-link" aria-label="Follow us on X (Twitter)">
                    <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-4.714-6.231-5.401 6.231H2.746l7.73-8.835L1.254 2.25H8.08l4.253 5.622 5.911-5.622zm-1.161 17.52h1.833L7.084 4.126H5.117z"/></svg>
                </a>
                <a href="https://linkedin.com/company/checkoutpress" target="_blank" rel="noopener noreferrer" class="wcbv-page-footer__social-link" aria-label="Follow us on LinkedIn">
                    <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M16 8a6 6 0 0 1 6 6v7h-4v-7a2 2 0 0 0-2-2 2 2 0 0 0-2 2v7h-4v-7a6 6 0 0 1 6-6zM2 9h4v12H2z"/><circle cx="4" cy="4" r="2"/></svg>
                </a>
                <a href="https://youtube.com/@checkoutpress" target="_blank" rel="noopener noreferrer" class="wcbv-page-footer__social-link" aria-label="Subscribe on YouTube">
                    <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M22.54 6.42a2.78 2.78 0 0 0-1.95-1.96C18.88 4 12 4 12 4s-6.88 0-8.59.46A2.78 2.78 0 0 0 1.46 6.42 29 29 0 0 0 1 12a29 29 0 0 0 .46 5.58 2.78 2.78 0 0 0 1.95 1.96C5.12 20 12 20 12 20s6.88 0 8.59-.46a2.78 2.78 0 0 0 1.96-1.96A29 29 0 0 0 23 12a29 29 0 0 0-.46-5.58z"/><polygon points="9.75 15.02 15.5 12 9.75 8.98 9.75 15.02" fill="white"/></svg>
                </a>
            </div>

        </div>

    </div><!-- /.wcbv-wrap -->
    <?php
}



function wcbv_variation_landing($atts) {
    $attributes = shortcode_atts([
        'attribute' => 'pa_'
    ], $atts);

    $out = '<div class="wcbv-grid">';

    $terms = get_terms('pa_' . $attributes['attribute']); // e.g. pa_shows

    foreach ($terms as $term) {
        $termName = sanitize_title($term->name);

        $out .= '<div class="wcbv-grid--cell">
            <a href="/?v=' . $termName . '" data-show-id="' . $term->term_id . '">' . $term->name . '</a>
        </div>';
    }

    $out .= '</div>';

    return $out;
}

add_shortcode('variations', 'wcbv_variation_landing');



function wcbv_cookie_redirect() {
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- GET param is read-only; no state change without nonce-protected form
    if (isset($_GET['v'])) {
        $v = sanitize_title(wp_unslash($_GET['v']));
        if ($v !== '') {
            $urlParts = wp_parse_url(home_url());
            $domain   = $urlParts['host'];
            setcookie('wcbv', $v, time() + 30*24*60*60, '/', $domain); // 30 days
        }
    }
    // phpcs:enable
}
add_action('parse_request', 'wcbv_cookie_redirect', 0);
