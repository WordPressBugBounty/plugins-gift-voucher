<?php
if (!defined('ABSPATH')) {
    exit;
}
if (!current_user_can('manage_options')) {
    wp_die(esc_html__('You are not allowed to be on this page.', 'gift-voucher'), 403);
}

$wpgv_state = get_transient('wpgv_manual_order_' . get_current_user_id());
$wpgv_old = (isset($_GET['wpgv_manual_order']) && isset($wpgv_state['input'])) ? $wpgv_state['input'] : array();
if (isset($wpgv_state['error'])) {
    delete_transient('wpgv_manual_order_' . get_current_user_id());
}
$wpgv_val = function ($key, $default = '') use ($wpgv_old) {
    return isset($wpgv_old[$key]) ? $wpgv_old[$key] : $default;
};
$wpgv_sources = wpgv_manual_order_sources();
$wpgv_selected = $wpgv_old ? $wpgv_val('type') . ':' . $wpgv_val('source_id') : '';
$wpgv_settings = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT * FROM {$GLOBALS['wpdb']->prefix}giftvouchers_setting WHERE id = %d", 1));
$wpgv_default_expiry = $wpgv_settings ? wpgv_manual_order_expiry($wpgv_settings) : '';
// One card per gift card, with the picture of each PDF style as the order forms choose it.
$wpgv_cards = array();
$wpgv_categories = array();
require_once WPGIFT__PLUGIN_DIR . '/include/wpgv_giftcard_modern_pdf_helpers.php';
foreach ($wpgv_sources as $wpgv_s) {
    $wpgv_designer = 'cards' === $wpgv_s['type'];
    if ('vouchers' === $wpgv_s['type']) {
        $wpgv_template = WPGV_Template_Repository::find_standard($wpgv_s['id']);
        $wpgv_ids = $wpgv_template && $wpgv_template->image_style ? (array) json_decode($wpgv_template->image_style) : array();
        $wpgv_fallback = get_option('wpgv_demoimageurl_voucher');
        $wpgv_post_id = wpgv_find_post_by_legacy_template_id($wpgv_s['id']);
    } elseif ($wpgv_designer) {
        $wpgv_ids = array();
        $wpgv_fallback = wpgv_manual_order_card_image($wpgv_s['id']); // One picture: PDF styles are for the others.
        $wpgv_post_id = $wpgv_s['id'];
    } else {
        $wpgv_ids = array();
        foreach (array(1, 2, 3) as $wpgv_number) {
            $wpgv_ids[] = get_post_meta($wpgv_s['id'], 'style' . $wpgv_number . '_image', true);
        }
        $wpgv_fallback = get_option('wpgv_demoimageurl_item');
        $wpgv_post_id = $wpgv_s['id'];
    }
    /* translators: %d: gift card ID */
    $wpgv_kind = sprintf(__('Gift card · #%d', 'gift-voucher'), $wpgv_s['id']);
    $wpgv_images = array();
    $wpgv_orientation = $wpgv_designer ? wpgv_get_modern_pdf_orientation($wpgv_s['id']) : 'landscape';
    foreach (array(0, 1, 2) as $wpgv_style) {
        // The whole picture: a cropped size would cut the card.
        $wpgv_image = !empty($wpgv_ids[$wpgv_style]) ? wp_get_attachment_image_src((int) $wpgv_ids[$wpgv_style], 'medium_large') : false;
        $wpgv_images[] = $wpgv_image ? $wpgv_image[0] : ($wpgv_fallback ? $wpgv_fallback : WPGIFT__PLUGIN_URL . '/assets/img/demo.png');
        if (0 === $wpgv_style && $wpgv_image && (int) $wpgv_image[2] > (int) $wpgv_image[1]) {
            $wpgv_orientation = 'portrait';
        }
    }
    // Categories live in the first taxonomy once the two card types are merged, in the second before.
    $wpgv_taxonomies = array_filter(array('category_voucher_template', 'wpgv_voucher_category'), 'taxonomy_exists');
    $wpgv_terms = $wpgv_post_id ? wp_get_object_terms($wpgv_post_id, $wpgv_taxonomies) : array();
    $wpgv_term_ids = array();
    foreach (is_array($wpgv_terms) ? $wpgv_terms : array() as $wpgv_term) {
        $wpgv_term_ids[] = (int) $wpgv_term->term_id;
        $wpgv_categories[(int) $wpgv_term->term_id] = $wpgv_term->name;
    }
    $wpgv_cards[] = array(
        'value'       => $wpgv_s['type'] . ':' . $wpgv_s['id'],
        'title'       => '' !== trim($wpgv_s['title']) ? $wpgv_s['title'] : $wpgv_kind,
        'kind'        => $wpgv_kind,
        'price'       => $wpgv_s['price'],
        'images'      => array_map('esc_url_raw', $wpgv_images),
        'orientation' => $wpgv_orientation,
        'categories'  => $wpgv_term_ids,
        'expiry'      => $wpgv_designer && $wpgv_settings ? wpgv_manual_order_expiry($wpgv_settings, '', $wpgv_s['id']) : '',
    );
}
asort($wpgv_categories, SORT_NATURAL | SORT_FLAG_CASE);
$wpgv_orientations = array_count_values(array_column($wpgv_cards, 'orientation'));
$wpgv_filters = count($wpgv_cards) > 8;
$wpgv_currency = $wpgv_settings ? $wpgv_settings->currency : '';
$wpgv_currency_side = $wpgv_settings && 'Left' === $wpgv_settings->currency_position ? 'left' : 'right';
$wpgv_required = '<span class="wpgv-mo__req" aria-hidden="true">*</span>';
$wpgv_optional = '<span class="wpgv-mo__optional">' . esc_html__('optional', 'gift-voucher') . '</span>';
?>
<div class="wrap wpgv-mo">
    <div class="wpgv-mo__head">
        <h1 class="wpgv-mo__title"><?php esc_html_e('Add Order', 'gift-voucher'); ?></h1>
        <p class="wpgv-mo__intro"><?php esc_html_e('Issue a paid gift card without a checkout, for example for a sale at the counter, a present or a refund.', 'gift-voucher'); ?></p>
    </div>
    <hr class="wp-header-end">

    <?php if (isset($wpgv_state['error'])) : ?>
        <div class="notice notice-error"><p><?php echo esc_html($wpgv_state['error']); ?></p></div>
    <?php endif; ?>

    <?php if (!$wpgv_sources) : ?>
        <div class="notice notice-warning"><p><?php esc_html_e('Create a gift card first.', 'gift-voucher'); ?></p></div>
    <?php else : ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="wpgv-manual-order" class="wpgv-mo__grid" data-currency="<?php echo esc_attr($wpgv_currency); ?>" data-currency-side="<?php echo esc_attr($wpgv_currency_side); ?>" data-number-format="<?php echo esc_attr(get_option('wpgv_select_number_format')); ?>">
        <input type="hidden" name="action" value="wpgv_create_manual_order">
        <?php wp_nonce_field('wpgv_create_manual_order'); ?>
        <?php // Filled in by admin-add-order.js for a designed card: the browser draws it. ?>
        <input type="hidden" name="card_code" value="">
        <input type="hidden" name="card_picture" value="">
        <?php // phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- $wpgv_required and $wpgv_optional are built from fixed HTML above. ?>
        <div class="wpgv-mo__main">
            <section class="wpgv-mo__panel" aria-labelledby="wpgv-mo-card-title">
                <h2 id="wpgv-mo-card-title"><span class="wpgv-mo__num">1</span><?php esc_html_e('Gift Card', 'gift-voucher'); ?></h2>
                <?php // Posted. Without JavaScript this is the field; admin-add-order.js puts the cards in its place. ?>
                <div class="wpgv-mo__field wpgv-mo__source">
                    <label for="wpgv_manual_source"><?php esc_html_e('Gift card', 'gift-voucher'); ?> <?php echo $wpgv_required; ?></label>
                    <select name="source" id="wpgv_manual_source" required>
                        <option value=""><?php esc_html_e('Choose…', 'gift-voucher'); ?></option>
                        <?php foreach ($wpgv_sources as $wpgv_s) : $wpgv_key = $wpgv_s['type'] . ':' . $wpgv_s['id']; ?>
                            <option value="<?php echo esc_attr($wpgv_key); ?>" data-price="<?php echo esc_attr(null === $wpgv_s['price'] ? '' : $wpgv_s['price']); ?>" <?php selected($wpgv_selected, $wpgv_key); ?>><?php echo esc_html($wpgv_s['title']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="wpgv-mo__picker" hidden>
                    <?php if ($wpgv_filters) : ?>
                        <div class="wpgv-mo__filters">
                            <span class="wpgv-mo__search">
                                <span class="dashicons dashicons-search" aria-hidden="true"></span>
                                <input type="search" data-wpgv-filter="search" autocomplete="off" placeholder="<?php esc_attr_e('Search by name or ID', 'gift-voucher'); ?>" aria-label="<?php esc_attr_e('Search by name or ID', 'gift-voucher'); ?>">
                            </span>
                            <?php if (count($wpgv_orientations) > 1) : ?>
                                <span class="wpgv-mo__orientation" role="group" aria-label="<?php esc_attr_e('Orientation', 'gift-voucher'); ?>">
                                    <button type="button" data-wpgv-orientation="landscape"><i class="wpgv-mo__shape" aria-hidden="true"></i><?php esc_html_e('Landscape', 'gift-voucher'); ?> <span><?php echo (int) $wpgv_orientations['landscape']; ?></span></button>
                                    <button type="button" data-wpgv-orientation="portrait"><i class="wpgv-mo__shape wpgv-mo__shape--portrait" aria-hidden="true"></i><?php esc_html_e('Portrait', 'gift-voucher'); ?> <span><?php echo (int) $wpgv_orientations['portrait']; ?></span></button>
                                    <button type="button" data-wpgv-orientation=""><?php esc_html_e('All', 'gift-voucher'); ?> <span><?php echo count($wpgv_cards); ?></span></button>
                                </span>
                            <?php endif; ?>
                            <?php if ($wpgv_categories) : ?>
                                <select data-wpgv-filter="category" aria-label="<?php esc_attr_e('Category', 'gift-voucher'); ?>">
                                    <option value=""><?php esc_html_e('All categories', 'gift-voucher'); ?></option>
                                    <?php foreach ($wpgv_categories as $wpgv_term_id => $wpgv_term_name) : ?>
                                        <option value="<?php echo (int) $wpgv_term_id; ?>"><?php echo esc_html($wpgv_term_name); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php endif; ?>
                            <span class="wpgv-mo__count" data-wpgv-card-count aria-live="polite"></span>
                        </div>
                    <?php endif; ?>
                    <div class="wpgv-mo__cards" role="radiogroup" aria-labelledby="wpgv-mo-card-title">
                        <?php foreach ($wpgv_cards as $wpgv_card) : ?>
                            <label class="wpgv-mo__card" title="<?php echo esc_attr($wpgv_card['title']); ?>" data-orientation="<?php echo esc_attr($wpgv_card['orientation']); ?>" data-categories="<?php echo esc_attr(implode(',', $wpgv_card['categories'])); ?>">
                                <?php // form="" keeps the radio out of the form: it groups the cards and is never posted. ?>
                                <input type="radio" form="" name="wpgv-mo-card" value="<?php echo esc_attr($wpgv_card['value']); ?>" data-title="<?php echo esc_attr($wpgv_card['title']); ?>" data-kind="<?php echo esc_attr($wpgv_card['kind']); ?>" data-price="<?php echo esc_attr(null === $wpgv_card['price'] ? '' : $wpgv_card['price']); ?>" data-images="<?php echo esc_attr(wp_json_encode($wpgv_card['images'])); ?>" data-expiry="<?php echo esc_attr($wpgv_card['expiry']); ?>">
                                <span class="wpgv-mo__card-image">
                                    <span class="wpgv-mo__backdrop" aria-hidden="true" style="background-image:url('<?php echo esc_url($wpgv_card['images'][0]); ?>')"></span>
                                    <img src="<?php echo esc_url($wpgv_card['images'][0]); ?>" alt="" loading="lazy" decoding="async">
                                    <button type="button" class="wpgv-mo__zoom" aria-label="<?php esc_attr_e('View larger', 'gift-voucher'); ?>"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.5-4.5M11 8v6M8 11h6"/></svg></button>
                                </span>
                                <span class="wpgv-mo__card-title"><?php echo esc_html($wpgv_card['title']); ?></span>
                                <span class="wpgv-mo__card-meta">
                                    <span class="wpgv-mo__card-kind"><?php echo esc_html($wpgv_card['kind']); ?></span>
                                    <?php if (null !== $wpgv_card['price']) : ?>
                                        <span class="wpgv-mo__card-price" data-wpgv-card-price="<?php echo esc_attr($wpgv_card['price']); ?>"></span>
                                    <?php endif; ?>
                                </span>
                                <span class="wpgv-mo__tick dashicons dashicons-yes" aria-hidden="true"></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="wpgv-mo__no-cards" hidden>
                        <strong><?php esc_html_e('No cards match', 'gift-voucher'); ?></strong>
                        <button type="button" class="button-link" data-wpgv-other-orientation hidden></button>
                        <button type="button" class="button-link" data-wpgv-clear-filters><?php esc_html_e('Clear filters', 'gift-voucher'); ?></button>
                    </div>
                    <p class="wpgv-mo__error" data-wpgv-card-error hidden><?php esc_html_e('Choose a card.', 'gift-voucher'); ?></p>
                </div>
            </section>

            <section class="wpgv-mo__panel" aria-labelledby="wpgv-mo-people-title">
                <h2 id="wpgv-mo-people-title"><span class="wpgv-mo__num">2</span><?php esc_html_e('Buyer & recipient', 'gift-voucher'); ?></h2>
                <div class="wpgv-mo__segmented" role="radiogroup" aria-label="<?php esc_attr_e('For', 'gift-voucher'); ?>">
                    <label><input type="radio" name="buying_for" value="someone_else" <?php checked($wpgv_val('buying_for', 'someone_else'), 'someone_else'); ?>><span><?php esc_html_e('For someone else', 'gift-voucher'); ?></span></label>
                    <label><input type="radio" name="buying_for" value="yourself" <?php checked($wpgv_val('buying_for'), 'yourself'); ?>><span><?php esc_html_e('For the buyer', 'gift-voucher'); ?></span></label>
                </div>
                <div class="wpgv-mo__fields">
                    <div class="wpgv-mo__field wpgv-mo__field--wide"><h3 class="wpgv-mo__sub"><?php esc_html_e('Buyer', 'gift-voucher'); ?></h3></div>
                    <div class="wpgv-mo__field">
                        <label for="wpgv_manual_buyer_name"><?php esc_html_e('Buyer name', 'gift-voucher'); ?> <?php echo $wpgv_required; ?></label>
                        <input type="text" name="buyer_name" id="wpgv_manual_buyer_name" value="<?php echo esc_attr($wpgv_val('buyer_name')); ?>" autocomplete="off" required>
                    </div>
                    <div class="wpgv-mo__field">
                        <label for="wpgv_manual_buyer_email"><?php esc_html_e('Buyer email', 'gift-voucher'); ?> <?php echo $wpgv_required; ?></label>
                        <input type="email" name="buyer_email" id="wpgv_manual_buyer_email" value="<?php echo esc_attr($wpgv_val('buyer_email')); ?>" autocomplete="off" required>
                    </div>
                    <div class="wpgv-mo__field wpgv-mo__field--wide wpgv-manual-recipient"><h3 class="wpgv-mo__sub"><?php esc_html_e('Recipient', 'gift-voucher'); ?></h3></div>
                    <div class="wpgv-mo__field wpgv-manual-recipient">
                        <label for="wpgv_manual_recipient_name"><?php esc_html_e('Recipient name', 'gift-voucher'); ?> <?php echo $wpgv_required; ?></label>
                        <input type="text" name="recipient_name" id="wpgv_manual_recipient_name" value="<?php echo esc_attr($wpgv_val('recipient_name')); ?>" autocomplete="off">
                    </div>
                    <div class="wpgv-mo__field wpgv-manual-recipient">
                        <label for="wpgv_manual_recipient_email"><?php esc_html_e('Recipient email', 'gift-voucher'); ?> <?php echo $wpgv_required; ?></label>
                        <input type="email" name="recipient_email" id="wpgv_manual_recipient_email" value="<?php echo esc_attr($wpgv_val('recipient_email')); ?>" autocomplete="off">
                    </div>
                    <div class="wpgv-mo__field wpgv-mo__field--wide">
                        <label for="wpgv_manual_message"><?php esc_html_e('Personal message', 'gift-voucher'); ?> <?php echo $wpgv_optional; ?></label>
                        <textarea name="message" id="wpgv_manual_message" rows="3" maxlength="250"><?php echo esc_textarea($wpgv_val('message')); ?></textarea>
                        <span class="wpgv-mo__counter"><span data-wpgv-count>0</span> / 250</span>
                    </div>
                </div>
            </section>

            <section class="wpgv-mo__panel" aria-labelledby="wpgv-mo-value-title">
                <h2 id="wpgv-mo-value-title"><span class="wpgv-mo__num">3</span><?php esc_html_e('Value & details', 'gift-voucher'); ?></h2>
                <div class="wpgv-mo__fields">
                    <div class="wpgv-mo__field">
                        <label for="wpgv_manual_amount"><?php esc_html_e('Gift card value', 'gift-voucher'); ?> <?php echo $wpgv_required; ?></label>
                        <div class="wpgv-mo__money wpgv-mo__money--<?php echo esc_attr($wpgv_currency_side); ?>">
                            <span class="wpgv-mo__currency"><?php echo esc_html($wpgv_currency); ?></span>
                            <input type="number" step="0.01" min="0.01" name="amount" id="wpgv_manual_amount" value="<?php echo esc_attr($wpgv_val('amount')); ?>" required inputmode="decimal">
                        </div>
                        <span class="description"><?php esc_html_e('Filled in from a gift card with a price. You can change it.', 'gift-voucher'); ?></span>
                    </div>
                    <div class="wpgv-mo__field">
                        <label for="wpgv_manual_expiry"><?php esc_html_e('Expiry date', 'gift-voucher'); ?> <?php echo $wpgv_optional; ?></label>
                        <input type="date" name="expiry" id="wpgv_manual_expiry" value="<?php echo esc_attr($wpgv_val('expiry')); ?>">
                        <span class="description"><?php esc_html_e('Leave empty to use the expiry from Settings.', 'gift-voucher'); ?><?php echo '' !== $wpgv_default_expiry ? ' (<span data-wpgv-default-expiry>' . esc_html($wpgv_default_expiry) . '</span>)' : ''; ?></span>
                    </div>
                    <div class="wpgv-mo__field">
                        <label for="wpgv_manual_style"><?php esc_html_e('PDF style', 'gift-voucher'); ?></label>
                        <select name="style" id="wpgv_manual_style">
                            <?php foreach (array(0, 1, 2) as $wpgv_style) : ?>
                                <option value="<?php echo esc_attr($wpgv_style); ?>" <?php selected((int) $wpgv_val('style', 0), $wpgv_style); ?>><?php echo esc_html(sprintf(/* translators: %d: voucher style number, 1 to 3 */ __('Style %d', 'gift-voucher'), $wpgv_style + 1)); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="wpgv-mo__field">
                        <label for="wpgv_manual_code"><?php esc_html_e('Gift card code', 'gift-voucher'); ?> <?php echo $wpgv_optional; ?></label>
                        <input type="text" inputmode="numeric" pattern="[0-9]{6,18}" title="<?php esc_attr_e('6 to 18 digits', 'gift-voucher'); ?>" name="code" id="wpgv_manual_code" value="<?php echo esc_attr($wpgv_val('code')); ?>" autocomplete="off">
                        <span class="description"><?php esc_html_e('Leave empty to create a code. Your own code must be 6 to 18 digits.', 'gift-voucher'); ?></span>
                    </div>
                </div>
            </section>
        </div>
        <?php // phpcs:enable ?>

        <aside class="wpgv-mo__side">
            <div class="wpgv-mo__panel wpgv-mo__summary">
                <h2><?php esc_html_e('Summary', 'gift-voucher'); ?></h2>
                <?php // Filled in by admin-add-order.js; not shown without it. ?>
                <div data-wpgv-summary hidden>
                    <div class="wpgv-mo__summary-card is-empty">
                        <div class="wpgv-mo__summary-preview">
                            <span class="wpgv-mo__backdrop" aria-hidden="true"></span>
                            <img alt="" hidden>
                            <button type="button" class="wpgv-mo__summary-empty" data-wpgv-goto-card>
                                <strong><?php esc_html_e('No card chosen', 'gift-voucher'); ?></strong>
                                <span><?php esc_html_e('Choose a card in step 1', 'gift-voucher'); ?></span>
                            </button>
                        </div>
                        <div class="wpgv-mo__summary-info" hidden>
                            <div class="wpgv-mo__summary-head">
                                <strong data-wpgv-sum="title"></strong>
                                <button type="button" class="button-link wpgv-mo__summary-change" data-wpgv-goto-card><?php esc_html_e('Change', 'gift-voucher'); ?></button>
                            </div>
                            <span class="wpgv-mo__card-kind" data-wpgv-sum="kind"></span>
                            <span class="wpgv-mo__summary-line" data-wpgv-sum="price"></span>
                            <span class="wpgv-mo__summary-line" data-wpgv-sum="people"></span>
                            <button type="button" class="button wpgv-mo__preview" data-wpgv-preview hidden><?php esc_html_e('Preview gift card', 'gift-voucher'); ?></button>
                        </div>
                    </div>
                    <dl class="wpgv-mo__lines">
                        <div><dt><?php esc_html_e('Gift card code', 'gift-voucher'); ?></dt><dd data-wpgv-sum="code" data-empty="<?php esc_attr_e('Automatic', 'gift-voucher'); ?>"></dd></div>
                        <div><dt><?php esc_html_e('Expiry date', 'gift-voucher'); ?></dt><dd data-wpgv-sum="expiry" data-empty="<?php echo esc_attr($wpgv_default_expiry); ?>"></dd></div>
                        <div class="wpgv-mo__total"><dt><?php esc_html_e('Total', 'gift-voucher'); ?></dt><dd data-wpgv-sum="total"></dd></div>
                    </dl>
                </div>
                <p class="wpgv-mo__paid"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> <?php esc_html_e('Recorded as paid by admin', 'gift-voucher'); ?></p>
                <label class="wpgv-mo__send">
                    <input type="checkbox" name="send_email" id="wpgv_manual_send_email" value="1" <?php checked(!$wpgv_old || !empty($wpgv_old['send_email'])); ?>>
                    <span>
                        <strong><?php esc_html_e('Email the gift card now', 'gift-voucher'); ?></strong>
                        <span class="description"><?php esc_html_e('Sent to the recipient, the buyer and the shop, as after an online order.', 'gift-voucher'); ?></span>
                    </span>
                </label>
                <button type="submit" class="button button-primary wpgv-mo__submit" id="wpgv_manual_submit"><?php esc_html_e('Create paid order', 'gift-voucher'); ?></button>
            </div>
        </aside>
    </form>
    <?php endif; ?>
</div>
