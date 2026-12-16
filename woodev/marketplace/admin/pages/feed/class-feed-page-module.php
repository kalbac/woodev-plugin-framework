<?php
/**
 * Wires the opt-in autoload page.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Pages\Feed;

use Woodev\Framework\Admin\Records\Records_Definition;
use Woodev\Framework\Marketplace\Admin\Page;
use Woodev\Framework\Marketplace\Data\Feed_Item_Store;
use Woodev\Framework\Marketplace\Data\Schema;
use Woodev\Framework\Marketplace\Data\Uninstaller;
use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;
use Woodev\Framework\Marketplace\Feed\Feed_Address;
use Woodev\Framework\Marketplace\Feed\Feed_Export_Gateway;
use Woodev\Framework\Marketplace\Feed\Feed_Storage;
use Woodev\Framework\Marketplace\Jobs\Account_Pause;
use Woodev\Framework\Marketplace\Jobs\Job_Gate;
use Woodev\Framework\Marketplace\Jobs\Job_Names;
use Woodev\Framework\Marketplace\Jobs\License_Gate;
use Woodev\Framework\Marketplace\Marketplace_Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the autoload page descriptor and REST registration.
 *
 * @since 2.1.60
 */
final class Feed_Page_Module {

	public const PAGE = 'feed';

	/**
	 * Returns the marketplace menu descriptor.
	 *
	 * @since 2.1.60
	 *
	 * @return array<string,mixed>
	 */
	public static function page(): array {
		return [
			'slug'  => self::PAGE,
			'title' => __( 'Автозагрузка', 'woodev-plugin-framework' ),
			'kind'  => Page::KIND_CUSTOM,
			'view'  => self::PAGE,
		];
	}

	/**
	 * Hooks the local endpoint for a plugin that offers the page.
	 *
	 * @since 2.1.60
	 *
	 * @param Marketplace_Plugin       $plugin   Marketplace plugin.
	 * @param Wpdb_Account_Store       $accounts Plugin's account store.
	 * @param \wpdb                    $db       WordPress database.
	 * @param callable|null            $write_gate Plugin's publication write gate.
	 * @param Feed_Export_Gateway|null $gateway The connected publication gateway.
	 * @return void
	 */
	public static function register( Marketplace_Plugin $plugin, Wpdb_Account_Store $accounts, \wpdb $db, ?callable $write_gate = null, ?Feed_Export_Gateway $gateway = null ): void {
		$adapter = $plugin->get_marketplace_adapter();
		$owner   = $plugin->get_id();
		if ( ! $adapter instanceof Local_Feed_Page || 1 !== preg_match( Records_Definition::SLUG_PATTERN, $owner ) ) {
			return;
		}

		add_action(
			'rest_api_init',
			static function () use ( $plugin, $adapter, $owner, $accounts, $db, $write_gate, $gateway ): void {
				$menu = $plugin->get_marketplace_admin_menu();
				$page = null === $menu ? null : $menu->get_page( self::PAGE );
				if ( null === $menu || null === $page ) {
					return;
				}

				$storage = new Feed_Storage( $db, Uninstaller::option_prefix( $owner ) );
				$address = new Feed_Address( ( new Job_Names( $owner ) )->group(), $storage, $accounts, $adapter, [ $plugin, 'log_error' ] );
				$items   = new Feed_Item_Store( $db, ( new Schema( $adapter->id() ) )->table_name( 'feed_items', $db->prefix ) );

				$gate    = new Job_Gate( $accounts, License_Gate::for_plugin( $plugin ), Account_Pause::over( $accounts, $adapter->error_classifier() ), $write_gate );

				( new Feed_Page_Controller( $owner, $page->get_capability( $menu->get_capability() ), $adapter, $accounts, $storage, $address, $items, $gate, $gateway ) )->register_routes();
			}
		);
	}
}
