<?php
/**
 * Plugin entry point.
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		add_action(
			Scan\ScanJob::HOOK,
			static function ( $id ): void {
				( new Scan\ScanJob() )->run_batch( (string) $id );
			}
		);

		( new Serve\StyleSwap( new Store\FontStore() ) )->register();
		( new Serve\LoaderSwap( new Store\FontStore() ) )->register();
		( new Serve\FileSwap( new Store\FontStore(), new Log\HostLog() ) )->register();
		$preload = new Serve\Preload( new Store\FontStore() );
		$preload->register();
		( new Serve\HtmlSwap( new Store\FontStore(), new Log\HostLog(), $preload ) )->register();

		( new Admin\FontsRest() )->register();
		( new Admin\FontsScreen() )->register();
		( new Admin\Diagnostics() )->register();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'local-fonts', new Cli\Command() );
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perffonts_loaded' );
	}
}
