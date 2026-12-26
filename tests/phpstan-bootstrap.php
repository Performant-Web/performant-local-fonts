<?php
/**
 * Constants PHPStan can't see (defined by WordPress at runtime).
 *
 * @package Performant\LocalFonts
 */

namespace {
	define( 'WP_UNINSTALL_PLUGIN', 'performant-local-fonts/performant-local-fonts.php' );
}

// WP-CLI's own API, which exists only when WP-CLI runs the plugin (src/Cli/Command.php). Signatures only.
namespace {
	// phpcs:disable
	class WP_CLI {
		public static function add_command( string $name, $callable, array $args = array() ): bool {}
		public static function line( string $text = '' ): void {}
		public static function error( $message ): void {}
		public static function halt( int $code ): void {}
		public static function confirm( string $question, array $assoc_args = array() ): void {}
	}
}

namespace WP_CLI\Utils {
	function format_items( string $format, $items, $fields ): void {}
	// phpcs:enable
}
