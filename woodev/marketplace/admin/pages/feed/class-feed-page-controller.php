<?php
/**
 * The autoload page's local read endpoint.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Pages\Feed;

use Woodev\Framework\Admin\Records\Records_Error;
use Woodev\Framework\Admin\Records\Standard_Messages;
use Woodev\Framework\Marketplace\Account\Account_Part;
use Woodev\Framework\Marketplace\Account\Account_Store;
use Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter;
use Woodev\Framework\Marketplace\Data\Feed_Item_Store;
use Woodev\Framework\Marketplace\Feed\Feed_Address;
use Woodev\Framework\Marketplace\Feed\Feed_Storage;
use Woodev\Framework\Marketplace\Jobs\Job_Gate;

defined( 'ABSPATH' ) || exit;

/**
 * Returns the selected account and the file data this site already has.
 *
 * @since 2.1.60
 */
final class Feed_Page_Controller {
	private string $owner;

	private string $capability;

	/** @var Marketplace_Adapter&Local_Feed_Page */
	private Marketplace_Adapter $adapter;

	private Account_Store $accounts;

	private Feed_Storage $storage;

	private Feed_Address $address;

	private Feed_Item_Store $items;

	private Job_Gate $gate;

	/**
	 * Creates the endpoint for one plugin.
	 *
	 * @since 2.1.60
	 *
	 * @param string                              $owner      Plugin id.
	 * @param string                              $capability Page capability.
	 * @param Marketplace_Adapter&Local_Feed_Page $adapter    Opted-in adapter.
	 * @param Account_Store                       $accounts   Plugin's accounts.
	 * @param Feed_Storage                        $storage    Private file storage.
	 * @param Feed_Address                        $address    Feed URL builder.
	 * @param Feed_Item_Store                     $items      Local catalogue items.
	 * @param Job_Gate                            $gate       Publication gate.
	 */
	public function __construct( string $owner, string $capability, Marketplace_Adapter $adapter, Account_Store $accounts, Feed_Storage $storage, Feed_Address $address, Feed_Item_Store $items, Job_Gate $gate ) {
		$this->owner      = $owner;
		$this->capability = $capability;
		$this->adapter    = $adapter;
		$this->accounts   = $accounts;
		$this->storage    = $storage;
		$this->address    = $address;
		$this->items      = $items;
		$this->gate       = $gate;
	}

	/**
	 * Registers the same-origin GET with the menu's capability.
	 *
	 * @since 2.1.60
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			\Woodev_REST_V1_Registrar::ROUTE_NAMESPACE,
			'/admin/marketplace/' . $this->owner . '/feed',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'get_state' ],
				'permission_callback' => [ $this, 'check_permission' ],
			]
		);
	}

	/**
	 * Uses WordPress cookie authentication and checks permission to open the page.
	 *
	 * @since 2.1.60
	 *
	 * @return true|\WP_Error
	 */
	public function check_permission() {
		return current_user_can( $this->capability ) ? true : Records_Error::forbidden();
	}

	/**
	 * Reads feed and saved adapter data for exactly one account.
	 *
	 * @since 2.1.60
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_state( \WP_REST_Request $request ) {
		$asked = $request->get_param( 'account' );
		if ( null !== $asked && ( ! is_scalar( $asked ) || 1 !== preg_match( '/^[1-9][0-9]*$/D', (string) $asked ) ) ) {
			return new \WP_Error( 'woodev_feed_account', __( 'Аккаунт не найден.', 'woodev-plugin-framework' ), [ 'status' => 404 ] );
		}

		try {
			$accounts = [];
			$selected = null;
			foreach ( $this->accounts->all( $this->adapter->id(), false ) as $account ) {
				if ( $account->adapter_id() !== $this->adapter->id() ) {
					continue;
				}
				$id = (string) $account->id();
				$accounts[] = [
					'value' => $id,
					'label' => $account->name(),
				];
				if ( null === $asked ? null === $selected : $id === (string) $asked ) {
					$selected = $account;
				}
			}

			if ( null !== $asked && null === $selected ) {
				return new \WP_Error( 'woodev_feed_account', __( 'Аккаунт не найден.', 'woodev-plugin-framework' ), [ 'status' => 404 ] );
			}

			$response = [
				'accounts' => $accounts,
				'account'  => null,
				'file'     => null,
				'local'    => [],
				'closures' => [],
				'messages' => self::messages(),
			];

			if ( null !== $selected ) {
				$id    = $selected->id();
				$token = $this->storage->token( $id );
				$files = $this->storage->inspect_files( $id );
				$state = $files ? $files->status() : [
					'built_at' => 0,
					'error' => '',
					'fetches' => [],
				];

				[ $enabled, $delay ] = $this->gate->check( $id, Account_Part::PUBLICATION );
				$response['account']  = (string) $id;
				$response['file']     = [
					'url'      => null !== $files && null !== $token ? $this->address->url( $id, $token ) : '',
					'built_at' => $state['built_at'] ? wp_date( 'd.m.Y H:i:s', $state['built_at'] ) : '',
					'error'    => $state['error'],
					'frozen'   => null === $enabled || $delay > 0,
					'fetches'  => array_map(
						static function ( array $fetch ): array {
							return [
								'time'  => wp_date( 'd.m.Y H:i:s', (int) $fetch['time'] ),
								'agent' => (string) $fetch['agent'],
								'code'  => (int) $fetch['code'],
								'bytes' => (int) $fetch['bytes'],
							];
						},
						array_reverse( $state['fetches'] )
					),
				];
				$response['local']    = array_intersect_key( $this->adapter->local_feed_snapshot( $selected ), array_flip( [ 'profile', 'schedule', 'last_load', 'reconciliation' ] ) );
				$response['closures'] = array_column( $this->items->pending_closures( $id ), 'article' );
			}

			return new \WP_REST_Response( $response, 200, [ 'Cache-Control' => 'private, no-store' ] );
		} catch ( \RuntimeException | \JsonException $error ) {
			return new \WP_Error( 'woodev_feed_read', __( 'Не удалось прочитать состояние файла.', 'woodev-plugin-framework' ), [ 'status' => 500 ] );
		}
	}

	/**
	 * Returns the view and pager labels.
	 *
	 * @return array<string,string>
	 */
	private static function messages(): array {
		return [
			'account'        => __( 'Аккаунт', 'woodev-plugin-framework' ),
			'noAccounts'     => __( 'Нет аккаунтов.', 'woodev-plugin-framework' ),
			'file'           => __( 'Файл объявлений', 'woodev-plugin-framework' ),
			'address'        => __( 'Адрес файла', 'woodev-plugin-framework' ),
			'built'          => __( 'Последняя успешная сборка', 'woodev-plugin-framework' ),
			'published'      => __( 'Файл доступен', 'woodev-plugin-framework' ),
			'unpublished'    => __( 'Файл ещё не доступен', 'woodev-plugin-framework' ),
			'buildError'     => __( 'Ошибка сборки', 'woodev-plugin-framework' ),
			'frozen'         => __( 'Сборка приостановлена', 'woodev-plugin-framework' ),
			'downloads'      => __( 'Последние скачивания', 'woodev-plugin-framework' ),
			'noDownloads'    => __( 'Скачиваний пока нет.', 'woodev-plugin-framework' ),
			'time'           => __( 'Дата и время', 'woodev-plugin-framework' ),
			'agent'          => __( 'Клиент', 'woodev-plugin-framework' ),
			'code'           => __( 'Код ответа', 'woodev-plugin-framework' ),
			'bytes'          => __( 'Байт', 'woodev-plugin-framework' ),
			'perPage'        => __( 'Строк на странице', 'woodev-plugin-framework' ),
			'profile'        => __( 'Профиль автозагрузки', 'woodev-plugin-framework' ),
			'schedule'       => __( 'Расписание', 'woodev-plugin-framework' ),
			'lastLoad'       => __( 'Последняя загрузка', 'woodev-plugin-framework' ),
			'closures'       => __( 'Объявления к снятию с публикации', 'woodev-plugin-framework' ),
			'reconciliation' => __( 'Сверка объявлений', 'woodev-plugin-framework' ),
		] + Standard_Messages::pager();
	}
}
