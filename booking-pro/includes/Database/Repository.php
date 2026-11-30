<?php
/**
 * Repositorio base: CRUD y consultas filtradas sobre $wpdb, siempre con placeholders.
 *
 * Cada subclase declara fields(): nombre => tipo, donde tipo es uno de
 *   s (string) · d (int) · f (float) · json · dt (datetime UTC)
 * y puede llevar el sufijo "?" si admite NULL (p.ej. "dt?", "f?").
 * Solo los campos declarados se leen/escriben/ordenan/filtran: es la lista blanca
 * que impide inyección por nombre de columna.
 *
 * @package BookingPro
 */

namespace BookingPro\Database;

defined( 'ABSPATH' ) || exit;

abstract class Repository {

	/** Nombre lógico de la tabla (sin prefijo). */
	protected const TABLE = '';

	/** ¿Tiene created_at/updated_at? */
	protected const TIMESTAMPS = true;

	/** @return array<string,string> */
	abstract protected function fields(): array;

	public function table(): string {
		return Schema::table( static::TABLE );
	}

	/** Última clave de error de BD (para respuestas de API). */
	public string $last_error = '';

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	protected function decode( array $row ): array {
		if ( isset( $row['id'] ) ) {
			$row['id'] = (int) $row['id'];
		}
		foreach ( $this->fields() as $name => $type ) {
			if ( ! array_key_exists( $name, $row ) ) {
				continue;
			}
			$nullable = '?' === substr( $type, -1 );
			$base     = rtrim( $type, '?' );
			if ( null === $row[ $name ] ) {
				if ( 'json' === $base ) {
					$row[ $name ] = array();
				}
				continue;
			}
			switch ( $base ) {
				case 'd':
					$row[ $name ] = (int) $row[ $name ];
					break;
				case 'f':
					$row[ $name ] = (float) $row[ $name ];
					break;
				case 'json':
					$decoded      = json_decode( (string) $row[ $name ], true );
					$row[ $name ] = is_array( $decoded ) ? $decoded : array();
					break;
				default:
					if ( $nullable && '' === $row[ $name ] ) {
						$row[ $name ] = null;
					}
			}
		}
		return $row;
	}

	/** @return array<string,mixed>|null */
	public function find( int $id ): ?array {
		global $wpdb;
		$table = $this->table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? $this->decode( $row ) : null;
	}

	/**
	 * @param mixed $value
	 * @return array<string,mixed>|null
	 */
	public function find_by( string $column, $value ): ?array {
		global $wpdb;
		$fmt = $this->placeholder( $column );
		if ( null === $fmt ) {
			return null;
		}
		$table = $this->table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$column} = {$fmt} LIMIT 1", $value ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		return $row ? $this->decode( $row ) : null;
	}

	/**
	 * @param int[] $ids
	 * @return array<int,array<string,mixed>> indexado por id
	 */
	public function find_many( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$table = $this->table();
		$ph    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE id IN ({$ph})", $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$row                 = $this->decode( $row );
			$out[ $row['id'] ]   = $row;
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $data
	 * @return int ID insertado, 0 si falla.
	 */
	public function insert( array $data ): int {
		global $wpdb;
		[ $values, $formats ] = $this->prepare_data( $data, true );
		$ok                   = $wpdb->insert( $this->table(), $values, $formats );
		if ( false === $ok ) {
			$this->last_error = (string) $wpdb->last_error;
			return 0;
		}
		return (int) $wpdb->insert_id;
	}

	/** @param array<string,mixed> $data */
	public function update( int $id, array $data ): bool {
		global $wpdb;
		[ $values, $formats ] = $this->prepare_data( $data, false );
		if ( ! $values ) {
			return true;
		}
		$ok = $wpdb->update( $this->table(), $values, array( 'id' => $id ), $formats, array( '%d' ) );
		if ( false === $ok ) {
			$this->last_error = (string) $wpdb->last_error;
			return false;
		}
		return true;
	}

	public function delete( int $id ): bool {
		global $wpdb;
		return false !== $wpdb->delete( $this->table(), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array{0:array<string,mixed>,1:string[]}
	 */
	private function prepare_data( array $data, bool $creating ): array {
		$values  = array();
		$formats = array();
		foreach ( $this->fields() as $name => $type ) {
			if ( ! array_key_exists( $name, $data ) ) {
				continue;
			}
			$nullable = '?' === substr( $type, -1 );
			$base     = rtrim( $type, '?' );
			$val      = $data[ $name ];
			if ( null === $val || ( $nullable && '' === $val ) ) {
				if ( $nullable ) {
					$values[ $name ] = null;
					$formats[]       = '%s';
					continue;
				}
				$val = 'd' === $base || 'f' === $base ? 0 : '';
			}
			switch ( $base ) {
				case 'd':
					$values[ $name ] = (int) $val;
					$formats[]       = '%d';
					break;
				case 'f':
					$values[ $name ] = (float) $val;
					$formats[]       = '%f';
					break;
				case 'json':
					$values[ $name ] = is_string( $val ) ? $val : wp_json_encode( $val, JSON_UNESCAPED_UNICODE );
					$formats[]       = '%s';
					break;
				default:
					$values[ $name ] = (string) $val;
					$formats[]       = '%s';
			}
		}
		if ( static::TIMESTAMPS ) {
			$now = gmdate( 'Y-m-d H:i:s' );
			if ( $creating && ! isset( $values['created_at'] ) ) {
				$values['created_at'] = $now;
				$formats[]            = '%s';
			}
			if ( ! isset( $values['updated_at'] ) ) {
				$values['updated_at'] = $now;
				$formats[]            = '%s';
			}
		}
		return array( $values, $formats );
	}

	protected function placeholder( string $column ): ?string {
		if ( 'id' === $column ) {
			return '%d';
		}
		if ( in_array( $column, array( 'created_at', 'updated_at' ), true ) ) {
			return '%s';
		}
		$fields = $this->fields();
		if ( ! isset( $fields[ $column ] ) ) {
			return null;
		}
		switch ( rtrim( $fields[ $column ], '?' ) ) {
			case 'd':
				return '%d';
			case 'f':
				return '%f';
			default:
				return '%s';
		}
	}

	/**
	 * Construye WHERE a partir de condiciones.
	 *
	 * Formatos: ['status' => 'active'] · ['status' => ['a','b']] (IN) · ['start_at', '>=', $v]
	 * Operadores: = != > >= < <= IN NOT IN LIKE IS NULL IS NOT NULL
	 *
	 * @param array<int|string,mixed> $conds
	 * @param string[]                $search_cols Columnas para búsqueda LIKE.
	 * @return array{0:string,1:array<int,mixed>}
	 */
	protected function build_where( array $conds, string $search = '', array $search_cols = array() ): array {
		global $wpdb;
		$sql  = array();
		$args = array();

		foreach ( $conds as $key => $cond ) {
			if ( is_string( $key ) ) {
				$col = $key;
				$op  = is_array( $cond ) ? 'IN' : '=';
				$val = $cond;
			} else {
				$col = (string) $cond[0];
				$op  = strtoupper( (string) $cond[1] );
				$val = $cond[2] ?? null;
			}
			$fmt = $this->placeholder( $col );
			if ( null === $fmt ) {
				continue;
			}
			if ( 'IS NULL' === $op || 'IS NOT NULL' === $op ) {
				$sql[] = "{$col} {$op}";
				continue;
			}
			if ( 'IN' === $op || 'NOT IN' === $op ) {
				$val = array_values( (array) $val );
				if ( ! $val ) {
					$sql[] = 'IN' === $op ? '1=0' : '1=1';
					continue;
				}
				$sql[] = "{$col} {$op} (" . implode( ',', array_fill( 0, count( $val ), $fmt ) ) . ')';
				array_push( $args, ...$val );
				continue;
			}
			if ( ! in_array( $op, array( '=', '!=', '>', '>=', '<', '<=', 'LIKE' ), true ) ) {
				continue;
			}
			$sql[]  = "{$col} {$op} {$fmt}";
			$args[] = $val;
		}

		if ( '' !== $search && $search_cols ) {
			$like  = '%' . $wpdb->esc_like( $search ) . '%';
			$parts = array();
			foreach ( $search_cols as $col ) {
				if ( null !== $this->placeholder( $col ) ) {
					$parts[] = "{$col} LIKE %s";
					$args[]  = $like;
				}
			}
			if ( $parts ) {
				$sql[] = '(' . implode( ' OR ', $parts ) . ')';
			}
		}

		return array( $sql ? 'WHERE ' . implode( ' AND ', $sql ) : '', $args );
	}

	/**
	 * Lista paginada.
	 *
	 * @param array<string,mixed> $args where, search, search_cols, order_by, order, page, per_page (0 = todo)
	 * @return array{items:array<int,array<string,mixed>>,total:int}
	 */
	public function query( array $args = array() ): array {
		global $wpdb;
		$table = $this->table();
		[ $where, $params ] = $this->build_where(
			(array) ( $args['where'] ?? array() ),
			(string) ( $args['search'] ?? '' ),
			(array) ( $args['search_cols'] ?? array() )
		);

		$order_by = (string) ( $args['order_by'] ?? 'id' );
		if ( 'id' !== $order_by && null === $this->placeholder( $order_by ) ) {
			$order_by = 'id';
		}
		$order = 'ASC' === strtoupper( (string) ( $args['order'] ?? 'DESC' ) ) ? 'ASC' : 'DESC';

		$count_sql = "SELECT COUNT(*) FROM {$table} {$where}";
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$sql      = "SELECT * FROM {$table} {$where} ORDER BY {$order_by} {$order}, id {$order}";
		$per_page = (int) ( $args['per_page'] ?? 50 );
		if ( $per_page > 0 ) {
			$per_page = min( 500, $per_page );
			$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
			$sql     .= ' LIMIT %d OFFSET %d';
			$params[] = $per_page;
			$params[] = ( $page - 1 ) * $per_page;
		}
		$rows = $params ? $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return array(
			'items' => array_map( array( $this, 'decode' ), (array) $rows ),
			'total' => $total,
		);
	}

	/** @param array<int|string,mixed> $conds */
	public function count( array $conds = array() ): int {
		global $wpdb;
		$table              = $this->table();
		[ $where, $params ] = $this->build_where( $conds );
		$sql                = "SELECT COUNT(*) FROM {$table} {$where}";
		return (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $sql, $params ) ) : $wpdb->get_var( $sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Reemplaza el conjunto de filas de una tabla pivote.
	 *
	 * @param string                       $pivot      Nombre lógico de la tabla pivote.
	 * @param string                       $key_col    Columna que apunta a esta entidad.
	 * @param int                          $key        ID de esta entidad.
	 * @param string                       $other_col  Columna del otro lado.
	 * @param array<int,int|array<string,mixed>> $others Lista de IDs o ['id'=>…, extra cols…].
	 * @param string[]                     $extra_cols Columnas extra permitidas en la fila.
	 */
	protected function sync_pivot( string $pivot, string $key_col, int $key, string $other_col, array $others, array $extra_cols = array() ): void {
		global $wpdb;
		$table = Schema::table( $pivot );
		$wpdb->delete( $table, array( $key_col => $key ), array( '%d' ) );
		$seen = array();
		foreach ( $others as $item ) {
			$id = is_array( $item ) ? (int) ( $item['id'] ?? 0 ) : (int) $item;
			if ( $id <= 0 || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$row         = array( $key_col => $key, $other_col => $id );
			$formats     = array( '%d', '%d' );
			if ( is_array( $item ) ) {
				foreach ( $extra_cols as $col ) {
					if ( array_key_exists( $col, $item ) ) {
						$row[ $col ] = ( '' === $item[ $col ] ) ? null : $item[ $col ];
						$formats[]   = '%s';
					}
				}
			}
			$wpdb->insert( $table, $row, $formats );
		}
	}
}
