<?php
// namespace Sofort\SofortLib;
// Gift Items
if (!defined('ABSPATH')) exit;  // Exit if accessed directly

use PayPalCheckoutSdk\Orders\OrdersCreateRequest;

function wpgv__doajax_item_pdf_save_func()
{

	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	if (! isset($_POST['nonce']) || ! wp_verify_nonce(wp_unslash($_POST['nonce']), 'wpgv_giftitems_form_verify')) {
		wpgv_send_expired_form_error();
		wp_die();
	}

	// Basic transient-based rate limiting per IP to mitigate abuse
	$ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : 'unknown';
	$ip_key = 'wpgv_rl_' . md5($ip);
	$limit = intval(get_option('wpgv_public_rate_limit_per_min', 10));
	if ($limit <= 0) {
		$limit = 10;
	}
	$count = get_transient($ip_key);
	if ($count === false) {
		set_transient($ip_key, 1, 60);
	} else {
		if (intval($count) >= $limit) {
			wp_send_json_error(array('message' => 'Too many requests, please try again later.'));
			wp_die();
		}
		set_transient($ip_key, intval($count) + 1, 60);
	}

	$catid = sanitize_text_field(base64_decode($_POST['catid']));
	$itemid = sanitize_text_field(base64_decode($_POST['itemid']));
	$buyingfor = sanitize_text_field(base64_decode($_POST['buyingfor']));
	$for = sanitize_text_field(base64_decode($_POST['yourname']));
	$from = isset($_POST['recipientname']) ? sanitize_text_field(base64_decode($_POST['recipientname'])) : '';
	$value = sanitize_text_field(base64_decode($_POST['totalprice']));
	$message = sanitize_textarea_field(base64_decode($_POST['recipientmessage']));
	$shipping = sanitize_text_field(base64_decode($_POST['shipping']));
	$shipping_email = isset($_POST['shipping_email']) ? sanitize_email(base64_decode($_POST['shipping_email'])) : '';
	$firstname = isset($_POST['firstname']) ? sanitize_text_field(base64_decode($_POST['firstname'])) : '';
	$lastname = isset($_POST['lastname']) ? sanitize_text_field(base64_decode($_POST['lastname'])) : '';
	$receipt_email = isset($_POST['receipt_email']) ? sanitize_email(base64_decode($_POST['receipt_email'])) : '';
	$address = isset($_POST['address']) ? sanitize_text_field(base64_decode($_POST['address'])) : '';
	$pincode = isset($_POST['pincode']) ? sanitize_text_field(base64_decode($_POST['pincode'])) : '';
	$shipping_method = isset($_POST['shipping_method']) ? sanitize_text_field(base64_decode($_POST['shipping_method'])) : '';
	$paymentmethod = sanitize_text_field(base64_decode($_POST['paymentmethod']));

	global $wpdb;
	$voucher_table 	= $wpdb->prefix . 'giftvouchers_list';
	$setting_table 	= $wpdb->prefix . 'giftvouchers_setting';
	$setting_options = $wpdb->get_row("SELECT * FROM $setting_table WHERE id = 1");

	// Reject gateways the shop owner has disabled before anything is persisted.
	$paymentmethod = wpgv_validate_public_payment_method($paymentmethod, $setting_options);
	if (is_wp_error($paymentmethod)) {
		wp_send_json_error(array('message' => $paymentmethod->get_error_message()));
		wp_die();
	}

	// Invariant #3 of docs-ai/README.md: everything is validated before the first
	// write, so a rejected request leaves no order row, no coupon code and no PDF.
	// This block used to run partly after $wpdb->insert(); see fix 12.

	$itemid = (int) $itemid;
	if (!wpgv_is_purchasable_gift_item($itemid)) {
		wp_send_json_error(array('message' => __('Invalid gift card selected.', 'gift-voucher')), 400);
		wp_die();
	}

	// catid is optional - the form omits it when no category filter is used - but
	// a supplied value must be a real term of the item taxonomy.
	$catid = (int) $catid;
	if ($catid > 0) {
		$term = get_term($catid, WPGV_CATEGORY_TAXONOMY);
		if (!$term || is_wp_error($term)) {
			wp_send_json_error(array('message' => __('Invalid gift card category.', 'gift-voucher')), 400);
			wp_die();
		}
	}

	// Shipping is resolved through the shared helper, which rejects a method that
	// matches nothing in the settings. The old inline loop silently charged zero
	// for an unknown method, so a made-up shipping_method meant free shipping.
	$shipping_charges = wpgv_get_shipping_charge_amount($shipping, $shipping_method, $setting_options);
	if (is_wp_error($shipping_charges)) {
		wp_send_json_error(array('message' => $shipping_charges->get_error_message()), 400);
		wp_die();
	}

	// $price is the FACE VALUE: it goes into giftvouchers_list.amount and becomes
	// the recipient's balance. $value is what the BUYER PAYS. An item priced 100
	// with a special price of 80 charges 80 and credits 100 - that gap is the
	// promotion, confirmed by the product owner. Never collapse the two.
	// See docs-ai/AI_DATA_FLOW.md "Face value vs promotional price".
	//
	// Resolved before a coupon code is minted, so a rejected request does not burn
	// one. A priced item takes both numbers from the database and ignores what
	// the browser sent. An item with no price lets the customer choose the
	// amount, and only that amount is range-checked against Min/Max Voucher
	// Value - a shop owner's own item price is never held to that range.
	$customer_amount = isset($_POST['customamount']) ? sanitize_text_field(base64_decode(wp_unslash($_POST['customamount']))) : '';
	$amounts = wpgv_resolve_item_amounts($itemid, $customer_amount, $setting_options);
	if (is_wp_error($amounts)) {
		wp_send_json_error(array('message' => $amounts->get_error_message()), 400);
		wp_die();
	}
	$price = $amounts['face'];

	$code = wpgv_generate_unique_couponcode();
	if (is_wp_error($code)) {
		wp_send_json_error(array('message' => $code->get_error_message()));
		wp_die();
	}
	$voucher_bgcolor = wpgv_hex2rgb($setting_options->voucher_bgcolor);
	$voucher_color = wpgv_hex2rgb($setting_options->voucher_color);

	$currency = wpgv_price_format($price);
	$value = $amounts['pay'];

	$wpgv_hide_expiry = get_option('wpgv_hide_expiry') ? get_option('wpgv_hide_expiry') : 'yes';
	$wpgv_customer_receipt = get_option('wpgv_customer_receipt') ? get_option('wpgv_customer_receipt') : 0;
	$wpgv_expiry_date_format = get_option('wpgv_expiry_date_format') ? get_option('wpgv_expiry_date_format') : 'd.m.Y';
	$wpgv_enable_pdf_saving = get_option('wpgv_enable_pdf_saving') ? get_option('wpgv_enable_pdf_saving') : 0;

	// Optional settings with safe defaults
	$wpgv_add_extra_charges = get_option('wpgv_add_extra_charges_item') ? get_option('wpgv_add_extra_charges_item') : 0;
	$is_stripe_ideal_enable = get_option('wpgv_stripe_ideal') ? get_option('wpgv_stripe_ideal') : 0;
	$wpgv_barcode_on_voucher = isset($setting_options->wpgv_barcode_on_voucher) ? $setting_options->wpgv_barcode_on_voucher : 0;

	if ($wpgv_hide_expiry == 'no') {
		$expiry = __('No Expiry', 'gift-voucher');
	} else {
		$expiry = ($setting_options->voucher_expiry_type == 'days') ? gmdate($wpgv_expiry_date_format, strtotime('+' . $setting_options->voucher_expiry . ' days', time())) . PHP_EOL : $setting_options->voucher_expiry;
	}

	$upload = wp_upload_dir();
	$upload_dir = $upload['basedir'];
	$curr_time = time();
	$upload_url = wpgv_sanitize_voucher_pdf_basename($curr_time . $code);
	$upload_dir = $upload_dir . '/voucherpdfuploads/' . $upload_url . '.pdf';

	$formtype = 'item';
	$preview = false;

	if ($setting_options->is_style_choose_enable) {
		// A missing or odd style is style 1; '' + 1 below was a PHP 8 fatal error.
		$voucher_style = isset($_POST['style']) ? absint(base64_decode(sanitize_text_field(wp_unslash($_POST['style'])))) : 0;
		$voucher_style = ($voucher_style <= 2) ? $voucher_style : 0;
		$style_image = esc_html(get_post_meta($itemid, 'style' . ($voucher_style + 1) . '_image', true));
		$image_attributes = get_attached_file($style_image);
		$image = ($image_attributes) ? $image_attributes : get_option('wpgv_demoimageurl_item');
		$stripeimage = wpgv_stripe_image_url($style_image, get_option('wpgv_demoimageurl_item'));
	} else {
		$voucher_style = 0;
		$style_image = esc_html(wpgv_item_meta($itemid, 'style1_image'));
		$image_attributes = get_attached_file($style_image);
		$image = ($image_attributes) ? $image_attributes : get_option('wpgv_demoimageurl_item');
		$stripeimage = wpgv_stripe_image_url($style_image, get_option('wpgv_demoimageurl_item'));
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
				'preview' => false,
				'voucher_bgcolor' => $voucher_bgcolor,
				'voucher_color' => $voucher_color,
				'footer_url' => isset($setting_options->pdf_footer_url) ? $setting_options->pdf_footer_url : '',
				'footer_email' => isset($setting_options->pdf_footer_email) ? $setting_options->pdf_footer_email : '',
				'hide_price' => get_option('wpgv_hide_price_item') ? get_option('wpgv_hide_price_item') : 0,
				'leftside_notice' => (get_option('wpgv_leftside_notice') != '') ? get_option('wpgv_leftside_notice') : __('Cash payment is not possible. The terms and conditions apply.', 'gift-voucher'),
				'barcode_enabled' => $wpgv_barcode_on_voucher,
			));
			break;
		default:
			$pdf = new WP_Error('wpgv_pdf_invalid_style', __('Invalid gift card style selected.', 'gift-voucher'));
			break;
	}

	if (is_wp_error($pdf)) {
		wp_send_json_error(array('message' => $pdf->get_error_message()));
	}

	wpgv_pdf_output_to_file($pdf, $upload_dir);

	$wpdb->insert(
		$voucher_table,
		array(
			'order_type'		=> 'items',
			'itemcat_id' 		=> $catid,
			'item_id' 			=> $itemid,
			'buying_for'		=> $buyingfor,
			'from_name' 		=> $for,
			'to_name' 			=> $from,
			'amount'			=> $price,
			'message'			=> $message,
			'shipping_type'		=> $shipping,
			'shipping_email'	=> $shipping_email,
			'firstname'			=> $firstname,
			'lastname'			=> $lastname,
			'email'				=> $receipt_email,
			'address'			=> $address,
			'postcode'			=> $pincode,
			'shipping_method'	=> $shipping_method,
			'pay_method'		=> $paymentmethod,
			'expiry'			=> $expiry,
			'couponcode'		=> $code,
			'voucherpdf_link'	=> $upload_url,
			'status'			=> 'unused',
			'voucheradd_time'	=> current_time('mysql'),
			'payment_status'	=> 'Not Pay',
			'check_send_mail'	=> 'unsent',
		),
		array('%s', '%d', '%d', '%s', '%s', '%s', '%f', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s')
	);

	$lastid = $wpdb->insert_id;
	wpgv_save_voucher_pdf_context($lastid, array(
		'kind' => 'standard_list',
		'template_id' => $itemid,
		'style' => $voucher_style,
	));
	$order_key = wpgv_create_voucher_order_key($lastid);
	WPGV_Gift_Voucher_Activity::record($lastid, 'create', '', 'Gift card ordered by ' . $for . ', Message: ' . $message);

	// $shipping_charges was resolved before the insert. The loop that used to sit
	// here indexed $preshipping_method[1] without checking it existed, and treated
	// an unmatched method as zero cost.
	$value += $shipping_charges;
	$value += $wpgv_add_extra_charges;


	//Customer Receipt
	if ($wpgv_customer_receipt) {
		wpgv_generate_receipt_pdf_for_voucher($lastid);
	}

	$currency = wpgv_price_format($value);
	wpgv_update_voucher_meta($lastid, 'wpgv_total_payable_amount', $currency);

	$success_url = get_site_url() . '/voucher-payment-successful/?voucheritem=' . $lastid . '&orderkey=' . rawurlencode($order_key);
	$cancel_url = get_site_url() . '/voucher-payment-cancel/?voucheritem=' . $lastid . '&orderkey=' . rawurlencode($order_key);
	$notify_url = get_site_url() . '/voucher-payment-successful/?voucheritem=' . $lastid . '&orderkey=' . rawurlencode($order_key);

	$wpgv_paypal_client_id = get_option('wpgv_paypal_client_id') ? get_option('wpgv_paypal_client_id') : '';
	$wpgv_paypal_secret_key = get_option('wpgv_paypal_secret_key') ? get_option('wpgv_paypal_secret_key') : '';

	if ($paymentmethod == 'Paypal') {
		if (empty($wpgv_paypal_client_id) || empty($wpgv_paypal_secret_key)) {
			$error_message = "PayPal Client ID or Secret Key are both empty.";
			wpgv_mark_voucher_order_pending($lastid);
			wp_send_json_error(array('message' => $error_message, 'order_kept' => true));
		} else {
			require_once(WPGIFT__PLUGIN_DIR . '/vendor/autoload.php');
			require_once(WPGIFT__PLUGIN_DIR . '/include/PayPalAuth.php');

			if (!PayPalAuth::isCredentialsValid()) {
				$error_message = "PayPal Client ID or Secret Key is invalid or the PayPal Mode is not compatible with the provided credentials.";
				wpgv_mark_voucher_order_pending($lastid);
				wp_send_json_error(array('message' => $error_message, 'order_kept' => true));
			} else {
				$client = PayPalAuth::client();
				$request = new OrdersCreateRequest();
				$request->prefer('return=representation');
				$request->body = [
					"intent" => "CAPTURE",
					"purchase_units" => [[
						// $template_options only exists in the standard voucher flow;
						// here it was undefined, so PayPal received a null reference_id.
						"reference_id" => get_the_title($itemid),
						"amount" => [
							"value" => $value,
							"currency_code" => $setting_options->currency_code
						]
					]],
					"application_context" => wpgv_paypal_application_context($cancel_url, $success_url)
				];

				try {
					// Call API with your client and get a response for your call
					$response = $client->execute($request);
					$paypal_order_id = strval($response->result->id);
					wpgv_update_voucher_meta($lastid, 'wpgv_paypal_order_id', $paypal_order_id);
					// If call returns body in response, you can get the deserialized version from the result attribute of the response
					// Initialize an empty approve_link variable
					$approve_link = '';

					// If call returns body in response, you can get the deserialized version from the result attribute of the response
					foreach ($response->result->links as $link) {
						if ($link->rel == "approve") {
							$approve_link = $link->href;
						}
					}

					// Check if the approve_link is empty
					if (!empty($approve_link)) {
						wp_send_json_success(array('message' => "PayPal valid.", 'approve_link' => $approve_link));
					} else {
						wpgv_mark_voucher_order_pending($lastid);
						wp_send_json_error(array('message' => "No PayPal approve link found.", 'order_kept' => true));
					}
				} catch (\Exception $ex) {
					// Any failure, not only PayPal's HTTP errors: a network or SSL error was a fatal error.
					// (The old catch named HttpException without its namespace, so it never matched.)
					wpgv_mark_voucher_order_pending($lastid);
					wp_send_json_error(array('message' => "PayPal order creation failed.", 'order_kept' => true));
				}
			}
		}
	} elseif ($paymentmethod == 'Sofort') {

		$Sofortueberweisung = new Sofortueberweisung($setting_options->sofort_configure_key);

		$Sofortueberweisung->setAmount($value);
		$Sofortueberweisung->setCurrencyCode($setting_options->currency_code);

		$Sofortueberweisung->setReason($setting_options->reason_for_payment, $lastid);
		$Sofortueberweisung->setSuccessUrl($success_url, true);
		$Sofortueberweisung->setAbortUrl($cancel_url);
		$Sofortueberweisung->setNotificationUrl($notify_url);

		$Sofortueberweisung->sendRequest();

		if ($Sofortueberweisung->isError()) {
			//SOFORT-API didn't accept the data
			$error_message = "Sofort is invalid.";
			wpgv_mark_voucher_order_pending($lastid);
			wp_send_json_error(array('message' => $error_message, 'order_kept' => true));
		} else {
			//buyer must be redirected to $paymentUrl else payment cannot be successfully completed!
			// The success page asks Sofort about this transaction before it marks the order Paid.
			wpgv_update_voucher_meta($lastid, 'wpgv_sofort_transaction_id', sanitize_text_field((string) $Sofortueberweisung->getTransactionId()));
			$paymentUrl = $Sofortueberweisung->getPaymentUrl();
			wp_send_json_success(array('message' => "Sofort valid.", 'approve_link' => $paymentUrl));
		}
	} elseif ($paymentmethod == 'Stripe') {

		if (empty($setting_options->stripe_publishable_key) || empty($setting_options->stripe_secret_key)) {
			$error_message = "Stripe Publishable key or Stripe Secret Key are both empty.";
			wpgv_mark_voucher_order_pending($lastid);
			wp_send_json_error(array('message' => $error_message, 'order_kept' => true));
		} else {
			$stripesuccesspageurl = get_option('wpgv_stripesuccesspage');

			//set api key
			$stripe = array(
				"publishable_key" => $setting_options->stripe_publishable_key,
				"secret_key"      => $setting_options->stripe_secret_key,
			);

			$camount = wpgv_get_stripe_amount_minor_units($value);
			$stripe_order_metadata = wpgv_get_stripe_order_binding_metadata($lastid, $order_key, $value, $setting_options->currency_code);
			$stripeemail = ($receipt_email) ? $receipt_email : $shipping_email;

			wpgv_stripe_set_api($stripe['secret_key']);

			// Fix new
			try {
				if ($is_stripe_ideal_enable == 1) {
					$session = \Stripe\Checkout\Session::create([
						'payment_method_types' => ['card', 'ideal'],
						'line_items' => [[
							'price_data' => [
								'currency' => $setting_options->currency_code,
								'unit_amount' => $camount,
								'product_data' => wpgv_stripe_product_data(get_the_title($itemid), $stripeimage),
							],
							'quantity' => 1,
						]],
						'mode' => 'payment',
						'client_reference_id' => (string) $lastid,
						'metadata' => $stripe_order_metadata,
						'payment_intent_data' => array(
							'metadata' => $stripe_order_metadata,
						),
						'success_url' => get_page_link($stripesuccesspageurl) . '/?voucheritem=' . $lastid . '&orderkey=' . rawurlencode($order_key) . '&sessionid={CHECKOUT_SESSION_ID}',
						'cancel_url' => $cancel_url,
					]);
				} else {
					$session = \Stripe\Checkout\Session::create([
						'payment_method_types' => ['card'],
						'line_items' => [[
							'price_data' => [
								'currency' => $setting_options->currency_code,
								'unit_amount' => $camount,
								'product_data' => wpgv_stripe_product_data(get_the_title($itemid), $stripeimage),
							],
							'quantity' => 1,
						]],
						'mode' => 'payment',
						'client_reference_id' => (string) $lastid,
						'metadata' => $stripe_order_metadata,
						'payment_intent_data' => array(
							'metadata' => $stripe_order_metadata,
						),
						'success_url' => get_page_link($stripesuccesspageurl) . '/?voucheritem=' . $lastid . '&orderkey=' . rawurlencode($order_key) . '&sessionid={CHECKOUT_SESSION_ID}',
						'cancel_url' => $cancel_url,
					]);
				}

				$stripesuccesspageurl = get_option('wpgv_stripesuccesspage');
				// $email is never set in this handler, so the old ($email) ? $email : $shipping_email
				// always gave $shipping_email and logged "Undefined variable $email".
				$stripeemail = $shipping_email;
				wp_send_json_success(array('message' => "Stripe valid.", 'approve_link' => $session->url));
			} catch (Exception $ex) {
				wpgv_mark_voucher_order_pending($lastid);
				wp_send_json_error(array('message' => wpgv_stripe_session_error_message($ex, $lastid), 'order_kept' => true));
			}
		}
	} elseif ($paymentmethod == 'Per Invoice') {
		wp_send_json_success(array('message' => "Per Invoice valid.", 'approve_link' => $success_url . '&per_invoice=1'));
	}

	wp_die();
}
add_action('wp_ajax_nopriv_wpgv_doajax_item_pdf_save_func', 'wpgv__doajax_item_pdf_save_func');
add_action('wp_ajax_wpgv_doajax_item_pdf_save_func', 'wpgv__doajax_item_pdf_save_func');
