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
			. 'Sales questions: carts_report (why orders are lost), product_funnel, traffic_report, profit_report and ai_visibility are read only and contain no personal data of customers – use them to find the pages worth improving first and explain the numbers simply. '
			. 'Bulk SEO: list_category_items, then propose_seo_bulk for the whole category (the owner approves all at once). Blog: propose_article – after approval it becomes a draft the owner publishes. '
			. 'SEO plugin on the site: ' . ( $plugin ? $plugin : 'none (IZOT Insights stores the title and description itself)' ) . '.';
	}

	/* ---------- Tools ---------- */

	private static function tools() {
		$obj  = array( 'type' => 'string', 'enum' => array( 'product', 'post', 'page', 'category' ), 'description' => 'What the id points to.' );
		$ro   = array( 'readOnlyHint' => true, 'openWorldHint' => false );
		$prop = array( 'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false );
		$why  = array( 'type' => 'string', 'description' => 'Short reason shown to the owner when approving (which searches it targets, what problem it fixes).' );
		$days = array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 365, 'default' => 30, 'description' => 'Period: the last N days.' );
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
			array(
				'name'        => 'carts_report',
				'title'       => 'Abandoned carts and checkout errors',
				'description' => 'Why orders are lost, for the last N days (totals and products only – no customer names, emails or phones): carts by status with their value, the products left in carts most often, the page where customers with an abandoned cart left (checkout, cart, product, browsing) and the error messages customers saw in the cart and at the checkout with how many of them did not order. Use it to explain the losses to the owner and suggest concrete fixes; improve the product pages of the most abandoned products with the propose_* tools.',
				'inputSchema' => array( 'type' => 'object', 'properties' => array( 'days' => $days ) ),
				'annotations' => $ro,
			),
			array(
				'name'        => 'product_funnel',
				'title'       => 'Product funnel',
				'description' => 'For each product: people who viewed it, added it to the cart and ordered it, with a flag: "many views, few adds" (the product page does not convince – improve the text, photos, questions and answers), "added, but not bought" (a problem with price, delivery or the checkout) or "liked – show it more". The best candidates for propose_content and propose_faq.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'days'  => $days,
						'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 40 ),
					),
				),
				'annotations' => $ro,
			),
			array(
				'name'        => 'traffic_report',
				'title'       => 'Traffic sources',
				'description' => 'Where visitors come from for the last N days: visits and visitors, channels (search, ads, social, AI, direct…), sources with their orders and revenue, the landing pages that lead to orders, UTM campaigns, referring sites and the keywords from ads.',
				'inputSchema' => array( 'type' => 'object', 'properties' => array( 'days' => $days ) ),
				'annotations' => $ro,
			),
			array(
				'name'        => 'profit_report',
				'title'       => 'Profit',
				'description' => 'Gross profit for the last N days: net revenue (without VAT and shipping) minus the cost price of the products, the margin, how much of the revenue has a known cost price, the most and least profitable products (including those sold at a loss), best sellers without a cost price, and the profit per traffic source. Read only. Use it to say which products and channels are worth promoting.',
				'inputSchema' => array( 'type' => 'object', 'properties' => array( 'days' => $days ) ),
				'annotations' => $ro,
			),
			array(
				'name'        => 'ai_visibility',
				'title'       => 'AI visibility',
				'description' => 'How AI assistants see the shop: visits, orders and revenue from ChatGPT, Perplexity, Gemini, Copilot, Claude and others, the pages AI sends people to, which AI and search bots read the shop (pages read) and whether robots.txt blocks them. Use it to advise what to improve so AI recommends the shop more.',
				'inputSchema' => array( 'type' => 'object', 'properties' => array( 'days' => $days ) ),
				'annotations' => $ro,
			),
			array(
				'name'        => 'list_category_items',
				'title'       => 'Pages of a category',
				'description' => 'All products of a product category (or the articles of a blog category with type "post"), each with its current SEO title, meta description, short text and the images without alt text – the input for propose_seo_bulk. Returns 50 per call; use offset for more.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'category_id' => array( 'type' => 'integer', 'description' => 'Product category id (from search_content type "category"), or a blog category id with type "post".' ),
						'type'        => array( 'type' => 'string', 'enum' => array( 'product', 'post' ), 'default' => 'product' ),
						'offset'      => array( 'type' => 'integer', 'minimum' => 0, 'default' => 0 ),
					),
					'required'   => array( 'category_id' ),
				),
				'annotations' => $ro,
			),
			array(
				'name'        => 'propose_seo_bulk',
				'title'       => 'Propose SEO for many pages',
				'description' => 'Propose SEO titles, meta descriptions and image alt texts for many pages at once (for example a whole category from list_category_items): up to 60 pages and 100 images per call. Every item becomes a PROPOSAL; the owner approves them all with one click. Write each one for its own page – no copy-paste texts.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'items'  => array(
							'type'     => 'array',
							'maxItems' => 60,
							'items'    => array(
								'type'       => 'object',
								'properties' => array(
									'type'        => $obj,
									'id'          => array( 'type' => 'integer' ),
									'title'       => array( 'type' => 'string', 'description' => 'SEO title, max ~60 characters.' ),
									'description' => array( 'type' => 'string', 'description' => 'Meta description, 120–155 characters.' ),
								),
								'required'   => array( 'type', 'id' ),
							),
						),
						'images' => array(
							'type'     => 'array',
							'maxItems' => 100,
							'items'    => array(
								'type'       => 'object',
								'properties' => array(
									'image_id' => array( 'type' => 'integer' ),
									'alt'      => array( 'type' => 'string', 'description' => 'What the image shows, max 125 characters.' ),
								),
								'required'   => array( 'image_id', 'alt' ),
							),
						),
						'reason' => $why,
					),
				),
				'annotations' => $prop,
			),
			array(
				'name'        => 'propose_article',
				'title'       => 'Propose a blog article',
				'description' => 'Propose a new blog article. After the owner approves it, it is saved as a DRAFT with its SEO title and meta description – it is never published automatically; the owner reads, edits and publishes it. Write a useful, original article for the shop’s customers (a guide, comparison, how-to) around a real search need; link to the shop’s real products and categories (their URLs from search_content); use h2/h3 headings, short paragraphs and lists; never invent prices, stock, technical values or delivery terms. Blog categories are listed in seo_overview.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'title'           => array( 'type' => 'string', 'description' => 'Article title (H1).' ),
						'html'            => array( 'type' => 'string', 'description' => 'The article body as HTML (no H1), at least ~300 words.' ),
						'excerpt'         => array( 'type' => 'string', 'description' => 'A short summary, 1–2 sentences.' ),
						'seo_title'       => array( 'type' => 'string', 'description' => 'Max ~60 characters.' ),
						'seo_description' => array( 'type' => 'string', 'description' => '120–155 characters.' ),
						'categories'      => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Names of existing blog categories.' ),
						'tags'            => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'maxItems' => 10 ),
						'reason'          => $why,
					),
					'required'   => array( 'title', 'html' ),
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
			case 'carts_report':
				return self::t_carts( $a );
			case 'product_funnel':
				return self::t_funnel( $a );
			case 'traffic_report':
				return self::t_traffic( $a );
			case 'ai_visibility':
				return self::t_ai( $a );
			case 'profit_report':
				return self::t_profit( $a );
			case 'list_category_items':
				return self::t_category_items( $a );
			case 'propose_seo_bulk':
				return self::t_seo_bulk( $a );
			case 'propose_article':
				return self::t_article( $a );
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
			'blog_categories'       => array_values( array_map( function ( $c ) {
				return array( 'id' => (int) $c->term_id, 'name' => $c->name, 'articles' => (int) $c->count );
			}, (array) get_categories( array( 'hide_empty' => false, 'number' => 50 ) ) ) ),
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
		$labels = array( 'meta' => 'SEO meta', 'content' => 'text', 'faq' => 'questions and answers', 'alt' => 'image alt', 'linked' => 'related products', 'article' => 'blog article (draft)' );
		$out    = array();
		foreach ( SI_AI_Changes::rows( 'history' === $status ? 'history' : 'pending', 100 ) as $r ) {
			$it    = SI_AI_Changes::label( $r->object_type, (int) $r->object_id );
			if ( 'article' === $r->kind && ! (int) $r->object_id ) {
				$it[0] = (string) ( $r->new['title'] ?? '' );
			}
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
				if ( 'same' === $r->get_error_code() ) {
					continue;
				}
				if ( $done ) {
					break; // keep the title that was already proposed
				}
				return $r;
			}
			$done[] = $r;
		}
		if ( ! $done ) {
			return new WP_Error( 'empty', 'Nothing new: give a title and/or a description that differ from the current ones.' );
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
		foreach ( array_slice( (array) ( $a['items'] ?? array() ), 0, 100 ) as $it ) {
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

	/* ---------- Carts, funnel, traffic and AI visibility (read only, no personal data) ---------- */

	/** [days, since as GMT mysql]. */
	private static function since( $a ) {
		$days = max( 1, min( 365, (int) ( $a['days'] ?? 30 ) ) );
		return array( $days, gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) );
	}

	private static function page_name( $path ) {
		return wp_strip_all_tags( (string) SI_Admin::page_name( (string) $path ) );
	}

	private static function t_carts( $a ) {
		global $wpdb;
		$t = SI_Install::tables();
		list( $days, $since ) = self::since( $a );
		$status = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) n, SUM(cart_total) v FROM {$t['carts']} WHERE created_at >= %s GROUP BY status", $since ) ) as $r ) { // phpcs:ignore
			$status[ $r->status ] = array( 'carts' => (int) $r->n, 'value' => round( (float) $r->v, 2 ) );
		}

		// Products left in abandoned carts.
		$agg = array();
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT items FROM {$t['carts']} WHERE status IN ('abandoned','lost') AND created_at >= %s ORDER BY id DESC LIMIT 2000", $since ) ) as $blob ) { // phpcs:ignore
			$items = json_decode( (string) $blob, true );
			foreach ( is_array( $items ) ? $items : array() as $it ) {
				$pid = (int) ( $it['product_id'] ?? 0 );
				if ( ! $pid || in_array( $pid, SI_Sales::excluded(), true ) ) {
					continue;
				}
				if ( ! isset( $agg[ $pid ] ) ) {
					$agg[ $pid ] = array( 'id' => $pid, 'name' => wp_strip_all_tags( (string) ( $it['name'] ?? get_the_title( $pid ) ) ), 'carts' => 0, 'units' => 0, 'value' => 0.0 );
				}
				$agg[ $pid ]['carts']++;
				$agg[ $pid ]['units'] += (int) ( $it['qty'] ?? 1 );
				$agg[ $pid ]['value'] += (float) ( $it['price'] ?? 0 ) * (int) ( $it['qty'] ?? 1 );
			}
		}
		usort( $agg, function ( $x, $y ) {
			return $y['carts'] <=> $x['carts'];
		} );
		$top = array();
		foreach ( array_slice( $agg, 0, 15 ) as $p ) {
			$pp    = wc_get_product( $p['id'] );
			$top[] = array_merge( $p, array(
				'value'    => round( $p['value'], 2 ),
				'url'      => get_permalink( $p['id'] ),
				'price'    => $pp ? (float) wc_get_price_to_display( $pp ) : null,
				'in_stock' => $pp ? $pp->is_in_stock() : null,
			) );
		}

		// The last page before the cart was abandoned.
		$where = array( 'checkout' => 0, 'cart' => 0, 'product' => 0, 'browsing' => 0, 'other' => 0 );
		$pages = array();
		foreach ( $wpdb->get_col( $wpdb->prepare(
			"SELECT (SELECT CONCAT(p.page_type, '|', p.path) FROM {$t['pageviews']} p
			         WHERE p.visitor_id = c.visitor_id AND p.created_at <= DATE_ADD(COALESCE(c.abandoned_at, c.updated_at), INTERVAL 30 MINUTE)
			         ORDER BY p.created_at DESC, p.id DESC LIMIT 1)
			 FROM {$t['carts']} c WHERE c.status IN ('abandoned','lost') AND c.created_at >= %s ORDER BY c.id DESC LIMIT 1000",
			$since
		) ) as $ex ) { // phpcs:ignore
			if ( ! $ex ) {
				$where['other']++;
				continue;
			}
			list( $type, $path ) = explode( '|', $ex, 2 );
			$g = in_array( $type, array( 'checkout', 'cart', 'product' ), true ) ? $type : ( in_array( $type, array( 'category', 'shop', 'search', 'home' ), true ) ? 'browsing' : 'other' );
			$where[ $g ]++;
			$pages[ $path ] = ( $pages[ $path ] ?? 0 ) + 1;
		}
		arsort( $pages );
		$last = array();
		foreach ( array_slice( $pages, 0, 8, true ) as $path => $n ) {
			$last[] = array( 'page' => self::page_name( $path ), 'url' => home_url( $path ), 'carts' => $n );
		}

		$errors = array();
		foreach ( SI_Events::errors( $since, '' ) as $r ) {
			$errors[] = array(
				'message'          => $r->text,
				'where'            => $r->path,
				'times'            => (int) $r->n,
				'people'           => (int) $r->vis,
				'people_not_ordered' => max( 0, (int) $r->vis - (int) $r->ordered ),
				'last_seen'        => $r->last . ' UTC',
				'tip'              => SI_Events::advice( $r->text ),
			);
		}
		return array(
			'period_days'              => $days,
			'currency'                 => get_woocommerce_currency(),
			'carts_by_status'          => $status,
			'status_meaning'           => 'abandoned: left, reminders may still go out; recovered: ordered after a reminder; lost: left for good; converted: ordered; active: still shopping.',
			'most_abandoned_products'  => $top,
			'where_customers_leave'    => $where,
			'last_pages_before_leaving' => $last,
			'checkout_errors'          => $errors,
		);
	}

	private static function t_funnel( $a ) {
		list( $days, $since ) = self::since( $a );
		$f   = SI_Events::funnel( $since, '', array(), max( 1, min( 100, (int) ( $a['limit'] ?? 40 ) ) ) );
		$tot = $f['totals'];
		$pct = function ( $x, $y ) {
			return $y > 0 ? round( $x / $y * 100, 1 ) : null;
		};
		$cart_r = $pct( $tot['add'], $tot['vis'] );
		$buy_r  = $pct( $tot['ord'], $tot['add'] );
		$rows   = array();
		foreach ( $f['rows'] as $r ) {
			$p = wc_get_product( $r['id'] );
			if ( ! $p ) {
				continue;
			}
			$cr   = $pct( $r['add'], $r['vis'] );
			$br   = $pct( $r['orders'], $r['add'] );
			$flag = '';
			if ( $r['vis'] >= 20 && null !== $cart_r && null !== $cr && $cr < $cart_r * 0.5 ) {
				$flag = 'many views, few adds';
			} elseif ( $r['add'] >= 3 && null !== $buy_r && null !== $br && $br < $buy_r * 0.5 ) {
				$flag = 'added, but not bought';
			} elseif ( $r['vis'] >= 10 && null !== $cart_r && null !== $cr && $cr > $cart_r * 1.5 ) {
				$flag = 'liked – show it more';
			}
			$rows[] = array(
				'id'             => $r['id'],
				'name'           => wp_strip_all_tags( $p->get_name() ),
				'url'            => get_permalink( $r['id'] ),
				'viewed_people'  => $r['vis'],
				'added_to_cart'  => $r['add'],
				'orders'         => $r['orders'],
				'view_to_cart_%' => $cr,
				'cart_to_order_%' => $br,
				'in_stock'       => $p->is_in_stock(),
				'flag'           => $flag,
			);
		}
		return array(
			'period_days' => $days,
			'shop_average' => array( 'viewed_people' => $tot['vis'], 'added_to_cart' => $tot['add'], 'orders' => $tot['ord'], 'view_to_cart_%' => $cart_r, 'cart_to_order_%' => $buy_r ),
			'products'    => $rows,
		);
	}

	private static function t_traffic( $a ) {
		global $wpdb;
		$t = SI_Install::tables();
		list( $days, $since ) = self::since( $a );
		$ok  = "c.status IN ('converted','recovered')";
		$tot = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) n, COUNT(DISTINCT visitor_id) v FROM {$t['sessions']} WHERE started_at >= %s", $since ) ); // phpcs:ignore
		$med = function ( $m ) {
			return wp_strip_all_tags( (string) SI_Admin::medium_label( '' === (string) $m ? '(none)' : $m ) );
		};
		$channels = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT medium, COUNT(*) n FROM {$t['sessions']} WHERE started_at >= %s GROUP BY medium ORDER BY n DESC LIMIT 20", $since ) ) as $r ) { // phpcs:ignore
			$channels[] = array( 'channel' => $med( $r->medium ), 'visits' => (int) $r->n );
		}
		$sources = array();
		foreach ( $wpdb->get_results( $wpdb->prepare(
			"SELECT s.source, s.medium, COUNT(DISTINCT s.session_id) n, COUNT(DISTINCT s.visitor_id) v,
			        COUNT(DISTINCT CASE WHEN {$ok} THEN c.id END) orders, COALESCE(SUM(CASE WHEN {$ok} THEN c.order_total END),0) revenue
			 FROM {$t['sessions']} s LEFT JOIN {$t['carts']} c ON c.session_id = s.session_id
			 WHERE s.started_at >= %s GROUP BY s.source, s.medium ORDER BY n DESC LIMIT 20",
			$since
		) ) as $r ) { // phpcs:ignore
			$sources[] = array( 'source' => '' === $r->source ? '(direct)' : $r->source, 'channel' => $med( $r->medium ), 'visits' => (int) $r->n, 'visitors' => (int) $r->v, 'orders' => (int) $r->orders, 'revenue' => round( (float) $r->revenue, 2 ) );
		}
		$landing = array();
		foreach ( $wpdb->get_results( $wpdb->prepare(
			"SELECT s.landing_page p, COUNT(DISTINCT s.session_id) n,
			        COUNT(DISTINCT CASE WHEN {$ok} THEN c.id END) orders, COALESCE(SUM(CASE WHEN {$ok} THEN c.order_total END),0) revenue
			 FROM {$t['sessions']} s LEFT JOIN {$t['carts']} c ON c.session_id = s.session_id
			 WHERE s.started_at >= %s AND s.landing_page <> '' GROUP BY s.landing_page ORDER BY orders DESC, n DESC LIMIT 20",
			$since
		) ) as $r ) { // phpcs:ignore
			$landing[] = array( 'page' => self::page_name( $r->p ), 'url' => home_url( $r->p ), 'visits' => (int) $r->n, 'orders' => (int) $r->orders, 'revenue' => round( (float) $r->revenue, 2 ), 'conversion_%' => $r->n ? round( $r->orders / $r->n * 100, 1 ) : 0 );
		}
		$campaigns = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT campaign, source, COUNT(*) n FROM {$t['sessions']} WHERE started_at >= %s AND campaign <> '' GROUP BY campaign, source ORDER BY n DESC LIMIT 15", $since ) ) as $r ) { // phpcs:ignore
			$campaigns[] = array( 'campaign' => $r->campaign, 'source' => $r->source, 'visits' => (int) $r->n );
		}
		$referrers = array();
		// Only the site name – the full address can carry search terms, click ids or emails.
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT referrer, COUNT(*) n FROM {$t['sessions']} WHERE started_at >= %s AND referrer <> '' GROUP BY referrer ORDER BY n DESC LIMIT 300", $since ) ) as $r ) { // phpcs:ignore
			$host = preg_replace( '/^www\./i', '', (string) wp_parse_url( (string) $r->referrer, PHP_URL_HOST ) );
			if ( '' !== $host ) {
				$referrers[ $host ] = ( $referrers[ $host ] ?? 0 ) + (int) $r->n;
			}
		}
		arsort( $referrers );
		$referrers = array_map( function ( $host, $n ) {
			return array( 'site' => $host, 'visits' => $n );
		}, array_keys( array_slice( $referrers, 0, 15, true ) ), array_slice( $referrers, 0, 15, true ) );
		$keywords = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT keyword, source, COUNT(*) n FROM {$t['sessions']} WHERE started_at >= %s AND keyword <> '' GROUP BY keyword, source ORDER BY n DESC LIMIT 15", $since ) ) as $r ) { // phpcs:ignore
			$keywords[] = array( 'keyword' => $r->keyword, 'source' => $r->source, 'visits' => (int) $r->n );
		}
		return array(
			'period_days'               => $days,
			'currency'                  => get_woocommerce_currency(),
			'visits'                    => (int) $tot->n,
			'visitors'                  => (int) $tot->v,
			'channels'                  => $channels,
			'sources'                   => $sources,
			'landing_pages_with_orders' => $landing,
			'utm_campaigns'             => $campaigns,
			'referring_sites'           => $referrers,
			'ad_keywords'               => $keywords,
		);
	}

	private static function t_profit( $a ) {
		list( $days, $since ) = self::since( $a );
		if ( ! SI_Profit::configured() ) {
			return array( 'period_days' => $days, 'cost_prices' => 'none', 'note' => 'No cost prices are entered yet, so profit cannot be calculated. The owner enters them in each product (Product data → General → “Cost price”) or as a percent of the price per category in IZOT Insights → Sales → “Cost prices and profit”.' );
		}
		$to  = gmdate( 'Y-m-d H:i:s', time() + 60 );
		$pf  = SI_Profit::period( $since, $to );
		$agg = SI_Sales::aggregate( $since, $to, 'product' );
		$name = function ( $id ) {
			$p = wc_get_product( $id );
			return $p ? wp_strip_all_tags( $p->get_name() ) : 'Deleted product #' . (int) $id;
		};
		$items   = array();
		$missing = array();
		foreach ( $pf['parents'] as $id => $p ) {
			$r = $agg['rows'][ $id ] ?? null;
			if ( ! $r ) {
				continue;
			}
			if ( $p[2] > 0 ) {
				$missing[] = array( 'id' => (int) $id, 'product' => $name( $id ), 'revenue' => round( (float) $r->revenue, 2 ), 'units' => (float) $r->qty );
				continue;
			}
			$items[] = array( 'id' => (int) $id, 'product' => $name( $id ), 'units' => (float) $r->qty, 'revenue' => round( (float) $r->revenue, 2 ), 'cost' => round( $p[0], 2 ), 'profit' => round( $p[1], 2 ), 'margin_%' => (float) $r->revenue > 0 ? round( $p[1] / (float) $r->revenue * 100, 1 ) : null );
		}
		$top = $items;
		usort( $top, function ( $x, $y ) {
			return $y['profit'] <=> $x['profit'];
		} );
		$low = array_filter( $items, function ( $i ) {
			return null !== $i['margin_%'];
		} );
		usort( $low, function ( $x, $y ) {
			return $x['margin_%'] <=> $y['margin_%'];
		} );
		usort( $missing, function ( $x, $y ) {
			return $y['revenue'] <=> $x['revenue'];
		} );
		global $wpdb;
		$t       = SI_Install::tables();
		$by      = SI_Profit::by_source( $since );
		$sources = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT source, medium, COUNT(*) orders, SUM(order_total) revenue FROM {$t['carts']} WHERE created_at >= %s AND status IN ('converted','recovered') GROUP BY source, medium ORDER BY revenue DESC LIMIT 15", $since ) ) as $r ) { // phpcs:ignore
			$p         = $by[ $r->source . '|' . $r->medium ] ?? array( 0, 0 );
			$sources[] = array( 'source' => '' === $r->source ? '(direct)' : $r->source, 'channel' => $r->medium, 'orders' => (int) $r->orders, 'order_value_with_vat_and_shipping' => round( (float) $r->revenue, 2 ), 'gross_profit' => round( $p[0], 2 ), 'orders_with_products_without_cost' => (int) $p[1] );
		}
		return array(
			'period_days'                  => $days,
			'currency'                     => get_woocommerce_currency(),
			'net_revenue'                  => round( $pf['revenue'], 2 ),
			'cost_of_products'             => round( $pf['cost'], 2 ),
			'gross_profit'                 => round( $pf['profit'], 2 ),
			'margin_%'                     => $pf['revenue_known'] > 0 ? round( $pf['profit'] / $pf['revenue_known'] * 100, 1 ) : null,
			'revenue_with_known_cost_%'    => round( SI_Profit::coverage( $pf ), 1 ),
			'revenue_with_estimated_cost'  => round( $pf['by_rule'], 2 ),
			'most_profitable'              => array_slice( $top, 0, 15 ),
			'lowest_margin'                => array_slice( $low, 0, 10 ),
			'best_sellers_without_cost'    => array_slice( $missing, 0, 10 ),
			'profit_by_source'             => $sources,
			'note'                         => 'Gross profit = net revenue minus the current cost price of the products. Shipping, payment fees and ad spend are not subtracted. Products without a cost price are left out of profit and margin. Estimated cost comes from a “percent of the price” rule.',
		);
	}

	private static function t_ai( $a ) {
		global $wpdb;
		$t = SI_Install::tables();
		list( $days, $since ) = self::since( $a );
		$by = array();
		foreach ( $wpdb->get_results( $wpdb->prepare(
			"SELECT s.source, COUNT(DISTINCT s.visitor_id) v, COUNT(DISTINCT s.session_id) n,
			        COUNT(DISTINCT CASE WHEN c.status IN ('converted','recovered') THEN c.id END) orders,
			        COALESCE(SUM(CASE WHEN c.status IN ('converted','recovered') THEN c.order_total END),0) revenue
			 FROM {$t['sessions']} s LEFT JOIN {$t['carts']} c ON c.session_id = s.session_id
			 WHERE s.medium = 'ai' AND s.started_at >= %s GROUP BY s.source LIMIT 100",
			$since
		) ) as $r ) { // phpcs:ignore
			$name = SI_AI::assistant_name( $r->source );
			$by[ $name ] = $by[ $name ] ?? array( 'assistant' => $name, 'visits' => 0, 'visitors' => 0, 'orders' => 0, 'revenue' => 0.0 );
			$by[ $name ]['visits']   += (int) $r->n;
			$by[ $name ]['visitors'] += (int) $r->v;
			$by[ $name ]['orders']   += (int) $r->orders;
			$by[ $name ]['revenue']  += round( (float) $r->revenue, 2 );
		}
		usort( $by, function ( $x, $y ) {
			return $y['visits'] <=> $x['visits'];
		} );
		$all   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['sessions']} WHERE started_at >= %s", $since ) ); // phpcs:ignore
		$ai    = array_sum( array_column( $by, 'visits' ) );
		$pages = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT landing_page p, COUNT(*) n FROM {$t['sessions']} WHERE medium = 'ai' AND started_at >= %s GROUP BY landing_page ORDER BY n DESC LIMIT 15", $since ) ) as $r ) { // phpcs:ignore
			$pages[] = array( 'page' => self::page_name( $r->p ), 'url' => home_url( $r->p ), 'visits' => (int) $r->n );
		}
		// Bots: the bot log keeps 30 days.
		$bd    = min( 30, $days );
		$hits  = $wpdb->get_results( $wpdb->prepare( "SELECT source, SUM(hits) h, MAX(last_at) last FROM {$t['botlog']} WHERE day >= %s GROUP BY source", gmdate( 'Y-m-d', time() - $bd * DAY_IN_SECONDS ) ), OBJECT_K ); // phpcs:ignore
		$group = array( 'ai' => 'AI search and assistants', 'ua' => 'other AI bot', 'search' => 'search engine', 'training' => 'AI training' );
		list( $robots ) = SI_AI::robots_txt();
		$bots = array();
		foreach ( SI_AI::bot_catalog() as $id => $b ) {
			if ( ! isset( $group[ $b[1] ] ) || ( 'search' === $b[1] && 0 === strpos( $id, 'google_' ) && 'google_common' !== $id ) ) {
				continue;
			}
			$bots[] = array(
				'bot'         => $b[0],
				'kind'        => $group[ $b[1] ],
				'pages_read'  => isset( $hits[ $id ] ) ? (int) $hits[ $id ]->h : 0,
				'last_visit'  => isset( $hits[ $id ] ) ? $hits[ $id ]->last . ' UTC' : null,
				'robots_txt'  => $b[2] ? SI_AI::robots_status( $b[2], $robots ) : 'allowed',
			);
		}
		usort( $bots, function ( $x, $y ) {
			return $y['pages_read'] <=> $x['pages_read'];
		} );
		return array(
			'period_days'           => $days,
			'currency'              => get_woocommerce_currency(),
			'visits_from_ai'        => $ai,
			'share_of_all_visits_%' => $all ? round( $ai / $all * 100, 2 ) : 0,
			'assistants'            => array_values( $by ),
			'pages_ai_sends_people_to' => $pages,
			'bots_last_days'        => $bd,
			'bots'                  => $bots,
			'note'                  => 'robots_txt "blocked" or "partly" for an AI search bot means its assistant cannot read (and recommend) the shop – the owner must change robots.txt; you cannot.',
		);
	}

	/* ---------- Bulk SEO and articles ---------- */

	private static function t_category_items( $a ) {
		$type = 'post' === ( $a['type'] ?? 'product' ) ? 'post' : 'product';
		$tax  = 'post' === $type ? 'category' : 'product_cat';
		$cid  = absint( $a['category_id'] ?? 0 );
		$term = get_term( $cid, $tax );
		if ( ! $term || is_wp_error( $term ) ) {
			return new WP_Error( 'nf', ( 'post' === $type ? 'Blog category' : 'Product category' ) . ' #' . $cid . ' not found.' );
		}
		$per    = 50;
		$offset = max( 0, (int) ( $a['offset'] ?? 0 ) );
		$q      = new WP_Query( array(
			'post_type'      => $type,
			'post_status'    => 'publish',
			'posts_per_page' => $per,
			'offset'         => $offset,
			'fields'         => 'ids',
			'orderby'        => array( 'menu_order' => 'ASC', 'title' => 'ASC' ),
			'no_found_rows'  => false,
			'tax_query'      => array( array( 'taxonomy' => $tax, 'terms' => $cid, 'include_children' => true ) ), // phpcs:ignore
		) );
		$items = array();
		foreach ( $q->posts as $pid ) {
			$imgs = array( get_post_thumbnail_id( $pid ) );
			if ( 'product' === $type && ( $p = wc_get_product( $pid ) ) ) {
				$imgs = array_merge( $imgs, $p->get_gallery_image_ids() );
				$text = $p->get_short_description() ? $p->get_short_description() : $p->get_description();
			} else {
				preg_match_all( '/wp-image-(\d+)/', (string) get_post_field( 'post_content', $pid ), $mm );
				$imgs = array_merge( $imgs, $mm[1] );
				$text = get_post_field( 'post_excerpt', $pid ) ? get_post_field( 'post_excerpt', $pid ) : get_post_field( 'post_content', $pid );
			}
			$no_alt = array();
			foreach ( array_slice( array_unique( array_filter( array_map( 'intval', $imgs ) ) ), 0, 12 ) as $iid ) {
				if ( wp_attachment_is_image( $iid ) && '' === trim( (string) get_post_meta( $iid, '_wp_attachment_image_alt', true ) ) ) {
					$no_alt[] = array( 'image_id' => $iid, 'file' => wp_basename( (string) wp_get_attachment_url( $iid ) ), 'url' => wp_get_attachment_image_url( $iid, 'medium' ) );
				}
			}
			$items[] = self::item( $type, $pid ) + array(
				'seo_title'          => SI_AI_Changes::get_meta( 'post', $pid, 'title' ),
				'seo_description'    => SI_AI_Changes::get_meta( 'post', $pid, 'description' ),
				'text'               => mb_substr( trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( str_replace( '<', ' <', (string) $text ) ) ) ), 0, 400 ),
				'images_without_alt' => $no_alt,
			);
		}
		$out = array(
			'category' => array(
				'id'              => $cid,
				'name'            => $term->name,
				'url'             => is_wp_error( get_term_link( $term ) ) ? '' : get_term_link( $term ),
				'seo_title'       => 'product_cat' === $tax ? SI_AI_Changes::get_meta( 'term', $cid, 'title' ) : null,
				'seo_description' => 'product_cat' === $tax ? SI_AI_Changes::get_meta( 'term', $cid, 'description' ) : null,
			),
			'total'    => (int) $q->found_posts,
			'offset'   => $offset,
			'items'    => $items,
			'note'     => 'An empty seo_title / seo_description means the SEO plugin builds it automatically. Propose with propose_seo_bulk (type "' . $type . '"' . ( 'product_cat' === $tax ? ', and type "category" for the category itself' : '' ) . ').',
		);
		if ( $offset + $per < (int) $q->found_posts ) {
			$out['next_offset'] = $offset + $per;
		}
		return $out;
	}

	private static function t_seo_bulk( $a ) {
		$ids     = array();
		$skipped = array();
		foreach ( array_slice( (array) ( $a['items'] ?? array() ), 0, 60 ) as $it ) {
			$it = (array) $it;
			$r  = self::t_meta( $it + array( 'reason' => $a['reason'] ?? '' ) );
			if ( is_wp_error( $r ) ) {
				$skipped[] = array( 'type' => (string) ( $it['type'] ?? '' ), 'id' => (int) ( $it['id'] ?? 0 ), 'why' => $r->get_error_message() );
				continue;
			}
			$ids = array_merge( $ids, $r['proposal_ids'] );
		}
		$images = array_slice( (array) ( $a['images'] ?? array() ), 0, 100 );
		if ( $images ) {
			$r = self::t_alt( array( 'items' => $images, 'reason' => $a['reason'] ?? '' ) );
			if ( is_wp_error( $r ) ) {
				$skipped[] = array( 'type' => 'images', 'id' => 0, 'why' => $r->get_error_message() );
			} else {
				$ids = array_merge( $ids, $r['proposal_ids'] );
			}
		}
		if ( ! $ids ) {
			return new WP_Error( 'empty', 'Nothing was proposed.' . ( $skipped ? ' ' . wp_json_encode( $skipped, JSON_UNESCAPED_UNICODE ) : '' ) );
		}
		return array( 'proposal_ids' => $ids, 'status' => 'pending', 'skipped' => $skipped, 'message' => count( $ids ) . ' changes proposed – the owner can approve them all at once in IZOT Insights → Keywords → Changes from AI.' );
	}

	private static function t_article( $a ) {
		$title = mb_substr( trim( sanitize_text_field( (string) ( $a['title'] ?? '' ) ) ), 0, 200 );
		$html  = wp_kses_post( (string) ( $a['html'] ?? '' ) );
		$text  = trim( wp_strip_all_tags( $html ) );
		if ( mb_strlen( $title ) < 5 ) {
			return new WP_Error( 'bad', 'Give the article a title.' );
		}
		if ( mb_strlen( $text ) < 800 || mb_strlen( $html ) > 150000 ) {
			return new WP_Error( 'bad', 'The article is too short (write at least ~300 words) or too long (max 150 000 characters).' );
		}
		$same = get_posts( array( 'post_type' => 'post', 'post_status' => array( 'publish', 'draft', 'pending', 'future' ), 'title' => $title, 'fields' => 'ids', 'posts_per_page' => 1 ) );
		if ( $same ) {
			return new WP_Error( 'exists', 'An article with this title already exists (#' . (int) $same[0] . '). Choose another topic or title.' );
		}
		$cats = array();
		foreach ( array_slice( (array) ( $a['categories'] ?? array() ), 0, 5 ) as $c ) {
			$term = get_term_by( 'name', sanitize_text_field( (string) $c ), 'category' );
			if ( $term ) {
				$cats[] = (int) $term->term_id;
			}
		}
		$new = array(
			'title'           => $title,
			'html'            => $html,
			'excerpt'         => mb_substr( sanitize_textarea_field( (string) ( $a['excerpt'] ?? '' ) ), 0, 500 ),
			'seo_title'       => mb_substr( sanitize_text_field( (string) ( $a['seo_title'] ?? '' ) ), 0, 90 ),
			'seo_description' => mb_substr( sanitize_text_field( (string) ( $a['seo_description'] ?? '' ) ), 0, 200 ),
			'categories'      => array_values( array_unique( $cats ) ),
			'tags'            => array_values( array_slice( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', (array) ( $a['tags'] ?? array() ) ) ) ), 0, 10 ) ),
		);
		return self::proposed( SI_AI_Changes::propose( 'article', 'draft', 0, 'post', $new, $a['reason'] ?? '', self::$key_id ), 'Article proposed (after approval it is saved as a draft – not published)' );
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
