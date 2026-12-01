<?php
/**
 * Unit tests for the redirects page's enable/disable row action.
 *
 * @package ForestValley\RedirectHelper
 */

declare( strict_types=1 );

namespace ForestValley\RedirectHelper\Tests\Unit\Admin;

use Brain\Monkey\Functions;
use ForestValley\RedirectHelper\Admin\RedirectsPage;
use ForestValley\RedirectHelper\Tests\Unit\WpdbTestCase;
use RuntimeException;

/**
 * Pins the notice handle_toggle() redirects back with: 'enabled' / 'disabled'
 * normally, and 'enable-loop' (with no write) when turning a rule back on
 * would close a redirect cycle with the other active rules.
 */
final class RedirectsPageToggleTest extends WpdbTestCase {

	/**
	 * The notice code passed to add_query_arg() on the way back.
	 *
	 * @var string|null
	 */
	private ?string $notice = null;

	protected function setUp(): void {
		parent::setUp();

		$this->notice = null;

		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
			}
		);
		Functions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'admin_url' )->alias(
			static function ( $path = '' ) {
				return 'https://example.test/wp-admin/' . $path;
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			function ( $key, $value, $url ) {
				$this->notice = $value;

				return $url;
			}
		);
		// redirect_back() ends in `exit`; throwing keeps the runner alive.
		Functions\when( 'wp_safe_redirect' )->alias(
			static function (): void {
				throw new RuntimeException( 'redirect_back' );
			}
		);
	}

	protected function tearDown(): void {
		$_GET = array();
		parent::tearDown();
	}

	/**
	 * Run handle_toggle() to its redirect.
	 *
	 * @return void
	 */
	private function toggle(): void {
		try {
			( new RedirectsPage() )->handle_toggle();
			$this->fail( 'handle_toggle() must finish by redirecting back' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'redirect_back', $e->getMessage() );
		}
	}

	public function test_enabling_a_rule_that_would_loop_is_refused_with_a_notice(): void {
		$_GET['id']    = '5';
		$_GET['state'] = '1';

		// Rule 5 is /a → /b (disabled); /b → /a is active.
		$this->wpdb->shouldReceive( 'get_row' )
			->once()
			->andReturn(
				array(
					'source'      => '/a',
					'destination' => '/b',
					'active'      => '0',
				)
			);
		$this->wpdb->shouldReceive( 'get_results' )
			->once()
			->andReturn(
				array(
					array(
						'source'      => '/b',
						'destination' => '/a',
						'is_wildcard' => '0',
					),
				)
			);
		$this->wpdb->shouldReceive( 'update' )->never();

		$this->toggle();

		$this->assertSame( 'enable-loop', $this->notice );
	}

	public function test_enabling_a_safe_rule_reports_enabled(): void {
		$_GET['id']    = '5';
		$_GET['state'] = '1';

		$this->wpdb->shouldReceive( 'get_row' )
			->once()
			->andReturn(
				array(
					'source'      => '/a',
					'destination' => '/b',
					'active'      => '0',
				)
			);
		$this->wpdb->shouldReceive( 'get_results' )->andReturn( array() );
		$this->wpdb->shouldReceive( 'update' )->once()->andReturn( 1 );

		$this->toggle();

		$this->assertSame( 'enabled', $this->notice );
	}

	public function test_disabling_never_runs_the_loop_check(): void {
		$_GET['id']    = '5';
		$_GET['state'] = '0';

		$this->wpdb->shouldReceive( 'get_row' )->never();
		$this->wpdb->shouldReceive( 'get_results' )->never();
		$this->wpdb->shouldReceive( 'update' )->once()->andReturn( 1 );

		$this->toggle();

		$this->assertSame( 'disabled', $this->notice );
	}
}
