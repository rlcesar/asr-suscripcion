<?php
/**
 * Correos de la baja (S4): confirmación de baja (HTML con el diseño aprobado,
 * cabecera con logos de ASR y Kumho) y enlace de baja pedido por la persona
 * cuando su enlace antiguo ya no vale (texto plano).
 *
 * @package Asr_Suscripcion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * URL a la que lleva «Volver a suscribirme» desde el correo. Por defecto, el
 * inicio de la web en el idioma; se cambia con el filtro `asr_sus_url_alta`
 * cuando exista una página con el formulario.
 *
 * @return string
 */
function asr_sus_url_alta(): string {
	return (string) apply_filters( 'asr_sus_url_alta', asr_sus_url_inicio() );
}

/**
 * HTML del correo corto de confirmación de baja (diseño 4b).
 *
 * @param string $titulo    Título (y asunto del título HTML).
 * @param string $preheader Texto de previsualización.
 * @param string $url_alta  URL de «Volver a suscribirme».
 * @param string $url_inicio URL de inicio.
 * @return string
 */
function asr_sus_html_baja( string $titulo, string $preheader, string $url_alta, string $url_inicio ): string {
	$contenido = asr_sus_html_parrafo( __( 'Hemos eliminado esta dirección de la lista de comunicados de Kumho Motorsport Europe. No recibirás más correos.', 'asr-suscripcion' ) )
		. asr_sus_html_parrafo( __( '¿Ha sido un error? Puedes volver a suscribirte cuando quieras desde la web.', 'asr-suscripcion' ) )
		. asr_sus_html_boton( $url_alta, __( 'Volver a suscribirme', 'asr-suscripcion' ), true )
		. asr_sus_html_espacio( 18 )
		. asr_sus_html_parrafo( __( 'Si no fuiste tú quien se dio de baja, no tienes que hacer nada.', 'asr-suscripcion' ), true );

	return asr_sus_html_mensaje( $titulo, $preheader, $url_inicio, $contenido, asr_sus_html_pie_privacidad() );
}

/**
 * Envía la confirmación de baja (HTML + texto plano). Sin cabeceras de baja:
 * ya se ha dado de baja.
 *
 * @param string $email  Destinatario.
 * @param string $idioma `es` o `en`.
 * @return bool
 */
function asr_sus_enviar_baja_confirmada( string $email, string $idioma ): bool {
	return (bool) asr_sus_en_idioma(
		$idioma,
		static function () use ( $email ): bool {
			$asunto   = __( 'Te has dado de baja de Kumho Motorsport Europe', 'asr-suscripcion' );
			$titulo   = __( 'Te has dado de baja', 'asr-suscripcion' );
			$pre      = __( 'Te has dado de baja de los comunicados.', 'asr-suscripcion' );
			$url_alta = asr_sus_url_alta();
			$html     = asr_sus_html_baja( $titulo, $pre, $url_alta, asr_sus_url_inicio() );
			$texto    = implode(
				"\n",
				array(
					mb_strtoupper( $titulo ),
					'',
					__( 'Hemos eliminado esta dirección de la lista de comunicados de Kumho Motorsport Europe. No recibirás más correos.', 'asr-suscripcion' ),
					__( '¿Ha sido un error? Puedes volver a suscribirte cuando quieras desde la web.', 'asr-suscripcion' ),
					'',
					__( 'Volver a suscribirme', 'asr-suscripcion' ) . ': ' . $url_alta,
					'',
					__( 'Si no fuiste tú quien se dio de baja, no tienes que hacer nada.', 'asr-suscripcion' ),
				)
			) . "\n";
			$redes    = asr_sus_texto_redes();
			return asr_sus_enviar_con_diseno( $email, $asunto, $html, $texto . ( '' !== $redes ? "\n" . $redes . "\n" : '' ) );
		}
	);
}

/**
 * Envía el enlace de baja pedido desde el formulario alternativo.
 *
 * @param string $email  Destinatario.
 * @param string $idioma `es` o `en`.
 * @param int    $id     ID del suscriptor.
 * @return bool
 */
function asr_sus_enviar_enlace_baja( string $email, string $idioma, int $id ): bool {
	return (bool) asr_sus_en_idioma(
		$idioma,
		static function () use ( $email, $id ): bool {
			$asunto = __( 'Enlace para darte de baja de los comunicados de Kumho Motorsport Europe', 'asr-suscripcion' );
			$cuerpo = sprintf(
				/* translators: %s: enlace de baja. */
				__( "Hola:\n\nSe ha pedido un enlace para dejar de recibir los comunicados de prensa de Kumho Motorsport Europe con esta dirección.\n\nPara darte de baja, abre este enlace:\n\n%s\n\nSi no has sido tú, ignora este mensaje: seguirás suscrito.", 'asr-suscripcion' ),
				asr_sus_url_baja( $id )
			);
			return wp_mail( $email, $asunto, $cuerpo, asr_sus_cabeceras() );
		}
	);
}
