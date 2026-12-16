<?php
/**
 * Ajustes del plugin (Ajustes > Suscripción) y valores por defecto.
 *
 * Opciones: asr_sus_responsable, asr_sus_responsable_nif, asr_sus_responsable_direccion,
 * asr_sus_remitente_nombre, asr_sus_remitente_email, asr_sus_version_texto,
 * asr_sus_lote_tamano, asr_sus_lote_pausa (envío por lotes, S3),
 * asr_sus_baja_dias, asr_sus_retencion_envios (retención, S4),
 * asr_sus_borrar_al_desinstalar. El SMTP lo pondrá asr-nucleo (N4): aquí solo wp_mail().
 *
 * @package Asr_Suscripcion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Valor de un ajuste de texto, con su valor por defecto.
 *
 * @param string $clave Clave sin prefijo.
 * @return string
 */
function asr_sus_ajuste( string $clave ): string {
	$defectos = array(
		'responsable'           => 'ASR Tyres', // Pendiente de confirmar la razón social.
		'responsable_nif'       => '',
		'responsable_direccion' => '',
		'remitente_nombre'      => 'Kumho Motorsport Europe',
		'remitente_email'       => '',
		'version_texto'         => '1',
		'proxies_confianza'     => '',
		'tope_global'           => '60',
		'lote_tamano'           => '20',
		'lote_pausa'            => '5',
		'baja_dias'             => '0',
		'retencion_envios'      => '12',
	);
	$valor    = get_option( 'asr_sus_' . $clave, $defectos[ $clave ] ?? '' );
	return is_string( $valor ) ? $valor : '';
}

/**
 * Definición de los campos de ajustes.
 *
 * @return array<string, array{etiqueta:string, tipo:string, ayuda:string}>
 */
function asr_sus_campos_ajustes(): array {
	return array(
		'responsable'           => array(
			'etiqueta' => __( 'Responsable del tratamiento', 'asr-suscripcion' ),
			'tipo'     => 'text',
			'ayuda'    => __( 'Razón social que aparece en el pie legal del formulario.', 'asr-suscripcion' ),
		),
		'responsable_nif'       => array(
			'etiqueta' => __( 'NIF del responsable', 'asr-suscripcion' ),
			'tipo'     => 'text',
			'ayuda'    => '',
		),
		'responsable_direccion' => array(
			'etiqueta' => __( 'Dirección del responsable', 'asr-suscripcion' ),
			'tipo'     => 'text',
			'ayuda'    => '',
		),
		'remitente_nombre'      => array(
			'etiqueta' => __( 'Nombre del remitente', 'asr-suscripcion' ),
			'tipo'     => 'text',
			'ayuda'    => '',
		),
		'remitente_email'       => array(
			'etiqueta' => __( 'Correo del remitente', 'asr-suscripcion' ),
			'tipo'     => 'email',
			'ayuda'    => __( 'Vacío: se usa el remitente por defecto de WordPress.', 'asr-suscripcion' ),
		),
		'version_texto'         => array(
			'etiqueta' => __( 'Versión del texto legal', 'asr-suscripcion' ),
			'tipo'     => 'text',
			'ayuda'    => __( 'Súbela al cambiar el texto legal: se guarda con cada consentimiento.', 'asr-suscripcion' ),
		),
		'proxies_confianza'     => array(
			'etiqueta' => __( 'Proxies de confianza', 'asr-suscripcion' ),
			'tipo'     => 'text',
			'ayuda'    => __( 'IPs o rangos CIDR separados por comas. Solo si la conexión llega desde uno de ellos se usa X-Forwarded-For para el límite por IP. Vacío por defecto.', 'asr-suscripcion' ),
		),
		'tope_global'           => array(
			'etiqueta' => __( 'Tope global de altas por hora', 'asr-suscripcion' ),
			'tipo'     => 'number',
			'ayuda'    => __( 'Límite total de altas por hora, para frenar el envío masivo de correos de confirmación.', 'asr-suscripcion' ),
		),
		'lote_tamano'           => array(
			'etiqueta' => __( 'Correos por lote', 'asr-suscripcion' ),
			'tipo'     => 'number',
			'ayuda'    => __( 'Cuántos comunicados se envían de una vez (1–500). Valor provisional: se recalculará con los límites de correo del hosting, hoy sin confirmar.', 'asr-suscripcion' ),
		),
		'lote_pausa'            => array(
			'etiqueta' => __( 'Pausa entre lotes (minutos)', 'asr-suscripcion' ),
			'tipo'     => 'number',
			'ayuda'    => __( 'Espera entre un lote y el siguiente (1–120). Valor provisional, igual que el tamaño del lote.', 'asr-suscripcion' ),
		),
		'baja_dias'             => array(
			'etiqueta' => __( 'Días hasta borrar a quien se da de baja', 'asr-suscripcion' ),
			'tipo'     => 'number',
			'ayuda'    => __( '0 = al instante. Al borrar solo se conserva el hash del correo (con sal propia) y la fecha de baja, para no volver a escribirle.', 'asr-suscripcion' ),
		),
		'retencion_envios'      => array(
			'etiqueta' => __( 'Meses que se guardan los registros de envío', 'asr-suscripcion' ),
			'tipo'     => 'number',
			'ayuda'    => __( 'Pasado ese plazo se borran las filas de envío ya terminadas (enviado, error u omitido). Por defecto, 12.', 'asr-suscripcion' ),
		),
	);
}

add_action(
	'admin_init',
	static function (): void {
		foreach ( array_keys( asr_sus_campos_ajustes() ) as $clave ) {
			register_setting(
				'asr_sus',
				'asr_sus_' . $clave,
				array(
					'type'              => 'string',
					'sanitize_callback' => 'remitente_email' === $clave ? 'sanitize_email' : ( in_array( $clave, array( 'tope_global', 'lote_tamano', 'lote_pausa', 'baja_dias', 'retencion_envios' ), true ) ? 'absint' : ( 'proxies_confianza' === $clave ? 'asr_sus_sanear_proxies' : 'sanitize_text_field' ) ),
					'default'           => '',
				)
			);
		}
		register_setting(
			'asr_sus',
			'asr_sus_borrar_al_desinstalar',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => static fn( $v ): int => empty( $v ) ? 0 : 1,
				'default'           => 0,
			)
		);
	}
);

/**
 * Sanea la lista de proxies: descarta las entradas inválidas y avisa.
 *
 * @param mixed $valor Valor enviado.
 * @return string Entradas válidas separadas por comas.
 */
function asr_sus_sanear_proxies( $valor ): string {
	$lista    = preg_split( '/[\s,]+/', sanitize_text_field( (string) $valor ) );
	$validas  = array();
	$rechazos = array();
	foreach ( is_array( $lista ) ? array_filter( $lista ) : array() as $item ) {
		if ( function_exists( 'asr_sus_entrada_proxy' ) && null === asr_sus_entrada_proxy( $item ) ) {
			$rechazos[] = $item;
		} else {
			$validas[] = $item;
		}
	}
	if ( $rechazos ) {
		add_settings_error(
			'asr_sus_proxies_confianza',
			'asr_sus_proxies',
			sprintf(
				/* translators: %s: entradas descartadas. */
				__( 'Proxies descartados por no ser válidos: %s', 'asr-suscripcion' ),
				implode( ', ', $rechazos )
			)
		);
	}
	return implode( ', ', $validas );
}

add_action(
	'admin_menu',
	static function (): void {
		add_options_page(
			__( 'Suscripción a comunicados', 'asr-suscripcion' ),
			__( 'Suscripción', 'asr-suscripcion' ),
			'manage_options',
			'asr-suscripcion',
			'asr_sus_pagina_ajustes'
		);
	}
);

/**
 * Pinta la página de ajustes.
 */
function asr_sus_pagina_ajustes(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	?>
	<div class="wrap">
		<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
		<form method="post" action="options.php">
			<?php settings_fields( 'asr_sus' ); ?>
			<table class="form-table" role="presentation">
				<?php foreach ( asr_sus_campos_ajustes() as $clave => $campo ) : ?>
					<tr>
						<th scope="row"><label for="asr_sus_<?php echo esc_attr( $clave ); ?>"><?php echo esc_html( $campo['etiqueta'] ); ?></label></th>
						<td>
							<input class="regular-text" type="<?php echo esc_attr( $campo['tipo'] ); ?>" id="asr_sus_<?php echo esc_attr( $clave ); ?>" name="asr_sus_<?php echo esc_attr( $clave ); ?>" value="<?php echo esc_attr( asr_sus_ajuste( $clave ) ); ?>">
							<?php if ( '' !== $campo['ayuda'] ) : ?>
								<p class="description"><?php echo esc_html( $campo['ayuda'] ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Al desinstalar', 'asr-suscripcion' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="asr_sus_borrar_al_desinstalar" value="1" <?php checked( (bool) get_option( 'asr_sus_borrar_al_desinstalar', 0 ) ); ?>>
							<?php esc_html_e( 'Borrar también las tablas de suscriptores y envíos (la lista de supresión y su sal se conservan siempre)', 'asr-suscripcion' ); ?>
						</label>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
	</div>
	<?php
}

/**
 * Tamaño de lote del envío (1–500) y pausa entre lotes en segundos (60–7200).
 *
 * @return array{tamano:int, pausa:int}
 */
function asr_sus_ajustes_lote(): array {
	return array(
		'tamano' => max( 1, min( 500, (int) asr_sus_ajuste( 'lote_tamano' ) ) ),
		'pausa'  => max( 1, min( 120, (int) asr_sus_ajuste( 'lote_pausa' ) ) ) * MINUTE_IN_SECONDS,
	);
}
