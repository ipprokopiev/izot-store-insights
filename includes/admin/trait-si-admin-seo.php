<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – “Keywords” tab: summary, keyword table, rising/falling/new keywords,
 * content ideas from real searches (with draft creation), pages from search and the SEO tips.
 * Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_Seo {

	/** Day range for Search Console data: at least 7 days (Google publishes it 2–3 days late). */
	private static function gsc_range( $days ) {
		$len  = max( 7, (int) $days );
		$to   = gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ); // exclusive
		$from = gmdate( 'Y-m-d', strtotime( $to . ' UTC' ) - $len * DAY_IN_SECONDS );
		$prev = gmdate( 'Y-m-d', strtotime( $from . ' UTC' ) - $len * DAY_IN_SECONDS );
		return array( $from, $to, $prev, $len );
	}

	private static function tab_seo( $days ) {
		$since                          = self::since( $days );
		list( $from, $to, $prev, $len ) = self::gsc_range( $days );
		$gsc                            = SI_GSC::is_connected();
		if ( $gsc && ! empty( $_GET['improve'] ) ) {
			self::seo_improve_page( $from, $to );
			return;
		}

		$waiting = SI_AI_Changes::count_pending();
		$nav     = array();
		if ( $waiting ) {
			/* translators: %d: number of changes */
			$nav['si-ai-review'] = sprintf( __( 'Changes from AI (%d)', 'store-insights' ), $waiting );
		}
		$nav += array(
			'si-kw-summary' => __( 'Summary', 'store-insights' ),
			'si-kw-table'   => __( 'Keywords', 'store-insights' ),
			'si-kw-movers'  => __( 'Rising and falling', 'store-insights' ),
			'si-kw-improve' => __( 'Improve pages', 'store-insights' ),
			'si-kw-ideas'   => __( 'Content ideas', 'store-insights' ),
			'si-kw-entry'   => __( 'Entry pages', 'store-insights' ),
			'si-guide'      => __( 'How to rank higher', 'store-insights' ),
		);
		if ( ! $waiting ) {
			$nav['si-ai-review'] = __( 'Changes from AI', 'store-insights' );
		}
		echo '<nav class="si-subnav" aria-label="' . esc_attr__( 'Sections of the page', 'store-insights' ) . '"><ul>';
		foreach ( $nav as $id => $label ) {
			echo '<li><a href="#' . esc_attr( $id ) . '">' . esc_html( $label ) . '</a></li>';
		}
		echo '</ul></nav>';

		if ( ! $gsc ) {
			echo '<section class="si-panel si-kw-connect"><h2>' . esc_html__( 'Connect Google Search Console', 'store-insights' ) . '</h2><p>' . esc_html__( 'Google does not pass the search words with the visit. Search Console is the only place that shows which words people find you by, how many clicks each brings and your position. Without it this page shows only what people search for on your site.', 'store-insights' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( self::url( array( 'tab' => 'settings', 'section' => 'search' ) ) ) . '">' . esc_html__( 'Connect Google Search Console', 'store-insights' ) . '</a></p></section>';
		} else {
			self::seo_summary( $from, $to, $prev, $len );
			self::seo_keyword_table( $from, $to, $prev );
			self::seo_movers( $from, $to, $prev );
			self::seo_improve_list( $from, $to );
		}
		self::seo_ideas( $from, $to, $since, $gsc );

		echo '<section id="si-kw-entry" class="si-kw-section">';
		self::keyword_reports( $since, false );
		echo '</section>';

		self::seo_guide( $since, $days );
		self::ai_review();
	}

	/* ---------- Summary ---------- */

	private static function seo_summary( $from, $to, $prev, $len ) {
		$cur = SI_SEO::totals( $from, $to );
		$old = SI_SEO::totals( $prev, $from );
		$pos      = '—';
		$pos_note = '';
		if ( null !== $cur['pos'] ) {
			$pos = number_format_i18n( $cur['pos'], 1 );
			if ( null !== $old['pos'] && abs( $cur['pos'] - $old['pos'] ) >= 0.1 ) {
				$diff     = number_format_i18n( abs( $cur['pos'] - $old['pos'] ), 1 );
				/* translators: %s: number of positions */
				$pos_note = $cur['pos'] < $old['pos'] ? sprintf( __( '%s places higher than before', 'store-insights' ), $diff ) : sprintf( __( '%s places lower than before', 'store-insights' ), $diff );
			}
		}
		$brand_share = $cur['clicks'] ? round( $cur['brand'] / $cur['clicks'] * 100 ) : 0;
		$status      = get_option( 'si_gsc_status', array() );

		echo '<section id="si-kw-summary" class="si-kw-section"><div class="si-kw-head"><h2>' . esc_html__( 'Google search in numbers', 'store-insights' ) . '</h2>';
		/* translators: 1: number of days, 2: “updated … ago” */
		echo '<p class="si-muted">' . esc_html( sprintf( __( 'Last %1$d days compared with the %1$d days before.', 'store-insights' ), $len ) ) . ' ' . esc_html__( 'Google publishes the data with a 2–3 day delay.', 'store-insights' );
		if ( ! empty( $status['time'] ) ) {
			/* translators: %s: time ago */
			echo ' ' . esc_html( sprintf( __( 'Updated %s ago.', 'store-insights' ), human_time_diff( $status['time'] ) ) );
		}
		echo '</p></div>';

		$cards = array(
			array( __( 'Clicks from Google', 'store-insights' ), self::n( $cur['clicks'] ), '', self::delta( $cur['clicks'], $old['clicks'] ), null, __( 'Visits that came from the Google results.', 'store-insights' ) ),
			array( __( 'Impressions', 'store-insights' ), self::n( $cur['impressions'] ), '', self::delta( $cur['impressions'], $old['impressions'] ), null, __( 'How many times your site appeared in the results.', 'store-insights' ) ),
			array( 'CTR', number_format_i18n( $cur['ctr'], 1 ) . '%', '', null, null, __( 'Share of impressions that became clicks.', 'store-insights' ) ),
			array( __( 'Average position', 'store-insights' ), $pos, $pos_note, null, null, __( 'Lower is better. 1–10 is the first page.', 'store-insights' ) ),
		);
		if ( SI_SEO::brand_terms() ) {
			/* translators: %d: percentage */
			$cards[] = array( __( 'Searches with the brand', 'store-insights' ), $brand_share . '%', sprintf( __( '%d%% from new people', 'store-insights' ), 100 - $brand_share ), null, null, __( 'Clicks from searches that contain your brand (people who already know you). The rest are people who found you by a product or topic.', 'store-insights' ) );
		}
		self::cards( $cards );

		$d = SI_SEO::daily( $from, $to );
		if ( array_sum( $d['impressions'] ) > 0 ) {
			$chart = array(
				'labels'   => $d['labels'],
				'currency' => '',
				'series'   => array(
					array( 'key' => 'clicks', 'label' => __( 'Clicks', 'store-insights' ), 'values' => $d['clicks'], 'color' => '#d92b21', 'total' => self::n( array_sum( $d['clicks'] ) ) ),
					array( 'key' => 'impressions', 'label' => __( 'Impressions', 'store-insights' ), 'values' => $d['impressions'], 'color' => '#2f6fb3', 'total' => self::n( array_sum( $d['impressions'] ) ) ),
				),
			);
			echo '<div class="si-panel si-chart-panel"><div class="si-area" data-chart="' . esc_attr( wp_json_encode( $chart ) ) . '"></div></div>';
		}
		echo '</section>';
	}

	/* ---------- Keyword table ---------- */

	private static function seo_keyword_table( $from, $to, $prev ) {
		$data = SI_SEO::keywords( $from, $to, $prev );
		echo '<section id="si-kw-table" class="si-kw-section"><div class="si-kw-head"><h2>' . esc_html__( 'Keywords', 'store-insights' ) . '</h2>';
		echo '<p class="si-muted">' . esc_html__( 'The words people searched for when your site appeared in Google. Positions up to 3 are green, up to 10 (first page) blue.', 'store-insights' ) . '</p></div>';
		if ( self::cc_codes() ) {
			echo '<p class="si-note">' . esc_html__( 'The country filter does not apply here – Search Console data is for all countries.', 'store-insights' ) . '</p>';
		}
		if ( ! $data['rows'] ) {
			echo '<div class="si-panel"><p class="si-muted">' . esc_html__( 'No data yet – the first download happens a few minutes after connecting.', 'store-insights' ) . '</p></div></section>';
			return;
		}
		echo '<div class="si-kw-tools"><label class="si-kw-search"><span class="screen-reader-text">' . esc_html__( 'Filter keywords', 'store-insights' ) . '</span><input type="search" class="si-kw-filter" placeholder="' . esc_attr__( 'Filter keywords…', 'store-insights' ) . '"></label>';
		if ( SI_SEO::brand_terms() ) {
			echo '<label class="si-kw-check"><input type="checkbox" class="si-kw-nobrand"> ' . esc_html__( 'Hide searches with the brand', 'store-insights' ) . '</label>';
		}
		echo '<span class="si-muted si-kw-count" aria-live="polite"></span></div>';

		echo '<div class="si-table-wrap"><table class="widefat striped si-table si-kw-table"><thead><tr>';
		foreach ( array( __( 'Keyword', 'store-insights' ), __( 'Clicks', 'store-insights' ), __( 'Change', 'store-insights' ), __( 'Impressions', 'store-insights' ), 'CTR', __( 'Position', 'store-insights' ), __( 'Page', 'store-insights' ) ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $data['rows'] as $r ) {
			$ctr = $r->i ? $r->c / $r->i * 100 : 0;
			if ( null === $r->prev_c ) {
				$chg = '<span class="si-new-tag">' . esc_html__( 'new', 'store-insights' ) . '</span>';
			} else {
				$diff = (int) $r->c - (int) $r->prev_c;
				$chg  = 0 === $diff ? '<span class="si-muted">0</span>' : '<span class="si-delta ' . ( $diff > 0 ? 'is-up' : 'is-down' ) . '">' . ( $diff > 0 ? '+' : '−' ) . esc_html( self::n( abs( $diff ) ) ) . '</span>';
			}
			printf(
				'<tr data-q="%s" data-brand="%d"><td><strong>%s</strong>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s%%</td><td><span class="si-pos %s">%s</span></td><td>%s</td></tr>',
				esc_attr( mb_strtolower( $r->query ) ),
				$r->brand ? 1 : 0,
				esc_html( $r->query ),
				$r->brand ? ' <span class="si-tag">' . esc_html__( 'brand', 'store-insights' ) . '</span>' : '',
				esc_html( self::n( $r->c ) ),
				$chg, // phpcs:ignore
				esc_html( self::n( $r->i ) ),
				esc_html( number_format_i18n( $ctr, 1 ) ),
				esc_attr( $r->pos <= 3 ? 'is-top' : ( $r->pos <= 10 ? 'is-first' : '' ) ),
				esc_html( number_format_i18n( (float) $r->pos, 1 ) ),
				$r->page ? self::page_link( $r->page ) : '—'
			);
		}
		echo '</tbody></table></div><p class="si-kw-empty si-muted" hidden>' . esc_html__( 'No keywords match the filter.', 'store-insights' ) . '</p></section>';
	}

	/* ---------- Rising / falling / new ---------- */

	private static function seo_movers( $from, $to, $prev ) {
		$m = SI_SEO::movers( $from, $to, $prev );
		echo '<section id="si-kw-movers" class="si-kw-section"><div class="si-kw-head"><h2>' . esc_html__( 'Rising and falling', 'store-insights' ) . '</h2>';
		echo '<p class="si-muted">' . esc_html__( 'Change in clicks compared with the previous period. Falling words often mean a competitor has overtaken you or the page has changed – check them first.', 'store-insights' ) . '</p></div><div class="si-movers">';
		$col = function ( $title, $cls, $rows, $render, $empty ) {
			echo '<div class="si-panel si-mover ' . esc_attr( $cls ) . '"><h3>' . esc_html( $title ) . '</h3>';
			if ( ! $rows ) {
				echo '<p class="si-muted">' . esc_html( $empty ) . '</p></div>';
				return;
			}
			echo '<ol>';
			foreach ( $rows as $r ) {
				echo '<li>' . $render( $r ) . '</li>'; // phpcs:ignore
			}
			echo '</ol></div>';
		};
		$col( __( 'Rising', 'store-insights' ), 'is-up', $m['up'], function ( $r ) {
			return '<span class="si-mover-q">' . esc_html( $r['query'] ) . '</span><span class="si-delta is-up">+' . esc_html( self::n( $r['delta'] ) ) . '</span>';
		}, __( 'No keywords with more clicks yet.', 'store-insights' ) );
		$col( __( 'Falling', 'store-insights' ), 'is-down', $m['down'], function ( $r ) {
			return '<span class="si-mover-q">' . esc_html( $r['query'] ) . '</span><span class="si-delta is-down">−' . esc_html( self::n( abs( $r['delta'] ) ) ) . '</span>';
		}, __( 'Nothing is falling – good.', 'store-insights' ) );
		$col( __( 'New keywords', 'store-insights' ), 'is-new', $m['new'], function ( $r ) {
			/* translators: %s: number of impressions */
			return '<span class="si-mover-q">' . esc_html( $r['query'] ) . '</span><span class="si-muted">' . esc_html( sprintf( __( '%s impr.', 'store-insights' ), self::n( $r['i'] ) ) ) . '</span>';
		}, __( 'No new keywords in this period.', 'store-insights' ) );
		echo '</div></section>';
	}

	/* ---------- Content ideas ---------- */

	private static function idea_types() {
		return array(
			'question' => array( __( 'Article with an answer', 'store-insights' ), __( 'People ask a question. A page that answers it clearly and links to the right products gets visits and sales.', 'store-insights' ) ),
			'compare'  => array( __( 'Comparison', 'store-insights' ), __( 'People compare options. A clear comparison table with a recommendation helps them choose – and buy from you.', 'store-insights' ) ),
			'best'     => array( __( 'Buyer’s guide', 'store-insights' ), __( 'People look for the best option. A guide with your top products and why they fit attracts buyers.', 'store-insights' ) ),
			'howto'    => array( __( 'Settings and tips', 'store-insights' ), __( 'People look for settings or a solution to a problem. A practical guide makes you the expert they buy from.', 'store-insights' ) ),
			'gap'      => array( __( 'New page', 'store-insights' ), __( 'Google shows you for these words but far down – you have no page about the topic. A category or article would rank much higher.', 'store-insights' ) ),
			'missing'  => array( __( 'Missing product or synonym', 'store-insights' ), __( 'People search for this on your site and find nothing. Add the product, or put the word (or another spelling) in a related product.', 'store-insights' ) ),
		);
	}

	private static function seo_ideas( $from, $to, $since, $gsc ) {
		$ideas  = SI_SEO::content_ideas( $from, $to, gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS ) );
		$types  = self::idea_types();
		$drafts = (array) get_option( 'si_seo_drafts', array() );

		echo '<section id="si-kw-ideas" class="si-kw-section"><div class="si-kw-head"><h2>' . esc_html__( 'Content ideas', 'store-insights' ) . '</h2>';
		echo '<p class="si-muted">' . esc_html__( 'Topics from real searches – in Google and on your site – grouped by what people want. Each article or page about them brings new visitors who do not know the shop yet. Start from the top: they have the most searches.', 'store-insights' ) . '</p></div>';
		if ( ! $ideas ) {
			echo '<div class="si-panel"><p class="si-muted">' . ( $gsc ? esc_html__( 'No ideas yet – they appear when there are enough searches (questions, comparisons, words without a good page).', 'store-insights' ) : esc_html__( 'Connect Google Search Console for ideas from Google searches. Until then ideas come only from searches on your site that found nothing.', 'store-insights' ) ) . '</p></div></section>';
			return;
		}
		echo '<div class="si-ideas">';
		foreach ( $ideas as $idea ) {
			$type  = $types[ $idea['type'] ] ?? $types['gap'];
			$key   = md5( $idea['title'] );
			$draft = isset( $drafts[ $key ] ) && get_post_status( (int) $drafts[ $key ] ) ? (int) $drafts[ $key ] : 0;
			echo '<article class="si-panel si-idea si-idea-' . esc_attr( $idea['type'] ) . '">';
			echo '<header><span class="si-idea-type" title="' . esc_attr( $type[1] ) . '">' . esc_html( $type[0] ) . '</span><span class="si-idea-meta">';
			if ( $idea['impressions'] ) {
				/* translators: %s: number of impressions in Google */
				echo esc_html( sprintf( __( '%s impressions in Google', 'store-insights' ), self::n( $idea['impressions'] ) ) );
			}
			if ( $idea['searches'] ) {
				/* translators: %s: number of searches on the site */
				echo ( $idea['impressions'] ? ' · ' : '' ) . esc_html( sprintf( __( '%s searches on the site', 'store-insights' ), self::n( $idea['searches'] ) ) );
			}
			echo '</span></header>';
			echo '<h3>' . esc_html( $idea['title'] ) . '</h3>';
			echo '<p class="si-idea-why">' . esc_html( $type[1] ) . '</p>';
			echo '<p class="si-idea-q"><span class="si-muted">' . esc_html__( 'Cover these searches:', 'store-insights' ) . '</span> ';
			foreach ( array_slice( array_keys( $idea['queries'] ), 0, 6 ) as $q ) {
				echo '<span class="si-chip">' . esc_html( $q ) . '</span> ';
			}
			echo '</p><footer>';
			if ( 'missing' === $idea['type'] ) {
				echo '<a class="button" href="' . esc_url( add_query_arg( array( 's' => $idea['main'], 'post_type' => 'product' ), home_url( '/' ) ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Check the search', 'store-insights' ) . '</a> ';
				echo '<a class="button" href="' . esc_url( admin_url( 'post-new.php?post_type=product' ) ) . '">' . esc_html__( 'Add a product', 'store-insights' ) . '</a>';
			} elseif ( $draft ) {
				echo '<a class="button" href="' . esc_url( get_edit_post_link( $draft ) ) . '">' . esc_html__( 'Edit the draft', 'store-insights' ) . '</a> <span class="si-ok">✓ ' . esc_html__( 'Draft created', 'store-insights' ) . '</span>';
			} elseif ( current_user_can( 'edit_posts' ) ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="si_seo_draft">';
				wp_nonce_field( 'si_seo_draft' );
				echo '<input type="hidden" name="title" value="' . esc_attr( $idea['title'] ) . '"><input type="hidden" name="type" value="' . esc_attr( $idea['type'] ) . '">';
				foreach ( array_slice( array_keys( $idea['queries'] ), 0, 8 ) as $q ) {
					echo '<input type="hidden" name="queries[]" value="' . esc_attr( $q ) . '">';
				}
				echo '<button type="submit" class="button button-primary">' . esc_html__( 'Create a draft', 'store-insights' ) . '</button></form>';
			}
			echo '</footer></article>';
		}
		echo '</div></section>';
	}

	/** Creates a draft post with an outline from the idea and opens it in the editor. */
	public static function seo_draft() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_seo_draft' );
		$title   = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
		$type    = sanitize_key( $_POST['type'] ?? '' );
		$queries = array_filter( array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['queries'] ?? array() ) ) );
		if ( '' === $title ) {
			wp_safe_redirect( self::url( array( 'tab' => 'seo' ) ) );
			exit;
		}
		$p   = function ( $text ) {
			return "<!-- wp:paragraph -->\n<p>" . esc_html( $text ) . "</p>\n<!-- /wp:paragraph -->\n\n";
		};
		$h2  = function ( $text ) {
			return "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">" . esc_html( $text ) . "</h2>\n<!-- /wp:heading -->\n\n";
		};
		$body  = $p( __( '[Short answer in 2–3 sentences: what the reader will learn and the main recommendation.]', 'store-insights' ) );
		if ( 'compare' === $type ) {
			$body .= $h2( __( 'Comparison at a glance', 'store-insights' ) ) . $p( __( '[A table: strength, temperature, ease of printing, price, best for.]', 'store-insights' ) );
		}
		foreach ( array_slice( $queries, 0, 6 ) as $q ) {
			$body .= $h2( SI_SEO::nice_phrase( $q ) ) . $p( __( '[Answer this search in plain words, with an example from practice.]', 'store-insights' ) );
		}
		$body .= $h2( __( 'Suitable products', 'store-insights' ) ) . $p( __( '[Link to the products and categories from the shop that fit the topic.]', 'store-insights' ) );
		$body .= $p( __( 'Searches to cover:', 'store-insights' ) . ' ' . implode( ', ', $queries ) );

		$id = wp_insert_post( array(
			'post_title'   => $title,
			'post_content' => $body,
			'post_status'  => 'draft',
			'post_type'    => 'post',
		), true );
		if ( is_wp_error( $id ) ) {
			wp_die( esc_html( $id->get_error_message() ) );
		}
		update_post_meta( $id, '_si_idea_queries', $queries );
		$drafts                 = (array) get_option( 'si_seo_drafts', array() );
		$drafts[ md5( $title ) ] = $id;
		update_option( 'si_seo_drafts', $drafts, false );
		wp_safe_redirect( get_edit_post_link( $id, 'raw' ) );
		exit;
	}
	/* ---------- Improve pages (positions 4–20) ---------- */

	private static function seo_improve_list( $from, $to ) {
		list( $f28 ) = self::gsc_range( 28 );
		$from        = min( $from, $f28 ); // at least 4 weeks, so the positions are stable
		$rows        = SI_SEO_Page::opportunities( $from, $to );
		echo '<section id="si-kw-improve" class="si-kw-section"><div class="si-kw-head"><h2>' . esc_html__( 'Improve pages that are close to the top', 'store-insights' ) . '</h2>';
		echo '<p class="si-muted">' . esc_html__( 'Pages shown in Google at positions 4–20 – close to the top, but most clicks go to the first three results. Sorted by the clicks they would win at position 3. “Improve” checks the page and shows exactly what to change.', 'store-insights' ) . '</p></div>';
		$out = array();
		foreach ( $rows as $r ) {
			$m     = $r['main'];
			$label = SI_SEO_Page::resolve( $r['page'] )[3];
			$out[] = array(
				'<strong>' . esc_html( $label ) . '</strong><br><span class="si-path">' . esc_html( $r['page'] ) . '</span>',
				'<strong>' . esc_html( $m['query'] ) . '</strong>' . ( $r['queries'] > 1 ? '<br><span class="si-muted">' . esc_html( sprintf( /* translators: %d: number */ __( '+ %d more keywords', 'store-insights' ), $r['queries'] - 1 ) ) . '</span>' : '' ),
				'<span class="si-pos' . ( $m['pos'] <= 10 ? ' is-first' : '' ) . '">' . esc_html( number_format_i18n( $m['pos'], 1 ) ) . '</span>',
				esc_html( self::n( $r['impr'] ) ),
				'<strong class="si-gain">+' . esc_html( self::n( round( $r['gain'] ) ) ) . '</strong>',
				'<a class="button button-primary" href="' . esc_url( self::url( array( 'tab' => 'seo', 'improve' => $r['page'], 'kw' => $m['query'] ) ) ) . '">' . esc_html__( 'Improve', 'store-insights' ) . ' →</a>',
			);
		}
		self::table( array( __( 'Page', 'store-insights' ), __( 'Main keyword', 'store-insights' ), __( 'Position', 'store-insights' ), __( 'Impressions', 'store-insights' ), __( 'Clicks to win', 'store-insights' ), '' ), $out, __( 'No pages at positions 4–20 with enough impressions yet.', 'store-insights' ) );
		echo '<p class="si-muted">' . esc_html__( '“Clicks to win” – estimate for 4 weeks if the page reaches position 3 for its keywords.', 'store-insights' ) . '</p></section>';
	}

	private static function seo_improve_page( $from, $to ) {
		list( $f28 ) = self::gsc_range( 28 );
		$from        = min( $from, $f28 );
		$path        = '/' . ltrim( sanitize_text_field( wp_unslash( $_GET['improve'] ) ), '/' );
		$queries     = SI_SEO_Page::page_queries( $path, $from, $to );
		$kw          = isset( $_GET['kw'] ) ? sanitize_text_field( wp_unslash( $_GET['kw'] ) ) : '';
		if ( '' === $kw && $queries ) {
			$kw = $queries[0]->query;
		}
		$cur = null;
		foreach ( $queries as $q ) {
			if ( $q->query === $kw ) {
				$cur = $q;
			}
		}
		$pos   = $cur ? (float) $cur->pos : 0;
		$ctr   = $cur && $cur->i ? $cur->c / $cur->i * 100 : 0;
		$ckey  = 'si_seo_audit_' . md5( $path . '|' . $kw );
		$audit = isset( $_GET['recheck'] ) ? false : get_transient( $ckey );
		if ( ! is_array( $audit ) ) {
			$audit = SI_SEO_Page::audit( $path, $kw, $pos, $ctr );
			set_transient( $ckey, $audit, 10 * MINUTE_IN_SECONDS );
		}
		$back = self::url( array( 'tab' => 'seo' ) ) . '#si-kw-improve';
		echo '<p class="si-back"><a href="' . esc_url( $back ) . '">&larr; ' . esc_html__( 'All pages', 'store-insights' ) . '</a></p>';
		echo '<div class="si-imp-head"><div><h2>' . esc_html( $audit['name'] ) . '</h2><p><a class="si-path" href="' . esc_url( home_url( $path ) ) . '" target="_blank" rel="noopener">' . esc_html( $path ) . '</a>' . ( $audit['edit'] ? ' · <a href="' . esc_url( $audit['edit'] ) . '">' . esc_html__( 'Edit the page', 'store-insights' ) . '</a>' : '' ) . '</p>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="si-imp-kw"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="seo"><input type="hidden" name="improve" value="' . esc_attr( $path ) . '"><label>' . esc_html__( 'Keyword', 'store-insights' ) . ' <select name="kw" onchange="this.form.submit()">';
		foreach ( $queries as $q ) {
			echo '<option value="' . esc_attr( $q->query ) . '"' . selected( $q->query, $kw, false ) . '>' . esc_html( $q->query ) . ' – ' . esc_html( sprintf( /* translators: 1: position, 2: impressions */ __( 'pos. %1$s, %2$s impr.', 'store-insights' ), number_format_i18n( (float) $q->pos, 1 ), self::n( $q->i ) ) ) . '</option>';
		}
		echo '</select></label></form></div>';
		$cls = $audit['score'] >= 80 ? 'is-good' : ( $audit['score'] >= 55 ? 'is-mid' : 'is-low' );
		echo '<div class="si-score-ring ' . esc_attr( $cls ) . '" style="--p:' . (int) $audit['score'] . '"><b>' . (int) $audit['score'] . '</b><span>/100</span></div></div>';
		if ( $cur ) {
			self::cards( array(
				array( __( 'Position', 'store-insights' ), number_format_i18n( $pos, 1 ), $pos <= 3 ? __( 'top 3', 'store-insights' ) : ( $pos <= 10 ? __( 'first page', 'store-insights' ) : __( 'second page', 'store-insights' ) ) ),
				array( __( 'Impressions', 'store-insights' ), self::n( $cur->i ), __( 'last 4 weeks', 'store-insights' ) ),
				array( __( 'Clicks', 'store-insights' ), self::n( $cur->c ), 'CTR ' . number_format_i18n( $ctr, 1 ) . '%' ),
				array( __( 'At position 3', 'store-insights' ), '≈ ' . self::n( round( $cur->i * SI_SEO_Page::ctr_at( 3 ) ) ), __( 'clicks', 'store-insights' ) ),
			) );
		}
		if ( 'db' === $audit['source'] ) {
			echo '<p class="si-note">' . esc_html__( 'The server did not allow the plugin to open the page, so it was checked from the database – the title and description of the SEO plugin may differ.', 'store-insights' ) . '</p>';
		}

		// Checklist – problems first.
		$order = array( 'bad' => 0, 'warn' => 1, 'ok' => 2 );
		$chk   = $audit['checks'];
		usort( $chk, function ( $a, $b ) use ( $order ) {
			return $order[ $a['st'] ] <=> $order[ $b['st'] ];
		} );
		echo '<section class="si-kw-section"><div class="si-kw-head"><h2>' . esc_html__( 'What to change', 'store-insights' ) . '</h2><p class="si-muted">' . esc_html__( 'Red first – these help the most. After the changes Google needs a few days to a few weeks to re-rank the page.', 'store-insights' ) . ' <a href="' . esc_url( add_query_arg( 'recheck', 1 ) ) . '">' . esc_html__( 'Check again', 'store-insights' ) . '</a></p></div><ul class="si-checks">';
		foreach ( $chk as $c ) {
			echo '<li class="is-' . esc_attr( $c['st'] ) . '"><span class="si-check-dot" aria-hidden="true"></span><div><strong>' . esc_html( $c['msg'] ) . '</strong>' . ( 'ok' !== $c['st'] && $c['fix'] ? '<br><span>' . esc_html( $c['fix'] ) . '</span>' : '' ) . '</div></li>';
		}
		echo '</ul>';
		$d = $audit['data'];
		echo '<details class="si-panel si-robots"><summary>' . esc_html__( 'What Google sees now', 'store-insights' ) . '</summary><dl class="si-seen"><dt>Title</dt><dd>' . esc_html( $d['title'] ? $d['title'] : '—' ) . '</dd><dt>Meta description</dt><dd>' . esc_html( $d['desc'] ? $d['desc'] : '—' ) . '</dd><dt>H1</dt><dd>' . esc_html( $d['h1'] ? implode( ' | ', $d['h1'] ) : '—' ) . '</dd><dt>H2</dt><dd>' . esc_html( $d['h2'] ? implode( ' | ', array_slice( $d['h2'], 0, 8 ) ) : '—' ) . '</dd></dl></details></section>';

		// Keywords of the page – covered in the text or not.
		$rows = array();
		foreach ( array_slice( $queries, 0, 20 ) as $q ) {
			$in     = SI_SEO_Page::has( $d['title'] . ' ' . $d['desc'] . ' ' . implode( ' ', $d['h1'] ) . ' ' . implode( ' ', $d['h2'] ) . ' ' . $d['text'], $q->query );
			$rows[] = array(
				'<a href="' . esc_url( self::url( array( 'tab' => 'seo', 'improve' => $path, 'kw' => $q->query ) ) ) . '">' . esc_html( $q->query ) . '</a>',
				esc_html( number_format_i18n( (float) $q->pos, 1 ) ),
				esc_html( self::n( $q->i ) ),
				$in ? '<span class="si-ok">✓</span>' : '<span class="si-issue si-issue-warn">' . esc_html__( 'not in the text', 'store-insights' ) . '</span>',
			);
		}
		echo '<section class="si-kw-section"><div class="si-kw-head"><h2>' . esc_html__( 'All keywords of this page', 'store-insights' ) . '</h2><p class="si-muted">' . esc_html__( 'Google already shows the page for these searches. Those marked “not in the text” are the easiest wins – mention them naturally (in a subheading, the text or the questions and answers).', 'store-insights' ) . '</p></div>';
		self::table( array( __( 'Keyword', 'store-insights' ), __( 'Position', 'store-insights' ), __( 'Impressions', 'store-insights' ), __( 'In the page', 'store-insights' ) ), $rows );
		echo '</section>';

		// Internal links.
		$ideas = SI_SEO_Page::link_ideas( $path, $kw, $audit['id'] );
		echo '<section class="si-kw-section"><div class="si-kw-head"><h2>' . esc_html__( 'Add internal links', 'store-insights' ) . '</h2><p class="si-muted">' . esc_html__( 'These pages of your site mention the keyword but do not link here. Open each one and turn the words into a link to this page – one of the fastest ways to move up.', 'store-insights' ) . '</p></div>';
		if ( $ideas ) {
			echo '<ul class="si-links">';
			foreach ( $ideas as $i ) {
				$snip = esc_html( $i['snippet'] );
				$snip = preg_replace( '/(' . preg_quote( esc_html( $kw ), '/' ) . ')/iu', '<mark>$1</mark>', $snip );
				echo '<li><a href="' . esc_url( $i['edit'] ) . '"><strong>' . esc_html( $i['title'] ) . '</strong></a> <span class="si-tag">' . esc_html( $i['type'] ) . '</span><br><span class="si-muted">' . $snip . '</span></li>'; // phpcs:ignore – escaped above
			}
			echo '</ul>';
		} else {
			echo '<div class="si-panel"><p class="si-muted">' . esc_html__( 'No pages mention this keyword without linking here. An article that answers a question about it, linking to this page, would help.', 'store-insights' ) . '</p></div>';
		}
		echo '</section>';

		// AI brief.
		$res    = get_transient( 'si_seo_reply_' . get_current_user_id() );
		$plugin = SI_SEO_Page::seo_plugin();
		echo '<section class="si-kw-section" id="si-brief"><div class="si-kw-head"><h2>' . esc_html__( 'Improve it with AI', 'store-insights' ) . '</h2><p class="si-muted">' . esc_html__( 'Download the brief – the page as it is now, its Google searches and the problems found – give it to ChatGPT, Claude or Gemini with “fill it in” and upload the reply.', 'store-insights' ) . '</p></div>';
		if ( is_array( $res ) && $res['path'] === $path ) {
			delete_transient( 'si_seo_reply_' . get_current_user_id() );
			echo '<div class="si-panel si-brief-res"><h3>' . esc_html__( 'Suggestions from the AI', 'store-insights' ) . '</h3>';
			if ( $res['done'] ) {
				echo '<p class="si-ok">✓ ' . esc_html( implode( ' · ', array_map( function ( $x ) {
					return 'faq' === $x ? __( 'questions and answers added', 'store-insights' ) : __( 'SEO title and meta description saved', 'store-insights' );
				}, $res['done'] ) ) ) . '</p>';
			}
			$copy = function ( $label, $text ) {
				if ( '' === trim( $text ) ) {
					return;
				}
				echo '<div class="si-copy"><div class="si-copy-h"><strong>' . esc_html( $label ) . '</strong><button type="button" class="button button-small" onclick="navigator.clipboard&&navigator.clipboard.writeText(this.closest(\'.si-copy\').querySelector(\'pre\').textContent);this.textContent=\'✓\'">' . esc_html__( 'Copy', 'store-insights' ) . '</button></div><pre>' . esc_html( $text ) . '</pre></div>';
			};
			$copy( 'Title (' . mb_strlen( $res['title'] ) . ')', $res['title'] );
			$copy( 'Meta description (' . mb_strlen( $res['meta_description'] ) . ')', $res['meta_description'] );
			$copy( 'H1', $res['h1'] );
			$copy( __( 'Intro (first paragraph)', 'store-insights' ), $res['intro'] );
			$copy( __( 'Subheadings (H2)', 'store-insights' ), implode( "\n", $res['subheadings'] ) );
			$copy( __( 'Topics to add', 'store-insights' ), implode( "\n", $res['missing_topics'] ) );
			echo '</div>';
		}
		echo '<div class="si-brief-actions"><a class="button" href="' . esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'si_seo_brief', 'path' => $path, 'kw' => $kw ), admin_url( 'admin-post.php' ) ), 'si_seo_brief' ) ) . '"><span class="dashicons dashicons-download" aria-hidden="true"></span> ' . esc_html__( 'Download the AI brief (JSON)', 'store-insights' ) . '</a>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="si_seo_brief_upload"><input type="hidden" name="path" value="' . esc_attr( $path ) . '"><input type="hidden" name="kw" value="' . esc_attr( $kw ) . '">';
		wp_nonce_field( 'si_seo_brief_upload' );
		echo '<input type="file" name="si_brief_file" accept=".json,.txt,application/json,text/plain" required> ';
		if ( $plugin && $audit['id'] ) {
			/* translators: %s: SEO plugin */
			echo '<label><input type="checkbox" name="apply[]" value="meta" checked> ' . esc_html( sprintf( __( 'Save the SEO title and meta description (%s)', 'store-insights' ), array( 'yoast' => 'Yoast', 'rankmath' => 'Rank Math', 'seopress' => 'SEOPress' )[ $plugin ] ) ) . '</label> ';
		}
		if ( in_array( $audit['type'], array( 'product', 'term' ), true ) ) {
			echo '<label><input type="checkbox" name="apply[]" value="faq" checked> ' . esc_html__( 'Add the questions and answers', 'store-insights' ) . '</label> ';
		}
		echo '<button type="submit" class="button button-primary"><span class="dashicons dashicons-upload" aria-hidden="true"></span> ' . esc_html__( 'Upload the reply', 'store-insights' ) . '</button></form></div>';
		if ( ! $plugin ) {
			echo '<p class="si-muted">' . esc_html__( 'No supported SEO plugin (Yoast, Rank Math, SEOPress) was found – copy the title and description into your SEO settings by hand.', 'store-insights' ) . '</p>';
		}
		echo '</section>';
	}

	public static function seo_brief() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_seo_brief' );
		list( $from, $to ) = self::gsc_range( 28 );
		$path    = '/' . ltrim( sanitize_text_field( wp_unslash( $_GET['path'] ?? '/' ) ), '/' );
		$kw      = sanitize_text_field( wp_unslash( $_GET['kw'] ?? '' ) );
		$queries = SI_SEO_Page::page_queries( $path, $from, $to );
		$audit   = get_transient( 'si_seo_audit_' . md5( $path . '|' . $kw ) );
		if ( ! is_array( $audit ) ) {
			$audit = SI_SEO_Page::audit( $path, $kw );
		}
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="seo-brief-' . sanitize_file_name( trim( str_replace( '/', '-', rawurldecode( $path ) ), '-' ) ? trim( preg_replace( '/[^A-Za-z0-9-]+/', '-', $path ), '-' ) : 'home' ) . '.json"' );
		echo wp_json_encode( SI_SEO_Page::brief( $path, $kw, $audit, $queries ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore
		exit;
	}

	public static function seo_brief_upload() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_seo_brief_upload' );
		$path = '/' . ltrim( sanitize_text_field( wp_unslash( $_POST['path'] ?? '/' ) ), '/' );
		$kw   = sanitize_text_field( wp_unslash( $_POST['kw'] ?? '' ) );
		$f    = $_FILES['si_brief_file'] ?? null; // phpcs:ignore
		$back = self::url( array( 'tab' => 'seo', 'improve' => $path, 'kw' => $kw ) ) . '#si-brief';
		if ( ! $f || UPLOAD_ERR_OK !== (int) $f['error'] || ! is_uploaded_file( $f['tmp_name'] ) || $f['size'] > 2 * MB_IN_BYTES ) {
			wp_safe_redirect( $back );
			exit;
		}
		$res = SI_SEO_Page::read_reply( file_get_contents( $f['tmp_name'] ) ); // phpcs:ignore
		if ( is_wp_error( $res ) ) {
			wp_die( esc_html( $res->get_error_message() ), '', array( 'back_link' => true ) );
		}
		list( $type, $id ) = SI_SEO_Page::resolve( $path );
		$what        = array_map( 'sanitize_key', (array) ( $_POST['apply'] ?? array() ) );
		$res['done'] = SI_SEO_Page::apply( $type, $id, $res, $what );
		$res['path'] = $path;
		delete_transient( 'si_seo_audit_' . md5( $path . '|' . $kw ) );
		set_transient( 'si_seo_reply_' . get_current_user_id(), $res, 30 * MINUTE_IN_SECONDS );
		wp_safe_redirect( $back );
		exit;
	}
}
