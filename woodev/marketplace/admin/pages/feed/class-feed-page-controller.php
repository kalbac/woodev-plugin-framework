<?php
/**
 * The autoload page's local read endpoint.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Pages\Feed;

use Woodev\Framework\Admin\Records\Records_Error;
use Woodev\Framework\Admin\Records\Standard_Messages;
use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Account_Part;
use Woodev\Framework\Marketplace\Account\Account_Store;
use Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter;
use Woodev\Framework\Marketplace\Data\Feed_Item_Store;
use Woodev\Framework\Marketplace\Feed\Feed_Address;
use Woodev\Framework\Marketplace\Feed\Feed_Export_Gateway;
use Woodev\Framework\Marketplace\Feed\Feed_Storage;
use Woodev\Framework\Marketplace\Jobs\Job_Gate;

defined( 'ABSPATH' ) || exit;

/**
 * Returns the selected account and the file data this site already has.
 *
 * @since 2.1.62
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

	private ?Feed_Export_Gateway $gateway;

	/**
	 * Creates the endpoint for one plugin.
	 *
	 * @since 2.1.62
	 *
	 * @param string                              $owner      Plugin id.
	 * @param string                              $capability Page capability.
	 * @param Marketplace_Adapter&Local_Feed_Page $adapter    Opted-in adapter.
	 * @param Account_Store                       $accounts   Plugin's accounts.
	 * @param Feed_Storage                        $storage    Private file storage.
	 * @param Feed_Address                        $address    Feed URL builder.
	 * @param Feed_Item_Store                     $items      Local catalogue items.
	 * @param Job_Gate                            $gate       Publication gate.
	 * @param Feed_Export_Gateway|null            $gateway    Connected publication gateway.
	 */
	public function __construct( string $owner, string $capability, Marketplace_Adapter $adapter, Account_Store $accounts, Feed_Storage $storage, Feed_Address $address, Feed_Item_Store $items, Job_Gate $gate, ?Feed_Export_Gateway $gateway ) {
		$this->owner      = $owner;
		$this->capability = $capability;
		$this->adapter    = $adapter;
		$this->accounts   = $accounts;
		$this->storage    = $storage;
		$this->address    = $address;
		$this->items      = $items;
		$this->gate       = $gate;
		$this->gateway    = $gateway;
	}

	/**
	 * Registers the same-origin GET with the menu's capability.
	 *
	 * @since 2.1.62
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$base = '/admin/marketplace/' . $this->owner . '/feed';
		register_rest_route(
			\Woodev_REST_V1_Registrar::ROUTE_NAMESPACE,
			$base,
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'get_state' ],
				'permission_callback' => [ $this, 'check_permission' ],
			]
		);

		register_rest_route(
			\Woodev_REST_V1_Registrar::ROUTE_NAMESPACE,
			$base . '/actions/(?P<action>release|load-now)',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'apply_action' ],
				'permission_callback' => [ $this, 'check_action_permission' ],
			]
		);
	}

	/**
	 * Uses WordPress cookie authentication and checks permission to open the page.
	 *
	 * @since 2.1.62
	 *
	 * @return true|\WP_Error
	 */
	public function check_permission() {
		return current_user_can( $this->capability ) ? true : Records_Error::forbidden();
	}

	/**
	 * Reads feed and saved adapter data for exactly one account.
	 *
	 * @since 2.1.62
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

			$can_act  = true === $this->check_action_permission();
			$response = [
				'accounts' => $accounts,
				'account'  => null,
				'file'     => null,
				'local'    => [],
				'closures' => [],
				'messages' => self::messages(),
				'canRelease' => $can_act && null !== $this->gateway,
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
				$hold = self::hold( $state );
				$load_action = $can_act && $this->adapter instanceof Load_Now ? $this->adapter : null;
				$can_write = ( null !== $load_action || ( $response['canRelease'] && null !== $hold ) ) && $this->can_write( $enabled, $delay );
				$response['releaseDisabled'] = ! $can_write;
				$response['account']  = (string) $id;
				$response['file']     = [
					'url'      => null !== $files && null !== $token ? $this->address->url( $id, $token ) : '',
					'built_at' => $state['built_at'] ? wp_date( 'd.m.Y H:i:s', $state['built_at'] ) : '',
					'error'    => $state['error'],
					'frozen'   => null === $enabled || $delay > 0,
					'hold'     => $hold,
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
				if ( null !== $load_action ) {
					$response['loadNow'] = $can_write ? $load_action->load_now_revision( $selected ) : null;
				}
			}

			return new \WP_REST_Response( $response, 200, [ 'Cache-Control' => 'private, no-store' ] );
		} catch ( \RuntimeException | \JsonException $error ) {
			return new \WP_Error( 'woodev_feed_read', __( 'Не удалось прочитать состояние файла.', 'woodev-plugin-framework' ), [ 'status' => 500 ] );
		}
	}

	/**
	 * Requires the page capability and WooCommerce management permission for changes.
	 *
	 * @since 2.1.62
	 *
	 * @return true|\WP_Error
	 */
	public function check_action_permission() {
		return current_user_can( $this->capability ) && current_user_can( 'manage_woocommerce' ) ? true : Records_Error::forbidden();
	}

	/**
	 * Applies one explicit confirmation to the account and revision in its JSON body.
	 *
	 * @since 2.1.62
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function apply_action( \WP_REST_Request $request ) {
		$input    = $request->get_json_params();
		$id       = $input['account'] ?? '';
		$revision = $input['revision'] ?? '';
		$action   = $request->get_url_params()['action'] ?? '';

		if ( true !== ( $input['confirmed'] ?? null ) || ! is_string( $id ) || (string) (int) $id !== $id || (int) $id <= 0
			|| ! is_string( $revision ) || '' === $revision || strlen( $revision ) > 128 ) {
			return new \WP_Error( 'woodev_feed_confirmation', __( 'Подтвердите действие для выбранного аккаунта.', 'woodev-plugin-framework' ), [ 'status' => 400 ] );
		}

		try {
			$account = $this->accounts->get( (int) $id );
			if ( null === $account || $this->adapter->id() !== $account->adapter_id() ) {
				return new \WP_Error( 'woodev_feed_account', __( 'Аккаунт не найден.', 'woodev-plugin-framework' ), [ 'status' => 404 ] );
			}

			[ $enabled, $delay ] = $this->gate->check( $account->id(), Account_Part::PUBLICATION );
			if ( null === $enabled || ! $this->can_write( $enabled, $delay ) ) {
				return Records_Error::forbidden();
			}

			$applied = false;
			if ( 'release' === $action && null !== $this->gateway ) {
				$release = [ $this->gateway, 'confirm_held_feed' ];
				$applied = is_callable( $release ) && true === $release( $enabled->id(), $revision );
			} elseif ( 'load-now' === $action && $this->adapter instanceof Load_Now ) {
				$applied = $revision === $this->adapter->load_now_revision( $enabled ) && $this->adapter->confirm_load_now( $enabled, $revision );
			}

			if ( $applied ) {
				return new \WP_REST_Response( null, 204 );
			}
		} catch ( \RuntimeException | \JsonException $error ) {
			return new \WP_Error( 'woodev_feed_action_failed', __( 'Не удалось выполнить действие.', 'woodev-plugin-framework' ), [ 'status' => 500 ] );
		}

		return new \WP_Error( 'woodev_feed_stale', __( 'Действие больше недоступно. Обновите страницу.', 'woodev-plugin-framework' ), [ 'status' => 409 ] );
	}

	/**
	 * Uses the same local publication policy for action availability and confirmation.
	 *
	 * @param Account|null $account Eligible account from the job gate.
	 * @param int          $delay   Publication delay in seconds.
	 * @return bool
	 */
	private function can_write( ?Account $account, int $delay ): bool {
		return null !== $account && 0 === $delay && $this->gate->allows_writes( $account );
	}

	/**
	 * Maps the AF2e storage status when that contract is available.
	 *
	 * @param array<string,mixed> $state File status from the read-only storage path.
	 * @return array{candidate_id:string,previous_count:int,candidate_count:int,removed:int}|null
	 */
	private static function hold( array $state ): ?array {
		$hold = $state['hold'] ?? null;
		if ( ! method_exists( Feed_Export_Gateway::class, 'confirm_held_feed' ) || ! is_array( $hold ) || ! is_string( $hold['candidate_id'] ?? null ) ) {
			return null;
		}

		return [
			'candidate_id'    => $hold['candidate_id'],
			'previous_count'  => (int) ( $hold['previous_count'] ?? 0 ),
			'candidate_count' => (int) ( $hold['candidate_count'] ?? 0 ),
			'removed'         => (int) ( $hold['removed'] ?? 0 ),
		];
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
			'held'           => __( 'Новый файл удержан', 'woodev-plugin-framework' ),
			'previous'       => __( 'Объявлений в текущем файле', 'woodev-plugin-framework' ),
			'candidate'      => __( 'Объявлений в новом файле', 'woodev-plugin-framework' ),
			'removed'        => __( 'Сокращение числа объявлений', 'woodev-plugin-framework' ),
			'release'        => __( 'Выпустить файл', 'woodev-plugin-framework' ),
			'releasePrompt'  => __( 'При следующей загрузке снятые с публикации объявления уйдут в архив.', 'woodev-plugin-framework' ),
			'released'       => __( 'Файл выпущен.', 'woodev-plugin-framework' ),
			'loadAccepted'   => __( 'Запрос на загрузку принят.', 'woodev-plugin-framework' ),
			'loadNow'        => __( 'Загрузить сейчас', 'woodev-plugin-framework' ),
			'loadPrompt'     => __( 'Ограничения расписания не действуют при немедленной загрузке. Все готовые объявления будут опубликованы. Это может исчерпать пакет размещений или бюджет просмотров.', 'woodev-plugin-framework' ),
			'actionDisabled' => __( 'Действие сейчас недоступно.', 'woodev-plugin-framework' ),
			'confirm'        => __( 'Подтвердить', 'woodev-plugin-framework' ),
			'cancel'         => __( 'Отмена', 'woodev-plugin-framework' ),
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
