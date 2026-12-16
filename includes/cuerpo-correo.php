<?php
/**
 * Conversión del contenido de un comunicado a HTML de correo seguro y a texto
 * plano. Solo párrafos, subtítulos, listas, citas y enlaces absolutos; sin
 * scripts, iframes ni bloques dinámicos; las imágenes del cuerpo se omiten
 * (el correo lleva solo la destacada).
 *
 * @package Asr_Suscripcion
 */

// Propiedades de la API DOM de PHP (camelCase, no propias).
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ASR_SUS_FUENTE         = "-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
const ASR_SUS_FUENTE_TITULAR = "'Arial Narrow','Helvetica Neue Condensed',Impact,'Arial Black',Arial,sans-serif";

/**
 * Bloques de texto que se conservan (los contenedores se recorren).
 *
 * @return array{texto:string[], contenedor:string[]}
 */
function asr_sus_bloques_permitidos(): array {
	return array(
		'texto'      => array( 'core/paragraph', 'core/heading', 'core/list', 'core/quote', 'core/pullquote' ),
		'contenedor' => array( 'core/group', 'core/columns', 'core/column' ),
	);
}

/**
 * HTML de los bloques permitidos, descartando el resto.
 *
 * @param array<int, array<string, mixed>> $bloques Bloques analizados.
 * @return string
 */
function asr_sus_html_de_bloques( array $bloques ): string {
	$permitidos = asr_sus_bloques_permitidos();
	$html       = '';
	foreach ( $bloques as $bloque ) {
		$nombre = $bloque['blockName'] ?? null;
		if ( null === $nombre ) {
			// Texto suelto entre bloques (contenido clásico).
			$suelto = trim( (string) ( $bloque['innerHTML'] ?? '' ) );
			$html  .= '' !== $suelto ? wpautop( $suelto ) : '';
		} elseif ( in_array( $nombre, $permitidos['texto'], true ) ) {
			$html .= render_block( $bloque );
		} elseif ( in_array( $nombre, $permitidos['contenedor'], true ) && ! empty( $bloque['innerBlocks'] ) ) {
			$html .= asr_sus_html_de_bloques( $bloque['innerBlocks'] );
		}
	}
	return $html;
}

/**
 * HTML bruto «seguro» del contenido de una entrada (aún sin estilos).
 *
 * @param WP_Post $post Entrada.
 * @return string
 */
function asr_sus_contenido_limpio( WP_Post $post ): string {
	$contenido = strip_shortcodes( (string) $post->post_content );
	$bruto     = has_blocks( $contenido ) ? asr_sus_html_de_bloques( parse_blocks( $contenido ) ) : wpautop( $contenido );
	// wp_kses quita las etiquetas pero deja el texto de scripts y estilos: se eliminan enteros.
	$bruto     = (string) preg_replace( '#<(script|style|iframe|object|embed|noscript|template)\b[^>]*>.*?(</\1\s*>|$)#is', '', $bruto );
	$etiquetas = array(
		'p'          => array(),
		'h1'         => array(),
		'h2'         => array(),
		'h3'         => array(),
		'h4'         => array(),
		'h5'         => array(),
		'h6'         => array(),
		'ul'         => array(),
		'ol'         => array(),
		'li'         => array(),
		'blockquote' => array(),
		'cite'       => array(),
		'a'          => array( 'href' => true ),
		'strong'     => array(),
		'b'          => array(),
		'em'         => array(),
		'i'          => array(),
		'br'         => array(),
		'sup'        => array(),
		'sub'        => array(),
	);
	return wp_kses( $bruto, $etiquetas, array( 'http', 'https', 'mailto', 'tel' ) );
}

/**
 * Convierte un enlace en absoluto; null si el destino no es seguro.
 *
 * @param string $href      Valor del enlace.
 * @param string $permalink URL de la entrada (para los anclajes).
 * @return string|null
 */
function asr_sus_href_absoluto( string $href, string $permalink ): ?string {
	$href = trim( $href );
	if ( '' === $href ) {
		return null;
	}
	if ( '#' === $href[0] ) {
		return $permalink . $href;
	}
	if ( 0 === strpos( $href, '//' ) ) {
		return 'https:' . $href;
	}
	if ( '/' === $href[0] ) {
		return home_url( $href );
	}
	return preg_match( '#^(https?://|mailto:|tel:)#i', $href ) ? $href : null;
}

/**
 * Estilos en línea por etiqueta (y clase para el modo oscuro).
 *
 * @param string $etiqueta Etiqueta.
 * @return array{estilo:string, clase:string}|null
 */
function asr_sus_estilo_etiqueta( string $etiqueta ): ?array {
	$f = ASR_SUS_FUENTE;
	$t = ASR_SUS_FUENTE_TITULAR;
	switch ( $etiqueta ) {
		case 'p':
			return array(
				'estilo' => "margin:0 0 16px;font-family:{$f};font-size:16px;line-height:25px;color:#3f4248",
				'clase'  => 't-2',
			);
		case 'h1':
		case 'h2':
		case 'h3':
		case 'h4':
		case 'h5':
		case 'h6':
			return array(
				'estilo' => "margin:28px 0 12px;font-family:{$t};font-weight:900;text-transform:uppercase;letter-spacing:.5px;font-size:22px;line-height:25px;color:#111111",
				'clase'  => 't-i',
			);
		case 'ul':
		case 'ol':
			return array(
				'estilo' => "margin:0 0 16px;padding:0 0 0 24px;font-family:{$f};font-size:16px;line-height:25px;color:#3f4248",
				'clase'  => 't-2',
			);
		case 'li':
			return array(
				'estilo' => 'margin:0 0 6px;padding:0',
				'clase'  => 't-2',
			);
		case 'blockquote':
			return array(
				'estilo' => 'margin:0 0 16px;padding:2px 0 2px 16px;border-left:3px solid #b01a20',
				'clase'  => '',
			);
		case 'cite':
			return array(
				'estilo' => "font-family:{$f};font-style:normal;font-size:14px;line-height:22px;color:#3f4248",
				'clase'  => 't-2',
			);
		case 'a':
			return array(
				'estilo' => 'color:#b01a20;text-decoration:underline',
				'clase'  => 't-l',
			);
		default:
			return null;
	}
}

/**
 * Texto plano de un nodo, con los enlaces como «texto (url)».
 *
 * @param DOMNode $nodo Nodo.
 * @return string
 */
function asr_sus_nodo_a_texto( DOMNode $nodo ): string {
	if ( XML_TEXT_NODE === $nodo->nodeType ) {
		return (string) preg_replace( '/\s+/u', ' ', $nodo->textContent );
	}
	if ( ! $nodo instanceof DOMElement ) {
		return '';
	}
	if ( 'br' === $nodo->tagName ) {
		return "\n";
	}
	$dentro = '';
	foreach ( $nodo->childNodes as $hijo ) {
		$dentro .= asr_sus_nodo_a_texto( $hijo );
	}
	if ( 'a' === $nodo->tagName && $nodo->hasAttribute( 'href' ) ) {
		$url = $nodo->getAttribute( 'href' );
		return trim( $dentro ) === $url || 'mailto:' . trim( $dentro ) === $url ? $dentro : $dentro . ' (' . $url . ')';
	}
	return $dentro;
}

/**
 * Texto plano de los elementos de primer nivel.
 *
 * @param DOMElement $raiz Contenedor.
 * @return string
 */
function asr_sus_bloques_a_texto( DOMElement $raiz ): string {
	$partes = array();
	foreach ( $raiz->childNodes as $hijo ) {
		if ( ! $hijo instanceof DOMElement ) {
			$suelto = trim( asr_sus_nodo_a_texto( $hijo ) );
			if ( '' !== $suelto ) {
				$partes[] = $suelto;
			}
			continue;
		}
		$etiqueta = $hijo->tagName;
		if ( 'ul' === $etiqueta || 'ol' === $etiqueta ) {
			$lineas = array();
			$n      = 0;
			foreach ( $hijo->childNodes as $li ) {
				if ( $li instanceof DOMElement && 'li' === $li->tagName ) {
					++$n;
					$lineas[] = ( 'ol' === $etiqueta ? $n . '. ' : '- ' ) . trim( asr_sus_nodo_a_texto( $li ) );
				}
			}
			$partes[] = implode( "\n", $lineas );
		} elseif ( 'blockquote' === $etiqueta ) {
			$cita     = trim( asr_sus_bloques_a_texto( $hijo ) );
			$partes[] = '> ' . str_replace( "\n", "\n> ", $cita );
		} else {
			$texto = trim( asr_sus_nodo_a_texto( $hijo ) );
			if ( '' !== $texto ) {
				$partes[] = $texto;
			}
		}
	}
	return implode( "\n\n", array_filter( $partes, static fn( string $p ): bool => '' !== $p ) );
}

/**
 * Cuerpo del comunicado para el correo.
 *
 * @param WP_Post $post Entrada.
 * @return array{html:string, texto:string}
 */
function asr_sus_cuerpo_correo( WP_Post $post ): array {
	$limpio = trim( asr_sus_contenido_limpio( $post ) );
	if ( '' === $limpio ) {
		return array(
			'html'  => '',
			'texto' => '',
		);
	}
	$permalink = (string) get_permalink( $post );
	$previo    = libxml_use_internal_errors( true );
	$dom       = new DOMDocument();
	$dom->loadHTML( '<?xml encoding="utf-8" ?><div id="asr-raiz">' . $limpio . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
	libxml_clear_errors();
	libxml_use_internal_errors( $previo );
	$raiz = $dom->getElementById( 'asr-raiz' );
	if ( ! $raiz ) {
		return array(
			'html'  => '',
			'texto' => '',
		);
	}

	// Enlaces absolutos y seguros; los demás se quedan solo con el texto.
	$xpath = new DOMXPath( $dom );
	foreach ( iterator_to_array( $xpath->query( './/a', $raiz ) ) as $a ) {
		$href = asr_sus_href_absoluto( $a->getAttribute( 'href' ), $permalink );
		if ( null === $href ) {
			while ( $a->firstChild ) {
				$a->parentNode->insertBefore( $a->firstChild, $a );
			}
			$a->parentNode->removeChild( $a );
		} else {
			$a->setAttribute( 'href', $href );
		}
	}

	$texto = asr_sus_bloques_a_texto( $raiz );

	foreach ( $xpath->query( './/*', $raiz ) as $el ) {
		$estilo = asr_sus_estilo_etiqueta( $el->tagName );
		if ( $estilo ) {
			$el->setAttribute( 'style', $estilo['estilo'] );
			if ( '' !== $estilo['clase'] ) {
				$el->setAttribute( 'class', $estilo['clase'] );
			}
		}
	}
	$html = '';
	foreach ( $raiz->childNodes as $hijo ) {
		$html .= $dom->saveHTML( $hijo );
	}
	return array(
		'html'  => trim( $html ),
		'texto' => $texto,
	);
}
