<?php
/**
 * Textos legales del formulario (ES base, EN por gettext) y enlaces.
 *
 * @package Asr_Suscripcion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Texto de la casilla de consentimiento.
 *
 * @return string
 */
function asr_sus_texto_casilla(): string {
	return __( 'Quiero recibir por correo los comunicados de prensa de Kumho Motorsport Europe.', 'asr-suscripcion' );
}

/**
 * URL de la página de privacidad en el idioma actual (WPML), o cadena vacía.
 *
 * @return string
 */
function asr_sus_url_privacidad(): string {
	$pagina = get_page_by_path( 'politica-de-privacidad' );
	if ( ! $pagina ) {
		return '';
	}
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro de WPML, no propio.
	$id  = (int) apply_filters( 'wpml_object_id', $pagina->ID, 'page', true );
	$url = get_permalink( $id ? $id : $pagina->ID );
	return is_string( $url ) ? $url : '';
}

/**
 * Datos del responsable en una línea (razón social y, si existen, NIF y dirección).
 *
 * @return string
 */
function asr_sus_responsable_linea(): string {
	$partes = array_filter(
		array(
			asr_sus_ajuste( 'responsable' ),
			asr_sus_ajuste( 'responsable_nif' ),
			asr_sus_ajuste( 'responsable_direccion' ),
		),
		static fn( string $p ): bool => '' !== $p
	);
	return implode( ', ', $partes );
}

/**
 * Pie legal del formulario, en HTML seguro (con el enlace a la privacidad).
 *
 * @return string
 */
function asr_sus_pie_legal_html(): string {
	$url      = asr_sus_url_privacidad();
	$politica = __( 'política de privacidad', 'asr-suscripcion' );
	$enlace   = '' !== $url
		? '<a href="' . esc_url( $url ) . '">' . esc_html( $politica ) . '</a>'
		: esc_html( $politica );

	return sprintf(
		/* translators: 1: razón social del responsable, 2: enlace a la política de privacidad. */
		esc_html__( 'Responsable: %1$s. Finalidad: enviarte los comunicados. Derechos e información en la %2$s.', 'asr-suscripcion' ),
		esc_html( asr_sus_responsable_linea() ),
		$enlace // Ya escapado arriba.
	);
}

/**
 * Versión del texto legal vigente (se guarda con cada consentimiento).
 *
 * @return string
 */
function asr_sus_version_texto(): string {
	return substr( asr_sus_ajuste( 'version_texto' ), 0, 20 );
}
