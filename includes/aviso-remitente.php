<?php
/**
 * Aviso informativo de remitente (N4e).
 *
 * Si `asr-nucleo` expone el SMTP propio (N4) y está en uso, compara el dominio
 * del remitente de este plugin con el del remitente SMTP de `asr-nucleo`
 * (`ASR_SMTP_REMITENTE`). No se compara con el host SMTP: un host de terceros
 * (p. ej. smtp.office365.com) no dice nada sobre SPF/DKIM del dominio. Sin
 * `asr-nucleo` o sin SMTP válido no hace nada. No escribe en la BD y solo
 * muestra dominios (nunca usuario, clave ni host).
 *
 * @package asr-suscripcion
 */

defined( 'ABSPATH' ) || exit;

/**
 * Dominios a comparar si el remitente de este plugin difiere del SMTP.
 *
 * @return array{remitente:string,smtp:string}|null Null si no hay nada que avisar.
 */
function asr_sus_dominios_remitente_distintos(): ?array {
	if ( ! function_exists( 'asr_smtp_estado' ) || ! function_exists( 'asr_smtp_dominio_coincide' ) ) {
		return null;
	}
	$estado = asr_smtp_estado();
	if ( ! is_array( $estado ) || 'valido' !== ( $estado['estado'] ?? '' ) ) {
		return null;
	}
	$correo = sanitize_email( asr_sus_ajuste( 'remitente_email' ) );
	// Sin remitente propio, asr-nucleo sustituye el de WordPress por el suyo.
	if ( '' === $correo || ! is_email( $correo ) || asr_smtp_dominio_coincide( $correo ) ) {
		return null;
	}
	$propio = $estado['config']['remitente'] ?? '';
	if ( ! is_string( $propio ) || ! is_email( $propio ) ) {
		return null;
	}
	return array(
		'remitente' => strtolower( substr( (string) strrchr( $correo, '@' ), 1 ) ),
		'smtp'      => strtolower( substr( (string) strrchr( $propio, '@' ), 1 ) ),
	);
}

/**
 * Texto del aviso (sin escapar), con solo los dos dominios.
 *
 * @param array{remitente:string,smtp:string} $dominios Dominios.
 * @return string
 */
function asr_sus_texto_aviso_remitente( array $dominios ): string {
	return sprintf(
		/* translators: 1: dominio del remitente de los comunicados, 2: dominio del remitente SMTP de la web. */
		__( 'El remitente de los comunicados usa el dominio %1$s y el envío SMTP de la web usa %2$s. Comprueba que el dominio del remitente (%1$s) está autorizado en el SPF/DKIM del servicio de envío; si no, los correos pueden llegar a spam o rechazarse. Es solo un aviso informativo.', 'asr-suscripcion' ),
		$dominios['remitente'],
		$dominios['smtp']
	);
}

/**
 * Aviso en el escritorio, solo para administradores.
 *
 * @return void
 */
function asr_sus_aviso_remitente_escritorio(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$dominios = asr_sus_dominios_remitente_distintos();
	if ( null === $dominios ) {
		return;
	}
	printf(
		'<div class="notice notice-warning"><p>%s</p></div>',
		esc_html( asr_sus_texto_aviso_remitente( $dominios ) )
	);
}
add_action( 'admin_notices', 'asr_sus_aviso_remitente_escritorio' );
