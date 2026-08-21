<?php
/**
 * Plugin Name: WooCommerce Country Restrict
 * Description: Hides prices and restricts customers from specific countries to local distributors
 * Plugin URI:  https://github.com/esedic/wc-country-restrict
 * Version: 1.0.0
 * Author: Elvis Sedić
 * Author URI: https://spletodrom.si
 * License: GPL2
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wc-country-restrict
 * Domain Path: /languages
 * Requires at least: 5.0
 * Tested up to: 6.4
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 7.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Country_Restrict {
    
    private $restricted_countries = array();
    private $customer_country = '';
    private $is_customer_restricted = false;
    
    public function __construct() {
        // Admin settings
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        
        // Frontend functionality - use woocommerce_init to ensure WC session is available
        add_action('woocommerce_init', array($this, 'check_customer_location'));
        
        // Russia-specific: Block cart/checkout access
        add_action('template_redirect', array($this, 'block_russia_cart_checkout'));
        
        // Product archive and single product hooks
        add_filter('woocommerce_get_price_html', array($this, 'hide_price'), 10, 2);
        add_action('woocommerce_after_shop_loop_item', array($this, 'replace_add_to_cart_button'), 1);
        add_action('woocommerce_single_product_summary', array($this, 'replace_single_add_to_cart'), 1);
        
        // Checkout hooks
        add_action('woocommerce_before_checkout_form', array($this, 'checkout_top_notice'), 10);
        add_action('woocommerce_after_checkout_billing_form', array($this, 'checkout_country_check'));
        add_action('woocommerce_review_order_before_payment', array($this, 'disable_place_order'));
        add_action('wp_footer', array($this, 'checkout_ajax_script'));
    }
    
    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        add_submenu_page(
            'woocommerce',
            __('Country Restrict Settings', 'wc-country-restrict'),
            __('Country Restrict', 'wc-country-restrict'),
            'manage_woocommerce',
            'wc-country-restrict',
            array($this, 'settings_page')
        );
    }
    
    /**
     * Register settings
     */
    public function register_settings() {
        register_setting('wc_country_restrict_settings', 'wc_country_restrict_countries');
        register_setting('wc_country_restrict_settings', 'wc_country_restrict_russia_redirect_url');
    }
    
    /**
     * Settings page
     */
    public function settings_page() {
        $countries = WC()->countries->get_countries();
        $selected_countries = get_option('wc_country_restrict_countries', array());
        $russia_redirect_url = get_option('wc_country_restrict_russia_redirect_url', '');
        
        // Enqueue Select2 (already included in WordPress/WooCommerce)
        wp_enqueue_script('select2');
        wp_enqueue_style('select2');
        ?>
        <div class="wrap">
            <h1><?php _e('Country Restrict Settings', 'wc-country-restrict'); ?></h1>
            <form method="post" action="options.php">
                <?php settings_fields('wc_country_restrict_settings'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row">
                            <label for="wc_country_restrict_countries"><?php _e('Restricted Countries', 'wc-country-restrict'); ?></label>
                        </th>
                        <td>
                            <select name="wc_country_restrict_countries[]" 
                                    id="wc_country_restrict_countries" 
                                    multiple 
                                    style="width: 500px;">
                                <?php foreach ($countries as $code => $name): ?>
                                    <option value="<?php echo esc_attr($code); ?>" 
                                        <?php echo in_array($code, (array)$selected_countries) ? 'selected' : ''; ?>>
                                        <?php echo esc_html($name); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description">
                                <?php _e('Select countries where customers will see the distributor link instead of prices and add to cart buttons.', 'wc-country-restrict'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <label for="wc_country_restrict_russia_redirect_url"><?php _e('Russia Redirect URL (Optional)', 'wc-country-restrict'); ?></label>
                        </th>
                        <td>
                            <input type="url" 
                                   name="wc_country_restrict_russia_redirect_url" 
                                   id="wc_country_restrict_russia_redirect_url" 
                                   value="<?php echo esc_attr($russia_redirect_url); ?>" 
                                   class="regular-text"
                                   placeholder="https://example.com/russia-notice">
                            <p class="description">
                                <?php _e('If Russia (RU) is in the restricted list and this URL is set, Russian visitors trying to access cart/checkout will be redirected here. Leave empty to show standard notice.', 'wc-country-restrict'); ?>
                            </p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>
            
            <script type="text/javascript">
            jQuery(document).ready(function($) {
                $('#wc_country_restrict_countries').select2({
                    placeholder: '<?php esc_attr_e('Select countries...', 'wc-country-restrict'); ?>',
                    allowClear: true,
                    width: '500px'
                });
            });
            </script>
            
            <style>
            .select2-container {
                max-width: 500px;
            }
            .select2-selection__choice {
                background-color: #2271b1 !important;
                border-color: #2271b1 !important;
                color: #fff !important;
                padding: 3px 8px !important;
            }
            .select2-selection__choice__remove {
                color: #fff !important;
                margin-right: 5px !important;
            }
            .select2-selection__choice__remove:hover {
                color: #f0f0f0 !important;
            }
            </style>
        </div>
        <?php
    }
    
    /**
     * Check customer location using WooCommerce geolocation AND saved address
     * Option 2: Restrict if EITHER IP location OR saved address is restricted
     */
    public function check_customer_location() {
        if (!class_exists('WC_Geolocation')) {
            return;
        }
        
        // Ensure WC session exists
        if (!WC()->session || !is_object(WC()->session)) {
            return;
        }
        
        $this->restricted_countries = get_option('wc_country_restrict_countries', array());
        $this->is_customer_restricted = false;
        $restriction_reason = ''; // Track why customer is restricted
        $is_russia = false;
        
        // If no countries are restricted, clear all restrictions and exit early
        if (empty($this->restricted_countries)) {
            WC()->session->set('customer_geolocated_country', '');
            WC()->session->set('is_restricted_country', false);
            WC()->session->set('restriction_reason', '');
            WC()->session->set('is_russia', false);
            return;
        }
        
        // Check 1: Get customer's geolocated country from IP
        $geo_data = WC_Geolocation::geolocate_ip();
        $geo_country = isset($geo_data['country']) ? $geo_data['country'] : '';
        
        // Check if it's Russia
        if ($geo_country === 'RU') {
            $is_russia = true;
        }
        
        // Check if IP is from restricted country (only if geo_country is not empty)
        if (!empty($geo_country) && in_array($geo_country, (array)$this->restricted_countries)) {
            $this->is_customer_restricted = true;
            $restriction_reason = 'geolocation';
        }
        
        // Check 2: If customer is logged in, check their saved shipping/billing address
        if (is_user_logged_in()) {
            $customer = WC()->customer;
            
            // Check shipping country first (priority)
            $shipping_country = $customer->get_shipping_country();
            if ($shipping_country === 'RU') {
                $is_russia = true;
            }
            
            if ($shipping_country && in_array($shipping_country, (array)$this->restricted_countries)) {
                $this->is_customer_restricted = true;
                // Only override reason if geolocation didn't already restrict
                if ($restriction_reason !== 'geolocation') {
                    $restriction_reason = 'address';
                }
            }
            
            // If no shipping country, check billing country
            if (!$shipping_country) {
                $billing_country = $customer->get_billing_country();
                if ($billing_country === 'RU') {
                    $is_russia = true;
                }
                
                if ($billing_country && in_array($billing_country, (array)$this->restricted_countries)) {
                    $this->is_customer_restricted = true;
                    if ($restriction_reason !== 'geolocation') {
                        $restriction_reason = 'address';
                    }
                }
            }
        }
        
        // Store in session for later use
        WC()->session->set('customer_geolocated_country', $geo_country);
        WC()->session->set('is_restricted_country', $this->is_customer_restricted);
        WC()->session->set('restriction_reason', $restriction_reason);
        WC()->session->set('is_russia', $is_russia);
    }
    
    /**
     * Check if customer is from restricted country
     */
    private function is_restricted_country() {
        return $this->is_customer_restricted;
    }
    
    /**
     * Block Russian visitors from accessing cart/checkout pages
     */
    public function block_russia_cart_checkout() {
        // Only proceed if we have session data
        if (!function_exists('WC') || !WC()->session || !is_object(WC()->session)) {
            return;
        }
        
        $is_russia = WC()->session->get('is_russia');
        $restricted_countries = get_option('wc_country_restrict_countries', array());
        
        // Only block if Russia is in the restricted list and visitor is from Russia
        if (!$is_russia || !in_array('RU', (array)$restricted_countries)) {
            return;
        }
        
        // Check if we're on cart or checkout page
        if (is_cart() || is_checkout()) {
            $redirect_url = get_option('wc_country_restrict_russia_redirect_url', '');
            
            if (!empty($redirect_url)) {
                // Redirect to custom URL
                wp_redirect($redirect_url);
                exit;
            } else {
                // Redirect to shop page with notice
                $message = __('Due to international regulations, we cannot process orders from Russia.', 'wc-country-restrict');
                if (function_exists('pll__')) {
                    $message = pll__('Due to international regulations, we cannot process orders from Russia.');
                }
                wc_add_notice($message, 'error');
                wp_redirect(wc_get_page_permalink('shop'));
                exit;
            }
        }
    }
    
    /**
     * Get restriction message based on detection method
     */
    private function get_restriction_message() {
        $reason = '';
        $is_russia = false;
        
        if (function_exists('WC') && WC()->session && is_object(WC()->session)) {
            $reason = WC()->session->get('restriction_reason');
            $is_russia = WC()->session->get('is_russia');
        }
        
        // Special message for Russia
        if ($is_russia) {
            $message = __('Due to international regulations, we cannot process orders from Russia.', 'wc-country-restrict');
            if (function_exists('pll__')) {
                $message = pll__('Due to international regulations, we cannot process orders from Russia.');
            }
            return $message;
        }
        
        // Standard messages for other countries
        if ($reason === 'geolocation') {
            $message = __('Based on your location, we are unable to ship to your country.', 'wc-country-restrict');
            if (function_exists('pll__')) {
                $message = pll__('Based on your location, we are unable to ship to your country.');
            }
        } elseif ($reason === 'address') {
            $message = __('We are unable to ship to the country in your saved address.', 'wc-country-restrict');
            if (function_exists('pll__')) {
                $message = pll__('We are unable to ship to the country in your saved address.');
            }
        } else {
            $message = __('We are unable to ship to your country.', 'wc-country-restrict');
            if (function_exists('pll__')) {
                $message = pll__('We are unable to ship to your country.');
            }
        }
        
        return $message;
    }
    
    /**
     * Get distributor link with Polylang translation
     */
    private function get_distributor_link() {
        $text = __('Visit our local distributor\'s site', 'wc-country-restrict');
        
        // Use Polylang if available
        if (function_exists('pll__')) {
            $text = pll__('Visit our local distributor\'s site');
        }
        
        return esc_html($text) . ': <a href="https://www.1home.io/get-1home-in-your-country" class="uk-button-link distributor-link">www.1home.io/get-1home-in-your-country</a>';
    }
    
    /**
     * Hide price for restricted countries
     */
    public function hide_price($price, $product) {
        if (!function_exists('WC') || !WC()->session || !is_object(WC()->session)) {
            return $price;
        }
        
        $is_restricted = WC()->session->get('is_restricted_country');
        
        if ($is_restricted) {
            return '';
        }
        
        return $price;
    }
    
    /**
     * Replace add to cart button on archive pages - just hide it, no replacement
     */
    public function replace_add_to_cart_button() {
        if (!function_exists('WC') || !WC()->session || !is_object(WC()->session)) {
            return;
        }
        
        $is_restricted = WC()->session->get('is_restricted_country');
        
        if ($is_restricted) {
            remove_action('woocommerce_after_shop_loop_item', 'woocommerce_template_loop_add_to_cart', 10);
            // Don't display anything - just hide the button
        }
    }
    
    /**
     * Replace add to cart button on single product page
     */
    public function replace_single_add_to_cart() {
        if (!function_exists('WC') || !WC()->session || !is_object(WC()->session)) {
            return;
        }
        
        $is_restricted = WC()->session->get('is_restricted_country');
        
        if ($is_restricted) {
            remove_action('woocommerce_single_product_summary', 'woocommerce_template_single_add_to_cart', 30);
            add_action('woocommerce_single_product_summary', array($this, 'show_distributor_link'), 30);
        }
    }
    
    /**
     * Show distributor link on single product
     */
    public function show_distributor_link() {
        echo '<div class="distributor-notice uk-alert-danger" uk-alert>';
        echo esc_html($this->get_restriction_message()) . ' ' . $this->get_distributor_link();
        echo '</div>';
    }
    
    /**
     * Show notice at the top of checkout page
     */
    public function checkout_top_notice() {
        $restricted_countries = get_option('wc_country_restrict_countries', array());
        $shipping_country = WC()->customer->get_shipping_country();
        
        if (in_array($shipping_country, (array)$restricted_countries)) {
            ?>
            <div class="woocommerce-error distributor-checkout-notice">
                <?php echo esc_html($this->get_restriction_message()) . ' ' . $this->get_distributor_link(); ?>
            </div>
            <?php
        }
    }
    
    /**
     * Check shipping country on checkout
     */
    public function checkout_country_check() {
        ?>
        <input type="hidden" id="restricted-countries" value="<?php echo esc_attr(json_encode(get_option('wc_country_restrict_countries', array()))); ?>">
        <?php
    }
    
    /**
     * Disable place order button if shipping country is restricted
     */
    public function disable_place_order() {
        $restricted_countries = get_option('wc_country_restrict_countries', array());
        $shipping_country = WC()->customer->get_shipping_country();
        
        if (in_array($shipping_country, (array)$restricted_countries)) {
            ?>
            <style>
                #place_order {
                    display: none !important;
                }
            </style>
            <?php
        }
    }
    
    /**
     * AJAX script for checkout country monitoring
     */
    public function checkout_ajax_script() {
        if (!is_checkout()) {
            return;
        }
        
        // Get the current restriction message
        $message = $this->get_restriction_message();
        ?>
        <script type="text/javascript">
        jQuery(document).ready(function($) {
            var restrictedCountries = JSON.parse($('#restricted-countries').val() || '[]');
            var noticeMessage = <?php echo json_encode($message); ?>;
            var distributorLink = <?php echo json_encode($this->get_distributor_link()); ?>;
            
            function checkCountryRestriction() {
                var shippingCountry = $('#shipping_country').val() || $('#billing_country').val();
                
                if (restrictedCountries.includes(shippingCountry)) {
                    if ($('.distributor-checkout-notice').length === 0) {
                        // Add notice at the top
                        $('.woocommerce-checkout').prepend('<div class="woocommerce-error distributor-checkout-notice">' + noticeMessage + ' ' + distributorLink + '</div>');
                    }
                    $('#place_order').hide();
                } else {
                    $('.distributor-checkout-notice').remove();
                    $('#place_order').show();
                }
            }
            
            $(document.body).on('change', '#shipping_country, #billing_country', function() {
                checkCountryRestriction();
            });
            
            $(document.body).on('updated_checkout', function() {
                checkCountryRestriction();
            });
        });
        </script>
        <?php
    }
}

// Initialize plugin
function wc_country_restrict_init() {
    if (class_exists('WooCommerce')) {
        new WC_Country_Restrict();
    }
}
add_action('plugins_loaded', 'wc_country_restrict_init');