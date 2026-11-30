<?php
/**
 * Automatizaciones: plantillas de correo con variables y bitácora/cola de notificaciones.
 *
 * @package BookingPro
 */

namespace BookingPro\Rest\Controllers;

use BookingPro\Core\Audit;
use BookingPro\Notifications\Templates;
use BookingPro\Rest\BaseController;

defined( 'ABSPATH' ) || exit;

final class AutomationsController extends BaseController {

	public function register_routes(): void {
		$cap = 'bkp_manage_automations';
		register_rest_route( self::NS, '/templates', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'templates' ), 'permission_callback' => $this->can( $cap ) ),
		) );
		register_rest_route( self::NS, '/templates/(?P<key>[a-z_]+)', array(
			array( 'methods' => 'PUT', 'callback' => array( $this, 'save' ), 'permission_callback' => $this->can( $cap ) ),
			array( 'methods' => 'DELETE', 'callback' => array( $this, 'reset' ), 'permission_callback' => $this->can( $cap ) ),
		) );
		register_rest_route( self::NS, '/templates/(?P<key>[a-z_]+)/test', array(
			array( 'methods' => 'POST', 'callback' => array( $this, 'test' ), 'permission_callback' => $this->can( $cap ) ),
		) );
		register_rest_route( self::NS, '/notifications', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'log' ), 'permission_callback' => $this->can( $cap ) ),
		) );
		register_rest_route( self::NS, '/notifications/(?P<id>\d+)/retry', array(
			array( 'methods' => 'POST', 'callback' => array( $this, 'retry' ), 'permission_callback' => $this->can( $cap ) ),
		) );
	}

	public function templates() {
		$out = array();
		foreach ( Templates::all() as $key => $t ) {
			$out[] = array_merge( array( 'key' => $key ), $t );
		}
		$vars = array();
		foreach ( Templates::variables() as $k => $label ) {
			$vars[] = array( 'key' => $k, 'label' => $label );
		}
		return $this->ok( array( 'templates' => $out, 'variables' => $vars ) );
	}

	public function save( \WP_REST_Request $req ) {
		$key = sanitize_key( (string) $req['key'] );
		if ( ! Templates::save( $key, $this->body( $req ) ) ) {
			return $this->not_found();
		}
		Audit::record( 'template.update', 'template', 0, null, array( 'key' => $key ) );
		return $this->templates();
	}

	public function reset( \WP_REST_Request $req ) {
		Templates::reset( sanitize_key( (string) $req['key'] ) );
		Audit::record( 'template.reset', 'template', 0, null, array( 'key' => (string) $req['key'] ) );
		return $this->templates();
	}

	public function test( \WP_REST_Request $req ) {
		$to  = sanitize_email( (string) ( $this->body( $req )['to'] ?? wp_get_current_user()->user_email ) );
		if ( ! is_email( $to ) ) {
			return $this->invalid( array( 'to' => __( 'Correo inválido.', 'booking-pro' ) ) );
		}
		$res = $this->plugin()->notifier()->send_test( sanitize_key( (string) $req['key'] ), $to );
		if ( is_wp_error( $res ) ) {
			return $this->ok( array( 'ok' => false, 'message' => $res->get_error_message() ) );
		}
		return $this->ok( array( 'ok' => true, 'message' => sprintf( /* translators: %s: email */ __( 'Correo de prueba enviado a %s.', 'booking-pro' ), $to ) ) );
	}

	public function log( \WP_REST_Request $req ) {
		$pg    = $this->pagination( $req, 30 );
		$where = array();
		foreach ( array( 'status', 'channel', 'template' ) as $col ) {
			$v = sanitize_key( (string) $req->get_param( $col ) );
			if ( '' !== $v ) {
				$where[ $col ] = $v;
			}
		}
		$res = $this->plugin()->repo( 'notifications' )->query(
			array(
				'where'       => $where,
				'search'      => sanitize_text_field( (string) $req->get_param( 'search' ) ),
				'search_cols' => array( 'recipient', 'subject' ),
				'order_by'    => 'id',
				'order'       => 'DESC',
				'page'        => $pg['page'],
				'per_page'    => $pg['per_page'],
			)
		);
		$labels = Templates::all();
		$items  = array_map(
			static function ( $n ) use ( $labels ) {
				unset( $n['body'], $n['rcpt_hash'] );
				$n['template_label'] = $labels[ $n['template'] ]['label'] ?? $n['template'];
				return $n;
			},
			$res['items']
		);
		return $this->paged( $this->ok( $items ), $res['total'], $pg['per_page'] );
	}

	public function retry( \WP_REST_Request $req ) {
		$repo = $this->plugin()->repo( 'notifications' );
		$n    = $repo->find( (int) $req['id'] );
		if ( ! $n || ! in_array( $n['status'], array( 'failed', 'cancelled' ), true ) ) {
			return $this->not_found();
		}
		$repo->update( (int) $n['id'], array( 'status' => 'pending', 'attempts' => 0, 'scheduled_at' => gmdate( 'Y-m-d H:i:s' ), 'last_error' => '' ) );
		$this->plugin()->notifier()->process_queue( 5 );
		return $this->ok( array( 'queued' => true ) );
	}
}
