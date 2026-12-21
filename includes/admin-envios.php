<?php
/**
 * Pestaña Envíos (S5): estado de envío por comunicado, recuentos de la cola y
 * acciones (reintentar errores, reanudar, cancelar) con las funciones de S3.
 * Nunca se reenvía a quien ya recibió el comunicado.
 *
 * @package Asr_Suscripcion
 */

// Consultas directas a tablas propias: no hay API del núcleo para ellas.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ASR_SUS_COMUNICADOS_POR_PAGINA = 20;

/**
 * Textos de los estados de envío de un comunicado.
 *
 * @return array<string, string>
 */
function asr_sus_estados_envio_texto(): array {
	return array(
		'programado' => __( 'Programado', 'asr-suscripcion' ),
		'enviando'   => __( 'Enviando', 'asr-suscripcion' ),
		'enviado'    => __( 'Enviado', 'asr-suscripcion' ),
		'cancelado'  => __( 'Cancelado', 'asr-suscripcion' ),
		'error'      => __( 'Con errores', 'asr-suscripcion' ),
	);
}

/**
 * Recuentos de filas del envío original (revisión 0) por comunicado y estado, de golpe.
 *
 * @param int[] $ids IDs de comunicados.
 * @return array<int, array<string, int>>
 */
function asr_sus_recuentos_cola( array $ids ): array {
	global $wpdb;
	if ( ! $ids || ! asr_sus_esquema_ok() ) {
		return array();
	}
	$marca = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
	// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- lista de %d generada arriba.
	$filas = $wpdb->get_results( $wpdb->prepare( 'SELECT comunicado_id, estado, COUNT(*) AS n FROM ' . asr_sus_tabla_envios() . " WHERE revision = 0 AND comunicado_id IN ({$marca}) GROUP BY comunicado_id, estado", ...$ids ) );
	$r     = array();
	foreach ( (array) $filas as $fila ) {
		$r[ (int) $fila->comunicado_id ][ $fila->estado ] = (int) $fila->n;
	}
	return $r;
}

/**
 * Filas omitidas por una cancelación (marcadas para poder reanudar).
 *
 * @param int $post_id Comunicado.
 * @return int
 */
function asr_sus_contar_canceladas( int $post_id ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . asr_sus_tabla_envios() . " WHERE comunicado_id = %d AND revision = 0 AND estado = 'omitido' AND ultimo_error = 'cancelado'", $post_id ) );
}

/**
 * Acciones disponibles para un comunicado.
 *
 * @param int                $post_id ID.
 * @param string             $estado  Estado de envío.
 * @param array<string, int> $cola    Recuento de filas.
 * @return string[] Subconjunto de reintentar, reanudar, cancelar.
 */
function asr_sus_acciones_cola( int $post_id, string $estado, array $cola ): array {
	$a = array();
	if ( ! asr_sus_esquema_ok() ) {
		return $a; // Envíos detenidos: ninguna acción de la cola hasta resolver la migración.
	}
	if ( ! empty( $cola['error'] ) && in_array( $estado, array( 'enviando', 'enviado' ), true ) ) {
		$a[] = 'reintentar';
	}
	if ( 'cancelado' === $estado && asr_sus_contar_canceladas( $post_id ) > 0 ) {
		$a[] = 'reanudar';
	}
	if ( 'enviando' === $estado && ! wp_next_scheduled( 'asr_sus_procesar_cola' ) && ( ! empty( $cola['pendiente'] ) || ! empty( $cola['enviando'] ) ) ) {
		$a[] = 'reanudar';
	}
	if ( in_array( $estado, array( 'programado', 'enviando' ), true ) ) {
		$a[] = 'cancelar';
	}
	return $a;
}

add_action( 'admin_post_asr_sus_cola', 'asr_sus_admin_cola' );

/**
 * Reintentar errores, reanudar o cancelar la cola de un comunicado.
 */
function asr_sus_admin_cola(): void {
	global $wpdb;
	asr_sus_exigir_permiso();
	check_admin_referer( 'asr_sus_cola', 'asr_sus_nonce' );
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- comprobado arriba con check_admin_referer.
	$post_id = isset( $_POST['comunicado'] ) ? absint( $_POST['comunicado'] ) : 0;
	$accion  = isset( $_POST['accion'] ) ? sanitize_key( wp_unslash( $_POST['accion'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	$estado = (string) get_post_meta( $post_id, 'asr_sus_estado_envio', true );
	$cola   = asr_sus_recuento_cola( $post_id );
	if ( ! $post_id || ! in_array( $accion, asr_sus_acciones_cola( $post_id, $estado, $cola ), true ) ) {
		asr_sus_volver( 'envios', 'cola_nada' );
	}
	$tabla = asr_sus_tabla_envios();
	$n     = 0;

	if ( 'reintentar' === $accion ) {
		// Solo las filas en error: las enviadas no se tocan, así nadie recibe dos veces.
		$n = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$tabla} SET estado = 'pendiente', intentos = 0, proximo_intento = NULL, ultimo_error = '' WHERE comunicado_id = %d AND revision = 0 AND estado = 'error'", $post_id ) );
		update_post_meta( $post_id, 'asr_sus_estado_envio', 'enviando' );
		delete_post_meta( $post_id, 'asr_sus_envio_fin' );
		asr_sus_programar_lote( time() );
		asr_sus_asegurar_latido();
		asr_sus_volver( 'envios', 'cola_reintento', $n );
	}

	if ( 'reanudar' === $accion ) {
		if ( 'cancelado' === $estado ) {
			$n = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$tabla} SET estado = 'pendiente', ultimo_error = '' WHERE comunicado_id = %d AND revision = 0 AND estado = 'omitido' AND ultimo_error = 'cancelado'", $post_id ) );
			update_post_meta( $post_id, 'asr_sus_estado_envio', 'enviando' );
			delete_post_meta( $post_id, 'asr_sus_envio_fin' );
		}
		asr_sus_programar_lote( time() );
		asr_sus_asegurar_latido();
		asr_sus_volver( 'envios', 'cola_reanudada', $n );
	}

	// Cancelar: una cancelación antes de empezar equivale a «No enviar» del editor.
	wp_clear_scheduled_hook( 'asr_sus_iniciar_envio', array( $post_id ) );
	update_post_meta( $post_id, 'asr_sus_envio_modo', 'no' );
	$n = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$tabla} SET estado = 'omitido', ultimo_error = 'cancelado' WHERE comunicado_id = %d AND revision = 0 AND estado = 'pendiente'", $post_id ) );
	update_post_meta( $post_id, 'asr_sus_estado_envio', 'cancelado' );
	asr_sus_volver( 'envios', 'cola_cancelada', $n );
}

/**
 * Botón de acción de cola (formulario propio con nonce).
 *
 * @param int    $post_id ID.
 * @param string $accion  Acción.
 * @param string $texto   Texto del botón.
 */
function asr_sus_boton_cola( int $post_id, string $accion, string $texto ): void {
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="asr-sus-form-linea">
		<input type="hidden" name="action" value="asr_sus_cola">
		<input type="hidden" name="comunicado" value="<?php echo esc_attr( (string) $post_id ); ?>">
		<input type="hidden" name="accion" value="<?php echo esc_attr( $accion ); ?>">
		<?php wp_nonce_field( 'asr_sus_cola', 'asr_sus_nonce' ); ?>
		<button type="submit" class="button button-small<?php echo 'cancelar' === $accion ? ' button-link-delete' : ''; ?>"><?php echo esc_html( $texto ); ?></button>
	</form>
	<?php
}

/**
 * Pestaña Envíos.
 */
function asr_sus_pintar_envios(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lectura de la página.
	$detalle = isset( $_GET['comunicado'] ) ? absint( $_GET['comunicado'] ) : 0;
	if ( $detalle > 0 ) {
		asr_sus_pintar_detalle_envio( $detalle );
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lectura de la página.
	$pagina  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
	$q       = new WP_Query(
		array(
			'post_type'        => 'post',
			'post_status'      => 'any',
			'meta_key'         => 'asr_sus_estado_envio', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_compare'     => 'EXISTS',
			'orderby'          => 'date',
			'order'            => 'DESC',
			'posts_per_page'   => ASR_SUS_COMUNICADOS_POR_PAGINA,
			'paged'            => $pagina,
			'fields'           => 'ids',
			'suppress_filters' => true,
		)
	);
	$ids     = array_map( 'intval', $q->posts );
	$cola    = asr_sus_recuentos_cola( $ids );
	$ncorr   = asr_sus_contar_correcciones( $ids );
	$textos  = asr_sus_estados_envio_texto();
	$botones = array(
		'reintentar' => __( 'Reintentar errores', 'asr-suscripcion' ),
		'reanudar'   => __( 'Reanudar', 'asr-suscripcion' ),
		'cancelar'   => __( 'Cancelar envío', 'asr-suscripcion' ),
	);
	?>
	<h2><?php esc_html_e( 'Envíos por comunicado', 'asr-suscripcion' ); ?></h2>
	<p class="description"><?php esc_html_e( 'Cada comunicado se envía solo a los suscriptores activos de su idioma. Reintentar y reanudar nunca vuelven a escribir a quien ya lo recibió.', 'asr-suscripcion' ); ?></p>
	<table class="widefat striped">
		<caption class="screen-reader-text"><?php esc_html_e( 'Estado de envío de cada comunicado', 'asr-suscripcion' ); ?></caption>
		<thead><tr>
			<th scope="col"><?php esc_html_e( 'Comunicado', 'asr-suscripcion' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Idioma', 'asr-suscripcion' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Estado', 'asr-suscripcion' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Pendientes', 'asr-suscripcion' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Enviados', 'asr-suscripcion' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Errores', 'asr-suscripcion' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Omitidos', 'asr-suscripcion' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Correcciones', 'asr-suscripcion' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Acciones', 'asr-suscripcion' ); ?></th>
		</tr></thead>
		<tbody>
		<?php if ( ! $ids ) : ?>
			<tr><td colspan="9"><?php esc_html_e( 'Todavía no hay comunicados con envío.', 'asr-suscripcion' ); ?></td></tr>
		<?php endif; ?>
		<?php
		foreach ( $ids as $id ) :
			$estado = (string) get_post_meta( $id, 'asr_sus_estado_envio', true );
			$c      = $cola[ $id ] ?? array();
			$ts     = (int) get_post_meta( $id, 'asr_sus_envio_ts', true );
			?>
			<tr>
				<td>
					<?php $url = get_edit_post_link( $id ); ?>
					<a href="<?php echo esc_url( (string) $url ); ?>"><?php echo esc_html( get_the_title( $id ) ); ?></a>
				</td>
				<td><?php echo esc_html( strtoupper( asr_sus_idioma_de_entrada( $id ) ) ); ?></td>
				<td>
					<?php
					echo esc_html( $textos[ $estado ] ?? $estado );
					if ( 'programado' === $estado && $ts ) {
						echo '<br><small>' . esc_html( wp_date( 'd/m/Y H:i', $ts ) ) . '</small>';
					}
					if ( ! empty( $c['error'] ) && 'enviando' !== $estado ) {
						echo '<br><small>' . esc_html( $textos['error'] ) . '</small>';
					}
					?>
				</td>
				<td><?php echo esc_html( (string) ( ( $c['pendiente'] ?? 0 ) + ( $c['enviando'] ?? 0 ) ) ); ?></td>
				<td><?php echo esc_html( (string) ( $c['enviado'] ?? 0 ) ); ?></td>
				<td><?php echo esc_html( (string) ( $c['error'] ?? 0 ) ); ?></td>
				<td><?php echo esc_html( (string) ( $c['omitido'] ?? 0 ) ); ?></td>
				<td>
					<?php if ( ! empty( $ncorr[ $id ] ) ) : ?>
						<a href="<?php echo esc_url( asr_sus_url_panel( 'envios', array( 'comunicado' => $id ) ) ); ?>"><?php echo esc_html( sprintf( /* translators: %d: número de correcciones. */ _n( '%d corrección: ver historial', '%d correcciones: ver historial', $ncorr[ $id ], 'asr-suscripcion' ), $ncorr[ $id ] ) ); ?></a>
					<?php else : ?>
						&mdash;
					<?php endif; ?>
				</td>
				<td>
					<?php
					foreach ( asr_sus_acciones_cola( $id, $estado, $c ) as $accion ) {
						asr_sus_boton_cola( $id, $accion, $botones[ $accion ] );
					}
					?>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<?php
	$enlaces = paginate_links(
		array(
			'base'    => add_query_arg( 'paged', '%#%', asr_sus_url_panel( 'envios' ) ),
			'format'  => '',
			'current' => $pagina,
			'total'   => max( 1, (int) $q->max_num_pages ),
			'type'    => 'plain',
		)
	);
	if ( $enlaces ) {
		echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( $enlaces ) . '</div></div>';
	}
}

add_action( 'admin_post_asr_sus_correccion_cola', 'asr_sus_admin_correccion_cola' );

/**
 * Nº de correcciones por comunicado (todas, también canceladas).
 *
 * @param int[] $ids IDs de comunicados.
 * @return array<int, int>
 */
function asr_sus_contar_correcciones( array $ids ): array {
	global $wpdb;
	if ( ! $ids ) {
		return array();
	}
	$marca = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
	// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- lista de %d generada arriba.
	$filas = $wpdb->get_results( $wpdb->prepare( 'SELECT comunicado_id, COUNT(*) AS n FROM ' . asr_sus_tabla_correcciones() . " WHERE comunicado_id IN ({$marca}) GROUP BY comunicado_id", ...$ids ) );
	$r     = array();
	foreach ( (array) $filas as $fila ) {
		$r[ (int) $fila->comunicado_id ] = (int) $fila->n;
	}
	return $r;
}

/**
 * Recuentos de la cola de un comunicado por revisión y estado.
 *
 * @param int $post_id ID del comunicado.
 * @return array<int, array<string, int>>
 */
function asr_sus_recuentos_por_revision( int $post_id ): array {
	global $wpdb;
	$r = array();
	foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT revision, estado, COUNT(*) AS n FROM ' . asr_sus_tabla_envios() . ' WHERE comunicado_id = %d GROUP BY revision, estado', $post_id ) ) as $fila ) {
		$r[ (int) $fila->revision ][ $fila->estado ] = (int) $fila->n;
	}
	return $r;
}

/**
 * Textos de los estados de una corrección.
 *
 * @return array<string, string>
 */
function asr_sus_estados_correccion_texto(): array {
	return array(
		'programada' => __( 'Programada', 'asr-suscripcion' ),
		'enviando'   => __( 'Enviando', 'asr-suscripcion' ),
		'enviada'    => __( 'Enviada', 'asr-suscripcion' ),
		'cancelada'  => __( 'Cancelada', 'asr-suscripcion' ),
	);
}

/**
 * Botón de acción de una corrección (formulario propio; el nonce lleva la
 * acción, el comunicado y la revisión).
 *
 * @param object $corr   Fila de la corrección.
 * @param string $accion `cancelar` o `reintentar`.
 * @param string $texto  Texto del botón.
 */
function asr_sus_boton_correccion( object $corr, string $accion, string $texto ): void {
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="asr-sus-form-linea">
		<input type="hidden" name="action" value="asr_sus_correccion_cola">
		<input type="hidden" name="correccion" value="<?php echo esc_attr( (string) (int) $corr->id ); ?>">
		<input type="hidden" name="accion" value="<?php echo esc_attr( $accion ); ?>">
		<?php wp_nonce_field( 'asr_sus_corr_cola_' . $accion . '_' . (int) $corr->comunicado_id . '_' . (int) $corr->revision, 'asr_sus_nonce' ); ?>
		<button type="submit" class="button button-small<?php echo 'cancelar' === $accion ? ' button-link-delete' : ''; ?>"><?php echo esc_html( $texto ); ?></button>
	</form>
	<?php
}

/**
 * Cancelar o reintentar errores de UNA corrección (solo `manage_options`).
 */
function asr_sus_admin_correccion_cola(): void {
	asr_sus_exigir_permiso();
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- se comprueba abajo con check_admin_referer.
	$id     = isset( $_POST['correccion'] ) ? absint( $_POST['correccion'] ) : 0;
	$accion = isset( $_POST['accion'] ) ? sanitize_key( wp_unslash( $_POST['accion'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	$corr = asr_sus_obtener_correccion( $id );
	if ( ! $corr || ! in_array( $accion, array( 'cancelar', 'reintentar' ), true ) ) {
		wp_die( esc_html__( 'Petición no válida.', 'asr-suscripcion' ), '', array( 'response' => 400 ) );
	}
	check_admin_referer( 'asr_sus_corr_cola_' . $accion . '_' . (int) $corr->comunicado_id . '_' . (int) $corr->revision, 'asr_sus_nonce' );
	$extra = array( 'comunicado' => (int) $corr->comunicado_id );
	if ( 'cancelar' === $accion ) {
		asr_sus_volver( 'envios', asr_sus_cancelar_correccion( $id ) ? 'corr_cancelada' : 'cola_nada', 0, $extra );
	}
	$n = asr_sus_reintentar_correccion( $id );
	asr_sus_volver( 'envios', $n < 0 ? 'cola_nada' : 'corr_reintento', max( 0, $n ), $extra );
}

/**
 * Detalle de un comunicado: el original y cada corrección (solo admin).
 *
 * @param int $post_id ID del comunicado.
 */
function asr_sus_pintar_detalle_envio( int $post_id ): void {
	global $wpdb;
	$post = get_post( $post_id );
	if ( ! $post || 'post' !== $post->post_type ) {
		echo '<p>' . esc_html__( 'Comunicado no encontrado.', 'asr-suscripcion' ) . '</p>';
		return;
	}
	$por_rev  = asr_sus_recuentos_por_revision( $post_id );
	$corrs    = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . asr_sus_tabla_correcciones() . ' WHERE comunicado_id = %d ORDER BY revision', $post_id ) );
	$textos   = asr_sus_estados_envio_texto();
	$estado   = (string) get_post_meta( $post_id, 'asr_sus_estado_envio', true );
	$fin      = (int) get_post_meta( $post_id, 'asr_sus_envio_fin', true );
	$original = $por_rev[0] ?? array();
	$botones  = array(
		'reintentar' => __( 'Reintentar errores', 'asr-suscripcion' ),
		'reanudar'   => __( 'Reanudar', 'asr-suscripcion' ),
		'cancelar'   => __( 'Cancelar envío', 'asr-suscripcion' ),
	);
	$fecha    = static fn( ?string $utc ): string => $utc ? wp_date( 'd/m/Y H:i', (int) strtotime( $utc . ' UTC' ) ) : '—';
	?>
	<h2><?php echo esc_html( sprintf( /* translators: %s: titular del comunicado. */ __( 'Historial de envíos: %s', 'asr-suscripcion' ), get_the_title( $post_id ) ) ); ?></h2>
	<p><a href="<?php echo esc_url( asr_sus_url_panel( 'envios' ) ); ?>">&larr; <?php esc_html_e( 'Volver a Envíos', 'asr-suscripcion' ); ?></a></p>
	<p class="description"><?php esc_html_e( 'Registro interno: no aparece en la web. Cada revisión tiene su propia cola; las acciones de una no tocan las demás.', 'asr-suscripcion' ); ?></p>
	<table class="widefat striped">
		<caption class="screen-reader-text"><?php esc_html_e( 'Original y correcciones del comunicado', 'asr-suscripcion' ); ?></caption>
		<thead><tr>
			<th scope="col"><?php esc_html_e( 'Envío', 'asr-suscripcion' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Fecha', 'asr-suscripcion' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Autor', 'asr-suscripcion' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Nota', 'asr-suscripcion' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Destinatarios', 'asr-suscripcion' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Pendientes', 'asr-suscripcion' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Enviados', 'asr-suscripcion' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Errores', 'asr-suscripcion' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Omitidos', 'asr-suscripcion' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Estado', 'asr-suscripcion' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Acciones', 'asr-suscripcion' ); ?></th>
		</tr></thead>
		<tbody>
			<tr>
				<td><?php esc_html_e( 'Original', 'asr-suscripcion' ); ?></td>
				<td><?php echo esc_html( $fin ? wp_date( 'd/m/Y H:i', $fin ) : '—' ); ?></td>
				<td>—</td>
				<td>—</td>
				<td><?php echo esc_html( (string) array_sum( $original ) ); ?></td>
				<td><?php echo esc_html( (string) ( ( $original['pendiente'] ?? 0 ) + ( $original['enviando'] ?? 0 ) ) ); ?></td>
				<td><?php echo esc_html( (string) ( $original['enviado'] ?? 0 ) ); ?></td>
				<td><?php echo esc_html( (string) ( $original['error'] ?? 0 ) ); ?></td>
				<td><?php echo esc_html( (string) ( $original['omitido'] ?? 0 ) ); ?></td>
				<td><?php echo esc_html( $textos[ $estado ] ?? $estado ); ?></td>
				<td>
					<?php
					foreach ( asr_sus_acciones_cola( $post_id, $estado, $original ) as $accion ) {
						asr_sus_boton_cola( $post_id, $accion, $botones[ $accion ] );
					}
					?>
				</td>
			</tr>
			<?php
			$estados = asr_sus_estados_correccion_texto();
			foreach ( $corrs as $corr ) :
				$c     = $por_rev[ (int) $corr->revision ] ?? array();
				$autor = get_userdata( (int) $corr->autor_id );
				?>
				<tr>
					<td><?php echo esc_html( sprintf( /* translators: %d: número de la corrección. */ __( 'Corrección %d', 'asr-suscripcion' ), (int) $corr->revision ) ); ?></td>
					<td><?php echo esc_html( $fecha( (string) $corr->fecha_creacion ) ); ?>
						<?php if ( 'programada' === $corr->estado ) : ?>
							<br><small><?php echo esc_html( sprintf( /* translators: %s: fecha y hora. */ __( 'Sale: %s', 'asr-suscripcion' ), $fecha( (string) $corr->fecha_programada ) ) ); ?></small>
						<?php elseif ( $corr->fecha_fin ) : ?>
							<br><small><?php echo esc_html( sprintf( /* translators: %s: fecha y hora. */ __( 'Fin: %s', 'asr-suscripcion' ), $fecha( (string) $corr->fecha_fin ) ) ); ?></small>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( $autor ? $autor->display_name : '#' . (int) $corr->autor_id ); ?></td>
					<td>
						<?php echo wp_kses( nl2br( esc_html( (string) $corr->nota ) ), array( 'br' => array() ) ); ?>
						<?php if ( '' !== (string) $corr->cambios ) : ?>
							<br><strong><?php esc_html_e( 'Qué ha cambiado', 'asr-suscripcion' ); ?>:</strong>
							<?php echo wp_kses( nl2br( esc_html( (string) $corr->cambios ) ), array( 'br' => array() ) ); ?>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( (string) (int) $corr->destinatarios ); ?></td>
					<td><?php echo esc_html( (string) ( ( $c['pendiente'] ?? 0 ) + ( $c['enviando'] ?? 0 ) ) ); ?></td>
					<td><?php echo esc_html( (string) ( $c['enviado'] ?? 0 ) ); ?></td>
					<td><?php echo esc_html( (string) ( $c['error'] ?? 0 ) ); ?></td>
					<td><?php echo esc_html( (string) ( $c['omitido'] ?? 0 ) ); ?></td>
					<td><?php echo esc_html( $estados[ $corr->estado ] ?? $corr->estado ); ?></td>
					<td>
						<?php
						if ( in_array( $corr->estado, array( 'programada', 'enviando' ), true ) ) {
							asr_sus_boton_correccion( $corr, 'cancelar', __( 'Cancelar', 'asr-suscripcion' ) );
						}
						if ( in_array( $corr->estado, array( 'enviando', 'enviada' ), true ) && ! empty( $c['error'] ) ) {
							asr_sus_boton_correccion( $corr, 'reintentar', __( 'Reintentar errores', 'asr-suscripcion' ) );
						}
						?>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
}
