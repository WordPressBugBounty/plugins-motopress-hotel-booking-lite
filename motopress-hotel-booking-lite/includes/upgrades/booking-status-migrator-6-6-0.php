<?php

namespace MPHB\Upgrades;

use MPHB\PostTypes\BookingCPT\Statuses as BookingStatuses;

/** Runs within the existing upgrade queue; no separate worker is needed. */
class BookingStatusMigrator_6_6_0 {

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
}
