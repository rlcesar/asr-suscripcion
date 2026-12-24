<?php
/**
 * Imagen de los correos (Hito I, I6): JPG de 1.200 px generado desde el
 * original y guardado junto a él como `<nombre>-correo.jpg`. Se registra en una
 * meta propia del adjunto, así que regenerar las miniaturas no la pierde.
 *
 * @package Asr_Suscripcion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ASR_SUS_IMAGEN_META  = '_asr_sus_imagen_correo';
const ASR_SUS_IMAGEN_ANCHO = 1200;
const ASR_SUS_IMAGEN_PESO  = 204800; // 200 KB.

/**
 * Ruta del archivo subido (o, si falta, la del archivo principal).
 *
 * @param int $adjunto ID del adjunto.
 * @return string Ruta existente o cadena vacía.
 */
function asr_sus_imagen_origen( int $adjunto ): string {
	foreach ( array( wp_get_original_image_path( $adjunto ), get_attached_file( $adjunto ) ) as $ruta ) {
		if ( $ruta && is_file( $ruta ) ) {
			return wp_normalize_path( $ruta );
		}
	}
	return '';
}

/**
 * Guarda el JPG del correo, bajando la calidad (y como último recurso el
 * ancho) hasta que no pase de ASR_SUS_IMAGEN_PESO.
 *
 * Mientras guarda, anula la conversión a WebP (Outlook de escritorio no la
 * pinta) y fija la calidad; los filtros se retiran al terminar.
 *
 * @param string $origen  Ruta del original.
 * @param string $destino Ruta final del JPG.
 * @return bool
 */
function asr_sus_imagen_guardar( string $origen, string $destino ): bool {
	$editor = wp_get_image_editor( $origen );
	if ( is_wp_error( $editor ) ) {
		return false;
	}
	$editor->maybe_exif_rotate();

	$calidad    = 80;
	$como_jpg   = static function ( $formatos ) {
		unset( $formatos['image/jpeg'] );
		return $formatos;
	};
	$la_calidad = static function () use ( &$calidad ): int {
		return $calidad;
	};
	add_filter( 'image_editor_output_format', $como_jpg, PHP_INT_MAX );
	add_filter( 'wp_editor_set_quality', $la_calidad, PHP_INT_MAX );
	add_filter( 'jpeg_quality', $la_calidad, PHP_INT_MAX );

	// Temporal + rename: otro proceso nunca ve un archivo a medias.
	$temporal = dirname( $destino ) . '/' . wp_basename( $destino, '.jpg' ) . '-' . wp_generate_password( 6, false ) . '.jpg';
	$hecho    = false;
	try {
		foreach ( array( ASR_SUS_IMAGEN_ANCHO, 1000 ) as $ancho ) {
			if ( (int) $editor->get_size()['width'] > $ancho && is_wp_error( $editor->resize( $ancho, null, false ) ) ) {
				break;
			}
			foreach ( array( 80, 72, 65, 58 ) as $calidad ) {
				$editor->set_quality( $calidad );
				$guardado = $editor->save( $temporal, 'image/jpeg' );
				if ( is_wp_error( $guardado ) || 'image/jpeg' !== $guardado['mime-type'] ) {
					break 2;
				}
				clearstatcache( true, $temporal );
				$hecho = true;
				if ( filesize( $temporal ) <= ASR_SUS_IMAGEN_PESO ) {
					break 2;
				}
			}
		}
	} finally {
		remove_filter( 'image_editor_output_format', $como_jpg, PHP_INT_MAX );
		remove_filter( 'wp_editor_set_quality', $la_calidad, PHP_INT_MAX );
		remove_filter( 'jpeg_quality', $la_calidad, PHP_INT_MAX );
	}

	$hecho = $hecho && rename( $temporal, $destino ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- cambio atómico dentro de uploads.
	if ( is_file( $temporal ) ) {
		wp_delete_file( $temporal );
	}
	return $hecho;
}

/**
 * URL del JPG de correo de un adjunto; lo genera si falta o si cambió el original.
 *
 * @param int $adjunto ID del adjunto.
 * @return string URL absoluta o cadena vacía si no se puede generar.
 */
function asr_sus_imagen_correo( int $adjunto ): string {
	$origen = asr_sus_imagen_origen( $adjunto );
	$dir    = wp_upload_dir();
	$base   = trailingslashit( wp_normalize_path( $dir['basedir'] ) );
	if ( '' === $origen || ! str_starts_with( $origen, $base ) ) {
		return '';
	}
	$huella = substr( $origen, strlen( $base ) ) . '|' . filesize( $origen );
	$meta   = get_post_meta( $adjunto, ASR_SUS_IMAGEN_META, true );
	$actual = is_array( $meta ) ? (string) ( $meta['archivo'] ?? '' ) : '';

	if ( '' === $actual || ( $meta['origen'] ?? '' ) !== $huella || ! is_file( $base . $actual ) ) {
		if ( '' === $actual || dirname( $base . $actual ) !== dirname( $origen ) ) {
			$nombre  = dirname( $origen ) . '/' . pathinfo( $origen, PATHINFO_FILENAME ) . '-correo';
			$destino = $nombre . '.jpg';
			// Nunca se pisa un archivo ajeno (p. ej. `foto.jpg` y `foto.png` en la misma carpeta).
			if ( file_exists( $destino ) ) {
				$destino = $nombre . '-' . $adjunto . '.jpg';
			}
			$actual = substr( $destino, strlen( $base ) );
		}
		// Un solo intento por hora y archivo: se marca antes, así un fallo (o un
		// fatal de memoria o tiempo) no se repite con cada destinatario.
		$intento = 'asr_sus_img_' . md5( $adjunto . '|' . $huella );
		if ( get_transient( $intento ) ) {
			return '';
		}
		set_transient( $intento, 1, HOUR_IN_SECONDS );
		if ( ! asr_sus_imagen_guardar( $origen, $base . $actual ) ) {
			return '';
		}
		delete_transient( $intento );
		update_post_meta(
			$adjunto,
			ASR_SUS_IMAGEN_META,
			wp_slash(
				array(
					'archivo' => $actual,
					'origen'  => $huella,
				)
			)
		);
	}
	return trailingslashit( $dir['baseurl'] ) . implode( '/', array_map( 'rawurlencode', explode( '/', $actual ) ) );
}

add_action( 'delete_attachment', 'asr_sus_imagen_borrar' );

/**
 * Al borrar un adjunto, borra su JPG de correo.
 *
 * @param int $adjunto ID del adjunto.
 */
function asr_sus_imagen_borrar( int $adjunto ): void {
	$meta = get_post_meta( $adjunto, ASR_SUS_IMAGEN_META, true );
	if ( is_array( $meta ) && ! empty( $meta['archivo'] ) ) {
		$dir = wp_upload_dir();
		wp_delete_file_from_directory( trailingslashit( $dir['basedir'] ) . $meta['archivo'], $dir['basedir'] );
	}
}
