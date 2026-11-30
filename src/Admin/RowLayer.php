<?php
/**
 * Derives which URL layer a 404-log row can be fixed at, and where to route it.
 *
 * @package ForestValley\RedirectHelper
 */

declare( strict_types=1 );

namespace ForestValley\RedirectHelper\Admin;

use ForestValley\RedirectHelper\Upsell\DeepLink;
use ForestValley\RedirectHelper\Url\UrlClassifier;
use ForestValley\RedirectHelper\Verdict\VerdictChecker;

defined( 'ABSPATH' ) || exit;

/**
 * Which URL layers a 404-log row touches, made visible per row.
 *
 * Every logged row is a 404 that WordPress itself served, so the free plugin's
 * 301 can fix that exact URL on every row. What is *derived* here (from the
 * row's classification and, for routing, its catalog verdict — there is no
 * stored "layer" column) is whether the row is also an Ecwid store URL:
 *
 *  - **WordPress** — ordinary WP URLs (the classifier's `wp-page`). Fully
 *    fixed by the free 301.
 *  - **Storefront** — Ecwid product/category URLs. The free 301 fixes the URL
 *    when it is requested from WordPress; the same product/category can also
 *    be reached by links followed *inside* the embedded store, which render in
 *    the visitor's browser and never reach WordPress — that side, and
 *    automatic deleted-product redirects, are the paid app's job.
 *
 * Store rows therefore get the free "Create redirect" plus a secondary,
 * labelled deep link into the app. **Surface, never perform** — this class only
 * decides where a link points; it never writes a redirect.
 *
 * Reused beyond the per-row split: F4's counted CTA counts the storefront-layer
 * rows via {@see self::for_classification()}. See `specs/helper-as-funnel-plan.md`
 * for the capability line F2–F5 obey.
 */
final class RowLayer {

	/**
	 * WordPress-only — fully fixed by the free plugin's own 301s.
	 *
	 * @var string
	 */
	public const LAYER_WP = 'wp';

	/**
	 * An Ecwid store URL — fixable here by a 301; its in-store side needs the app.
	 *
	 * @var string
	 */
	public const LAYER_STOREFRONT = 'storefront';

	/**
	 * The classifications that are Ecwid store URLs (product/category), which
	 * also have a storefront-layer side. Anything else is WordPress-only.
	 *
	 * @return string[] {@see UrlClassifier} TYPE_* values.
	 */
	public static function storefront_classifications(): array {
		return array( UrlClassifier::TYPE_PRODUCT, UrlClassifier::TYPE_CATEGORY );
	}

	/**
	 * The layer a row with the given classification can be fixed at.
	 *
	 * Only Ecwid product/category URLs count as storefront; anything else
	 * (including an unknown classification) is WordPress-only. Either way the
	 * free "Create redirect" action applies.
	 *
	 * @param string $classification One of the {@see UrlClassifier} TYPE_* values.
	 * @return string Self::LAYER_WP or self::LAYER_STOREFRONT.
	 */
	public static function for_classification( string $classification ): string {
		return in_array( $classification, self::storefront_classifications(), true )
			? self::LAYER_STOREFRONT
			: self::LAYER_WP;
	}

	/**
	 * Human label for a layer badge.
	 *
	 * @param string $layer Self::LAYER_WP or self::LAYER_STOREFRONT.
	 * @return string
	 */
	public static function label( string $layer ): string {
		return self::LAYER_STOREFRONT === $layer
			? __( 'WordPress + app', 'forest-valley-redirect-404-helper-for-ecwid' )
			: __( 'WordPress', 'forest-valley-redirect-404-helper-for-ecwid' );
	}

	/**
	 * The deep-link target a storefront-layer row should route to.
	 *
	 * A row confirmed to be a *deleted* catalog entity routes to the app's
	 * deleted-product auto-redirect screen; every other storefront row routes to
	 * the general storefront-layer redirect editor.
	 *
	 * @param string $verdict The row's catalog verdict (may be empty).
	 * @return string A {@see DeepLink} TARGET_* key.
	 */
	public static function deep_link_target( string $verdict ): string {
		return VerdictChecker::VERDICT_DELETED === $verdict
			? DeepLink::TARGET_DELETED_REDIRECTS
			: DeepLink::TARGET_STOREFRONT_LAYER;
	}
}
