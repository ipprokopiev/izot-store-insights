<?php
defined( 'ABSPATH' ) || exit;

/**
 * MCP server (Model Context Protocol, Streamable HTTP, JSON responses) for AI assistants:
 * Claude (claude.ai / Desktop → Connectors → Add custom connector) and ChatGPT (developer mode connectors).
 *
 * Address: https://shop/izot-mcp/<secret key>  – the key is shown once when created and stored only as a hash.
 * The AI reads SEO data and content, and PROPOSES changes; nothing is written to the shop until the owner
 * approves it in IZOT Insights → Keywords → Changes from AI (see SI_AI_Changes).
 */
class SI_MCP {

	const SLUG     = 'izot-mcp';
	const OPTION   = 'si_mcp_keys';
	const VERSIONS = array( '2025-06-18', '2025-03-26', '2024-11-05' );

	private static $key_id = '';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'route' ), 99 );
		add_action( 'si_ai_change_proposed', array( __CLASS__, 'count_proposal' ) );
		add_action( 'shutdown', array( __CLASS__, 'notify_owner' ) );
	}

	/* ---------- Keys ---------- */

	public static function keys() {
		$k = get_option( self::OPTION, array() );
		return is_array( $k ) ? $k : array();
	}

	public static function url( $secret ) {
		return home_url( '/' . self::SLUG . '/' . $secret );
	}

	/** Creates a key for the current user. Returns the full address (shown only once). */
	public static function create_key( $label ) {
		$secret = 'izk_' . strtolower( wp_generate_password( 40, false, false ) );
		$keys   = self::keys();
		$id     = substr( md5( $secret . microtime() ), 0, 10 );
		$keys[ $id ] = array(
			'hash'    => hash( 'sha256', $secret ),
			'label'   => mb_substr( sanitize_text_field( $label ), 0, 60 ),
			'user'    => get_current_user_id(),
			'created' => time(),
			'last'    => 0,
			'calls'   => 0,
		);
		update_option( self::OPTION, $keys, false );
		return self::url( $secret );
	}

	public static function revoke( $id ) {
		$keys = self::keys();
		unset( $keys[ $id ] );
		update_option( self::OPTION, $keys, false );
	}

	private static function find_key( $secret ) {
		if ( ! preg_match( '/^izk_[a-z0-9]{40}$/', $secret ) ) {
			return null;
		}
		$h = hash( 'sha256', $secret );
		foreach ( self::keys() as $id => $k ) {
			if ( hash_equals( $k['hash'], $h ) ) {
				return array( $id, $k );
			}
		}
		return null;
	}

	/* ---------- HTTP ---------- */

	public static function route() {
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) : ''; // phpcs:ignore
		$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		$base = $home . '/' . self::SLUG . '/';
		if ( 0 !== strpos( $path, $base ) ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex' );
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET'; // phpcs:ignore
		if ( 'OPTIONS' === $method ) {
			self::send( 204, null );
		}
		$found = self::find_key( trim( substr( $path, strlen( $base ) ), '/' ) );
		if ( ! $found ) {
			self::send( 404, array( 'error' => 'Unknown or revoked key.' ) );
		}
		list( $kid, $key ) = $found;
		$user = get_user_by( 'id', (int) $key['user'] );
		if ( ! $user || ! user_can( $user, 'manage_woocommerce' ) ) {
			self::send( 403, array( 'error' => 'The user of this key has no access to the shop anymore.' ) );
		}
		if ( 'POST' !== $method ) {
			// No server-to-client stream: the spec allows 405 for GET.
			header( 'Allow: POST' );
			self::send( 405, array( 'error' => 'Use POST with JSON-RPC.' ) );
		}
		// Simple limit: 300 calls per 10 minutes per key.
		$rk = 'si_mcp_rate_' . $kid;
		$n  = (int) get_transient( $rk );
		if ( $n > 300 ) {
			self::send( 429, array( 'error' => 'Too many requests, try again in a few minutes.' ) );
		}
		set_transient( $rk, $n + 1, 10 * MINUTE_IN_SECONDS );

		wp_set_current_user( $user->ID );
		self::$key_id = $kid;
		$keys = self::keys();
		if ( isset( $keys[ $kid ] ) ) {
			$keys[ $kid ]['last'] = time();
			$keys[ $kid ]['calls']++;
			update_option( self::OPTION, $keys, false );
		}

		$body = json_decode( (string) file_get_contents( 'php://input' ), true );
		if ( ! is_array( $body ) ) {
			self::send( 400, self::error( null, -32700, 'Parse error' ) );
		}
		if ( array_keys( $body ) === range( 0, count( $body ) - 1 ) ) { // a batch
			$out = array();
			foreach ( $body as $msg ) {
				$r = self::handle( $msg );
				if ( null !== $r ) {
					$out[] = $r;
				}
			}
			$out ? self::send( 200, $out ) : self::send( 202, null );
		}
		$r = self::handle( $body );
		null === $r ? self::send( 202, null ) : self::send( 200, $r );
	}

	private static function send( $status, $data ) {
		status_header( $status );
		if ( null !== $data ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			echo wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}
		exit;
	}

	private static function error( $id, $code, $msg ) {
		return array( 'jsonrpc' => '2.0', 'id' => $id, 'error' => array( 'code' => $code, 'message' => $msg ) );
	}

	private static function result( $id, $res ) {
		return array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => $res );
	}

	/** One JSON-RPC message. Returns the response, or null for notifications. */
	private static function handle( $m ) {
		if ( ! is_array( $m ) || ( $m['jsonrpc'] ?? '' ) !== '2.0' || empty( $m['method'] ) ) {
			return self::error( $m['id'] ?? null, -32600, 'Invalid Request' );
		}
		$id     = $m['id'] ?? null;
		$is_req = array_key_exists( 'id', $m );
		$p      = isset( $m['params'] ) && is_array( $m['params'] ) ? $m['params'] : array();
		switch ( $m['method'] ) {
			case 'initialize':
				$want = (string) ( $p['protocolVersion'] ?? '' );
				return self::result( $id, array(
					'protocolVersion' => in_array( $want, self::VERSIONS, true ) ? $want : self::VERSIONS[0],
					'capabilities'    => array( 'tools' => array( 'listChanged' => false ) ),
					'serverInfo'      => array( 'name' => 'izot-insights-seo', 'title' => 'IZOT Insights SEO – ' . get_bloginfo( 'name' ), 'version' => SI_VERSION ),
					'instructions'    => self::instructions(),
				) );
			case 'ping':
				return self::result( $id, new stdClass() );
			case 'tools/list':
				return self::result( $id, array( 'tools' => self::tools() ) );
			case 'tools/call':
				$name = (string) ( $p['name'] ?? '' );
				$args = isset( $p['arguments'] ) && is_array( $p['arguments'] ) ? $p['arguments'] : array();
				try {
					$out = self::call( $name, $args );
				} catch ( Throwable $e ) {
					$out = new WP_Error( 'failed', 'The tool failed: ' . $e->getMessage() );
				}
				if ( is_wp_error( $out ) ) {
					return self::result( $id, array( 'content' => array( array( 'type' => 'text', 'text' => $out->get_error_message() ) ), 'isError' => true ) );
				}
				return self::result( $id, array(
					'content'           => array( array( 'type' => 'text', 'text' => wp_json_encode( $out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) ) ),
					'structuredContent' => self::is_list( $out ) ? array( 'items' => $out ) : $out,
					'isError'           => false,
				) );
		}
		if ( ! $is_req || 0 === strpos( $m['method'], 'notifications/' ) ) {
			return null;
		}
		return self::error( $id, -32601, 'Method not found' );
	}

	private static function is_list( $a ) {
		return is_array( $a ) && ( ! $a || array_keys( $a ) === range( 0, count( $a ) - 1 ) );
	}

	private static function instructions() {
		$plugin = SI_SEO_Page::seo_plugin();
		return 'You are connected to the online shop "' . get_bloginfo( 'name' ) . '" (' . home_url( '/' ) . ') through IZOT Insights. '
			. 'Its content is in ' . ( get_locale() === 'bg_BG' ? 'Bulgarian – write all texts in Bulgarian' : get_locale() ) . '. '
			. 'Workflow: 1) list_opportunities shows pages close to the top of Google (positions 4–20) with the clicks they could win; 2) get_page gives the page content, its Google searches, an SEO check with concrete problems, images and internal-link ideas; '
			. '3) improve with the propose_* tools. IMPORTANT: every propose_* call only creates a PROPOSAL – nothing changes in the shop until the owner approves it in WordPress. Tell the user that the changes wait for approval in IZOT Insights → Keywords → Changes from AI. '
			. 'Rules: never invent technical values, prices, stock or delivery terms; keep facts that are already on the page; SEO title max ~60 characters with the main keyword near the start; meta description 120–155 characters; '
			. 'keep the existing HTML structure, links and images when rewriting a description; do not keyword-stuff. Always give a short "reason" for each proposal. '
			. 'SEO plugin on the site: ' . ( $plugin ? $plugin : 'none (IZOT Insights stores the title and description itself)' ) . '.';
	}

	/* ---------- Tools ---------- */

	private static function tools() {
		$obj  = array( 'type' => 'string', 'enum' => array( 'product', 'post', 'page', 'category' ), 'description' => 'What the id points to.' );
		$ro   = array( 'readOnlyHint' => true, 'openWorldHint' => false );
		$prop = array( 'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false );
		$why  = array( 'type' => 'string', 'description' => 'Short reason shown to the owner when approving (which searches it targets, what problem it fixes).' );
		return array(
			array(
				'name'        => 'seo_overview',
				'title'       => 'SEO overview',
				'description' => 'Summary of the shop: SEO plugin, Search Console connection, how many products/categories lack questions and answers or related products, how many proposals wait for approval, and the top 5 improvement opportunities.',
				'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ),
				'annotations' => $ro,
			),
			array(
				'name'        => 'list_opportunities',
				'title'       => 'Pages close to the top of Google',
				'description' => 'Pages shown in Google at positions 4–20 (last 28 days, Search Console), sorted by the clicks they would win at position 3. Each has its main keyword. Use get_page on them.',
				'inputSchema' => array( 'type' => 'object', 'properties' => array( 'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 15 ) ) ),
				'annotations' => $ro,
			),
			array(
				'name'        => 'search_content',
				'title'       => 'Find products, articles, pages or categories',
				'description' => 'Search by text, or list items of one type. “missing” filters items without meta description, without questions and answers, or without related products. Returns id, type, name and url.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'query'   => array( 'type' => 'string', 'description' => 'Words in the name (empty = all).' ),
						'type'    => array( 'type' => 'string', 'enum' => array( 'any', 'product', 'post', 'page', 'category' ), 'default' => 'any' ),
						'missing' => array( 'type' => 'string', 'enum' => array( '', 'meta_description', 'faq', 'related' ), 'default' => '' ),
						'limit'   => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20 ),
						'offset'  => array( 'type' => 'integer', 'minimum' => 0, 'default' => 0 ),
					),
				),
				'annotations' => $ro,
			),
			array(
				'name'        => 'get_page',
				'title'       => 'Read a page with its SEO data',
				'description' => 'Everything needed to improve one product, article, page or category: current SEO title and meta description, the description HTML, images with alt texts, questions and answers, related products, Google searches of the page (position, impressions, clicks), an SEO check for the keyword with problems to fix, and pages that mention the keyword without linking here. Give either url, or type + id.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'url'     => array( 'type' => 'string', 'description' => 'Address of the page (full or a path like /product/x/).' ),
						'type'    => $obj,
						'id'      => array( 'type' => 'integer' ),
						'keyword' => array( 'type' => 'string', 'description' => 'Keyword for the SEO check (default: the page’s most shown search).' ),
					),
				),
				'annotations' => $ro,
			),
			array(
				'name'        => 'list_proposals',
				'title'       => 'My proposals and their status',
				'description' => 'Proposals waiting for approval, or the latest decisions (applied, rejected, reverted). Use it to avoid proposing the same again.',
				'inputSchema' => array( 'type' => 'object', 'properties' => array( 'status' => array( 'type' => 'string', 'enum' => array( 'pending', 'history' ), 'default' => 'pending' ) ) ),
				'annotations' => $ro,
			),
			array(
				'name'        => 'propose_seo_meta',
				'title'       => 'Propose SEO title / meta description',
				'description' => 'Proposes a new SEO title and/or meta description (what Google shows). Waits for the owner’s approval.',
				'inputSchema' => array(
					'type'       => 'object',
					'required'   => array( 'type', 'id' ),
					'properties' => array(
						'type'        => $obj,
						'id'          => array( 'type' => 'integer' ),
						'title'       => array( 'type' => 'string', 'maxLength' => 90 ),
						'description' => array( 'type' => 'string', 'maxLength' => 200 ),
						'reason'      => $why,
					),
				),
				'annotations' => $prop,
			),
			array(
				'name'        => 'propose_content',
				'title'       => 'Propose a new description / article text',
				'description' => 'Proposes new HTML for a product description (field "description"), the short description of a product ("short_description"), an article/page text ("description"), or a category description. Send the COMPLETE new HTML, keeping existing images, links and facts. Pages built with WPBakery or Elementor are refused (the layout would break) – improve their SEO title, meta and FAQ instead. Waits for approval.',
				'inputSchema' => array(
					'type'       => 'object',
					'required'   => array( 'type', 'id', 'html' ),
					'properties' => array(
						'type'   => $obj,
						'id'     => array( 'type' => 'integer' ),
						'field'  => array( 'type' => 'string', 'enum' => array( 'description', 'short_description' ), 'default' => 'description' ),
						'html'   => array( 'type' => 'string', 'description' => 'Full new HTML (p, h2, h3, ul, li, strong, a, img, table are fine).' ),
						'reason' => $why,
					),
				),
				'annotations' => $prop,
			),
			array(
				'name'        => 'propose_faq',
				'title'       => 'Propose questions and answers',
				'description' => 'Questions and answers for a product or a category (shown on the page and as FAQ structured data for Google and AI answers). 4–6 real buyer questions, short accurate answers. mode "add" keeps the existing ones. Waits for approval.',
				'inputSchema' => array(
					'type'       => 'object',
					'required'   => array( 'type', 'id', 'faq' ),
					'properties' => array(
						'type'   => array( 'type' => 'string', 'enum' => array( 'product', 'category' ) ),
						'id'     => array( 'type' => 'integer' ),
						'faq'    => array( 'type' => 'array', 'items' => array( 'type' => 'object', 'required' => array( 'q', 'a' ), 'properties' => array( 'q' => array( 'type' => 'string' ), 'a' => array( 'type' => 'string' ) ) ) ),
						'mode'   => array( 'type' => 'string', 'enum' => array( 'add', 'replace' ), 'default' => 'add' ),
						'reason' => $why,
					),
				),
				'annotations' => $prop,
			),
			array(
				'name'        => 'propose_image_alt',
				'title'       => 'Propose alt texts of images',
				'description' => 'Alt texts for images (ids from get_page → images). Describe what is in the image; use the keyword naturally in the main image. Waits for approval.',
				'inputSchema' => array(
					'type'       => 'object',
					'required'   => array( 'items' ),
					'properties' => array(
						'items'  => array( 'type' => 'array', 'maxItems' => 30, 'items' => array( 'type' => 'object', 'required' => array( 'image_id', 'alt' ), 'properties' => array( 'image_id' => array( 'type' => 'integer' ), 'alt' => array( 'type' => 'string', 'maxLength' => 150 ) ) ) ),
						'reason' => $why,
					),
				),
				'annotations' => $prop,
			),
			array(
				'name'        => 'propose_related',
				'title'       => 'Propose up-sells and cross-sells',
				'description' => 'Related products of a product: up-sells (a better or more expensive alternative of the same kind) and cross-sells (complementary products bought in addition). get_page of a product shows what customers really buy together. Use only existing product ids (search_content). Waits for approval.',
				'inputSchema' => array(
					'type'       => 'object',
					'required'   => array( 'product_id' ),
					'properties' => array(
						'product_id'  => array( 'type' => 'integer' ),
						'upsells'     => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ), 'maxItems' => 6 ),
						'cross_sells' => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ), 'maxItems' => 6 ),
						'mode'        => array( 'type' => 'string', 'enum' => array( 'add', 'replace' ), 'default' => 'add' ),
						'reason'      => $why,
					),
				),
				'annotations' => $prop,
			),
		);
	}

	private static function call( $name, $a ) {
		switch ( $name ) {
			case 'seo_overview':
				return self::t_overview();
			case 'list_opportunities':
				return self::t_opportunities( (int) ( $a['limit'] ?? 15 ) );
			case 'search_content':
				return self::t_search( $a );
			case 'get_page':
				return self::t_get_page( $a );
			case 'list_proposals':
				return self::t_proposals( (string) ( $a['status'] ?? 'pending' ) );
			case 'propose_seo_meta':
				return self::t_meta( $a );
			case 'propose_content':
				return self::t_content( $a );
			case 'propose_faq':
				return self::t_faq( $a );
			case 'propose_image_alt':
				return self::t_alt( $a );
			case 'propose_related':
				return self::t_related( $a );
		}
		return new WP_Error( 'unknown', 'Unknown tool: ' . $name );
	}

	/* ---------- Helpers ---------- */

	private static function range28() {
		$to = gmdate( 'Y-m-d', time() + DAY_IN_SECONDS );
		return array( gmdate( 'Y-m-d', strtotime( $to . ' UTC' ) - 28 * DAY_IN_SECONDS ), $to );
	}

	/** Checks type + id; returns [object_type for storage (post|term), id] or WP_Error. */
	private static function target( $type, $id ) {
		$id = absint( $id );
		if ( 'category' === $type ) {
			$t = get_term( $id, 'product_cat' );
			return $t && ! is_wp_error( $t ) ? array( 'term', $id ) : new WP_Error( 'nf', 'Category #' . $id . ' not found.' );
		}
		$pt = get_post_type( $id );
		if ( ! $pt || $pt !== $type || 'publish' !== get_post_status( $id ) ) {
			return new WP_Error( 'nf', ucfirst( (string) $type ) . ' #' . $id . ' not found (or not published).' );
		}
		return array( 'post', $id );
	}

	private static function proposed( $cid, $what ) {
		if ( is_wp_error( $cid ) ) {
			return $cid;
		}
		return array( 'proposal_id' => $cid, 'status' => 'pending', 'message' => $what . ' – waiting for the owner’s approval in IZOT Insights → Keywords → Changes from AI.' );
	}

	private static function item( $type, $id ) {
		if ( 'category' === $type ) {
			$t    = get_term( $id, 'product_cat' );
			$link = $t && ! is_wp_error( $t ) ? get_term_link( $t ) : '';
			return array( 'type' => 'category', 'id' => (int) $id, 'name' => $t ? $t->name : '', 'url' => is_wp_error( $link ) ? '' : $link );
		}
		return array( 'type' => get_post_type( $id ), 'id' => (int) $id, 'name' => wp_strip_all_tags( get_the_title( $id ) ), 'url' => get_permalink( $id ) );
	}

	private static function builder( $id ) {
		$c = (string) get_post_field( 'post_content', $id );
		if ( false !== strpos( $c, '[vc_' ) ) {
			return 'WPBakery';
		}
		if ( get_post_meta( $id, '_elementor_edit_mode', true ) ) {
			return 'Elementor';
		}
		return '';
	}

	/* ---------- Read tools ---------- */

	private static function t_overview() {
		$c = SI_FAQ::counts();
		$l = SI_Linked::counts();
		list( $from, $to ) = self::range28();
		$opp = SI_GSC::is_connected() ? array_slice( self::t_opportunities( 5 ), 0, 5 ) : array();
		return array(
			'shop'                  => get_bloginfo( 'name' ),
			'url'                   => home_url( '/' ),
			'language'              => get_locale(),
			'seo_plugin'            => SI_SEO_Page::seo_plugin() ? SI_SEO_Page::seo_plugin() : 'none',
			'search_console'        => SI_GSC::is_connected(),
			'products'              => array( 'total' => $c['product'][1], 'with_faq' => $c['product'][0], 'with_upsells' => $l['up'], 'with_cross_sells' => $l['cross'] ),
			'categories'            => array( 'total' => $c['term'][1], 'with_faq' => $c['term'][0] ),
			'proposals_waiting'     => SI_AI_Changes::count_pending(),
			'top_opportunities'     => $opp,
			'note'                  => SI_GSC::is_connected() ? '' : 'Google Search Console is not connected – keyword data is not available; improve pages from their content.',
		);
	}

	private static function t_opportunities( $limit ) {
		if ( ! SI_GSC::is_connected() ) {
			return new WP_Error( 'gsc', 'Google Search Console is not connected in IZOT Insights, so there are no positions. Use search_content and get_page instead.' );
		}
		list( $from, $to ) = self::range28();
		$out = array();
		foreach ( SI_SEO_Page::opportunities( $from, $to, max( 1, min( 50, $limit ) ) ) as $r ) {
			list( $type, $id, , $name ) = SI_SEO_Page::resolve( $r['page'] );
			$out[] = array(
				'name'            => $name,
				'url'             => home_url( $r['page'] ),
				'type'            => 'term' === $type ? 'category' : $type,
				'id'              => (int) $id,
				'main_keyword'    => $r['main']['query'],
				'position'        => round( $r['main']['pos'], 1 ),
				'impressions_28d' => $r['impr'],
				'clicks_28d'      => $r['clicks'],
				'keywords'        => $r['queries'],
				'clicks_to_win'   => (int) round( $r['gain'] ),
			);
		}
		return $out;
	}

	private static function t_search( $a ) {
		global $wpdb;
		$q       = sanitize_text_field( (string) ( $a['query'] ?? '' ) );
		$type    = (string) ( $a['type'] ?? 'any' );
		$missing = (string) ( $a['missing'] ?? '' );
		$limit   = max( 1, min( 100, (int) ( $a['limit'] ?? 20 ) ) );
		$offset  = max( 0, (int) ( $a['offset'] ?? 0 ) );
		$out     = array();
		if ( in_array( $type, array( 'any', 'category' ), true ) && 'related' !== $missing ) {
			$args = array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'number' => $limit, 'offset' => $offset, 'search' => $q );
			if ( 'faq' === $missing ) {
				$args['meta_query'] = array( array( 'key' => SI_FAQ::META, 'compare' => 'NOT EXISTS' ) ); // phpcs:ignore
			}
			$terms = get_terms( $args );
			foreach ( is_wp_error( $terms ) ? array() : $terms as $t ) {
				if ( 'meta_description' === $missing && '' !== SI_AI_Changes::get_meta( 'term', $t->term_id, 'description' ) ) {
					continue;
				}
				$out[] = self::item( 'category', $t->term_id ) + array( 'products' => (int) $t->count );
			}
			if ( 'category' === $type ) {
				return $out;
			}
		}
		$types = 'any' === $type ? array( 'product', 'post', 'page' ) : array( $type );
		if ( 'faq' === $missing || 'related' === $missing ) {
			$types = array( 'product' );
		}
		$args = array( 'post_type' => $types, 'post_status' => 'publish', 'posts_per_page' => $limit, 'offset' => $offset, 's' => $q, 'fields' => 'ids', 'orderby' => $q ? 'relevance' : 'date' );
		if ( 'faq' === $missing ) {
			$args['meta_query'] = array( array( 'key' => SI_FAQ::META, 'compare' => 'NOT EXISTS' ) ); // phpcs:ignore
		} elseif ( 'related' === $missing ) {
			$args['meta_query'] = array( 'relation' => 'OR', array( 'key' => '_crosssell_ids', 'compare' => 'NOT EXISTS' ), array( 'key' => '_crosssell_ids', 'value' => 'a:0:{}' ) ); // phpcs:ignore
		}
		foreach ( get_posts( $args ) as $pid ) {
			if ( 'meta_description' === $missing && '' !== SI_AI_Changes::get_meta( 'post', $pid, 'description' ) ) {
				continue;
			}
			$row = self::item( get_post_type( $pid ), $pid );
			if ( 'product' === get_post_type( $pid ) && ( $p = wc_get_product( $pid ) ) ) {
				$row['price']    = (float) wc_get_price_to_display( $p );
				$row['in_stock'] = $p->is_in_stock();
			}
			$out[] = $row;
		}
		return array_slice( $out, 0, $limit );
	}

	private static function t_get_page( $a ) {
		if ( ! empty( $a['url'] ) ) {
			$path = (string) wp_parse_url( (string) $a['url'], PHP_URL_PATH );
			$path = '/' . ltrim( $path ? $path : '/', '/' );
			list( $rt, $id ) = SI_SEO_Page::resolve( $path );
			$type = 'term' === $rt ? 'category' : $rt;
			if ( ! $id || ! in_array( $type, array( 'product', 'post', 'page', 'category', 'front' ), true ) ) {
				return new WP_Error( 'nf', 'No product, article, page or category found at ' . $path . '.' );
			}
			if ( 'front' === $type ) {
				$type = 'page';
			}
		} else {
			$type = (string) ( $a['type'] ?? '' );
			$id   = absint( $a['id'] ?? 0 );
			$chk  = self::target( $type, $id );
			if ( is_wp_error( $chk ) ) {
				return $chk;
			}
		}
		$st   = 'category' === $type ? 'term' : 'post';
		$item = self::item( $type, $id );
		$path = (string) wp_parse_url( $item['url'], PHP_URL_PATH );
		list( $from, $to ) = self::range28();
		$queries = SI_GSC::is_connected() ? SI_SEO_Page::page_queries( $path, $from, $to ) : array();
		$kw      = sanitize_text_field( (string) ( $a['keyword'] ?? '' ) );
		if ( '' === $kw && $queries ) {
			$kw = $queries[0]->query;
		}
		$out = $item + array(
			'seo' => array(
				'plugin'      => SI_SEO_Page::seo_plugin() ? SI_SEO_Page::seo_plugin() : 'none',
				'title'       => SI_AI_Changes::get_meta( $st, $id, 'title' ),
				'description' => SI_AI_Changes::get_meta( $st, $id, 'description' ),
				'note'        => 'An empty value means the SEO plugin builds it automatically (usually from the name).',
			),
		);
		if ( 'term' === $st ) {
			$t                  = get_term( $id, 'product_cat' );
			$out['description'] = (string) $t->description;
			$out['products']    = (int) $t->count;
		} else {
			$content            = (string) get_post_field( 'post_content', $id );
			$out['builder']     = self::builder( $id ) ? self::builder( $id ) . ' – the text cannot be rewritten through propose_content' : '';
			$out['description'] = mb_substr( $content, 0, 30000 );
			$out['words']       = str_word_count( wp_strip_all_tags( $content ), 0, 'АБВГДЕЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЬЮЯабвгдежзийклмнопрстуфхцчшщъьюя' );
			if ( 'product' === $type && ( $p = wc_get_product( $id ) ) ) {
				$out['short_description'] = $p->get_short_description();
				$out['product']           = array(
					'price'      => (float) wc_get_price_to_display( $p ),
					'currency'   => get_woocommerce_currency(),
					'sku'        => $p->get_sku(),
					'in_stock'   => $p->is_in_stock(),
					'categories' => wc_get_product_terms( $id, 'product_cat', array( 'fields' => 'names' ) ),
					'attributes' => array_values( array_map( function ( $at ) use ( $id ) {
						return wc_attribute_label( $at->get_name() ) . ': ' . ( $at->is_taxonomy() ? implode( ', ', wc_get_product_terms( $id, $at->get_name(), array( 'fields' => 'names' ) ) ) : implode( ', ', $at->get_options() ) );
					}, $p->get_attributes() ) ),
				);
				$names = function ( $ids ) {
					return array_values( array_map( function ( $x ) {
						return array( 'id' => (int) $x, 'name' => wp_strip_all_tags( get_the_title( $x ) ) );
					}, $ids ) );
				};
				$bt               = SI_Linked::bought_together( array( $id ) );
				$out['related']   = array(
					'upsells'         => $names( $p->get_upsell_ids() ),
					'cross_sells'     => $names( $p->get_cross_sell_ids() ),
					'bought_together' => array_map( function ( $r ) {
						return array( 'id' => $r['id'], 'name' => wp_strip_all_tags( get_the_title( $r['id'] ) ), 'orders' => $r['orders'] );
					}, $bt[ $id ] ?? array() ),
				);
				// Images: main + gallery.
				$imgs = array_filter( array_merge( array( $p->get_image_id() ), $p->get_gallery_image_ids() ) );
			}
		}
		// Images inside the text (wp-image-ID) and the featured image.
		$imgs = isset( $imgs ) ? $imgs : array();
		if ( 'post' === $st ) {
			$imgs[] = get_post_thumbnail_id( $id );
			preg_match_all( '/wp-image-(\d+)/', (string) get_post_field( 'post_content', $id ), $mm );
			$imgs = array_merge( $imgs, array_map( 'intval', $mm[1] ) );
		} elseif ( $thumb = (int) get_term_meta( $id, 'thumbnail_id', true ) ) {
			$imgs[] = $thumb;
		}
		$out['images'] = array();
		foreach ( array_slice( array_unique( array_filter( array_map( 'intval', $imgs ) ) ), 0, 30 ) as $iid ) {
			if ( wp_attachment_is_image( $iid ) ) {
				$out['images'][] = array( 'image_id' => $iid, 'alt' => (string) get_post_meta( $iid, '_wp_attachment_image_alt', true ), 'file' => wp_basename( (string) wp_get_attachment_url( $iid ) ), 'url' => wp_get_attachment_image_url( $iid, 'medium' ) );
			}
		}
		if ( in_array( $type, array( 'product', 'category' ), true ) ) {
			$out['faq'] = SI_FAQ::get( 'category' === $type ? 'term' : 'product', $id );
		}
		$out['google_searches_28d'] = array_map( function ( $q ) {
			return array( 'query' => $q->query, 'position' => round( (float) $q->pos, 1 ), 'impressions' => (int) $q->i, 'clicks' => (int) $q->c );
		}, array_slice( $queries, 0, 30 ) );
		if ( '' !== $kw ) {
			$audit = SI_SEO_Page::audit( $path, $kw );
			$out['seo_check'] = array(
				'keyword' => $kw,
				'score'   => $audit['score'],
				'checked' => 'live' === $audit['source'] ? 'the live page' : 'the database (the page could not be fetched)',
				'issues'  => array_values( array_map( function ( $c ) {
					return array( 'status' => $c['st'], 'issue' => $c['msg'], 'how_to_fix' => $c['fix'] );
				}, array_filter( $audit['checks'], function ( $c ) {
					return 'ok' !== $c['st'];
				} ) ) ),
				'ok'      => array_values( array_map( function ( $c ) {
					return $c['msg'];
				}, array_filter( $audit['checks'], function ( $c ) {
					return 'ok' === $c['st'];
				} ) ) ),
			);
			$out['internal_link_ideas'] = array_map( function ( $i ) {
				return array( 'id' => $i['id'], 'type' => $i['type'], 'title' => $i['title'], 'text_around' => $i['snippet'] );
			}, SI_SEO_Page::link_ideas( $path, $kw, $id, 8 ) );
		}
		$pending = array();
		foreach ( SI_AI_Changes::rows( 'pending' ) as $r ) {
			if ( (int) $r->object_id === (int) $id && $r->object_type === $st ) {
				$pending[] = $r->kind . '/' . $r->field;
			}
		}
		$out['proposals_waiting_for_this_page'] = $pending;
		return $out;
	}

	private static function t_proposals( $status ) {
		$labels = array( 'meta' => 'SEO meta', 'content' => 'text', 'faq' => 'questions and answers', 'alt' => 'image alt', 'linked' => 'related products' );
		$out    = array();
		foreach ( SI_AI_Changes::rows( 'history' === $status ? 'history' : 'pending', 100 ) as $r ) {
			$it    = SI_AI_Changes::label( $r->object_type, (int) $r->object_id );
			$out[] = array( 'proposal_id' => (int) $r->id, 'status' => $r->status, 'what' => ( $labels[ $r->kind ] ?? $r->kind ) . ' / ' . $r->field, 'object' => $it[0], 'object_id' => (int) $r->object_id, 'proposed_at' => $r->created_at . ' UTC', 'decided_at' => $r->decided_at ? $r->decided_at . ' UTC' : null );
		}
		return $out;
	}

	/* ---------- Proposal tools ---------- */

	private static function t_meta( $a ) {
		$tg = self::target( (string) ( $a['type'] ?? '' ), $a['id'] ?? 0 );
		if ( is_wp_error( $tg ) ) {
			return $tg;
		}
		list( $st, $id ) = $tg;
		$done = array();
		foreach ( array( 'title' => 90, 'description' => 200 ) as $f => $max ) {
			$v = trim( sanitize_text_field( (string) ( $a[ $f ] ?? '' ) ) );
			if ( '' === $v ) {
				continue;
			}
			$r = SI_AI_Changes::propose( 'meta', $st, $id, $f, mb_substr( $v, 0, $max ), $a['reason'] ?? '', self::$key_id );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			$done[] = $r;
		}
		if ( ! $done ) {
			return new WP_Error( 'empty', 'Give a title and/or a description.' );
		}
		return array( 'proposal_ids' => $done, 'status' => 'pending', 'message' => 'SEO meta proposed – waiting for the owner’s approval in IZOT Insights → Keywords → Changes from AI.' );
	}

	private static function t_content( $a ) {
		$type = (string) ( $a['type'] ?? '' );
		$tg   = self::target( $type, $a['id'] ?? 0 );
		if ( is_wp_error( $tg ) ) {
			return $tg;
		}
		list( $st, $id ) = $tg;
		$field = 'short_description' === ( $a['field'] ?? '' ) ? 'short_description' : 'content';
		if ( 'short_description' === $field && 'product' !== $type ) {
			return new WP_Error( 'bad', 'Only products have a short description.' );
		}
		if ( 'post' === $st && 'content' === $field && self::builder( $id ) ) {
			return new WP_Error( 'builder', 'This page is built with ' . self::builder( $id ) . ' – rewriting its text would break the layout. Improve the SEO title and meta description, questions and answers or image alt texts instead.' );
		}
		$html = wp_kses_post( (string) ( $a['html'] ?? '' ) );
		if ( mb_strlen( wp_strip_all_tags( $html ) ) < 20 || mb_strlen( $html ) > 60000 ) {
			return new WP_Error( 'bad', 'The HTML is empty or too long (max 60 000 characters).' );
		}
		return self::proposed( SI_AI_Changes::propose( 'content', $st, $id, $field, $html, $a['reason'] ?? '', self::$key_id ), 'Text proposed' );
	}

	private static function t_faq( $a ) {
		$type = (string) ( $a['type'] ?? '' );
		$tg   = self::target( $type, $a['id'] ?? 0 );
		if ( is_wp_error( $tg ) ) {
			return $tg;
		}
		if ( ! in_array( $type, array( 'product', 'category' ), true ) ) {
			return new WP_Error( 'bad', 'Questions and answers are for products and categories.' );
		}
		list( $st, $id ) = $tg;
		$rows = array();
		foreach ( (array) ( $a['faq'] ?? array() ) as $f ) {
			$q = sanitize_text_field( (string) ( $f['q'] ?? ( $f['question'] ?? '' ) ) );
			$x = wp_kses_post( (string) ( $f['a'] ?? ( $f['answer'] ?? '' ) ) );
			if ( '' !== $q && '' !== trim( wp_strip_all_tags( $x ) ) ) {
				$rows[] = array( 'q' => mb_substr( $q, 0, 200 ), 'a' => mb_substr( $x, 0, 2000 ) );
			}
		}
		if ( ! $rows ) {
			return new WP_Error( 'empty', 'No question with an answer.' );
		}
		$new = 'replace' === ( $a['mode'] ?? 'add' ) ? $rows : array_merge( SI_FAQ::get( 'term' === $st ? 'term' : 'product', $id ), $rows );
		return self::proposed( SI_AI_Changes::propose( 'faq', $st, $id, 'faq', array_slice( $new, 0, 30 ), $a['reason'] ?? '', self::$key_id ), count( $rows ) . ' questions proposed' );
	}

	private static function t_alt( $a ) {
		$ids = array();
		foreach ( array_slice( (array) ( $a['items'] ?? array() ), 0, 30 ) as $it ) {
			$iid = absint( $it['image_id'] ?? 0 );
			$alt = mb_substr( sanitize_text_field( (string) ( $it['alt'] ?? '' ) ), 0, 150 );
			if ( ! $iid || ! wp_attachment_is_image( $iid ) || '' === $alt ) {
				continue;
			}
			$r = SI_AI_Changes::propose( 'alt', 'attachment', $iid, 'alt', $alt, $a['reason'] ?? '', self::$key_id );
			if ( ! is_wp_error( $r ) ) {
				$ids[] = $r;
			}
		}
		return $ids ? array( 'proposal_ids' => $ids, 'status' => 'pending', 'message' => count( $ids ) . ' alt texts proposed – waiting for approval.' ) : new WP_Error( 'empty', 'No valid image (or the alt texts are already the same).' );
	}

	private static function t_related( $a ) {
		$id = absint( $a['product_id'] ?? 0 );
		$p  = $id ? wc_get_product( $id ) : null;
		if ( ! $p || 'product' !== get_post_type( $id ) ) {
			return new WP_Error( 'nf', 'Product #' . $id . ' not found.' );
		}
		$done = array();
		$bad  = array();
		foreach ( array( 'upsells', 'cross_sells' ) as $f ) {
			if ( empty( $a[ $f ] ) ) {
				continue;
			}
			$ok = array();
			foreach ( (array) $a[ $f ] as $x ) {
				$x  = absint( $x );
				$pp = $x ? wc_get_product( $x ) : null;
				if ( ! $pp || $x === $id ) {
					$bad[] = $x;
					continue;
				}
				$ok[] = $pp->get_parent_id() ? $pp->get_parent_id() : $x;
			}
			if ( ! $ok ) {
				continue;
			}
			$old = array_map( 'intval', 'upsells' === $f ? $p->get_upsell_ids() : $p->get_cross_sell_ids() );
			$new = array_values( array_unique( 'replace' === ( $a['mode'] ?? 'add' ) ? $ok : array_merge( $old, $ok ) ) );
			$r   = SI_AI_Changes::propose( 'linked', 'post', $id, $f, array_slice( $new, 0, 12 ), $a['reason'] ?? '', self::$key_id );
			if ( ! is_wp_error( $r ) ) {
				$done[] = $r;
			}
		}
		if ( ! $done ) {
			return new WP_Error( 'empty', 'Nothing new to propose' . ( $bad ? ' (not existing: #' . implode( ', #', $bad ) . ')' : '' ) . '.' );
		}
		return array( 'proposal_ids' => $done, 'status' => 'pending', 'left_out' => $bad, 'message' => 'Related products proposed – waiting for approval.' );
	}

	/* ---------- Telling the owner ---------- */

	private static $new = 0;

	public static function count_proposal() {
		self::$new++;
	}

	/** One phone notification per request (not per proposal). */
	public static function notify_owner() {
		if ( ! self::$new || ! class_exists( 'SI_Push' ) ) {
			return;
		}
		$n = SI_AI_Changes::count_pending();
		/* translators: %d: number of proposals */
		SI_Push::notify( 'ai', __( '🤖 Changes from AI', 'store-insights' ), sprintf( _n( '%d change waits for your approval.', '%d changes wait for your approval.', $n, 'store-insights' ), $n ), admin_url( 'admin.php?page=store-insights&tab=seo#si-ai-review' ), 'ai-changes' );
		SI_Push::flush();
	}
}
