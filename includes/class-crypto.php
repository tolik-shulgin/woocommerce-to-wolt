<?php
/**
 * Token encryption at rest (libsodium secretbox). Key comes from BMAGNIV_WOLT_ENC_KEY.
 * If the key changes, stored tokens cannot be read and the store must be reconnected.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BMagniv_Wolt_Crypto {

	private static function key() {
		$raw = BMagniv_Wolt_Config::enc_key();
		if ( '' === $raw ) {
			throw new RuntimeException( 'BMAGNIV_WOLT_ENC_KEY is not set' );
		}
		return sodium_crypto_generichash( 'bmagniv-wolt|' . $raw, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	public static function encrypt( $plain ) {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = sodium_crypto_secretbox( (string) $plain, $nonce, self::key() );
		return 'v1:' . base64_encode( $nonce . $box );
	}

	public static function decrypt( $stored ) {
		if ( ! is_string( $stored ) || 0 !== strpos( $stored, 'v1:' ) ) {
			return null;
		}
		$bin = base64_decode( substr( $stored, 3 ), true );
		if ( false === $bin || strlen( $bin ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}
		$nonce = substr( $bin, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = substr( $bin, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain = sodium_crypto_secretbox_open( $box, $nonce, self::key() );
		return false === $plain ? null : $plain;
	}
}
