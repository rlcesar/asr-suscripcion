<?php
/**
 * Formulario de alta: bloque dinámico `asr-suscripcion/formulario` y shortcode
 * `[asr_suscripcion]`. El HTML es igual para todos los visitantes (apto para
 * caché de página): el tiempo mínimo lo mide el JS y el idioma es el de la página.
 *
 * @package Asr_Suscripcion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'init',
	static function (): void {
		wp_register_style( 'asr-suscripcion', ASR_SUS_PLUGIN_URL . 'assets/css/suscripcion.css', array(), ASR_SUS_VERSION );
		wp_register_script( 'asr-suscripcion', ASR_SUS_PLUGIN_URL . 'assets/js/suscripcion.js', array(), ASR_SUS_VERSION, array( 'strategy' => 'defer' ) );
		wp_register_script(
			'asr-suscripcion-editor',
			ASR_SUS_PLUGIN_URL . 'blocks/formulario/editor.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-server-side-render' ),
			ASR_SUS_VERSION,
			true
		);
		register_block_type(
			ASR_SUS_PLUGIN_DIR . 'blocks/formulario',
			array( 'render_callback' => 'asr_sus_render_formulario' )
		);
		add_shortcode( 'asr_suscripcion', 'asr_sus_render_formulario' );
	}
);

/**
 * HTML del formulario.
 *
 * @return string
 */
function asr_sus_render_formulario(): string {
	static $n = 0;
	++$n;
	$p      = 'asr-sus-' . $n . '-';
	$idioma = asr_sus_idioma_actual();

	wp_enqueue_style( 'asr-suscripcion' );
	wp_enqueue_script( 'asr-suscripcion' );

	ob_start();
	?>
	<form class="asr-sus" method="post" action="#" novalidate data-asr-sus data-endpoint="<?php echo esc_url( rest_url( 'asr-sus/v1/alta' ) ); ?>" data-idioma="<?php echo esc_attr( $idioma ); ?>" data-error-red="<?php echo esc_attr__( 'Algo ha fallado. Inténtalo de nuevo.', 'asr-suscripcion' ); ?>">
		<div class="asr-sus-campo">
			<label for="<?php echo esc_attr( $p ); ?>email"><?php esc_html_e( 'Correo electrónico', 'asr-suscripcion' ); ?></label>
			<input type="email" id="<?php echo esc_attr( $p ); ?>email" name="email" required autocomplete="email" maxlength="190" inputmode="email">
		</div>
		<div class="asr-sus-campo">
			<label for="<?php echo esc_attr( $p ); ?>medio"><?php esc_html_e( 'Medio (opcional)', 'asr-suscripcion' ); ?></label>
			<input type="text" id="<?php echo esc_attr( $p ); ?>medio" name="medio" autocomplete="organization" maxlength="120">
		</div>
		<div class="asr-sus-trampa" aria-hidden="true">
			<label for="<?php echo esc_attr( $p ); ?>web"><?php esc_html_e( 'No rellenes este campo', 'asr-suscripcion' ); ?></label>
			<input type="text" id="<?php echo esc_attr( $p ); ?>web" name="web" tabindex="-1" autocomplete="off">
		</div>
		<div class="asr-sus-campo asr-sus-casilla">
			<input type="checkbox" id="<?php echo esc_attr( $p ); ?>consentimiento" name="consentimiento" value="1" required>
			<label for="<?php echo esc_attr( $p ); ?>consentimiento"><?php echo esc_html( asr_sus_texto_casilla() ); ?></label>
		</div>
		<p class="asr-sus-legal"><?php echo wp_kses( asr_sus_pie_legal_html(), array( 'a' => array( 'href' => array() ) ) ); ?></p>
		<button type="submit" class="asr-sus-boton"><?php esc_html_e( 'Suscribirme', 'asr-suscripcion' ); ?></button>
		<p class="asr-sus-estado" role="status" aria-live="polite" data-asr-sus-estado></p>
		<noscript><p class="asr-sus-legal"><?php esc_html_e( 'Para suscribirte necesitas activar JavaScript.', 'asr-suscripcion' ); ?></p></noscript>
	</form>
	<?php
	return (string) ob_get_clean();
}
