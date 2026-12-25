<?php

if (!defined('ABSPATH')) exit;  // Exit if accessed directly

if (!function_exists('wpgv_order_type_label')) {
	/**
	 * What an order's order_type is called on screen.
	 *
	 * The column stores the flow the order came through, not a word anyone would
	 * recognise. 'templates' is not stored anywhere: it is the display type of a
	 * 'vouchers' order that came through [wpgv_giftvoucher] (see
	 * wpgv_order_display_type()).
	 *
	 * @param string $order_type Value of giftvouchers_list.order_type, or 'templates'.
	 * @return string
	 */
	function wpgv_order_type_label($order_type)
	{
		switch ((string) $order_type) {
			case 'vouchers':
			case 'templates':
			case 'items':
				return __('Gift Card', 'gift-voucher');
			case 'gift_voucher_product':
				return __('WooCommerce', 'gift-voucher');
		}

		// An order type we do not know is still an order; name it rather than
		// leaving the cell blank.
		return ucwords(str_replace('_', ' ', (string) $order_type));
	}
}

if (!function_exists('wpgv_order_display_type')) {
	/**
	 * Which of the admin's types an order belongs to.
	 *
	 * Gift Card orders ([wpgv_giftcard]) and Voucher Template orders
	 * ([wpgv_giftvoucher]) both store order_type 'vouchers', so the column alone
	 * labelled every template order a Gift Card. The PDF context saved with each
	 * order tells them apart: 'modern' is a gift card, 'standard_list' a template.
	 * An order older than that context falls back to what its template_id points
	 * at: a gift card is a voucher_template post, a template is a legacy row.
	 * Same rule as wpgv_order_is_template_sql(), which filters the list.
	 *
	 * @param array $row Order row from giftvouchers_list.
	 * @return string 'vouchers', 'templates', 'items' or the stored order_type.
	 */
	function wpgv_order_display_type($row)
	{
		$type = isset($row['order_type']) ? (string) $row['order_type'] : '';
		if ($type !== 'vouchers') {
			return $type;
		}

		$kind = (string) get_post_meta((int) $row['id'], 'wpgv_pdf_template_kind', true);
		if ($kind === 'modern') {
			return 'vouchers';
		}
		if ($kind === 'standard_list' || $kind === 'standard_grid') {
			return 'templates';
		}

		$template_id = isset($row['template_id']) ? (int) $row['template_id'] : 0;

		return ($template_id > 0 && get_post_type($template_id) === 'voucher_template') ? 'vouchers' : 'templates';
	}

	/**
	 * SQL condition true for a Voucher Template order; see wpgv_order_display_type().
	 *
	 * @return string Fragment to AND onto a query of giftvouchers_list.
	 */
	function wpgv_order_is_template_sql()
	{
		global $wpdb;
		$list = "`{$wpdb->prefix}giftvouchers_list`";

		return "(EXISTS (SELECT 1 FROM {$wpdb->postmeta} k WHERE k.post_id = {$list}.`id`"
			. " AND k.meta_key = 'wpgv_pdf_template_kind' AND k.meta_value IN ('standard_list', 'standard_grid'))"
			. " OR (NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} k WHERE k.post_id = {$list}.`id` AND k.meta_key = 'wpgv_pdf_template_kind')"
			. " AND NOT EXISTS (SELECT 1 FROM {$wpdb->posts} p WHERE p.ID = {$list}.`template_id` AND p.post_type = 'voucher_template')))";
	}
}

if (!class_exists('WPGV_Voucher_List')) :

	/**
	 * WPGV_Voucher_List Class
	 */
	class WPGV_Voucher_List extends WP_List_Table
	{

		/** Class constructor */
		public function __construct()
		{
			parent::__construct(array(
				'singular' => __('Gift Card Order', 'gift-voucher'), //singular name of the listed records
				'plural'   => __('Gift Card Orders', 'gift-voucher'), //plural name of the listed records
				'ajax'     => true //does this table support ajax?
			));
		}

		protected static function is_items_view()
		{
			return isset($_GET['items']) && sanitize_text_field(wp_unslash($_GET['items'])) === '1';
		}

		protected static function is_woocommerce_view()
		{
			return isset($_GET['woocommerce']) && sanitize_text_field(wp_unslash($_GET['woocommerce'])) === '1';
		}

		/**
		 * The order types the current view shows.
		 *
		 * Gift card and gift item orders used to live behind separate tabs that
		 * differed by nothing but this value, so finding an order meant knowing
		 * which tab it was filed under. They share one tab now and this returns
		 * both unless an old link names one type.
		 *
		 * WooCommerce keeps its own tab: those rows carry a WooCommerce order id
		 * and read differently.
		 *
		 * @return array One or more values for giftvouchers_list.order_type.
		 */
		protected static function get_current_order_type_filter()
		{
			if (self::is_woocommerce_view()) {
				return array('gift_voucher_product');
			}

			$chosen = self::get_chosen_order_type();

			if ($chosen !== '') {
				// Gift cards and templates share the stored value 'vouchers';
				// order_type_where() splits them.
				return array($chosen === 'templates' ? 'vouchers' : $chosen);
			}

			// ?items=1 was the old Purchased Items tab. Bookmarks and links inside
			// the plugin still carry it, so it keeps working as a filter.
			if (self::is_items_view()) {
				return array('items');
			}

			return array('vouchers', 'items');
		}

		/** The type an old link asks for, or ''. */
		protected static function get_chosen_order_type()
		{
			if (!isset($_GET['wpgv_type'])) {
				return '';
			}

			$value = sanitize_text_field(wp_unslash($_GET['wpgv_type']));

			return in_array($value, array('vouchers', 'templates', 'items'), true) ? $value : '';
		}

		/** SQL fragment limiting a query to the current view's order types. */
		protected static function order_type_where()
		{
			global $wpdb;

			$types = self::get_current_order_type_filter();
			$slots = implode(', ', array_fill(0, count($types), '%s'));

			$where = $wpdb->prepare(" WHERE `order_type` IN ({$slots}) ", $types);

			if (!self::is_woocommerce_view()) {
				$chosen = self::get_chosen_order_type();
				if ($chosen === 'vouchers') {
					$where .= ' AND NOT ' . wpgv_order_is_template_sql() . ' ';
				} elseif ($chosen === 'templates') {
					$where .= ' AND ' . wpgv_order_is_template_sql() . ' ';
				}
			}

			return $where;
		}

		protected static function get_current_view_args()
		{
			if (self::is_items_view()) {
				return array('items' => '1');
			}

			if (self::is_woocommerce_view()) {
				return array('woocommerce' => '1');
			}

			$chosen = self::get_chosen_order_type();

			// Carried through paging and search links, otherwise the second page
			// of a filtered list quietly shows everything again.
			if ($chosen !== '') {
				return array('wpgv_type' => $chosen);
			}

			return array();
		}

		protected static function get_admin_page_url($page, $args = array())
		{
			$query_args = array_merge(
				array('page' => $page),
				self::get_current_view_args(),
				$args
			);

			return add_query_arg($query_args, admin_url('admin.php'));
		}

		/**
		 * Retrieve vouchers data from the database
		 *
		 * @param int $per_page
		 * @param int $page_number
		 *
		 * @return mixed
		 */
		public static function get_vouchers($per_page = 20, $page_number = 1)
		{
			global $wpdb;
			$page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : 'vouchers-lists';
			$search = isset($_GET['search']) ? '%' . $wpdb->esc_like(sanitize_text_field(wp_unslash($_GET['search']))) . '%' : '';
			$voucher_code = isset($_GET['voucher_code']) ? sanitize_text_field(wp_unslash($_GET['voucher_code'])) : '';
			$search_email = '';
			if ($voucher_code && filter_var($voucher_code, FILTER_VALIDATE_EMAIL)) {
				$search_email = $voucher_code;
				$voucher_code = '1';
			}

			$where_clause = self::order_type_where();

			if ($page == 'vouchers-lists') {
				if ($search && $voucher_code) {
					$where_clause .= $wpdb->prepare(" AND (`couponcode` LIKE %s OR `email` LIKE %s OR `shipping_email` LIKE %s) ", $voucher_code, $search_email, $search_email);
				}
			} elseif ($page == 'redeem-voucher') {
				$where_clause .= $wpdb->prepare(" AND (`couponcode` = %s OR `email` LIKE %s OR `shipping_email` LIKE %s) ", $voucher_code, $search_email, $search_email);
			}

			// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where_clause is built only from $wpdb->prepare() and the fixed SQL of order_type_where().
			$result = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}giftvouchers_list {$where_clause} ORDER BY `id` DESC LIMIT %d OFFSET %d",
					$per_page,
					($page_number - 1) * $per_page
				),
				'ARRAY_A'
			);
			// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter

			return $result;
		}






		/**
		 * Set as used a voucher record.
		 *
		 * @param int $id voucher id
		 */

		public static function used_voucher($id)
		{
			global $wpdb;

			$wpdb->update(
				"{$wpdb->prefix}giftvouchers_list",
				array('status' => 'used'),
				array('id' => $id)
			);

			// Take only what is left on the voucher: debiting the face value pushed
			// a partly spent voucher below zero, and a second press debited it again.
			$balance = (float) $wpdb->get_var($wpdb->prepare("SELECT IFNULL(SUM(amount), 0) FROM `{$wpdb->prefix}giftvouchers_activity` WHERE `voucher_id` = %d", $id));
			if ($balance > 0) {
				WPGV_Gift_Voucher_Activity::record($id, 'transaction', -$balance, 'Gift card used completely.');
			}
		}

		/**
		 * Set as paid a voucher record.
		 *
		 * @param int $id voucher id
		 */

		public static function paid_voucher($id)
		{
			global $wpdb;
			// Only the change from unpaid to Paid credits the voucher, so pressing
			// Mark as Paid again (row action or bulk) does not add its value twice.
			$updated = $wpdb->query($wpdb->prepare(
				"UPDATE `{$wpdb->prefix}giftvouchers_list` SET `payment_status` = %s WHERE `id` = %d AND (`payment_status` IS NULL OR `payment_status` <> %s)",
				'Paid',
				$id,
				'Paid'
			));
			if ($updated) {
				$amount = $wpdb->get_var($wpdb->prepare("SELECT amount FROM `{$wpdb->prefix}giftvouchers_list` WHERE `id` = %d", $id));
				WPGV_Gift_Voucher_Activity::record($id, 'transaction', $amount, 'Gift card payment received.');
			}
		}

		public static function send_mail($id)
		{
			global $wpdb;
			// The settings row lives in giftvouchers_setting; the old query named a table that
			// does not exist, so the mails went out without the shop's sender name and address.
			$setting_options = $wpdb->get_row($wpdb->prepare("SELECT * FROM `{$wpdb->prefix}giftvouchers_setting` WHERE id = %d", 1));

			$result = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}giftvouchers_list WHERE id = %d", $id));
			if (!$result || !$setting_options) {
				return false;
			}

			$upload = wp_upload_dir();
			$upload_dir = $upload['basedir'];
			$attachments[0] = wpgv_get_voucher_pdf_path($result->voucherpdf_link);
			$headers = 'Content-type: text/html;charset=utf-8' . "\r\n";
			$headers .= 'From: ' . $setting_options->sender_name . ' <' . $setting_options->sender_email . '>' . "\r\n";
			$headers .= 'Reply-to: ' . $setting_options->sender_name . ' <' . $setting_options->sender_email . '>' . "\r\n";

			$emailsubject = get_option('wpgv_emailsubject') ? get_option('wpgv_emailsubject') : 'Order Confirmation - Your Order with {company_name} (Gift Card Order No: {order_number} ) has been successfully placed!';
			if (isset($_GET['per_invoice']) && absint($_GET['per_invoice']) == 1) {
				$emailbody = get_option('wpgv_emailbodyperinvoice') ? get_option('wpgv_emailbodyperinvoice') : '<p>Dear <strong>{customer_name}</strong>,</p><p>Order successfully placed.</p><p>We are pleased to confirm your order no {order_number}</p><p>Thank you for shopping with <strong>{company_name}</strong>!</p><p>You can download the gift card from {pdf_link}.</p><p>You will pay us directly into bank. Our bank details are below:</p><p><strong>Account Number: </strong>XXXXXXXXXXXX<br /><strong>Bank Code: </strong>XXXXXXXX</p><p>- For any clarifications please feel free to email us at {sender_email}.</p><p><strong>Warm Regards, <br /></strong> <strong>{company_name}<br />{website_url}</strong></p>';
			} else {
				$emailbody = get_option('wpgv_emailbody') ? get_option('wpgv_emailbody') : '<p>Dear <strong>{customer_name}</strong>,</p><p>Order successfully placed.</p><p>We are pleased to confirm your order no {order_number}</p><p>Thank you for shopping with <strong>{company_name}</strong>!</p><p>You can download the gift card from {pdf_link}.</p><p>- For any clarifications please feel free to email us at {sender_email}.</p><p><strong>Warm Regards, <br /></strong> <strong>{company_name}<br />{website_url}</strong></p>';
			}

			$recipientemailsubject = get_option('wpgv_recipientemailsubject') ? get_option('wpgv_recipientemailsubject') : 'Gift Card - You have received a gift card from {company_name}';
			$recipientemailbody = get_option('wpgv_recipientemailbody') ? get_option('wpgv_recipientemailbody') : '<p>Dear <strong>{recipient_name}</strong>,</p><p>You have received a gift card from <strong>{customer_name}</strong>.</p><p>You can download the gift card from {pdf_link}.</p><p>- For any clarifications please feel free to email us at {sender_email}.</p><p><strong>Warm Regards, <br /></strong> <strong>{company_name}<br />{website_url}</strong></p>';

			// The recipient gets the voucher, like on the payment success page. Nothing goes out
			// when the buyer bought it for themselves (the buyer mail below has it) or it ships by post.
			if ($result->buying_for !== 'yourself' && $result->shipping_email != '' && $result->shipping_type != 'shipping_as_post') {
				$emailto = $result->to_name . '<' . $result->shipping_email . '>';
				$recipientemailsubject = wpgv_mailvarstr($recipientemailsubject, $setting_options, $result);
				$recipientemailbody = wpgv_mailvarstr($recipientemailbody, $setting_options, $result);
				wp_mail($emailto, $recipientemailsubject, $recipientemailbody, $headers, $attachments);
			}

			$receipt = wpgv_get_voucher_pdf_path($result->voucherpdf_link, '-receipt');
			if ($receipt !== '' && file_exists($receipt)) {
				$attachments[1] = $receipt;
			}

			/* Buyer Mail */
			$buyersub = wpgv_mailvarstr($emailsubject, $setting_options, $result);
			$buyermsg = wpgv_mailvarstr($emailbody, $setting_options, $result);
			$buyerto = $result->from_name . '<' . $result->email . '>';
			return wp_mail($buyerto, $buyersub, $buyermsg, $headers, $attachments);
		}

		/**
		 * Delete a voucher record.
		 *
		 * @param int $id voucher id
		 */
		public static function delete_voucher($id)
		{
			global $wpdb;

			$wpdb->delete(
				"{$wpdb->prefix}giftvouchers_list",
				array('id' => $id),
				array('%d')
			);
		}

		/**
		 * Returns the count of records in the database.
		 *
		 * @return null|string
		 */
		public static function record_count()
		{
			global $wpdb;

			$page         = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
			$search       = isset($_GET['search']) ? sanitize_text_field(wp_unslash($_GET['search'])) : '';
			$voucher_code = isset($_GET['voucher_code']) ? sanitize_text_field(wp_unslash($_GET['voucher_code'])) : '';
			$search_email = '';
			$search_code_like = '';
			$search_email_like = '';

			if ($voucher_code !== '') {
				$search_code_like = '%' . $wpdb->esc_like($voucher_code) . '%';

				if (filter_var($voucher_code, FILTER_VALIDATE_EMAIL)) {
					$search_email = $voucher_code;
					$search_email_like = '%' . $wpdb->esc_like($voucher_code) . '%';
				}
			}

			$where_clause = self::order_type_where();

			if ($page === 'vouchers-lists' && $search && $voucher_code !== '') {
				$where_clause .= $wpdb->prepare(
					" AND (`couponcode` LIKE %s OR `email` LIKE %s OR `shipping_email` LIKE %s) ",
					$search_code_like,
					$search_email_like,
					$search_email_like
				);
			} elseif ($page === 'redeem-voucher' && $voucher_code !== '') {
				$where_clause .= $wpdb->prepare(
					" AND (`couponcode` = %s OR `email` LIKE %s OR `shipping_email` LIKE %s) ",
					$voucher_code,
					$search_email,
					$search_email
				);
			}

			// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where_clause is built only from $wpdb->prepare() and the fixed SQL of order_type_where().
			$result = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}giftvouchers_list {$where_clause}");
			// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter

			return $result;
		}



		/** Text displayed when no voucher data is available */
		public function no_items()
		{
			if (self::is_items_view()) {
				esc_html_e('No purchased gift cards yet.', 'gift-voucher');
				return;
			}

			if (self::is_woocommerce_view()) {
				esc_html_e('No WooCommerce gift card orders yet.', 'gift-voucher');
				return;
			}

			esc_html_e('No purchased gift card codes yet.', 'gift-voucher');
		}

		/**
		 * The columns, as in Gift Cards Pro: every cell is drawn by its own column_ method.
		 *
		 * @return array
		 */
		function get_columns()
		{
			return array(
				'cb'         => '<input type="checkbox" />',
				'id'         => esc_html__('Order', 'gift-voucher'),
				'couponcode' => esc_html__('Gift card', 'gift-voucher'),
				'people'     => esc_html__('Buyer & recipient', 'gift-voucher'),
				'payment'    => esc_html__('Payment', 'gift-voucher'),
				'action'     => esc_html__('Actions', 'gift-voucher'),
			);
		}

		/** The search in the address, to keep it in the links of the list. */
		private static function get_search_args()
		{
			$args = array();
			foreach (array('search', 'voucher_code') as $key) {
				$value = isset($_GET[$key]) ? sanitize_text_field(wp_unslash($_GET[$key])) : '';
				if ($value !== '') {
					$args[$key] = rawurlencode($value);
				}
			}

			return $args;
		}

		/**
		 * A way back to all orders for a link to one kind of order.
		 *
		 * Every order is a gift card, so the list has no type filter. Links of older versions
		 * (?wpgv_type= and ?items=1) still narrow it, and this says so.
		 */
		protected function extra_tablenav($which)
		{
			if ($which !== 'top' || self::is_woocommerce_view() || (self::get_chosen_order_type() === '' && !self::is_items_view())) {
				return;
			}

			printf(
				'<div class="alignleft actions wpgv-payment-filters"><a class="wpgv-filter-chip" href="%s">%s</a></div>',
				esc_url(add_query_arg(array('page' => 'vouchers-lists') + self::get_search_args(), admin_url('admin.php'))),
				esc_html__('Show all orders', 'gift-voucher')
			);
		}

		/** "Showing 1-20 of 57" and numbered pages. */
		protected function pagination($which)
		{
			$total = (int) $this->get_pagination_arg('total_items');
			$per_page = max(1, (int) $this->get_pagination_arg('per_page'));
			$pages = (int) $this->get_pagination_arg('total_pages');
			if ($pages <= 1) {
				return;
			}

			$current = $this->get_pagenum();
			$links = paginate_links(array(
				'base'      => add_query_arg('paged', '%#%', self::get_admin_page_url('vouchers-lists', self::get_search_args())),
				'format'    => '',
				'current'   => $current,
				'total'     => $pages,
				'prev_text' => __('&laquo; Previous', 'gift-voucher'),
				'next_text' => __('Next &raquo;', 'gift-voucher'),
			));
			$summary = sprintf(
				/* translators: 1: first order on the page, 2: last order on the page, 3: all orders */
				__('Showing %1$d–%2$d of %3$d', 'gift-voucher'),
				($current - 1) * $per_page + 1,
				min($current * $per_page, $total),
				$total
			);

			echo '<div class="tablenav-pages wpgv-voucher-pagination">'
				. '<span class="wpgv-voucher-pagination__summary">' . esc_html($summary) . '</span>'
				. '<span class="wpgv-voucher-pagination__links">' . wp_kses_post($links) . '</span>'
				. '</div>';
		}


		/**
		 * Render the bulk used checkbox
		 *
		 * @param array $item
		 *
		 * @return string
		 */
		function column_cb($item)
		{
			return sprintf(
				'<input type="checkbox" name="voucher_code[]" value="%1$s" aria-label="%2$s" />',
				esc_attr(absint($item['id'])),
				/* translators: %d: order number */
				esc_attr(sprintf(__('Select order %d', 'gift-voucher'), absint($item['id'])))
			);
		}

		/** Link that changes an order; process_bulk_action() checks the nonce it carries. */
		public static function get_action_url($action, $id, $back_to_details = false)
		{
			return self::get_admin_page_url('vouchers-lists', array(
				'action'    => $action,
				'voucher'   => absint($id),
				'_wpdelete' => wp_create_nonce($action . '_voucher'),
			) + ($back_to_details ? array('wpgv_back' => 'details') : array()));
		}

		/** A small button that copies $text (admin-orders.js). */
		public static function get_copy_button_html($text, $label)
		{
			return '<button type="button" class="wpgv-vd__copy wpgv-vd__copy--small" data-wpgv-copy="' . esc_attr($text) . '" title="' . esc_attr($label) . '" aria-label="' . esc_attr($label) . '"><span class="dashicons dashicons-admin-page" aria-hidden="true"></span></button>';
		}

		/**
		 * Order: number, date, status, and the buttons to open or delete it.
		 *
		 * @param array $item an array of DB data
		 *
		 * @return string
		 */
		function column_id($item)
		{
			$id = absint($item['id']);
			$paid = $item['payment_status'] === 'Paid';
			$time = strtotime((string) $item['voucheradd_time']);

			$html = '<strong class="wpgv-order-id">' . esc_html($id) . '</strong>';
			if ($time) {
				$html .= '<span class="wpgv-order-date"><abbr title="' . esc_attr(gmdate('Y/m/d H:i:s a', $time)) . '">'
					. esc_html(gmdate(get_option('wpgv_expiry_date_format') ?: 'd.m.Y', $time)) . '</abbr></span>';
			}

			$html .= '<div class="wpgv-order-status-pills">'
				. '<span class="wpgv-status-badge wpgv-status-badge-' . ($paid ? 'paid' : 'not-paid') . '">' . esc_html(wpgv_payment_status_label($item['payment_status'])) . '</span>';
			if ($paid || $item['status'] !== 'unused') {
				$html .= $item['status'] === 'unused'
					? '<span class="wpgv-status-badge wpgv-status-badge-unused">' . esc_html__('Unused', 'gift-voucher') . '</span>'
					: '<span class="wpgv-status-badge wpgv-status-badge-used">' . esc_html__('Used', 'gift-voucher') . '</span>';
			}
			$html .= '</div>';

			// Shown only on a phone, where WordPress hides the other columns until the row is opened.
			$html .= '<div class="wpgv-order-summary"><strong>' . esc_html($item['couponcode']) . '</strong><br>'
				. esc_html($item['from_name']) . ($item['buying_for'] !== 'yourself' && $item['to_name'] !== '' ? ' &rarr; ' . esc_html($item['to_name']) : '')
				. ' &middot; ' . esc_html(wpgv_price_format($item['amount'])) . '</div>';

			$view = self::get_admin_page_url('view-voucher-details', array('action' => 'view_voucher', 'voucher_id' => $id));
			$question = sprintf(
				/* translators: 1: order number, 2: voucher code */
				__('Delete order #%1$s (gift card %2$s)? This cannot be undone.', 'gift-voucher'),
				$id,
				$item['couponcode']
			);

			return $html . '<div class="wpgv-order-actions">'
				. '<a href="' . esc_url($view) . '" class="wpgv-order-action" title="' . esc_attr__('View Details', 'gift-voucher') . '" aria-label="' . esc_attr__('View Details', 'gift-voucher') . '"><span class="dashicons dashicons-visibility" aria-hidden="true"></span></a>'
				. '<a href="' . esc_url(self::get_action_url('delete', $id)) . '" class="wpgv-order-action wpgv-order-action--delete" title="' . esc_attr__('Delete Gift Card', 'gift-voucher') . '" aria-label="' . esc_attr__('Delete Gift Card', 'gift-voucher') . '" data-wpgv-confirm="' . esc_attr($question) . '"><span class="dashicons dashicons-trash" aria-hidden="true"></span></a>'
				. '</div>';
		}

		/** Expiry in one line, marked when it is near (30 days or less) or past. */
		public static function get_expiry_html($item)
		{
			$value = trim((string) $item['expiry']);
			if ($value === '') {
				return '';
			}

			$format = get_option('wpgv_expiry_date_format') ?: 'd.m.Y';
			$date = DateTimeImmutable::createFromFormat('!' . $format, $value, wp_timezone());
			$state = '';
			if (!$date || $date->format($format) !== $value) {
				// "No Expiry", or a date in a format used earlier: shown as it is stored.
				/* translators: %s: expiry date */
				$text = preg_match('/\d/', $value) ? sprintf(__('Expires %s', 'gift-voucher'), $value) : $value;
			} else {
				$days = (int) (new DateTimeImmutable('today', wp_timezone()))->diff($date)->format('%r%a');
				if ($days < 0) {
					$state = 'past';
					/* translators: %s: expiry date */
					$text = sprintf(__('Expired %s', 'gift-voucher'), $value);
				} elseif ($days === 0) {
					$state = 'soon';
					$text = __('Expires today', 'gift-voucher');
				} elseif ($days <= 30) {
					$state = 'soon';
					/* translators: 1: expiry date, 2: number of days */
					$text = sprintf(_n('Expires %1$s · in %2$d day', 'Expires %1$s · in %2$d days', $days, 'gift-voucher'), $value, $days);
				} else {
					/* translators: %s: expiry date */
					$text = sprintf(__('Expires %s', 'gift-voucher'), $value);
				}
			}

			// A used or unpaid voucher no longer counts down, so its date is not colored.
			$live = $item['payment_status'] === 'Paid' && $item['status'] === 'unused';

			return '<div class="wpgv-ol-expiry' . ($live && $state !== '' ? ' is-' . $state : '') . '"><span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span>' . esc_html($text) . '</div>';
		}

		/**
		 * Gift card: code, balance and expiry.
		 *
		 * @param array $item an array of DB data
		 *
		 * @return string
		 */
		function column_couponcode($item)
		{
			$html = '<div class="wpgv-ol-code"><strong>' . esc_html($item['couponcode']) . '</strong>'
				. self::get_copy_button_html($item['couponcode'], __('Copy the gift card code', 'gift-voucher')) . '</div>';

			if ($item['payment_status'] === 'Paid') {
				$gift_voucher = new WPGV_Gift_Voucher($item['couponcode']);
				// SUM() comes back as a DECIMAL string such as "150.000000"; print it as a number.
				$balance = (float) $gift_voucher->get_balance();
				$amount = (float) $item['amount'];
				$share = $amount > 0 ? max(0, min(100, (int) round($balance / $amount * 100))) : 0;
				$html .= '<div class="wpgv-ol-balance">'
					. sprintf(
						/* translators: 1: remaining balance, 2: voucher value */
						esc_html__('%1$s left of %2$s', 'gift-voucher'),
						'<strong class="wpgv-order-balance">' . esc_html(wpgv_price_format($balance)) . '</strong>',
						esc_html(wpgv_price_format($item['amount']))
					)
					. '<span class="wpgv-ol-meter" aria-hidden="true"><span style="width:' . $share . '%"></span></span></div>';
			} else {
				$html .= '<div class="wpgv-ol-balance is-unpaid">'
					/* translators: %s: voucher value */
					. esc_html(sprintf(__('%s · not paid yet', 'gift-voucher'), wpgv_price_format($item['amount']))) . '</div>';
			}

			return $html . self::get_expiry_html($item);
		}

		/** Name and email of one person. */
		private static function get_person_html($label, $name, $email, $is_recipient = false)
		{
			return '<div class="wpgv-ol-person' . ($is_recipient ? ' wpgv-ol-person--to' : '') . '">'
				. ($is_recipient ? '<span class="wpgv-ol-person__arrow" aria-hidden="true">&rarr;</span>' : '')
				. '<span class="screen-reader-text">' . esc_html($label) . ': </span>'
				. ($name !== '' ? '<span class="wpgv-ol-person__name">' . esc_html($name) . '</span>' : '')
				. ($email !== '' ? '<span class="wpgv-ol-person__email" title="' . esc_attr($email) . '">' . esc_html($email) . '</span>' : '')
				. '</div>';
		}

		/** One line under the people: an icon and the text, in full on hover. */
		private static function get_meta_line_html($icon, $text)
		{
			return '<li title="' . esc_attr($text) . '"><span class="dashicons ' . esc_attr($icon) . '" aria-hidden="true"></span><span class="wpgv-ol-meta__text">' . esc_html($text) . '</span></li>';
		}

		/**
		 * Buyer & recipient: who bought it, who gets it and how, and the message.
		 *
		 * @param array $item an array of DB data
		 *
		 * @return string
		 */
		function column_people($item)
		{
			$by_post = $item['shipping_type'] !== 'shipping_as_email';
			$is_gift = $item['buying_for'] !== 'yourself';
			$buyer_email = trim((string) $item['email']);
			$to_name = $is_gift ? trim((string) $item['to_name']) : '';
			$to_email = $by_post ? '' : trim((string) $item['shipping_email']);
			// Bought for themselves and sent to their own address: nobody else to show.
			if (!$is_gift && strcasecmp($to_email, $buyer_email) === 0) {
				$to_email = '';
			}

			$html = self::get_person_html(__('Buyer', 'gift-voucher'), trim((string) $item['from_name']), $buyer_email);
			if ($to_name !== '' || $to_email !== '') {
				$html .= self::get_person_html(__('Recipient', 'gift-voucher'), $to_name, $to_email, true);
			}

			if ($by_post) {
				$address = implode(', ', array_filter(array(
					trim($item['firstname'] . ' ' . $item['lastname']),
					trim((string) $item['address']),
					trim((string) $item['postcode']),
				)));
				/* translators: %s: postal address */
				$text = $address !== '' ? sprintf(__('By post: %s', 'gift-voucher'), $address) : __('By post', 'gift-voucher');
				if (trim((string) $item['shipping_method']) !== '') {
					$text .= ' · ' . trim((string) $item['shipping_method']);
				}
				$lines = self::get_meta_line_html('dashicons-location', $text);
			} else {
				$lines = self::get_meta_line_html('dashicons-email', __('By email', 'gift-voucher'));
			}
			if (trim((string) $item['message']) !== '') {
				$lines .= self::get_meta_line_html('dashicons-format-quote', trim((string) $item['message']));
			}

			return $html . '<ul class="wpgv-ol-meta">' . $lines . '</ul>';
		}

		/**
		 * How an order was paid.
		 *
		 * @param array $item an array of DB data
		 *
		 * @return array{method: string, reference: string, test: bool}
		 */
		public static function get_payment_info($item)
		{
			$labels = array(
				'Paypal' => 'PayPal',
				'admin'  => __('Manual order (admin)', 'gift-voucher'),
			);
			$method = (string) $item['pay_method'];
			$reference = '';
			$mode = '';
			if ($method === 'Stripe') {
				$reference = (string) get_post_meta($item['id'], 'wpgv_stripe_session_key', true);
				$mode = (string) get_post_meta($item['id'], 'wpgv_stripe_mode_for_transaction', true);
			} elseif ($method === 'Paypal') {
				$reference = (string) get_post_meta($item['id'], 'wpgv_paypal_payment_key', true);
				$mode = (string) get_post_meta($item['id'], 'wpgv_paypal_mode_for_transaction', true);
			}

			return array(
				'method'    => isset($labels[$method]) ? $labels[$method] : ($method !== '' ? $method : '–'),
				'reference' => $reference,
				// Stripe orders keep the publishable key (pk_test_...), PayPal orders the word "Testmode".
				'test'      => stripos($mode, 'test') !== false,
			);
		}

		/**
		 * Payment: method, total and the reference at the payment provider.
		 *
		 * @param array $item an array of DB data
		 *
		 * @return string
		 */
		function column_payment($item)
		{
			$payment = self::get_payment_info($item);
			$html = '<div class="wpgv-ol-pay"><span class="wpgv-ol-pay__method">' . esc_html($payment['method']) . '</span>'
				. ($payment['test'] ? '<span class="wpgv-ol-tag" title="' . esc_attr__('Paid in test mode: no real money was moved.', 'gift-voucher') . '">' . esc_html__('Test', 'gift-voucher') . '</span>' : '')
				. '</div>';

			$total = (string) get_post_meta($item['id'], 'wpgv_total_payable_amount', true);
			$html .= '<div class="wpgv-ol-total">' . esc_html($total !== '' ? $total : wpgv_price_format($item['amount'])) . '</div>';

			if ($payment['reference'] !== '') {
				$html .= '<div class="wpgv-ol-ref"><span class="wpgv-ol-ref__text" title="' . esc_attr($payment['reference']) . '">' . esc_html($payment['reference']) . '</span>'
					. self::get_copy_button_html($payment['reference'], __('Copy the payment reference', 'gift-voucher')) . '</div>';
			}

			return $html;
		}

		/** A link in the Actions column that changes the order or sends its emails. */
		private static function get_action_button_html($action, $id, $icon, $label, $question = '')
		{
			return '<a class="wpgv-ol-btn wpgv-ol-btn--' . esc_attr($action) . '" href="' . esc_url(self::get_action_url($action, $id)) . '"'
				. ($question !== '' ? ' data-wpgv-confirm="' . esc_attr($question) . '"' : '')
				. '><span class="dashicons ' . esc_attr($icon) . '" aria-hidden="true"></span>' . esc_html($label) . '</a>';
		}

		/**
		 * Regenerate PDF (admin-script.js): gift cards are drawn in the browser, vouchers and items on the server.
		 *
		 * @param array $item an array of DB data
		 *
		 * @return array{class?: string, nonce?: string} Empty when the PDF of the order cannot be made again.
		 */
		public static function get_regenerate_info($item)
		{
			$template_info = function_exists('wpgv_get_voucher_template_kind') ? wpgv_get_voucher_template_kind((object) $item) : array('kind' => 'unknown');
			if ($template_info['kind'] === 'modern') {
				return array('class' => 'wpgv-regen-pdf', 'nonce' => wp_create_nonce('wpgv_regen_modern_pdf_' . $item['id']));
			}
			if (in_array($template_info['kind'], array('standard_list', 'standard_grid'), true)) {
				return array('class' => 'wpgv-regen-standard-pdf', 'nonce' => wp_create_nonce('wpgv_regen_standard_pdf_' . $item['id']));
			}

			return array();
		}

		/**
		 * Actions: the buttons of the order, then its PDF files.
		 *
		 * @param array $item an array of DB data
		 *
		 * @return string
		 */
		function column_action($item)
		{
			$id = absint($item['id']);
			$paid = $item['payment_status'] === 'Paid';
			$html = '';

			if (!$paid) {
				/* translators: %s: order number */
				$question = sprintf(__('Mark order #%s as paid? Do this only when the money has arrived.', 'gift-voucher'), $id);
				$html .= self::get_action_button_html('paid', $id, 'dashicons-money-alt', __('Mark as Paid', 'gift-voucher'), $question);
			}
			if ($item['status'] == 'unused') {
				/* translators: %s: voucher code */
				$question = sprintf(__('Mark gift card %s as used? Its remaining balance is set to 0.', 'gift-voucher'), $item['couponcode']);
				$html .= self::get_action_button_html('used', $id, 'dashicons-saved', __('Mark as Used', 'gift-voucher'), $question);
			}
			if ($paid) {
				$html .= self::get_action_button_html('mail', $id, 'dashicons-email-alt', __('Send Mail', 'gift-voucher'));

				$regenerate = self::get_regenerate_info($item);
				if ($regenerate) {
					$html .= '<div class="wpgv-ol-regen">'
						. '<button type="button" class="wpgv-ol-btn wpgv-ol-btn--pdf ' . $regenerate['class'] . '-btn" data-voucher-id="' . esc_attr($id) . '" data-nonce="' . esc_attr($regenerate['nonce']) . '">'
						. esc_html__('Regenerate PDF', 'gift-voucher') . '</button>'
						. '<span class="' . $regenerate['class'] . '-msg wpgv-action-inline-msg" role="status" style="display:none;"></span></div>';
				}
			}

			return '<div class="wpgv-ol-actions">' . $html . '</div>' . self::get_pdf_links_html($item);
		}

		/** The PDF files of the order: the voucher and, once paid, the receipt. */
		private static function get_pdf_links_html($item)
		{
			$file = isset($item['voucherpdf_link']) ? $item['voucherpdf_link'] : '';
			$links = array(__('Gift card', 'gift-voucher') => wpgv_get_voucher_pdf_url($file));
			if ($links[__('Gift card', 'gift-voucher')] === '') {
				return '';
			}
			if ($item['payment_status'] == 'Paid') {
				$links[__('Receipt', 'gift-voucher')] = wpgv_get_voucher_pdf_url($file, '-receipt');
			}

			$html = '';
			foreach (array_filter($links) as $label => $url) {
				$html .= '<a class="wpgv-ol-pdf" href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer"><span class="dashicons dashicons-pdf" aria-hidden="true"></span>' . esc_html($label) . '</a>';
			}

			return '<div class="wpgv-ol-pdfs">' . $html . '</div>';
		}

		/**
		 * Returns an associative array containing the bulk action
		 *
		 * @return array
		 */
		public function get_bulk_actions()
		{
			$actions = array(
				'bulk-used' => __('Mark as Used', 'gift-voucher'),
				'bulk-paid' => __('Mark as Paid', 'gift-voucher'),
				'bulk-delete' => __('Delete', 'gift-voucher'),
			);

			return $actions;
		}

		public static function record_count_giftvouchers_list()
		{
			return self::record_count();
		}

		/**
		 * Handles data query and filter, sorting, and pagination.
		 */
		public function prepare_items()
		{
			$this->_column_headers = $this->get_column_info();

			/** Process bulk action */
			$this->process_bulk_action();

			$per_page     = $this->get_items_per_page('vouchers_per_page', 20);
			$current_page = $this->get_pagenum();
			$total_items  = self::record_count_giftvouchers_list();

			$this->set_pagination_args(array(
				'total_items' => $total_items, 	//WE have to calculate the total number of items
				'per_page'    => $per_page 		//WE have to determine how many items to show on a page
			));

			$this->items = self::get_vouchers($per_page, $current_page);
		}

		/** What a button in the list just did; process_bulk_action() names it in the address. */
		public static function action_notice()
		{
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only: which message to show.
			$done = isset($_GET['wpgv_done']) ? sanitize_key(wp_unslash($_GET['wpgv_done'])) : '';
			$id = isset($_GET['wpgv_order']) ? absint(wp_unslash($_GET['wpgv_order'])) : 0;
			$count = isset($_GET['wpgv_count']) ? absint(wp_unslash($_GET['wpgv_count'])) : 0;
			// phpcs:enable
			$notices = array(
				/* translators: %s: order number */
				'mail'        => __('The emails for order #%s were sent.', 'gift-voucher'),
				/* translators: %s: order number */
				'mail_failed' => __('The email for order #%s could not be sent. Please check the mail settings of your site.', 'gift-voucher'),
				/* translators: %s: order number */
				'paid'        => __('Order #%s is marked as paid.', 'gift-voucher'),
				/* translators: %s: order number */
				'used'        => __('The gift card of order #%s is marked as used.', 'gift-voucher'),
				/* translators: %s: order number */
				'delete'      => __('Order #%s was deleted.', 'gift-voucher'),
				/* translators: %s: order number */
				'pdf'         => __('The PDF of order #%s was created again.', 'gift-voucher'),
			);
			$bulk_notices = array(
				/* translators: %s: number of orders */
				'bulk-paid'   => _n('%s order is marked as paid.', '%s orders are marked as paid.', $count, 'gift-voucher'),
				/* translators: %s: number of orders */
				'bulk-used'   => _n('%s gift card is marked as used.', '%s gift cards are marked as used.', $count, 'gift-voucher'),
				/* translators: %s: number of orders */
				'bulk-delete' => _n('%s order was deleted.', '%s orders were deleted.', $count, 'gift-voucher'),
			);
			if ($id && isset($notices[$done])) {
				$text = sprintf($notices[$done], $id);
			} elseif ($count && isset($bulk_notices[$done])) {
				$text = sprintf($bulk_notices[$done], number_format_i18n($count));
			} else {
				return;
			}
			echo '<div class="notice notice-' . ('mail_failed' === $done ? 'error' : 'success') . ' is-dismissible"><p>' . esc_html($text) . '</p></div>';
		}

		/** WordPress takes these out of the address, so a reload or the next page does not repeat the message. */
		public static function removable_query_args($args)
		{
			return array_merge($args, array('wpgv_done', 'wpgv_order', 'wpgv_count'));
		}

		/**
		 * Handles data for mark as used the bulk action
		 */
		public function process_bulk_action()
		{
			$action = $this->current_action();

			if (in_array($action, ['bulk-used', 'bulk-paid', 'bulk-delete'], true)) {

				// WP_List_Table renders this nonce in display_tablenav(), but it is
				// never verified by the parent class. Without this check the bulk
				// actions are reachable over GET and a logged-in administrator can
				// be tricked into deleting vouchers or marking unpaid orders as
				// 'Paid', which credits a spendable balance.
				check_admin_referer('bulk-' . $this->_args['plural']);

				$count = 0;
				if (!empty($_REQUEST['voucher_code']) && is_array($_REQUEST['voucher_code'])) {
					$voucher_codes = array_map('absint', wp_unslash($_REQUEST['voucher_code']));
					$count = count($voucher_codes);
					foreach ($voucher_codes as $voucher_code) {
						if ('bulk-used' === $action) {
							self::used_voucher($voucher_code);
						} elseif ('bulk-paid' === $action) {
							self::paid_voucher($voucher_code);
						} elseif ('bulk-delete' === $action) {
							self::delete_voucher($voucher_code);
						}
					}
				}
				wp_safe_redirect(esc_url_raw(self::get_admin_page_url('vouchers-lists', $count ? array(
					'wpgv_done'  => $action,
					'wpgv_count' => $count,
				) : array())));
				exit;
			}
			if (in_array($action, ['used', 'paid', 'mail', 'delete'], true)) {

				if (!isset($_REQUEST['_wpdelete']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_wpdelete'])), "{$action}_voucher")) {
					wp_die(esc_html__('Invalid request.', 'gift-voucher'));
				}

				$voucher_id = isset($_GET['voucher']) ? absint(wp_unslash($_GET['voucher'])) : 0;
				if ($voucher_id > 0) {
					if ('used' === $action) {
						self::used_voucher($voucher_id);
					} elseif ('paid' === $action) {
						self::paid_voucher($voucher_id);
					} elseif ('mail' === $action) {
						$mail_sent = self::send_mail($voucher_id);
					} elseif ('delete' === $action) {
						self::delete_voucher($voucher_id);
					}

					$done = 'mail' === $action && !$mail_sent ? 'mail_failed' : $action;

					// The links on the order details page lead back to that order.
					if ('delete' !== $action && isset($_GET['wpgv_back']) && 'details' === $_GET['wpgv_back']) {
						wp_safe_redirect(esc_url_raw(self::get_admin_page_url('view-voucher-details', array(
							'action'       => 'view_voucher',
							'voucher_id'   => $voucher_id,
							'wpgv_updated' => $done,
						))));
						exit;
					}

					wp_safe_redirect(esc_url_raw(self::get_admin_page_url('vouchers-lists', array(
						'wpgv_done'  => $done,
						'wpgv_order' => $voucher_id,
					))));
					exit;
				}

				wp_safe_redirect(esc_url_raw(self::get_admin_page_url('vouchers-lists')));
				exit;
			}

			if ('order_detail' === $action) {
				$order_id = isset($_REQUEST['order_id']) ? absint($_REQUEST['order_id']) : 0;

				if ($order_id > 0) {
					global $wpdb;
					$voucher_table_name = $wpdb->prefix . 'giftvouchers_list';
					$order_detail = $wpdb->get_row($wpdb->prepare("SELECT * FROM $voucher_table_name WHERE id = %d", $order_id));

					if ($order_detail) {
			?>
						<div class="admin-modal">
							<div class="admin-custom-modal add-new">
								<span class="close dashicons dashicons-no-alt"></span>
								<h3><?php echo esc_html__('Order Details', 'gift-voucher'); ?> (Order ID: <?php echo esc_attr($order_id); ?>)
									<?php if ($order_detail->status === "unused") : ?>
										<strong style='color:#fff;font-size:14px;background:#ddd;padding:2px 5px;'>Unused</strong>
									<?php elseif ($order_detail->status === "used") : ?>
										<strong style='color:#fff;font-size:14px;display: inline-block;background:#233dcc;padding:2px 5px;'>Used</strong>
									<?php endif; ?>
								</h3>
							</div>
						</div>
<?php
					}
				}
			}
		}
	}

	add_filter('removable_query_args', array('WPGV_Voucher_List', 'removable_query_args'));

endif;
