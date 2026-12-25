<?php

if (!defined('ABSPATH')) exit;  // Exit if accessed directly

/**
 * Admin list screen for the unified post type.
 *
 * One post type now holds gift items, gift cards and standard templates, so the
 * list needs a way to narrow down to one kind and a column showing which is
 * which. See upgrade/01-hop-nhat-item-card-template.md section 4.5.
 */

/**
 * Name of the design per kind, as in Gift Cards Pro.
 *
 * Every kind is a gift card. A designed card is drawn by the plugin; the other two print the
 * shop's own picture and differ only in the order form that sells them.
 *
 * @return array<string,string>
 */
function wpgv_kind_labels()
{
    return array(
        'card'     => __('Designer', 'gift-voucher'),
        'template' => __('Image', 'gift-voucher'),
        'item'     => __('Image', 'gift-voucher'),
    );
}

add_action('restrict_manage_posts', 'wpgv_kind_filter_dropdown');
/**
 * Render the kind dropdown above the list table.
 *
 * @param string $post_type
 * @return void
 */
function wpgv_kind_filter_dropdown($post_type)
{
    if ($post_type !== 'voucher_template') {
        return;
    }

    $current = isset($_GET['wpgv_kind']) ? sanitize_text_field(wp_unslash($_GET['wpgv_kind'])) : '';

    echo '<label class="screen-reader-text" for="wpgv-filter-kind">' . esc_html__('Filter by design', 'gift-voucher') . '</label>';
    echo '<select name="wpgv_kind" id="wpgv-filter-kind"><option value="">'
        . esc_html__('All designs', 'gift-voucher') . '</option>';

    // "Image" is two kinds. An old link to one of them stays on that one.
    $image = in_array($current, array('item', 'template'), true) ? $current : 'image';
    foreach (array('card' => __('Designer', 'gift-voucher'), $image => __('Image', 'gift-voucher')) as $value => $label) {
        printf(
            '<option value="%s"%s>%s</option>',
            esc_attr($value),
            selected($current, $value, false),
            esc_html($label)
        );
    }

    echo '</select>';
}

add_action('pre_get_posts', 'wpgv_kind_filter_query');
/**
 * Narrow the list query to one kind.
 *
 * An unrecognised value is ignored rather than applied, so a mistyped URL shows
 * the full list instead of an empty one that reads like data loss.
 *
 * @param WP_Query $query
 * @return void
 */
function wpgv_kind_filter_query($query)
{
    if (!$query->is_main_query() || $query->get('post_type') !== 'voucher_template') {
        return;
    }

    if (empty($_GET['wpgv_kind'])) {
        return;
    }

    $kind = sanitize_text_field(wp_unslash($_GET['wpgv_kind']));
    $kinds = 'image' === $kind ? array('template', 'item') : array($kind);
    if (array_diff($kinds, wpgv_valid_kinds())) {
        return;
    }

    $query->set('meta_query', array(
        array('key' => WPGV_KIND_META, 'value' => $kinds, 'compare' => 'IN'),
    ));
}

add_filter('manage_voucher_template_posts_columns', 'wpgv_kind_column');
/**
 * Add the picture before the title, and design, price and status after it.
 *
 * @param array $columns
 * @return array
 */
function wpgv_kind_column($columns)
{
    $out = array();
    foreach ($columns as $key => $label) {
        if ('title' === $key) {
            $out['wpgv_picture'] = __('Picture', 'gift-voucher');
        }
        $out[$key] = $label;
        if ('title' === $key) {
            $out['wpgv_kind']   = __('Design', 'gift-voucher');
            $out['wpgv_price']  = __('Price', 'gift-voucher');
            $out['wpgv_status'] = __('Status', 'gift-voucher');
        }
    }

    return $out;
}

add_action('manage_voucher_template_posts_custom_column', 'wpgv_kind_column_content', 10, 2);
/**
 * Print the Design cell.
 *
 * @param string $column
 * @param int    $post_id
 * @return void
 */
function wpgv_kind_column_content($column, $post_id)
{
    if ($column !== 'wpgv_kind') {
        return;
    }

    $kind = wpgv_get_kind($post_id);
    if ($kind === '') {
        echo '&mdash;';
        return;
    }

    $labels = wpgv_kind_labels();
    echo esc_html(isset($labels[$kind]) ? $labels[$kind] : $kind);
}

add_action('manage_voucher_template_posts_custom_column', 'wpgv_card_column_content', 10, 2);
/**
 * Print the Picture, Price and Status cells.
 *
 * @param string $column
 * @param int    $post_id
 * @return void
 */
function wpgv_card_column_content($column, $post_id)
{
    if ('wpgv_picture' === $column) {
        $picture = wpgv_get_card_picture($post_id);
        printf('<img class="wpgv-gc-picture%s" src="%s" alt="" loading="lazy">', $picture['is_default'] ? ' is-default' : '', esc_url($picture['url']));
        if ($picture['is_default']) {
            echo '<span class="wpgv-gc-picture__tag">' . esc_html__('Default image', 'gift-voucher') . '</span>';
        }
    } elseif ('wpgv_price' === $column) {
        // The buyer sets the amount of a designed card, and of any other card without a price.
        if ('card' === wpgv_get_kind($post_id) || wpgv_item_is_open_price($post_id)) {
            echo '<span class="wpgv-gc-muted">' . esc_html__('Any amount', 'gift-voucher') . '</span>';
            return;
        }
        echo esc_html(wpgv_price_format((string) wpgv_item_meta($post_id, 'price')));
        $special = wpgv_normalize_decimal_amount(wpgv_item_meta($post_id, 'special_price'));
        if (null !== $special && $special > 0) {
            /* translators: %s: the reduced price of the gift card */
            echo '<span class="wpgv-gc-special">' . esc_html(sprintf(__('Special: %s', 'gift-voucher'), wpgv_price_format((string) wpgv_item_meta($post_id, 'special_price')))) . '</span>';
        }
    } elseif ('wpgv_status' === $column) {
        $active = wpgv_card_is_active($post_id);
        printf(
            '<span class="wpgv-gc-status %s">%s</span>',
            $active ? 'is-active' : 'is-inactive',
            $active ? esc_html__('Active', 'gift-voucher') : esc_html__('Inactive', 'gift-voucher')
        );
    }
}

/**
 * Whether buyers can see a gift card: published, and for a designed card also set to Active.
 *
 * @param int $post_id
 * @return bool
 */
function wpgv_card_is_active($post_id)
{
    if ('publish' !== get_post_status($post_id)) {
        return false;
    }

    // Upper or lower case does not matter here, as in the query of the order form.
    return 'card' !== wpgv_get_kind($post_id)
        || 'active' === strtolower((string) get_post_meta($post_id, 'wpgv_customize_template_status', true));
}

/**
 * Attachment ids of the pictures of a gift card, one per style.
 *
 * @param int $post_id
 * @return int[]
 */
function wpgv_get_card_picture_ids($post_id)
{
    $kind = wpgv_get_kind($post_id);
    if ('template' === $kind) {
        $ids = json_decode((string) get_post_meta($post_id, '_wpgv_legacy_image_style', true), true);
        return is_array($ids) ? array_map('intval', $ids) : array();
    }
    if ('item' !== $kind) {
        return array();
    }

    return array(
        (int) wpgv_item_meta($post_id, 'style1_image'),
        (int) wpgv_item_meta($post_id, 'style2_image'),
        (int) wpgv_item_meta($post_id, 'style3_image'),
    );
}

/**
 * The picture that stands for a gift card in the list.
 *
 * @param int $post_id
 * @return array{url:string,is_default:bool} is_default: the card has no picture, so buyers get the shop's sample image.
 */
function wpgv_get_card_picture($post_id)
{
    $design = 'card' === wpgv_get_kind($post_id) ? (string) get_post_meta($post_id, 'wpgv_customize_template_template-style', true) : '';
    if ('' !== $design) {
        return array('url' => WPGIFT__PLUGIN_URL . '/assets/img/templates/png/' . rawurlencode($design), 'is_default' => false);
    }

    foreach (array_filter(wpgv_get_card_picture_ids($post_id)) as $id) {
        $url = wp_get_attachment_image_url($id, 'medium');
        if ($url) {
            return array('url' => $url, 'is_default' => false);
        }
    }

    $sample = (string) get_option('wpgv_demoimageurl');

    return array('url' => '' !== $sample ? $sample : WPGIFT__PLUGIN_URL . '/assets/img/demo.png', 'is_default' => true);
}

add_filter('the_posts', 'wpgv_prime_card_pictures', 10, 2);
/**
 * Load the pictures of the whole list in one query instead of two per row.
 *
 * @param WP_Post[] $posts
 * @param WP_Query  $query
 * @return WP_Post[]
 */
function wpgv_prime_card_pictures($posts, $query)
{
    if (!is_admin() || !$query->is_main_query() || 'voucher_template' !== $query->get('post_type')) {
        return $posts;
    }

    $ids = array();
    foreach ($posts as $post) {
        if ($post instanceof WP_Post) {
            $ids = array_merge($ids, wpgv_get_card_picture_ids($post->ID));
        }
    }
    $ids = array_unique(array_filter($ids));
    if ($ids) {
        _prime_post_caches($ids, false, true);
    }

    return $posts;
}

/**
 * Whether this is the list, edit or category screen of the gift cards.
 *
 * @return bool
 */
function wpgv_is_gift_card_screen()
{
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;

    return $screen
        && in_array($screen->base, array('edit', 'post', 'edit-tags', 'term'), true)
        && (in_array($screen->post_type, array('voucher_template', 'wpgv_voucher_product'), true)
            || in_array($screen->taxonomy, array('category_voucher_template', 'wpgv_voucher_category'), true));
}

add_filter('admin_body_class', 'wpgv_gift_card_body_class');
/**
 * Mark these screens, so their styles touch no other post type.
 *
 * @param string $classes
 * @return string
 */
function wpgv_gift_card_body_class($classes)
{
    return wpgv_is_gift_card_screen() ? $classes . ' wpgv-gc-screen' : $classes;
}

/**
 * Description, prices and pictures of a gift card that is sold with uploaded pictures.
 *
 * Gift items and standard gift vouchers have the same fields under other names, because both boxes
 * are on the same screen. Each box keeps its own nonce and its own save function.
 *
 * @param array{prefix:string,description:string,price:string,special_price:string,images:array<string,string>,labels:array<string,string>,min?:string} $fields
 *        prefix: before the names description, price and special_price. images: field name => attachment id, Style 1 to 3.
 * @return void
 */
function wpgv_render_picture_card_fields($fields)
{
    $prefix = $fields['prefix'];
    $min = isset($fields['min']) ? ' min="' . esc_attr($fields['min']) . '"' : '';
    ?>
    <div class="wpgv-gc-fields">
        <div class="wpgv-gc-field wpgv-gc-field--wide">
            <label for="<?php echo esc_attr($prefix . 'description'); ?>"><?php esc_html_e('Description', 'gift-voucher'); ?></label>
            <textarea name="<?php echo esc_attr($prefix . 'description'); ?>" id="<?php echo esc_attr($prefix . 'description'); ?>" class="widefat" rows="3"><?php echo esc_textarea($fields['description']); ?></textarea>
            <p class="description"><?php esc_html_e('Recommended: up to 20 words.', 'gift-voucher'); ?></p>
        </div>
        <div class="wpgv-gc-field">
            <label for="<?php echo esc_attr($prefix . 'price'); ?>"><?php echo esc_html($fields['labels']['price']); ?></label>
            <input type="number" name="<?php echo esc_attr($prefix . 'price'); ?>" id="<?php echo esc_attr($prefix . 'price'); ?>" class="widefat" value="<?php echo esc_attr($fields['price']); ?>" step=".01"<?php echo $min; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>>
            <p class="description"><?php esc_html_e('Leave empty to let customers enter their own amount. Special Price is then ignored.', 'gift-voucher'); ?></p>
        </div>
        <div class="wpgv-gc-field">
            <label for="<?php echo esc_attr($prefix . 'special_price'); ?>"><?php echo esc_html($fields['labels']['special_price']); ?></label>
            <input type="number" name="<?php echo esc_attr($prefix . 'special_price'); ?>" id="<?php echo esc_attr($prefix . 'special_price'); ?>" class="widefat" value="<?php echo esc_attr($fields['special_price']); ?>" step=".01"<?php echo $min; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>>
        </div>
        <fieldset class="wpgv-gc-field wpgv-gc-field--wide">
            <legend><?php esc_html_e('Pictures', 'gift-voucher'); ?></legend>
            <p class="description"><?php esc_html_e('One picture for each gift card style.', 'gift-voucher'); ?> <?php esc_html_e('Supported formats: JPG, PNG only.', 'gift-voucher'); ?></p>
            <div class="wpgv-gc-images">
                <?php
                $sizes = array('1000px x 760px', '1000px x 1500px', '1000px x 750px');
                $number = 0;
                foreach ($fields['images'] as $name => $id) :
                    $url = $id ? (string) wp_get_attachment_image_url((int) $id, 'medium') : '';
                    ?>
                    <div class="wpgv-gc-image">
                        <p class="wpgv-gc-image__title">
                            <?php
                            /* translators: %d: number of the voucher style */
                            echo esc_html(sprintf(__('Style %d', 'gift-voucher'), $number + 1));
                            ?>
                            <span>
                                <?php
                                /* translators: %s: size of the picture */
                                echo esc_html(sprintf(__('Recommended: %s', 'gift-voucher'), $sizes[$number]));
                                ?>
                            </span>
                        </p>
                        <div class="wpgv-gc-image__preview">
                            <img src="<?php echo esc_url($url); ?>" alt=""<?php echo '' === $url ? ' hidden' : ''; ?>>
                            <span class="dashicons dashicons-format-image" aria-hidden="true"></span>
                        </div>
                        <input type="hidden" class="wpgv-gc-image__id" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($id); ?>">
                        <button type="button" class="button wpgv-gc-image__pick"><?php esc_html_e('Upload Image', 'gift-voucher'); ?></button>
                        <button type="button" class="button-link button-link-delete wpgv-gc-image__clear"<?php echo $id ? '' : ' hidden'; ?>><?php esc_html_e('Remove Image', 'gift-voucher'); ?></button>
                    </div>
                    <?php
                    $number++;
                endforeach;
                ?>
            </div>
        </fieldset>
    </div>
    <?php
}
