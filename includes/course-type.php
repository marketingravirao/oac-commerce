<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

function oac_register_courses() {
	$labels = array(
		'name'                  => __( 'Courses', 'oac-commerce' ),
		'singular_name'         => __( 'Course', 'oac-commerce' ),
		'menu_name'             => __( 'Courses', 'oac-commerce' ),
		'name_admin_bar'        => __( 'Course', 'oac-commerce' ),
		'add_new'               => __( 'Add Course', 'oac-commerce' ),
		'add_new_item'          => __( 'Add New Course', 'oac-commerce' ),
		'new_item'              => __( 'New Course', 'oac-commerce' ),
		'edit_item'             => __( 'Edit Course', 'oac-commerce' ),
		'view_item'             => __( 'View Course', 'oac-commerce' ),
		'all_items'             => __( 'Course Pages', 'oac-commerce' ),
		'search_items'          => __( 'Search Courses', 'oac-commerce' ),
		'not_found'             => __( 'No courses found.', 'oac-commerce' ),
		'not_found_in_trash'    => __( 'No courses found in Trash.', 'oac-commerce' ),
		'featured_image'        => __( 'Course Cover Image', 'oac-commerce' ),
		'set_featured_image'    => __( 'Set course cover image', 'oac-commerce' ),
		'remove_featured_image' => __( 'Remove course cover image', 'oac-commerce' ),
		'use_featured_image'    => __( 'Use as course cover image', 'oac-commerce' ),
	);

	register_post_type(
		'course',
		array(
			'labels'             => $labels,
			'public'             => true,
			'publicly_queryable' => true,
			'show_in_rest'       => true,
			'has_archive'        => 'our-courses',
			'menu_icon'          => 'dashicons-welcome-learn-more',
			'show_in_menu'       => current_user_can( 'manage_options' ) ? 'oac-dashboard' : true,
			'capabilities'       => array( 'create_posts' => 'do_not_allow' ),
			'map_meta_cap'       => true,
			'supports'           => array( 'title', 'editor', 'excerpt', 'thumbnail', 'page-attributes', 'revisions' ),
			'rewrite'            => array(
				'slug'       => 'courses',
				'with_front' => false,
			),
		)
	);

	register_taxonomy(
		'course_category',
		'course',
		array(
			'labels'            => array(
				'name'          => __( 'Course Categories', 'oac-commerce' ),
				'singular_name' => __( 'Course Category', 'oac-commerce' ),
				'search_items'  => __( 'Search Course Categories', 'oac-commerce' ),
				'all_items'     => __( 'All Course Categories', 'oac-commerce' ),
				'edit_item'     => __( 'Edit Course Category', 'oac-commerce' ),
				'update_item'   => __( 'Update Course Category', 'oac-commerce' ),
				'add_new_item'  => __( 'Add New Course Category', 'oac-commerce' ),
				'new_item_name' => __( 'New Course Category Name', 'oac-commerce' ),
				'menu_name'     => __( 'Categories', 'oac-commerce' ),
			),
			'public'            => true,
			'hierarchical'      => true,
			'show_in_rest'      => true,
			'rewrite'           => array(
				'slug'       => 'course-category',
				'with_front' => false,
			),
		)
	);
}
add_action( 'init', __NAMESPACE__ . '\oac_register_courses' );

