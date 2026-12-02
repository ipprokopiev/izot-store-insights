<?php
/**
 * Обновявания за приложенията на IZOT от собствен сървър (без WordPress.org).
 *
 * Плъгинът чете малък JSON файл (manifest) с последната версия и адреса на ZIP файла:
 * {
 *   "version": "2.6.0",
 *   "download_url": "https://webgdesign.net/updates/store-insights-2.6.0.zip",
 *   "sha256": "…контролна сума на ZIP файла…",
 *   "requires": "6.0", "tested": "6.8", "requires_php": "7.4",
 *   "released": "2026-11-12",
 *   "changelog": "<h4>2.6.0</h4><ul><li>…</li></ul>"
 * }
 * WordPress показва „Обнови“ както за всеки плъгин и позволява автоматични обновявания.
 * Преди инсталиране изтегленият файл се сверява с sha256 – подменен файл не се инсталира.
 *
 * GitHub: вместо адрес на JSON може да се даде адрес на хранилище – https://github.com/собственик/име.
 * Тогава версията, ZIP файлът (първият .zip в последния release), промените и sha256 (полето digest на файла)
 * се взимат от GitHub Releases. За частно хранилище се подава токен (fine-grained, само „Contents: Read“).
 *
 * Употреба (в главния файл на плъгина):
 *   require_once __DIR__ . '/includes/izot-updater.php';
 *   new IZOT_Plugin_Updater_V2( __FILE__, '1.2.3', 'https://webgdesign.net/updates/izot-sklad.json', 'IZOT Склад' );
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'IZOT_Plugin_Updater_V2' ) ) {

	class IZOT_Plugin_Updater_V2 {

		private $file;
		private $basename;
		private $slug;
		private $version;
		private $url;
		private $name;
		private $cache_key;
		private $token;

		public function __construct( $file, $version, $manifest_url, $name, $token = '' ) {
			$this->file      = $file;
			$this->basename  = plugin_basename( $file );
			$this->slug      = dirname( $this->basename );
			$this->version   = (string) $version;
			$this->url       = (string) $manifest_url;
			$this->name      = (string) $name;
			$this->token     = trim( (string) $token );
			$this->cache_key = 'izot_upd_' . md5( $this->basename . '|' . $this->url );

			if ( '' === $this->url ) {
				return;
			}
			add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'inject' ) );
			add_filter( 'plugins_api', array( $this, 'info' ), 20, 3 );
			add_filter( 'upgrader_pre_download', array( $this, 'verify_download' ), 10, 4 );
			add_action( 'upgrader_process_complete', array( $this, 'purge' ), 10, 2 );
		}

		/** Информацията от сървъра (кешира се за 6 часа). Връща масив или WP_Error. */
		public function manifest( $force = false ) {
			if ( ! $force ) {
				$cached = get_transient( $this->cache_key );
				if ( is_array( $cached ) ) {
					return $cached;
				}
			}
			if ( $this->github() ) {
				return $this->github_manifest();
			}
			$res = wp_remote_get( add_query_arg( 'v', rawurlencode( $this->version ), $this->url ), array( 'timeout' => 10 ) );
			if ( is_wp_error( $res ) ) {
				return $this->remember_error( $res->get_error_message() );
			}
			if ( 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
				return $this->remember_error( 'Сървърът върна код ' . (int) wp_remote_retrieve_response_code( $res ) . '.' );
			}
			$m = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( ! is_array( $m ) || empty( $m['version'] ) || empty( $m['download_url'] ) ) {
				return $this->remember_error( 'Файлът с информация не е във вярния формат (липсва version или download_url).' );
			}
			if ( 0 !== strpos( $m['download_url'], 'https://' ) ) {
				return $this->remember_error( 'Адресът за изтегляне трябва да е https://.' );
			}
			$m['checked'] = time();
			set_transient( $this->cache_key, $m, 6 * HOUR_IN_SECONDS );
			delete_option( $this->cache_key . '_err' );
			return $m;
		}

		/** array( собственик, хранилище ), ако адресът е на GitHub хранилище, иначе null. */
		public function github() {
			if ( preg_match( '#^https://github.com/([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+?)(?:.git)?/?$#', $this->url, $m ) ) {
				return array( $m[1], $m[2] );
			}
			return null;
		}

		private function gh_headers( $accept = 'application/vnd.github+json' ) {
			$h = array( 'Accept' => $accept, 'User-Agent' => 'IZOT-Updater', 'X-GitHub-Api-Version' => '2022-11-28' );
			if ( '' !== $this->token ) {
				$h['Authorization'] = 'Bearer ' . $this->token;
			}
			return $h;
		}

		/** Последният release от GitHub, превърнат в същия формат като JSON файла. */
		private function github_manifest() {
			list( $owner, $repo ) = $this->github();
			$res  = wp_remote_get( "https://api.github.com/repos/{$owner}/{$repo}/releases/latest", array( 'timeout' => 10, 'headers' => $this->gh_headers() ) );
			if ( is_wp_error( $res ) ) {
				return $this->remember_error( $res->get_error_message() );
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			if ( 404 === $code ) {
				return $this->remember_error( '' === $this->token ? 'GitHub: няма публикуван release или хранилището е частно (нужен е токен).' : 'GitHub: няма публикуван release или токенът няма достъп до хранилището.' );
			}
			if ( 200 !== $code ) {
				return $this->remember_error( 'GitHub върна код ' . $code . ( 401 === $code ? ' (невалиден токен)' : ( 403 === $code ? ' (лимит на заявките или няма права)' : '' ) ) . '.' );
			}
			$rel   = json_decode( wp_remote_retrieve_body( $res ), true );
			$asset = null;
			foreach ( (array) ( $rel['assets'] ?? array() ) as $a ) {
				if ( isset( $a['name'] ) && '.zip' === strtolower( substr( $a['name'], -4 ) ) && ( ! $asset || 0 === strpos( $a['name'], $this->slug ) ) ) {
					$asset = $a;
				}
			}
			if ( empty( $rel['tag_name'] ) || ! $asset ) {
				return $this->remember_error( 'GitHub: в последния release няма прикачен .zip файл.' );
			}
			$sha = isset( $asset['digest'] ) && 0 === strpos( (string) $asset['digest'], 'sha256:' ) ? substr( $asset['digest'], 7 ) : '';
			$m   = array(
				'version'      => ltrim( (string) $rel['tag_name'], 'vV' ),
				// Частно хранилище: файлът се тегли през API-то с токена (виж verify_download).
				'download_url' => '' !== $this->token ? (string) $asset['url'] : (string) $asset['browser_download_url'],
				'sha256'       => $sha,
				'homepage'     => "https://github.com/{$owner}/{$repo}",
				'released'     => isset( $rel['published_at'] ) ? substr( (string) $rel['published_at'], 0, 10 ) : '',
				'changelog'    => '<h4>' . esc_html( (string) $rel['tag_name'] ) . '</h4>' . wpautop( esc_html( (string) ( $rel['body'] ?? '' ) ) ),
				'checked'      => time(),
				'source'       => 'github',
			);
			if ( 0 !== strpos( $m['download_url'], 'https://' ) ) {
				return $this->remember_error( 'GitHub: адресът на файла не е https://.' );
			}
			set_transient( $this->cache_key, $m, 6 * HOUR_IN_SECONDS );
			delete_option( $this->cache_key . '_err' );
			return $m;
		}

		/** Изтегля файл от GitHub API с токена: първо взима временния адрес (без токен), после файла. */
		private function github_download( $api_url ) {
			$res = wp_remote_get( $api_url, array( 'timeout' => 30, 'redirection' => 0, 'headers' => $this->gh_headers( 'application/octet-stream' ) ) );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$loc = wp_remote_retrieve_header( $res, 'location' );
			if ( ! $loc || 0 !== strpos( $loc, 'https://' ) ) {
				return new WP_Error( 'izot_download', $this->name . ': GitHub не даде адрес за изтегляне (код ' . (int) wp_remote_retrieve_response_code( $res ) . ').' );
			}
			return download_url( $loc, 300 );
		}

		private function remember_error( $msg ) {
			update_option( $this->cache_key . '_err', array( 'msg' => $msg, 'time' => time() ), false );
			set_transient( $this->cache_key, array(), HOUR_IN_SECONDS ); // не питаме сървъра при всяко зареждане
			return new WP_Error( 'izot_update', $msg );
		}

		public function last_error() {
			$e = get_option( $this->cache_key . '_err' );
			return is_array( $e ) ? $e : null;
		}

		public function check_now() {
			delete_transient( $this->cache_key );
			$m = $this->manifest( true );
			delete_site_transient( 'update_plugins' );
			if ( function_exists( 'wp_update_plugins' ) ) {
				wp_update_plugins();
			}
			return $m;
		}

		private function item( $m ) {
			return (object) array(
				'id'           => $this->basename,
				'slug'         => $this->slug,
				'plugin'       => $this->basename,
				'new_version'  => $m['version'],
				'url'          => $m['homepage'] ?? '',
				'package'      => $m['download_url'],
				'tested'       => $m['tested'] ?? '',
				'requires'     => $m['requires'] ?? '',
				'requires_php' => $m['requires_php'] ?? '',
				'icons'        => isset( $m['icons'] ) && is_array( $m['icons'] ) ? $m['icons'] : array(),
			);
		}

		/** Добавя версията в списъка с обновявания на WordPress. */
		public function inject( $transient ) {
			if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
				return $transient;
			}
			$m = $this->manifest();
			if ( is_wp_error( $m ) || empty( $m['version'] ) ) {
				return $transient;
			}
			if ( version_compare( $m['version'], $this->version, '>' ) ) {
				$transient->response[ $this->basename ] = $this->item( $m );
			} else {
				$transient->no_update[ $this->basename ] = $this->item( $m ); // нужно, за да работи бутонът за автоматични обновявания
			}
			return $transient;
		}

		/** Прозорецът „Вижте подробности“ в списъка с плъгини. */
		public function info( $res, $action, $args ) {
			if ( 'plugin_information' !== $action || empty( $args->slug ) || $args->slug !== $this->slug ) {
				return $res;
			}
			$m = $this->manifest();
			if ( is_wp_error( $m ) || empty( $m['version'] ) ) {
				return $res;
			}
			return (object) array(
				'name'          => $this->name,
				'slug'          => $this->slug,
				'version'       => $m['version'],
				'requires'      => $m['requires'] ?? '',
				'tested'        => $m['tested'] ?? '',
				'requires_php'  => $m['requires_php'] ?? '',
				'last_updated'  => $m['released'] ?? '',
				'download_link' => $m['download_url'],
				'sections'      => array(
					'changelog'   => wp_kses_post( $m['changelog'] ?? '' ),
					'description' => wp_kses_post( $m['description'] ?? '' ),
				),
			);
		}

		/** Изтегля ZIP файла сам и го сверява с sha256 от manifest-а. */
		public function verify_download( $reply, $package, $upgrader, $hook_extra = array() ) {
			if ( false !== $reply ) {
				return $reply;
			}
			$m = get_transient( $this->cache_key );
			$private = is_array( $m ) && ! empty( $m['source'] ) && 'github' === $m['source'] && '' !== $this->token;
			if ( ! is_array( $m ) || empty( $m['download_url'] ) || $package !== $m['download_url'] || ( empty( $m['sha256'] ) && ! $private ) ) {
				return $reply;
			}
			if ( ! function_exists( 'download_url' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			$tmp = $private ? $this->github_download( $package ) : download_url( $package, 300 );
			if ( ! is_wp_error( $tmp ) && empty( $m['sha256'] ) ) {
				return $tmp; // GitHub без контролна сума: файлът идва директно от хранилището през https
			}
			if ( is_wp_error( $tmp ) ) {
				return $tmp;
			}
			if ( ! hash_equals( strtolower( trim( $m['sha256'] ) ), hash_file( 'sha256', $tmp ) ) ) {
				wp_delete_file( $tmp );
				return new WP_Error( 'izot_checksum', $this->name . ': изтегленият файл не съвпада с контролната сума – обновяването е спряно.' );
			}
			return $tmp;
		}

		public function purge( $upgrader, $options ) {
			if ( isset( $options['type'] ) && 'plugin' === $options['type'] ) {
				delete_transient( $this->cache_key );
			}
		}
	}
}
