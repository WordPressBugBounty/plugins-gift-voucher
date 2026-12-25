<?php

if (!defined('ABSPATH')) exit;  // Exit if accessed directly

// Register WPGV Item Post Type
function wpgv_voucher_product_function()
{

	$labels = array(
		'name'                  => __('Gift Cards',  'gift-voucher'),
		'singular_name'         => __('Gift Card',  'gift-voucher'),
		'menu_name'             => __('Gift Cards', 'gift-voucher'),
		'name_admin_bar'        => __('Gift Card', 'gift-voucher'),
		'archives'              => __('Gift Card Archives', 'gift-voucher'),
		'attributes'            => __('Gift Card Attributes', 'gift-voucher'),
		'parent_item_colon'     => __('Parent Gift Card:', 'gift-voucher'),
		'all_items'             => __('All Gift Cards', 'gift-voucher'),
		'add_new_item'          => __('Add New Gift Card', 'gift-voucher'),
		'add_new'               => __('Add New Gift Card', 'gift-voucher'),
		'new_item'              => __('New Gift Card', 'gift-voucher'),
		'edit_item'             => __('Edit Gift Card', 'gift-voucher'),
		'update_item'           => __('Update Gift Card', 'gift-voucher'),
		'view_item'             => __('View Gift Card', 'gift-voucher'),
		'view_items'            => __('View Gift Cards', 'gift-voucher'),
		'search_items'          => __('Search Gift Cards', 'gift-voucher'),
		'not_found'             => __('Not found', 'gift-voucher'),
		'not_found_in_trash'    => __('Not found in Trash', 'gift-voucher'),
		'featured_image'        => __('Featured Image', 'gift-voucher'),
		'set_featured_image'    => __('Set gift card image', 'gift-voucher'),
		'remove_featured_image' => __('Remove featured image', 'gift-voucher'),
		'use_featured_image'    => __('Use as featured image', 'gift-voucher'),
		'insert_into_item'      => __('Insert into gift card', 'gift-voucher'),
		'uploaded_to_this_item' => __('Uploaded to this gift card', 'gift-voucher'),
		'items_list'            => __('Gift Cards list', 'gift-voucher'),
		'items_list_navigation' => __('Gift Cards list navigation', 'gift-voucher'),
		'filter_items_list'     => __('Filter Gift Cards list', 'gift-voucher'),
	);
	$args = array(
		'label'                 => __('Gift Card', 'gift-voucher'),
		'description'           => __('Create the gift cards of your store', 'gift-voucher'),
		'labels'                => $labels,
		'supports'              => array('title', 'thumbnail'),
		'taxonomies'            => array('wpgv_voucher_category'),
		'hierarchical'          => false,
		'public'                => true,
		'show_ui'               => true,
		'show_in_menu'          => 'wpgv-gift-cards',
		'menu_position'         => 5,
		'menu_icon'             => 'dashicons-tickets-alt',
		'show_in_admin_bar'     => true,
		'show_in_nav_menus'     => true,
		'can_export'            => false,
		'has_archive'           => false,
		'exclude_from_search'   => true,
		'publicly_queryable'    => false,
		'rewrite'               => false,
		'capability_type'       => 'post',
	);

	// Stays registered after the merge so wpgv_rollback_item_posts() has a type to
	// move posts back into, and so any stray post is still reachable. Only the
	// menu entry goes, since the unified list already shows the items.
	if (wpgv_unified_cpt_enabled()) {
		$args['show_in_menu']      = false;
		$args['show_in_nav_menus'] = false;
	}

	register_post_type('wpgv_voucher_product', $args);
}
add_action('init', 'wpgv_voucher_product_function', 0);

// Register WPGV Item Taxonomy
function wpgv_voucher_category_function()
{

	$labels = array(
		'name'                       => __('Gift Card Categories', 'gift-voucher'),
		'singular_name'              => __('Gift Card Category', 'gift-voucher'),
		'menu_name'                  => __('Gift Card Category', 'gift-voucher'),
		'all_items'                  => __('All Gift Card Categories', 'gift-voucher'),
		'parent_item'                => __('Parent Category', 'gift-voucher'),
		'parent_item_colon'          => __('Parent Category:', 'gift-voucher'),
		'new_item_name'              => __('New Category Name', 'gift-voucher'),
		'add_new_item'               => __('Add New Category', 'gift-voucher'),
		'edit_item'                  => __('Edit Category', 'gift-voucher'),
		'update_item'                => __('Update Category', 'gift-voucher'),
		'view_item'                  => __('View Category', 'gift-voucher'),
		'separate_items_with_commas' => __('Separate Categories with commas', 'gift-voucher'),
		'add_or_remove_items'        => __('Add or remove Categories', 'gift-voucher'),
		'choose_from_most_used'      => __('Choose from the most used', 'gift-voucher'),
		'popular_items'              => __('Popular Categories', 'gift-voucher'),
		'search_items'               => __('Search Categories', 'gift-voucher'),
		'not_found'                  => __('Not Found', 'gift-voucher'),
		'no_terms'                   => __('No Categories', 'gift-voucher'),
		'items_list'                 => __('Categories list', 'gift-voucher'),
		'items_list_navigation'      => __('Categories list navigation', 'gift-voucher'),
	);
	$args = array(
		'labels'                     => $labels,
		'hierarchical'               => true,
		'public'                     => false,
		'show_ui'                    => true,
		'show_admin_column'          => true,
		'show_in_nav_menus'          => true,
		'show_tagcloud'              => true,
		'rewrite'                    => false,
	);
	// Once the categories have been folded into category_voucher_template this
	// taxonomy holds no terms, so keeping it attached to the merged type only
	// added a second, permanently empty column to the list screen. It stays
	// registered on the old type so wpgv_rollback_item_taxonomy() has a target.
	$object_types = wpgv_unified_cpt_enabled()
		? array('wpgv_voucher_product')
		: array('wpgv_voucher_product', 'voucher_template');

	register_taxonomy('wpgv_voucher_category', $object_types, $args);
}
add_action('init', 'wpgv_voucher_category_function', 0);

// Register Voucher Template
function codemenschen_voucher_template()
{
	$labels = array(
		'name'                  => __('Gift Cards', 'gift-voucher'),
		'singular_name'         => __('Gift Card', 'gift-voucher'),
		'menu_name'             => __('Gift Cards', 'gift-voucher'),
		'name_admin_bar'        => __('Gift Card', 'gift-voucher'),
		'archives'              => __('Gift Card Archives', 'gift-voucher'),
		'attributes'            => __('Gift Card Attributes', 'gift-voucher'),
		'parent_item_colon'     => __('Parent Gift Card:', 'gift-voucher'),
		'all_items'             => __('All Gift Cards', 'gift-voucher'),
		'add_new_item'          => __('Add New Gift Card', 'gift-voucher'),
		'add_new'               => __('Add New Gift Card', 'gift-voucher'),
		'new_item'              => __('New Gift Card', 'gift-voucher'),
		'edit_item'             => __('Edit Gift Card', 'gift-voucher'),
		'update_item'           => __('Update Gift Card', 'gift-voucher'),
		'view_item'             => __('View Gift Card', 'gift-voucher'),
		'view_items'            => __('View Gift Card', 'gift-voucher'),
		'search_items'          => __('Search Gift Cards', 'gift-voucher'),
		'not_found'             => __('Not found', 'gift-voucher'),
		'not_found_in_trash'    => __('Not found in Trash', 'gift-voucher'),
		'featured_image'        => __('Featured Image', 'gift-voucher'),
		'set_featured_image'    => __('Set gift card image', 'gift-voucher'),
		'remove_featured_image' => __('Remove featured image', 'gift-voucher'),
		'use_featured_image'    => __('Use as featured image', 'gift-voucher'),
		'insert_into_item'      => __('Insert into gift card', 'gift-voucher'),
		'uploaded_to_this_item' => __('Uploaded to this gift card', 'gift-voucher'),
		'items_list'            => __('Gift Cards list', 'gift-voucher'),
		'items_list_navigation' => __('Gift Cards list navigation', 'gift-voucher'),
		'filter_items_list'     => __('Filter Gift Cards list', 'gift-voucher'),
	);
	$args = array(
		'label'                 => __('Gift Cards', 'gift-voucher'),
		'labels'                => $labels,
		'supports'              => array('title'),
		'taxonomies'            => array('category_voucher_template'),
		'hierarchical'          => false,
		'public'                => true,
		'show_ui'               => true,
		'show_in_menu'          => 'wpgv-gift-cards',
		'menu_position'         => 5,
		'menu_icon'             => 'dashicons-admin-generic',
		'show_in_admin_bar'     => true,
		'show_in_nav_menus'     => true,
		'can_export'            => true,
		'has_archive'           => true,
		'exclude_from_search'   => false,
		'publicly_queryable'    => true,
		'capability_type'       => 'page',
	);

	// After the merge this type also holds gift items and standard templates, so
	// take the stricter of the two flag sets - the ones gift items already had.
	//
	// publicly_queryable: /voucher_template/<slug>/ URLs stop resolving. Measured
	// before deciding: those pages rendered nothing but the post title, because
	// the type only supports 'title' and has no content field at all.
	//
	// exclude_from_search: those same empty pages were showing up in the site's
	// own search results, which tightening also fixes.
	//
	// See upgrade/01-hop-nhat-item-card-template.md section 7.2.
	if (wpgv_unified_cpt_enabled()) {
		$args['publicly_queryable']  = false;
		$args['exclude_from_search'] = true;
		$args['has_archive']         = false;
		$args['public']              = false;
		$args['show_ui']             = true;

		// publicly_queryable alone stops WordPress resolving the post, but the
		// permastruct survives, so /voucher_template/<slug>/ answers 200 with the
		// home query instead of 404. Dropping the rewrite gives a real 404, and
		// matches what wpgv_voucher_product already declared.
		$args['rewrite'] = false;
	}

	register_post_type('voucher_template', $args);
}
add_action('init', 'codemenschen_voucher_template', 0);

// Register Voucher Categories
function codemenschen_voucher_template_category()
{

	$labels = array(
		'name'                       => __('Categories', 'gift-voucher'),
		'singular_name'              => __('Category', 'gift-voucher'),
		'menu_name'                  => __('Categories', 'gift-voucher'),
		'all_items'                  => __('All Categories', 'gift-voucher'),
		'parent_item'                => __('Parent Category', 'gift-voucher'),
		'parent_item_colon'          => __('Parent Category:', 'gift-voucher'),
		'new_item_name'              => __('New Category Name', 'gift-voucher'),
		'add_new_item'               => __('Add New Category', 'gift-voucher'),
		'edit_item'                  => __('Edit Category', 'gift-voucher'),
		'update_item'                => __('Update Category', 'gift-voucher'),
		'view_item'                  => __('View Category', 'gift-voucher'),
		'separate_items_with_commas' => __('Separate Categories with commas', 'gift-voucher'),
		'add_or_remove_items'        => __('Add or remove Categories', 'gift-voucher'),
		'choose_from_most_used'      => __('Choose from the most used', 'gift-voucher'),
		'popular_items'              => __('Popular Categories', 'gift-voucher'),
		'search_items'               => __('Search Categories', 'gift-voucher'),
		'not_found'                  => __('Not Found', 'gift-voucher'),
		'no_terms'                   => __('No Categories', 'gift-voucher'),
		'items_list'                 => __('Categories list', 'gift-voucher'),
		'items_list_navigation'      => __('Categories list navigation', 'gift-voucher'),
	);
	$args = array(
		'labels'                     => $labels,
		'hierarchical'               => true,
		'public'                     => true,
		'show_ui'                    => true,
		'show_admin_column'          => true,
		'show_in_nav_menus'          => true,
		'show_tagcloud'              => true,
		'rewrite'                    => true,
	);
	register_taxonomy('category_voucher_template', array('voucher_template'), $args);
}
add_action('init', 'codemenschen_voucher_template_category', 0);
