<?php

namespace MPHB;

use \MPHB\Libraries\WP_SessionManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Session {

	private $session = null;

	public function __construct() {
		define( 'MPHB\Libraries\WP_SessionManager\WP_SESSION_COOKIE', 'mphb_session' );
		add_action( 'plugins_loaded', array( $this, 'init' ) );
	}

	public function init() {
		$this->session = WP_SessionManager\WP_Session::get_instance();
		return $this->session;
	}

	/**
	 * Send the session cookie before output when an integration will write later.
	 * Automatic first-write startup remains available for writes before output.
	 *
	 * For example, in an integration's template_redirect callback, after checking
	 * that the current request needs session persistence:
	 *
	 *     MPHB()->getSession()->start();
	 *
	 * @return bool True if the current session cookie was sent in this request;
	 *              false if headers have already been sent before startup.
	 */
	public function start() {
		return $this->init()->start();
	}

	/**
	 * Retrieve session ID
	 *
	 * @return string Session ID
	 */
	public function get_id() {
		return $this->session->session_id;
	}

	/**
	 * Retrieve a session variable
	 *
	 * @param string $key Session key
	 * @return string|null Session variable if setted or null other way.
	 */
	public function get( $key ) {
		$key = sanitize_key( $key );
		return isset( $this->session[ $key ] ) ? maybe_unserialize( $this->session[ $key ] ) : null;
	}

	/**
	 * Set a session variable
	 *
	 * @param string $key Session key
	 * @param string $value Session variable
	 */
	public function set( $key, $value ) {
		$key = sanitize_key( $key );

		if ( is_array( $value ) ) {
			$this->session[ $key ] = serialize( $value );
		} else {
			$this->session[ $key ] = $value;
		}
	}

	/**
	 * @return array
	 *
	 * @since 3.7.4
	 */
	public function toArray() {
		$values = array_map( 'maybe_unserialize', $this->session->toArray() );
		return $values;
	}

}
