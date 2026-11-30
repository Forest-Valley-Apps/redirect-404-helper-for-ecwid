<?php
/**
 * Multibyte-safe string helpers that do not require the mbstring extension.
 *
 * @package ForestValley\RedirectHelper
 */

declare( strict_types=1 );

namespace ForestValley\RedirectHelper\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Multibyte string operations without a hard mbstring dependency.
 *
 * The mbstring extension is optional and neither WordPress nor this plugin
 * requires it, so every multibyte operation goes through here: it uses mbstring
 * when the host has it and a PCRE-based UTF-8 fallback when it does not.
 */
final class Text {

	/**
	 * Truncate a string to at most `$max` characters (UTF-8 aware).
	 *
	 * @param string $value String to truncate.
	 * @param int    $max   Maximum length in characters.
	 * @return string
	 */
	public static function truncate( string $value, int $max ): string {
		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
			if ( mb_strlen( $value, 'UTF-8' ) <= $max ) {
				return $value;
			}

			return (string) mb_substr( $value, 0, $max, 'UTF-8' );
		}

		return self::truncate_without_mbstring( $value, $max );
	}

	/**
	 * The no-mbstring path of {@see self::truncate()}; public so it can be
	 * tested on hosts that do have mbstring.
	 *
	 * @param string $value String to truncate.
	 * @param int    $max   Maximum length in characters.
	 * @return string
	 */
	public static function truncate_without_mbstring( string $value, int $max ): string {
		// Fewer bytes than the limit means fewer characters too.
		if ( strlen( $value ) <= $max ) {
			return $value;
		}

		if ( $max <= 0 ) {
			return '';
		}

		// Invalid UTF-8 cannot be cut by character; fall back to a byte cut.
		if ( 1 !== preg_match( '//u', $value ) ) {
			return substr( $value, 0, $max );
		}

		// `.` with the `u` modifier matches one whole UTF-8 character, so the
		// cut never lands inside a multibyte sequence. PCRE caps a single
		// quantifier at 65535, so larger limits are split into full blocks
		// plus a remainder.
		$block   = 65535;
		$full    = intdiv( $max, $block );
		$rest    = $max % $block;
		$pattern = '/^' . ( $full > 0 ? '(?:.{' . $block . '}){' . $full . '}' : '' ) . '.{0,' . $rest . '}/su';

		if ( 1 === preg_match( $pattern, $value, $matches ) ) {
			return $matches[0];
		}

		// No match means fewer than `$full` blocks of characters, which is
		// fewer than `$max` characters: the whole string fits.
		return $value;
	}
}
