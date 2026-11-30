<?php
/**
 * Unit tests for the mbstring-free text helpers.
 *
 * @package ForestValley\RedirectHelper
 */

declare( strict_types=1 );

namespace ForestValley\RedirectHelper\Tests\Unit\Support;

use ForestValley\RedirectHelper\Support\Text;
use PHPUnit\Framework\TestCase;

/**
 * Covers both the mbstring path and the fallback used on hosts without it.
 */
final class TextTest extends TestCase {

	public function test_short_strings_are_returned_unchanged(): void {
		$this->assertSame( '/gone', Text::truncate( '/gone', 10 ) );
		$this->assertSame( '/gone', Text::truncate_without_mbstring( '/gone', 10 ) );
	}

	public function test_fallback_matches_mbstring_on_multibyte_input(): void {
		$value = '/Крутой-Товар-p123/' . str_repeat( 'ü', 50 );

		foreach ( array( 0, 1, 5, 13, 30, 69, 70, 200 ) as $max ) {
			$this->assertSame(
				mb_substr( $value, 0, $max, 'UTF-8' ),
				Text::truncate_without_mbstring( $value, $max ),
				"max={$max}"
			);
			$this->assertSame( mb_substr( $value, 0, $max, 'UTF-8' ), Text::truncate( $value, $max ) );
		}
	}

	public function test_fallback_clamps_long_ascii_to_the_field_limit(): void {
		$this->assertSame( 2048, strlen( Text::truncate_without_mbstring( str_repeat( 'a', 5000 ), 2048 ) ) );
	}

	public function test_fallback_byte_cuts_invalid_utf8(): void {
		$value = str_repeat( "\xff", 10 );
		$this->assertSame( str_repeat( "\xff", 4 ), Text::truncate_without_mbstring( $value, 4 ) );
	}

	public function test_fallback_handles_limits_above_the_pcre_quantifier_cap(): void {
		$value = str_repeat( 'ü', 70000 );

		$this->assertSame( 66000, mb_strlen( Text::truncate_without_mbstring( $value, 66000 ), 'UTF-8' ) );
		$this->assertSame( $value, Text::truncate_without_mbstring( $value, 131070 ) );
	}

	public function test_fallback_returns_empty_for_non_positive_limits(): void {
		$this->assertSame( '', Text::truncate_without_mbstring( 'abcdef', 0 ) );
		$this->assertSame( '', Text::truncate_without_mbstring( 'abcdef', -2 ) );
	}
}
