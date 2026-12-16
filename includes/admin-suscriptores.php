<?php
/**
 * Pestaña Suscriptores (S5): listado paginado, acciones por fila y en masa
 * (baja, reenviar confirmación, borrar) con pantalla de confirmación, y alta
 * manual con consentimiento verificado. Todo con `manage_options` y nonce.
 *
 * @package Asr_Suscripcion
 */

// Consultas directas a tablas propias: no hay API del núcleo para ellas.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ASR_SUS_POR_PAGINA   = 25;
const ASR_SUS_TOPE_REENVIO = 20; // Confirmaciones reenviadas por acción.
const ASR_SUS_TOPE_MASA    = 500; // Suscriptores por acción en masa.

/**
 * Filtros válidos del listado, desde un array de entrada ya sin escapar.
 *
 * @param array<string, mixed> $origen $_GET o $_POST.
 * @return array{estado:string, idioma:string, buscar:string}
 */
function asr_sus_filtros( array $origen ): array {
	$estado = isset( $origen['estado'] ) ? sanitize_key( wp_unslash( (string) $origen['estado'] ) ) : '';
	$idioma = isset( $origen['idioma'] ) ? sanitize_key( wp_unslash( (string) $origen['idioma'] ) ) : '';
	$buscar = isset( $origen['s'] ) ? sanitize_text_field( wp_unslash( (string) $origen['s'] ) ) : '';
	return array(
		'estado' => in_array( $estado, array( 'activo', 'pendiente', 'baja' ), true ) ? $estado : '',
		'idioma' => isset( asr_sus_idiomas()[ $idioma ] ) ? $idioma : '',
		'buscar' => mb_substr( $buscar, 0, 100 ),
	);
}

/**
 * Filtros activos como parámetros de URL/formulario (la búsqueda es `s`).
 *
 * @param array{estado:string, idioma:string, buscar:string} $f Filtros.
 * @return array<string, string>
 */
function asr_sus_args_filtro( array $f ): array {
	return array_filter(
		array(
			'estado' => $f['estado'],
			'idioma' => $f['idioma'],
			's'      => $f['buscar'],
		),
		'strlen'
	);
}

/**
 * Cláusula WHERE (ya preparada) para los filtros.
 *
 * @param array{estado:string, idioma:string, buscar:string} $f Filtros.
 * @return string
 */
function asr_sus_where( array $f ): string {
	global $wpdb;
	$w = array( '1=1' );
	if ( '' !== $f['estado'] ) {
		$w[] = $wpdb->prepare( 'estado = %s', $f['estado'] );
	}
	if ( '' !== $f['idioma'] ) {
		$w[] = $wpdb->prepare( 'idioma = %s', $f['idioma'] );
	}
	if ( '' !== $f['buscar'] ) {
		$w[] = $wpdb->prepare( 'email LIKE %s', '%' . $wpdb->esc_like( $f['buscar'] ) . '%' );
	}
	return implode( ' AND ', $w );
}

/**
 * Fecha UTC de la BD en la zona del sitio.
 *
 * @param string|null $f Fecha `Y-m-d H:i:s` en UTC.
 * @return string
 */
function asr_sus_fecha_admin( ?string $f ): string {
	$ts = empty( $f ) ? 0 : strtotime( $f . ' UTC' );
	return $ts ? wp_date( 'd/m/Y H:i', $ts ) : '—';
}

/**
 * Textos de los estados.
 *
 * @return array<string, string>
 */
function asr_sus_estados_texto(): array {
	return array(
		'activo'    => __( 'Activo', 'asr-suscripcion' ),
		'pendiente' => __( 'Pendiente', 'asr-suscripcion' ),
		'baja'      => __( 'Baja', 'asr-suscripcion' ),
	);
}

/**
 * Tabla de suscriptores (se declara al usarla: WP_List_Table solo existe en admin).
 */
function asr_sus_cargar_lista(): void {
	if ( ! class_exists( 'WP_List_Table' ) ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
	}
	require_once ASR_SUS_PLUGIN_DIR . 'includes/class-asr-sus-lista.php';
}

/**
 * Reenvía la confirmación a un pendiente con un token nuevo, respetando la
 * espera entre correos al mismo email.
 *
 * @param object $sus Fila del suscriptor.
 * @return string `ok`, `espera`, `error` o `no`.
 */
function asr_sus_reenviar_confirmacion( object $sus ): string {
	if ( 'pendiente' !== $sus->estado ) {
		return 'no';
	}
	$ahora = current_time( 'mysql', true );
	if ( ! empty( $sus->ultimo_correo ) && ( strtotime( $ahora . ' UTC' ) - strtotime( $sus->ultimo_correo . ' UTC' ) ) < ASR_SUS_ESPERA_CORREO ) {
		return 'espera';
	}
	$token = asr_sus_nuevo_token();
	asr_sus_actualizar(
		(int) $sus->id,
		array(
			'token_hash'   => asr_sus_hash_token( $token ),
			'token_expira' => gmdate( 'Y-m-d H:i:s', time() + ASR_SUS_TOKEN_DIAS * DAY_IN_SECONDS ),
		)
	);
	if ( ! asr_sus_enviar_confirmacion( (string) $sus->email, asr_sus_idioma_valido( $sus->idioma ), $token ) ) {
		asr_sus_registrar_fallo_correo( (string) $sus->email );
		return 'error';
	}
	asr_sus_actualizar( (int) $sus->id, array( 'ultimo_correo' => $ahora ) );
	return 'ok';
}

/**
 * Borrado definitivo de un suscriptor y de sus filas de envío. No toca la lista
 * de supresión (quien se dio de baja sigue protegido).
 *
 * @param int $id ID.
 */
function asr_sus_borrar_suscriptor( int $id ): void {
	global $wpdb;
	$wpdb->delete( asr_sus_tabla_envios(), array( 'suscriptor_id' => $id ) );
	$wpdb->delete( asr_sus_tabla(), array( 'id' => $id ) );
}

/**
 * IDs enviados por el formulario (enteros únicos, con tope).
 *
 * @param mixed $valor Valor crudo.
 * @return int[]
 */
function asr_sus_ids_enviados( $valor ): array {
	$ids = is_array( $valor ) ? array_map( 'absint', array_filter( $valor, static fn( $v ): bool => is_scalar( $v ) && (int) $v > 0 ) ) : array();
	return array_slice( array_values( array_unique( array_filter( $ids ) ) ), 0, ASR_SUS_TOPE_MASA );
}

add_action( 'load-toplevel_page_asr-suscripcion', 'asr_sus_recibir_masa' );

/**
 * Acción en masa del listado: no cambia nada. Comprueba permiso y el nonce de
 * la tabla y redirige (PRG) a la pantalla de confirmación; la ejecución real
 * va por admin-post con `asr_sus_nonce`.
 */
function asr_sus_recibir_masa(): void {
	if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
		return;
	}
	asr_sus_exigir_permiso();
	check_admin_referer( 'bulk-suscriptores' );
	// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- comprobado arriba con check_admin_referer.
	$accion = '';
	foreach ( array( 'action', 'action2' ) as $campo ) {
		$valor = isset( $_POST[ $campo ] ) ? sanitize_key( wp_unslash( $_POST[ $campo ] ) ) : '';
		if ( '' !== $valor && '-1' !== $valor ) {
			$accion = $valor;
			break;
		}
	}
	$ids    = isset( $_POST['ids'] ) ? asr_sus_ids_enviados( wp_unslash( $_POST['ids'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- se sanea en la función.
	$filtro = asr_sus_filtros( $_GET ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- se sanea en la función.
	// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
	$extra = asr_sus_args_filtro( $filtro );
	if ( ! $ids || ! in_array( $accion, array( 'baja', 'borrar', 'reenviar' ), true ) ) {
		asr_sus_volver( 'suscriptores', 'nada', 0, $extra );
	}
	wp_safe_redirect(
		asr_sus_url_panel(
			'suscriptores',
			array_merge(
				$extra,
				array(
					'confirmar' => $accion,
					'ids'       => implode( ',', $ids ),
				)
			)
		)
	);
	exit;
}

add_action( 'admin_post_asr_sus_accion', 'asr_sus_admin_accion' );

/**
 * Acción sobre uno o varios suscriptores (baja, borrar, reenviar). Exige
 * `manage_options` y nonce; baja y borrado exigen además `confirmado`.
 */
function asr_sus_admin_accion(): void {
	asr_sus_exigir_permiso();
	// El nonce va ligado a la acción: el de baja no vale para borrar.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- se lee solo para elegir el nonce y se comprueba justo después.
	$accion = isset( $_POST['accion'] ) ? sanitize_key( wp_unslash( $_POST['accion'] ) ) : '';
	if ( ! in_array( $accion, array( 'baja', 'borrar', 'reenviar' ), true ) ) {
		wp_die( esc_html__( 'Acción no válida.', 'asr-suscripcion' ), '', array( 'response' => 400 ) );
	}
	check_admin_referer( 'asr_sus_accion_' . $accion, 'asr_sus_nonce' );
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- comprobado arriba con check_admin_referer.
	$ids    = isset( $_POST['ids'] ) ? asr_sus_ids_enviados( wp_unslash( $_POST['ids'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- se sanea en la función.
	$conf   = ! empty( $_POST['confirmado'] );
	$filtro = asr_sus_filtros( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- se sanea en la función.
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	$extra = asr_sus_args_filtro( $filtro );

	if ( ! $ids ) {
		asr_sus_volver( 'suscriptores', 'nada', 0, $extra );
	}
	if ( ! $conf ) {
		// Sin confirmación explícita no se hace nada: se vuelve a pedir.
		wp_safe_redirect( asr_sus_url_panel( 'suscriptores', array_merge( $extra, array( 'confirmar' => $accion, 'ids' => implode( ',', $ids ) ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		exit;
	}

	$n = 0;
	if ( 'reenviar' === $accion ) {
		$no = 0;
		foreach ( $ids as $id ) {
			$sus = asr_sus_obtener_por_id( $id );
			if ( ! $sus || 'pendiente' !== $sus->estado ) {
				continue;
			}
			if ( $n >= ASR_SUS_TOPE_REENVIO ) {
				++$no;
				continue;
			}
			if ( 'ok' === asr_sus_reenviar_confirmacion( $sus ) ) {
				++$n;
			} else {
				++$no;
			}
		}
		if ( $no ) {
			asr_sus_volver( 'suscriptores', 'reenvio_pausa', $no, $extra );
		}
		asr_sus_volver( 'suscriptores', 'reenviado', $n, $extra );
	}

	foreach ( $ids as $id ) {
		$sus = asr_sus_obtener_por_id( $id );
		if ( ! $sus ) {
			continue;
		}
		if ( 'baja' === $accion ) {
			// Misma lógica que la baja de S4 (supresión y anonimización), sin correo.
			if ( asr_sus_dar_de_baja( $sus ) ) {
				++$n;
			}
		} else {
			asr_sus_borrar_suscriptor( $id );
			++$n;
		}
	}
	asr_sus_volver( 'suscriptores', 'baja' === $accion ? 'baja' : 'borrado', $n, $extra );
}

add_action( 'admin_post_asr_sus_alta_manual', 'asr_sus_admin_alta_manual' );

/**
 * Alta manual de un suscriptor activo: solo con «consentimiento verificado» y
 * su referencia, y si el correo no está en la lista de supresión.
 */
function asr_sus_admin_alta_manual(): void {
	asr_sus_exigir_permiso();
	check_admin_referer( 'asr_sus_alta_manual', 'asr_sus_nonce' );
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- comprobado arriba con check_admin_referer.
	$email  = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
	$idioma = asr_sus_idioma_valido( isset( $_POST['idioma'] ) ? sanitize_key( wp_unslash( $_POST['idioma'] ) ) : '' );
	$medio  = isset( $_POST['medio'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['medio'] ) ), 0, 190 ) : '';
	$ref    = isset( $_POST['referencia'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['referencia'] ) ), 0, 190 ) : '';
	$verif  = ! empty( $_POST['verificado'] );
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	if ( ! is_email( $email ) || strlen( $email ) > 190 || '' === $ref || ! $verif ) {
		asr_sus_volver( 'suscriptores', 'alta_dato' );
	}
	if ( asr_sus_esta_suprimido( $email ) ) {
		asr_sus_volver( 'suscriptores', 'alta_suprimido' );
	}
	if ( asr_sus_obtener_por_email( $email ) ) {
		asr_sus_volver( 'suscriptores', 'alta_existe' );
	}
	$ahora = current_time( 'mysql', true );
	$id    = asr_sus_insertar(
		array(
			'email'              => $email,
			'medio'              => $medio,
			'estado'             => 'activo',
			'idioma'             => $idioma,
			'fecha_alta'         => $ahora,
			'fecha_confirmacion' => $ahora,
			'texto_version'      => 'manual',
			'origen'             => 'manual',
			'consentimiento_ref' => $ref,
		)
	);
	asr_sus_volver( 'suscriptores', $id ? 'alta_ok' : 'alta_existe' );
}

/**
 * Pantalla de confirmación de baja, reenvío o borrado.
 *
 * @param string $accion Acción.
 * @param int[]  $ids    IDs.
 * @param array  $filtro Filtros activos.
 */
function asr_sus_pintar_confirmacion( string $accion, array $ids, array $filtro ): void {
	global $wpdb;
	$ids   = array_slice( $ids, 0, ASR_SUS_TOPE_MASA );
	$n     = count( $ids );
	$marca = implode( ',', array_fill( 0, $n, '%d' ) );
	// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- lista de %d generada arriba.
	$lista  = $n ? (array) $wpdb->get_col( $wpdb->prepare( 'SELECT email FROM ' . asr_sus_tabla() . " WHERE id IN ({$marca}) ORDER BY email LIMIT 10", ...$ids ) ) : array();
	$textos = array(
		'baja'     => array(
			/* translators: %d: número. */
			__( '¿Dar de baja a %d suscriptor(es)? Se guardará solo la huella en la lista de supresión y se borrarán sus datos.', 'asr-suscripcion' ),
			__( 'Dar de baja', 'asr-suscripcion' ),
		),
		'borrar'   => array(
			/* translators: %d: número. */
			__( '¿Borrar definitivamente a %d suscriptor(es) y sus registros de envío? No se puede deshacer.', 'asr-suscripcion' ),
			__( 'Borrar definitivamente', 'asr-suscripcion' ),
		),
		'reenviar' => array(
			/* translators: 1: número, 2: tope. */
			__( '¿Reenviar la confirmación a %1$d pendiente(s)? Se respeta la espera de 10 minutos entre correos y salen como mucho %2$d por vez.', 'asr-suscripcion' ),
			__( 'Reenviar confirmación', 'asr-suscripcion' ),
		),
	);
	if ( ! isset( $textos[ $accion ] ) || ! $n ) {
		echo '<p>' . esc_html__( 'No se ha seleccionado ningún suscriptor.', 'asr-suscripcion' ) . '</p>';
		return;
	}
	?>
	<div class="asr-sus-confirmar" role="alertdialog" aria-labelledby="asr-sus-conf-t">
		<h2 id="asr-sus-conf-t"><?php esc_html_e( 'Confirma la acción', 'asr-suscripcion' ); ?></h2>
		<p><?php echo esc_html( sprintf( $textos[ $accion ][0], $n, ASR_SUS_TOPE_REENVIO ) ); ?></p>
		<ul class="asr-sus-lista-corta">
			<?php foreach ( $lista as $email ) : ?>
				<li><?php echo esc_html( $email ); ?></li>
			<?php endforeach; ?>
			<?php if ( $n > count( $lista ) ) : ?>
				<li>…</li>
			<?php endif; ?>
		</ul>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="asr_sus_accion">
			<input type="hidden" name="accion" value="<?php echo esc_attr( $accion ); ?>">
			<input type="hidden" name="confirmado" value="1">
			<?php foreach ( $ids as $id ) : ?>
				<input type="hidden" name="ids[]" value="<?php echo esc_attr( (string) $id ); ?>">
			<?php endforeach; ?>
			<?php foreach ( asr_sus_args_filtro( $filtro ) as $k => $v ) : ?>
				<?php if ( '' !== $v ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $k ); ?>" value="<?php echo esc_attr( $v ); ?>">
				<?php endif; ?>
			<?php endforeach; ?>
			<?php wp_nonce_field( 'asr_sus_accion_' . $accion, 'asr_sus_nonce' ); ?>
			<?php submit_button( $textos[ $accion ][1], 'primary', 'submit', false ); ?>
			<a class="button" href="<?php echo esc_url( asr_sus_url_panel( 'suscriptores', asr_sus_args_filtro( $filtro ) ) ); ?>"><?php esc_html_e( 'Cancelar', 'asr-suscripcion' ); ?></a>
		</form>
	</div>
	<?php
}

/**
 * Pestaña Suscriptores.
 */
function asr_sus_pintar_suscriptores(): void {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- solo lectura: filtros y pantalla de confirmación (sin efecto).
	$filtro    = asr_sus_filtros( $_GET );
	$confirmar = isset( $_GET['confirmar'] ) ? sanitize_key( wp_unslash( $_GET['confirmar'] ) ) : '';
	$ids       = isset( $_GET['ids'] ) ? asr_sus_ids_enviados( explode( ',', sanitize_text_field( wp_unslash( $_GET['ids'] ) ) ) ) : array();
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	if ( '' !== $confirmar ) {
		asr_sus_pintar_confirmacion( $confirmar, $ids, $filtro );
		return;
	}

	asr_sus_cargar_lista();
	$lista = new Asr_Sus_Lista( $filtro );
	$lista->prepare_items();
	?>
	<form method="get">
		<input type="hidden" name="page" value="asr-suscripcion">
		<input type="hidden" name="tab" value="suscriptores">
		<?php $lista->search_box( __( 'Buscar por correo', 'asr-suscripcion' ), 'asr-sus-buscar' ); ?>
		<?php if ( '' !== $filtro['estado'] ) : ?>
			<input type="hidden" name="estado" value="<?php echo esc_attr( $filtro['estado'] ); ?>">
		<?php endif; ?>
		<?php if ( '' !== $filtro['idioma'] ) : ?>
			<input type="hidden" name="idioma" value="<?php echo esc_attr( $filtro['idioma'] ); ?>">
		<?php endif; ?>
	</form>
	<form method="post" action="<?php echo esc_url( asr_sus_url_panel( 'suscriptores', asr_sus_args_filtro( $filtro ) ) ); ?>">
		<?php $lista->display(); ?>
	</form>

	<hr>
	<h2><?php esc_html_e( 'Añadir un suscriptor a mano', 'asr-suscripcion' ); ?></h2>
	<p class="description"><?php esc_html_e( 'Solo si ya tienes su consentimiento verificado (por ejemplo, un correo guardado). Se añade como activo, con origen «manual». No se envía ningún correo.', 'asr-suscripcion' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="asr_sus_alta_manual">
		<?php wp_nonce_field( 'asr_sus_alta_manual', 'asr_sus_nonce' ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="asr-sus-m-email"><?php esc_html_e( 'Correo', 'asr-suscripcion' ); ?></label></th>
				<td><input class="regular-text" type="email" id="asr-sus-m-email" name="email" required maxlength="190"></td>
			</tr>
			<tr>
				<th scope="row"><label for="asr-sus-m-medio"><?php esc_html_e( 'Medio', 'asr-suscripcion' ); ?></label></th>
				<td><input class="regular-text" type="text" id="asr-sus-m-medio" name="medio" maxlength="190"></td>
			</tr>
			<tr>
				<th scope="row"><label for="asr-sus-m-idioma"><?php esc_html_e( 'Idioma', 'asr-suscripcion' ); ?></label></th>
				<td>
					<select id="asr-sus-m-idioma" name="idioma">
						<option value="es">ES</option>
						<option value="en">EN</option>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="asr-sus-m-ref"><?php esc_html_e( 'Referencia del consentimiento', 'asr-suscripcion' ); ?></label></th>
				<td>
					<input class="regular-text" type="text" id="asr-sus-m-ref" name="referencia" required maxlength="190" aria-describedby="asr-sus-m-ref-ayuda">
					<p class="description" id="asr-sus-m-ref-ayuda"><?php esc_html_e( 'Dónde y cuándo lo dio (p. ej. «correo del 12/12/2026»). Solo se ve en este panel.', 'asr-suscripcion' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Verificación', 'asr-suscripcion' ); ?></th>
				<td>
					<label><input type="checkbox" name="verificado" value="1" required> <?php esc_html_e( 'Consentimiento verificado', 'asr-suscripcion' ); ?></label>
				</td>
			</tr>
		</table>
		<?php submit_button( __( 'Añadir suscriptor activo', 'asr-suscripcion' ), 'secondary' ); ?>
	</form>

	<?php
	asr_sus_pintar_exportar( $filtro );
}
