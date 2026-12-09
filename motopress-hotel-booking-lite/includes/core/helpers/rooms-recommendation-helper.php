<?php

namespace MPHB\Core\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RoomsRecommendationHelper {
	// Stop before the 64 MiB budget to allow for temporary allocations and cleanup.
	private const MAX_ADDITIONAL_MEMORY = 48 * 1048576;
	private const MIN_MEMORY_HEADROOM   = 16 * 1048576;
	private const MAX_SEARCH_SECONDS    = 1.0;
	private const ID_WIDTH              = 20;

	/**
	 * @param array $availableRooms Room type IDs mapped to available room counts.
	 * @return array Selected room counts by room type ID, or an empty array if no full fit was found.
	 */
	public static function getRecommendedRoomsCombination(
		array $availableRooms,
		int $requestedAdultsCount,
		int $requestedChildrenCount = 0
	): array {
		$adults   = $requestedAdultsCount;
		$children = max( 0, $requestedChildrenCount );
		if ( empty( $availableRooms ) || $adults < 1 ) {
			return array();
		}

		$initialMemory = memory_get_usage( true );
		$memoryLimit = self::getMemoryLimit();
		$deadline = self::getDeadline();
		if ( ! self::canContinue( $initialMemory, $memoryLimit, $deadline ) ) {
			return array();
		}

		$settings   = MPHB()->settings()->main();
		$minAdults  = max( 1, (int) $settings->getMinAdults() );
		$singleType = $settings->isRecommendAndSearchSingleRoomTypeForRequestedGuestsCount();
		ksort( $availableRooms, SORT_NUMERIC );
		$tightest = null;
		$fewestRooms = null;
		$guests = $adults + $children;
		$roomTypes = array();
		$adultRoomLimit = intdiv( $adults, $minAdults );

		foreach ( $availableRooms as $id => $stock ) {
			if ( ! self::canContinue( $initialMemory, $memoryLimit, $deadline ) ) {
				break;
			}
			if ( $stock <= 0 ) {
				continue;
			}
			$type = mphb_rooms_facade()->getRoomTypeById( $id );
			if ( ! self::canContinue( $initialMemory, $memoryLimit, $deadline ) ) {
				break;
			}
			if ( ! $type ) {
				continue;
			}
			$adultLimit = max( 0, $type->getAdultsCapacity() );
			$childLimit = max( 0, $type->getChildrenCapacity() );
			$capacity = min( $type->calcTotalCapacity(), $adultLimit + $childLimit );
			if ( min( $adultLimit, $capacity ) < $minAdults ) {
				continue;
			}
			$adultLimit = min( $adultLimit, $capacity );
			$childLimit = min( $childLimit, $capacity - $minAdults );
			$idToken = sprintf( '%0' . self::ID_WIDTH . 'd', $id );
			if ( ! $singleType ) {
				$roomTypes[] = array( $stock, $adultLimit, $childLimit, $capacity, $idToken );
			}

			// For identical rooms, the category and total limits are sufficient
			// once the required adults per room have been reserved.
			$count = self::roomsNeeded( $adults, $children, $guests, $adultLimit, $childLimit, $capacity );
			if ( $count !== null && $count <= $stock && $count <= $adultRoomLimit ) {
				self::recordFullFit( $count * $capacity, $count, str_repeat( $idToken, $count ), $guests, $tightest, $fewestRooms );
			}
		}

		if ( $singleType || count( $roomTypes ) < 2 ) {
			return self::selectFullFit( $tightest, $fewestRooms );
		}
		if ( count( $roomTypes ) === 2 ) {
			[ $stock, $adultLimit, $childLimit, $capacity, $idToken ] = $roomTypes[0];
			[ $otherStock, $otherAdultLimit, $otherChildLimit, $otherCapacity, $otherIdToken ] = $roomTypes[1];
			$maxRooms = min( $stock, $adultRoomLimit - 1 );
			for ( $count = 1; $count <= $maxRooms; ++$count ) {
				if ( ! self::canContinue( $initialMemory, $memoryLimit, $deadline ) ) {
					break;
				}
				// With the first count fixed, any extra rooms of the second type
				// only increase room count and wasted capacity.
				$otherCount = self::roomsNeeded(
					max( 0, $adults - $count * $adultLimit ),
					max( 0, $children - $count * $childLimit ),
					max( 0, $guests - $count * $capacity ),
					$otherAdultLimit,
					$otherChildLimit,
					$otherCapacity
				);
				if ( $otherCount === null || $otherCount === 0 || $otherCount > $otherStock || $count + $otherCount > $adultRoomLimit ) {
					continue;
				}
				self::recordFullFit(
					$count * $capacity + $otherCount * $otherCapacity,
					$count + $otherCount,
					str_repeat( $idToken, $count ) . str_repeat( $otherIdToken, $otherCount ),
					$guests,
					$tightest,
					$fewestRooms
				);
			}
			return self::selectFullFit( $tightest, $fewestRooms );
		}

		// Each suffix gives upper bounds on the places still available by category
		// and in total. Counting all remaining stock can only overestimate a fit.
		$typeCount = count( $roomTypes );
		$remainingCapacity = array( $typeCount => array( 0, 0, 0 ) );
		for ( $index = $typeCount - 1; $index >= 0; --$index ) {
			if ( ! self::canContinue( $initialMemory, $memoryLimit, $deadline ) ) {
				return self::selectFullFit( $tightest, $fewestRooms );
			}
			[ $stock, $adultLimit, $childLimit, $capacity ] = $roomTypes[ $index ];
			[ $futureAdults, $futureChildren, $futureGuests ] = $remainingCapacity[ $index + 1 ];
			$remainingCapacity[ $index ] = array(
				min( $adults, $futureAdults + $stock * $adultLimit ),
				min( $children, $futureChildren + $stock * $childLimit ),
				min( $guests, $futureGuests + $stock * $capacity )
			);
		}
		[ $availableAdults, $availableChildren, $availableGuests ] = $remainingCapacity[0];
		if ( $availableAdults < $adults || $availableChildren < $children || $availableGuests < $guests ) {
			return self::selectFullFit( $tightest, $fewestRooms );
		}

		// One record per (adults placed, children placed, rooms used). The
		// fixed-width ID sequence reconstructs the rooms and breaks ties.
		$states = array( '0/0/0' => array( 0, 0, 0, 0, '' ) );
		$capacityAt30PercentUnused = $guests * 10 / 7;
		$capacityBound = $tightest ? max( $tightest[0], $capacityAt30PercentUnused ) : INF;
		$earlierStock = array();

		foreach ( $roomTypes as $index => [ $stock, $adultLimit, $childLimit, $capacity, $idToken ] ) {
			if ( ! self::canContinue( $initialMemory, $memoryLimit, $deadline ) ) {
				break;
			}
			$profile = "$adultLimit/$childLimit/$capacity";
			$previousStock = $earlierStock[ $profile ] ?? 0;
			// Lower IDs already supply every room of this profile a contender can use.
			if ( ( $previousStock + 1 ) * $capacity > $capacityBound ) {
				continue;
			}
			$earlierStock[ $profile ] = $previousStock + $stock;

			[ $futureAdults, $futureChildren, $futureGuests ] = $remainingCapacity[ $index + 1 ];
			$next = array();
			foreach ( $states as $stateKey => $state ) {
				if ( ! self::canContinue( $initialMemory, $memoryLimit, $deadline ) ) {
					break 2;
				}
				[ $haveAdults, $haveChildren, $used, $total, $ids ] = $state;
				$needAdults = $adults - $haveAdults;
				$needChildren = $children - $haveChildren;
				if ( $total + $needAdults + $needChildren > $capacityBound ) {
					continue;
				}
				$requiredAdults = max( 0, $needAdults - $futureAdults );
				$requiredChildren = max( 0, $needChildren - $futureChildren );
				$requiredGuests = max( 0, $needAdults + $needChildren - $futureGuests );
				// Keep the option of taking zero rooms of this type if it can still work.
				if ( $requiredAdults === 0 && $requiredChildren === 0 && $requiredGuests === 0 ) {
					$current = $next[ $stateKey ] ?? null;
					if ( ! $current || $total < $current[3] || ( $total === $current[3] && strcmp( $ids, $current[4] ) < 0 ) ) {
						$next[ $stateKey ] = $state;
					}
				}
				$maxRooms = min( $stock, intdiv( $needAdults, $minAdults ) );
				for ( $count = 1; $count <= $maxRooms; ++$count ) {
					if ( ! self::canContinue( $initialMemory, $memoryLimit, $deadline ) ) {
						break 3;
					}
					$addedCapacity = $count * $capacity;
					$newTotal = $total + $addedCapacity;
					if ( $newTotal > $capacityBound ) {
						break;
					}
					$maxAdults = min( $needAdults, $count * $adultLimit );
					$maxChildren = min( $needChildren, $count * $childLimit );
					$newUsed = $used + $count;
					$newIds = null;
					// Reserve the checkout minimum in each room. The remaining places
					// can be shared within the category and total capacity limits.
					$firstAdult = max( $count * $minAdults, $requiredAdults, $requiredGuests - $maxChildren );
					for ( $a = $firstAdult; $a <= $maxAdults; ++$a ) {
						$firstChild = max( $requiredChildren, $requiredGuests - $a, $a === $needAdults ? $needChildren : 0 );
						$lastChild = min( $maxChildren, $addedCapacity - $a );
						for ( $c = $firstChild; $c <= $lastChild; ++$c ) {
							if ( ! self::canContinue( $initialMemory, $memoryLimit, $deadline ) ) {
								break 5;
							}
							if ( $newTotal + ( $needAdults - $a ) + ( $needChildren - $c ) > $capacityBound ) {
								continue;
							}
							$newAdults = $haveAdults + $a;
							$newChildren = $haveChildren + $c;
							if ( $newAdults === $adults && $newChildren === $children ) {
								$newIds = $newIds ?? $ids . str_repeat( $idToken, $count );
								self::recordFullFit( $newTotal, $newUsed, $newIds, $guests, $tightest, $fewestRooms );
								// Greater capacity can only win via the fewer-rooms rule.
								$capacityBound = max( $tightest[0], $capacityAt30PercentUnused );
								continue;
							}
							$key = "$newAdults/$newChildren/$newUsed";
							$current = $next[ $key ] ?? null;
							if ( $current && $current[3] < $newTotal ) {
								continue;
							}
							$newIds = $newIds ?? $ids . str_repeat( $idToken, $count );
							if ( ! $current || $newTotal < $current[3] || strcmp( $newIds, $current[4] ) < 0 ) {
								$next[ $key ] = array( $newAdults, $newChildren, $newUsed, $newTotal, $newIds );
							}
						}
					}
				}
			}
			if ( empty( $next ) ) {
				break;
			}
			$states = $next;
		}
		return self::selectFullFit( $tightest, $fewestRooms );
	}

	private static function roomsNeeded( int $adults, int $children, int $guests, int $adultLimit, int $childLimit, int $capacity ): ?int {
		if ( $children > 0 && $childLimit === 0 ) {
			return null;
		}
		return max(
			self::divideRoundingUp( $adults, $adultLimit ),
			$children > 0 ? self::divideRoundingUp( $children, $childLimit ) : 0,
			self::divideRoundingUp( $guests, $capacity )
		);
	}

	private static function divideRoundingUp( int $count, int $perRoom ): int {
		return intdiv( $count, $perRoom ) + ( $count % $perRoom !== 0 ? 1 : 0 );
	}

	private static function recordFullFit( $capacity, int $count, string $ids, $guests, ?array &$tightest, ?array &$fewestRooms ): void {
		if ( self::isBetterFit( $capacity, $count, $ids, $tightest ) ) {
			$tightest = array( $capacity, $count, $ids );
		}
		if ( ( $capacity - $guests ) * 10 <= 3 * $capacity && self::isBetterFit( $count, $capacity, $ids, $fewestRooms ) ) {
			$fewestRooms = array( $count, $capacity, $ids );
		}
	}

	private static function selectFullFit( ?array $tightest, ?array $fewestRooms ): array {
		if ( ! $tightest ) {
			return array();
		}
		$best = $fewestRooms && $fewestRooms[0] < $tightest[1] ? $fewestRooms : $tightest;
		return array_count_values( array_map( 'intval', str_split( $best[2], self::ID_WIDTH ) ) );
	}

	private static function isBetterFit( $priority, $secondary, string $ids, ?array $fit ): bool {
		if ( $fit === null ) {
			return true;
		}
		$comparison = array( $priority, $secondary ) <=> array( $fit[0], $fit[1] );
		return $comparison < 0 || ( $comparison === 0 && strcmp( $ids, $fit[2] ) < 0 );
	}

	private static function canContinue( int $initialMemory, ?float $memoryLimit, float $deadline ): bool {
		$memory = memory_get_usage( true );
		return $memory - $initialMemory < self::MAX_ADDITIONAL_MEMORY
			&& ( $memoryLimit === null || $memoryLimit - $memory > self::MIN_MEMORY_HEADROOM )
			&& hrtime( true ) < $deadline;
	}

	private static function getDeadline(): float {
		$seconds = self::MAX_SEARCH_SECONDS;
		$executionLimit = (int) ini_get( 'max_execution_time' );
		if ( $executionLimit > 0 && isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ) {
			$seconds = min( $seconds, $executionLimit - ( microtime( true ) - $_SERVER['REQUEST_TIME_FLOAT'] ) - 1 );
		}
		return hrtime( true ) + $seconds * 1000000000;
	}

	private static function getMemoryLimit(): ?float {
		$limit = trim( ini_get( 'memory_limit' ) );
		$value = (float) $limit;
		if ( $value < 0 ) {
			return null;
		}
		$units = array( 'g' => 1073741824, 'm' => 1048576, 'k' => 1024 );
		return $value * ( $units[ strtolower( substr( $limit, -1 ) ) ] ?? 1 );
	}
}
