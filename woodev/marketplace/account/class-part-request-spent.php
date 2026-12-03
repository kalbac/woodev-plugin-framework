<?php
/**
 * An access check used what it may spend.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Account;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by {@see Part_Request::take()} when no further request is allowed. An adapter may catch it and return the parts it has
 * read, after {@see Part_Request::retry_later()}; otherwise the framework counts the whole question as a failed attempt.
 *
 * @since 2.1.36
 */
final class Part_Request_Spent extends \RuntimeException {
}
