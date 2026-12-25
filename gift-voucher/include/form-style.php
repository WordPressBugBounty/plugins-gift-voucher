<?php

if (!defined('ABSPATH')) exit;  // Exit if accessed directly

/**
 * Look of the [wpgv_giftvoucher] form: the shop's own colour as CSS custom properties, and the
 * icons of its two-way choices. Same design as the Pro plugin's form (plan/10-gift-voucher-form-ux.md).
 */

/** A six-digit lowercase hex without the #, or '' when the value is not a colour. */
function wpgv_form_hex($color)
{
    $hex = strtolower(ltrim(trim((string) $color), '#'));
    if (strlen($hex) === 3) {
        $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    }
    return preg_match('/^[0-9a-f]{6}$/', $hex) ? $hex : '';
}

/** WCAG 2 relative luminance of a six-digit hex, 0 for black to 1 for white. */
function wpgv_form_luminance($hex)
{
    $channels = array();
    foreach (array(0, 2, 4) as $offset) {
        $c = hexdec(substr($hex, $offset, 2)) / 255;
        $channels[] = $c <= 0.03928 ? $c / 12.92 : pow(($c + 0.055) / 1.055, 2.4);
    }
    return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
}

/** The text colour for a background: white, or dark ink where white would be harder to read. */
function wpgv_form_text_on($background)
{
    $light = wpgv_form_luminance($background);
    $on_white = 1.05 / ($light + 0.05);
    $ink = wpgv_form_luminance('1d2d4b');
    $on_ink = (max($light, $ink) + 0.05) / (min($light, $ink) + 0.05);
    return $on_white >= $on_ink ? 'ffffff' : '1d2d4b';
}

/**
 * "Border & Button colour" of Settings as the form's accent. The stylesheet has a fallback, so a
 * value that is not a colour prints nothing.
 *
 * @param string $selector Where the properties are set.
 * @param string $accent   Hex with or without the #.
 */
function wpgv_form_accent_css($selector, $accent)
{
    $hex = wpgv_form_hex($accent);
    if ($hex === '') {
        return '';
    }
    $rgb = implode(', ', array_map('hexdec', str_split($hex, 2)));
    // On white, a light accent (yellow, mint) cannot be read as text: the dark ink stands in.
    $as_text = 1.05 / (wpgv_form_luminance($hex) + 0.05) >= 4.5 ? $hex : '1d2d4b';
    return '<style>' . $selector . '{--wpgv-accent:#' . $hex . ';--wpgv-accent-rgb:' . $rgb
        . ';--wpgv-accent-contrast:#' . wpgv_form_text_on($hex) . ';--wpgv-accent-text:#' . $as_text . '}</style>';
}

/** Icon in the text's own colour, so a chosen option shows it readable on the accent. */
function wpgv_form_icon($icon)
{
    $shapes = array(
        'gift'     => '<rect x="3" y="8" width="18" height="4" rx="1"/><path d="M12 8v13"/><path d="M19 12v7a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-7"/><path d="M7.5 8a2.5 2.5 0 0 1 0-5C10 3 12 8 12 8s2-5 4.5-5a2.5 2.5 0 0 1 0 5"/>',
        'users'    => '<circle cx="9" cy="7" r="4"/><path d="M3 21v-2a4 4 0 0 1 4-4h4a4 4 0 0 1 4 4v2"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/><path d="M21 21v-2a4 4 0 0 0-3-3.87"/>',
        'envelope' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
        'truck'    => '<path d="M2 5h13v11H2z"/><path d="M15 9h4l3 3v4h-7z"/><circle cx="6.5" cy="17.5" r="2"/><circle cx="17.5" cy="17.5" r="2"/>',
        'zoom'     => '<circle cx="11" cy="11" r="7"/><path d="M21 21l-4.5-4.5M11 8v6M8 11h6"/>',
        'arrow'    => '<path d="M5 12h14M13 6l6 6-6 6"/>',
    );
    return '<svg class="wpgv-option-icon" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $shapes[$icon] . '</svg>';
}
