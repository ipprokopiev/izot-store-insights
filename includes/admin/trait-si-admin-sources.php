<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – “Sources” and “Keywords” tabs, Search Console reports and SEO tips.
 * Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_Sources {

	private static function source_rows( $since, $limit, $with_visitors = true ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['sessions']} WHERE " . self::fc() . "started_at >= %s", $since ) );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT source, medium, COUNT(*) sessions, COUNT(DISTINCT visitor_id) visitors
			 FROM {$t['sessions']} WHERE " . self::fc() . "started_at >= %s
			 GROUP BY source, medium ORDER BY sessions DESC LIMIT %d",
			$since,
			$limit
		) );
		$out = array();
		foreach ( $rows as $r ) {
			$share = $total ? round( $r->sessions / $total * 100 ) : 0;
			$row   = array(
				esc_html( '(direct)' === $r->source ? __( 'Direct', 'store-insights' ) : $r->source ),
				esc_html( self::medium_label( $r->medium ) ),
				self::n( $r->sessions ) . ' <span class="si-muted">(' . $share . '%)</span>',
			);
			if ( $with_visitors ) {
				$row[] = self::n( $r->visitors );
			}
			$out[] = $row;
		}
		return $out;
	}

	/** Хоризонтални ленти за топ източниците. */
	private static function source_bars( $since ) {
		global $wpdb;
		$t    = SI_Install::tables();
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT source, medium, COUNT(*) c FROM {$t['sessions']} WHERE " . self::fc() . "started_at >= %s GROUP BY source, medium ORDER BY c DESC LIMIT 8",
			$since
		) );
		$max = $rows ? max( 1, (int) $rows[0]->c ) : 1;
		echo __( '<div class="si-panel"><h3 class="si-panel-title">Top sources</h3>', 'store-insights' );
		if ( ! $rows ) {
			echo __( '<p class="si-muted">No data for the period.</p>', 'store-insights' );
		}
		echo '<ul class="si-bars">';
		foreach ( $rows as $r ) {
			printf(
				'<li><span class="si-bars-label">%s <span class="si-muted">%s</span></span><span class="si-bars-track"><span style="width:%s%%"></span></span><span class="si-bars-num">%s</span></li>',
				esc_html( '(direct)' === $r->source ? __( 'Direct', 'store-insights' ) : $r->source ),
				esc_html( self::medium_label( $r->medium ) ),
				esc_attr( round( $r->c / $max * 100, 1 ) ),
				esc_html( self::n( $r->c ) )
			);
		}
		echo '</ul></div>';
	}

	private static function keyword_reports( $since, $with_gsc = true ) {
		global $wpdb;
		$t   = SI_Install::tables();
		$day = gmdate( 'Y-m-d', self::gmt_ts( $since ) );

		if ( $with_gsc ) {
		echo __( '<h2>Google keywords</h2>', 'store-insights' );
		if ( ! SI_GSC::is_connected() ) {
			echo __( '<div class="si-callout"><p><strong>Google does not pass the keyword with the visit itself</strong> – this has been the case since 2013 and also applies to Bing, DuckDuckGo and the other major search engines. The only accurate source is Google Search Console. Connect it and you will see here which words people find you by, how many clicks each brings and what position you are in.</p>', 'store-insights' );
			echo '<p><a class="button button-primary" href="' . esc_url( self::url( array( 'tab' => 'settings', 'section' => 'search' ) ) ) . __( '">Connect Google Search Console</a></p></div>', 'store-insights' );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT query, SUM(clicks) c, SUM(impressions) i, SUM(position * impressions) / NULLIF(SUM(impressions), 0) pos
				 FROM {$t['keywords']} WHERE day >= %s GROUP BY query ORDER BY c DESC, i DESC LIMIT 50",
				$day
			) );
			$top_page = array();
			if ( $rows ) {
				$qs = wp_list_pluck( $rows, 'query' );
				$ph = implode( ',', array_fill( 0, count( $qs ), '%s' ) );
				foreach ( $wpdb->get_results( $wpdb->prepare(
					"SELECT query, page, SUM(clicks) c FROM {$t['keywords']} WHERE day >= %s AND query IN ($ph) GROUP BY query, page ORDER BY c ASC",
					array_merge( array( $day ), $qs )
				) ) as $r ) {
					$top_page[ $r->query ] = $r->page; // последният (с най-много кликове) печели
				}
			}
			$out = array();
			foreach ( $rows as $r ) {
				$ctr   = $r->i ? $r->c / $r->i * 100 : 0;
				$page  = isset( $top_page[ $r->query ] ) ? $top_page[ $r->query ] : '';
				$out[] = array(
					'<strong>' . esc_html( $r->query ) . '</strong>',
					self::n( $r->c ),
					self::n( $r->i ),
					esc_html( number_format_i18n( $ctr, 1 ) ) . '%',
					'<span class="si-pos ' . ( $r->pos <= 3 ? 'is-top' : ( $r->pos <= 10 ? 'is-first' : '' ) ) . '">' . esc_html( number_format_i18n( (float) $r->pos, 1 ) ) . '</span>',
					$page ? self::page_link( $page ) : '—',
				);
			}
			$status = get_option( 'si_gsc_status', array() );
			if ( self::cc_codes() ) {
				echo __( '<p class="si-note">The country filter does not apply to this table – the data comes from Google Search Console for all countries.</p>', 'store-insights' );
			}
			echo __( '<p class="si-muted">Data from Google Search Console', 'store-insights' ) . ( ! empty( $status['time'] ) ? __( ', updated ', 'store-insights' ) . esc_html( human_time_diff( $status['time'] ) ) . __( ' ago', 'store-insights' ) : '' ) . __( '. Google publishes the data with a 2–3 day delay. Positions up to 3 are green, up to 10 (first page) blue.</p>', 'store-insights' );
			self::table( array( __( 'Keyword', 'store-insights' ), __( 'Clicks', 'store-insights' ), __( 'Impressions', 'store-insights' ), 'CTR', __( 'Position', 'store-insights' ), __( 'Page', 'store-insights' ) ), $out, __( 'No data yet – the first download happens a few minutes after connecting.', 'store-insights' ) );
		}
		} // $with_gsc

		// Входни страници от търсачки + какво носят + вероятните думи.
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT s.landing_page, COUNT(DISTINCT s.session_id) sess,
			        COUNT(DISTINCT CASE WHEN c.status IN ('converted','recovered') THEN c.id END) orders,
			        SUM(CASE WHEN c.status IN ('converted','recovered') THEN c.order_total ELSE 0 END) revenue
			 FROM {$t['sessions']} s LEFT JOIN {$t['carts']} c ON c.session_id = s.session_id
			 WHERE " . self::fc( 's.' ) . "s.started_at >= %s AND s.medium = 'organic'
			 GROUP BY s.landing_page ORDER BY sess DESC LIMIT 20",
			$since
		) );
		$out = array();
		foreach ( $rows as $r ) {
			$kws   = SI_GSC::probable_keywords( $r->landing_page, 5 );
			$out[] = array(
				self::page_link( $r->landing_page ),
				$kws ? esc_html( implode( ', ', $kws ) ) : '<span class="si-muted">—</span>',
				self::n( $r->sess ),
				self::n( $r->orders ),
				wc_price( $r->revenue ),
			);
		}
		echo __( '<h2>Pages people enter from search engines</h2>', 'store-insights' );
		self::table( array( __( 'Landing page', 'store-insights' ), __( 'Main keywords', 'store-insights' ), __( 'Visits', 'store-insights' ), __( 'Orders', 'store-insights' ), __( 'Revenue', 'store-insights' ) ), $out, __( 'No visits from search engines for the period.', 'store-insights' ) );

		// Точни думи: реклами (utm_term) и търсачки, които още ги подават.
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT s.keyword, s.source, s.medium, COUNT(DISTINCT s.session_id) sess,
			        COUNT(DISTINCT CASE WHEN c.status IN ('converted','recovered') THEN c.id END) orders,
			        SUM(CASE WHEN c.status IN ('converted','recovered') THEN c.order_total ELSE 0 END) revenue
			 FROM {$t['sessions']} s LEFT JOIN {$t['carts']} c ON c.session_id = s.session_id
			 WHERE " . self::fc( 's.' ) . "s.started_at >= %s AND s.keyword <> ''
			 GROUP BY s.keyword, s.source, s.medium ORDER BY sess DESC LIMIT 30",
			$since
		) );
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'<strong>' . esc_html( $r->keyword ) . '</strong>',
				esc_html( $r->source ) . ' <span class="si-muted">' . esc_html( self::medium_label( $r->medium ) ) . '</span>',
				self::n( $r->sess ),
				self::n( $r->orders ),
				wc_price( $r->revenue ),
			);
		}
		echo __( '<h2>Exact keywords from ads</h2><p class="si-muted">From the parameter <code>utm_term</code>. In Google Ads add to the “Tracking template”: <code>{lpurl}?utm_source=google&amp;utm_medium=cpc&amp;utm_campaign={campaignid}&amp;utm_term={keyword}</code></p>', 'store-insights' );
		self::table( array( __( 'Keyword', 'store-insights' ), __( 'Source', 'store-insights' ), __( 'Visits', 'store-insights' ), __( 'Orders', 'store-insights' ), __( 'Revenue', 'store-insights' ) ), $out, __( 'No visits with a keyword in the address yet.', 'store-insights' ) );
	}

	private static function tab_sources( $days ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$since = self::since( $days );

		echo '<div class="si-grid si-grid-split">';
		self::dimension_donut( $since, 'medium', __( 'Channels', 'store-insights' ), array( __CLASS__, 'medium_label' ) );
		self::source_bars( $since );
		echo '</div>';

		echo __( '<p class="si-callout-link">🔎 The Google keywords and the visibility tips are in the tab <a href="', 'store-insights' ) . esc_url( self::url( array( 'tab' => 'seo', 'days' => $days ) ) ) . __( '">Keywords</a>.</p>', 'store-insights' );

		echo __( '<h2>All sources</h2>', 'store-insights' );
		self::table( array( __( 'Source', 'store-insights' ), __( 'Channel', 'store-insights' ), __( 'Visits', 'store-insights' ), __( 'Visitors', 'store-insights' ) ), self::source_rows( $since, 50 ) );

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT source, medium, COUNT(*) carts,
			        SUM(status IN ('converted','recovered')) orders,
			        SUM(CASE WHEN status IN ('converted','recovered') THEN order_total ELSE 0 END) revenue
			 FROM {$t['carts']} WHERE " . self::fc() . "created_at >= %s
			 GROUP BY source, medium ORDER BY revenue DESC, carts DESC LIMIT 30",
			$since
		) );
		$cost   = SI_Profit::configured();
		$profit = $cost ? SI_Profit::by_source( $since, self::fc() ) : array();
		$part   = false;
		$out    = array();
		foreach ( $rows as $r ) {
			$row = array(
				esc_html( '(direct)' === $r->source ? __( 'Direct', 'store-insights' ) : $r->source ),
				esc_html( self::medium_label( $r->medium ) ),
				self::n( $r->carts ),
				self::n( $r->orders ),
				wc_price( $r->revenue ),
			);
			if ( $cost ) {
				$p     = $profit[ $r->source . '|' . $r->medium ] ?? null;
				$part  = $part || ( $p && $p[1] );
				$row[] = $p ? wc_price( $p[0] ) . ( $p[1] ? ' *' : '' ) : '<span class="si-muted">—</span>';
			}
			$out[] = $row;
		}
		echo __( '<h2>Which source brings orders</h2>', 'store-insights' );
		$head = array( __( 'Source', 'store-insights' ), __( 'Channel', 'store-insights' ), __( 'Carts', 'store-insights' ), __( 'Orders', 'store-insights' ), __( 'Revenue', 'store-insights' ) );
		if ( $cost ) {
			$head[] = __( 'Gross profit', 'store-insights' );
		}
		self::table( $head, $out );
		if ( $part ) {
			echo '<p class="si-muted">' . esc_html__( '* Some orders contain products without a cost price – only the products with a known cost are counted. Revenue includes VAT and shipping; profit does not.', 'store-insights' ) . '</p>';
		}

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT campaign, source, COUNT(*) sessions FROM {$t['sessions']}
			 WHERE started_at >= %s AND campaign <> '' GROUP BY campaign, source ORDER BY sessions DESC LIMIT 20",
			$since
		) );
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array( esc_html( $r->campaign ), esc_html( $r->source ), self::n( $r->sessions ) );
		}
		echo __( '<h2>Campaigns (UTM)</h2>', 'store-insights' );
		self::table( array( __( 'Campaign', 'store-insights' ), __( 'Source', 'store-insights' ), __( 'Visits', 'store-insights' ) ), $out, __( 'No visits with utm_campaign for the period.', 'store-insights' ) );

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT referrer, COUNT(*) sessions FROM {$t['sessions']}
			 WHERE started_at >= %s AND referrer <> '' GROUP BY referrer ORDER BY sessions DESC LIMIT 30",
			$since
		) );
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array( '<a href="' . esc_url( $r->referrer ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $r->referrer ) . '</a>', self::n( $r->sessions ) );
		}
		echo __( '<h2>Referring addresses</h2>', 'store-insights' );
		self::table( array( __( 'Address', 'store-insights' ), __( 'Visits', 'store-insights' ) ), $out );
	}

	private static function seo_guide( $since, $days ) {
		$day = gmdate( 'Y-m-d', time() - max( 28, $days ) * DAY_IN_SECONDS ); // насоките гледат поне 28 дни, за да има достатъчно данни
		echo __( '<div id="si-guide" class="si-guide"><h2 class="si-guide-title">How to rank higher in Google</h2>', 'store-insights' );
		echo __( '<p class="si-muted">The tips are calculated from your Search Console data and from the content of your products. Start from the top – the first ones bring the quickest results.</p>', 'store-insights' );

		// 1. Основи
		$basics = SI_SEO::basics();
		$ok     = count( array_filter( array_column( $basics, 1 ) ) );
		echo __( '<div class="si-panel si-guide-block"><h3 class="si-panel-title">1. Basics <span class="si-guide-count">', 'store-insights' ) . (int) $ok . __( ' of ', 'store-insights' ) . count( $basics ) . '</span></h3><ul class="si-checklist">';
		foreach ( $basics as $b ) {
			printf(
				'<li class="%s"><span class="si-check" aria-hidden="true">%s</span><div><strong>%s</strong>%s</div></li>',
				$b[1] ? 'is-ok' : 'is-todo',
				$b[1] ? '&#10003;' : '!',
				esc_html( $b[0] ),
				$b[1] ? '' : '<br><span class="si-muted">' . esc_html( $b[2] ) . '</span>'
			);
		}
		echo '</ul></div>';

		// 2–5. Възможности от Search Console
		if ( ! SI_GSC::is_connected() ) {
			echo __( '<div class="si-panel si-guide-block"><h3 class="si-panel-title">2. Opportunities from Search Console</h3><p>Once you connect <a href="', 'store-insights' ) . esc_url( self::url( array( 'tab' => 'settings', 'section' => 'search' ) ) ) . __( '">Google Search Console</a>, you will see here which words are closest to the top positions, which pages lose clicks and which products Google does not show.</p></div>', 'store-insights' );
		} else {
			$striking = SI_SEO::striking( $day );
			$can      = SI_SEO::cannibal( $day );
			$can_q    = array_flip( wp_list_pluck( $can, 'query' ) );
			echo __( '<div class="si-panel si-guide-block"><h3 class="si-panel-title">2. Almost at the top – the quickest win</h3>', 'store-insights' );
			echo __( '<p class="si-muted">Keywords for which you are in positions 4–20. A small improvement to the page puts them in the top results, where most clicks go.</p>', 'store-insights' );
			$out = array();
			foreach ( $striking as $r ) {
				$todo  = isset( $can_q[ $r->query ] )
					? __( 'Several of your pages compete for this keyword – fix that first (see point 4), then strengthen the main one.', 'store-insights' )
					: ( $r->pos <= 10
					? __( 'Put “', 'store-insights' ) . $r->query . __( '” in the title and in the first paragraph; add a link to the page from the category and from related products.', 'store-insights' )
					: __( 'You are on the second page: expand the description (dimensions, material, use, questions and answers), add photos and internal links.', 'store-insights' ) );
				$out[] = array(
					'<strong>' . esc_html( $r->query ) . '</strong><br><span class="si-muted">' . esc_html( self::page_name( $r->page ) ) . '</span>',
					'<span class="si-pos ' . ( $r->pos <= 10 ? 'is-first' : '' ) . '">' . esc_html( number_format_i18n( (float) $r->pos, 1 ) ) . '</span>',
					self::n( $r->i ),
					self::n( $r->c ),
					'<span class="si-todo">' . esc_html( $todo ) . '</span>',
				);
			}
			self::table( array( __( 'Keyword and page', 'store-insights' ), __( 'Position', 'store-insights' ), __( 'Impressions', 'store-insights' ), _x( 'Clicks', 'short', 'store-insights' ), __( 'What to do', 'store-insights' ) ), $out, __( 'Not enough data yet (at least 20 impressions per keyword are needed).', 'store-insights' ) );
			echo '</div>';

			$low = SI_SEO::low_ctr( $day );
			echo __( '<div class="si-panel si-guide-block"><h3 class="si-panel-title">3. Seen but not clicked</h3>', 'store-insights' );
			echo __( '<p class="si-muted">First page, but clicks are below half of what is usual for the position. People see the result, but it does not attract them.</p>', 'store-insights' );
			$out = array();
			foreach ( $low as $r ) {
				$out[] = array(
					'<strong>' . esc_html( $r->query ) . '</strong><br><span class="si-muted">' . esc_html( self::page_name( $r->page ) ) . '</span>',
					esc_html( number_format_i18n( (float) $r->pos, 1 ) ),
					'<strong class="si-error">' . esc_html( number_format_i18n( $r->ctr * 100, 1 ) ) . __( '%</strong> <span class="si-muted">vs. usual ~', 'store-insights' ) . esc_html( number_format_i18n( $r->exp * 100, 0 ) ) . '%</span>',
					__( '<span class="si-todo">Rewrite the title and meta description: the price, “in stock”, “free delivery over …”, delivery time. Add reviews so that stars appear.</span>', 'store-insights' ),
				);
			}
			self::table( array( __( 'Keyword and page', 'store-insights' ), __( 'Position', 'store-insights' ), 'CTR', __( 'What to do', 'store-insights' ) ), $out, __( 'None – your results get the normal clicks for their position.', 'store-insights' ) );
			echo '</div>';

			echo __( '<div class="si-panel si-guide-block"><h3 class="si-panel-title">4. Your pages compete with each other</h3>', 'store-insights' );
			echo __( '<p class="si-muted">For the same keyword Google shows different pages of yours and does not know which is the main one – so none ranks high.</p>', 'store-insights' );
			$out = array();
			foreach ( $can as $r ) {
				$links = array();
				foreach ( $r->list as $pg ) {
					$links[] = self::page_link( $pg );
				}
				$out[] = array(
					'<strong>' . esc_html( $r->query ) . '</strong>',
					implode( '<br>', $links ),
					__( '<span class="si-todo">Choose one main page (usually the first). Link to it from the others and remove the keyword from their titles.</span>', 'store-insights' ),
				);
			}
			self::table( array( __( 'Keyword', 'store-insights' ), __( 'Pages', 'store-insights' ), __( 'What to do', 'store-insights' ) ), $out, __( 'None – each keyword leads to one page.', 'store-insights' ) );
			echo '</div>';

			$inv = SI_SEO::invisible_products();
			echo __( '<div class="si-panel si-guide-block"><h3 class="si-panel-title">5. Products Google does not show <span class="si-guide-count">', 'store-insights' ) . esc_html( self::n( count( $inv ) ) ) . '</span></h3>';
			if ( $inv ) {
				echo __( '<p class="si-muted">Not a single impression in 28 days. Check them in Search Console → “URL inspection” and press “Request indexing”. Make sure they are in a category, have a unique description and a link from at least one other page.</p><ul class="si-inv">', 'store-insights' );
				foreach ( array_slice( $inv, 0, 20 ) as $p ) {
					echo '<li><a href="' . esc_url( get_edit_post_link( $p->get_id() ) ) . '">' . esc_html( $p->get_name() ) . '</a></li>';
				}
				echo '</ul>' . ( count( $inv ) > 20 ? __( '<p class="si-muted">…and ', 'store-insights' ) . esc_html( self::n( count( $inv ) - 20 ) ) . '</p>' : '' );
			} else {
				echo __( '<p>✓ All checked products appear in Google.</p>', 'store-insights' );
			}
			echo '</div>';
		}

		// 6. Проверка на продуктите
		$audit  = SI_SEO::audit_products( $since );
		$counts = array();
		foreach ( $audit as $a ) {
			foreach ( $a['issues'] as $i ) {
				$key            = preg_replace( '/\s*\(.*\)$/u', '', $i[1] );
				$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
			}
		}
		arsort( $counts );
		echo __( '<div class="si-panel si-guide-block"><h3 class="si-panel-title">6. Product page check</h3>', 'store-insights' );
		echo __( '<p class="si-muted">The most viewed products for the period, plus the newest ones. Sorted from the weakest.</p>', 'store-insights' );
		if ( $counts ) {
			echo '<div class="si-chips si-issue-sum">';
			foreach ( array_slice( $counts, 0, 8, true ) as $k => $n ) {
				echo '<span class="si-chip">' . esc_html( $k ) . ' <span class="si-chip-num">' . (int) $n . '</span></span>';
			}
			echo '</div>';
		}
		$out = array();
		foreach ( $audit as $a ) {
			$p    = $a['product'];
			$tags = array();
			foreach ( $a['issues'] as $i ) {
				$tags[] = '<span class="si-issue si-issue-' . esc_attr( $i[0] ) . '">' . esc_html( $i[1] ) . '</span>';
			}
			$cls   = $a['score'] >= 80 ? 'is-good' : ( $a['score'] >= 55 ? 'is-mid' : 'is-low' );
			$out[] = array(
				'<a href="' . esc_url( get_edit_post_link( $p->get_id() ) ) . '">' . esc_html( $p->get_name() ) . '</a>',
				'<span class="si-nowrap"><span class="si-score ' . $cls . '"><span style="width:' . (int) $a['score'] . '%"></span></span> ' . (int) $a['score'] . '</span>',
				$tags ? implode( ' ', $tags ) : __( '<span class="si-ok">✓ All good</span>', 'store-insights' ),
			);
		}
		self::table( array( __( 'Product', 'store-insights' ), __( 'Score', 'store-insights' ), __( 'What to improve', 'store-insights' ) ), $out, __( 'No published products.', 'store-insights' ) );
		echo '</div>';

		// 7. Как да пишете продуктовите страници
		$tips = array(
			array( __( 'Title by formula', 'store-insights' ), __( 'Brand + product type + key feature + size/colour. E.g. “IZOT ceramic coffee mug, 350 ml, hand-painted”. Write the words the way people search – see the keyword table above.', 'store-insights' ) ),
			array( __( 'A description that answers questions', 'store-insights' ), __( 'At least 150–300 words of your own text: what it is for, what it is made of, dimensions, care, what is in the box. Do not copy the manufacturer’s text – the same text is already on dozens of sites.', 'store-insights' ) ),
			array( __( 'Photos', 'store-insights' ), __( 'At least 3 photos, the main one on a white background. File name and alt text with the product name (“ceramic-mug-350ml.jpg”, alt “Ceramic mug 350 ml”). Photos bring visitors from Google Images.', 'store-insights' ) ),
			array( __( 'GTIN/EAN, brand and stock', 'store-insights' ), __( 'Fill in the barcode (GTIN/EAN) in the product field. Google Shopping and rich results use it to show price and availability directly in search.', 'store-insights' ) ),
			array( __( 'Reviews', 'store-insights' ), __( 'Stars in the results increase clicks. Send a review request a few days after delivery.', 'store-insights' ) ),
			array( __( 'Internal links', 'store-insights' ), __( 'Every product should be in a category and have a link from related products or a blog post. Google discovers and rates pages by the links pointing to them.', 'store-insights' ) ),
			array( __( 'Mobile speed', 'store-insights' ), __( 'Most buyers use a phone. Check the site in PageSpeed Insights and reduce heavy images and plugins.', 'store-insights' ) ),
		);
		echo __( '<div class="si-panel si-guide-block"><h3 class="si-panel-title">7. How to write product pages</h3><div class="si-tips">', 'store-insights' );
		foreach ( $tips as $tp ) {
			echo '<div class="si-tipcard"><strong>' . esc_html( $tp[0] ) . '</strong><p>' . esc_html( $tp[1] ) . '</p></div>';
		}
		echo '</div></div></div>';
	}
}
