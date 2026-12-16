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
	if ( ! $ids ) {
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
			<th scope="col"><?php esc_html_e( 'Acciones', 'asr-suscripcion' ); ?></th>
		</tr></thead>
		<tbody>
		<?php if ( ! $ids ) : ?>
			<tr><td colspan="8"><?php esc_html_e( 'Todavía no hay comunicados con envío.', 'asr-suscripcion' ); ?></td></tr>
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
