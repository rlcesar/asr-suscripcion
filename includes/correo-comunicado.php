<?php
/**
 * Correo del comunicado: HTML multipart (HTML + texto plano) según el diseño
 * aprobado (cabecera con logos de ASR y Kumho, franja, foto destacada, texto
 * completo, botones y pie legal). Un wp_mail() por destinatario.
 *
 * @package Asr_Suscripcion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Idioma (`es`|`en`) de una entrada, según WPML (respaldo: `es`).
 *
 * @param int $post_id ID de la entrada.
 * @return string
 */
function asr_sus_idioma_de_entrada( int $post_id ): string {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro de WPML, no propio.
	$detalles = apply_filters( 'wpml_post_language_details', null, $post_id );
	return asr_sus_idioma_valido( is_array( $detalles ) ? ( $detalles['language_code'] ?? '' ) : '' );
}

/**
 * Fecha corta («6 jun 2026» / «6 Jun 2026») sin depender del paquete de idioma de WP.
 *
 * @param int    $ts     Marca de tiempo UTC.
 * @param string $idioma `es` o `en`.
 * @return string
 */
function asr_sus_fecha_corta( int $ts, string $idioma ): string {
	$es = array( 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic' );
	$en = array( 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec' );
	$f  = new DateTimeImmutable( '@' . $ts );
	$f  = $f->setTimezone( wp_timezone() );
	$m  = (int) $f->format( 'n' ) - 1;
	return $f->format( 'j' ) . ' ' . ( 'en' === $idioma ? $en[ $m ] : $es[ $m ] ) . ' ' . $f->format( 'Y' );
}

/**
 * Nombres de los términos de una taxonomía de la entrada.
 *
 * @param int    $post_id  ID.
 * @param string $taxonomia Taxonomía.
 * @return string[]
 */
function asr_sus_nombres_terminos( int $post_id, string $taxonomia ): array {
	$terminos = taxonomy_exists( $taxonomia ) ? get_the_terms( $post_id, $taxonomia ) : false;
	if ( ! is_array( $terminos ) ) {
		return array();
	}
	return array_values( array_map( static fn( WP_Term $t ): string => wp_specialchars_decode( $t->name ), $terminos ) );
}

/**
 * JPG de 1.200 px de ancho a partir de un adjunto (cacheado en uploads).
 *
 * @param int $adjunto ID del adjunto.
 * @return array{url:string, alt:string}|null
 */
function asr_sus_foto_jpg( int $adjunto ): ?array {
	$origen = get_attached_file( $adjunto );
	if ( ! $origen || ! is_file( $origen ) ) {
		return null;
	}
	$dir     = wp_upload_dir();
	$carpeta = $dir['basedir'] . '/asr-suscripcion';
	$destino = $carpeta . '/correo-' . $adjunto . '-' . substr( md5( $origen . filemtime( $origen ) ), 0, 8 ) . '.jpg';
	if ( ! is_file( $destino ) ) {
		wp_mkdir_p( $carpeta );
		$editor = wp_get_image_editor( $origen );
		if ( is_wp_error( $editor ) ) {
			return null;
		}
		$tam = $editor->get_size();
		if ( (int) $tam['width'] > 1200 ) {
			$editor->resize( 1200, null, false );
		}
		$editor->set_quality( 82 );
		$guardado = $editor->save( $destino, 'image/jpeg' );
		if ( is_wp_error( $guardado ) || ! is_file( $destino ) ) {
			return null;
		}
	}
	$alt = trim( (string) get_post_meta( $adjunto, '_wp_attachment_image_alt', true ) );
	return array(
		'url' => $dir['baseurl'] . '/asr-suscripcion/' . basename( $destino ),
		'alt' => '' !== $alt ? $alt : wp_strip_all_tags( get_the_title( $adjunto ) ),
	);
}

/**
 * Foto del correo: la destacada en JPG o la genérica de marca.
 *
 * @param int $post_id ID de la entrada.
 * @return array{url:string, alt:string}
 */
function asr_sus_foto_correo( int $post_id ): array {
	$adjunto = (int) get_post_thumbnail_id( $post_id );
	$foto    = $adjunto ? asr_sus_foto_jpg( $adjunto ) : null;
	if ( $foto ) {
		return $foto;
	}
	return array(
		'url' => ASR_SUS_PLUGIN_URL . 'assets/correo/correo-generica.jpg',
		'alt' => __( 'Kumho Motorsport Europe', 'asr-suscripcion' ),
	);
}

/**
 * Datos del correo de un comunicado (texto ya en el idioma activo).
 * Llamar dentro de asr_sus_en_idioma().
 *
 * @param WP_Post $post          Comunicado.
 * @param int     $suscriptor_id ID del suscriptor (0 en una prueba a una dirección sin alta).
 * @return array<string, mixed>
 */
function asr_sus_datos_correo( WP_Post $post, int $suscriptor_id ): array {
	$idioma  = asr_sus_idioma_actual();
	$titular = trim( wp_specialchars_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES ) );
	$pruebas = array_merge( asr_sus_nombres_terminos( $post->ID, 'asr_prueba' ), asr_sus_nombres_terminos( $post->ID, 'asr_campeonato' ) );
	$fecha   = asr_sus_fecha_corta( (int) get_post_timestamp( $post, 'date' ), $idioma );
	$cuerpo  = asr_sus_cuerpo_correo( $post );
	$perma   = (string) get_permalink( $post );
	$pol     = asr_sus_url_privacidad();
	if ( '' === $pol ) {
		$pol = (string) get_privacy_policy_url();
	}
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro de WPML, no propio.
	$inicio = (string) apply_filters( 'wpml_permalink', home_url( '/' ), asr_sus_idiomas()[ $idioma ]['wpml'] );

	return array(
		'idioma'      => $idioma,
		'titular'     => $titular,
		'meta'        => implode( ' · ', array_merge( array( $fecha ), $pruebas ) ),
		'preheader'   => $pruebas ? implode( ' · ', $pruebas ) : wp_html_excerpt( wp_strip_all_tags( $cuerpo['texto'] ), 110, '…' ),
		'foto'        => asr_sus_foto_correo( $post->ID ),
		'cuerpo_html' => $cuerpo['html'],
		'cuerpo_txt'  => $cuerpo['texto'],
		'url_inicio'  => $inicio,
		'url_web'     => $perma,
		'url_galeria' => has_block( 'asr/galeria', $post ) ? $perma . '#galeria' : '',
		'url_baja'    => asr_sus_url_baja( $suscriptor_id ),
		'url_pol'     => $pol,
		'responsable' => asr_sus_responsable_linea(),
	);
}

/**
 * Botón con tabla (se ve igual en Outlook de escritorio).
 *
 * @param string $url       Destino.
 * @param string $texto     Etiqueta.
 * @param bool   $principal Relleno rojo (true) o de contorno (false).
 * @return string
 */
function asr_sus_html_boton( string $url, string $texto, bool $principal ): string {
	$f = ASR_SUS_FUENTE;
	if ( $principal ) {
		return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate"><tr><td align="center" class="btn" bgcolor="#b01a20" style="background-color:#b01a20;border:2px solid #b01a20;padding:0"><a href="' . esc_url( $url ) . '" style="display:block;padding:14px 28px;font-family:' . $f . ';font-size:16px;line-height:20px;font-weight:700;color:#ffffff;text-decoration:none">' . esc_html( $texto ) . '</a></td></tr></table>';
	}
	return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate"><tr><td align="center" class="btn2" style="border:2px solid #111111;padding:0"><a href="' . esc_url( $url ) . '" class="t-i" style="display:block;padding:12px 24px;font-family:' . $f . ';font-size:16px;line-height:20px;font-weight:700;color:#111111;text-decoration:none">' . esc_html( $texto ) . '</a></td></tr></table>';
}

/**
 * Separador vertical.
 *
 * @param int $alto Píxeles.
 * @return string
 */
function asr_sus_html_espacio( int $alto ): string {
	return '<div style="height:' . $alto . 'px;line-height:' . $alto . 'px;font-size:1px">&nbsp;</div>';
}

/**
 * CSS del correo (modo oscuro y móvil), común a todos los correos con diseño.
 *
 * @return string
 */
function asr_sus_css_correo(): string {
	return '@media (prefers-color-scheme: dark){.bg-o{background-color:#0b0b0c!important}.bg-c{background-color:#141517!important}.t-i{color:#eceded!important}.t-2{color:#d4d5d8!important}.t-l{color:#ff6a6f!important}.t-p{color:#b6b9be!important}.btn{background-color:#d8232a!important;border-color:#d8232a!important}.btn2{border-color:#eceded!important}}'
		. '@media (max-width:480px){.px{padding-left:20px!important;padding-right:20px!important}.logo-asr{width:64px!important;height:33px!important}.logo-kumho{width:104px!important;height:14px!important}.h1{font-size:28px!important;line-height:30px!important}}';
}

/**
 * Filas de cabecera del correo: logos de ASR y Kumho sobre fondo oscuro y franja.
 *
 * @param string $url_inicio URL a la que enlazan los logos.
 * @return string
 */
function asr_sus_html_cabecera_correo( string $url_inicio ): string {
	$f   = ASR_SUS_FUENTE;
	$img = ASR_SUS_PLUGIN_URL . 'assets/correo/';

	$lg_asr = '<a href="' . esc_url( $url_inicio ) . '" style="color:#ffffff;text-decoration:none"><img src="' . esc_url( $img . 'correo-logo-asr.png' ) . '" width="80" height="41" class="logo-asr" alt="' . esc_attr__( 'ASR Tyres & Motorsport', 'asr-suscripcion' ) . '" style="display:block;border:0;width:80px;height:41px;background-color:#0b0b0c;color:#ffffff;font-family:' . $f . ';font-size:14px;line-height:18px;font-weight:700"></a>';
	$lg_kum = '<a href="' . esc_url( $url_inicio ) . '" style="color:#ffffff;text-decoration:none"><img src="' . esc_url( $img . 'correo-logo-kumho.png' ) . '" width="130" height="18" class="logo-kumho" alt="Kumho" style="display:block;border:0;width:130px;height:18px;background-color:#0b0b0c;color:#ffffff;font-family:' . $f . ';font-size:14px;line-height:18px;font-weight:700"></a>';

	return '<tr><td class="px" bgcolor="#0b0b0c" style="background-color:#0b0b0c;padding:20px 36px 18px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td align="left" valign="middle">' . $lg_asr . '</td><td align="right" valign="middle">' . $lg_kum . '</td></tr></table></td></tr>'
		. '<tr><td class="bg-c" bgcolor="#ffffff" style="background-color:#ffffff;padding:0;line-height:0;font-size:0"><img src="' . esc_url( $img . 'correo-franja.png' ) . '" width="600" height="32" alt="" style="display:block;border:0;width:100%;max-width:600px;height:auto"></td></tr>';
}

/**
 * HTML del correo de comunicado.
 *
 * @param array<string, mixed> $d Datos de asr_sus_datos_correo().
 * @return string
 */
function asr_sus_html_comunicado( array $d ): string {
	$f = ASR_SUS_FUENTE;
	$t = ASR_SUS_FUENTE_TITULAR;

	$botones = '';
	if ( '' !== $d['url_galeria'] ) {
		$botones .= asr_sus_html_boton( $d['url_galeria'], __( 'Ver la galería', 'asr-suscripcion' ), true ) . asr_sus_html_espacio( 14 );
	}
	$botones .= asr_sus_html_boton( $d['url_web'], __( 'Leer el comunicado en la web', 'asr-suscripcion' ), '' === $d['url_galeria'] );

	$meta = '' !== $d['meta'] ? '<p class="t-l" style="margin:0 0 10px;font-family:' . $f . ';font-size:13px;line-height:19px;font-weight:700;letter-spacing:.4px;text-transform:uppercase;color:#b01a20">' . esc_html( $d['meta'] ) . '</p>' : '';

	$cuerpo = '' !== $d['cuerpo_html'] ? asr_sus_html_espacio( 14 ) . $d['cuerpo_html'] : '';

	$pol = '' !== $d['url_pol']
		? '<a href="' . esc_url( $d['url_pol'] ) . '" class="t-l" style="color:#b01a20;text-decoration:underline">' . esc_html__( 'Política de privacidad', 'asr-suscripcion' ) . '</a>'
		: esc_html__( 'Política de privacidad', 'asr-suscripcion' );

	$pie = esc_html__( 'Recibes este correo porque te suscribiste a los comunicados de Kumho Motorsport Europe.', 'asr-suscripcion' )
		. ( '' !== $d['responsable'] ? '<br>' . esc_html( sprintf( /* translators: %s: responsable del tratamiento. */ __( 'Responsable del tratamiento: %s.', 'asr-suscripcion' ), $d['responsable'] ) ) : '' )
		. '<br><a href="' . esc_url( $d['url_baja'] ) . '" class="t-l" style="color:#b01a20;text-decoration:underline">' . esc_html__( 'Darme de baja', 'asr-suscripcion' ) . '</a> &middot; ' . $pol
		. '<br>' . esc_html__( '¿Prefieres recibirlos en otro idioma? Responde a este correo.', 'asr-suscripcion' );

	return '<!doctype html><html lang="' . esc_attr( $d['idioma'] ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light dark"><meta name="supported-color-schemes" content="light dark"><title>' . esc_html( $d['titular'] ) . '</title><style>' . asr_sus_css_correo() . ( isset( $d['correccion'] ) ? asr_sus_css_aviso_correccion() : '' ) . '</style></head>'
		. '<body class="bg-o" style="margin:0;padding:0;background-color:#f3f2ef"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="bg-o" bgcolor="#f3f2ef" style="background-color:#f3f2ef"><tr><td align="center" style="padding:0">'
		. '<div style="display:none;max-height:0;overflow:hidden;font-size:1px;line-height:1px;color:#f3f2ef">' . esc_html( $d['preheader'] ) . '</div>'
		. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;width:100%">'
		. asr_sus_html_cabecera_correo( $d['url_inicio'] )
		. '<tr><td class="bg-c" bgcolor="#ffffff" style="background-color:#ffffff;padding:0"><img src="' . esc_url( $d['foto']['url'] ) . '" width="600" alt="' . esc_attr( $d['foto']['alt'] ) . '" style="display:block;width:100%;max-width:600px;height:auto;border:0;background-color:#0b0b0c;color:#ffffff;font-family:' . $f . ';font-size:14px">'
		. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td class="px" style="padding:36px 36px">' . ( isset( $d['correccion'] ) ? asr_sus_html_aviso_correccion( $d['correccion'] ) : '' ) . $meta
		. '<h1 class="t-i h1" style="font-family:' . $t . ';font-weight:900;text-transform:uppercase;letter-spacing:.5px;color:#111111;margin:0;font-size:36px;line-height:38px">' . esc_html( $d['titular'] ) . '</h1>'
		. $cuerpo . asr_sus_html_espacio( 14 ) . $botones . '</td></tr></table></td></tr>'
		. '<tr><td class="px t-p" style="padding:20px 36px 28px;font-family:' . $f . ';font-size:13px;line-height:20px;color:#4a4d54">' . $pie . '</td></tr>'
		. '</table></td></tr></table></body></html>';
}

/**
 * Versión de texto plano del correo.
 *
 * @param array<string, mixed> $d Datos de asr_sus_datos_correo().
 * @return string
 */
function asr_sus_texto_comunicado( array $d ): string {
	$l   = array();
	$l[] = 'KUMHO MOTORSPORT EUROPE';
	$l[] = '';
	if ( isset( $d['correccion'] ) ) {
		$l[] = asr_sus_texto_aviso_correccion( $d['correccion'] );
		$l[] = '';
	}
	if ( '' !== $d['meta'] ) {
		$l[] = $d['meta'];
	}
	$l[] = mb_strtoupper( $d['titular'] );
	$l[] = '';
	if ( '' !== $d['cuerpo_txt'] ) {
		$l[] = $d['cuerpo_txt'];
		$l[] = '';
	}
	if ( '' !== $d['url_galeria'] ) {
		$l[] = __( 'Ver la galería', 'asr-suscripcion' ) . ': ' . $d['url_galeria'];
	}
	$l[] = __( 'Leer el comunicado en la web', 'asr-suscripcion' ) . ': ' . $d['url_web'];
	$l[] = '';
	$l[] = '--';
	$l[] = __( 'Recibes este correo porque te suscribiste a los comunicados de Kumho Motorsport Europe.', 'asr-suscripcion' );
	if ( '' !== $d['responsable'] ) {
		/* translators: %s: responsable del tratamiento. */
		$l[] = sprintf( __( 'Responsable del tratamiento: %s.', 'asr-suscripcion' ), $d['responsable'] );
	}
	$l[] = __( 'Darme de baja', 'asr-suscripcion' ) . ': ' . $d['url_baja'];
	if ( '' !== $d['url_pol'] ) {
		$l[] = __( 'Política de privacidad', 'asr-suscripcion' ) . ': ' . $d['url_pol'];
	}
	$l[] = __( '¿Prefieres recibirlos en otro idioma? Responde a este correo.', 'asr-suscripcion' );
	return implode( "\n", $l ) . "\n";
}

/**
 * Cabeceras del comunicado (HTML, remitente, Reply-To y baja en un clic).
 *
 * @param string $url_baja URL de baja.
 * @return string[]
 */
function asr_sus_cabeceras_comunicado( string $url_baja ): array {
	$cabeceras = array( 'Content-Type: text/html; charset=UTF-8' );
	$email     = sanitize_email( asr_sus_ajuste( 'remitente_email' ) );
	if ( is_email( $email ) ) {
		$nombre      = trim( str_replace( array( "\r", "\n", '"', '<', '>' ), '', asr_sus_ajuste( 'remitente_nombre' ) ) );
		$cabeceras[] = '' !== $nombre ? sprintf( 'From: "%s" <%s>', $nombre, $email ) : 'From: ' . $email;
		$cabeceras[] = 'Reply-To: ' . $email;
	}
	$cabeceras[] = 'List-Unsubscribe: <' . esc_url_raw( $url_baja ) . '>';
	$cabeceras[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
	return $cabeceras;
}

/**
 * Construye asunto, HTML, texto y cabeceras del comunicado en el idioma dado.
 *
 * @param WP_Post           $post          Comunicado.
 * @param string            $idioma        `es` o `en`.
 * @param int               $suscriptor_id ID del suscriptor (0 si no hay alta).
 * @param object|array|null $correccion Fila de la corrección (null = envío original; no cambia nada).
 * @return array{asunto:string, html:string, texto:string, cabeceras:string[]}
 */
function asr_sus_construir_comunicado( WP_Post $post, string $idioma, int $suscriptor_id, $correccion = null ): array {
	return asr_sus_en_idioma(
		$idioma,
		static function () use ( $post, $suscriptor_id, $correccion, $idioma ): array {
			$d = asr_sus_datos_correo( $post, $suscriptor_id );
			if ( null !== $correccion ) {
				$d['correccion'] = asr_sus_datos_aviso_correccion( (object) (array) $correccion, $idioma );
				$resumen         = trim( (string) preg_replace( '/\s+/u', ' ', $d['correccion']['nota'] ) );
				$d['preheader']  = mb_strlen( $resumen ) > 110 ? mb_substr( $resumen, 0, 110 ) . '…' : $resumen;
			}
			return array(
				'asunto'    => null !== $correccion ? asr_sus_asunto_correccion( $d['titular'] ) : str_replace( array( "\r", "\n" ), ' ', $d['titular'] ),
				'html'      => asr_sus_html_comunicado( $d ),
				'texto'     => asr_sus_texto_comunicado( $d ),
				'cabeceras' => asr_sus_cabeceras_comunicado( $d['url_baja'] ),
			);
		}
	);
}

/**
 * Envía un comunicado a una dirección (HTML + texto plano).
 *
 * @param WP_Post           $post          Comunicado.
 * @param string            $email         Destinatario.
 * @param string            $idioma        `es` o `en`.
 * @param int               $suscriptor_id ID del suscriptor (0 si no hay alta).
 * @param string            $error         Salida: motivo del fallo, sin el email.
 * @param object|array|null $correccion Fila de la corrección (null = envío original).
 * @return bool
 */
function asr_sus_enviar_comunicado( WP_Post $post, string $email, string $idioma, int $suscriptor_id, string &$error = '', $correccion = null ): bool {
	$c = asr_sus_construir_comunicado( $post, $idioma, $suscriptor_id, $correccion );

	$alterno = static function ( $phpmailer ) use ( $c ): void {
		$phpmailer->AltBody = $c['texto'];// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- propiedad de PHPMailer.
	};
	$fallo   = static function ( $e ) use ( &$error, $email ): void {
		$error = $e instanceof WP_Error ? str_ireplace( $email, '[email]', $e->get_error_message() ) : 'wp_mail';
	};
	// PHPMailer propio (cabecera de baja sin codificar); wp_mail usa el global si ya es un PHPMailer.
	require_once ASR_SUS_PLUGIN_DIR . 'includes/class-asr-sus-phpmailer.php';
	global $phpmailer;
	$previo    = $phpmailer;
	$phpmailer = new Asr_Sus_PHPMailer( true ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- se restaura en finally.
	add_action( 'phpmailer_init', $alterno );
	add_action( 'wp_mail_failed', $fallo );
	try {
		$ok = wp_mail( $email, $c['asunto'], $c['html'], $c['cabeceras'] );
	} finally {
		remove_action( 'phpmailer_init', $alterno );
		remove_action( 'wp_mail_failed', $fallo );
		$phpmailer = $previo; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}
	if ( ! $ok && '' === $error ) {
		$error = 'wp_mail';
	}
	return (bool) $ok;
}

/**
 * Fecha del aviso de corrección según el idioma (sin depender del paquete de idioma de WP).
 *
 * @param int    $ts     Marca de tiempo UTC.
 * @param string $idioma `es` o `en`.
 * @return string `16/12/2026` o `16 December 2026`.
 */
function asr_sus_fecha_aviso_correccion( int $ts, string $idioma ): string {
	$f = ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( wp_timezone() );
	if ( 'en' === $idioma ) {
		$meses = array( 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December' );
		return $f->format( 'j' ) . ' ' . $meses[ (int) $f->format( 'n' ) - 1 ] . ' ' . $f->format( 'Y' );
	}
	return $f->format( 'd/m/Y' );
}

/**
 * Datos del aviso de una corrección (texto ya en el idioma activo, SIN escapar:
 * cada salida escapa la suya). Llamar dentro de asr_sus_en_idioma().
 *
 * @param object $corr   Fila de la corrección (nota, cambios, fecha_creacion).
 * @param string $idioma `es` o `en`.
 * @return array{titulo:string, intro:string, nota:string, cambios:string, etiqueta_cambios:string}
 */
function asr_sus_datos_aviso_correccion( object $corr, string $idioma ): array {
	$ts     = (int) strtotime( (string) ( $corr->fecha_creacion ?? '' ) . ' UTC' );
	$fecha  = asr_sus_fecha_aviso_correccion( $ts > 0 ? $ts : time(), $idioma );
	$limpio = static fn( $v ): string => trim( str_replace( "\r", '', (string) wp_check_invalid_utf8( (string) $v, true ) ) );
	return array(
		/* translators: %s: fecha de la corrección. */
		'titulo'           => sprintf( __( 'Corrección del %s', 'asr-suscripcion' ), $fecha ),
		'intro'            => __( 'Este comunicado se ha corregido. Te enviamos la versión actualizada.', 'asr-suscripcion' ),
		'nota'             => $limpio( $corr->nota ?? '' ),
		'cambios'          => $limpio( $corr->cambios ?? '' ),
		'etiqueta_cambios' => __( 'Qué ha cambiado', 'asr-suscripcion' ),
	);
}

/**
 * CSS extra del aviso de corrección (modo oscuro), solo en correos de corrección.
 *
 * @return string
 */
function asr_sus_css_aviso_correccion(): string {
	return '@media (prefers-color-scheme: dark){.bg-av{background-color:#2a1819!important}.bd-av{border-left-color:#ff6a6f!important}}';
}

/**
 * Aviso destacado de corrección (tabla, sin imágenes). Todo escapado; la nota
 * y los cambios son texto libre: `esc_html` y después `nl2br`.
 *
 * @param array<string, string> $a Datos de asr_sus_datos_aviso_correccion().
 * @return string
 */
function asr_sus_html_aviso_correccion( array $a ): string {
	$f      = ASR_SUS_FUENTE;
	$cambio = '' !== $a['cambios']
		? '<p class="t-i" style="margin:14px 0 4px;font-family:' . $f . ';font-size:13px;line-height:19px;font-weight:700;letter-spacing:.4px;text-transform:uppercase;color:#111111">' . esc_html( $a['etiqueta_cambios'] ) . '</p>'
		. '<p class="t-2" style="margin:0;font-family:' . $f . ';font-size:16px;line-height:24px;color:#2b2d31">' . nl2br( esc_html( $a['cambios'] ), false ) . '</p>'
		: '';
	return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 24px"><tr><td class="bd-av bg-av" bgcolor="#fbeeee" style="background-color:#fbeeee;border-left:6px solid #b01a20;padding:16px 18px">'
		. '<p class="t-l" style="margin:0 0 8px;font-family:' . $f . ';font-size:13px;line-height:19px;font-weight:700;letter-spacing:.4px;text-transform:uppercase;color:#b01a20">' . esc_html( $a['titulo'] ) . '</p>'
		. '<p class="t-i" style="margin:0 0 10px;font-family:' . $f . ';font-size:16px;line-height:24px;font-weight:700;color:#111111">' . esc_html( $a['intro'] ) . '</p>'
		. '<p class="t-2" style="margin:0;font-family:' . $f . ';font-size:16px;line-height:24px;color:#2b2d31">' . nl2br( esc_html( $a['nota'] ), false ) . '</p>'
		. $cambio
		. '</td></tr></table>';
}

/**
 * Aviso de corrección en texto plano, entre líneas separadoras.
 *
 * @param array<string, string> $a Datos de asr_sus_datos_aviso_correccion().
 * @return string
 */
function asr_sus_texto_aviso_correccion( array $a ): string {
	$l   = array();
	$l[] = '==========';
	$l[] = mb_strtoupper( $a['titulo'] );
	$l[] = $a['intro'];
	$l[] = '';
	// `sanitize_textarea_field` deja `<` suelto como `&lt;`: en texto plano se decodifica
	// (el HTML sigue escapado). Las etiquetas HTML ya se eliminaron al sanear.
	$l[] = html_entity_decode( $a['nota'], ENT_QUOTES, 'UTF-8' );
	if ( '' !== $a['cambios'] ) {
		$l[] = '';
		$l[] = mb_strtoupper( $a['etiqueta_cambios'] ) . ':';
		$l[] = html_entity_decode( $a['cambios'], ENT_QUOTES, 'UTF-8' );
	}
	$l[] = '==========';
	return implode( "\n", $l );
}
