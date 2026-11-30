<?php
defined( 'ABSPATH' ) || exit;

/**
 * Насоки за по-добра видимост в Google:
 *  - възможности от данните в Search Console (близо до върха, нисък CTR, конкуриращи се страници, продукти без показвания);
 *  - проверка на продуктовите страници (заглавие, описание, снимки, GTIN, отзиви, категории, мета описание);
 *  - основи на сайта с автоматичен статус.
 */
class SI_SEO {

	/** Ориентировъчен CTR по позиция в органичните резултати (средни стойности; реалният зависи от нишата). */
	const CTR = array( 1 => 0.27, 2 => 0.15, 3 => 0.10, 4 => 0.07, 5 => 0.05, 6 => 0.04, 7 => 0.03, 8 => 0.025, 9 => 0.02, 10 => 0.02 );

	public static function expected_ctr( $pos ) {
		$p = max( 1, min( 10, (int) round( $pos ) ) );
		return self::CTR[ $p ];
	}

	private static function gsc_rows( $sql, $args ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( $sql, $args ) );
	}

	/** Думи на позиция 4–20 с достатъчно показвания: най-бързата печалба. */
	public static function striking( $day, $limit = 15 ) {
		$t = SI_Install::tables();
		return self::gsc_rows(
			"SELECT query, page, SUM(clicks) c, SUM(impressions) i, SUM(position * impressions) / NULLIF(SUM(impressions), 0) pos
			 FROM {$t['keywords']} WHERE day >= %s GROUP BY query, page
			 HAVING pos >= 4 AND pos <= 20 AND i >= 20 ORDER BY i DESC LIMIT %d",
			array( $day, $limit )
		);
	}

	/** На първа страница, но с много по-малко кликове от очакваното за позицията. */
	public static function low_ctr( $day, $limit = 10 ) {
		$t    = SI_Install::tables();
		$rows = self::gsc_rows(
			"SELECT query, page, SUM(clicks) c, SUM(impressions) i, SUM(position * impressions) / NULLIF(SUM(impressions), 0) pos
			 FROM {$t['keywords']} WHERE day >= %s GROUP BY query, page
			 HAVING pos <= 10 AND i >= 50 ORDER BY i DESC LIMIT 200",
			array( $day )
		);
		$out = array();
		foreach ( $rows as $r ) {
			$r->ctr = $r->i ? $r->c / $r->i : 0;
			$r->exp = self::expected_ctr( $r->pos );
			if ( $r->ctr < $r->exp * 0.5 ) {
				$out[] = $r;
			}
		}
		return array_slice( $out, 0, $limit );
	}

	/** Една дума – няколко страници от сайта се конкурират помежду си. */
	public static function cannibal( $day, $limit = 10 ) {
		global $wpdb;
		$t    = SI_Install::tables();
		$rows = self::gsc_rows(
			"SELECT query, COUNT(DISTINCT page) pages, SUM(impressions) i FROM {$t['keywords']} WHERE day >= %s
			 GROUP BY query HAVING pages > 1 AND i >= 30 ORDER BY i DESC LIMIT %d",
			array( $day, $limit )
		);
		foreach ( $rows as $r ) {
			$r->list = $wpdb->get_col( $wpdb->prepare(
				"SELECT page FROM {$t['keywords']} WHERE day >= %s AND query = %s GROUP BY page ORDER BY SUM(impressions) DESC LIMIT 4",
				$day,
				$r->query
			) );
		}
		return $rows;
	}

	/** Публикувани продукти, които изобщо не се показват в Google за последните 28 дни. */
	public static function invisible_products( $limit = 300 ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$pages = array_flip( $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT page FROM {$t['keywords']} WHERE day >= %s",
			gmdate( 'Y-m-d', time() - 28 * DAY_IN_SECONDS )
		) ) );
		if ( ! $pages ) {
			return array();
		}
		$out = array();
		foreach ( wc_get_products( array( 'status' => 'publish', 'visibility' => 'visible', 'limit' => $limit, 'orderby' => 'date', 'order' => 'DESC' ) ) as $p ) {
			$path = SI_GSC::url_to_path( get_permalink( $p->get_id() ) );
			if ( ! isset( $pages[ $path ] ) ) {
				$out[] = $p;
			}
		}
		return $out;
	}

	/* ---------- Проверка на продуктовите страници ---------- */

	/** Мета описание от Yoast / Rank Math / AIOSEO; null ако няма SEO плъгин. */
	public static function meta_description( $id ) {
		if ( defined( 'WPSEO_VERSION' ) ) {
			return (string) get_post_meta( $id, '_yoast_wpseo_metadesc', true );
		}
		if ( class_exists( 'RankMath' ) || defined( 'RANK_MATH_VERSION' ) ) {
			return (string) get_post_meta( $id, 'rank_math_description', true );
		}
		if ( defined( 'AIOSEO_VERSION' ) ) {
			return (string) get_post_meta( $id, '_aioseo_description', true );
		}
		return null;
	}

	private static function words( $html ) {
		return count( preg_split( '/\s+/u', trim( wp_strip_all_tags( (string) $html ) ), -1, PREG_SPLIT_NO_EMPTY ) );
	}

	/** Връща списък [тежест, текст]; тежест: bad, warn, info. */
	public static function audit( WC_Product $p ) {
		$issues = array();
		$len    = mb_strlen( $p->get_name() );
		if ( $len < 20 ) {
			$issues[] = array( 'warn', __( 'Short title (', 'store-insights' ) . $len . __( ' characters)', 'store-insights' ) );
		} elseif ( $len > 70 ) {
			$issues[] = array( 'info', __( 'Long title – Google will cut it', 'store-insights' ) );
		}

		$words = self::words( $p->get_description() );
		if ( 0 === $words ) {
			$issues[] = array( 'bad', __( 'No description', 'store-insights' ) );
		} elseif ( $words < 150 ) {
			$issues[] = array( 'warn', __( 'Short description (', 'store-insights' ) . $words . __( ' words)', 'store-insights' ) );
		}
		if ( '' === trim( wp_strip_all_tags( $p->get_short_description() ) ) ) {
			$issues[] = array( 'info', __( 'No short description', 'store-insights' ) );
		}

		$img = $p->get_image_id();
		if ( ! $img ) {
			$issues[] = array( 'bad', __( 'No main photo', 'store-insights' ) );
		} elseif ( '' === trim( (string) get_post_meta( $img, '_wp_attachment_image_alt', true ) ) ) {
			$issues[] = array( 'warn', __( 'The photo has no alt text', 'store-insights' ) );
		}
		if ( count( $p->get_gallery_image_ids() ) < 2 ) {
			$issues[] = array( 'info', __( 'Fewer than 3 photos', 'store-insights' ) );
		}

		if ( '' === (string) $p->get_price() ) {
			$issues[] = array( 'bad', __( 'No price', 'store-insights' ) );
		}
		if ( ! $p->is_in_stock() ) {
			$issues[] = array( 'warn', __( 'Out of stock', 'store-insights' ) );
		}
		if ( method_exists( $p, 'get_global_unique_id' ) && ! $p->is_type( 'variable' ) && '' === (string) $p->get_global_unique_id() ) {
			$issues[] = array( 'warn', __( 'No GTIN/EAN', 'store-insights' ) );
		}
		if ( '' === (string) $p->get_sku() ) {
			$issues[] = array( 'info', __( 'No SKU', 'store-insights' ) );
		}
		if ( 'yes' === get_option( 'woocommerce_enable_reviews', 'yes' ) && 0 === (int) $p->get_review_count() ) {
			$issues[] = array( 'info', __( 'No reviews', 'store-insights' ) );
		}

		$default = (int) get_option( 'default_product_cat', 0 );
		$cats    = $p->get_category_ids();
		if ( ! $cats || ( 1 === count( $cats ) && (int) $cats[0] === $default ) ) {
			$issues[] = array( 'warn', __( 'Only in “Uncategorized”', 'store-insights' ) );
		}

		$meta = self::meta_description( $p->get_id() );
		if ( null !== $meta && '' === trim( $meta ) ) {
			$issues[] = array( 'warn', __( 'No meta description', 'store-insights' ) );
		}
		return $issues;
	}

	public static function score( $issues ) {
		$w = array( 'bad' => 25, 'warn' => 10, 'info' => 4 );
		$s = 100;
		foreach ( $issues as $i ) {
			$s -= $w[ $i[0] ];
		}
		return max( 0, $s );
	}

	/** Продуктите за проверка: най-разглежданите за периода, допълнени с най-новите. */
	public static function audit_products( $since, $limit = 30 ) {
		global $wpdb;
		$t   = SI_Install::tables();
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
			"SELECT object_id FROM {$t['pageviews']} WHERE page_type = 'product' AND object_id > 0 AND created_at >= %s
			 GROUP BY object_id ORDER BY COUNT(*) DESC LIMIT %d",
			$since,
			$limit
		) ) );
		if ( count( $ids ) < $limit ) {
			$more = wc_get_products( array( 'status' => 'publish', 'limit' => $limit, 'orderby' => 'date', 'order' => 'DESC', 'return' => 'ids', 'exclude' => $ids ) );
			$ids  = array_slice( array_merge( $ids, $more ), 0, $limit );
		}
		$out = array();
		foreach ( $ids as $id ) {
			$p = wc_get_product( $id );
			if ( $p && 'publish' === $p->get_status() ) {
				$issues = self::audit( $p );
				$out[]  = array( 'product' => $p, 'issues' => $issues, 'score' => self::score( $issues ) );
			}
		}
		usort( $out, function ( $a, $b ) {
			return $a['score'] <=> $b['score'];
		} );
		return $out;
	}

	/* ---------- Основи на сайта ---------- */

	public static function basics() {
		$sitemap = function_exists( 'wp_sitemaps_get_server' ) && wp_sitemaps_get_server()->sitemaps_enabled();
		$seo     = defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) || defined( 'AIOSEO_VERSION' );
		$gla     = defined( 'WC_GLA_VERSION' ) || class_exists( 'Automattic\WooCommerce\GoogleListingsAndAds\PluginFactory' );
		$sitemap_url = defined( 'WPSEO_VERSION' ) ? home_url( '/sitemap_index.xml' ) : ( defined( 'RANK_MATH_VERSION' ) ? home_url( '/sitemap_index.xml' ) : home_url( '/wp-sitemap.xml' ) );

		return array(
			array( __( 'Google Search Console is connected', 'store-insights' ), SI_GSC::is_connected(), __( 'Without it you do not know which words people find you by. Connect it in Settings → Google Search Console.', 'store-insights' ) ),
			array( __( 'The sitemap is submitted', 'store-insights' ), $sitemap || $seo, __( 'Submit ', 'store-insights' ) . $sitemap_url . __( ' in Search Console → Sitemaps so Google finds all products quickly.', 'store-insights' ) ),
			array( __( 'SEO plugin for titles and meta descriptions', 'store-insights' ), $seo, __( 'Yoast SEO or Rank Math let you write a separate title and description for the Google results.', 'store-insights' ) ),
			array( __( 'Products are in Google Shopping (free listings)', 'store-insights' ), $gla, __( 'With the official “Google for WooCommerce” plugin your products appear for free in the “Shopping” tab and in Google Images – buyers often find the shop there first.', 'store-insights' ) ),
			array( __( 'Product reviews are enabled', 'store-insights' ), 'yes' === get_option( 'woocommerce_enable_reviews', 'yes' ), __( 'Stars in the results increase clicks. Enable reviews in WooCommerce → Settings → Products and ask buyers for a review after delivery.', 'store-insights' ) ),
			array( __( 'The site is on HTTPS', 'store-insights' ), 0 === strpos( home_url(), 'https://' ), __( 'Google prefers secure sites, and browsers warn about an insecure checkout.', 'store-insights' ) ),
			array( __( 'Search engines are not blocked', 'store-insights' ), '1' === (string) get_option( 'blog_public', '1' ), __( 'Settings → Reading has “Discourage search engines from indexing this site” ticked – untick it!', 'store-insights' ) ),
		);
	}

	/* ---------- Keywords page: totals, trends, movers, content ideas ---------- */

	/** Brand words (e.g. “izot”) – searches with them come from people who already know the shop. */
	public static function brand_terms() {
		$raw = (string) SI_Settings::get( 'gsc_brand' );
		return array_values( array_filter( array_map( function ( $w ) {
			return mb_strtolower( trim( $w ) );
		}, preg_split( '/[,;\n]+/u', $raw ) ) ) );
	}

	public static function is_brand( $query ) {
		$q = mb_strtolower( (string) $query );
		foreach ( self::brand_terms() as $b ) {
			if ( '' !== $b && false !== mb_strpos( $q, $b ) ) {
				return true;
			}
		}
		return false;
	}

	/** Clicks, impressions, CTR and average position for days [$from, $to). */
	public static function totals( $from, $to ) {
		global $wpdb;
		$t = SI_Install::tables();
		$r = $wpdb->get_row( $wpdb->prepare(
			"SELECT COALESCE(SUM(clicks),0) c, COALESCE(SUM(impressions),0) i, SUM(position * impressions) / NULLIF(SUM(impressions), 0) pos
			 FROM {$t['keywords']} WHERE day >= %s AND day < %s",
			$from,
			$to
		) );
		$brand = 0;
		if ( self::brand_terms() ) {
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT query, SUM(clicks) c FROM {$t['keywords']} WHERE day >= %s AND day < %s GROUP BY query", $from, $to ) ) as $q ) {
				if ( self::is_brand( $q->query ) ) {
					$brand += (int) $q->c;
				}
			}
		}
		return array(
			'clicks'      => (int) $r->c,
			'impressions' => (int) $r->i,
			'ctr'         => $r->i ? $r->c / $r->i * 100 : 0,
			'pos'         => null === $r->pos ? null : (float) $r->pos,
			'brand'       => $brand,
		);
	}

	/** Clicks and impressions per day (for the chart). */
	public static function daily( $from, $to ) {
		global $wpdb;
		$t    = SI_Install::tables();
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT day, SUM(clicks) c, SUM(impressions) i FROM {$t['keywords']} WHERE day >= %s AND day < %s GROUP BY day",
			$from,
			$to
		), OBJECT_K );
		$out = array( 'labels' => array(), 'clicks' => array(), 'impressions' => array() );
		for ( $d = strtotime( $from . ' UTC' ); $d < strtotime( $to . ' UTC' ); $d += DAY_IN_SECONDS ) {
			$k                     = gmdate( 'Y-m-d', $d );
			$out['labels'][]       = wp_date( 'D, j M', $d + 12 * HOUR_IN_SECONDS );
			$out['clicks'][]       = isset( $rows[ $k ] ) ? (int) $rows[ $k ]->c : 0;
			$out['impressions'][]  = isset( $rows[ $k ] ) ? (int) $rows[ $k ]->i : 0;
		}
		return $out;
	}

	/** Per query: clicks, impressions, position (+ the same for the previous period and the main page). */
	public static function keywords( $from, $to, $prev_from, $limit = 300 ) {
		global $wpdb;
		$t    = SI_Install::tables();
		$sql  = "SELECT query, SUM(clicks) c, SUM(impressions) i, SUM(position * impressions) / NULLIF(SUM(impressions), 0) pos
			 FROM {$t['keywords']} WHERE day >= %s AND day < %s GROUP BY query";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql . ' ORDER BY c DESC, i DESC LIMIT %d', $from, $to, $limit ) ); // phpcs:ignore
		$prev = $wpdb->get_results( $wpdb->prepare( $sql . ' LIMIT 5000', $prev_from, $from ), OBJECT_K ); // phpcs:ignore
		$page = array();
		if ( $rows ) {
			$qs = wp_list_pluck( $rows, 'query' );
			$ph = implode( ',', array_fill( 0, count( $qs ), '%s' ) );
			foreach ( $wpdb->get_results( $wpdb->prepare(
				"SELECT query, page, SUM(impressions) i FROM {$t['keywords']} WHERE day >= %s AND day < %s AND query IN ($ph) GROUP BY query, page ORDER BY i ASC",
				array_merge( array( $from, $to ), $qs )
			) ) as $r ) {
				$page[ $r->query ] = $r->page; // the last one (most impressions) wins
			}
		}
		foreach ( $rows as $r ) {
			$r->prev_c = isset( $prev[ $r->query ] ) ? (int) $prev[ $r->query ]->c : null;
			$r->prev_i = isset( $prev[ $r->query ] ) ? (int) $prev[ $r->query ]->i : 0;
			$r->page   = $page[ $r->query ] ?? '';
			$r->brand  = self::is_brand( $r->query );
		}
		return array( 'rows' => $rows, 'prev' => $prev );
	}

	/** Rising, falling and new keywords between two periods. */
	public static function movers( $from, $to, $prev_from ) {
		global $wpdb;
		$t   = SI_Install::tables();
		$sql = "SELECT query, SUM(clicks) c, SUM(impressions) i, SUM(position * impressions) / NULLIF(SUM(impressions), 0) pos
			 FROM {$t['keywords']} WHERE day >= %s AND day < %s GROUP BY query LIMIT 5000";
		$cur  = $wpdb->get_results( $wpdb->prepare( $sql, $from, $to ), OBJECT_K ); // phpcs:ignore
		$prev = $wpdb->get_results( $wpdb->prepare( $sql, $prev_from, $from ), OBJECT_K ); // phpcs:ignore
		$up = $down = $new = array();
		foreach ( $cur as $q => $r ) {
			$p = $prev[ $q ] ?? null;
			if ( ! $p ) {
				if ( (int) $r->i >= 10 ) {
					$new[] = array( 'query' => $q, 'i' => (int) $r->i, 'c' => (int) $r->c, 'pos' => (float) $r->pos );
				}
				continue;
			}
			$d = (int) $r->c - (int) $p->c;
			$row = array( 'query' => $q, 'c' => (int) $r->c, 'prev' => (int) $p->c, 'delta' => $d, 'pos' => (float) $r->pos, 'prev_pos' => (float) $p->pos );
			if ( $d > 0 ) {
				$up[] = $row;
			} elseif ( $d < 0 ) {
				$down[] = $row;
			}
		}
		foreach ( $prev as $q => $p ) {
			if ( ! isset( $cur[ $q ] ) && (int) $p->c > 0 ) {
				$down[] = array( 'query' => $q, 'c' => 0, 'prev' => (int) $p->c, 'delta' => -(int) $p->c, 'pos' => null, 'prev_pos' => (float) $p->pos );
			}
		}
		usort( $up, function ( $a, $b ) { return $b['delta'] <=> $a['delta']; } );
		usort( $down, function ( $a, $b ) { return $a['delta'] <=> $b['delta']; } );
		usort( $new, function ( $a, $b ) { return $b['i'] <=> $a['i']; } );
		return array( 'up' => array_slice( $up, 0, 10 ), 'down' => array_slice( $down, 0, 10 ), 'new' => array_slice( $new, 0, 10 ) );
	}

	/** Kind of content a query asks for. */
	public static function intent( $q ) {
		$q = ' ' . mb_strtolower( $q ) . ' ';
		if ( preg_match( '/\s(или|vs\.?|versus|срещу)\s|сравнение|разлика|difference/u', $q ) ) {
			return 'compare';
		}
		if ( preg_match( '/\s(как|какво|какъв|каква|какви|кой|коя|кое|кои|защо|колко|кога|къде|може ли|how|what|why|which|when|where|can)\s|\?/u', $q ) ) {
			return 'question';
		}
		if ( preg_match( '/най-доб|най доб|\sтоп\s|ревю|мнения|отзиви|\sbest\s|review/u', $q ) ) {
			return 'best';
		}
		if ( preg_match( '/настройк|температур|скорост|дюза|слой|залепва|warping|stringing|калибр|проблем|settings|temperature/u', $q ) ) {
			return 'howto';
		}
		return 'topic';
	}

	/** Topic key: the meaningful words of a query, so similar searches end up together. */
	private static function topic_key( $q ) {
		static $stop = array( 'как', 'какво', 'какъв', 'каква', 'какви', 'кой', 'коя', 'кое', 'кои', 'защо', 'колко', 'кога', 'къде', 'може', 'ли', 'да', 'се', 'на', 'за', 'в', 'с', 'и', 'или', 'от', 'по', 'при', 'най', 'добър', 'добра', 'добри', 'най-добър', 'най-добрия', 'най-добрите', 'vs', 'the', 'for', 'how', 'what', 'best', 'to', 'a', 'of', 'is', 'цена', 'цени', 'купи', 'купя', 'евтин', 'евтини' );
		$w = preg_split( '/[^\p{L}\p{N}.+-]+/u', mb_strtolower( $q ), -1, PREG_SPLIT_NO_EMPTY );
		$w = array_values( array_unique( array_filter( $w, function ( $x ) use ( $stop ) {
			return mb_strlen( $x ) > 1 && ! in_array( $x, $stop, true );
		} ) ) );
		sort( $w );
		return implode( ' ', array_slice( $w, 0, 3 ) );
	}

	/**
	 * Content ideas from real searches: Google (Search Console) + searches on the site that found nothing.
	 * Returns a list of ideas: type, title, queries, impressions, searches, page.
	 */
	public static function content_ideas( $from, $to, $site_since ) {
		global $wpdb;
		$t      = SI_Install::tables();
		$groups = array();
		if ( SI_GSC::is_connected() ) {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT query, SUM(impressions) i, SUM(clicks) c, SUM(position * impressions) / NULLIF(SUM(impressions), 0) pos
				 FROM {$t['keywords']} WHERE day >= %s AND day < %s GROUP BY query HAVING i >= 5 ORDER BY i DESC LIMIT 2000",
				$from,
				$to
			) );
			foreach ( $rows as $r ) {
				if ( self::is_brand( $r->query ) ) {
					continue;
				}
				$intent = self::intent( $r->query );
				// Plain topics are ideas only when you have no good page for them (position beyond the first two pages).
				if ( 'topic' === $intent && (float) $r->pos <= 20 ) {
					continue;
				}
				$key = $intent . '|' . self::topic_key( $r->query );
				if ( ! isset( $groups[ $key ] ) ) {
					$groups[ $key ] = array( 'type' => 'topic' === $intent ? 'gap' : $intent, 'queries' => array(), 'impressions' => 0, 'clicks' => 0, 'searches' => 0, 'main' => $r->query );
				}
				$groups[ $key ]['queries'][ $r->query ] = (int) $r->i;
				$groups[ $key ]['impressions']         += (int) $r->i;
				$groups[ $key ]['clicks']              += (int) $r->c;
			}
		}
		// Searches on the site that found nothing.
		foreach ( $wpdb->get_results( $wpdb->prepare(
			"SELECT LOWER(search) q, COUNT(*) n FROM {$t['pageviews']} WHERE created_at >= %s AND search <> '' AND search_results = 0 GROUP BY q HAVING n >= 2 ORDER BY n DESC LIMIT 100",
			$site_since
		) ) as $r ) {
			$key = 'missing|' . self::topic_key( $r->q );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array( 'type' => 'missing', 'queries' => array(), 'impressions' => 0, 'clicks' => 0, 'searches' => 0, 'main' => $r->q );
			}
			$groups[ $key ]['queries'][ $r->q ] = (int) $r->n;
			$groups[ $key ]['searches']        += (int) $r->n;
		}
		foreach ( $groups as &$g ) {
			arsort( $g['queries'] );
			$g['main']  = (string) key( $g['queries'] );
			$g['score'] = $g['impressions'] + $g['searches'] * 20;
			$g['title'] = self::idea_title( $g['type'], $g['main'] );
		}
		unset( $g );
		usort( $groups, function ( $a, $b ) { return $b['score'] <=> $a['score']; } );
		return array_slice( $groups, 0, 24 );
	}

	/** Search phrase for a title: material names in capitals (PLA, PETG…), first letter capital. */
	public static function nice_phrase( $q ) {
		$q = trim( preg_replace( '/\s+/u', ' ', (string) $q ) );
		$q = preg_replace_callback( '/(?<![\p{L}\p{N}])(pla\+?|petg|abs|asa|tpu|tpe|pc|pa|pa6|pa12|peek|pei|pva|hips|cf|gf|pp|pet|uv|fdm|sla|3d)(?![\p{L}\p{N}])/iu', function ( $m ) {
			return mb_strtoupper( $m[0] );
		}, $q );
		return mb_strtoupper( mb_substr( $q, 0, 1 ) ) . mb_substr( $q, 1 );
	}

	public static function idea_title( $type, $q ) {
		$q = trim( $q );
		$Q = self::nice_phrase( $q );
		switch ( $type ) {
			case 'question':
				return rtrim( $Q, '?' ) . '?';
			case 'compare':
				/* translators: %s: compared things, e.g. “PLA или PETG” */
				return sprintf( __( '%s – which one to choose?', 'store-insights' ), $Q );
			case 'best':
				/* translators: %s: product type */
				return sprintf( __( '%s – a buyer’s guide', 'store-insights' ), $Q );
			case 'howto':
				/* translators: %s: topic */
				return sprintf( __( '%s – settings and tips', 'store-insights' ), $Q );
			case 'missing':
				/* translators: %s: search term */
				return sprintf( __( 'People search for “%s” and find nothing', 'store-insights' ), $q );
			default:
				/* translators: %s: topic */
				return sprintf( __( '%s – everything you need to know', 'store-insights' ), $Q );
		}
	}
}
