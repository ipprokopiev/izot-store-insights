<?php
defined( 'ABSPATH' ) || exit;

class SI_Settings {

	const OPTION = 'si_settings';

	private static $cache = null;

	public static function defaults() {
		return array(
			// Проследяване
			'exclude_admins'      => 1,
			'abandon_minutes'     => 60,
			'lost_after_days'     => 30,
			'retention_days'      => 365,
			'restore_to'          => 'checkout', // checkout | cart
			'geo_provider'        => 'auto',     // auto | ipinfo | off
			'geo_token'           => '',
			'gsc_property'        => '',
			'gsc_brand'           => 'izot', // думи на марката, разделени със запетая
			'sales_onhold'        => 0,
			'feeds_enabled'       => array(),
			'llms_enabled'        => 0,
			'llms_intro'          => '',
			'llms_products'       => 20,
			'llms_pages'          => array(),
			'llms_email'          => '',
			'schema_enabled'      => 1,  // brand, GTIN and condition in the product data
			'schema_shipping'     => 0,  // delivery in the product data (needs the values below)
			'schema_ship_cost'    => 0,
			'schema_handling_days' => 1,
			'schema_transit_days' => 2,
			'schema_returns'      => 0,
			'schema_return_days'  => 14,
			'schema_return_fees'  => 'customer',
			'schema_ship_mode'    => 'offer', // offer: the price in every product; policy: one shop-wide delivery policy (Organization → hasShippingService)
			'schema_ship_name'    => '',
			'schema_ship_rate'    => 'exact', // exact price, or "up to" (maxValue)
			'schema_ship_free_from' => 0,     // free delivery from this order value (0 = none)
			'feeds_out_of_stock'  => 0,
			'feeds_excluded_cats' => array(),
			'feeds_brand'         => '',
			'feeds_delivery_days' => 1,
			'feeds_backorder_days' => 5,
			'feeds_delivery_cost' => '',
			'bot_carts_auto'      => 0, // daily clean-up of fake carts from bots

			// Известия за наличност (текстовете са за клиентите – на езика на магазина)
			'bis_enabled'         => 1,
			'bis_heading'         => 'Няма наличност? Ще ви пишем веднага, щом продуктът се върне.',
			'bis_button'          => 'Уведоми ме',
			'bis_note'            => 'Ще използваме имейла ви само за това известие.',
			'bis_bg'              => '', // празно = цветовете на темата / по подразбиране
			'bis_border'          => '',
			'bis_text'            => '',
			'bis_btn_bg'          => '',
			'bis_btn_text'        => '',
			'bis_radius'          => 14,
			'update_url'          => 'https://github.com/ipprokopiev/izot-store-insights',
			'update_token'        => '', // GitHub token for a private repository (Contents: Read)
			// Review requests after a completed order (texts are for customers – in the shop's language)
			'review_enabled'      => 0,
			'review_enabled_at'   => 0,  // only orders completed after this moment get a request
			'review_days'         => 7,  // days after the order is completed
			'review_subject'      => 'Как ви се струва {product_name}?',
			'review_heading'      => 'Вашето мнение е важно за нас',
			'review_body'         => "{greeting}

Надяваме се, че поръчка №{order_number} от {site_name} ви е харесала. Ще ни помогнете много, ако оцените продуктите – отнема по-малко от минута и помага на другите клиенти да изберат.

{review_items}

Благодарим ви!",
			'review_button'       => 'Оценете',

			// Weekly report for the owner
			'digest_email'        => 1,
			'digest_to'           => '', // empty = the address for shop notifications / the site admin
			'digest_day'          => 1,  // 1 = Monday … 7 = Sunday
			'digest_hour'         => 9,

			'stock_days'          => 30, // средни продажби за последните X дни
			'stock_lead'          => 7,  // дни за доставка от доставчика
			'stock_cover'         => 30, // за колко дни напред да стигне зареждането
			'ip_mode'             => 'full', // full | masked | off
			'ip_retention_days'   => 90,

			// Блокиране
			'ip_source'           => 'auto',  // auto | remote | cloudflare | xff
			'block_enabled'       => 0,
			'block_scope'         => 'site',  // site | shop
			'country_mode'        => 'block', // block = блокирай избраните | allow = разреши само избраните
			'block_countries'     => array(),
			'block_unknown'       => 0,
			'block_allow_bots'    => 1,
			'bots_exclude_stats'  => 1,
			'journey_countries'   => null, // null = държавата на магазина; празен масив = всички
			'bot_sources'         => null, // null = по подразбиране (всички без GPTBot)
			'block_ips'           => '',
			'allow_ips'           => '',
			'block_message'       => "Достъпът до този сайт от вашето местоположение е ограничен.\nAccess to this website from your location is restricted.",
			'block_redirect'      => '',
			// Bot protection (SI_Guard) – independent of country/IP blocking
			'guard_enabled'       => 1,
			'guard_fake_bots'     => 1,  // fake Googlebot/Bingbot… (not in the official IP list, fails DNS)
			'guard_tools'         => 1,  // scripts, HTTP libraries, headless browsers, scanners
			'guard_seo'           => 0,  // SEO and data crawlers (Ahrefs, Semrush, Bytespider…)
			'guard_cart_bots'     => 1,  // bots cannot add to cart
			'guard_rate'          => 1,  // rate limit for add to cart and checkout
			'guard_cart_limit'    => 60, // add to cart per IP in 10 minutes
			'guard_checkout_limit' => 10, // checkout attempts per IP in an hour
			'guard_ua_extra'      => '', // own User-Agent rules, one per line

			// На кого и кога пишем
			'min_cart_total'      => 0,
			'exclude_roles'       => array(),
			'frequency_days'      => 7,  // най-много една поредица на клиент за X дни (0 = без ограничение)
			'quiet_start'         => 22, // без изпращане от 22:00
			'quiet_end'           => 8,  // до 08:00 (еднакви стойности = изключено)

			// Купони (общи)
			'coupon_prefix'       => 'back-',
			'coupon_min_total'    => 0,
			'coupon_exclude_sale' => 0,
			'coupon_individual'   => 1,

			// Известие към магазина
			'admin_notify_min'    => 0,
			'admin_notify_email'  => '',

			// Подател и дизайн
			'from_name'           => '',
			'from_email'          => '',
			'reply_to'            => '',
			'button_text'         => 'Завърши поръчката',
			'button_color'        => '',
			'footer_note'         => 'Получавате това писмо, защото оставихте продукти в количката си в {site_name}.',

			'steps'               => array(
				1 => array(
					'enabled'       => 1,
					'delay_hours'   => 1,
					'coupon_type'   => 'none',
					'coupon_amount' => 0,
					'coupon_days'   => 3,
					'subject'       => 'Забравихте нещо в количката си',
					'heading'       => 'Количката ви ви чака',
					'body'          => "{greeting}\n\nЗабелязахме, че оставихте продукти в количката си в {site_name}. Запазихме ги за вас:\n\n{cart_items}\n\n{recover_button}\n\nАко нещо ви е затруднило при поръчката – доставка, плащане или размер – просто отговорете на този имейл и ще помогнем.",
				),
				2 => array(
					'enabled'       => 1,
					'delay_hours'   => 24,
					'coupon_type'   => 'percent',
					'coupon_amount' => 10,
					'coupon_days'   => 3,
					'subject'       => 'Продуктите в количката ви все още са налични',
					'heading'       => 'Малък подарък от нас',
					'body'          => "{greeting}\n\nПродуктите, които разглеждахте, все още ви чакат:\n\n{cart_items}\n\n{coupon_block}\n\n{recover_button}",
				),
				3 => array(
					'enabled'       => 1,
					'delay_hours'   => 72,
					'coupon_type'   => 'percent',
					'coupon_amount' => 10,
					'coupon_days'   => 3,
					'subject'       => 'Последно напомняне за количката ви',
					'heading'       => 'Последен шанс',
					'body'          => "{greeting}\n\nТова е последното ни напомняне. Не можем да гарантираме наличността на тези продукти още дълго:\n\n{cart_items}\n\n{coupon_block}\n\n{recover_button}",
				),
				4 => array(
					'enabled'       => 0,
					'delay_hours'   => 120,
					'coupon_type'   => 'free_shipping',
					'coupon_amount' => 0,
					'coupon_days'   => 3,
					'subject'       => 'Безплатна доставка за вашата поръчка',
					'heading'       => 'Доставката е от нас',
					'body'          => "{greeting}\n\nЗа да ви е по-лесно, поемаме доставката на продуктите от количката ви:\n\n{cart_items}\n\n{coupon_block}\n\n{recover_button}",
				),
				5 => array(
					'enabled'       => 0,
					'delay_hours'   => 168,
					'coupon_type'   => 'none',
					'coupon_amount' => 0,
					'coupon_days'   => 3,
					'subject'       => 'Можем ли да помогнем с нещо?',
					'heading'       => 'Ще се радваме на мнението ви',
					'body'          => "{greeting}\n\nЗабелязахме, че не завършихте поръчката си в {site_name}. Ако нещо ви е спряло – цена, доставка, начин на плащане – отговорете ни с едно изречение. Това ни помага да станем по-добри.\n\n{recover_button}",
				),
			),
		);
	}

	/** Превръща настройки от версия 1.0 (един общ процент) в новите настройки по стъпки. */
	private static function migrate( $saved ) {
		if ( empty( $saved['steps'] ) || ! is_array( $saved['steps'] ) ) {
			return $saved;
		}
		foreach ( $saved['steps'] as $i => $st ) {
			if ( is_array( $st ) && ! isset( $st['coupon_type'] ) && isset( $st['coupon'] ) ) {
				$saved['steps'][ $i ]['coupon_type']   = $st['coupon'] ? 'percent' : 'none';
				$saved['steps'][ $i ]['coupon_amount'] = isset( $saved['coupon_percent'] ) ? (float) $saved['coupon_percent'] : 10;
				$saved['steps'][ $i ]['coupon_days']   = isset( $saved['coupon_days'] ) ? (int) $saved['coupon_days'] : 3;
			}
		}
		return $saved;
	}

	public static function all() {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$defaults = self::defaults();
		$saved    = get_option( self::OPTION, array() );
		$saved    = self::migrate( is_array( $saved ) ? $saved : array() );
		$settings = wp_parse_args( $saved, $defaults );

		foreach ( $defaults['steps'] as $i => $step ) {
			$current                 = isset( $settings['steps'][ $i ] ) && is_array( $settings['steps'][ $i ] ) ? $settings['steps'][ $i ] : array();
			$settings['steps'][ $i ] = wp_parse_args( $current, $step );
		}
		$settings['steps'] = array_intersect_key( $settings['steps'], $defaults['steps'] );
		ksort( $settings['steps'] );
		if ( ! is_array( $settings['exclude_roles'] ) ) {
			$settings['exclude_roles'] = array();
		}
		if ( '' !== (string) $settings['geo_token'] && class_exists( 'SI_Geo' ) ) {
			$settings['geo_token'] = SI_Geo::clean_token( $settings['geo_token'] );
		}
		// Адресът за обновявания се премести: старият адрес по подразбиране се сменя с новия.
		// Updates moved to GitHub (2.30): the old default addresses switch to the repository.
		if ( in_array( $settings['update_url'], array( 'https://izot.bg/updates/izot-insights.json', 'https://webgsegin.net/updates/izot-insights.json', 'https://webgdesign.net/updates/izot-insights.json' ), true ) ) {
			$settings['update_url'] = 'https://github.com/ipprokopiev/izot-store-insights';
		}
		if ( ! is_array( $settings['journey_countries'] ) ) {
			$base                          = strtoupper( strtok( (string) get_option( 'woocommerce_default_country', '' ), ':' ) );
			$settings['journey_countries'] = preg_match( '/^[A-Z]{2}$/', $base ) ? array( $base ) : array();
		}
		if ( ! is_array( $settings['bot_sources'] ) ) {
			$settings['bot_sources'] = class_exists( 'SI_Bots' ) ? SI_Bots::default_enabled() : array();
		}
		if ( ! is_array( $settings['block_countries'] ) ) {
			$settings['block_countries'] = array();
		}

		self::$cache = $settings;
		return $settings;
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function update( $settings ) {
		update_option( self::OPTION, $settings, true ); // read on every request
		self::$cache = null;
	}
}
