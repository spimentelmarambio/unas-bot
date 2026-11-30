<?php
/**
 * CRUD genérico para entidades simples (sucursales, servicios, profesionales, cupones…).
 * Las subclases definen: repo, base, capacidad, reglas de saneamiento y hooks de guardado.
 *
 * @package BookingPro
 */

namespace BookingPro\Rest;

use BookingPro\Core\Audit;
use BookingPro\Database\Repository;

defined( 'ABSPATH' ) || exit;

abstract class CrudController extends BaseController {

	/** Ruta base, p.ej. "branches". */
	abstract protected function base(): string;

	abstract protected function repo(): Repository;

	/** Capacidad para ver/gestionar. */
	abstract protected function cap(): string;

	/** @return array<string,array<string,mixed>> */
	abstract protected function rules(): array;

	/** Etiqueta para auditoría (p.ej. "branch"). */
	abstract protected function object_type(): string;

	/** Columnas de búsqueda LIKE. @return string[] */
	protected function search_cols(): array {
		return array( 'name' );
	}

	/** Orden por defecto. @return array{0:string,1:string} */
	protected function default_order(): array {
		return array( 'sort_order', 'ASC' );
	}

	/** Prepara la fila para la UI. @param array<string,mixed> $row @return array<string,mixed> */
	protected function present( array $row ): array {
		return $row;
	}

	/** Ajustes finales antes de guardar. @param array<string,mixed> $data @param array<string,mixed>|null $existing @return array<string,mixed>|\WP_Error */
	protected function before_save( array $data, ?array $existing, \WP_REST_Request $req ) {
		return $data;
	}

	/**
	 * Guarda relaciones (pivotes, horarios…). Devuelve un WP_Error para informar un fallo.
	 *
	 * @param array<string,mixed> $body
	 * @return true|\WP_Error
	 */
	protected function after_save( int $id, array $body, bool $created ) {
		return true;
	}

	/** @return true|\WP_Error */
	protected function before_delete( array $row ) {
		return true;
	}

	public function register_routes(): void {
		$base = '/' . $this->base();
		register_rest_route(
			self::NS,
			$base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => $this->can( $this->read_caps() ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => $this->can( $this->cap() ),
				),
			)
		);
		register_rest_route(
			self::NS,
			$base . '/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => $this->can( $this->read_caps() ),
				),
				array(
					'methods'             => 'PUT,PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => $this->can( $this->cap() ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'destroy' ),
					'permission_callback' => $this->can( $this->cap() ),
				),
			)
		);
	}

	/** Capacidades que pueden LEER la lista (útil para selectores en otras pantallas). @return string[] */
	protected function read_caps(): array {
		return array( $this->cap() );
	}

	public function index( \WP_REST_Request $req ) {
		$pg                     = $this->pagination( $req, 100 );
		[ $order_by, $order ]   = $this->default_order();
		$where                  = $this->filters( $req );
		$res                    = $this->repo()->query(
			array(
				'where'       => $where,
				'search'      => sanitize_text_field( (string) $req->get_param( 'search' ) ),
				'search_cols' => $this->search_cols(),
				'order_by'    => $order_by,
				'order'       => $order,
				'page'        => $pg['page'],
				'per_page'    => $pg['per_page'],
			)
		);
		$items = array_map( fn( $r ) => $this->present( $r ), $res['items'] );
		return $this->paged( $this->ok( $items ), $res['total'], $pg['per_page'] );
	}

	/** Filtros WHERE desde la query string. @return array<int|string,mixed> */
	protected function filters( \WP_REST_Request $req ): array {
		$where  = array();
		$status = sanitize_key( (string) $req->get_param( 'status' ) );
		if ( '' !== $status ) {
			$where['status'] = $status;
		}
		return $where;
	}

	public function show( \WP_REST_Request $req ) {
		$row = $this->repo()->find( (int) $req['id'] );
		return $row ? $this->ok( $this->present( $row ) ) : $this->not_found();
	}

	public function create( \WP_REST_Request $req ) {
		return $this->save( $req, null );
	}

	public function update( \WP_REST_Request $req ) {
		$existing = $this->repo()->find( (int) $req['id'] );
		if ( ! $existing ) {
			return $this->not_found();
		}
		return $this->save( $req, $existing );
	}

	/** @param array<string,mixed>|null $existing */
	private function save( \WP_REST_Request $req, ?array $existing ) {
		$body                = $this->body( $req );
		[ $data, $errors ]   = Input::clean( $this->rules(), $body, null === $existing );
		if ( $errors ) {
			return $this->invalid( $errors );
		}
		$data = $this->before_save( $data, $existing, $req );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		if ( $existing ) {
			if ( ! $this->repo()->update( (int) $existing['id'], $data ) ) {
				return new \WP_Error( 'bkp_db', __( 'No se pudo guardar.', 'booking-pro' ), array( 'status' => 500 ) );
			}
			$id = (int) $existing['id'];
			Audit::record( $this->object_type() . '.update', $this->object_type(), $id, array_intersect_key( $existing, $data ), $data );
		} else {
			$id = $this->repo()->insert( $data );
			if ( ! $id ) {
				return new \WP_Error( 'bkp_db', __( 'No se pudo guardar.', 'booking-pro' ), array( 'status' => 500 ) );
			}
			Audit::record( $this->object_type() . '.create', $this->object_type(), $id, null, $data );
		}
		$after = $this->after_save( $id, $body, null === $existing );
		if ( is_wp_error( $after ) ) {
			return $after;
		}
		return $this->ok( $this->present( (array) $this->repo()->find( $id ) ), $existing ? 200 : 201 );
	}

	public function destroy( \WP_REST_Request $req ) {
		$row = $this->repo()->find( (int) $req['id'] );
		if ( ! $row ) {
			return $this->not_found();
		}
		$can = $this->before_delete( $row );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$this->repo()->delete( (int) $row['id'] );
		Audit::record( $this->object_type() . '.delete', $this->object_type(), (int) $row['id'], $row, null );
		return $this->ok( array( 'deleted' => true ) );
	}
}
