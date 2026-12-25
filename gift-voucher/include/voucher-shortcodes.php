<?php

if (!defined('ABSPATH')) exit;  // Exit if accessed directly

use PayPalCheckoutSdk\Orders\OrdersCaptureRequest;

/**
 * Has Sofort received the money for this order?
 *
 * Sofort orders were never marked Paid: the success page only knew PayPal. It
 * now asks Sofort about the transaction saved with the order. received,
 * untraceable and pending (Sofort's "not credited yet", which it guarantees)
 * count as paid; loss and refunded do not. The answer can be given through the
 * wpgv_sofort_transaction_status filter (used by the plugin's tests).
 *
 * @param int    $voucher_id
 * @param object $setting_options
 * @return bool
 */
function wpgv_sofort_payment_received($voucher_id, $setting_options)
{
	$transaction_id = (string) get_metadata('post', (int) $voucher_id, 'wpgv_sofort_transaction_id', true);
	if ($transaction_id === '') {
		return false;
	}

	$status = apply_filters('wpgv_sofort_transaction_status', null, $transaction_id, (int) $voucher_id);
	if ($status === null) {
		if (empty($setting_options->sofort_configure_key)) {
			return false;
		}
		require_once WPGIFT__PLUGIN_DIR . '/vendor/sofort/core/sofortLibTransactionData.inc.php';
		try {
			$transaction = new SofortLibTransactionData($setting_options->sofort_configure_key);
			$transaction->addTransaction($transaction_id);
			$transaction->sendRequest();
			$status = $transaction->isError() ? '' : (string) $transaction->getStatus();
		} catch (Exception $ex) {
			$status = '';
		}
	}

	return in_array((string) $status, array('received', 'untraceable', 'pending'), true);
}

// Function for Voucher Payment Successful Shortcode
function wpgv_voucher_successful_shortcode()
{
	global $wpdb;
	$return = '';

	$voucher_table 	= $wpdb->prefix . 'giftvouchers_list';
	$setting_table 	= $wpdb->prefix . 'giftvouchers_setting';
	$setting_options = $wpdb->get_row($wpdb->prepare("SELECT * FROM $setting_table WHERE id = %d", 1));
	if (isset($_GET['voucheritem'])) {
		$voucheritem = absint($_GET['voucheritem']);
		$voucher_options = $wpdb->get_row(
			$wpdb->prepare("SELECT * FROM $voucher_table WHERE id = %d", $voucheritem)
		);
		if (!$voucher_options) {
			return '<div class="error"><p>' . esc_html__('This URL is invalid. You can not access this page directly.', 'gift-voucher') . '</p></div>';
		}
		$request_order_key = isset($_GET['orderkey']) ? sanitize_text_field(wp_unslash($_GET['orderkey'])) : '';
		if (!wpgv_is_valid_voucher_order_key($voucheritem, $request_order_key)) {
			return '<div class="error"><p>' . esc_html__('This URL is invalid. You can not access this page directly.', 'gift-voucher') . '</p></div>';
		}
		$is_per_invoice_request = isset($_GET['per_invoice']) && absint($_GET['per_invoice']) === 1;
		$is_per_invoice_order = $voucher_options->pay_method === 'Per Invoice';
		$payment_verified = $voucher_options->payment_status === 'Paid';
		$check_send_mail = $voucher_options->check_send_mail;

		if ((strtotime($voucher_options->voucheradd_time) + 3600) < strtotime(current_time('mysql'))) {
			return '<div class="error"><p>' . esc_html__('This URL is invalid. You can not access this page directly.', 'gift-voucher') . '</p></div>';
		}
		if ($is_per_invoice_order && !$is_per_invoice_request) {
			return '<div class="error"><p>' . esc_html__('This payment has not been verified yet. Please use the original confirmation link.', 'gift-voucher') . '</p></div>';
		}

		if (!$is_per_invoice_order && !$payment_verified) {
			if ($voucher_options->pay_method === 'Paypal' && isset($_GET['token'])) {
				require_once(WPGIFT__PLUGIN_DIR . '/vendor/autoload.php');
				require_once(WPGIFT__PLUGIN_DIR . '/include/PayPalAuth.php');
				$paypal_order_id = sanitize_text_field(get_post_meta($voucheritem, 'wpgv_paypal_order_id', true));
				$paypal_token = sanitize_text_field(wp_unslash($_GET['token']));

				if ($paypal_order_id === '' || !hash_equals($paypal_order_id, $paypal_token)) {
					return '<div class="error"><p>' . esc_html__('Payment has not been verified yet. Please complete the payment process first.', 'gift-voucher') . '</p></div>';
				}

				$client = PayPalAuth::client();
				$request = new OrdersCaptureRequest($paypal_order_id);
				$request->prefer('return=representation');
				$result_getId = null;

				try {
					$response = $client->execute($request);
					$result_getId = isset($response->result->id) ? $response->result->id : null;
					$paypal_status = isset($response->result->status) ? strtoupper($response->result->status) : '';

					if ($paypal_status === 'COMPLETED') {
						$wpdb->update(
							$voucher_table,
							array(
								'payment_status' 	=> 'Paid',
								'voucheradd_time'	=> current_time('mysql')
							),
							array('id' => $voucheritem),
							array(
								'%s',
								'%s'
							),
							array('%d')
						);

						wpgv_update_voucher_meta($voucheritem, 'wpgv_paypal_payment_key', $result_getId, true);
						wpgv_update_voucher_meta($voucheritem, 'wpgv_paypal_mode_for_transaction', (!$setting_options->test_mode) ? 'Livemode' : 'Testmode', true);
						WPGV_Gift_Voucher_Activity::record($voucheritem, 'firsttransact', $voucher_options->amount, 'Gift card payment received.');

						$voucher_options->payment_status = 'Paid';
						$voucher_options->voucheradd_time = current_time('mysql');
						$payment_verified = true;
					}
				} catch (Exception $ex) {
					return '<div class="error"><p>' . esc_html__('Payment verification failed. Please contact us if you have already been charged.', 'gift-voucher') . '</p></div>';
				}
			}

			if ($voucher_options->pay_method === 'Sofort' && wpgv_sofort_payment_received($voucheritem, $setting_options)) {
				// Conditional update: only one request (buyer's return or Sofort's notification) credits it.
				$updated = $wpdb->query($wpdb->prepare(
					"UPDATE `{$voucher_table}` SET `payment_status` = %s, `voucheradd_time` = %s WHERE `id` = %d AND `payment_status` <> %s",
					'Paid',
					current_time('mysql'),
					$voucheritem,
					'Paid'
				));
				if ($updated) {
					WPGV_Gift_Voucher_Activity::record($voucheritem, 'firsttransact', $voucher_options->amount, 'Gift card payment received.');
				}
				$voucher_options->payment_status = 'Paid';
				$voucher_options->voucheradd_time = current_time('mysql');
				$payment_verified = true;
			}

			if (!$payment_verified) {
				return '<div class="error"><p>' . esc_html__('Payment has not been verified yet. This page cannot complete the order directly.', 'gift-voucher') . '</p></div>';
			}
		}

		$customer_receipt = (get_option('wpgv_customer_receipt') != '') ? get_option('wpgv_customer_receipt') : 0;

		if ($is_per_invoice_request && $customer_receipt == 0) {
			// Mail not send

			$upload = wp_upload_dir();
			$upload_dir = $upload['basedir'];
			$attachments[0] = wpgv_get_voucher_pdf_path($voucher_options->voucherpdf_link);
			$attachments[1] = wpgv_get_voucher_pdf_path($voucher_options->voucherpdf_link, '-receipt');

			$adminemailsubject = get_option('wpgv_adminemailsubject') ? get_option('wpgv_adminemailsubject') : 'New Gift Card Order Received from {customer_name}  (Order No: {order_number})!';
			$adminemailbody = get_option('wpgv_adminemailbody') ? get_option('wpgv_adminemailbody') : '<p>Hello, New Gift Card Order received.</p><p><strong>Order Id:</strong> {order_number}</p><p><strong>Name:</strong> {customer_name}<br /><strong>Email:</strong> {customer_email}<br /><strong>Address:</strong> {customer_address}<br /><strong>Postcode:</strong> {customer_postcode}</p>';

			$toadmin = $setting_options->sender_name . ' <' . $setting_options->sender_email . '>';
			$subadmin = wpgv_mailvarstr($adminemailsubject, $setting_options, $voucher_options);
			$bodyadmin = wpgv_mailvarstr($adminemailbody, $setting_options, $voucher_options);
			$headersadmin = 'Content-type: text/html;charset=utf-8' . "\r\n";
			$headersadmin .= 'From: ' . $setting_options->sender_name . ' <' . $setting_options->sender_email . '>' . "\r\n";
			$headersadmin .= 'Reply-to: ' . $voucher_options->from_name . ' <' . $voucher_options->email . '>' . "\r\n";

			// Claim before sending, then close the claim, so a page reload can
			// not queue another copy of this email.
			if ($check_send_mail === 'unsent' && wpgv_claim_voucher_mail_send($voucheritem)) {
				wp_mail($toadmin, $subadmin, $bodyadmin, $headersadmin, $attachments);
				update_check_send_mail($voucheritem, 'sent');
			}

			$successpagemessage = get_option('wpgv_successpagemessage') ? get_option('wpgv_successpagemessage') : 'We have got your order! <br>Please complete payment process and contact us for further details';
			$return .= '<div class="success">' . sprintf(stripslashes($successpagemessage), $voucher_options->email) . '</div>';

			if ($setting_options->bank_info != '') {
				$return .= $setting_options->bank_info;
			}
		} else {

			$emailsubject = get_option('wpgv_emailsubject') ? get_option('wpgv_emailsubject') : 'Order Confirmation - Your Order with {company_name} (Gift Card Order No: {order_number} ) has been successfully placed!';
			$recipientemailsubject = get_option('wpgv_recipientemailsubject') ? get_option('wpgv_recipientemailsubject') : 'Gift Card - You have received a gift card from {company_name}';
			$recipientemailbody = get_option('wpgv_recipientemailbody') ? get_option('wpgv_recipientemailbody') : '<p>Dear <strong>{recipient_name}</strong>,</p><p>You have received a gift card from <strong>{customer_name}</strong>.</p><p>You can download the gift card from {pdf_link}.</p><p>- For any clarifications please feel free to email us at {sender_email}.</p><p><strong>Warm Regards, <br /></strong> <strong>{company_name}<br />{website_url}</strong></p>';
			if ($is_per_invoice_request) {
				$emailbody = get_option('wpgv_emailbodyperinvoice') ? get_option('wpgv_emailbodyperinvoice') : '<p>Dear <strong>{customer_name}</strong>,</p><p>Order successfully placed.</p><p>We are pleased to confirm your order no {order_number}</p><p>Thank you for shopping with <strong>{company_name}</strong>!</p><p>You can download the gift card from {pdf_link}.</p><p>You will pay us directly into bank. Our bank details are below:</p><p><strong>Account Number: </strong>XXXXXXXXXXXX<br /><strong>Bank Code: </strong>XXXXXXXX</p><p>- For any clarifications please feel free to email us at {sender_email}.</p><p><strong>Warm Regards, <br /></strong> <strong>{company_name}<br />{website_url}</strong></p>';
			} else {
				$emailbody = get_option('wpgv_emailbody') ? get_option('wpgv_emailbody') : '<p>Dear <strong>{customer_name}</strong>,</p><p>Order successfully placed.</p><p>We are pleased to confirm your order no {order_number}</p><p>Thank you for shopping with <strong>{company_name}</strong>!</p><p>You can download the gift card from {pdf_link}.</p><p>- For any clarifications please feel free to email us at {sender_email}.</p><p><strong>Warm Regards, <br /></strong> <strong>{company_name}<br />{website_url}</strong></p>';
			}

			$adminemailsubject = get_option('wpgv_adminemailsubject') ? get_option('wpgv_adminemailsubject') : 'New Gift Card Order Received from {customer_name}  (Order No: {order_number})!';
			$adminemailbody = get_option('wpgv_adminemailbody') ? get_option('wpgv_adminemailbody') : '<p>Hello, New Gift Card Order received.</p><p><strong>Order Id:</strong> {order_number}</p><p><strong>Name:</strong> {customer_name}<br /><strong>Email:</strong> {customer_email}<br /><strong>Address:</strong> {customer_address}<br /><strong>Postcode:</strong> {customer_postcode}</p>';

			$upload = wp_upload_dir();
			$upload_dir = $upload['basedir'];
			$attachments[0] = wpgv_get_voucher_pdf_path($voucher_options->voucherpdf_link);
			$headers = 'Content-type: text/html;charset=utf-8' . "\r\n";
			$headers .= 'From: ' . $setting_options->sender_name . ' <' . $setting_options->sender_email . '>' . "\r\n";
			$headers .= 'Reply-to: ' . $setting_options->sender_name . ' <' . $setting_options->sender_email . '>' . "\r\n";

			// One atomic claim covers all three emails below. Without it every
			// reload of this URL sends another set, each with the PDFs attached.
			$can_send = ($check_send_mail === 'unsent') && wpgv_claim_voucher_mail_send($voucheritem);

			// A Per Invoice order is not paid yet: the recipient gets nothing and the
			// buyer gets the receipt, not the voucher, until the shop has the money.
			$before_payment = $is_per_invoice_request && !$payment_verified;

			/* Recipient Mail */
			if ($can_send && !$before_payment && $voucher_options->shipping_type != 'shipping_as_post') {
				$recipientsub = wpgv_mailvarstr($recipientemailsubject, $setting_options, $voucher_options);
				$recipientmsg = wpgv_mailvarstr($recipientemailbody, $setting_options, $voucher_options);
				$recipientto = $voucher_options->to_name . '<' . $voucher_options->shipping_email . '>';
				if ($voucher_options->buying_for == 'yourself') {
					$recipientto = $voucher_options->from_name . '<' . $voucher_options->email . '>';
				}
				wp_mail($recipientto, $recipientsub, $recipientmsg, $headers, $attachments);
			}

			$attachments[1] = wpgv_get_voucher_pdf_path($voucher_options->voucherpdf_link, '-receipt');

			$successpagemessage = get_option('wpgv_successpagemessage') ? get_option('wpgv_successpagemessage') : 'We have got your order! <br>E-Mail Sent Successfully to %s';

			$mail_sent = false;
			if ($can_send) {
				/* Buyer Mail */
				$buyersub = wpgv_mailvarstr($emailsubject, $setting_options, $voucher_options);
				$buyermsg = wpgv_mailvarstr($before_payment ? str_replace('{pdf_link}', '{receipt_link}', $emailbody) : $emailbody, $setting_options, $voucher_options);
				$buyerto = $voucher_options->from_name . '<' . $voucher_options->email . '>';
				$mail_sent = wp_mail($buyerto, $buyersub, $buyermsg, $headers, $before_payment ? array($attachments[1]) : $attachments);

				/* Admin Mail — sent once regardless of the buyer result, so the
				   shop still gets its copy when the buyer address bounces. */
				$toadmin = $setting_options->sender_name . ' <' . $setting_options->sender_email . '>';
				$subadmin = wpgv_mailvarstr($adminemailsubject, $setting_options, $voucher_options);
				$bodyadmin = wpgv_mailvarstr($adminemailbody, $setting_options, $voucher_options);
				$headersadmin = 'Content-type: text/html;charset=utf-8' . "\r\n";
				$headersadmin .= 'From: ' . $setting_options->sender_name . ' <' . $setting_options->sender_email . '>' . "\r\n";
				$headersadmin .= 'Reply-to: ' . $voucher_options->from_name . ' <' . $voucher_options->email . '>' . "\r\n";
				wp_mail($toadmin, $subadmin, $bodyadmin, $headersadmin, $attachments);

				// Close the claim even when wp_mail() failed: reloading must not
				// retry. The admin resends from the voucher list instead.
				update_check_send_mail($voucheritem, 'sent');
			}

			if ($is_per_invoice_request) {
				$return .= $setting_options->bank_info;
			}

			if ($can_send && !$mail_sent) {
				$return .= '<div class="error"><p>' . esc_html__('Your order has been recorded, but we could not send the confirmation email. Please contact us and we will resend it.', 'gift-voucher') . '</p></div>';
			} else {
				$return .= '<div class="success">' . sprintf(stripslashes($successpagemessage), $voucher_options->email) . '</div>';
			}
		}
	} else {
		return '<div class="error"><p>' . esc_html__('This URL is invalid. You can not access this page directly.', 'gift-voucher') . '</p></div>';
	}
	return $return;
}
add_shortcode('wpgv_giftvouchersuccesspage', 'wpgv_voucher_successful_shortcode');

// Function for Voucher Payment Cancel Shortcode
function wpgv_voucher_cancel_shortcode()
{
	global $wpdb;
	$return = '';
	$voucher_table 	= $wpdb->prefix . 'giftvouchers_list';
	if (isset($_GET['voucheritem'])) {
		$cancelpagemessage = get_option('wpgv_cancelpagemessage') ? get_option('wpgv_cancelpagemessage') : 'You cancelled your order. Please place your order again from <a href="' . esc_url(get_site_url() . "/gift-voucher") . '">here</a>.';
		$voucheritem = absint($_GET['voucheritem']);
		$request_order_key = isset($_GET['orderkey']) ? sanitize_text_field(wp_unslash($_GET['orderkey'])) : '';
		$voucher_options = $wpdb->get_row(
			$wpdb->prepare("SELECT * FROM $voucher_table WHERE id = %d", $voucheritem)
		);

		if (!$voucher_options || !wpgv_is_valid_voucher_order_key($voucheritem, $request_order_key)) {
			return '<div class="error"><p>' . esc_html__('This URL is invalid. You can not access this page directly.', 'gift-voucher') . '</p></div>';
		}

		if ($voucher_options->payment_status === 'Paid') {
			return '<div class="error"><p>' . esc_html__('Paid orders can not be cancelled from this page.', 'gift-voucher') . '</p></div>';
		}

		wpgv_mark_voucher_order_pending($voucheritem, 'Buyer returned through the payment Cancel page. Order kept as Pending.');
		$return .= stripslashes($cancelpagemessage);
	}
	return $return;
}
add_shortcode('wpgv_giftvouchercancelpage', 'wpgv_voucher_cancel_shortcode');

//Function for Stripe Success Page
function wpgv_stripe_success_page_shortcode()
{
	global $wpdb;
	$voucher_table 	= $wpdb->prefix . 'giftvouchers_list';
	$setting_table 	= $wpdb->prefix . 'giftvouchers_setting';
	$setting_options = $wpdb->get_row("SELECT * FROM $setting_table WHERE id = 1");

	//check whether stripe token is not empty
	if (!empty($_GET['sessionid'])) {
		$orderid = absint($_GET['voucheritem']);
		$request_order_key = isset($_GET['orderkey']) ? sanitize_text_field(wp_unslash($_GET['orderkey'])) : '';

		$voucher_options = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM $voucher_table WHERE id = %d",
				$orderid
			)
		);
		if (!$voucher_options || !wpgv_is_valid_voucher_order_key($orderid, $request_order_key)) {
			return '<div class="error"><p>' . esc_html__('This URL is invalid. You can not access this page directly.', 'gift-voucher') . '</p></div>';
		}
		$check_send_mail = $voucher_options->check_send_mail;
		$was_already_paid = ($voucher_options->payment_status === 'Paid');
		if ((strtotime($voucher_options->voucheradd_time) + 3600) < strtotime(current_time('mysql'))) {
			return '<div class="error"><p>' . esc_html__('This URL is invalid. You can not access this page directly.', 'gift-voucher') . '</p></div>';
		}

		//include Stripe PHP library
		// if(!class_exists('\Stripe\Checkout\Session')) {
		// 	require_once( WPGIFT__PLUGIN_DIR .'/library/stripe-php/init.php');
		// }

		//set api key
		$stripe = array(
			"publishable_key" => $setting_options->stripe_publishable_key,
			"secret_key"      => $setting_options->stripe_secret_key,
		);

		wpgv_stripe_set_api($stripe['secret_key']);

		$sessionid = sanitize_text_field(wp_unslash($_GET['sessionid']));
		try {
			$checkout_session = \Stripe\Checkout\Session::retrieve($sessionid);
			$sessionJson = $checkout_session->jsonSerialize();
			$session_metadata = wpgv_normalize_stripe_metadata($sessionJson['metadata'] ?? array());
			$has_binding_metadata = false;
			foreach (array('voucher_id', 'order_key', 'amount_minor', 'currency') as $metadata_key) {
				if (array_key_exists($metadata_key, $session_metadata)) {
					$has_binding_metadata = true;
					break;
				}
			}
			$stripe_order_metadata = array(
				'voucher_id'   => (string) $orderid,
				'order_key'    => $request_order_key,
				'amount_minor' => sanitize_text_field($session_metadata['amount_minor'] ?? ''),
				'currency'     => strtoupper(sanitize_text_field($session_metadata['currency'] ?? '')),
			);

			$legacy_amount_minor = wpgv_get_stripe_amount_minor_units($voucher_options->amount);
			$legacy_currency = strtoupper((string) $setting_options->currency_code);
			if ($has_binding_metadata && !wpgv_is_stripe_checkout_session_bound_to_voucher($checkout_session, $stripe_order_metadata)) {
				return '<div class="error"><p>' . esc_html__('Payment session validation failed. Please contact us if you have already been charged.', 'gift-voucher') . '</p></div>';
			} elseif (!$has_binding_metadata && ($legacy_amount_minor === null || !wpgv_is_legacy_stripe_checkout_session_bound_to_voucher($checkout_session, $legacy_amount_minor, $legacy_currency))) {
				return '<div class="error"><p>' . esc_html__('Payment session validation failed. Please contact us if you have already been charged.', 'gift-voucher') . '</p></div>';
			}

			if (empty($sessionJson['payment_intent'])) {
				return '<div class="error"><p>' . esc_html__('Payment session validation failed. Please contact us if you have already been charged.', 'gift-voucher') . '</p></div>';
			}

			$payment_intent = \Stripe\PaymentIntent::retrieve($sessionJson['payment_intent']);
			if ($has_binding_metadata && !wpgv_is_stripe_payment_intent_bound_to_voucher($payment_intent, $stripe_order_metadata)) {
				return '<div class="error"><p>' . esc_html__('Payment session validation failed. Please contact us if you have already been charged.', 'gift-voucher') . '</p></div>';
			} elseif (!$has_binding_metadata && !wpgv_is_legacy_stripe_payment_intent_bound_to_voucher($payment_intent, $legacy_amount_minor, $legacy_currency)) {
				return '<div class="error"><p>' . esc_html__('Payment session validation failed. Please contact us if you have already been charged.', 'gift-voucher') . '</p></div>';
			}

			$fulfillment = wpgv_fulfill_verified_stripe_voucher($checkout_session, $payment_intent, 'success-page-' . $sessionid, $has_binding_metadata ? 0 : $orderid, $legacy_currency);
			if (is_wp_error($fulfillment)) {
				return '<div class="error"><p>' . esc_html__('Payment verification failed. Please contact us if you have already been charged.', 'gift-voucher') . '</p></div>';
			}
			$successpagemessage = get_option('wpgv_successpagemessage') ? get_option('wpgv_successpagemessage') : 'We have got your order! <br>E-Mail Sent Successfully to %s';
			return '<div class="success">' . sprintf(stripslashes($successpagemessage), $voucher_options->email) . '</div>';

				//if order inserted successfully


				if (!$was_already_paid) {
					$wpdb->update(
						$voucher_table,
						array(
							'payment_status' 	=> 'Paid',
							'voucheradd_time'	=> current_time('mysql')
						),
						array('id' => $orderid, 'pay_method' => 'Stripe'),
						array(
							'%s',
							'%s'
						),
						array('%d', '%s')
					);
				}
				wpgv_update_voucher_meta($orderid, 'wpgv_stripe_session_key', $sessionid);
				wpgv_update_voucher_meta($orderid, 'wpgv_stripe_mode_for_transaction', $setting_options->stripe_publishable_key);


				$voucherrow = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT * FROM `{$wpdb->prefix}giftvouchers_list` WHERE `id` = %d",
						$orderid
					)
				);
				if (!$was_already_paid && $voucherrow) {
					WPGV_Gift_Voucher_Activity::record($orderid, 'firsttransact', $voucherrow->amount, 'Gift card payment received.');
				}

				$emailsubject = get_option('wpgv_emailsubject') ? get_option('wpgv_emailsubject') : 'Order Confirmation - Your Order with {company_name} (Gift Card Order No: {order_number} ) has been successfully placed!';
				$emailbody = get_option('wpgv_emailbody') ? get_option('wpgv_emailbody') : '<p>Dear <strong>{customer_name}</strong>,</p><p>Order successfully placed.</p><p>We are pleased to confirm your order no {order_number}</p><p>Thank you for shopping with <strong>{company_name}</strong>!</p><p>You can download the gift card from {pdf_link}.</p><p>- For any clarifications please feel free to email us at {sender_email}.</p><p><strong>Warm Regards, <br /></strong> <strong>{company_name}<br />{website_url}</strong></p>';
				$recipientemailsubject = get_option('wpgv_recipientemailsubject') ? get_option('wpgv_recipientemailsubject') : 'Gift Card - You have received a gift card from {company_name}';
				$recipientemailbody = get_option('wpgv_recipientemailbody') ? get_option('wpgv_recipientemailbody') : '<p>Dear <strong>{recipient_name}</strong>,</p><p>You have received a gift card from <strong>{customer_name}</strong>.</p><p>You can download the gift card from {pdf_link}.</p><p>- For any clarifications please feel free to email us at {sender_email}.</p><p><strong>Warm Regards, <br /></strong> <strong>{company_name}<br />{website_url}</strong></p>';
				$adminemailsubject = get_option('wpgv_adminemailsubject') ? get_option('wpgv_adminemailsubject') : 'New Gift Card Order Received from {customer_name}  (Order No: {order_number})!';
				$adminemailbody = get_option('wpgv_adminemailbody') ? get_option('wpgv_adminemailbody') : '<p>Hello, New Gift Card Order received.</p><p><strong>Order Id:</strong> {order_number}</p><p><strong>Name:</strong> {customer_name}<br /><strong>Email:</strong> {customer_email}<br /><strong>Address:</strong> {customer_address}<br /><strong>Postcode:</strong> {customer_postcode}</p>';

				$upload = wp_upload_dir();
				$upload_dir = $upload['basedir'];
				$attachments[0] = wpgv_get_voucher_pdf_path($voucher_options->voucherpdf_link);
				$headers = 'Content-type: text/html;charset=utf-8' . "\r\n";
				$headers .= 'From: ' . $setting_options->sender_name . ' <' . $setting_options->sender_email . '>' . "\r\n";
				$headers .= 'Reply-to: ' . $setting_options->sender_name . ' <' . $setting_options->sender_email . '>' . "\r\n";

				/* Recipient Mail */
				if ($voucher_options->shipping_type != 'shipping_as_post') {
					$recipientsub = wpgv_mailvarstr($recipientemailsubject, $setting_options, $voucher_options);
					$recipientmsg = wpgv_mailvarstr($recipientemailbody, $setting_options, $voucher_options);
					$recipientto = $voucher_options->to_name . '<' . $voucher_options->shipping_email . '>';
					if ($voucher_options->buying_for == 'yourself') {
						$recipientto = $voucher_options->from_name . '<' . $voucher_options->email . '>';
					}
					if ($check_send_mail === 'unsent') {
						wp_mail($recipientto, $recipientsub, $recipientmsg, $headers, $attachments);
					}
				}

				$attachments[1] = wpgv_get_voucher_pdf_path($voucher_options->voucherpdf_link, '-receipt');

				/* Buyer Mail */
				$buyersub = wpgv_mailvarstr($emailsubject, $setting_options, $voucher_options);
				$buyermsg = wpgv_mailvarstr($emailbody, $setting_options, $voucher_options);
				$buyerto = $voucher_options->from_name . '<' . $voucher_options->email . '>';
				$mail_sent = false;
				if ($check_send_mail === 'unsent') {
					$mail_sent = wp_mail($buyerto, $buyersub, $buyermsg, $headers, $attachments);
				}
				$successpagemessage = get_option('wpgv_successpagemessage') ? get_option('wpgv_successpagemessage') : 'We have got your order! <br>E-Mail Sent Successfully to %s';

				if ($mail_sent == true) {
					$statusMsg = '<div class="success">' . sprintf(stripslashes($successpagemessage), $voucher_options->email) . '</div>';

					$toadmin = $setting_options->sender_name . ' <' . $setting_options->sender_email . '>';
					$subadmin = wpgv_mailvarstr($adminemailsubject, $setting_options, $voucher_options);
					$bodyadmin = wpgv_mailvarstr($adminemailbody, $setting_options, $voucher_options);
					$headersadmin = 'Content-type: text/html;charset=utf-8' . "\r\n";
					$headersadmin .= 'From: ' . $setting_options->sender_name . ' <' . $setting_options->sender_email . '>' . "\r\n";
					$headersadmin .= 'Reply-to: ' . $voucher_options->from_name . ' <' . $voucher_options->email . '>' . "\r\n";
					if ($check_send_mail === 'unsent') {
						wp_mail($toadmin, $subadmin, $bodyadmin, $headersadmin, $attachments);
						update_check_send_mail($orderid, 'sent');
					}
				} else {
					if ($check_send_mail === 'unsent') {
						$statusMsg = '<div class="error"><p>' . esc_html_e('Some Error Occurred From Sending this Email! <br>(Reload and Retry Again!) or Contact Us', 'gift-voucher') . '</p></div>';
					} elseif ($check_send_mail === 'sent') {
						$statusMsg = '<div class="success">' . sprintf(stripslashes($successpagemessage), $voucher_options->email) . '</div>';
					}
				}
		} catch (\Exception $e) {
			$statusMsg = esc_html_e("Transaction has been failed!", 'gift-voucher');
		}
	} else {
		$statusMsg = "Form submission error.......";
	}

	return $statusMsg;
}
add_shortcode('wpgv_stripesuccesspage', 'wpgv_stripe_success_page_shortcode');


function update_check_send_mail($voucher_id, $new_status)
{
	global $wpdb;

	$voucher_table = $wpdb->prefix . 'giftvouchers_list';
	$wpdb->update(
		$voucher_table,
		array('check_send_mail' => $new_status),
		array('id' => absint($voucher_id)),
		array('%s'),
		array('%d')
	);
}

/**
 * Claim the right to send the confirmation emails for one voucher.
 *
 * The success page is a plain GET URL, so a buyer can reload it as often as
 * they like inside the one hour freshness window. Reading `check_send_mail`
 * is not enough on its own: unless the row is also updated, every reload
 * sends another copy of the emails, each carrying the voucher PDFs.
 *
 * The conditional UPDATE is the atomic gate — only the first request flips
 * `unsent` to `sending` and gets a true back. This mirrors
 * wpgv_send_stripe_voucher_emails_once() in /include/stripe-fulfillment.php.
 *
 * @param int $voucher_id giftvouchers_list.id
 * @return bool True when this request may send, false when someone else owns it.
 */
function wpgv_claim_voucher_mail_send($voucher_id)
{
	global $wpdb;

	$voucher_id = absint($voucher_id);
	if ($voucher_id <= 0) {
		return false;
	}

	$voucher_table = $wpdb->prefix . 'giftvouchers_list';
	$claimed = $wpdb->query($wpdb->prepare(
		"UPDATE `{$voucher_table}` SET `check_send_mail` = %s WHERE `id` = %d AND `check_send_mail` = %s",
		'sending',
		$voucher_id,
		'unsent'
	));

	return (int) $claimed === 1;
}


function wpgv_check_voucher_balance_shortcode()
{
	// A shortcode must return its markup. Echoing it printed the form above the page header on block themes.
	ob_start();
	$voucher_code = '';
	if (isset($_REQUEST['voucher_code'])) {
		$voucher_code = sanitize_text_field($_REQUEST['voucher_code']);
	} ?>
	<form action="" method="post">
		<input type="text" name="voucher_code" autocomplete="off" placeholder="<?php esc_html_e('Search by gift card code', 'gift-voucher'); ?>" value="<?php echo esc_attr($voucher_code) ?>" style="width: 400px;" required>
		<input type="submit" class="button button-primary" value="<?php esc_html_e('Check Balance', 'gift-voucher'); ?>">
	</form>
	<?php
	if ($voucher_code) {
		$gift_voucher = new WPGV_Gift_Voucher($voucher_code);
		if ($gift_voucher->get_id() && wpgv_current_user_can_view_voucher_details($gift_voucher->get_id())) {
	?>
			<style type="text/css">
				.wpgv-balance-activity-negative {
					color: #f00;
				}

				.wpgv-balance-activity-table {
					font-size: 14px;
				}

				.wpgv-balance-activity-table td,
				.wpgv-balance-activity-table th {
					padding: 10px;
				}
			</style>
			<h4>
				<strong><?php esc_html_e('Current Gift Card Balance:', 'gift-voucher'); ?> <?php echo esc_html(wpgv_price_format($gift_voucher->get_balance())); ?></strong>
			</h4>
			<table class="wpgv-balance-activity-table">
				<tr>
					<th><?php esc_html_e('Date', 'gift-voucher'); ?></th>
					<th><?php esc_html_e('Action', 'gift-voucher'); ?></th>
					<th><?php esc_html_e('Note', 'gift-voucher'); ?></th>
					<th><?php esc_html_e('Amount', 'gift-voucher'); ?></th>
					<th><?php esc_html_e('Balance', 'gift-voucher'); ?></th>
				</tr>
				<?php
				// Newest first: each row shows the balance right after that entry, then
				// steps back to the balance before it for the next (older) row.
				$running_balance = (float) $gift_voucher->get_balance();
				foreach ($gift_voucher->get_activity() as $activity) {
				?>
					<tr>
						<td>
							<?php echo esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($activity->activity_date))); ?>
						</td>
						<td>
							<?php echo esc_html(ucwords($activity->action)); ?>
						</td>
						<td>
							<?php echo esc_html($activity->note); ?>
						</td>
						<td class="wpgv-balance-activity <?php echo ($activity->amount < 0) ? esc_html('wpgv-balance-activity-negative') : ''; ?>">
							<?php
							if ($activity->amount != 0) {
								echo esc_html(wpgv_price_format($activity->amount));
							}
							?>

						</td>
						<td class="wpgv-balance-activity">
							<?php echo esc_html(wpgv_price_format($running_balance)); ?>
						</td>
					</tr>
				<?php
					$running_balance -= (float) $activity->amount;
				}
				?>
			</table>
<?php
		} else {
			echo esc_html__('This gift card code is invalid or you do not have permission to view it.', 'gift-voucher');
		}
	}
	return ob_get_clean();
}
add_shortcode('wpgv-check-voucher-balance', 'wpgv_check_voucher_balance_shortcode');
