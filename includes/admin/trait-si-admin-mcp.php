<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – connection for AI assistants (Settings → Connect AI) and the review of their proposals
 * (Keywords → Changes from AI). Part of class SI_Admin (used as a trait).
 * Design 3.1.1: the Insights components (cards, panels, choice cards, pills) and a few conveniences –
 * a three-step setup, copy buttons, Claude/ChatGPT instructions as tabs, ready prompts, one-click
 * approve/reject per change and length meters for SEO titles and descriptions.
 */
trait SI_Admin_Mcp {

	/* ---------- Settings → Connect AI ---------- */

	/** Ready questions for the AI (copy with one click). */
	private static function mcp_prompts() {
		return array(
			__( 'Find the pages closest to the top of Google and improve the first three.', 'store-insights' ),
			__( 'Check the SEO titles and meta descriptions of the best-selling products and propose better ones.', 'store-insights' ),
			__( 'Add questions and answers to the five most visited products.', 'store-insights' ),
			__( 'Write alt texts for the product images that have none.', 'store-insights' ),
			__( 'Why are customers leaving their carts? Look at the abandoned carts and the checkout errors and tell me what to fix first.', 'store-insights' ),
			__( 'Which traffic sources and pages bring orders, and how visible is the shop for ChatGPT and other AI assistants?', 'store-insights' ),
			__( 'Write SEO titles, meta descriptions and image alt texts for all products in one category.', 'store-insights' ),
			__( 'Write a blog article that helps customers choose between our most popular products.', 'store-insights' ),
			__( 'Which products and traffic sources bring the most profit, and which ones do we sell at a loss?', 'store-insights' ),
		);
	}

	private static function section_mcp() {
		$uid     = get_current_user_id();
		$new     = get_transient( 'si_mcp_new_' . $uid );
		$keys    = SI_MCP::keys();
		$pending = SI_AI_Changes::count_pending();
		$applied = 0;
		foreach ( SI_AI_Changes::rows( 'history', 500 ) as $h ) {
			$applied += 'applied' === $h->status ? 1 : 0;
		}
		$last = 0;
		foreach ( $keys as $k ) {
			$last = max( $last, (int) $k['last'] );
		}
		$review = self::url( array( 'tab' => 'seo' ) ) . '#si-ai-review';

		if ( isset( $_GET['si_revoked'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'The connection was removed – that address no longer works.', 'store-insights' ) . '</p></div>';
		}

		echo '<p class="si-shield-intro">' . esc_html__( 'Give an AI assistant one address and it can work on the SEO of the shop directly: it sees the pages close to the top of Google, their searches and problems, reads products and articles, and proposes better titles, descriptions, texts, questions and answers, image alt texts and related products.', 'store-insights' ) . '</p>';

		self::cards( array(
			array( __( 'Connections', 'store-insights' ), self::n( count( $keys ) ), $last ? sprintf( /* translators: %s: time */ __( 'last used %s ago', 'store-insights' ), human_time_diff( $last ) ) : __( 'not used yet', 'store-insights' ) ),
			array( __( 'Waiting for you', 'store-insights' ), $pending ? '<a class="si-mcp-pending" href="' . esc_url( $review ) . '">' . esc_html( self::n( $pending ) ) . '</a>' : '0', $pending ? __( 'changes to review', 'store-insights' ) : __( 'nothing to review', 'store-insights' ) ),
			array( __( 'Applied changes', 'store-insights' ), self::n( $applied ), __( 'can be reverted', 'store-insights' ) ),
		) );

		// The new address – shown once.
		if ( $new ) {
			delete_transient( 'si_mcp_new_' . $uid );
			echo '<div class="si-panel si-mcp-new" role="status"><div class="si-mcp-new-head"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><h3>' . esc_html__( 'Your connection address is ready', 'store-insights' ) . '</h3></div>';
			echo '<div class="si-mcp-url"><input type="text" readonly value="' . esc_attr( $new ) . '" aria-label="' . esc_attr__( 'Connection address', 'store-insights' ) . '"><button type="button" class="button button-primary si-copy" data-copied="' . esc_attr__( 'Copied ✓', 'store-insights' ) . '">' . esc_html__( 'Copy', 'store-insights' ) . '</button></div>';
			echo '<p class="si-mcp-warn"><span class="dashicons dashicons-lock" aria-hidden="true"></span> ' . esc_html__( 'Copy it now – it is shown only once. Anyone with this address can read the shop content and propose changes (they still need your approval), so do not share it.', 'store-insights' ) . '</p></div>';
		}

		// Three steps (a real sequence, so they are numbered).
		echo '<ol class="si-mcp-steps">';
		echo '<li class="' . ( $keys ? 'is-done' : 'is-now' ) . '"><span class="si-mcp-step-n" aria-hidden="true">1</span><div><strong>' . esc_html__( 'Create an address', 'store-insights' ) . '</strong><span>' . esc_html__( 'One for each AI or device – each can be removed on its own.', 'store-insights' ) . '</span></div></li>';
		echo '<li class="' . ( $keys ? ( $last ? 'is-done' : 'is-now' ) : '' ) . '"><span class="si-mcp-step-n" aria-hidden="true">2</span><div><strong>' . esc_html__( 'Add it in Claude or ChatGPT', 'store-insights' ) . '</strong><span>' . esc_html__( 'As a custom connector – see the steps below.', 'store-insights' ) . '</span></div></li>';
		echo '<li class="' . ( $last ? ( $pending || $applied ? 'is-done' : 'is-now' ) : '' ) . '"><span class="si-mcp-step-n" aria-hidden="true">3</span><div><strong>' . esc_html__( 'Ask and approve', 'store-insights' ) . '</strong><span>' . esc_html__( 'The proposals wait in Keywords → Changes from AI.', 'store-insights' ) . '</span></div></li>';
		echo '</ol>';

		echo '<div class="si-callout si-mcp-safe"><span class="dashicons dashicons-shield" aria-hidden="true"></span><p><strong>' . esc_html__( 'Nothing changes without you:', 'store-insights' ) . '</strong> ' . esc_html__( 'every change of the AI waits in Keywords → Changes from AI, where you see before and after and approve or reject it. Approved changes can be reverted.', 'store-insights' ) . '</p></div>';

		// Create.
		echo '<div class="si-panel"><h3 class="si-panel-title">' . esc_html__( 'Create an address', 'store-insights' ) . '</h3>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="si-mcp-create"><input type="hidden" name="action" value="si_mcp_create">';
		wp_nonce_field( 'si_mcp_create' );
		echo '<label class="screen-reader-text" for="si-mcp-label">' . esc_html__( 'Name of the connection', 'store-insights' ) . '</label><input id="si-mcp-label" type="text" name="label" required maxlength="60" placeholder="' . esc_attr__( 'e.g. Claude – my laptop', 'store-insights' ) . '"> <button type="submit" class="button button-primary">' . esc_html__( 'Create an address', 'store-insights' ) . '</button></form></div>';

		// Connections.
		$rows = array();
		foreach ( $keys as $id => $k ) {
			$u      = get_user_by( 'id', (int) $k['user'] );
			$rows[] = array(
				'<strong>' . esc_html( $k['label'] ) . '</strong><br><span class="si-muted">' . esc_html( $u ? $u->display_name : '—' ) . '</span>',
				esc_html( wp_date( 'j M Y', (int) $k['created'] ) ),
				$k['last'] ? '<span class="si-shield-tag is-safe">' . esc_html( sprintf( /* translators: %s: time */ __( '%s ago', 'store-insights' ), human_time_diff( (int) $k['last'] ) ) ) . '</span>' : '<span class="si-muted">' . esc_html__( 'not used yet', 'store-insights' ) . '</span>',
				esc_html( self::n( (int) $k['calls'] ) ),
				'<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="si-inline-form" onsubmit="return confirm(' . esc_attr( wp_json_encode( __( 'Remove this connection? The AI will lose access at once.', 'store-insights' ) ) ) . ')"><input type="hidden" name="action" value="si_mcp_revoke"><input type="hidden" name="id" value="' . esc_attr( $id ) . '">' . wp_nonce_field( 'si_mcp_revoke', '_wpnonce', true, false ) . '<button type="submit" class="button button-small si-btn-danger">' . esc_html__( 'Remove', 'store-insights' ) . '</button></form>',
			);
		}
		echo '<h3 class="si-shield-h">' . esc_html__( 'Connections', 'store-insights' ) . '</h3>';
		self::table( array( __( 'Name', 'store-insights' ), __( 'Created', 'store-insights' ), __( 'Last used', 'store-insights' ), __( 'Calls', 'store-insights' ), '' ), $rows, __( 'No connections yet – create the first address above.', 'store-insights' ) );

		// How to connect – Claude / ChatGPT as tabs.
		echo '<h3 class="si-shield-h">' . esc_html__( 'How to connect', 'store-insights' ) . '</h3>';
		echo '<div class="si-panel si-mcp-how" data-si-mcp-tabs><div class="si-mcp-tabs" role="tablist">';
		echo '<button type="button" role="tab" aria-selected="true" data-tab="claude">Claude</button><button type="button" role="tab" aria-selected="false" data-tab="chatgpt">ChatGPT</button></div>';
		echo '<ol class="si-mcp-howto" data-pane="claude">';
		echo '<li>' . esc_html__( 'claude.ai (or the Claude Desktop app) → Settings → Connectors → Add custom connector.', 'store-insights' ) . '</li>';
		echo '<li>' . esc_html__( 'Name: “IZOT SEO”; Remote MCP server URL: the address above. Leave OAuth empty and press Add.', 'store-insights' ) . '</li>';
		echo '<li>' . esc_html__( 'In a new chat turn the connector on (the “+” or tools menu) and write for example: “Find the pages closest to the top of Google and improve the first three.”', 'store-insights' ) . '</li></ol>';
		echo '<ol class="si-mcp-howto" data-pane="chatgpt" hidden>';
		echo '<li>' . esc_html__( 'Settings → Apps & Connectors → Advanced settings → turn on Developer mode.', 'store-insights' ) . '</li>';
		echo '<li>' . esc_html__( 'Create (connector): name “IZOT SEO”, MCP Server URL: the address above, Authentication: No authentication.', 'store-insights' ) . '</li>';
		echo '<li>' . esc_html__( 'In a chat choose Developer mode and the connector, and ask the same way.', 'store-insights' ) . '</li></ol>';
		echo '<p class="si-muted si-mcp-plan">' . esc_html__( 'Connectors and Developer mode depend on the plan of your Claude or ChatGPT account. The AI acts with the rights of the user who created the address.', 'store-insights' ) . '</p></div>';

		// Ready prompts.
		echo '<h3 class="si-shield-h">' . esc_html__( 'What to ask', 'store-insights' ) . '</h3><ul class="si-mcp-prompts">';
		foreach ( self::mcp_prompts() as $p ) {
			echo '<li><span>' . esc_html( $p ) . '</span><button type="button" class="button button-small si-copy" data-text="' . esc_attr( $p ) . '" data-copied="' . esc_attr__( 'Copied ✓', 'store-insights' ) . '">' . esc_html__( 'Copy', 'store-insights' ) . '</button></li>';
		}
		echo '</ul>';
		self::mcp_script();
	}

	/** Copy buttons and the Claude/ChatGPT tabs. */
	private static function mcp_script() {
		?>
		<script>
		( function () {
			document.querySelectorAll( '.si-copy' ).forEach( function ( b ) {
				b.addEventListener( 'click', function () {
					var field = b.previousElementSibling && b.previousElementSibling.tagName === 'INPUT' ? b.previousElementSibling : null;
					var text  = b.dataset.text || ( field ? field.value : '' );
					var done  = function () { var t = b.textContent; b.textContent = b.dataset.copied || '✓'; b.classList.add( 'is-copied' ); setTimeout( function () { b.textContent = t; b.classList.remove( 'is-copied' ); }, 1800 ); };
					if ( navigator.clipboard && navigator.clipboard.writeText ) { navigator.clipboard.writeText( text ).then( done ); }
					else if ( field ) { field.select(); document.execCommand( 'copy' ); done(); }
				} );
			} );
			document.querySelectorAll( '.si-mcp-url input' ).forEach( function ( i ) { i.addEventListener( 'focus', function () { i.select(); } ); } );
			document.querySelectorAll( '[data-si-mcp-tabs]' ).forEach( function ( box ) {
				box.querySelectorAll( '[role=tab]' ).forEach( function ( t ) {
					t.addEventListener( 'click', function () {
						box.querySelectorAll( '[role=tab]' ).forEach( function ( x ) { x.setAttribute( 'aria-selected', x === t ? 'true' : 'false' ); } );
						box.querySelectorAll( '[data-pane]' ).forEach( function ( p ) { p.hidden = p.dataset.pane !== t.dataset.tab; } );
					} );
				} );
			} );
		} )();
		</script>
		<?php
	}

	public static function mcp_create() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_mcp_create' );
		$url = SI_MCP::create_key( sanitize_text_field( wp_unslash( $_POST['label'] ?? 'AI' ) ) );
		set_transient( 'si_mcp_new_' . get_current_user_id(), $url, 10 * MINUTE_IN_SECONDS );
		wp_safe_redirect( self::url( array( 'tab' => 'settings', 'section' => 'mcp' ) ) );
		exit;
	}

	public static function mcp_revoke() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_mcp_revoke' );
		SI_MCP::revoke( sanitize_key( wp_unslash( $_POST['id'] ?? '' ) ) );
		wp_safe_redirect( self::url( array( 'tab' => 'settings', 'section' => 'mcp', 'si_revoked' => 1 ) ) );
		exit;
	}

	/* ---------- Keywords → Changes from AI ---------- */

	private static function ai_kind_label( $r ) {
		$m = array(
			'meta/title'                => __( 'SEO title', 'store-insights' ),
			'meta/description'          => __( 'Meta description', 'store-insights' ),
			'content/content'           => __( 'Description / text', 'store-insights' ),
			'content/short_description' => __( 'Short description', 'store-insights' ),
			'faq/faq'                   => __( 'Questions and answers', 'store-insights' ),
			'alt/alt'                   => __( 'Image alt text', 'store-insights' ),
			'linked/upsells'            => __( 'Up-sells', 'store-insights' ),
			'linked/cross_sells'        => __( 'Cross-sells', 'store-insights' ),
			'article/post'              => __( 'New blog article (draft)', 'store-insights' ),
		);
		return $m[ $r->kind . '/' . $r->field ] ?? $r->kind;
	}

	private static function ai_kind_icon( $r ) {
		$m = array( 'meta' => 'dashicons-search', 'content' => 'dashicons-editor-paragraph', 'faq' => 'dashicons-editor-help', 'alt' => 'dashicons-format-image', 'linked' => 'dashicons-admin-links', 'article' => 'dashicons-welcome-write-blog' );
		return $m[ $r->kind ] ?? 'dashicons-lightbulb';
	}

	/** Length of an SEO title / description with a meter: green in the range search engines show in full. */
	private static function ai_len( $s, $field ) {
		$n = mb_strlen( (string) $s );
		if ( ! $n ) {
			return '';
		}
		list( $lo, $hi ) = 'title' === $field ? array( 30, 60 ) : array( 120, 160 );
		$cls = $n < $lo ? 'is-short' : ( $n > $hi ? 'is-long' : 'is-ok' );
		/* translators: 1: characters, 2: min, 3: max */
		$tip = sprintf( __( '%1$d characters – ideal %2$d–%3$d', 'store-insights' ), $n, $lo, $hi );
		return '<span class="si-ai-len ' . $cls . '" title="' . esc_attr( $tip ) . '"><span class="si-ai-len-bar"><i style="width:' . esc_attr( min( 100, round( 100 * $n / ( $hi * 1.2 ) ) ) ) . '%"></i></span><b>' . (int) $n . '</b></span>';
	}

	/** Before → after of one change, readable. */
	private static function ai_diff( $r ) {
		$box    = function ( $label, $html, $cls ) {
			return '<div class="si-ai-side ' . $cls . '"><span class="si-ai-tag">' . esc_html( $label ) . '</span>' . $html . '</div>';
		};
		$before = __( 'Now', 'store-insights' );
		$after  = __( 'Proposed', 'store-insights' );
		switch ( $r->kind ) {
			case 'meta':
			case 'alt':
				$len = function ( $s ) use ( $r ) {
					return 'meta' === $r->kind ? self::ai_len( $s, $r->field ) : '';
				};
				$o   = '' === (string) $r->old ? '<em class="si-muted">' . ( 'alt' === $r->kind ? esc_html__( 'empty', 'store-insights' ) : esc_html__( 'empty – built automatically', 'store-insights' ) ) . '</em>' : '<span class="si-ai-val">' . esc_html( (string) $r->old ) . '</span>' . $len( $r->old );
				$img = 'alt' === $r->kind ? wp_get_attachment_image( (int) $r->object_id, array( 80, 80 ), false, array( 'class' => 'si-ai-thumb' ) ) : '';
				return $img . '<div class="si-ai-cmp">' . $box( $before, $o, 'is-old' ) . $box( $after, '<span class="si-ai-val">' . esc_html( (string) $r->new ) . '</span>' . $len( $r->new ), 'is-new' ) . '</div>';
			case 'content':
				$txt = function ( $h ) {
					// A space before every tag, so “text.</p><h2>Settings” does not become “text.Settings”.
					$t = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( str_replace( '<', ' <', (string) $h ) ) ) );
					return '<div class="si-ai-text">' . esc_html( $t ? $t : '—' ) . '</div><span class="si-ai-words">' . esc_html( sprintf( /* translators: %d: words */ __( '%d words', 'store-insights' ), $t ? count( preg_split( '/\s+/u', $t ) ) : 0 ) ) . '</span>';
				};
				return '<div class="si-ai-cmp">' . $box( $before, $txt( $r->old ), 'is-old' ) . $box( $after, $txt( $r->new ), 'is-new' ) . '</div><details class="si-ai-html"><summary>' . esc_html__( 'How it will look', 'store-insights' ) . '</summary><div class="si-ai-preview">' . wp_kses_post( (string) $r->new ) . '</div></details>';
			case 'faq':
				$list = function ( $rows, $other ) {
					$qs  = array_map( function ( $x ) {
						return $x['q'] ?? '';
					}, (array) $other );
					$out = '';
					foreach ( (array) $rows as $x ) {
						$out .= '<li' . ( in_array( $x['q'] ?? '', $qs, true ) ? '' : ' class="is-diff"' ) . '><strong>' . esc_html( $x['q'] ?? '' ) . '</strong><br>' . esc_html( wp_strip_all_tags( $x['a'] ?? '' ) ) . '</li>';
					}
					return $out ? '<ul class="si-ai-faq">' . $out . '</ul>' : '<em class="si-muted">—</em>';
				};
				return '<div class="si-ai-cmp">' . $box( $before, $list( $r->old, $r->new ), 'is-old' ) . $box( $after, $list( $r->new, $r->old ), 'is-new' ) . '</div>';
			case 'linked':
				$names = function ( $ids, $other ) {
					$out = '';
					foreach ( (array) $ids as $id ) {
						$out .= '<span class="si-ai-chip ' . ( in_array( (int) $id, array_map( 'intval', (array) $other ), true ) ? 'is-same' : 'is-diff' ) . '">' . esc_html( wp_strip_all_tags( get_the_title( (int) $id ) ) ) . '</span>';
					}
					return $out ? $out : '<em class="si-muted">—</em>';
				};
				return '<div class="si-ai-cmp">' . $box( $before, $names( $r->old, $r->new ), 'is-old' ) . $box( $after, $names( $r->new, $r->old ), 'is-new' ) . '</div>';
			case 'article':
				$n     = (array) $r->new;
				$plain = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( str_replace( '<', ' <', (string) ( $n['html'] ?? '' ) ) ) ) );
				$cats  = array_filter( array_map( function ( $c ) {
					$t = get_term( (int) $c, 'category' );
					return $t && ! is_wp_error( $t ) ? $t->name : '';
				}, (array) ( $n['categories'] ?? array() ) ) );
				$row   = function ( $label, $html ) {
					return '' === $html ? '' : '<div><dt>' . esc_html( $label ) . '</dt><dd>' . $html . '</dd></div>';
				};
				$out   = '<dl class="si-ai-art">';
				$out  .= $row( __( 'SEO title', 'store-insights' ), empty( $n['seo_title'] ) ? '' : '<span class="si-ai-val">' . esc_html( $n['seo_title'] ) . '</span>' . self::ai_len( $n['seo_title'], 'title' ) );
				$out  .= $row( __( 'Meta description', 'store-insights' ), empty( $n['seo_description'] ) ? '' : '<span class="si-ai-val">' . esc_html( $n['seo_description'] ) . '</span>' . self::ai_len( $n['seo_description'], 'description' ) );
				$out  .= $row( __( 'Summary', 'store-insights' ), empty( $n['excerpt'] ) ? '' : esc_html( $n['excerpt'] ) );
				$out  .= $row( __( 'Categories', 'store-insights' ), $cats ? esc_html( implode( ', ', $cats ) ) : '' );
				$out  .= $row( __( 'Tags', 'store-insights' ), empty( $n['tags'] ) ? '' : esc_html( implode( ', ', (array) $n['tags'] ) ) );
				/* translators: %d: words */
				$out  .= $row( __( 'Length', 'store-insights' ), esc_html( sprintf( __( '%d words', 'store-insights' ), $plain ? count( preg_split( '/\s+/u', $plain ) ) : 0 ) ) );
				$out  .= '</dl>';
				$out  .= '<details class="si-ai-html"><summary>' . esc_html__( 'Read the article', 'store-insights' ) . '</summary><div class="si-ai-preview"><h2>' . esc_html( $n['title'] ?? '' ) . '</h2>' . wp_kses_post( (string) ( $n['html'] ?? '' ) ) . '</div></details>';
				$out  .= '<p class="si-muted si-ai-art-note">' . esc_html__( 'Approving saves it as a draft in Posts – it is not published. Read it, add an image and publish it yourself.', 'store-insights' ) . '</p>';
				return $out;
		}
		return '';
	}

	private static function ai_review() {
		$pending = SI_AI_Changes::rows( 'pending', SI_AI_Changes::MAX_PENDING );
		$done    = get_transient( 'si_ai_done_' . get_current_user_id() );
		echo '<section id="si-ai-review" class="si-kw-section si-ai-review"><div class="si-kw-head"><h2>' . esc_html__( 'Changes from AI', 'store-insights' ) . '</h2>';
		echo '<p class="si-muted">' . esc_html__( 'What the connected AI assistant proposes. Nothing is changed in the shop until you approve it; approved changes can be reverted below.', 'store-insights' ) . '</p></div>';
		if ( is_array( $done ) ) {
			delete_transient( 'si_ai_done_' . get_current_user_id() );
			echo '<div class="notice notice-success inline"><p>' . esc_html( $done[0] ) . '</p></div>';
		}
		if ( ! SI_MCP::keys() && ! $pending ) {
			echo '<div class="si-panel si-ai-empty"><span class="dashicons dashicons-admin-links" aria-hidden="true"></span><div><strong>' . esc_html__( 'No AI is connected yet.', 'store-insights' ) . '</strong><p class="si-muted">' . esc_html__( 'Connect Claude or ChatGPT and its SEO proposals will appear here for your approval.', 'store-insights' ) . '</p></div><a class="button button-primary" href="' . esc_url( self::url( array( 'tab' => 'settings', 'section' => 'mcp' ) ) ) . '">' . esc_html__( 'Connect AI', 'store-insights' ) . '</a></div>';
		}
		if ( $pending ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="si-ai-form"><input type="hidden" name="action" value="si_ai_decide">';
			wp_nonce_field( 'si_ai_decide' );
			echo '<div class="si-ai-bar"><label class="si-ai-all"><input type="checkbox" checked data-si-ai-all> <span>' . esc_html( sprintf( /* translators: %d: number */ _n( '%d change waits', '%d changes wait', count( $pending ), 'store-insights' ), count( $pending ) ) ) . '</span> <span class="si-muted si-ai-picked"></span></label> <button type="submit" name="do" value="approve" class="button button-primary">' . esc_html__( 'Approve the selected', 'store-insights' ) . '</button> <button type="submit" name="do" value="reject" class="button si-btn-danger">' . esc_html__( 'Reject the selected', 'store-insights' ) . '</button></div>';
			$by = array();
			foreach ( $pending as $r ) {
				$by[ 'article' === $r->kind ? 'article:' . $r->id : $r->object_type . ':' . $r->object_id ][] = $r;
			}
			$keys = SI_MCP::keys();
			foreach ( $by as $group ) {
				$f = $group[0];
				list( $name, $edit, $view ) = SI_AI_Changes::label( $f->object_type, (int) $f->object_id );
				if ( 'article' === $f->kind ) {
					$name = (string) ( $f->new['title'] ?? $name );
				}
				echo '<div class="si-ai-group"><div class="si-ai-group-head"><h3>' . esc_html( $name ) . '</h3><span class="si-ai-links">' . ( $view ? '<a href="' . esc_url( $view ) . '" target="_blank" rel="noopener">' . esc_html__( 'View', 'store-insights' ) . ' ↗</a>' : '' ) . ( $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'store-insights' ) . '</a>' : '' ) . '</span></div>';
				foreach ( $group as $r ) {
					$stale = SI_AI_Changes::stale( $r );
					echo '<div class="si-ai-card"><div class="si-ai-head"><label><input type="checkbox" name="ids[]" value="' . (int) $r->id . '" checked> <span class="dashicons ' . esc_attr( self::ai_kind_icon( $r ) ) . '" aria-hidden="true"></span> <strong>' . esc_html( self::ai_kind_label( $r ) ) . '</strong></label> <span class="si-muted si-ai-meta">' . esc_html( human_time_diff( self::gmt_ts( $r->created_at ) ) ) . ' · ' . esc_html( $keys[ $r->key_id ]['label'] ?? 'AI' ) . '</span>';
					echo '<span class="si-ai-one"><button type="submit" name="one_approve" value="' . (int) $r->id . '" class="button button-small button-primary">' . esc_html__( 'Approve', 'store-insights' ) . '</button> <button type="submit" name="one_reject" value="' . (int) $r->id . '" class="button button-small">' . esc_html__( 'Reject', 'store-insights' ) . '</button></span></div>';
					if ( $r->note ) {
						echo '<p class="si-ai-note"><span class="dashicons dashicons-format-chat" aria-hidden="true"></span> ' . esc_html( $r->note ) . '</p>';
					}
					if ( $stale ) {
						echo '<p class="si-ai-stale"><span class="dashicons dashicons-warning" aria-hidden="true"></span> ' . esc_html__( 'This was changed in the shop after the AI proposed – approving replaces the newer value.', 'store-insights' ) . '</p>';
					}
					echo self::ai_diff( $r ); // phpcs:ignore – escaped inside
					echo '</div>';
				}
				echo '</div>';
			}
			echo '</form>';
			self::ai_review_script();
		} elseif ( SI_MCP::keys() ) {
			echo '<div class="si-panel si-ai-empty is-calm"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><div><strong>' . esc_html__( 'No changes wait for approval.', 'store-insights' ) . '</strong><p class="si-muted">' . esc_html__( 'Ask the AI to improve a page – its proposals appear here.', 'store-insights' ) . '</p></div></div>';
		}
		$hist = SI_AI_Changes::rows( 'history', 30 );
		if ( $hist ) {
			$st   = array( 'applied' => __( 'Applied', 'store-insights' ), 'rejected' => __( 'Rejected', 'store-insights' ), 'reverted' => __( 'Reverted', 'store-insights' ) );
			$tone = array( 'applied' => 'is-safe', 'rejected' => 'is-blocked', 'reverted' => 'is-warn' );
			$rows = array();
			foreach ( $hist as $r ) {
				list( $name, , $view ) = SI_AI_Changes::label( $r->object_type, (int) $r->object_id );
				if ( 'article' === $r->kind && ( ! (int) $r->object_id || 'reverted' === $r->status ) ) {
					$name = (string) ( $r->new['title'] ?? $name );
					$view = 'reverted' === $r->status ? '' : $view;
				}
				$rows[] = array(
					esc_html( wp_date( 'j M, H:i', self::gmt_ts( $r->decided_at ) ) ),
					( $view ? '<a href="' . esc_url( $view ) . '" target="_blank" rel="noopener">' . esc_html( $name ) . '</a>' : esc_html( $name ) ) . '<br><span class="si-muted">' . esc_html( self::ai_kind_label( $r ) ) . '</span>',
					'<span class="si-shield-tag ' . esc_attr( $tone[ $r->status ] ?? '' ) . '">' . esc_html( $st[ $r->status ] ?? $r->status ) . '</span>',
					'applied' === $r->status ? '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="si-inline-form" onsubmit="return confirm(' . esc_attr( wp_json_encode( __( 'Put back the value from before this change?', 'store-insights' ) ) ) . ')"><input type="hidden" name="action" value="si_ai_decide"><input type="hidden" name="do" value="revert"><input type="hidden" name="ids[]" value="' . (int) $r->id . '">' . wp_nonce_field( 'si_ai_decide', '_wpnonce', true, false ) . '<button type="submit" class="button button-small">' . esc_html__( 'Revert', 'store-insights' ) . '</button></form>' : '',
				);
			}
			echo '<h3 class="si-shield-h">' . esc_html__( 'History', 'store-insights' ) . '</h3>';
			self::table( array( __( 'When', 'store-insights' ), __( 'What', 'store-insights' ), __( 'Status', 'store-insights' ), '' ), $rows );
		}
		echo '</section>';
	}

	/** Select all, the counter of selected and the one-click approve/reject buttons of each change. */
	private static function ai_review_script() {
		?>
		<script>
		( function () {
			var form = document.querySelector( '.si-ai-form' );
			if ( ! form ) { return; }
			var all = form.querySelector( '[data-si-ai-all]' ), boxes = form.querySelectorAll( '.si-ai-card input[name="ids[]"]' ), out = form.querySelector( '.si-ai-picked' );
			function count() {
				var n = 0;
				boxes.forEach( function ( c ) { n += c.checked ? 1 : 0; c.closest( '.si-ai-card' ).classList.toggle( 'is-off', ! c.checked ); } );
				if ( out ) { out.textContent = n === boxes.length ? '' : '· ' + n + ' / ' + boxes.length; }
				if ( all ) { all.checked = n === boxes.length; all.indeterminate = n > 0 && n < boxes.length; }
			}
			if ( all ) { all.addEventListener( 'change', function () { boxes.forEach( function ( c ) { c.checked = all.checked; } ); count(); } ); }
			boxes.forEach( function ( c ) { c.addEventListener( 'change', count ); } );
			count();
		} )();
		</script>
		<?php
	}

	public static function ai_decide() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_ai_decide' );
		$do  = sanitize_key( wp_unslash( $_POST['do'] ?? '' ) );
		$ids = array_map( 'absint', (array) ( $_POST['ids'] ?? array() ) );
		// One change approved or rejected with its own button.
		if ( ! empty( $_POST['one_approve'] ) ) {
			$ids = array( absint( $_POST['one_approve'] ) );
			$do  = 'approve';
		} elseif ( ! empty( $_POST['one_reject'] ) ) {
			$ids = array( absint( $_POST['one_reject'] ) );
			$do  = 'reject';
		}
		$ok = 0;
		foreach ( $ids as $id ) {
			if ( 'approve' === $do ? SI_AI_Changes::approve( $id ) : ( 'reject' === $do ? SI_AI_Changes::reject( $id ) : ( 'revert' === $do && SI_AI_Changes::revert( $id ) ) ) ) {
				$ok++;
			}
		}
		$msg = array(
			/* translators: %d: number */
			'approve' => _n( '%d change applied.', '%d changes applied.', $ok, 'store-insights' ),
			/* translators: %d: number */
			'reject'  => _n( '%d change rejected.', '%d changes rejected.', $ok, 'store-insights' ),
			/* translators: %d: number */
			'revert'  => _n( '%d change reverted.', '%d changes reverted.', $ok, 'store-insights' ),
		);
		set_transient( 'si_ai_done_' . get_current_user_id(), array( sprintf( $msg[ $do ] ?? '%d', $ok ) ), 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( self::url( array( 'tab' => 'seo' ) ) . '#si-ai-review' );
		exit;
	}
}
