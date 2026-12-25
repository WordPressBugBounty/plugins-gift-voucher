<?php

// Gift Card

if (!defined('ABSPATH')) exit;  // Exit if accessed directly

use PayPalCheckoutSdk\Orders\OrdersCreateRequest;

function wpgv__doajax_gift_card_pdf_save_func()
{

	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$nonce = isset($_POST['nonce']) ? wp_unslash($_POST['nonce']) : '';
	$is_valid_nonce = $nonce && (
		wp_verify_nonce($nonce, 'wpgv_giftitems_form_action') ||
		wp_verify_nonce($nonce, 'wpgv_giftitems_form_verify')
	);

	if (!$is_valid_nonce) {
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

	global $wpdb;
	$voucher_table 	= $wpdb->prefix . 'giftvouchers_list';
	$setting_options = get_data_settings_voucher();
	//get data ajax
	$buying_for = 'someone_else';
	$idVoucher = isset($_POST['idVoucher']) ? absint(base64_decode(wp_unslash($_POST['idVoucher']))) : 0;
	$priceVoucher = isset($_POST['priceVoucher']) ? sanitize_text_field(base64_decode(wp_unslash($_POST['priceVoucher']))) : '';
	$from = isset($_POST['giftTo']) ? sanitize_text_field(base64_decode(wp_unslash($_POST['giftTo']))) : '';
	$for = isset($_POST['giftFrom']) ? sanitize_text_field(base64_decode(wp_unslash($_POST['giftFrom']))) : '';
	$message = isset($_POST['giftDescription']) ? sanitize_textarea_field(base64_decode(wp_unslash($_POST['giftDescription']))) : '';
	$email = isset($_POST['giftEmail']) ? sanitize_text_field(base64_decode(wp_unslash($_POST['giftEmail']))) : '';
	$shipping_email = isset($_POST['recipientEmail']) ? sanitize_text_field(base64_decode(wp_unslash($_POST['recipientEmail']))) : '';
	$shipping = isset($_POST['nameShipping']) ? sanitize_text_field(base64_decode(wp_unslash($_POST['nameShipping']))) : '';
	$check_shipping = isset($_POST['type_shipping']) ? sanitize_text_field(base64_decode(wp_unslash($_POST['type_shipping']))) : '';
	$firstname = isset($_POST['fisrtName']) ? sanitize_text_field(base64_decode(wp_unslash($_POST['fisrtName']))) : '';
	$lastname = isset($_POST['lastName']) ? sanitize_text_field(base64_decode(wp_unslash($_POST['lastName']))) : '';
	$address = isset($_POST['address']) ? sanitize_text_field(base64_decode(wp_unslash($_POST['address']))) : '';
	$city = isset($_POST['city']) ? sanitize_text_field(base64_decode(wp_unslash($_POST['city']))) : '';
	$pincode = isset($_POST['postcode']) ? sanitize_text_field(base64_decode(wp_unslash($_POST['postcode']))) : '';
	$shipping_method = isset($_POST['shippingMethod']) ? sanitize_text_field(base64_decode(wp_unslash($_POST['shippingMethod']))) : '';
	$paymentmethod = isset($_POST['pay_method']) ? sanitize_text_field(base64_decode(wp_unslash($_POST['pay_method']))) : '';
	$typeGiftCard = isset($_POST['typeGiftCard']) ? sanitize_text_field(base64_decode(wp_unslash($_POST['typeGiftCard']))) : '';
	$send_email_date_time = isset($_POST['send_email_date_time']) ? sanitize_text_field(base64_decode(wp_unslash($_POST['send_email_date_time']))) : 'send_instantly';
	$wpgv_customer_receipt = get_option('wpgv_customer_receipt', 0);

	// check exp
	$wpgv_hide_expiry = get_option('wpgv_hide_expiry') ? get_option('wpgv_hide_expiry') : 'yes';
	$wpgv_expiry_date_format = get_option('wpgv_expiry_date_format') ? get_option('wpgv_expiry_date_format') : 'd.m.Y';
	$wpgv_add_extra_charges = wpgv_get_configured_extra_charge('wpgv_add_extra_charges_voucher');
	$priceVoucher = wpgv_validate_public_voucher_amount($priceVoucher, $setting_options);
	if (is_wp_error($priceVoucher)) {
		wp_send_json_error(array('message' => $priceVoucher->get_error_message()));
		wp_die();
	}

	// The card picture the browser sends was drawn with a code (#voucher-couponcode,
	// 16 digits). Keep that code so the PDF and the order agree: the server used to
	// make a new one, and the code printed on the gift card could not be redeemed.
	// Only a code that is malformed or already taken is replaced; the PDF is then
	// drawn from the order data instead of the picture, so it shows the real code.
	$posted_code = isset($_POST['couponcode']) ? sanitize_text_field(base64_decode(wp_unslash($_POST['couponcode']))) : '';
	$wpgv_use_card_picture = (bool) preg_match('/^[1-9][0-9]{15}$/', $posted_code) && !wpgv_couponcode_exists($posted_code);
	$code = $wpgv_use_card_picture ? $posted_code : wpgv_generate_unique_couponcode();
	if (is_wp_error($code)) {
		wp_send_json_error(array('message' => $code->get_error_message()));
		wp_die();
	}

	$shipping_charges = wpgv_get_shipping_charge_amount($check_shipping, $shipping_method, $setting_options);
	if (is_wp_error($shipping_charges)) {
		wp_send_json_error(array('message' => $shipping_charges->get_error_message()));
		wp_die();
	}

	// Reject gateways the shop owner has disabled before anything is persisted.
	$paymentmethod = wpgv_validate_public_payment_method($paymentmethod, $setting_options);
	if (is_wp_error($paymentmethod)) {
		wp_send_json_error(array('message' => $paymentmethod->get_error_message()));
		wp_die();
	}

	$voucher_id = $idVoucher;
	$template_options = $idVoucher ? get_post($idVoucher) : null;
	$template_title = $template_options && isset($template_options->post_title) ? $template_options->post_title : '';
	$voucher_expiry_meta = $voucher_id ? get_post_meta($voucher_id, 'wpgv_customize_template_voucher_expiry_value', true) : '';
	$voucher_expiry_value = !empty($voucher_expiry_meta) ? esc_html($voucher_expiry_meta) : $setting_options->voucher_expiry; // format day and number
	if ($wpgv_hide_expiry == 'no') {
		$expiry = __('No Expiry', 'gift-voucher');
	} else {
		$expiry = ($setting_options->voucher_expiry_type == 'days') ? gmdate($wpgv_expiry_date_format, strtotime('+' . $voucher_expiry_value . ' days', time())) . PHP_EOL : $voucher_expiry_value;
	}
	// Modern gift card flow renders from the posted canvas image, so keep style input optional.
	$voucher_style = isset($_POST['style']) ? sanitize_text_field(base64_decode(wp_unslash($_POST['style']))) : '0';
	//updaload image
	// Khởi tạo WP_Filesystem
	require_once(ABSPATH . 'wp-admin/includes/file.php');
	WP_Filesystem();

	global $wp_filesystem;

	$upload = wp_upload_dir();
	$upload_dir = $upload['basedir'] . '/voucherpdfuploads/';

	// Kiểm tra xem thư mục có tồn tại không, nếu không thì tạo nó
	if (!$wp_filesystem->exists($upload_dir)) {
		$wp_filesystem->mkdir($upload_dir, 0755);
	}

	$raw_canvas_image = isset($_POST['urlImage']) ? base64_decode(wp_unslash($_POST['urlImage']), true) : '';
	if (!is_string($raw_canvas_image) || $raw_canvas_image === '') {
		wp_send_json_error(array('message' => 'Invalid gift card image payload.'));
		wp_die();
	}

	if (!preg_match('/^data:image\/(png|jpeg|jpg);base64,/', $raw_canvas_image, $image_type_match)) {
		wp_send_json_error(array('message' => 'Invalid gift card image format.'));
		wp_die();
	}

	$image_extension = strtolower($image_type_match[1]) === 'jpeg' ? 'jpg' : strtolower($image_type_match[1]);
	$image = substr($raw_canvas_image, strpos($raw_canvas_image, ',') + 1);
	$image = str_replace(' ', '+', $image);
	$image = base64_decode($image, true);
	if ($image === false || $image === '') {
		wp_send_json_error(array('message' => 'Unable to decode gift card image.'));
		wp_die();
	}

	$max_image_bytes = defined('MB_IN_BYTES') ? 5 * MB_IN_BYTES : 5242880;
	if (strlen($image) > $max_image_bytes) {
		wp_send_json_error(array('message' => 'Gift card image is too large.'));
		wp_die();
	}

	// Ghi nội dung vào file bằng WP_Filesystem
	$image_filename = 'giftcard-' . time() . '-' . wp_generate_password(12, false, false) . '.' . $image_extension;
	$image_path = $upload_dir . $image_filename;
	$wp_filesystem->put_contents($image_path, $image, FS_CHMOD_FILE);
	if (!$wp_filesystem->exists($image_path)) {
		wp_send_json_error(array('message' => 'Unable to store gift card image.'));
		wp_die();
	}

	// Lấy kích thước hình ảnh
	$sizeimage = getimagesize($image_path);
	if ($sizeimage === false || empty($sizeimage['mime']) || !in_array($sizeimage['mime'], array('image/png', 'image/jpeg'), true)) {
		$wp_filesystem->delete($image_path);
		wp_send_json_error(array('message' => 'Invalid gift card image content.'));
		wp_die();
	}

	if (($sizeimage[0] ?? 0) > 5000 || ($sizeimage[1] ?? 0) > 5000) {
		$wp_filesystem->delete($image_path);
		wp_send_json_error(array('message' => 'Gift card image dimensions are too large.'));
		wp_die();
	}

	// Nếu cần, bạn có thể lưu URL của thư mục
	$dirUrl = $upload['baseurl'] . '/voucherpdfuploads/';
	$image_url = $dirUrl . $image_filename;

	$curr_time = time();
	$upload = wp_upload_dir();
	$upload_dir = $upload['basedir'];
	$upload_url = wpgv_sanitize_voucher_pdf_basename($curr_time . $code);
	$upload_dir = $upload_dir . '/voucherpdfuploads/' . $upload_url . '.pdf';
	require_once WPGIFT__PLUGIN_DIR . '/include/wpgv_giftcard_modern_pdf_helpers.php';
	$pdf_created = wpgv_generate_modern_giftcard_pdf(
		0,
		(object) array(
			'couponcode' => $code,
			'from_name'  => $for,
			'to_name'    => $from,
			'amount'     => $priceVoucher,
			'message'    => $message,
			'expiry'     => trim($expiry),
		),
		intval($idVoucher),
		null,
		$wpgv_use_card_picture ? $image_path : '',
		$upload_url
	);
	if (!$pdf_created || !file_exists($upload_dir)) {
		wp_send_json_error(array('message' => 'Unable to create PDF file.'));
		wp_die();
	}
	$wpdb->insert(
		$voucher_table,
		array(
			'order_type'		=> 'vouchers',
			'template_id' 		=> $idVoucher, //
			'buying_for'		=> $buying_for,
			'from_name' 		=> $for,
			'to_name' 			=> $from, //
			'amount'			=> $priceVoucher, //
			'message'			=> $message,
			'shipping_type'		=> $check_shipping,
			'shipping_email'	=> $shipping_email,
			'firstname'			=> $firstname, //
			'lastname'			=> $lastname,
			'email'				=> $email,
			'address'			=> $address,
			'postcode'			=> $pincode, //
			'shipping_method'	=> $shipping_method,
			'pay_method'		=> $paymentmethod,
			'expiry'			=> $expiry,
			'couponcode'		=> $code, //
			'voucherpdf_link'	=> $upload_url,
			'status'			=> 'unused',
			'payment_status'	=> 'Not Pay',
			'voucheradd_time'	=> current_time('mysql'),
			'check_send_mail'	=> 'unsent',
			//'email_send_date_time' => $send_email_date_time
		),
		array('%s', '%d', '%s', '%s', '%s', '%f', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s')
	);
	$lastid = $wpdb->insert_id;
	wpgv_save_voucher_pdf_context($lastid, array(
		'kind' => 'modern',
		'template_id' => $idVoucher,
	));
	$order_key = wpgv_create_voucher_order_key($lastid);
	WPGV_Gift_Voucher_Activity::record($lastid, 'create', '', 'Gift card ordered by ' . $for . ', Message: ' . $message);
	$titleVoucher = $template_title ? $template_title : get_the_title($idVoucher);
	//shipping as post
	$value = $priceVoucher + $wpgv_add_extra_charges + $shipping_charges;
	//Customer Receipt
	if ($wpgv_customer_receipt) {
		wpgv_generate_receipt_pdf_for_voucher($lastid);
	}
	$currency = wpgv_price_format($value);
	wpgv_update_voucher_meta($lastid, 'wpgv_extra_charges', wpgv_price_format($wpgv_add_extra_charges));
	wpgv_update_voucher_meta($lastid, 'wpgv_total_payable_amount', $currency);
	$success_url = get_site_url() . '/voucher-payment-successful/?voucheritem=' . $lastid . '&orderkey=' . rawurlencode($order_key);
	$cancel_url = get_site_url() . '/voucher-payment-cancel/?voucheritem=' . $lastid . '&orderkey=' . rawurlencode($order_key);
	$notify_url = get_site_url() . '/voucher-payment-successful/?voucheritem=' . $lastid . '&orderkey=' . rawurlencode($order_key);
	//check payment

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
						"reference_id" => $template_title ? $template_title : $titleVoucher,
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
		// $Sofortueberweisung->setNotificationUrl($notify_url);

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
			$stripeimage = wpgv_stripe_image_url(0, $image_url);
			$stripesuccesspageurl = get_option('wpgv_stripesuccesspage');

			//set api key
			$stripe = array(
				"publishable_key" => $setting_options->stripe_publishable_key,
				"secret_key"      => $setting_options->stripe_secret_key,
			);

			$camount = wpgv_get_stripe_amount_minor_units($value);
			$stripe_order_metadata = wpgv_get_stripe_order_binding_metadata($lastid, $order_key, $value, $setting_options->currency_code);

			wpgv_stripe_set_api($stripe['secret_key']);

			$is_stripe_ideal_enable = get_option('wpgv_stripe_ideal');

			// fix new
			try {
				if ($is_stripe_ideal_enable == 1) {
					$session = \Stripe\Checkout\Session::create([
						'payment_method_types' => ['card', 'ideal'],
						'line_items' => [[
							'price_data' => [
								'currency' => $setting_options->currency_code,
								'unit_amount' => $camount,
								'product_data' => wpgv_stripe_product_data($titleVoucher, $stripeimage),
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
								'product_data' => wpgv_stripe_product_data($titleVoucher, $stripeimage),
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
				wp_send_json_success(array('message' => "Stripe valid.", 'approve_link' => $session->url));
			} catch (Exception $ex) {
				wpgv_mark_voucher_order_pending($lastid);
				wp_send_json_error(array('message' => wpgv_stripe_session_error_message($ex, $lastid), 'order_kept' => true));
			}
		}
	} elseif ($paymentmethod == 'Per Invoice') {
		wp_send_json_success(array('message' => "Per Invoice valid.", 'approve_link' => $success_url . '&per_invoice=1'));
	}
	die();
}
add_action('wp_ajax_nopriv_wpgv_save_gift_card', 'wpgv__doajax_gift_card_pdf_save_func');
add_action('wp_ajax_wpgv_save_gift_card', 'wpgv__doajax_gift_card_pdf_save_func');
