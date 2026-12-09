<?php

namespace MPHB\PostTypes\AbstractCPT;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class Statuses {
	public const PREFIX = '';

	protected $postType;
	protected $statuses = array();

	public function __construct( $postType ) {
		$this->postType = $postType;
		$this->initStatuses();
		add_action( 'init', array( $this, 'registerStatuses' ), 5 );
	}

	abstract protected function initStatuses();

	/**
	 * @return array
	 */
	public function getStatuses() {
		return $this->statuses;
	}

	abstract public function getStatusArgs( $statusName );

	public function hasStatus( string $status ): bool {
		return array_key_exists( $status, $this->statuses );
	}

	public function prefixStatus( string $status ): string {
		$prefixedStatus = mphb_prefix( $status, static::PREFIX );

		if ( $this->hasStatus( $prefixedStatus ) ) {
			return $prefixedStatus;
		} else {
			return $status;
		}
	}

	/**
	 * @param string[] $statuses
	 * @return string[]
	 */
	public function prefixStatuses( array $statuses ): array {
		return array_map( array( $this, 'prefixStatus' ), $statuses );
	}

	public function unprefixStatus( string $status ): string {
		return str_replace( static::PREFIX, '', $status );
	}

	/**
	 * @param string[] $statuses
	 * @return string[]
	 */
	public function unprefixStatuses( array $statuses ): array {
		return array_map(
			fn( $status ) => str_replace( static::PREFIX, '', $status ),
			$statuses
		);
	}

	public function registerStatuses() {
		foreach ( $this->statuses as $statusName => $details ) {
			register_post_status( $statusName, $this->getStatusArgs( $statusName ) );
		}
	}

	public function getLabels() {
		$labels = array();

		foreach ( array_keys( $this->statuses ) as $statusName ) {
			$statusArgs            = $this->getStatusArgs( $statusName );
			$labels[ $statusName ] = $statusArgs['label'];
		}

		return $labels;
	}
}
