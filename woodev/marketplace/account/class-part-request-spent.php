<?php
/**
 * An access check used what it may spend.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Account;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by {@see Part_Request::take()} when no further request is allowed. The framework's HTTP guard turns it into a request
 * that is not sent.
 *
 * @since 2.1.37
 */
final class Part_Request_Spent extends \RuntimeException {
}
