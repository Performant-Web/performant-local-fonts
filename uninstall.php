<?php
/**
 * Uninstall: removes each site's options and font folder, unless that site ticked "Keep data" (SPEC §14).
 *
 * @package Performant\LocalFonts
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Lifecycle.php uses PHP 8 syntax, so it is only loaded where PHP 8.0 runs (the plugin's minimum).
if ( version_compare( PHP_VERSION, '8.0', '>=' ) ) {
	require_once __DIR__ . '/src/Lifecycle.php';

	if ( ! is_multisite() ) {
		Performant\LocalFonts\Lifecycle::uninstall_current_site();
	} else {
		// Each site has its own options and folder, so clean up every site from its own context.
		$perffonts_site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $perffonts_site_ids as $perffonts_site_id ) {
			switch_to_blog( (int) $perffonts_site_id );
			Performant\LocalFonts\Lifecycle::uninstall_current_site();
			restore_current_blog();
		}
	}
}
