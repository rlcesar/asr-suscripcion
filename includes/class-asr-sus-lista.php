<?php
/**
 * Listado de suscriptores (WP_List_Table) del panel de administración.
 *
 * @package Asr_Suscripcion
 */

// Consultas directas a tablas propias: no hay API del núcleo para ellas.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tabla paginada de suscriptores con búsqueda, filtros y acciones.
 */
class Asr_Sus_Lista extends WP_List_Table {

	/**
	 * Filtros activos.
	 *
	 * @var array{estado:string, idioma:string, buscar:string}
	 */
	private array $filtro;

	/**
	 * Constructor.
	 *
	 * @param array{estado:string, idioma:string, buscar:string} $filtro Filtros.
	 */
	public function __construct( array $filtro ) {
		parent::__construct(
			array(
				'singular' => 'suscriptor',
				'plural'   => 'suscriptores',
				'ajax'     => false,
			)
		);
		$this->filtro = $filtro;
	}

	/**
	 * Columnas.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'cb'                 => '<input type="checkbox">',
			'email'              => __( 'Correo', 'asr-suscripcion' ),
			'medio'              => __( 'Medio', 'asr-suscripcion' ),
			'idioma'             => __( 'Idioma', 'asr-suscripcion' ),
			'estado'             => __( 'Estado', 'asr-suscripcion' ),
			'origen'             => __( 'Origen', 'asr-suscripcion' ),
			'consentimiento_ref' => __( 'Consentimiento', 'asr-suscripcion' ),
			'fecha_alta'         => __( 'Alta', 'asr-suscripcion' ),
			'fecha_confirmacion' => __( 'Confirmación', 'asr-suscripcion' ),
			'fecha_baja'         => __( 'Baja', 'asr-suscripcion' ),
		);
	}

	/**
	 * Columnas ordenables.
	 *
	 * @return array<string, array{0:string, 1:bool}>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'email'      => array( 'email', false ),
			'estado'     => array( 'estado', false ),
			'fecha_alta' => array( 'fecha_alta', true ),
		);
	}

	/**
	 * Preparar datos de la página actual.
	 */
	public function prepare_items(): void {
		global $wpdb;
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'email' );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- solo lectura (orden y página).
		$orden   = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'fecha_alta';
		$orden   = in_array( $orden, array( 'email', 'estado', 'fecha_alta' ), true ) ? $orden : 'fecha_alta';
		$sentido = ( isset( $_GET['order'] ) && 'asc' === strtolower( sanitize_key( wp_unslash( $_GET['order'] ) ) ) ) ? 'ASC' : 'DESC';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$pagina = $this->get_pagenum();
		$where  = asr_sus_where( $this->filtro );
		$total  = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . asr_sus_tabla() . " WHERE {$where}" );
		// Columna y sentido salen de listas blancas.
		$this->items = (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM ' . asr_sus_tabla() . " WHERE {$where} ORDER BY {$orden} {$sentido}, id DESC LIMIT %d OFFSET %d", ASR_SUS_POR_PAGINA, ( $pagina - 1 ) * ASR_SUS_POR_PAGINA )
		);
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => ASR_SUS_POR_PAGINA,
			)
		);
	}

	/**
	 * Acciones en masa.
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions(): array {
		return array(
			'baja'     => __( 'Dar de baja', 'asr-suscripcion' ),
			'reenviar' => __( 'Reenviar confirmación', 'asr-suscripcion' ),
			'borrar'   => __( 'Borrar definitivamente', 'asr-suscripcion' ),
		);
	}

	/**
	 * Filtros por estado e idioma sobre la tabla (en un formulario GET propio).
	 *
	 * @param string $which `top` o `bottom`.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		$base = array_filter( array( 's' => $this->filtro['buscar'] ), 'strlen' );
		echo '<div class="alignleft actions asr-sus-filtros">';
		$this->enlaces_filtro( 'estado', asr_sus_estados_texto(), $base, __( 'Estado:', 'asr-suscripcion' ) );
		$this->enlaces_filtro(
			'idioma',
			array(
				'es' => 'ES',
				'en' => 'EN',
			),
			$base,
			__( 'Idioma:', 'asr-suscripcion' )
		);
		echo '</div>';
	}

	/**
	 * Enlaces de filtro (el activo va marcado con aria-current).
	 *
	 * @param string                $clave   Clave del filtro.
	 * @param array<string, string> $opciones Valor => texto.
	 * @param array<string, string> $base    Parámetros que se conservan.
	 * @param string                $titulo  Título del grupo.
	 */
	private function enlaces_filtro( string $clave, array $opciones, array $base, string $titulo ): void {
		$otro = 'estado' === $clave ? 'idioma' : 'estado';
		if ( '' !== $this->filtro[ $otro ] ) {
			$base[ $otro ] = $this->filtro[ $otro ];
		}
		echo '<span class="asr-sus-grupo"><strong>' . esc_html( $titulo ) . '</strong> ';
		$todos = '' === $this->filtro[ $clave ];
		printf( '<a href="%s"%s>%s</a>', esc_url( asr_sus_url_panel( 'suscriptores', $base ) ), $todos ? ' aria-current="true" class="asr-sus-activo"' : '', esc_html__( 'Todos', 'asr-suscripcion' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- atributos fijos.
		foreach ( $opciones as $valor => $texto ) {
			$actual = $this->filtro[ $clave ] === $valor;
			printf( ' | <a href="%s"%s>%s</a>', esc_url( asr_sus_url_panel( 'suscriptores', array_merge( $base, array( $clave => $valor ) ) ) ), $actual ? ' aria-current="true" class="asr-sus-activo"' : '', esc_html( $texto ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- atributos fijos.
		}
		echo '</span> ';
	}

	/**
	 * Casilla de selección.
	 *
	 * @param object $item Fila.
	 * @return string
	 */
	protected function column_cb( $item ): string {
		return sprintf(
			'<input type="checkbox" name="ids[]" value="%1$d" aria-label="%2$s">',
			(int) $item->id,
			/* translators: %s: correo. */
			esc_attr( sprintf( __( 'Seleccionar %s', 'asr-suscripcion' ), $item->email ) )
		);
	}

	/**
	 * Columna del correo con las acciones por fila (llevan a la confirmación).
	 *
	 * @param object $item Fila.
	 * @return string
	 */
	protected function column_email( $item ): string {
		$base = array_filter( $this->filtro, 'strlen' );
		$mk   = static function ( string $accion ) use ( $item, $base ): string {
			return esc_url( asr_sus_url_panel( 'suscriptores', array_merge( $base, array( 'confirmar' => $accion, 'ids' => (string) (int) $item->id ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		};
		$acc  = array();
		if ( 'pendiente' === $item->estado ) {
			$acc['reenviar'] = '<a href="' . $mk( 'reenviar' ) . '">' . esc_html__( 'Reenviar confirmación', 'asr-suscripcion' ) . '</a>';
		}
		if ( 'baja' !== $item->estado ) {
			$acc['baja'] = '<a href="' . $mk( 'baja' ) . '">' . esc_html__( 'Dar de baja', 'asr-suscripcion' ) . '</a>';
		}
		$acc['borrar'] = '<a class="submitdelete" href="' . $mk( 'borrar' ) . '">' . esc_html__( 'Borrar', 'asr-suscripcion' ) . '</a>';
		return '<strong>' . esc_html( (string) $item->email ) . '</strong>' . $this->row_actions( $acc );
	}

	/**
	 * Resto de columnas.
	 *
	 * @param object $item        Fila.
	 * @param string $column_name Columna.
	 * @return string
	 */
	protected function column_default( $item, $column_name ): string {
		switch ( $column_name ) {
			case 'idioma':
				return esc_html( strtoupper( (string) $item->idioma ) );
			case 'estado':
				return esc_html( asr_sus_estados_texto()[ $item->estado ] ?? (string) $item->estado );
			case 'fecha_alta':
			case 'fecha_confirmacion':
			case 'fecha_baja':
				return esc_html( asr_sus_fecha_admin( $item->$column_name ) );
			case 'medio':
			case 'origen':
			case 'consentimiento_ref':
				return '' === (string) $item->$column_name ? '—' : esc_html( (string) $item->$column_name );
		}
		return '';
	}

	/**
	 * Mensaje sin filas.
	 */
	public function no_items(): void {
		esc_html_e( 'No hay suscriptores con estos filtros.', 'asr-suscripcion' );
	}
}
