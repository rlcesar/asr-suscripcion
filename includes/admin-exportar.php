<?php
/**
 * Exportación CSV de suscriptores (S5): `admin-post.php` con nonce y
 * `manage_options`, filtros por estado e idioma, sin la huella de supresión ni
 * la referencia de consentimiento, y con las celdas neutralizadas contra la
 * inyección de fórmulas. Deja un registro mínimo (quién y cuándo, sin datos
 * personales de suscriptores).
 *
 * @package Asr_Suscripcion
 */

// Consultas directas a tablas propias: no hay API del núcleo para ellas.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ASR_SUS_LOG_EXPORT_MAX = 50;

/**
 * Neutraliza una celda: si empieza por = + - @ tab o CR (o salto de línea), se
 * antepone una comilla simple para que la hoja de cálculo no la evalúe.
 *
 * @param string $valor Valor.
 * @return string
 */
function asr_sus_celda_csv( string $valor ): string {
	if ( '' !== $valor && false !== strpos( "=+-@\t\r\n", $valor[0] ) ) {
		return "'" . $valor;
	}
	return $valor;
}

/**
 * Registra una exportación (usuario, fecha, filas y filtros; sin datos de suscriptores).
 *
 * @param int                                                $filas  Filas exportadas.
 * @param array{estado:string, idioma:string, buscar:string} $filtro Filtros.
 */
function asr_sus_registrar_exportacion( int $filas, array $filtro ): void {
	$log   = get_option( 'asr_sus_log_export', array() );
	$log   = is_array( $log ) ? $log : array();
	$log[] = array(
		'u' => get_current_user_id(),
		't' => time(),
		'n' => $filas,
		'e' => $filtro['estado'],
		'i' => $filtro['idioma'],
	);
	update_option( 'asr_sus_log_export', array_slice( $log, -ASR_SUS_LOG_EXPORT_MAX ), false );
}

add_action( 'admin_post_asr_sus_exportar', 'asr_sus_admin_exportar' );

/**
 * Descarga el CSV de suscriptores.
 */
function asr_sus_admin_exportar(): void {
	global $wpdb;
	asr_sus_exigir_permiso();
	check_admin_referer( 'asr_sus_exportar', 'asr_sus_nonce' );
	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- comprobado arriba; se sanea en la función.
	$filtro           = asr_sus_filtros( $_POST );
	$filtro['buscar'] = '';
	$where            = asr_sus_where( $filtro );

	// Se registra antes de emitir: si se corta la descarga, queda constancia igualmente.
	$esperadas = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . asr_sus_tabla() . " WHERE {$where}" );
	asr_sus_registrar_exportacion( $esperadas, $filtro );
	ignore_user_abort( true );
	set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- exportaciones grandes, ya por bloques de 1000.

	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="suscriptores-' . gmdate( 'Ymd-His' ) . '.csv"' );
	header( 'X-Content-Type-Options: nosniff' );

	$salida = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- flujo de salida, no un archivo.
	fwrite( $salida, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- BOM para Excel.
	$cabecera = array( 'email', 'medio', 'idioma', 'estado', 'origen', 'fecha_alta', 'fecha_confirmacion', 'fecha_baja', 'texto_version' );
	fputcsv( $salida, $cabecera, ',', '"', '' );

	$leidas = 0;
	$ultimo = 0;
	do {
		$filas = (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, email, medio, idioma, estado, origen, fecha_alta, fecha_confirmacion, fecha_baja, texto_version FROM ' . asr_sus_tabla() . " WHERE {$where} AND id > %d ORDER BY id LIMIT 1000", $ultimo )
		);
		foreach ( $filas as $fila ) {
			$ultimo = (int) $fila->id;
			$celdas = array();
			foreach ( $cabecera as $columna ) {
				$celdas[] = asr_sus_celda_csv( (string) $fila->$columna );
			}
			fputcsv( $salida, $celdas, ',', '"', '' );
		}
		$leidas = count( $filas );
	} while ( 1000 === $leidas );
	fclose( $salida ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- flujo de salida.

	exit;
}

/**
 * Bloque de exportación de la pestaña Suscriptores (con los filtros activos) y
 * las últimas exportaciones registradas.
 *
 * @param array{estado:string, idioma:string, buscar:string} $filtro Filtros activos.
 */
function asr_sus_pintar_exportar( array $filtro ): void {
	$log = get_option( 'asr_sus_log_export', array() );
	$log = is_array( $log ) ? array_slice( array_reverse( $log ), 0, 5 ) : array();
	?>
	<hr>
	<h2><?php esc_html_e( 'Exportar a CSV', 'asr-suscripcion' ); ?></h2>
	<p class="description"><?php esc_html_e( 'Exporta con el estado y el idioma elegidos. No incluye la referencia del consentimiento. Cada exportación queda registrada (quién y cuándo).', 'asr-suscripcion' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="asr_sus_exportar">
		<?php wp_nonce_field( 'asr_sus_exportar', 'asr_sus_nonce' ); ?>
		<label for="asr-sus-x-estado"><?php esc_html_e( 'Estado', 'asr-suscripcion' ); ?></label>
		<select id="asr-sus-x-estado" name="estado">
			<option value=""><?php esc_html_e( 'Todos', 'asr-suscripcion' ); ?></option>
			<?php foreach ( asr_sus_estados_texto() as $k => $t ) : ?>
				<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $filtro['estado'], $k ); ?>><?php echo esc_html( $t ); ?></option>
			<?php endforeach; ?>
		</select>
		<label for="asr-sus-x-idioma"><?php esc_html_e( 'Idioma', 'asr-suscripcion' ); ?></label>
		<select id="asr-sus-x-idioma" name="idioma">
			<option value=""><?php esc_html_e( 'Todos', 'asr-suscripcion' ); ?></option>
			<option value="es" <?php selected( $filtro['idioma'], 'es' ); ?>>ES</option>
			<option value="en" <?php selected( $filtro['idioma'], 'en' ); ?>>EN</option>
		</select>
		<?php submit_button( __( 'Descargar CSV', 'asr-suscripcion' ), 'secondary', 'submit', false ); ?>
	</form>
	<?php if ( $log ) : ?>
		<h3><?php esc_html_e( 'Últimas exportaciones', 'asr-suscripcion' ); ?></h3>
		<ul>
			<?php foreach ( $log as $e ) : ?>
				<?php $u = get_userdata( (int) ( $e['u'] ?? 0 ) ); ?>
				<li>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: fecha, 2: usuario, 3: número de filas. */
							__( '%1$s — %2$s (%3$d filas)', 'asr-suscripcion' ),
							wp_date( 'd/m/Y H:i', (int) ( $e['t'] ?? 0 ) ),
							$u ? $u->user_login : '#' . (int) ( $e['u'] ?? 0 ),
							(int) ( $e['n'] ?? 0 )
						)
					);
					?>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
	<?php
}
