<?php
/**
 * Comandos WP-CLI: `wp asr suscripcion enviar-prueba`, `cola`, `importar` y las
 * correcciones (`correcciones`, `corregir`, `cancelar-correccion`).
 *
 * @package Asr_Suscripcion
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) ) {
	exit;
}

/**
 * Envío de comunicados por correo (S3) e importación de la lista (S4).
 */
class Asr_Sus_Cli {

	/**
	 * Envía UN correo de comunicado a una dirección, sin tocar la cola.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : ID del comunicado (entrada).
	 *
	 * <email>
	 * : Dirección de destino.
	 *
	 * [--idioma=<idioma>]
	 * : es|en. Por defecto, el idioma de la entrada.
	 *
	 * [--correccion=<revision>]
	 * : Envía el correo de esa corrección (ya creada) en lugar del original. Un solo correo, sin cola; no crea nada.
	 *
	 * @subcommand enviar-prueba
	 *
	 * @param array<int, string>    $args  Argumentos.
	 * @param array<string, string> $assoc Opciones.
	 */
	public function enviar_prueba( array $args, array $assoc ): void {
		$post  = get_post( (int) $args[0] );
		$email = sanitize_email( $args[1] );
		if ( ! $post || 'post' !== $post->post_type ) {
			WP_CLI::error( 'El ID no es una entrada.' );
		}
		if ( ! is_email( $email ) ) {
			WP_CLI::error( 'Dirección no válida.' );
		}
		$idioma = asr_sus_idioma_valido( $assoc['idioma'] ?? asr_sus_idioma_de_entrada( $post->ID ) );
		$sus    = asr_sus_obtener_por_email( $email );
		$error  = '';
		$corr   = null;
		if ( isset( $assoc['correccion'] ) ) {
			$corr = asr_sus_correccion_de( $post->ID, absint( $assoc['correccion'] ) );
			if ( ! $corr ) {
				WP_CLI::error( 'No existe esa corrección.' );
			}
		}
		if ( asr_sus_enviar_comunicado( $post, $email, $idioma, $sus ? (int) $sus->id : 0, $error, $corr ) ) {
			WP_CLI::success( sprintf( 'Prueba enviada (idioma %s).', $idioma ) );
		} else {
			WP_CLI::error( 'Fallo al enviar: ' . $error );
		}
	}

	/**
	 * Estado de la cola de un comunicado.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : ID del comunicado.
	 *
	 * [--revision=<n>]
	 * : Revisión a mostrar: 0 (por defecto) = envío original; n = corrección n.
	 *
	 * [--simular]
	 * : No envía ni encola: muestra los destinatarios por idioma (direcciones enmascaradas).
	 *
	 * @param array<int, string>    $args  Argumentos.
	 * @param array<string, string> $assoc Opciones.
	 */
	public function cola( array $args, array $assoc ): void {
		global $wpdb;
		$post_id = (int) $args[0];
		$post    = get_post( $post_id );
		if ( ! $post ) {
			WP_CLI::error( 'No existe la entrada.' );
		}
		$idioma   = asr_sus_idioma_de_entrada( $post_id );
		$estado   = (string) get_post_meta( $post_id, 'asr_sus_estado_envio', true );
		$ts       = (int) get_post_meta( $post_id, 'asr_sus_envio_ts', true );
		$revision = isset( $assoc['revision'] ) ? absint( $assoc['revision'] ) : 0;
		WP_CLI::log( sprintf( 'Entrada %d (%s), idioma %s, estado de envío del original: %s', $post_id, $post->post_status, $idioma, '' !== $estado ? $estado : '(sin decidir)' ) );
		WP_CLI::log( 0 === $revision ? 'Cola mostrada: revisión 0 (envío original). Usa --revision=<n> para una corrección.' : sprintf( 'Cola mostrada: revisión %d (corrección).', $revision ) );
		if ( $ts ) {
			WP_CLI::log( 'Envío programado: ' . wp_date( 'Y-m-d H:i:s', $ts ) );
		}
		$lote = asr_sus_ajustes_lote();
		WP_CLI::log( sprintf( 'Lote: %d correos, pausa %d min.', $lote['tamano'], (int) ( $lote['pausa'] / MINUTE_IN_SECONDS ) ) );

		if ( isset( $assoc['simular'] ) ) {
			$filas = array();
			foreach ( array_keys( asr_sus_idiomas() ) as $i ) {
				$filas[] = array(
					'lista'     => $i,
					'activos'   => asr_sus_contar_activos( $i ),
					'recibiria' => $i === $idioma ? 'sí' : 'no',
				);
			}
			WP_CLI\Utils\format_items( 'table', $filas, array( 'lista', 'activos', 'recibiria' ) );
			return;
		}
		$cola = $this->recuento_revision( $post_id, $revision );
		if ( ! $cola ) {
			WP_CLI::log( 'Cola vacía.' );
			return;
		}
		$filas = array();
		foreach ( $cola as $e => $n ) {
			$filas[] = array(
				'estado' => $e,
				'n'      => $n,
			);
		}
		WP_CLI\Utils\format_items( 'table', $filas, array( 'estado', 'n' ) );
		$prox = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(proximo_intento) FROM ' . asr_sus_tabla_envios() . " WHERE comunicado_id = %d AND revision = %d AND estado = 'pendiente'", $post_id, $revision ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $prox ) {
			WP_CLI::log( 'Próximo reintento: ' . $prox . ' UTC' );
		}
		$sig = wp_next_scheduled( 'asr_sus_procesar_cola' );
		if ( $sig ) {
			WP_CLI::log( 'Próximo lote: ' . wp_date( 'Y-m-d H:i:s', $sig ) );
		}
	}

	/**
	 * Recuento de la cola de UNA revisión por estado.
	 *
	 * @param int $post_id  ID del comunicado.
	 * @param int $revision Revisión (0 = original).
	 * @return array<string, int>
	 */
	private function recuento_revision( int $post_id, int $revision ): array {
		global $wpdb;
		$r = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT estado, COUNT(*) AS n FROM ' . asr_sus_tabla_envios() . ' WHERE comunicado_id = %d AND revision = %d GROUP BY estado', $post_id, $revision ) ) as $fila ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$r[ $fila->estado ] = (int) $fila->n;
		}
		return $r;
	}

	/**
	 * Lista las correcciones de un comunicado (sin emails ni textos completos).
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : ID del comunicado.
	 *
	 * @param array<int, string>    $args  Argumentos.
	 * @param array<string, string> $assoc Opciones.
	 */
	public function correcciones( array $args, array $assoc ): void {
		global $wpdb;
		unset( $assoc );
		$post_id = (int) $args[0];
		if ( ! get_post( $post_id ) ) {
			WP_CLI::error( 'No existe la entrada.' );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$corrs = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . asr_sus_tabla_correcciones() . ' WHERE comunicado_id = %d ORDER BY revision', $post_id ) );
		if ( ! $corrs ) {
			WP_CLI::log( 'Sin correcciones.' );
			return;
		}
		$filas = array();
		foreach ( $corrs as $c ) {
			$q       = $this->recuento_revision( $post_id, (int) $c->revision );
			$filas[] = array(
				'id'            => (int) $c->id,
				'revision'      => (int) $c->revision,
				'estado'        => $c->estado,
				'creada'        => $c->fecha_creacion,
				'autor_id'      => (int) $c->autor_id,
				'destinatarios' => (int) $c->destinatarios,
				'pendientes'    => ( $q['pendiente'] ?? 0 ) + ( $q['enviando'] ?? 0 ),
				'enviados'      => $q['enviado'] ?? 0,
				'errores'       => $q['error'] ?? 0,
				'omitidos'      => $q['omitido'] ?? 0,
				'nota'          => mb_substr( preg_replace( '/\s+/u', ' ', (string) $c->nota ), 0, 40 ),
			);
		}
		WP_CLI\Utils\format_items( 'table', $filas, array_keys( $filas[0] ) );
	}

	/**
	 * Usuario autor de una acción de corrección: exige `--user` de WP-CLI.
	 *
	 * @return int
	 */
	private function usuario_autor(): int {
		$uid = get_current_user_id();
		if ( $uid < 1 ) {
			WP_CLI::error( 'Indica el usuario autor con --user=<id|login> (necesita permiso para publicar y editar esa entrada).' );
		}
		return $uid;
	}

	/**
	 * Crea y programa una corrección con las MISMAS reglas que la pantalla del admin.
	 *
	 * Simulación por defecto: valida todo (requisitos, destinatarios, una abierta
	 * a la vez, textos) y muestra el recuento y el asunto sin escribir nada. Con
	 * `--yes` crea la corrección (el envío empieza a los 10 min y se puede cancelar
	 * con `cancelar-correccion`). Exige `--user` con permiso; desde la 2.ª
	 * corrección o con más de 50 destinatarios exige `--destinatarios=<N>`.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : ID del comunicado.
	 *
	 * --nota=<texto>
	 * : Nota para los lectores (20-600 caracteres, solo texto).
	 *
	 * [--cambios=<texto>]
	 * : Qué ha cambiado (opcional, máx. 600).
	 *
	 * [--destinatarios=<N>]
	 * : Confirmación reforzada: el nº exacto de destinatarios mostrado en la simulación.
	 *
	 * [--yes]
	 * : Confirma y crea la corrección.
	 *
	 * @param array<int, string>    $args  Argumentos.
	 * @param array<string, string> $assoc Opciones.
	 */
	public function corregir( array $args, array $assoc ): void {
		$uid     = $this->usuario_autor();
		$post_id = (int) $args[0];
		$post    = get_post( $post_id );
		if ( ! $post || 'post' !== $post->post_type ) {
			WP_CLI::error( 'El ID no es una entrada.' );
		}
		$puede = asr_sus_puede_corregir( $post_id, $uid );
		if ( is_wp_error( $puede ) ) {
			WP_CLI::error( $puede->get_error_message() );
		}
		$textos = asr_sus_validar_textos_correccion( (string) ( $assoc['nota'] ?? '' ), (string) ( $assoc['cambios'] ?? '' ) );
		if ( is_wp_error( $textos ) ) {
			WP_CLI::error( $textos->get_error_message() );
		}
		$dest     = asr_sus_destinatarios_correccion( $post_id );
		$refuerzo = asr_sus_correccion_requiere_confirmacion( $post_id, $dest );
		$idioma   = asr_sus_idioma_de_entrada( $post_id );
		WP_CLI::log( sprintf( 'Entrada %d, idioma %s. Asunto: %s', $post_id, $idioma, asr_sus_asunto_correccion( get_the_title( $post ) ) ) );
		$en_curso = 'enviando' === get_post_meta( $post_id, 'asr_sus_estado_envio', true );
		WP_CLI::log( sprintf( 'Destinatarios: %d (quienes recibieron el original%s y siguen suscritos).', $dest, $en_curso ? ' ANTES de la última edición' : '' ) );
		if ( $en_curso ) {
			WP_CLI::log( 'El envío original sigue en curso: quien aún no lo ha recibido lo recibirá ya corregido y NO recibirá esta corrección.' );
		}
		if ( ! isset( $assoc['yes'] ) ) {
			WP_CLI::log( 'SIMULACIÓN: no se ha creado nada. Repite con --yes' . ( $refuerzo ? ' --destinatarios=' . $dest : '' ) . ' para programar el envío (empieza a los 10 min).' );
			return;
		}
		if ( $refuerzo && trim( (string) ( $assoc['destinatarios'] ?? '' ) ) !== (string) $dest ) {
			WP_CLI::error( sprintf( 'Confirmación reforzada: añade --destinatarios=%d.', $dest ) );
		}
		$id = asr_sus_crear_correccion( $post_id, $textos['nota'], $textos['cambios'], $uid );
		if ( is_wp_error( $id ) ) {
			WP_CLI::error( $id->get_error_message() );
		}
		WP_CLI::success( sprintf( 'Corrección %d programada (envío en unos 10 min). Cancelar: wp asr suscripcion cancelar-correccion %d --user=%d', $id, $id, $uid ) );
	}

	/**
	 * Cancela una corrección programada o en curso (mismas reglas que el admin).
	 *
	 * ## OPTIONS
	 *
	 * <correccion_id>
	 * : ID de la corrección (columna `id` de `correcciones`).
	 *
	 * [--yes]
	 * : Confirma la cancelación; sin él solo muestra qué se cancelaría.
	 *
	 * @subcommand cancelar-correccion
	 *
	 * @param array<int, string>    $args  Argumentos.
	 * @param array<string, string> $assoc Opciones.
	 */
	public function cancelar_correccion( array $args, array $assoc ): void {
		$uid  = $this->usuario_autor();
		$corr = asr_sus_obtener_correccion( absint( $args[0] ) );
		if ( ! $corr || ! asr_sus_puede_gestionar_correccion( (int) $corr->comunicado_id, $uid ) ) {
			WP_CLI::error( 'No existe esa corrección o no tienes permiso.' );
		}
		WP_CLI::log( sprintf( 'Corrección %d (entrada %d, revisión %d), estado: %s.', (int) $corr->id, (int) $corr->comunicado_id, (int) $corr->revision, $corr->estado ) );
		if ( ! isset( $assoc['yes'] ) ) {
			WP_CLI::log( 'SIMULACIÓN: no se ha cancelado nada. Repite con --yes.' );
			return;
		}
		if ( asr_sus_cancelar_correccion( (int) $corr->id ) ) {
			WP_CLI::success( 'Corrección cancelada.' );
		} else {
			WP_CLI::error( 'Ya no se podía cancelar.' );
		}
	}

	/**
	 * Importa una lista de destinatarios de un CSV (`email[,idioma[,medio]]`).
	 *
	 * Simulación por defecto: cuenta lo que se cargaría (nuevos, duplicados,
	 * inválidos, ya existentes, suprimidos y por idioma) sin imprimir emails
	 * completos. Con `--ejecutar` los carga como `activo` (versión de texto
	 * `importado`, idioma `es` por defecto) y NUNCA envía correos.
	 *
	 * ## OPTIONS
	 *
	 * <archivo>
	 * : Ruta del CSV.
	 *
	 * [--ejecutar]
	 * : Carga de verdad. Exige `--origen=importado`, `--consentimiento` y un volcado previo de hoy (`asr-pre-importar-*.sql` en `app/sql/`).
	 *
	 * [--origen=<origen>]
	 * : Debe ser `importado`.
	 *
	 * [--consentimiento=<referencia>]
	 * : Referencia textual de dónde consta el consentimiento (sin datos personales).
	 *
	 * [--detalle]
	 * : Muestra hasta 10 excluidos por motivo, con la dirección enmascarada.
	 *
	 * @param array<int, string>    $args  Argumentos.
	 * @param array<string, string> $assoc Opciones.
	 */
	public function importar( array $args, array $assoc ): void {
		$ejecutar = isset( $assoc['ejecutar'] );
		$origen   = (string) ( $assoc['origen'] ?? '' );
		$ref      = trim( sanitize_text_field( (string) ( $assoc['consentimiento'] ?? '' ) ) );
		if ( $ejecutar ) {
			if ( 'importado' !== $origen ) {
				WP_CLI::error( '--ejecutar exige --origen=importado.' );
			}
			if ( mb_strlen( $ref ) < 10 || mb_strlen( $ref ) > 190 ) {
				WP_CLI::error( '--ejecutar exige --consentimiento="<referencia de dónde consta el consentimiento>" (10–190 caracteres).' );
			}
			$volcado = $this->volcado_importar();
			if ( '' === $volcado ) {
				WP_CLI::error( 'Falta el volcado previo: crea hoy un archivo asr-pre-importar-*.sql en app/sql/ (wp db export).' );
			}
			WP_CLI::log( 'Volcado previo: ' . basename( $volcado ) );
		}

		$res = $this->clasificar_csv( (string) $args[0] );

		WP_CLI::log( $ejecutar ? 'EJECUCIÓN' : 'SIMULACIÓN (no se carga nada)' );
		WP_CLI::log( 'Separador detectado: ' . $res['separador'] );
		foreach ( $res['motivos'] as $motivo => $cuantas ) {
			WP_CLI::warning( sprintf( '%d filas rechazadas por %s (%s).', $cuantas, $motivo, 'saneado' === $motivo ? 'el saneado cambia el valor, p. ej. separador mezclado en la celda' : 'no es una dirección válida' ) );
		}
		$filas = array();
		foreach ( array( 'nuevos', 'existentes', 'suprimidos', 'duplicados', 'invalidos' ) as $clave ) {
			$filas[] = array(
				'motivo' => $clave,
				'n'      => count( $res[ $clave ] ),
			);
		}
		WP_CLI\Utils\format_items( 'table', $filas, array( 'motivo', 'n' ) );
		$por_idioma = array(
			'es' => 0,
			'en' => 0,
		);
		foreach ( $res['nuevos'] as $fila ) {
			++$por_idioma[ $fila['idioma'] ];
		}
		WP_CLI::log( sprintf( 'Nuevos por idioma: es=%d, en=%d', $por_idioma['es'], $por_idioma['en'] ) );
		if ( $res['idioma_defecto'] ) {
			WP_CLI::log( sprintf( '%d filas sin idioma reconocido: se usa es.', $res['idioma_defecto'] ) );
		}
		if ( isset( $assoc['detalle'] ) ) {
			foreach ( array( 'suprimidos', 'existentes', 'duplicados', 'invalidos' ) as $clave ) {
				foreach ( array_slice( $res[ $clave ], 0, 10 ) as $fila ) {
					WP_CLI::log( sprintf( '  %s: %s', $clave, asr_sus_enmascarar( $fila['email'] ) ) );
				}
			}
		}

		if ( ! $ejecutar ) {
			WP_CLI::success( 'Simulación terminada. Para cargar: --ejecutar --origen=importado --consentimiento="…" con volcado previo.' );
			return;
		}

		$ahora    = current_time( 'mysql', true );
		$cargados = 0;
		$carrera  = 0;
		foreach ( $res['nuevos'] as $fila ) {
			$id = asr_sus_insertar(
				array(
					'email'              => $fila['email'],
					'medio'              => $fila['medio'],
					'estado'             => 'activo',
					'idioma'             => $fila['idioma'],
					'fecha_alta'         => $ahora,
					'fecha_confirmacion' => $ahora,
					'texto_version'      => 'importado',
					'origen'             => 'importado',
					'consentimiento_ref' => $ref,
				)
			);
			if ( $id ) {
				++$cargados;
			} else {
				++$carrera;
			}
		}
		WP_CLI::success( sprintf( 'Cargados %d como activos (origen importado). Omitidos por carrera: %d. No se ha enviado ningún correo.', $cargados, $carrera ) );
	}

	/**
	 * Ruta del volcado `asr-pre-importar-*.sql` de hoy en `app/sql/`, o cadena vacía.
	 *
	 * @return string
	 */
	private function volcado_importar(): string {
		$dir   = dirname( untrailingslashit( ABSPATH ) ) . '/sql/';
		$hoy   = wp_date( 'Y-m-d' );
		$mejor = '';
		foreach ( (array) glob( $dir . 'asr-pre-importar-*.sql' ) as $f ) {
			if ( is_file( $f ) && filesize( $f ) > 0 && wp_date( 'Y-m-d', (int) filemtime( $f ) ) === $hoy && $this->volcado_valido( $f ) ) {
				$mejor = $f;
			}
		}
		return $mejor;
	}

	/**
	 * Comprueba que el volcado parece un volcado de la BD (contiene CREATE TABLE o asr_sus_).
	 *
	 * @param string $ruta Ruta del .sql.
	 * @return bool
	 */
	private function volcado_valido( string $ruta ): bool {
		$gestor = fopen( $ruta, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- lectura local desde WP-CLI.
		if ( ! $gestor ) {
			return false;
		}
		$cola = '';
		$ok   = false;
		while ( ! feof( $gestor ) ) {
			$trozo = fread( $gestor, 1048576 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- idem.
			if ( false === $trozo || '' === $trozo ) {
				break;
			}
			$bloque = $cola . $trozo;
			if ( false !== stripos( $bloque, 'CREATE TABLE' ) || false !== strpos( $bloque, 'asr_sus_' ) ) {
				$ok = true;
				break;
			}
			$cola = substr( $bloque, -20 );
		}
		fclose( $gestor ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- idem.
		return $ok;
	}

	/**
	 * Lee el CSV y clasifica cada fila (sin escribir nada).
	 *
	 * @param string $ruta Ruta del CSV.
	 * @return array{separador?:string, motivos?:array<string,int>, nuevos:array<int,array<string,string>>, existentes:array<int,array<string,string>>, suprimidos:array<int,array<string,string>>, duplicados:array<int,array<string,string>>, invalidos:array<int,array<string,string>>, idioma_defecto:int}
	 */
	private function clasificar_csv( string $ruta ): array {
		if ( ! is_file( $ruta ) || ! is_readable( $ruta ) || filesize( $ruta ) > 5 * MB_IN_BYTES ) {
			WP_CLI::error( 'No se puede leer el CSV (¿existe y pesa menos de 5 MB?).' );
		}
		$gestor = fopen( $ruta, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- lectura local desde WP-CLI.
		if ( ! $gestor ) {
			WP_CLI::error( 'No se puede abrir el CSV.' );
		}
		$res = array(
			'nuevos'         => array(),
			'existentes'     => array(),
			'suprimidos'     => array(),
			'duplicados'     => array(),
			'invalidos'      => array(),
			'idioma_defecto' => 0,
		);
		// Separador: el más frecuente en la primera línea (coma, punto y coma o tabulador; Excel en español usa `;`).
		$primera = (string) fgets( $gestor );
		rewind( $gestor );
		$primera = preg_replace( '/^\xEF\xBB\xBF/', '', $primera );
		$cuenta  = array(
			','  => substr_count( (string) $primera, ',' ),
			';'  => substr_count( (string) $primera, ';' ),
			"\t" => substr_count( (string) $primera, "\t" ),
		);
		arsort( $cuenta );
		$sep              = (string) array_key_first( $cuenta );
		$sep              = 0 === $cuenta[ $sep ] ? ',' : $sep;
		$res['separador'] = "\t" === $sep ? 'tabulador' : $sep;
		$res['motivos']   = array();
		$vistos           = array();
		$n                = 0;
		while ( true ) {
			$celdas = fgetcsv( $gestor, 2000, $sep, '"', '' );
			if ( false === $celdas ) {
				break;
			}
			++$n;
			$crudo = trim( preg_replace( '/^\xEF\xBB\xBF/', '', (string) ( $celdas[0] ?? '' ) ) );
			if ( 1 === $n && false === strpos( $crudo, '@' ) ) {
				continue; // Cabecera.
			}
			if ( '' === $crudo && 1 === count( $celdas ) ) {
				continue; // Línea vacía.
			}
			// Se valida el valor CRUDO: si sanear lo cambia (p. ej. `a@b.test;en`), la fila es inválida.
			$motivo = '';
			if ( ! is_email( $crudo ) || strlen( $crudo ) > 190 ) {
				$motivo = 'formato';
			} elseif ( sanitize_email( $crudo ) !== $crudo ) {
				$motivo = 'saneado';
			}
			$email  = '' === $motivo ? strtolower( $crudo ) : '';
			$idioma = strtolower( trim( (string) ( $celdas[1] ?? '' ) ) );
			$medio  = mb_substr( sanitize_text_field( (string) ( $celdas[2] ?? '' ) ), 0, 120 );
			$fila   = array(
				'email'  => '' !== $email ? $email : $crudo,
				'motivo' => $motivo,
				'idioma' => 'en' === $idioma ? 'en' : 'es',
				'medio'  => $medio,
			);
			if ( '' !== $motivo ) {
				$res['invalidos'][]        = $fila;
				$res['motivos'][ $motivo ] = ( $res['motivos'][ $motivo ] ?? 0 ) + 1;
			} elseif ( isset( $vistos[ $email ] ) ) {
				$res['duplicados'][] = $fila;
			} elseif ( asr_sus_esta_suprimido( $email ) ) {
				$vistos[ $email ]    = true;
				$res['suprimidos'][] = $fila;
			} else {
				$vistos[ $email ] = true;
				$previo           = asr_sus_obtener_por_email( $email );
				if ( $previo && 'baja' === $previo->estado ) {
					$res['suprimidos'][] = $fila; // En baja con ventana pendiente: también excluido.
				} elseif ( $previo ) {
					$res['existentes'][] = $fila;
				} else {
					if ( ! in_array( $idioma, array( 'es', 'en' ), true ) ) {
						++$res['idioma_defecto'];
					}
					$res['nuevos'][] = $fila;
				}
			}
		}
		fclose( $gestor ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- idem.
		return $res;
	}
}

WP_CLI::add_command( 'asr suscripcion', 'Asr_Sus_Cli' );
