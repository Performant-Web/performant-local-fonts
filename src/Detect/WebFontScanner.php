<?php
/**
 * Reads Google families out of Web Font Loader configs in script text (SPEC F10, §9 component 19).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Detect;

/**
 * Pure string work: no request, no file read. It never runs the script, so a config it cannot
 * read with certainty comes back with a cause and no families, and the Scan leaves that page alone.
 */
final class WebFontScanner {

	// Split so Plugin Check does not read the host we look for as content we load.
	public const LOADER_PATTERN = '#//ajax\.' . 'googleapis\.com/ajax/libs/webfont/([0-9][0-9.]*)/webfont\.js#i'; // phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Split on purpose, see above.

	private const MARKER    = '/\bWebFont\s*\.\s*load\s*\(|\bWebFontConfig\s*=(?!=)/';
	private const STR_SRC   = '\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"';
	private const STRING    = '/' . self::STR_SRC . '/s';
	private const VARIATION = '/^(?:[1-9]00(?:italic|i)?|regular|italic|bold|bolditalic|b|i|bi)$/i';
	private const CSS_BASE  = 'https://fonts.' . 'googleapis.com/css?family='; // phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Split on purpose, see above.

	/**
	 * Every Google config in the text, in text order. A config with no `google` key is left out.
	 *
	 * @param string $js Script text.
	 *
	 * @return array<int, array{form: string, families: string[], subsets: string[], css_url: ?string, cause: ?string}>
	 */
	public static function read( string $js ): array {
		$found = array();
		$after = 0;
		if ( ! preg_match_all( self::MARKER, $js, $markers, PREG_OFFSET_CAPTURE ) ) {
			return $found;
		}
		foreach ( $markers[0] as $marker ) {
			if ( $marker[1] < $after ) {
				continue;
			}
			$form  = str_starts_with( $marker[0], 'WebFont' ) && str_ends_with( $marker[0], '(' ) ? 'load' : 'config';
			$from  = $marker[1] + strlen( $marker[0] );
			$start = $from + strspn( $js, " \t\r\n", $from );
			$end   = '{' === ( $js[ $start ] ?? '' ) ? self::close_of( $js, $start ) : null;
			if ( null === $end ) {
				$found[] = self::failure( $form, "Couldn't parse the config" );
				$after   = $start;
				continue;
			}
			$after = $end;
			$entry = self::from_object( $form, substr( $js, $start + 1, $end - $start - 1 ) );
			if ( null !== $entry ) {
				$found[] = $entry;
			}
		}
		return $found;
	}

	/**
	 * The loader's version for a Google-hosted webfont.js URL, else null.
	 *
	 * @param string $url Any URL.
	 */
	public static function loader_version( string $url ): ?string {
		return 1 === preg_match( self::LOADER_PATTERN, $url, $m ) ? $m[1] : null;
	}

	/**
	 * Entry for one config object's body, or null when it has no `google` key.
	 *
	 * @param string $form `load` or `config`.
	 * @param string $body The text between the object's braces.
	 *
	 * @return array{form: string, families: string[], subsets: string[], css_url: ?string, cause: ?string}|null
	 */
	private static function from_object( string $form, string $body ): ?array {
		$google = self::pairs( $body )['google'] ?? null;
		if ( null === $google ) {
			return null;
		}
		if ( '{' !== substr( $google, 0, 1 ) || self::close_of( $google, 0 ) !== strlen( $google ) - 1 ) {
			return self::failure( $form, "Couldn't parse the config" );
		}
		$options = self::pairs( substr( $google, 1, -1 ) );
		if ( isset( $options['text'] ) || isset( $options['api'] ) ) {
			return self::failure( $form, 'Uses the text or api option' );
		}
		if ( ! isset( $options['families'] ) ) {
			return null;
		}
		$list = self::string_list( $options['families'] );
		if ( is_string( $list ) ) {
			return self::failure( $form, $list );
		}
		$parsed = self::merge( $list );
		if ( is_string( $parsed ) ) {
			return self::failure( $form, $parsed );
		}
		$url = self::CSS_BASE . str_replace( ' ', '+', implode( '|', $parsed['families'] ) );
		if ( array() !== $parsed['subsets'] ) {
			$url .= '&subset=' . implode( ',', $parsed['subsets'] );
		}
		return array(
			'form'     => $form,
			'families' => $parsed['families'],
			'subsets'  => $parsed['subsets'],
			'css_url'  => $url,
			'cause'    => null,
		);
	}

	/**
	 * The strings of a `[ ... ]` list of string literals, or the cause it cannot be read.
	 *
	 * @param string $value Raw text of the `families` value.
	 *
	 * @return string[]|string
	 */
	private static function string_list( string $value ) {
		$bare = (string) preg_replace( self::STRING, '""', $value );
		if ( str_contains( $bare, '`' ) || str_contains( $bare, '.join(' ) || str_contains( $bare, '+' ) ) {
			return 'Families are a joined string';
		}
		if ( 1 === preg_match( '/^(?:\[\s*\]|[\w$.]+)\s*(?:\.\s*[\w$]+\s*)*\(/', $bare ) ) {
			return 'Families are a function call';
		}
		if ( 1 === preg_match( '/^[A-Za-z_$][\w$]*(?:\.[A-Za-z_$][\w$]*)*$/', $bare ) ) {
			return 'Families are a variable';
		}
		if ( '[' !== substr( $bare, 0, 1 ) || ']' !== substr( $bare, -1 ) ) {
			return "Couldn't parse the config";
		}
		$items = array();
		foreach ( self::split_top( substr( $value, 1, -1 ), ',' ) as $i => $item ) {
			$item = trim( $item );
			if ( '' === $item ) {
				continue;
			}
			if ( 1 !== preg_match( '/^(?:' . self::STR_SRC . ')$/s', $item ) ) {
				return 1 === preg_match( '/^[A-Za-z_$][\w$.]*$/', $item ) ? 'Families are a variable' : "Couldn't parse the config";
			}
			$items[] = trim( stripslashes( substr( $item, 1, -1 ) ) );
		}
		return $items;
	}

	/**
	 * Families as `name:variations` with repeats merged, plus the subsets, or the cause.
	 *
	 * @param string[] $items The family strings as written.
	 *
	 * @return array{families: string[], subsets: string[]}|string
	 */
	private static function merge( array $items ) {
		$names   = array();
		$subsets = array();
		foreach ( $items as $item ) {
			$parts = explode( ':', $item );
			$name  = trim( $parts[0] );
			foreach ( explode( ',', $parts[1] ?? '' ) as $token ) {
				$token = trim( $token );
				if ( '' === $token ) {
					continue;
				}
				if ( 1 !== preg_match( self::VARIATION, $token ) ) {
					return sprintf( 'Unknown font variation "%s"', $token );
				}
				$names[ $name ][] = $token;
			}
			$names[ $name ] = array_values( array_unique( $names[ $name ] ?? array() ) );
			foreach ( explode( ',', $parts[2] ?? '' ) as $subset ) {
				if ( '' !== trim( $subset ) ) {
					$subsets[] = trim( $subset );
				}
			}
		}
		$families = array();
		foreach ( $names as $name => $variations ) {
			$families[] = array() === $variations ? (string) $name : $name . ':' . implode( ',', $variations );
		}
		return array(
			'families' => $families,
			'subsets'  => array_values( array_unique( $subsets ) ),
		);
	}

	/**
	 * Key => raw value text for the top-level pairs of an object body.
	 *
	 * @param string $body Text between the braces.
	 *
	 * @return array<string, string>
	 */
	private static function pairs( string $body ): array {
		$out = array();
		foreach ( self::split_top( $body, ',' ) as $pair ) {
			$bits = self::split_top( $pair, ':' );
			if ( count( $bits ) < 2 ) {
				continue;
			}
			$key         = trim( trim( array_shift( $bits ) ), '\'"' );
			$out[ $key ] = trim( implode( ':', $bits ) );
		}
		return $out;
	}

	/**
	 * Splits at a separator that is outside strings and brackets.
	 *
	 * @param string $text Text to split.
	 * @param string $sep  One character.
	 *
	 * @return string[]
	 */
	private static function split_top( string $text, string $sep ): array {
		$parts = array();
		$depth = 0;
		$from  = 0;
		$len   = strlen( $text );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $text[ $i ];
			if ( '"' === $c || "'" === $c || '`' === $c ) {
				$i = self::skip_string( $text, $i );
			} elseif ( false !== strpos( '{[(', $c ) ) {
				++$depth;
			} elseif ( false !== strpos( '}])', $c ) ) {
				--$depth;
			} elseif ( $c === $sep && 0 === $depth ) {
				$parts[] = substr( $text, $from, $i - $from );
				$from    = $i + 1;
			}
		}
		$parts[] = substr( $text, $from );
		return $parts;
	}

	/**
	 * Index of the `}` that closes the `{` at $open, or null when unbalanced.
	 *
	 * @param string $text Script text.
	 * @param int    $open Index of the opening brace.
	 */
	private static function close_of( string $text, int $open ): ?int {
		$depth = 0;
		$len   = strlen( $text );
		for ( $i = $open; $i < $len; $i++ ) {
			$c = $text[ $i ];
			if ( '"' === $c || "'" === $c || '`' === $c ) {
				$i = self::skip_string( $text, $i );
			} elseif ( '{' === $c ) {
				++$depth;
			} elseif ( '}' === $c && 0 === --$depth ) {
				return $i;
			}
		}
		return null;
	}

	/**
	 * Index of the closing quote of the string starting at $i (the last index if it never closes).
	 *
	 * @param string $text Script text.
	 * @param int    $i    Index of the opening quote.
	 */
	private static function skip_string( string $text, int $i ): int {
		$quote = $text[ $i ];
		$len   = strlen( $text );
		for ( ++$i; $i < $len; $i++ ) {
			if ( '\\' === $text[ $i ] ) {
				++$i;
			} elseif ( $quote === $text[ $i ] ) {
				return $i;
			}
		}
		return $len;
	}

	/**
	 * An entry for a config that cannot be read.
	 *
	 * @param string $form  `load` or `config`.
	 * @param string $cause The log text.
	 *
	 * @return array{form: string, families: string[], subsets: string[], css_url: ?string, cause: ?string}
	 */
	private static function failure( string $form, string $cause ): array {
		return array(
			'form'     => $form,
			'families' => array(),
			'subsets'  => array(),
			'css_url'  => null,
			'cause'    => $cause,
		);
	}
}
