<?php
/**
 * Enlace de baja sin estado: el token es un HMAC del id del suscriptor y de
 * la versión del formato, con una clave derivada de las sales de WordPress.
 * No se guarda nada en la base de datos. S4 implementará el endpoint
 * `/suscripcion/baja/<id>.<hmac>/` (y `/en/…`) usando asr_sus_verificar_token_baja().
 *
 * @package Asr_Suscripcion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Versión del formato del token. Subirla invalida todos los enlaces de baja
 * ya enviados (solo si hiciera falta rotar la clave).
 */
const ASR_SUS_BAJA_VERSION = 1;

/**
 * Clave derivada de las sales de WordPress.
 *
 * @return string
 */
function asr_sus_clave_baja(): string {
	return hash_hmac( 'sha256', 'asr-sus-baja', wp_salt( 'auth' ) . wp_salt( 'secure_auth' ) );
}

/**
 * HMAC (32 hex) de `id|versión`.
 *
 * @param int $id ID del suscriptor.
 * @return string
 */
function asr_sus_hmac_baja( int $id ): string {
	return substr( hash_hmac( 'sha256', $id . '|' . ASR_SUS_BAJA_VERSION, asr_sus_clave_baja() ), 0, 32 );
}

/**
 * Token de baja `<id>.<hmac>`.
 *
 * @param int $id ID del suscriptor.
 * @return string
 */
function asr_sus_token_baja( int $id ): string {
	return $id . '.' . asr_sus_hmac_baja( $id );
}

/**
 * Verifica un token de baja.
 *
 * @param string $token Token `<id>.<hmac>`.
 * @return int ID del suscriptor o 0 si no es válido.
 */
function asr_sus_verificar_token_baja( string $token ): int {
	if ( ! preg_match( '/^(\d{1,12})\.([a-f0-9]{32})$/', $token, $m ) ) {
		return 0;
	}
	return hash_equals( asr_sus_hmac_baja( (int) $m[1] ), $m[2] ) ? (int) $m[1] : 0;
}

/**
 * URL de baja de un suscriptor. Debe llamarse dentro de asr_sus_en_idioma()
 * para que WPML ponga el prefijo `/en/`.
 *
 * @param int $id ID del suscriptor.
 * @return string
 */
function asr_sus_url_baja( int $id ): string {
	$url = home_url( '/suscripcion/baja/' . asr_sus_token_baja( $id ) . '/' );
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro de WPML, no propio.
	return (string) apply_filters( 'wpml_permalink', $url, asr_sus_idiomas()[ asr_sus_idioma_actual() ]['wpml'] );
}
