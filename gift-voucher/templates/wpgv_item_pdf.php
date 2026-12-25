<?php
if (!defined('ABSPATH')) exit; // Prevent direct access
/*
 * Template Name: PDF Viewer Page Template
 * Description: A Page Template for pdf viewer.
 */

if (!isset($_GET['action']) || !isset($_GET['nonce'])) {
	exit();
}

$action = sanitize_text_field(wp_unslash($_GET['action']));
$nonce = sanitize_text_field(wp_unslash($_GET['nonce']));

if ($action === 'preview' && wp_verify_nonce($nonce, 'wpgv_giftitems_form_verify')) {
	$watermark = __('This is a preview gift card.', 'gift-voucher');
} else {
	wp_die(esc_html__('Security check failed', 'gift-voucher'));
}



// Same values as filter_input_array(INPUT_GET, FILTER_SANITIZE_STRING), without the PHP 8.1 deprecation.
$get = filter_input_array(INPUT_GET, FILTER_UNSAFE_RAW);
$get = $get ? array_map('wpgv_legacy_sanitize_string', $get) : [];
$catid = !empty($get['catid']) ? sanitize_text_field(base64_decode(wp_unslash($get['catid']))) : '';
$itemid    = !empty($get['itemid']) ? sanitize_text_field(base64_decode(wp_unslash($get['itemid']))) : '';
$buyingfor = !empty($get['buyingfor']) ? sanitize_text_field(base64_decode(wp_unslash($get['buyingfor']))) : '';
$for       = !empty($get['yourname']) ? sanitize_text_field(base64_decode(wp_unslash($get['yourname']))) : '';
$from      = !empty($get['recipientname']) ? sanitize_text_field(base64_decode(wp_unslash($get['recipientname']))) : '';
$value     = !empty($get['totalprice']) ? sanitize_text_field(base64_decode(wp_unslash($get['totalprice']))) : '';
$message   = !empty($get['recipientmessage']) ? sanitize_text_field(base64_decode(wp_unslash($get['recipientmessage']))) : '';

$code = '################';

global $wpdb;
$setting_options = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}giftvouchers_setting WHERE id = %d", 1));

$voucher_bgcolor = wpgv_hex2rgb($setting_options->voucher_bgcolor);
$voucher_color = wpgv_hex2rgb($setting_options->voucher_color);
$currency = ($setting_options->currency_position == 'Left') ? $setting_options->currency . ' ' . $value : $value . ' ' . $setting_options->currency;

$wpgv_hide_expiry = get_option('wpgv_hide_expiry') ? get_option('wpgv_hide_expiry') : 'yes';
$wpgv_expiry_date_format = get_option('wpgv_expiry_date_format') ? get_option('wpgv_expiry_date_format') : 'd.m.Y';

if ($wpgv_hide_expiry == 'no') {
	$expiry = __('No Expiry', 'gift-voucher');
} else {
	$expiry = ($setting_options->voucher_expiry_type == 'days')
		? gmdate($wpgv_expiry_date_format, strtotime('+' . $setting_options->voucher_expiry . ' days', time())) . PHP_EOL
		: $setting_options->voucher_expiry;
}

$formtype = 'item';
$preview = true;

if ($setting_options->is_style_choose_enable) {
	$voucher_style = !empty($get['style']) ? sanitize_text_field(base64_decode(wp_unslash($get['style']))) : '';
	$style_image = esc_html(get_post_meta($itemid, 'style' . ($voucher_style + 1) . '_image', true));
	$image_attributes = get_attached_file($style_image);
	$image = ($image_attributes) ? $image_attributes : get_option('wpgv_demoimageurl_item');
} else {
	$voucher_style = 0;
	$style_image = esc_html(wpgv_item_meta($itemid, 'style1_image'));
	$image_attributes = get_attached_file($style_image);
	$image = ($image_attributes) ? $image_attributes : get_option('wpgv_demoimageurl_item');
}

switch ($voucher_style) {
	case 0:
	case 1:
	case 2:
		$pdf = wpgv_pdf_render_standard_document(array(
			'style' => $voucher_style,
			'formtype' => $formtype,
			'image_path' => $image,
			'title' => get_the_title($itemid),
			'description' => esc_html(wpgv_item_meta($itemid, 'description')),
			'for' => $for,
			'from' => $from,
			'buyingfor' => $buyingfor,
			'currency' => $currency,
			'expiry' => $expiry,
			'message' => $message,
			'code' => $code,
			'preview' => true,
			'watermark' => $watermark,
			'voucher_bgcolor' => $voucher_bgcolor,
			'voucher_color' => $voucher_color,
			'footer_url' => isset($setting_options->pdf_footer_url) ? $setting_options->pdf_footer_url : '',
			'footer_email' => isset($setting_options->pdf_footer_email) ? $setting_options->pdf_footer_email : '',
			'hide_price' => get_option('wpgv_hide_price_item') ? get_option('wpgv_hide_price_item') : 0,
			'leftside_notice' => (get_option('wpgv_leftside_notice') != '') ? get_option('wpgv_leftside_notice') : __('Cash payment is not possible. The terms and conditions apply.', 'gift-voucher'),
			'barcode_enabled' => isset($setting_options->wpgv_barcode_on_voucher) ? $setting_options->wpgv_barcode_on_voucher : 0,
		));
		break;
	default:
		$pdf = new WP_Error('wpgv_pdf_invalid_style', __('Invalid gift card style selected.', 'gift-voucher'));
		break;
}

if (is_wp_error($pdf)) {
	wp_die(esc_html($pdf->get_error_message()));
}
ob_clean();
wpgv_pdf_output_to_browser($pdf);
