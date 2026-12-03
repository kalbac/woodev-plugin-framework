<?php
/**
 * The deadline of a marketplace order.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Order;

use Woodev\Framework\Marketplace\Admin\Shared\Date_Text;

defined( 'ABSPATH' ) || exit;

/**
 * What the seller has to do with an order, and by when ({@see Order_Deadlines}): «Подтвердить до», «Отгрузить до».
 *
 * @since 2.1.36
 */
final class Order_Deadline {
	/**
	 * Words that read before the date.
	 *
	 * @var string
	 */
	private $label;

	/**
	 * Unix time the deadline ends at.
	 *
	 * @var int
	 */
	private $due_at;

	/**
	 * @since 2.1.36
	 *
	 * @param string $label  A few words that read before the date, «Подтвердить до», translated in the plugin's text domain. Keep
	 *                       them short: they stand in a table column.
	 * @param int    $due_at Unix time the deadline ends at.
	 */
	public function __construct( string $label, int $due_at ) {
		$this->label  = $label;
		$this->due_at = $due_at;
	}

	/**
	 * @since 2.1.36
	 *
	 * @return string
	 */
	public function label(): string {
		return $this->label;
	}

	/**
	 * The date and time of the deadline, as every marketplace screen writes them ({@see Date_Text}).
	 *
	 * @since 2.1.36
	 *
	 * @return string
	 */
	public function due_text(): string {
		return Date_Text::datetime( $this->due_at );
	}
}
