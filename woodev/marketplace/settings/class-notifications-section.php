<?php
/**
 * Push-notification settings section and per-account registration actions.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Settings;

use Woodev\Framework\Help\Help_Links;
use Woodev\Framework\Marketplace\Admin\Diagnostics\Report_Redactor;
use Woodev\Framework\Marketplace\Admin\Shared\Notification_State_Text;
use Woodev\Framework\Marketplace\Capabilities\Capability;
use Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter;
use Woodev\Framework\Marketplace\Data\Persistence_Exception;
use Woodev\Framework\Marketplace\Data\Uninstaller;
use Woodev\Framework\Marketplace\Intake\Account_Read_Exception;
use Woodev\Framework\Marketplace\Intake\Event_Names;
use Woodev\Framework\Marketplace\Intake\Last_Notification_Reader;
use Woodev\Framework\Marketplace\Intake\Notification_Account;
use Woodev\Framework\Marketplace\Intake\Notification_Account_Reader;
use Woodev\Framework\Marketplace\Intake\Notification_Url;
use Woodev\Framework\Marketplace\Intake\Registration_Refresher;
use Woodev\Framework\Marketplace\Intake\Sender_Network;
use Woodev\Framework\Marketplace\Intake\Tokenless_Seen;
use Woodev\Framework\Marketplace\Intake\Webhook_Switches;
use Woodev\Framework\Marketplace\Intake\Webhook_Type;
use Woodev\Framework\Marketplace\Jobs\License_Gate;
use Woodev\Framework\Marketplace\Sync\Stock_Mode;
use Woodev\Framework\Settings\Settings_Action;
use Woodev\Framework\Settings\Settings_Action_Result;
use Woodev\Framework\Settings\Settings_Section;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the push-notifications settings cards when the marketplace declares {@see Capability::PUSH_NOTIFICATIONS}:
 *
 * - Completely omitted (`sections() === []` and zero settings registered) when push notifications are unsupported (D2).
 * - A switches card: one on/off switch for every {@see Webhook_Type} the adapter declares, each explained (what it is for, where
 *   in the marketplace cabinet the address goes). The sender addresses and proxies are no merchant's setting ({@see Sender_Network}).
 * - Per-account card shows the full webhook URL to enter in the marketplace cabinet, wanted push event descriptions,
 *   stored registration status and latest received event, plus the four remote registration actions gated on
 *   {@see License_Gate}.
 *
 * @since 2.1.2
 */
final class Notifications_Section implements Settings_Section_Provider {
	/**
	 * How many days back a notification on the old address without a token still counts for the proxy notice.
	 */
	private const LEGACY_URL_DAYS = 14;

	/**
	 * Marketplace adapter.
	 *
	 * @var Marketplace_Adapter
	 */
	private $adapter;

	/**
	 * Notification accounts reader.
	 *
	 * @var Notification_Account_Reader
	 */
	private $accounts;

	/**
	 * Latest notification reader.
	 *
	 * @var Last_Notification_Reader
	 */
	private $last_notifications;

	/**
	 * Licence gate.
	 *
	 * @var License_Gate
	 */
	private $license;

	/**
	 * Plugin id, as the option names are built from it.
	 *
	 * @var string
	 */
	private $plugin_id;

	/**
	 * Sanitized plugin id prefix for unique action button ids.
	 *
	 * @var string
	 */
	private $plugin_slug;

	/**
	 * Clock (`function (): int`).
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Writes a line to the error log (`function ( string $line ): void`).
	 *
	 * @var callable|null
	 */
	private $log_error;

	/**
	 * Creates the notifications section provider.
	 *
	 * @since 2.1.2
	 *
	 * @param Marketplace_Adapter         $adapter            Marketplace adapter.
	 * @param Notification_Account_Reader $accounts           Notification accounts reader.
	 * @param Last_Notification_Reader    $last_notifications Latest notification reader.
	 * @param License_Gate                $license            Licence gate.
	 * @param string                      $plugin_id          Plugin id (scopes action button ids).
	 * @param callable|null               $clock              `function (): int`, defaults to `time`.
	 * @param callable|null               $log_error          `function ( string $line ): void`; since 2.1.32.
	 */
	public function __construct(
		Marketplace_Adapter $adapter,
		Notification_Account_Reader $accounts,
		Last_Notification_Reader $last_notifications,
		License_Gate $license,
		string $plugin_id = '',
		?callable $clock = null,
		?callable $log_error = null
	) {
		$this->log_error          = $log_error;
		$this->adapter            = $adapter;
		$this->accounts           = $accounts;
		$this->last_notifications = $last_notifications;
		$this->license            = $license;
		$this->plugin_id          = '' !== $plugin_id ? $plugin_id : $adapter->id();
		$this->plugin_slug        = '' !== $plugin_id ? sanitize_key( str_replace( '-', '_', $plugin_id ) ) : $adapter->id();
		$this->clock              = $clock ?? 'time';
	}

	/**
	 * Registers one on/off switch for every notification type the marketplace declares.
	 *
	 * @since 2.1.2
	 *
	 * @param Settings_Handler $handler Settings handler.
	 * @return void
	 */
	public function register_settings( Settings_Handler $handler ): void {
		if ( ! $this->adapter->supports( Capability::PUSH_NOTIFICATIONS ) ) {
			return;
		}

		foreach ( $this->webhook_types() as $type ) {
			$id = Webhook_Switches::setting_id( $type->id() );

			$handler->register_setting(
				$id,
				\Woodev_Setting::TYPE_BOOLEAN,
				[
					'name'    => $type->label(),
					'default' => $type->default_enabled(),
				]
			);
			$handler->register_control(
				$id,
				\Woodev_Control::TYPE_TOGGLE,
				[
					'label'       => $type->label(),
					// Shown as a grey line under the switch's name, so the merchant need not hover an icon to learn what it does.
					'description' => Field_Kit::explanation_html( $type->purpose() ),
				]
			);
		}
	}

	/**
	 * Builds the switches card and the per-account push status/action cards; returns `[]` when push is unsupported.
	 *
	 * @since 2.1.2
	 *
	 * @return Settings_Section[]
	 */
	public function sections(): array {
		if ( ! $this->adapter->supports( Capability::PUSH_NOTIFICATIONS ) ) {
			return [];
		}

		$marketplace = $this->adapter->settings_descriptor()->marketplace_name();
		$sections    = [];
		$now         = (int) call_user_func( $this->clock );
		$types       = $this->webhook_types();
		$notice      = $this->proxy_notice();
		$registers   = false;

		foreach ( $this->accounts->all() as $account ) {
			$registers = $registers || null !== $this->adapter->push_admin( $account->id() );
		}

		if ( [] !== $types || '' !== $notice ) {
			$sections[] = Settings_Section::create(
				'notifications_webhooks',
				/* translators: %s: marketplace name. */
				sprintf( __( 'Какие уведомления получать от %s', 'woodev-plugin-framework' ), $marketplace ),
				array_map(
					static function ( Webhook_Type $type ): string {
						return Webhook_Switches::setting_id( $type->id() );
					},
					$types
				),
				$this->webhooks_html( $types, $marketplace, $registers ) . $notice
			)->with_help( self::problems_help() );
		}

		foreach ( $this->accounts->all() as $account ) {
			$sections[] = $this->account_section( $account, $now );
		}

		return $sections;
	}

	/**
	 * Returns the notification types the marketplace declares.
	 *
	 * @return Webhook_Type[]
	 */
	private function webhook_types(): array {
		$protocol = $this->adapter->push_protocol();

		return null === $protocol ? [] : $protocol->webhook_types();
	}

	private function webhooks_html( array $types, string $marketplace, bool $registers ): string {
		if ( [] === $types ) {
			return '';
		}

		$intro = sprintf(
			'<p>%s</p>',
			/* translators: %s: marketplace name. */
			esc_html( sprintf( __( 'Включите уведомления, которые вам нужны: %s сообщит о них сайту сразу, а выключенные сайт не станет принимать.', 'woodev-plugin-framework' ), $marketplace ) )
		);

		// An adapter that registers the address itself needs no instruction about the cabinet: ONE sentence says where the address
		// is and that nothing has to be typed in. Otherwise the merchant is told where in the cabinet it goes, then to copy it.
		if ( $registers ) {
			return $intro . sprintf(
				'<p>%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: marketplace name. */
						null === Listing_Noun::for_descriptor( $this->adapter->settings_descriptor() )
							? __( 'Адрес сайта для уведомлений показан в карточке аккаунта ниже; кнопка «Зарегистрировать адрес» сама передаёт его в личный кабинет %s, вписывать его вручную не нужно.', 'woodev-plugin-framework' )
							: __( 'Адрес сайта для уведомлений показан в настройках аккаунта ниже. Кнопка «Зарегистрировать адрес» сама передаёт его в личный кабинет %s.', 'woodev-plugin-framework' ),
						$marketplace
					)
				)
			);
		}

		return $intro . $this->location_sentences( $types ) . sprintf(
			'<p>%s</p>',
			null === Listing_Noun::for_descriptor( $this->adapter->settings_descriptor() )
				? esc_html__( 'Скопируйте адрес сайта для уведомлений из карточки аккаунта ниже и впишите его в личном кабинете там, где это указано выше.', 'woodev-plugin-framework' )
				: esc_html__( 'Скопируйте адрес сайта для уведомлений из настроек аккаунта ниже и впишите его в личном кабинете.', 'woodev-plugin-framework' )
		);
	}

	private function location_sentences( array $types ): string {
		$by_location = [];

		foreach ( $types as $type ) {
			if ( '' !== $type->cabinet_location() ) {
				$by_location[ $type->cabinet_location() ][] = $type->label();
			}
		}

		if ( 1 === count( $by_location ) && count( $types ) === count( reset( $by_location ) ) ) {
			/* translators: %s: place in the marketplace cabinet. */
			return '<p>' . self::linkify( esc_html( sprintf( __( 'Где указать адрес: %s.', 'woodev-plugin-framework' ), (string) key( $by_location ) ) ) ) . '</p>';
		}

		$html = '';

		foreach ( $by_location as $location => $labels ) {
			$html .= '<p>' . self::linkify(
				esc_html(
					sprintf(
						/* translators: 1: names of notification types in quotes, 2: place in the marketplace cabinet. */
						__( 'Где указать адрес для %1$s: %2$s.', 'woodev-plugin-framework' ),
						'«' . implode( '», «', $labels ) . '»',
						(string) $location
					)
				)
			) . '</p>';
		}

		return $html;
	}

	/**
	 * Turns an address written into an already escaped sentence («seller.ozon.ru/app/settings/notifications-api») into a link whose text
	 * is the site's name: a merchant never reads a raw address in running text, and a link opens the page.
	 *
	 * @param string $escaped The sentence, escaped for HTML.
	 * @return string
	 */
	private static function linkify( string $escaped ): string {
		return (string) preg_replace_callback(
			'~\(?\b((?:https?://)?([a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,})(?:/[^\s()<]*)?)\)?~iu',
			static function ( array $match ): string {
				$address = $match[1];
				$href    = 0 === stripos( $address, 'http' ) ? $address : 'https://' . $address;

				return sprintf( '<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>', esc_url( $href ), esc_html( $match[2] ) );
			},
			$escaped
		);
	}

	/**
	 * Tells that the site stands behind a reverse proxy while notifications still arrive on the old address without a token.
	 *
	 * Only that address checks the sender by IP, and behind a proxy the shop sees the proxy's address, so the notice shows when
	 * both are true and asks the merchant to replace the address in the marketplace cabinet. It does not depend on «Логирование».
	 *
	 * @return string HTML paragraph, or '' when there is nothing to replace.
	 */
	private function proxy_notice(): string {
		if ( ! Sender_Network::behind_proxy( $_SERVER ) || ! ( new Tokenless_Seen( $this->plugin_id ) )->seen_since( (int) call_user_func( $this->clock ) - self::LEGACY_URL_DAYS * DAY_IN_SECONDS ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only the peer address is read, and it is validated as an IP.
			return '';
		}

		// The sentence that matters opens a spoiler; the how-to stays folded so the switches are not buried under a paragraph.
		return sprintf(
			'<details><summary>%1$s</summary><p>%2$s</p></details>',
			esc_html__( 'Сайт работает за прокси или CDN, а уведомления до сих пор приходят на старый адрес без секретного ключа.', 'woodev-plugin-framework' ),
			esc_html(
				sprintf(
					/* translators: %s: name of the filter. */
					null === Listing_Noun::for_descriptor( $this->adapter->settings_descriptor() )
							? __( 'Такой адрес проверяет отправителя по IP, а за прокси сайт видит адрес прокси, поэтому настоящие уведомления могут отклоняться. Замените в личном кабинете старый адрес на новый — с секретным ключом (он показан в карточках ниже): по нему уведомления принимаются и за прокси. Разработчик может указать адреса своих прокси фильтром %s.', 'woodev-plugin-framework' )
							: __( 'Такой адрес проверяет отправителя по IP. За прокси сайт видит адрес прокси и может отклонять настоящие уведомления. Замените старый адрес в личном кабинете на адрес с секретным ключом из настроек аккаунта ниже. Разработчик может указать адреса своих прокси фильтром %s.', 'woodev-plugin-framework' ),
					'woodev_' . str_replace( '-', '_', $this->adapter->id() ) . '_push_trusted_proxies'
				)
			)
		);
	}

	private function account_section( Notification_Account $account, int $now ): Settings_Section {
		$id         = $account->id();
		// The full address, token included: the merchant copies it into the marketplace cabinet (v1 showed it too). The settings
		// screen is for administrators; logs and the support report still redact the token.
		$url   = Notification_Url::for_account( $this->adapter->id(), $account );
		$admin = $this->adapter->push_admin( $id );

		$facts = [
			__( 'Состояние', 'woodev-plugin-framework' )      => esc_html( $this->state_sentence( $account, $admin, $now ) ),
			__( 'Нужные события', 'woodev-plugin-framework' ) => esc_html( $this->wanted_events( $account ) ),
		];

		return Settings_Section::create(
			'notifications_account_' . $id,
			$this->account_title( $account ),
			[],
			$this->facts_html( $facts )
		)->with_copy_field( __( 'Адрес', 'woodev-plugin-framework' ), $url )->account_tab()->with_actions( $this->tools_for_account( $id ), Settings_Section::ACTIONS_ROW )->with_advanced_actions(
			[ $this->tool_id( $id, 'update_types' ), $this->tool_id( $id, 'enable' ) ],
			__( 'Дополнительно', 'woodev-plugin-framework' )
		)->with_help( self::problems_help() );
	}

	/**
	 * «Связь не проверялась. Последнее уведомление: отмена отправления, 3 дня назад.» — see {@see Notification_State_Text}.
	 *
	 * @param Notification_Account $account Account.
	 * @param Push_Admin|null      $admin   The adapter's registration helper, if it has one.
	 * @param int                  $now     Current timestamp.
	 * @return string
	 */
	private function state_sentence( Notification_Account $account, ?Push_Admin $admin, int $now ): string {
		return ( new Notification_State_Text( new Event_Names( $this->adapter->push_protocol() ) ) )->describe(
			$account->state(),
			$admin,
			$this->last_notifications->latest( $account->id() ),
			$now
		);
	}

	/**
	 * The notifications the merchant switched on, as a list of their names — the same switches the card above shows, so the two
	 * never disagree. A stock notification is left out for an account that does not sync stock (it would be dropped).
	 *
	 * @param Notification_Account $account Account.
	 * @return string
	 */
	private function wanted_events( Notification_Account $account ): string {
		$types    = $this->webhook_types();
		$switches = new Webhook_Switches( $types, Uninstaller::option_prefix( $this->plugin_id ) );
		$names    = [];

		foreach ( $types as $type ) {
			if ( $switches->is_enabled( $type->id() ) && ! ( $type->is_stock() && Stock_Mode::OFF === $account->stock_mode() ) ) {
				$names[] = ( new Event_Names( $this->adapter->push_protocol() ) )->name( $type->id() );
			}
		}

		return [] === $names
			? __( 'Ни одно уведомление не включено.', 'woodev-plugin-framework' )
			: Notification_State_Text::sentence( implode( ', ', $names ) );
	}

	/**
	 * The link of the state notes («Не получали», «Сеть отправителя не подтверждена»…): the «Частые проблемы» of the
	 * plugin's notifications article. A plugin whose help table has no `notifications-problems` topic shows no link.
	 *
	 * @since 2.1.11
	 *
	 * @return array{topic:string,text:string}
	 */
	private static function problems_help(): array {
		return [
			'topic' => 'notifications-problems',
			'text'  => Help_Links::TEXT_TROUBLESHOOTING,
		];
	}

	/**
	 * One `dl.woodev-facts` of label → value lines, the settings page's own look for read-only facts.
	 *
	 * @param array<string,string> $facts Label (plain text) → value (HTML, already escaped).
	 * @return string
	 */
	private function facts_html( array $facts ): string {
		$html = '';

		foreach ( $facts as $label => $value ) {
			$html .= sprintf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html( (string) $label ), $value );
		}

		return '<dl class="woodev-facts">' . $html . '</dl>';
	}

	/**
	 * The heading of an account's block: its name, else its cabinet identifier, else its id.
	 *
	 * @param Notification_Account $account Account.
	 * @return string
	 */
	private function account_title( Notification_Account $account ): string {
		if ( '' !== trim( $account->name() ) ) {
			return trim( $account->name() );
		}

		return '' !== trim( $account->external_id() ) ? trim( $account->external_id() ) : '#' . $account->id();
	}

	/**
	 * Builds the four action buttons for an account (`register`, `update_types`, `enable`, `check`).
	 *
	 * @param int $account_id Account id.
	 * @return Settings_Action[]
	 */
	private function tools_for_account( int $account_id ): array {
		return [
			Settings_Action::create(
				$this->tool_id( $account_id, 'register' ),
				__( 'Регистрация адреса', 'woodev-plugin-framework' ),
				__( 'Передать адрес приёма уведомлений в кабинет маркетплейса', 'woodev-plugin-framework' ),
				__( 'Зарегистрировать адрес', 'woodev-plugin-framework' ),
				function () use ( $account_id ): Settings_Action_Result {
					return $this->run_action(
						$account_id,
						static function ( Push_Admin $admin, Notification_Account $account, string $url ): Settings_Action_Result {
							$outcome = $admin->register( $account, $url );
							if ( Push_Admin::DISABLED === $outcome ) {
								return Settings_Action_Result::failure( __( 'Маркетплейс отключил отправку уведомлений на этот адрес. Нажмите «Возобновить уведомления».', 'woodev-plugin-framework' ) );
							}
							return Settings_Action_Result::success( __( 'Адрес уведомлений зарегистрирован.', 'woodev-plugin-framework' ) );
						}
					);
				}
			),
			Settings_Action::create(
				$this->tool_id( $account_id, 'check' ),
				__( 'Проверка связи', 'woodev-plugin-framework' ),
				__( 'Попросить маркетплейс отправить проверочный запрос на адрес сайта', 'woodev-plugin-framework' ),
				__( 'Проверить связь', 'woodev-plugin-framework' ),
				function () use ( $account_id ): Settings_Action_Result {
					return $this->run_action(
						$account_id,
						static function ( Push_Admin $admin, Notification_Account $account, string $url ): Settings_Action_Result {
							$res = $admin->check( $account, $url );
							if ( empty( $res['active'] ) ) {
								$errs = isset( $res['errors'] ) && is_array( $res['errors'] ) ? array_filter( array_map( 'strval', $res['errors'] ) ) : [];
								$msg  = [] !== $errs
									? implode( '; ', $errs )
									: __( 'Проверка уведомлений не прошла.', 'woodev-plugin-framework' );
								return Settings_Action_Result::failure( $msg );
							}
							return Settings_Action_Result::success( __( 'Проверка прошла успешно — маркетплейс достучался до сайта.', 'woodev-plugin-framework' ) );
						}
					);
				}
			),
			Settings_Action::create(
				$this->tool_id( $account_id, 'update_types' ),
				__( 'Типы событий', 'woodev-plugin-framework' ),
				__( 'Привести список типов событий в соответствие с настройками аккаунта', 'woodev-plugin-framework' ),
				__( 'Обновить типы событий', 'woodev-plugin-framework' ),
				function () use ( $account_id ): Settings_Action_Result {
					return $this->run_action(
						$account_id,
						static function ( Push_Admin $admin, Notification_Account $account, string $url ): Settings_Action_Result {
							$outcome = $admin->update_types( $account, $url );
							if ( Push_Admin::NOT_REGISTERED === $outcome ) {
								return Settings_Action_Result::failure( __( 'Адрес ещё не зарегистрирован — сначала нажмите «Зарегистрировать адрес».', 'woodev-plugin-framework' ) );
							}
							return Settings_Action_Result::success( __( 'Список типов уведомлений актуален.', 'woodev-plugin-framework' ) );
						}
					);
				}
			),
			Settings_Action::create(
				$this->tool_id( $account_id, 'enable' ),
				__( 'Доставка уведомлений', 'woodev-plugin-framework' ),
				__( 'Возобновить доставку уведомлений после автоматического отключения', 'woodev-plugin-framework' ),
				__( 'Возобновить уведомления', 'woodev-plugin-framework' ),
				function () use ( $account_id ): Settings_Action_Result {
					return $this->run_action(
						$account_id,
						static function ( Push_Admin $admin, Notification_Account $account, string $url ): Settings_Action_Result {
							if ( ! $admin->enable( $account, $url ) ) {
								return Settings_Action_Result::failure( __( 'Адрес ещё не зарегистрирован — сначала нажмите «Зарегистрировать адрес».', 'woodev-plugin-framework' ) );
							}
							return Settings_Action_Result::success( __( 'Доставка уведомлений включена.', 'woodev-plugin-framework' ) );
						}
					);
				}
			),
		];
	}

	/**
	 * Builds a globally unique tool id for one account and action.
	 *
	 * @since 2.1.2
	 *
	 * @param int    $account_id Account id.
	 * @param string $action     Action key (`register`, `update_types`, `enable`, `check`).
	 * @return string
	 */
	public function tool_id( int $account_id, string $action ): string {
		return sprintf( 'woodev_%s_notifications_%d_%s', $this->plugin_slug, $account_id, $action );
	}

	/**
	 * Executes a remote push action under the licence gate, refreshes stored registration state and redacts errors. A failure of
	 * the shop's own database is logged and answered with a general sentence.
	 *
	 * @param int      $account_id Account id.
	 * @param callable $operation  `function ( Push_Admin $admin, Notification_Account $account, string $url ): Settings_Action_Result`.
	 * @return Settings_Action_Result
	 */
	private function run_action( int $account_id, callable $operation ): Settings_Action_Result {
		if ( ! $this->license->is_in_force() ) {
			return Settings_Action_Result::failure( __( 'Лицензия не действует — продлите её на странице лицензии Woodev.', 'woodev-plugin-framework' ) );
		}

		try {
			return $this->run_against_marketplace( $account_id, $operation );
		} catch ( Persistence_Exception | Account_Read_Exception $e ) {
			return $this->database_failure( $account_id, $e );
		}
	}

	/**
	 * Runs the push action of one account and refreshes what the shop stores about its URL.
	 *
	 * @param int      $account_id Account id.
	 * @param callable $operation  See {@see self::run_action()}.
	 * @return Settings_Action_Result
	 * @throws Persistence_Exception|Account_Read_Exception When the shop's database refuses.
	 */
	private function run_against_marketplace( int $account_id, callable $operation ): Settings_Action_Result {
		$account = $this->accounts->find( $account_id );
		if ( null === $account ) {
			return Settings_Action_Result::failure( __( 'Аккаунт не найден.', 'woodev-plugin-framework' ) );
		}

		$admin = $this->adapter->push_admin( $account_id );
		if ( null === $admin ) {
			return Settings_Action_Result::failure( __( 'Push-уведомления недоступны для этого аккаунта.', 'woodev-plugin-framework' ) );
		}

		$url = Notification_Url::for_account( $this->adapter->id(), $account );

		try {
			$result = call_user_func( $operation, $admin, $account, $url );
			( new Registration_Refresher( $this->accounts, $this->adapter->id() ) )->refresh( $admin, $account );

			return $result;
		} catch ( Persistence_Exception | Account_Read_Exception $e ) {
			throw $e;
		} catch ( \Throwable $e ) {
			$safe = Report_Redactor::redact_text(
				$e->getMessage(),
				$this->adapter->credential_fields()->secrets(),
				[ $account->token() ]
			);

			return Settings_Action_Result::failure( '' !== $safe ? $safe : __( 'Не удалось выполнить запрос к маркетплейсу.', 'woodev-plugin-framework' ) );
		}
	}

	/**
	 * Logs a refusal of the shop's database and answers without its text.
	 *
	 * @param int        $account_id Account id.
	 * @param \Throwable $failure    What was refused.
	 * @return Settings_Action_Result
	 */
	private function database_failure( int $account_id, \Throwable $failure ): Settings_Action_Result {
		if ( null !== $this->log_error ) {
			call_user_func( $this->log_error, 'notifications: account ' . $account_id . ': ' . $failure->getMessage() );
		}

		return Settings_Action_Result::failure( Persistence_Exception::reason_for_merchant( $failure ) );
	}
}
