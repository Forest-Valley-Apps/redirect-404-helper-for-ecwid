<?php
/**
 * Unit tests for the Plugin bootstrap class.
 *
 * @package ForestValley\RedirectHelper
 */

declare( strict_types=1 );

namespace ForestValley\RedirectHelper\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use ForestValley\RedirectHelper\Log\Schema;
use ForestValley\RedirectHelper\Plugin;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * Proves the test harness runs and the scaffold wires up correctly.
 */
final class PluginTest extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_instance_returns_singleton(): void {
		$this->assertSame( Plugin::instance(), Plugin::instance() );
	}

	public function test_version_constant_matches_header(): void {
		$this->assertSame( '1.0.0', Plugin::VERSION );
	}

	public function test_register_wires_admin_pages_in_admin(): void {
		Functions\when( 'is_admin' )->justReturn( true );
		// Schema is current — the admin-side update check must not migrate.
		Functions\when( 'get_option' )->justReturn( Schema::DB_VERSION );
		// Cron already scheduled — no re-scheduling from the admin self-heal.
		Functions\when( 'wp_next_scheduled' )->justReturn( time() + 100 );

		Actions\expectAdded( 'admin_menu' )->once();
		Actions\expectAdded( 'admin_enqueue_scripts' )->once();
		Actions\expectAdded( 'admin_post_fvrh404_connect' )->once();
		Actions\expectAdded( 'admin_post_fvrh404_refresh' )->once();
		Actions\expectAdded( 'admin_post_fvrh404_disconnect' )->once();
		Actions\expectAdded( 'admin_post_fvrh404_export_csv' )->once();
		Actions\expectAdded( 'admin_post_fvrh404_redirect_add' )->once();
		Actions\expectAdded( 'admin_post_fvrh404_redirect_toggle' )->once();
		Actions\expectAdded( 'admin_post_fvrh404_redirect_delete' )->once();
		Actions\expectAdded( 'admin_post_fvrh404_dismiss_collisions' )->once();
		Actions\expectAdded( 'admin_post_fvrh404_dismiss_cta' )->once();
		Actions\expectAdded( 'admin_notices' )->once();
		Actions\expectAdded( 'fvrh404_hourly_tasks' )->once();
		Actions\expectAdded( 'save_post' )->once();
		Actions\expectAdded( 'fvrh404_collision_scan' )->once();
		Actions\expectAdded( 'template_redirect' )->never();

		Plugin::instance()->register();
	}

	public function test_register_wires_redirector_and_404_capture_on_front_end(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		// The schema/cron self-heal runs on the front end too (network
		// activation, new subsites, background auto-updates): current here.
		Functions\when( 'get_option' )->justReturn( Schema::DB_VERSION );
		Functions\when( 'wp_next_scheduled' )->justReturn( time() + 100 );

		Actions\expectAdded( 'admin_menu' )->never();
		Actions\expectAdded( 'admin_enqueue_scripts' )->never();
		Actions\expectAdded( 'admin_post_fvrh404_connect' )->never();
		Actions\expectAdded( 'admin_post_fvrh404_refresh' )->never();
		Actions\expectAdded( 'admin_post_fvrh404_disconnect' )->never();
		Actions\expectAdded( 'admin_notices' )->never();
		// The cron callbacks and the collision hooks must exist on every
		// request type.
		Actions\expectAdded( 'fvrh404_hourly_tasks' )->once();
		Actions\expectAdded( 'save_post' )->once();
		Actions\expectAdded( 'fvrh404_collision_scan' )->once();
		// Once for the manual-301 redirector, once for the 404 capture.
		Actions\expectAdded( 'template_redirect' )->twice();

		Plugin::instance()->register();
	}

	public function test_activate_migrates_the_schema_and_schedules_cron(): void {
		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'get_charset_collate' )->andReturn( '' );
		$GLOBALS['wpdb'] = $wpdb;

		// Once per table: the 404 log and the manual redirects.
		Functions\expect( 'dbDelta' )->twice();
		Functions\expect( 'update_option' )
			->once()
			->with( Schema::VERSION_OPTION, Schema::DB_VERSION, true );
		Functions\expect( 'wp_next_scheduled' )->once()->andReturn( false );
		Functions\expect( 'wp_schedule_event' )
			->once()
			->with( Mockery::type( 'int' ), 'hourly', 'fvrh404_hourly_tasks' );

		Plugin::activate();

		unset( $GLOBALS['wpdb'] );
	}

	public function test_deactivate_clears_the_cron_events(): void {
		Functions\expect( 'wp_clear_scheduled_hook' )
			->once()
			->with( 'fvrh404_hourly_tasks' );
		Functions\expect( 'wp_clear_scheduled_hook' )
			->once()
			->with( 'fvrh404_collision_scan' );

		Plugin::deactivate();
	}

	public function test_register_creates_missing_tables_on_the_front_end(): void {
		// A subsite of a network activation: no schema version recorded yet,
		// first request is a front-end one. The tables must be created before
		// the redirector or the 404 capture can query them.
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'get_option' )->justReturn( '' );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );

		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_2_';
		$wpdb->shouldReceive( 'get_charset_collate' )->andReturn( '' );
		$GLOBALS['wpdb'] = $wpdb;

		Functions\expect( 'dbDelta' )->twice();
		Functions\expect( 'update_option' )
			->once()
			->with( Schema::VERSION_OPTION, Schema::DB_VERSION, true );
		Functions\expect( 'wp_schedule_event' )
			->once()
			->with( Mockery::type( 'int' ), 'hourly', 'fvrh404_hourly_tasks' );

		Plugin::instance()->register();

		unset( $GLOBALS['wpdb'] );
	}
}
