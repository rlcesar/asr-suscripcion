<?php
/**
 * Correos del plugin. Solo wp_mail(): el SMTP lo pone asr-nucleo (N4).
 * Un correo por destinatario, en el idioma del suscriptor.
 *
 * @package Asr_Suscripcion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ASR_SUS_TOKEN_DIAS = 7;

/**
 * Cabeceras con el remitente configurable.
 *
 * @return string[]
 */
function asr_sus_cabeceras(): array {
	$cabeceras = array( 'Content-Type: text/plain; charset=UTF-8' );
	$email     = sanitize_email( asr_sus_ajuste( 'remitente_email' ) );
	if ( is_email( $email ) ) {
		$nombre      = trim( str_replace( array( "\r", "\n", '"', '<', '>' ), '', asr_sus_ajuste( 'remitente_nombre' ) ) );
		$cabeceras[] = '' !== $nombre ? sprintf( 'From: "%s" <%s>', $nombre, $email ) : 'From: ' . $email;
	}
	return $cabeceras;
}

/**
 * URL de una página propia del plugin (confirmar, baja...) en el idioma dado.
 * Debe llamarse dentro de asr_sus_en_idioma() para que WPML ponga el prefijo.
 *
 * @param string $accion Acción (`confirmar`).
 * @param string $token  Token en claro.
 * @return string
 */
function asr_sus_url_accion( string $accion, string $token ): string {
	$url = home_url( '/suscripcion/' . $accion . '/' );
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro de WPML, no propio.
	$url = (string) apply_filters( 'wpml_permalink', $url, asr_sus_idiomas()[ asr_sus_idioma_actual() ]['wpml'] );
	return add_query_arg( 't', $token, $url );
}

/**
 * Envía el correo de confirmación (doble opt-in).
 *
 * @param string $email  Destinatario.
 * @param string $idioma `es` o `en`.
 * @param string $token  Token en claro.
 * @return bool
 */
function asr_sus_enviar_confirmacion( string $email, string $idioma, string $token ): bool {
	return (bool) asr_sus_en_idioma(
		$idioma,
		static function () use ( $email, $token ): bool {
			$asunto  = __( 'Confirma tu suscripción a los comunicados de Kumho Motorsport Europe', 'asr-suscripcion' );
			$url_pol = asr_sus_url_privacidad();
			$cuerpo  = sprintf(
				/* translators: 1: enlace de confirmación, 2: días de caducidad, 3: responsable, 4: política de privacidad. */
				__(
					"Hola:\n\nSe ha pedido recibir por correo los comunicados de prensa de Kumho Motorsport Europe con esta dirección.\n\nPara confirmar la suscripción y empezar a recibir esos comunicados, abre este enlace (caduca en %2\$d días):\n\n%1\$s\n\nSi no has sido tú, ignora este mensaje: no recibirás nada.\n\nResponsable: %3\$s.%4\$s",
					'asr-suscripcion'
				),
				asr_sus_url_accion( 'confirmar', $token ),
				ASR_SUS_TOKEN_DIAS,
				asr_sus_responsable_linea(),
				'' !== $url_pol ? "\n" . sprintf( /* translators: %s: URL. */ __( 'Política de privacidad: %s', 'asr-suscripcion' ), $url_pol ) : ''
			);
			return wp_mail( $email, $asunto, $cuerpo, asr_sus_cabeceras() );
		}
	);
}

/**
 * Aviso a quien pide suscribirse con un email que ya está activo (para que la
 * respuesta y el comportamiento no revelen si el email existe).
 *
 * @param string $email  Destinatario.
 * @param string $idioma `es` o `en`.
 * @return bool
 */
function asr_sus_enviar_ya_suscrito( string $email, string $idioma ): bool {
	return (bool) asr_sus_en_idioma(
		$idioma,
		static function () use ( $email ): bool {
			$asunto = __( 'Ya estás suscrito a los comunicados de Kumho Motorsport Europe', 'asr-suscripcion' );
			$cuerpo = __( "Hola:\n\nHas pedido suscribirte a los comunicados de prensa de Kumho Motorsport Europe, pero esta dirección ya estaba suscrita. No tienes que hacer nada.\n\nSi no has sido tú, ignora este mensaje.", 'asr-suscripcion' );
			return wp_mail( $email, $asunto, $cuerpo, asr_sus_cabeceras() );
		}
	);
}
