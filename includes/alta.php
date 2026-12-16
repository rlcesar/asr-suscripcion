<?php
/**
 * Alta: endpoint REST público POST /wp-json/asr-sus/v1/alta.
 *
 * Defensas: campo trampa, tiempo mínimo en la página, límite por hash de IP,
 * saneado y la misma respuesta exista o no el email. Hasta que se confirma
 * no se envía nada más que el correo de confirmación. La IP nunca se guarda.
 *
 * @package Asr_Suscripcion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ASR_SUS_MIN_MS        = 3000; // Tiempo mínimo en la página antes de enviar.
const ASR_SUS_MAX_POR_HORA  = 5;    // Altas por hash de IP y hora.
const ASR_SUS_ESPERA_CORREO = 600;  // Segundos entre dos correos de confirmación al mismo email.

add_action( 'rest_api_init', 'asr_sus_registrar_ruta' );

/**
 * Registra la ruta de alta.
 */
function asr_sus_registrar_ruta(): void {
	register_rest_route(
		'asr-sus/v1',
		'/alta',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'asr_sus_rest_alta',
			'permission_callback' => '__return_true', // Pública: se protege con trampa, tiempo y límite.
			'args'                => array(
				'email'          => array(
					'type'     => 'string',
					'required' => true,
				),
				'medio'          => array( 'type' => 'string' ),
				'consentimiento' => array( 'type' => 'boolean' ),
				'idioma'         => array( 'type' => 'string' ),
				'web'            => array( 'type' => 'string' ),
				'ms'             => array( 'type' => 'integer' ),
			),
		)
	);
}

/**
 * Hash (HMAC con las sales) de la IP del visitante. Nunca se guarda la IP.
 *
 * @return string
 */
function asr_sus_hash_ip(): string {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	return substr( hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ), 0, 32 );
}

/**
 * Cuenta un intento del hash de IP y dice si se pasa del límite.
 *
 * @return bool True si ha superado el límite.
 */
function asr_sus_limite_superado(): bool {
	$clave = 'asr_sus_ip_' . asr_sus_hash_ip();
	$total = (int) get_transient( $clave );
	if ( $total >= ASR_SUS_MAX_POR_HORA ) {
		return true;
	}
	set_transient( $clave, $total + 1, HOUR_IN_SECONDS );
	return false;
}

/**
 * Respuesta REST.
 *
 * @param bool   $ok      Resultado.
 * @param string $mensaje Mensaje ya traducido.
 * @param int    $estado  Código HTTP.
 * @param string $campo   Campo con error (opcional).
 * @return WP_REST_Response
 */
function asr_sus_respuesta( bool $ok, string $mensaje, int $estado = 200, string $campo = '' ): WP_REST_Response {
	$datos = array(
		'ok'      => $ok,
		'mensaje' => $mensaje,
	);
	if ( '' !== $campo ) {
		$datos['campo'] = $campo;
	}
	$respuesta = new WP_REST_Response( $datos, $estado );
	$respuesta->header( 'Cache-Control', 'no-store' );
	return $respuesta;
}

/**
 * Callback del alta.
 *
 * @param WP_REST_Request $peticion Petición.
 * @return WP_REST_Response
 */
function asr_sus_rest_alta( WP_REST_Request $peticion ): WP_REST_Response {
	$idioma = asr_sus_idioma_valido( $peticion->get_param( 'idioma' ) );

	return asr_sus_en_idioma(
		$idioma,
		static function () use ( $peticion, $idioma ): WP_REST_Response {
			$mensaje_ok = __( 'Te hemos enviado un correo para confirmar la suscripción. Hasta que lo confirmes no recibirás nada.', 'asr-suscripcion' );

			$email = sanitize_email( (string) $peticion->get_param( 'email' ) );
			if ( ! is_email( $email ) || strlen( $email ) > 190 ) {
				return asr_sus_respuesta( false, __( 'Escribe un correo electrónico válido.', 'asr-suscripcion' ), 400, 'email' );
			}
			if ( true !== $peticion->get_param( 'consentimiento' ) ) {
				return asr_sus_respuesta( false, __( 'Marca la casilla para poder suscribirte.', 'asr-suscripcion' ), 400, 'consentimiento' );
			}

			if ( asr_sus_limite_superado() ) {
				return asr_sus_respuesta( false, __( 'Demasiados intentos. Prueba de nuevo más tarde.', 'asr-suscripcion' ), 429 );
			}

			// Trampa y tiempo mínimo: a los bots se les responde igual que a todos, sin hacer nada.
			$trampa = (string) $peticion->get_param( 'web' );
			$ms     = (int) $peticion->get_param( 'ms' );
			if ( '' !== $trampa || $ms < ASR_SUS_MIN_MS ) {
				return asr_sus_respuesta( true, $mensaje_ok );
			}

			$medio = sanitize_text_field( (string) $peticion->get_param( 'medio' ) );
			$medio = mb_substr( $medio, 0, 120 );

			asr_sus_procesar_alta( $email, $medio, $idioma );
			return asr_sus_respuesta( true, $mensaje_ok );
		}
	);
}

/**
 * Crea o renueva un alta pendiente y envía la confirmación.
 * Un suscriptor activo no recibe nada ni se modifica.
 *
 * @param string $email  Email validado.
 * @param string $medio  Medio ya saneado.
 * @param string $idioma `es` o `en`.
 */
function asr_sus_procesar_alta( string $email, string $medio, string $idioma ): void {
	$existente = asr_sus_obtener_por_email( $email );
	$ahora     = current_time( 'mysql', true );

	if ( $existente && 'activo' === $existente->estado ) {
		return;
	}
	if ( $existente && ! empty( $existente->ultimo_correo ) && ( strtotime( $ahora . ' UTC' ) - strtotime( $existente->ultimo_correo . ' UTC' ) ) < ASR_SUS_ESPERA_CORREO ) {
		return; // Evita usar el formulario para inundar un buzón.
	}

	$token   = asr_sus_nuevo_token();
	$expira  = gmdate( 'Y-m-d H:i:s', time() + ASR_SUS_TOKEN_DIAS * DAY_IN_SECONDS );
	$cambios = array(
		'medio'         => $medio,
		'estado'        => 'pendiente',
		'idioma'        => $idioma,
		'token_hash'    => asr_sus_hash_token( $token ),
		'token_expira'  => $expira,
		'texto_version' => asr_sus_version_texto(),
		'origen'        => 'web',
		'ultimo_correo' => $ahora,
	);

	if ( $existente ) {
		// Baja o pendiente que vuelve a pedirlo: nuevo consentimiento.
		$cambios['fecha_alta']         = $ahora;
		$cambios['fecha_confirmacion'] = null;
		$cambios['fecha_baja']         = null;
		asr_sus_actualizar( (int) $existente->id, $cambios );
	} else {
		$cambios['email']      = $email;
		$cambios['fecha_alta'] = $ahora;
		if ( 0 === asr_sus_insertar( $cambios ) ) {
			return;
		}
	}

	asr_sus_enviar_confirmacion( $email, $idioma, $token );
}
