<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – “AI visibility” tab (AEO / GEO): traffic from AI assistants, AI bots and robots.txt,
 * questions and answers, product data for Google and AI, llms.txt.
 * Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_Ai {

	private static function tab_ai( $days ) {
		$since = self::since( $days );
		$nav   = array(
			'si-ai-traffic' => __( 'Traffic from AI', 'store-insights' ),
			'si-ai-bots'    => __( 'AI bots', 'store-insights' ),
			'si-ai-faq'     => __( 'Questions and answers', 'store-insights' ),
			'si-ai-bulk'    => __( 'Fill in with AI', 'store-insights' ),
			'si-ai-schema'  => __( 'Product data', 'store-insights' ),
			'si-ai-llms'    => 'llms.txt',
		);
		if ( isset( $_GET['si_ai'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Changes saved.', 'store-insights' ) . '</p></div>';
		}
		echo '<p class="si-lead si-ai-lead">' . esc_html__( 'More and more people ask ChatGPT, Perplexity or Google’s AI answers instead of browsing results. To be recommended there, the shop needs clear answers, accurate data, and AI bots must be able to read it. This tab shows where you stand and what to do.', 'store-insights' ) . '</p>';
		echo '<nav class="si-subnav" aria-label="' . esc_attr__( 'Sections of the page', 'store-insights' ) . '"><ul>';
		foreach ( $nav as $id => $label ) {
			echo '<li><a href="#' . esc_attr( $id ) . '">' . esc_html( $label ) . '</a></li>';
		}
		echo '</ul></nav>';
		self::ai_traffic( $since, $days );
		self::ai_bots( $days );
		self::ai_faq( $days );
		self::ai_bulk();
		self::ai_schema();
		self::ai_llms();
	}

	/* ---------- 1. Traffic from AI ---------- */

	private static function ai_traffic( $since, $days ) {
		global $wpdb;
		$t    = SI_Install::tables();
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT s.source, COUNT(DISTINCT s.visitor_id) v, COUNT(DISTINCT s.session_id) n,
			        COUNT(DISTINCT CASE WHEN c.status IN ('converted','recovered') THEN c.id END) orders,
			        COALESCE(SUM(CASE WHEN c.status IN ('converted','recovered') THEN c.order_total END),0) revenue
			 FROM {$t['sessions']} s LEFT JOIN {$t['carts']} c ON c.session_id = s.session_id
			 WHERE " . self::fc( 's.' ) . "s.medium = 'ai' AND s.started_at >= %s GROUP BY s.source",
			$since
		) );
		$by = array();
		foreach ( $rows as $r ) {
			$name = SI_AI::assistant_name( $r->source );
			if ( ! isset( $by[ $name ] ) ) {
				$by[ $name ] = array( 'v' => 0, 'n' => 0, 'orders' => 0, 'revenue' => 0.0 );
			}
			$by[ $name ]['v']       += (int) $r->v;
			$by[ $name ]['n']       += (int) $r->n;
			$by[ $name ]['orders']  += (int) $r->orders;
			$by[ $name ]['revenue'] += (float) $r->revenue;
		}
		uasort( $by, function ( $a, $b ) {
			return $b['n'] <=> $a['n'];
		} );
		$tot = array_reduce( $by, function ( $c, $x ) {
			return array( $c[0] + $x['v'], $c[1] + $x['n'], $c[2] + $x['orders'], $c[3] + $x['revenue'] );
		}, array( 0, 0, 0, 0.0 ) );
		$all = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['sessions']} WHERE " . self::fc() . 'started_at >= %s', $since ) );

		echo '<section id="si-ai-traffic" class="si-kw-section"><div class="si-kw-head"><h2>' . esc_html__( 'Traffic from AI assistants', 'store-insights' ) . '</h2>';
		echo '<p class="si-muted">' . esc_html__( 'Visits that came from a link in ChatGPT, Perplexity, Gemini, Copilot, Claude and other assistants. This is how you see whether AI recommends the shop.', 'store-insights' ) . '</p></div>';
		self::cards( array(
			array( __( 'Visitors from AI', 'store-insights' ), self::n( $tot[0] ), $all ? sprintf( /* translators: %s: percent */ __( '%s of all visits', 'store-insights' ), number_format_i18n( $tot[1] / $all * 100, 1 ) . '%' ) : '' ),
			array( __( 'Orders', 'store-insights' ), self::n( $tot[2] ), $tot[1] ? sprintf( /* translators: %s: percent */ __( '%s conversion', 'store-insights' ), number_format_i18n( $tot[2] / $tot[1] * 100, 1 ) . '%' ) : '' ),
			array( __( 'Revenue', 'store-insights' ), wp_strip_all_tags( wc_price( $tot[3] ) ), '' ),
		) );
		if ( ! $by ) {
			echo '<div class="si-panel"><p>' . esc_html__( 'No visits from AI assistants in this period yet. That is normal at the start – the tools below help the shop get recommended. Visits are counted from now on, including links ChatGPT marks with utm_source=chatgpt.com.', 'store-insights' ) . '</p></div></section>';
			return;
		}
		$out = array();
		foreach ( $by as $name => $x ) {
			$out[] = array( '<strong>' . esc_html( $name ) . '</strong>', self::n( $x['v'] ), self::n( $x['n'] ), self::n( $x['orders'] ), wc_price( $x['revenue'] ) );
		}
		self::table( array( __( 'Assistant', 'store-insights' ), __( 'Visitors', 'store-insights' ), __( 'Visits', 'store-insights' ), __( 'Orders', 'store-insights' ), __( 'Revenue', 'store-insights' ) ), $out );

		$pages = $wpdb->get_results( $wpdb->prepare(
			"SELECT landing_page p, COUNT(*) n FROM {$t['sessions']} WHERE " . self::fc() . "medium = 'ai' AND started_at >= %s GROUP BY landing_page ORDER BY n DESC LIMIT 10",
			$since
		) );
		$out = array();
		foreach ( $pages as $r ) {
			$out[] = array( self::page_link( $r->p ), self::n( $r->n ) );
		}
		echo '<h3>' . esc_html__( 'Pages AI sends people to', 'store-insights' ) . '</h3><p class="si-muted">' . esc_html__( 'These pages AI already trusts – keep them accurate and link from them to related products.', 'store-insights' ) . '</p>';
		self::table( array( __( 'Page', 'store-insights' ), __( 'Visits', 'store-insights' ) ), $out );
		echo '</section>';
	}

	/* ---------- 2. AI bots and robots.txt ---------- */

	private static function ai_bots( $days ) {
		global $wpdb;
		$t        = SI_Install::tables();
		$period   = min( 30, max( 7, (int) $days ) );
		$from     = gmdate( 'Y-m-d', time() - $period * DAY_IN_SECONDS );
		$hits     = $wpdb->get_results( $wpdb->prepare( "SELECT source, SUM(hits) h, MAX(last_at) last FROM {$t['botlog']} WHERE day >= %s GROUP BY source", $from ), OBJECT_K );
		list( $robots, $robots_src ) = SI_AI::robots_txt();
		$groups   = array(
			'ai'       => __( 'AI search and assistants', 'store-insights' ),
			'ua'       => __( 'Other AI bots (recognised by name)', 'store-insights' ),
			'search'   => __( 'Search engines', 'store-insights' ),
			'training' => __( 'AI training', 'store-insights' ),
		);
		$status   = array(
			'allowed' => array( __( 'allowed', 'store-insights' ), 'is-ok' ),
			'partly'  => array( __( 'partly blocked', 'store-insights' ), 'is-soon' ),
			'blocked' => array( __( 'blocked', 'store-insights' ), 'is-out' ),
		);

		echo '<section id="si-ai-bots" class="si-kw-section"><div class="si-kw-head"><h2>' . esc_html__( 'Which AI bots read the shop', 'store-insights' ) . '</h2>';
		/* translators: %d: number of days */
		echo '<p class="si-muted">' . esc_html( sprintf( __( 'Pages read in the last %d days. If an AI search bot does not read your categories and products, the assistant has nothing to recommend. “robots.txt” shows whether your site lets the bot in.', 'store-insights' ), $period ) ) . '</p></div>';

		$warn = array();
		foreach ( $groups as $gkey => $glabel ) {
			$out = array();
			foreach ( SI_AI::bot_catalog() as $id => $b ) {
				if ( $b[1] !== $gkey || ( 'search' === $gkey && 0 === strpos( $id, 'google_' ) && 'google_common' !== $id ) ) {
					continue;
				}
				$h      = isset( $hits[ $id ] ) ? (int) $hits[ $id ]->h : 0;
				$rs     = $b[2] ? SI_AI::robots_status( $b[2], $robots ) : 'allowed';
				$top    = $wpdb->get_results( $wpdb->prepare( "SELECT path, SUM(hits) h FROM {$t['botpages']} WHERE bot = %s AND day >= %s GROUP BY path ORDER BY h DESC LIMIT 3", $id, $from ) );
				$tops   = $top ? implode( '<br>', array_map( function ( $r ) {
					return '<span title="' . esc_attr( $r->path ) . '">' . esc_html( self::page_name( $r->path ) ) . '</span> <span class="si-muted">' . (int) $r->h . '</span>';
				}, $top ) ) : '<span class="si-muted">—</span>';
				$out[]  = array(
					'<strong>' . esc_html( $b[0] ) . '</strong>' . ( $b[2] ? '<br><code class="si-muted">' . esc_html( $b[2] ) . '</code>' : '' ),
					$h ? '<strong>' . esc_html( self::n( $h ) ) . '</strong>' : '<span class="si-muted">0</span>',
					isset( $hits[ $id ] ) ? esc_html( sprintf( /* translators: %s: time ago */ __( '%s ago', 'store-insights' ), human_time_diff( self::gmt_ts( $hits[ $id ]->last ) ) ) ) : '<span class="si-muted">—</span>',
					$tops,
					'<span class="si-stock-tag ' . esc_attr( $status[ $rs ][1] ) . '">' . esc_html( $status[ $rs ][0] ) . '</span>',
				);
				if ( 'allowed' !== $rs && in_array( $gkey, array( 'ai', 'search' ), true ) ) {
					$warn[] = $b[0];
				}
			}
			if ( $out ) {
				echo '<h3>' . esc_html( $glabel ) . '</h3>';
				self::table( array( __( 'Bot', 'store-insights' ), __( 'Pages read', 'store-insights' ), __( 'Last visit', 'store-insights' ), __( 'Most read', 'store-insights' ), 'robots.txt' ), $out );
			}
		}
		if ( $warn ) {
			echo '<p class="si-note si-error">' . esc_html( sprintf( /* translators: %s: list of bots */ __( 'robots.txt blocks: %s. These bots cannot read the shop, so their assistants and search engines cannot recommend it. Remove the rule from robots.txt (or from the SEO plugin that writes it).', 'store-insights' ), implode( ', ', array_unique( $warn ) ) ) ) . '</p>';
		}
		echo '<details class="si-panel si-robots"><summary>' . esc_html( 'file' === $robots_src ? __( 'Your robots.txt (a file on the server)', 'store-insights' ) : __( 'Your robots.txt (made by WordPress)', 'store-insights' ) ) . '</summary><pre>' . esc_html( $robots ) . '</pre></details>';
		echo '<p class="si-muted">' . esc_html__( 'AI training bots (GPTBot, ClaudeBot, CCBot…) only collect text for training models and do not send visitors – blocking them is your choice. AI search bots (OAI-SearchBot, PerplexityBot, Claude-SearchBot) are the ones that make the shop appear in answers.', 'store-insights' ) . '</p></section>';
	}

	/* ---------- 3. Questions and answers ---------- */

	private static function ai_faq( $days ) {
		list( $from, $to ) = self::gsc_range( max( 28, (int) $days ) );
		$sugg  = SI_FAQ::suggestions( $from, $to );
		$count = array(
			'product' => count( get_posts( array( 'post_type' => 'product', 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1, 'meta_key' => SI_FAQ::META ) ) ), // phpcs:ignore
			'term'    => count( get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'fields' => 'ids', 'meta_key' => SI_FAQ::META ) ) ), // phpcs:ignore
		);
		echo '<section id="si-ai-faq" class="si-kw-section"><div class="si-kw-head"><h2>' . esc_html__( 'Questions and answers', 'store-insights' ) . '</h2>';
		echo '<p class="si-muted">' . esc_html__( 'Short answers to the questions people really ask. They are shown on the product (tab “Questions and answers”) and below the products of a category, marked so that search engines and AI can quote them. Google shows the FAQ rich result only for a few sites, but AI answers use exactly this kind of text.', 'store-insights' ) . '</p></div>';
		/* translators: 1: number of products, 2: number of categories */
		echo '<p>' . esc_html( sprintf( __( 'With questions and answers: %1$s products, %2$s categories.', 'store-insights' ), self::n( $count['product'] ), self::n( $count['term'] ) ) ) . ' <span class="si-muted">' . esc_html__( 'Add them from the product or category editor – box “Questions and answers (IZOT)”.', 'store-insights' ) . '</span></p>';
		if ( ! SI_GSC::is_connected() ) {
			echo '<div class="si-panel"><p>' . esc_html__( 'Connect Google Search Console and here you will get the questions people ask in Google, already matched to your product or category.', 'store-insights' ) . '</p></div></section>';
			return;
		}
		if ( ! $sugg ) {
			echo '<div class="si-panel"><p class="si-muted">' . esc_html__( 'No question-type searches for your products and categories yet.', 'store-insights' ) . '</p></div></section>';
			return;
		}
		$out = array();
		foreach ( $sugg as $sg ) {
			list( $q, $impr, $kind, $id, $title, $edit, $has ) = $sg;
			$out[] = array(
				'<strong>' . esc_html( $q ) . '</strong>',
				self::n( $impr ),
				esc_html( $title ) . ' <span class="si-muted">(' . esc_html( 'term' === $kind ? __( 'category', 'store-insights' ) : __( 'product', 'store-insights' ) ) . ')</span>',
				$has ? '<span class="si-ok">✓ ' . esc_html__( 'answered', 'store-insights' ) . '</span>' : '<a class="button button-small" href="' . esc_url( add_query_arg( 'si_faq_q', rawurlencode( $q ), $edit ) ) . '#si-faq">' . esc_html_x( 'Answer', 'button: write an answer', 'store-insights' ) . '</a>',
			);
		}
		echo '<h3>' . esc_html__( 'Questions people ask in Google', 'store-insights' ) . '</h3>';
		self::table( array( __( 'Question', 'store-insights' ), __( 'Impressions', 'store-insights' ), __( 'Where it belongs', 'store-insights' ), '' ), $out );
		echo '</section>';
	}

	/* ---------- 3b. Fill in many at once with AI ---------- */

	private static function ai_bulk() {
		$c     = SI_FAQ::counts();
		$size  = (int) get_user_meta( get_current_user_id(), 'si_faq_batch_size', true );
		$size  = in_array( $size, array( 10, 20, 50 ), true ) ? $size : 20;
		$below = (int) get_user_meta( get_current_user_id(), 'si_faq_batch_below', true );
		$below = in_array( $below, array( 3, 5, 8, 10 ), true ) ? $below : 0;
		$res   = get_transient( 'si_faq_import_' . get_current_user_id() );
		$kinds = array( 'product' => __( 'Products', 'store-insights' ), 'term' => __( 'Categories', 'store-insights' ) );
		echo '<section id="si-ai-bulk" class="si-kw-section"><div class="si-kw-head"><h2>' . esc_html__( 'Fill in many at once with AI', 'store-insights' ) . '</h2>';
		echo '<p class="si-muted">' . esc_html__( 'Download a batch of products without questions and answers, give the file to ChatGPT, Claude or Gemini with “fill it in”, and upload the reply – the questions are saved in all of them at once. The filled ones drop out, so the next download gives the next batch.', 'store-insights' ) . '</p></div>';
		if ( is_array( $res ) ) {
			delete_transient( 'si_faq_import_' . get_current_user_id() );
			/* translators: 1: saved items, 2: skipped items */
			echo '<div class="notice ' . ( $res[0] ? 'notice-success' : 'notice-error' ) . ' inline"><p><strong>' . esc_html( sprintf( __( 'Questions saved for %1$d items; %2$d skipped.', 'store-insights' ), $res[0], $res[1] ) ) . '</strong></p>';
			foreach ( array_slice( (array) $res[2], 0, 10 ) as $n ) {
				echo '<p>' . esc_html( $n ) . '</p>';
			}
			echo '</div>';
		}
		echo '<div class="si-bulk">';
		foreach ( $kinds as $k => $label ) {
			list( $with, $all ) = $c[ $k ];
			$left = max( 0, $all - $with );
			$pct  = $all ? round( $with / $all * 100 ) : 0;
			echo '<div class="si-panel si-bulk-card"><h3>' . esc_html( $label ) . '</h3>';
			/* translators: 1: with questions, 2: all */
			echo '<p class="si-bulk-num"><b>' . esc_html( self::n( $left ) ) . '</b> ' . esc_html__( 'without questions', 'store-insights' ) . ' <span class="si-muted">· ' . esc_html( sprintf( __( '%1$s of %2$s done', 'store-insights' ), self::n( $with ), self::n( $all ) ) ) . '</span></p>';
			echo '<div class="si-progress" role="progressbar" aria-valuenow="' . (int) $pct . '" aria-valuemin="0" aria-valuemax="100"><i style="width:' . (int) $pct . '%"></i></div>';
			if ( ! $left ) {
				echo '<p class="si-ok">✓ ' . esc_html__( 'All have questions – you can still add more to those with few.', 'store-insights' ) . '</p>';
			}
			if ( $all ) {
				echo '<form method="get" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="si-bulk-dl"><input type="hidden" name="action" value="si_faq_batch"><input type="hidden" name="kind" value="' . esc_attr( $k ) . '">';
				wp_nonce_field( 'si_faq_batch', '_wpnonce', false );
				echo '<label>' . esc_html__( 'Batch of', 'store-insights' ) . ' <select name="size">';
				foreach ( array( 10, 20, 50 ) as $n ) {
					echo '<option value="' . (int) $n . '"' . selected( $size, $n, false ) . '>' . (int) $n . '</option>';
				}
				echo '</select></label> <label>' . esc_html__( 'with', 'store-insights' ) . ' <select name="below">';
				echo '<option value="0"' . selected( $below, 0, false ) . '>' . esc_html__( 'no questions', 'store-insights' ) . '</option>';
				foreach ( array( 3, 5, 8, 10 ) as $n ) {
					/* translators: %d: number of questions */
					echo '<option value="' . (int) $n . '"' . selected( $below, $n, false ) . '>' . esc_html( sprintf( __( 'fewer than %d questions', 'store-insights' ), $n ) ) . '</option>';
				}
				echo '</select></label> <button type="submit" class="button button-primary"><span class="dashicons dashicons-download" aria-hidden="true"></span> ' . esc_html__( 'Download the next batch', 'store-insights' ) . '</button></form>';
				if ( $below ) {
					/* translators: 1: number of items, 2: number of questions */
					echo '<p class="si-muted">' . esc_html( sprintf( __( '%1$s with fewer than %2$d questions. The file lists the questions they already have, so the AI writes only new ones – upload the reply without “Replace”.', 'store-insights' ), self::n( SI_FAQ::count_below( $k, $below ) ), $below ) ) . '</p>';
				}
			}
			echo '</div>';
		}
		echo '</div>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="si-panel si-bulk-up"><input type="hidden" name="action" value="si_faq_batch_upload">';
		wp_nonce_field( 'si_faq_batch_upload' );
		echo '<h3>' . esc_html__( 'Upload the filled-in JSON', 'store-insights' ) . '</h3>';
		echo '<p class="si-muted">' . esc_html__( 'The reply can be pasted as it is – with ```json or text around it. Items are matched by their “id”.', 'store-insights' ) . '</p>';
		echo '<p><input type="file" name="si_faq_file" accept=".json,.txt,application/json,text/plain" required></p>';
		echo '<p><label><input type="checkbox" name="replace" value="1"> ' . esc_html__( 'Replace existing questions (otherwise the new ones are added after them)', 'store-insights' ) . '</label></p>';
		echo '<p><button type="submit" class="button button-primary"><span class="dashicons dashicons-upload" aria-hidden="true"></span> ' . esc_html__( 'Upload and save', 'store-insights' ) . '</button></p></form>';
		echo '<ol class="si-bulk-steps"><li>' . esc_html__( 'Download a batch (20 is a good size – the AI keeps the answers accurate).', 'store-insights' ) . '</li><li>' . esc_html__( 'In ChatGPT, Claude or Gemini attach the file and write “Fill it in”.', 'store-insights' ) . '</li><li>' . esc_html__( 'Save the reply as a .json (or .txt) file and upload it here.', 'store-insights' ) . '</li><li>' . esc_html__( 'Check a few products, then download the next batch.', 'store-insights' ) . '</li></ol>';
		echo '</section>';
	}

	public static function faq_batch() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_faq_batch' );
		$kind = isset( $_GET['kind'] ) && 'term' === $_GET['kind'] ? 'term' : 'product';
		$size = isset( $_GET['size'] ) ? absint( $_GET['size'] ) : 20;
		$size = in_array( $size, array( 10, 20, 50 ), true ) ? $size : 20;
		$below = isset( $_GET['below'] ) ? absint( $_GET['below'] ) : 0;
		$below = in_array( $below, array( 3, 5, 8, 10 ), true ) ? $below : 0;
		update_user_meta( get_current_user_id(), 'si_faq_batch_size', $size );
		update_user_meta( get_current_user_id(), 'si_faq_batch_below', $below );
		$data = SI_FAQ::batch( $kind, $size, $below );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="faq-' . ( 'term' === $kind ? 'categories' : 'products' ) . '-' . count( $data['items'] ) . '-' . gmdate( 'Y-m-d-His' ) . '.json"' );
		echo wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore
		exit;
	}

	public static function faq_batch_upload() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_faq_batch_upload' );
		$f   = $_FILES['si_faq_file'] ?? null; // phpcs:ignore
		$res = array( 0, 0, array( __( 'Choose a file to upload.', 'store-insights' ) ) );
		if ( $f && UPLOAD_ERR_OK === (int) $f['error'] && is_uploaded_file( $f['tmp_name'] ) && $f['size'] <= 5 * MB_IN_BYTES ) {
			$res = SI_FAQ::import_batch( file_get_contents( $f['tmp_name'] ), ! empty( $_POST['replace'] ) ); // phpcs:ignore
		}
		set_transient( 'si_faq_import_' . get_current_user_id(), $res, 10 * MINUTE_IN_SECONDS );
		wp_safe_redirect( self::url( array( 'tab' => 'ai' ) ) . '#si-ai-bulk' );
		exit;
	}

	/* ---------- 4. Product data ---------- */

	private static function ai_schema() {
		$s = SI_Settings::all();
		echo '<section id="si-ai-schema" class="si-kw-section"><div class="si-kw-head"><h2>' . esc_html__( 'Product data for Google and AI', 'store-insights' ) . '</h2>';
		echo '<p class="si-muted">' . esc_html__( 'Every product page carries hidden, structured data (price, stock, reviews). WooCommerce adds the basics; IZOT Insights adds what Google and AI assistants also look for, so they quote the price, delivery and returns correctly.', 'store-insights' ) . '</p></div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="si-panel si-ai-form si-track-dirty"><input type="hidden" name="action" value="si_save_ai"><input type="hidden" name="part" value="schema">';
		wp_nonce_field( 'si_save_ai' );
		?>
		<p><label><input type="checkbox" name="schema_enabled" value="1" <?php checked( $s['schema_enabled'] ); ?>> <strong><?php esc_html_e( 'Add brand, barcode (GTIN) and condition “new”', 'store-insights' ); ?></strong></label></p>
		<p><label><input type="checkbox" name="schema_shipping" value="1" <?php checked( $s['schema_shipping'] ); ?>> <strong><?php esc_html_e( 'Add delivery', 'store-insights' ); ?></strong></label><br>
			<span class="si-ai-inline"><?php esc_html_e( 'Price:', 'store-insights' ); ?> <input type="number" step="0.01" min="0" name="schema_ship_cost" value="<?php echo esc_attr( $s['schema_ship_cost'] ); ?>" class="small-text"> <?php echo esc_html( get_woocommerce_currency() ); ?> · <?php esc_html_e( 'preparation up to', 'store-insights' ); ?> <input type="number" min="0" max="10" name="schema_handling_days" value="<?php echo (int) $s['schema_handling_days']; ?>" class="small-text"> · <?php esc_html_e( 'delivery up to', 'store-insights' ); ?> <input type="number" min="1" max="20" name="schema_transit_days" value="<?php echo (int) $s['schema_transit_days']; ?>" class="small-text"> <?php esc_html_e( 'days', 'store-insights' ); ?></span><br>
			<span class="si-ai-inline"><select name="schema_ship_rate" aria-label="<?php esc_attr_e( 'Price type', 'store-insights' ); ?>"><option value="exact" <?php selected( $s['schema_ship_rate'], 'exact' ); ?>><?php esc_html_e( 'the price is exact', 'store-insights' ); ?></option><option value="max" <?php selected( $s['schema_ship_rate'], 'max' ); ?>><?php esc_html_e( 'the price is the most it costs (“up to”)', 'store-insights' ); ?></option></select> · <?php esc_html_e( 'free from', 'store-insights' ); ?> <input type="number" step="0.01" min="0" name="schema_ship_free_from" value="<?php echo esc_attr( $s['schema_ship_free_from'] ); ?>" class="small-text"> <?php echo esc_html( get_woocommerce_currency() ); ?> <span class="si-muted"><?php esc_html_e( '(0 = never free)', 'store-insights' ); ?></span></span><br>
			<span class="si-ai-inline si-ship-mode"><label><input type="radio" name="schema_ship_mode" value="policy" <?php checked( $s['schema_ship_mode'], 'policy' ); ?>> <strong><?php esc_html_e( 'One delivery policy for the whole shop', 'store-insights' ); ?></strong> <span class="si-muted"><?php esc_html_e( '– recommended by Google: the shop has one policy and every product points to it', 'store-insights' ); ?></span></label>
			<label><?php esc_html_e( 'Name:', 'store-insights' ); ?> <input type="text" name="schema_ship_name" value="<?php echo esc_attr( $s['schema_ship_name'] ); ?>" placeholder="<?php echo esc_attr( sprintf( /* translators: %s: country */ __( 'Delivery in %s', 'store-insights' ), WC()->countries->countries[ substr( (string) get_option( 'woocommerce_default_country', 'BG' ), 0, 2 ) ] ?? '' ) ); ?>" class="regular-text"></label>
			<label><input type="radio" name="schema_ship_mode" value="offer" <?php checked( $s['schema_ship_mode'], 'offer' ); ?>> <?php esc_html_e( 'The delivery inside every product', 'store-insights' ); ?></label></span></p>
		<p><label><input type="checkbox" name="schema_returns" value="1" <?php checked( $s['schema_returns'] ); ?>> <strong><?php esc_html_e( 'Add the return policy', 'store-insights' ); ?></strong></label><br>
			<span class="si-ai-inline"><?php esc_html_e( 'Return within', 'store-insights' ); ?> <input type="number" min="0" max="365" name="schema_return_days" value="<?php echo (int) $s['schema_return_days']; ?>" class="small-text"> <?php esc_html_e( 'days', 'store-insights' ); ?> · <select name="schema_return_fees"><option value="customer" <?php selected( $s['schema_return_fees'], 'customer' ); ?>><?php esc_html_e( 'the customer pays the return delivery', 'store-insights' ); ?></option><option value="free" <?php selected( $s['schema_return_fees'], 'free' ); ?>><?php esc_html_e( 'free return', 'store-insights' ); ?></option></select></span></p>
		<p class="description"><?php esc_html_e( 'Turn on delivery and returns only with the real values from your terms – Google compares them with your pages. In the EU the return period for online purchases is at least 14 days.', 'store-insights' ); ?></p>
		<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'store-insights' ); ?></button></p>
		</form>
		<?php
		$audit = array();
		foreach ( wc_get_products( array( 'status' => 'publish', 'limit' => 40, 'orderby' => 'popularity', 'order' => 'DESC' ) ) as $p ) {
			$gaps = SI_AI::schema_gaps( $p );
			if ( $gaps ) {
				$audit[] = array(
					'<a href="' . esc_url( get_edit_post_link( $p->get_id() ) ) . '">' . esc_html( $p->get_name() ) . '</a>',
					implode( ' ', array_map( function ( $g ) {
						return '<span class="si-issue si-issue-warn">' . esc_html( $g ) . '</span>';
					}, $gaps ) ),
					'<a href="' . esc_url( 'https://search.google.com/test/rich-results?url=' . rawurlencode( get_permalink( $p->get_id() ) ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Test in Google', 'store-insights' ) . '</a>',
				);
			}
		}
		echo '<h3>' . esc_html__( 'What the best-selling products are missing', 'store-insights' ) . '</h3>';
		self::table( array( __( 'Product', 'store-insights' ), __( 'Missing', 'store-insights' ), '' ), $audit, __( 'The best-selling products have everything – well done.', 'store-insights' ) );
		echo '</section>';
	}

	/* ---------- 5. llms.txt ---------- */

	private static function ai_llms() {
		$s   = SI_Settings::all();
		$url = home_url( '/llms.txt' );
		echo '<section id="si-ai-llms" class="si-kw-section"><div class="si-kw-head"><h2>llms.txt</h2>';
		echo '<p class="si-muted">' . esc_html__( 'A short text file for AI at /llms.txt: what the shop sells, its categories, main products and shopping information. It is a new, still unofficial standard – it is not yet clear how much the big AI systems use it, but it costs nothing and does no harm. It updates itself.', 'store-insights' ) . '</p></div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="si-panel si-ai-form si-track-dirty"><input type="hidden" name="action" value="si_save_ai"><input type="hidden" name="part" value="llms">';
		wp_nonce_field( 'si_save_ai' );
		?>
		<p><label><input type="checkbox" name="llms_enabled" value="1" <?php checked( $s['llms_enabled'] ); ?>> <strong><?php esc_html_e( 'Publish /llms.txt', 'store-insights' ); ?></strong></label>
		<?php if ( $s['llms_enabled'] ) : ?> · <a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $url ); ?></a><?php endif; ?></p>
		<p><label for="si-llms-intro" class="si-ai-label"><?php esc_html_e( 'What the shop is (2–3 sentences)', 'store-insights' ); ?></label><textarea id="si-llms-intro" name="llms_intro" rows="3" class="large-text" placeholder="<?php esc_attr_e( 'E.g.: Online shop for 3D printing filaments and accessories in Bulgaria – PLA, PETG, ABS, TPU and specialty materials, with delivery in 1–2 days.', 'store-insights' ); ?>"><?php echo esc_textarea( $s['llms_intro'] ); ?></textarea></p>
		<p class="si-ai-inline"><label><?php esc_html_e( 'Products in the list:', 'store-insights' ); ?> <input type="number" min="5" max="100" name="llms_products" value="<?php echo (int) $s['llms_products']; ?>" class="small-text"></label> &nbsp; <label><?php esc_html_e( 'Contact email:', 'store-insights' ); ?> <input type="email" name="llms_email" value="<?php echo esc_attr( $s['llms_email'] ); ?>" class="regular-text"></label></p>
		<p><span class="si-ai-label"><?php esc_html_e( 'Pages with shopping information', 'store-insights' ); ?></span><span class="si-muted"><?php esc_html_e( 'Terms and privacy are added automatically; choose delivery, returns, about us…', 'store-insights' ); ?></span></p>
		<div class="si-feed-cats">
			<?php foreach ( get_pages( array( 'sort_column' => 'post_title' ) ) as $pg ) : ?>
				<label><input type="checkbox" name="llms_pages[]" value="<?php echo (int) $pg->ID; ?>" <?php checked( in_array( (int) $pg->ID, array_map( 'intval', (array) $s['llms_pages'] ), true ) ); ?>> <?php echo esc_html( $pg->post_title ); ?></label>
			<?php endforeach; ?>
		</div>
		<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'store-insights' ); ?></button></p>
		</form>
		<details class="si-panel si-robots"<?php echo $s['llms_enabled'] ? ' open' : ''; ?>><summary><?php esc_html_e( 'Preview', 'store-insights' ); ?></summary><pre><?php echo esc_html( SI_AI::llms() ); ?></pre></details>
		</section>
		<?php
	}

	public static function save_ai() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_save_ai' );
		$s    = SI_Settings::all();
		$part = isset( $_POST['part'] ) ? sanitize_key( $_POST['part'] ) : '';
		if ( 'schema' === $part ) {
			$s['schema_enabled']       = empty( $_POST['schema_enabled'] ) ? 0 : 1;
			$s['schema_shipping']      = empty( $_POST['schema_shipping'] ) ? 0 : 1;
			$s['schema_ship_cost']     = max( 0, (float) wc_format_decimal( wp_unslash( $_POST['schema_ship_cost'] ?? 0 ) ) );
			$s['schema_handling_days'] = min( 10, absint( $_POST['schema_handling_days'] ?? 1 ) );
			$s['schema_transit_days']  = min( 20, max( 1, absint( $_POST['schema_transit_days'] ?? 2 ) ) );
			$s['schema_ship_mode']     = isset( $_POST['schema_ship_mode'] ) && 'policy' === $_POST['schema_ship_mode'] ? 'policy' : 'offer';
			$s['schema_ship_rate']     = isset( $_POST['schema_ship_rate'] ) && 'max' === $_POST['schema_ship_rate'] ? 'max' : 'exact';
			$s['schema_ship_name']     = mb_substr( sanitize_text_field( wp_unslash( $_POST['schema_ship_name'] ?? '' ) ), 0, 100 );
			$s['schema_ship_free_from'] = max( 0, (float) wc_format_decimal( wp_unslash( $_POST['schema_ship_free_from'] ?? 0 ) ) );
			$s['schema_returns']       = empty( $_POST['schema_returns'] ) ? 0 : 1;
			$s['schema_return_days']   = min( 365, absint( $_POST['schema_return_days'] ?? 14 ) );
			$s['schema_return_fees']   = isset( $_POST['schema_return_fees'] ) && 'free' === $_POST['schema_return_fees'] ? 'free' : 'customer';
		} elseif ( 'llms' === $part ) {
			$s['llms_enabled']  = empty( $_POST['llms_enabled'] ) ? 0 : 1;
			$s['llms_intro']    = sanitize_textarea_field( wp_unslash( $_POST['llms_intro'] ?? '' ) );
			$s['llms_products'] = min( 100, max( 5, absint( $_POST['llms_products'] ?? 20 ) ) );
			$s['llms_email']    = sanitize_email( wp_unslash( $_POST['llms_email'] ?? '' ) );
			$s['llms_pages']    = array_values( array_filter( array_map( 'absint', (array) ( $_POST['llms_pages'] ?? array() ) ) ) );
			delete_transient( 'si_llms_txt' );
		}
		SI_Settings::update( $s );
		wp_safe_redirect( self::url( array( 'tab' => 'ai', 'si_ai' => 1 ) ) . '#si-ai-' . $part );
		exit;
	}
}
