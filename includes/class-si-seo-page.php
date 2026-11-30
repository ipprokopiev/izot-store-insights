<?php
defined( 'ABSPATH' ) || exit;

/**
 * Improving pages that are close to the top of Google (positions 4–20):
 *  - opportunities: pages sorted by the clicks they would win in the top 3;
 *  - audit: the real page (as Google sees it) checked for one keyword;
 *  - internal links: own content that mentions the keyword but does not link to the page;
 *  - AI brief: a JSON for ChatGPT / Claude / Gemini; the reply can set the SEO title, meta description and FAQ.
 */
class SI_SEO_Page {

	/** Typical click-through rate by position (organic results, rounded). */
	public static function ctr_at( $pos ) {
		$curve = array( 1 => 0.28, 2 => 0.155, 3 => 0.11, 4 => 0.08, 5 => 0.065, 6 => 0.05, 7 => 0.04, 8 => 0.032, 9 => 0.026, 10 => 0.022 );
		$p     = max( 1, (int) round( $pos ) );
		return $curve[ $p ] ?? max( 0.004, 0.022 - ( $p - 10 ) * 0.0018 );
	}

	/* ---------- 1. Opportunities ---------- */

	/** Pages with a keyword at positions 4–20, sorted by the clicks they would gain at position 3. */
	public static function opportunities( $from, $to, $limit = 25 ) {
		global $wpdb;
		$t    = SI_Install::tables();
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT page, query, SUM(clicks) c, SUM(impressions) i, SUM(position * impressions) / NULLIF(SUM(impressions), 0) pos
			 FROM {$t['keywords']} WHERE day >= %s AND day < %s GROUP BY page, query HAVING i >= 10",
			$from,
			$to
		) );
		$pages = array();
		foreach ( $rows as $r ) {
			if ( SI_SEO::is_brand( $r->query ) || preg_match( '/\.(pdf|jpe?g|png|webp|docx?|xlsx?|zip)$/i', (string) $r->page ) ) {
				continue;
			}
			$p = $r->page;
			if ( ! isset( $pages[ $p ] ) ) {
				$pages[ $p ] = array( 'page' => $p, 'queries' => 0, 'impr' => 0, 'clicks' => 0, 'gain' => 0.0, 'main' => null );
			}
			$pages[ $p ]['queries']++;
			$pages[ $p ]['impr']   += (int) $r->i;
			$pages[ $p ]['clicks'] += (int) $r->c;
			$pos                    = (float) $r->pos;
			if ( $pos > 3.5 && $pos <= 20 ) {
				$gain                 = max( 0, $r->i * self::ctr_at( 3 ) - $r->c );
				$pages[ $p ]['gain'] += $gain;
				if ( ! $pages[ $p ]['main'] || $gain > $pages[ $p ]['main']['gain'] ) {
					$pages[ $p ]['main'] = array( 'query' => $r->query, 'pos' => $pos, 'impr' => (int) $r->i, 'clicks' => (int) $r->c, 'gain' => $gain );
				}
			}
		}
		$pages = array_values( array_filter( $pages, function ( $x ) {
			return $x['main'] && $x['gain'] >= 1;
		} ) );
		usort( $pages, function ( $a, $b ) {
			return $b['gain'] <=> $a['gain'];
		} );
		return array_slice( $pages, 0, $limit );
	}

	/** All keywords of one page (for the “cover these words too” list). */
	public static function page_queries( $path, $from, $to ) {
		global $wpdb;
		$t = SI_Install::tables();
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT query, SUM(clicks) c, SUM(impressions) i, SUM(position * impressions) / NULLIF(SUM(impressions), 0) pos
			 FROM {$t['keywords']} WHERE page = %s AND day >= %s AND day < %s GROUP BY query ORDER BY i DESC LIMIT 40",
			$path,
			$from,
			$to
		) );
	}

	/* ---------- Text helpers ---------- */

	private static function lower( $s ) {
		return mb_strtolower( html_entity_decode( wp_strip_all_tags( (string) $s ), ENT_QUOTES, 'UTF-8' ) );
	}

	/** Word stems (Bulgarian endings vary: филамент / филаменти / филамента). */
	private static function stems( $phrase ) {
		$out = array();
		foreach ( preg_split( '/[^\p{L}\p{N}]+/u', self::lower( $phrase ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			$out[] = mb_strlen( $w ) > 5 ? mb_substr( $w, 0, mb_strlen( $w ) - 2 ) : $w;
		}
		return $out;
	}

	/** 2 = the exact phrase, 1 = all words (any ending), 0 = missing. */
	public static function has( $text, $phrase ) {
		$text = self::lower( $text );
		if ( '' === trim( $phrase ) || '' === $text ) {
			return 0;
		}
		if ( false !== mb_strpos( $text, self::lower( $phrase ) ) ) {
			return 2;
		}
		foreach ( self::stems( $phrase ) as $s ) {
			if ( false === mb_strpos( $text, $s ) ) {
				return 0;
			}
		}
		return 1;
	}

	/** Bulgarian → Latin (as WordPress slugs usually are), to check the keyword in the address. */
	private static function translit( $s ) {
		$map = array( 'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sht', 'ъ' => 'a', 'ь' => 'y', 'ю' => 'yu', 'я' => 'ya' );
		return strtr( self::lower( $s ), $map );
	}

	/* ---------- 2. Audit ---------- */

	/** What is behind a path: [type (product|post|page|term|front|file|other), id, edit url, title]. */
	public static function resolve( $path ) {
		if ( preg_match( '/\.(pdf|jpe?g|png|webp|docx?|xlsx?|zip)$/i', $path ) ) {
			return array( 'file', 0, '', wp_basename( $path ) );
		}
		if ( '/' === $path || '' === $path ) {
			$front = (int) get_option( 'page_on_front' );
			return array( 'front', $front, $front ? get_edit_post_link( $front, 'raw' ) : '', get_bloginfo( 'name' ) );
		}
		$id = url_to_postid( home_url( $path ) );
		if ( $id ) {
			return array( get_post_type( $id ), $id, get_edit_post_link( $id, 'raw' ), get_the_title( $id ) );
		}
		$t = SI_FAQ::target( $path );
		if ( $t ) {
			return array( 'term', $t[1], $t[3], $t[2] );
		}
		return array( 'other', 0, '', $path );
	}

	/** The page as Google sees it (fetched from the site). Null when the server refuses the request. */
	private static function fetch( $url ) {
		$r = wp_remote_get( $url, array( 'timeout' => 15, 'redirection' => 3, 'user-agent' => 'Mozilla/5.0 (compatible; IZOT-Insights-SEO-check)', 'sslverify' => false ) );
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
			return null;
		}
		return (string) wp_remote_retrieve_body( $r );
	}

	/** Reads title, meta description, headings, text, images, robots, canonical and structured data from HTML. */
	private static function parse( $html ) {
		$doc = new DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		libxml_clear_errors();
		$xp  = new DOMXPath( $doc );
		$val = function ( $q, $attr = null ) use ( $xp ) {
			$n = $xp->query( $q )->item( 0 );
			return $n ? trim( $attr ? $n->getAttribute( $attr ) : $n->textContent ) : '';
		};
		$list = function ( $q ) use ( $xp ) {
			$out = array();
			foreach ( $xp->query( $q ) as $n ) {
				$out[] = trim( preg_replace( '/\s+/u', ' ', $n->textContent ) );
			}
			return array_values( array_filter( $out ) );
		};
		foreach ( $xp->query( '//script|//style|//noscript|//header|//footer|//nav|//form' ) as $n ) {
			if ( 'script' === $n->nodeName && 'application/ld+json' === $n->getAttribute( 'type' ) ) {
				continue;
			}
			$n->parentNode->removeChild( $n );
		}
		$main = $xp->query( '//main' )->item( 0 );
		$text = trim( preg_replace( '/\s+/u', ' ', ( $main ? $main : $doc->documentElement )->textContent ) );
		$imgs = array();
		foreach ( $xp->query( ( $main ? '//main' : '' ) . '//img' ) as $img ) {
			$imgs[] = trim( $img->getAttribute( 'alt' ) );
		}
		return array(
			'title'     => $val( '//title' ),
			'desc'      => $val( '//meta[@name="description"]', 'content' ),
			'robots'    => strtolower( $val( '//meta[@name="robots"]', 'content' ) ),
			'canonical' => $val( '//link[@rel="canonical"]', 'href' ),
			'h1'        => $list( '//h1' ),
			'h2'        => array_slice( $list( '//h2' ), 0, 20 ),
			'text'      => $text,
			'images'    => $imgs,
			'schema'    => $xp->query( '//script[@type="application/ld+json"]' )->length,
		);
	}

	/** The same data from the database, when the page cannot be fetched. */
	private static function from_db( $type, $id ) {
		$d = array( 'title' => '', 'desc' => '', 'robots' => '', 'canonical' => '', 'h1' => array(), 'h2' => array(), 'text' => '', 'images' => array(), 'schema' => -1 );
		if ( 'term' === $type ) {
			$t = get_term( $id, 'product_cat' );
			if ( $t && ! is_wp_error( $t ) ) {
				$d['title']  = $t->name;
				$d['h1']     = array( $t->name );
				$d['text']   = wp_strip_all_tags( $t->description );
			}
			return $d;
		}
		$p = get_post( $id );
		if ( $p ) {
			$content    = $p->post_content . ' ' . $p->post_excerpt;
			$d['title'] = get_the_title( $p );
			$d['h1']    = array( get_the_title( $p ) );
			$d['desc']  = (string) ( get_post_meta( $id, '_yoast_wpseo_metadesc', true ) ?: get_post_meta( $id, 'rank_math_description', true ) );
			$d['text']  = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( do_shortcode( $content ) ) ) );
			preg_match_all( '#<h2[^>]*>(.*?)</h2>#is', $content, $m );
			$d['h2'] = array_map( 'wp_strip_all_tags', $m[1] );
			preg_match_all( '#<img[^>]*alt="([^"]*)"#i', $content, $m );
			$d['images'] = $m[1];
			$thumb       = get_post_thumbnail_id( $id );
			if ( $thumb ) {
				$d['images'][] = (string) get_post_meta( $thumb, '_wp_attachment_image_alt', true );
			}
		}
		return $d;
	}

	/** Other content of the site that links to this page. */
	public static function inbound( $path, $exclude_id = 0 ) {
		global $wpdb;
		if ( '/' === $path ) {
			return -1;
		}
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('post','page','product') AND ID <> %d AND post_content LIKE %s",
			$exclude_id,
			'%' . $wpdb->esc_like( untrailingslashit( $path ) ) . '%'
		) );
	}

	/**
	 * The audit: a list of checks [key, status ok|warn|bad, message, how to fix] and a score 0–100.
	 */
	public static function audit( $path, $keyword, $pos = 0, $ctr = 0 ) {
		list( $type, $id, $edit, $name ) = self::resolve( $path );
		$html   = self::fetch( home_url( $path ) );
		$src    = $html ? 'live' : 'db';
		$d      = $html ? self::parse( $html ) : self::from_db( $type, $id );
		$words  = $d['text'] ? count( preg_split( '/\s+/u', $d['text'] ) ) : 0;
		$first  = implode( ' ', array_slice( preg_split( '/\s+/u', $d['text'] ), 0, 100 ) );
		$checks = array();
		$add    = function ( $key, $st, $msg, $fix = '' ) use ( &$checks ) {
			$checks[] = array( 'key' => $key, 'st' => $st, 'msg' => $msg, 'fix' => $fix );
		};
		$kw = $keyword;

		// Serious blockers first.
		if ( $d['robots'] && false !== strpos( $d['robots'], 'noindex' ) ) {
			$add( 'noindex', 'bad', __( 'The page tells Google not to index it (noindex).', 'store-insights' ), __( 'Remove “noindex” in the SEO plugin settings of this page – otherwise it cannot rank at all.', 'store-insights' ) );
		}
		if ( $d['canonical'] && untrailingslashit( (string) wp_parse_url( $d['canonical'], PHP_URL_PATH ) ) !== untrailingslashit( $path ) ) {
			$add( 'canonical', 'bad', __( 'The canonical address points to another page.', 'store-insights' ), __( 'Google treats this page as a copy. Set the canonical to the page itself.', 'store-insights' ) );
		}

		$tl = mb_strlen( $d['title'] );
		$h  = self::has( $d['title'], $kw );
		/* translators: 1: keyword */
		$add( 'title', 2 === $h ? 'ok' : ( $h ? 'warn' : 'bad' ), 2 === $h ? __( 'The keyword is in the title.', 'store-insights' ) : ( $h ? __( 'The title has the words, but not as one phrase.', 'store-insights' ) : __( 'The keyword is missing from the title.', 'store-insights' ) ), sprintf( __( 'Put “%s” near the start of the SEO title – it is the strongest on-page signal and also what people see in Google.', 'store-insights' ), $kw ) );
		if ( $tl > 65 || $tl < 25 ) {
			/* translators: %d: characters */
			$add( 'title_len', 'warn', sprintf( __( 'The title is %d characters long.', 'store-insights' ), $tl ), __( 'Keep it about 40–60 characters, so Google shows it in full.', 'store-insights' ) );
		}

		$dl = mb_strlen( $d['desc'] );
		if ( ! $dl ) {
			$add( 'desc', 'bad', __( 'There is no meta description.', 'store-insights' ), __( 'Write 120–155 characters with the keyword and a reason to click (price, delivery, choice). Google often shows it under the title.', 'store-insights' ) );
		} else {
			$h = self::has( $d['desc'], $kw );
			$add( 'desc', $h && $dl >= 70 && $dl <= 165 ? 'ok' : 'warn', $h ? sprintf( /* translators: %d: characters */ __( 'Meta description with the keyword, %d characters.', 'store-insights' ), $dl ) : __( 'The meta description does not contain the keyword.', 'store-insights' ), __( 'Use the keyword once and keep it 120–155 characters – Google highlights the searched words in bold.', 'store-insights' ) );
		}

		if ( 1 !== count( $d['h1'] ) ) {
			/* translators: %d: number */
			$add( 'h1_count', 'warn', sprintf( __( 'The page has %d main headings (H1).', 'store-insights' ), count( $d['h1'] ) ), __( 'There should be exactly one H1 – usually the product or article name.', 'store-insights' ) );
		}
		$h = self::has( implode( ' ', $d['h1'] ), $kw );
		$add( 'h1', $h ? 'ok' : 'warn', $h ? __( 'The keyword is in the main heading (H1).', 'store-insights' ) : __( 'The main heading (H1) does not contain the keyword.', 'store-insights' ), __( 'Include the keyword in the product, category or article name.', 'store-insights' ) );

		$slug_ok = self::has( str_replace( array( '-', '/' ), ' ', urldecode( $path ) ), $kw ) || self::has( str_replace( array( '-', '/' ), ' ', urldecode( $path ) ), self::translit( $kw ) );
		$add( 'url', $slug_ok ? 'ok' : 'warn', $slug_ok ? __( 'The keyword is in the address.', 'store-insights' ) : __( 'The address does not contain the keyword.', 'store-insights' ), __( 'Only for new pages: changing the address of an existing page needs a 301 redirect and can briefly lower the position.', 'store-insights' ) );

		$h = self::has( $first, $kw );
		$add( 'intro', $h ? 'ok' : 'bad', $h ? __( 'The keyword is in the first 100 words.', 'store-insights' ) : __( 'The keyword is missing from the beginning of the text.', 'store-insights' ), __( 'Use it in the first paragraph, naturally – it tells Google (and AI answers) what the page is about.', 'store-insights' ) );

		$need = in_array( $type, array( 'post', 'page' ), true ) ? 600 : 250;
		/* translators: 1: words, 2: recommended words */
		$add( 'length', $words >= $need ? 'ok' : ( $words >= $need / 2 ? 'warn' : 'bad' ), sprintf( __( '%1$d words of text (recommended at least %2$d).', 'store-insights' ), $words, $need ), __( 'Add useful text: what it is for, how to choose, settings, comparison, care. Answer the questions people search for (see the list of keywords below).', 'store-insights' ) );

		$h2n = count( $d['h2'] );
		$add( 'h2', $h2n >= 2 ? 'ok' : 'warn', sprintf( /* translators: %d: number */ __( '%d subheadings (H2).', 'store-insights' ), $h2n ), __( 'Split the text with 2–5 subheadings that contain related searches – Google uses them to understand the topics on the page.', 'store-insights' ) );

		$imgs   = count( $d['images'] );
		$no_alt = count( array_filter( $d['images'], function ( $a ) {
			return '' === trim( $a );
		} ) );
		$alt_kw = (bool) array_filter( $d['images'], function ( $a ) use ( $kw ) {
			return SI_SEO_Page::has( $a, $kw );
		} );
		if ( $imgs ) {
			/* translators: 1: images without alt, 2: all images */
			$add( 'alt', ! $no_alt && $alt_kw ? 'ok' : 'warn', $no_alt ? sprintf( __( '%1$d of %2$d images have no alt text.', 'store-insights' ), $no_alt, $imgs ) : ( $alt_kw ? __( 'Images have alt texts, one with the keyword.', 'store-insights' ) : __( 'No image alt text contains the keyword.', 'store-insights' ) ), __( 'Describe each image in its alt text; use the keyword in the main image. It also brings visits from Google Images.', 'store-insights' ) );
		}

		$in = self::inbound( $path, $id );
		if ( $in >= 0 ) {
			/* translators: %d: number of pages */
			$add( 'links', $in >= 3 ? 'ok' : ( $in ? 'warn' : 'bad' ), sprintf( _n( '%d other page links here.', '%d other pages link here.', $in, 'store-insights' ), $in ), __( 'Add links from related articles and products, with the keyword as the link text – see the suggestions below.', 'store-insights' ) );
		}

		if ( in_array( $type, array( 'product', 'term' ), true ) ) {
			$faq = count( SI_FAQ::get( 'term' === $type ? 'term' : 'product', $id ) );
			/* translators: %d: number */
			$add( 'faq', $faq ? 'ok' : 'warn', $faq ? sprintf( __( '%d questions and answers on the page.', 'store-insights' ), $faq ) : __( 'No questions and answers.', 'store-insights' ), __( 'Add 4–6 questions and answers (box “Questions and answers (IZOT)” or the AI brief below) – they cover more searches and AI answers quote them.', 'store-insights' ) );
		}
		if ( $d['schema'] >= 0 ) {
			$add( 'schema', $d['schema'] ? 'ok' : 'warn', $d['schema'] ? __( 'The page has structured data.', 'store-insights' ) : __( 'The page has no structured data.', 'store-insights' ), __( 'Product data, FAQ and breadcrumbs help Google show stars, price and answers.', 'store-insights' ) );
		}

		if ( $pos > 0 && $pos <= 10 && $ctr > 0 && $ctr < self::ctr_at( $pos ) * 100 * 0.6 ) {
			/* translators: 1: CTR, 2: expected CTR */
			$add( 'ctr', 'warn', sprintf( __( 'CTR %1$s%% – for this position about %2$s%% is usual.', 'store-insights' ), number_format_i18n( $ctr, 1 ), number_format_i18n( self::ctr_at( $pos ) * 100, 1 ) ), __( 'People see the page but do not click: make the title and description more attractive (price, delivery, stock, “how to choose”).', 'store-insights' ) );
		}

		$w     = array( 'ok' => 1, 'warn' => 0.5, 'bad' => 0 );
		$score = $checks ? (int) round( array_sum( array_map( function ( $c ) use ( $w ) {
			return $w[ $c['st'] ];
		}, $checks ) ) / count( $checks ) * 100 ) : 0;
		foreach ( $checks as $c ) {
			if ( in_array( $c['key'], array( 'noindex', 'canonical' ), true ) ) {
				$score = min( $score, 20 );
			}
		}
		return array( 'type' => $type, 'id' => $id, 'edit' => $edit, 'name' => $name, 'source' => $src, 'data' => $d, 'words' => $words, 'checks' => $checks, 'score' => $score );
	}

	/* ---------- 3. Internal links ---------- */

	/** Published content that mentions the keyword but does not link to the page yet – with the sentence around it. */
	public static function link_ideas( $path, $keyword, $exclude_id = 0, $limit = 12 ) {
		global $wpdb;
		$stems = self::stems( $keyword );
		if ( ! $stems ) {
			return array();
		}
		$like  = '%' . $wpdb->esc_like( $stems[0] ) . '%';
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT ID, post_title, post_type, post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('post','page','product') AND ID <> %d AND post_content LIKE %s AND post_content NOT LIKE %s ORDER BY post_modified DESC LIMIT 200",
			$exclude_id,
			$like,
			'%' . $wpdb->esc_like( untrailingslashit( $path ) ) . '%'
		) );
		$out = array();
		foreach ( $rows as $r ) {
			$text = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( strip_shortcodes( $r->post_content ) ), ENT_QUOTES, 'UTF-8' ) ) );
			if ( ! self::has( $text, $keyword ) ) {
				continue;
			}
			$at  = mb_stripos( $text, $keyword );
			$at  = false === $at ? mb_stripos( $text, $stems[0] ) : $at;
			$cut = mb_substr( $text, max( 0, $at - 70 ), 170 );
			$out[] = array( 'id' => (int) $r->ID, 'title' => $r->post_title, 'type' => $r->post_type, 'snippet' => ( $at > 70 ? '…' : '' ) . $cut . '…', 'edit' => get_edit_post_link( $r->ID, 'raw' ) );
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/* ---------- 4. AI brief ---------- */

	public static function seo_plugin() {
		if ( defined( 'WPSEO_VERSION' ) ) {
			return 'yoast';
		}
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			return 'rankmath';
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			return 'seopress';
		}
		return '';
	}

	public static function brief( $path, $keyword, $audit, $queries ) {
		$d = $audit['data'];
		return array(
			'format'          => 'izot-seo-brief',
			'version'         => 1,
			'page'            => home_url( $path ),
			'path'            => $path,
			'type'            => $audit['type'],
			'id'              => $audit['id'],
			'target_keyword'  => $keyword,
			'current'         => array(
				'title'            => $d['title'],
				'meta_description' => $d['desc'],
				'h1'               => implode( ' | ', $d['h1'] ),
				'subheadings'      => $d['h2'],
				'intro'            => implode( ' ', array_slice( preg_split( '/\s+/u', $d['text'] ), 0, 150 ) ),
				'words'            => $audit['words'],
			),
			'google_searches' => array_map( function ( $q ) {
				return array( 'query' => $q->query, 'impressions' => (int) $q->i, 'position' => round( (float) $q->pos, 1 ) );
			}, array_slice( $queries, 0, 25 ) ),
			'problems'        => array_values( array_map( function ( $c ) {
				return $c['msg'];
			}, array_filter( $audit['checks'], function ( $c ) {
				return 'ok' !== $c['st'];
			} ) ) ),
			'instructions'    => __( 'You are an SEO copywriter for an online shop. Improve this page so it ranks higher for “target_keyword” and the other “google_searches”. Fill in “result”: “title” (max 60 characters, keyword near the start), “meta_description” (120–155 characters, keyword once, a clear reason to click), “h1”, “intro” (first paragraph, 50–90 words, keyword in the first sentence), “subheadings” (3–5 H2 that cover the searches), “missing_topics” (what to add to the text) and “faq” (4–6 questions with short answers). Do not invent technical values or prices. Reply only with this JSON, in Bulgarian.', 'store-insights' ),
			'result'          => array( 'title' => '', 'meta_description' => '', 'h1' => '', 'intro' => '', 'subheadings' => array(), 'missing_topics' => array(), 'faq' => array( array( 'q' => '', 'a' => '' ) ) ),
		);
	}

	/** Reads an AI reply to the brief (also wrapped in ```json). Returns the “result” part or WP_Error. */
	public static function read_reply( $text ) {
		$text = preg_replace( '/^\xEF\xBB\xBF|```(?:json)?/i', '', (string) $text );
		$s    = strpos( $text, '{' );
		$e    = strrpos( $text, '}' );
		$data = false !== $s && $e > $s ? json_decode( substr( $text, $s, $e - $s + 1 ), true ) : null;
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'json', __( 'The reply could not be read as JSON.', 'store-insights' ) );
		}
		$r = isset( $data['result'] ) && is_array( $data['result'] ) ? $data['result'] : $data;
		return array(
			'path'             => isset( $data['path'] ) ? (string) $data['path'] : '',
			'title'            => sanitize_text_field( (string) ( $r['title'] ?? '' ) ),
			'meta_description' => sanitize_text_field( (string) ( $r['meta_description'] ?? ( $r['description'] ?? '' ) ) ),
			'h1'               => sanitize_text_field( (string) ( $r['h1'] ?? '' ) ),
			'intro'            => sanitize_textarea_field( (string) ( $r['intro'] ?? '' ) ),
			'subheadings'      => array_values( array_filter( array_map( 'sanitize_text_field', (array) ( $r['subheadings'] ?? array() ) ) ) ),
			'missing_topics'   => array_values( array_filter( array_map( 'sanitize_text_field', (array) ( $r['missing_topics'] ?? array() ) ) ) ),
			'faq'              => (array) ( $r['faq'] ?? array() ),
		);
	}

	/** Applies the SEO title and meta description (Yoast, Rank Math or SEOPress) and adds the FAQ. Returns what was done. */
	public static function apply( $type, $id, $res, $what ) {
		$done   = array();
		$plugin = self::seo_plugin();
		$keys   = array(
			'yoast'    => array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc' ),
			'rankmath' => array( 'rank_math_title', 'rank_math_description' ),
			'seopress' => array( '_seopress_titles_title', '_seopress_titles_desc' ),
		);
		if ( $plugin && $id && in_array( 'meta', $what, true ) ) {
			if ( 'term' === $type ) {
				if ( 'rankmath' === $plugin || 'seopress' === $plugin ) {
					if ( $res['title'] ) {
						update_term_meta( $id, $keys[ $plugin ][0], $res['title'] );
					}
					if ( $res['meta_description'] ) {
						update_term_meta( $id, $keys[ $plugin ][1], $res['meta_description'] );
					}
					$done[] = 'meta';
				} elseif ( 'yoast' === $plugin ) {
					$all = (array) get_option( 'wpseo_taxonomy_meta', array() );
					if ( $res['title'] ) {
						$all['product_cat'][ $id ]['wpseo_title'] = $res['title'];
					}
					if ( $res['meta_description'] ) {
						$all['product_cat'][ $id ]['wpseo_desc'] = $res['meta_description'];
					}
					update_option( 'wpseo_taxonomy_meta', $all );
					$done[] = 'meta';
				}
			} elseif ( current_user_can( 'edit_post', $id ) ) {
				if ( $res['title'] ) {
					update_post_meta( $id, $keys[ $plugin ][0], $res['title'] );
				}
				if ( $res['meta_description'] ) {
					update_post_meta( $id, $keys[ $plugin ][1], $res['meta_description'] );
				}
				$done[] = 'meta';
			}
		}
		if ( in_array( 'faq', $what, true ) && in_array( $type, array( 'product', 'term' ), true ) && $id ) {
			$kind = 'term' === $type ? 'term' : 'product';
			$rows = array();
			foreach ( $res['faq'] as $f ) {
				$q = sanitize_text_field( (string) ( $f['q'] ?? ( $f['question'] ?? '' ) ) );
				$a = wp_kses_post( (string) ( $f['a'] ?? ( $f['answer'] ?? '' ) ) );
				if ( '' !== $q && '' !== trim( wp_strip_all_tags( $a ) ) ) {
					$rows[] = array( 'q' => $q, 'a' => $a );
				}
			}
			if ( $rows ) {
				$all = array_slice( array_merge( SI_FAQ::get( $kind, $id ), $rows ), 0, 30 );
				'term' === $kind ? update_term_meta( $id, SI_FAQ::META, $all ) : update_post_meta( $id, SI_FAQ::META, $all );
				$done[] = 'faq';
			}
		}
		return $done;
	}
}
