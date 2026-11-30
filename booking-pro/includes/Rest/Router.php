<?php
/**
 * Registro de controladores REST.
 *
 * @package BookingPro
 */

namespace BookingPro\Rest;

defined( 'ABSPATH' ) || exit;

final class Router {

	/** @return array<int,class-string<BaseController>> */
	private static function controllers(): array {
		return array(
			Controllers\BranchesController::class,
			Controllers\CategoriesController::class,
			Controllers\ServicesController::class,
			Controllers\ProfessionalsController::class,
			Controllers\TimeOffController::class,
			Controllers\CouponsController::class,
			Controllers\BookingsController::class,
			Controllers\CustomersController::class,
			Controllers\PaymentsController::class,
			Controllers\AnalyticsController::class,
			Controllers\SettingsController::class,
			Controllers\IntegrationsController::class,
			Controllers\AutomationsController::class,
			Controllers\PublicController::class,
			Controllers\WebhooksController::class,
		);
	}

	public static function register(): void {
		add_action(
			'rest_api_init',
			static function (): void {
				foreach ( self::controllers() as $class ) {
					( new $class() )->register_routes();
				}
			}
		);
	}
}
