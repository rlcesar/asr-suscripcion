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
 * Nombres de los términos de una taxonomía de la entrada (en inglés, el de
 * `asr_nombre_en` si lo tiene, como en la web).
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
	$ingles = 'en' === asr_sus_idioma_actual();
	return array_values(
		array_map(
			static function ( WP_Term $t ) use ( $ingles ): string {
				$en = $ingles ? trim( (string) get_term_meta( $t->term_id, 'asr_nombre_en', true ) ) : '';
				return wp_specialchars_decode( '' !== $en ? $en : $t->name );
			},
			$terminos
		)
	);
}

/**
 * Foto del correo: la destacada en JPG o la genérica de marca. El texto
 * alternativo es el título del comunicado.
 *
 * @param int $post_id ID de la entrada.
 * @return array{url:string, alt:string}
 */
function asr_sus_foto_correo( int $post_id ): array {
	$adjunto = (int) get_post_thumbnail_id( $post_id );
	$url     = $adjunto ? asr_sus_imagen_correo( $adjunto ) : '';
	return array(
		'url' => '' !== $url ? $url : ASR_SUS_PLUGIN_URL . 'assets/correo/correo-generica.jpg',
		'alt' => trim( wp_specialchars_decode( wp_strip_all_tags( get_the_title( $post_id ) ), ENT_QUOTES ) ),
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
	$pruebas = array_merge( asr_sus_nombres_terminos( $post->ID, 'asr_campeonato' ), asr_sus_nombres_terminos( $post->ID, 'asr_prueba' ) );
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
		'contexto'    => implode( ' · ', $pruebas ),
		'fecha'       => $fecha,
		// Título logrado y ficha: de asr-nucleo, sin depender de él.
		'logro'       => function_exists( 'asr_comunicado_titulo_logrado' ) ? (string) asr_comunicado_titulo_logrado( $post->ID ) : '',
		'ficha'       => function_exists( 'asr_ficha_filas' ) ? (array) asr_ficha_filas( $post->ID ) : array(),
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
 * Barra superior: «Campeonato · Prueba» a la izquierda y la fecha a la derecha.
 *
 * @param string $contexto Campeonato y prueba (puede ir vacío).
 * @param string $fecha    Fecha corta.
 * @return string
 */
function asr_sus_html_barra( string $contexto, string $fecha ): string {
	$e = 'font-family:' . ASR_SUS_FUENTE_ETIQUETA . ';font-size:12px;line-height:18px;letter-spacing:1.5px;text-transform:uppercase';
	return '<tr><td class="px" style="border-top:1px solid #26282c;padding:14px 28px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
		. ( '' !== $contexto ? '<td valign="top" style="' . $e . ';color:#ff3b41;font-weight:600;padding-right:12px">' . esc_html( $contexto ) . '</td>' : '' )
		. '<td align="right" valign="top" style="' . $e . ';color:#b6b9be;white-space:nowrap">' . esc_html( $fecha ) . '</td></tr></table></td></tr>';
}

/**
 * Etiqueta inclinada del título conseguido. El corte va con degradado; donde no
 * se admite (Outlook) queda un rectángulo rojo.
 *
 * @param string $texto Título logrado.
 * @return string
 */
function asr_sus_html_etiqueta( string $texto ): string {
	return '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td class="ft" bgcolor="#d8232a" style="background-color:#d8232a;background-image:linear-gradient(115deg,#d8232a calc(100% - 13px),#141517 calc(100% - 13px));padding:5px 26px 5px 12px;font-family:' . ASR_SUS_FUENTE_TITULAR . ';font-weight:800;font-size:17px;line-height:20px;text-transform:uppercase;color:#ffffff">' . esc_html( $texto ) . '</td></tr></table>'
		. asr_sus_html_espacio( 14 );
}

/**
 * Ficha de la prueba (mismas filas que el bloque `asr/ficha` de la web).
 *
 * @param array<int, array{0:string, 1:string}> $filas Etiqueta y valor, sin escapar.
 * @return string Vacío si no hay filas.
 */
function asr_sus_html_ficha( array $filas ): string {
	if ( ! $filas ) {
		return '';
	}
	$e  = 'font-family:' . ASR_SUS_FUENTE_ETIQUETA . ';font-size:12px;line-height:18px;letter-spacing:1.5px;text-transform:uppercase';
	$tr = '';
	foreach ( $filas as $fila ) {
		$tr .= '<tr><td valign="top" style="border-top:1px solid #26282c;padding:11px 0;' . $e . ';color:#9a9ea6">' . esc_html( $fila[0] ) . '</td>'
			. '<td class="ft" align="right" valign="top" style="border-top:1px solid #26282c;padding:11px 0 11px 12px;font-family:' . ASR_SUS_FUENTE_TITULAR . ';font-weight:800;font-size:19px;line-height:20px;text-transform:uppercase;color:#eceded">' . esc_html( $fila[1] ) . '</td></tr>';
	}
	return asr_sus_html_espacio( 8 )
		. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#141517" style="background-color:#141517;border-top:3px solid #d8232a"><tr><td style="padding:16px 20px 8px">'
		. '<p style="margin:0 0 12px;' . $e . ';font-weight:600;color:#ff3b41">' . esc_html__( 'Ficha', 'asr-suscripcion' ) . '</p>'
		. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . $tr . '</table></td></tr></table>';
}

/**
 * Botones a la izquierda, centrados en su hueco, y ficha (375 px, como en la
 * web) a la derecha. `dir="rtl"` deja la ficha primera en el HTML para que en
 * móvil, al apilarse, quede encima.
 *
 * @param string $ficha   HTML de la ficha (vacío si no hay).
 * @param string $botones HTML de los botones.
 * @return string
 */
function asr_sus_html_ficha_botones( string $ficha, string $botones ): string {
	$botones = '<!--[if mso]><table role="presentation" width="300" align="center" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]--><div style="max-width:300px;margin:0 auto">' . $botones . '</div><!--[if mso]></td></tr></table><![endif]-->';
	if ( '' === $ficha ) {
		return $botones;
	}
	return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" dir="rtl"><tr>'
		. '<td class="col" dir="ltr" width="375" valign="middle" align="left" style="width:375px">' . $ficha . '</td>'
		. '<td class="col hueco" dir="ltr" valign="middle" align="center" style="padding-right:24px">' . $botones . '</td>'
		. '</tr></table>';
}

/**
 * HTML del correo de comunicado.
 *
 * @param array<string, mixed> $d Datos de asr_sus_datos_correo().
 * @return string
 */
function asr_sus_html_comunicado( array $d ): string {
	$botones = '';
	if ( '' !== $d['url_galeria'] ) {
		$botones .= asr_sus_html_espacio( 12 ) . asr_sus_html_boton( $d['url_galeria'], __( 'Ver la galería', 'asr-suscripcion' ), true );
	}
	$botones .= asr_sus_html_espacio( 12 ) . asr_sus_html_boton( $d['url_web'], __( 'Ver en la web', 'asr-suscripcion' ), '' === $d['url_galeria'] );

	$pol = '' !== $d['url_pol']
		? asr_sus_html_enlace_pie( $d['url_pol'], __( 'Política de privacidad', 'asr-suscripcion' ) )
		: esc_html__( 'Política de privacidad', 'asr-suscripcion' );

	$pie = esc_html__( 'Recibes este correo porque te suscribiste a los comunicados de Kumho Motorsport Europe.', 'asr-suscripcion' )
		. ( '' !== $d['responsable'] ? '<br>' . esc_html( sprintf( /* translators: %s: responsable del tratamiento. */ __( 'Responsable del tratamiento: %s.', 'asr-suscripcion' ), $d['responsable'] ) ) : '' )
		. '<br>' . asr_sus_html_enlace_pie( $d['url_baja'], __( 'Darme de baja', 'asr-suscripcion' ) ) . ' &middot; ' . $pol
		. '<br>' . esc_html__( '¿Prefieres recibirlos en otro idioma? Responde a este correo.', 'asr-suscripcion' );

	$tarjeta = '<tr><td style="padding:0;line-height:0;font-size:0"><a href="' . esc_url( '' !== $d['url_galeria'] ? $d['url_galeria'] : $d['url_web'] ) . '" style="color:#ffffff;text-decoration:none"><img src="' . esc_url( $d['foto']['url'] ) . '" width="994" alt="' . esc_attr( $d['foto']['alt'] ) . '" style="display:block;width:100%;height:auto;border:0;background-color:#0b0b0c;color:#ffffff;font-family:' . ASR_SUS_FUENTE . ';font-size:14px;line-height:20px"></a></td></tr>'
		. '<tr><td style="padding:20px 22px 24px">'
		. ( isset( $d['correccion'] ) ? asr_sus_html_aviso_correccion( $d['correccion'] ) : '' )
		. ( '' !== $d['logro'] ? asr_sus_html_etiqueta( $d['logro'] ) : '' )
		. asr_sus_html_titular( $d['titular'] )
		. '</td></tr>';

	$filas = asr_sus_html_barra( $d['contexto'], $d['fecha'] )
		. asr_sus_html_tarjeta( $tarjeta )
		. '<tr><td class="px" style="padding:28px 28px 0">' . $d['cuerpo_html'] . asr_sus_html_ficha_botones( asr_sus_html_ficha( $d['ficha'] ), $botones ) . '</td></tr>';

	return asr_sus_html_documento( $d['idioma'], $d['titular'], $d['preheader'], $d['url_inicio'], $filas, $pie );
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
	$l[] = implode( ' · ', array_filter( array( $d['contexto'], $d['fecha'] ) ) );
	if ( '' !== $d['logro'] ) {
		$l[] = mb_strtoupper( $d['logro'] );
	}
	$l[] = mb_strtoupper( $d['titular'] );
	$l[] = '';
	if ( '' !== $d['cuerpo_txt'] ) {
		$l[] = $d['cuerpo_txt'];
		$l[] = '';
	}
	if ( $d['ficha'] ) {
		$l[] = mb_strtoupper( __( 'Ficha', 'asr-suscripcion' ) );
		foreach ( $d['ficha'] as $fila ) {
			$l[] = $fila[0] . ': ' . $fila[1];
		}
		$l[] = '';
	}
	if ( '' !== $d['url_galeria'] ) {
		$l[] = __( 'Ver la galería', 'asr-suscripcion' ) . ': ' . $d['url_galeria'];
	}
	$l[]   = __( 'Ver en la web', 'asr-suscripcion' ) . ': ' . $d['url_web'];
	$l[]   = '';
	$redes = asr_sus_texto_redes();
	if ( '' !== $redes ) {
		$l[] = $redes;
		$l[] = '';
	}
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
 * Aviso destacado de corrección (tabla, sin imágenes). Todo escapado; la nota
 * y los cambios son texto libre: `esc_html` y después `nl2br`.
 *
 * @param array<string, string> $a Datos de asr_sus_datos_aviso_correccion().
 * @return string
 */
function asr_sus_html_aviso_correccion( array $a ): string {
	$f      = ASR_SUS_FUENTE;
	$cambio = '' !== $a['cambios']
		? '<p style="margin:14px 0 4px;font-family:' . $f . ';font-size:13px;line-height:19px;font-weight:700;letter-spacing:.4px;text-transform:uppercase;color:#eceded">' . esc_html( $a['etiqueta_cambios'] ) . '</p>'
		. '<p style="margin:0;font-family:' . $f . ';font-size:16px;line-height:24px;color:#d4d5d8">' . nl2br( esc_html( $a['cambios'] ), false ) . '</p>'
		: '';
	return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 24px"><tr><td bgcolor="#2a1819" style="background-color:#2a1819;border-left:6px solid #ff6a6f;padding:16px 18px">'
		. '<p style="margin:0 0 8px;font-family:' . $f . ';font-size:13px;line-height:19px;font-weight:700;letter-spacing:.4px;text-transform:uppercase;color:#ff6a6f">' . esc_html( $a['titulo'] ) . '</p>'
		. '<p style="margin:0 0 10px;font-family:' . $f . ';font-size:16px;line-height:24px;font-weight:700;color:#eceded">' . esc_html( $a['intro'] ) . '</p>'
		. '<p style="margin:0;font-family:' . $f . ';font-size:16px;line-height:24px;color:#d4d5d8">' . nl2br( esc_html( $a['nota'] ), false ) . '</p>'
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
