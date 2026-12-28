<?php
/**
 * Covers Scan\PageSampler: which pages a Scan loads, how it fetches them, and the Scan marker (SPEC F1, F2, §9 component 6).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Scan;

use Performant\LocalFonts\Scan\PageSampler;
use WP_Error;
use WP_UnitTestCase;

/**
 * Loopback requests are answered by a pre_http_request filter, so nothing leaves the test run.
 */
class PageSamplerTest extends WP_UnitTestCase {

	/**
	 * The last request PageSampler made, captured by the stub.
	 *
	 * @var array{url: string, args: array}|null
	 */
	private ?array $sent = null;

	public function tearDown(): void {
		$_GET = array();
		parent::tearDown();
	}

	public function test_urls_are_home_then_newest_post_then_newest_page() {
		$this->factory()->post->create(
			array(
				'post_title' => 'Old post',
				'post_date'  => '2020-01-01 10:00:00',
			)
		);
		$newer_post = $this->factory()->post->create(
			array(
				'post_title' => 'New post',
				'post_date'  => '2024-05-01 10:00:00',
			)
		);
		$this->factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Old page',
				'post_date'  => '2019-01-01 10:00:00',
			)
		);
		$newer_page = $this->factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'New page',
				'post_date'  => '2023-03-01 10:00:00',
			)
		);

		$this->assertSame(
			array( home_url( '/' ), get_permalink( $newer_post ), get_permalink( $newer_page ) ),
			PageSampler::urls()
		);
	}

	public function test_drafts_are_not_sampled() {
		$this->factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_date'   => '2030-01-01 10:00:00',
			)
		);

		$this->assertSame( array( home_url( '/' ) ), PageSampler::urls() );
	}

	public function test_filter_urls_are_capped_at_ten_and_off_site_urls_are_dropped() {
		$extra = array( 'https://elsewhere.example/page' );
		for ( $i = 1; $i <= 12; $i++ ) {
			$extra[] = home_url( "/extra-{$i}/" );
		}
		add_filter(
			'perffonts_scan_urls',
			static function ( array $urls ) use ( $extra ): array {
				return array_merge( $urls, $extra );
			}
		);

		$urls = PageSampler::urls();

		$this->assertCount( 10, $urls );
		$this->assertNotContains( 'https://elsewhere.example/page', $urls );
	}

	/**
	 * With 12 published pages and 2 newer drafts, a Scan asks for exactly 10 pages and none of the drafts.
	 *
	 * The order is home, the newest published page, then the developer filter's list in its own order, with
	 * repeats dropped and the list cut at 10. The drafts are the newest pages, so a draft-status leak in
	 * newest() would show up as the second URL.
	 */
	public function test_a_scan_asks_for_exactly_ten_pages_in_order_and_never_a_draft() {
		$links = array();
		for ( $i = 1; $i <= 12; $i++ ) {
			$links[] = get_permalink(
				$this->factory()->post->create(
					array(
						'post_type'  => 'page',
						'post_title' => "Page {$i}",
						'post_date'  => sprintf( '2024-01-%02d 10:00:00', $i ),
					)
				)
			);
		}
		$drafts = array();
		foreach ( array( 'Draft A', 'Draft B' ) as $title ) {
			$drafts[] = get_permalink(
				$this->factory()->post->create(
					array(
						'post_type'   => 'page',
						'post_status' => 'draft',
						'post_title'  => $title,
						'post_date'   => '2030-01-01 10:00:00',
					)
				)
			);
		}
		add_filter(
			'perffonts_scan_urls',
			static function ( array $urls ) use ( $links ): array {
				return array_merge( $urls, $links );
			}
		);

		$urls = PageSampler::urls();

		$expected = array_slice( array_values( array_unique( array_merge( array( home_url( '/' ), $links[11] ), $links ) ) ), 0, 10 );
		$this->assertSame( $expected, $urls );
		$this->assertCount( 10, $urls );
		foreach ( $drafts as $draft ) {
			$this->assertNotContains( $draft, $urls );
		}
	}

	public function test_duplicate_urls_are_listed_once() {
		add_filter(
			'perffonts_scan_urls',
			static function ( array $urls ): array {
				return array_merge( $urls, array( home_url( '/' ) ) );
			}
		);

		$this->assertSame( array( home_url( '/' ) ), PageSampler::urls() );
	}

	public function test_fetch_sends_no_cookie_and_the_scan_marker() {
		$this->stub_response(
			array(
				'response' => array( 'code' => 200 ),
				'body'     => '<html>ok</html>',
			)
		);

		$result = PageSampler::fetch( home_url( '/' ) );

		$this->assertSame( array(), $this->sent['args']['cookies'] );
		$this->assertStringStartsWith( home_url( '/' ) . '?perffonts_scan=', $this->sent['url'] );
		$this->assertSame( home_url( '/' ), $result['url'] );
		$this->assertSame( 200, $result['status'] );
		$this->assertSame( '<html>ok</html>', $result['html'] );
		$this->assertNull( $result['error'] );
	}

	public function test_fetch_asks_for_the_documented_timeout_redirects_and_size_cap() {
		$this->stub_response(
			array(
				'response' => array( 'code' => 200 ),
				'body'     => '',
			)
		);

		PageSampler::fetch( home_url( '/' ) );

		$this->assertSame( 10, $this->sent['args']['timeout'] );
		$this->assertSame( 3, $this->sent['args']['redirection'] );
		$this->assertSame( 5 * MB_IN_BYTES, $this->sent['args']['limit_response_size'] );
	}

	public function test_a_loopback_error_gives_no_html_and_its_message() {
		add_filter(
			'pre_http_request',
			static fn() => new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' ),
			10,
			3
		);

		$result = PageSampler::fetch( home_url( '/' ) );

		$this->assertNull( $result['html'] );
		$this->assertSame( 'cURL error 7: Failed to connect', $result['error'] );
	}

	public function test_a_non_200_status_gives_no_html_and_the_status_as_error() {
		$this->stub_response(
			array(
				'response' => array( 'code' => 500 ),
				'body'     => 'boom',
			)
		);

		$result = PageSampler::fetch( home_url( '/' ) );

		$this->assertNull( $result['html'] );
		$this->assertSame( 'HTTP 500', $result['error'] );
		$this->assertSame( 500, $result['status'] );
	}

	public function test_scan_marker_is_accepted_for_this_hour_and_the_last_only() {
		$this->assertTrue( $this->is_marked_with( $this->token_at( time() ) ) );
		$this->assertTrue( $this->is_marked_with( $this->token_at( time() - HOUR_IN_SECONDS ) ) );
		$this->assertFalse( $this->is_marked_with( $this->token_at( time() - 2 * HOUR_IN_SECONDS ) ) );
		$this->assertFalse( $this->is_marked_with( '' ) );
		$_GET = array();
		$this->assertFalse( PageSampler::is_scan_request() );
	}

	/**
	 * Answer the next loopback request with the given response and record what was sent.
	 *
	 * @param array $response The wp_remote response array to return.
	 */
	private function stub_response( array $response ): void {
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $response ) {
				$this->sent = array(
					'url'  => $url,
					'args' => $args,
				);
				return $response;
			},
			10,
			3
		);
	}

	/**
	 * Set the request's Scan marker and ask PageSampler whether it is a Scan request.
	 *
	 * @param string $token The marker value to send.
	 */
	private function is_marked_with( string $token ): bool {
		$_GET['perffonts_scan'] = $token;
		return PageSampler::is_scan_request();
	}

	/**
	 * The marker for the hour of a timestamp: wp_hash of the fixed prefix and the UTC hour.
	 *
	 * @param int $timestamp Unix time.
	 */
	private function token_at( int $timestamp ): string {
		return wp_hash( 'perffonts_scan|' . gmdate( 'YmdH', $timestamp ) );
	}
}
