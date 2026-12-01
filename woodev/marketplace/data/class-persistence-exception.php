<?php
/**
 * Exception of the marketplace stores.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Data;

use Woodev\Framework\Marketplace\Intake\Account_Read_Exception;

defined( 'ABSPATH' ) || exit;

/**
 * A read or write the database refused, or a job that could not be queued.
 *
 * The message names what failed and the database's own text; it reaches the plugin log and the support report, never the
 * merchant, who reads {@see self::reason_for_merchant()} instead.
 *
 * @since 2.0.29
 */
final class Persistence_Exception extends \RuntimeException {
	/**
	 * A write or read the database refused.
	 *
	 * @since 2.0.29
	 *
	 * @param string $what  What was being written, e.g. `a label task`.
	 * @param string $error `$wpdb->last_error`; may be empty.
	 * @return self
	 */
	public static function database( string $what, string $error = '' ): self {
		return new self( 'Could not write ' . $what . ( '' === $error ? '.' : ': ' . $error ) );
	}

	/**
	 * A read the database refused, where an empty answer would be taken for «nothing there».
	 *
	 * @since 2.1.31
	 *
	 * @param string $what  What was being read, e.g. `a product link`.
	 * @param string $error `$wpdb->last_error`; may be empty.
	 * @return self
	 */
	public static function read( string $what, string $error = '' ): self {
		return new self( 'Could not read ' . $what . ( '' === $error ? '.' : ': ' . $error ) );
	}

	/**
	 * A job that could not be queued.
	 *
	 * @since 2.0.29
	 *
	 * @param string $what What was being queued.
	 * @return self
	 */
	public static function queue( string $what ): self {
		return new self( 'Could not queue ' . $what . '.' );
	}

	/**
	 * What a merchant screen says about a failure: the failure's own text, except for a database one (this class, and since
	 * 2.1.32 a refused account read). Its text carries the database's diagnostics, which belong in the log; whoever shows this
	 * sentence logs the failure itself.
	 *
	 * @since 2.1.31
	 *
	 * @param \Throwable $failure What was thrown.
	 * @return string
	 */
	public static function reason_for_merchant( \Throwable $failure ): string {
		return $failure instanceof self || $failure instanceof Account_Read_Exception
			? __( 'Сайт не смог сохранить или прочитать данные. Повторите чуть позже.', 'woodev-plugin-framework' )
			: $failure->getMessage();
	}
}
