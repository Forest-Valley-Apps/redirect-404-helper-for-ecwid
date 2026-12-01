<?php
/**
 * Unit tests for the front-end manual-301 redirector.
 *
 * @package ForestValley\RedirectHelper
 */

declare( strict_types=1 );

namespace ForestValley\RedirectHelper\Tests\Unit\Redirect;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use ForestValley\RedirectHelper\Redirect\Redirector;
use ForestValley\RedirectHelper\Tests\Unit\WpdbTestCase;
use RuntimeException;

/**
 * Exercises the full redirect path through the real store, matcher and
 * request-path normalizer — only the WordPress boundary (query flags,
 * superglobals, $wpdb, wp_redirect) is stubbed. The injected terminator
 * throws instead of exiting so the tests survive a served redirect.
 */
final class RedirectorTest extends WpdbTestCase {

	private const STORE_ID = 130416012;

	/**
	 * Options served to get_option(), keyed by name. Empty = disconnected, so a
	 * served redirect reports no hit unless a test opts in via connect().
	 *
	 * @var array<string,mixed>
	 */
	private array $options = array();

	/**
	 * Transients served to get_transient(), keyed by name.
	 *
	 * @var array<string,mixed>
	 */
	private array $transients = array();

	protected function setUp(): void {
		parent::setUp();

		$this->options = array();

		// record_hit()'s UPDATE; the tests assert via the captured prepare() calls.
		$this->wpdb->shouldReceive( 'query' )->andReturn( 1 )->byDefault();

		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_parse_url' )->alias(
			static function ( $url, $component = -1 ) {
				return parse_url( $url, $component );
			}
		);
		Functions\when( 'get_option' )->alias(
			function ( $name, $default_value = false ) {
				return $this->options[ $name ] ?? $default_value;
			}
		);
		Functions\when( 'home_url' )->justReturn( 'https://shop.test' );
		$this->transients = array();
		Functions\when( 'get_transient' )->alias(
			function ( $key ) {
				return $this->transients[ $key ] ?? false;
			}
		);
		// Mirrors core: multibyte is percent-encoded, then every character
		// outside the allowed set is stripped.
		Functions\when( 'wp_sanitize_redirect' )->alias(
			static function ( $location ) {
				$location = (string) preg_replace_callback(
					'/[\x80-\xFF]+/',
					static function ( $m ) {
						return rawurlencode( $m[0] );
					},
					(string) $location
				);

				return (string) preg_replace( '|[^a-z0-9-~+_.?#=&;,/:%!*\[\]()@]|i', '', $location );
			}
		);
	}

	/**
	 * Opt the store in to reporting: connected + a discoverable Ecwid store id.
	 *
	 * @param int $store_id The store id (Connect snapshot + live Ecwid plugin).
	 * @return void
	 */
	private function connect( int $store_id = self::STORE_ID ): void {
		$this->options['fvrh404_connection'] = array(
			'connected' => true,
			'store_id'  => $store_id,
		);
		$this->options['ecwid_store_id']    = (string) $store_id;
		// The paid app is installed (cached app-status): hit reports are allowed.
		$this->transients[ 'fvrh404_app_status_' . $store_id ] = array( 'installed' => true );

		// BackendClient::for_store() resolves the base URL via this filter, then
		// serializes the body; make both deterministic for the URL/body asserts.
		Functions\when( 'apply_filters' )->alias(
			static function ( $tag, $value = null ) {
				return $value;
			}
		);
		Functions\when( 'untrailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/' );
			}
		);
		Functions\when( 'wp_json_encode' )->alias(
			static function ( $data ) {
				return json_encode( $data );
			}
		);
	}

	protected function tearDown(): void {
		unset( $_SERVER['REQUEST_URI'] );
		parent::tearDown();
	}

	/**
	 * A redirector whose terminator throws instead of exiting.
	 *
	 * @return Redirector
	 */
	private function redirector(): Redirector {
		return new Redirector(
			null,
			null,
			static function (): void {
				throw new RuntimeException( 'terminated' );
			}
		);
	}

	/**
	 * Serve the active-rules query with fixed rows.
	 *
	 * @param array<int,array<string,string>> $rows Redirect rule rows.
	 * @return void
	 */
	private function with_rules( array $rows ): void {
		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn( $rows );
	}

	public function test_register_hooks_before_canonical_redirect_and_capture(): void {
		Actions\expectAdded( 'template_redirect' )
			->once()
			->whenHappen(
				static function ( $callback, $priority ): void {
					self::assertSame( 5, $priority );
				}
			);

		( new Redirector() )->register();
	}

	public function test_non_404_request_does_no_work_at_all(): void {
		Functions\when( 'is_404' )->justReturn( false );
		$_SERVER['REQUEST_URI'] = '/healthy-page';

		$this->wpdb->shouldReceive( 'get_results' )->never();
		Functions\expect( 'wp_redirect' )->never();

		$this->redirector()->maybe_redirect();
	}

	public function test_exact_rule_301s_the_normalized_request_and_records_the_hit(): void {
		Functions\when( 'is_404' )->justReturn( true );
		$_SERVER['REQUEST_URI'] = '/Old-Page/?utm_source=mail';

		$this->with_rules(
			array(
				array(
					'source'      => '/old-page',
					'destination' => '/new-page',
					'is_wildcard' => '0',
				),
			)
		);

		Functions\expect( 'wp_redirect' )
			->once()
			->with( '/new-page', 301, 'Forest Valley Redirect & 404 Helper for Ecwid' );

		try {
			$this->redirector()->maybe_redirect();
			$this->fail( 'A served redirect must terminate the request.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'terminated', $e->getMessage() );
		}

		// The hit was recorded against the matched rule's source hash.
		$this->assertStringContainsString( 'hit_count = hit_count + 1', $this->prepared[0]['sql'] );
		$this->assertSame( md5( '/old-page' ), $this->prepared[0]['args'][1] );
	}

	public function test_wildcard_rule_forwards_the_matched_suffix(): void {
		Functions\when( 'is_404' )->justReturn( true );
		$_SERVER['REQUEST_URI'] = '/old-blog/some-post';

		$this->with_rules(
			array(
				array(
					'source'      => '/old-blog*',
					'destination' => '/blog*',
					'is_wildcard' => '1',
				),
			)
		);

		Functions\expect( 'wp_redirect' )
			->once()
			->with( '/blog/some-post', 301, 'Forest Valley Redirect & 404 Helper for Ecwid' );

		try {
			$this->redirector()->maybe_redirect();
			$this->fail( 'A served redirect must terminate the request.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'terminated', $e->getMessage() );
		}
	}

	public function test_slash_star_wildcard_destination_is_collapsed_to_a_single_slash(): void {
		Functions\when( 'is_404' )->justReturn( true );
		$_SERVER['REQUEST_URI'] = '/old-blog/some-post';

		// The `/prefix/*` form makes the raw matcher emit `/blog//some-post`
		// (pinned parent quirk) — the redirector must serve the clean path.
		$this->with_rules(
			array(
				array(
					'source'      => '/old-blog/*',
					'destination' => '/blog/*',
					'is_wildcard' => '1',
				),
			)
		);

		Functions\expect( 'wp_redirect' )
			->once()
			->with( '/blog/some-post', 301, 'Forest Valley Redirect & 404 Helper for Ecwid' );

		try {
			$this->redirector()->maybe_redirect();
			$this->fail( 'A served redirect must terminate the request.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'terminated', $e->getMessage() );
		}
	}

	public function test_wildcard_matched_mid_path_reapplies_the_mount_prefix(): void {
		Functions\when( 'is_404' )->justReturn( true );
		$_SERVER['REQUEST_URI'] = '/shop/old-category/widget';

		// The wildcard prefix matches mid-path (ported parity); the matcher
		// returns the leading `/shop` as base_path, and — like the parent's
		// executeRedirect() — it must be re-prepended to the site-relative
		// destination, or the store's mount prefix is lost in the 301.
		$this->with_rules(
			array(
				array(
					'source'      => '/old-category/*',
					'destination' => '/new-category/*',
					'is_wildcard' => '1',
				),
			)
		);

		Functions\expect( 'wp_redirect' )
			->once()
			->with( '/shop/new-category/widget', 301, 'Forest Valley Redirect & 404 Helper for Ecwid' );

		try {
			$this->redirector()->maybe_redirect();
			$this->fail( 'A served redirect must terminate the request.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'terminated', $e->getMessage() );
		}

		$this->assertSame( md5( '/old-category/*' ), $this->prepared[0]['args'][1] );
	}

	public function test_base_path_is_not_prepended_to_absolute_destinations(): void {
		Functions\when( 'is_404' )->justReturn( true );
		$_SERVER['REQUEST_URI'] = '/shop/old-category/widget';

		$this->with_rules(
			array(
				array(
					'source'      => '/old-category/*',
					'destination' => 'https://example.com/cat/*',
					'is_wildcard' => '1',
				),
			)
		);

		Functions\expect( 'wp_redirect' )
			->once()
			->with( 'https://example.com/cat/widget', 301, 'Forest Valley Redirect & 404 Helper for Ecwid' );

		try {
			$this->redirector()->maybe_redirect();
			$this->fail( 'A served redirect must terminate the request.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'terminated', $e->getMessage() );
		}
	}

	public function test_destination_equal_to_the_request_path_is_not_served(): void {
		Functions\when( 'is_404' )->justReturn( true );
		$_SERVER['REQUEST_URI'] = '/old/landing';

		// `/old/landing` 404s and matches `/old/*` — whose destination IS
		// `/old/landing`. Serving that 301 would bounce the browser straight
		// back here; the backstop must fall through to the plain 404 render.
		$this->with_rules(
			array(
				array(
					'source'      => '/old/*',
					'destination' => '/old/landing',
					'is_wildcard' => '1',
				),
			)
		);

		Functions\expect( 'wp_redirect' )->never();

		$this->redirector()->maybe_redirect();

		// Bailed before the hit was recorded.
		$this->assertCount( 0, $this->prepared );
	}

	public function test_absolute_destination_on_this_site_back_to_the_request_path_is_not_served(): void {
		Functions\when( 'is_404' )->justReturn( true );
		$_SERVER['REQUEST_URI'] = '/old';

		// `/old` → `https://shop.test/old` (this site) lands on the same 404
		// again: an endless 301 unless the absolute URL is checked as a path.
		$this->with_rules(
			array(
				array(
					'source'      => '/old',
					'destination' => 'https://shop.test/old',
					'is_wildcard' => '0',
				),
			)
		);

		Functions\expect( 'wp_redirect' )->never();

		$this->redirector()->maybe_redirect();

		$this->assertCount( 0, $this->prepared );
	}

	public function test_destination_rematching_the_same_rule_is_not_served(): void {
		Functions\when( 'is_404' )->justReturn( true );
		$_SERVER['REQUEST_URI'] = '/docs/page';

		// A self-prefixing wildcard (`/docs/*` → `/docs/v2/*`) resolves to
		// `/docs/v2/page`, which the same rule matches again — an unbounded
		// `/docs/v2/v2/…` chain if served. Save-time validation rejects this
		// shape now; the runtime backstop covers rows that predate it.
		$this->with_rules(
			array(
				array(
					'source'      => '/docs/*',
					'destination' => '/docs/v2/*',
					'is_wildcard' => '1',
				),
			)
		);

		Functions\expect( 'wp_redirect' )->never();

		$this->redirector()->maybe_redirect();

		$this->assertCount( 0, $this->prepared );
	}

	public function test_chain_into_a_different_rule_still_serves_the_first_hop(): void {
		Functions\when( 'is_404' )->justReturn( true );
		$_SERVER['REQUEST_URI'] = '/a';

		// /a → /b → /c is a chain, not a loop: each hop is a separate request
		// the browser follows, so the backstop must not over-bail.
		$this->with_rules(
			array(
				array(
					'source'      => '/a',
					'destination' => '/b',
					'is_wildcard' => '0',
				),
				array(
					'source'      => '/b',
					'destination' => '/c',
					'is_wildcard' => '0',
				),
			)
		);

		Functions\expect( 'wp_redirect' )
			->once()
			->with( '/b', 301, 'Forest Valley Redirect & 404 Helper for Ecwid' );

		try {
			$this->redirector()->maybe_redirect();
			$this->fail( 'A served redirect must terminate the request.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'terminated', $e->getMessage() );
		}
	}

	public function test_two_rule_cycle_is_not_served(): void {
		Functions\when( 'is_404' )->justReturn( true );
		$_SERVER['REQUEST_URI'] = '/a';

		// /a → /b and /b → /a are both active (rows that predate the save-
		// and enable-time checks). Serving /a → /b would bounce the browser
		// between the two until it gives up.
		$this->with_rules(
			array(
				array(
					'source'      => '/a',
					'destination' => '/b',
					'is_wildcard' => '0',
				),
				array(
					'source'      => '/b',
					'destination' => '/a',
					'is_wildcard' => '0',
				),
			)
		);

		Functions\expect( 'wp_redirect' )->never();

		$this->redirector()->maybe_redirect();

		$this->assertCount( 0, $this->prepared );
	}

	public function test_three_rule_cycle_through_an_absolute_same_site_url_is_not_served(): void {
		Functions\when( 'is_404' )->justReturn( true );
		$_SERVER['REQUEST_URI'] = '/a';

		// /a → /b → https://shop.test/c → /a: the absolute URL on this site
		// re-enters the matcher as its path, so the walk must follow it.
		$this->with_rules(
			array(
				array(
					'source'      => '/a',
					'destination' => '/b',
					'is_wildcard' => '0',
				),
				array(
					'source'      => '/b',
					'destination' => 'https://shop.test/c',
					'is_wildcard' => '0',
				),
				array(
					'source'      => '/c',
					'destination' => '/a',
					'is_wildcard' => '0',
				),
			)
		);

		Functions\expect( 'wp_redirect' )->never();

		$this->redirector()->maybe_redirect();

		$this->assertCount( 0, $this->prepared );
	}

	public function test_chain_longer_than_a_browser_follows_is_not_served(): void {
		Functions\when( 'is_404' )->justReturn( true );
		$_SERVER['REQUEST_URI'] = '/p0';

		// /p0 → /p1 → … → /p22: no path repeats, but browsers give up after
		// 20 redirects, so the walk treats a chain that outlasts its cap (the
		// shape an endlessly growing wildcard chain also takes) as a loop.
		$rules = array();
		for ( $i = 0; $i <= 21; $i++ ) {
			$rules[] = array(
				'source'      => '/p' . $i,
				'destination' => '/p' . ( $i + 1 ),
				'is_wildcard' => '0',
			);
		}
		$this->with_rules( $rules );

		Functions\expect( 'wp_redirect' )->never();

		$this->redirector()->maybe_redirect();

		$this->assertCount( 0, $this->prepared );
	}

	public function test_absolute_destination_keeps_its_scheme_slashes(): void {
		Functions\when( 'is_404' )->justReturn( true );
		$_SERVER['REQUEST_URI'] = '/moved';

		$this->with_rules(
			array(
				array(
					'source'      => '/moved',
					'destination' => 'https://example.com/landed',
					'is_wildcard' => '0',
				),
			)
		);

		Functions\expect( 'wp_redirect' )
			->once()
			->with( 'https://example.com/landed', 301, 'Forest Valley Redirect & 404 Helper for Ecwid' );

		try {
			$this->redirector()->maybe_redirect();
			$this->fail( 'A served redirect must terminate the request.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'terminated', $e->getMessage() );
		}
	}

	public function test_unmatched_404_falls_through_to_the_404_render(): void {
		Functions\when( 'is_404' )->justReturn( true );
		$_SERVER['REQUEST_URI'] = '/never-mapped';

		$this->with_rules( array() );

		Functions\expect( 'wp_redirect' )->never();

		$this->redirector()->maybe_redirect();

		$this->assertCount( 0, $this->prepared );
	}

	public function test_served_301_reports_a_wp_layer_hit_when_connected(): void {
		Functions\when( 'is_404' )->justReturn( true );
		$_SERVER['REQUEST_URI'] = '/old-page';
		$this->connect();

		$this->with_rules(
			array(
				array(
					'source'      => '/old-page',
					'destination' => '/new-page',
					'is_wildcard' => '0',
				),
			)
		);

		$captured = array();
		Functions\expect( 'wp_remote_post' )
			->once()
			->andReturnUsing(
				static function ( $url, $request_args ) use ( &$captured ) {
					$captured['url']  = $url;
					$captured['args'] = $request_args;

					return array();
				}
			);
		Functions\expect( 'wp_redirect' )
			->once()
			->with( '/new-page', 301, 'Forest Valley Redirect & 404 Helper for Ecwid' );

		try {
			$this->redirector()->maybe_redirect();
			$this->fail( 'A served redirect must terminate the request.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'terminated', $e->getMessage() );
		}

		// Fire-and-forget hit report, marked as the WP layer, against the matched
		// rule source — so the hosted dashboard counts it as a WordPress 301.
		$this->assertStringContainsString( '/api/storefront/hit', $captured['url'] );
		$this->assertFalse( $captured['args']['blocking'], 'hit reports must be fire-and-forget' );

		$body = json_decode( $captured['args']['body'], true );
		$this->assertSame( self::STORE_ID, $body['storeId'] );
		$this->assertSame( '/old-page', $body['sourcePath'] );
		$this->assertSame( 'wp-layer', $body['source'] );
	}

	public function test_served_301_does_not_report_a_hit_when_disconnected(): void {
		Functions\when( 'is_404' )->justReturn( true );
		$_SERVER['REQUEST_URI'] = '/old-page';
		// No connect(): the merchant never opted in to the hosted service.

		$this->with_rules(
			array(
				array(
					'source'      => '/old-page',
					'destination' => '/new-page',
					'is_wildcard' => '0',
				),
			)
		);

		// The 301 still serves; only the report is withheld.
		Functions\expect( 'wp_remote_post' )->never();
		Functions\expect( 'wp_redirect' )
			->once()
			->with( '/new-page', 301, 'Forest Valley Redirect & 404 Helper for Ecwid' );

		try {
			$this->redirector()->maybe_redirect();
			$this->fail( 'A served redirect must terminate the request.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'terminated', $e->getMessage() );
		}
	}

	public function test_served_301_does_not_report_a_hit_without_the_app(): void {
		Functions\when( 'is_404' )->justReturn( true );
		$_SERVER['REQUEST_URI'] = '/old-page';
		$this->connect();
		$this->transients[ 'fvrh404_app_status_' . self::STORE_ID ] = array( 'installed' => false );

		$this->with_rules(
			array(
				array(
					'source'      => '/old-page',
					'destination' => '/new-page',
					'is_wildcard' => '0',
				),
			)
		);

		// The 301 still serves; only the report is withheld.
		Functions\expect( 'wp_remote_post' )->never();
		Functions\expect( 'wp_redirect' )
			->once()
			->with( '/new-page', 301, 'Forest Valley Redirect & 404 Helper for Ecwid' );

		try {
			$this->redirector()->maybe_redirect();
			$this->fail( 'A served redirect must terminate the request.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'terminated', $e->getMessage() );
		}
	}

	/**
	 * Visitor-built paths that would leave the site once served.
	 *
	 * @return array<string,array{0:string,1:string,2:string}>
	 */
	public function provide_off_site_requests(): array {
		return array(
			'backslash in the mount prefix' => array( '/%5C/evil.com/old-category/x', '/old-category/*', '/new-category/*' ),
			'stripped char in the mount prefix' => array( '/%24/evil.com/old-category/x', '/old-category/*', '/new-category/*' ),
			'backslash in the wildcard suffix' => array( '/old/%5C/evil.com', '/old/*', '/*' ),
		);
	}

	/**
	 * @dataProvider provide_off_site_requests
	 *
	 * @param string $request     REQUEST_URI.
	 * @param string $source      Wildcard rule source.
	 * @param string $destination Wildcard rule destination.
	 */
	public function test_visitor_text_cannot_turn_a_site_path_into_another_host( string $request, string $source, string $destination ): void {
		Functions\when( 'is_404' )->justReturn( true );
		$_SERVER['REQUEST_URI'] = $request;

		$this->with_rules(
			array(
				array(
					'source'      => $source,
					'destination' => $destination,
					'is_wildcard' => '1',
				),
			)
		);

		Functions\expect( 'wp_redirect' )->never();

		$this->redirector()->maybe_redirect();

		$this->assertCount( 0, $this->prepared );
	}

	public function test_stays_on_site(): void {
		$this->assertTrue( Redirector::stays_on_site( '/shop/new-category/x' ) );
		$this->assertTrue( Redirector::stays_on_site( 'https://example.com/cat/x' ) );
		$this->assertTrue( Redirector::stays_on_site( '/a/%5C/b' ) );
		$this->assertFalse( Redirector::stays_on_site( '//evil.com/x' ) );
		$this->assertFalse( Redirector::stays_on_site( '/\\evil.com/x' ) );
		$this->assertFalse( Redirector::stays_on_site( '/$/evil.com/x' ) );
		$this->assertFalse( Redirector::stays_on_site( '/|/evil.com/x://y' ) );
	}
}
