<?php

/**
 * Plugin Name: WordPress EU VAT
 * Tested up to: 7.1.4
 * Plugin URI: https://github.com/Open-WP-Club/WP-eu-vat
 * Description: Collect VAT numbers at checkout and remove the VAT charge for eligible EU businesses.
 * Version: 1.1.0
 * Author: Open WP Club
 * Author URI: https://openwpclub.com
 * License: GPL-2.0 License
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wp-eu-vat
 * Domain Path: /languages
 * Requires Plugins: woocommerce
 * Requires at least: 6.8
 * Requires PHP: 8.2
 * WC requires at least: 8.0
 * WC tested up to: 11.2.2
 */

if (!defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

// Declare HPOS compatibility
add_action('before_woocommerce_init', function () {
  if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
    \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
  }
});

class EU_VAT_Number_WooCommerce
{

  /** VAT number prefixes: Greece uses EL, not its ISO code GR. */
  private $eu_countries = array('AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'EL', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE');

  /** Results of this request's checks: tax is calculated many times per request. */
  private $checked = array();

  public function __construct()
  {
    add_action('woocommerce_init', array($this, 'init'));
    add_action('init', array($this, 'load_textdomain'));
  }

  /**
   * Load plugin text domain for translations
   */
  public function load_textdomain()
  {
    load_plugin_textdomain('wp-eu-vat', false, dirname(plugin_basename(__FILE__)) . '/languages');
  }

  public function init()
  {
    add_action('woocommerce_after_checkout_billing_form', array($this, 'add_vat_number_field'));
    add_action('woocommerce_checkout_process', array($this, 'validate_vat_number'));
    add_action('woocommerce_checkout_update_order_meta', array($this, 'save_vat_number'));
    add_filter('woocommerce_calc_tax', array($this, 'maybe_exempt_vat'), 10, 5);

    // Admin settings
    add_filter('woocommerce_get_settings_tax', array($this, 'add_vat_settings'), 10, 2);
    add_action('admin_init', array($this, 'register_clear_cache_action'));
  }

  public function add_vat_number_field($checkout)
  {
    woocommerce_form_field('vat_number', array(
      'type' => 'text',
      'class' => array('form-row-wide'),
      'label' => __('VAT Number', 'wp-eu-vat'),
      'placeholder' => __('Enter VAT Number', 'wp-eu-vat'),
    ), $checkout->get_value('vat_number'));
  }

  public function validate_vat_number()
  {
    $vat_number = $this->posted_vat_number();
    if ($vat_number !== '' && $this->check_vat_number($vat_number) === 'invalid') {
      wc_add_notice(__('Invalid VAT number. Please check and try again.', 'wp-eu-vat'), 'error');
    }
  }

  public function save_vat_number($order_id)
  {
    $vat_number = $this->posted_vat_number();
    $order = $vat_number !== '' ? wc_get_order($order_id) : null;
    if (!$order) {
      return;
    }

    $status = $this->check_vat_number($vat_number);
    // HPOS compatible way to save order meta
    $order->update_meta_data('_vat_number', $vat_number);
    $order->update_meta_data('_vat_number_status', $status);
    if ($status === 'unverified') {
      $order->add_order_note(__('The VAT number could not be checked with VIES, so VAT was charged.', 'wp-eu-vat'));
    }
    $order->save();
  }

  /**
   * Remove VAT for a business in another EU country whose VAT number is
   * confirmed. Domestic businesses pay VAT: the reverse charge applies only
   * to sales between member states.
   */
  public function maybe_exempt_vat($taxes, $price, $rates, $price_includes_tax, $suppress_rounding)
  {
    $vat_number = $this->posted_vat_number();
    if ($vat_number === '' || !function_exists('WC') || !WC()->customer) {
      return $taxes;
    }

    $vat_country = substr($vat_number, 0, 2);
    if ($vat_country === self::vat_prefix(WC()->countries->get_base_country())) {
      return $taxes;
    }
    // The VAT number must belong to the country the order is billed to.
    if ($vat_country !== self::vat_prefix(WC()->customer->get_billing_country())) {
      return $taxes;
    }

    return $this->check_vat_number($vat_number) === 'valid' ? array() : $taxes;
  }

  /**
   * The VAT number sent with the checkout, upper case without spaces, dots
   * or dashes. The order review refresh sends the form as one serialized
   * post_data field.
   */
  private function posted_vat_number()
  {
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce checks the checkout nonce; only a VAT number is read.
    $raw = '';
    if (isset($_POST['vat_number'])) {
      $raw = sanitize_text_field(wp_unslash($_POST['vat_number']));
    } elseif (isset($_POST['post_data'])) {
      parse_str(sanitize_text_field(wp_unslash($_POST['post_data'])), $data);
      $raw = isset($data['vat_number']) ? sanitize_text_field((string) $data['vat_number']) : '';
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing
    return strtoupper((string) preg_replace('/[\s.\-]+/', '', $raw));
  }

  /** The VAT number prefix of a country: GR's is EL. */
  private static function vat_prefix($country)
  {
    return $country === 'GR' ? 'EL' : (string) $country;
  }

  /**
   * @return string 'valid', 'invalid', or 'unverified' when VIES could not
   *                be asked (checkout goes on, VAT is charged)
   */
  private function check_vat_number($vat_number)
  {
    if (!isset($this->checked[$vat_number])) {
      $this->checked[$vat_number] = $this->is_valid_vat_number($vat_number);
    }
    return $this->checked[$vat_number];
  }

  private function is_valid_vat_number($vat_number)
  {
    $country_code = substr($vat_number, 0, 2);
    $vat_number = substr($vat_number, 2);

    if (!in_array($country_code, $this->eu_countries, true)) {
      return 'invalid';
    }

    // Basic format validation
    $formats = array(
      'AT' => '/^U[0-9]{8}$/',
      'BE' => '/^0[0-9]{9}$/',
      'BG' => '/^[0-9]{9,10}$/',
      'HR' => '/^[0-9]{11}$/',
      'CY' => '/^[0-9]{8}[A-Z]$/',
      'CZ' => '/^[0-9]{8,10}$/',
      'DK' => '/^[0-9]{8}$/',
      'EE' => '/^[0-9]{9}$/',
      'FI' => '/^[0-9]{8}$/',
      'FR' => '/^[0-9A-Z]{2}[0-9]{9}$/',
      'DE' => '/^[0-9]{9}$/',
      'EL' => '/^[0-9]{9}$/',
      'HU' => '/^[0-9]{8}$/',
      'IE' => '/^[0-9]{7}[A-Z]{1,2}$/',
      'IT' => '/^[0-9]{11}$/',
      'LV' => '/^[0-9]{11}$/',
      'LT' => '/^([0-9]{9}|[0-9]{12})$/',
      'LU' => '/^[0-9]{8}$/',
      'MT' => '/^[0-9]{8}$/',
      'NL' => '/^[0-9]{9}B[0-9]{2}$/',
      'PL' => '/^[0-9]{10}$/',
      'PT' => '/^[0-9]{9}$/',
      'RO' => '/^[0-9]{2,10}$/',
      'SK' => '/^[0-9]{10}$/',
      'SI' => '/^[0-9]{8}$/',
      'ES' => '/^[0-9A-Z][0-9]{7}[0-9A-Z]$/',
      'SE' => '/^[0-9]{12}$/'
    );

    if (!isset($formats[$country_code]) || !preg_match($formats[$country_code], $vat_number)) {
      return 'invalid';
    }

    return $this->validate_vat_with_service($country_code, $vat_number);
  }

  private function validate_vat_with_service($country_code, $vat_number)
  {
    // Check if VIES validation is enabled
    $vies_enabled = get_option('eu_vat_enable_vies', 'yes') === 'yes';

    if (!$vies_enabled) {
      // VIES validation is disabled by the shop: the format is enough
      return 'valid';
    }

    // Check cache first
    $cache_key = 'vat_validation_' . md5($country_code . $vat_number);
    $cached_result = get_transient($cache_key);

    if ($cached_result === 'valid' || $cached_result === 'invalid') {
      return $cached_result;
    }

    try {
      // VIES SOAP endpoint
      $wsdl = 'https://ec.europa.eu/taxation_customs/vies/checkVatService.wsdl';

      // Check if SOAP extension is available
      if (!class_exists('SoapClient')) {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        error_log('WP EU VAT: SOAP extension not available; VAT numbers cannot be verified.');
        return 'unverified';
      }

      $client = new SoapClient($wsdl, array(
        'connection_timeout' => 10,
        'exceptions' => true,
        'cache_wsdl' => WSDL_CACHE_BOTH
      ));

      $params = array(
        'countryCode' => $country_code,
        'vatNumber' => $vat_number
      );

      $response = $client->checkVat($params);

      // Get cache duration from settings (in hours)
      $cache_duration = absint(get_option('eu_vat_cache_duration', 24));
      $cache_duration_seconds = $cache_duration * HOUR_IN_SECONDS;

      // Cache the result
      $is_valid = isset($response->valid) && $response->valid === true;
      set_transient($cache_key, $is_valid ? 'valid' : 'invalid', $cache_duration_seconds);

      return $is_valid ? 'valid' : 'invalid';

    } catch (SoapFault $e) {
      // When VIES cannot be asked the checkout goes on, but with VAT: an
      // unconfirmed number must not remove it.
      // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
      error_log('WP EU VAT: VIES validation error - ' . $e->getMessage());
      return 'unverified';

    } catch (Exception $e) {
      // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
      error_log('WP EU VAT: Unexpected error during VAT validation - ' . $e->getMessage());
      return 'unverified';
    }
  }

  /**
   * Add VAT settings to WooCommerce Tax settings
   */
  public function add_vat_settings($settings, $current_section)
  {
    if ($current_section === '') {
      $vat_settings = array(
        array(
          'title' => __('EU VAT Validation', 'wp-eu-vat'),
          'type' => 'title',
          'desc' => __('Configure EU VAT number validation settings', 'wp-eu-vat'),
          'id' => 'eu_vat_validation_options'
        ),
        array(
          'title' => __('Enable VIES Validation', 'wp-eu-vat'),
          'desc' => __('Validate VAT numbers against the European VIES system in real-time', 'wp-eu-vat'),
          'id' => 'eu_vat_enable_vies',
          'default' => 'yes',
          'type' => 'checkbox'
        ),
        array(
          'title' => __('Cache Duration', 'wp-eu-vat'),
          'desc' => __('How long to cache validation results (in hours)', 'wp-eu-vat'),
          'id' => 'eu_vat_cache_duration',
          'default' => '24',
          'type' => 'number',
          'custom_attributes' => array(
            'min' => '1',
            'max' => '168'
          )
        ),
        array(
          'title' => __('Clear VAT Cache', 'wp-eu-vat'),
          'desc' => __('Clear all cached VAT validation results', 'wp-eu-vat'),
          'id' => 'eu_vat_clear_cache',
          'type' => 'button',
          'desc_tip' => true,
        ),
        array(
          'title'    => __( 'Uninstall', 'wp-eu-vat' ),
          'desc'     => __( 'Keep data when the plugin is deleted', 'wp-eu-vat' ),
          'desc_tip' => __( 'When unticked, deleting the plugin from the Plugins screen also removes its settings and data.', 'wp-eu-vat' ),
          'id'       => 'eu_vat_keep_data',
          'type'     => 'checkbox',
          'default'  => 'no',
        ),
        array(
          'type' => 'sectionend',
          'id' => 'eu_vat_validation_options'
        )
      );

      // Insert VAT settings after the standard options
      $settings = array_merge($settings, $vat_settings);
    }

    return $settings;
  }

  /**
   * Register clear cache action handler
   */
  public function register_clear_cache_action()
  {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verification happens below
    if (isset($_GET['clear_vat_cache']) && current_user_can('manage_woocommerce')) {
      check_admin_referer('clear_vat_cache');
      $this->clear_vat_cache();
      wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=tax&cache_cleared=1'));
      exit;
    }

    // Show admin notice after clearing cache
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only, no action performed
    if (isset($_GET['cache_cleared']) && '1' === $_GET['cache_cleared']) {
      add_action('admin_notices', function () {
        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('VAT validation cache has been cleared.', 'wp-eu-vat') . '</p></div>';
      });
    }

    // Add clear cache button functionality
    add_action('woocommerce_admin_field_button', array($this, 'render_clear_cache_button'));
  }

  /**
   * Render clear cache button in WooCommerce settings
   */
  public function render_clear_cache_button($value)
  {
    if ('eu_vat_clear_cache' !== $value['id']) {
      return;
    }

    $clear_url = wp_nonce_url(
      admin_url('admin.php?page=wc-settings&tab=tax&clear_vat_cache=1'),
      'clear_vat_cache'
    );
    ?>
    <tr valign="top">
      <th scope="row" class="titledesc">
        <label for="<?php echo esc_attr($value['id']); ?>"><?php echo esc_html($value['title']); ?></label>
      </th>
      <td class="forminp forminp-<?php echo esc_attr(sanitize_title($value['type'])); ?>">
        <a href="<?php echo esc_url($clear_url); ?>" class="button button-secondary">
          <?php esc_html_e('Clear Cache Now', 'wp-eu-vat'); ?>
        </a>
        <p class="description"><?php echo esc_html($value['desc']); ?></p>
      </td>
    </tr>
    <?php
  }

  /**
   * Clear all VAT validation cache
   */
  public function clear_vat_cache()
  {
    global $wpdb;

    // Delete all transients that start with 'vat_validation_'
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->query(
      $wpdb->prepare(
        "DELETE FROM {$wpdb->options}
         WHERE option_name LIKE %s
         OR option_name LIKE %s",
        $wpdb->esc_like('_transient_vat_validation_') . '%',
        $wpdb->esc_like('_transient_timeout_vat_validation_') . '%'
      )
    );

    return true;
  }
}

new EU_VAT_Number_WooCommerce();
