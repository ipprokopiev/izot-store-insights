<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – connection for AI assistants (Settings → Connect AI) and the review of their proposals
 * (Keywords → Changes from AI). Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_Mcp {

	/* ---------- Settings → Connect AI ---------- */

	private static function section_mcp() {
		$uid = get_current_user_id();
		$new = get_transient( 'si_mcp_new_' . $uid );
		if ( $new ) {
			delete_transient( 'si_mcp_new_' . $uid );
			echo '<div class="si-panel si-mcp-new"><h3>' . esc_html__( 'Your connection address', 'store-insights' ) . '</h3>';
			echo '<p class="si-mcp-warn"><span class="dashicons dashicons-lock" aria-hidden="true"></span> ' . esc_html__( 'Copy it now – it is shown only once. Anyone with this address can read the shop content and propose changes (they still need your approval), so do not share it.', 'store-insights' ) . '</p>';
			echo '<div class="si-mcp-url"><input type="text" readonly value="' . esc_attr( $new ) . '" onclick="this.select()" aria-label="' . esc_attr__( 'Connection address', 'store-insights' ) . '"><button type="button" class="button button-primary" onclick="navigator.clipboard&&navigator.clipboard.writeText(this.previousElementSibling.value);this.textContent=\'✓\'">' . esc_html__( 'Copy', 'store-insights' ) . '</button></div></div>';
		}
		if ( isset( $_GET['si_revoked'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'The connection was removed – that address no longer works.', 'store-insights' ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'Give an AI assistant one address and it can work on the SEO of the shop directly: it sees the pages close to the top of Google, their searches and problems, reads products and articles, and proposes better titles, descriptions, texts, questions and answers, image alt texts and related products.', 'store-insights' ) . '</p>';
		echo '<p class="si-mcp-safe"><span class="dashicons dashicons-shield" aria-hidden="true"></span> <strong>' . esc_html__( 'Nothing changes without you:', 'store-insights' ) . '</strong> ' . esc_html__( 'every change of the AI waits in Keywords → Changes from AI, where you see before and after and approve or reject it. Approved changes can be reverted.', 'store-insights' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="si-mcp-create"><input type="hidden" name="action" value="si_mcp_create">';
		wp_nonce_field( 'si_mcp_create' );
		echo '<label>' . esc_html__( 'Name of the connection', 'store-insights' ) . ' <input type="text" name="label" required maxlength="60" placeholder="' . esc_attr__( 'e.g. Claude – my laptop', 'store-insights' ) . '"></label> <button type="submit" class="button button-primary">' . esc_html__( 'Create an address', 'store-insights' ) . '</button></form>';

		$rows = array();
		foreach ( SI_MCP::keys() as $id => $k ) {
			$u      = get_user_by( 'id', (int) $k['user'] );
			$rows[] = array(
				'<strong>' . esc_html( $k['label'] ) . '</strong><br><span class="si-muted">' . esc_html( $u ? $u->display_name : '—' ) . '</span>',
				esc_html( wp_date( 'j M Y', (int) $k['created'] ) ),
				$k['last'] ? esc_html( sprintf( /* translators: %s: time */ __( '%s ago', 'store-insights' ), human_time_diff( (int) $k['last'] ) ) ) : '<span class="si-muted">' . esc_html__( 'not used yet', 'store-insights' ) . '</span>',
				esc_html( self::n( (int) $k['calls'] ) ),
				'<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(' . esc_attr( wp_json_encode( __( 'Remove this connection? The AI will lose access at once.', 'store-insights' ) ) ) . ')"><input type="hidden" name="action" value="si_mcp_revoke"><input type="hidden" name="id" value="' . esc_attr( $id ) . '">' . wp_nonce_field( 'si_mcp_revoke', '_wpnonce', true, false ) . '<button type="submit" class="button-link si-error">' . esc_html__( 'Remove', 'store-insights' ) . '</button></form>',
			);
		}
		echo '<h3>' . esc_html__( 'Connections', 'store-insights' ) . '</h3>';
		self::table( array( __( 'Name', 'store-insights' ), __( 'Created', 'store-insights' ), __( 'Last used', 'store-insights' ), __( 'Calls', 'store-insights' ), '' ), $rows, __( 'No connections yet.', 'store-insights' ) );

		echo '<div class="si-mcp-how"><div class="si-panel"><h3>Claude</h3><ol>';
		echo '<li>' . esc_html__( 'claude.ai (or the Claude Desktop app) → Settings → Connectors → Add custom connector.', 'store-insights' ) . '</li>';
		echo '<li>' . esc_html__( 'Name: “IZOT SEO”; Remote MCP server URL: the address above. Leave OAuth empty and press Add.', 'store-insights' ) . '</li>';
		echo '<li>' . esc_html__( 'In a new chat turn the connector on (the “+” or tools menu) and write for example: “Find the pages closest to the top of Google and improve the first three.”', 'store-insights' ) . '</li></ol></div>';
		echo '<div class="si-panel"><h3>ChatGPT</h3><ol>';
		echo '<li>' . esc_html__( 'Settings → Apps & Connectors → Advanced settings → turn on Developer mode.', 'store-insights' ) . '</li>';
		echo '<li>' . esc_html__( 'Create (connector): name “IZOT SEO”, MCP Server URL: the address above, Authentication: No authentication.', 'store-insights' ) . '</li>';
		echo '<li>' . esc_html__( 'In a chat choose Developer mode and the connector, and ask the same way.', 'store-insights' ) . '</li></ol></div></div>';
		echo '<p class="si-muted">' . esc_html__( 'Connectors and Developer mode depend on the plan of your Claude or ChatGPT account. The AI acts with the rights of the user who created the address.', 'store-insights' ) . '</p>';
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
		);
		return $m[ $r->kind . '/' . $r->field ] ?? $r->kind;
	}

	/** Before → after of one change, readable. */
	private static function ai_diff( $r ) {
		$box = function ( $label, $html, $cls ) {
			return '<div class="si-ai-side ' . $cls . '"><span class="si-ai-tag">' . esc_html( $label ) . '</span>' . $html . '</div>';
		};
		$before = __( 'Now', 'store-insights' );
		$after  = __( 'Proposed', 'store-insights' );
		switch ( $r->kind ) {
			case 'meta':
			case 'alt':
				$len = function ( $s ) use ( $r ) {
					return 'meta' === $r->kind && '' !== (string) $s ? ' <span class="si-muted">(' . mb_strlen( (string) $s ) . ')</span>' : '';
				};
				$o = '' === (string) $r->old ? '<em class="si-muted">' . ( 'alt' === $r->kind ? esc_html__( 'empty', 'store-insights' ) : esc_html__( 'empty – built automatically', 'store-insights' ) ) . '</em>' : esc_html( (string) $r->old ) . $len( $r->old );
				$img = 'alt' === $r->kind ? wp_get_attachment_image( (int) $r->object_id, array( 80, 80 ), false, array( 'class' => 'si-ai-thumb' ) ) : '';
				return $img . '<div class="si-ai-cmp">' . $box( $before, $o, 'is-old' ) . $box( $after, esc_html( (string) $r->new ) . $len( $r->new ), 'is-new' ) . '</div>';
			case 'content':
				$txt = function ( $h ) {
					// A space before every tag, so “text.</p><h2>Settings” does not become “text.Settings”.
					$t = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( str_replace( '<', ' <', (string) $h ) ) ) );
					return '<div class="si-ai-text">' . esc_html( $t ? $t : '—' ) . '</div><span class="si-muted">' . esc_html( sprintf( /* translators: %d: words */ __( '%d words', 'store-insights' ), $t ? count( preg_split( '/\s+/u', $t ) ) : 0 ) ) . '</span>';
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
						$out .= '<span class="' . ( in_array( (int) $id, array_map( 'intval', (array) $other ), true ) ? 'si-lk-same' : 'si-lk-add' ) . '">' . esc_html( wp_strip_all_tags( get_the_title( (int) $id ) ) ) . '</span>';
					}
					return $out ? $out : '<em class="si-muted">—</em>';
				};
				return '<div class="si-ai-cmp">' . $box( $before, $names( $r->old, $r->new ), 'is-old' ) . $box( $after, $names( $r->new, $r->old ), 'is-new' ) . '</div>';
		}
		return '';
	}

	private static function ai_review() {
		$pending = SI_AI_Changes::rows( 'pending' );
		$done    = get_transient( 'si_ai_done_' . get_current_user_id() );
		echo '<section id="si-ai-review" class="si-kw-section"><div class="si-kw-head"><h2>' . esc_html__( 'Changes from AI', 'store-insights' ) . '</h2>';
		echo '<p class="si-muted">' . esc_html__( 'What the connected AI assistant proposes. Nothing is changed in the shop until you approve it; approved changes can be reverted below.', 'store-insights' ) . '</p></div>';
		if ( is_array( $done ) ) {
			delete_transient( 'si_ai_done_' . get_current_user_id() );
			echo '<div class="notice notice-success inline"><p>' . esc_html( $done[0] ) . '</p></div>';
		}
		if ( ! SI_MCP::keys() && ! $pending ) {
			echo '<div class="si-panel"><p>' . esc_html__( 'No AI is connected yet.', 'store-insights' ) . ' <a class="button" href="' . esc_url( self::url( array( 'tab' => 'settings', 'section' => 'mcp' ) ) ) . '">' . esc_html__( 'Connect AI', 'store-insights' ) . '</a></p></div>';
		}
		if ( $pending ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="si-ai-form"><input type="hidden" name="action" value="si_ai_decide">';
			wp_nonce_field( 'si_ai_decide' );
			echo '<div class="si-ai-bar"><label><input type="checkbox" checked onclick="this.form.querySelectorAll(\'.si-ai-card input[type=checkbox]\').forEach(function(c){c.checked=this.checked}.bind(this))"> ' . esc_html( sprintf( /* translators: %d: number */ _n( '%d change waits', '%d changes wait', count( $pending ), 'store-insights' ), count( $pending ) ) ) . '</label> <button type="submit" name="do" value="approve" class="button button-primary">' . esc_html__( 'Approve the selected', 'store-insights' ) . '</button> <button type="submit" name="do" value="reject" class="button">' . esc_html__( 'Reject the selected', 'store-insights' ) . '</button></div>';
			$by = array();
			foreach ( $pending as $r ) {
				$by[ $r->object_type . ':' . $r->object_id ][] = $r;
			}
			$keys = SI_MCP::keys();
			foreach ( $by as $group ) {
				$f = $group[0];
				list( $name, $edit, $view ) = SI_AI_Changes::label( $f->object_type, (int) $f->object_id );
				echo '<div class="si-ai-group"><h3>' . esc_html( $name ) . ( $view ? ' <a class="si-muted" href="' . esc_url( $view ) . '" target="_blank" rel="noopener">↗</a>' : '' ) . ( $edit ? ' <a class="si-muted si-ai-edit" href="' . esc_url( $edit ) . '">' . esc_html__( 'edit', 'store-insights' ) . '</a>' : '' ) . '</h3>';
				foreach ( $group as $r ) {
					$stale = SI_AI_Changes::stale( $r );
					echo '<div class="si-ai-card"><label class="si-ai-head"><input type="checkbox" name="ids[]" value="' . (int) $r->id . '" checked> <strong>' . esc_html( self::ai_kind_label( $r ) ) . '</strong> <span class="si-muted">· ' . esc_html( human_time_diff( self::gmt_ts( $r->created_at ) ) ) . ' · ' . esc_html( $keys[ $r->key_id ]['label'] ?? 'AI' ) . '</span></label>';
					if ( $r->note ) {
						echo '<p class="si-ai-note">💬 ' . esc_html( $r->note ) . '</p>';
					}
					if ( $stale ) {
						echo '<p class="si-ai-stale">⚠ ' . esc_html__( 'This was changed in the shop after the AI proposed – approving replaces the newer value.', 'store-insights' ) . '</p>';
					}
					echo self::ai_diff( $r ); // phpcs:ignore – escaped inside
					echo '</div>';
				}
				echo '</div>';
			}
			echo '</form>';
		} elseif ( SI_MCP::keys() ) {
			echo '<div class="si-panel"><p class="si-muted">' . esc_html__( 'No changes wait for approval.', 'store-insights' ) . '</p></div>';
		}
		$hist = SI_AI_Changes::rows( 'history', 30 );
		if ( $hist ) {
			$st   = array( 'applied' => __( 'Applied', 'store-insights' ), 'rejected' => __( 'Rejected', 'store-insights' ), 'reverted' => __( 'Reverted', 'store-insights' ) );
			$rows = array();
			foreach ( $hist as $r ) {
				list( $name, , $view ) = SI_AI_Changes::label( $r->object_type, (int) $r->object_id );
				$rows[] = array(
					esc_html( wp_date( 'j M, H:i', self::gmt_ts( $r->decided_at ) ) ),
					( $view ? '<a href="' . esc_url( $view ) . '" target="_blank" rel="noopener">' . esc_html( $name ) . '</a>' : esc_html( $name ) ) . '<br><span class="si-muted">' . esc_html( self::ai_kind_label( $r ) ) . '</span>',
					'<span class="si-status si-status-' . esc_attr( 'applied' === $r->status ? 'recovered' : ( 'rejected' === $r->status ? 'lost' : 'active' ) ) . '">' . esc_html( $st[ $r->status ] ?? $r->status ) . '</span>',
					'applied' === $r->status ? '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(' . esc_attr( wp_json_encode( __( 'Put back the value from before this change?', 'store-insights' ) ) ) . ')"><input type="hidden" name="action" value="si_ai_decide"><input type="hidden" name="do" value="revert"><input type="hidden" name="ids[]" value="' . (int) $r->id . '">' . wp_nonce_field( 'si_ai_decide', '_wpnonce', true, false ) . '<button type="submit" class="button-link">' . esc_html__( 'Revert', 'store-insights' ) . '</button></form>' : '',
				);
			}
			echo '<h3>' . esc_html__( 'History', 'store-insights' ) . '</h3>';
			self::table( array( __( 'When', 'store-insights' ), __( 'What', 'store-insights' ), __( 'Status', 'store-insights' ), '' ), $rows );
		}
		echo '</section>';
	}

	public static function ai_decide() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_ai_decide' );
		$do  = sanitize_key( wp_unslash( $_POST['do'] ?? '' ) );
		$ids = array_map( 'absint', (array) ( $_POST['ids'] ?? array() ) );
		$ok  = 0;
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
