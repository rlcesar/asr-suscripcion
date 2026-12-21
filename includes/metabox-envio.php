<?php
/**
 * Panel del editor «Sala de prensa»: cuándo se envía el comunicado por correo
 * (a los 30 min, a una hora o no enviar) y estado del envío. Cancelable hasta
 * que empieza.
 *
 * @package Asr_Suscripcion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'add_meta_boxes_post',
	static function (): void {
		add_meta_box( 'asr_sus_envio', __( 'Sala de prensa: envío por correo', 'asr-suscripcion' ), 'asr_sus_pintar_metabox', 'post', 'side', 'high' );
	}
);

/**
 * Pinta el panel.
 *
 * @param WP_Post $post Entrada.
 */
function asr_sus_pintar_metabox( WP_Post $post ): void {
	$estado   = (string) get_post_meta( $post->ID, 'asr_sus_estado_envio', true );
	$eleccion = asr_sus_eleccion( $post->ID );
	$bloqueo  = in_array( $estado, array( 'enviando', 'enviado' ), true );
	wp_nonce_field( 'asr_sus_envio', 'asr_sus_envio_nonce' );

	if ( 'programado' === $estado ) {
		$ts = (int) get_post_meta( $post->ID, 'asr_sus_envio_ts', true );
		echo '<p><strong>' . esc_html(
			sprintf(
				/* translators: %s: fecha y hora. */
				__( 'Programado para el %s.', 'asr-suscripcion' ),
				wp_date( 'j/n/Y H:i', $ts )
			)
		) . '</strong><br>' . esc_html__( 'Para cancelarlo, elige «No enviar» y pulsa Actualizar.', 'asr-suscripcion' ) . '</p>';
	} elseif ( 'cancelado' === $estado ) {
		echo '<p><strong>' . esc_html__( 'No se enviará.', 'asr-suscripcion' ) . '</strong></p>';
		if ( 'hora_vacia' === get_post_meta( $post->ID, 'asr_sus_envio_aviso', true ) ) {
			echo '<p style="color:#b32d2e">' . esc_html__( 'Elegiste «A las» sin indicar la hora: no se ha programado. Indica la hora y pulsa Actualizar.', 'asr-suscripcion' ) . '</p>';
		}
	} elseif ( $bloqueo ) {
		$cola = asr_sus_recuento_cola( $post->ID );
		echo '<p><strong>' . esc_html(
			'enviado' === $estado ? __( 'Enviado.', 'asr-suscripcion' ) : __( 'Enviando…', 'asr-suscripcion' )
		) . '</strong> ' . esc_html(
			sprintf(
				/* translators: 1: enviados, 2: pendientes, 3: con error. */
				__( 'Enviados: %1$d · pendientes: %2$d · con error: %3$d.', 'asr-suscripcion' ),
				$cola['enviado'] ?? 0,
				$cola['pendiente'] ?? 0,
				$cola['error'] ?? 0
			)
		) . '</p>';
	} else {
		echo '<p>' . esc_html__( 'Al publicar por primera vez se enviará a los suscriptores de este idioma. Actualizar después nunca reenvía.', 'asr-suscripcion' ) . '</p>';
	}
	if ( in_array( $estado, array( 'enviando', 'enviado' ), true ) && asr_sus_puede_gestionar_correccion( $post->ID ) ) {
		asr_sus_enlace_correccion_metabox( $post->ID );
	}
	if ( $bloqueo ) {
		return;
	}
	?>
	<p><label><input type="radio" name="asr_sus_envio_modo" value="30" <?php checked( $eleccion['modo'], '30' ); ?>> <?php esc_html_e( 'A los 30 minutos de publicar', 'asr-suscripcion' ); ?></label></p>
	<p>
		<label><input type="radio" name="asr_sus_envio_modo" value="hora" <?php checked( $eleccion['modo'], 'hora' ); ?>> <?php esc_html_e( 'A las', 'asr-suscripcion' ); ?></label>
		<input type="time" name="asr_sus_envio_hora" value="<?php echo esc_attr( $eleccion['hora'] ); ?>">
	</p>
	<p><label><input type="radio" name="asr_sus_envio_modo" value="no" <?php checked( $eleccion['modo'], 'no' ); ?>> <?php esc_html_e( 'No enviar', 'asr-suscripcion' ); ?></label></p>
	<?php
}

/**
 * Enlace «Enviar corrección…» (o el motivo por el que no se puede). No envía
 * nada: solo lleva a la pantalla, que pide confirmación.
 *
 * @param int $post_id ID.
 */
function asr_sus_enlace_correccion_metabox( int $post_id ): void {
	$puede = asr_sus_puede_corregir( $post_id );
	if ( is_wp_error( $puede ) && 'asr_sus_corr_abierta' !== $puede->get_error_code() ) {
		echo '<p class="description">' . esc_html( $puede->get_error_message() ) . '</p>';
		return;
	}
	echo '<p><a class="button" href="' . esc_url( asr_sus_url_correccion( $post_id ) ) . '">' . esc_html__( 'Enviar corrección…', 'asr-suscripcion' ) . '</a></p>';
}

add_action( 'save_post_post', 'asr_sus_guardar_metabox', 20 );

/**
 * Guarda la elección del panel (con nonce y permiso) y reprograma si procede.
 *
 * @param int $post_id ID.
 */
function asr_sus_guardar_metabox( int $post_id ): void {
	if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}
	if ( ! isset( $_POST['asr_sus_envio_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['asr_sus_envio_nonce'] ) ), 'asr_sus_envio' ) ) {
		return;
	}
	// Con la publicación en el mismo guardado, ya la ha programado la transición.
	if ( 'publish' === get_post_status( $post_id ) ) {
		asr_sus_reprogramar_desde_editor( $post_id );
	}
	if ( ! in_array( (string) get_post_meta( $post_id, 'asr_sus_estado_envio', true ), array( 'enviando', 'enviado' ), true ) ) {
		$eleccion = asr_sus_eleccion( $post_id );
		update_post_meta( $post_id, 'asr_sus_envio_modo', $eleccion['modo'] );
		update_post_meta( $post_id, 'asr_sus_envio_hora', $eleccion['hora'] );
	}
}
