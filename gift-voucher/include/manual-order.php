<?php
/**
 * Manual orders: an administrator issues a paid voucher without a checkout.
 *
 * Built only from existing helpers (code generation, the standard PDF renderer
 * fed from the order row, the activity ledger and the confirmation mailer), so
 * the public order handlers stay untouched. A designed card has no server-side
 * renderer: the browser draws it, code included, and posts the picture with the
 * form, as [wpgv_giftcard] does. Its PDF is made before the order is written.
 * Nothing here ever deletes data: if a step after the INSERT fails, the order is
 * kept and the problem is noted.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Templates and items an administrator can issue, with their fixed price if any. */
function wpgv_manual_order_sources()
{
    $sources = array();

    foreach (WPGV_Template_Repository::get_active_standard() as $row) {
        $post_id = wpgv_find_post_by_legacy_template_id((int) $row->id);
        $sources[] = array(
            'type'  => 'vouchers',
            'id'    => (int) $row->id,
            'title' => (string) $row->title,
            'price' => wpgv_manual_order_fixed_price($post_id),
        );
    }

    $items = get_posts(wpgv_item_query_args(array('post_status' => 'publish', 'posts_per_page' => -1, 'fields' => 'ids')));
    foreach ($items as $item_id) {
        $sources[] = array(
            'type'  => 'items',
            'id'    => (int) $item_id,
            'title' => get_the_title($item_id),
            'price' => wpgv_manual_order_fixed_price($item_id),
        );
    }

    foreach (wpgv_manual_order_card_ids() as $card_id) {
        $sources[] = array(
            'type'  => 'cards',
            'id'    => $card_id,
            'title' => get_the_title($card_id),
            'price' => null,
        );
    }

    return $sources;
}

/** Published, active gift cards with a design, as the [wpgv_giftcard] form offers them. */
function wpgv_manual_order_card_ids()
{
    $ids = get_posts(array(
        'post_type'      => 'voucher_template',
        'post_status'    => 'publish',
        'posts_per_page' => -1,
        'fields'         => 'ids',
        'meta_query'     => array(
            array('key' => 'wpgv_customize_template_status', 'value' => 'active'),
        ),
    ));

    return array_values(array_filter(array_map('intval', $ids), 'wpgv_manual_order_is_card'));
}

function wpgv_manual_order_is_card($post_id)
{
    return $post_id > 0
        && get_post_type($post_id) === 'voucher_template'
        && get_post_status($post_id) === 'publish'
        // Before the merge of the card types every post of this type is a designed card, without a kind.
        && in_array(wpgv_get_kind($post_id), array('card', ''), true)
        && strtolower((string) get_post_meta($post_id, 'wpgv_customize_template_status', true)) === 'active';
}

/** Small picture of a designed card for the list of cards. */
function wpgv_manual_order_card_image($post_id)
{
    $style = sanitize_file_name(basename((string) get_post_meta($post_id, 'wpgv_customize_template_template-style', true)));
    if (get_post_meta($post_id, 'wpgv_customize_template_select_template', true) === 'custom') {
        $custom = get_post_meta($post_id, 'wpgv_customize_template_bg_result', true);
        return is_numeric($custom) ? (string) wp_get_attachment_image_url((int) $custom, 'medium_large') : (string) $custom;
    }
    return $style !== '' ? WPGIFT__PLUGIN_URL . '/assets/img/templates/png/' . $style : '';
}

/** Face value of a priced template or item, or null when the price is open. */
function wpgv_manual_order_fixed_price($post_id)
{
    if (!$post_id || wpgv_item_is_open_price($post_id)) {
        return null;
    }
    $amounts = wpgv_resolve_item_amounts($post_id, '', null);
    return is_wp_error($amounts) ? null : (float) $amounts['face'];
}

/**
 * Expiry text as the order forms store it, without their trailing newline.
 *
 * @param object $settings Row of giftvouchers_setting.
 * @param string $override Optional date (Y-m-d) chosen by the administrator.
 * @param int    $card_id  Designed card; its own number of days goes before Settings, as on the form.
 */
function wpgv_manual_order_expiry($settings, $override = '', $card_id = 0)
{
    $format = get_option('wpgv_expiry_date_format', 'd.m.Y');

    if ($override !== '') {
        return gmdate($format, strtotime($override));
    }
    if (get_option('wpgv_hide_expiry', 'yes') === 'no') {
        return __('No Expiry', 'gift-voucher');
    }
    if (!empty($settings->voucher_expiry_type) && $settings->voucher_expiry_type === 'days') {
        $days = $card_id ? (int) get_post_meta($card_id, 'wpgv_customize_template_voucher_expiry_value', true) : 0;
        return gmdate($format, strtotime('+' . ($days > 0 ? $days : (int) $settings->voucher_expiry) . ' days', time()));
    }
    return trim((string) $settings->voucher_expiry);
}

/**
 * Create a paid order for a template or item.
 *
 * @return array{id:int,warnings:string[]}|WP_Error
 */
function wpgv_create_manual_order(array $input)
{
    global $wpdb;

    $list     = $wpdb->prefix . 'giftvouchers_list';
    $settings = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}giftvouchers_setting WHERE id = %d", 1));
    if (!$settings) {
        return new WP_Error('wpgv_manual_settings', __('Gift card settings could not be loaded.', 'gift-voucher'));
    }

    // --- Validate everything before writing anything --------------------------------
    $type      = isset($input['type']) ? (string) $input['type'] : '';
    $source_id = isset($input['source_id']) ? absint($input['source_id']) : 0;
    if (!in_array($type, array('vouchers', 'items', 'cards'), true)) {
        return new WP_Error('wpgv_manual_type', __('Choose a gift card.', 'gift-voucher'));
    }
    if ($type === 'vouchers' && !WPGV_Template_Repository::find_standard($source_id)) {
        return new WP_Error('wpgv_manual_source', __('This gift card does not exist.', 'gift-voucher'));
    }
    if ($type === 'items' && !wpgv_is_purchasable_gift_item($source_id)) {
        return new WP_Error('wpgv_manual_source', __('This gift card does not exist or is not published.', 'gift-voucher'));
    }
    if ($type === 'cards' && !wpgv_manual_order_is_card($source_id)) {
        return new WP_Error('wpgv_manual_source', __('This gift card does not exist or is not published.', 'gift-voucher'));
    }

    $amount = wpgv_normalize_decimal_amount(isset($input['amount']) ? (string) $input['amount'] : '');
    if (!is_numeric($amount) || (float) $amount <= 0) {
        return new WP_Error('wpgv_manual_amount', __('Enter a gift card value greater than zero.', 'gift-voucher'));
    }
    $amount = round((float) $amount, 2);

    $buying_for = (isset($input['buying_for']) && $input['buying_for'] === 'yourself') ? 'yourself' : 'someone_else';
    $buyer_name = sanitize_text_field(isset($input['buyer_name']) ? $input['buyer_name'] : '');
    $buyer_email = sanitize_email(isset($input['buyer_email']) ? $input['buyer_email'] : '');
    $recipient_name = $buying_for === 'yourself' ? '' : sanitize_text_field(isset($input['recipient_name']) ? $input['recipient_name'] : '');
    $recipient_email = $buying_for === 'yourself' ? $buyer_email : sanitize_email(isset($input['recipient_email']) ? $input['recipient_email'] : '');
    if ($buyer_name === '' || !is_email($buyer_email)) {
        return new WP_Error('wpgv_manual_buyer', __('Enter the buyer name and a valid buyer email.', 'gift-voucher'));
    }
    if ($buying_for === 'someone_else' && ($recipient_name === '' || !is_email($recipient_email))) {
        return new WP_Error('wpgv_manual_recipient', __('Enter the recipient name and a valid recipient email.', 'gift-voucher'));
    }

    $code = isset($input['code']) ? trim((string) $input['code']) : '';
    if ($code === '' && $type === 'cards' && !empty($input['card_code'])) {
        $code = (string) $input['card_code']; // Made for the picture, where it is printed.
    }
    if ($code !== '') {
        if (!preg_match('/^[0-9]{6,18}$/', $code)) {
            return new WP_Error('wpgv_manual_code', __('A gift card code must be 6 to 18 digits.', 'gift-voucher'));
        }
        if (wpgv_couponcode_exists($code)) {
            return new WP_Error('wpgv_manual_code_taken', __('This gift card code is already in use.', 'gift-voucher'));
        }
    } else {
        $code = wpgv_generate_unique_couponcode();
        if (is_wp_error($code)) {
            return $code;
        }
    }

    $expiry_override = isset($input['expiry']) ? trim((string) $input['expiry']) : '';
    if ($expiry_override !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiry_override)) {
        return new WP_Error('wpgv_manual_expiry', __('Choose a valid expiry date.', 'gift-voucher'));
    }

    $style = isset($input['style']) ? (int) $input['style'] : 0;
    $style = in_array($style, array(0, 1, 2), true) ? $style : 0;

    $picture = '';
    if ($type === 'cards') {
        $picture = wpgv_manual_order_card_picture(isset($input['card_picture']) ? (string) $input['card_picture'] : '');
        if (is_wp_error($picture)) {
            return $picture;
        }
    }

    // --- Write the order --------------------------------------------------------------
    $row = array(
        'order_type'      => $type === 'cards' ? 'vouchers' : $type,
        'buying_for'      => $buying_for,
        'from_name'       => $buyer_name,
        'to_name'         => $recipient_name,
        'amount'          => $amount,
        'message'         => sanitize_textarea_field(isset($input['message']) ? $input['message'] : ''),
        'firstname'       => '',
        'lastname'        => '',
        'email'           => $buyer_email,
        'address'         => '',
        'postcode'        => '',
        'pay_method'      => 'admin',
        'shipping_type'   => 'shipping_as_email',
        'shipping_email'  => $recipient_email,
        'shipping_method' => '',
        'expiry'          => wpgv_manual_order_expiry($settings, $expiry_override, $type === 'cards' ? $source_id : 0),
        'couponcode'      => $code,
        'voucherpdf_link' => wpgv_sanitize_voucher_pdf_basename(time() . $code),
        'status'          => 'unused',
        'payment_status'  => 'Paid',
        'check_send_mail' => 'unsent',
        'voucheradd_time' => current_time('mysql'),
    );
    if ($type !== 'items') {
        $row['template_id'] = $source_id;
    } else {
        $terms = wp_get_object_terms($source_id, WPGV_CATEGORY_TAXONOMY, array('fields' => 'ids'));
        $row['item_id'] = $source_id;
        $row['itemcat_id'] = (!is_wp_error($terms) && $terms) ? (int) $terms[0] : 0;
    }
    if ($wpdb->get_var("SHOW COLUMNS FROM `{$list}` LIKE 'template_kind'")) {
        $row['template_kind'] = $type === 'cards' ? 'modern' : 'standard_list';
    }

    // The picture exists only in this request, so a card without its PDF is not sold.
    if ($type === 'cards' && !wpgv_manual_order_card_pdf($source_id, $picture, $row['voucherpdf_link'])) {
        return new WP_Error('wpgv_manual_card_pdf', __('The gift card PDF could not be created. No order was made.', 'gift-voucher'));
    }

    if (!$wpdb->insert($list, $row)) {
        return new WP_Error('wpgv_manual_insert', __('The order could not be saved.', 'gift-voucher'));
    }
    $id = (int) $wpdb->insert_id;
    $warnings = array();

    wpgv_save_voucher_pdf_context($id, $type === 'cards'
        ? array('kind' => 'modern', 'template_id' => $source_id)
        : array('kind' => 'standard_list', 'template_id' => $source_id, 'style' => $style));
    wpgv_create_voucher_order_key($id);
    wpgv_update_voucher_meta($id, 'wpgv_total_payable_amount', wpgv_price_format($amount));

    $user = wp_get_current_user();
    WPGV_Gift_Voucher_Activity::record($id, 'create', null, sprintf('Order created manually by %s.', $user && $user->exists() ? $user->user_login : 'an administrator'));
    WPGV_Gift_Voucher_Activity::record($id, 'firsttransact', $amount, 'Gift card value added by an administrator.');

    // --- PDF from the saved row; a failure keeps the order ----------------------------
    $voucher = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$list} WHERE id = %d", $id));
    if ($type !== 'cards') {
        $args = wpgv_get_standard_pdf_args_for_voucher($voucher, $style);
        $pdf = is_wp_error($args) ? $args : wpgv_pdf_render_standard_document($args);
        if (is_wp_error($pdf) || !wpgv_pdf_output_to_file($pdf, wpgv_get_voucher_pdf_path($voucher->voucherpdf_link))) {
            $warnings[] = __('The gift card PDF could not be created. Use Regenerate PDF on the Orders page.', 'gift-voucher');
            WPGV_Gift_Voucher_Activity::record($id, 'note', null, 'PDF could not be created; use Regenerate PDF.');
            return array('id' => $id, 'warnings' => $warnings);
        }
    }

    if (get_option('wpgv_customer_receipt')) {
        wpgv_generate_receipt_pdf_for_voucher($id);
    }

    if (!empty($input['send_email'])) {
        if (wpgv_send_stripe_voucher_emails_once($voucher, $settings) !== true) {
            $warnings[] = __('The order was created, but the email could not be sent.', 'gift-voucher');
        }
    }

    return array('id' => $id, 'warnings' => $warnings);
}

/**
 * The picture of a designed card, as drawn by the browser.
 *
 * @param string $data_url PNG or JPEG as a data URL.
 * @return string|WP_Error The image file's content.
 */
function wpgv_manual_order_card_picture($data_url)
{
    if ($data_url === '') {
        return new WP_Error('wpgv_manual_card_picture', __('The gift card could not be drawn. This design needs JavaScript in your browser.', 'gift-voucher'));
    }
    $picture = preg_match('/^data:image\/(?:png|jpeg);base64,/', $data_url, $match)
        ? base64_decode(substr($data_url, strlen($match[0])), true)
        : false;
    $size = $picture ? @getimagesizefromstring($picture) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a broken picture is answered below.
    if (!$size || !in_array($size['mime'], array('image/png', 'image/jpeg'), true)
        || strlen($picture) > 5 * MB_IN_BYTES || $size[0] > 5000 || $size[1] > 5000) {
        return new WP_Error('wpgv_manual_card_picture', __('The picture of the gift card is not valid. Please try again.', 'gift-voucher'));
    }
    return $picture;
}

/** Put the picture of a designed card on its PDF page. */
function wpgv_manual_order_card_pdf($card_id, $picture, $pdf_name)
{
    require_once WPGIFT__PLUGIN_DIR . '/include/wpgv_giftcard_modern_pdf_helpers.php';

    $upload_dir = wpgv_get_modern_pdf_upload_dir();
    if ($upload_dir === false || !wp_mkdir_p($upload_dir . 'temp/')) {
        return false;
    }
    $file = $upload_dir . 'temp/order_' . wp_generate_password(12, false, false) . '.png';
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- temporary file, as for Regenerate PDF.
    $made = file_put_contents($file, $picture) !== false
        && wpgv_render_modern_canvas_pdf_file($card_id, $file, wpgv_get_voucher_pdf_path($pdf_name));
    wp_delete_file($file);
    return $made;
}

/** The fields of the Add Order form. The two card fields hold what the browser drew. */
function wpgv_manual_order_posted()
{
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- both callers check the nonce first.
    // phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- texts are cleaned where they are used.
    $source = isset($_POST['source']) ? sanitize_text_field(wp_unslash($_POST['source'])) : '';
    list($type, $source_id) = array_pad(explode(':', $source, 2), 2, '');

    $input = array(
        'type'            => $type,
        'source_id'       => $source_id,
        'amount'          => isset($_POST['amount']) ? sanitize_text_field(wp_unslash($_POST['amount'])) : '',
        'buying_for'      => isset($_POST['buying_for']) ? sanitize_key(wp_unslash($_POST['buying_for'])) : 'someone_else',
        'buyer_name'      => isset($_POST['buyer_name']) ? wp_unslash($_POST['buyer_name']) : '',
        'buyer_email'     => isset($_POST['buyer_email']) ? wp_unslash($_POST['buyer_email']) : '',
        'recipient_name'  => isset($_POST['recipient_name']) ? wp_unslash($_POST['recipient_name']) : '',
        'recipient_email' => isset($_POST['recipient_email']) ? wp_unslash($_POST['recipient_email']) : '',
        'message'         => isset($_POST['message']) ? wp_unslash($_POST['message']) : '',
        'style'           => isset($_POST['style']) ? absint($_POST['style']) : 0,
        'code'            => isset($_POST['code']) ? sanitize_text_field(wp_unslash($_POST['code'])) : '',
        'expiry'          => isset($_POST['expiry']) ? sanitize_text_field(wp_unslash($_POST['expiry'])) : '',
        'send_email'      => !empty($_POST['send_email']),
        'card_code'       => isset($_POST['card_code']) ? sanitize_text_field(wp_unslash($_POST['card_code'])) : '',
        'card_picture'    => isset($_POST['card_picture']) ? wp_unslash($_POST['card_picture']) : '',
    );
    // phpcs:enable
    return $input;
}

add_action('wp_ajax_wpgv_draw_manual_order', 'wpgv_draw_manual_order');

/** What the browser needs to draw the chosen designed card with the typed texts. Saves nothing. */
function wpgv_draw_manual_order()
{
    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('message' => __('You are not allowed to create orders.', 'gift-voucher')), 403);
    }
    check_ajax_referer('wpgv_create_manual_order');

    global $wpdb;
    $settings = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}giftvouchers_setting WHERE id = %d", 1));
    $input = wpgv_manual_order_posted();
    $card_id = absint($input['source_id']);
    if (!$settings || $input['type'] !== 'cards' || !wpgv_manual_order_is_card($card_id)) {
        wp_send_json_error(array('message' => __('This gift card does not exist or is not published.', 'gift-voucher')));
    }
    $code = trim($input['code']) !== '' ? trim($input['code']) : wpgv_generate_unique_couponcode();
    if (is_wp_error($code)) {
        wp_send_json_error(array('message' => $code->get_error_message()));
    }

    // Cleaned the same way as in wpgv_create_manual_order(): the card must say what the order says.
    $amount = wpgv_normalize_decimal_amount((string) $input['amount']);
    $amount = is_numeric($amount) ? round((float) $amount, 2) : 0;
    $expiry = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($input['expiry'])) ? trim($input['expiry']) : '';
    $drawing = wpgv_get_card_drawing((object) array(
        'buying_for' => $input['buying_for'],
        'from_name'  => sanitize_text_field($input['buyer_name']),
        'to_name'    => $input['buying_for'] === 'yourself' ? '' : sanitize_text_field($input['recipient_name']),
        'amount'     => $amount,
        'couponcode' => $code,
        'message'    => sanitize_textarea_field($input['message']),
        'expiry'     => wpgv_manual_order_expiry($settings, $expiry, $card_id),
    ), $card_id, $settings);
    if ($amount <= 0) {
        $drawing['amount_text'] = ''; // A preview before the value is typed.
    }
    wp_send_json_success($drawing);
}

add_action('admin_post_wpgv_create_manual_order', 'wpgv_handle_manual_order');

function wpgv_handle_manual_order()
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to create orders.', 'gift-voucher'), 403);
    }
    check_admin_referer('wpgv_create_manual_order');

    $input = wpgv_manual_order_posted();
    $result = wpgv_create_manual_order($input);
    $key = 'wpgv_manual_order_' . get_current_user_id();

    if (is_wp_error($result)) {
        // Keep what was typed for one minute so the form can be shown again filled in.
        unset($input['card_code'], $input['card_picture']);
        set_transient($key, array('input' => $input, 'error' => $result->get_error_message()), MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=wpgv-add-order&wpgv_manual_order=error'));
        exit;
    }

    set_transient($key, array('warnings' => $result['warnings']), MINUTE_IN_SECONDS);
    wp_safe_redirect(admin_url('admin.php?page=view-voucher-details&action=view_voucher&voucher_id=' . $result['id'] . '&wpgv_manual_order=created'));
    exit;
}

add_action('admin_notices', 'wpgv_manual_order_notice');

function wpgv_manual_order_notice()
{
    if (!isset($_GET['wpgv_manual_order']) || sanitize_key(wp_unslash($_GET['wpgv_manual_order'])) !== 'created') {
        return;
    }
    $state = get_transient('wpgv_manual_order_' . get_current_user_id());
    delete_transient('wpgv_manual_order_' . get_current_user_id());
    echo '<div class="notice notice-success"><p>' . esc_html__('Order created. The gift card is paid and ready to use.', 'gift-voucher') . '</p></div>';
    foreach ((array) (isset($state['warnings']) ? $state['warnings'] : array()) as $warning) {
        echo '<div class="notice notice-warning"><p>' . esc_html($warning) . '</p></div>';
    }
}
