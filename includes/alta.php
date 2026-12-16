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
 * Indica si una IP está en una lista de IPs/CIDR.
 *
 * @param string   $ip    IP a comprobar.
 * @param string[] $lista IPs o rangos CIDR.
 * @return bool
 */
function asr_sus_ip_en_lista( string $ip, array $lista ): bool {
	$bin = inet_pton( $ip );
	if ( false === $bin || false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
		return false;
	}
	foreach ( $lista as $item ) {
		$entrada = asr_sus_entrada_proxy( (string) $item );
		if ( null === $entrada || strlen( $entrada['red'] ) !== strlen( $bin ) ) {
			continue;
		}
		$red   = $entrada['red'];
		$bits  = $entrada['bits'];
		$bytes = intdiv( $bits, 8 );
		$resto = $bits % 8;
		if ( substr( $bin, 0, $bytes ) !== substr( $red, 0, $bytes ) ) {
			continue;
		}
		if ( 0 === $resto ) {
			return true;
		}
		$mascara = ( 0xFF << ( 8 - $resto ) ) & 0xFF;
		if ( ( ord( $bin[ $bytes ] ) & $mascara ) === ( ord( $red[ $bytes ] ) & $mascara ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Valida una entrada de la lista de proxies (IP o IP/prefijo). El prefijo debe
 * ser numérico y estar entre 1 y 32 (IPv4) o 1 y 128 (IPv6); /0 no se admite.
 *
 * @param string $item Entrada.
 * @return array{red:string, bits:int}|null Null si no es válida.
 */
function asr_sus_entrada_proxy( string $item ): ?array {
	$partes = explode( '/', trim( $item ), 2 );
	if ( false === filter_var( $partes[0], FILTER_VALIDATE_IP ) ) {
		return null;
	}
	$red = inet_pton( $partes[0] );
	if ( false === $red ) {
		return null;
	}
	$max = strlen( $red ) * 8;
	if ( ! isset( $partes[1] ) ) {
		return array(
			'red'  => $red,
			'bits' => $max,
		);
	}
	if ( ! ctype_digit( $partes[1] ) || (int) $partes[1] < 1 || (int) $partes[1] > $max ) {
		return null;
	}
	return array(
		'red'  => $red,
		'bits' => (int) $partes[1],
	);
}

/**
 * IP del visitante. Solo REMOTE_ADDR, salvo que esté en `asr_sus_proxies_confianza`:
 * entonces se toma de X-Forwarded-For el último valor no confiable (de derecha a izquierda).
 *
 * @return string
 */
function asr_sus_ip_cliente(): string {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
		return '';
	}
	$lista   = preg_split( '/[\s,]+/', asr_sus_ajuste( 'proxies_confianza' ) );
	$proxies = is_array( $lista ) ? array_filter( $lista ) : array();
	if ( empty( $proxies ) || ! asr_sus_ip_en_lista( $ip, $proxies ) || empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
		return $ip;
	}
	$cadena = array_reverse( array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) ) ) );
	foreach ( $cadena as $candidata ) {
		if ( false === filter_var( $candidata, FILTER_VALIDATE_IP ) ) {
			return $ip; // Cabecera manipulada o rara: nos quedamos con la conexión directa.
		}
		if ( ! asr_sus_ip_en_lista( $candidata, $proxies ) ) {
			return $candidata;
		}
	}
	return $ip;
}

/**
 * Hash (HMAC con las sales) de la IP del visitante. Nunca se guarda la IP.
 *
 * @return string
 */
function asr_sus_hash_ip(): string {
	return substr( hash_hmac( 'sha256', asr_sus_ip_cliente(), wp_salt( 'auth' ) ), 0, 32 );
}

/**
 * Cuenta un intento y dice si se pasa del límite por hash de IP o del tope global por hora.
 *
 * @return bool True si ha superado algún límite.
 */
function asr_sus_limite_superado(): bool {
	$clave  = 'asr_sus_ip_' . asr_sus_hash_ip();
	$total  = (int) get_transient( $clave );
	$global = (int) get_transient( 'asr_sus_global' );
	$tope   = max( 1, (int) asr_sus_ajuste( 'tope_global' ) );
	if ( $total >= ASR_SUS_MAX_POR_HORA || $global >= $tope ) {
		return true;
	}
	set_transient( $clave, $total + 1, HOUR_IN_SECONDS );
	set_transient( 'asr_sus_global', $global + 1, HOUR_IN_SECONDS );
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

			asr_sus_diferir(
				static function () use ( $email, $medio, $idioma ): void {
					asr_sus_procesar_alta( $email, $medio, $idioma );
				}
			);
			return asr_sus_respuesta( true, $mensaje_ok );
		}
	);
}

/**
 * Ejecuta una función tras enviar la respuesta al navegador, para que el tiempo
 * de respuesta no dependa de si el email existe (ni de lo que tarde el correo).
 *
 * @param callable $funcion Trabajo diferido.
 */
function asr_sus_diferir( callable $funcion ): void {
	add_action(
		'shutdown',
		static function () use ( $funcion ): void {
			if ( function_exists( 'fastcgi_finish_request' ) ) {
				fastcgi_finish_request();
			} elseif ( function_exists( 'litespeed_finish_request' ) ) {
				litespeed_finish_request();
			}
			$funcion();
		}
	);
}

/**
 * Registra un fallo de correo sin guardar el email completo.
 *
 * @param string $email Email.
 */
function asr_sus_registrar_fallo_correo( string $email ): void {
	$partes = explode( '@', $email );
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- diagnóstico de un fallo de envío.
	error_log( 'asr-suscripcion: fallo al enviar el correo a ***@' . ( $partes[1] ?? '?' ) );
}

/**
 * Crea o renueva un alta pendiente y envía la confirmación; a un activo le
 * envía un aviso breve. Se ejecuta diferido y con el mismo trabajo en todos los
 * casos, y respeta la espera entre dos correos al mismo email.
 *
 * @param string $email  Email validado.
 * @param string $medio  Medio ya saneado.
 * @param string $idioma `es` o `en`.
 */
function asr_sus_procesar_alta( string $email, string $medio, string $idioma ): void {
	$existente = asr_sus_obtener_por_email( $email );
	$ahora     = current_time( 'mysql', true );

	if ( $existente && ! empty( $existente->ultimo_correo ) && ( strtotime( $ahora . ' UTC' ) - strtotime( $existente->ultimo_correo . ' UTC' ) ) < ASR_SUS_ESPERA_CORREO ) {
		return; // Evita usar el formulario para inundar un buzón.
	}

	if ( $existente && 'activo' === $existente->estado ) {
		if ( asr_sus_enviar_ya_suscrito( $email, asr_sus_idioma_valido( $existente->idioma ) ) ) {
			asr_sus_actualizar( (int) $existente->id, array( 'ultimo_correo' => $ahora ) );
		} else {
			asr_sus_registrar_fallo_correo( $email );
		}
		return;
	}

	$token   = asr_sus_nuevo_token();
	$cambios = array(
		'medio'         => $medio,
		'estado'        => 'pendiente',
		'idioma'        => $idioma,
		'token_hash'    => asr_sus_hash_token( $token ),
		'token_expira'  => gmdate( 'Y-m-d H:i:s', time() + ASR_SUS_TOKEN_DIAS * DAY_IN_SECONDS ),
		'texto_version' => asr_sus_version_texto(),
		'origen'        => 'web',
		'fecha_alta'    => $ahora,
	);

	if ( $existente ) {
		// Baja o pendiente que vuelve a pedirlo: nuevo consentimiento.
		$cambios['fecha_confirmacion'] = null;
		$cambios['fecha_baja']         = null;
		asr_sus_actualizar( (int) $existente->id, $cambios );
		$id = (int) $existente->id;
	} else {
		$cambios['email'] = $email;
		$id               = asr_sus_insertar( $cambios );
		if ( 0 === $id ) {
			return;
		}
	}

	if ( asr_sus_enviar_confirmacion( $email, $idioma, $token ) ) {
		asr_sus_actualizar( $id, array( 'ultimo_correo' => $ahora ) );
	} else {
		asr_sus_registrar_fallo_correo( $email );
	}
}
