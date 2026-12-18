<?php
/**
 * Panel de administración (S5): menú «Suscripción» con pestañas Resumen,
 * Suscriptores, Envíos y Ajustes. Todo exige `manage_options`; nada va por REST.
 *
 * @package Asr_Suscripcion
 */

// Consultas directas a tablas propias: no hay API del núcleo para ellas.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pestañas del panel (clave => título).
 *
 * @return array<string, string>
 */
function asr_sus_pestanas(): array {
	return array(
		'resumen'      => __( 'Resumen', 'asr-suscripcion' ),
		'suscriptores' => __( 'Suscriptores', 'asr-suscripcion' ),
		'envios'       => __( 'Envíos', 'asr-suscripcion' ),
		'ajustes'      => __( 'Ajustes', 'asr-suscripcion' ),
	);
}

/**
 * URL de una pestaña del panel.
 *
 * @param string               $tab  Pestaña.
 * @param array<string, mixed> $args Parámetros extra.
 * @return string
 */
function asr_sus_url_panel( string $tab = 'resumen', array $args = array() ): string {
	$base = array(
		'page' => 'asr-suscripcion',
		'tab'  => $tab,
	);
	return add_query_arg( array_merge( $base, $args ), admin_url( 'admin.php' ) );
}

/**
 * Corta la petición con 403 si no hay permiso (acciones de admin-post).
 */
function asr_sus_exigir_permiso(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'No tienes permiso para hacer esto.', 'asr-suscripcion' ), '', array( 'response' => 403 ) );
	}
}

/**
 * Vuelve al panel con un aviso (código de la lista blanca y un número).
 *
 * @param string               $tab    Pestaña.
 * @param string               $aviso  Código del aviso.
 * @param int                  $n      Número asociado.
 * @param array<string, mixed> $extra  Parámetros extra.
 */
function asr_sus_volver( string $tab, string $aviso, int $n = 0, array $extra = array() ): void {
	$aviso_args = array(
		'asr_aviso' => $aviso,
		'asr_n'     => $n,
	);
	wp_safe_redirect( asr_sus_url_panel( $tab, array_merge( $extra, $aviso_args ) ) );
	exit;
}

add_action(
	'admin_menu',
	static function (): void {
		add_menu_page(
			__( 'Suscripción a comunicados', 'asr-suscripcion' ),
			__( 'Suscripción', 'asr-suscripcion' ),
			'manage_options',
			'asr-suscripcion',
			'asr_sus_pagina_admin',
			'dashicons-email-alt',
			58
		);
	}
);

add_action(
	'admin_enqueue_scripts',
	static function ( string $hook ): void {
		if ( 'toplevel_page_asr-suscripcion' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'asr-sus-admin', ASR_SUS_PLUGIN_URL . 'assets/css/admin.css', array(), ASR_SUS_VERSION );
	}
);

/**
 * Textos de los avisos (lista blanca). `%d` recibe el número.
 *
 * @return array<string, array{tipo:string, texto:string}>
 */
function asr_sus_avisos(): array {
	return array(
		'baja'           => array(
			'tipo'  => 'success',
			/* translators: %d: número de suscriptores. */
			'texto' => __( 'Suscriptores dados de baja: %d.', 'asr-suscripcion' ),
		),
		'borrado'        => array(
			'tipo'  => 'success',
			/* translators: %d: número de suscriptores. */
			'texto' => __( 'Suscriptores borrados: %d.', 'asr-suscripcion' ),
		),
		'reenviado'      => array(
			'tipo'  => 'success',
			/* translators: %d: número de correos. */
			'texto' => __( 'Confirmaciones reenviadas: %d.', 'asr-suscripcion' ),
		),
		'reenvio_pausa'  => array(
			'tipo'  => 'warning',
			/* translators: %d: número de suscriptores. */
			'texto' => __( 'No reenviadas por espaciado, error o tope de 20 por vez: %d. Prueba más tarde.', 'asr-suscripcion' ),
		),
		'alta_ok'        => array(
			'tipo'  => 'success',
			'texto' => __( 'Suscriptor añadido como activo.', 'asr-suscripcion' ),
		),
		'alta_dato'      => array(
			'tipo'  => 'error',
			'texto' => __( 'Indica un correo válido y la referencia del consentimiento, y marca «consentimiento verificado».', 'asr-suscripcion' ),
		),
		'alta_suprimido' => array(
			'tipo'  => 'error',
			'texto' => __( 'Ese correo está en la lista de supresión (se dio de baja): no se puede añadir a mano. Tiene que volver a suscribirse él mismo.', 'asr-suscripcion' ),
		),
		'alta_existe'    => array(
			'tipo'  => 'error',
			'texto' => __( 'Ese correo ya está en la lista.', 'asr-suscripcion' ),
		),
		'cola_reintento' => array(
			'tipo'  => 'success',
			/* translators: %d: número de filas. */
			'texto' => __( 'Filas en error devueltas a la cola: %d.', 'asr-suscripcion' ),
		),
		'cola_reanudada' => array(
			'tipo'  => 'success',
			/* translators: %d: número de filas. */
			'texto' => __( 'Cola reanudada. Filas devueltas a pendiente: %d.', 'asr-suscripcion' ),
		),
		'cola_cancelada' => array(
			'tipo'  => 'success',
			/* translators: %d: número de filas. */
			'texto' => __( 'Envío cancelado. Filas pendientes omitidas: %d.', 'asr-suscripcion' ),
		),
		'corr_cancelada' => array(
			'tipo'  => 'success',
			'texto' => __( 'Corrección cancelada.', 'asr-suscripcion' ),
		),
		'corr_reintento' => array(
			'tipo'  => 'success',
			/* translators: %d: número de filas. */
			'texto' => __( 'Filas en error de la corrección devueltas a la cola: %d.', 'asr-suscripcion' ),
		),
		'cola_nada'      => array(
			'tipo'  => 'warning',
			'texto' => __( 'Esa acción no se puede aplicar a este comunicado en su estado actual.', 'asr-suscripcion' ),
		),
		'nada'           => array(
			'tipo'  => 'warning',
			'texto' => __( 'No se ha seleccionado ningún suscriptor.', 'asr-suscripcion' ),
		),
	);
}

/**
 * Pinta el aviso de la URL (si lo hay) con `aria-live`.
 */
function asr_sus_pintar_aviso(): void {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- solo muestra un texto de una lista blanca.
	$codigo = isset( $_GET['asr_aviso'] ) ? sanitize_key( wp_unslash( $_GET['asr_aviso'] ) ) : '';
	$n      = isset( $_GET['asr_n'] ) ? absint( $_GET['asr_n'] ) : 0;
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	$avisos = asr_sus_avisos();
	echo '<div aria-live="polite" role="status">';
	if ( isset( $avisos[ $codigo ] ) ) {
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $avisos[ $codigo ]['tipo'] ),
			esc_html( sprintf( $avisos[ $codigo ]['texto'], $n ) )
		);
	}
	echo '</div>';
}

/**
 * Página del panel: cabecera con pestañas y el contenido de la activa.
 */
function asr_sus_pagina_admin(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'No tienes permiso para ver esta página.', 'asr-suscripcion' ), '', array( 'response' => 403 ) );
	}
	$pestanas = asr_sus_pestanas();
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- lectura de la pestaña (lista blanca).
	$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'resumen';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	$tab = isset( $pestanas[ $tab ] ) ? $tab : 'resumen';
	?>
	<div class="wrap asr-sus-admin">
		<h1><?php esc_html_e( 'Suscripción a comunicados', 'asr-suscripcion' ); ?></h1>
		<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Secciones de Suscripción', 'asr-suscripcion' ); ?>">
			<?php foreach ( $pestanas as $clave => $titulo ) : ?>
				<a class="nav-tab<?php echo $clave === $tab ? ' nav-tab-active' : ''; ?>" href="<?php echo esc_url( asr_sus_url_panel( $clave ) ); ?>"<?php echo $clave === $tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $titulo ); ?></a>
			<?php endforeach; ?>
		</nav>
		<?php
		asr_sus_pintar_aviso();
		if ( 'ajustes' === $tab ) {
			settings_errors();
			asr_sus_pintar_ajustes();
		} elseif ( 'suscriptores' === $tab ) {
			asr_sus_pintar_suscriptores();
		} elseif ( 'envios' === $tab ) {
			asr_sus_pintar_envios();
		} else {
			asr_sus_pintar_resumen();
		}
		?>
	</div>
	<?php
}

/**
 * Recuentos de suscriptores por estado e idioma.
 *
 * @return array<string, array<string, int>> estado => idioma => n.
 */
function asr_sus_recuentos(): array {
	global $wpdb;
	$r = array();
	foreach ( (array) $wpdb->get_results( 'SELECT estado, idioma, COUNT(*) AS n FROM ' . asr_sus_tabla() . ' GROUP BY estado, idioma' ) as $fila ) {
		$r[ $fila->estado ][ $fila->idioma ] = (int) $fila->n;
	}
	return $r;
}

/**
 * Avisos del estado del cron y de la cola (cada uno ya traducido).
 *
 * @return string[]
 */
function asr_sus_avisos_cron(): array {
	$av    = array();
	$ahora = time();

	if ( get_option( 'asr_sus_migracion_error' ) ) {
		$av[] = __( 'La actualización de la base de datos ha fallado y no se ha aplicado. LOS ENVÍOS ESTÁN DETENIDOS hasta resolverlo (los comunicados programados se retomarán solos al arreglarse); revisa error_log y avisa al desarrollador.', 'asr-suscripcion' );
	}

	$proxima = wp_next_scheduled( 'asr_sus_procesar_cola' );
	if ( asr_sus_hay_trabajo() ) {
		if ( ! $proxima ) {
			$av[] = __( 'Hay envíos abiertos pero no hay ningún lote programado. El latido (cada 15 min) debería reactivarlo; si no, comprueba que WP-Cron se ejecuta.', 'asr-suscripcion' );
		} elseif ( $proxima < $ahora - 10 * MINUTE_IN_SECONDS ) {
			$av[] = __( 'El siguiente lote de envío está atrasado más de 10 minutos: WP-Cron no se está ejecutando (¿sin visitas o desactivado?).', 'asr-suscripcion' );
		}
		$latido = wp_next_scheduled( 'asr_sus_latido' );
		if ( $latido && $latido < $ahora - 20 * MINUTE_IN_SECONDS ) {
			$av[] = __( 'El latido de la cola está atrasado más de 20 minutos: WP-Cron no se está ejecutando.', 'asr-suscripcion' );
		}
	}
	foreach ( asr_sus_comunicados_con_estado( 'programado' ) as $id ) {
		$ts = (int) get_post_meta( $id, 'asr_sus_envio_ts', true );
		if ( $ts && $ts < $ahora - 10 * MINUTE_IN_SECONDS ) {
			$av[] = __( 'Hay un comunicado programado cuya hora ya pasó hace más de 10 minutos y no ha empezado: WP-Cron no se está ejecutando.', 'asr-suscripcion' );
			break;
		}
	}
	return array_values( array_unique( $av ) );
}

/**
 * IDs de comunicados con un estado de envío.
 *
 * @param string $estado Estado.
 * @return int[]
 */
function asr_sus_comunicados_con_estado( string $estado ): array {
	return array_map(
		'intval',
		get_posts(
			array(
				'post_type'        => 'post',
				'post_status'      => 'any',
				'meta_key'         => 'asr_sus_estado_envio', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => $estado, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'fields'           => 'ids',
				'posts_per_page'   => 50,
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		)
	);
}

/**
 * Ajustes críticos que faltan (etiquetas).
 *
 * @return string[]
 */
function asr_sus_ajustes_faltantes(): array {
	$campos = asr_sus_campos_ajustes();
	$f      = array();
	foreach ( array( 'responsable', 'responsable_nif', 'responsable_direccion', 'remitente_nombre', 'remitente_email', 'proxies_confianza' ) as $clave ) {
		if ( '' === trim( asr_sus_ajuste( $clave ) ) ) {
			$f[] = $campos[ $clave ]['etiqueta'];
		}
	}
	return $f;
}

/**
 * Pestaña Resumen.
 */
function asr_sus_pintar_resumen(): void {
	global $wpdb;
	$rec     = asr_sus_recuentos();
	$idiomas = array_keys( asr_sus_idiomas() );
	$estados = array(
		'activo'    => __( 'Activos', 'asr-suscripcion' ),
		'pendiente' => __( 'Pendientes', 'asr-suscripcion' ),
		'baja'      => __( 'En baja (pendientes de borrar)', 'asr-suscripcion' ),
	);
	$bajas   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . asr_sus_tabla_supresion() . ' WHERE fecha_baja >= %s', gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
	$cola    = array();
	foreach ( (array) $wpdb->get_results( 'SELECT estado, COUNT(*) AS n FROM ' . asr_sus_tabla_envios() . ' GROUP BY estado' ) as $fila ) {
		$cola[ $fila->estado ] = (int) $fila->n;
	}
	$proximos = array();
	foreach ( asr_sus_comunicados_con_estado( 'programado' ) as $id ) {
		$proximos[ $id ] = (int) get_post_meta( $id, 'asr_sus_envio_ts', true );
	}
	asort( $proximos );
	$avisos   = asr_sus_avisos_cron();
	$faltan   = asr_sus_ajustes_faltantes();
	$cron_off = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
	?>
	<div role="region" aria-live="polite" aria-label="<?php esc_attr_e( 'Avisos', 'asr-suscripcion' ); ?>">
		<?php foreach ( $avisos as $texto ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $texto ); ?></p></div>
		<?php endforeach; ?>
		<?php if ( $faltan ) : ?>
			<div class="notice notice-warning inline"><p>
				<?php
				printf(
					/* translators: 1: lista de ajustes, 2: enlace a Ajustes. */
					esc_html__( 'Faltan ajustes críticos: %1$s. %2$s', 'asr-suscripcion' ),
					esc_html( implode( ', ', $faltan ) ),
					'<a href="' . esc_url( asr_sus_url_panel( 'ajustes' ) ) . '">' . esc_html__( 'Ir a Ajustes', 'asr-suscripcion' ) . '</a>'
				);
				?>
			</p></div>
		<?php endif; ?>
		<div class="notice notice-info inline"><p>
			<?php
			echo $cron_off
				? esc_html__( 'WP-Cron está desactivado (DISABLE_WP_CRON): comprueba que la tarea del servidor llama a wp-cron.php cada 5 minutos, o los envíos no saldrán.', 'asr-suscripcion' )
				: esc_html__( 'Recomendado: desactivar WP-Cron (DISABLE_WP_CRON) y crear una tarea real del servidor cada 5 minutos, para que los envíos no dependan de las visitas.', 'asr-suscripcion' );
			?>
		</p></div>
	</div>

	<h2><?php esc_html_e( 'Suscriptores', 'asr-suscripcion' ); ?></h2>
	<table class="widefat striped asr-sus-tabla-corta">
		<caption class="screen-reader-text"><?php esc_html_e( 'Suscriptores por estado e idioma', 'asr-suscripcion' ); ?></caption>
		<thead><tr>
			<th scope="col"><?php esc_html_e( 'Estado', 'asr-suscripcion' ); ?></th>
			<?php foreach ( $idiomas as $i ) : ?>
				<th scope="col"><?php echo esc_html( strtoupper( $i ) ); ?></th>
			<?php endforeach; ?>
		</tr></thead>
		<tbody>
			<?php foreach ( $estados as $clave => $titulo ) : ?>
				<tr>
					<th scope="row"><?php echo esc_html( $titulo ); ?></th>
					<?php foreach ( $idiomas as $i ) : ?>
						<td><?php echo esc_html( (string) ( $rec[ $clave ][ $i ] ?? 0 ) ); ?></td>
					<?php endforeach; ?>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<p><?php echo esc_html( sprintf( /* translators: %d: número de bajas. */ __( 'Bajas en los últimos 30 días: %d.', 'asr-suscripcion' ), $bajas ) ); ?></p>

	<h2><?php esc_html_e( 'Cola de envío (incluidas correcciones)', 'asr-suscripcion' ); ?></h2>
	<p>
		<?php
		echo esc_html(
			sprintf(
				/* translators: 1: pendientes, 2: enviando, 3: enviados, 4: errores, 5: omitidos. */
				__( 'Filas: %1$d pendientes, %2$d en curso, %3$d enviadas, %4$d con error, %5$d omitidas.', 'asr-suscripcion' ),
				$cola['pendiente'] ?? 0,
				$cola['enviando'] ?? 0,
				$cola['enviado'] ?? 0,
				$cola['error'] ?? 0,
				$cola['omitido'] ?? 0
			)
		);
		$proxima = wp_next_scheduled( 'asr_sus_procesar_cola' );
		echo ' ';
		echo $proxima
			? esc_html( sprintf( /* translators: %s: fecha y hora. */ __( 'Próximo lote: %s.', 'asr-suscripcion' ), wp_date( 'd/m/Y H:i', $proxima ) ) )
			: esc_html__( 'No hay lote programado.', 'asr-suscripcion' );
		?>
	</p>

	<h2><?php esc_html_e( 'Próximos envíos programados', 'asr-suscripcion' ); ?></h2>
	<?php if ( ! $proximos ) : ?>
		<p><?php esc_html_e( 'No hay comunicados programados.', 'asr-suscripcion' ); ?></p>
	<?php else : ?>
		<ul>
			<?php foreach ( $proximos as $id => $ts ) : ?>
				<li>
					<?php
					$url = get_edit_post_link( $id );
					printf(
						'<a href="%1$s">%2$s</a> (%3$s) — %4$s',
						esc_url( (string) $url ),
						esc_html( get_the_title( $id ) ),
						esc_html( strtoupper( asr_sus_idioma_de_entrada( $id ) ) ),
						esc_html( $ts ? wp_date( 'd/m/Y H:i', $ts ) : '—' )
					);
					?>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
	<?php
}

/**
 * Pestaña Ajustes (el formulario de siempre, ahora dentro del panel).
 */
function asr_sus_pintar_ajustes(): void {
	?>
	<form method="post" action="options.php">
		<?php settings_fields( 'asr_sus' ); ?>
		<table class="form-table" role="presentation">
			<?php foreach ( asr_sus_campos_ajustes() as $clave => $campo ) : ?>
				<tr>
					<th scope="row"><label for="asr_sus_<?php echo esc_attr( $clave ); ?>"><?php echo esc_html( $campo['etiqueta'] ); ?></label></th>
					<td>
						<input class="regular-text" type="<?php echo esc_attr( $campo['tipo'] ); ?>" id="asr_sus_<?php echo esc_attr( $clave ); ?>" name="asr_sus_<?php echo esc_attr( $clave ); ?>" value="<?php echo esc_attr( asr_sus_ajuste( $clave ) ); ?>"<?php echo '' !== $campo['ayuda'] ? ' aria-describedby="asr_sus_' . esc_attr( $clave ) . '_ayuda"' : ''; ?>>
						<?php if ( '' !== $campo['ayuda'] ) : ?>
							<p class="description" id="asr_sus_<?php echo esc_attr( $clave ); ?>_ayuda"><?php echo esc_html( $campo['ayuda'] ); ?></p>
						<?php endif; ?>
						<?php
						$asr_sus_dominios = 'remitente_email' === $clave ? asr_sus_dominios_remitente_distintos() : null;
						if ( null !== $asr_sus_dominios ) :
							?>
							<p class="description"><strong><?php echo esc_html( asr_sus_texto_aviso_remitente( $asr_sus_dominios ) ); ?></strong></p>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Al desinstalar', 'asr-suscripcion' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="asr_sus_borrar_al_desinstalar" value="1" <?php checked( (bool) get_option( 'asr_sus_borrar_al_desinstalar', 0 ) ); ?>>
						<?php esc_html_e( 'Borrar también las tablas de suscriptores y envíos (la lista de supresión y su sal se conservan siempre)', 'asr-suscripcion' ); ?>
					</label>
				</td>
			</tr>
		</table>
		<?php submit_button(); ?>
	</form>
	<?php
}
