<?php

if (!defined('ABSPATH')) exit;  // Exit if accessed directly

/**
 * How the Settings screen is arranged.
 *
 * voucher_settings.php prints one form, and its handler writes every column and option in one
 * pass, so a field that leaves the form is saved as empty. admin-settings.js therefore only
 * moves the printed rows around inside that form, following this map (field name => panel).
 * A field missing from the map still shows, in an "Other" panel.
 */
function wpgv_settings_layout()
{
	return array(
		'groups' => array(
			array('title' => __('Store', 'gift-voucher'), 'sections' => array('general', 'form', 'vouchers')),
			array('title' => __('Payments', 'gift-voucher'), 'sections' => array('payment', 'woocommerce')),
			array('title' => __('Messages', 'gift-voucher'), 'sections' => array('email', 'quotes')),
			array('title' => __('Advanced', 'gift-voucher'), 'sections' => array('custom')),
		),
		'sections' => array(
			'general' => array(
				'title'       => __('General', 'gift-voucher'),
				'description' => __('Your company, currency, amount limits and expiry.', 'gift-voucher'),
				'panels'      => array(
					array('title' => __('Company', 'gift-voucher'), 'fields' => array('company_name')),
					array('title' => __('Currency', 'gift-voucher'), 'fields' => array('currency_code', 'currency', 'currency_position', 'select_number_format')),
					array('title' => __('Amounts', 'gift-voucher'), 'fields' => array('voucher_min_value', 'voucher_max_value')),
					array('title' => __('Expiry', 'gift-voucher'), 'fields' => array('hide_expiry', 'voucher_expiry_type', 'voucher_expiry', 'expiry_date_format')),
				),
			),
			'form' => array(
				'title'       => __('Shop & form', 'gift-voucher'),
				'description' => __('What buyers see and fill in on the order forms, and the messages after the order.', 'gift-voucher'),
				'panels'      => array(
					array('title' => __('Order form', 'gift-voucher'), 'fields' => array('buying_for', 'preview_button', 'template_col', 'custom_loader')),
					array('title' => __('Delivery by post', 'gift-voucher'), 'fields' => array('post_shipping', 'shipping_method')),
					array('title' => __('Terms', 'gift-voucher'), 'fields' => array('wpgvtermstext', 'voucher_terms_note')),
					array('title' => __('Messages after the order', 'gift-voucher'), 'fields' => array('successpagemessage', 'cancelpagemessage')),
				),
			),
			'vouchers' => array(
				'title'       => __('Gift cards & PDF', 'gift-voucher'),
				'description' => __('How gift cards look and what the PDF shows.', 'gift-voucher'),
				'panels'      => array(
					array('title' => __('Styles and colors', 'gift-voucher'), 'fields' => array('is_style_choose_enable', 'voucher_style[]', 'voucher_bgcolor', 'voucher_brcolor', 'voucher_color')),
					array('title' => __('Gift Cards', 'gift-voucher'), 'fields' => array('hide_price_voucher', 'demo_image_voucher', 'hide_price_item', 'demo_image_item')),
					array('title' => __('PDF', 'gift-voucher'), 'fields' => array('pdf_footer_url', 'pdf_footer_email', 'leftside_notice', 'enable_pdf_saving')),
				),
			),
			'payment' => array(
				'title'       => __('Payment', 'gift-voucher'),
				'description' => __('The payment methods buyers can choose, and their keys.', 'gift-voucher'),
				'panels'      => array(
					array('title' => 'PayPal', 'master' => 'paypal', 'fields' => array('paypal', 'test_mode', 'paypal_client_id', 'paypal_secret_key')),
					array('title' => 'Stripe', 'master' => 'stripe', 'fields' => array('stripe', 'stripe_alternative_text', 'stripe_publishable_key', 'stripe_secret_key', 'stripe_webhook_url', 'stripe_webhook_key', 'stripe_webhook_fulfillment_enabled', 'stripe_checkoutpage')),
					array('title' => 'Sofort', 'master' => 'sofort', 'fields' => array('sofort', 'sofort_configure_key', 'reason_for_payment')),
					array('title' => __('Bank Transfer', 'gift-voucher'), 'master' => 'per_invoice', 'fields' => array('per_invoice', 'invoice_mail_enable', 'bank_info')),
				),
			),
			'woocommerce' => array(
				'title'       => 'WooCommerce',
				'description' => __('Gift cards used at the WooCommerce cart and checkout.', 'gift-voucher'),
				'panels'      => array(
					array('title' => '', 'master' => 'is_woocommerce_enable', 'fields' => array('is_woocommerce_enable', 'wpgv_enable_woocommerce_redeem_form')),
				),
			),
			'email' => array(
				'title'       => __('Email', 'gift-voucher'),
				'description' => __('The sender, and the emails to the buyer, the recipient and you.', 'gift-voucher'),
				'panels'      => array(
					array('title' => __('Sender', 'gift-voucher'), 'fields' => array('sender_name', 'sender_email')),
					array('title' => __('Buyer email', 'gift-voucher'), 'fields' => array('customer_receipt', 'email_subject', 'email_body', 'email_body_per_invoice')),
					array('title' => __('Recipient email', 'gift-voucher'), 'fields' => array('recipient_email_subject', 'recipient_email_body')),
					array('title' => __('Admin email', 'gift-voucher'), 'fields' => array('admin_email_subject', 'admin_email_body')),
				),
			),
			'quotes' => array(
				'title'       => __('Quotes', 'gift-voucher'),
				'description' => __('Suggestions buyers can pick for the personal message.', 'gift-voucher'),
				'panels'      => array(
					array('title' => '', 'fields' => array('wpgv_quotes_item[]')),
				),
			),
			'custom' => array(
				'title'       => __('Custom CSS', 'gift-voucher'),
				'description' => __('Your own CSS for the order forms.', 'gift-voucher'),
				'panels'      => array(
					array('title' => '', 'fields' => array('wpgv_custom_css')),
				),
			),
		),
		// Two-choice selects drawn as switches: field => [value when on, value when off].
		'switches' => array(
			'is_woocommerce_enable'               => array('1', '0'),
			'wpgv_enable_woocommerce_redeem_form' => array('1', '0'),
			'is_style_choose_enable'              => array('1', '0'),
			'hide_expiry'                         => array('yes', 'no'), // Named "hide", but "yes" prints the expiry.
			'hide_price_voucher'                  => array('1', '0'),
			'hide_price_item'                     => array('1', '0'),
			'post_shipping'                       => array('1', '0'),
			'preview_button'                      => array('1', '0'),
			'enable_pdf_saving'                   => array('1', '0'),
			'paypal'                              => array('1', '0'),
			'test_mode'                           => array('1', '0'),
			'stripe'                              => array('1', '0'),
			'sofort'                              => array('1', '0'),
			'per_invoice'                         => array('1', '0'),
			'invoice_mail_enable'                 => array('1', '0'),
			'customer_receipt'                    => array('1', '0'),
		),
		// Rows shown only while a switch is on. Hidden rows are still posted.
		'dependents' => array(
			'hide_expiry'   => array('voucher_expiry_type', 'voucher_expiry', 'expiry_date_format'),
			'post_shipping' => array('shipping_method'),
		),
		'i18n' => array(
			'on'       => __('On', 'gift-voucher'),
			'off'      => __('Off', 'gift-voucher'),
			'other'    => __('Other', 'gift-voucher'),
			'navLabel' => __('Settings sections', 'gift-voucher'),
			'save'     => __('Save Settings', 'gift-voucher'),
			'saving'   => __('Saving…', 'gift-voucher'),
			'unsaved'  => __('You have unsaved changes.', 'gift-voucher'),
			'clean'    => __('No unsaved changes', 'gift-voucher'),
			/* translators: %s: contrast ratio, e.g. 7.1 */
			'readable' => __('Easy to read on the background color (contrast %s:1).', 'gift-voucher'),
			/* translators: %s: contrast ratio, e.g. 2.6 */
			'unreadable' => __('Hard to read on the background color (contrast %s:1, aim for 4.5:1 or more).', 'gift-voucher'),
		),
	);
}
