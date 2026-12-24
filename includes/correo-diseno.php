<?php
/**
 * Diseño común de los correos (I6): documento oscuro, cabecera con logos,
 * botones, redes y pie. Tablas y `bgcolor` (Outlook) y estilos en línea; las
 * fuentes del tema son solo una mejora (hay respaldo de sistema).
 *
 * @package Asr_Suscripcion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ASR_SUS_FUENTE_ETIQUETA = "'JetBrains Mono',Menlo,Consolas,monospace";

/**
 * `@font-face` con las fuentes del tema ASR, si están en el disco.
 *
 * @return string
 */
function asr_sus_css_fuentes(): string {
	$fuentes = array(
		array( 'Saira Extra Condensed', '800', 'saira-extra-condensed/saira-extra-condensed-latin-800-normal.woff2' ),
		array( 'Archivo', '400 700', 'archivo/archivo-latin-wght-normal.woff2' ),
		array( 'JetBrains Mono', '400 600', 'jetbrains-mono/jetbrains-mono-latin-wght-normal.woff2' ),
	);
	$ruta    = get_theme_root( 'asrracing' ) . '/asrracing/assets/fonts/';
	$url     = get_theme_root_uri( 'asrracing' ) . '/asrracing/assets/fonts/';
	$css     = '';
	foreach ( $fuentes as list( $nombre, $peso, $archivo ) ) {
		if ( is_file( $ruta . $archivo ) ) {
			$css .= "@font-face{font-family:'" . $nombre . "';font-weight:" . $peso . ';src:url(' . esc_url_raw( $url . $archivo ) . ") format('woff2')}";
		}
	}
	return $css;
}

/**
 * CSS del correo (fuentes y móvil), común a todos los correos con diseño.
 *
 * @return string
 */
function asr_sus_css_correo(): string {
	return asr_sus_css_fuentes()
		. '@media (max-width:740px){.col{display:block!important;width:100%!important}.hueco{padding-right:0!important}}'
		. '@media (max-width:480px){.px{padding-left:20px!important;padding-right:20px!important}.logo-asr{width:72px!important;height:37px!important}.logo-kumho{width:120px!important;height:17px!important}.h1{font-size:32px!important;line-height:33px!important}}';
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
 * Botón a todo el ancho, con tabla (se ve igual en Outlook de escritorio).
 *
 * @param string $url       Destino.
 * @param string $texto     Etiqueta.
 * @param bool   $principal Relleno rojo (true) o de contorno (false).
 * @return string
 */
function asr_sus_html_boton( string $url, string $texto, bool $principal ): string {
	$fondo = $principal ? '#d8232a' : '#0b0b0c';
	$borde = $principal ? '#d8232a' : '#eceded';
	return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate"><tr><td align="center" bgcolor="' . $fondo . '" style="background-color:' . $fondo . ';border:2px solid ' . $borde . ';mso-padding-alt:15px"><a href="' . esc_url( $url ) . '" style="display:block;padding:15px;font-family:' . ASR_SUS_FUENTE . ';font-weight:700;font-size:14px;line-height:20px;letter-spacing:1px;text-transform:uppercase;color:#ffffff;text-decoration:none">' . esc_html( $texto ) . '</a></td></tr></table>';
}

/**
 * Fila de cabecera del correo: logos de ASR y Kumho.
 *
 * @param string $url_inicio URL a la que enlazan los logos.
 * @return string
 */
function asr_sus_html_cabecera_correo( string $url_inicio ): string {
	$img    = ASR_SUS_PLUGIN_URL . 'assets/correo/';
	$estilo = 'display:block;border:0;background-color:#0b0b0c;color:#ffffff;font-family:' . ASR_SUS_FUENTE . ';font-size:14px;line-height:18px;font-weight:700';

	$lg_asr = '<a href="' . esc_url( $url_inicio ) . '" style="color:#ffffff;text-decoration:none"><img src="' . esc_url( $img . 'correo-logo-asr.png' ) . '" width="96" height="49" class="logo-asr" alt="' . esc_attr__( 'ASR Tyres & Motorsport', 'asr-suscripcion' ) . '" style="' . $estilo . ';width:96px;height:49px"></a>';
	$lg_kum = '<a href="' . esc_url( $url_inicio ) . '" style="color:#ffffff;text-decoration:none"><img src="' . esc_url( $img . 'correo-logo-kumho.png' ) . '" width="160" height="22" class="logo-kumho" alt="Kumho" style="' . $estilo . ';width:160px;height:22px"></a>';

	return '<tr><td class="px" style="padding:22px 28px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td align="left" valign="middle">' . $lg_asr . '</td><td align="right" valign="middle">' . $lg_kum . '</td></tr></table></td></tr>';
}

/**
 * Redes sociales de la web (las de asr-nucleo, si está activo).
 *
 * @return array<string, string> Nombre => URL.
 */
function asr_sus_redes(): array {
	if ( ! function_exists( 'asr_redes_sociales' ) ) {
		return array();
	}
	$urls  = asr_redes_sociales();
	$redes = array();
	foreach ( array(
		'facebook'  => 'Facebook',
		'youtube'   => 'YouTube',
		'instagram' => 'Instagram',
		'twitter'   => 'X',
	) as $clave => $nombre ) {
		if ( ! empty( $urls[ $clave ] ) ) {
			$redes[ $nombre ] = (string) $urls[ $clave ];
		}
	}
	return $redes;
}

/**
 * Redes en texto plano (una por línea; cadena vacía si no hay).
 *
 * @return string
 */
function asr_sus_texto_redes(): string {
	$l = array();
	foreach ( asr_sus_redes() as $nombre => $url ) {
		$l[] = $nombre . ': ' . $url;
	}
	return implode( "\n", $l );
}

/**
 * Enlace del pie.
 *
 * @param string $url   Destino.
 * @param string $texto Texto.
 * @return string
 */
function asr_sus_html_enlace_pie( string $url, string $texto ): string {
	return '<a href="' . esc_url( $url ) . '" style="color:#ff6a6f;text-decoration:underline">' . esc_html( $texto ) . '</a>';
}

/**
 * Documento completo: cabecera, filas propias de cada correo, redes y pie.
 *
 * @param string $idioma     `es` o `en`.
 * @param string $titulo     Título del documento (sin escapar).
 * @param string $preheader  Texto de previsualización (sin escapar).
 * @param string $url_inicio URL de los logos.
 * @param string $filas      Filas `<tr>` del contenido (ya escapadas).
 * @param string $pie        HTML del pie (ya escapado).
 * @return string
 */
function asr_sus_html_documento( string $idioma, string $titulo, string $preheader, string $url_inicio, string $filas, string $pie ): string {
	$redes = array();
	foreach ( asr_sus_redes() as $nombre => $url ) {
		$redes[] = '<a href="' . esc_url( $url ) . '" style="color:#eceded;text-decoration:none">' . esc_html( $nombre ) . '</a>';
	}
	$fila_redes = $redes
		? '<tr><td class="px" style="padding:28px 28px 0"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td align="center" style="border-top:3px solid #d8232a;padding:20px 0;font-family:' . ASR_SUS_FUENTE_ETIQUETA . ';font-size:12px;line-height:18px;letter-spacing:1.5px;text-transform:uppercase;color:#eceded">' . implode( ' &nbsp;&middot;&nbsp; ', $redes ) . '</td></tr></table></td></tr>'
		: '<tr><td>' . asr_sus_html_espacio( 28 ) . '</td></tr>';

	return '<!doctype html><html lang="' . esc_attr( $idioma ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="dark"><meta name="supported-color-schemes" content="dark"><title>' . esc_html( $titulo ) . '</title><style>' . asr_sus_css_correo() . '</style>'
		. "<!--[if mso]><style>body,table,td,p,a,h1,li,cite{font-family:Arial,sans-serif!important}.ft{font-family:'Arial Narrow',Arial,sans-serif!important}</style><![endif]-->"
		. '</head><body style="margin:0;padding:0;background-color:#000000"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#000000" style="background-color:#000000"><tr><td align="center" style="padding:0">'
		. '<div style="display:none;max-height:0;overflow:hidden;font-size:1px;line-height:1px;color:#000000">' . esc_html( $preheader ) . '</div>'
		. '<!--[if mso]><table role="presentation" width="1024" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->'
		. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#0b0b0c" style="max-width:1024px;width:100%;background-color:#0b0b0c">'
		. asr_sus_html_cabecera_correo( $url_inicio )
		. $filas
		. $fila_redes
		. '<tr><td class="px" align="center" style="padding:0 28px 28px;font-family:' . ASR_SUS_FUENTE . ';font-size:12px;line-height:19px;color:#9a9ea6;text-align:center">' . $pie . '</td></tr>'
		. '</table><!--[if mso]></td></tr></table><![endif]--></td></tr></table></body></html>';
}

/**
 * Fila con la tarjeta de borde rojo.
 *
 * @param string $filas Filas `<tr>` de la tarjeta (ya escapadas).
 * @return string
 */
function asr_sus_html_tarjeta( string $filas ): string {
	return '<tr><td style="padding:0 12px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#141517" style="border:3px solid #d8232a;background-color:#141517">' . $filas . '</table></td></tr>';
}

/**
 * Titular en mayúsculas.
 *
 * @param string $texto Texto sin escapar.
 * @return string
 */
function asr_sus_html_titular( string $texto ): string {
	return '<h1 class="h1 ft" style="margin:0;font-family:' . ASR_SUS_FUENTE_TITULAR . ';font-weight:800;font-size:40px;line-height:40px;text-transform:uppercase;color:#eceded">' . esc_html( $texto ) . '</h1>';
}
