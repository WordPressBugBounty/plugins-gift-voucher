<?php

if (!defined('ABSPATH')) exit;  // Exit if accessed directly

global $wpdb;
$voucher_table 	= $wpdb->prefix . 'giftvouchers_list';
$setting_table 	= $wpdb->prefix . 'giftvouchers_setting';

if (!current_user_can('manage_options')) {
	wp_die('You are not allowed to be on this page.');
}

if (!function_exists('wpgv_get_voucher_timeline_action_label')) {
	function wpgv_get_voucher_timeline_action_label($action)
	{
		$labels = array(
			'create'        => __('Gift card created', 'gift-voucher'),
			'firsttransact' => __('Initial payment recorded', 'gift-voucher'),
			'transaction'   => __('Gift card balance adjusted', 'gift-voucher'),
			'deactivate'    => __('Gift card deactivated', 'gift-voucher'),
			'reactivate'    => __('Gift card reactivated', 'gift-voucher'),
			'note'          => __('Admin note', 'gift-voucher'),
			'email'         => __('Delivery email status', 'gift-voucher'),
			'payment'       => __('Payment status', 'gift-voucher'),
			'status'        => __('Gift card status', 'gift-voucher'),
		);

		return isset($labels[$action]) ? $labels[$action] : ucwords(str_replace('_', ' ', sanitize_key($action)));
	}
}

if (!function_exists('wpgv_get_voucher_timeline_events')) {
	function wpgv_get_voucher_timeline_events($voucher_id)
	{
		global $wpdb;

		$voucher_id     = absint($voucher_id);
		$voucher_table  = $wpdb->prefix . 'giftvouchers_list';
		$activity_table = $wpdb->prefix . 'giftvouchers_activity';
		$events         = array();

		if (!$voucher_id) {
			return $events;
		}

		$voucher = $wpdb->get_row($wpdb->prepare("SELECT * FROM $voucher_table WHERE id = %d", $voucher_id));
		if (!$voucher) {
			return $events;
		}

		$created_time = !empty($voucher->voucheradd_time) ? $voucher->voucheradd_time : current_time('mysql');

		$events[] = array(
			'timestamp' => $created_time,
			'type'      => 'create',
			'label'     => wpgv_get_voucher_timeline_action_label('create'),
			'amount'    => $voucher->amount,
			'actor'     => $voucher->from_name,
			// translators: %s is the voucher order type.
			'note'      => sprintf(__('Order type: %s', 'gift-voucher'), wpgv_order_type_label($voucher->order_type)),
			'source'    => 'voucher',
			'sequence'  => 10,
		);

		if (!empty($voucher->payment_status)) {
			$payment_note = trim(sprintf(
				// translators: 1: payment method, 2: payment status.
				__('Payment method: %1$s. Status: %2$s.', 'gift-voucher'),
				$voucher->pay_method,
				wpgv_payment_status_label($voucher->payment_status)
			));

			$events[] = array(
				'timestamp' => $created_time,
				'type'      => 'payment',
				'label'     => wpgv_get_voucher_timeline_action_label('payment'),
				'amount'    => $voucher->amount,
				'actor'     => '',
				'note'      => $payment_note,
				'source'    => 'voucher',
				'sequence'  => 20,
			);
		}

		if (!empty($voucher->check_send_mail)) {
			$events[] = array(
				'timestamp' => $created_time,
				'type'      => 'email',
				'label'     => wpgv_get_voucher_timeline_action_label('email'),
				'amount'    => null,
				'actor'     => '',
				// translators: %s is the email delivery state.
				'note'      => sprintf(__('Email delivery is %s.', 'gift-voucher'), $voucher->check_send_mail),
				'source'    => 'voucher',
				'sequence'  => 30,
			);
		}

		if (!empty($voucher->status)) {
			$events[] = array(
				'timestamp' => $created_time,
				'type'      => 'status',
				'label'     => wpgv_get_voucher_timeline_action_label('status'),
				'amount'    => null,
				'actor'     => '',
				// translators: %s is the current voucher status.
				'note'      => sprintf(__('Current gift card status: %s.', 'gift-voucher'), $voucher->status),
				'source'    => 'voucher',
				'sequence'  => 40,
			);
		}

		$activity_rows = $wpdb->get_results($wpdb->prepare(
			"SELECT activity.id, activity.activity_date, activity.action, activity.amount, activity.note, activity.user_id, users.display_name, users.user_login
			FROM $activity_table AS activity
			LEFT JOIN {$wpdb->users} AS users ON users.ID = activity.user_id
			WHERE activity.voucher_id = %d
			ORDER BY activity.activity_date ASC, activity.id ASC",
			$voucher_id
		));

		foreach ($activity_rows as $row) {
			$actor = '';
			if (!empty($row->display_name)) {
				$actor = $row->display_name;
			} elseif (!empty($row->user_login)) {
				$actor = $row->user_login;
			} elseif (!empty($row->user_id)) {
				// translators: %d is the WordPress user ID.
				$actor = sprintf(__('User #%d', 'gift-voucher'), absint($row->user_id));
			}

			$label = wpgv_get_voucher_timeline_action_label($row->action);
			if ($row->action === 'transaction') {
				if ((float) $row->amount < 0) {
					$label = __('Gift card redeemed/debited', 'gift-voucher');
				} elseif ((float) $row->amount > 0) {
					$label = __('Gift card credited', 'gift-voucher');
				}
			}

			$events[] = array(
				'timestamp' => $row->activity_date,
				'type'      => $row->action,
				'label'     => $label,
				'amount'    => $row->amount,
				'actor'     => $actor,
				'note'      => $row->note,
				'source'    => 'activity',
				'sequence'  => 100 + absint($row->id),
			);
		}

		usort($events, function ($a, $b) {
			$a_time = strtotime($a['timestamp']);
			$b_time = strtotime($b['timestamp']);

			if ($a_time === $b_time) {
				return $a['sequence'] <=> $b['sequence'];
			}

			return $a_time <=> $b_time;
		});

		return $events;
	}
}

if (!function_exists('wpgv_voucher_has_activity_rows')) {
	function wpgv_voucher_has_activity_rows($voucher_id)
	{
		global $wpdb;

		$voucher_id     = absint($voucher_id);
		$activity_table = $wpdb->prefix . 'giftvouchers_activity';

		if (!$voucher_id) {
			return false;
		}

		$count = $wpdb->get_var($wpdb->prepare(
			"SELECT COUNT(*) FROM $activity_table WHERE voucher_id = %d",
			$voucher_id
		));

		return !empty($count);
	}
}

if (!function_exists('wpgv_add_voucher_timeline_note')) {
	function wpgv_add_voucher_timeline_note($voucher_id, $note)
	{
		global $wpdb;

		$voucher_id     = absint($voucher_id);
		$activity_table = $wpdb->prefix . 'giftvouchers_activity';
		$note           = sanitize_textarea_field($note);

		if (!$voucher_id || $note === '') {
			return false;
		}

		return (bool) $wpdb->insert(
			$activity_table,
			array(
				'voucher_id'    => $voucher_id,
				'action'        => 'note',
				'amount'        => 0,
				'note'          => $note,
				'user_id'       => get_current_user_id(),
				'activity_date' => current_time('mysql'),
			),
			array('%d', '%s', '%f', '%s', '%d', '%s')
		);
	}
}

if (!function_exists('wpgv_render_voucher_timeline')) {
	/** The timeline as a feed, newest first, grouped by day. */
	function wpgv_render_voucher_timeline($voucher_id)
	{
		// Type => kind for the filter, icon and color. Anything else is a change.
		$looks = array(
			'create'        => array('changes', 'dashicons-cart', 'info'),
			'payment'       => array('payments', 'dashicons-money-alt', 'info'),
			'firsttransact' => array('payments', 'dashicons-money-alt', 'success'),
			'transaction'   => array('payments', 'dashicons-money-alt', 'success'),
			'note'          => array('notes', 'dashicons-edit-page', 'note'),
			'email'         => array('changes', 'dashicons-email-alt', 'info'),
			'status'        => array('changes', 'dashicons-tag', 'neutral'),
			'deactivate'    => array('changes', 'dashicons-lock', 'danger'),
			'reactivate'    => array('changes', 'dashicons-unlock', 'success'),
		);
		$counts  = array('all' => 0, 'payments' => 0, 'notes' => 0, 'changes' => 0);
		$balance = 0;
		$days    = array();

		foreach (wpgv_get_voucher_timeline_events($voucher_id) as $event) {
			$look   = isset($looks[$event['type']]) ? $looks[$event['type']] : array('changes', 'dashicons-edit', 'neutral');
			$amount = (float) $event['amount'];
			$stored = $event['source'] === 'activity';
			if ($stored) {
				$balance += $amount;
			}
			if ($amount < 0) {
				$look = array('payments', 'dashicons-cart', 'warning');
			}
			$counts['all']++;
			$counts[$look[0]]++;
			$time = strtotime($event['timestamp']);
			$days[$time ? gmdate('Y-m-d', $time) : ''][] = array(
				'event'   => $event,
				'look'    => $look,
				'time'    => $time,
				'amount'  => $amount,
				// Only stored rows move the balance; the others describe the order.
				'balance' => $stored ? $balance : null,
			);
		}

		$filters = array(
			'all'      => __('All', 'gift-voucher'),
			'payments' => __('Payments', 'gift-voucher'),
			'notes'    => __('Notes', 'gift-voucher'),
			'changes'  => __('Changes', 'gift-voucher'),
		);
		?>
		<div class="wpgv-feed">
			<?php if (!wpgv_voucher_has_activity_rows($voucher_id)) : ?>
				<p class="description wpgv-feed__empty"><?php esc_html_e('No stored activity rows were found for this gift card yet. Showing current gift card state only.', 'gift-voucher'); ?></p>
			<?php endif; ?>
			<div class="wpgv-feed__filters" role="group" aria-label="<?php esc_attr_e('Show', 'gift-voucher'); ?>">
				<?php foreach ($filters as $kind => $label) : ?>
					<button type="button" class="wpgv-feed__chip<?php echo $kind === 'all' ? ' is-active' : ''; ?>" data-wpgv-feed-filter="<?php echo esc_attr($kind); ?>" aria-pressed="<?php echo $kind === 'all' ? 'true' : 'false'; ?>"<?php disabled($counts[$kind], 0); ?>><?php echo esc_html($label); ?> <span class="wpgv-feed__count"><?php echo (int) $counts[$kind]; ?></span></button>
				<?php endforeach; ?>
			</div>
			<?php foreach (array_reverse($days, true) as $day => $entries) : ?>
				<section class="wpgv-feed__day">
					<h3 class="wpgv-feed__date"><?php echo esc_html($day !== '' ? date_i18n(get_option('date_format'), strtotime($day)) : '–'); ?></h3>
					<ol class="wpgv-feed__list">
						<?php foreach (array_reverse($entries) as $entry) : ?>
							<li class="<?php echo esc_attr('wpgv-feed__item is-' . $entry['look'][2] . ' wpgv-activity-' . sanitize_html_class($entry['event']['type'])); ?>" data-wpgv-kind="<?php echo esc_attr($entry['look'][0]); ?>">
								<span class="wpgv-feed__icon" aria-hidden="true"><span class="dashicons <?php echo esc_attr($entry['look'][1]); ?>"></span></span>
								<div class="wpgv-feed__body">
									<div class="wpgv-feed__head">
										<strong class="wpgv-feed__title"><?php echo esc_html($entry['event']['label']); ?></strong>
										<span class="wpgv-feed__meta"><?php echo esc_html(implode(' · ', array_filter(array($entry['time'] ? date_i18n(get_option('time_format'), $entry['time']) : '', (string) $entry['event']['actor'])))); ?></span>
									</div>
									<?php if (!empty($entry['event']['note'])) : ?>
										<p class="wpgv-feed__note"><?php echo nl2br(esc_html($entry['event']['note'])); ?></p>
									<?php endif; ?>
								</div>
								<?php if ($entry['amount'] !== 0.0) : ?>
									<div class="wpgv-feed__money">
										<?php if ($entry['balance'] === null) : ?>
											<span class="wpgv-feed__amount"><?php echo esc_html(wpgv_price_format($entry['amount'])); ?></span>
										<?php else : ?>
											<span class="wpgv-feed__amount <?php echo $entry['amount'] < 0 ? 'is-negative' : 'is-positive'; ?>"><?php echo esc_html(($entry['amount'] < 0 ? '−' : '+') . wpgv_price_format(abs($entry['amount']))); ?></span>
											<?php /* translators: %s: balance after this entry */ ?>
											<span class="wpgv-feed__balance"><?php echo esc_html(sprintf(__('Balance %s', 'gift-voucher'), wpgv_price_format($entry['balance']))); ?></span>
										<?php endif; ?>
									</div>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ol>
				</section>
			<?php endforeach; ?>
		</div>
		<?php
	}
}

if (!function_exists('wpgv_get_ordered_card')) {
	/**
	 * The gift card an order was made with, for display.
	 *
	 * @param object $order Row of giftvouchers_list.
	 * @return array{title: string, image: string, edit: string} Empty strings for what is not known any more.
	 */
	function wpgv_get_ordered_card($order)
	{
		$post_id  = 0;
		$title    = '';
		$image_id = 0;
		$image    = '';
		$kind     = wpgv_get_voucher_template_kind($order);

		if ($order->order_type === 'gift_voucher_product') {
			$product_id = absint($order->product_id);
			// A variation shows the picture and the name of its product.
			$post_id  = $product_id ? (wp_get_post_parent_id($product_id) ?: $product_id) : 0;
			$image_id = $post_id ? get_post_thumbnail_id($post_id) : 0;
		} elseif ($kind['kind'] === 'modern') {
			$post_id = absint($kind['template_id']);
			$style   = sanitize_file_name(basename((string) get_post_meta($post_id, 'wpgv_customize_template_template-style', true)));
			$custom  = get_post_meta($post_id, 'wpgv_customize_template_select_template', true) === 'custom' ? get_post_meta($post_id, 'wpgv_customize_template_bg_result', true) : '';
			if (is_numeric($custom)) {
				$image_id = absint($custom);
			} elseif ($custom) {
				$image = $custom;
			} elseif ($style !== '' && file_exists(WPGIFT__PLUGIN_DIR . '/assets/img/templates/png/' . $style)) {
				$image = WPGIFT__PLUGIN_URL . '/assets/img/templates/png/' . $style;
			}
		} elseif ($order->order_type === 'items') {
			$post_id  = absint($order->item_id);
			$image_id = absint(wpgv_item_meta($post_id, 'style1_image'));
		} else {
			$template = WPGV_Template_Repository::find_standard($order->template_id);
			if ($template) {
				$images   = json_decode((string) $template->image_style, true);
				$image_id = is_array($images) && isset($images[0]) ? absint($images[0]) : 0;
				$title    = (string) $template->title;
				$post_id  = (int) wpgv_find_post_by_legacy_template_id((int) $order->template_id);
			}
		}

		if ($image_id) {
			$source = wp_get_attachment_image_src($image_id, 'medium');
			$image  = $source ? $source[0] : '';
		}

		return array(
			'title' => $title !== '' || !$post_id ? $title : get_the_title($post_id),
			'image' => $image,
			'edit'  => $post_id ? (string) get_edit_post_link($post_id, 'raw') : '',
		);
	}
}

$voucher_id = isset($_REQUEST['voucher_id']) ? absint(wp_unslash($_REQUEST['voucher_id'])) : 0;
$voucher_options = $wpdb->get_row($wpdb->prepare("SELECT * FROM $voucher_table WHERE id = %d", $voucher_id));
$setting_options = $wpdb->get_row("SELECT * FROM $setting_table WHERE id = 1");
$return_args = array('page' => 'vouchers-lists');
$detail_args = array(
	'page'       => 'view-voucher-details',
	'action'     => 'view_voucher',
	'voucher_id' => $voucher_id,
);

if (!$voucher_options) {
	wp_die(esc_html__('Gift card not found.', 'gift-voucher'));
}

if (isset($_GET['items']) && sanitize_text_field(wp_unslash($_GET['items'])) === '1') {
	$return_args['items'] = '1';
	$detail_args['items'] = '1';
} elseif (isset($_GET['woocommerce']) && sanitize_text_field(wp_unslash($_GET['woocommerce'])) === '1') {
	$return_args['woocommerce'] = '1';
	$detail_args['woocommerce'] = '1';
}

$return_to_list_url = add_query_arg($return_args, admin_url('admin.php'));
$voucher_detail_url = add_query_arg($detail_args, admin_url('admin.php'));

if (
	isset($_POST['wpgv_voucher_timeline_note_submit']) &&
	check_admin_referer('wpgv_add_voucher_timeline_note_' . $voucher_id, 'wpgv_voucher_timeline_note_nonce')
) {
	if (!current_user_can('manage_options')) {
		wp_die(esc_html__('You are not allowed to add gift card notes.', 'gift-voucher'));
	}

	$posted_voucher_id = isset($_POST['wpgv_voucher_timeline_note_voucher_id']) ? absint(wp_unslash($_POST['wpgv_voucher_timeline_note_voucher_id'])) : 0;
	$posted_note       = isset($_POST['wpgv_voucher_timeline_note']) ? wp_unslash($_POST['wpgv_voucher_timeline_note']) : '';
	$notice            = 'error';

	if ($posted_voucher_id === $voucher_id && wpgv_add_voucher_timeline_note($voucher_id, $posted_note)) {
		$notice = 'added';
	}

	wp_safe_redirect(add_query_arg('wpgv_timeline_note', $notice, $voucher_detail_url));
	exit;
}

$order = (array) $voucher_options;
$is_paid = $voucher_options->payment_status === 'Paid';
$is_unused = $voucher_options->status === 'unused';
$is_post = $voucher_options->shipping_type !== 'shipping_as_email';
$for_self = $voucher_options->buying_for === 'yourself';
$gift_voucher = new WPGV_Gift_Voucher($voucher_options->couponcode);
$balance = $is_paid ? (float) $gift_voucher->get_balance() : 0;
$expiry = trim((string) $voucher_options->expiry);
$payment = WPGV_Voucher_List::get_payment_info($order);
$card = wpgv_get_ordered_card($voucher_options);
$pdf_url = wpgv_get_voucher_pdf_url($voucher_options->voucherpdf_link);
$receipt_url = $is_paid && $pdf_url !== '' ? wpgv_get_voucher_pdf_url($voucher_options->voucherpdf_link, '-receipt') : '';
$regenerate = $is_paid ? WPGV_Voucher_List::get_regenerate_info($order) : array();
$wc_order = $voucher_options->order_type === 'gift_voucher_product' && $voucher_options->order_id && function_exists('wc_get_order') ? wc_get_order(absint($voucher_options->order_id)) : false;
$currency = $setting_options ? (string) $setting_options->currency : '';
$currency_right = $setting_options && $setting_options->currency_position !== 'Left';
$dash = '–';

// What a link or a field of this page just did.
$notices = array(
	'paid'        => __('The order is marked as paid.', 'gift-voucher'),
	'used'        => __('The gift card is marked as used.', 'gift-voucher'),
	'mail'        => __('The emails were sent.', 'gift-voucher'),
	'mail_failed' => __('The email could not be sent. Please check the mail settings of your site.', 'gift-voucher'),
	'pdf'         => __('The PDF was created again.', 'gift-voucher'),
	'price'       => __('The amount was updated.', 'gift-voucher'),
	'date'        => __('The expiry date was updated.', 'gift-voucher'),
	'note'        => __('The order note was saved.', 'gift-voucher'),
);
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only: which message to show.
$updated = isset($_GET['wpgv_updated']) ? sanitize_key(wp_unslash($_GET['wpgv_updated'])) : '';
$notice = isset($notices[$updated]) ? $notices[$updated] : '';
$notice_type = $updated === 'mail_failed' ? 'error' : 'success';
$timeline_note = isset($_GET['wpgv_timeline_note']) ? sanitize_key(wp_unslash($_GET['wpgv_timeline_note'])) : '';
// phpcs:enable
if ($timeline_note === 'added') {
	$notice = __('Timeline note added.', 'gift-voucher');
} elseif ($timeline_note === 'error') {
	$notice = __('Timeline note could not be added. Please enter a note and try again.', 'gift-voucher');
	$notice_type = 'error';
}

?>
<div class="wrap wpgv-vd">
	<p class="wpgv-vd__back"><a href="<?php echo esc_url($return_to_list_url); ?>">&larr; <?php esc_html_e('All orders', 'gift-voucher'); ?></a></p>

	<div class="wpgv-vd__head">
		<div class="wpgv-vd__heading">
			<?php /* translators: %s: order number */ ?>
			<h1 class="wpgv-vd__title"><?php echo esc_html(sprintf(__('Order #%s', 'gift-voucher'), $voucher_id)); ?></h1>
			<span class="wpgv-vd__codebox">
				<code class="wpgv-vd__code"><?php echo esc_html($voucher_options->couponcode); ?></code>
				<?php echo WPGV_Voucher_List::get_copy_button_html($voucher_options->couponcode, __('Copy the gift card code', 'gift-voucher')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the method. ?>
			</span>
			<span class="wpgv-vd__badges">
				<span class="wpgv-badge wpgv-badge--<?php echo $is_paid ? 'success' : 'warning'; ?>"><?php echo esc_html(wpgv_payment_status_label($voucher_options->payment_status)); ?></span>
				<?php if (!$is_unused) : ?>
					<span class="wpgv-badge"><?php esc_html_e('Used', 'gift-voucher'); ?></span>
				<?php elseif ($gift_voucher->has_expired()) : ?>
					<span class="wpgv-badge wpgv-badge--warning"><?php esc_html_e('Expired', 'gift-voucher'); ?></span>
				<?php else : ?>
					<span class="wpgv-badge wpgv-badge--info"><?php esc_html_e('Unused', 'gift-voucher'); ?></span>
				<?php endif; ?>
			</span>
		</div>
		<div class="wpgv-vd__head-actions">
			<?php if (!$is_paid) : ?>
				<?php /* translators: %s: order number */ ?>
				<a class="button" href="<?php echo esc_url(WPGV_Voucher_List::get_action_url('paid', $voucher_id, true)); ?>" data-wpgv-confirm="<?php echo esc_attr(sprintf(__('Mark order #%s as paid? Do this only when the money has arrived.', 'gift-voucher'), $voucher_id)); ?>"><?php esc_html_e('Mark as Paid', 'gift-voucher'); ?></a>
			<?php endif; ?>
			<?php if ($is_unused) : ?>
				<?php /* translators: %s: voucher code */ ?>
				<a class="button" href="<?php echo esc_url(WPGV_Voucher_List::get_action_url('used', $voucher_id, true)); ?>" data-wpgv-confirm="<?php echo esc_attr(sprintf(__('Mark gift card %s as used? Its remaining balance is set to 0.', 'gift-voucher'), $voucher_options->couponcode)); ?>"><?php esc_html_e('Mark as Used', 'gift-voucher'); ?></a>
			<?php endif; ?>
			<?php if ($pdf_url !== '') : ?>
				<a class="button wpgv-vd__icon-btn wpgv-vd__pdf" href="<?php echo esc_url($pdf_url); ?>" target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e('View PDF', 'gift-voucher'); ?>" aria-label="<?php esc_attr_e('View PDF', 'gift-voucher'); ?>"><span class="dashicons dashicons-pdf" aria-hidden="true"></span></a>
			<?php endif; ?>
			<?php /* translators: 1: order number, 2: voucher code */ ?>
			<a class="button wpgv-vd__icon-btn wpgv-vd__delete" href="<?php echo esc_url(WPGV_Voucher_List::get_action_url('delete', $voucher_id)); ?>" data-wpgv-confirm="<?php echo esc_attr(sprintf(__('Delete order #%1$s (gift card %2$s)? This cannot be undone.', 'gift-voucher'), $voucher_id, $voucher_options->couponcode)); ?>" title="<?php esc_attr_e('Delete Gift Card', 'gift-voucher'); ?>" aria-label="<?php esc_attr_e('Delete Gift Card', 'gift-voucher'); ?>"><span class="dashicons dashicons-trash" aria-hidden="true"></span></a>
		</div>
	</div>
	<hr class="wp-header-end">
	<?php if ($notice !== '') : ?>
		<div class="notice notice-<?php echo esc_attr($notice_type); ?> is-dismissible"><p><?php echo esc_html($notice); ?></p></div>
	<?php endif; ?>

	<dl class="wpgv-vd__summary">
		<div><dt><?php esc_html_e('Amount', 'gift-voucher'); ?></dt><dd><?php echo esc_html(wpgv_price_format($voucher_options->amount)); ?></dd></div>
		<?php if ($is_paid) : ?>
			<div class="wpgv-vd__summary-balance"><dt><?php esc_html_e('Balance', 'gift-voucher'); ?></dt><dd><?php echo esc_html(wpgv_price_format($balance)); ?></dd></div>
		<?php endif; ?>
		<div><dt><?php esc_html_e('Expires', 'gift-voucher'); ?></dt><dd><?php echo esc_html($expiry !== '' ? $expiry : $dash); ?></dd></div>
		<div><dt><?php esc_html_e('Ordered', 'gift-voucher'); ?></dt><dd><?php echo esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($voucher_options->voucheradd_time))); ?></dd></div>
		<?php if ($wc_order) : ?>
			<?php /* translators: %s: WooCommerce order number */ ?>
			<div><dt><?php esc_html_e('Order', 'gift-voucher'); ?></dt><dd><a href="<?php echo esc_url($wc_order->get_edit_order_url()); ?>"><?php echo esc_html(sprintf(__('WooCommerce #%s', 'gift-voucher'), $wc_order->get_order_number())); ?></a></dd></div>
		<?php endif; ?>
		<div>
			<dt><?php esc_html_e('Payment', 'gift-voucher'); ?></dt>
			<dd>
				<?php echo esc_html($payment['method']); ?>
				<?php if ($payment['test']) : ?>
					<span class="wpgv-ol-tag" title="<?php esc_attr_e('Paid in test mode: no real money was moved.', 'gift-voucher'); ?>"><?php esc_html_e('Test', 'gift-voucher'); ?></span>
				<?php endif; ?>
				<?php if ($payment['reference'] !== '') : ?>
					<span class="wpgv-vd__refrow"><span class="wpgv-vd__ref" title="<?php echo esc_attr($payment['reference']); ?>"><?php echo esc_html($payment['reference']); ?></span><?php echo WPGV_Voucher_List::get_copy_button_html($payment['reference'], __('Copy the payment reference', 'gift-voucher')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the method. ?></span>
				<?php endif; ?>
			</dd>
		</div>
	</dl>

	<div id="voucher-details" class="wpgv-vd__grid" data-voucher-id="<?php echo esc_attr($voucher_id); ?>" data-url="<?php echo esc_url($voucher_detail_url); ?>">
		<div class="wpgv-vd__main">
			<section class="wpgv-vd__panel wpgv-vd__people">
				<h2><?php esc_html_e('Buyer and recipient', 'gift-voucher'); ?></h2>
				<p class="wpgv-vd__facts">
					<span class="wpgv-vd__chip"><?php esc_html_e('Buying For', 'gift-voucher'); ?>: <strong><?php echo esc_html($for_self ? __('Yourself', 'gift-voucher') : __('Someone Else', 'gift-voucher')); ?></strong></span>
					<span class="wpgv-vd__chip"><span class="dashicons <?php echo $is_post ? 'dashicons-location' : 'dashicons-email-alt'; ?>" aria-hidden="true"></span><?php esc_html_e('Shipping', 'gift-voucher'); ?>: <strong><?php echo esc_html($is_post ? __('Shipping as Post', 'gift-voucher') : __('Shipping as Email', 'gift-voucher')); ?></strong></span>
				</p>
				<div class="wpgv-vd__people-view">
					<dl class="wpgv-vd__person">
						<dt><?php esc_html_e('Buyer', 'gift-voucher'); ?></dt>
						<dd class="wpgv-vd__person-name"><?php echo esc_html(trim((string) $voucher_options->from_name) ?: $dash); ?></dd>
						<dd><?php echo $voucher_options->email ? '<a href="' . esc_url('mailto:' . $voucher_options->email) . '">' . esc_html($voucher_options->email) . '</a>' : esc_html($dash); ?></dd>
					</dl>
					<?php if (!$for_self || (!$is_post && $voucher_options->shipping_email && $voucher_options->shipping_email !== $voucher_options->email)) : ?>
						<dl class="wpgv-vd__person">
							<dt><?php esc_html_e('Recipient', 'gift-voucher'); ?></dt>
							<dd class="wpgv-vd__person-name"><?php echo esc_html(!$for_self && trim((string) $voucher_options->to_name) !== '' ? $voucher_options->to_name : $dash); ?></dd>
							<?php if (!$is_post) : ?>
								<dd><?php echo $voucher_options->shipping_email ? '<a href="' . esc_url('mailto:' . $voucher_options->shipping_email) . '">' . esc_html($voucher_options->shipping_email) . '</a>' : esc_html__('No email entered', 'gift-voucher'); ?></dd>
							<?php endif; ?>
						</dl>
					<?php endif; ?>
					<dl class="wpgv-vd__person wpgv-vd__person--wide">
						<dt><?php esc_html_e('Message', 'gift-voucher'); ?></dt>
						<dd><?php echo trim((string) $voucher_options->message) !== '' ? nl2br(esc_html($voucher_options->message)) : esc_html($dash); ?></dd>
					</dl>
				</div>
				<?php if ($is_post) : ?>
					<h3><?php esc_html_e('Post address', 'gift-voucher'); ?></h3>
					<p class="wpgv-vd__address"><?php
						echo implode('<br>', array_map('esc_html', array_filter(array(
							trim($voucher_options->firstname . ' ' . $voucher_options->lastname),
							trim((string) $voucher_options->address),
							trim((string) $voucher_options->postcode),
							/* translators: %s: shipping method */
							trim((string) $voucher_options->shipping_method) !== '' ? sprintf(__('Shipping method: %s', 'gift-voucher'), $voucher_options->shipping_method) : '',
						))));
					?></p>
				<?php endif; ?>
			</section>

			<section class="wpgv-vd__panel wpgv-vd__timeline">
				<h2><?php esc_html_e('Timeline', 'gift-voucher'); ?></h2>
				<form class="wpgv-vd__note" method="post" action="<?php echo esc_url($voucher_detail_url); ?>">
					<?php wp_nonce_field('wpgv_add_voucher_timeline_note_' . $voucher_id, 'wpgv_voucher_timeline_note_nonce'); ?>
					<input type="hidden" name="wpgv_voucher_timeline_note_voucher_id" value="<?php echo esc_attr($voucher_id); ?>">
					<label class="screen-reader-text" for="wpgv-timeline-note"><?php esc_html_e('Internal note', 'gift-voucher'); ?></label>
					<textarea id="wpgv-timeline-note" name="wpgv_voucher_timeline_note" rows="3" required placeholder="<?php esc_attr_e('Add an internal note…', 'gift-voucher'); ?>"></textarea>
					<div class="wpgv-vd__note-row">
						<span class="description"><?php esc_html_e('Only administrators see internal notes.', 'gift-voucher'); ?></span>
						<button type="submit" name="wpgv_voucher_timeline_note_submit" value="1" class="button"><?php esc_html_e('Add Note', 'gift-voucher'); ?></button>
					</div>
				</form>
				<?php wpgv_render_voucher_timeline($voucher_id); ?>
			</section>
		</div>

		<aside class="wpgv-vd__side">
			<section class="wpgv-vd__panel wpgv-vd__card">
				<h2><?php esc_html_e('Gift Card', 'gift-voucher'); ?></h2>
				<div class="wpgv-vd__card-body">
					<?php if ($card['image'] !== '' && $pdf_url !== '') : ?>
						<a class="wpgv-vd__card-preview" href="<?php echo esc_url($pdf_url); ?>" target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e('View PDF', 'gift-voucher'); ?>">
							<img src="<?php echo esc_url($card['image']); ?>" alt="<?php esc_attr_e('View PDF', 'gift-voucher'); ?>">
							<span class="wpgv-vd__card-overlay" aria-hidden="true"><span class="dashicons dashicons-pdf"></span><?php esc_html_e('View PDF', 'gift-voucher'); ?></span>
						</a>
					<?php elseif ($card['image'] !== '') : ?>
						<span class="wpgv-vd__card-preview"><img src="<?php echo esc_url($card['image']); ?>" alt=""></span>
					<?php endif; ?>
					<div class="wpgv-vd__card-facts">
						<strong><?php echo esc_html($card['title'] !== '' ? $card['title'] : __('Not available any more', 'gift-voucher')); ?></strong>
						<?php if ($card['edit'] !== '') : ?>
							<a href="<?php echo esc_url($card['edit']); ?>" target="_blank" rel="noopener"><?php echo esc_html($voucher_options->order_type === 'gift_voucher_product' ? __('Edit product', 'gift-voucher') : __('Edit card', 'gift-voucher')); ?><span class="dashicons dashicons-external" aria-hidden="true"></span></a>
						<?php endif; ?>
						<?php if ($card['image'] !== '') : ?>
							<span class="description"><?php esc_html_e('Picture of the card. The PDF shows the details of this order.', 'gift-voucher'); ?></span>
						<?php endif; ?>
					</div>
				</div>
			</section>

			<?php if ($is_paid) : ?>
				<section class="wpgv-vd__panel wpgv-vd__emails">
					<h2><?php esc_html_e('PDF and emails', 'gift-voucher'); ?></h2>
					<div class="wpgv-vd__acts">
						<?php if ($regenerate) : ?>
							<div>
								<button type="button" class="button wpgv-vd__act wpgv-vd__act--new <?php echo esc_attr($regenerate['class']); ?>-btn" data-voucher-id="<?php echo esc_attr($voucher_id); ?>" data-nonce="<?php echo esc_attr($regenerate['nonce']); ?>" data-sub="<?php esc_attr_e('Create the PDF again with the current details', 'gift-voucher'); ?>"><?php esc_html_e('Regenerate PDF', 'gift-voucher'); ?></button>
								<span class="<?php echo esc_attr($regenerate['class']); ?>-msg wpgv-action-inline-msg" role="status" style="display:none;"></span>
							</div>
						<?php endif; ?>
						<?php if ($receipt_url !== '') : ?>
							<a class="button wpgv-vd__act wpgv-vd__act--receipt" href="<?php echo esc_url($receipt_url); ?>" target="_blank" rel="noopener noreferrer" data-sub="<?php esc_attr_e('Open the receipt of the buyer', 'gift-voucher'); ?>"><?php esc_html_e('Receipt', 'gift-voucher'); ?></a>
						<?php endif; ?>
						<?php
						// The same people WPGV_Voucher_List::send_mail() writes to.
						$mail_to = array_filter(array(
							!$for_self && !$is_post ? (string) $voucher_options->shipping_email : '',
							(string) $voucher_options->email,
						));
						?>
						<a class="button wpgv-vd__act wpgv-vd__act--mail" href="<?php echo esc_url(WPGV_Voucher_List::get_action_url('mail', $voucher_id, true)); ?>" data-sub="<?php echo esc_attr(implode(', ', array_unique($mail_to)) ?: __('No email entered', 'gift-voucher')); ?>"><?php esc_html_e('Send Mail', 'gift-voucher'); ?></a>
					</div>
				</section>
			<?php endif; ?>

			<section class="wpgv-vd__panel wpgv-vd__money">
				<h2><?php esc_html_e('Amount and expiry', 'gift-voucher'); ?></h2>
				<div class="wpgv-vd__field">
					<?php wp_nonce_field('update_voucher_price_action', 'update_voucher_price_nonce'); ?>
					<label for="data-price"><?php esc_html_e('Amount', 'gift-voucher'); ?></label>
					<div class="wpgv-vd__inline">
						<span class="wpgv-vd__money-input<?php echo $currency_right ? ' is-end' : ''; ?>">
							<?php if ($currency !== '') : ?><span class="wpgv-vd__affix" aria-hidden="true"><?php echo esc_html($currency); ?></span><?php endif; ?>
							<input type="number" id="data-price" step="any" min="0" value="<?php echo esc_attr((float) $voucher_options->amount); ?>">
						</span>
						<button type="button" class="button btn-update-price" aria-label="<?php esc_attr_e('Update price', 'gift-voucher'); ?>"><?php esc_html_e('Update', 'gift-voucher'); ?></button>
					</div>
					<p class="wpgv-vd__error" role="alert" hidden></p>
					<?php if ($is_paid) : ?>
						<div class="wpgv-vd__money-facts">
							<span class="wpgv-vd__chip"><?php esc_html_e('Balance', 'gift-voucher'); ?>: <strong><?php echo esc_html(wpgv_price_format($balance)); ?></strong></span>
							<span class="wpgv-vd__chip"><?php esc_html_e('Used', 'gift-voucher'); ?>: <strong><?php echo esc_html(wpgv_price_format(max(0, (float) $voucher_options->amount - $balance))); ?></strong></span>
						</div>
					<?php endif; ?>
					<p class="description"><?php echo esc_html($is_paid && $is_unused ? __('The balance changes by the same difference.', 'gift-voucher') : ($is_paid ? __('The gift card is used, so its balance does not change.', 'gift-voucher') : __('The balance is added when the order is marked as paid.', 'gift-voucher'))); ?></p>
				</div>
				<div class="wpgv-vd__field">
					<?php wp_nonce_field('update_voucher_date_action', 'update_voucher_date_nonce'); ?>
					<label for="datepicker"><?php esc_html_e('Expiry Date', 'gift-voucher'); ?></label>
					<div class="wpgv-vd__inline">
						<span class="wpgv-vd__date-input">
							<input type="text" id="datepicker" autocomplete="off" value="<?php echo esc_attr($expiry); ?>" data-format="<?php echo esc_attr(get_option('wpgv_expiry_date_format') ?: 'd.m.Y'); ?>">
							<button type="button" class="wpgv-vd__calendar" aria-label="<?php esc_attr_e('Choose a date', 'gift-voucher'); ?>" hidden><span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span></button>
							<input type="date" class="wpgv-vd__calendar-date" tabindex="-1" aria-hidden="true">
						</span>
						<button type="button" class="button btn-update-date" aria-label="<?php esc_attr_e('Update Date', 'gift-voucher'); ?>"><?php esc_html_e('Update', 'gift-voucher'); ?></button>
					</div>
					<p class="wpgv-vd__error" role="alert" hidden></p>
					<?php echo WPGV_Voucher_List::get_expiry_html($order); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the method. ?>
				</div>
			</section>

			<section class="wpgv-vd__panel wpgv-vd__order-note">
				<h2><label for="data-note"><?php esc_html_e('Order note', 'gift-voucher'); ?></label></h2>
				<?php wp_nonce_field('update_voucher_note_action', 'update_voucher_note_nonce'); ?>
				<textarea id="data-note" rows="3"><?php echo esc_textarea((string) $voucher_options->note_order); ?></textarea>
				<p class="wpgv-vd__error" role="alert" hidden></p>
				<button type="button" class="button btn-update-note"><?php esc_html_e('Update note', 'gift-voucher'); ?></button>
			</section>
		</aside>
	</div>
</div>
