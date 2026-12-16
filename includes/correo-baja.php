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
	$f = ASR_SUS_FUENTE;
	$t = ASR_SUS_FUENTE_TITULAR;

	$parrafo = static function ( string $texto, string $clase, string $color, int $tam ) use ( $f ): string {
		return '<p class="' . $clase . '" style="margin:0 0 14px;font-family:' . $f . ';font-size:' . $tam . 'px;line-height:' . ( $tam + 8 ) . 'px;color:' . $color . '">' . esc_html( $texto ) . '</p>';
	};

	return '<!doctype html><html lang="' . esc_attr( asr_sus_idioma_actual() ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light dark"><meta name="supported-color-schemes" content="light dark"><title>' . esc_html( $titulo ) . '</title><style>' . asr_sus_css_correo() . '</style></head>'
		. '<body class="bg-o" style="margin:0;padding:0;background-color:#f3f2ef"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="bg-o" bgcolor="#f3f2ef" style="background-color:#f3f2ef"><tr><td align="center" style="padding:0">'
		. '<div style="display:none;max-height:0;overflow:hidden;font-size:1px;line-height:1px;color:#f3f2ef">' . esc_html( $preheader ) . '</div>'
		. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;width:100%">'
		. asr_sus_html_cabecera_correo( $url_inicio )
		. '<tr><td class="bg-c" bgcolor="#ffffff" style="background-color:#ffffff;padding:0"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td class="px" style="padding:36px 36px">'
		. '<h1 class="t-i h1" style="font-family:' . $t . ';font-weight:900;text-transform:uppercase;letter-spacing:.5px;color:#111111;margin:0;font-size:36px;line-height:38px">' . esc_html( $titulo ) . '</h1>'
		. asr_sus_html_espacio( 14 )
		. $parrafo( __( 'Hemos eliminado esta dirección de la lista de comunicados de Kumho Motorsport Europe. No recibirás más correos.', 'asr-suscripcion' ), 't-2', '#2a2d33', 16 )
		. $parrafo( __( '¿Ha sido un error? Puedes volver a suscribirte cuando quieras desde la web.', 'asr-suscripcion' ), 't-2', '#2a2d33', 16 )
		. asr_sus_html_espacio( 8 )
		. asr_sus_html_boton( $url_alta, __( 'Volver a suscribirme', 'asr-suscripcion' ), true )
		. asr_sus_html_espacio( 18 )
		. $parrafo( __( 'Si no fuiste tú quien se dio de baja, no tienes que hacer nada.', 'asr-suscripcion' ), 't-p', '#4a4d54', 13 )
		. '</td></tr></table></td></tr></table></td></tr></table></body></html>';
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
			$asunto       = __( 'Te has dado de baja de Kumho Motorsport Europe', 'asr-suscripcion' );
			$titulo       = __( 'Te has dado de baja', 'asr-suscripcion' );
			$pre          = __( 'Te has dado de baja de los comunicados.', 'asr-suscripcion' );
			$url_alta     = asr_sus_url_alta();
			$html         = asr_sus_html_baja( $titulo, $pre, $url_alta, asr_sus_url_inicio() );
			$texto        = implode(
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
			$cabeceras    = asr_sus_cabeceras();
			$cabeceras[0] = 'Content-Type: text/html; charset=UTF-8';
			$alterno      = static function ( $phpmailer ) use ( $texto ): void {
				$phpmailer->AltBody = $texto; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- propiedad de PHPMailer.
			};
			add_action( 'phpmailer_init', $alterno );
			try {
				return wp_mail( $email, $asunto, $html, $cabeceras );
			} finally {
				remove_action( 'phpmailer_init', $alterno );
			}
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
