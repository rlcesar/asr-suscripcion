<?php
/**
 * Baja en un clic (S4): /suscripcion/baja/<id>.<hmac>/ (con WPML, /en/…).
 *
 * - Token válido + POST = baja inmediata (así funciona el POST «One-Click» de
 *   Gmail/Yahoo, RFC 8058, con el cuerpo `List-Unsubscribe=One-Click`).
 * - Token válido + GET = página con un único botón «Darme de baja» que hace el
 *   POST (un previsualizador de enlaces no da de baja a nadie).
 * - Token no válido: mensaje neutro, sin revelar nada, con límite por IP.
 * - /suscripcion/baja/ (sin token): formulario alternativo; pide el email y, si
 *   está activo, envía un enlace de baja a esa dirección. Misma respuesta exista
 *   o no, para cuando las sales cambien y los enlaces antiguos dejen de valer.
 * No requiere sesión. La página la pinta asr_sus_pagina_envoltorio(), que el
 * tema puede sustituir con el filtro `asr_sus_pagina_html`.
 *
 * @package Asr_Suscripcion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ASR_SUS_BAJA_MAX_INVALIDOS = 20; // Tokens inválidos por hash de IP y hora.
const ASR_SUS_BAJA_MAX_FORM      = 5;  // Peticiones del formulario alternativo por hash de IP y hora.

add_action( 'template_redirect', 'asr_sus_servir_baja', 1 );

/**
 * URL del formulario alternativo de baja, en el idioma dado.
 *
 * @return string
 */
function asr_sus_url_formulario_baja(): string {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro de WPML, no propio.
	return (string) apply_filters( 'wpml_permalink', home_url( '/suscripcion/baja/' ), asr_sus_idiomas()[ asr_sus_idioma_actual() ]['wpml'] );
}

/**
 * Sirve la página de baja.
 */
function asr_sus_servir_baja(): void {
	if ( 'baja' !== get_query_var( 'asr_sus' ) ) {
		return;
	}
	$token  = sanitize_text_field( (string) get_query_var( 'asr_sus_t' ) );
	$envio  = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
	$idioma = asr_sus_idioma_actual();
	$codigo = 200;

	// La página lleva datos del suscriptor: que no la guarde ninguna caché de página.
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- constante común de las cachés.
	}
	nocache_headers();
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'Referrer-Policy: no-referrer' );

	if ( '' === $token ) {
		$estado = 'formulario';
		$email  = '';
		if ( $envio ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- formulario público sin sesión: se protege con límite, trampa y respuesta idéntica.
			$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- idem.
			$trampa = isset( $_POST['web'] ) ? sanitize_text_field( wp_unslash( $_POST['web'] ) ) : '';
			if ( asr_sus_limite_grupo( 'baja_form', ASR_SUS_BAJA_MAX_FORM ) || asr_sus_limite_global_baja() ) {
				$estado = 'limite';
				$codigo = 429;
			} elseif ( ! is_email( $email ) || strlen( $email ) > 190 ) {
				$estado = 'formulario_error';
			} else {
				$estado = 'enviado';
				if ( '' === $trampa ) {
					asr_sus_diferir(
						static function () use ( $email ): void {
							asr_sus_procesar_pedido_baja( $email );
						}
					);
				}
			}
		}
	} else {
		$id  = asr_sus_verificar_token_baja( $token );
		$sus = $id ? asr_sus_obtener_por_id( $id ) : null;
		if ( ! $id ) {
			if ( asr_sus_limite_grupo( 'baja_tk', ASR_SUS_BAJA_MAX_INVALIDOS ) ) {
				$codigo = 429;
			} else {
				$codigo = 410;
			}
			$estado = 'invalido';
		} else {
			if ( $sus ) {
				$idioma = asr_sus_idioma_valido( $sus->idioma );
			}
			if ( $envio && $sus ) {
				$email = (string) $sus->email;
				if ( asr_sus_dar_de_baja( $sus ) ) {
					asr_sus_diferir(
						static function () use ( $email, $idioma ): void {
							if ( ! asr_sus_enviar_baja_confirmada( $email, $idioma ) ) {
								asr_sus_registrar_fallo_correo( $email );
							}
						}
					);
				}
				$estado = 'baja';
			} elseif ( ! $sus || 'baja' === $sus->estado ) {
				$estado = 'baja'; // Ya dado de baja o ya borrado: idempotente.
			} else {
				$estado = 'pedir';
			}
		}
	}

	status_header( $codigo );
	asr_sus_en_idioma(
		$idioma,
		static function () use ( $estado, $token ): void {
			asr_sus_pintar_pagina_baja( $estado, $token );
		}
	);
	exit;
}

/**
 * Suscriptor por ID.
 *
 * @param int $id ID.
 * @return object|null
 */
function asr_sus_obtener_por_id( int $id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . asr_sus_tabla() . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

/**
 * Tope propio por hora de enlaces de baja enviados de verdad (no el del alta).
 * Filtro `asr_sus_tope_baja` (30 por defecto).
 *
 * @return int
 */
function asr_sus_tope_baja(): int {
	return max( 1, (int) apply_filters( 'asr_sus_tope_baja', 30 ) );
}

/**
 * Indica si ya se ha llegado al tope de enlaces de baja enviados esta hora
 * (solo consulta: no cuenta).
 *
 * @return bool
 */
function asr_sus_limite_global_baja(): bool {
	return (int) get_transient( 'asr_sus_global_baja' ) >= asr_sus_tope_baja();
}

/**
 * Trabajo diferido del formulario alternativo: si el email está activo y no se
 * le ha enviado un enlace en los últimos 10 minutos, se lo envía.
 *
 * @param string $email Email validado.
 */
function asr_sus_procesar_pedido_baja( string $email ): void {
	$clave = 'asr_sus_pb_' . substr( asr_sus_hash_email( $email ), 0, 32 );
	if ( false !== get_transient( $clave ) ) {
		return;
	}
	set_transient( $clave, 1, ASR_SUS_ESPERA_CORREO );
	$sus = asr_sus_obtener_por_email( $email );
	if ( ! $sus || 'activo' !== $sus->estado || asr_sus_limite_global_baja() ) {
		return;
	}
	if ( asr_sus_enviar_enlace_baja( (string) $sus->email, asr_sus_idioma_valido( $sus->idioma ), (int) $sus->id ) ) {
		set_transient( 'asr_sus_global_baja', (int) get_transient( 'asr_sus_global_baja' ) + 1, HOUR_IN_SECONDS ); // Solo cuentan los envíos efectivos.
	} else {
		asr_sus_registrar_fallo_correo( $email );
	}
}

/**
 * Contenido y envoltorio de la página de baja.
 *
 * @param string $estado `pedir`, `baja`, `invalido`, `formulario`, `formulario_error`, `enviado` o `limite`.
 * @param string $token  Token del enlace (solo se reimprime en `pedir`).
 */
function asr_sus_pintar_pagina_baja( string $estado, string $token ): void {
	$idioma = asr_sus_idioma_actual();
	$accion = asr_sus_url_formulario_baja();
	$aviso  = '';

	switch ( $estado ) {
		case 'baja':
			$titulo = __( 'Te has dado de baja', 'asr-suscripcion' );
			$texto  = __( 'Esta dirección ya no recibirá los comunicados de Kumho Motorsport Europe. Te confirmamos la baja también por correo.', 'asr-suscripcion' );
			break;
		case 'pedir':
			$titulo = __( 'Darte de baja de los comunicados', 'asr-suscripcion' );
			$texto  = __( 'Pulsa el botón para dejar de recibir los comunicados de prensa de Kumho Motorsport Europe.', 'asr-suscripcion' );
			break;
		case 'enviado':
			$titulo = __( 'Revisa tu correo', 'asr-suscripcion' );
			$texto  = __( 'Si esta dirección está suscrita, te hemos enviado un enlace para darte de baja.', 'asr-suscripcion' );
			break;
		case 'limite':
			$titulo = __( 'Demasiados intentos', 'asr-suscripcion' );
			$texto  = __( 'Prueba de nuevo más tarde.', 'asr-suscripcion' );
			break;
		case 'formulario':
		case 'formulario_error':
			$titulo = __( 'Darme de baja', 'asr-suscripcion' );
			$texto  = __( 'Escribe tu correo y, si está suscrito, te enviaremos un enlace para darte de baja.', 'asr-suscripcion' );
			$aviso  = 'formulario_error' === $estado ? __( 'Escribe un correo electrónico válido.', 'asr-suscripcion' ) : '';
			break;
		default:
			$titulo = __( 'Enlace no válido', 'asr-suscripcion' );
			$texto  = __( 'Este enlace no es válido o ya no funciona. Si quieres darte de baja, pide un enlace nuevo con tu correo.', 'asr-suscripcion' );
	}

	ob_start();
	?>
	<p class="asr-sus-sobretitulo"><?php esc_html_e( 'Suscripción', 'asr-suscripcion' ); ?></p>
	<h1><?php echo esc_html( $titulo ); ?></h1>
	<p><?php echo esc_html( $texto ); ?></p>
	<?php if ( '' !== $aviso ) : ?>
		<p class="asr-sus-estado asr-sus-error" role="alert"><?php echo esc_html( $aviso ); ?></p>
	<?php endif; ?>
	<?php if ( 'pedir' === $estado ) : ?>
		<form method="post" action="<?php echo esc_url( asr_sus_url_baja_desde_token( $token ) ); ?>">
			<button type="submit" class="asr-sus-boton"><?php esc_html_e( 'Darme de baja', 'asr-suscripcion' ); ?></button>
		</form>
	<?php elseif ( 'formulario' === $estado || 'formulario_error' === $estado ) : ?>
		<form method="post" action="<?php echo esc_url( $accion ); ?>">
			<div class="asr-sus-campo">
				<label for="asr-sus-baja-email"><?php esc_html_e( 'Correo electrónico', 'asr-suscripcion' ); ?></label>
				<input type="email" id="asr-sus-baja-email" name="email" required autocomplete="email" maxlength="190" inputmode="email">
			</div>
			<div class="asr-sus-trampa" aria-hidden="true">
				<label for="asr-sus-baja-web"><?php esc_html_e( 'No rellenes este campo', 'asr-suscripcion' ); ?></label>
				<input type="text" id="asr-sus-baja-web" name="web" tabindex="-1" autocomplete="off">
			</div>
			<button type="submit" class="asr-sus-boton"><?php esc_html_e( 'Enviar enlace de baja', 'asr-suscripcion' ); ?></button>
		</form>
	<?php elseif ( 'baja' === $estado ) : ?>
		<details class="asr-sus-resub">
			<summary class="asr-sus-boton"><?php esc_html_e( 'Volver a suscribirme', 'asr-suscripcion' ); ?></summary>
			<?php echo asr_sus_render_formulario(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML propio del formulario, ya escapado. ?>
		</details>
		<p><a class="asr-sus-enlace" href="<?php echo esc_url( asr_sus_url_inicio() ); ?>"><?php esc_html_e( 'Ir a la web', 'asr-suscripcion' ); ?></a></p>
		<p class="asr-sus-legal"><?php esc_html_e( '¿Te has equivocado de enlace? Vuelve a suscribirte desde la web, será un proceso nuevo con confirmación por correo.', 'asr-suscripcion' ); ?></p>
	<?php elseif ( 'invalido' === $estado ) : ?>
		<p><a class="asr-sus-boton" href="<?php echo esc_url( $accion ); ?>"><?php esc_html_e( 'Pedir un enlace nuevo', 'asr-suscripcion' ); ?></a></p>
	<?php else : ?>
		<p><a class="asr-sus-enlace" href="<?php echo esc_url( asr_sus_url_inicio() ); ?>"><?php esc_html_e( 'Ir a la web', 'asr-suscripcion' ); ?></a></p>
	<?php endif; ?>
	<?php
	asr_sus_pagina_envoltorio( $titulo, $idioma, (string) ob_get_clean() );
}

/**
 * URL de baja `/suscripcion/baja/<token>/` para el formulario de la página
 * (el token ya se ha verificado; solo se reimprime en la acción).
 *
 * @param string $token Token verificado.
 * @return string
 */
function asr_sus_url_baja_desde_token( string $token ): string {
	return trailingslashit( asr_sus_url_formulario_baja() ) . rawurlencode( $token ) . '/';
}
