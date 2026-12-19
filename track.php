<?php
/**
 * IZOT Insights – лек endpoint за проследяване на прегледани страници.
 *
 * Повечето прегледани страници са в съществуваща сесия. За тях не е нужен целият WordPress
 * (плъгини, тема, WooCommerce), а само три заявки към базата. Затова тук WordPress се зарежда
 * със SHORTINIT (само $wpdb и настройките), което е многократно по-леко от admin-ajax.php
 * и не изчерпва лимита на PHP процесите при много посетители.
 *
 * Нова сесия (източник, геолокация, устройство, ботове) и влезли потребители НЕ се обработват тук:
 * отговорът е 409 и tracker.js изпраща същите данни към admin-ajax.php (SI_Tracker::handle()),
 * така че логиката и данните остават същите като преди.
 *
 * Отговори: 204 – записано или нарочно пропуснато; 409 – използвай admin-ajax.php; 405 – не е POST.
 */

// phpcs:disable WordPress.Security.NonceVerification.Missing -- публичен beacon; страниците са кеширани и нямат nonce.

header( 'Cache-Control: no-store, max-age=0' );
header( 'X-Robots-Tag: noindex' );

if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
	http_response_code( 405 );
	exit;
}

/** Край без отговор. */
function si_fast_done( $code = 204 ) {
	http_response_code( $code );
	exit;
}

/** Текст от POST: без тагове и контролни символи, с ограничена дължина (като sanitize_text_field). */
function si_fast_text( $key, $len ) {
	$value = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? $_POST[ $key ] : '';
	if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $value, 'UTF-8' ) ) {
		return '';
	}
	$value = strip_tags( $value );
	$value = preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value );
	$value = trim( preg_replace( '/\s+/u', ' ', (string) $value ) );
	return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $len ) : substr( $value, 0, $len );
}

function si_fast_id( $key ) {
	$value = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? strtolower( $_POST[ $key ] ) : '';
	return preg_match( '/^[a-f0-9]{32}$/', $value ) ? $value : '';
}

$si_vid = si_fast_id( 'vid' );
$si_sid = si_fast_id( 'sid' );
if ( '' === $si_vid || '' === $si_sid ) {
	si_fast_done();
}

// Ботове (същото правило като SI_Tracker::is_bot()).
$si_ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
if ( strlen( $si_ua ) < 20 || preg_match( '/bot|crawl|spider|slurp|facebookexternalhit|headless|lighthouse|pingdom|monitor|curl|wget|python|scrapy|preview|phantom|selenium|puppeteer|playwright|gtmetrix|pagespeed|ptst|scan|okhttp|go-http|axios|node-fetch|java\/|httpclient|libwww|feedfetcher|validator|archiver|transcoder|wordpress\//i', $si_ua ) ) {
	si_fast_done();
}

// Влезлите потребители минават през пълната обработка (изключване на администратори, user_id).
foreach ( array_keys( $_COOKIE ) as $si_cookie ) {
	if ( 0 === strpos( (string) $si_cookie, 'wordpress_logged_in_' ) ) {
		si_fast_done( 409 );
	}
}

// Намиране на wp-load.php (плъгинът е в wp-content/plugins/store-insights/).
$si_wp_load = '';
$si_dir     = __DIR__;
for ( $si_i = 0; $si_i < 6; $si_i++ ) {
	$si_dir = dirname( $si_dir );
	if ( is_file( $si_dir . '/wp-load.php' ) ) {
		$si_wp_load = $si_dir . '/wp-load.php';
		break;
	}
}
if ( '' === $si_wp_load ) {
	si_fast_done( 409 );
}

define( 'SHORTINIT', true );
require $si_wp_load;

global $wpdb;
if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
	si_fast_done( 409 );
}

// Адресът трябва да е от същия сайт.
$si_url   = isset( $_POST['url'] ) && is_string( $_POST['url'] ) ? $_POST['url'] : '';
$si_parts = parse_url( $si_url );
// One row instead of get_option(), which would load all autoloaded options of the site.
$si_home  = strtolower( (string) parse_url( defined( 'WP_HOME' ) ? (string) WP_HOME : (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'home' LIMIT 1" ), PHP_URL_HOST ) );
if ( empty( $si_parts['host'] ) || strtolower( $si_parts['host'] ) !== $si_home ) {
	si_fast_done();
}

$si_path  = isset( $si_parts['path'] ) ? rawurldecode( $si_parts['path'] ) : '/';
$si_path  = function_exists( 'mb_substr' ) ? mb_substr( $si_path, 0, 500 ) : substr( $si_path, 0, 500 );
$si_title = si_fast_text( 'title', 255 );

$si_types = array( 'home', 'search', 'shop', 'category', 'product', 'cart', 'checkout', 'thankyou', 'account', 'post', 'page', 'archive', '404', 'other' );
$si_type  = isset( $_POST['type'] ) && is_string( $_POST['type'] ) ? preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $_POST['type'] ) ) : 'other';
$si_type  = in_array( $si_type, $si_types, true ) ? $si_type : 'other';
$si_oid   = isset( $_POST['oid'] ) && is_numeric( $_POST['oid'] ) ? abs( (int) $_POST['oid'] ) : 0;
$si_q     = si_fast_text( 'q', 191 );
$si_qn    = '' !== $si_q && isset( $_POST['qn'] ) && is_numeric( $_POST['qn'] ) ? max( -1, (int) $_POST['qn'] ) : -1;
$si_now   = gmdate( 'Y-m-d H:i:s' );

$si_sessions  = $wpdb->prefix . 'si_sessions';
$si_pageviews = $wpdb->prefix . 'si_pageviews';

// Съществуваща сесия: същите заявки като в SI_Tracker::handle().
$si_updated = $wpdb->query( $wpdb->prepare(
	"UPDATE {$si_sessions} SET last_activity = %s, pageviews = pageviews + 1, current_path = %s, current_title = %s WHERE session_id = %s",
	$si_now, $si_path, $si_title, $si_sid
) );

if ( ! $si_updated ) {
	// Сесията я няма в базата (нова, изтекла или изтрита) – пълната обработка ще я създаде.
	si_fast_done( 409 );
}

// The visitor's "last seen" is set when a session starts – one write less per page view.
// A plain INSERT: $wpdb->insert() would first read the table's column list (SHOW FULL COLUMNS) on every request.
$wpdb->query( $wpdb->prepare(
	"INSERT INTO {$si_pageviews} (visitor_id,session_id,path,title,page_type,object_id,search,search_results,created_at) VALUES (%s,%s,%s,%s,%s,%d,%s,%d,%s)",
	$si_vid, $si_sid, $si_path, $si_title, $si_type, $si_oid, $si_q, $si_qn, $si_now
) );

// Time 1 of every 20 page views for Settings → Load on the server ("count,sum ms,max ms" in one row, no options API here).
if ( 0 === mt_rand( 0, 19 ) && isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ) {
	$si_ms = round( ( microtime( true ) - (float) $_SERVER['REQUEST_TIME_FLOAT'] ) * 1000, 1 );
	$wpdb->query( $wpdb->prepare(
		"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('si_perf_fast', %s, 'no')
		 ON DUPLICATE KEY UPDATE option_value = CONCAT(
		   SUBSTRING_INDEX(option_value, ',', 1) + 1, ',',
		   ROUND(SUBSTRING_INDEX(SUBSTRING_INDEX(option_value, ',', 2), ',', -1) + %f, 1), ',',
		   GREATEST(SUBSTRING_INDEX(option_value, ',', -1) + 0, %f))",
		'1,' . $si_ms . ',' . $si_ms, $si_ms, $si_ms
	) );
}

si_fast_done();
