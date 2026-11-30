<?php
/**
 * Esquema de base de datos (dbDelta). Todas las fechas en UTC.
 *
 * Reglas de dbDelta respetadas: una columna por línea, dos espacios tras
 * "PRIMARY KEY", sin backticks, índices con nombre explícito.
 *
 * @package BookingPro
 */

namespace BookingPro\Database;

defined( 'ABSPATH' ) || exit;

final class Schema {

	/** Versión del esquema; súbela al añadir columnas/tablas y agrega un paso en Migrator. */
	public const VERSION = '1.0.0';

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'bkp_' . $name;
	}

	/** @return string[] Nombres lógicos de todas las tablas. */
	public static function names(): array {
		return array(
			'branches', 'service_categories', 'services', 'service_branches', 'professionals',
			'professional_services', 'professional_branches', 'schedules', 'time_off', 'customers',
			'bookings', 'payments', 'coupons', 'coupon_redemptions', 'notifications',
			'google_accounts', 'waitlist', 'audit_log', 'logs',
		);
	}

	/** @return array<string,string> */
	public static function statements(): array {
		global $wpdb;
		$c = $wpdb->get_charset_collate();
		$t = static fn( string $n ): string => self::table( $n );

		$s                       = array();
		$s['branches']           = "CREATE TABLE {$t('branches')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(190) NOT NULL,
  slug varchar(190) NOT NULL DEFAULT '',
  description text NULL,
  address varchar(255) NOT NULL DEFAULT '',
  city varchar(120) NOT NULL DEFAULT '',
  region varchar(120) NOT NULL DEFAULT '',
  country varchar(2) NOT NULL DEFAULT 'CL',
  lat decimal(10,7) NULL,
  lng decimal(10,7) NULL,
  phone varchar(60) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  timezone varchar(64) NOT NULL DEFAULT '',
  place_id varchar(190) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'active',
  sort_order int(11) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY status (status)
) ENGINE=InnoDB $c;";

		$s['service_categories'] = "CREATE TABLE {$t('service_categories')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(190) NOT NULL,
  slug varchar(190) NOT NULL DEFAULT '',
  sort_order int(11) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id)
) ENGINE=InnoDB $c;";

		$s['services']           = "CREATE TABLE {$t('services')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(190) NOT NULL,
  slug varchar(190) NOT NULL DEFAULT '',
  description text NULL,
  category_id bigint(20) unsigned NOT NULL DEFAULT 0,
  duration_min int(11) NOT NULL DEFAULT 30,
  buffer_before_min int(11) NOT NULL DEFAULT 0,
  buffer_after_min int(11) NOT NULL DEFAULT 0,
  price decimal(12,2) NOT NULL DEFAULT 0,
  currency varchar(3) NOT NULL DEFAULT 'CLP',
  capacity int(11) NOT NULL DEFAULT 1,
  is_online tinyint(1) NOT NULL DEFAULT 0,
  payment_mode varchar(20) NOT NULL DEFAULT 'inherit',
  deposit_type varchar(20) NOT NULL DEFAULT 'inherit',
  deposit_value decimal(12,2) NOT NULL DEFAULT 0,
  min_notice_min int(11) NULL,
  max_advance_days int(11) NULL,
  color varchar(9) NOT NULL DEFAULT '#14B8A6',
  image_id bigint(20) unsigned NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'active',
  sort_order int(11) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY status (status),
  KEY category_id (category_id)
) ENGINE=InnoDB $c;";

		$s['service_branches']   = "CREATE TABLE {$t('service_branches')} (
  service_id bigint(20) unsigned NOT NULL,
  branch_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (service_id,branch_id),
  KEY branch_id (branch_id)
) ENGINE=InnoDB $c;";

		$s['professionals']      = "CREATE TABLE {$t('professionals')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  wp_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  name varchar(190) NOT NULL,
  title varchar(190) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  phone varchar(60) NOT NULL DEFAULT '',
  bio text NULL,
  photo_id bigint(20) unsigned NOT NULL DEFAULT 0,
  color varchar(9) NOT NULL DEFAULT '#0B2A5B',
  status varchar(20) NOT NULL DEFAULT 'active',
  sort_order int(11) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY status (status),
  KEY wp_user_id (wp_user_id)
) ENGINE=InnoDB $c;";

		$s['professional_services'] = "CREATE TABLE {$t('professional_services')} (
  professional_id bigint(20) unsigned NOT NULL,
  service_id bigint(20) unsigned NOT NULL,
  price_override decimal(12,2) NULL,
  duration_override_min int(11) NULL,
  PRIMARY KEY  (professional_id,service_id),
  KEY service_id (service_id)
) ENGINE=InnoDB $c;";

		$s['professional_branches'] = "CREATE TABLE {$t('professional_branches')} (
  professional_id bigint(20) unsigned NOT NULL,
  branch_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (professional_id,branch_id),
  KEY branch_id (branch_id)
) ENGINE=InnoDB $c;";

		$s['schedules']          = "CREATE TABLE {$t('schedules')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  professional_id bigint(20) unsigned NOT NULL,
  branch_id bigint(20) unsigned NOT NULL,
  weekday tinyint(1) NOT NULL,
  start_time char(5) NOT NULL,
  end_time char(5) NOT NULL,
  PRIMARY KEY  (id),
  KEY pro_branch (professional_id,branch_id,weekday)
) ENGINE=InnoDB $c;";

		$s['time_off']           = "CREATE TABLE {$t('time_off')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  professional_id bigint(20) unsigned NOT NULL DEFAULT 0,
  branch_id bigint(20) unsigned NOT NULL DEFAULT 0,
  kind varchar(20) NOT NULL DEFAULT 'block',
  reason varchar(255) NOT NULL DEFAULT '',
  start_at datetime NOT NULL,
  end_at datetime NOT NULL,
  yearly tinyint(1) NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY range_idx (start_at,end_at),
  KEY professional_id (professional_id),
  KEY branch_id (branch_id)
) ENGINE=InnoDB $c;";

		$s['customers']          = "CREATE TABLE {$t('customers')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  wp_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  first_name varchar(120) NOT NULL DEFAULT '',
  last_name varchar(120) NOT NULL DEFAULT '',
  rut varchar(12) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  phone varchar(40) NOT NULL DEFAULT '',
  notes text NULL,
  tags text NULL,
  comm_email tinyint(1) NOT NULL DEFAULT 1,
  comm_whatsapp tinyint(1) NOT NULL DEFAULT 0,
  marketing_consent tinyint(1) NOT NULL DEFAULT 0,
  consent_at datetime NULL,
  consent_version varchar(20) NOT NULL DEFAULT '',
  visits int(11) NOT NULL DEFAULT 0,
  total_spent decimal(12,2) NOT NULL DEFAULT 0,
  last_booking_at datetime NULL,
  anonymized tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY email (email),
  KEY rut (rut),
  KEY phone (phone),
  KEY last_booking_at (last_booking_at)
) ENGINE=InnoDB $c;";

		$s['bookings']           = "CREATE TABLE {$t('bookings')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  code varchar(12) NOT NULL,
  customer_id bigint(20) unsigned NOT NULL,
  service_id bigint(20) unsigned NOT NULL,
  professional_id bigint(20) unsigned NOT NULL,
  branch_id bigint(20) unsigned NOT NULL,
  start_at datetime NOT NULL,
  end_at datetime NOT NULL,
  blocked_start_at datetime NOT NULL,
  blocked_end_at datetime NOT NULL,
  timezone varchar(64) NOT NULL DEFAULT 'UTC',
  status varchar(20) NOT NULL DEFAULT 'pending',
  participants int(11) NOT NULL DEFAULT 1,
  price decimal(12,2) NOT NULL DEFAULT 0,
  discount decimal(12,2) NOT NULL DEFAULT 0,
  total decimal(12,2) NOT NULL DEFAULT 0,
  deposit_due decimal(12,2) NOT NULL DEFAULT 0,
  paid decimal(12,2) NOT NULL DEFAULT 0,
  refunded decimal(12,2) NOT NULL DEFAULT 0,
  currency varchar(3) NOT NULL DEFAULT 'CLP',
  payment_status varchar(24) NOT NULL DEFAULT 'not_required',
  coupon_id bigint(20) unsigned NOT NULL DEFAULT 0,
  coupon_code varchar(60) NOT NULL DEFAULT '',
  source varchar(20) NOT NULL DEFAULT 'web',
  notes text NULL,
  internal_notes text NULL,
  meeting_url varchar(255) NOT NULL DEFAULT '',
  google_event_id varchar(190) NOT NULL DEFAULT '',
  google_account_id bigint(20) unsigned NOT NULL DEFAULT 0,
  attribution text NULL,
  ga_client_id varchar(80) NOT NULL DEFAULT '',
  series_id varchar(20) NOT NULL DEFAULT '',
  cancel_reason varchar(255) NOT NULL DEFAULT '',
  cancelled_by varchar(20) NOT NULL DEFAULT '',
  cancelled_at datetime NULL,
  hold_expires_at datetime NULL,
  needs_review tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY code (code),
  KEY pro_time (professional_id,start_at),
  KEY status_time (status,start_at),
  KEY customer_id (customer_id),
  KEY branch_time (branch_id,start_at),
  KEY service_id (service_id),
  KEY hold_idx (status,hold_expires_at),
  KEY google_event_id (google_event_id)
) ENGINE=InnoDB $c;";

		$s['payments']           = "CREATE TABLE {$t('payments')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  booking_id bigint(20) unsigned NOT NULL,
  gateway varchar(30) NOT NULL,
  kind varchar(10) NOT NULL DEFAULT 'charge',
  status varchar(20) NOT NULL DEFAULT 'initiated',
  amount decimal(12,2) NOT NULL DEFAULT 0,
  currency varchar(3) NOT NULL DEFAULT 'CLP',
  buy_order varchar(40) NOT NULL DEFAULT '',
  session_id varchar(80) NOT NULL DEFAULT '',
  token varchar(190) NOT NULL DEFAULT '',
  authorization_code varchar(40) NOT NULL DEFAULT '',
  card_last4 varchar(8) NOT NULL DEFAULT '',
  payment_type varchar(10) NOT NULL DEFAULT '',
  installments int(11) NOT NULL DEFAULT 0,
  response_code varchar(10) NOT NULL DEFAULT '',
  parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
  failure_reason varchar(255) NOT NULL DEFAULT '',
  environment varchar(20) NOT NULL DEFAULT '',
  raw text NULL,
  paid_at datetime NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY gateway_order (gateway,buy_order),
  KEY booking_id (booking_id),
  KEY token (token),
  KEY status_idx (status,created_at)
) ENGINE=InnoDB $c;";

		$s['coupons']            = "CREATE TABLE {$t('coupons')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  code varchar(60) NOT NULL,
  description varchar(255) NOT NULL DEFAULT '',
  type varchar(10) NOT NULL DEFAULT 'percent',
  value decimal(12,2) NOT NULL DEFAULT 0,
  max_discount decimal(12,2) NULL,
  min_amount decimal(12,2) NOT NULL DEFAULT 0,
  usage_limit int(11) NOT NULL DEFAULT 0,
  per_customer_limit int(11) NOT NULL DEFAULT 0,
  used_count int(11) NOT NULL DEFAULT 0,
  starts_at datetime NULL,
  ends_at datetime NULL,
  service_ids text NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY code (code)
) ENGINE=InnoDB $c;";

		$s['coupon_redemptions'] = "CREATE TABLE {$t('coupon_redemptions')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  coupon_id bigint(20) unsigned NOT NULL,
  booking_id bigint(20) unsigned NOT NULL,
  customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
  amount decimal(12,2) NOT NULL DEFAULT 0,
  released tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY booking_coupon (booking_id,coupon_id),
  KEY coupon_customer (coupon_id,customer_id)
) ENGINE=InnoDB $c;";

		$s['notifications']      = "CREATE TABLE {$t('notifications')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  booking_id bigint(20) unsigned NOT NULL DEFAULT 0,
  event_key varchar(80) NOT NULL,
  template varchar(60) NOT NULL DEFAULT '',
  channel varchar(20) NOT NULL DEFAULT 'email',
  audience varchar(20) NOT NULL DEFAULT 'customer',
  recipient varchar(190) NOT NULL DEFAULT '',
  rcpt_hash char(32) NOT NULL DEFAULT '',
  subject varchar(255) NOT NULL DEFAULT '',
  body longtext NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  attempts int(11) NOT NULL DEFAULT 0,
  scheduled_at datetime NOT NULL,
  sent_at datetime NULL,
  last_error varchar(500) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uniq_event (booking_id,event_key,channel,rcpt_hash),
  KEY due_idx (status,scheduled_at),
  KEY booking_id (booking_id)
) ENGINE=InnoDB $c;";

		$s['google_accounts']    = "CREATE TABLE {$t('google_accounts')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  professional_id bigint(20) unsigned NOT NULL DEFAULT 0,
  email varchar(190) NOT NULL DEFAULT '',
  access_token text NULL,
  refresh_token text NULL,
  expires_at datetime NULL,
  scope text NULL,
  calendar_id varchar(190) NOT NULL DEFAULT 'primary',
  sync_token varchar(255) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'active',
  last_error varchar(500) NOT NULL DEFAULT '',
  last_sync_at datetime NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY professional_id (professional_id)
) ENGINE=InnoDB $c;";

		$s['waitlist']           = "CREATE TABLE {$t('waitlist')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  service_id bigint(20) unsigned NOT NULL,
  professional_id bigint(20) unsigned NOT NULL DEFAULT 0,
  branch_id bigint(20) unsigned NOT NULL,
  desired_date date NOT NULL,
  name varchar(190) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  phone varchar(40) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'waiting',
  notified_at datetime NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY lookup (service_id,branch_id,desired_date,status)
) ENGINE=InnoDB $c;";

		$s['audit_log']          = "CREATE TABLE {$t('audit_log')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  action varchar(60) NOT NULL,
  object_type varchar(40) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  before_data longtext NULL,
  after_data longtext NULL,
  ip_hash varchar(32) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY object_idx (object_type,object_id),
  KEY created_at (created_at)
) ENGINE=InnoDB $c;";

		$s['logs']               = "CREATE TABLE {$t('logs')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  level varchar(10) NOT NULL,
  channel varchar(40) NOT NULL DEFAULT '',
  message varchar(1000) NOT NULL DEFAULT '',
  context longtext NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY level_idx (level,created_at)
) ENGINE=InnoDB $c;";

		return $s;
	}

	/** Crea/actualiza todas las tablas. */
	public static function install(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		foreach ( self::statements() as $sql ) {
			dbDelta( $sql );
		}
	}

	/** Elimina todas las tablas (solo desinstalación explícita). */
	public static function drop_all(): void {
		global $wpdb;
		foreach ( self::names() as $name ) {
			$table = self::table( $name );
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
	}
}
