<?php
/**
 * Orquestador del plugin: contenedor mínimo de repositorios/servicios y registro de módulos.
 *
 * @package BookingPro
 */

namespace BookingPro;

use BookingPro\Booking\AvailabilityService;
use BookingPro\Booking\BookingService;
use BookingPro\Coupons\CouponService;
use BookingPro\Core\Cron;
use BookingPro\Customers\CustomerService;
use BookingPro\Database\Migrator;
use BookingPro\Database\Repository;
use BookingPro\Payments\PaymentService;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static ?Plugin $instance = null;

	/** @var array<string,Repository> */
	private array $repos = array();

	/** @var array<string,object> */
	private array $services = array();

	private bool $booted = false;

	/** @var array<string,class-string<Repository>> */
	private const REPOS = array(
		'branches'        => Database\Repositories\BranchRepository::class,
		'categories'      => Database\Repositories\CategoryRepository::class,
		'services'        => Database\Repositories\ServiceRepository::class,
		'professionals'   => Database\Repositories\ProfessionalRepository::class,
		'schedules'       => Database\Repositories\ScheduleRepository::class,
		'time_off'        => Database\Repositories\TimeOffRepository::class,
		'customers'       => Database\Repositories\CustomerRepository::class,
		'bookings'        => Database\Repositories\BookingRepository::class,
		'payments'        => Database\Repositories\PaymentRepository::class,
		'coupons'         => Database\Repositories\CouponRepository::class,
		'notifications'   => Database\Repositories\NotificationRepository::class,
		'google_accounts' => Database\Repositories\GoogleAccountRepository::class,
		'waitlist'        => Database\Repositories\WaitlistRepository::class,
	);

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		Migrator::run(); // No-op salvo que haya una versión de esquema pendiente.
		Cron::register();

		add_action( 'init', array( $this, 'load_textdomain' ), 1 );

		// Módulos: cada uno engancha sus propios hooks.
		Notifications\NotificationService::register();
		Payments\PaymentService::register();
		Integrations\Google\GoogleModule::register();
		Customers\Privacy::register();
		Booking\Maintenance::register();
		Booking\Waitlist::register();
		Rest\Router::register();
		Frontend\Frontend::register();
		if ( is_admin() ) {
			Admin\Admin::register();
		}
	}

	public function load_textdomain(): void {
		load_plugin_textdomain( 'booking-pro', false, dirname( plugin_basename( BKP_FILE ) ) . '/languages' );
	}

	public function repo( string $name ): Repository {
		if ( ! isset( $this->repos[ $name ] ) ) {
			$class = self::REPOS[ $name ] ?? null;
			if ( null === $class ) {
				throw new \InvalidArgumentException( 'Repositorio desconocido: ' . esc_html( $name ) );
			}
			$this->repos[ $name ] = new $class();
		}
		return $this->repos[ $name ];
	}

	/** Acceso tipado a repositorios (para el IDE y menos casts). */
	public function branches(): Database\Repositories\BranchRepository {
		return $this->repo( 'branches' ); // @phpstan-ignore-line
	}

	public function services(): Database\Repositories\ServiceRepository {
		return $this->repo( 'services' ); // @phpstan-ignore-line
	}

	public function professionals(): Database\Repositories\ProfessionalRepository {
		return $this->repo( 'professionals' ); // @phpstan-ignore-line
	}

	public function customers(): Database\Repositories\CustomerRepository {
		return $this->repo( 'customers' ); // @phpstan-ignore-line
	}

	public function bookings(): Database\Repositories\BookingRepository {
		return $this->repo( 'bookings' ); // @phpstan-ignore-line
	}

	public function payments_repo(): Database\Repositories\PaymentRepository {
		return $this->repo( 'payments' ); // @phpstan-ignore-line
	}

	public function availability(): AvailabilityService {
		return $this->service( 'availability', fn() => new AvailabilityService( $this ) );
	}

	public function booking_service(): BookingService {
		return $this->service( 'booking_service', fn() => new BookingService( $this ) );
	}

	public function customer_service(): CustomerService {
		return $this->service( 'customer_service', fn() => new CustomerService( $this ) );
	}

	public function coupon_service(): CouponService {
		return $this->service( 'coupon_service', fn() => new CouponService( $this ) );
	}

	public function payment_service(): PaymentService {
		return $this->service( 'payment_service', fn() => new PaymentService( $this ) );
	}

	public function notifier(): Notifications\NotificationService {
		return $this->service( 'notifier', fn() => new Notifications\NotificationService( $this ) );
	}

	/**
	 * @template T of object
	 * @param callable():T $factory
	 * @return T
	 */
	private function service( string $key, callable $factory ) {
		if ( ! isset( $this->services[ $key ] ) ) {
			$this->services[ $key ] = $factory();
		}
		return $this->services[ $key ];
	}
}
