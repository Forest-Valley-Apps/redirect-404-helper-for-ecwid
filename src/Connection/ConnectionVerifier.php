<?php
/**
 * Verifies a discovered Ecwid connection against the live services.
 *
 * @package ForestValley\RedirectHelper
 */

declare( strict_types=1 );

namespace ForestValley\RedirectHelper\Connection;

use ForestValley\RedirectHelper\Api\BackendClient;
use ForestValley\RedirectHelper\Api\EcwidCatalogClient;

defined( 'ABSPATH' ) || exit;

/**
 * Confirms a connection works against the Ecwid catalog: the discovered public
 * token must authenticate against the discovered store id. A token issued for a
 * *different* store is rejected by Ecwid's own store-scoping (401/403), so a
 * stale store-id/token pairing surfaces here; there is no additional client-side
 * cross-check.
 *
 * On success it also refreshes the cached "is the paid app installed" flag from
 * the hosted backend, so reports and app deep links work right after Connect
 * instead of after the next hourly task. That lookup is best-effort: an
 * unreachable backend never blocks the connection (the cached flag, if any, is
 * left as it was and the hourly task retries).
 *
 * The verdict is one of the result constants so the caller (the settings screen)
 * can show a specific, actionable message rather than a bare pass/fail.
 */
final class ConnectionVerifier {

	/**
	 * Result: the catalog accepted the store id and token.
	 *
	 * @var string
	 */
	public const OK = 'ok';

	/**
	 * Result: the catalog rejected the public token.
	 *
	 * @var string
	 */
	public const AUTH_FAILED = 'auth-failed';

	/**
	 * Result: the catalog could not be reached to confirm the token.
	 *
	 * @var string
	 */
	public const CATALOG_UNREACHABLE = 'catalog-unreachable';

	/**
	 * Hosted-backend client.
	 *
	 * @var BackendClient
	 */
	private BackendClient $backend;

	/**
	 * Ecwid catalog client.
	 *
	 * @var EcwidCatalogClient
	 */
	private EcwidCatalogClient $catalog;

	/**
	 * Constructor.
	 *
	 * @param BackendClient      $backend Hosted-backend client.
	 * @param EcwidCatalogClient $catalog Ecwid catalog client.
	 */
	public function __construct( BackendClient $backend, EcwidCatalogClient $catalog ) {
		$this->backend = $backend;
		$this->catalog = $catalog;
	}

	/**
	 * Run the check and return a single verdict.
	 *
	 * @return string One of the result constants.
	 */
	public function verify(): string {
		switch ( $this->catalog->verify_credentials() ) {
			case EcwidCatalogClient::AUTH_OK:
				$this->backend->get_app_installed( true );
				return self::OK;
			case EcwidCatalogClient::AUTH_FAILED:
				return self::AUTH_FAILED;
			default:
				return self::CATALOG_UNREACHABLE;
		}
	}
}
