<?php
defined( 'ABSPATH' ) || exit;

/**
 * Access-log analysis: finds the patterns of bots in the server log and suggests Cloudflare rules.
 * Moved here from “IZOT Insights – Bot protection (Cloudflare)” 1.2.0.
 *
 * The log is read in two streaming passes (first: the last time and the site's own addresses, second: the counts),
 * so memory stays small even with a big log during an attack. Report option: izic_report.
 */
final class SI_Analyzer {

	const REPORT_OPT = 'izic_report';
	const STATIC_RE  = '/\.(css|js|png|jpe?g|webp|gif|svg|woff2?|ttf|eot|ico|map|avif)(\?|$)/i';
	const LINE_RE    = '/^(\S+) \S+ (\S+) \[([^\]]+)\] "(\S+) (\S+)[^"]*" (\d{3}) \S+ "([^"]*)" "([^"]*)"/';
	const MAX_IPS    = 60000;

	/** Address parameters that bots like to crawl. */
	public static function watched_keys() {
		return array(
			'add-to-cart'  => array( 'label' => __( 'Add to cart from a link (?add-to-cart=)', 'store-insights' ), 'match' => '/(^|&)add-to-cart=/' ),
			'filter'       => array( 'label' => __( 'Filters (?filter_…)', 'store-insights' ), 'match' => '/(^|&)filter_[a-z0-9_-]+=/i' ),
			'orderby'      => array( 'label' => __( 'Sorting (?orderby=)', 'store-insights' ), 'match' => '/(^|&)orderby=/' ),
			'price'        => array( 'label' => __( 'Price filter (?min_price= / ?max_price=)', 'store-insights' ), 'match' => '/(^|&)(min|max)_price=/' ),
			'stock_status' => array( 'label' => __( 'Stock filter (?stock_status=)', 'store-insights' ), 'match' => '/(^|&)stock_status=/' ),
			'view'         => array( 'label' => __( 'Shop view (?per_page= / ?shop_view= / ?product_count=)', 'store-insights' ), 'match' => '/(^|&)(per_page|shop_view|product_count|query_type_[a-z0-9_-]+)=/i' ),
			'search'       => array( 'label' => __( 'Search (?s=)', 'store-insights' ), 'match' => '/(^|&)s=/' ),
		);
	}

	public static function bad_ua_tokens() {
		return array( 'python-requests', 'python-urllib', 'aiohttp', 'httpx', 'curl/', 'wget/', 'Go-http-client', 'okhttp', 'Java/', 'libwww-perl', 'Scrapy', 'HeadlessChrome', 'PhantomJS', 'AhrefsBot', 'SemrushBot', 'MJ12bot', 'DotBot', 'PetalBot', 'Bytespider', 'DataForSeoBot', 'BLEXBot', 'Dataprovider', 'serpstatbot', 'SeekportBot', 'MegaIndex', 'ZoominfoBot', 'Barkrowler', 'ImagesiftBot', 'AwarioBot' );
	}

	/* ---------- Log location ---------- */

	public static function candidates() {
		$host = preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$user = function_exists( 'get_current_user' ) ? get_current_user() : '';
		$home = dirname( untrailingslashit( ABSPATH ) );
		$out  = array();
		foreach ( array( $home, '/home/' . $user ) as $h ) {
			$out[] = $h . '/access-logs/' . $host . '-ssl_log';
			$out[] = $h . '/access-logs/' . $host;
		}
		foreach ( array( '/usr/local/apache/domlogs/' . $user . '/', '/var/log/apache2/domlogs/' . $user . '/', '/usr/local/apache/domlogs/' ) as $d ) {
			$out[] = $d . $host . '-ssl_log';
			$out[] = $d . $host;
		}
		return array_values( array_unique( $out ) );
	}

	public static function find_log() {
		$o = SI_CF::settings();
		if ( ! empty( $o['log_path'] ) ) {
			return @is_readable( $o['log_path'] ) ? $o['log_path'] : ''; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		foreach ( self::candidates() as $p ) {
			if ( @is_readable( $p ) && @is_file( $p ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				return $p;
			}
		}
		return '';
	}

	/* ---------- Reading ---------- */

	/** Opens the log (plain or .gz); for a plain file skips to the last $max_bytes. Returns array( handle, is_gz ) or WP_Error. */
	private static function open( $path, $max_bytes ) {
		$gz = '.gz' === strtolower( substr( $path, -3 ) );
		$fh = $gz ? @gzopen( $path, 'rb' ) : @fopen( $path, 'rb' ); // phpcs:ignore
		if ( ! $fh ) {
			/* translators: %s: file path */
			return new WP_Error( 'izic_log', sprintf( __( 'The file cannot be opened: %s', 'store-insights' ), $path ) );
		}
		if ( ! $gz ) {
			$size = @filesize( $path ); // phpcs:ignore
			if ( $size > $max_bytes ) {
				fseek( $fh, $size - $max_bytes );
				fgets( $fh ); // unfinished line
			}
		}
		return array( $fh, $gz );
	}

	/** Calls $fn( ip, user, ts, method, path, status, ua ) for every valid line. */
	private static function each_line( $path, $max_bytes, $fn ) {
		$o = self::open( $path, $max_bytes );
		if ( is_wp_error( $o ) ) {
			return $o;
		}
		list( $fh, $gz ) = $o;
		$n = 0;
		while ( ! ( $gz ? gzeof( $fh ) : feof( $fh ) ) ) {
			$line = $gz ? gzgets( $fh, 16384 ) : fgets( $fh, 16384 );
			if ( false === $line || ! preg_match( self::LINE_RE, $line, $m ) ) {
				continue;
			}
			$dt = DateTime::createFromFormat( 'd/M/Y:H:i:s O', $m[3] );
			if ( ! $dt ) {
				continue;
			}
			$n++;
			$fn( $m[1], $m[2], $dt->getTimestamp(), $m[4], $m[5], (int) $m[6], $m[8] );
		}
		$gz ? gzclose( $fh ) : fclose( $fh );
		return $n;
	}

	private static function is_google( $ip ) {
		return 0 === strpos( $ip, '66.249.' ) || 0 === stripos( $ip, '2001:4860:4801:' ) || ( class_exists( 'SI_Bots' ) && SI_Bots::match( $ip ) && 0 === strpos( (string) SI_Bots::match( $ip ), 'google' ) );
	}

	private static function is_facebook( $ip ) {
		foreach ( array( '2a03:2880:', '31.13.', '66.220.', '69.63.', '69.171.', '157.240.', '173.252.', '179.60.', '185.60.', '129.134.' ) as $p ) {
			if ( 0 === stripos( $ip, $p ) ) {
				return true;
			}
		}
		return false;
	}

	/* ---------- Analysis ---------- */

	/**
	 * Analyses a file (or .gz). $hours – how many hours back from the last line.
	 * Returns the report array or WP_Error.
	 */
	public static function analyze_file( $path, $hours = 24, $max_bytes = 26214400, $source_label = '' ) {
		@set_time_limit( 120 ); // phpcs:ignore
		$o      = SI_CF::settings();
		$keys   = self::watched_keys();
		$badtok = self::bad_ua_tokens();
		$server = isset( $_SERVER['SERVER_ADDR'] ) ? (string) $_SERVER['SERVER_ADDR'] : '';
		$whole  = max( 1, (int) $hours ) * HOUR_IN_SECONDS;

		// Pass 1: the last time in the log and the site's own addresses (logged-in users, the dashboard).
		$last_ts = 0;
		$own_raw = array();
		$res     = self::each_line( $path, $max_bytes, function ( $ip, $user, $ts, $method, $req, $st ) use ( &$last_ts, &$own_raw ) {
			if ( $ts > $last_ts ) {
				$last_ts = $ts;
			}
			if ( '-' !== $user ) {
				$own_raw[ $ip ] = array( $ts, 'user', $user );
			} elseif ( 200 === $st && preg_match( '#^/wp-admin/(?!admin-ajax\.php)[a-z0-9_-]+\.php#i', $req ) && ! isset( $own_raw[ $ip ] ) ) {
				$own_raw[ $ip ] = array( $ts, 'admin', '' );
			} elseif ( 200 === $st && preg_match( '#^/(izot-app/|izot-mcp/|wp-json/izot-insights/v1/app)#', $req ) && ! isset( $own_raw[ $ip ] ) ) {
				$own_raw[ $ip ] = array( $ts, 'app', '' ); // only a signed-in manager gets 200 here – e.g. your phone
			}
		} );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( ! $res || ! $last_ts ) {
			return new WP_Error( 'izic_empty', __( 'The file has no lines in the access log format.', 'store-insights' ) );
		}

		$from  = $last_ts - $whole;
		$short = $last_ts - max( 1, (int) $o['short_minutes'] ) * MINUTE_IN_SECONDS;
		$long  = $last_ts - max( 1, (int) $o['long_hours'] ) * HOUR_IN_SECONDS;
		$tz    = wp_timezone();
		// Only requests after the address's last punishment count (otherwise old requests would raise the level at once).
		$since = SI_Limiter::since_map();

		$own = array();
		if ( $server ) {
			$own[ $server ] = __( 'the server', 'store-insights' );
		}
		foreach ( $own_raw as $ip => $x ) {
			if ( $x[0] >= $from ) {
				/* translators: %s: user name */
				$own[ $ip ] = 'user' === $x[1] ? sprintf( __( 'logged-in user (%s)', 'store-insights' ), $x[2] ) : ( 'app' === $x[1] ? __( 'the IZOT Insights app', 'store-insights' ) : __( 'logged in to the dashboard', 'store-insights' ) );
			}
		}
		unset( $own_raw );
		foreach ( preg_split( '/[\r\n,]+/', (string) $o['whitelist'] . "\n" . (string) SI_Settings::get( 'allow_ips' ) ) as $w ) {
			$w = trim( preg_replace( '/#.*$/', '', $w ) );
			if ( $w && filter_var( $w, FILTER_VALIDATE_IP ) ) {
				$own[ $w ] = __( 'always allowed', 'store-insights' );
			}
		}

		// Pass 2: the counts.
		$A = array(
			'total' => 0, 'static' => 0, 'e5' => 0, 'hours' => array_fill( 0, 24, 0 ), 'err' => array_fill( 0, 24, 0 ),
			'ips' => array(), 'pat' => array(), 'uas' => array(), 'bad' => array(), 'fake' => array(),
			'xmlrpc' => array( 'n' => 0, 'ips' => array() ), 'login' => array( 'n' => 0, 'ips' => array() ),
		);
		$empty_label = __( '(empty)', 'store-insights' );
		self::each_line( $path, $max_bytes, function ( $ip, $user, $ts, $method, $req, $st, $ua ) use ( &$A, $from, $short, $long, $tz, $since, $own, $keys, $badtok, $empty_label ) {
			if ( $ts < $from ) {
				return;
			}
			$A['total']++;
			$h = (int) wp_date( 'G', $ts, $tz );
			$A['hours'][ $h ]++;
			$is5 = $st >= 500;
			if ( $is5 ) {
				$A['e5']++;
				$A['err'][ $h ]++;
			}
			$is_static = (bool) preg_match( self::STATIC_RE, $req );
			if ( $is_static ) {
				$A['static']++;
			}
			$is_own    = isset( $own[ $ip ] );
			$is_google = false !== stripos( $ua, 'Googlebot' ) || false !== stripos( $ua, 'Google-InspectionTool' );
			$is_fb     = false !== stripos( $ua, 'facebookexternalhit' ) || false !== stripos( $ua, 'meta-externalagent' );
			$verified  = ( $is_google && self::is_google( $ip ) ) || ( $is_fb && self::is_facebook( $ip ) ) || false !== stripos( $ua, 'bingbot' );
			if ( ( $is_google && ! self::is_google( $ip ) ) || ( $is_fb && ! self::is_facebook( $ip ) ) ) {
				$A['fake'][ $ip ] = isset( $A['fake'][ $ip ] ) ? $A['fake'][ $ip ] + 1 : 1;
			}

			if ( ! isset( $A['ips'][ $ip ] ) ) {
				if ( count( $A['ips'] ) > self::MAX_IPS ) {
					return;
				}
				$A['ips'][ $ip ] = array( 'n' => 0, 'html' => 0, 'e5' => 0, 'short' => 0, 'long' => 0, 'ua' => substr( $ua, 0, 160 ), 'sample' => '', 'verified' => $verified );
			}
			$I =& $A['ips'][ $ip ];
			$I['n']++;
			if ( $is5 ) {
				$I['e5']++;
			}
			if ( ! $is_static ) {
				$I['html']++;
				$fresh = ! isset( $since[ $ip ] ) || $ts >= $since[ $ip ];
				if ( $fresh && $ts >= $short ) {
					$I['short']++;
				}
				if ( $fresh && $ts >= $long ) {
					$I['long']++;
				}
				if ( '' === $I['sample'] ) {
					$I['sample'] = substr( $req, 0, 140 );
				}
			}
			unset( $I );

			if ( ! $is_static ) {
				$uak            = substr( $ua, 0, 160 );
				$A['uas'][ $uak ] = isset( $A['uas'][ $uak ] ) ? $A['uas'][ $uak ] + 1 : 1;
				if ( '' === trim( $ua ) || '-' === $ua ) {
					$A['bad'][ $empty_label ] = isset( $A['bad'][ $empty_label ] ) ? $A['bad'][ $empty_label ] + 1 : 1;
				} else {
					foreach ( $badtok as $t ) {
						if ( false !== stripos( $ua, $t ) ) {
							$A['bad'][ $t ] = isset( $A['bad'][ $t ] ) ? $A['bad'][ $t ] + 1 : 1;
							break;
						}
					}
				}
			}
			if ( false !== stripos( $req, '/xmlrpc.php' ) && ! $is_own ) {
				$A['xmlrpc']['n']++;
				$A['xmlrpc']['ips'][ $ip ] = 1;
			}
			if ( 'POST' === $method && false !== stripos( $req, '/wp-login.php' ) && ! $is_own ) {
				$A['login']['n']++;
				$A['login']['ips'][ $ip ] = 1;
			}

			$q = (string) wp_parse_url( $req, PHP_URL_QUERY );
			if ( '' === $q || $is_own || $verified ) {
				return;
			}
			foreach ( $keys as $k => $def ) {
				if ( ! preg_match( $def['match'], $q ) ) {
					continue;
				}
				if ( ! isset( $A['pat'][ $k ] ) ) {
					$A['pat'][ $k ] = array( 'n' => 0, 'e5' => 0, 'ips' => array(), 'hours' => array_fill( 0, 24, 0 ), 'samples' => array(), 'paths' => array() );
				}
				$P =& $A['pat'][ $k ];
				$P['n']++;
				if ( $is5 ) {
					$P['e5']++;
				}
				$P['ips'][ $ip ] = isset( $P['ips'][ $ip ] ) ? $P['ips'][ $ip ] + 1 : 1;
				$P['hours'][ $h ]++;
				if ( count( $P['samples'] ) < 3 ) {
					$P['samples'][] = substr( $req, 0, 160 );
				}
				$base = preg_replace( '#/page/\d+/?$#', '/', (string) wp_parse_url( $req, PHP_URL_PATH ) );
				if ( isset( $P['paths'][ $base ] ) || count( $P['paths'] ) < 200 ) {
					$P['paths'][ $base ] = isset( $P['paths'][ $base ] ) ? $P['paths'][ $base ] + 1 : 1;
				}
				unset( $P );
			}
		} );
		if ( count( $A['uas'] ) > 2000 ) {
			arsort( $A['uas'] );
			$A['uas'] = array_slice( $A['uas'], 0, 200, true );
		}

		// Summary per pattern.
		$patterns = array();
		foreach ( $A['pat'] as $k => $P ) {
			$ipc = count( $P['ips'] );
			$few = 0;
			foreach ( $P['ips'] as $c ) {
				if ( $c <= 2 ) {
					$few++;
				}
			}
			arsort( $P['paths'] );
			$peak           = array_keys( $P['hours'], max( $P['hours'] ), true );
			$patterns[ $k ] = array(
				'key'     => $k,
				'label'   => $keys[ $k ]['label'],
				'n'       => $P['n'],
				'ips'     => $ipc,
				'few_pct' => $ipc ? (int) round( 100 * $few / $ipc ) : 0,
				'e5'      => $P['e5'],
				'e5_pct'  => $P['n'] ? (int) round( 100 * $P['e5'] / $P['n'] ) : 0,
				'peak'    => isset( $peak[0] ) ? (int) $peak[0] : 0,
				'peak_n'  => max( $P['hours'] ),
				'samples' => $P['samples'],
				'paths'   => array_slice( $P['paths'], 0, 3, true ),
			);
		}
		uasort( $patterns, function ( $a, $b ) {
			return $b['n'] - $a['n'];
		} );

		$ips = $A['ips'];
		unset( $A['ips'] );
		uasort( $ips, function ( $a, $b ) {
			return $b['html'] - $a['html'];
		} );
		$top_ips = array();
		foreach ( array_slice( $ips, 0, 40, true ) as $ip => $I ) {
			$I['ip']   = $ip;
			$I['own']  = isset( $own[ $ip ] ) ? $own[ $ip ] : '';
			$top_ips[] = $I;
		}
		// For the automatic blocking – everybody over the limits.
		$over = array();
		foreach ( $ips as $ip => $I ) {
			if ( isset( $own[ $ip ] ) || $I['verified'] ) {
				continue;
			}
			$why = '';
			if ( (int) $o['short_limit'] > 0 && $I['short'] >= (int) $o['short_limit'] ) {
				/* translators: 1: requests, 2: minutes */
				$why = sprintf( __( '%1$d requests in %2$d min. (from the log)', 'store-insights' ), $I['short'], (int) $o['short_minutes'] );
			} elseif ( (int) $o['long_limit'] > 0 && $I['long'] >= (int) $o['long_limit'] ) {
				/* translators: 1: requests, 2: hours */
				$why = sprintf( __( '%1$d requests in %2$d h (from the log)', 'store-insights' ), $I['long'], (int) $o['long_hours'] );
			}
			if ( $why ) {
				$over[ $ip ] = $why;
			}
		}
		$unique = count( $ips );
		unset( $ips );
		arsort( $A['uas'] );
		arsort( $A['bad'] );
		arsort( $A['fake'] );

		$report = array(
			'source'    => $source_label ? $source_label : $path,
			'generated' => time(),
			'from'      => $from,
			'to'        => $last_ts,
			'total'     => $A['total'],
			'static'    => $A['static'],
			'html'      => $A['total'] - $A['static'],
			'e5'        => $A['e5'],
			'unique'    => $unique,
			'hours'     => $A['hours'],
			'err_hours' => $A['err'],
			'patterns'  => array_values( $patterns ),
			'top_ips'   => $top_ips,
			'top_uas'   => array_slice( $A['uas'], 0, 15, true ),
			'bad_uas'   => $A['bad'],
			'fake'      => array_slice( $A['fake'], 0, 200, true ),
			'xmlrpc'    => array( 'n' => $A['xmlrpc']['n'], 'ips' => count( $A['xmlrpc']['ips'] ) ),
			'login'     => array( 'n' => $A['login']['n'], 'ips' => count( $A['login']['ips'] ) ),
			'own'       => $own,
			'over'      => $over,
		);
		$report['suggestions'] = self::suggestions( $report, $o );
		return $report;
	}

	/* ---------- Suggestions ---------- */

	/** The exact query strings from the site menus (e.g. the PROMO and NEW buttons) – they are never challenged. */
	public static function menu_queries() {
		$out   = array();
		$items = get_posts( array( 'post_type' => 'nav_menu_item', 'numberposts' => 500, 'post_status' => 'publish', 'fields' => 'ids' ) );
		$host  = wp_parse_url( home_url(), PHP_URL_HOST );
		foreach ( (array) $items as $id ) {
			$url = (string) get_post_meta( $id, '_menu_item_url', true );
			if ( '' === $url ) {
				continue;
			}
			$h = wp_parse_url( $url, PHP_URL_HOST );
			$q = (string) wp_parse_url( $url, PHP_URL_QUERY );
			if ( '' !== $q && ( ! $h || $h === $host ) && strlen( $q ) < 200 ) {
				$out[] = str_replace( '"', '', $q );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** The condition for the “crawling of parameters” rule per kind of address. */
	private static function key_condition( $key ) {
		switch ( $key ) {
			case 'filter':
				return 'http.request.uri.query contains "filter_"';
			case 'orderby':
				return 'http.request.uri.query contains "orderby="';
			case 'price':
				return 'http.request.uri.query contains "min_price=" or http.request.uri.query contains "max_price="';
			case 'stock_status':
				return 'http.request.uri.query contains "stock_status="';
			case 'view':
				return 'http.request.uri.query contains "per_page=" or http.request.uri.query contains "shop_view=" or http.request.uri.query contains "product_count=" or http.request.uri.query contains "query_type_"';
			case 'search':
				return 'http.request.uri.query contains "s="';
		}
		return '';
	}

	/**
	 * Suggestions grouped in at most 3 rules (the free Cloudflare plan allows 5 rules in total):
	 *  crawl – crawling of parameters (add-to-cart, filters…) → challenge;
	 *  bad   – scripts/SEO bots, fake search engines, xmlrpc → block;
	 *  heavy – single heavy addresses, logins from abroad → challenge.
	 * confidence: high | medium.
	 */
	public static function suggestions( $r, $o ) {
		$out  = array();
		$minn = max( 20, (int) $o['min_pattern'] );

		// --- crawl ---
		$hit     = array();
		$why     = array();
		$conf    = 'medium';
		$samples = array();
		$notes   = array();
		foreach ( $r['patterns'] as $p ) {
			$spread = $p['ips'] >= 30 && $p['few_pct'] >= 60;
			$harm   = $p['e5_pct'] >= 10 || ( $r['e5'] && $p['e5'] >= 0.3 * $r['e5'] );
			if ( $p['n'] < $minn || ! ( $spread || $harm ) || 'search' === $p['key'] ) {
				continue;
			}
			if ( $spread && $harm ) {
				$conf = 'high';
			}
			$hit[ $p['key'] ] = $p;
			/* translators: 1: kind of address, 2: requests, 3: addresses, 4: percent */
			$line = sprintf( __( '%1$s – %2$s requests from %3$s addresses (%4$d%% with 1–2 requests each)', 'store-insights' ), $p['label'], number_format_i18n( $p['n'] ), number_format_i18n( $p['ips'] ), $p['few_pct'] );
			if ( $p['e5'] ) {
				/* translators: 1: errors, 2: percent */
				$line .= sprintf( __( ', %1$s errors 500/503 (%2$d%%)', 'store-insights' ), number_format_i18n( $p['e5'] ), $p['e5_pct'] );
			}
			/* translators: %02d: hour */
			$why[] = $line . sprintf( __( ', peak %02d:00', 'store-insights' ), $p['peak'] );
			foreach ( $p['samples'] as $s ) {
				if ( count( $samples ) < 4 ) {
					$samples[] = $s;
				}
			}
		}
		if ( $hit ) {
			$parts = array();
			if ( isset( $hit['add-to-cart'] ) ) {
				$parts[] = '(http.request.uri.query contains "add-to-cart=")';
				$notes[] = __( 'The “Add to cart” button works through AJAX and does not use such a link.', 'store-insights' );
			}
			$xhr = array();
			foreach ( $hit as $k => $p ) {
				if ( 'add-to-cart' !== $k ) {
					$xhr[] = self::key_condition( $k );
				}
			}
			if ( $xhr ) {
				$parts[] = '((' . implode( ' or ', $xhr ) . ') and not any(http.request.headers["x-requested-with"][*] eq "XMLHttpRequest"))';
				$notes[] = __( 'Filters, sorting and views that people click go through AJAX and are not affected; only a directly opened link gets one short check.', 'store-insights' );
			}
			$expr = '(' . implode( ' or ', $parts ) . ') and not cf.client.bot';
			$menu = self::menu_queries();
			if ( $menu ) {
				$expr   .= ' and not (http.request.uri.query in {"' . implode( '" "', $menu ) . '"})';
				$notes[] = __( 'The addresses from the menus (e.g. PROMO and NEW) are excluded.', 'store-insights' );
			}
			$sum5 = 0;
			foreach ( $hit as $p ) {
				$sum5 += $p['e5'];
			}
			$lead = __( 'Many different addresses (usually 1–2 requests each – a network of proxies) crawl combinations of parameters. These pages are not cached and load the server.', 'store-insights' );
			if ( $r['e5'] && $sum5 ) {
				/* translators: %d: percent */
				$lead .= ' ' . sprintf( __( 'They are linked to about %d%% of the 500/503 errors in the period.', 'store-insights' ), min( 100, (int) round( 100 * $sum5 / $r['e5'] ) ) );
			}
			$out[] = array(
				'key'        => 'crawl',
				'title'      => __( 'Crawling of filters and “add to cart”', 'store-insights' ),
				'confidence' => $conf,
				'why'        => $lead . "\n• " . implode( "\n• ", $why ),
				'expr'       => $expr,
				'action'     => 'managed_challenge',
				'safe'       => implode( ' ', $notes ),
				'samples'    => $samples,
			);
		}

		// --- bad ---
		$parts = array();
		$why   = array();
		$toks  = array();
		$sum   = 0;
		$empty = false;
		$elab  = __( '(empty)', 'store-insights' );
		foreach ( $r['bad_uas'] as $t => $n ) {
			if ( $n < 5 ) {
				continue;
			}
			$sum += $n;
			if ( $elab === $t ) {
				$empty = true;
			} else {
				$toks[] = $t;
			}
		}
		if ( $sum >= 20 ) {
			$ua = array();
			if ( $empty ) {
				$ua[] = 'http.user_agent eq ""';
			}
			foreach ( $toks as $t ) {
				$ua[] = 'http.user_agent contains "' . str_replace( '"', '', $t ) . '"';
			}
			$parts[] = '((' . implode( ' or ', $ua ) . ') and not cf.client.bot)';
			/* translators: 1: requests, 2: list */
			$why[] = sprintf( __( 'scripts and SEO bots – %1$s requests (%2$s)', 'store-insights' ), number_format_i18n( $sum ), implode( ', ', array_merge( $empty ? array( __( 'empty User-Agent', 'store-insights' ) ) : array(), $toks ) ) );
		}
		if ( $r['fake'] && array_sum( $r['fake'] ) >= 5 ) {
			$list    = array_slice( array_keys( $r['fake'] ), 0, 100 );
			$parts[] = '(ip.src in {' . implode( ' ', $list ) . '})';
			/* translators: %d: addresses */
			$why[] = sprintf( __( '%d addresses call themselves Google/Facebook, but are not from their networks', 'store-insights' ), count( $r['fake'] ) );
		}
		if ( $r['xmlrpc']['n'] >= 10 ) {
			$parts[] = '(http.request.uri.path eq "/xmlrpc.php")';
			/* translators: %s: requests */
			$why[] = sprintf( __( '%s requests to xmlrpc.php', 'store-insights' ), number_format_i18n( $r['xmlrpc']['n'] ) );
		}
		if ( $parts ) {
			$out[] = array(
				'key'        => 'bad',
				'title'      => __( 'Scripts, SEO and fake bots', 'store-insights' ),
				'confidence' => 'high',
				'why'        => '• ' . implode( "\n• ", $why ),
				'expr'       => '(' . implode( ' or ', $parts ) . ') and not starts_with(http.request.uri.path, "/izot-mcp/")', // the AI connection is never blocked
				'action'     => 'block',
				'safe'       => __( 'These are not customers’ browsers; the real Google, Bing and Facebook are not affected, and the shop does not use xmlrpc.php.', 'store-insights' ),
				'samples'    => array(),
			);
		}

		// --- heavy ---
		$parts = array();
		$why   = array();
		$heavy = array();
		foreach ( $r['top_ips'] as $I ) {
			if ( '' === $I['own'] && ! $I['verified'] && $I['html'] >= max( 50, (int) $o['ip_threshold'] ) ) {
				$heavy[] = $I['ip'];
			}
		}
		if ( $heavy ) {
			$parts[] = '(ip.src in {' . implode( ' ', $heavy ) . '})';
			/* translators: 1: addresses, 2: requests */
			$why[] = sprintf( __( '%1$d addresses with more than %2$d page requests (yours are excluded)', 'store-insights' ), count( $heavy ), (int) $o['ip_threshold'] );
		}
		$home_cc = strtoupper( strtok( (string) get_option( 'woocommerce_default_country', 'BG' ), ':' ) );
		$home_cc = preg_match( '/^[A-Z]{2}$/', $home_cc ) ? $home_cc : 'BG';
		if ( $r['login']['n'] >= 30 ) {
			$parts[] = '(http.request.uri.path eq "/wp-login.php" and http.request.method eq "POST" and ip.src.country ne "' . $home_cc . '")';
			/* translators: 1: attempts, 2: addresses */
			$why[] = sprintf( __( '%1$s login attempts from %2$s addresses (a check only for logins from abroad)', 'store-insights' ), number_format_i18n( $r['login']['n'] ), number_format_i18n( $r['login']['ips'] ) );
		}
		if ( $parts ) {
			$out[] = array(
				'key'        => 'heavy',
				'title'      => __( 'Heavy addresses and login attempts', 'store-insights' ),
				'confidence' => 'medium',
				'why'        => '• ' . implode( "\n• ", $why ),
				'expr'       => '(' . implode( ' or ', $parts ) . ') and not starts_with(http.request.uri.path, "/izot-mcp/")',
				'action'     => 'managed_challenge',
				'safe'       => __( 'A check, not a block – a person passes with one click. Logins from your own country are not affected.', 'store-insights' ),
				'samples'    => array(),
			);
		}
		return $out;
	}

	/* ---------- Run & store ---------- */

	public static function run_from_server() {
		$path = self::find_log();
		if ( '' === $path ) {
			return new WP_Error( 'izic_nolog', __( 'The server log was not found or cannot be read. Upload the file by hand or enter the path in the settings.', 'store-insights' ) );
		}
		$o   = SI_CF::settings();
		$rep = self::analyze_file( $path, (int) $o['analyze_hours'] );
		if ( ! is_wp_error( $rep ) ) {
			update_option( self::REPORT_OPT, $rep, false );
		}
		return $rep;
	}

	public static function report() {
		$r = get_option( self::REPORT_OPT );
		return is_array( $r ) ? $r : null;
	}
}
