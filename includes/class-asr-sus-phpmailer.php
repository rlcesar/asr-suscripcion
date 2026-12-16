<?php
/**
 * PHPMailer que no codifica la cabecera `List-Unsubscribe` (RFC 8058: la
 * URL debe ir íntegra entre `<>`; una palabra codificada RFC 2047 la rompe).
 * Se usa solo para enviar el comunicado y se restaura después.
 *
 * @package Asr_Suscripcion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';

/**
 * PHPMailer con la URL de baja sin codificar.
 */
class Asr_Sus_PHPMailer extends PHPMailer\PHPMailer\PHPMailer {

	/**
	 * Deja intacto un valor `<https://…>` de solo ASCII imprimible.
	 *
	 * @param string $str      Valor de la cabecera.
	 * @param string $position Posición (text|phrase|comment).
	 * @return string
	 */
	public function encodeHeader( $str, $position = 'text' ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		if ( preg_match( '#^<https?://[\x21-\x7e]+>$#', (string) $str ) ) {
			return (string) $str;
		}
		return parent::encodeHeader( $str, $position );
	}
}
