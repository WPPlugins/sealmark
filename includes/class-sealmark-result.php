<?php
/**
 * The outcome of one operation: success, or a failure with a reason code.
 *
 * Reason codes stay stable so the admin screens can translate them into
 * plain messages for the site owner.
 *
 * @package Sealmark
 */

defined( 'ABSPATH' ) || exit;

/**
 * Value object returned by the engine.
 */
final class Sealmark_Result {

	/**
	 * Whether the operation succeeded.
	 *
	 * @var bool
	 */
	public $ok;

	/**
	 * Short machine-readable reason, for example "source_missing".
	 *
	 * @var string
	 */
	public $code;

	/**
	 * Plain English explanation (the admin layer translates by code).
	 *
	 * @var string
	 */
	public $message;

	/**
	 * Extra details such as width, height and format.
	 *
	 * @var array
	 */
	public $data;

	/**
	 * Constructor.
	 *
	 * @param bool   $ok      Success flag.
	 * @param string $code    Reason code.
	 * @param string $message Explanation.
	 * @param array  $data    Extra details.
	 */
	private function __construct( $ok, $code, $message, array $data ) {
		$this->ok      = $ok;
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	/**
	 * Build a success result.
	 *
	 * @param array $data Extra details.
	 * @return Sealmark_Result
	 */
	public static function success( array $data = array() ) {
		return new self( true, 'ok', '', $data );
	}

	/**
	 * Build a failure result.
	 *
	 * @param string $code    Reason code.
	 * @param string $message Explanation.
	 * @param array  $data    Extra details.
	 * @return Sealmark_Result
	 */
	public static function failure( $code, $message, array $data = array() ) {
		return new self( false, $code, $message, $data );
	}
}
