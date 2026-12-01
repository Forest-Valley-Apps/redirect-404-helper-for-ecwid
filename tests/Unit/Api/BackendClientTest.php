<?php
/**
 * Unit tests for the hosted-backend HTTP client.
 *
 * @package ForestValley\RedirectHelper
 */

declare( strict_types=1 );

namespace ForestValley\RedirectHelper\Tests\Unit\Api;

use Brain\Monkey;
use Brain\Monkey\Functions;
use ForestValley\RedirectHelper\Api\BackendClient;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * Covers the deleted-entities and app-status tri-states and the
 * fire-and-forget report calls.
 */
final class BackendClientTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const STORE_ID = 130416012;

	private const BASE_URL = 'https://redirect-manager-dev.up.railway.app';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		// Helpers used by the client, with simple deterministic behaviour.
		Functions\when( 'untrailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/' );
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $response ) {
				return $response['code'] ?? 0;
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $response ) {
				return $response['body'] ?? '';
			}
		);
		Functions\when( 'wp_json_encode' )->alias(
			static function ( $data ) {
				return json_encode( $data );
			}
		);
		// Default: nothing is a WP_Error unless a test says so.
		Functions\when( 'is_wp_error' )->justReturn( false );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function client(): BackendClient {
		return new BackendClient( self::STORE_ID, self::BASE_URL );
	}

	private function json_response( string $json ): array {
		return array(
			'code' => 200,
			'body' => $json,
		);
	}

	public function test_get_deleted_entities_parses_and_caches_tracked_store(): void {
		Functions\when( 'get_transient' )->justReturn( false );

		$json = wp_json_encode_stub(
			array(
				'v'          => 1,
				'products'   => array( 111, '222', 0, -5, 'junk' ),
				'categories' => array( 9 ),
			)
		);

		Functions\expect( 'wp_remote_get' )
			->once()
			->with(
				'https://redirect-manager-dev.up.railway.app/api/storefront/deleted/' . self::STORE_ID,
				\Mockery::type( 'array' )
			)
			->andReturn( $this->json_response( $json ) );

		Functions\expect( 'set_transient' )
			->once()
			->with( 'fvrh404_deleted_' . self::STORE_ID, \Mockery::type( 'array' ), 3600 );

		$result = $this->client()->get_deleted_entities();

		$this->assertTrue( $result['tracked'] );
		// Non-numeric / non-positive entries are dropped, numeric strings kept.
		$this->assertSame( array( 111, 222 ), $result['products'] );
		$this->assertSame( array( 9 ), $result['categories'] );
	}

	public function test_get_deleted_entities_returns_cached_value_without_http(): void {
		$cached = array(
			'tracked'    => true,
			'products'   => array( 1 ),
			'categories' => array(),
		);
		Functions\when( 'get_transient' )->justReturn( $cached );

		Functions\expect( 'wp_remote_get' )->never();

		$this->assertSame( $cached, $this->client()->get_deleted_entities() );
	}

	public function test_get_deleted_entities_force_refresh_bypasses_cache(): void {
		Functions\expect( 'get_transient' )->never();
		Functions\when( 'set_transient' )->justReturn( true );

		$json = wp_json_encode_stub(
			array(
				'v'          => 1,
				'products'   => array(),
				'categories' => array(),
			)
		);
		Functions\expect( 'wp_remote_get' )->once()->andReturn( $this->json_response( $json ) );

		$result = $this->client()->get_deleted_entities( true );

		$this->assertTrue( $result['tracked'] );
		$this->assertSame( array(), $result['products'] );
	}

	public function test_get_deleted_entities_marked_404_means_untracked_store_and_is_cached(): void {
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'wp_remote_get' )->justReturn(
			array(
				'code' => 404,
				'body' => wp_json_encode_stub( array( 'error' => 'store-not-tracked' ) ),
			)
		);

		// "Never installed the app" is a definite answer worth caching too.
		Functions\expect( 'set_transient' )
			->once()
			->with( 'fvrh404_deleted_' . self::STORE_ID, \Mockery::type( 'array' ), 3600 );

		$result = $this->client()->get_deleted_entities();

		$this->assertFalse( $result['tracked'] );
		$this->assertSame( array(), $result['products'] );
		$this->assertSame( array(), $result['categories'] );
	}

	public function test_get_deleted_entities_unmarked_404_stays_indeterminate(): void {
		Functions\when( 'get_transient' )->justReturn( false );
		// A routing 404 (endpoint not deployed, proxy) carries no marker body —
		// it must NOT be read as "store not tracked".
		Functions\when( 'wp_remote_get' )->justReturn(
			array(
				'code' => 404,
				'body' => wp_json_encode_stub(
					array(
						'message'    => 'Route GET:/api/storefront/deleted/130416012 not found',
						'error'      => 'Not Found',
						'statusCode' => 404,
					)
				),
			)
		);
		Functions\expect( 'set_transient' )->never();

		$this->assertNull( $this->client()->get_deleted_entities() );
	}

	public function test_get_deleted_entities_null_and_uncached_on_wp_error(): void {
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'is_wp_error' )->justReturn( true );
		Functions\when( 'wp_remote_get' )->justReturn( 'an-error' );

		Functions\expect( 'set_transient' )->never();

		$this->assertNull( $this->client()->get_deleted_entities() );
	}

	public function test_get_deleted_entities_null_on_unexpected_status(): void {
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'wp_remote_get' )->justReturn(
			array(
				'code' => 503,
				'body' => 'service unavailable',
			)
		);
		Functions\expect( 'set_transient' )->never();

		$this->assertNull( $this->client()->get_deleted_entities() );
	}

	public function test_get_deleted_entities_null_on_malformed_json(): void {
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'wp_remote_get' )->justReturn( $this->json_response( '{not-json' ) );
		Functions\expect( 'set_transient' )->never();

		$this->assertNull( $this->client()->get_deleted_entities() );
	}

	public function test_get_deleted_entities_null_on_missing_id_lists(): void {
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'wp_remote_get' )->justReturn(
			$this->json_response( wp_json_encode_stub( array( 'v' => 1 ) ) )
		);
		Functions\expect( 'set_transient' )->never();

		$this->assertNull( $this->client()->get_deleted_entities() );
	}

	public function test_clear_deleted_cache_deletes_the_transient(): void {
		Functions\expect( 'delete_transient' )
			->once()
			->with( 'fvrh404_deleted_' . self::STORE_ID );

		$this->client()->clear_deleted_cache();
	}

	public function test_get_app_installed_parses_true_and_caches_wrapped_array(): void {
		Functions\when( 'get_transient' )->justReturn( false );

		$json = wp_json_encode_stub(
			array(
				'v'         => 1,
				'installed' => true,
			)
		);

		Functions\expect( 'wp_remote_get' )
			->once()
			->with(
				'https://redirect-manager-dev.up.railway.app/api/storefront/app-status/' . self::STORE_ID,
				\Mockery::type( 'array' )
			)
			->andReturn( $this->json_response( $json ) );

		// The flag is cached wrapped in an array, so a cached definite `false`
		// stays distinguishable from get_transient()'s missing-key `false`.
		Functions\expect( 'set_transient' )
			->once()
			->with( 'fvrh404_app_status_' . self::STORE_ID, array( 'installed' => true ), 10800 );

		$this->assertTrue( $this->client()->get_app_installed() );
	}

	public function test_get_app_installed_parses_false_and_still_caches_wrapped_array(): void {
		Functions\when( 'get_transient' )->justReturn( false );

		$json = wp_json_encode_stub(
			array(
				'v'         => 1,
				'installed' => false,
			)
		);
		Functions\when( 'wp_remote_get' )->justReturn( $this->json_response( $json ) );

		// "Definitely not installed" is a real answer worth caching too.
		Functions\expect( 'set_transient' )
			->once()
			->with( 'fvrh404_app_status_' . self::STORE_ID, array( 'installed' => false ), 10800 );

		$this->assertFalse( $this->client()->get_app_installed() );
	}

	public function test_get_app_installed_returns_cached_value_without_http(): void {
		// A cached wrapped `false` must short-circuit the fetch — the tri-state
		// read may not mistake it for "nothing cached".
		Functions\when( 'get_transient' )->justReturn( array( 'installed' => false ) );

		Functions\expect( 'wp_remote_get' )->never();
		Functions\expect( 'set_transient' )->never();

		$this->assertFalse( $this->client()->get_app_installed() );
	}

	public function test_get_app_installed_force_refresh_bypasses_cache(): void {
		Functions\expect( 'get_transient' )->never();
		Functions\when( 'set_transient' )->justReturn( true );

		$json = wp_json_encode_stub(
			array(
				'v'         => 1,
				'installed' => true,
			)
		);
		Functions\expect( 'wp_remote_get' )->once()->andReturn( $this->json_response( $json ) );

		$this->assertTrue( $this->client()->get_app_installed( true ) );
	}

	public function test_get_app_installed_null_and_uncached_on_route_absent_404(): void {
		Functions\when( 'get_transient' )->justReturn( false );
		// Until the prod promotion (S9 gate) the route 404s on the shipped
		// default base URL: that must stay indeterminate — never a cached
		// "false" that would stick for an hour after the endpoint goes live.
		Functions\when( 'wp_remote_get' )->justReturn(
			array(
				'code' => 404,
				'body' => wp_json_encode_stub(
					array(
						'message'    => 'Route GET:/api/storefront/app-status/130416012 not found',
						'error'      => 'Not Found',
						'statusCode' => 404,
					)
				),
			)
		);
		Functions\expect( 'set_transient' )->never();

		$this->assertNull( $this->client()->get_app_installed() );
	}

	public function test_get_app_installed_null_on_unexpected_status(): void {
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'wp_remote_get' )->justReturn(
			array(
				'code' => 503,
				'body' => 'service unavailable',
			)
		);
		Functions\expect( 'set_transient' )->never();

		$this->assertNull( $this->client()->get_app_installed() );
	}

	public function test_get_app_installed_null_and_uncached_on_wp_error(): void {
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'is_wp_error' )->justReturn( true );
		Functions\when( 'wp_remote_get' )->justReturn( 'an-error' );

		Functions\expect( 'set_transient' )->never();

		$this->assertNull( $this->client()->get_app_installed() );
	}

	public function test_get_app_installed_null_on_malformed_json(): void {
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'wp_remote_get' )->justReturn( $this->json_response( '{not-json' ) );
		Functions\expect( 'set_transient' )->never();

		$this->assertNull( $this->client()->get_app_installed() );
	}

	public function test_get_app_installed_null_on_missing_installed_key(): void {
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'wp_remote_get' )->justReturn(
			$this->json_response( wp_json_encode_stub( array( 'v' => 1 ) ) )
		);
		Functions\expect( 'set_transient' )->never();

		$this->assertNull( $this->client()->get_app_installed() );
	}

	public function test_get_app_installed_null_on_non_boolean_installed(): void {
		// Reports are sent only on `true`: a string must not be cast to it.
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\expect( 'set_transient' )->never();
		Functions\when( 'wp_remote_get' )->justReturn(
			$this->json_response(
				wp_json_encode_stub(
					array(
						'v'         => 1,
						'installed' => 'false',
					)
				)
			)
		);

		$this->assertNull( $this->client()->get_app_installed() );
	}

	public function test_peek_app_installed_null_on_non_boolean_cached_flag(): void {
		Functions\when( 'get_transient' )->justReturn( array( 'installed' => 'yes' ) );

		$this->assertNull( $this->client()->peek_app_installed() );
	}

	public function test_clear_app_status_cache_deletes_the_transient(): void {
		Functions\expect( 'delete_transient' )
			->once()
			->with( 'fvrh404_app_status_' . self::STORE_ID );

		$this->client()->clear_app_status_cache();
	}

	public function test_peek_app_installed_null_on_bare_false_transient(): void {
		// get_transient() returns a bare `false` for a missing key — that means
		// "nothing cached" (null), never "definitely not installed".
		Functions\when( 'get_transient' )->justReturn( false );

		$this->assertNull( $this->client()->peek_app_installed() );
	}

	public function test_peek_app_installed_false_for_wrapped_false(): void {
		Functions\when( 'get_transient' )->justReturn( array( 'installed' => false ) );

		$this->assertFalse( $this->client()->peek_app_installed() );
	}

	public function test_peek_app_installed_true_for_wrapped_true(): void {
		Functions\when( 'get_transient' )->justReturn( array( 'installed' => true ) );

		$this->assertTrue( $this->client()->peek_app_installed() );
	}

	public function test_peek_app_installed_null_on_unwrapped_junk(): void {
		Functions\when( 'get_transient' )->justReturn( 'yes' );

		$this->assertNull( $this->client()->peek_app_installed() );
	}

	public function test_report_404_posts_non_blocking_with_referrer(): void {
		$captured = array();
		Functions\expect( 'wp_remote_post' )
			->once()
			->andReturnUsing(
				static function ( $url, $args ) use ( &$captured ) {
					$captured['url']  = $url;
					$captured['args'] = $args;
					return array();
				}
			);

		$this->client()->report_404( '/missing-page', 'https://ref.example' );

		$this->assertSame(
			'https://redirect-manager-dev.up.railway.app/api/storefront/404',
			$captured['url']
		);
		$this->assertFalse( $captured['args']['blocking'], 'reports must be fire-and-forget' );
		$this->assertSame( 1, $captured['args']['timeout'] );

		$body = json_decode( $captured['args']['body'], true );
		$this->assertSame( self::STORE_ID, $body['storeId'] );
		$this->assertSame( '/missing-page', $body['urlPath'] );
		$this->assertSame( 'https://ref.example', $body['referrer'] );
	}

	public function test_report_404_omits_empty_referrer(): void {
		$captured = array();
		Functions\expect( 'wp_remote_post' )
			->once()
			->andReturnUsing(
				static function ( $url, $args ) use ( &$captured ) {
					$captured['args'] = $args;
					return array();
				}
			);

		$this->client()->report_404( '/missing-page' );

		$body = json_decode( $captured['args']['body'], true );
		$this->assertArrayNotHasKey( 'referrer', $body );
	}

	public function test_report_404_skips_empty_url_path(): void {
		// An empty path would fail the backend's min(1) validation and, being
		// fire-and-forget, be silently dropped — so don't send at all.
		Functions\expect( 'wp_remote_post' )->never();

		$this->client()->report_404( '' );
	}

	public function test_report_hit_skips_empty_source_path(): void {
		Functions\expect( 'wp_remote_post' )->never();

		$this->client()->report_hit( '' );
	}

	public function test_report_404_clamps_overlong_fields_to_backend_max(): void {
		$captured = array();
		Functions\expect( 'wp_remote_post' )
			->once()
			->andReturnUsing(
				static function ( $url, $args ) use ( &$captured ) {
					$captured['args'] = $args;
					return array();
				}
			);

		$long_path     = '/' . str_repeat( 'a', 3000 );
		$long_referrer = 'https://ref.example/' . str_repeat( 'b', 3000 );
		$this->client()->report_404( $long_path, $long_referrer );

		$body = json_decode( $captured['args']['body'], true );
		$this->assertSame( 2048, mb_strlen( $body['urlPath'] ) );
		$this->assertSame( 2048, mb_strlen( $body['referrer'] ) );
	}

	public function test_report_hit_posts_non_blocking_body(): void {
		$captured = array();
		Functions\expect( 'wp_remote_post' )
			->once()
			->andReturnUsing(
				static function ( $url, $args ) use ( &$captured ) {
					$captured['url']  = $url;
					$captured['args'] = $args;
					return array();
				}
			);

		$this->client()->report_hit( '/promo' );

		$this->assertSame(
			'https://redirect-manager-dev.up.railway.app/api/storefront/hit',
			$captured['url']
		);
		$this->assertFalse( $captured['args']['blocking'] );

		$body = json_decode( $captured['args']['body'], true );
		$this->assertSame( self::STORE_ID, $body['storeId'] );
		$this->assertSame( '/promo', $body['sourcePath'] );
		// Marks the hit as a real WordPress 301 so the backend counts it
		// separately from in-store Ecwid navigations (parent-side Ask C).
		$this->assertSame( 'wp-layer', $body['source'] );
	}
}

/**
 * Local JSON encoder for building fixtures (the client uses wp_json_encode,
 * which Brain Monkey aliases to json_encode inside the tests).
 *
 * @param array<string,mixed> $data Data to encode.
 * @return string
 */
function wp_json_encode_stub( array $data ): string {
	return json_encode( $data );
}
