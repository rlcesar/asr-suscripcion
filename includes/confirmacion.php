<?php
/**
 * Página de confirmación del doble opt-in, servida por el propio plugin en
 * /suscripcion/confirmar/?t=TOKEN (con WPML, /en/suscripcion/confirmar/).
 * No hay páginas en la BD: la regla de reescritura apunta a la variable de
 * consulta `asr_sus`. Es una ruta genérica: `baja` (S4) vive en baja.php y
 * comparte el envoltorio de página de asr_sus_pagina_envoltorio().
 *
 * GET solo muestra un botón; confirmar es un POST, para que los antivirus o
 * previsualizadores de enlaces del correo no confirmen sin que lo vea la persona.
 * El token es de un solo uso y caduca a los 7 días.
 *
 * @package Asr_Suscripcion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'init', 'asr_sus_registrar_reglas' );

/**
 * Regla de reescritura y variable de consulta.
 */
function asr_sus_registrar_reglas(): void {
	add_rewrite_rule( '^suscripcion/(confirmar)/?$', 'index.php?asr_sus=$matches[1]', 'top' );
	add_rewrite_rule( '^suscripcion/(baja)/([^/]+)/?$', 'index.php?asr_sus=$matches[1]&asr_sus_t=$matches[2]', 'top' );
	add_rewrite_rule( '^suscripcion/(baja)/?$', 'index.php?asr_sus=$matches[1]', 'top' );
}

// Las reglas nuevas (S4) se vacían una sola vez al actualizar, sin esperar a reactivar el plugin.
add_action(
	'init',
	static function (): void {
		if ( 2 !== (int) get_option( 'asr_sus_reglas', 0 ) ) {
			flush_rewrite_rules( false );
			update_option( 'asr_sus_reglas', 2, false );
		}
	},
	99
);

add_filter(
	'query_vars',
	static function ( array $vars ): array {
		$vars[] = 'asr_sus';
		$vars[] = 'asr_sus_t';
		return $vars;
	}
);

add_action( 'template_redirect', 'asr_sus_servir_confirmacion', 1 );

/**
 * Sirve la página de confirmación.
 */
function asr_sus_servir_confirmacion(): void {
	if ( 'confirmar' !== get_query_var( 'asr_sus' ) ) {
		return;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- el token del enlace es el secreto de un solo uso.
	$bruto  = isset( $_REQUEST['t'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['t'] ) ) : '';
	$sus    = asr_sus_obtener_por_token( $bruto );
	$valido = $sus && 'pendiente' === $sus->estado && ! empty( $sus->token_expira ) && strtotime( $sus->token_expira . ' UTC' ) > time();
	$idioma = $sus ? asr_sus_idioma_valido( $sus->idioma ) : asr_sus_idioma_actual();
	$envio  = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];

	if ( $valido && $envio ) {
		asr_sus_actualizar(
			(int) $sus->id,
			array(
				'estado'             => 'activo',
				'fecha_confirmacion' => current_time( 'mysql', true ),
				'token_hash'         => null,
				'token_expira'       => null,
			)
		);
		asr_sus_retirar_supresion( (string) $sus->email ); // Se ha vuelto a suscribir por sí misma (doble opt-in).
		$estado = 'confirmado';
	} elseif ( $valido ) {
		$estado = 'pedir';
	} else {
		$estado = 'invalido';
	}

	// La página lleva datos del suscriptor: que no la guarde ninguna caché de página.
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- constante común de las cachés.
	}
	nocache_headers();
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'Referrer-Policy: no-referrer' );
	status_header( 'invalido' === $estado ? 410 : 200 );

	asr_sus_en_idioma(
		$idioma,
		static function () use ( $estado, $bruto, $idioma ): void {
			asr_sus_pintar_pagina( $estado, $bruto, $idioma );
		}
	);
	exit;
}

/**
 * Pinta la página autónoma de confirmación.
 *
 * @param string $estado `pedir`, `confirmado` o `invalido`.
 * @param string $token  Token en claro (solo se reimprime en `pedir`).
 * @param string $idioma `es` o `en`.
 */
function asr_sus_pintar_pagina( string $estado, string $token, string $idioma ): void {
	$inicio = asr_sus_url_inicio();

	if ( 'confirmado' === $estado ) {
		$titulo = __( 'Suscripción confirmada', 'asr-suscripcion' );
		$texto  = __( 'Gracias. A partir de ahora recibirás los comunicados de prensa de Kumho Motorsport Europe.', 'asr-suscripcion' );
	} elseif ( 'pedir' === $estado ) {
		$titulo = __( 'Confirma tu suscripción', 'asr-suscripcion' );
		$texto  = __( 'Pulsa el botón para confirmar que quieres recibir los comunicados de prensa de Kumho Motorsport Europe.', 'asr-suscripcion' );
	} else {
		$titulo = __( 'Enlace no válido', 'asr-suscripcion' );
		$texto  = __( 'Este enlace ya se ha usado o ha caducado. Si quieres suscribirte, vuelve a rellenar el formulario.', 'asr-suscripcion' );
	}
	ob_start();
	?>
	<h1><?php echo esc_html( $titulo ); ?></h1>
	<p><?php echo esc_html( $texto ); ?></p>
	<?php if ( 'pedir' === $estado ) : ?>
		<form method="post" action="<?php echo esc_url( remove_query_arg( 't', asr_sus_url_accion( 'confirmar', 'x' ) ) ); ?>">
			<input type="hidden" name="t" value="<?php echo esc_attr( $token ); ?>">
			<button type="submit" class="asr-sus-boton"><?php esc_html_e( 'Confirmar suscripción', 'asr-suscripcion' ); ?></button>
		</form>
	<?php else : ?>
		<p><a class="asr-sus-boton" href="<?php echo esc_url( $inicio ); ?>"><?php esc_html_e( 'Ir a la web', 'asr-suscripcion' ); ?></a></p>
	<?php endif; ?>
	<?php
	asr_sus_pagina_envoltorio( $titulo, $idioma, (string) ob_get_clean() );
}

/**
 * Envoltorio de las páginas propias (confirmar, baja): documento autónomo con
 * los estilos del plugin. El tema puede sustituirlo entero con el filtro
 * `asr_sus_pagina_html` (recibe el HTML completo, el título, el contenido ya
 * escapado y el idioma) para servir la cabecera real de la web.
 *
 * @param string $titulo    Título de la página.
 * @param string $idioma    `es` o `en`.
 * @param string $contenido HTML del contenido, ya escapado.
 */
function asr_sus_pagina_envoltorio( string $titulo, string $idioma, string $contenido ): void {
	wp_enqueue_style( 'asr-suscripcion', ASR_SUS_PLUGIN_URL . 'assets/css/suscripcion.css', array(), ASR_SUS_VERSION );
	ob_start();
	?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( str_replace( '_', '-', asr_sus_idiomas()[ $idioma ]['locale'] ) ); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( $titulo ); ?> — Kumho Motorsport Europe</title>
	<?php wp_print_styles( 'asr-suscripcion' ); ?>
</head>
<body class="asr-sus-pagina">
<main class="asr-sus asr-sus-aviso">
	<?php echo $contenido; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- contenido ya escapado por quien lo construye. ?>
</main>
	<?php
	if ( wp_script_is( 'asr-suscripcion', 'enqueued' ) ) {
		wp_print_scripts( 'asr-suscripcion' );
	}
	?>
</body>
</html>
	<?php
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.Security.EscapeOutput.OutputNotEscaped -- hook propio con prefijo asr_sus_; HTML ya escapado.
	echo apply_filters( 'asr_sus_pagina_html', (string) ob_get_clean(), $titulo, $contenido, $idioma );
}

/**
 * URL de inicio en el idioma actual.
 *
 * @return string
 */
function asr_sus_url_inicio(): string {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro de WPML, no propio.
	return (string) apply_filters( 'wpml_permalink', home_url( '/' ), asr_sus_idiomas()[ asr_sus_idioma_actual() ]['wpml'] );
}
