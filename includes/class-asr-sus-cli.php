<?php
/**
 * Comandos WP-CLI: `wp asr suscripcion enviar-prueba`, `cola` e `importar`.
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
		if ( asr_sus_enviar_comunicado( $post, $email, $idioma, $sus ? (int) $sus->id : 0, $error ) ) {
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
		$idioma = asr_sus_idioma_de_entrada( $post_id );
		$estado = (string) get_post_meta( $post_id, 'asr_sus_estado_envio', true );
		$ts     = (int) get_post_meta( $post_id, 'asr_sus_envio_ts', true );
		WP_CLI::log( sprintf( 'Entrada %d (%s), idioma %s, estado de envío: %s', $post_id, $post->post_status, $idioma, '' !== $estado ? $estado : '(sin decidir)' ) );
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
		$cola = asr_sus_recuento_cola( $post_id );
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
		$prox = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(proximo_intento) FROM ' . asr_sus_tabla_envios() . " WHERE comunicado_id = %d AND revision = 0 AND estado = 'pendiente'", $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $prox ) {
			WP_CLI::log( 'Próximo reintento: ' . $prox . ' UTC' );
		}
		$sig = wp_next_scheduled( 'asr_sus_procesar_cola' );
		if ( $sig ) {
			WP_CLI::log( 'Próximo lote: ' . wp_date( 'Y-m-d H:i:s', $sig ) );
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
