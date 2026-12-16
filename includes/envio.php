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
	delete_post_meta( $post_id, 'asr_sus_envio_aviso' );
	if ( 'no' === $eleccion['modo'] ) {
		update_post_meta( $post_id, 'asr_sus_estado_envio', 'cancelado' );
		return;
	}
	if ( 'hora' === $eleccion['modo'] && '' === $eleccion['hora'] ) {
		// Sin hora válida no se adivina: no se envía y el panel lo avisa.
		update_post_meta( $post_id, 'asr_sus_estado_envio', 'cancelado' );
		update_post_meta( $post_id, 'asr_sus_envio_aviso', 'hora_vacia' );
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
	if ( ! in_array( $estado, array( 'programado', 'cancelado' ), true ) || 'publish' !== get_post_status( $post_id ) || ! current_user_can( 'publish_post', $post_id ) ) {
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
 * Recuento de la cola del envío original (revisión 0) de un comunicado por estado.
 *
 * @param int $post_id ID del comunicado.
 * @return array<string, int>
 */
function asr_sus_recuento_cola( int $post_id ): array {
	global $wpdb;
	if ( ! asr_sus_esquema_ok() ) {
		return array();
	}
	$filas = $wpdb->get_results( $wpdb->prepare( 'SELECT estado, COUNT(*) AS n FROM ' . asr_sus_tabla_envios() . ' WHERE comunicado_id = %d AND revision = 0 GROUP BY estado', $post_id ) );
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
	if ( ! asr_sus_esquema_ok() ) {
		// Envíos detenidos: el comunicado sigue `programado` y se reintenta en 15 min.
		if ( ! wp_next_scheduled( 'asr_sus_iniciar_envio', array( $post_id ) ) ) {
			wp_schedule_single_event( time() + 15 * MINUTE_IN_SECONDS, 'asr_sus_iniciar_envio', array( $post_id ) );
		}
		return;
	}
	if ( ! $post || 'publish' !== $post->post_status ) {
		update_post_meta( $post_id, 'asr_sus_estado_envio', 'cancelado' );
		return;
	}
	update_post_meta( $post_id, 'asr_sus_estado_envio', 'enviando' );
	// La clave única (comunicado, revisión, suscriptor) impide duplicados.
	$wpdb->query(
		$wpdb->prepare(
			'INSERT IGNORE INTO ' . asr_sus_tabla_envios() . ' (comunicado_id, revision, suscriptor_id, estado, fecha_creacion) SELECT %d, 0, id, %s, %s FROM ' . asr_sus_tabla() . " WHERE estado = 'activo' AND idioma = %s",
			$post_id,
			'pendiente',
			current_time( 'mysql', true ),
			asr_sus_idioma_de_entrada( $post_id )
		)
	);
	asr_sus_cerrar_comunicados();
	asr_sus_programar_lote( time() );
	asr_sus_asegurar_latido();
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
 * Comunicados en `enviando`.
 *
 * @return int[]
 */
function asr_sus_comunicados_enviando(): array {
	return array_map(
		'intval',
		get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'any',
				'meta_key'       => 'asr_sus_estado_envio', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => 'enviando', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			)
		)
	);
}

/**
 * Cierra `enviando` → `enviado` en cada comunicado sin filas pendientes
 * ni reclamadas (incluye el caso de 0 suscriptores en ese idioma).
 */
function asr_sus_cerrar_comunicados(): void {
	global $wpdb;
	if ( ! asr_sus_esquema_ok() ) {
		return;
	}
	foreach ( asr_sus_comunicados_enviando() as $post_id ) {
		$abiertas = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . asr_sus_tabla_envios() . " WHERE comunicado_id = %d AND revision = 0 AND estado IN ('pendiente','enviando')", $post_id ) );
		if ( 0 === $abiertas ) {
			update_post_meta( $post_id, 'asr_sus_estado_envio', 'enviado' );
			update_post_meta( $post_id, 'asr_sus_envio_fin', time() );
		}
	}
	asr_sus_cerrar_correcciones();
}

/**
 * Bloqueo para que no corran dos lotes a la vez. Un cerrojo caducado se
 * toma con un UPDATE condicional sobre el valor antiguo (solo uno gana).
 *
 * @return bool
 */
function asr_sus_bloquear(): bool {
	global $wpdb;
	if ( add_option( 'asr_sus_cola_bloqueo', time(), '', false ) ) {
		return true;
	}
	$viejo = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'asr_sus_cola_bloqueo' ) );
	if ( '' === $viejo || time() - (int) $viejo <= 10 * MINUTE_IN_SECONDS ) {
		return false;
	}
	$tomado = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) time(), 'asr_sus_cola_bloqueo', $viejo ) );
	wp_cache_delete( 'asr_sus_cola_bloqueo', 'options' );
	return 1 === $tomado;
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

/**
 * Procesa una fila reclamada: envía y guarda el resultado. Nunca lanza.
 *
 * @param object $fila Fila de la cola con email e idioma.
 */
function asr_sus_enviar_fila( object $fila ): void {
	global $wpdb;
	$id       = (int) $fila->id;
	$intentos = (int) $fila->intentos + 1;
	$error    = '';
	try {
		$post = get_post( (int) $fila->comunicado_id );
		if ( 'activo' !== $fila->estado_sus || ! $post || 'publish' !== $post->post_status ) {
			$wpdb->update( asr_sus_tabla_envios(), array( 'estado' => 'omitido' ), array( 'id' => $id ) );
			return;
		}
		$revision = (int) $fila->revision;
		$corr     = null;
		if ( $revision > 0 ) {
			// Una corrección cancelada (o desaparecida) no envía nada más.
			$corr = asr_sus_correccion_de( (int) $fila->comunicado_id, $revision );
			if ( ! $corr || 'enviando' !== $corr->estado ) {
				$wpdb->update(
					asr_sus_tabla_envios(),
					array(
						'estado'       => 'omitido',
						'ultimo_error' => 'cancelado',
					),
					array( 'id' => $id )
				);
				return;
			}
		}
		$ok = asr_sus_enviar_comunicado( $post, (string) $fila->email, (string) $fila->idioma, (int) $fila->suscriptor_id, $error, $corr );
	} catch ( Throwable $e ) {
		$ok    = false;
		$error = get_class( $e ) . ': ' . str_ireplace( (string) $fila->email, '[email]', $e->getMessage() );
	}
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
			$resultado['estado']          = 'pendiente';
			$resultado['proximo_intento'] = gmdate( 'Y-m-d H:i:s', time() + asr_sus_espera_reintento( $intentos ) );
		}
	}
	$wpdb->update( asr_sus_tabla_envios(), $resultado, array( 'id' => $id ) );
}

add_action( 'asr_sus_procesar_cola', 'asr_sus_procesar_cola' );

/**
 * Evento programado: procesa un lote de la cola. El siguiente lote se
 * reprograma AL EMPEZAR (si el proceso muere, el evento ya existe) y se
 * ajusta o se quita al terminar.
 */
function asr_sus_procesar_cola(): void {
	global $wpdb;
	if ( ! asr_sus_esquema_ok() ) {
		// Envíos detenidos hasta resolver la migración; se reintenta en 15 min.
		if ( ! wp_next_scheduled( 'asr_sus_procesar_cola' ) ) {
			wp_schedule_single_event( time() + 15 * MINUTE_IN_SECONDS, 'asr_sus_procesar_cola' );
		}
		return;
	}
	$lote = asr_sus_ajustes_lote();
	wp_clear_scheduled_hook( 'asr_sus_procesar_cola' );
	wp_schedule_single_event( time() + $lote['pausa'], 'asr_sus_procesar_cola' );
	if ( ! asr_sus_bloquear() ) {
		return;
	}
	try {
		// Filas reclamadas por un proceso que murió (más de 15 min): vuelven a pendiente.
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . asr_sus_tabla_envios() . " SET estado = 'pendiente', proximo_intento = NULL WHERE estado = 'enviando' AND proximo_intento < %s", gmdate( 'Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS ) ) );
		$filas = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT e.id, e.comunicado_id, e.revision, e.suscriptor_id, e.intentos, s.email, s.idioma, s.estado AS estado_sus FROM ' . asr_sus_tabla_envios() . ' e JOIN ' . asr_sus_tabla() . " s ON s.id = e.suscriptor_id WHERE e.estado = 'pendiente' AND ( e.proximo_intento IS NULL OR e.proximo_intento <= %s ) ORDER BY e.id LIMIT %d",
				current_time( 'mysql', true ),
				$lote['tamano']
			)
		);
		foreach ( (array) $filas as $fila ) {
			// Reclamo condicional: solo sigue quien lo cambia de pendiente a enviando.
			$reclamada = $wpdb->query( $wpdb->prepare( 'UPDATE ' . asr_sus_tabla_envios() . " SET estado = 'enviando', proximo_intento = %s WHERE id = %d AND estado = 'pendiente'", current_time( 'mysql', true ), (int) $fila->id ) );
			if ( 1 === $reclamada ) {
				asr_sus_enviar_fila( $fila );
			}
		}
	} finally {
		delete_option( 'asr_sus_cola_bloqueo' );
	}

	asr_sus_cerrar_comunicados();
	// ¿Queda algo? Siguiente lote tras la pausa (o cuando venza el reintento más próximo).
	$siguiente = $wpdb->get_var( 'SELECT MIN(COALESCE(proximo_intento, \'1970-01-01 00:00:00\')) FROM ' . asr_sus_tabla_envios() . " WHERE estado = 'pendiente'" );
	wp_clear_scheduled_hook( 'asr_sus_procesar_cola' );
	if ( null !== $siguiente ) {
		wp_schedule_single_event( max( time() + $lote['pausa'], (int) strtotime( $siguiente . ' UTC' ) ), 'asr_sus_procesar_cola' );
	}
}

add_action( 'asr_sus_latido', 'asr_sus_latido' );

/**
 * Hay trabajo de envío: comunicados o correcciones en `enviando`, o filas abiertas.
 *
 * @return bool
 */
function asr_sus_hay_trabajo(): bool {
	global $wpdb;
	if ( ! asr_sus_esquema_ok() ) {
		return (bool) asr_sus_comunicados_enviando() || (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . asr_sus_tabla_envios() . " WHERE estado IN ('pendiente','enviando')" ) > 0;
	}
	return (bool) asr_sus_comunicados_enviando()
		|| (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . asr_sus_tabla_envios() . " WHERE estado IN ('pendiente','enviando')" ) > 0
		|| (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . asr_sus_tabla_correcciones() . " WHERE estado = 'enviando'" ) > 0;
}

/**
 * Programa el latido (cada 15 min mientras haya trabajo).
 */
function asr_sus_asegurar_latido(): void {
	if ( ! wp_next_scheduled( 'asr_sus_latido' ) ) {
		wp_schedule_single_event( time() + 15 * MINUTE_IN_SECONDS, 'asr_sus_latido' );
	}
}

/**
 * Latido: si había trabajo y el evento de la cola se perdió (caída), lo reactiva.
 */
function asr_sus_latido(): void {
	if ( ! asr_sus_hay_trabajo() ) {
		return;
	}
	if ( ! wp_next_scheduled( 'asr_sus_procesar_cola' ) ) {
		wp_schedule_single_event( time(), 'asr_sus_procesar_cola' );
	}
	asr_sus_asegurar_latido();
}
