<?php
/**
 * Pantalla «Enviar corrección» (S6f): página oculta del admin y acciones por
 * `admin-post.php` (sin REST). Cada acción comprueba permiso (`publish_posts` +
 * `edit_post`) y un nonce ligado a la acción y al ID. Un GET nunca crea nada.
 *
 * @package Asr_Suscripcion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'admin_menu',
	static function (): void {
		// Padre `options.php`: la página existe pero no aparece en ningún menú.
		add_submenu_page( 'options.php', __( 'Enviar corrección', 'asr-suscripcion' ), '', 'edit_posts', 'asr-sus-correccion', 'asr_sus_pagina_correccion' );
	}
);

add_action( 'admin_post_asr_sus_correccion', 'asr_sus_admin_correccion' );
add_action( 'admin_post_asr_sus_correccion_cancelar', 'asr_sus_admin_correccion_cancelar' );

/**
 * Corta con 403 si el usuario no puede gestionar correcciones de esa entrada.
 *
 * @param int $post_id ID del comunicado.
 */
function asr_sus_exigir_permiso_correccion( int $post_id ): void {
	if ( ! asr_sus_puede_gestionar_correccion( $post_id ) ) {
		wp_die( esc_html__( 'No tienes permiso para hacer esto.', 'asr-suscripcion' ), '', array( 'response' => 403 ) );
	}
}

/**
 * Guarda un aviso para la próxima carga de la pantalla (solo del usuario actual).
 *
 * @param string $tipo  success|error|warning.
 * @param string $texto Texto ya traducido (se escapa al pintarlo).
 */
function asr_sus_aviso_correccion( string $tipo, string $texto ): void {
	set_transient( 'asr_sus_corr_aviso_' . get_current_user_id(), array( $tipo, $texto ), 5 * MINUTE_IN_SECONDS );
}

/**
 * Vuelve a la pantalla de corrección.
 *
 * @param int $post_id ID del comunicado.
 */
function asr_sus_volver_correccion( int $post_id ): void {
	wp_safe_redirect( asr_sus_url_correccion( $post_id ) );
	exit;
}

/**
 * Corrección ficticia para vista previa y prueba (no se guarda).
 *
 * @param string $nota    Nota saneada.
 * @param string $cambios Cambios saneados.
 * @return object
 */
function asr_sus_correccion_ficticia( string $nota, string $cambios ): object {
	return (object) array(
		'nota'           => $nota,
		'cambios'        => $cambios,
		'fecha_creacion' => gmdate( 'Y-m-d H:i:s' ),
	);
}

/**
 * Acciones de la pantalla: previa, prueba y crear.
 */
function asr_sus_admin_correccion(): void {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- se comprueba abajo con check_admin_referer.
	$post_id = isset( $_POST['comunicado'] ) ? absint( $_POST['comunicado'] ) : 0;
	asr_sus_exigir_permiso_correccion( $post_id );
	check_admin_referer( 'asr_sus_correccion_' . $post_id, 'asr_sus_nonce' );
	$accion   = isset( $_POST['accion'] ) ? sanitize_key( wp_unslash( $_POST['accion'] ) ) : '';
	$nota     = isset( $_POST['nota'] ) ? sanitize_textarea_field( wp_unslash( $_POST['nota'] ) ) : '';
	$cambios  = isset( $_POST['cambios'] ) ? sanitize_textarea_field( wp_unslash( $_POST['cambios'] ) ) : '';
	$revisado = ! empty( $_POST['revisado'] );
	$escrito  = isset( $_POST['confirmar_n'] ) ? sanitize_text_field( wp_unslash( $_POST['confirmar_n'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	$post = get_post( $post_id );
	if ( ! $post || 'post' !== $post->post_type || ! in_array( $accion, array( 'previa', 'prueba', 'crear' ), true ) ) {
		wp_die( esc_html__( 'Petición no válida.', 'asr-suscripcion' ), '', array( 'response' => 400 ) );
	}

	$clave  = 'asr_sus_corr_estado_' . get_current_user_id() . '_' . $post_id;
	$previo = get_transient( $clave );
	$estado = array(
		'nota'    => $nota,
		'cambios' => $cambios,
	);
	if ( is_array( $previo ) && ( $previo['nota'] ?? '' ) === $nota && ( $previo['cambios'] ?? '' ) === $cambios ) {
		$estado = $previo;
	}
	set_transient( $clave, $estado, 20 * MINUTE_IN_SECONDS );

	$req = asr_sus_requisitos_correccion( $post_id );
	if ( is_wp_error( $req ) ) {
		asr_sus_aviso_correccion( 'error', $req->get_error_message() );
		asr_sus_volver_correccion( $post_id );
	}
	$textos = asr_sus_validar_textos_correccion( $nota, $cambios );
	if ( is_wp_error( $textos ) ) {
		asr_sus_aviso_correccion( 'error', $textos->get_error_message() );
		asr_sus_volver_correccion( $post_id );
	}
	$nota    = $textos['nota'];
	$cambios = $textos['cambios'];
	$idioma  = asr_sus_idioma_de_entrada( $post_id );
	$huella  = md5( $post_id . '|' . $post->post_modified_gmt . '|' . $nota . '|' . $cambios );

	if ( 'previa' === $accion || 'prueba' === $accion ) {
		$ficticia = asr_sus_correccion_ficticia( $nota, $cambios );
		if ( 'previa' === $accion ) {
			$c      = asr_sus_construir_comunicado( $post, $idioma, 0, $ficticia );
			$estado = array(
				'nota'       => $nota,
				'cambios'    => $cambios,
				'huella'     => $huella,
				'modificada' => $post->post_modified_gmt,
				'asunto'     => $c['asunto'],
				'html'       => $c['html'],
			);
			set_transient( $clave, $estado, 20 * MINUTE_IN_SECONDS );
			asr_sus_aviso_correccion( 'success', __( 'Vista previa generada. Revísala antes de enviar.', 'asr-suscripcion' ) );
			asr_sus_volver_correccion( $post_id );
		}
		// Prueba: solo al email del usuario conectado, 5 por hora; no toca la cola.
		$uid    = get_current_user_id();
		$tope   = 'asr_sus_corr_prueba_' . $uid;
		$ahora  = time();
		$envios = array_values( array_filter( (array) get_transient( $tope ), static fn( $t ): bool => (int) $t > $ahora - HOUR_IN_SECONDS ) );
		if ( count( $envios ) >= 5 ) {
			asr_sus_aviso_correccion( 'error', __( 'Has enviado ya 5 pruebas en la última hora. Espera un poco.', 'asr-suscripcion' ) );
			asr_sus_volver_correccion( $post_id );
		}
		$usuario = wp_get_current_user();
		if ( ! is_email( $usuario->user_email ) ) {
			asr_sus_aviso_correccion( 'error', __( 'Tu usuario no tiene un correo válido.', 'asr-suscripcion' ) );
			asr_sus_volver_correccion( $post_id );
		}
		$envios[] = $ahora;
		set_transient( $tope, $envios, HOUR_IN_SECONDS );
		$error = '';
		if ( asr_sus_enviar_comunicado( $post, $usuario->user_email, $idioma, 0, $error, $ficticia ) ) {
			asr_sus_aviso_correccion( 'success', __( 'Prueba enviada a tu correo.', 'asr-suscripcion' ) );
		} else {
			asr_sus_aviso_correccion( 'error', __( 'No se ha podido enviar la prueba.', 'asr-suscripcion' ) );
		}
		asr_sus_volver_correccion( $post_id );
	}

	// Crear.
	$puede = asr_sus_puede_corregir( $post_id );
	if ( is_wp_error( $puede ) ) {
		asr_sus_aviso_correccion( 'error', $puede->get_error_message() );
		asr_sus_volver_correccion( $post_id );
	}
	if ( isset( $estado['huella'], $estado['modificada'] ) && $estado['modificada'] !== $post->post_modified_gmt ) {
		asr_sus_aviso_correccion( 'error', __( 'La entrada ha cambiado desde la vista previa: genera de nuevo la vista previa, revísala y vuelve a confirmar.', 'asr-suscripcion' ) );
		asr_sus_volver_correccion( $post_id );
	}
	if ( ! $revisado || ! isset( $estado['huella'] ) || ! hash_equals( (string) $estado['huella'], $huella ) ) {
		asr_sus_aviso_correccion( 'error', __( 'Genera la vista previa con estos mismos textos, revísala y marca «He revisado la vista previa».', 'asr-suscripcion' ) );
		asr_sus_volver_correccion( $post_id );
	}
	$destinatarios = asr_sus_destinatarios_correccion( $post_id );
	if ( asr_sus_correccion_requiere_confirmacion( $post_id, $destinatarios ) && trim( $escrito ) !== (string) $destinatarios ) {
		asr_sus_aviso_correccion( 'error', __( 'Para confirmar, escribe el número exacto de destinatarios.', 'asr-suscripcion' ) );
		asr_sus_volver_correccion( $post_id );
	}
	$id = asr_sus_crear_correccion( $post_id, $nota, $cambios, get_current_user_id() );
	if ( is_wp_error( $id ) ) {
		asr_sus_aviso_correccion( 'error', $id->get_error_message() );
		asr_sus_volver_correccion( $post_id );
	}
	delete_transient( $clave );
	asr_sus_aviso_correccion( 'success', __( 'Corrección programada.', 'asr-suscripcion' ) );
	asr_sus_volver_correccion( $post_id );
}

/**
 * Cancela una corrección programada o en curso (permiso y nonce propios).
 */
function asr_sus_admin_correccion_cancelar(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- se comprueba abajo con check_admin_referer.
	$id = isset( $_POST['correccion'] ) ? absint( $_POST['correccion'] ) : 0;
	// El permiso se decide antes de mirar la BD y un ID inexistente da el mismo 403
	// que uno sin permiso: no se revela qué IDs existen.
	$corr    = current_user_can( 'publish_posts' ) ? asr_sus_obtener_correccion( $id ) : null;
	$post_id = $corr ? (int) $corr->comunicado_id : 0;
	asr_sus_exigir_permiso_correccion( $post_id );
	check_admin_referer( 'asr_sus_correccion_cancelar_' . $id, 'asr_sus_nonce' );
	if ( asr_sus_cancelar_correccion( $id ) ) {
		asr_sus_aviso_correccion( 'success', __( 'Corrección cancelada.', 'asr-suscripcion' ) );
	} else {
		asr_sus_aviso_correccion( 'warning', __( 'La corrección ya no se podía cancelar.', 'asr-suscripcion' ) );
	}
	asr_sus_volver_correccion( $post_id );
}

/**
 * ¿Existe la otra versión de idioma de la entrada? (WPML)
 *
 * @param int $post_id ID.
 * @return int ID de la otra versión, 0 si no hay.
 */
function asr_sus_otra_version( int $post_id ): int {
	$actual = asr_sus_idioma_de_entrada( $post_id );
	foreach ( asr_sus_idiomas() as $codigo => $datos ) {
		if ( $codigo === $actual ) {
			continue;
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro de WPML, no propio.
		$otra = (int) apply_filters( 'wpml_object_id', $post_id, 'post', false, $datos['wpml'] );
		if ( $otra > 0 && $otra !== $post_id ) {
			return $otra;
		}
	}
	return 0;
}

/**
 * Pinta la pantalla «Enviar corrección».
 */
function asr_sus_pagina_correccion(): void {
	$post_id = isset( $_GET['comunicado'] ) ? absint( $_GET['comunicado'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lectura.
	asr_sus_exigir_permiso_correccion( $post_id );
	$post = get_post( $post_id );
	if ( ! $post || 'post' !== $post->post_type ) {
		wp_die( esc_html__( 'Entrada no encontrada.', 'asr-suscripcion' ), '', array( 'response' => 404 ) );
	}
	$uid   = get_current_user_id();
	$aviso = get_transient( 'asr_sus_corr_aviso_' . $uid );
	delete_transient( 'asr_sus_corr_aviso_' . $uid );
	$estado  = get_transient( 'asr_sus_corr_estado_' . $uid . '_' . $post_id );
	$estado  = is_array( $estado ) ? $estado : array();
	$idioma  = asr_sus_idioma_de_entrada( $post_id );
	$titulo  = trim( wp_specialchars_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES ) );
	$abierta = asr_sus_correccion_abierta( $post_id );
	$puede   = $abierta ? true : asr_sus_puede_corregir( $post_id );
	$otra    = asr_sus_otra_version( $post_id );
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Enviar corrección', 'asr-suscripcion' ); ?></h1>
		<p>
			<strong><?php echo esc_html( $titulo ); ?></strong>
			· <?php echo esc_html( 'en' === $idioma ? __( 'Inglés', 'asr-suscripcion' ) : __( 'Español', 'asr-suscripcion' ) ); ?>
			· <a href="<?php echo esc_url( (string) get_edit_post_link( $post_id, 'raw' ) ); ?>"><?php esc_html_e( 'Volver a la entrada', 'asr-suscripcion' ); ?></a>
		</p>
		<?php if ( is_array( $aviso ) ) : ?>
			<div class="notice notice-<?php echo esc_attr( in_array( $aviso[0], array( 'success', 'error', 'warning' ), true ) ? $aviso[0] : 'info' ); ?> inline" role="status"><p><?php echo esc_html( (string) $aviso[1] ); ?></p></div>
		<?php endif; ?>
		<?php if ( $otra ) : ?>
			<div class="notice notice-info inline"><p>
				<?php
				printf(
					/* translators: %s: enlace a la otra versión. */
					esc_html__( 'Este comunicado tiene otra versión de idioma: se corrige aparte, con su propia nota y su propia lista. %s', 'asr-suscripcion' ),
					'<a href="' . esc_url( (string) get_edit_post_link( $otra, 'raw' ) ) . '">' . esc_html__( 'Abrir la otra versión', 'asr-suscripcion' ) . '</a>'
				);
				?>
			</p></div>
		<?php endif; ?>

		<?php if ( $abierta ) : ?>
			<?php $hora = wp_date( 'H:i', (int) strtotime( (string) $abierta->fecha_programada . ' UTC' ) ); ?>
			<div class="notice notice-warning inline"><p>
				<?php
				if ( 'programada' === $abierta->estado ) {
					echo esc_html(
						sprintf(
							/* translators: 1: hora, 2: número de personas. */
							_n( 'Se enviará a las %1$s a %2$d persona.', 'Se enviará a las %1$s a %2$d personas.', (int) $abierta->destinatarios, 'asr-suscripcion' ),
							$hora,
							(int) $abierta->destinatarios
						)
					);
				} else {
					esc_html_e( 'La corrección se está enviando.', 'asr-suscripcion' );
				}
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="asr_sus_correccion_cancelar">
				<input type="hidden" name="correccion" value="<?php echo esc_attr( (string) (int) $abierta->id ); ?>">
				<?php wp_nonce_field( 'asr_sus_correccion_cancelar_' . (int) $abierta->id, 'asr_sus_nonce' ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Cancelar', 'asr-suscripcion' ); ?></button>
			</form></div>
		<?php elseif ( is_wp_error( $puede ) ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $puede->get_error_message() ); ?></p></div>
		<?php else : ?>
			<?php
			$destinatarios = asr_sus_destinatarios_correccion( $post_id );
			$refuerzo      = asr_sus_correccion_requiere_confirmacion( $post_id, $destinatarios );
			?>
			<div class="notice notice-info inline"><p><?php esc_html_e( 'Se enviará el contenido guardado en el momento del envío (10 minutos después de programar), no el de la vista previa. Si tienes cambios sin guardar, pulsa antes «Actualizar» en la entrada y no la edites hasta que salga el correo.', 'asr-suscripcion' ); ?></p></div>
			<?php if ( ! empty( $estado['html'] ) && isset( $estado['modificada'] ) && $estado['modificada'] !== $post->post_modified_gmt ) : ?>
				<?php $estado = array_diff_key( $estado, array_flip( array( 'html', 'asunto', 'huella' ) ) ); ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'La entrada ha cambiado desde la vista previa: genera de nuevo la vista previa.', 'asr-suscripcion' ); ?></p></div>
			<?php endif; ?>
			<?php $en_curso = 'enviando' === get_post_meta( $post_id, 'asr_sus_estado_envio', true ); ?>
			<?php if ( $en_curso ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'El envío original sigue en curso. Quien aún no lo ha recibido lo recibirá ya corregido y no recibirá esta corrección; la corrección solo va a quien recibió el original antes de la última edición de la entrada.', 'asr-suscripcion' ); ?></p></div>
			<?php endif; ?>
			<p><strong>
				<?php
				if ( $en_curso ) {
					echo esc_html(
						sprintf(
							/* translators: %d: número de personas. */
							_n( 'Destinatarios: %d persona (recibió el original antes de la última edición y sigue suscrita).', 'Destinatarios: %d personas (recibieron el original antes de la última edición y siguen suscritas).', $destinatarios, 'asr-suscripcion' ),
							$destinatarios
						)
					);
				} else {
					echo esc_html(
						sprintf(
							/* translators: %d: número de personas. */
							_n( 'Destinatarios: %d persona (recibió el original y sigue suscrita).', 'Destinatarios: %d personas (recibieron el original y siguen suscritas).', $destinatarios, 'asr-suscripcion' ),
							$destinatarios
						)
					);
				}
				?>
			</strong></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="asr_sus_correccion">
				<input type="hidden" name="comunicado" value="<?php echo esc_attr( (string) $post_id ); ?>">
				<?php wp_nonce_field( 'asr_sus_correccion_' . $post_id, 'asr_sus_nonce' ); ?>
				<p><label for="asr-sus-nota"><strong><?php esc_html_e( 'Nota para los lectores (obligatoria, 20-600 caracteres, solo texto)', 'asr-suscripcion' ); ?></strong></label><br>
				<textarea id="asr-sus-nota" name="nota" rows="4" maxlength="600" class="large-text" required><?php echo esc_textarea( (string) ( $estado['nota'] ?? '' ) ); ?></textarea></p>
				<p><label for="asr-sus-cambios"><strong><?php esc_html_e( 'Qué ha cambiado (opcional, máx. 600 caracteres)', 'asr-suscripcion' ); ?></strong></label><br>
				<textarea id="asr-sus-cambios" name="cambios" rows="3" maxlength="600" class="large-text"><?php echo esc_textarea( (string) ( $estado['cambios'] ?? '' ) ); ?></textarea></p>
				<p>
					<button type="submit" name="accion" value="previa" class="button"><?php esc_html_e( 'Vista previa', 'asr-suscripcion' ); ?></button>
					<button type="submit" name="accion" value="prueba" class="button"><?php esc_html_e( 'Enviarme una prueba', 'asr-suscripcion' ); ?></button>
					<span class="description"><?php esc_html_e( 'La prueba va solo a tu correo (máximo 5 por hora).', 'asr-suscripcion' ); ?></span>
				</p>
				<?php if ( ! empty( $estado['html'] ) ) : ?>
					<h2><?php esc_html_e( 'Vista previa', 'asr-suscripcion' ); ?></h2>
					<p><?php echo esc_html( sprintf( /* translators: %s: asunto del correo. */ __( 'Asunto: %s', 'asr-suscripcion' ), (string) $estado['asunto'] ) ); ?></p>
					<iframe sandbox="" referrerpolicy="no-referrer" title="<?php esc_attr_e( 'Vista previa del correo', 'asr-suscripcion' ); ?>" srcdoc="<?php echo htmlspecialchars( (string) $estado['html'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escapado con doble codificación (esc_attr no recodifica «&amp;» y alteraría el documento). ?>" style="width:100%;max-width:680px;height:720px;border:1px solid #c3c4c7;background:#fff"></iframe>
					<hr>
					<p><label><input type="checkbox" name="revisado" value="1"> <?php esc_html_e( 'He revisado la vista previa', 'asr-suscripcion' ); ?></label></p>
					<?php if ( $refuerzo ) : ?>
						<p><label for="asr-sus-confirmar"><?php echo esc_html( sprintf( /* translators: %d: número de destinatarios. */ __( 'Para confirmar, escribe el número de destinatarios (%d):', 'asr-suscripcion' ), $destinatarios ) ); ?></label>
						<input type="text" id="asr-sus-confirmar" name="confirmar_n" inputmode="numeric" autocomplete="off" size="6"></p>
					<?php endif; ?>
					<p><button type="submit" name="accion" value="crear" class="button button-primary"><?php esc_html_e( 'Programar el envío (empieza en 10 minutos)', 'asr-suscripcion' ); ?></button></p>
				<?php else : ?>
					<p class="description"><?php esc_html_e( 'Genera la vista previa para poder programar el envío.', 'asr-suscripcion' ); ?></p>
				<?php endif; ?>
			</form>
		<?php endif; ?>
	</div>
	<?php
}
