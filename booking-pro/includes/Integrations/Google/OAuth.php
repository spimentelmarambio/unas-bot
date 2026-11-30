<?php
/**
 * OAuth 2.0 de Google (flujo de código de autorización con acceso offline).
 *
 * - Un `state` firmado (HMAC) con caducidad evita CSRF y fija el usuario/profesional destino.
 * - Los tokens se guardan cifrados (Crypto) y se refrescan automáticamente.
 * - El redirect URI es admin-post.php?action=bkp_google_callback (cookies de sesión disponibles).
 *
 * @package BookingPro
 */

namespace BookingPro\Integrations\Google;

use BookingPro\Core\Audit;
use BookingPro\Core\Crypto;
use BookingPro\Core\Logger;
use BookingPro\Core\Settings;
use BookingPro\Plugin;
use BookingPro\Support\Http;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class OAuth {

	public const AUTH_URL   = 'https://accounts.google.com/o/oauth2/v2/auth';
	public const TOKEN_URL  = 'https://oauth2.googleapis.com/token';
	public const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

	public const SCOPES = array(
		'openid',
		'email',
		'https://www.googleapis.com/auth/calendar.events',
		'https://www.googleapis.com/auth/calendar.readonly',
	);

	public static function redirect_uri(): string {
		return admin_url( 'admin-post.php?action=bkp_google_callback' );
	}

	public static function is_configured(): bool {
		return '' !== Settings::str( 'google.client_id' ) && '' !== Settings::str( 'google.client_secret' );
	}

	/** @return string|\WP_Error URL de consentimiento de Google. */
	public static function auth_url( int $professional_id ) {
		if ( ! self::is_configured() ) {
			return new \WP_Error( 'bkp_google_config', __( 'Primero ingresa el ID de cliente y el secreto de Google (OAuth).', 'booking-pro' ), array( 'status' => 400 ) );
		}
		$params = array(
			'client_id'              => Settings::str( 'google.client_id' ),
			'redirect_uri'           => self::redirect_uri(),
			'response_type'          => 'code',
			'scope'                  => implode( ' ', self::SCOPES ),
			'access_type'            => 'offline',
			'prompt'                 => 'consent',
			'include_granted_scopes' => 'true',
			'state'                  => self::make_state( $professional_id ),
		);
		return self::AUTH_URL . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	private static function make_state( int $professional_id ): string {
		$payload = rtrim( strtr( base64_encode( wp_json_encode( array( 'p' => $professional_id, 'u' => get_current_user_id(), 'e' => time() + 600, 'n' => bin2hex( random_bytes( 6 ) ) ) ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return $payload . '.' . hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
	}

	/** @return array{p:int,u:int}|null */
	public static function read_state( string $state ): ?array {
		$parts = explode( '.', $state );
		if ( 2 !== count( $parts ) || ! hash_equals( hash_hmac( 'sha256', $parts[0], wp_salt( 'auth' ) ), $parts[1] ) ) {
			return null;
		}
		$data = json_decode( (string) base64_decode( strtr( $parts[0], '-_', '+/' ), true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( ! is_array( $data ) || (int) ( $data['e'] ?? 0 ) < time() || (int) ( $data['u'] ?? 0 ) !== get_current_user_id() ) {
			return null;
		}
		return array( 'p' => (int) $data['p'], 'u' => (int) $data['u'] );
	}

	/**
	 * Canjea el código por tokens y guarda/actualiza la cuenta.
	 *
	 * @return array<string,mixed>|\WP_Error Cuenta guardada.
	 */
	public static function exchange_code( string $code, int $professional_id ) {
		$res = Http::request(
			'POST',
			self::TOKEN_URL,
			array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
			Http::form(
				array(
					'code'          => $code,
					'client_id'     => Settings::str( 'google.client_id' ),
					'client_secret' => Settings::str( 'google.client_secret' ),
					'redirect_uri'  => self::redirect_uri(),
					'grant_type'    => 'authorization_code',
				)
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$b = is_array( $res['body'] ) ? $res['body'] : array();
		if ( $res['status'] >= 300 || empty( $b['access_token'] ) ) {
			Logger::warning( 'google', 'Intercambio de código rechazado', array( 'status' => $res['status'], 'error' => $b['error'] ?? '' ) );
			return new \WP_Error( 'bkp_google_token', sprintf( /* translators: %s: google error */ __( 'Google rechazó la autorización (%s).', 'booking-pro' ), (string) ( $b['error_description'] ?? $b['error'] ?? 'HTTP ' . $res['status'] ) ) );
		}

		$email = '';
		if ( ! empty( $b['id_token'] ) ) {
			$seg = explode( '.', (string) $b['id_token'] );
			if ( isset( $seg[1] ) ) {
				$claims = json_decode( (string) base64_decode( strtr( $seg[1], '-_', '+/' ), true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
				$email  = is_array( $claims ) ? (string) ( $claims['email'] ?? '' ) : '';
			}
		}

		$repo     = Plugin::instance()->repo( 'google_accounts' );
		$existing = $professional_id ? $repo->for_professional( $professional_id ) : null;
		$refresh  = (string) ( $b['refresh_token'] ?? '' );
		if ( '' === $refresh && $existing ) {
			$refresh = Crypto::decrypt( (string) $existing['refresh_token'] ); // Google solo lo envía en el primer consentimiento.
		}
		if ( '' === $refresh ) {
			return new \WP_Error( 'bkp_google_refresh', __( 'Google no entregó un token de actualización. Revoca el acceso de esta app en tu cuenta de Google (myaccount.google.com/permissions) y vuelve a conectar.', 'booking-pro' ) );
		}

		$data = array(
			'professional_id' => $professional_id,
			'email'           => $email,
			'access_token'    => Crypto::encrypt( (string) $b['access_token'] ),
			'refresh_token'   => Crypto::encrypt( $refresh ),
			'expires_at'      => Tz::to_mysql( time() + (int) ( $b['expires_in'] ?? 3600 ) ),
			'scope'           => (string) ( $b['scope'] ?? '' ),
			'status'          => 'active',
			'last_error'      => '',
		);
		if ( $existing ) {
			$repo->update( (int) $existing['id'], array_merge( $data, array( 'sync_token' => '' ) ) );
			$id = (int) $existing['id'];
		} else {
			$id = $repo->insert( array_merge( $data, array( 'calendar_id' => 'primary', 'sync_token' => '' ) ) );
		}
		Audit::record( 'google.connect', 'google_account', $id, null, array( 'email' => $email, 'professional_id' => $professional_id ) );
		return $repo->find( $id );
	}

	/**
	 * Token de acceso vigente (lo refresca si caduca en < 60 s).
	 *
	 * @param array<string,mixed> $account
	 * @return string|\WP_Error
	 */
	public static function access_token( array $account ) {
		$repo    = Plugin::instance()->repo( 'google_accounts' );
		$expires = Tz::from_mysql( $account['expires_at'] ?? null );
		$tokens  = $repo->tokens( $account );
		if ( '' !== $tokens['access_token'] && $expires > time() + 60 ) {
			return $tokens['access_token'];
		}
		if ( '' === $tokens['refresh_token'] ) {
			return new \WP_Error( 'bkp_google_reauth', __( 'La conexión con Google caducó. Vuelve a conectar la cuenta.', 'booking-pro' ) );
		}
		$res = Http::request(
			'POST',
			self::TOKEN_URL,
			array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
			Http::form(
				array(
					'client_id'     => Settings::str( 'google.client_id' ),
					'client_secret' => Settings::str( 'google.client_secret' ),
					'refresh_token' => $tokens['refresh_token'],
					'grant_type'    => 'refresh_token',
				)
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$b = is_array( $res['body'] ) ? $res['body'] : array();
		if ( $res['status'] >= 300 || empty( $b['access_token'] ) ) {
			$invalid = 'invalid_grant' === ( $b['error'] ?? '' );
			$repo->update(
				(int) $account['id'],
				array(
					'status'     => $invalid ? 'error' : $account['status'],
					'last_error' => $invalid ? 'Acceso revocado o expirado: vuelve a conectar la cuenta.' : 'No se pudo refrescar el token (HTTP ' . $res['status'] . ').',
				)
			);
			Logger::warning( 'google', 'No se pudo refrescar el token', array( 'account' => $account['id'], 'error' => $b['error'] ?? $res['status'] ) );
			return new \WP_Error( 'bkp_google_reauth', __( 'La conexión con Google caducó. Vuelve a conectar la cuenta.', 'booking-pro' ) );
		}
		$repo->update(
			(int) $account['id'],
			array(
				'access_token' => Crypto::encrypt( (string) $b['access_token'] ),
				'expires_at'   => Tz::to_mysql( time() + (int) ( $b['expires_in'] ?? 3600 ) ),
			)
		);
		return (string) $b['access_token'];
	}

	/** Revoca el token en Google (mejor esfuerzo) y borra la cuenta local. */
	public static function disconnect( int $account_id ): bool {
		$repo    = Plugin::instance()->repo( 'google_accounts' );
		$account = $repo->find( $account_id );
		if ( ! $account ) {
			return false;
		}
		$tokens = $repo->tokens( $account );
		$token  = '' !== $tokens['refresh_token'] ? $tokens['refresh_token'] : $tokens['access_token'];
		if ( '' !== $token ) {
			Http::request( 'POST', self::REVOKE_URL, array( 'Content-Type' => 'application/x-www-form-urlencoded' ), Http::form( array( 'token' => $token ) ), 8 );
		}
		$repo->delete( $account_id );
		Audit::record( 'google.disconnect', 'google_account', $account_id, array( 'email' => $account['email'] ), null );
		return true;
	}
}
