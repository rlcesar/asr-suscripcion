<?php
/**
 * Idiomas: lista blanca es|en, detección del idioma de la página (WPML) y
 * ejecución de código en el idioma de un suscriptor (correos, confirmación).
 *
 * @package Asr_Suscripcion
 */

// Filtros y acciones de WPML (no propios): no llevan el prefijo del plugin.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Idiomas admitidos: código interno => locale de WordPress y código de WPML.
 *
 * @return array<string, array{locale:string, wpml:string}>
 */
function asr_sus_idiomas(): array {
	return array(
		'es' => array(
			'locale' => 'es_ES',
			'wpml'   => 'es',
		),
		'en' => array(
			'locale' => 'en_GB',
			'wpml'   => 'en-gb', // Código WPML del inglés en este proyecto.
		),
	);
}

/**
 * Normaliza un valor a un idioma de la lista blanca (por defecto `es`).
 *
 * @param mixed $valor Valor recibido.
 * @return string `es` o `en`.
 */
function asr_sus_idioma_valido( $valor ): string {
	$valor = is_string( $valor ) ? strtolower( substr( $valor, 0, 2 ) ) : '';
	return isset( asr_sus_idiomas()[ $valor ] ) ? $valor : 'es';
}

/**
 * Idioma de la página actual: el de WPML si está activo; si no, el del locale.
 *
 * @return string `es` o `en`.
 */
function asr_sus_idioma_actual(): string {
	$wpml = apply_filters( 'wpml_current_language', null );
	if ( is_string( $wpml ) && '' !== $wpml ) {
		return asr_sus_idioma_valido( $wpml );
	}
	return asr_sus_idioma_valido( determine_locale() );
}

/**
 * Ejecuta una función con el idioma del suscriptor (locale, textos gettext y
 * idioma de WPML para los enlaces) y lo restaura después.
 *
 * @param string   $idioma   `es` o `en`.
 * @param callable $funcion  Función a ejecutar.
 * @return mixed Lo que devuelva la función.
 */
function asr_sus_en_idioma( string $idioma, callable $funcion ) {
	$idioma    = asr_sus_idioma_valido( $idioma );
	$datos     = asr_sus_idiomas()[ $idioma ];
	$previo    = apply_filters( 'wpml_current_language', null );
	$cambiado  = false;
	$con_wpml  = is_string( $previo ) && '' !== $previo;
	$locale_ok = switch_to_locale( $datos['locale'] );

	if ( $locale_ok ) {
		// switch_to_locale descarga los dominios: se recarga el propio.
		load_plugin_textdomain( 'asr-suscripcion', false, dirname( plugin_basename( ASR_SUS_PLUGIN_FILE ) ) . '/languages' );
	}
	if ( $con_wpml && $previo !== $datos['wpml'] ) {
		do_action( 'wpml_switch_language', $datos['wpml'] );
		$cambiado = true;
	}

	try {
		return $funcion();
	} finally {
		if ( $cambiado ) {
			do_action( 'wpml_switch_language', $previo );
		}
		if ( $locale_ok ) {
			restore_previous_locale();
			load_plugin_textdomain( 'asr-suscripcion', false, dirname( plugin_basename( ASR_SUS_PLUGIN_FILE ) ) . '/languages' );
		}
	}
}
