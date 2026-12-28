<?php
/**
 * Test-only: install or remove a font family the way WordPress's Font Library stores it (SPEC §15.1).
 *
 * Run with `wp eval-file`; the argument is "install" or "remove". Install writes a stub woff2 to
 * uploads/fonts, and a wp_font_family post with one wp_font_face child, as the Font Library's REST routes do. The
 * Site Editor then records the family in the user's global styles (settings.typography.fontFamilies.custom), which
 * is what the front end prints from, so this does too. Remove deletes that global styles post.
 * tests/ never ships (.distignore).
 *
 * @package Performant\LocalFonts
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput -- A test fixture on the dev site.

$action = $args[0] ?? 'install'; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI's $args.
$slug   = 'perffonts-library-test';

foreach ( get_posts( array( 'post_type' => 'wp_font_family', 'name' => $slug, 'numberposts' => -1, 'post_status' => 'any' ) ) as $family ) {
	foreach ( get_posts( array( 'post_type' => 'wp_font_face', 'post_parent' => $family->ID, 'numberposts' => -1, 'post_status' => 'any' ) ) as $face ) {
		wp_delete_post( $face->ID, true );
	}
	wp_delete_post( $family->ID, true );
}
// WP-CLI has no user, so core's kses would strip the global styles' settings.
wp_set_current_user( 1 );
// Not through the resolver: it caches the id it returns, and the post is recreated below.
foreach ( get_posts( array( 'post_type' => 'wp_global_styles', 'numberposts' => -1, 'post_status' => 'any' ) ) as $styles ) {
	wp_delete_post( $styles->ID, true );
}
$file = wp_get_upload_dir()['basedir'] . '/fonts/perffonts-library-test.woff2';
if ( file_exists( $file ) ) {
	unlink( $file );
}
if ( 'install' !== $action ) {
	return;
}

wp_mkdir_p( dirname( $file ) );
file_put_contents( $file, 'wOF2' . str_repeat( "\0", 60 ) );
$family_id = wp_insert_post(
	array(
		'post_type'    => 'wp_font_family',
		'post_status'  => 'publish',
		'post_title'   => 'Library Test',
		'post_name'    => $slug,
		'post_content' => wp_slash( wp_json_encode( array( 'name' => 'Library Test', 'slug' => $slug, 'fontFamily' => '"Library Test", sans-serif' ) ) ),
	)
);
$src = wp_get_upload_dir()['baseurl'] . '/fonts/perffonts-library-test.woff2';
wp_insert_post(
	array(
		'post_type'    => 'wp_font_face',
		'post_status'  => 'publish',
		'post_title'   => 'normal-400',
		'post_parent'  => $family_id,
		'post_content' => wp_slash( wp_json_encode(
			array(
				'fontFamily' => '"Library Test"',
				'fontStyle'  => 'normal',
				'fontWeight' => '400',
				'src'        => $src,
			)
		) ),
	)
);
$face = array(
	'fontFamily' => '"Library Test"',
	'fontStyle'  => 'normal',
	'fontWeight' => '400',
	'src'        => array( $src ),
);
wp_update_post(
	array(
		'ID'           => WP_Theme_JSON_Resolver::get_user_global_styles_post_id(),
		'post_content' => wp_slash( wp_json_encode(
			array(
				'version'                     => 3,
				'isGlobalStylesUserThemeJSON' => true,
				'settings'                    => array(
					'typography' => array(
						'fontFamilies' => array(
							'custom' => array(
								array(
									'name'       => 'Library Test',
									'slug'       => $slug,
									'fontFamily' => '"Library Test", sans-serif',
									'fontFace'   => array( $face ),
								),
							),
						),
					),
				),
			)
		) ),
	)
);
echo 'installed';
