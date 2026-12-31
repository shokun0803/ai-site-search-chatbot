<?php
/**
 * Text helpers.
 *
 * @package AI_Site_Search_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Text helpers.
 */
final class AISCB_Text {
	/**
	 * Normalizes tags, spacing, and letter case so equal messages compare as
	 * equal.
	 *
	 * @param string $message Visitor message.
	 * @return string
	 */
	public static function normalize_message_for_cache( string $message ): string {
		$message = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $message ) ) );

		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $message, 'UTF-8' ) : strtolower( $message );
	}

	/**
	 * Returns the length of a text in characters.
	 *
	 * @param string $value Value to process.
	 * @return int
	 */
	public static function unicode_length( string $value ): int {
		if ( '' === $value ) {
			return 0;
		}

		return preg_match_all( '/./u', $value );
	}

	/**
	 * Shortens text for an AI prompt. The limit is in bytes, which tracks token
	 * cost more evenly across languages than characters do.
	 *
	 * @param string $text  Text to process.
	 * @param int    $limit Upper limit.
	 * @return string
	 */
	public static function trim_text_for_prompt( string $text, int $limit ): string {
		$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );

		if ( '' === $text ) {
			return '';
		}

		if ( strlen( $text ) > $limit ) {
			$text = substr( $text, 0, $limit );

			// Drop the rest of a character that was cut in half.
			while ( '' !== $text && 1 !== preg_match( '//u', $text ) ) {
				$text = substr( $text, 0, -1 );
			}

			$text .= '...';
		}

		return $text;
	}
}
