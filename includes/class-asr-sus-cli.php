<?php
/**
 * Comandos WP-CLI: `wp asr suscripcion enviar-prueba` y `wp asr suscripcion cola`.
 *
 * @package Asr_Suscripcion
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) ) {
	exit;
}

/**
 * Envío de comunicados por correo (S3).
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
		$prox = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(proximo_intento) FROM ' . asr_sus_tabla_envios() . " WHERE comunicado_id = %d AND estado = 'pendiente'", $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $prox ) {
			WP_CLI::log( 'Próximo reintento: ' . $prox . ' UTC' );
		}
		$sig = wp_next_scheduled( 'asr_sus_procesar_cola' );
		if ( $sig ) {
			WP_CLI::log( 'Próximo lote: ' . wp_date( 'Y-m-d H:i:s', $sig ) );
		}
	}
}

WP_CLI::add_command( 'asr suscripcion', 'Asr_Sus_Cli' );
