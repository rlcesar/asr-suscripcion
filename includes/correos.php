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
 * Envía un correo con diseño (HTML) y su versión de texto plano.
 *
 * @param string $email  Destinatario.
 * @param string $asunto Asunto.
 * @param string $html   Documento HTML.
 * @param string $texto  Texto plano.
 * @return bool
 */
function asr_sus_enviar_con_diseno( string $email, string $asunto, string $html, string $texto ): bool {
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

/**
 * Párrafo de un correo corto: escapa el texto y enlaza las URL.
 *
 * @param string $texto Texto sin escapar.
 * @param bool   $menor Letra pequeña y gris.
 * @return string
 */
function asr_sus_html_parrafo( string $texto, bool $menor = false ): string {
	$html = str_replace( '<a ', '<a style="color:#ff6a6f;text-decoration:underline;word-break:break-all" ', make_clickable( nl2br( esc_html( $texto ), false ) ) );
	return '<p style="margin:0 0 16px;font-family:' . ASR_SUS_FUENTE . ';font-size:' . ( $menor ? '13px;line-height:21px;color:#9a9ea6' : '16px;line-height:26px;color:#d4d5d8' ) . '">' . $html . '</p>';
}

/**
 * Correo corto: tarjeta con el titular y debajo el contenido.
 *
 * @param string $titulo     Titular (sin escapar).
 * @param string $preheader  Previsualización (sin escapar).
 * @param string $url_inicio URL de los logos.
 * @param string $contenido  HTML ya escapado.
 * @param string $pie        HTML del pie ya escapado.
 * @return string
 */
function asr_sus_html_mensaje( string $titulo, string $preheader, string $url_inicio, string $contenido, string $pie ): string {
	$filas = asr_sus_html_tarjeta( '<tr><td style="padding:20px 22px 24px">' . asr_sus_html_titular( $titulo ) . '</td></tr>' )
		. '<tr><td class="px" style="padding:28px 28px 0">' . $contenido . '</td></tr>';
	return asr_sus_html_documento( asr_sus_idioma_actual(), $titulo, $preheader, $url_inicio, $filas, $pie );
}

/**
 * Pie con el enlace a la política de privacidad (vacío si no hay página).
 *
 * @return string
 */
function asr_sus_html_pie_privacidad(): string {
	$url = asr_sus_url_privacidad();
	return '' !== $url ? asr_sus_html_enlace_pie( $url, __( 'Política de privacidad', 'asr-suscripcion' ) ) : '';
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
			$enlace  = asr_sus_url_accion( 'confirmar', $token );
			$cuerpo  = sprintf(
				/* translators: 1: enlace de confirmación, 2: días de caducidad, 3: responsable, 4: política de privacidad. */
				__(
					"Hola:\n\nSe ha pedido recibir por correo los comunicados de prensa de Kumho Motorsport Europe con esta dirección.\n\nPara confirmar la suscripción y empezar a recibir esos comunicados, abre este enlace (caduca en %2\$d días):\n\n%1\$s\n\nSi no has sido tú, ignora este mensaje: no recibirás nada.\n\nResponsable: %3\$s.%4\$s",
					'asr-suscripcion'
				),
				$enlace,
				ASR_SUS_TOKEN_DIAS,
				asr_sus_responsable_linea(),
				'' !== $url_pol ? "\n" . sprintf( /* translators: %s: URL. */ __( 'Política de privacidad: %s', 'asr-suscripcion' ), $url_pol ) : ''
			);

			// El HTML sale del mismo texto traducido: el enlace pasa a ser un botón
			// y el último párrafo (responsable y privacidad) va al pie.
			$parrafos  = explode( "\n\n", $cuerpo );
			$pie       = (string) array_pop( $parrafos );
			$contenido = '';
			foreach ( $parrafos as $parrafo ) {
				$contenido .= trim( $parrafo ) === $enlace
					? asr_sus_html_boton( $enlace, __( 'Confirmar suscripción', 'asr-suscripcion' ), true ) . asr_sus_html_espacio( 18 )
					: asr_sus_html_parrafo( $parrafo );
			}
			$titulo = __( 'Confirma tu suscripción', 'asr-suscripcion' );
			$pie    = str_replace( '<a ', '<a style="color:#ff6a6f;word-break:break-all" ', make_clickable( nl2br( esc_html( $pie ), false ) ) );
			$html   = asr_sus_html_mensaje( $titulo, $asunto, asr_sus_url_inicio(), $contenido, $pie );
			$redes  = asr_sus_texto_redes();
			return asr_sus_enviar_con_diseno( $email, $asunto, $html, $cuerpo . ( '' !== $redes ? "\n\n" . $redes : '' ) );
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
			$asunto    = __( 'Ya estás suscrito a los comunicados de Kumho Motorsport Europe', 'asr-suscripcion' );
			$cuerpo    = __( "Hola:\n\nHas pedido suscribirte a los comunicados de prensa de Kumho Motorsport Europe, pero esta dirección ya estaba suscrita. No tienes que hacer nada.\n\nSi no has sido tú, ignora este mensaje.", 'asr-suscripcion' );
			$contenido = implode( '', array_map( 'asr_sus_html_parrafo', explode( "\n\n", $cuerpo ) ) );
			$html      = asr_sus_html_mensaje( __( 'Ya estás suscrito', 'asr-suscripcion' ), $asunto, asr_sus_url_inicio(), $contenido, asr_sus_html_pie_privacidad() );
			$redes     = asr_sus_texto_redes();
			return asr_sus_enviar_con_diseno( $email, $asunto, $html, $cuerpo . ( '' !== $redes ? "\n\n" . $redes : '' ) );
		}
	);
}
