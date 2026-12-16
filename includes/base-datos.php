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

const ASR_SUS_ESQUEMA = 4;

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
 * Crea o actualiza las tablas si la versión del esquema ha cambiado.
 */
function asr_sus_instalar_esquema(): void {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$cotejamiento = $wpdb->get_charset_collate();
	$sus          = asr_sus_tabla();
	$env          = asr_sus_tabla_envios();
	$sup          = asr_sus_tabla_supresion();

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
			estado varchar(10) NOT NULL DEFAULT 'pendiente',
			intentos smallint(5) unsigned NOT NULL DEFAULT 0,
			fecha_envio datetime DEFAULT NULL,
			proximo_intento datetime DEFAULT NULL,
			ultimo_error varchar(80) NOT NULL DEFAULT '',
			fecha_creacion datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY comunicado_suscriptor (comunicado_id,suscriptor_id),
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

	// Esquema 3: las filas de envío anteriores toman la fecha de envío (o la de hoy) para la purga.
	$wpdb->query( "UPDATE {$env} SET fecha_creacion = COALESCE( fecha_envio, UTC_TIMESTAMP() ) WHERE fecha_creacion IS NULL" );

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
		if ( (int) get_option( 'asr_sus_esquema', 0 ) < ASR_SUS_ESQUEMA ) {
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
