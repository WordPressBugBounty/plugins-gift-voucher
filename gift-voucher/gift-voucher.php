<?php

/**
 * Plugin Name: Gift Cards (Gift Vouchers and Packages) (WooCommerce Supported)
 * Description: Let your customers buy gift cards/certificates for your services & products directly on your website.
 * Plugin URI: https://wp-giftcard.com/
 * Author: Codemenschen GmbH
 * Author URI: https://www.codemenschen.at/
 * Version: 5.0.0
 * Text Domain: gift-voucher
 * Domain Path: /languages
 * License: GNU General Public License v2.0 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * Plugin Variable: wpgiftv
 *
 * @package         Gift Cards
 * @author          Patrick Fuchshofer
 * @copyright       Copyright (c) 2020
 *
 */

if (!defined('ABSPATH')) exit;  // Exit if accessed directly

define('WPGIFT_VERSION', '5.0.0');
define('WPGIFT__MINIMUM_WP_VERSION', '5.3');
define('WPGIFT__PLUGIN_DIR', untrailingslashit(plugin_dir_path(__FILE__)));
define('WPGIFT__PLUGIN_URL', untrailingslashit(plugins_url(basename(plugin_dir_path(__FILE__)), basename(__FILE__))));
define('WPGIFT_PLUGIN_ROOT', plugin_dir_path(__FILE__));
define('WPGIFT_SESSION_KEY', 'wpgv-gift-voucher-data');
define('WPGIFT_INSTALL_DATE', 'wpgv-install-date');
define('WPGIFT_ADMIN_NOTICE_KEY', 'wpgv-hide-notice');
define('WPGV_PRODUCT_TYPE_SLUG', 'gift_voucher');
define('WPGV_PRODUCT_TYPE_NAME', 'Gift Card');
define('WPGV_DENOMINATION_ATTRIBUTE_SLUG', 'gift-voucher-amount');
define('WPGV_MAX_MESSAGE_CHARACTERS', 500);
define('WPGV_RECIPIENT_LIMIT', 999);
define('WPGV_STRIPE_WEBHOOK_SECRET_SYNC_VERSION', 1);
define('WPGV_GIFT_VOUCHER_NUMBER_META_KEY', 'wpgv_gift_voucher_number');
define('WPGV_AMOUNT_META_KEY', 'wpgv_gift_voucher_amount');
define('WPGV_YOUR_NAME_META_KEY', 'wpgv_your_name');
define('WPGV_RECIPIENT_NAME_META_KEY', 'wpgv_recipient_name');
define('WPGV_RECIPIENT_EMAIL_META_KEY', 'wpgv_recipient_email');
define('WPGV_YOUR_EMAIL_META_KEY', 'wpgv_your_email');
define('WPGV_MESSAGE_META_KEY', 'wpgv_message');

// Loaded at file scope, not on init, because voucher_posttype.php registers the
// post types on init priority 0 - earlier than the main require block below -
// and needs wpgv_unified_cpt_enabled() at that point. The file only declares
// constants and functions, so loading it this early is safe.
require_once(WPGIFT__PLUGIN_DIR . '/include/unified-cpt.php');
// Loaded at the top so the PDF link handler and the (de)activation hooks have it.
require_once(WPGIFT__PLUGIN_DIR . '/include/pdf-access.php');
require_once(WPGIFT__PLUGIN_DIR . '/include/renamed-texts.php');

if (is_admin()) {
  require_once(WPGIFT__PLUGIN_DIR . '/include/unified-cpt-admin.php');
  require_once(WPGIFT__PLUGIN_DIR . '/include/unified-cpt-metabox.php');
}

// Load the Cart/Checkout Blocks integration before WooCommerce initializes its
// block registries, while keeping classic pages on the existing flow.
function wpgv_load_blocks_integration()
{
  if (!wpgv_is_woocommerce_enable()) {
    return;
  }

  require_once WPGIFT__PLUGIN_DIR . '/include/class-wpgv-blocks-integration.php';
  if (function_exists('wpgv_register_blocks_integration')) {
    wpgv_register_blocks_integration();
  }
}

if (did_action('woocommerce_blocks_loaded')) {
  wpgv_load_blocks_integration();
} else {
  add_action('woocommerce_blocks_loaded', 'wpgv_load_blocks_integration', 10);
}

if (!class_exists('WP_List_Table')) {
  require_once(ABSPATH . 'wp-admin/includes/class-wp-list-table.php');
}
function wpgv_db_table_exists($table_name)
{
  global $wpdb;

  return (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table_name)));
}

function wpgv_db_column_exists($table_name, $column_name)
{
  global $wpdb;

  if (!wpgv_db_table_exists($table_name)) {
    return false;
  }

  return (bool) $wpdb->get_var("SHOW COLUMNS FROM `{$table_name}` LIKE '{$column_name}'");
}

/**
 * Add giftvouchers_list.template_kind and settle it for existing orders.
 *
 * Named rather than inlined into the admin_init closure so tests can drive the
 * upgrade directly instead of having to load an admin page first.
 *
 * Idempotent: the column is only added when missing, and the backfill only
 * touches rows that are still NULL.
 *
 * @return int Rows backfilled in this call.
 */
function wpgv_upgrade_template_kind_column()
{
  global $wpdb;

  $list = $wpdb->prefix . 'giftvouchers_list';

  if (!wpgv_db_table_exists($list)) {
    return 0;
  }

  // template_id is a polymorphic foreign key: it addresses giftvouchers_template
  // for standard orders and a voucher_template post for modern ones, with no
  // discriminator column. The two id spaces can collide, so resolving it by
  // inspection can rebuild an old voucher from the wrong template. This column
  // records the answer once. See upgrade/01-hop-nhat-item-card-template.md 2.4.
  if (!wpgv_db_column_exists($list, 'template_kind')) {
    $wpdb->query("ALTER TABLE `{$list}` ADD template_kind VARCHAR(20) DEFAULT NULL");
  }

  return wpgv_backfill_template_kind();
}

/**
 * Record the resolved template kind on orders that predate the template_kind column.
 *
 * Prefers the wpgv_pdf_template_kind meta that newer orders already store, and
 * falls back to the legacy guess for older ones. Rows that cannot be resolved are
 * left NULL so the resolver keeps guessing for them - that is no worse than the
 * behaviour before this column existed.
 *
 * Idempotent: only touches rows whose template_kind is still NULL, and processes
 * a bounded batch per call so large sites do not time out on a single page load.
 *
 * @param int $batch Maximum rows to inspect in this call.
 * @return int Number of rows written in this call.
 */
function wpgv_backfill_template_kind($batch = 500)
{
  global $wpdb;

  $list = $wpdb->prefix . 'giftvouchers_list';

  if (!wpgv_db_column_exists($list, 'template_kind')) {
    return 0;
  }

  $rows = $wpdb->get_results($wpdb->prepare(
    "SELECT * FROM `{$list}` WHERE template_kind IS NULL LIMIT %d",
    max(1, (int) $batch)
  ));

  if (!$rows) {
    return 0;
  }

  $written = 0;

  foreach ($rows as $row) {
    // Newer orders already stored the answer when their PDF was built.
    $kind = (string) get_post_meta($row->id, 'wpgv_pdf_template_kind', true);

    if ($kind === '' && function_exists('wpgv_get_voucher_template_kind_by_guess')) {
      $resolved = wpgv_get_voucher_template_kind_by_guess($row);
      $kind = isset($resolved['kind']) ? (string) $resolved['kind'] : '';
    }

    if ($kind === '' || $kind === 'unknown') {
      continue;
    }

    $wpdb->update($list, array('template_kind' => $kind), array('id' => (int) $row->id));
    $written++;
  }

  return $written;
}

function wpgv_db_has_unique_index_for_column($table_name, $column_name)
{
  global $wpdb;

  if (!wpgv_db_table_exists($table_name)) {
    return false;
  }

  $column_name = sanitize_key($column_name);
  if ($column_name === '') {
    return false;
  }

  return (bool) $wpdb->get_var(
    $wpdb->prepare(
      "SHOW INDEX FROM `{$table_name}` WHERE Column_name = %s AND Non_unique = %d",
      $column_name,
      0
    )
  );
}

function wpgv_couponcode_has_duplicates()
{
  global $wpdb;

  $table_name = $wpdb->prefix . 'giftvouchers_list';
  if (!wpgv_db_table_exists($table_name) || !wpgv_db_column_exists($table_name, 'couponcode')) {
    return false;
  }

  $duplicate_code = $wpdb->get_var(
    "SELECT couponcode
    FROM `{$table_name}`
    GROUP BY couponcode
    HAVING COUNT(*) > 1
    LIMIT 1"
  );

  return !empty($duplicate_code);
}

function wpgv_normalize_decimal_amount($raw_value)
{
  if (is_int($raw_value) || is_float($raw_value)) {
    return round((float) $raw_value, 2);
  }

  $raw_value = sanitize_text_field(wp_unslash((string) $raw_value));
  $raw_value = preg_replace('/\s+/', '', $raw_value);
  $raw_value = preg_replace('/[^0-9,.\-]/', '', $raw_value);

  if ($raw_value === '' || $raw_value === null) {
    return null;
  }

  if (strpos($raw_value, ',') !== false && strpos($raw_value, '.') !== false) {
    $raw_value = str_replace(',', '', $raw_value);
  } elseif (strpos($raw_value, ',') !== false) {
    $raw_value = str_replace(',', '.', $raw_value);
  }

  if (!is_numeric($raw_value)) {
    return null;
  }

  return round((float) $raw_value, 2);
}

function wpgv_get_stripe_amount_minor_units($raw_amount)
{
  $amount = wpgv_normalize_decimal_amount($raw_amount);
  if ($amount === null) {
    return null;
  }

  return (int) round($amount * 100);
}

function wpgv_get_stripe_order_binding_metadata($voucher_id, $order_key, $raw_amount, $currency_code)
{
  $amount_minor = wpgv_get_stripe_amount_minor_units($raw_amount);

  return array(
    'voucher_id'   => (string) absint($voucher_id),
    'order_key'    => sanitize_text_field((string) $order_key),
    'amount_minor' => $amount_minor === null ? '' : (string) $amount_minor,
    'currency'     => strtoupper(sanitize_text_field((string) $currency_code)),
  );
}

function wpgv_normalize_stripe_metadata($metadata)
{
  if ($metadata instanceof \Stripe\StripeObject) {
    $metadata = $metadata->toArray();
  } elseif (is_object($metadata)) {
    $metadata = get_object_vars($metadata);
  }

  if (!is_array($metadata)) {
    return array();
  }

  return array_map(
    static function ($value) {
      return sanitize_text_field((string) $value);
    },
    $metadata
  );
}

function wpgv_stripe_metadata_matches_expected($metadata, $expected_metadata)
{
  $metadata = wpgv_normalize_stripe_metadata($metadata);

  foreach ($expected_metadata as $key => $expected_value) {
    $expected_value = sanitize_text_field((string) $expected_value);
    if ($expected_value === '' || !isset($metadata[$key]) || !hash_equals($expected_value, (string) $metadata[$key])) {
      return false;
    }
  }

  return true;
}

function wpgv_is_stripe_checkout_session_bound_to_voucher($checkout_session, $expected_metadata)
{
  if (!is_object($checkout_session) || !method_exists($checkout_session, 'jsonSerialize')) {
    return false;
  }

  $session_data = $checkout_session->jsonSerialize();
  $expected_amount_minor = isset($expected_metadata['amount_minor']) ? (int) $expected_metadata['amount_minor'] : null;
  $expected_currency = isset($expected_metadata['currency']) ? strtoupper($expected_metadata['currency']) : '';
  $expected_voucher_id = isset($expected_metadata['voucher_id']) ? (string) $expected_metadata['voucher_id'] : '';

  if (($session_data['mode'] ?? '') !== 'payment') {
    return false;
  }

  if (($session_data['payment_status'] ?? '') !== 'paid') {
    return false;
  }

  if (isset($session_data['status']) && $session_data['status'] !== 'complete') {
    return false;
  }

  if (
    isset($session_data['client_reference_id']) &&
    $expected_voucher_id !== '' &&
    (string) $session_data['client_reference_id'] !== $expected_voucher_id
  ) {
    return false;
  }

  if ($expected_amount_minor === null || !isset($session_data['amount_total']) || (int) $session_data['amount_total'] !== $expected_amount_minor) {
    return false;
  }

  if ($expected_currency === '' || strtoupper((string) ($session_data['currency'] ?? '')) !== $expected_currency) {
    return false;
  }

  return wpgv_stripe_metadata_matches_expected($session_data['metadata'] ?? array(), $expected_metadata);
}

function wpgv_is_stripe_payment_intent_bound_to_voucher($payment_intent, $expected_metadata)
{
  if (!is_object($payment_intent)) {
    return false;
  }

  $expected_amount_minor = isset($expected_metadata['amount_minor']) ? (int) $expected_metadata['amount_minor'] : null;
  $expected_currency = isset($expected_metadata['currency']) ? strtoupper($expected_metadata['currency']) : '';

  if (($payment_intent->status ?? '') !== 'succeeded') {
    return false;
  }

  if ($expected_amount_minor === null || !isset($payment_intent->amount) || (int) $payment_intent->amount !== $expected_amount_minor) {
    return false;
  }

  if ($expected_currency === '' || strtoupper((string) ($payment_intent->currency ?? '')) !== $expected_currency) {
    return false;
  }

  return wpgv_stripe_metadata_matches_expected($payment_intent->metadata ?? array(), $expected_metadata);
}

/**
 * Validate a legacy Stripe Checkout Session which predates binding metadata.
 * This is used only by the customer success-page fallback, never by webhooks.
 */
function wpgv_is_legacy_stripe_checkout_session_bound_to_voucher($checkout_session, $amount_minor, $currency)
{
  if (!is_object($checkout_session) || !method_exists($checkout_session, 'jsonSerialize')) {
    return false;
  }

  $session_data = $checkout_session->jsonSerialize();
  return ($session_data['mode'] ?? '') === 'payment'
    && ($session_data['payment_status'] ?? '') === 'paid'
    && (!isset($session_data['status']) || $session_data['status'] === 'complete')
    && isset($session_data['amount_total'])
    && (int) $session_data['amount_total'] === (int) $amount_minor
    && strtoupper((string) ($session_data['currency'] ?? '')) === strtoupper((string) $currency);
}

function wpgv_is_legacy_stripe_payment_intent_bound_to_voucher($payment_intent, $amount_minor, $currency)
{
  return is_object($payment_intent)
    && ($payment_intent->status ?? '') === 'succeeded'
    && isset($payment_intent->amount)
    && (int) $payment_intent->amount === (int) $amount_minor
    && strtoupper((string) ($payment_intent->currency ?? '')) === strtoupper((string) $currency);
}

/**
 * Stripe API version every plugin request is made with.
 *
 * The bundled stripe-php library does not pin a version, so requests used the
 * account's default. Accounts created on or after Stripe's 2026-09-30 release
 * default to a version that rejects payment_method_types when creating a
 * Checkout Session, which the plugin sends to offer card (and iDEAL) only: the
 * session failed with a 400 and buyers saw "Stripe session creation failed".
 * Pinning a version keeps the same behaviour on every account whatever its
 * default. The fields the plugin reads (session url, id, metadata,
 * payment_intent, status; payment intent status, amount, currency, metadata)
 * are the same in this version as in the older ones.
 */
define('WPGV_STRIPE_API_VERSION', '2024-06-20');

/**
 * Set the Stripe secret key and the pinned API version before any Stripe call.
 *
 * @param string $secret_key Stripe secret key from the plugin settings.
 * @return void
 */
function wpgv_stripe_set_api($secret_key)
{
  \Stripe\Stripe::setApiKey($secret_key);
  \Stripe\Stripe::setApiVersion(WPGV_STRIPE_API_VERSION);
}

/**
 * Log a failed Checkout Session creation and build the message for the buyer.
 *
 * Buyers only see the generic message. A logged-in administrator testing the
 * form also sees Stripe's own reason (invalid key, restricted key without
 * Checkout write access, host blocking api.stripe.com, inactive account), so
 * the cause does not have to be guessed. Anything that looks like a Stripe key
 * is masked before it is logged or shown.
 *
 * @param Exception $ex         The exception thrown by the Stripe library.
 * @param int|string $voucher_id Voucher order the session was created for.
 * @return string Message for wp_send_json_error().
 */
/**
 * What FILTER_SANITIZE_STRING did (deprecated since PHP 8.1), for the voucher preview pages:
 * quotes become &#39; and &#34;, then tags are stripped, with "<" followed by white space
 * also starting a tag. Arrays are handled element by element, other types give false.
 *
 * @param mixed $value Raw request value.
 * @return mixed
 */
function wpgv_legacy_sanitize_string($value)
{
  if (is_array($value)) {
    return array_map('wpgv_legacy_sanitize_string', $value);
  }
  if (!is_string($value)) {
    return false;
  }
  $value = str_replace(array("'", '"'), array('&#39;', '&#34;'), $value);
  $value = preg_replace('/<(?=\s)/', '<_', $value);
  return strip_tags($value); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags -- same engine as FILTER_SANITIZE_STRING; wp_strip_all_tags() also trims and drops script bodies.
}

function wpgv_stripe_session_error_message($ex, $voucher_id = '')
{
  $generic = 'Stripe session creation failed.';
  if (!($ex instanceof Exception) && !($ex instanceof Throwable)) {
    return $generic;
  }

  $reason = trim(preg_replace('/\b(sk|rk|pk)_(live|test)_[A-Za-z0-9*]+/', '$1_$2_***', (string) $ex->getMessage()));
  $details = get_class($ex);
  if (method_exists($ex, 'getHttpStatus') && $ex->getHttpStatus()) {
    $details .= ' HTTP ' . $ex->getHttpStatus();
  }
  if (method_exists($ex, 'getStripeCode') && $ex->getStripeCode()) {
    $details .= ' code=' . $ex->getStripeCode();
  }
  error_log(sprintf('WPGV: Stripe session creation failed for voucher %s. %s: %s', $voucher_id, $details, $reason));

  if ($reason !== '' && current_user_can('manage_options')) {
    return 'Stripe session creation failed: ' . $reason;
  }

  return $generic;
}

function wpgv_is_stripe_webhook_fulfillment_enabled()
{
  return (bool) get_option('wpgv_stripe_webhook_fulfillment_enabled', 1);
}

function wpgv_get_public_voucher_value_limits($setting_options)
{
  $min_amount = isset($setting_options->voucher_min_value) && $setting_options->voucher_min_value !== ''
    ? max(0, (float) $setting_options->voucher_min_value)
    : 1.0;
  $max_amount = isset($setting_options->voucher_max_value) && $setting_options->voucher_max_value !== ''
    ? max(0, (float) $setting_options->voucher_max_value)
    : 10000.0;

  if ($max_amount > 0 && $max_amount < $min_amount) {
    $max_amount = $min_amount;
  }

  return array($min_amount, $max_amount);
}

function wpgv_validate_public_voucher_amount($raw_value, $setting_options)
{
  $amount = wpgv_normalize_decimal_amount($raw_value);
  if ($amount === null) {
    return new WP_Error('wpgv_invalid_amount', __('Invalid gift card amount supplied.', 'gift-voucher'));
  }

  list($min_amount, $max_amount) = wpgv_get_public_voucher_value_limits($setting_options);

  if ($amount <= 0) {
    return new WP_Error('wpgv_invalid_amount', __('Gift card amount must be greater than zero.', 'gift-voucher'));
  }

  if ($min_amount > 0 && $amount < $min_amount) {
    return new WP_Error(
      'wpgv_amount_too_low',
      sprintf(
        /* translators: %s: minimum voucher value */
        __('Gift card amount must be at least %s.', 'gift-voucher'),
        wpgv_price_format($min_amount)
      )
    );
  }

  if ($max_amount > 0 && $amount > $max_amount) {
    return new WP_Error(
      'wpgv_amount_too_high',
      sprintf(
        /* translators: %s: maximum voucher value */
        __('Gift card amount must not exceed %s.', 'gift-voucher'),
        wpgv_price_format($max_amount)
      )
    );
  }

  return $amount;
}

function wpgv_get_configured_extra_charge($option_name)
{
  $extra_charge = get_option($option_name);
  $amount = wpgv_normalize_decimal_amount($extra_charge);

  return ($amount === null || $amount < 0) ? 0.0 : $amount;
}

/**
 * Picture URL for a Stripe Checkout line: the attachment's full-size URL, else the
 * fallback URL, else ''. wp_get_attachment_image_src() returns an array; passing that
 * on went out to Stripe as the text "Array".
 */
function wpgv_stripe_image_url($attachment_id, $fallback_url = '')
{
  $src = $attachment_id ? wp_get_attachment_image_src((int) $attachment_id, 'full') : false;
  $url = $src ? $src[0] : (string) $fallback_url;

  return esc_url_raw(trim($url), array('http', 'https'));
}

/**
 * product_data for a Stripe Checkout line. The picture is left out when there is
 * none: Stripe refuses an empty image URL, and the whole checkout failed with it.
 */
function wpgv_stripe_product_data($name, $image_url)
{
  $data = array('name' => (string) $name);
  if ($image_url !== '') {
    $data['images'] = array($image_url);
  }

  return $data;
}

/**
 * The locale for a PayPal order, from the site's language; '' when there is none to send.
 *
 * Without one PayPal ignores the buyer's browser and picks a language itself. PayPal refuses
 * the whole order for a value like en_AU, de-DE-formal or an empty string, so the WordPress
 * locale is reduced to language-REGION (de_DE_formal => de-DE) and anything else is left out.
 * Filter wpgv_paypal_locale to choose another language, or return '' to leave it to PayPal.
 */
function wpgv_paypal_locale()
{
  $parts = explode('_', (string) get_locale());
  $locale = (isset($parts[1]) && preg_match('/^[A-Z]{2}$/', $parts[1])) ? $parts[0] . '-' . $parts[1] : $parts[0];
  $locale = str_replace('_', '-', (string) apply_filters('wpgv_paypal_locale', $locale));

  return preg_match('/^[a-z]{2}(-[A-Z]{2})?$/', $locale) ? $locale : '';
}

/** application_context of a PayPal order. */
function wpgv_paypal_application_context($cancel_url, $return_url)
{
  $context = array('cancel_url' => $cancel_url, 'return_url' => $return_url);
  $locale = wpgv_paypal_locale();
  if ($locale !== '') {
    $context['locale'] = $locale;
  }

  return $context;
}

/**
 * Answer an order whose form token no longer fits the visitor: the page is older than the
 * token's life, was served from a cache, or the visitor logged in or out since it opened.
 * The form scripts get a fresh token and send once more; nothing has been ordered yet.
 */
function wpgv_send_expired_form_error()
{
  wp_send_json_error(array(
    'message' => __('This page has expired. Please reload the page and try again.', 'gift-voucher'),
    'nonce_expired' => true,
  ));
}

/**
 * A fresh token for an order form. It gives nothing a visitor can not get by opening the
 * form's public page, and only proves the request comes from the site's own form.
 */
function wpgv_refresh_form_nonce_func()
{
  nocache_headers();

  $actions = array(
    'voucher' => 'voucher_form_verify',
    'items' => 'wpgv_giftitems_form_verify',
    'card' => 'wpgv_giftitems_form_verify',
  );
  $form = isset($_POST['form']) ? sanitize_key(wp_unslash($_POST['form'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- it hands out the nonce.
  if (!isset($actions[$form])) {
    wp_send_json_error(array('message' => __('Unknown form.', 'gift-voucher')), 400);
  }

  wp_send_json_success(array('nonce' => wp_create_nonce($actions[$form])));
}
add_action('wp_ajax_nopriv_wpgv_refresh_form_nonce', 'wpgv_refresh_form_nonce_func');
add_action('wp_ajax_wpgv_refresh_form_nonce', 'wpgv_refresh_form_nonce_func');

function wpgv_get_shipping_charge_amount($shipping_type, $shipping_method, $setting_options)
{
  $shipping_type = sanitize_text_field((string) $shipping_type);
  $shipping_method = sanitize_text_field((string) $shipping_method);

  if ($shipping_type !== 'shipping_as_post') {
    return 0.0;
  }

  if ($shipping_method === '') {
    return new WP_Error('wpgv_invalid_shipping_method', __('Invalid shipping method selected.', 'gift-voucher'));
  }

  $configured_methods = isset($setting_options->shipping_method) ? (string) $setting_options->shipping_method : '';
  foreach (explode(',', $configured_methods) as $method) {
    if ($method === '') {
      continue;
    }

    $parts = explode(':', $method, 2);
    $configured_amount = wpgv_normalize_decimal_amount($parts[0] ?? '');
    $configured_label = trim(stripslashes($parts[1] ?? ''));

    if ($configured_label !== '' && hash_equals($configured_label, $shipping_method)) {
      return ($configured_amount === null || $configured_amount < 0) ? 0.0 : $configured_amount;
    }
  }

  return new WP_Error('wpgv_invalid_shipping_method', __('Invalid shipping method selected.', 'gift-voucher'));
}

/**
 * Validate a payment method posted by an unauthenticated buyer.
 *
 * The public order handlers write the posted value straight into
 * `giftvouchers_list.pay_method`, and that column decides how the success page
 * verifies the order. 'Per Invoice' in particular skips payment verification by
 * design, so an unvalidated value lets a buyer select a gateway the shop owner
 * has switched off and receive the voucher PDF without paying.
 *
 * @param string $payment_method Raw payment method from the request.
 * @param object $setting_options Row from the giftvouchers_setting table.
 * @return string|WP_Error The accepted payment method, or WP_Error when disabled.
 */
function wpgv_validate_public_payment_method($payment_method, $setting_options)
{
  $payment_method = trim(sanitize_text_field((string) $payment_method));

  $gateway_settings = array(
    'Paypal'      => 'paypal',
    'Sofort'      => 'sofort',
    'Stripe'      => 'stripe',
    'Per Invoice' => 'per_invoice',
  );

  if (!isset($gateway_settings[$payment_method])) {
    return new WP_Error('wpgv_invalid_payment_method', __('Invalid payment method selected.', 'gift-voucher'));
  }

  // The rest of the plugin reads these columns as truthy flags, so keep the
  // same semantics here instead of requiring an exact integer 1.
  $setting_key = $gateway_settings[$payment_method];
  $is_enabled = is_object($setting_options) && !empty($setting_options->$setting_key);

  if (!$is_enabled) {
    return new WP_Error('wpgv_payment_method_disabled', __('The selected payment method is not available.', 'gift-voucher'));
  }

  return $payment_method;
}

function wpgv_couponcode_exists($couponcode, $exclude_id = 0)
{
  global $wpdb;

  $couponcode = sanitize_text_field((string) $couponcode);
  if ($couponcode === '') {
    return false;
  }

  $table_name = $wpdb->prefix . 'giftvouchers_list';
  if ($exclude_id > 0) {
    $existing_id = $wpdb->get_var(
      $wpdb->prepare(
        "SELECT id FROM `{$table_name}` WHERE couponcode = %s AND id != %d LIMIT 1",
        $couponcode,
        absint($exclude_id)
      )
    );
  } else {
    $existing_id = $wpdb->get_var(
      $wpdb->prepare(
        "SELECT id FROM `{$table_name}` WHERE couponcode = %s LIMIT 1",
        $couponcode
      )
    );
  }

  return !empty($existing_id);
}

function wpgv_generate_unique_couponcode($max_attempts = 50)
{
  $max_attempts = max(1, (int) $max_attempts);

  for ($attempt = 0; $attempt < $max_attempts; $attempt++) {
    try {
      $couponcode = (string) random_int(1000000000000000, 9999999999999999);
    } catch (Exception $exception) {
      return new WP_Error('wpgv_couponcode_rng_failed', __('Unable to generate a secure gift card code.', 'gift-voucher'));
    }

    if (!wpgv_couponcode_exists($couponcode)) {
      return $couponcode;
    }
  }

  return new WP_Error('wpgv_couponcode_generation_failed', __('Unable to generate a unique gift card code.', 'gift-voucher'));
}

function wpgv_sanitize_voucher_pdf_basename($value)
{
  $value = sanitize_file_name((string) $value);
  $value = preg_replace('/[^A-Za-z0-9_-]/', '', $value);

  return trim((string) $value, '._-');
}

function wpgv_get_voucher_pdf_filename($voucherpdf_link, $suffix = '')
{
  $voucherpdf_link = wpgv_sanitize_voucher_pdf_basename($voucherpdf_link);
  $suffix = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $suffix);

  if ($voucherpdf_link === '') {
    return '';
  }

  return $voucherpdf_link . $suffix . '.pdf';
}

function wpgv_get_voucher_pdf_url($voucherpdf_link, $suffix = '')
{
  $filename = wpgv_get_voucher_pdf_filename($voucherpdf_link, $suffix);
  if ($filename === '') {
    return '';
  }

  $upload = wp_get_upload_dir();

  return trailingslashit($upload['baseurl']) . 'voucherpdfuploads/' . rawurlencode($filename);
}

function wpgv_get_voucher_pdf_path($voucherpdf_link, $suffix = '')
{
  $filename = wpgv_get_voucher_pdf_filename($voucherpdf_link, $suffix);
  if ($filename === '') {
    return '';
  }

  return wpgv_pdf_get_upload_path($filename);
}

function wpgv_get_voucher_row_by_id($voucher_id)
{
  global $wpdb;

  $voucher_id = absint($voucher_id);
  if ($voucher_id <= 0) {
    return null;
  }

  return $wpdb->get_row(
    $wpdb->prepare(
      "SELECT * FROM `{$wpdb->prefix}giftvouchers_list` WHERE id = %d",
      $voucher_id
    )
  );
}

function wpgv_current_user_can_view_voucher_details($voucher_id)
{
  $voucher = wpgv_get_voucher_row_by_id($voucher_id);
  if (!$voucher) {
    return false;
  }

  if (current_user_can('manage_options') || current_user_can('manage_woocommerce')) {
    return true;
  }

  if (!is_user_logged_in()) {
    return false;
  }

  $current_user = wp_get_current_user();
  $current_email = isset($current_user->user_email) ? strtolower(trim((string) $current_user->user_email)) : '';
  if ($current_email === '') {
    return false;
  }

  $owner_emails = array_filter(array(
    strtolower(trim((string) $voucher->email)),
    strtolower(trim((string) $voucher->shipping_email)),
  ));

  return in_array($current_email, $owner_emails, true);
}

function wpgv_is_woocommerce_enable()
{
  global $wpdb;
  // Defensive: during activation/upgrade the plugin tables may not exist yet.
  // Check for the settings table before querying it to avoid warnings / output.
  $table_name = $wpdb->prefix . 'giftvouchers_setting';

  if (!wpgv_db_table_exists($table_name)) {
    // Table doesn't exist yet (activation / install context). Treat WooCommerce as disabled so
    // the conditional requires below won't include admin front-end files that may produce output.
    return false;
  }

  $options = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table_name} WHERE id = %d", 1));
  if (!$options) {
    return false;
  }

  return !empty($options->is_woocommerce_enable);
}

/**
 * True only when the plugin voucher form is enabled within active WooCommerce integration.
 *
 * @return bool
 */
function wpgv_is_woocommerce_redeem_form_enabled()
{
  return wpgv_is_woocommerce_enable() && (bool) get_option('wpgv_enable_woocommerce_redeem_form', 0);
}

/**
 * True when plugin vouchers may be entered through WooCommerce's native coupon UI.
 *
 * @return bool
 */
function wpgv_is_native_coupon_voucher_redemption_enabled()
{
  return wpgv_is_woocommerce_enable() && !wpgv_is_woocommerce_redeem_form_enabled();
}

/**
 * Ensure the Stripe webhook signing secret has a canonical option.
 *
 * This is intentionally a one-time admin migration. The secret cannot be
 * fetched from Stripe automatically; an administrator must enter it in the
 * Payment settings page. Existing non-empty values are never overwritten.
 */
function wpgv_sync_stripe_webhook_secret_option()
{
  $sync_version = (int) get_option('wpgv_stripe_webhook_secret_sync_version', 0);
  if ($sync_version >= WPGV_STRIPE_WEBHOOK_SECRET_SYNC_VERSION) {
    return;
  }

  if (get_option('wpgv_stripe_webhook_key', null) === null) {
    add_option('wpgv_stripe_webhook_key', '', '', false);
  }

  update_option(
    'wpgv_stripe_webhook_secret_sync_version',
    WPGV_STRIPE_WEBHOOK_SECRET_SYNC_VERSION,
    false
  );
}

/**
 * Let Composer load our copy of the Safe library when another plugin only claims to have loaded it.
 *
 * Composer remembers loaded "files" in a global shared by every plugin, keyed by package and path.
 * A plugin that ships Safe under its own namespace marks the same keys without defining the
 * Safe\ functions. Composer then skips our files and dompdf's CSS parser stops the site with
 * "Call to undefined function Safe\class_alias()". Must run before vendor/autoload.php.
 *
 * A file is released only when none of its functions exist: loading it next to a real copy of
 * Safe would redeclare them. Only the files the CSS parser uses are listed.
 */
function wpgv_release_missing_safe_files() {
  $files = array(
    'generated/classobj.php' => array('class_alias'),
    'generated/iconv.php'    => array('iconv_get_encoding', 'iconv_set_encoding', 'iconv'),
    'generated/pcre.php'     => array('preg_match_all', 'preg_match', 'preg_split'),
    'lib/special_cases.php'  => array('json_decode', 'apc_fetch', 'apcu_fetch', 'preg_replace', 'readdir', 'openssl_encrypt', 'socket_write'),
  );

  foreach ($files as $file => $functions) {
    $key = md5('thecodingmachine/safe:' . $file);
    if (empty($GLOBALS['__composer_autoload_files'][$key])) {
      continue;
    }
    foreach ($functions as $function) {
      if (function_exists('Safe\\' . $function)) {
        continue 2;
      }
    }
    unset($GLOBALS['__composer_autoload_files'][$key]);
  }
}

// Load translations and plugin files on init to avoid early translation notice (WP 6.7+)
add_action('init', function() {
  load_plugin_textdomain('gift-voucher', false, dirname(plugin_basename(__FILE__)) . '/languages');

  wpgv_release_missing_safe_files();
  require_once(WPGIFT__PLUGIN_DIR . '/vendor/autoload.php');
  require_once(WPGIFT__PLUGIN_DIR . '/vendor/sofort/payment/sofortLibSofortueberweisung.inc.php');
  require_once(WPGIFT__PLUGIN_DIR . '/admin.php');
  require_once(WPGIFT__PLUGIN_DIR . '/front.php');
  require_once(WPGIFT__PLUGIN_DIR . '/giftitems.php');
  require_once(WPGIFT__PLUGIN_DIR . '/include/pdf-wrapper.php');
  require_once(WPGIFT__PLUGIN_DIR . '/classes/voucher.php');
  require_once(WPGIFT__PLUGIN_DIR . '/classes/template.php');
  require_once(WPGIFT__PLUGIN_DIR . '/classes/wpgv-template-repository.php');
  require_once(WPGIFT__PLUGIN_DIR . '/classes/page_template.php');
  require_once(WPGIFT__PLUGIN_DIR . '/include/wpgv_voucher_pdf.php');
  require_once(WPGIFT__PLUGIN_DIR . '/include/wpgv_item_pdf.php');
  require_once(WPGIFT__PLUGIN_DIR . '/include/voucher_posttype.php');
  // If we are including this file during 'init' after priority 0 executed, the
  // post type registration hooks added in voucher_posttype.php won't have run
  // on this request. Register them immediately if needed so admin pages work.
  if (!post_type_exists('wpgv_voucher_product') && function_exists('wpgv_voucher_product_function')) {
    wpgv_voucher_product_function();
  }
  if (!taxonomy_exists('wpgv_voucher_category') && function_exists('wpgv_voucher_category_function')) {
    wpgv_voucher_category_function();
  }
  if (!post_type_exists('voucher_template') && function_exists('codemenschen_voucher_template')) {
    codemenschen_voucher_template();
  }
  if (!taxonomy_exists('category_voucher_template') && function_exists('codemenschen_voucher_template_category')) {
    codemenschen_voucher_template_category();
  }

  require_once(WPGIFT__PLUGIN_DIR . '/include/demo-content.php');
  require_once(WPGIFT__PLUGIN_DIR . '/include/voucher_metabox.php');
  require_once(WPGIFT__PLUGIN_DIR . '/include/voucher-shortcodes.php');
  require_once(WPGIFT__PLUGIN_DIR . '/include/stripewebhook.php');
  require_once(WPGIFT__PLUGIN_DIR . '/classes/wpgv-gift-voucher.php');
  require_once(WPGIFT__PLUGIN_DIR . '/classes/wpgv-gift-voucher-activity.php');
  require_once(WPGIFT__PLUGIN_DIR . '/include/stripe-fulfillment.php');
  require_once(WPGIFT__PLUGIN_DIR . '/giftcard.php');
  require_once(WPGIFT__PLUGIN_DIR . '/include/wpgv_giftcard_pdf.php');
  require_once(WPGIFT__PLUGIN_DIR . '/include/edit-order-voucher.php');
  require_once(WPGIFT__PLUGIN_DIR . '/include/receipt-functions.php');
  require_once(WPGIFT__PLUGIN_DIR . '/include/manual-order.php');
  require_once(WPGIFT__PLUGIN_DIR . '/include/admin_regenerate_modern_pdf.php');
  require_once(WPGIFT__PLUGIN_DIR . '/include/admin_regenerate_standard_pdf.php');
  require_once(WPGIFT__PLUGIN_DIR . '/include/db-transfer-common.php');
  require_once(WPGIFT__PLUGIN_DIR . '/include/export_giftcard_db.php');
  require_once(WPGIFT__PLUGIN_DIR . '/include/import_giftcard_db.php');

  if (wpgv_is_woocommerce_enable()) {
    require_once(WPGIFT__PLUGIN_DIR . '/classes/wpgv-voucher-product-list.php');
    require_once(WPGIFT__PLUGIN_DIR . '/include/wc_wpgv_voucher_pdf.php');
    require_once(WPGIFT__PLUGIN_DIR . '/classes/wpgv-check-plugin-active.php');
  }
}, 1);

add_action('init', function () {
  WPGiftVoucherAdminPages::get_instance();
});


add_action('admin_init', function () {

  wpgv_sync_stripe_webhook_secret_option();

  global $wpdb;
  $giftvouchers_list = $wpdb->prefix . 'giftvouchers_list';
  $giftvouchers_setting = $wpdb->prefix . 'giftvouchers_setting';

  if (wpgv_db_table_exists($giftvouchers_list)) {
    if (!wpgv_db_column_exists($giftvouchers_list, 'check_send_mail')) {
      $wpdb->query("ALTER TABLE `{$giftvouchers_list}` ADD check_send_mail VARCHAR(30) NOT NULL DEFAULT 'unsent'");
    }

    if (!wpgv_db_column_exists($giftvouchers_list, 'product_id')) {
      $wpdb->query("ALTER TABLE `{$giftvouchers_list}` ADD product_id BIGINT(20) UNSIGNED DEFAULT NULL");
    }

    if (!wpgv_db_column_exists($giftvouchers_list, 'order_id')) {
      $wpdb->query("ALTER TABLE `{$giftvouchers_list}` ADD order_id BIGINT(20) UNSIGNED DEFAULT NULL");
    }

    if (!wpgv_db_column_exists($giftvouchers_list, 'note_order')) {
      $wpdb->query("ALTER TABLE `{$giftvouchers_list}` ADD note_order VARCHAR(255) NOT NULL");
    }

    if (!wpgv_db_has_unique_index_for_column($giftvouchers_list, 'couponcode') && !wpgv_couponcode_has_duplicates()) {
      $wpdb->query("ALTER TABLE `{$giftvouchers_list}` ADD UNIQUE KEY `wpgv_couponcode_unique` (`couponcode`)");
    }

  }

  // One entry point instead of seven scattered calls: it gates on an
  // administrator, takes a lock, and stops running once there is nothing left.
  wpgv_run_pending_migrations();

  if (wpgv_db_table_exists($giftvouchers_setting)) {
    if (!wpgv_db_column_exists($giftvouchers_setting, 'is_order_form_enable')) {
      $wpdb->query("ALTER TABLE `{$giftvouchers_setting}` ADD is_order_form_enable TINYINT(1) DEFAULT 1");
    }

    if (wpgv_db_column_exists($giftvouchers_setting, 'portrait_mode_templates')) {
      $portrait_mode_templates = $wpdb->get_var("SELECT portrait_mode_templates FROM `{$giftvouchers_setting}` LIMIT 1");

      if (empty($portrait_mode_templates) || $portrait_mode_templates === '0') {
        $template_portail = 'template-voucher-portail-1.png, template-voucher-portail-2.png, template-voucher-portail-6.png';

        $wpdb->query($wpdb->prepare("
            UPDATE `{$giftvouchers_setting}`
            SET portrait_mode_templates = %s
            WHERE portrait_mode_templates = '' OR portrait_mode_templates IS NULL OR portrait_mode_templates = '0'
        ", $template_portail));
      }
    }
  }

  // Seed default quotes JSON if not exists
  $existing_quotes = get_option('wpgv_quotes', '');
  if ($existing_quotes === '' || $existing_quotes === false) {
    $default_quotes = array(
      __('Happy Birthday! Wishing you a day filled with joy and laughter.', 'gift-voucher'),
      __('Congratulations on your special day! Enjoy this little treat.', 'gift-voucher'),
      __('Thank you for everything you do. Hope you love this gift!', 'gift-voucher'),
      __('Wishing you all the best—may this gift bring a smile to your face!', 'gift-voucher'),
      __('With love and warm wishes—enjoy every moment!', 'gift-voucher'),
    );
    update_option('wpgv_quotes', wp_json_encode($default_quotes));
  }

  if (!current_user_can('manage_options')) {
    return false;
  }

  require_once(WPGIFT__PLUGIN_DIR . '/classes/class-nag.php');

  // Setup nag
  $nag = new WPGIFT_Nag();
  $nag->setup();
});



add_action('woocommerce_init', 'wpgv_files_loaded', 10, 1);
function wpgv_files_loaded()
{
  global $wpdb;
  $options = $wpdb->get_row("SELECT * FROM `{$wpdb->prefix}giftvouchers_setting` WHERE id = 1");

  if ($options->is_woocommerce_enable) {
    require_once(WPGIFT__PLUGIN_DIR . '/include/redeem-voucher.php');
    require_once(WPGIFT__PLUGIN_DIR . '/classes/wc-order-item-wpgv-gift-voucher.php');
    require_once(WPGIFT__PLUGIN_DIR . '/classes/data-stores/wc-order-item-wpgv-gift-voucher-data-store.php');

    require_once(WPGIFT__PLUGIN_DIR . '/classes/wpgv-gift-voucher-product.php');
    require_once(WPGIFT__PLUGIN_DIR . '/classes/wpgv-wc-product-gift-voucher.php');
    require_once(WPGIFT__PLUGIN_DIR . '/include/wpgv-product-settings.php');

    if (is_admin()) {
      require_once(WPGIFT__PLUGIN_DIR . '/admin/wpgv-gift-voucher-admin.php');
    }
  }
}

add_action('init', 'wpgv_voucher_imagesize_setup');
function wpgv_voucher_imagesize_setup()
{
  add_image_size('voucher-thumb', 300);
  add_image_size('voucher-medium', 450);
}

/** Setting menu link */
add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'wpgv_settings_page_link');
function wpgv_settings_page_link($links)
{
  $links[] = '<a href="' . admin_url('admin.php?page=voucher-setting') . '">' . __('Settings', 'gift-voucher') . '</a>';
  $links[] = '<a href="https://www.wp-giftcard.com/docs/documentation/" target="_blank">' . __('Documentation', 'gift-voucher') . '</a>';
  return $links;
}

function wpgv_front_enqueue()
{


  $translations = array(
    'ajaxurl' => admin_url('admin-ajax.php'),
    'not_equal_email' => __('This email must be different from above email.', 'gift-voucher'),
    'select_template' => __('Please select gift card template', 'gift-voucher'),
    'accept_terms' => __('Please accept the terms and conditions', 'gift-voucher'),
    'finish' => __('Finish', 'gift-voucher'),
    'next' => __('Continue', 'gift-voucher'),
    'previous' => __('Back', 'gift-voucher'),
    'submitted' => __('Submitted!', 'gift-voucher'),
    'error_occur' => __('Error occurred', 'gift-voucher'),
    'total_character' => __('Total Characters', 'gift-voucher'),
    'via_post' => __('Shipping via Post', 'gift-voucher'),
    'via_email' => __('Shipping via Email', 'gift-voucher'),
    'checkemail' => __('Please check email address.', 'gift-voucher'),
    'reload_to_retry' => __('Please reload the page to try again.', 'gift-voucher'),
    'required' => __('This field is required.', 'gift-voucher'),
    'remote' => __('Please fix this field.', 'gift-voucher'),
    'maxlength' => __('Please enter no more than {0} characters.', 'gift-voucher'),
    'email' => __('Please enter a valid email address.', 'gift-voucher'),
    'max' => __('Please enter a value less than or equal to {0}.', 'gift-voucher'),
    'min' => __('Please enter a value greater than or equal to {0}.', 'gift-voucher'),
    'preview' => __('This is Preview!', 'gift-voucher'),
    'text_value' => __('Value', 'gift-voucher'),
    'nonce'   => wp_create_nonce('wpgv_nonce_action'),
    'gift_voucher_session_nonce' => wp_create_nonce('wpgv_gift_voucher_session'),
  );
  wp_register_style('wpgv-voucher-style',  WPGIFT__PLUGIN_URL . '/assets/css/voucher-style.css', array(), WPGIFT_VERSION);
  // Versioned with the plugin so an update reaches browsers and page caches -
  // 4.8.1's open-price items and priced templates need the new scripts and
  // styles to work at all.
  wp_register_style('wpgv-item-style',  WPGIFT__PLUGIN_URL . '/assets/css/item-style.css', array(), WPGIFT_VERSION);
  wp_register_style('wpgv-slick-css',  WPGIFT__PLUGIN_URL . '/assets/css/slick.css');
  wp_register_style('wpgv-fontawesome-css',  WPGIFT__PLUGIN_URL . '/assets/css/font-awesome.min.css');
  wp_register_style('wpgv-voucher-template-fonts-css',  WPGIFT__PLUGIN_URL . '/assets/css/voucher-template-fonts.css', array(), WPGIFT_VERSION);
  wp_register_style('wpgv-voucher-template-style-css',  WPGIFT__PLUGIN_URL . '/assets/css/voucher-template-style.css');
  wp_register_script('wpgv-konva-min-js', WPGIFT__PLUGIN_URL . '/assets/js/konva.min.js', array('jquery'), '1.17.0', true);
  wp_register_script('wpgv-jspdf-js', WPGIFT__PLUGIN_URL . '/assets/js/jspdf.debug.js', array('jquery'), '1.5.3', true);
  wp_register_script('wpgv-jquery-validate', WPGIFT__PLUGIN_URL . '/assets/js/jquery.validate.min.js', array('jquery'), '1.17.0', true);
  wp_register_script('wpgv-jquery-steps', WPGIFT__PLUGIN_URL . '/assets/js/jquery.steps.min.js', array('jquery'), '1.1.0', true);
  wp_register_script('wpgv-voucher-script', WPGIFT__PLUGIN_URL  . '/assets/js/voucher-script.js', array('jquery'), WPGIFT_VERSION, true);
  wp_register_script('wpgv-item-script', WPGIFT__PLUGIN_URL  . '/assets/js/item-script.js', array('jquery'), WPGIFT_VERSION, true);
  wp_register_script('wpgv-woocommerce-script', WPGIFT__PLUGIN_URL  . '/assets/js/woocommerce-script.js', array('jquery'), '3.3.9.1', true);
  wp_register_script('wpgv-voucher-product', WPGIFT__PLUGIN_URL  . '/assets/js/wpgv-voucher-product.js', array('jquery'), WPGIFT_VERSION, true);
  wp_register_script('wpgv-slick-script', WPGIFT__PLUGIN_URL  . '/assets/js/slick.min.js', array('jquery'), WPGIFT_VERSION, true);
  wp_register_script('wpgv-voucher-template-script', WPGIFT__PLUGIN_URL  . '/assets/js/voucher-template-script.js', array('jquery'), WPGIFT_VERSION, true);
  if (wpgv_is_woocommerce_enable()) {
    $check_plugin = new WPGV_Check_Plugin_Active();
    if ($check_plugin->wpgv_check_woo_active()) {
      wp_localize_script('wpgv-voucher-product', 'wpgv', array(
        'ajaxurl'                       => admin_url('admin-ajax.php', 'relative'),
        'denomination_attribute_slug'   => WPGV_DENOMINATION_ATTRIBUTE_SLUG,
        'decimal_places'                => wc_get_price_decimals(),
        'max_message_characters'        => WPGV_MAX_MESSAGE_CHARACTERS,
        'i18n'                          => array(
          'custom_amount_required_error' => __('Required', 'gift-voucher'),
          // translators: %s is the currency symbol.
          'min_amount_error'          => sprintf(__('Minimum amount is %s', 'gift-voucher'), get_woocommerce_currency_symbol()),
          // translators: %s is the currency symbol.
          'max_amount_error'          => sprintf(__('Maximum amount is %s', 'gift-voucher'), get_woocommerce_currency_symbol()),
          'invalid_recipient_error'   => __('The "To" field should only contain email addresses. The following recipients do not look like valid email addresses:', 'gift-voucher'),
        ),
        'nonces' => array(
          'check_balance'             => wp_create_nonce('wpgv-gift-cards-check-balance'),
          'apply_gift_card'           => wp_create_nonce('wpgv-gift-cards-apply-gift-card'),
          'remove_card'               => wp_create_nonce('wpgv-gift-cards-remove-card'),
        )
      ));
    }
  }
  wp_localize_script('wpgv-voucher-script', 'frontend_ajax_object', $translations);
  wp_localize_script('wpgv-voucher-template-script', 'frontend_ajax_object', $translations);
  wp_localize_script('wpgv-item-script', 'frontend_ajax_object', $translations);
  wp_localize_script('wpgv-woocommerce-script', 'frontend_ajax_object', $translations);
}

add_action('wp_enqueue_scripts', 'wpgv_front_enqueue');

/**
 * Settings columns a pre-4.8.1 install left holding a value it cannot use.
 *
 * Installs before 4.8.1 seeded these through a misaligned $format array and
 * stored 0 in each. We deliberately do not repair them - that would be editing
 * a customer's settings - but one of them, voucher_expiry_type, silently makes
 * expiry dates wrong, and nobody would think to look. So the plugin says so.
 *
 * The test is deliberately narrow. A column counts as broken only when its
 * value is the exact string '0', which is not a choice any of these fields
 * offers, so a shop owner's own setting can never be mistaken for damage.
 * shipping_method is the exception: it survived as '5', a syntactically fine
 * number, so it is judged on shape instead - a real value always carries the
 * "price : label" separator, including a free method like '0 : Free Shipping'.
 *
 * See docs-ai/fix/16-settings-seed-format-mismatch.md
 *
 * @param object|null $options Settings row; read from the database when null.
 * @return array Column name => the label it carries on the Settings screen.
 */
function wpgv_settings_needing_repair($options = null)
{
  if (null === $options) {
    $options = function_exists('get_data_settings_voucher') ? get_data_settings_voucher() : null;
  }

  if (!is_object($options)) {
    return array();
  }

  $labels = array(
    'currency'                 => __('Currency Symbol', 'gift-voucher'),
    'currency_position'        => __('Currency Position', 'gift-voucher'),
    'pdf_footer_email'         => __('Email on PDF in Footer', 'gift-voucher'),
    'voucher_expiry_type'      => __('Gift Card Expiry Type', 'gift-voucher'),
    'portrait_mode_templates'  => __('Portrait Templates', 'gift-voucher'),
    'landscape_mode_templates' => __('Landscape Templates', 'gift-voucher'),
  );

  $broken = array();

  foreach ($labels as $column => $label) {
    if (!property_exists($options, $column)) {
      continue;
    }
    if ((string) $options->$column === '0') {
      $broken[$column] = $label;
    }
  }

  // shipping_method kept a number rather than becoming 0, so the '0' test does
  // not reach it. Every usable value names a method after the price.
  if (property_exists($options, 'shipping_method')) {
    $shipping = (string) $options->shipping_method;
    if ($shipping !== '' && strpos($shipping, ':') === false) {
      $broken['shipping_method'] = __('Shipping Methods', 'gift-voucher');
    }
  }

  return $broken;
}

/**
 * Point the shop owner at the settings that need re-entering.
 *
 * Shown only on this plugin's own screens: it concerns nobody working
 * elsewhere in wp-admin, and it disappears by itself once the values are set.
 * It changes nothing - the whole point is that the owner decides.
 */
function wpgv_maybe_show_settings_repair_notice()
{
  if (!current_user_can('manage_options')) {
    return;
  }

  if (function_exists('wpgv_is_plugin_admin_screen') && !wpgv_is_plugin_admin_screen()) {
    return;
  }

  $options = function_exists('get_data_settings_voucher') ? get_data_settings_voucher() : null;
  if (is_object($options) && isset($_GET['page']) && $_GET['page'] === 'voucher-setting') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only
    $options = wpgv_settings_with_pending_save($options, $_POST); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside
  }

  echo wpgv_settings_repair_notice_html(wpgv_settings_needing_repair($options)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the builder
}

/**
 * The settings as they will be once the Settings form now being submitted is saved.
 *
 * admin_notices fires before the Settings page callback writes to the table, so
 * on the page that comes back after Save the notice would still read the old
 * row and keep complaining about a value the owner has just fixed. Overlay the
 * submitted values - only for a genuine, nonce-verified save - before judging.
 *
 * @param object $options Settings row from the database.
 * @param array  $post    Request body, normally $_POST.
 * @return object A copy; the original row is not modified.
 */
function wpgv_settings_with_pending_save($options, $post)
{
  $options = clone $options;

  if (empty($post['submit']) || empty($post['voucher_settings_verify_nonce'])
    || !wp_verify_nonce(sanitize_text_field(wp_unslash($post['voucher_settings_verify_nonce'])), 'voucher_settings_verify')) {
    return $options;
  }

  foreach (array('currency', 'currency_position', 'voucher_expiry_type', 'shipping_method') as $column) {
    if (isset($post[$column])) {
      $options->$column = sanitize_text_field(wp_unslash($post[$column]));
    }
  }
  if (isset($post['pdf_footer_email'])) {
    $options->pdf_footer_email = sanitize_email(wp_unslash($post['pdf_footer_email']));
  }

  return $options;
}

/**
 * The notice markup for a given set of broken settings.
 *
 * Only the two columns whose damage is invisible get a consequence line, and
 * only when that column is actually among the broken ones - a site with just
 * Shipping Methods broken must not be told its expiry dates are wrong.
 *
 * @param array $broken Column name => label, from wpgv_settings_needing_repair().
 * @return string Empty when nothing is broken.
 */
function wpgv_settings_repair_notice_html($broken)
{
  if (!$broken) {
    return '';
  }

  $consequences = array(
    'voucher_expiry_type' => __('Until Gift Card Expiry Type is set, gift card expiry dates are calculated incorrectly.', 'gift-voucher'),
    'shipping_method'     => __('Until Shipping Methods is set, customers who choose shipping see an option with no name at checkout.', 'gift-voucher'),
  );

  $html = '<div class="notice notice-warning"><p><strong>'
    . esc_html__('Gift Cards: a few settings need to be filled in.', 'gift-voucher')
    . '</strong></p><p>'
    . esc_html__('These were left unusable by an installation problem fixed in version 4.8.1. Nothing has been changed for you - please set them yourself:', 'gift-voucher')
    . '</p><p><strong>' . esc_html(implode(' - ', $broken)) . '</strong></p>';

  foreach ($consequences as $column => $message) {
    if (isset($broken[$column])) {
      $html .= '<p>' . esc_html($message) . '</p>';
    }
  }

  return $html . '<p><a href="' . esc_url(admin_url('admin.php?page=voucher-setting')) . '" class="button button-primary">'
    . esc_html__('Open Gift Cards settings', 'gift-voucher')
    . '</a></p></div>';
}
add_action('admin_notices', 'wpgv_maybe_show_settings_repair_notice');

add_action('admin_init', 'wpgv_redirect_orders_filter');
/**
 * Turn the Orders screen's Filter button into a URL.
 *
 * The list table sits inside a POST form (its bulk actions need one), but the
 * Type filter, paging and search all read the URL. Pressed as it was, Filter
 * posted the choice and the list ignored it: the dropdown showed "Gift Item"
 * over a list of every type. Redirecting to a GET URL makes the filter apply,
 * survive a reload and be bookmarkable. Bulk actions are left alone - they only
 * reach here without filter_action and keep posting as before.
 */
function wpgv_redirect_orders_filter()
{
  // phpcs:disable WordPress.Security.NonceVerification -- builds a URL, changes nothing
  if (!isset($_GET['page'], $_POST['filter_action']) || $_GET['page'] !== 'vouchers-lists') {
    return;
  }
  if (!current_user_can('manage_options')) {
    return;
  }

  $type = isset($_POST['wpgv_type']) ? sanitize_text_field(wp_unslash($_POST['wpgv_type'])) : '';
  $url = remove_query_arg(array('wpgv_type', 'items', 'paged'), admin_url('admin.php?page=vouchers-lists'));
  foreach (array('search', 'voucher_code') as $keep) {
    if (isset($_GET[$keep])) {
      $url = add_query_arg($keep, rawurlencode(sanitize_text_field(wp_unslash($_GET[$keep]))), $url);
    }
  }
  // phpcs:enable
  if (in_array($type, array('vouchers', 'templates', 'items'), true)) {
    $url = add_query_arg('wpgv_type', $type, $url);
  }

  wp_safe_redirect($url);
  exit;
}

/**
 * The values a brand new install starts with.
 *
 * Kept apart from the insert so a test can read it back, and so the thing that
 * broke it cannot return: this used to sit inline with a hand-written $format
 * array beside it - 33 values against 32 specifiers, misaligned - which pushed
 * six string columns through %d and stored each as 0. On every fresh site the
 * currency symbol, the shipping methods and the expiry unit arrived dead.
 *
 * The caller passes no $format at all. Everything goes as %s and MySQL casts
 * per column, so an int column handed '1' still stores 1, and adding a column
 * later cannot silently shift the ones after it.
 *
 * @return array Column name => value.
 */
function wpgv_default_settings_row()
{
  $company_name = get_bloginfo('name');
  $paypal_email = get_option('admin_email');
  $template_lanscape = 'template-voucher-lanscape-4.png, template-voucher-lanscape-8.png, template-voucher-lanscape-10.png';
  $template_portail = 'template-voucher-portail-1.png, template-voucher-portail-2.png, template-voucher-portail-6.png';

  return array(
    'is_woocommerce_enable' => 0,
    'is_style_choose_enable' => 0,
    'is_order_form_enable' => 1,
    'voucher_style'      => 0,
    'company_name'       => $company_name,
    'paypal_email'       => $paypal_email,
    'reason_for_payment' => 'Payment for Gift Cards',
    'sender_name'        => $company_name,
    'sender_email'       => $paypal_email,
    'currency_code'      => 'USD',
    'currency'           => '$',
    'paypal'             => 1,
    'sofort'             => 0,
    'stripe'             => 0,
    'voucher_bgcolor'    => '81c6a9',
    'voucher_color'      => '555555',
    'template_col'       => 4,
    'voucher_min_value'  => 0,
    'voucher_max_value'  => 10000,
    'voucher_expiry_type' => 'days',
    'voucher_expiry'     => 60,
    'voucher_terms_note' => 'Note: The gift card is valid for 60 days and can be redeemed at ' . $company_name . '. A cash payment is not possible.',
    'custom_loader'      => WPGIFT__PLUGIN_URL . '/assets/img/loader.gif',
    'pdf_footer_url'     => get_site_url(),
    'pdf_footer_email'   => $paypal_email,
    'post_shipping'      => 1,
    'shipping_method'    => '5.99 : Express Shipping - $5.99, 3.99 : Standard Shipping - $3.99',
    'preview_button'     => 1,
    'currency_position'  => 'Left',
    'test_mode'          => 0,
    'per_invoice'        => 0,
    'landscape_mode_templates' => $template_lanscape,
    'portrait_mode_templates' => $template_portail,
  );
}

function wpgv_plugin_activation()
{
  global $wpdb;
  global $jal_db_version;

  $giftvouchers_setting = $wpdb->prefix . 'giftvouchers_setting';
  $giftvouchers_list = $wpdb->prefix . 'giftvouchers_list';
  $giftvouchers_template = $wpdb->prefix . 'giftvouchers_template';
  $giftvouchers_activity = $wpdb->prefix . 'giftvouchers_activity';

  $charset_collate = $wpdb->get_charset_collate();

  $giftvouchers_setting_sql = "CREATE TABLE $giftvouchers_setting (
        id int(11) NOT NULL AUTO_INCREMENT,
        is_woocommerce_enable int(1) DEFAULT 0,
        is_style_choose_enable int(1) DEFAULT 0,
        is_order_form_enable int(1) DEFAULT 1,
        voucher_style varchar(100) DEFAULT 0,
        company_name varchar(255) DEFAULT NULL,
        currency_code varchar(10) DEFAULT NULL,
        currency varchar(10) DEFAULT NULL,
        currency_position varchar(10) DEFAULT NULL,
        voucher_bgcolor varchar(6) DEFAULT NULL,
        voucher_color varchar(6) DEFAULT NULL,
        template_col int(2) DEFAULT 3,
        voucher_min_value int(4) DEFAULT NULL,
        voucher_max_value int(6) DEFAULT NULL,
        voucher_expiry_type varchar(6) DEFAULT NULL,
        voucher_expiry varchar(10) DEFAULT NULL,
        voucher_terms_note text DEFAULT NULL,
        custom_loader text DEFAULT NULL,
        pdf_footer_url varchar(255) DEFAULT NULL,
        pdf_footer_email varchar(255) DEFAULT NULL,
        post_shipping int(1) DEFAULT NULL,
        shipping_method text DEFAULT NULL,
        preview_button int(1) DEFAULT 1,
        paypal int(11) DEFAULT NULL,
        sofort int(11) DEFAULT NULL,
        stripe int(11) DEFAULT NULL,
        paypal_email varchar(100) DEFAULT NULL,
        sofort_configure_key varchar(100) DEFAULT NULL,
        reason_for_payment varchar(100) DEFAULT NULL,
        stripe_publishable_key varchar(255) DEFAULT NULL,
        stripe_secret_key varchar(255) DEFAULT NULL,
        sender_name varchar(100) DEFAULT NULL,
        sender_email varchar(100) DEFAULT NULL,
        test_mode int(10) NOT NULL,
        per_invoice int(10) NOT NULL,
        bank_info longtext,
        landscape_mode_templates text DEFAULT NULL,
        portrait_mode_templates text DEFAULT NULL,
        PRIMARY KEY (id)
      ) $charset_collate;";

  $giftvouchers_list_sql = "CREATE TABLE $giftvouchers_list (
        id int(11) NOT NULL AUTO_INCREMENT,
        order_type enum('items', 'vouchers', 'gift_voucher_product') NOT NULL DEFAULT 'vouchers',
        template_id int(11) NOT NULL,
        product_id int(11) NOT NULL,
        order_id int(11) NOT NULL,
        itemcat_id int(11) NOT NULL,
        item_id int(11) NOT NULL,
        buying_for enum('someone_else', 'yourself') NOT NULL DEFAULT 'someone_else',
        from_name varchar(255) NOT NULL,
        to_name varchar(255) NOT NULL,
        amount float NOT NULL,
        message text NOT NULL,
        firstname varchar(255) NOT NULL,
        lastname varchar(255) NOT NULL,
        email varchar(255) NOT NULL,
        address text NOT NULL,
        postcode varchar(30) NOT NULL,
        pay_method varchar(255) NOT NULL,
        shipping_type enum('shipping_as_email', 'shipping_as_post') NOT NULL DEFAULT 'shipping_as_email',
        shipping_email varchar(255) NOT NULL,
        shipping_method varchar(255) NOT NULL,
        expiry varchar(100) NOT NULL,
        couponcode bigint(25) NOT NULL,
        voucherpdf_link text NOT NULL,
        voucheradd_time timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
        status varchar(10) NOT NULL DEFAULT 'unused',
        payment_status varchar(10) NOT NULL DEFAULT 'Not Pay',
        check_send_mail varchar(30) NOT NULL DEFAULT 'unsent',
        PRIMARY KEY (id),
        UNIQUE KEY wpgv_couponcode_unique (couponcode)
      ) $charset_collate;";

  $giftvouchers_template_sql = "CREATE TABLE $giftvouchers_template (
        id int(11) NOT NULL AUTO_INCREMENT,
        title text NOT NULL,
        image int(11) DEFAULT NULL,
        image_style varchar(100) DEFAULT NULL,
        orderno int(11) NOT NULL DEFAULT '0',
        active int(11) NOT NULL DEFAULT '0',
        templateadd_time timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id)
      ) $charset_collate;";

  $giftvouchers_activity_sql = "CREATE TABLE $giftvouchers_activity (
        id int(11) NOT NULL AUTO_INCREMENT,
        voucher_id int(11) NOT NULL,
        user_id int(11) NOT NULL,
        action varchar(60) DEFAULT NULL,
        amount decimal(15,6),
        note text NOT NULL,
        activity_date timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id)
      ) $charset_collate;";

  require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
  dbDelta($giftvouchers_setting_sql);
  dbDelta($giftvouchers_list_sql);
  dbDelta($giftvouchers_template_sql);
  dbDelta($giftvouchers_activity_sql);

  add_option('jal_db_version', $jal_db_version);

  $demoimageurl = get_option('wpgv_demoimageurl') ? get_option('wpgv_demoimageurl') : WPGIFT__PLUGIN_URL . '/assets/img/demo.png';
  update_option('wpgv_demoimageurl', $demoimageurl);

  $company_name = get_bloginfo('name');
  $paypal_email = get_option('admin_email');
  $template_lanscape = 'template-voucher-lanscape-4.png, template-voucher-lanscape-8.png, template-voucher-lanscape-10.png';
  $template_portail = 'template-voucher-portail-1.png, template-voucher-portail-2.png, template-voucher-portail-6.png';
  if (
    !$wpdb->get_var(
      $wpdb->prepare(
        "SELECT id FROM `{$giftvouchers_setting}` WHERE id = %d",
        1
      )
    )
  ) {
    // Khong truyen $format: xem ghi chu tren wpgv_default_settings_row().
    $wpdb->insert($giftvouchers_setting, wpgv_default_settings_row());
    $wpdb->insert(
      $giftvouchers_template,
      array(
        'title'  => "Demo Template",
        'active' => 1,
      ),
      array('%s', '%d')
    );
  }
  $data_setting = $wpdb->get_row(
    $wpdb->prepare(
      "SELECT * FROM `{$giftvouchers_setting}` WHERE id = %d",
      1
    )
  );
  if (empty($data_setting->landscape_mode_templates) || empty($data_setting->portrait_mode_templates)) {
    // Use update() function from $wpdb
    $wpdb->update(
      $giftvouchers_setting,
      array(
        'landscape_mode_templates' => $template_lanscape,
        'portrait_mode_templates' => $template_portail,
      ),
      array('id' => 1),
      array('%s', '%s'),
      array('%d')
    );
  }
  require_once ABSPATH . 'wp-admin/includes/file.php';
  WP_Filesystem();

  $upload = wp_upload_dir();
  $upload_dir = trailingslashit($upload['basedir']) . 'voucherpdfuploads';

  global $wp_filesystem;
  if (!$wp_filesystem->is_dir($upload_dir)) {
    $wp_filesystem->mkdir($upload_dir, 0755);
    $wp_filesystem->put_contents($upload_dir . '/index.html', 'Silence is golden.', 0755);
  }


  if (!wp_next_scheduled('wpgv_check_voucher_status')) {
    wp_schedule_event(time(), 'hourly', 'wpgv_check_voucher_status');
  }
  wpgv_pdf_access_install();

  set_transient('wpgv_activated', 1);
  require_once(WPGIFT__PLUGIN_DIR . '/classes/class-nag.php');
  WPGIFT_Nag::insert_install_date();
}
register_activation_hook(__FILE__, 'wpgv_plugin_activation');

function wpgv_upgrade_completed($upgrader_object, $options)
{
  // The path to our plugin's main file
  $our_plugin = plugin_basename(__FILE__);
  // If an update has taken place and the updated type is plugins and the plugins element exists
  if (isset($options['action'], $options['type']) && $options['action'] == 'update' && $options['type'] == 'plugin' && isset($options['plugins'])) {
    // Iterate through the plugins being updated and check if ours is there
    foreach ($options['plugins'] as $plugin) {
      if ($plugin == $our_plugin) {

        global $wpdb;

        $giftvouchers_setting = $wpdb->prefix . 'giftvouchers_setting';
        $giftvouchers_list = $wpdb->prefix . 'giftvouchers_list';
        $giftvouchers_template = $wpdb->prefix . 'giftvouchers_template';
        $giftvouchers_activity = $wpdb->prefix . 'giftvouchers_activity';

        $charset_collate = $wpdb->get_charset_collate();
        $giftvouchers_activity_sql = "CREATE TABLE IF NOT EXISTS $giftvouchers_activity (
        id int(11) NOT NULL AUTO_INCREMENT,
        voucher_id int(11) NOT NULL,
        user_id int(11) NOT NULL,
        action varchar(60) DEFAULT NULL,
        amount decimal(15,6),
        note text NOT NULL,
        activity_date timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id)
      ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($giftvouchers_activity_sql);

        $table_exists = function ($table) use ($wpdb) {
          return (bool) $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
        };

        $column_exists = function ($table, $column) use ($wpdb, $table_exists) {
          if (!$table_exists($table)) {
            return false;
          }

          return (bool) $wpdb->get_row(
            $wpdb->prepare(
              "SHOW COLUMNS FROM `{$table}` LIKE %s",
              $column
            )
          );
        };

        $add_column_if_not_exists = function ($table, $column, $definition) use ($column_exists, $wpdb) {
          if (!$column_exists($table, $column)) {
            $wpdb->query("ALTER TABLE `{$table}` ADD `{$column}` {$definition}");
          }
        };

        $modify_column_if_exists = function ($table, $column, $definition) use ($column_exists, $wpdb) {
          if ($column_exists($table, $column)) {
            $wpdb->query("ALTER TABLE `{$table}` MODIFY COLUMN `{$column}` {$definition}");
          }
        };

        $add_column_if_not_exists($giftvouchers_template, 'image_style', "varchar(100) DEFAULT NULL");
        $add_column_if_not_exists($giftvouchers_setting, 'is_woocommerce_enable', "int(1) DEFAULT 0");
        $add_column_if_not_exists($giftvouchers_setting, 'post_shipping', "int(1) DEFAULT 0");
        $add_column_if_not_exists($giftvouchers_setting, 'preview_button', "int(1) DEFAULT 1");
        $add_column_if_not_exists($giftvouchers_setting, 'pdf_footer_url', "varchar(255) DEFAULT NULL");
        $add_column_if_not_exists($giftvouchers_setting, 'pdf_footer_email', "varchar(255) DEFAULT NULL");
        $add_column_if_not_exists($giftvouchers_setting, 'is_style_choose_enable', "int(1) DEFAULT 0");
        $add_column_if_not_exists($giftvouchers_setting, 'voucher_style', "varchar(100) DEFAULT NULL");
        $add_column_if_not_exists($giftvouchers_setting, 'currency', "varchar(10) DEFAULT NULL");
        $add_column_if_not_exists($giftvouchers_setting, 'currency_code', "varchar(10) DEFAULT NULL");
        $add_column_if_not_exists($giftvouchers_list, 'check_send_mail', "varchar(30) NOT NULL DEFAULT 'unsent'");

        $modify_column_if_exists($giftvouchers_setting, 'stripe_publishable_key', "varchar(255) DEFAULT NULL");
        $modify_column_if_exists($giftvouchers_setting, 'stripe_secret_key', "varchar(255) DEFAULT NULL");

        if ($table_exists($giftvouchers_list) && $table_exists($giftvouchers_activity)) {
          $orders = $wpdb->get_results("SELECT id,from_name,amount FROM $giftvouchers_list WHERE id NOT IN (SELECT voucher_id FROM $giftvouchers_activity) AND `status` = 'unused' AND `payment_status` = 'Paid'");

          foreach ($orders as $order) {
            WPGV_Gift_Voucher_Activity::record($order->id, 'create', '', 'Gift card ordered by ' . $order->from_name);
            WPGV_Gift_Voucher_Activity::record($order->id, 'transaction', $order->amount, 'Gift card payment received.');
          }
        }

        if ($table_exists($giftvouchers_template) && $column_exists($giftvouchers_template, 'image_style')) {
          $templates = $wpdb->get_results("SELECT id,image FROM $giftvouchers_template WHERE `image_style` IS NULL");
          foreach ($templates as $template) {
            $wpdb->update(
              $giftvouchers_template,
              array(
                'image_style' => '["' . $template->image . '","",""]',
              ),
              array('id' => $template->id)
            );
          }
        }

        $items = get_posts(wpgv_item_query_args(array('posts_per_page' => -1)));
        foreach ($items as $item) {
          update_post_meta($item->ID, 'style1_image', get_post_thumbnail_id($item->ID));
        }

        // Set a transient to record that our plugin has just been updated
        set_transient('wpgv_updated', 1);
      }
    }
  }
}
add_action('upgrader_process_complete', 'wpgv_upgrade_completed', 10, 2);

function wpgv_display_update_notice()
{
  if (get_transient('wpgv_updated')) {
    $class = 'notice notice-info';
    $message = sprintf(
      'Thanks for Updating <b>Gift Cards</b> plugin. Please see the new plugin settings features from <a href="%s" target="_blank">here</a>. We upgraded PayPal (New Checkout) and Stripe (SCA-ready) payment process so you need to update the fields of these payment methods in the settings page. Please see here the documentation of new payment settings <a href="%s" target="_blank">here</a>.<br><br>We have noticed that you have been using Gift Cards plugin for a long time. We hope you love it, and we would really appreciate it if you would <a href="%s" target="_blank">give us a 5 stars rating</a>.',
      esc_url(admin_url('admin.php') . '?page=voucher-setting'),
      esc_url('https://www.wp-giftcard.com/docs/documentation/plugin-settings/payment-settings/'),
      esc_url('https://wordpress.org/support/plugin/gift-voucher/reviews/#new-post')
    );

    printf('<div class="%1$s"><p>%2$s</p></div>', esc_attr($class), wp_kses_post($message));
    delete_transient('wpgv_updated');
  }
}
add_action('admin_notices', 'wpgv_display_update_notice');

function wpgv_display_install_notice()
{
  if (get_transient('wpgv_activated')) {
    $class = 'notice notice-info';
    $message = sprintf(
      'Thanks for Installing <b>Gift Cards</b> plugin. Please setup your plugin settings from <a href="%s" target="_blank">here</a>.',
      esc_url(admin_url('admin.php') . '?page=voucher-setting')
    );

    printf('<div class="%1$s"><p>%2$s</p></div>', esc_attr($class), wp_kses_post($message));
    delete_transient('wpgv_activated');
  }
}
add_action('admin_notices', 'wpgv_display_install_notice');

/**
 * Drop cron events for jobs this plugin no longer runs.
 *
 * wpgv_cleanup_unpaid_cron (4.7.2 - 4.8.3) permanently deleted every order still
 * "Not Pay" after 24 hours. That included orders the buyer had paid through
 * Stripe when the payment never got recorded on the order - the buyer returned
 * late or not at all and no webhook was set up - so the buyer paid and the shop
 * kept no trace of it. The job is gone; sites that ran an older version still
 * carry its hourly schedule, cleared here once.
 */
function wpgv_unschedule_removed_crons()
{
  if (wp_next_scheduled('wpgv_cleanup_unpaid_cron')) {
    wp_clear_scheduled_hook('wpgv_cleanup_unpaid_cron');
  }
}
add_action('init', 'wpgv_unschedule_removed_crons');

/**
 * Send a voucher email that WooCommerce orders scheduled for a later date.
 *
 * The orders scheduled 'send_gift_voucher_email_event' with the finished mail as
 * its arguments, but nothing listened to that event, so those vouchers were never
 * delivered.
 */
function wpgv_send_scheduled_voucher_email($to, $subject, $message, $headers = '', $attachments = array())
{
  wp_mail($to, $subject, $message, $headers, $attachments);
}
add_action('send_gift_voucher_email_event', 'wpgv_send_scheduled_voucher_email', 10, 5);

function wpgv_plugin_deactivation()
{
  wp_clear_scheduled_hook('wpgv_check_voucher_status');
  wp_clear_scheduled_hook('wpgv_cleanup_unpaid_cron');
  wpgv_pdf_access_uninstall();
}
register_deactivation_hook(__FILE__, 'wpgv_plugin_deactivation');

add_action('init', 'wpgv_do_output_buffer');
function wpgv_do_output_buffer()
{
  ob_start();
  global $wpdb;
  $giftvouchers_list = $wpdb->prefix . 'giftvouchers_list';

  if (wpgv_db_table_exists($giftvouchers_list) && !wpgv_db_column_exists($giftvouchers_list, 'check_send_mail')) {
    $wpdb->query("ALTER TABLE $giftvouchers_list ADD check_send_mail varchar(30) NOT NULL DEFAULT 'unsent'");
  }
}

// Filter page template
add_filter('page_template', 'wpgv_catch_plugin_template');

// Page template filter callback
function wpgv_catch_plugin_template($template)
{
  if (is_page_template('wpgv_voucher_pdf.php')) {
    $template = WPGIFT__PLUGIN_DIR . '/templates/wpgv_voucher_pdf.php';
  } elseif (is_page_template('wpgv_item_pdf.php')) {
    $template = WPGIFT__PLUGIN_DIR . '/templates/wpgv_item_pdf.php';
  }

  return $template;
}

function wpgv_hex2rgb($color)
{
  if ($color[0] == '#')
    $color = substr($color, 1);

  if (strlen($color) == 6)
    list($r, $g, $b) = array(
      $color[0] . $color[1],
      $color[2] . $color[3],
      $color[4] . $color[5]
    );
  elseif (strlen($color) == 3)
    list($r, $g, $b) = array($color[0] . $color[0], $color[1] . $color[1], $color[2] . $color[2]);
  else
    return false;

  $r = hexdec($r);
  $g = hexdec($g);
  $b = hexdec($b);

  return array($r, $g, $b);
}

//conversion pixel -> millimeter at 72 dpi
function wpgv_px2mm($px)
{
  return $px * 25.4 / 72;
}

function wpgv_txtentities($html)
{
  $trans = get_html_translation_table(HTML_ENTITIES);
  $trans = array_flip($trans);
  return strtr($html, $trans);
}

function wpgv_em($word)
{
  if (is_null($word)) {
    return '';
  }

  // Undo slashes safely (use WP helper)
  if (function_exists('wp_unslash')) {
    $word = wp_unslash($word);
  } else {
    $word = stripslashes($word);
  }

  // Remove any HTML tags
  $word = wp_strip_all_tags($word);

  // Decode HTML entities into UTF-8. Use HTML5 flag to support wider entity set.
  $word = html_entity_decode($word, ENT_QUOTES | ENT_HTML5, 'UTF-8');

  // Fix invalid UTF-8 sequences (WP helper if available)
  if (function_exists('wp_check_invalid_utf8')) {
    $word = wp_check_invalid_utf8($word);
  } elseif (function_exists('mb_convert_encoding')) {
    $word = mb_convert_encoding($word, 'UTF-8', 'UTF-8');
  }

  // Normalize Unicode (NFC) if ext-intl is available
  if (function_exists('normalizer_normalize')) {
    $normalized = normalizer_normalize($word, Normalizer::FORM_C);
    if ($normalized !== false) {
      $word = $normalized;
    }
  }

  // Trim whitespace and return; preserve full UTF-8 (including emoji and non-Latin)
  return trim($word);
}

/**
 * What the buyer pays for an order, for the {payable_amount} mail placeholder.
 *
 * {amount} is the voucher's face value. This is the total charged, saved when
 * the order is created: Special Price instead of the price, plus shipping and
 * extra charges, with the currency. An order without that record falls back to
 * its face value, so the placeholder is never left empty.
 *
 * @param object $voucher A giftvouchers_list row.
 * @return string
 */
function wpgv_voucher_payable_amount($voucher)
{
  if (empty($voucher) || !is_object($voucher)) {
    return '';
  }
  $payable = !empty($voucher->id) ? get_post_meta((int) $voucher->id, 'wpgv_total_payable_amount', true) : '';
  if (is_string($payable) && $payable !== '') {
    return $payable;
  }
  return (isset($voucher->amount) && $voucher->amount !== '') ? wpgv_price_format($voucher->amount) : '';
}

function wpgv_mailvarstr_multiple($string, $setting_options, $voucher_options_results, $voucherpdf_link)
{

  $get_link_pdf = array();
  $get_order_number = array();
  $from_name = null;
  $to_name = null;
  $email = null;
  $amount = null;
  $payable_amount = '';

  // Normalize input: ensure we can iterate and access an example item safely.
  if (empty($voucher_options_results)) {
    return $string;
  }

  foreach ($voucher_options_results as $get_value) {
    $get_link_pdf[] = wpgv_get_voucher_pdf_url(isset($get_value->voucherpdf_link) ? $get_value->voucherpdf_link : '');
    $get_order_number[] = isset($get_value->id) ? $get_value->id : '';
    $from_name = isset($get_value->from_name) ? $get_value->from_name : '';
    $to_name = isset($get_value->to_name) ? $get_value->to_name : '';
    if (!empty($get_value->email)) {
      $email = $get_value->email;
    } else {
      $email = isset($get_value->shipping_email) ? $get_value->shipping_email : '';
    }
    $amount = isset($get_value->amount) ? $get_value->amount : '';
    // Same record as {amount}, so the two placeholders describe one voucher.
    $payable_amount = wpgv_voucher_payable_amount($get_value);
  }

  // Use the first record as a representative for order-level fields if necessary.
  $first = is_array($voucher_options_results) ? reset($voucher_options_results) : $voucher_options_results;

  $vars = array(
    '{order_type}'        => (!empty($first->order_type)) ? $first->order_type : 'vouchers',
    '{company_name}'      => (!empty($setting_options->company_name)) ? stripslashes($setting_options->company_name) : '',
    '{website_url}'       => get_site_url(),
    '{sender_email}'      => isset($setting_options->sender_email) ? $setting_options->sender_email : '',
    '{sender_name}'       => isset($setting_options->sender_name) ? stripslashes($setting_options->sender_name) : '',
    '{order_number}'      => isset($first->id) ? $first->id : '',
    '{amount}'            => $amount,
    '{payable_amount}'    => $payable_amount,
    '{customer_name}'     => stripslashes($from_name),
    '{recipient_name}'    => stripslashes($to_name),
    '{customer_email}'    => $email,
    '{customer_address}'  => isset($first->address) ? $first->address : '',
    '{customer_postcode}' => isset($first->postcode) ? $first->postcode : '',
    '{coupon_code}'       => isset($first->couponcode) ? $first->couponcode : '',
    '{payment_method}'    => isset($first->pay_method) ? $first->pay_method : '',
    '{payment_status}'    => isset($first->payment_status) ? $first->payment_status : '',
    '{pdf_link}'          => wpgv_get_voucher_pdf_url($voucherpdf_link),
    '{receipt_link}'      => wpgv_get_voucher_pdf_url(isset($first->voucherpdf_link) ? $first->voucherpdf_link : '', '-receipt'),
  );
  return strtr($string, $vars);
}

// Provide admin variant fallback if not defined elsewhere. This keeps backward compatibility
if (! function_exists('wpgv_mailvarstr_multiple_admin')) {
  function wpgv_mailvarstr_multiple_admin($string, $setting_options, $voucher_options_results)
  {
    // Try to use the same logic as wpgv_mailvarstr_multiple; admin templates typically do not need a specific pdf link.
    $first = !empty($voucher_options_results) && is_array($voucher_options_results) ? reset($voucher_options_results) : $voucher_options_results;
    $voucherpdf_link = isset($first->voucherpdf_link) ? $first->voucherpdf_link : '';
    return wpgv_mailvarstr_multiple($string, $setting_options, $voucher_options_results, $voucherpdf_link);
  }
}
function wpgv_mailvarstr($string, $setting_options, $voucher_options)
{
  $vars = array(
    '{order_type}'        => ($voucher_options->order_type) ? $voucher_options->order_type : 'vouchers',
    '{company_name}'      => ($setting_options->company_name) ? $setting_options->company_name : '',
    '{website_url}'       => get_site_url(),
    '{sender_email}'      => $setting_options->sender_email,
    '{sender_name}'       => $setting_options->sender_name,
    '{order_number}'      => $voucher_options->id,
    '{amount}'            => $voucher_options->amount,
    '{payable_amount}'    => wpgv_voucher_payable_amount($voucher_options),
    '{customer_name}'     => $voucher_options->from_name,
    '{recipient_name}'    => $voucher_options->to_name,
    '{customer_email}'    => ($voucher_options->email) ? $voucher_options->email : $voucher_options->shipping_email,
    '{customer_address}'  => $voucher_options->address,
    '{customer_postcode}' => $voucher_options->postcode,
    '{coupon_code}'       => $voucher_options->couponcode,
    '{payment_method}'    => $voucher_options->pay_method,
    '{payment_status}'    => wpgv_payment_status_label($voucher_options->payment_status),
    '{pdf_link}'          => wpgv_get_voucher_pdf_url($voucher_options->voucherpdf_link),
    '{receipt_link}'      => wpgv_get_voucher_pdf_url($voucher_options->voucherpdf_link, '-receipt'),
  );

  return strtr($string, $vars);
}

// This function is use for Multisite WP environment
function wpgv_new_blog($blog_id, $user_id, $domain, $path, $site_id, $meta)
{
  if (is_plugin_active_for_network('gift-voucher-pro/gift-voucher-pro.php')) {
    switch_to_blog($blog_id);
    wpgv_plugin_activation();
    restore_current_blog();
  }
}

add_action('wpmu_new_blog', 'wpgv_new_blog', 10, 6);

add_action('wpgv_check_voucher_status', 'do_wpgv_check_voucher_status');

function do_wpgv_check_voucher_status()
{
  global $wpdb;
  $setting_table_name = $wpdb->prefix . 'giftvouchers_setting';
  $options = $wpdb->get_row("SELECT * FROM $setting_table_name WHERE id = 1");
  if ($options->is_woocommerce_enable) {
    $vouchers = $wpdb->get_results("SELECT id, couponcode FROM {$wpdb->prefix}giftvouchers_list WHERE `status` = 'unused' AND `payment_status` = 'Paid'");
    foreach ($vouchers as $voucher) {
      $gift_voucher = new WPGV_Gift_Voucher($voucher->couponcode);
      $balance = $gift_voucher->get_balance();
      if (empty($balance) || ($balance == 0)) {
        $wpdb->update(
          "{$wpdb->prefix}giftvouchers_list",
          array('id' => $voucher->id, 'status' => 'used'),
          array('id' => $voucher->id)
        );
      }
    }
  }
}

add_action('wp_ajax_wpgv_redeem_voucher', 'wpgv_redeem_voucher');

function wpgv_redeem_voucher()
{
  global $wpdb;

  if (!current_user_can('manage_options')) {
    wp_send_json_error(array('message' => __('You are not allowed to redeem gift cards.', 'gift-voucher')), 403);
  }

  check_ajax_referer('wpgv_redeem_voucher', 'nonce');

  $setting_table_name = $wpdb->prefix . 'giftvouchers_setting';
  $setting_options = $wpdb->get_row("SELECT * FROM $setting_table_name WHERE id = 1");
  $voucher_id = isset($_POST['voucher_id']) ? absint(wp_unslash($_POST['voucher_id'])) : 0;
  $raw_voucher_amount = isset($_POST['voucher_amount']) ? sanitize_text_field(wp_unslash($_POST['voucher_amount'])) : '';
  $normalized_amount = preg_replace('/[^0-9.,]/', '', $raw_voucher_amount);

  if ($voucher_id <= 0) {
    wp_send_json_error(array('message' => __('Invalid gift card ID.', 'gift-voucher')), 400);
  }

  if ($normalized_amount === '') {
    wp_send_json_error(array('message' => __('Gift card amount is required.', 'gift-voucher')), 400);
  }

  if (strpos($normalized_amount, ',') !== false && strpos($normalized_amount, '.') !== false) {
    $normalized_amount = str_replace(',', '', $normalized_amount);
  } else {
    $normalized_amount = str_replace(',', '.', $normalized_amount);
  }

  $voucher_amount = round((float) $normalized_amount, 2);

  if ($voucher_amount <= 0) {
    wp_send_json_error(array('message' => __('Gift card amount must be greater than zero.', 'gift-voucher')), 400);
  }

  $gift_voucher = WPGV_Gift_Voucher::get_by_id($voucher_id);
  if (!$gift_voucher || !$gift_voucher->get_id()) {
    wp_send_json_error(array('message' => __('Gift card does not exist.', 'gift-voucher')), 404);
  }

  if ($gift_voucher->get_payment_status() !== 'Paid') {
    wp_send_json_error(array('message' => __('Only paid gift cards can be redeemed.', 'gift-voucher')), 400);
  }

  if ($gift_voucher->get_active() === 'used') {
    wp_send_json_error(array('message' => __('This gift card is already marked as used.', 'gift-voucher')), 400);
  }

  if ($gift_voucher->has_expired()) {
    wp_send_json_error(array('message' => __('This gift card has expired and cannot be redeemed.', 'gift-voucher')), 400);
  }

  $current_balance = (float) $gift_voucher->get_balance();
  if ($current_balance <= 0) {
    wp_send_json_error(array('message' => __('This gift card has no remaining balance.', 'gift-voucher')), 400);
  }

  if ($voucher_amount > $current_balance) {
    wp_send_json_error(array('message' => sprintf(
      /* translators: %s: current balance */
      __('Redeem amount exceeds current balance of %s.', 'gift-voucher'),
      wpgv_price_format($current_balance)
    )), 400);
  }

  $result = WPGV_Gift_Voucher_Activity::record(
    $voucher_id,
    'transaction',
    -$voucher_amount,
    'Gift card amount ' . $setting_options->currency . $voucher_amount . ' used directly by administrator.'
  );

  if (!$result) {
    wp_send_json_error(array('message' => __('Unable to record gift card redemption.', 'gift-voucher')), 500);
  }

  $updated_voucher = WPGV_Gift_Voucher::get_by_id($voucher_id);
  $updated_balance = $updated_voucher ? (float) $updated_voucher->get_balance() : max(0, $current_balance - $voucher_amount);

  wp_send_json_success(array(
    'message' => __('Successful', 'gift-voucher'),
    'balance' => $updated_balance,
  ));
}

/**
 * A payment status as people read it.
 *
 * "Not Pay" is the value stored for an unpaid order and is compared against in
 * many places, so it stays in the database. Only the wording shown changes (KB-41).
 *
 * @param string $status Stored payment status.
 * @return string
 */
function wpgv_payment_status_label($status)
{
  $status = (string) $status;
  if ($status === 'Not Pay') {
    return __('Not Paid', 'gift-voucher');
  }
  return $status;
}

function wpgv_price_format($price)
{
  global $wpdb;
  $setting_options = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}giftvouchers_setting WHERE id = %d", 1));

  $price = html_entity_decode(wp_strip_all_tags(stripslashes($price)), ENT_NOQUOTES, 'UTF-8');
  // Keep UTF-8 for front-end and general usage.
  // Do not convert to windows-1252 here because this function is used
  // in both HTML (UTF-8) and PDF contexts. PDF-specific conversion
  // is handled by `wpgv_text_to_pdf_safe` when rendering PDFs.
  if (function_exists('wp_check_invalid_utf8')) {
    $price = wp_check_invalid_utf8($price);
  } elseif (function_exists('mb_convert_encoding')) {
    $price = mb_convert_encoding($price, 'UTF-8', 'UTF-8');
  }
  // number format new
  $wpgv_select_number_format = get_option('wpgv_select_number_format') ? get_option('wpgv_select_number_format') : '';
  if ($wpgv_select_number_format == "comma") {
    $price = number_format((float)$price, 2, '.', ',');
  } elseif ($wpgv_select_number_format == "dot") {
    $price = number_format((float)$price, 2, ',', '.');
  }
  $currency = ($setting_options->currency_position == 'Left') ? $setting_options->currency . ' ' . $price : $price . ' ' . $setting_options->currency;
  return $currency;
}

function wpgv_find_existing_public_page($post_title, $post_content = '', $page_template = '')
{
  global $wpdb;

  $posts_table = $wpdb->posts;
  $postmeta_table = $wpdb->postmeta;

  $post_title = sanitize_text_field($post_title);
  $post_content = is_string($post_content) ? trim($post_content) : '';
  $page_template = sanitize_text_field($page_template);

  if ($page_template !== '' && $post_title !== '') {
    $existing_id = $wpdb->get_var(
      $wpdb->prepare(
        "SELECT p.ID
        FROM $posts_table p
        INNER JOIN $postmeta_table pm ON p.ID = pm.post_id
        WHERE p.post_type = 'page'
          AND p.post_status = 'publish'
          AND p.post_title = %s
          AND pm.meta_key = '_wp_page_template'
          AND pm.meta_value = %s
        LIMIT 1",
        $post_title,
        $page_template
      )
    );

    if ($existing_id) {
      return absint($existing_id);
    }
  }

  if ($post_content !== '') {
    $existing_id = $wpdb->get_var(
      $wpdb->prepare(
        "SELECT ID
        FROM $posts_table
        WHERE post_type = 'page'
          AND post_status = 'publish'
          AND post_content = %s
        LIMIT 1",
        $post_content
      )
    );

    if ($existing_id) {
      return absint($existing_id);
    }
  }

  if ($post_title !== '') {
    $existing_id = $wpdb->get_var(
      $wpdb->prepare(
        "SELECT ID
        FROM $posts_table
        WHERE post_type = 'page'
          AND post_status = 'publish'
          AND post_title = %s
        LIMIT 1",
        $post_title
      )
    );

    if ($existing_id) {
      return absint($existing_id);
    }
  }

  return 0;
}

function wpgv_create_or_reuse_public_page($page_args, $page_template = '')
{
  $post_title = isset($page_args['post_title']) ? $page_args['post_title'] : '';
  $post_content = isset($page_args['post_content']) ? $page_args['post_content'] : '';

  // A page made by a version before 5.0.0 has its old title.
  $old_title = isset($page_args['old_title']) ? $page_args['old_title'] : $post_title;
  unset($page_args['old_title']);

  $page_id = wpgv_find_existing_public_page($old_title, $post_content, $page_template);
  if (!$page_id && $old_title !== $post_title) {
    $page_id = wpgv_find_existing_public_page($post_title, $post_content, $page_template);
  }

  if (!$page_id) {
    $page_id = wp_insert_post($page_args, '');
  }

  $page_id = absint($page_id);

  if ($page_id && $page_template !== '') {
    update_post_meta($page_id, '_wp_page_template', $page_template);
  }

  return $page_id;
}

function wpgv_create_plugin_pages()
{

  // Create Pages
  $giftCardPage = array(
    'post_title'    => 'Gift Cards',
    'post_content'  => '[wpgv_giftcard]',
    'post_status'   => 'publish',
    'post_author'   => strval(wp_get_current_user()->ID),
    'post_type'     => 'page',
  );
  $voucherPage = array(
    'post_title'    => 'Gift Cards 2',
    'post_name'     => 'gift-voucher', // The address of older versions.
    'old_title'     => 'Gift Voucher',
    'post_content'  => '[wpgv_giftvoucher]',
    'post_status'   => 'publish',
    'post_author'   => strval(wp_get_current_user()->ID),
    'post_type'     => 'page',
  );
  $giftItemsPage = array(
    'post_title'    => 'Gift Cards 3',
    'post_name'     => 'gift-items', // The address of older versions.
    'old_title'     => 'Gift Items',
    'post_content'  => '[wpgv_giftitems]',
    'post_status'   => 'publish',
    'post_author'   => strval(wp_get_current_user()->ID),
    'post_type'     => 'page',
  );
  $voucherPDFPage = array(
    'post_title'    => 'Gift Card PDF Preview',
    'post_name'     => 'voucher-pdf-preview', // The address of older versions.
    'old_title'     => 'Voucher PDF Preview',
    'post_content'  => ' ',
    'post_status'   => 'publish',
    'post_author'   => strval(wp_get_current_user()->ID),
    'post_type'     => 'page',
    'comment_status' => 'closed',
    'ping_status'    => 'closed',
  );
  $giftItemPDFPage = array(
    'post_title'    => 'Gift Card PDF Preview 2',
    'post_name'     => 'gift-item-pdf-preview', // The address of older versions.
    'old_title'     => 'Gift Item PDF Preview',
    'post_content'  => ' ',
    'post_status'   => 'publish',
    'post_author'   => strval(wp_get_current_user()->ID),
    'post_type'     => 'page',
    'comment_status' => 'closed',
    'ping_status'    => 'closed',
  );
  $voucherSuccessPage = array(
    'post_title'    => 'Gift Card Payment Successful',
    'post_name'     => 'voucher-payment-successful', // The address of older versions.
    'old_title'     => 'Voucher Payment Successful',
    'post_content'  => '[wpgv_giftvouchersuccesspage]',
    'post_status'   => 'publish',
    'post_author'   => strval(wp_get_current_user()->ID),
    'post_type'     => 'page',
    'comment_status' => 'closed',
    'ping_status'    => 'closed',
  );
  $voucherCancelPage = array(
    'post_title'    => 'Gift Card Payment Cancel',
    'post_name'     => 'voucher-payment-cancel', // The address of older versions.
    'old_title'     => 'Voucher Payment Cancel',
    'post_content'  => '[wpgv_giftvouchercancelpage]',
    'post_status'   => 'publish',
    'post_author'   => strval(wp_get_current_user()->ID),
    'post_type'     => 'page',
    'comment_status' => 'closed',
    'ping_status'    => 'closed',
  );
  $stripeSuccessPage = array(
    'post_title'    => 'Stripe Payment Success Page',
    'post_content'  => '[wpgv_stripesuccesspage]',
    'post_status'   => 'publish',
    'post_author'   => strval(wp_get_current_user()->ID),
    'post_type'     => 'page',
    'comment_status' => 'closed',
    'ping_status'    => 'closed',
  );
  $voucherBalancePage = array(
    'post_title'    => 'Gift Card Balance Check',
    'post_name'     => 'voucher-balance-check', // The address of older versions.
    'old_title'     => 'Voucher Balance Check',
    'post_content'  => '[wpgv-check-voucher-balance]',
    'post_status'   => 'publish',
    'post_author'   => strval(wp_get_current_user()->ID),
    'post_type'     => 'page',
    'comment_status' => 'closed',
    'ping_status'    => 'closed',
  );
  $lastpageIds[0] = wpgv_create_or_reuse_public_page($voucherPage);
  $lastpageIds[1] = wpgv_create_or_reuse_public_page($giftItemsPage);
  $lastpageIds[2] = wpgv_create_or_reuse_public_page($voucherPDFPage, 'wpgv_voucher_pdf.php');
  $lastpageIds[3] = wpgv_create_or_reuse_public_page($giftItemPDFPage, 'wpgv_item_pdf.php');
  $lastpageIds[4] = wpgv_create_or_reuse_public_page($voucherSuccessPage);
  $lastpageIds[5] = wpgv_create_or_reuse_public_page($voucherCancelPage);
  $lastpageIds[6] = wpgv_create_or_reuse_public_page($giftCardPage);
  $lastpageIds[7] = wpgv_create_or_reuse_public_page($stripeSuccessPage);
  $lastpageIds[8] = wpgv_create_or_reuse_public_page($voucherBalancePage);

  if (!empty($lastpageIds[7])) {
    update_option('wpgv_stripesuccesspage', $lastpageIds[7]);
  }

  // The legacy demo item is made once. Every click used to add another "Demo Item",
  // and the category was never set on it (the check read !isset() of a value just set).
  $demo_category = term_exists('demo-category', 'wpgv_voucher_category');
  if (!$demo_category) {
    $demo_category = wp_insert_term(
      'Demo Category',
      'wpgv_voucher_category',
      array(
        'description' => 'Demo Category Description',
        'slug'        => 'demo-category',
      )
    );
  }
  // Also look among gift cards: the merge into the unified list moves legacy items there.
  $demo_items = get_posts(array(
    'post_type'   => array('wpgv_voucher_product', 'voucher_template'),
    'title'       => 'Demo Item',
    'post_status' => 'any',
    'numberposts' => 1,
    'fields'      => 'ids',
  ));
  if (!$demo_items) {
    $demoItem = array(
      'post_title'    => 'Demo Item',
      'post_status'   => 'publish',
      'post_author'   => get_current_user_id(),
      'post_type'     => 'wpgv_voucher_product',
    );
    $lastItemID = wp_insert_post($demoItem);
    if ($lastItemID && !is_wp_error($lastItemID)) {
      add_post_meta($lastItemID, 'description', 'Demo Description');
      add_post_meta($lastItemID, 'price', '100');
      add_post_meta($lastItemID, 'special_price', '80');
      if (is_array($demo_category) && !empty($demo_category['term_id'])) {
        wp_set_object_terms($lastItemID, (int) $demo_category['term_id'], 'wpgv_voucher_category');
      }
    }
  }

  if (!$lastpageIds[2])
    wp_die('Error creating template page');

  if (!$lastpageIds[3])
    wp_die('Error creating template page');

  return array($lastpageIds);
}

function wpgv_display_testmode_notice()
{

  global $wpdb;
  $setting_table  = $wpdb->prefix . 'giftvouchers_setting';
  $setting_options = $wpdb->get_row("SELECT * FROM $setting_table WHERE id = 1");

  $wpgv_paypal_client_id = get_option('wpgv_paypal_client_id') ? get_option('wpgv_paypal_client_id') : '';
  $wpgv_paypal_secret_key = get_option('wpgv_paypal_secret_key') ? get_option('wpgv_paypal_secret_key') : '';

  if ($setting_options->paypal && $setting_options->test_mode) {
    $class = 'notice notice-info is-dismissible';
    $message = sprintf(
      'PayPal Testmode has enabled in the <a href="%s" target="_blank">plugin settings</a> in <b>Gift Cards</b> plugin.',
      esc_url(admin_url('admin.php') . '?page=voucher-setting#payment')
    );
    printf('<div class="%1$s"><p>%2$s</p></div>', esc_attr($class), wp_kses_post($message));
  }

  if ($setting_options->paypal && (!$wpgv_paypal_client_id || !$wpgv_paypal_secret_key)) {
    $class = 'notice notice-info is-dismissible';
    $message = sprintf(
      'PayPal has enabled but empty client id or secret key in the <a href="%s" target="_blank">plugin settings</a> in <b>Gift Cards</b> plugin.',
      esc_url(admin_url('admin.php') . '?page=voucher-setting#payment')
    );
    printf('<div class="%1$s"><p>%2$s</p></div>', esc_attr($class), wp_kses_post($message));
  }

  if ($setting_options->stripe && (!$setting_options->stripe_publishable_key || !$setting_options->stripe_secret_key)) {
    $class = 'notice notice-info is-dismissible';
    $message = sprintf(
      'Stripe has enabled but empty Publishable key or Secret key in the <a href="%s" target="_blank">plugin settings</a> in <b>Gift Cards</b> plugin.',
      esc_url(admin_url('admin.php') . '?page=voucher-setting#payment')
    );
    printf('<div class="%1$s"><p>%2$s</p></div>', esc_attr($class), wp_kses_post($message));
  }

  if ($setting_options->sofort && !$setting_options->sofort_configure_key) {
    $class = 'notice notice-info is-dismissible';
    $message = sprintf(
      'Sofort has enabled but empty Configuration Key in the <a href="%s" target="_blank">plugin settings</a> in <b>Gift Cards</b> plugin.',
      esc_url(admin_url('admin.php') . '?page=voucher-setting#payment')
    );
    printf('<div class="%1$s"><p>%2$s</p></div>', esc_attr($class), wp_kses_post($message));
  }
}
add_action('admin_notices', 'wpgv_display_testmode_notice');


// Apply gift card code if valid and update cart totals
function wpgv_handle_gift_voucher_application($err, $err_code, $coupon)
{
  // Native Coupon code / Add coupons redemption is available only when the
  // plugin redemption form is disabled and WooCommerce integration is enabled.
  if (!wpgv_is_native_coupon_voucher_redemption_enabled()) {
    return $err;
  }

  // WooCommerce deprecated direct property access on coupon objects.
  $coupon_code = is_object($coupon) && method_exists($coupon, 'get_code')
    ? $coupon->get_code()
    : (is_object($coupon) && isset($coupon->code) ? $coupon->code : '');

  if ($coupon_code === '') {
    return $err;
  }

  $gift_voucher = new WPGV_Gift_Voucher($coupon_code);

  if (!$gift_voucher->get_id() || $gift_voucher->get_payment_status() !== 'Paid') {
    return $err;
  }

  $balance = $gift_voucher->get_balance();

  if (empty($balance) || $balance <= 0) {
    $message = esc_html__('This gift card has a zero balance.', 'gift-voucher');
    return $message;
  }

  if ($gift_voucher->has_expired()) {
    $message = esc_html__('Your gift card has expired.', 'gift-voucher');
    return $message;
  }

  if (!WC()->session->has_session()) {
    WC()->session->set_customer_session_cookie(true);
  }

  $session_data = (array) WC()->session->get(WPGIFT_SESSION_KEY);
  $session_data['gift_voucher'][$coupon_code] = 0;
  WC()->session->set(WPGIFT_SESSION_KEY, $session_data);

  wc_add_notice(esc_html__('Gift card applied successfully.', 'gift-voucher'), 'success');

  WC()->cart->calculate_totals();

  if (is_checkout() && !is_admin()) {
    wc_enqueue_js("jQuery('body').trigger('update_checkout');");
  }

  // Suppress WooCommerce's "invalid coupon" message because this code was
  // accepted as a plugin voucher and stored in the voucher session instead.
  return '';
}
add_filter('woocommerce_coupon_error', 'wpgv_handle_gift_voucher_application', 10, 3);
