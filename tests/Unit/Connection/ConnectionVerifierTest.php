<?php
/**
 * Unit tests for the connection verifier.
 *
 * @package ForestValley\RedirectHelper
 */

declare( strict_types=1 );

namespace ForestValley\RedirectHelper\Tests\Unit\Connection;

use Brain\Monkey;
use Brain\Monkey\Functions;
use ForestValley\RedirectHelper\Api\BackendClient;
use ForestValley\RedirectHelper\Api\EcwidCatalogClient;
use ForestValley\RedirectHelper\Connection\ConnectionVerifier;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * Exercises the catalog-auth verdict and the best-effort app-status refresh by
 * routing the mocked HTTP layer on URL.
 */
final class ConnectionVerifierTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const STORE_ID = 130416012;

	/**
	 * Response returned for the backend app-status request.
	 *
	 * @var array<string,mixed>
	 */
	private array $app_status_response;

	/**
	 * URLs requested through wp_remote_get(), in order.
	 *
	 * @var array<int,string>
	 */
	private array $requested = array();

	/**
	 * Values written through set_transient(), keyed by name.
	 *
	 * @var array<string,mixed>
	 */
	private array $stored = array();

	/**
	 * Response returned for the catalog ping request.
	 *
	 * @var array<string,mixed>
	 */
	private array $catalog_response;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		// The app is installed and the catalog accepts the token by default.
		$this->app_status_response = array(
			'code' => 200,
			'body' => json_encode(
				array(
					'v'         => 1,
					'installed' => true,
				)
			),
		);
		$this->catalog_response    = array( 'code' => 200 );
		$this->requested           = array();
		$this->stored              = array();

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
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) {
				$this->stored[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_remote_get' )->alias(
			function ( $url ) {
				$this->requested[] = $url;
				return false !== strpos( $url, '/api/storefront/app-status/' )
					? $this->app_status_response
					: $this->catalog_response;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function verifier(): ConnectionVerifier {
		return new ConnectionVerifier(
			new BackendClient( self::STORE_ID, 'https://backend.test' ),
			new EcwidCatalogClient( self::STORE_ID, 'public_token' )
		);
	}

	public function test_ok_refreshes_the_app_status_cache(): void {
		$this->assertSame( ConnectionVerifier::OK, $this->verifier()->verify() );
		$this->assertSame(
			array( 'installed' => true ),
			$this->stored[ 'fvrh404_app_status_' . self::STORE_ID ] ?? null
		);
	}

	public function test_ok_even_when_the_backend_does_not_answer(): void {
		$this->app_status_response = array(
			'code' => 503,
			'body' => '',
		);

		// Best-effort: the connection stands and nothing is cached.
		$this->assertSame( ConnectionVerifier::OK, $this->verifier()->verify() );
		$this->assertSame( array(), $this->stored );
	}

	public function test_auth_failed_when_catalog_rejects_token(): void {
		$this->catalog_response = array( 'code' => 401 );

		$this->assertSame( ConnectionVerifier::AUTH_FAILED, $this->verifier()->verify() );
		$this->assert_backend_not_contacted();
	}

	public function test_catalog_unreachable_on_unexpected_catalog_status(): void {
		$this->catalog_response = array( 'code' => 500 );

		$this->assertSame( ConnectionVerifier::CATALOG_UNREACHABLE, $this->verifier()->verify() );
		$this->assert_backend_not_contacted();
	}

	private function assert_backend_not_contacted(): void {
		foreach ( $this->requested as $url ) {
			$this->assertStringNotContainsString( 'backend.test', $url );
		}
	}
}
