<?php
/**
 * Cuentas de Google conectadas (tokens cifrados).
 *
 * @package BookingPro
 */

namespace BookingPro\Database\Repositories;

use BookingPro\Core\Crypto;
use BookingPro\Database\Repository;

defined( 'ABSPATH' ) || exit;

final class GoogleAccountRepository extends Repository {

	protected const TABLE = 'google_accounts';

	protected function fields(): array {
		return array(
			'professional_id' => 'd',
			'email'           => 's',
			'access_token'    => 's?',
			'refresh_token'   => 's?',
			'expires_at'      => 'dt?',
			'scope'           => 's?',
			'calendar_id'     => 's',
			'sync_token'      => 's',
			'status'          => 's',
			'last_error'      => 's',
			'last_sync_at'    => 'dt?',
		);
	}

	/** @return array<string,mixed>|null */
	public function for_professional( int $professional_id ): ?array {
		return $this->find_by( 'professional_id', $professional_id );
	}

	/** @return array<int,array<string,mixed>> */
	public function active(): array {
		return $this->query( array( 'where' => array( 'status' => 'active' ), 'per_page' => 0 ) )['items'];
	}

	/** Tokens en claro (solo para uso del servidor). */
	public function tokens( array $account ): array {
		return array(
			'access_token'  => Crypto::decrypt( (string) ( $account['access_token'] ?? '' ) ),
			'refresh_token' => Crypto::decrypt( (string) ( $account['refresh_token'] ?? '' ) ),
		);
	}

	/** Versión segura para la UI (sin tokens). */
	public function public_view( array $account ): array {
		unset( $account['access_token'], $account['refresh_token'], $account['sync_token'] );
		return $account;
	}
}
