<?php
/**
 * Baja, supresión y retención de datos (S4).
 *
 * Al darse de baja solo se conserva el hash del email (HMAC con una sal propia,
 * no la de WordPress) y la fecha, en la tabla de supresión; el email en claro y
 * demás datos se borran en la ventana configurable (por defecto, al instante).
 * Un cron diario caduca los pendientes sin confirmar, anonimiza las bajas que
 * queden y purga los registros de envío antiguos.
 *
 * @package Asr_Suscripcion
 */

// Consultas directas a tablas propias: no hay API del núcleo para ellas.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ASR_SUS_PENDIENTE_DIAS = 7; // Días tras los que se borra un alta sin confirmar.

/**
 * Sal propia de la lista de supresión (aleatoria, se crea una vez). No deriva de
 * las sales de WordPress para que rotarlas no deje la lista inservible. Si se
 * define ASR_SUS_SAL_SUPRESION en wp-config.php se mezcla con ella; cambiar o
 * perder esa constante inutiliza la lista.
 *
 * @return string
 */
function asr_sus_sal_supresion(): string {
	$sal = get_option( 'asr_sus_sal_supresion', '' );
	if ( ! is_string( $sal ) || strlen( $sal ) < 32 ) {
		$sal = bin2hex( random_bytes( 32 ) );
		add_option( 'asr_sus_sal_supresion', $sal, '', false );
		$sal = (string) get_option( 'asr_sus_sal_supresion', $sal );
	}
	// Constante opcional en wp-config.php: se mezcla con la de la BD (así una copia solo de la BD no basta).
	if ( defined( 'ASR_SUS_SAL_SUPRESION' ) && is_string( ASR_SUS_SAL_SUPRESION ) && '' !== ASR_SUS_SAL_SUPRESION ) {
		$sal = hash( 'sha256', ASR_SUS_SAL_SUPRESION . '|' . $sal );
	}
	return $sal;
}

/**
 * Hash (64 hex) de un email normalizado a minúsculas.
 *
 * @param string $email Email.
 * @return string
 */
function asr_sus_hash_email( string $email ): string {
	return hash_hmac( 'sha256', strtolower( trim( $email ) ), asr_sus_sal_supresion() );
}

/**
 * Enmascara un email para registros y listados (`a***@dominio`).
 *
 * @param string $email Email.
 * @return string
 */
function asr_sus_enmascarar( string $email ): string {
	$partes = explode( '@', $email, 2 );
	if ( 2 !== count( $partes ) || '' === $partes[0] ) {
		return '***';
	}
	return mb_substr( $partes[0], 0, 1 ) . '***@' . $partes[1];
}

/**
 * Añade un email a la lista de supresión (idempotente).
 *
 * @param string $email Email.
 */
function asr_sus_suprimir_email( string $email ): void {
	global $wpdb;
	$wpdb->query(
		$wpdb->prepare(
			'INSERT IGNORE INTO ' . asr_sus_tabla_supresion() . ' (email_hash, fecha_baja) VALUES (%s, %s)',
			asr_sus_hash_email( $email ),
			current_time( 'mysql', true )
		)
	);
}

/**
 * Indica si un email está en la lista de supresión.
 *
 * @param string $email Email.
 * @return bool
 */
function asr_sus_esta_suprimido( string $email ): bool {
	global $wpdb;
	return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . asr_sus_tabla_supresion() . ' WHERE email_hash = %s', asr_sus_hash_email( $email ) ) );
}

/**
 * Retira un email de la lista de supresión (se vuelve a suscribir por sí mismo
 * con doble opt-in).
 *
 * @param string $email Email.
 */
function asr_sus_retirar_supresion( string $email ): void {
	global $wpdb;
	$wpdb->delete( asr_sus_tabla_supresion(), array( 'email_hash' => asr_sus_hash_email( $email ) ) );
}

/**
 * Días de espera antes de borrar a quien se da de baja (0 = al instante).
 *
 * @return int
 */
function asr_sus_dias_baja(): int {
	return max( 0, min( 365, (int) asr_sus_ajuste( 'baja_dias' ) ) );
}

/**
 * Borra a un suscriptor ya en baja: lo deja en la lista de supresión, marca como
 * omitidos sus envíos abiertos y elimina la fila (email, medio y demás).
 *
 * @param int    $id    ID.
 * @param string $email Email en claro.
 */
function asr_sus_anonimizar( int $id, string $email ): void {
	global $wpdb;
	asr_sus_suprimir_email( $email );
	$wpdb->query( $wpdb->prepare( 'UPDATE ' . asr_sus_tabla_envios() . " SET estado = 'omitido' WHERE suscriptor_id = %d AND estado IN ('pendiente','enviando')", $id ) );
	$wpdb->delete( asr_sus_tabla(), array( 'id' => $id ) );
}

/**
 * Da de baja a un suscriptor. Idempotente: solo el primer cambio a `baja`
 * devuelve true (el que debe enviar el correo de confirmación).
 *
 * @param object $sus Fila del suscriptor.
 * @return bool True si ha pasado a baja ahora.
 */
function asr_sus_dar_de_baja( object $sus ): bool {
	global $wpdb;
	$ahora = current_time( 'mysql', true );
	$n     = $wpdb->query(
		$wpdb->prepare(
			'UPDATE ' . asr_sus_tabla() . " SET estado = 'baja', fecha_baja = %s, token_hash = NULL, token_expira = NULL WHERE id = %d AND estado <> 'baja'",
			$ahora,
			(int) $sus->id
		)
	);
	if ( ! $n ) {
		return false;
	}
	asr_sus_suprimir_email( (string) $sus->email );
	if ( 0 === asr_sus_dias_baja() ) {
		asr_sus_anonimizar( (int) $sus->id, (string) $sus->email );
	}
	return true;
}

/**
 * Cuenta un intento en un límite por hash de IP y hora.
 *
 * @param string $grupo Nombre del límite.
 * @param int    $max   Intentos por hora.
 * @return bool True si ya se ha superado.
 */
function asr_sus_limite_grupo( string $grupo, int $max ): bool {
	$clave = 'asr_sus_l_' . $grupo . '_' . asr_sus_hash_ip();
	$total = (int) get_transient( $clave );
	if ( $total >= $max ) {
		return true;
	}
	set_transient( $clave, $total + 1, HOUR_IN_SECONDS );
	return false;
}

// Retención: cron diario.
add_action(
	'init',
	static function (): void {
		if ( ! wp_next_scheduled( 'asr_sus_retencion' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'asr_sus_retencion' );
		}
	}
);
add_action( 'asr_sus_retencion', 'asr_sus_ejecutar_retencion' );

/**
 * Borra en lotes de 1000 con tope de iteraciones y de tiempo por ejecución.
 *
 * @param string $consulta DELETE ya preparado, sin LIMIT.
 * @return int Filas borradas.
 */
function asr_sus_borrar_lotes( string $consulta ): int {
	global $wpdb;
	$total  = 0;
	$limite = microtime( true ) + 20;
	$i      = 0;
	while ( $i++ < 50 && microtime( true ) < $limite ) {
		$n      = (int) $wpdb->query( $consulta . ' LIMIT 1000' );
		$total += $n;
		if ( $n < 1000 ) {
			break;
		}
	}
	return $total;
}

/**
 * Tarea diaria: caduca pendientes, anonimiza bajas y purga envíos antiguos.
 *
 * @return array{pendientes:int, bajas:int, envios:int}
 */
function asr_sus_ejecutar_retencion(): array {
	global $wpdb;
	$sus = asr_sus_tabla();
	$env = asr_sus_tabla_envios();

	// 1. Pendientes sin confirmar a 7 días: se borran (no se llegó a suscribir nadie).
	$limite     = gmdate( 'Y-m-d H:i:s', time() - ASR_SUS_PENDIENTE_DIAS * DAY_IN_SECONDS );
	$pendientes = asr_sus_borrar_lotes( $wpdb->prepare( "DELETE FROM {$sus} WHERE estado = 'pendiente' AND fecha_alta < %s", $limite ) );

	// 2. Bajas cuya ventana ha pasado.
	$limite = gmdate( 'Y-m-d H:i:s', time() - asr_sus_dias_baja() * DAY_IN_SECONDS );
	$bajas  = 0;
	$tope   = microtime( true ) + 20;
	$i      = 0;
	while ( $i++ < 50 && microtime( true ) < $tope ) {
		$filas = $wpdb->get_results( $wpdb->prepare( "SELECT id, email FROM {$sus} WHERE estado = 'baja' AND ( fecha_baja IS NULL OR fecha_baja <= %s ) LIMIT 500", $limite ) );
		if ( ! is_array( $filas ) || ! $filas ) {
			break;
		}
		foreach ( $filas as $fila ) {
			asr_sus_anonimizar( (int) $fila->id, (string) $fila->email );
			++$bajas;
		}
	}
	// Envíos abiertos de suscriptores que ya no existen: se cierran (la cola no los vería).
	$wpdb->query( "UPDATE {$env} e LEFT JOIN {$sus} s ON s.id = e.suscriptor_id SET e.estado = 'omitido' WHERE e.estado IN ('pendiente','enviando') AND s.id IS NULL" );

	// 3. Registros de envío terminados con más de N meses.
	$meses  = max( 1, (int) asr_sus_ajuste( 'retencion_envios' ) );
	$limite = gmdate( 'Y-m-d H:i:s', strtotime( '-' . $meses . ' months' ) );
	$envios = asr_sus_borrar_lotes( $wpdb->prepare( "DELETE FROM {$env} WHERE estado IN ('enviado','error','omitido') AND COALESCE( fecha_envio, fecha_creacion ) < %s", $limite ) );

	return array(
		'pendientes' => $pendientes,
		'bajas'      => $bajas,
		'envios'     => $envios,
	);
}

// Herramientas de privacidad de WordPress (exportar y borrar datos personales).
add_filter(
	'wp_privacy_personal_data_exporters',
	static function ( array $exportadores ): array {
		$exportadores['asr-suscripcion'] = array(
			'exporter_friendly_name' => __( 'Suscripción a comunicados', 'asr-suscripcion' ),
			'callback'               => 'asr_sus_exportar_datos',
		);
		return $exportadores;
	}
);
add_filter(
	'wp_privacy_personal_data_erasers',
	static function ( array $borradores ): array {
		$borradores['asr-suscripcion'] = array(
			'eraser_friendly_name' => __( 'Suscripción a comunicados', 'asr-suscripcion' ),
			'callback'             => 'asr_sus_borrar_datos',
		);
		return $borradores;
	}
);

/**
 * Exportador de datos personales por email.
 *
 * @param string $email Email solicitado.
 * @return array{data: array<int, array<string, mixed>>, done: bool}
 */
function asr_sus_exportar_datos( string $email ): array {
	global $wpdb;
	$email = sanitize_email( $email );
	$datos = array();
	$sus   = is_email( $email ) ? asr_sus_obtener_por_email( strtolower( $email ) ) : null;

	if ( $sus ) {
		$campos = array(
			__( 'Correo electrónico', 'asr-suscripcion' ) => (string) $sus->email,
			__( 'Medio', 'asr-suscripcion' )              => (string) $sus->medio,
			__( 'Estado', 'asr-suscripcion' )             => (string) $sus->estado,
			__( 'Idioma', 'asr-suscripcion' )             => (string) $sus->idioma,
			__( 'Fecha de alta', 'asr-suscripcion' )      => (string) $sus->fecha_alta,
			__( 'Fecha de confirmación', 'asr-suscripcion' ) => (string) $sus->fecha_confirmacion,
			__( 'Fecha de baja', 'asr-suscripcion' )      => (string) $sus->fecha_baja,
			__( 'Versión del texto aceptado', 'asr-suscripcion' ) => (string) $sus->texto_version,
			__( 'Origen del alta', 'asr-suscripcion' )    => (string) $sus->origen,
			__( 'Referencia del consentimiento', 'asr-suscripcion' ) => (string) $sus->consentimiento_ref,
		);
		$total  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . asr_sus_tabla_envios() . " WHERE suscriptor_id = %d AND revision = 0 AND estado = 'enviado'", (int) $sus->id ) );
		$campos[ __( 'Comunicados recibidos (registro de envíos)', 'asr-suscripcion' ) ] = (string) $total;

		$items = array();
		foreach ( $campos as $nombre => $valor ) {
			if ( '' !== $valor ) {
				$items[] = array(
					'name'  => $nombre,
					'value' => $valor,
				);
			}
		}

		// Correcciones recibidas: solo el número de comunicado, la revisión y la fecha (sin texto de la nota).
		$correcciones = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT comunicado_id, revision, fecha_envio FROM ' . asr_sus_tabla_envios() . " WHERE suscriptor_id = %d AND revision > 0 AND estado = 'enviado' ORDER BY comunicado_id, revision", (int) $sus->id ) );
		foreach ( $correcciones as $correccion ) {
			$items[] = array(
				'name'  => __( 'Corrección recibida', 'asr-suscripcion' ),
				'value' => sprintf(
					/* translators: 1: número de comunicado, 2: número de revisión, 3: fecha de envío (UTC). */
					__( 'Comunicado %1$d, revisión %2$d, enviada el %3$s (UTC)', 'asr-suscripcion' ),
					(int) $correccion->comunicado_id,
					(int) $correccion->revision,
					(string) $correccion->fecha_envio
				),
			);
		}
		$datos[] = array(
			'group_id'          => 'asr-suscripcion',
			'group_label'       => __( 'Suscripción a comunicados', 'asr-suscripcion' ),
			'group_description' => __( 'Datos de la suscripción por correo a los comunicados de prensa.', 'asr-suscripcion' ),
			'item_id'           => 'asr-suscripcion-' . (int) $sus->id,
			'data'              => $items,
		);
	} elseif ( is_email( $email ) && asr_sus_esta_suprimido( $email ) ) {
		$datos[] = array(
			'group_id'    => 'asr-suscripcion',
			'group_label' => __( 'Suscripción a comunicados', 'asr-suscripcion' ),
			'item_id'     => 'asr-suscripcion-supresion',
			'data'        => array(
				array(
					'name'  => __( 'Lista de supresión', 'asr-suscripcion' ),
					'value' => __( 'Solo se conserva una huella cifrada de la dirección, para no volver a escribirle tras la baja.', 'asr-suscripcion' ),
				),
			),
		);
	}
	return array(
		'data' => $datos,
		'done' => true,
	);
}

/**
 * Borrador de datos personales por email. Deja la huella cifrada en la
 * lista de supresión para que no se le pueda volver a cargar por importación.
 *
 * @param string $email Email solicitado.
 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
 */
function asr_sus_borrar_datos( string $email ): array {
	global $wpdb;
	$email    = sanitize_email( $email );
	$borrado  = false;
	$retenido = false;
	$mensajes = array();
	if ( is_email( $email ) ) {
		$sus = asr_sus_obtener_por_email( strtolower( $email ) );
		if ( $sus ) {
			asr_sus_suprimir_email( (string) $sus->email );
			$wpdb->delete( asr_sus_tabla_envios(), array( 'suscriptor_id' => (int) $sus->id ) );
			$wpdb->delete( asr_sus_tabla(), array( 'id' => (int) $sus->id ) );
			$borrado = true;
		}
		if ( asr_sus_esta_suprimido( $email ) ) {
			$retenido   = true;
			$mensajes[] = __( 'Se conserva solo una huella cifrada de la dirección (hash con sal propia) y la fecha, para no volver a escribirle.', 'asr-suscripcion' );
		}
	}
	return array(
		'items_removed'  => $borrado,
		'items_retained' => $retenido,
		'messages'       => $mensajes,
		'done'           => true,
	);
}
