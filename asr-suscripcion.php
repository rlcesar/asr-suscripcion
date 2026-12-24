<?php
/**
 * Plugin Name:       ASR Racing — Suscripción a comunicados
 * Description:       Suscripción por correo a los comunicados de prensa de Kumho Motorsport Europe con doble confirmación (RGPD), por idioma.
 * Version:           0.6.0-dev
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Author:            César Rodríguez López
 * Text Domain:       asr-suscripcion
 * Domain Path:       /languages
 *
 * @package Asr_Suscripcion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ASR_SUS_VERSION', '0.6.0-dev' );
define( 'ASR_SUS_PLUGIN_FILE', __FILE__ );
define( 'ASR_SUS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ASR_SUS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// Orden: cada archivo solo depende de los anteriores.
require_once ASR_SUS_PLUGIN_DIR . 'includes/ajustes.php';
require_once ASR_SUS_PLUGIN_DIR . 'includes/idioma.php';
require_once ASR_SUS_PLUGIN_DIR . 'includes/base-datos.php';
require_once ASR_SUS_PLUGIN_DIR . 'includes/textos.php';
require_once ASR_SUS_PLUGIN_DIR . 'includes/correo-diseno.php';
require_once ASR_SUS_PLUGIN_DIR . 'includes/correos.php';
require_once ASR_SUS_PLUGIN_DIR . 'includes/enlace-baja.php';
require_once ASR_SUS_PLUGIN_DIR . 'includes/cuerpo-correo.php';
require_once ASR_SUS_PLUGIN_DIR . 'includes/imagen-correo.php';
require_once ASR_SUS_PLUGIN_DIR . 'includes/correo-comunicado.php';
require_once ASR_SUS_PLUGIN_DIR . 'includes/correo-baja.php';
require_once ASR_SUS_PLUGIN_DIR . 'includes/retencion.php';
require_once ASR_SUS_PLUGIN_DIR . 'includes/envio.php';
require_once ASR_SUS_PLUGIN_DIR . 'includes/correcciones.php';
require_once ASR_SUS_PLUGIN_DIR . 'includes/metabox-envio.php';
require_once ASR_SUS_PLUGIN_DIR . 'includes/alta.php';
require_once ASR_SUS_PLUGIN_DIR . 'includes/confirmacion.php';
require_once ASR_SUS_PLUGIN_DIR . 'includes/baja.php';
require_once ASR_SUS_PLUGIN_DIR . 'includes/formulario.php';

if ( is_admin() ) {
	require_once ASR_SUS_PLUGIN_DIR . 'includes/admin.php';
	require_once ASR_SUS_PLUGIN_DIR . 'includes/admin-suscriptores.php';
	require_once ASR_SUS_PLUGIN_DIR . 'includes/admin-envios.php';
	require_once ASR_SUS_PLUGIN_DIR . 'includes/admin-correccion.php';
	require_once ASR_SUS_PLUGIN_DIR . 'includes/admin-exportar.php';
	require_once ASR_SUS_PLUGIN_DIR . 'includes/aviso-remitente.php';
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once ASR_SUS_PLUGIN_DIR . 'includes/class-asr-sus-cli.php';
}

register_activation_hook( __FILE__, 'asr_sus_activar' );
register_deactivation_hook(
	__FILE__,
	static function (): void {
		wp_clear_scheduled_hook( 'asr_sus_retencion' );
		flush_rewrite_rules();
	}
);

add_action(
	'init',
	static function (): void {
		load_plugin_textdomain( 'asr-suscripcion', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	},
	1
);
