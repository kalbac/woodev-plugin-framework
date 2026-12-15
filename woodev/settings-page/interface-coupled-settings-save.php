<?php
/**
 * Optional settings handler contract for fields persisted together.
 *
 * @package Woodev\Framework
 */

namespace Woodev\Framework\Settings;

/**
 * Saves coupled fields from an already validated settings submission.
 *
 * @since 2.1.56
 */
interface Coupled_Settings_Save {
	/**
	 * Persists coupled fields and returns the fields still to be saved individually.
	 *
	 * @since 2.1.56
	 *
	 * @param array<string,mixed> $values Validated submitted values.
	 * @return array<string,mixed>|\WP_Error Remaining fields or the reason the save was refused.
	 */
	public function save_coupled_values( array $values );
}
