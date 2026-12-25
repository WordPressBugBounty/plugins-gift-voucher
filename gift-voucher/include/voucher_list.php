<?php

if (!defined('ABSPATH')) exit;  // Exit if accessed directly

global $wpdb;
$setting_table 	= $wpdb->prefix . 'giftvouchers_setting';
$setting_options = $wpdb->get_row("SELECT * FROM $setting_table WHERE id = 1");
$items = isset($_GET['items']) ? sanitize_textarea_field($_GET['items']) : '';
$woocommerce = isset($_GET['woocommerce']) ? sanitize_textarea_field($_GET['woocommerce']) : '';
$voucher_code = isset($_GET['voucher_code']) ? sanitize_textarea_field($_GET['voucher_code']) : '';
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab switch; the import form itself is nonce protected.
$wpgv_tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
$wpgv_is_import_tab = ('import-db' === $wpgv_tab);
$wpgv_import_result = $wpgv_is_import_tab ? wpgv_handle_giftcard_db_import() : null;
?>
<div class="wrap voucher-page wpgv-orders">
	<h1><?php echo esc_html_e('Gift Card Orders', 'gift-voucher') ?></h1><br>
	<?php WPGV_Voucher_List::action_notice(); ?>
	<div class="image-banner" style="margin-bottom: 10px;">
		<a href="https://www.wp-giftcard.com/" target="_blank"><img src="<?php echo esc_url(WPGIFT__PLUGIN_URL . '/assets/img/banner6.png'); ?>" style="width: 100%;"></a>
	</div>
	<div class="content">
		<?php
		$orders = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, amount FROM {$wpdb->prefix}giftvouchers_list WHERE `status` = %s AND `payment_status` = %s ORDER BY `id` DESC",
				'unused',
				'Paid'
			),
			ARRAY_A
		);

		$columns = array();
		$amount = 0;
		foreach ($orders as $row) {
			$columns[] = $row['id'];
			$amount += $row['amount'];
		}
		do_wpgv_check_voucher_status();
		$num_fields = count($columns);
		// The type shown now stays when searching, or a search quietly lists every type again.
		$wpgv_view = array();
		if ($items) {
			$wpgv_view['items'] = '1';
		}
		if ($woocommerce) {
			$wpgv_view['woocommerce'] = '1';
		}
		$wpgv_search_type = isset($_GET['wpgv_type']) ? sanitize_text_field(wp_unslash($_GET['wpgv_type'])) : '';
		if (in_array($wpgv_search_type, array('vouchers', 'templates', 'items'), true)) {
			$wpgv_view['wpgv_type'] = $wpgv_search_type;
		}
		?>
		<div class="wpgv-ol-head">
			<div class="wpgv-ol-stats">
				<div class="wpgv-ol-stat">
					<span class="wpgv-ol-stat__value"><?php echo esc_html(number_format_i18n($num_fields)); ?></span>
					<span class="wpgv-ol-stat__label"><?php esc_html_e('Unused Gift Cards', 'gift-voucher'); ?></span>
				</div>
				<div class="wpgv-ol-stat">
					<span class="wpgv-ol-stat__value"><?php echo esc_html(wpgv_price_format($amount)); ?></span>
					<span class="wpgv-ol-stat__label"><?php esc_html_e('Total Unused Gift Card Amount', 'gift-voucher'); ?></span>
				</div>
			</div>
			<form class="wpgv-ol-search" role="search" action="<?php echo esc_url(admin_url('admin.php')); ?>">
				<input type="hidden" name="page" value="vouchers-lists">
				<?php foreach ($wpgv_view as $wpgv_name => $wpgv_value) : ?>
					<input type="hidden" name="<?php echo esc_attr($wpgv_name); ?>" value="<?php echo esc_attr($wpgv_value); ?>">
				<?php endforeach; ?>
				<input type="hidden" name="search" value="1">
				<span class="wpgv-ol-search__field">
					<span class="dashicons dashicons-search" aria-hidden="true"></span>
					<input type="search" name="voucher_code" autocomplete="off" aria-label="<?php esc_attr_e('Search orders', 'gift-voucher'); ?>" placeholder="<?php esc_attr_e('Search by gift card code or email', 'gift-voucher'); ?>" value="<?php echo esc_attr($voucher_code); ?>">
				</span>
				<button type="submit" class="button button-primary wpgv-ol-search__submit"><?php esc_html_e('Search', 'gift-voucher'); ?></button>
				<?php if ('' !== $voucher_code) : ?>
					<a class="wpgv-ol-search__clear" href="<?php echo esc_url(add_query_arg(array('page' => 'vouchers-lists') + $wpgv_view, admin_url('admin.php'))); ?>"><?php esc_html_e('Clear search', 'gift-voucher'); ?></a>
				<?php endif; ?>
			</form>
		</div>
		<div class="wpgv-ol-nav">
			<h2 class="nav-tab-wrapper">
				<a class="nav-tab <?php if (!$woocommerce && !$wpgv_is_import_tab): ?>nav-tab-active<?php endif; ?>" href="?page=vouchers-lists"><?php esc_html_e('Orders', 'gift-voucher'); ?></a>
				<a class="nav-tab <?php if ($woocommerce && !$wpgv_is_import_tab): ?>nav-tab-active<?php endif; ?>" href="?page=vouchers-lists&woocommerce=1"><?php esc_html_e('WooCommerce Orders', 'gift-voucher'); ?></a>
			</h2>
			<div class="wpgv-ol-tools">
				<a class="nav-tab" href="<?php echo esc_url(admin_url('admin.php?page=wpgv-add-order')); ?>"><?php esc_html_e('Add Order', 'gift-voucher'); ?></a>
				<a class="nav-tab" href="<?php echo esc_url(wpgv_db_transfer_export_url()); ?>" data-wpgv-download="<?php esc_attr_e('The export file is being prepared. The download starts in a moment.', 'gift-voucher'); ?>"><?php esc_html_e('Export Database', 'gift-voucher'); ?></a>
				<a class="nav-tab <?php if ($wpgv_is_import_tab): ?>nav-tab-active<?php endif; ?>" href="<?php echo esc_url(wpgv_db_transfer_import_url()); ?>"><?php esc_html_e('Import Database', 'gift-voucher'); ?></a>
			</div>
		</div>
		<div id="post-body" class="metabox-holder">
			<div id="post-body-content">
				<?php if ($wpgv_is_import_tab) : ?>
					<?php wpgv_render_giftcard_db_import_panel($wpgv_import_result); ?>
				<?php else : ?>
					<div class="meta-box-sortables ui-sortable">
						<form method="post">
							<?php
							$this->vouchers_obj->prepare_items();
							$this->vouchers_obj->display(); ?>
						</form>
					</div>
				<?php endif; ?>
			</div>
		</div>
	</div>
</div>
