<?php
/**
 * Front-end manual-301 redirector.
 *
 * @package ForestValley\RedirectHelper
 */

declare( strict_types=1 );

namespace ForestValley\RedirectHelper\Redirect;

use ForestValley\RedirectHelper\Api\BackendClient;
use ForestValley\RedirectHelper\Connection\ConnectionState;
use ForestValley\RedirectHelper\Connection\EcwidPluginDiscovery;
use ForestValley\RedirectHelper\Request\RequestPath;
use ForestValley\RedirectHelper\Url\RuleMatcher;

defined( 'ABSPATH' ) || exit;

/**
 * Serves the merchant's manual WP-layer 301s.
 *
 * These rules fire **only on requests that would otherwise render a 404** —
 * existing pages are never hijacked, and the no-latency rule holds: on a
 * normal request the hook body is a single `is_404()` call. The rules query
 * (one SELECT) and matcher run only on actual 404 renders.
 *
 * Hooked at `template_redirect` priority 5: before core's `redirect_canonical`
 * (priority 10), whose 404-permalink *guess* must not outrank an explicit
 * merchant rule, and before the 404 capture (priority 20), which must not log
 * a false 404 for a request this redirect resolves. The query flags are set
 * before any `template_redirect` priority runs, so `is_404()` is reliable here.
 *
 * Scope (kept honest in the UI too): this is the WP layer. It cannot redirect
 * *between Ecwid sub-routes* of the embedded store — those never reach the
 * server as distinct requests; that is the storefront-JS layer, i.e. the
 * hosted app's territory.
 *
 * When the merchant is connected and the paid app is installed, a served 301
 * also reports a fire-and-forget WP-layer hit to the hosted dashboard
 * ({@see self::report_hit()}) — best-effort, never on the critical path, and a
 * silent no-op otherwise.
 */
final class Redirector {

	/**
	 * How many further rules the runtime loop check follows from a destination.
	 *
	 * Browsers give up after 20 redirects (Chrome, Firefox), so a chain still
	 * going after this many hops fails for the visitor anyway: it is treated as
	 * a loop. That also catches wildcard chains that never revisit a path but
	 * grow without end (`/a/*` → `/b/a/*`, `/b/*` → `/a/b/*`).
	 *
	 * @var int
	 */
	private const MAX_CHAIN_HOPS = 20;

	/**
	 * Rule repository.
	 *
	 * @var RedirectStore
	 */
	private RedirectStore $store;

	/**
	 * Rule matcher (exact map + wildcards).
	 *
	 * @var RuleMatcher
	 */
	private RuleMatcher $matcher;

	/**
	 * Stops the request after a served redirect. `exit` in production; tests
	 * inject a throwing callable because `exit` would kill the test runner.
	 *
	 * @var callable
	 */
	private $terminator;

	/**
	 * Connect opt-in state — gates the (optional) hit report.
	 *
	 * @var ConnectionState
	 */
	private ConnectionState $state;

	/**
	 * Constructor.
	 *
	 * @param RedirectStore|null   $store      Rule repository (injectable for tests).
	 * @param RuleMatcher|null     $matcher    Matcher (injectable for tests).
	 * @param callable|null        $terminator Request terminator (injectable for tests).
	 * @param ConnectionState|null $state      Connect state (injectable for tests).
	 */
	public function __construct( ?RedirectStore $store = null, ?RuleMatcher $matcher = null, ?callable $terminator = null, ?ConnectionState $state = null ) {
		$this->store      = $store ?? new RedirectStore();
		$this->matcher    = $matcher ?? new RuleMatcher();
		$this->terminator = $terminator ?? static function (): void {
			exit;
		};
		$this->state      = $state ?? new ConnectionState();
	}

	/**
	 * Register the redirect hook.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'maybe_redirect' ), 5 );
	}

	/**
	 * 301 the current request when a rule matches its (404) path.
	 *
	 * @return void
	 */
	public function maybe_redirect(): void {
		if ( ! is_404() ) {
			return;
		}

		$path = RequestPath::current( $this->matcher );
		if ( '' === $path ) {
			return;
		}

		$lookup = $this->matcher->build_lookup( $this->store->lookup_config() );
		$match  = $this->matcher->match_path( $path, $lookup );
		if ( null === $match ) {
			return;
		}

		$destination = $this->resolve_destination( $match );
		if ( null === $destination ) {
			return;
		}

		// Both the re-prepended base_path and a wildcard's `*` suffix come from
		// the visitor's URL. A decoded `%5C` (or another character
		// wp_sanitize_redirect() strips) can turn a site-relative destination
		// into `/\/evil.com` or `/$/evil.com`, which leaves the browser at
		// `//evil.com`: another host. Refuse anything that would no longer be a
		// path on this site.
		if ( ! self::stays_on_site( $destination ) ) {
			return;
		}

		// Runtime loop backstop ({@see RedirectStore::add()} rejects loops at
		// save time; rows predating that validation could still loop). A bail
		// here falls through to the plain 404 render — strictly better than a
		// 301 the browser would chase into ERR_TOO_MANY_REDIRECTS.
		if ( $this->loops( $path, $destination, $match, $lookup ) ) {
			return;
		}

		$this->store->record_hit( (string) $match['source'] );
		$this->report_hit( (string) $match['source'] );

		// Not wp_safe_redirect(): the destination is an admin-defined redirect
		// target (manage_options + nonce-guarded CRUD, validated on save as a
		// site-relative path or absolute http(s) URL) — external hosts are an
		// intentional capability.
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		wp_redirect( $destination, 301, 'Forest Valley Redirect & 404 Helper for Ecwid' );
		( $this->terminator )();
	}

	/**
	 * Report a served WP-layer 301 hit to the hosted dashboard, but only while
	 * the merchant is connected (clicking Connect is the explicit opt-in) and
	 * the paid app is installed.
	 *
	 * Strictly best-effort and never on the critical path: the report is
	 * fire-and-forget (non-blocking, short timeout in {@see BackendClient}), and
	 * it runs only after the rule has matched on a 404 render — never on a normal
	 * request. A disconnected store, one without the app, or one with no
	 * discoverable Ecwid store id is a silent no-op. Mirrors the capture-side reporting in
	 * {@see \ForestValley\RedirectHelper\Capture\NotFoundCapture}.
	 *
	 * @param string $source_path The rule source that matched (the hit path).
	 * @return void
	 */
	private function report_hit( string $source_path ): void {
		if ( ! $this->state->is_connected() ) {
			return;
		}

		// Live store id from the Ecwid plugin (not the Connect-time snapshot),
		// in lockstep with the 404-report and verdict features.
		$discovery = EcwidPluginDiscovery::discover();
		if ( ! $discovery->has_store_id() ) {
			return;
		}

		// Only while the paid app is installed (cache-only; unknown = no), as
		// for 404 reports: the hit count is shown in the app's dashboard.
		// Authoritative flag only, not AppInstallStatus's `tracked` fallback
		// ("installed at some point").
		$client = BackendClient::for_store( $discovery->store_id() );
		if ( true !== $client->peek_app_installed() ) {
			return;
		}

		$client->report_hit( $source_path );
	}

	/**
	 * Whether a destination about to be served still points at this site.
	 *
	 * A site-relative destination must not start with `//` or `/\`, either as
	 * built or after wp_sanitize_redirect() strips characters it does not
	 * allow; browsers treat both as a protocol-relative URL on another host.
	 *
	 * @param string $destination The resolved destination.
	 * @return bool
	 */
	public static function stays_on_site( string $destination ): bool {
		// Saved destinations are a site path (`/…`) or an absolute http(s) URL.
		// An absolute URL's host was fixed by the admin at save time (wildcard
		// hosts are refused); a `://` later in a site path is visitor text.
		if ( '/' !== substr( $destination, 0, 1 ) ) {
			return true;
		}
		if ( 1 === preg_match( '#^/[/\\\\]#', $destination ) ) {
			return false;
		}
		$sanitized = wp_sanitize_redirect( $destination );

		return 1 !== preg_match( '#^/[/\\\\]#', $sanitized );
	}

	/**
	 * Whether serving this destination would (start to) loop.
	 *
	 * Three checks: the destination resolves to the very path being requested
	 * (`/old/*` → `/old/landing` requested as `/old/landing`); it lands back
	 * inside the scope of the rule that just matched (`/docs/*` → `/docs/v2/*`
	 * ⇒ `/docs/v2/v2/…` unbounded); or following the chain through other
	 * active rules, up to {@see self::MAX_CHAIN_HOPS} of them, comes back to a
	 * path already on it (`/a` → `/b`, `/b` → `/a`) or is still going when
	 * the cap runs out. A chain that ends, or leaves this site, is served: the
	 * browser follows it hop by hop.
	 *
	 * Save-time and enable-time validation ({@see RedirectStore::add()},
	 * {@see RedirectStore::set_active()}) refuse these shapes; this backstop
	 * covers rows that predate them.
	 *
	 * The walk counts every later hop that matches a rule, even though a rule
	 * only fires when its source 404s. So a rule whose source has since become
	 * a real page still counts here, and the redirect is refused (a plain 404)
	 * where it would in fact have been safe. That over-blocking is intended:
	 * it fails safe, only old rule sets can trigger it, and checking for real
	 * content at every hop would add a lookup to every 404.
	 *
	 * @param string $path        The normalized (404) request path.
	 * @param string $destination The resolved destination about to be served.
	 * @param array  $matched     The match result that produced it.
	 * @param array  $lookup      The built rule lookup for this request.
	 * @return bool
	 */
	private function loops( string $path, string $destination, array $matched, array $lookup ): bool {
		$local = $this->local_path( $destination );
		if ( null === $local ) {
			return false;
		}

		if ( $local === $path ) {
			return true;
		}

		$next = $this->matcher->match_path( $local, $lookup );
		if ( null === $next ) {
			return false;
		}
		if ( ( $next['source'] ?? null ) === ( $matched['source'] ?? null ) ) {
			return true;
		}

		$seen = array(
			$path  => true,
			$local => true,
		);

		for ( $hop = 0; $hop < self::MAX_CHAIN_HOPS; $hop++ ) {
			$hop_destination = $this->resolve_destination( $next );
			$hop_local       = null === $hop_destination ? null : $this->local_path( $hop_destination );
			if ( null === $hop_local ) {
				return false;
			}
			if ( isset( $seen[ $hop_local ] ) ) {
				return true;
			}
			$seen[ $hop_local ] = true;

			$next = $this->matcher->match_path( $hop_local, $lookup );
			if ( null === $next ) {
				return false;
			}
		}

		// Still redirecting after MAX_CHAIN_HOPS: the browser would give up first.
		return true;
	}

	/**
	 * The normalized path a destination re-enters this site as, or null when it
	 * points at another host.
	 *
	 * @param string $destination A resolved destination.
	 * @return string|null
	 */
	private function local_path( string $destination ): ?string {
		if ( '/' !== substr( $destination, 0, 1 ) ) {
			// An absolute URL on this same site re-enters this matcher like its
			// path does; any other host cannot.
			$destination = RedirectStore::same_site_path( $destination );
			if ( null === $destination ) {
				return null;
			}
		}

		return $this->matcher->normalize_path( $destination );
	}

	/**
	 * The destination a match would be served as: the doubled slash collapsed
	 * and, for a wildcard matched under a mount prefix, that prefix re-applied.
	 *
	 * @param array $rule_match A match result from {@see RuleMatcher::match_path()}.
	 * @return string|null The destination, or null when the rule has none.
	 */
	private function resolve_destination( array $rule_match ): ?string {
		if ( ! isset( $rule_match['destination'] ) || ! is_string( $rule_match['destination'] ) || '' === $rule_match['destination'] ) {
			return null;
		}

		// The matcher port faithfully reproduces the parent's `/prefix/*`
		// doubled-slash substitution quirk (pinned in RuleMatcherTest). These
		// rules are our own, not the parent's, and a `//` in a destination
		// path is never what the merchant meant — collapse it. The lookbehind
		// spares the scheme's `://` in absolute destinations.
		$destination = (string) preg_replace( '#(?<!:)//+#', '/', $rule_match['destination'] );

		// A wildcard rule matches its prefix anywhere in the path (ported
		// parity), and the matcher hands the part before it back as
		// `base_path` — the embedded-store mount. Re-prepend it to
		// site-relative destinations exactly like the parent's
		// `executeRedirect()` (redirect.js), so `/old-category/*` →
		// `/new-category/*` sends `/shop/old-category/widget` to
		// `/shop/new-category/widget`, not to a bare `/new-category/widget`.
		// Only a real mount prefix (`/shop`) is re-prepended. The matcher can
		// also hand back a `#!` base_path when a hash route matches a clean
		// wildcard — unreachable from a server request (which never carries a
		// fragment), but guarded so a Location header can never start with `#!`.
		$base_path = (string) ( $rule_match['base_path'] ?? '' );
		// A destination starting with `/` is always site-relative (saved
		// absolute URLs start with their scheme); a `://` later in it is text.
		if ( '/' === substr( $base_path, 0, 1 ) && '/' === substr( $destination, 0, 1 ) ) {
			$destination = $base_path . $destination;
		}

		return $destination;
	}
}
