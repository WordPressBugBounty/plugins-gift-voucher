<?php

if (!defined('ABSPATH')) exit;  // Exit if accessed directly

/**
 * Translations of the texts renamed in 5.0.0.
 *
 * 5.0.0 calls everything a gift card; before, the same thing was also a gift voucher or a gift
 * item. Language files find a translation by its English text, so a shop in another language would
 * fall back to English until its translation is updated. Until then the translation of the old text
 * is shown. A translation of the new text always wins.
 */

/**
 * New English text => the old ones, in the order they are tried.
 *
 * @return array<string,string[]>
 */
function wpgv_renamed_texts()
{
    static $texts = null;
    if (null !== $texts) {
        return $texts;
    }

    $texts = array(
        'Please enter a valid gift card amount.' => array('Please enter a valid voucher amount.'),
        'Gift card updated:' => array('Voucher updated:'),
        'Add Gift Card Image' => array('Add Voucher Image'),
        'Gift Card Templates' => array('Voucher Templates'),
        'View Gift Card Details' => array('View Voucher Details'),
        'Check Gift Card Balance' => array('Check Voucher Balance'),
        'Gift Cards' => array('Gift Vouchers'),
        'PDF Gift Card Viewer' => array('PDF Voucher Viewer'),
        'Gift Card' => array('Gift Voucher'),
        'Gift Card Order' => array('Voucher Order'),
        'Gift Card Orders' => array('Voucher Orders'),
        'No WooCommerce gift card orders yet.' => array('No WooCommerce gift voucher orders yet.'),
        'No purchased gift card codes yet.' => array('No purchased voucher codes yet.'),
        'Delete order #%1$s (gift card %2$s)? This cannot be undone.' => array('Delete order #%1$s (voucher %2$s)? This cannot be undone.'),
        'Delete Gift Card' => array('Delete Voucher'),
        'Copy the gift card code' => array('Copy the voucher code'),
        'Mark gift card %s as used? Its remaining balance is set to 0.' => array('Mark voucher %s as used? Its remaining balance is set to 0.'),
        'Gift card' => array('Voucher', 'Gift voucher'),
        'Gift card does not exist.' => array('Gift Voucher does not exist.'),
        'Gift cards are not available for purchase at the moment. Please check back later.' => array('Gift vouchers are not available for purchase at the moment. Please check back later.'),
        'Add a new gift card, choose the design Image · [wpgv_giftvoucher] and publish it.' => array('Add a new gift card, set its Type to Gift Voucher and publish it.'),
        'Add a template and set it to Active.' => array('Add a voucher template and set it to Active.'),
        'this form has no gift card to offer, so nobody can buy from it.' => array('this form has no gift voucher to offer, so nobody can buy from it.'),
        'Check existing gift cards' => array('Check existing gift vouchers'),
        'Gift Card Value' => array('Voucher Value'),
        '(Min Gift Card Value %s)' => array('(Min Voucher Value %s)'),
        'Choose Gift Card Style' => array('Choose Voucher Style'),
        'Send the gift card to recipient email here' => array('Send the voucher to recipient email here'),
        'Invalid gift card amount supplied.' => array('Invalid voucher amount supplied.'),
        'Gift card amount must be greater than zero.' => array('Voucher amount must be greater than zero.'),
        'Gift card amount must be at least %s.' => array('Voucher amount must be at least %s.'),
        'Gift card amount must not exceed %s.' => array('Voucher amount must not exceed %s.'),
        'Unable to generate a secure gift card code.' => array('Unable to generate a secure voucher code.'),
        'Unable to generate a unique gift card code.' => array('Unable to generate a unique voucher code.'),
        'Please select gift card template' => array('Please select voucher template'),
        'Gift Card Expiry Type' => array('Voucher Expiry Type'),
        'Until Gift Card Expiry Type is set, gift card expiry dates are calculated incorrectly.' => array('Until Voucher Expiry Type is set, voucher expiry dates are calculated incorrectly.'),
        'You are not allowed to redeem gift cards.' => array('You are not allowed to redeem vouchers.'),
        'Invalid gift card ID.' => array('Invalid voucher ID.'),
        'Gift card amount is required.' => array('Voucher amount is required.'),
        'Only paid gift cards can be redeemed.' => array('Only paid vouchers can be redeemed.'),
        'This gift card is already marked as used.' => array('This voucher is already marked as used.'),
        'This gift card has expired and cannot be redeemed.' => array('This voucher has expired and cannot be redeemed.'),
        'This gift card has no remaining balance.' => array('This voucher has no remaining balance.'),
        'Unable to record gift card redemption.' => array('Unable to record voucher redemption.'),
        'This gift card has a zero balance.' => array('This gift voucher has a zero balance.'),
        'Your gift card has expired.' => array('Your voucher has expired.'),
        'Gift card applied successfully.' => array('Gift voucher applied successfully.'),
        'No Gift Card Found!' => array('No Gift Voucher Found!'),
        'Gift card value' => array('Voucher value'),
        'Please enter a gift card value.' => array('Please enter a voucher value.'),
        'The gift card value must be at least %s.' => array('The voucher value must be at least %s.'),
        'The gift card value must not exceed %s.' => array('The voucher value must not exceed %s.'),
        'Gift Card Preview' => array('Voucher Preview'),
        'Gift card not found.' => array('Voucher not found.'),
        'Not a designed gift card order. Use the standard PDF regeneration flow instead.' => array('Not a modern order. Use the standard voucher PDF regeneration flow instead.'),
        'Gift card is not paid.' => array('Voucher is not paid.'),
        'This is not a designed gift card order. Use the standard PDF regeneration flow instead.' => array('This is not a modern gift card order. Use the standard voucher PDF regeneration flow instead.'),
        'This is not a standard gift card order.' => array('This is not a standard voucher order.'),
        'Template id is invalid for standard gift card.' => array('Template id is invalid for standard voucher.'),
        'Elegant Gift Card' => array('Elegant Gift Voucher'),
        'Navy and Gold Gift Card' => array('Navy and Gold Gift Voucher'),
        'Evergreen Gift Card' => array('Evergreen Gift Voucher'),
        'Red Ribbon Gift Card' => array('Red Ribbon Gift Voucher'),
        'Classic Gift Card' => array('Classic Voucher'),
        'This file was created by a newer version of the plugin. Please update the plugin before importing it.' => array('This file was created by a newer version of the plugin. Please update Gift Voucher before importing it.'),
        'Gift card · #%d' => array('Gift voucher · #%d'),
        'Issue a paid gift card without a checkout, for example for a sale at the counter, a present or a refund.' => array('Issue a paid voucher without a checkout, for example for a sale at the counter, a present or a refund.'),
        'Gift card code' => array('Gift voucher code', 'Voucher code'),
        'Email the gift card now' => array('Email the voucher now'),
        'This gift card does not exist.' => array('This gift voucher does not exist.'),
        'Enter a gift card value greater than zero.' => array('Enter a voucher value greater than zero.'),
        'A gift card code must be 6 to 18 digits.' => array('A voucher code must be 6 to 18 digits.'),
        'This gift card code is already in use.' => array('This voucher code is already in use.'),
        'The gift card PDF could not be created. Use Regenerate PDF on the Orders page.' => array('The voucher PDF could not be created. Use Regenerate PDF on the Orders page.'),
        'Order created. The gift card is paid and ready to use.' => array('Order created. The voucher is paid and ready to use.'),
        'Applied gift card codes and server-calculated amounts.' => array('Applied voucher codes and server-calculated amounts.'),
        'Applied gift card code.' => array('Applied voucher code.'),
        'Unable to update this gift card.' => array('Unable to update this voucher.'),
        'The gift card %s does not have enough balance left for this order. Please remove it and try again.' => array('The gift voucher %s does not have enough balance left for this order. Please remove it and try again.'),
        'Gift card %1$s was not debited: the order uses %2$s, the gift card has %3$s left.' => array('Gift voucher %1$s was not debited: the order uses %2$s, the voucher has %3$s left.'),
        'Gift Card:' => array('Gift Voucher:'),
        'Gift Cards:' => array('Gift Vouchers:'),
        'Unable to synchronize the gift card with this order. Please refresh the checkout and try again.' => array('Unable to synchronize the voucher with this order. Please refresh the checkout and try again.'),
        'Gift card redemption is currently unavailable.' => array('Voucher redemption is currently unavailable.'),
        'Gift cards & PDF' => array('Vouchers & PDF'),
        'How gift cards look and what the PDF shows.' => array('How vouchers look and what the PDF shows.'),
        'Gift cards used at the WooCommerce cart and checkout.' => array('Vouchers used at the WooCommerce cart and checkout.'),
        'Stripe gift card metadata is invalid.' => array('Stripe voucher metadata is invalid.'),
        'Stripe gift card order was not found.' => array('Stripe voucher order was not found.'),
        'Legacy Stripe payment does not match the gift card.' => array('Legacy Stripe payment does not match the voucher.'),
        'Stripe Checkout Session does not match the gift card.' => array('Stripe Checkout Session does not match the voucher.'),
        'Stripe PaymentIntent does not match the gift card.' => array('Stripe PaymentIntent does not match the voucher.'),
        'One picture for each gift card style.' => array('One picture for each voucher style.'),
        'Gift Card Details' => array('Gift Voucher Details'),
        'Gift card created' => array('Voucher created'),
        'Gift card balance adjusted' => array('Voucher balance adjusted'),
        'Gift card deactivated' => array('Voucher deactivated'),
        'Gift card reactivated' => array('Voucher reactivated'),
        'Gift card status' => array('Voucher status'),
        'Current gift card status: %s.' => array('Current voucher status: %s.'),
        'Gift card redeemed/debited' => array('Voucher redeemed/debited'),
        'Gift card credited' => array('Voucher credited'),
        'No stored activity rows were found for this gift card yet. Showing current gift card state only.' => array('No stored activity rows were found for this voucher yet. Showing current voucher state only.'),
        'You are not allowed to add gift card notes.' => array('You are not allowed to add voucher notes.'),
        'The gift card is marked as used.' => array('The voucher is marked as used.'),
        'The gift card is used, so its balance does not change.' => array('The voucher is used, so its balance does not change.'),
        'Search by gift card code' => array('Search by Gift voucher code'),
        'Current Gift Card Balance:' => array('Current Voucher Balance:'),
        'This gift card code is invalid or you do not have permission to view it.' => array('This voucher code is invalid or you do not have permission to view it.'),
        'Unused Gift Cards' => array('Unused Gift Vouchers'),
        'Total Unused Gift Card Amount' => array('Total Unused Voucher Amount'),
        'Search by gift card code or email' => array('Search by Gift voucher code or email'),
        'Price' => array('Item Price'),
        'Special Price' => array('Item Special Price'),
        'Number of days. Leave empty to use the Gift Card Expiry Value from Settings.' => array('Number of days. Leave empty to use the Voucher Expiry Value from Settings.'),
        'Gift Cards list' => array('Vouchers list'),
        'Gift Cards list navigation' => array('Vouchers list navigation'),
        'Filter Gift Cards list' => array('Filter Vouchers list'),
        'If enable then customers can redeem their gift cards on WooCommerce checkout' => array('If enable then customers can redeem their vouchers on WooCommerce checkout'),
        'Can customers choose gift card styles?' => array('Can customers choose voucher styles?'),
        'If enable then customers can choose the gift card styles from bottom styles you enabled' => array('If enable then customers can choose the voucher styles from bottom styles you enabled'),
        'Gift Card Style' => array('Voucher Style'),
        'Gift Card Background Color' => array('Voucher Background Color'),
        'Gift Card Text Color' => array('Voucher Text Color'),
        'How many templates show in a row. (Form [wpgv_giftvoucher])' => array('How many templates show in a row. (Gift Voucher Shortcode)'),
        'Minimum Gift Card Value' => array('Minimum Voucher Value'),
        'Maximum Gift Card Value' => array('Maximum Voucher Value'),
        'Add expiry in gift card' => array('Add expiry in voucher'),
        'Select the type of gift card expiration?' => array('Select the type of voucher expiration?'),
        'Gift Card Expiry Value' => array('Voucher Expiry Value'),
        'Hide price from gift card' => array('Hide price from voucher'),
        'Gift Card Terms Note' => array('Voucher Terms Note'),
        'Terms note in gift card order page' => array('Terms note in voucher order page'),
        'Gift card preview button' => array('Voucher preview Button'),
        'If enabled, the preview button will show in the gift card order forms' => array('If enabled, the preview button will show in the voucher booking forms'),
        'When WooCommerce is enabled, show the plugin gift card form on Cart and Checkout. When disabled, customers can redeem gift cards through WooCommerce Coupon code or Add coupons instead.' => array('When WooCommerce is enabled, show the plugin voucher form on Cart and Checkout. When disabled, customers can redeem vouchers through WooCommerce Coupon code or Add coupons instead.'),
        'Left side gift card notice' => array('Left side Voucher notice'),
        'Gift Card Price' => array('Gift Voucher Price'),
        'Gift card amount added.' => array('Voucher amount added.'),
        'Could not add gift card amount.' => array('Could not add voucher amount.'),
        'Invalid gift card style selected.' => array('Invalid voucher style selected.'),
        'This gift card is no longer available.' => array('This voucher is no longer available.'),
        'Have a gift card?' => array('Have a gift voucher?'),
        'Click here to enter your gift card code' => array('Click here to enter your gift voucher code'),
        'This is a preview gift card.' => array('This is a preview voucher.'),
        'Removing gift card…' => array('Removing voucher…'),
        'Applying gift card…' => array('Applying voucher…'),
        'Gift card removed.' => array('Voucher removed.'),
        'Gift card applied.' => array('Voucher applied.'),
        'Apply gift card' => array('Apply voucher'),
        'Applied gift cards' => array('Applied vouchers'),
        'Remove gift card %s' => array('Remove voucher %s'),
        'Gift Card Amount' => array('Gift Voucher Amount'),
    );

    return $texts;
}

// The filters per text domain came with WordPress 5.5.
if (version_compare(get_bloginfo('version'), '5.5', '<')) {
    add_filter('gettext', 'wpgv_translate_renamed_text', 5, 3);
    add_filter('ngettext', 'wpgv_translate_renamed_plural', 5, 5);
} else {
    add_filter('gettext_gift-voucher', 'wpgv_translate_renamed_text', 5, 3);
    add_filter('ngettext_gift-voucher', 'wpgv_translate_renamed_plural', 5, 5);
}

/**
 * @param string $translation Translated text, or the English one when there is no translation.
 * @param string $text        English text.
 * @param string $domain
 * @return string
 */
function wpgv_translate_renamed_text($translation, $text, $domain)
{
    if ('gift-voucher' !== $domain || $translation !== $text) {
        return $translation;
    }

    $renamed = wpgv_renamed_texts();
    if (!isset($renamed[$text])) {
        return $translation;
    }

    foreach ($renamed[$text] as $old) {
        // translate() also runs the gettext filters, so a shop's own snippet for the old text still works.
        $found = translate($old, 'gift-voucher'); // phpcs:ignore WordPress.WP.I18n.LowLevelTranslationFunction, WordPress.WP.I18n.NonSingularStringLiteralText -- the texts above, all in older language files.
        if ($found !== $old) {
            return $found;
        }
    }

    return $translation;
}

/**
 * The one renamed text with a plural: the gift cards in the totals of a WooCommerce order.
 *
 * @param string $translation
 * @param string $single
 * @param string $plural
 * @param int    $number
 * @param string $domain
 * @return string
 */
function wpgv_translate_renamed_plural($translation, $single, $plural, $number, $domain)
{
    if ('gift-voucher' !== $domain || 'Gift Card:' !== $single || ($translation !== $single && $translation !== $plural)) {
        return $translation;
    }

    $found = get_translations_for_domain('gift-voucher')->translate_plural('Gift Voucher:', 'Gift Vouchers:', $number);

    return in_array($found, array('Gift Voucher:', 'Gift Vouchers:'), true) ? $translation : $found;
}

add_filter('load_script_translations', 'wpgv_translate_renamed_script_texts', 10, 3);
/**
 * The same for the texts of the cart and checkout blocks, which are translated in the browser.
 *
 * @param string|false $translations JSON of the language file.
 * @param string|false $file
 * @param string       $handle
 * @return string|false
 */
function wpgv_translate_renamed_script_texts($translations, $file, $handle)
{
    if (!$translations || 'wpgv-blocks-voucher-redemption' !== $handle) {
        return $translations;
    }

    $data = json_decode($translations, true);
    if (empty($data['locale_data']['messages'])) {
        return $translations;
    }

    $messages = &$data['locale_data']['messages'];
    foreach (wpgv_renamed_texts() as $text => $old_texts) {
        foreach ($old_texts as $old) {
            if (empty($messages[$text][0]) && !empty($messages[$old][0])) {
                $messages[$text] = $messages[$old];
            }
        }
    }

    return wp_json_encode($data);
}
