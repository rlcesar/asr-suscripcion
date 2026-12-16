<?php
/**
 * Envío programado de comunicados (S3): programación al publicar por primera
 * vez, cola en la tabla asr_sus_envios y procesado por lotes con WP-Cron.
 *
 * Estado por entrada (meta `asr_sus_estado_envio`, no se copia a traducciones):
 * programado | enviando | enviado | cancelado. Que la meta exista significa que
 * ya se decidió y nunca se vuelve a programar por sí solo (actualizar no reenvía).
 *
 * @package Asr_Suscripcion
 */

// Consultas directas a tablas propias: no hay API del núcleo para ellas.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ASR_SUS_REINTENTOS      = 3;
const ASR_SUS_RETRASO_DEFECTO = 30 * MINUTE_IN_SECONDS;

add_filter(
	'is_protected_meta',
	static function ( bool $protegida, string $clave ): bool {
		return $protegida || 0 === strpos( $clave, 'asr_sus_' );
	},
	10,
	2
);

/**
 * Elección del editor: modo (`30`, `hora`, `no`) y hora HH:MM.
 * Lee el formulario del editor clásico si trae su nonce; si no, lo guardado.
 *
 * @param int $post_id ID de la entrada.
 * @return array{modo:string, hora:string}
 */
function asr_sus_eleccion( int $post_id ): array {
	$modo = (string) get_post_meta( $post_id, 'asr_sus_envio_modo', true );
	$hora = (string) get_post_meta( $post_id, 'asr_sus_envio_hora', true );
	if ( isset( $_POST['asr_sus_envio_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['asr_sus_envio_nonce'] ) ), 'asr_sus_envio' ) ) {
		$modo = isset( $_POST['asr_sus_envio_modo'] ) ? sanitize_text_field( wp_unslash( $_POST['asr_sus_envio_modo'] ) ) : $modo;
		$hora = isset( $_POST['asr_sus_envio_hora'] ) ? sanitize_text_field( wp_unslash( $_POST['asr_sus_envio_hora'] ) ) : $hora;
	}
	return array(
		'modo' => in_array( $modo, array( '30', 'hora', 'no' ), true ) ? $modo : '30',
		'hora' => preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $hora ) ? $hora : '',
	);
}

/**
 * Próxima ocurrencia de HH:MM (zona horaria del sitio) a partir de `$desde`.
 *
 * @param string $hora  HH:MM.
 * @param int    $desde Marca de tiempo UTC.
 * @return int Marca de tiempo UTC.
 */
function asr_sus_proxima_hora( string $hora, int $desde ): int {
	$dia = ( new DateTimeImmutable( '@' . $desde ) )->setTimezone( wp_timezone() );
	$f   = DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $dia->format( 'Y-m-d' ) . ' ' . $hora, wp_timezone() );
	if ( ! $f ) {
		return $desde + ASR_SUS_RETRASO_DEFECTO;
	}
	if ( $f->getTimestamp() <= $desde ) {
		$f = $f->modify( '+1 day' );
	}
	return $f->getTimestamp();
}

/**
 * Marca de envío según la elección.
 *
 * @param array{modo:string, hora:string} $eleccion Elección.
 * @param int                             $base     Marca de la publicación.
 * @return int
 */
function asr_sus_marca_envio( array $eleccion, int $base ): int {
	if ( 'hora' === $eleccion['modo'] && '' !== $eleccion['hora'] ) {
		return asr_sus_proxima_hora( $eleccion['hora'], time() );
	}
	return max( $base + ASR_SUS_RETRASO_DEFECTO, time() + MINUTE_IN_SECONDS );
}

/**
 * Programa el envío de una entrada y guarda su estado.
 *
 * @param int                             $post_id  ID.
 * @param array{modo:string, hora:string} $eleccion Elección.
 * @param int                             $base     Marca de la publicación.
 */
function asr_sus_programar( int $post_id, array $eleccion, int $base ): void {
	wp_clear_scheduled_hook( 'asr_sus_iniciar_envio', array( $post_id ) );
	update_post_meta( $post_id, 'asr_sus_envio_modo', $eleccion['modo'] );
	update_post_meta( $post_id, 'asr_sus_envio_hora', $eleccion['hora'] );
	if ( 'no' === $eleccion['modo'] ) {
		update_post_meta( $post_id, 'asr_sus_estado_envio', 'cancelado' );
		return;
	}
	$ts = asr_sus_marca_envio( $eleccion, $base );
	update_post_meta( $post_id, 'asr_sus_estado_envio', 'programado' );
	update_post_meta( $post_id, 'asr_sus_envio_ts', $ts );
	wp_schedule_single_event( $ts, 'asr_sus_iniciar_envio', array( $post_id ) );
}

add_action( 'transition_post_status', 'asr_sus_al_cambiar_estado', 10, 3 );

/**
 * Al pasar a `publish` por primera vez, programa el envío. Solo si lo hace una
 * persona con permiso (o una publicación programada previamente por una);
 * los borradores y lo creado en borrador por el MCP nunca envían.
 *
 * @param string  $nuevo Estado nuevo.
 * @param string  $viejo Estado anterior.
 * @param WP_Post $post  Entrada.
 */
function asr_sus_al_cambiar_estado( string $nuevo, string $viejo, WP_Post $post ): void {
	if ( 'publish' !== $nuevo || 'publish' === $viejo || 'post' !== $post->post_type ) {
		return;
	}
	if ( wp_is_post_revision( $post->ID ) || wp_is_post_autosave( $post->ID ) || metadata_exists( 'post', $post->ID, 'asr_sus_estado_envio' ) ) {
		return;
	}
	if ( 'future' !== $viejo && ( ! is_user_logged_in() || ! current_user_can( 'publish_post', $post->ID ) ) ) {
		return;
	}
	update_post_meta( $post->ID, 'asr_sus_publicado_ts', time() );
	asr_sus_programar( $post->ID, asr_sus_eleccion( $post->ID ), time() );
}

/**
 * Cambia la programación desde el editor (solo si el envío no ha empezado).
 *
 * @param int $post_id ID.
 */
function asr_sus_reprogramar_desde_editor( int $post_id ): void {
	$estado = (string) get_post_meta( $post_id, 'asr_sus_estado_envio', true );
	if ( ! in_array( $estado, array( 'programado', 'cancelado' ), true ) || 'publish' !== get_post_status( $post_id ) ) {
		return;
	}
	$eleccion = asr_sus_eleccion( $post_id );
	$previa   = array(
		'modo' => (string) get_post_meta( $post_id, 'asr_sus_envio_modo', true ),
		'hora' => (string) get_post_meta( $post_id, 'asr_sus_envio_hora', true ),
	);
	if ( $eleccion === $previa ) {
		return;
	}
	if ( 'cancelado' === $estado && 'no' === $eleccion['modo'] ) {
		return;
	}
	asr_sus_programar( $post_id, $eleccion, (int) get_post_meta( $post_id, 'asr_sus_publicado_ts', true ) );
}

/**
 * Suscriptores activos de un idioma.
 *
 * @param string $idioma `es` o `en`.
 * @return int
 */
function asr_sus_contar_activos( string $idioma ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . asr_sus_tabla() . " WHERE estado = 'activo' AND idioma = %s", $idioma ) );
}

/**
 * Recuento de la cola de un comunicado por estado.
 *
 * @param int $post_id ID del comunicado.
 * @return array<string, int>
 */
function asr_sus_recuento_cola( int $post_id ): array {
	global $wpdb;
	$filas = $wpdb->get_results( $wpdb->prepare( 'SELECT estado, COUNT(*) AS n FROM ' . asr_sus_tabla_envios() . ' WHERE comunicado_id = %d GROUP BY estado', $post_id ) );
	$r     = array();
	foreach ( (array) $filas as $fila ) {
		$r[ $fila->estado ] = (int) $fila->n;
	}
	return $r;
}

add_action( 'asr_sus_iniciar_envio', 'asr_sus_iniciar_envio' );

/**
 * Evento programado: empieza el envío (rellena la cola con los activos del
 * idioma de la entrada y lanza el primer lote).
 *
 * @param int $post_id ID del comunicado.
 */
function asr_sus_iniciar_envio( int $post_id ): void {
	global $wpdb;
	$post = get_post( $post_id );
	if ( 'programado' !== get_post_meta( $post_id, 'asr_sus_estado_envio', true ) ) {
		return;
	}
	if ( ! $post || 'publish' !== $post->post_status ) {
		update_post_meta( $post_id, 'asr_sus_estado_envio', 'cancelado' );
		return;
	}
	update_post_meta( $post_id, 'asr_sus_estado_envio', 'enviando' );
	// La clave única (comunicado, suscriptor) impide duplicados.
	$wpdb->query(
		$wpdb->prepare(
			'INSERT IGNORE INTO ' . asr_sus_tabla_envios() . ' (comunicado_id, suscriptor_id, estado) SELECT %d, id, %s FROM ' . asr_sus_tabla() . " WHERE estado = 'activo' AND idioma = %s",
			$post_id,
			'pendiente',
			asr_sus_idioma_de_entrada( $post_id )
		)
	);
	asr_sus_programar_lote( time() );
}

/**
 * Programa (un solo disparo) el siguiente lote.
 *
 * @param int $ts Marca de tiempo.
 */
function asr_sus_programar_lote( int $ts ): void {
	if ( ! wp_next_scheduled( 'asr_sus_procesar_cola' ) ) {
		wp_schedule_single_event( $ts, 'asr_sus_procesar_cola' );
	}
}

/**
 * Bloqueo simple para que no corran dos lotes a la vez.
 *
 * @return bool
 */
function asr_sus_bloquear(): bool {
	if ( add_option( 'asr_sus_cola_bloqueo', time(), '', false ) ) {
		return true;
	}
	if ( time() - (int) get_option( 'asr_sus_cola_bloqueo', 0 ) > 10 * MINUTE_IN_SECONDS ) {
		update_option( 'asr_sus_cola_bloqueo', time(), false );
		return true;
	}
	return false;
}

/**
 * Espera antes del reintento número `$intentos` (crece con cada intento).
 *
 * @param int $intentos Intentos ya hechos.
 * @return int Segundos.
 */
function asr_sus_espera_reintento( int $intentos ): int {
	return (int) apply_filters( 'asr_sus_espera_reintento', 10 * MINUTE_IN_SECONDS * $intentos, $intentos );
}

/**
 * Registra un fallo sin guardar el email completo.
 *
 * @param int    $post_id       Comunicado.
 * @param int    $suscriptor_id Suscriptor.
 * @param string $motivo        Motivo ya sin email.
 */
function asr_sus_registrar_fallo( int $post_id, int $suscriptor_id, string $motivo ): void {
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- registro de errores de envío sin datos personales.
	error_log( sprintf( '[asr-suscripcion] fallo de envío: comunicado %d, suscriptor %d: %s', $post_id, $suscriptor_id, mb_substr( $motivo, 0, 120 ) ) );
}

add_action( 'asr_sus_procesar_cola', 'asr_sus_procesar_cola' );

/**
 * Evento programado: procesa un lote de la cola y reprograma el siguiente.
 */
function asr_sus_procesar_cola(): void {
	global $wpdb;
	// Un solo evento vivo: se quita el actual y se reprograma al final.
	wp_clear_scheduled_hook( 'asr_sus_procesar_cola' );
	if ( ! asr_sus_bloquear() ) {
		asr_sus_programar_lote( time() + MINUTE_IN_SECONDS );
		return;
	}
	$lote  = asr_sus_ajustes_lote();
	$tocan = array();
	try {
		$ahora = current_time( 'mysql', true );
		$filas = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT e.id, e.comunicado_id, e.suscriptor_id, e.intentos, s.email, s.idioma, s.estado AS estado_sus FROM ' . asr_sus_tabla_envios() . ' e JOIN ' . asr_sus_tabla() . " s ON s.id = e.suscriptor_id WHERE e.estado = 'pendiente' AND ( e.proximo_intento IS NULL OR e.proximo_intento <= %s ) ORDER BY e.id LIMIT %d",
				$ahora,
				$lote['tamano']
			)
		);
		foreach ( (array) $filas as $fila ) {
			$tocan[ (int) $fila->comunicado_id ] = true;
			$id                                  = (int) $fila->id;
			$post                                = get_post( (int) $fila->comunicado_id );
			if ( 'activo' !== $fila->estado_sus || ! $post || 'publish' !== $post->post_status ) {
				$wpdb->update( asr_sus_tabla_envios(), array( 'estado' => 'omitido' ), array( 'id' => $id ) );
				continue;
			}
			$error     = '';
			$ok        = asr_sus_enviar_comunicado( $post, (string) $fila->email, (string) $fila->idioma, (int) $fila->suscriptor_id, $error );
			$intentos  = (int) $fila->intentos + 1;
			$resultado = array( 'intentos' => $intentos );
			if ( $ok ) {
				$resultado += array(
					'estado'          => 'enviado',
					'fecha_envio'     => current_time( 'mysql', true ),
					'proximo_intento' => null,
					'ultimo_error'    => '',
				);
			} else {
				asr_sus_registrar_fallo( (int) $fila->comunicado_id, (int) $fila->suscriptor_id, $error );
				$resultado['ultimo_error'] = mb_substr( $error, 0, 80 );
				if ( $intentos >= ASR_SUS_REINTENTOS ) {
					$resultado['estado'] = 'error';
				} else {
					$resultado['proximo_intento'] = gmdate( 'Y-m-d H:i:s', time() + asr_sus_espera_reintento( $intentos ) );
				}
			}
			$wpdb->update( asr_sus_tabla_envios(), $resultado, array( 'id' => $id ) );
		}
	} finally {
		delete_option( 'asr_sus_cola_bloqueo' );
	}

	// ¿Queda algo? Siguiente lote tras la pausa (o cuando venza el reintento más próximo).
	$siguiente = $wpdb->get_var( 'SELECT MIN(COALESCE(proximo_intento, \'1970-01-01 00:00:00\')) FROM ' . asr_sus_tabla_envios() . " WHERE estado = 'pendiente'" );
	if ( null !== $siguiente ) {
		$marca = max( time() + $lote['pausa'], (int) strtotime( $siguiente . ' UTC' ) );
		asr_sus_programar_lote( $marca );
		return;
	}
	foreach ( array_keys( $tocan ) as $post_id ) {
		if ( 'enviando' === get_post_meta( $post_id, 'asr_sus_estado_envio', true ) ) {
			update_post_meta( $post_id, 'asr_sus_estado_envio', 'enviado' );
			update_post_meta( $post_id, 'asr_sus_envio_fin', time() );
		}
	}
}
