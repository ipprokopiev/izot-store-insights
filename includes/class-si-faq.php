<?php
defined( 'ABSPATH' ) || exit;

/**
 * Questions and answers for products and product categories.
 * Shown as a “Questions and answers” tab on the product and below the products in a category,
 * with FAQPage structured data so search engines and AI can read the answers.
 */
class SI_FAQ {

	const META = '_si_faq';

	public static function init() {
		add_action( 'add_meta_boxes_product', array( __CLASS__, 'meta_box' ) );
		add_action( 'save_post_product', array( __CLASS__, 'save_product' ), 10, 2 );
		add_action( 'product_cat_edit_form_fields', array( __CLASS__, 'term_fields' ), 30 );
		add_action( 'edited_product_cat', array( __CLASS__, 'save_term' ) );
		add_filter( 'woocommerce_product_tabs', array( __CLASS__, 'product_tab' ), 30 );
		add_action( 'woocommerce_after_shop_loop', array( __CLASS__, 'category_block' ), 20 );
		add_action( 'wp_footer', array( __CLASS__, 'schema' ) );
	}

	/** [ [q, a], … ] for a product or a category. */
	public static function get( $kind, $id ) {
		$raw = 'term' === $kind ? get_term_meta( (int) $id, self::META, true ) : get_post_meta( (int) $id, self::META, true );
		$out = array();
		foreach ( (array) $raw as $row ) {
			if ( is_array( $row ) && '' !== trim( (string) ( $row['q'] ?? '' ) ) && '' !== trim( (string) ( $row['a'] ?? '' ) ) ) {
				$out[] = array( 'q' => (string) $row['q'], 'a' => (string) $row['a'] );
			}
		}
		return $out;
	}

	private static function clean( $posted ) {
		$out = array();
		$qs  = (array) ( $posted['q'] ?? array() );
		$as  = (array) ( $posted['a'] ?? array() );
		foreach ( $qs as $i => $q ) {
			$q = sanitize_text_field( wp_unslash( $q ) );
			$a = wp_kses_post( wp_unslash( $as[ $i ] ?? '' ) );
			if ( '' !== $q && '' !== trim( wp_strip_all_tags( $a ) ) ) {
				$out[] = array( 'q' => $q, 'a' => $a );
			}
		}
		return array_slice( $out, 0, 30 );
	}

	/* ---------- Admin: editor ---------- */

	public static function meta_box() {
		add_meta_box( 'si-faq', __( 'Questions and answers (IZOT)', 'store-insights' ), array( __CLASS__, 'render_box' ), 'product', 'normal', 'default' );
	}

	public static function render_box( $post ) {
		wp_nonce_field( 'si_faq_save', 'si_faq_nonce' );
		$p = wc_get_product( $post->ID );
		self::editor( self::get( 'product', $post->ID ), array(
			'for'  => 'product',
			'id'   => (int) $post->ID,
			'name' => $p ? wp_strip_all_tags( $p->get_name() ) : get_the_title( $post ),
			'url'  => 'auto-draft' === $post->post_status ? '' : get_permalink( $post ),
			'about'=> $p ? ( $p->get_short_description() ? $p->get_short_description() : $p->get_description() ) : '',
		) );
	}

	/** Real Google searches (Search Console) that belong to this product or category – context for the AI. */
	private static function asked( $kind, $id ) {
		$out = array();
		if ( ! $id || ! SI_GSC::is_connected() ) {
			return $out;
		}
		foreach ( self::suggestions( gmdate( 'Y-m-d', time() - 90 * DAY_IN_SECONDS ), gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ), 200 ) as $sg ) {
			if ( $sg[2] === $kind && (int) $sg[3] === (int) $id ) {
				$out[] = $sg[0];
			}
		}
		return array_slice( $out, 0, 15 );
	}

	/** The JSON file to give to an AI assistant: what the product is, what people search for, and the answers so far. */
	private static function template( $rows, $ctx ) {
		$faq = array();
		foreach ( $rows as $r ) {
			if ( '' !== trim( $r['q'] ) ) {
				$faq[] = array( 'q' => $r['q'], 'a' => wp_strip_all_tags( $r['a'] ) );
			}
		}
		if ( ! $faq ) {
			$faq = array(
				array( 'q' => __( 'Example question that buyers ask?', 'store-insights' ), 'a' => __( 'A short, accurate answer in 2–4 sentences.', 'store-insights' ) ),
				array( 'q' => __( 'Another question?', 'store-insights' ), 'a' => __( 'Another answer.', 'store-insights' ) ),
			);
		}
		return array(
			'format'               => 'izot-faq',
			'version'              => 1,
			'for'                  => 'term' === $ctx['for'] ? 'category' : 'product',
			'name'                 => $ctx['name'],
			'url'                  => $ctx['url'],
			'about'                => trim( mb_substr( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $ctx['about'] ) ), 0, 600 ) ),
			'instructions'         => 'term' === $ctx['for']
				? __( 'Fill in “faq” with 5–8 questions that shoppers really ask about this category of products, with short, accurate answers (2–4 sentences, no advertising, no invented facts). Use “questions_people_ask” first – these are real Google searches. Keep the existing answers if they are correct. Reply only with this JSON, in the same structure, in Bulgarian.', 'store-insights' )
				: __( 'Fill in “faq” with 5–8 questions that buyers of this product really ask, with short, accurate answers (2–4 sentences, no advertising, no invented facts). Use “questions_people_ask” first – these are real Google searches. Keep the existing answers if they are correct. Reply only with this JSON, in the same structure, in Bulgarian.', 'store-insights' ),
			'questions_people_ask' => self::asked( $ctx['for'], $ctx['id'] ),
			'faq'                  => $faq,
		);
	}

	/** The repeater: one row per question; a question from the “AI visibility” tab can arrive pre-filled. Plus JSON download / upload. */
	private static function editor( $rows, $ctx ) {
		$prefill = isset( $_GET['si_faq_q'] ) ? sanitize_text_field( wp_unslash( $_GET['si_faq_q'] ) ) : '';
		$tpl     = self::template( $rows, $ctx );
		if ( '' !== $prefill ) {
			$rows[] = array( 'q' => $prefill, 'a' => '' );
		}
		if ( ! $rows ) {
			$rows[] = array( 'q' => '', 'a' => '' );
		}
		$t = array(
			'replace' => __( 'There are questions already. OK = replace them with the ones from the file, Cancel = add the new ones after them.', 'store-insights' ),
			'loaded'  => __( 'Loaded %d questions – check them and press “Update” to save.', 'store-insights' ),
			'bad'     => __( 'The file could not be read. It must be JSON with a list of questions and answers (“q” and “a”).', 'store-insights' ),
			'empty'   => __( 'No questions with answers were found in the file.', 'store-insights' ),
		);
		// A readable file name in Latin letters: the SKU, or “product-16” / “category-12”.
		$sku  = 'product' === $ctx['for'] && wc_get_product( $ctx['id'] ) ? (string) wc_get_product( $ctx['id'] )->get_sku() : '';
		$base = preg_replace( '/[^A-Za-z0-9._-]+/', '-', $sku );
		$file = 'faq-' . trim( '' !== trim( $base, '-' ) ? $base : ( 'term' === $ctx['for'] ? 'category' : 'product' ) . '-' . $ctx['id'], '-' ) . '.json';
		echo '<div class="si-faq-editor" data-si-faq data-file="' . esc_attr( $file ) . '" data-template="' . esc_attr( wp_json_encode( $tpl, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . '" data-t="' . esc_attr( wp_json_encode( $t, JSON_UNESCAPED_UNICODE ) ) . '">';
		echo '<p class="description">' . esc_html__( 'Short, clear answers to the questions people ask. They are shown on the page and marked for search engines and AI assistants. Rows without an answer are not saved.', 'store-insights' ) . '</p>';
		echo '<div class="si-faq-ai"><span class="dashicons dashicons-lightbulb" aria-hidden="true"></span><div><strong>' . esc_html__( 'Fill them in with AI', 'store-insights' ) . '</strong><br>' . esc_html__( 'Download the example file, give it to ChatGPT, Claude or Gemini with “fill it in”, save the reply as a .json file and upload it here.', 'store-insights' );
		if ( $tpl['questions_people_ask'] ) {
			/* translators: %d: number of searches */
			echo '<br><span class="si-faq-ai-note">' . esc_html( sprintf( _n( 'The file includes %d real Google search about this product.', 'The file includes %d real Google searches about this product.', count( $tpl['questions_people_ask'] ), 'store-insights' ), count( $tpl['questions_people_ask'] ) ) ) . '</span>';
		}
		echo '</div><div class="si-faq-ai-btns"><button type="button" class="button si-faq-download"><span class="dashicons dashicons-download" aria-hidden="true"></span> ' . esc_html__( 'Download example JSON', 'store-insights' ) . '</button>';
		echo '<button type="button" class="button si-faq-upload"><span class="dashicons dashicons-upload" aria-hidden="true"></span> ' . esc_html__( 'Upload JSON', 'store-insights' ) . '</button><input type="file" accept=".json,.txt,application/json,text/plain" class="si-faq-file" hidden></div></div>';
		echo '<p class="si-faq-msg" aria-live="polite" hidden></p><div class="si-faq-rows">';
		foreach ( $rows as $i => $r ) {
			$focus = '' !== $prefill && $i === count( $rows ) - 1;
			printf(
				'<div class="si-faq-row"><p><label>%1$s<input type="text" name="si_faq[q][]" value="%2$s" class="widefat"></label></p><p><label>%3$s<textarea name="si_faq[a][]" rows="3" class="widefat"%5$s>%4$s</textarea></label></p><button type="button" class="button-link si-faq-remove">%6$s</button></div>',
				esc_html__( 'Question', 'store-insights' ),
				esc_attr( $r['q'] ),
				esc_html__( 'Answer', 'store-insights' ),
				esc_textarea( $r['a'] ),
				$focus ? ' autofocus' : '',
				esc_html__( 'Remove', 'store-insights' )
			);
		}
		echo '</div><p><button type="button" class="button si-faq-add">' . esc_html__( 'Add a question', 'store-insights' ) . '</button></p></div>';
		?>
		<style>.si-faq-row{border:1px solid #dcdcde;border-radius:8px;padding:4px 12px 8px;margin:0 0 10px;background:#fff}.si-faq-row label{font-weight:600;display:block}.si-faq-row input,.si-faq-row textarea{margin-top:4px;font-weight:400}.si-faq-remove{color:#b32d2e}
		.si-faq-ai{display:flex;gap:10px;align-items:flex-start;flex-wrap:wrap;background:#f6f7f7;border:1px solid #dcdcde;border-radius:8px;padding:10px 12px;margin:8px 0 12px}.si-faq-ai>.dashicons{color:#d92b21;margin-top:2px}.si-faq-ai>div:first-of-type{flex:1 1 320px}.si-faq-ai-note{color:#1f8a5b}.si-faq-ai-btns{display:flex;gap:6px;flex-wrap:wrap}.si-faq-ai-btns .dashicons{vertical-align:text-bottom;font-size:17px}
		.si-faq-msg{padding:8px 12px;border-radius:6px;background:#e6f4ec;color:#0f6b3d;font-weight:600}.si-faq-msg.is-error{background:#fbeaea;color:#8a1f1f}</style>
		<script>
		document.querySelectorAll('[data-si-faq]:not([data-ready])').forEach(function (box) {
			box.setAttribute('data-ready', '1');
			var rows = box.querySelector('.si-faq-rows'), T = JSON.parse(box.dataset.t || '{}'), msg = box.querySelector('.si-faq-msg'), file = box.querySelector('.si-faq-file');
			function blank() { var r = rows.querySelector('.si-faq-row').cloneNode(true); r.querySelectorAll('input,textarea').forEach(function (f) { f.value = ''; f.removeAttribute('autofocus'); }); return r; }
			function say(text, err) { msg.hidden = false; msg.textContent = text; msg.classList.toggle('is-error', !!err); }
			function current() { return Array.prototype.filter.call(rows.querySelectorAll('.si-faq-row'), function (r) { return r.querySelector('input').value.trim() !== '' || r.querySelector('textarea').value.trim() !== ''; }); }
			/* Questions from almost any shape an AI may return: our format, a plain list, other key names, schema.org FAQPage. */
			function parse(text) {
				text = String(text).replace(/^\uFEFF/, '').replace(/```(?:json)?/gi, '').trim();
				var s = text.search(/[\[{]/), e = Math.max(text.lastIndexOf('}'), text.lastIndexOf(']'));
				if (s < 0 || e < s) throw new Error('json');
				var d = JSON.parse(text.slice(s, e + 1));
				var list = Array.isArray(d) ? d : (d.faq || d.FAQ || d.questions || d.items || d.mainEntity || d['въпроси'] || []);
				var pick = function (o, keys) { for (var i = 0; i < keys.length; i++) { var v = o[keys[i]]; if (v && typeof v === 'object') v = v.text || v.value || ''; if (v) return String(v).trim(); } return ''; };
				return (Array.isArray(list) ? list : []).map(function (o) {
					return o && typeof o === 'object' ? { q: pick(o, ['q', 'question', 'Question', 'въпрос', 'Въпрос', 'name', 'title']).slice(0, 200), a: pick(o, ['a', 'answer', 'Answer', 'отговор', 'Отговор', 'acceptedAnswer', 'text']).slice(0, 2000) } : null;
				}).filter(function (x) { return x && x.q && x.a; }).slice(0, 30);
			}
			box.addEventListener('click', function (e) {
				var t = e.target.closest('button');
				if (!t) return;
				if (t.classList.contains('si-faq-add')) { var r = blank(); rows.appendChild(r); r.querySelector('input').focus(); }
				if (t.classList.contains('si-faq-remove')) { var row = t.closest('.si-faq-row'); if (rows.children.length > 1) { row.remove(); } else { row.querySelectorAll('input,textarea').forEach(function (f) { f.value = ''; }); } }
				if (t.classList.contains('si-faq-download')) {
					var tpl = JSON.parse(box.dataset.template), now = [];
					current().forEach(function (r) { now.push({ q: r.querySelector('input').value.trim(), a: r.querySelector('textarea').value.trim() }); });
					if (now.length) tpl.faq = now; // what is in the editor right now, incl. unsaved changes
					var blob = new Blob([JSON.stringify(tpl, null, 2)], { type: 'application/json' }), a = document.createElement('a');
					a.href = URL.createObjectURL(blob); a.download = box.dataset.file || 'faq.json'; document.body.appendChild(a); a.click();
					setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
				}
				if (t.classList.contains('si-faq-upload')) { file.value = ''; file.click(); }
			});
			file.addEventListener('change', function () {
				var f = file.files && file.files[0];
				if (!f) return;
				var rd = new FileReader();
				rd.onload = function () {
					var list;
					try { list = parse(rd.result); } catch (err) { say(T.bad, true); return; }
					if (!list.length) { say(T.empty, true); return; }
					var have = current(), replace = !have.length || window.confirm(T.replace);
					var tplRow = blank();
					if (replace) { rows.innerHTML = ''; } else { Array.prototype.forEach.call(rows.querySelectorAll('.si-faq-row'), function (r) { if (have.indexOf(r) < 0) r.remove(); }); }
					list.forEach(function (it) { var r = tplRow.cloneNode(true); r.querySelector('input').value = it.q; r.querySelector('textarea').value = it.a; rows.appendChild(r); });
					say((T.loaded || '%d').replace('%d', list.length));
				};
				rd.readAsText(f, 'UTF-8');
			});
		});
		</script>
		<?php
	}

	public static function save_product( $post_id, $post ) {
		if ( ! isset( $_POST['si_faq_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['si_faq_nonce'] ), 'si_faq_save' ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$rows = self::clean( $_POST['si_faq'] ?? array() ); // phpcs:ignore – sanitised in clean()
		$rows ? update_post_meta( $post_id, self::META, $rows ) : delete_post_meta( $post_id, self::META );
	}

	public static function term_fields( $term ) {
		echo '<tr class="form-field"><th scope="row">' . esc_html__( 'Questions and answers (IZOT)', 'store-insights' ) . '</th><td>';
		wp_nonce_field( 'si_faq_save', 'si_faq_nonce' );
		self::editor( self::get( 'term', $term->term_id ), array(
			'for'   => 'term',
			'id'    => (int) $term->term_id,
			'name'  => $term->name,
			'url'   => is_wp_error( get_term_link( $term ) ) ? '' : get_term_link( $term ),
			'about' => $term->description,
		) );
		echo '</td></tr>';
	}

	public static function save_term( $term_id ) {
		if ( ! isset( $_POST['si_faq_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['si_faq_nonce'] ), 'si_faq_save' ) || ! current_user_can( 'manage_product_terms' ) ) {
			return;
		}
		$rows = self::clean( $_POST['si_faq'] ?? array() ); // phpcs:ignore
		$rows ? update_term_meta( $term_id, self::META, $rows ) : delete_term_meta( $term_id, self::META );
	}

	/* ---------- Shop ---------- */

	private static $shown = array();

	private static function html( $rows ) {
		self::$shown = array_merge( self::$shown, $rows );
		$out = '<div class="si-faq">';
		foreach ( $rows as $r ) {
			$out .= '<details class="si-faq-item"><summary>' . esc_html( $r['q'] ) . '</summary><div class="si-faq-answer">' . wpautop( wp_kses_post( $r['a'] ) ) . '</div></details>';
		}
		$out .= '</div><style>.si-faq{margin:10px 0}.si-faq-item{border-bottom:1px solid rgba(0,0,0,.1);padding:10px 0}.si-faq-item summary{cursor:pointer;font-weight:600;list-style-position:outside}.si-faq-answer{padding:8px 0 0}.si-faq-answer p:last-child{margin-bottom:0}</style>';
		return $out;
	}

	public static function product_tab( $tabs ) {
		global $product;
		if ( $product instanceof WC_Product && self::get( 'product', $product->get_id() ) ) {
			$tabs['si_faq'] = array(
				'title'    => __( 'Questions and answers', 'store-insights' ),
				'priority' => 25,
				'callback' => function () use ( $product ) {
					echo '<h2>' . esc_html__( 'Questions and answers', 'store-insights' ) . '</h2>' . self::html( self::get( 'product', $product->get_id() ) ); // phpcs:ignore
				},
			);
		}
		return $tabs;
	}

	public static function category_block() {
		if ( ! is_product_category() ) {
			return;
		}
		$term = get_queried_object();
		$rows = $term ? self::get( 'term', $term->term_id ) : array();
		if ( $rows ) {
			echo '<section class="si-faq-category"><h2>' . esc_html__( 'Questions and answers', 'store-insights' ) . '</h2>' . self::html( $rows ) . '</section>'; // phpcs:ignore
		}
	}

	/** FAQPage structured data for the questions shown on this page. */
	public static function schema() {
		if ( ! self::$shown ) {
			return;
		}
		$data = array(
			'@context'   => 'https://schema.org',
			'@type'      => 'FAQPage',
			'mainEntity' => array_map( function ( $r ) {
				return array( '@type' => 'Question', 'name' => $r['q'], 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => wp_strip_all_tags( $r['a'] ) ) );
			}, self::$shown ),
		);
		echo '<script type="application/ld+json">' . wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . '</script>' . "\n";
	}

	/* ---------- Suggestions from real searches ---------- */

	/**
	 * Question-type searches (Google Search Console + searches on the site) with the page they belong to.
	 * Returns [ [question, impressions, kind(product|term), id, title, edit_url, has_answer] … ].
	 */
	public static function suggestions( $from, $to, $limit = 30 ) {
		global $wpdb;
		$t   = SI_Install::tables();
		$out = array();
		if ( ! SI_GSC::is_connected() ) {
			return $out;
		}
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT query, page, SUM(impressions) i FROM {$t['keywords']} WHERE day >= %s AND day < %s GROUP BY query, page ORDER BY i DESC LIMIT 2000",
			$from,
			$to
		) );
		$seen = array();
		foreach ( $rows as $r ) {
			if ( isset( $seen[ $r->query ] ) || ! in_array( SI_SEO::intent( $r->query ), array( 'question', 'compare', 'howto' ), true ) || SI_SEO::is_brand( $r->query ) ) {
				continue;
			}
			$target = self::target( $r->page );
			if ( ! $target ) {
				continue;
			}
			$seen[ $r->query ] = 1;
			// Compared without case and question marks: “Каква температура за PETG?” = “каква температура за petg”.
			$norm     = function ( $q ) {
				return trim( mb_strtolower( rtrim( trim( (string) $q ), '?' ) ) );
			};
			$has      = in_array( $norm( $r->query ), array_map( $norm, wp_list_pluck( self::get( $target[0], $target[1] ), 'q' ) ), true );
			$out[]    = array( SI_SEO::nice_phrase( rtrim( $r->query, '?' ) ) . ( 'question' === SI_SEO::intent( $r->query ) ? '?' : '' ), (int) $r->i, $target[0], $target[1], $target[2], $target[3], $has );
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/** The product or category behind a page path: [kind, id, title, edit_url] or null. */
	public static function target( $path ) {
		$url = home_url( $path );
		$pid = url_to_postid( $url );
		if ( $pid && 'product' === get_post_type( $pid ) ) {
			return array( 'product', $pid, get_the_title( $pid ), get_edit_post_link( $pid, 'raw' ) );
		}
		$perm = (array) get_option( 'woocommerce_permalinks', array() );
		$base = trim( (string) ( $perm['category_base'] ?? '' ), '/' );
		$base = '' !== $base ? $base : _x( 'product-category', 'slug', 'woocommerce' );
		if ( preg_match( '#/' . preg_quote( $base, '#' ) . '/(?:.*/)?([^/]+)/?$#u', rawurldecode( $path ), $m ) ) {
			$term = get_term_by( 'slug', $m[1], 'product_cat' );
			if ( $term ) {
				return array( 'term', (int) $term->term_id, $term->name, get_edit_term_link( $term->term_id, 'product_cat' ) );
			}
		}
		return null;
	}
	/* ---------- Bulk: batches for an AI assistant ---------- */

	/**
	 * Products / categories without questions and answers – or, with $below > 0, with fewer than $below questions.
	 * Best sellers (or the largest categories) first.
	 */
	public static function missing( $kind, $limit, $below = 0 ) {
		if ( $below > 0 ) {
			return self::fewer( $kind, $limit, $below );
		}
		if ( 'term' === $kind ) {
			$terms = get_terms( array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
				'orderby'    => 'count',
				'order'      => 'DESC',
				'number'     => $limit,
				'exclude'    => array( (int) get_option( 'default_product_cat' ) ),
				'meta_query' => array( array( 'key' => self::META, 'compare' => 'NOT EXISTS' ) ), // phpcs:ignore
			) );
			return is_wp_error( $terms ) ? array() : $terms;
		}
		return get_posts( array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => $limit,
			// Sorted by sales; products without the sales field are kept too (at the end), not dropped.
			'meta_query'     => array( // phpcs:ignore
				'relation' => 'AND',
				array(
					'relation' => 'OR',
					'sales'    => array( 'key' => 'total_sales', 'type' => 'NUMERIC', 'compare' => 'EXISTS' ),
					array( 'key' => 'total_sales', 'compare' => 'NOT EXISTS' ),
				),
				array( 'key' => self::META, 'compare' => 'NOT EXISTS' ),
			),
			'orderby'        => array( 'sales' => 'DESC', 'ID' => 'DESC' ),
		) );
	}

	/** Items with fewer than $below questions (none included), in the same order as missing(). */
	private static function fewer( $kind, $limit, $below ) {
		$out = array();
		if ( 'term' === $kind ) {
			$terms = get_terms( array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
				'orderby'    => 'count',
				'order'      => 'DESC',
				'exclude'    => array( (int) get_option( 'default_product_cat' ) ),
			) );
			foreach ( is_wp_error( $terms ) ? array() : $terms as $t ) {
				if ( count( self::get( 'term', $t->term_id ) ) < $below ) {
					$out[] = $t;
					if ( count( $out ) >= $limit ) {
						break;
					}
				}
			}
			return $out;
		}
		$ids = get_posts( array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => array( // phpcs:ignore
				'relation' => 'OR',
				'sales'    => array( 'key' => 'total_sales', 'type' => 'NUMERIC', 'compare' => 'EXISTS' ),
				array( 'key' => 'total_sales', 'compare' => 'NOT EXISTS' ),
			),
			'orderby'        => array( 'sales' => 'DESC', 'ID' => 'DESC' ),
		) );
		foreach ( $ids as $id ) {
			if ( count( self::get( 'product', $id ) ) < $below ) {
				$out[] = get_post( $id );
				if ( count( $out ) >= $limit ) {
					break;
				}
			}
		}
		return $out;
	}

	/** How many items have fewer than $below questions. */
	public static function count_below( $kind, $below ) {
		return count( self::fewer( $kind, PHP_INT_MAX, $below ) );
	}

	/** How many have / do not have questions and answers. */
	public static function counts() {
		global $wpdb;
		$all_p  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish'" );
		$with_p = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = 'product' AND p.post_status = 'publish'", self::META ) );
		$cats   = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => true, 'fields' => 'ids', 'exclude' => array( (int) get_option( 'default_product_cat' ) ) ) );
		$cats   = is_wp_error( $cats ) ? array() : $cats;
		$with_t = 0;
		foreach ( $cats as $id ) {
			if ( get_term_meta( $id, self::META, true ) ) {
				$with_t++;
			}
		}
		return array( 'product' => array( $with_p, $all_p ), 'term' => array( $with_t, count( $cats ) ) );
	}

	/** One JSON with up to $limit items without questions, ready for ChatGPT / Claude / Gemini. */
	public static function batch( $kind, $limit, $below = 0 ) {
		$asked = array();
		if ( SI_GSC::is_connected() ) {
			foreach ( self::suggestions( gmdate( 'Y-m-d', time() - 90 * DAY_IN_SECONDS ), gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ), 1000 ) as $sg ) {
				$asked[ $sg[2] . ':' . $sg[3] ][] = $sg[0];
			}
		}
		$items = array();
		$have = function ( $k, $id ) use ( $below ) {
			return $below > 0 ? array_column( self::get( $k, $id ), 'q' ) : array();
		};
		foreach ( self::missing( $kind, $limit, $below ) as $obj ) {
			if ( 'term' === $kind ) {
				$link    = get_term_link( $obj );
				$items[] = array(
					'id'                   => (int) $obj->term_id,
					'type'                 => 'category',
					'name'                 => $obj->name,
					'url'                  => is_wp_error( $link ) ? '' : $link,
					'about'                => trim( mb_substr( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $obj->description ) ), 0, 500 ) ),
					'questions_people_ask' => array_slice( $asked[ 'term:' . $obj->term_id ] ?? array(), 0, 10 ),
					'existing_questions'   => $have( 'term', $obj->term_id ),
					'faq'                  => array(),
				);
			} else {
				$p = wc_get_product( $obj->ID );
				if ( ! $p ) {
					continue;
				}
				$attrs = array();
				foreach ( $p->get_attributes() as $a ) {
					if ( $a->get_visible() ) {
						$attrs[] = wc_attribute_label( $a->get_name() ) . ': ' . ( $a->is_taxonomy() ? implode( ', ', wc_get_product_terms( $p->get_id(), $a->get_name(), array( 'fields' => 'names' ) ) ) : implode( ', ', $a->get_options() ) );
					}
				}
				$items[] = array(
					'id'                   => $p->get_id(),
					'type'                 => 'product',
					'name'                 => wp_strip_all_tags( $p->get_name() ),
					'url'                  => $p->get_permalink(),
					'about'                => trim( mb_substr( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $p->get_short_description() ? $p->get_short_description() : $p->get_description() ) ), 0, 500 ) ),
					'attributes'           => $attrs,
					'questions_people_ask' => array_slice( $asked[ 'product:' . $p->get_id() ] ?? array(), 0, 10 ),
					'existing_questions'   => $have( 'product', $p->get_id() ),
					'faq'                  => array(),
				);
			}
		}
		return array(
			'format'       => 'izot-faq-batch',
			'version'      => 1,
			'shop'         => get_bloginfo( 'name' ),
			'instructions' => __( 'For EACH item in “items” fill in “faq” with 4–6 questions that buyers really ask about it, with short, accurate answers (2–4 sentences, no advertising, no invented facts – if you are not sure about a technical value, give general advice instead). Use “questions_people_ask” first – these are real Google searches. Keep “id” and “type” of every item unchanged. Reply only with this JSON, in the same structure, in Bulgarian.', 'store-insights' )
				. ( $below > 0 ? ' ' . __( '“existing_questions” are already on the page: write only NEW questions that are not among them (not even reworded), so that the item has at least 6 in total. Do not repeat the existing ones in “faq”.', 'store-insights' ) : '' ),
			'example'      => array( array( 'q' => __( 'Example question that buyers ask?', 'store-insights' ), 'a' => __( 'A short, accurate answer in 2–4 sentences.', 'store-insights' ) ) ),
			'items'        => $items,
		);
	}

	/** Questions from one item, whatever key names the AI used. */
	private static function pick_rows( $list ) {
		$get = function ( $o, $keys ) {
			foreach ( $keys as $k ) {
				if ( isset( $o[ $k ] ) ) {
					$v = $o[ $k ];
					if ( is_array( $v ) ) {
						$v = $v['text'] ?? ( $v['value'] ?? '' );
					}
					if ( '' !== trim( (string) $v ) ) {
						return trim( (string) $v );
					}
				}
			}
			return '';
		};
		$out = array();
		foreach ( (array) $list as $o ) {
			if ( ! is_array( $o ) ) {
				continue;
			}
			$q = sanitize_text_field( mb_substr( $get( $o, array( 'q', 'question', 'Question', 'въпрос', 'Въпрос', 'name' ) ), 0, 200 ) );
			$a = wp_kses_post( mb_substr( $get( $o, array( 'a', 'answer', 'Answer', 'отговор', 'Отговор', 'acceptedAnswer', 'text' ) ), 0, 2000 ) );
			if ( '' !== $q && '' !== trim( wp_strip_all_tags( $a ) ) ) {
				$out[] = array( 'q' => $q, 'a' => $a );
			}
		}
		return array_slice( $out, 0, 30 );
	}

	/**
	 * Saves an AI reply (the batch JSON, also wrapped in ```json or with text around it).
	 * $replace: replace existing questions (otherwise add after them). Returns [saved, skipped, messages].
	 */
	public static function import_batch( $text, $replace = false ) {
		$text = preg_replace( '/^\xEF\xBB\xBF|```(?:json)?/i', '', (string) $text );
		$s    = strcspn( $text, '[{' );
		$e    = max( (int) strrpos( $text, '}' ), (int) strrpos( $text, ']' ) );
		$data = $e > $s ? json_decode( substr( $text, $s, $e - $s + 1 ), true ) : null;
		if ( ! is_array( $data ) ) {
			return array( 0, 0, array( __( 'The file could not be read as JSON.', 'store-insights' ) ) );
		}
		$items = isset( $data['items'] ) ? $data['items'] : ( array_keys( $data ) === range( 0, count( $data ) - 1 ) ? $data : array() );
		$saved = 0;
		$skip  = 0;
		$notes = array();
		foreach ( (array) $items as $it ) {
			if ( ! is_array( $it ) || empty( $it['id'] ) ) {
				$skip++;
				continue;
			}
			$id   = absint( $it['id'] );
			$term = in_array( strtolower( (string) ( $it['type'] ?? 'product' ) ), array( 'category', 'term', 'product_cat', 'категория' ), true );
			$rows = self::pick_rows( $it['faq'] ?? ( $it['questions'] ?? array() ) );
			if ( ! $rows ) {
				$skip++;
				continue;
			}
			if ( $term ) {
				$t = get_term( $id, 'product_cat' );
				if ( ! $t || is_wp_error( $t ) || ! current_user_can( 'manage_product_terms' ) ) {
					/* translators: %d: id */
					$notes[] = sprintf( __( 'Category #%d not found – skipped.', 'store-insights' ), $id );
					$skip++;
					continue;
				}
				$old = $replace ? array() : self::get( 'term', $id );
				update_term_meta( $id, self::META, array_slice( array_merge( $old, $rows ), 0, 30 ) );
			} else {
				if ( 'product' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
					/* translators: %d: id */
					$notes[] = sprintf( __( 'Product #%d not found – skipped.', 'store-insights' ), $id );
					$skip++;
					continue;
				}
				$old = $replace ? array() : self::get( 'product', $id );
				update_post_meta( $id, self::META, array_slice( array_merge( $old, $rows ), 0, 30 ) );
			}
			$saved++;
		}
		return array( $saved, $skip, $notes );
	}
}
