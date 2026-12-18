<?php

namespace MPHB\Upgrades;

use MPHB\PostTypes\BookingCPT\Statuses as BookingStatuses;

class BookingStatusMigrator_6_6_0 {

	private const VERSION_OPTION = 'mphb_booking_statuses_version';
	private const STATUS_VERSION = '6.6.0';

	/**
	 * Add the mphb- prefix introduced in 6.6.0 to legacy booking statuses.
	 *
	 * Until the prefix is added, availability checks can miss existing reservations.
	 * Run early on init so bookings can block rooms without waiting for the background
	 * queue. Record success separately so a failed migration retries on the next request.
	 *
	 * @since 6.6.1
	 */
	public static function migrate(): void {
		$version = get_option( self::VERSION_OPTION, '0' );
		if ( version_compare( $version, self::STATUS_VERSION, '>=' ) ) {
			return;
		}

		if ( self::run() ) {
			update_option( self::VERSION_OPTION, self::STATUS_VERSION );
			return;
		}

		// Run after the admin checkout override so staff cannot book against incomplete availability.
		add_filter( 'mphb_block_booking', '__return_true', PHP_INT_MAX );
		add_action( 'admin_notices', array( self::class, 'showErrorNotice' ) );
	}

	/** Idempotent SQL and cache cleanup can safely repeat after interruption. */
	public static function run(): bool {
		global $wpdb;

		ignore_user_abort( true );

		try {
			$result = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->posts} SET post_status = CONCAT( %s, post_status )"
						. ' WHERE post_type = %s'
						. " AND post_status IN ( 'abandoned', 'cancelled', 'confirmed', 'pending', 'pending-payment', 'pending-user' )",
					BookingStatuses::PREFIX,
					MPHB()->postTypes()->booking()->getPostType()
				)
			);
			if ( false === $result ) {
				throw new \RuntimeException( 'Status update failed: ' . $wpdb->last_error );
			}

			wp_cache_flush();
			return true;
		} catch ( \Throwable $error ) {
			error_log( 'Hotel Booking booking-status migration failed: ' . $error->getMessage() );
			return false;
		}
	}

	public static function showErrorNotice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		wp_admin_notice(
			'Hotel Booking could not update booking statuses. Online checkout is temporarily disabled. Check the PHP error log or contact support.',
			array( 'type' => 'error' )
		);
	}
}
