<?php
/**
 * Tablas propias (dbDelta con versión de esquema) y acceso a suscriptores.
 *
 * Las tablas nunca se exponen por REST. El token de confirmación solo se
 * guarda como hash SHA-256; el correo recibe el token en claro, una vez.
 *
 * @package Asr_Suscripcion
 */

// Consultas directas a tablas propias: no hay API del núcleo para ellas.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ASR_SUS_ESQUEMA = 6;

/**
 * Nombre de la tabla de suscriptores.
 *
 * @return string
 */
function asr_sus_tabla(): string {
	global $wpdb;
	return $wpdb->prefix . 'asr_sus_suscriptores';
}

/**
 * Nombre de la tabla de envíos.
 *
 * @return string
 */
function asr_sus_tabla_envios(): string {
	global $wpdb;
	return $wpdb->prefix . 'asr_sus_envios';
}

/**
 * Nombre de la tabla de supresión (hash del email de quien se dio de baja).
 *
 * @return string
 */
function asr_sus_tabla_supresion(): string {
	global $wpdb;
	return $wpdb->prefix . 'asr_sus_supresion';
}

/**
 * Nombre de la tabla de correcciones (registro interno, solo panel).
 *
 * @return string
 */
function asr_sus_tabla_correcciones(): string {
	global $wpdb;
	return $wpdb->prefix . 'asr_sus_correcciones';
}

/**
 * Índices de una tabla propia agrupados por nombre (columnas en orden).
 *
 * @param string $tabla Nombre completo de la tabla.
 * @return array<string, string[]>|null Null si la tabla no existe o la consulta falla.
 */
function asr_sus_indices_tabla( string $tabla ): ?array {
	global $wpdb;
	$existe = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $tabla ) ) );
	if ( $tabla !== $existe ) {
		return null;
	}
	$filas = $wpdb->get_results( "SHOW INDEX FROM {$tabla}", ARRAY_A );
	if ( ! is_array( $filas ) ) {
		return null;
	}
	$indices = array();
	foreach ( $filas as $fila ) {
		$indices[ $fila['Key_name'] ][ (int) $fila['Seq_in_index'] ] = $fila['Column_name'];
	}
	foreach ( $indices as $nombre => $columnas ) {
		ksort( $columnas );
		$indices[ $nombre ] = array_values( $columnas );
	}
	return $indices;
}

/**
 * Comprueba que la cola tiene la columna `revision` y el índice único de esquema 5.
 *
 * @return bool
 */
function asr_sus_cola_esquema_5_ok(): bool {
	global $wpdb;
	$env     = asr_sus_tabla_envios();
	$indices = asr_sus_indices_tabla( $env );
	if ( null === $indices ) {
		return false;
	}
	$columna = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$env} LIKE %s", 'revision' ) );
	return 'revision' === $columna
		&& array( 'comunicado_id', 'revision', 'suscriptor_id' ) === ( $indices['comunicado_revision_suscriptor'] ?? null )
		&& ! isset( $indices['comunicado_suscriptor'] );
}

/**
 * Migración al esquema 5 (idempotente): `revision` en la cola y cambio del
 * índice único. `dbDelta` no cambia la composición de un índice único, así
 * que va en una sola sentencia ALTER TABLE (atómica). Las filas existentes
 * quedan en revisión 0.
 *
 * @return bool True si la cola queda en esquema 5 (o no hay tabla que migrar).
 */
function asr_sus_migrar_5(): bool {
	global $wpdb;
	$env     = asr_sus_tabla_envios();
	$indices = asr_sus_indices_tabla( $env );
	if ( null === $indices ) {
		// Sin tabla (instalación limpia): la creará dbDelta ya con el esquema 5.
		return true;
	}
	if ( isset( $indices['comunicado_suscriptor'] ) ) {
		$columna = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$env} LIKE %s", 'revision' ) );
		$altas   = ( 'revision' === $columna ? '' : 'ADD COLUMN revision smallint(5) unsigned NOT NULL DEFAULT 0 AFTER suscriptor_id, ' )
			. 'DROP INDEX comunicado_suscriptor';
		if ( ! isset( $indices['comunicado_revision_suscriptor'] ) ) {
			$altas .= ', ADD UNIQUE KEY comunicado_revision_suscriptor (comunicado_id,revision,suscriptor_id)';
		}
		$wpdb->query( "ALTER TABLE {$env} {$altas}" );
	}
	return asr_sus_cola_esquema_5_ok();
}

/**
 * ¿Tiene la tabla de correcciones la columna `corte` (esquema 6)? Sin tabla
 * (instalación limpia, aún no creada) devuelve null.
 *
 * @return bool|null
 */
function asr_sus_correcciones_esquema_6_ok(): ?bool {
	global $wpdb;
	$tabla = asr_sus_tabla_correcciones();
	if ( null === asr_sus_indices_tabla( $tabla ) ) {
		return null;
	}
	return 'corte' === $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$tabla} LIKE %s", 'corte' ) );
}

/**
 * Migración al esquema 6 (idempotente): columna `corte` (UTC) en las
 * correcciones. Las ya creadas toman su fecha de creación como corte (no cambia
 * sus destinatarios: el original ya había terminado).
 *
 * @return bool True si queda en esquema 6 (o no hay tabla que migrar).
 */
function asr_sus_migrar_6(): bool {
	global $wpdb;
	$ok = asr_sus_correcciones_esquema_6_ok();
	if ( null === $ok ) {
		return true; // Instalación limpia: dbDelta la creará con `corte`.
	}
	$tabla = asr_sus_tabla_correcciones();
	if ( ! $ok ) {
		$wpdb->query( "ALTER TABLE {$tabla} ADD COLUMN corte datetime DEFAULT NULL AFTER fecha_programada" );
	}
	if ( true !== asr_sus_correcciones_esquema_6_ok() ) {
		return false;
	}
	$wpdb->query( "UPDATE {$tabla} SET corte = fecha_creacion WHERE corte IS NULL" );
	return true;
}

/**
 * Anota el fallo de migración (opción para el aviso del Resumen) y lo registra
 * en `error_log` solo si el mensaje cambia, para no repetirlo en cada carga.
 *
 * @param string $mensaje Mensaje del fallo.
 */
function asr_sus_registrar_fallo_migracion( string $mensaje ): void {
	$huella = md5( $mensaje );
	if ( get_option( 'asr_sus_migracion_error' ) !== $huella ) {
		update_option( 'asr_sus_migracion_error', $huella, false );
		error_log( 'asr-suscripcion: ' . $mensaje ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}

/**
 * ¿Está el esquema al día? Falso mientras la migración al esquema 5 haya
 * fallado o el esquema guardado sea menor. Los envíos y las correcciones que
 * consultan `revision` NO deben tocar nada hasta que se resuelva (si no, un
 * comunicado podría darse por enviado sin enviarse).
 *
 * @return bool
 */
function asr_sus_esquema_ok(): bool {
	return (int) get_option( 'asr_sus_esquema', 0 ) >= ASR_SUS_ESQUEMA && ! get_option( 'asr_sus_migracion_error' );
}

/**
 * Crea o actualiza las tablas si la versión del esquema ha cambiado.
 */
function asr_sus_instalar_esquema(): void {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$cotejamiento = $wpdb->get_charset_collate();
	$sus          = asr_sus_tabla();
	$env          = asr_sus_tabla_envios();
	$sup          = asr_sus_tabla_supresion();
	$cor          = asr_sus_tabla_correcciones();

	// Esquema 5: migrar la cola ANTES de dbDelta. Si falla, el esquema no sube.
	if ( ! asr_sus_migrar_5() ) {
		asr_sus_registrar_fallo_migracion( 'la migración del esquema 5 (asr_sus_envios) ha fallado; el esquema sigue en ' . (int) get_option( 'asr_sus_esquema', 0 ) . '. ' . $wpdb->last_error );
		return;
	}
	// Esquema 6: columna `corte` de las correcciones (si la tabla ya existe).
	if ( ! asr_sus_migrar_6() ) {
		asr_sus_registrar_fallo_migracion( 'la migración del esquema 6 (asr_sus_correcciones.corte) ha fallado; el esquema sigue en ' . (int) get_option( 'asr_sus_esquema', 0 ) . '. ' . $wpdb->last_error );
		return;
	}

	dbDelta(
		"CREATE TABLE {$sus} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			email varchar(190) NOT NULL,
			medio varchar(190) NOT NULL DEFAULT '',
			estado varchar(10) NOT NULL DEFAULT 'pendiente',
			idioma varchar(2) NOT NULL DEFAULT 'es',
			token_hash char(64) DEFAULT NULL,
			token_expira datetime DEFAULT NULL,
			fecha_alta datetime NOT NULL,
			fecha_confirmacion datetime DEFAULT NULL,
			fecha_baja datetime DEFAULT NULL,
			texto_version varchar(20) NOT NULL DEFAULT '',
			origen varchar(40) NOT NULL DEFAULT 'web',
			ultimo_correo datetime DEFAULT NULL,
			consentimiento_ref varchar(190) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY email (email),
			KEY token_hash (token_hash),
			KEY estado_idioma (estado,idioma)
		) {$cotejamiento};"
	);

	dbDelta(
		"CREATE TABLE {$env} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			comunicado_id bigint(20) unsigned NOT NULL,
			suscriptor_id bigint(20) unsigned NOT NULL,
			revision smallint(5) unsigned NOT NULL DEFAULT 0,
			estado varchar(10) NOT NULL DEFAULT 'pendiente',
			intentos smallint(5) unsigned NOT NULL DEFAULT 0,
			fecha_envio datetime DEFAULT NULL,
			proximo_intento datetime DEFAULT NULL,
			ultimo_error varchar(80) NOT NULL DEFAULT '',
			fecha_creacion datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY comunicado_revision_suscriptor (comunicado_id,revision,suscriptor_id),
			KEY estado_intento (estado,proximo_intento),
			KEY fecha_creacion (fecha_creacion),
			KEY fecha_envio (fecha_envio),
			KEY suscriptor_id (suscriptor_id)
		) {$cotejamiento};"
	);

	dbDelta(
		"CREATE TABLE {$sup} (
			email_hash char(64) NOT NULL,
			fecha_baja datetime NOT NULL,
			PRIMARY KEY  (email_hash)
		) {$cotejamiento};"
	);

	dbDelta(
		"CREATE TABLE {$cor} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			comunicado_id bigint(20) unsigned NOT NULL,
			revision smallint(5) unsigned NOT NULL,
			idioma varchar(2) NOT NULL DEFAULT 'es',
			nota text NOT NULL,
			cambios text DEFAULT NULL,
			autor_id bigint(20) unsigned NOT NULL DEFAULT 0,
			estado varchar(10) NOT NULL DEFAULT 'programada',
			destinatarios int(10) unsigned NOT NULL DEFAULT 0,
			fecha_creacion datetime NOT NULL,
			fecha_programada datetime DEFAULT NULL,
			corte datetime DEFAULT NULL,
			fecha_fin datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY comunicado_revision (comunicado_id,revision),
			KEY estado (estado)
		) {$cotejamiento};"
	);

	// Esquema 3: las filas de envío anteriores toman la fecha de envío (o la de hoy) para la purga.
	$wpdb->query( "UPDATE {$env} SET fecha_creacion = COALESCE( fecha_envio, UTC_TIMESTAMP() ) WHERE fecha_creacion IS NULL" );

	// El esquema solo sube si la cola y la tabla de correcciones quedan bien.
	if ( ! asr_sus_cola_esquema_5_ok() || true !== asr_sus_correcciones_esquema_6_ok() ) {
		asr_sus_registrar_fallo_migracion( 'el esquema 6 no ha quedado completo tras dbDelta; no se sube la versión del esquema.' );
		return;
	}
	$wpdb->query( "UPDATE {$cor} SET corte = fecha_creacion WHERE corte IS NULL" );

	delete_option( 'asr_sus_migracion_error' );
	update_option( 'asr_sus_esquema', ASR_SUS_ESQUEMA, false );
}

/**
 * Activación: esquema y reglas de reescritura.
 */
function asr_sus_activar(): void {
	asr_sus_instalar_esquema();
	asr_sus_registrar_reglas();
	flush_rewrite_rules();
}

add_action(
	'plugins_loaded',
	static function (): void {
		if ( (int) get_option( 'asr_sus_esquema', 0 ) < ASR_SUS_ESQUEMA || get_option( 'asr_sus_migracion_error' ) ) {
			asr_sus_instalar_esquema();
		}
	}
);

/**
 * Hash de un token en claro.
 *
 * @param string $token Token.
 * @return string
 */
function asr_sus_hash_token( string $token ): string {
	return hash( 'sha256', $token );
}

/**
 * Suscriptor por email.
 *
 * @param string $email Email.
 * @return object|null
 */
function asr_sus_obtener_por_email( string $email ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . asr_sus_tabla() . ' WHERE email = %s', $email ) );
}

/**
 * Suscriptor por token en claro (compara con el hash).
 *
 * @param string $token Token del enlace.
 * @return object|null
 */
function asr_sus_obtener_por_token( string $token ) {
	global $wpdb;
	if ( ! preg_match( '/^[a-f0-9]{48}$/', $token ) ) {
		return null;
	}
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . asr_sus_tabla() . ' WHERE token_hash = %s', asr_sus_hash_token( $token ) ) );
}

/**
 * Genera un token aleatorio de 48 caracteres hexadecimales.
 *
 * @return string
 */
function asr_sus_nuevo_token(): string {
	return bin2hex( random_bytes( 24 ) );
}

/**
 * Inserta un suscriptor pendiente.
 *
 * @param array<string, mixed> $datos Columnas.
 * @return int ID o 0 si falla (p. ej. carrera por el índice único).
 */
function asr_sus_insertar( array $datos ): int {
	global $wpdb;
	$ok = $wpdb->insert( asr_sus_tabla(), $datos );
	return $ok ? (int) $wpdb->insert_id : 0;
}

/**
 * Actualiza un suscriptor.
 *
 * @param int                  $id    ID.
 * @param array<string, mixed> $datos Columnas.
 */
function asr_sus_actualizar( int $id, array $datos ): void {
	global $wpdb;
	$wpdb->update( asr_sus_tabla(), $datos, array( 'id' => $id ) );
}
