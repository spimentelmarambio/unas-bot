<?php
/**
 * Sincronización bidireccional con Google Calendar.
 *
 * Saliente (plugin → Google): crea/actualiza/borra el evento de cada reserva en el calendario
 * del profesional, con Google Meet para servicios online.
 * Entrante (Google → plugin): (1) los eventos ajenos del calendario bloquean la disponibilidad
 * (lectura en tiempo real, con caché corta); (2) los cambios o borrados de eventos creados por
 * el plugin se sincronizan con la reserva mediante sincronización incremental (syncToken).
 *
 * @package BookingPro
 */

namespace BookingPro\Integrations\Google;

use BookingPro\Booking\Statuses;
use BookingPro\Core\Logger;
use BookingPro\Core\Settings;
use BookingPro\Plugin;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class CalendarSync {

	private const JOBS_OPTION = 'bkp_google_jobs';
	private const MAX_JOBS    = 300;

	private Plugin $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/** @return array<string,mixed>|null Cuenta activa que corresponde al profesional. */
	public function account_for( int $professional_id ): ?array {
		$acc = $professional_id ? $this->plugin->repo( 'google_accounts' )->for_professional( $professional_id ) : null;
		return ( $acc && 'active' === $acc['status'] ) ? $acc : null;
	}

	/* ---------------------------------------------------------------------------------------
	 * Cola persistente de trabajos salientes (con reintentos)
	 * ------------------------------------------------------------------------------------ */

	public function enqueue( int $booking_id, string $action ): void {
		$booking = $this->plugin->bookings()->find( $booking_id );
		if ( ! $booking || ( ! $this->account_for( (int) $booking['professional_id'] ) && '' === $booking['google_event_id'] ) ) {
			return;
		}
		$jobs = (array) get_option( self::JOBS_OPTION, array() );
		if ( 'delete' === $action ) {
			unset( $jobs[ $booking_id . ':upsert' ] );
		} elseif ( isset( $jobs[ $booking_id . ':delete' ] ) ) {
			return;
		}
		$jobs[ $booking_id . ':' . $action ] = array( 'b' => $booking_id, 'a' => $action, 'n' => 0, 't' => 0 );
		update_option( self::JOBS_OPTION, array_slice( $jobs, -self::MAX_JOBS, null, true ), false );
	}

	public function run_jobs( int $limit = 10 ): void {
		$jobs = (array) get_option( self::JOBS_OPTION, array() );
		if ( ! $jobs ) {
			return;
		}
		$done = 0;
		foreach ( $jobs as $key => $job ) {
			if ( $done >= $limit ) {
				break;
			}
			if ( (int) $job['t'] > time() ) {
				continue;
			}
			++$done;
			$res = 'delete' === $job['a'] ? $this->delete_event( (int) $job['b'] ) : $this->upsert_event( (int) $job['b'] );
			if ( true === $res ) {
				unset( $jobs[ $key ] );
				continue;
			}
			$job['n'] = (int) $job['n'] + 1;
			if ( $job['n'] >= 6 ) {
				Logger::error( 'google', 'Se agotaron los reintentos de sincronización', array( 'booking_id' => $job['b'], 'action' => $job['a'], 'error' => is_wp_error( $res ) ? $res->get_error_message() : '' ) );
				unset( $jobs[ $key ] );
				continue;
			}
			$job['t']      = time() + (int) pow( 2, $job['n'] ) * 30;
			$jobs[ $key ] = $job;
		}
		update_option( self::JOBS_OPTION, $jobs, false );
	}

	/* ---------------------------------------------------------------------------------------
	 * Saliente
	 * ------------------------------------------------------------------------------------ */

	/** @return true|\WP_Error */
	public function upsert_event( int $booking_id ) {
		$b = $this->plugin->booking_service()->get( $booking_id );
		if ( ! $b ) {
			return true;
		}
		if ( ! in_array( $b['status'], array( Statuses::CONFIRMED, Statuses::PENDING, Statuses::COMPLETED ), true ) ) {
			return $this->delete_event( $booking_id );
		}
		$account = $this->account_for( (int) $b['professional_id'] );
		if ( ! $account ) {
			return true; // Sin cuenta conectada: nada que sincronizar.
		}
		$service = $this->plugin->services()->find( (int) $b['service_id'] ) ?? array();
		$online  = ! empty( $service['is_online'] ) && Settings::bool( 'google.meet_enabled' );
		$event   = $this->build_event( $b, $service, $online );
		$api     = new CalendarApi( $account );

		if ( '' !== $b['google_event_id'] && (int) $b['google_account_id'] === (int) $account['id'] ) {
			$res = $api->patch_event( $b['google_event_id'], $event );
			if ( ! is_wp_error( $res ) ) {
				return true;
			}
			$d = $res->get_error_data();
			if ( ! is_array( $d ) || ! in_array( (int) ( $d['http'] ?? 0 ), array( 404, 410 ), true ) ) {
				return $res;
			}
			// El evento fue borrado en Google: se vuelve a crear.
		}

		if ( $online ) {
			$event['conferenceData'] = array(
				'createRequest' => array(
					'requestId'             => 'bkp-' . $b['code'] . '-' . wp_generate_password( 6, false ),
					'conferenceSolutionKey' => array( 'type' => 'hangoutsMeet' ),
				),
			);
		}
		$created = $api->insert_event( $event, $online );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		$update = array( 'google_event_id' => (string) $created['id'], 'google_account_id' => (int) $account['id'] );
		if ( $online ) {
			$link = $this->meet_link( $created );
			for ( $i = 0; '' === $link && $i < 2; $i++ ) { // Meet puede tardar un instante en estar listo.
				sleep( 1 );
				$fresh = $api->get_event( (string) $created['id'] );
				$link  = is_wp_error( $fresh ) ? '' : $this->meet_link( $fresh );
			}
			if ( '' !== $link ) {
				$update['meeting_url'] = $link;
			}
		}
		$this->plugin->bookings()->update( $booking_id, $update );
		return true;
	}

	/** @return true|\WP_Error */
	public function delete_event( int $booking_id ) {
		$b = $this->plugin->bookings()->find( $booking_id );
		if ( ! $b || '' === $b['google_event_id'] ) {
			return true;
		}
		$account = $b['google_account_id'] ? $this->plugin->repo( 'google_accounts' )->find( (int) $b['google_account_id'] ) : $this->account_for( (int) $b['professional_id'] );
		if ( ! $account ) {
			return true;
		}
		$res = ( new CalendarApi( $account ) )->delete_event( (string) $b['google_event_id'] );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$this->plugin->bookings()->update( $booking_id, array( 'google_event_id' => '' ) );
		return true;
	}

	/**
	 * @param array<string,mixed> $b
	 * @param array<string,mixed> $service
	 * @return array<string,mixed>
	 */
	private function build_event( array $b, array $service, bool $online ): array {
		$customer = $this->plugin->customers()->find( (int) $b['customer_id'] ) ?? array();
		$branch   = $this->plugin->branches()->find( (int) $b['branch_id'] ) ?? array();
		$tz       = (string) $b['timezone'];
		$name     = trim( ( $customer['first_name'] ?? '' ) . ' ' . ( $customer['last_name'] ?? '' ) );

		$lines = array(
			sprintf( /* translators: %s: booking code */ __( 'Reserva %s', 'booking-pro' ), $b['code'] ),
			sprintf( /* translators: %s: customer name */ __( 'Cliente: %s', 'booking-pro' ), $name ),
		);
		if ( ! empty( $customer['phone'] ) ) {
			$lines[] = sprintf( /* translators: %s: phone */ __( 'Teléfono: %s', 'booking-pro' ), $customer['phone'] );
		}
		if ( ! empty( $b['notes'] ) ) {
			$lines[] = sprintf( /* translators: %s: notes */ __( 'Notas: %s', 'booking-pro' ), $b['notes'] );
		}
		$event = array(
			'summary'            => ( $service['name'] ?? __( 'Reserva', 'booking-pro' ) ) . ' · ' . $name,
			'description'        => implode( "\n", $lines ),
			'location'           => $online ? '' : trim( implode( ', ', array_filter( array( $branch['name'] ?? '', $branch['address'] ?? '', $branch['city'] ?? '' ) ) ) ),
			'start'              => array( 'dateTime' => Tz::rfc3339( (int) $b['start_ts'], $tz ), 'timeZone' => $tz ),
			'end'                => array( 'dateTime' => Tz::rfc3339( (int) $b['end_ts'], $tz ), 'timeZone' => $tz ),
			'status'             => Statuses::PENDING === $b['status'] ? 'tentative' : 'confirmed',
			'extendedProperties' => array( 'private' => array( 'bkp_booking_id' => (string) $b['id'], 'bkp_code' => (string) $b['code'] ) ),
			'reminders'          => array( 'useDefault' => true ),
		);
		// El cliente como invitado permite entrar a Meet sin "pedir acceso"; sendUpdates=none evita correos duplicados.
		if ( $online && is_email( $customer['email'] ?? '' ) ) {
			$event['attendees'] = array( array( 'email' => $customer['email'], 'displayName' => $name ) );
		}
		return $event;
	}

	/** @param array<string,mixed> $event */
	private function meet_link( array $event ): string {
		if ( ! empty( $event['hangoutLink'] ) ) {
			return esc_url_raw( (string) $event['hangoutLink'] );
		}
		foreach ( (array) ( $event['conferenceData']['entryPoints'] ?? array() ) as $ep ) {
			if ( 'video' === ( $ep['entryPointType'] ?? '' ) && ! empty( $ep['uri'] ) ) {
				return esc_url_raw( (string) $ep['uri'] );
			}
		}
		return '';
	}

	/* ---------------------------------------------------------------------------------------
	 * Entrante: ocupación en tiempo real
	 * ------------------------------------------------------------------------------------ */

	/**
	 * Intervalos ocupados por eventos AJENOS al plugin en el calendario del profesional.
	 *
	 * @return array<int,array{0:int,1:int}>
	 */
	public function busy_intervals( int $professional_id, int $from, int $to ): array {
		if ( ! Settings::bool( 'google.busy_check' ) ) {
			return array();
		}
		$account = $this->account_for( $professional_id );
		if ( ! $account ) {
			return array();
		}
		$key    = 'bkp_gbusy_' . md5( $account['id'] . '|' . $from . '|' . $to );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$res = ( new CalendarApi( $account ) )->list_events(
			array(
				'timeMin'      => gmdate( 'Y-m-d\TH:i:s\Z', $from ),
				'timeMax'      => gmdate( 'Y-m-d\TH:i:s\Z', $to ),
				'singleEvents' => 'true',
				'maxResults'   => 250,
				'fields'       => 'nextPageToken,items(id,status,transparency,start,end,extendedProperties/private)',
			)
		);
		if ( is_wp_error( $res ) ) {
			set_transient( $key, array(), 30 ); // Falla abierta: no se bloquea la agenda por un error de Google.
			return array();
		}
		$out = array();
		foreach ( $res['items'] as $ev ) {
			if ( 'cancelled' === ( $ev['status'] ?? '' ) || 'transparent' === ( $ev['transparency'] ?? '' ) || isset( $ev['extendedProperties']['private']['bkp_booking_id'] ) ) {
				continue;
			}
			$s = $this->event_ts( (array) ( $ev['start'] ?? array() ) );
			$e = $this->event_ts( (array) ( $ev['end'] ?? array() ) );
			if ( $s && $e && $e > $s ) {
				$out[] = array( $s, $e );
			}
		}
		set_transient( $key, $out, 60 );
		return $out;
	}

	/** @param array<string,mixed> $point {dateTime|date} */
	private function event_ts( array $point ): int {
		if ( ! empty( $point['dateTime'] ) ) {
			$t = strtotime( (string) $point['dateTime'] );
			return $t ? $t : 0;
		}
		if ( ! empty( $point['date'] ) ) { // Evento de día completo: se interpreta en la zona del sitio.
			return Tz::local_to_ts( (string) $point['date'], '00:00', wp_timezone_string() );
		}
		return 0;
	}

	/* ---------------------------------------------------------------------------------------
	 * Entrante: cambios en eventos del plugin (sincronización incremental)
	 * ------------------------------------------------------------------------------------ */

	public function pull_all(): void {
		if ( ! Settings::bool( 'google.pull_sync' ) ) {
			return;
		}
		foreach ( $this->plugin->repo( 'google_accounts' )->active() as $account ) {
			$this->pull( $account );
		}
	}

	/** @param array<string,mixed> $account */
	public function pull( array $account ): void {
		$repo  = $this->plugin->repo( 'google_accounts' );
		$api   = new CalendarApi( $account );
		$query = array( 'showDeleted' => 'true', 'singleEvents' => 'true', 'maxResults' => 250 );
		$first = '' === $account['sync_token'];
		if ( $first ) {
			$query['timeMin'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - DAY_IN_SECONDS );
		} else {
			$query['syncToken'] = $account['sync_token'];
		}
		$res = $api->list_events( $query );
		if ( is_wp_error( $res ) ) {
			$d = $res->get_error_data();
			if ( is_array( $d ) && 410 === (int) ( $d['http'] ?? 0 ) ) {
				$repo->update( (int) $account['id'], array( 'sync_token' => '' ) ); // Token vencido: se reinicia.
			} else {
				$repo->update( (int) $account['id'], array( 'last_error' => mb_substr( $res->get_error_message(), 0, 450 ) ) );
			}
			return;
		}
		if ( ! $first ) {
			foreach ( $res['items'] as $event ) {
				$this->handle_remote_change( $event );
			}
		}
		$repo->update( (int) $account['id'], array( 'sync_token' => $res['next_sync_token'], 'last_sync_at' => gmdate( 'Y-m-d H:i:s' ), 'last_error' => '' ) );
	}

	/** @param array<string,mixed> $event */
	private function handle_remote_change( array $event ): void {
		$id = (int) ( $event['extendedProperties']['private']['bkp_booking_id'] ?? 0 );
		if ( ! $id ) {
			return;
		}
		$b = $this->plugin->booking_service()->get( $id );
		if ( ! $b || ! in_array( $b['status'], Statuses::open(), true ) ) {
			return;
		}
		$svc = $this->plugin->booking_service();

		if ( 'cancelled' === ( $event['status'] ?? '' ) ) {
			$this->plugin->bookings()->update( $id, array( 'google_event_id' => '' ) );
			$policy = Settings::str( 'google.pull_on_delete' );
			if ( 'cancel' === $policy ) {
				$svc->cancel( $id, 'google', __( 'Evento eliminado en Google Calendar', 'booking-pro' ) );
			} elseif ( 'alert' === $policy ) {
				$this->plugin->bookings()->update( $id, array( 'needs_review' => 1 ) );
				Logger::warning( 'google', 'Evento eliminado en Google; la reserva sigue activa', array( 'booking_id' => $id ) );
			}
			return;
		}

		$new_start = $this->event_ts( (array) ( $event['start'] ?? array() ) );
		if ( $new_start && $new_start !== (int) $b['start_ts'] ) {
			$res = $svc->reschedule( $id, $new_start, 'google', array( 'ignore_schedule' => true ) );
			if ( is_wp_error( $res ) ) {
				$this->plugin->bookings()->update( $id, array( 'needs_review' => 1 ) );
				Logger::warning( 'google', 'No se pudo aplicar el cambio de horario hecho en Google', array( 'booking_id' => $id, 'error' => $res->get_error_message() ) );
			}
		}
	}
}
