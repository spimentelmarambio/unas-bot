<?php
/**
 * Cliente de la API de Google Calendar v3 (eventos, listado, calendarios).
 *
 * @package BookingPro
 */

namespace BookingPro\Integrations\Google;

use BookingPro\Core\Logger;
use BookingPro\Support\Http;

defined( 'ABSPATH' ) || exit;

final class CalendarApi {

	private const BASE = 'https://www.googleapis.com/calendar/v3';

	/** @var array<string,mixed> */
	private array $account;

	/** @param array<string,mixed> $account */
	public function __construct( array $account ) {
		$this->account = $account;
	}

	/**
	 * @param array<string,scalar>      $query
	 * @param array<string,mixed>|null  $body
	 * @return array{status:int,body:array<string,mixed>}|\WP_Error
	 */
	public function request( string $method, string $path, array $query = array(), ?array $body = null ) {
		$token = OAuth::access_token( $this->account );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$url = self::BASE . $path . ( $query ? '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) : '' );
		$res = Http::request( $method, $url, array( 'Authorization' => 'Bearer ' . $token ), $body );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$data = is_array( $res['body'] ) ? $res['body'] : array();
		if ( $res['status'] >= 400 ) {
			$msg = (string) ( $data['error']['message'] ?? 'HTTP ' . $res['status'] );
			if ( ! in_array( $res['status'], array( 404, 410 ), true ) ) {
				Logger::warning( 'google', 'Error de Calendar API', array( 'http' => $res['status'], 'path' => $path, 'error' => $msg ) );
			}
			return new \WP_Error( 'bkp_google_api', $msg, array( 'http' => $res['status'] ) );
		}
		return array( 'status' => $res['status'], 'body' => $data );
	}

	private function cal(): string {
		return rawurlencode( (string) ( $this->account['calendar_id'] ?: 'primary' ) );
	}

	/**
	 * @param array<string,mixed> $event
	 * @return array<string,mixed>|\WP_Error Evento creado.
	 */
	public function insert_event( array $event, bool $with_meet ) {
		$q = array( 'sendUpdates' => 'none' );
		if ( $with_meet ) {
			$q['conferenceDataVersion'] = 1;
		}
		$res = $this->request( 'POST', '/calendars/' . $this->cal() . '/events', $q, $event );
		return is_wp_error( $res ) ? $res : $res['body'];
	}

	/**
	 * @param array<string,mixed> $patch
	 * @return array<string,mixed>|\WP_Error
	 */
	public function patch_event( string $event_id, array $patch ) {
		$res = $this->request( 'PATCH', '/calendars/' . $this->cal() . '/events/' . rawurlencode( $event_id ), array( 'sendUpdates' => 'none' ), $patch );
		return is_wp_error( $res ) ? $res : $res['body'];
	}

	/** @return array<string,mixed>|\WP_Error */
	public function get_event( string $event_id ) {
		$res = $this->request( 'GET', '/calendars/' . $this->cal() . '/events/' . rawurlencode( $event_id ) );
		return is_wp_error( $res ) ? $res : $res['body'];
	}

	/** @return true|\WP_Error (404/410 cuentan como éxito: ya no existe) */
	public function delete_event( string $event_id ) {
		$res = $this->request( 'DELETE', '/calendars/' . $this->cal() . '/events/' . rawurlencode( $event_id ), array( 'sendUpdates' => 'none' ) );
		if ( is_wp_error( $res ) ) {
			$d = $res->get_error_data();
			if ( is_array( $d ) && in_array( (int) ( $d['http'] ?? 0 ), array( 404, 410 ), true ) ) {
				return true;
			}
			return $res;
		}
		return true;
	}

	/**
	 * Lista eventos (con paginación). Con syncToken devuelve solo cambios.
	 *
	 * @param array<string,scalar> $query
	 * @return array{items:array<int,array<string,mixed>>,next_sync_token:string}|\WP_Error
	 */
	public function list_events( array $query ) {
		$items = array();
		$token = '';
		for ( $page = 0; $page < 10; $page++ ) {
			$res = $this->request( 'GET', '/calendars/' . $this->cal() . '/events', $query );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$items = array_merge( $items, (array) ( $res['body']['items'] ?? array() ) );
			if ( ! empty( $res['body']['nextPageToken'] ) ) {
				$query['pageToken'] = (string) $res['body']['nextPageToken'];
				continue;
			}
			$token = (string) ( $res['body']['nextSyncToken'] ?? '' );
			break;
		}
		return array( 'items' => $items, 'next_sync_token' => $token );
	}

	/** @return array<int,array<string,mixed>>|\WP_Error */
	public function list_calendars() {
		$res = $this->request( 'GET', '/users/me/calendarList', array( 'minAccessRole' => 'writer', 'maxResults' => 100 ) );
		return is_wp_error( $res ) ? $res : (array) ( $res['body']['items'] ?? array() );
	}
}
