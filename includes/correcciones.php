<?php
/**
 * Correcciones de un comunicado ya enviado (S6c): capa de dominio, sin pantalla.
 *
 * Una corrección reenvía el comunicado SOLO a quienes recibieron el original
 * (filas de revisión 0 en `enviado`) y siguen activos. Se registra en
 * `asr_sus_correcciones` (solo panel; nada público, ni REST ni MCP) y sus filas
 * de cola llevan `revision = N`. Nada se engancha a `save_post` ni a la REST:
 * solo se crea desde una acción explícita de una persona con permiso.
 *
 * @package Asr_Suscripcion
 */

// Consultas directas a tablas propias: no hay API del núcleo para ellas.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Segundos entre crear la corrección y empezar el envío (ventana para cancelar). */
const ASR_SUS_CORRECCION_ESPERA = 600;

add_action( 'asr_sus_iniciar_correccion', 'asr_sus_iniciar_correccion' );

/**
 * Condiciones de una corrección sobre una entrada (decisión 4), sin permisos.
 *
 * @param int         $post_id ID del comunicado.
 * @param string|null $corte   Corte guardado de la corrección (UTC); null = el de ahora.
 * @return true|WP_Error
 */
function asr_sus_requisitos_correccion( int $post_id, ?string $corte = null ) {
	if ( ! asr_sus_esquema_ok() ) {
		return new WP_Error( 'asr_sus_corr_esquema', __( 'Los envíos están detenidos: la actualización de la base de datos no se ha completado.', 'asr-suscripcion' ) );
	}
	$post = $post_id > 0 ? get_post( $post_id ) : null;
	if ( ! $post || 'post' !== $post->post_type || 'publish' !== $post->post_status ) {
		return new WP_Error( 'asr_sus_corr_no_publicada', __( 'La entrada no está publicada.', 'asr-suscripcion' ) );
	}
	$estado = (string) get_post_meta( $post_id, 'asr_sus_estado_envio', true );
	if ( 'cancelado' === $estado ) {
		return new WP_Error( 'asr_sus_corr_cancelado', __( 'El envío original está cancelado: no se puede enviar una corrección.', 'asr-suscripcion' ) );
	}
	if ( ! in_array( $estado, array( 'enviando', 'enviado' ), true ) ) {
		return new WP_Error( 'asr_sus_corr_no_enviado', __( 'El envío original aún no ha empezado: si todavía no se ha enviado, basta con editar la entrada.', 'asr-suscripcion' ) );
	}
	if ( 0 === asr_sus_destinatarios_correccion( $post_id, $corte ) ) {
		global $wpdb;
		if ( 'enviando' === $estado ) {
			return new WP_Error( 'asr_sus_corr_sin_destinatarios', __( 'Todavía no hay destinatarios: nadie ha recibido el original antes de la última edición de la entrada (quien aún no lo ha recibido lo recibirá ya corregido).', 'asr-suscripcion' ) );
		}
		$hubo = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . asr_sus_tabla_envios() . " WHERE comunicado_id = %d AND revision = 0 AND estado = 'enviado'", $post_id ) );
		if ( 0 === $hubo ) {
			return new WP_Error(
				'asr_sus_corr_retencion',
				sprintf(
					/* translators: %d: meses de retención. */
					__( 'No se puede enviar la corrección: el registro de quién recibió el original ya se ha borrado (se conserva %d meses) o no consta ningún envío.', 'asr-suscripcion' ),
					max( 1, (int) asr_sus_ajuste( 'retencion_envios' ) )
				)
			);
		}
		return new WP_Error( 'asr_sus_corr_sin_destinatarios', __( 'No hay destinatarios: nadie de quienes recibieron el original sigue suscrito.', 'asr-suscripcion' ) );
	}
	return true;
}

/**
 * Permiso de gestionar correcciones de una entrada (DUDA 58): `publish_posts`
 * y `edit_post` sobre ella. Se comprueba en CADA acción, también al cancelar.
 *
 * @param int $post_id ID del comunicado.
 * @param int $usuario ID del usuario; 0 = el actual.
 * @return bool
 */
function asr_sus_puede_gestionar_correccion( int $post_id, int $usuario = 0 ): bool {
	$usuario = $usuario > 0 ? $usuario : get_current_user_id();
	return $usuario > 0 && $post_id > 0 && user_can( $usuario, 'publish_posts' ) && user_can( $usuario, 'edit_post', $post_id );
}

/**
 * ¿Hace falta la confirmación reforzada (escribir el nº de destinatarios)?
 * Desde la 2.ª corrección (ya hubo otra no cancelada) o con más de 50 destinatarios (DUDA 59).
 *
 * @param int $post_id       ID del comunicado.
 * @param int $destinatarios Nº de destinatarios.
 * @return bool
 */
function asr_sus_correccion_requiere_confirmacion( int $post_id, int $destinatarios ): bool {
	global $wpdb;
	$previas = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . asr_sus_tabla_correcciones() . " WHERE comunicado_id = %d AND estado <> 'cancelada'", $post_id ) );
	return $previas > 0 || $destinatarios > 50;
}

/**
 * Sanea y valida la nota y los cambios (texto plano, sin HTML).
 *
 * @param string $nota    Nota (20-600 caracteres).
 * @param string $cambios Qué ha cambiado (opcional, máx. 600).
 * @return array{nota:string, cambios:string}|WP_Error
 */
function asr_sus_validar_textos_correccion( string $nota, string $cambios ) {
	$nota    = trim( sanitize_textarea_field( $nota ) );
	$cambios = trim( sanitize_textarea_field( $cambios ) );
	$largo   = mb_strlen( $nota );
	if ( $largo < 20 || $largo > 600 ) {
		return new WP_Error( 'asr_sus_corr_nota', __( 'La nota debe tener entre 20 y 600 caracteres.', 'asr-suscripcion' ) );
	}
	if ( mb_strlen( $cambios ) > 600 ) {
		return new WP_Error( 'asr_sus_corr_cambios', __( 'El resumen de cambios admite como máximo 600 caracteres.', 'asr-suscripcion' ) );
	}
	return array(
		'nota'    => $nota,
		'cambios' => $cambios,
	);
}

/**
 * ¿Puede corregir este comunicado? Requisitos de la decisión 4, permiso
 * (`publish_posts` + `edit_post`, DUDA 58) y ninguna corrección abierta.
 *
 * @param int $post_id ID del comunicado.
 * @param int $usuario ID del usuario; 0 = el actual.
 * @return true|WP_Error
 */
function asr_sus_puede_corregir( int $post_id, int $usuario = 0 ) {
	if ( ! asr_sus_puede_gestionar_correccion( $post_id, $usuario ) ) {
		return new WP_Error( 'asr_sus_corr_permiso', __( 'No tienes permiso para enviar una corrección de esta entrada.', 'asr-suscripcion' ) );
	}
	$req = asr_sus_requisitos_correccion( $post_id );
	if ( is_wp_error( $req ) ) {
		return $req;
	}
	if ( asr_sus_correccion_abierta( $post_id ) ) {
		return new WP_Error( 'asr_sus_corr_abierta', __( 'Ya hay una corrección programada o en curso para esta entrada.', 'asr-suscripcion' ) );
	}
	return true;
}

/**
 * Fragmento SQL (FROM…WHERE) de los destinatarios de una corrección: filas de
 * revisión 0 en `enviado` cuyo suscriptor sigue `activo` (el mismo ID) y que
 * recibieron el original antes del corte (UTC).
 *
 * @param int         $post_id ID del comunicado.
 * @param string|null $corte   Corte guardado (UTC); null = el de ahora.
 * @return string Ya preparado.
 */
function asr_sus_sql_destinatarios_correccion( int $post_id, ?string $corte = null ): string {
	global $wpdb;
	$corte = $corte ?? asr_sus_corte_correccion( $post_id );
	$sql   = $wpdb->prepare(
		' FROM ' . asr_sus_tabla_envios() . ' e JOIN ' . asr_sus_tabla() . " s ON s.id = e.suscriptor_id WHERE e.comunicado_id = %d AND e.revision = 0 AND e.estado = 'enviado' AND s.estado = 'activo'",
		$post_id
	);
	// Siempre la misma regla: recibió el original ANTES del corte. Las filas `enviado`
	// sin fecha (envíos antiguos) solo cuentan si el original ya está `enviado`.
	if ( 'enviado' === get_post_meta( $post_id, 'asr_sus_estado_envio', true ) ) {
		return $sql . $wpdb->prepare( ' AND ( e.fecha_envio IS NULL OR e.fecha_envio < %s )', $corte );
	}
	return $sql . $wpdb->prepare( ' AND e.fecha_envio IS NOT NULL AND e.fecha_envio < %s', $corte );
}

/**
 * Corte (UTC) de una corrección nueva: quien recibió el original ANTES del corte
 * es destinatario; quien lo recibe después ya lo recibe corregido. Sea P la última
 * modificación de la entrada y F el primer envío del original (fecha_envio más
 * antigua de la revisión 0 en `enviado`): si P >= F (hubo edición después de salir
 * el primer correo) el corte es P; si no (entrada sin editar desde que empezó el
 * envío) es ahora + 1 s, es decir, todos los que recibieron el original. Se usa
 * para el recuento previo (pantalla y CLI) y se congela al crear (columna `corte`).
 *
 * @param int $post_id ID del comunicado.
 * @return string Fecha UTC `Y-m-d H:i:s`.
 */
function asr_sus_corte_correccion( int $post_id ): string {
	global $wpdb;
	$post = get_post( $post_id );
	$p    = $post ? (string) $post->post_modified_gmt : '';
	$f    = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(fecha_envio) FROM ' . asr_sus_tabla_envios() . " WHERE comunicado_id = %d AND revision = 0 AND estado = 'enviado'", $post_id ) );
	if ( '' !== $p && '0000-00-00 00:00:00' !== $p && '' !== $f && $p > $f ) {
		return $p;
	}
	// Sin edición posterior al primer envío (P <= F, también si coinciden en el mismo segundo): todos. +1 s para incluir lo enviado en este segundo (la regla es `<`).
	return gmdate( 'Y-m-d H:i:s', time() + 1 );
}

/**
 * Nº de destinatarios de una corrección (decisión 5).
 *
 * @param int         $post_id ID del comunicado.
 * @param string|null $corte   Corte guardado (UTC); null = el de ahora.
 * @return int
 */
function asr_sus_destinatarios_correccion( int $post_id, ?string $corte = null ): int {
	global $wpdb;
	return (int) $wpdb->get_var( 'SELECT COUNT(DISTINCT e.suscriptor_id)' . asr_sus_sql_destinatarios_correccion( $post_id, $corte ) );
}

/**
 * Corrección abierta (`programada` o `enviando`) de un comunicado.
 *
 * @param int $post_id ID del comunicado.
 * @return object|null
 */
function asr_sus_correccion_abierta( int $post_id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . asr_sus_tabla_correcciones() . " WHERE comunicado_id = %d AND estado IN ('programada','enviando') ORDER BY revision DESC LIMIT 1", $post_id ) );
}

/**
 * Corrección por ID.
 *
 * @param int $id ID de la corrección.
 * @return object|null
 */
function asr_sus_obtener_correccion( int $id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . asr_sus_tabla_correcciones() . ' WHERE id = %d', $id ) );
}

/**
 * Asunto de la corrección: titular en UNA línea (sin saltos ni control) con marca de idioma.
 * El prefijo sale con __() en la localización activa: llamar dentro de asr_sus_en_idioma() para correos.
 *
 * @param string $titulo Titular.
 * @return string
 */
function asr_sus_asunto_correccion( string $titulo ): string {
	$titulo = (string) wp_check_invalid_utf8( wp_strip_all_tags( $titulo ), true );
	$limpio = preg_replace( '/[\x00-\x1F\x7F\s]+/u', ' ', $titulo );
	if ( null === $limpio ) {
		// Fallback sin /u si aun así falla la expresión: solo ASCII de control y espacios.
		$limpio = preg_replace( '/[\x00-\x20\x7F]+/', ' ', $titulo );
	}
	$titulo = trim( (string) $limpio );
	/* translators: %s: titular del comunicado. */
	return sprintf( __( 'Corrección: %s', 'asr-suscripcion' ), $titulo );
}

/**
 * Crea y programa una corrección. El número de revisión lo calcula el servidor
 * y «ninguna abierta» se comprueba bajo un bloqueo por comunicado (GET_LOCK),
 * con la clave única (comunicado, revisión) como red de seguridad.
 *
 * @param int    $post_id ID del comunicado.
 * @param string $nota    Nota para el lector (20-600 caracteres, sin HTML).
 * @param string $cambios Qué ha cambiado (opcional, máx. 600).
 * @param int    $usuario ID del usuario que la envía (se comprueba su permiso).
 * @return int|WP_Error ID de la corrección.
 */
function asr_sus_crear_correccion( int $post_id, string $nota, string $cambios, int $usuario ) {
	global $wpdb;
	if ( $usuario < 1 ) {
		return new WP_Error( 'asr_sus_corr_permiso', __( 'No tienes permiso para enviar una corrección de esta entrada.', 'asr-suscripcion' ) );
	}
	$textos = asr_sus_validar_textos_correccion( $nota, $cambios );
	if ( is_wp_error( $textos ) ) {
		return $textos;
	}
	$nota    = $textos['nota'];
	$cambios = $textos['cambios'];

	$bloqueo = 'asr_sus_corr_' . $wpdb->prefix . $post_id;
	if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', $bloqueo ) ) ) {
		return new WP_Error( 'asr_sus_corr_ocupado', __( 'Hay otra operación en curso sobre esta entrada. Inténtalo de nuevo.', 'asr-suscripcion' ) );
	}
	try {
		$ok = asr_sus_puede_corregir( $post_id, $usuario );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$corte    = asr_sus_corte_correccion( $post_id );
		$revision = 1 + (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(revision) FROM ' . asr_sus_tabla_correcciones() . ' WHERE comunicado_id = %d', $post_id ) );
		$ahora    = time();
		$inicio   = $ahora + (int) apply_filters( 'asr_sus_correccion_espera', ASR_SUS_CORRECCION_ESPERA );
		$inserta  = $wpdb->insert(
			asr_sus_tabla_correcciones(),
			array(
				'comunicado_id'    => $post_id,
				'revision'         => $revision,
				'idioma'           => asr_sus_idioma_de_entrada( $post_id ),
				'nota'             => $nota,
				'cambios'          => '' === $cambios ? null : $cambios,
				'autor_id'         => $usuario,
				'estado'           => 'programada',
				'destinatarios'    => asr_sus_destinatarios_correccion( $post_id, $corte ),
				'corte'            => $corte,
				'fecha_creacion'   => gmdate( 'Y-m-d H:i:s', $ahora ),
				'fecha_programada' => gmdate( 'Y-m-d H:i:s', $inicio ),
			)
		);
		if ( 1 !== $inserta ) {
			return new WP_Error( 'asr_sus_corr_bd', __( 'No se ha podido registrar la corrección.', 'asr-suscripcion' ) );
		}
		$id = (int) $wpdb->insert_id;
		wp_schedule_single_event( $inicio, 'asr_sus_iniciar_correccion', array( $id ) );
		return $id;
	} finally {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $bloqueo ) );
	}
}

/**
 * Cancela una corrección: `programada` (antes de que empiece) o `enviando`
 * (las filas aún pendientes pasan a `omitido`/`cancelado`; las ya enviadas no se deshacen).
 *
 * @param int $id ID de la corrección.
 * @return bool True si se canceló.
 */
function asr_sus_cancelar_correccion( int $id ): bool {
	global $wpdb;
	if ( ! asr_sus_esquema_ok() ) {
		return false;
	}
	$corr = asr_sus_obtener_correccion( $id );
	if ( ! $corr ) {
		return false;
	}
	$ahora = gmdate( 'Y-m-d H:i:s' );
	$tabla = asr_sus_tabla_correcciones();
	if ( 'programada' === $corr->estado ) {
		$n = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$tabla} SET estado = 'cancelada', fecha_fin = %s WHERE id = %d AND estado = 'programada'", $ahora, $id ) );
		wp_clear_scheduled_hook( 'asr_sus_iniciar_correccion', array( $id ) );
		return 1 === $n;
	}
	if ( 'enviando' === $corr->estado ) {
		$n = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$tabla} SET estado = 'cancelada', fecha_fin = %s WHERE id = %d AND estado = 'enviando'", $ahora, $id ) );
		if ( 1 === $n ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . asr_sus_tabla_envios() . " SET estado = 'omitido', ultimo_error = 'cancelado' WHERE comunicado_id = %d AND revision = %d AND estado = 'pendiente'", (int) $corr->comunicado_id, (int) $corr->revision ) );
		}
		return 1 === $n;
	}
	return false;
}

/**
 * Evento `asr_sus_iniciar_correccion`: pasa a `enviando` (solo uno gana),
 * revalida los requisitos (si ya no se cumplen, cancela) y mete en la cola a
 * los destinatarios con `revision = N`. Después activa la cola y el latido.
 *
 * @param int $id ID de la corrección.
 */
function asr_sus_iniciar_correccion( int $id ): void {
	global $wpdb;
	if ( ! asr_sus_esquema_ok() ) {
		// Envíos detenidos: la corrección sigue `programada` y se reintenta en 15 min.
		if ( ! wp_next_scheduled( 'asr_sus_iniciar_correccion', array( $id ) ) ) {
			wp_schedule_single_event( time() + 15 * MINUTE_IN_SECONDS, 'asr_sus_iniciar_correccion', array( $id ) );
		}
		return;
	}
	$corr = asr_sus_obtener_correccion( $id );
	if ( ! $corr || 'programada' !== $corr->estado ) {
		return;
	}
	$tabla = asr_sus_tabla_correcciones();
	if ( 1 !== (int) $wpdb->query( $wpdb->prepare( "UPDATE {$tabla} SET estado = 'enviando' WHERE id = %d AND estado = 'programada'", $id ) ) ) {
		return;
	}
	asr_sus_poblar_correccion( $corr );
	asr_sus_programar_lote( time() );
	asr_sus_asegurar_latido();
}

/**
 * Corrección por comunicado y revisión.
 *
 * @param int $post_id  ID del comunicado.
 * @param int $revision Revisión.
 * @return object|null
 */
function asr_sus_correccion_de( int $post_id, int $revision ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . asr_sus_tabla_correcciones() . ' WHERE comunicado_id = %d AND revision = %d', $post_id, $revision ) );
}

/**
 * Mete en la cola a los destinatarios de una corrección en `enviando`
 * (idempotente: `INSERT IGNORE` por la clave única). Si ya no se cumplen los
 * requisitos o no hay a quién enviar, la corrección se cancela.
 *
 * @param object $corr Fila de la corrección.
 */
function asr_sus_poblar_correccion( object $corr ): void {
	global $wpdb;
	$tabla   = asr_sus_tabla_correcciones();
	$post_id = (int) $corr->comunicado_id;
	// Corte congelado al crear (las correcciones anteriores a la columna usan su fecha de creación).
	$corte = ! empty( $corr->corte ) ? (string) $corr->corte : (string) $corr->fecha_creacion;
	if ( is_wp_error( asr_sus_requisitos_correccion( $post_id, $corte ) ) ) {
		$wpdb->query( $wpdb->prepare( "UPDATE {$tabla} SET estado = 'cancelada', fecha_fin = %s WHERE id = %d AND estado = 'enviando'", gmdate( 'Y-m-d H:i:s' ), (int) $corr->id ) );
		return;
	}
	$wpdb->query(
		$wpdb->prepare(
			'INSERT IGNORE INTO ' . asr_sus_tabla_envios() . ' (comunicado_id, revision, suscriptor_id, estado, fecha_creacion) SELECT e.comunicado_id, %d, e.suscriptor_id, %s, %s',
			(int) $corr->revision,
			'pendiente',
			current_time( 'mysql', true )
		) . asr_sus_sql_destinatarios_correccion( $post_id, $corte )
	);
}

/**
 * Cierra las correcciones en `enviando` sin filas abiertas (`enviada`, con
 * destinatarios reales y `fecha_fin`) sin tocar el estado del original. Una
 * corrección atascada sin ninguna fila (el proceso murió tras pasar a
 * `enviando`, o no se insertó nada) se repuebla pasados 15 min desde su hora
 * de inicio; si no hay a quién enviar, se cancela. Así no bloquea nuevas.
 */
function asr_sus_cerrar_correcciones(): void {
	global $wpdb;
	if ( ! asr_sus_esquema_ok() ) {
		return;
	}
	$tabla = asr_sus_tabla_correcciones();
	$env   = asr_sus_tabla_envios();
	foreach ( (array) $wpdb->get_results( "SELECT * FROM {$tabla} WHERE estado = 'enviando'" ) as $corr ) {
		$cuenta = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS total, SUM(estado IN ('pendiente','enviando')) AS abiertas, SUM(estado = 'enviado') AS enviadas FROM {$env} WHERE comunicado_id = %d AND revision = %d", (int) $corr->comunicado_id, (int) $corr->revision ) );
		if ( 0 === (int) $cuenta->total ) {
			$inicio = (int) strtotime( (string) $corr->fecha_programada . ' UTC' );
			if ( time() - $inicio > 15 * MINUTE_IN_SECONDS ) {
				asr_sus_poblar_correccion( $corr );
				$cuenta = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS total, SUM(estado IN ('pendiente','enviando')) AS abiertas FROM {$env} WHERE comunicado_id = %d AND revision = %d", (int) $corr->comunicado_id, (int) $corr->revision ) );
				if ( 0 === (int) $cuenta->total ) {
					$wpdb->query( $wpdb->prepare( "UPDATE {$tabla} SET estado = 'cancelada', fecha_fin = %s WHERE id = %d AND estado = 'enviando'", gmdate( 'Y-m-d H:i:s' ), (int) $corr->id ) );
				}
			}
			continue;
		}
		if ( 0 === (int) $cuenta->abiertas ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$tabla} SET estado = 'enviada', destinatarios = %d, fecha_fin = %s WHERE id = %d AND estado = 'enviando'", (int) $cuenta->enviadas, gmdate( 'Y-m-d H:i:s' ), (int) $corr->id ) );
		}
	}
}

/**
 * URL de la pantalla «Enviar corrección» (página oculta del admin).
 *
 * @param int $post_id ID del comunicado.
 * @return string
 */
function asr_sus_url_correccion( int $post_id ): string {
	return add_query_arg(
		array(
			'page'       => 'asr-sus-correccion',
			'comunicado' => $post_id,
		),
		admin_url( 'admin.php' )
	);
}

/**
 * Devuelve a la cola las filas en `error` de UNA corrección (nunca las de otra
 * revisión ni las enviadas). Si la corrección estaba `enviada`, la reabre a
 * `enviando` (el lote omite las filas de una corrección que no lo está) y el
 * cierre la vuelve a cerrar recalculando los enviados.
 *
 * @param int $id ID de la corrección.
 * @return int Filas devueltas a la cola; -1 si la corrección no admite reintento.
 */
function asr_sus_reintentar_correccion( int $id ): int {
	global $wpdb;
	if ( ! asr_sus_esquema_ok() ) {
		return -1;
	}
	$corr = asr_sus_obtener_correccion( $id );
	if ( ! $corr || ! in_array( $corr->estado, array( 'enviando', 'enviada' ), true ) ) {
		return -1;
	}
	$con_error = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . asr_sus_tabla_envios() . " WHERE comunicado_id = %d AND revision = %d AND estado = 'error'", (int) $corr->comunicado_id, (int) $corr->revision ) );
	if ( 0 === $con_error ) {
		return 0;
	}
	// UNA sola sentencia: las filas vuelven a `pendiente` y la corrección a
	// `enviando` a la vez, así un lote concurrente nunca ve filas pendientes de
	// una corrección «enviada» (las omitiría como canceladas).
	$hecho = (int) $wpdb->query(
		$wpdb->prepare(
			'UPDATE ' . asr_sus_tabla_envios() . ' e JOIN ' . asr_sus_tabla_correcciones() . " c ON c.comunicado_id = e.comunicado_id AND c.revision = e.revision SET e.estado = 'pendiente', e.intentos = 0, e.proximo_intento = NULL, e.ultimo_error = '', c.estado = 'enviando', c.fecha_fin = NULL WHERE c.id = %d AND c.estado IN ('enviando','enviada') AND e.estado = 'error'",
			$id
		)
	);
	if ( $hecho > 0 ) {
		asr_sus_programar_lote( time() );
		asr_sus_asegurar_latido();
		return $con_error;
	}
	return 0;
}
