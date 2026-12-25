<?php
/**
 * Covers Fetch\CssRewriter: reading Google's CSS into faces and rewriting it to local file URLs (SPEC F3, F4, §9 component 9).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Fetch;

use InvalidArgumentException;
use Performant\LocalFonts\Fetch\CssRewriter;
use PHPUnit\Framework\TestCase;

/**
 * Pure string work: no request and no file write. Uses the CSS the lab recorded from Google.
 */
class CssRewriterTest extends TestCase {

	private const LOCAL = 'https://example.test/wp-content/uploads/performant-local-fonts/';

	/**
	 * The text of one recorded Google stylesheet.
	 *
	 * @param string $slug File name without the extension, e.g. inter.
	 */
	private static function fixture( string $slug ): string {
		$css = file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/google/' . $slug . '.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local fixture.
		self::assertIsString( $css );
		return $css;
	}

	/**
	 * A local URL for every Google file URL in the CSS, the way the Fetcher will supply them.
	 *
	 * @param string $css Google's stylesheet text.
	 *
	 * @return array<string, string>
	 */
	private static function local_map( string $css ): array {
		$map = array();
		foreach ( CssRewriter::file_urls( $css ) as $url ) {
			$map[ $url ] = self::LOCAL . basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		}
		return $map;
	}

	public function test_inter_400_gives_seven_faces_with_range_and_subset_in_source_order() {
		$faces = array_values(
			array_filter( CssRewriter::faces( self::fixture( 'inter' ) ), static fn( array $face ): bool => '400' === $face['weight'] )
		);

		$this->assertCount( 7, $faces );
		$this->assertSame(
			array( 'cyrillic-ext', 'cyrillic', 'greek-ext', 'greek', 'vietnamese', 'latin-ext', 'latin' ),
			array_column( $faces, 'subset' )
		);
		foreach ( $faces as $face ) {
			$this->assertSame( 'Inter', $face['family'] );
			$this->assertNotNull( $face['unicode_range'] );
			$this->assertStringStartsWith( 'https://fonts.gstatic.com/', $face['url'] );
		}
	}

	public function test_lora_italic_keeps_font_style_after_rewrite() {
		$css       = self::fixture( 'lora' );
		$rewritten = CssRewriter::rewrite( $css, self::local_map( $css ), null );

		$this->assertSame( 2, substr_count( $rewritten, 'font-style: italic' ) );
		$italic = array_values(
			array_filter( CssRewriter::faces( $rewritten ), static fn( array $face ): bool => 'italic' === $face['style'] )
		);
		$this->assertCount( 2, $italic );
	}

	public function test_rewrite_without_a_display_sets_swap_on_every_face() {
		$css       = self::fixture( 'inter' );
		$rewritten = CssRewriter::rewrite( $css, self::local_map( $css ), null );

		$this->assertSame( 14, substr_count( $rewritten, 'font-display: swap;' ) );
		$this->assertSame( 14, substr_count( $rewritten, 'font-display' ) );
	}

	public function test_rewrite_with_optional_sets_optional_on_every_face() {
		$css       = self::fixture( 'inter' );
		$rewritten = CssRewriter::rewrite( $css, self::local_map( $css ), 'optional' );

		$this->assertSame( 14, substr_count( $rewritten, 'font-display: optional;' ) );
		$this->assertSame( 14, substr_count( $rewritten, 'font-display' ) );
	}

	public function test_block_with_an_existing_font_display_ends_with_exactly_one_chosen_value() {
		$css = "/* latin */\n@font-face {\n  font-family: 'Inter';\n  font-display: block;\n  src: url(https://fonts.gstatic.com/s/inter/v18/a.woff2) format('woff2');\n  unicode-range: U+0000-00FF;\n}\n";

		$rewritten = CssRewriter::rewrite( $css, self::local_map( $css ), 'swap' );

		$this->assertSame( 1, substr_count( $rewritten, 'font-display' ) );
		$this->assertSame( 1, substr_count( $rewritten, 'font-display: swap;' ) );
		$this->assertStringNotContainsString( 'font-display: block', $rewritten );
	}

	public function test_rewritten_css_has_no_google_file_host() {
		$css       = self::fixture( 'inter' );
		$rewritten = CssRewriter::rewrite( $css, self::local_map( $css ), 'swap' );

		$this->assertStringNotContainsString( 'fonts.gstatic.com', $rewritten );
		$this->assertStringContainsString( self::LOCAL . 'inter-400-latin.woff2', $rewritten );
	}

	public function test_a_src_url_missing_from_the_mapping_throws() {
		$css = self::fixture( 'lora' );

		$this->expectException( InvalidArgumentException::class );
		CssRewriter::rewrite( $css, array(), null );
	}

	public function test_file_urls_are_distinct_and_in_source_order() {
		$urls = CssRewriter::file_urls( self::fixture( 'inter' ) );

		$this->assertCount( 14, $urls );
		$this->assertCount( 14, array_unique( $urls ) );
		$this->assertStringEndsWith( 'inter-400-cyrillic-ext.woff2', $urls[0] );
	}
}
