<?php
/**
 * Desinstalación: borra las opciones `asr_sus_*` y los transients. Las tablas
 * de suscriptores, envíos y correcciones solo se borran si el ajuste «borrar al desinstalar»
 * está marcado (por defecto, no: son datos personales con valor legal).
 * NUNCA se borran la tabla de supresión ni su sal (`asr_sus_sal_supresion`):
 * son la obligación de no volver a escribir a quien se dio de baja.
 *
 * @package Asr_Suscripcion
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

if ( (bool) get_option( 'asr_sus_borrar_al_desinstalar', 0 ) ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tablas propias del plugin.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}asr_sus_envios, {$wpdb->prefix}asr_sus_correcciones, {$wpdb->prefix}asr_sus_suscriptores" );
}

$asr_sus_patron = $wpdb->esc_like( 'asr_sus_' ) . '%';
$asr_sus_trans  = $wpdb->esc_like( '_transient_asr_sus_' ) . '%';
$asr_sus_trans2 = $wpdb->esc_like( '_transient_timeout_asr_sus_' ) . '%';

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- barrido por prefijo; no hay API del núcleo para ello.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE ( option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s ) AND option_name <> 'asr_sus_sal_supresion'", $asr_sus_patron, $asr_sus_trans, $asr_sus_trans2 ) );

wp_clear_scheduled_hook( 'asr_sus_retencion' );
wp_cache_flush();
flush_rewrite_rules();
