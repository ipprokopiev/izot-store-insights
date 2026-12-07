<?php
defined( 'ABSPATH' ) || exit;

/**
 * Changes proposed by an AI assistant (through the MCP connection).
 * Nothing is written to the shop when the AI proposes: a row waits as “pending”
 * until the owner approves it in the admin; every applied change keeps the old value and can be reverted.
 *
 * Kinds (kind / field):
 *  - meta    / title|description  – SEO title and meta description (Yoast, Rank Math, SEOPress or our own)
 *  - content / content|short_description – product description, article text, category description
 *  - faq     / faq                – questions and answers (product or category)
 *  - alt     / alt                – alt text of an image
 *  - linked  / upsells|cross_sells – related products
 */
class SI_AI_Changes {

	const MAX_PENDING = 500;

	public static function table() {
		return SI_Install::tables()['ai_changes'];
	}

	/* ---------- SEO title / description storage ---------- */

	/** Our own SEO fields when no SEO plugin is active (output by self::head()). */
	const OWN_TITLE = '_si_seo_title';
	const OWN_DESC  = '_si_seo_desc';

	public static function init() {
		if ( ! SI_SEO_Page::seo_plugin() ) {
			add_filter( 'pre_get_document_title', array( __CLASS__, 'own_title' ), 20 );
			add_action( 'wp_head', array( __CLASS__, 'own_desc' ), 2 );
		}
	}

	private static function current_object() {
		if ( is_singular() ) {
			return array( 'post', get_queried_object_id() );
		}
		if ( is_product_category() || is_category() || is_tag() || ( function_exists( 'is_product_tag' ) && is_product_tag() ) ) {
			return array( 'term', get_queried_object_id() );
		}
		return array( '', 0 );
	}

	public static function own_title( $title ) {
		list( $t, $id ) = self::current_object();
		$v = $id ? ( 'term' === $t ? get_term_meta( $id, self::OWN_TITLE, true ) : get_post_meta( $id, self::OWN_TITLE, true ) ) : '';
		return $v ? $v : $title;
	}

	public static function own_desc() {
		list( $t, $id ) = self::current_object();
		$v = $id ? ( 'term' === $t ? get_term_meta( $id, self::OWN_DESC, true ) : get_post_meta( $id, self::OWN_DESC, true ) ) : '';
		if ( $v ) {
			echo '<meta name="description" content="' . esc_attr( $v ) . '">' . "\n";
		}
	}

	/** Meta keys of the active SEO plugin for posts. */
	private static function meta_keys() {
		switch ( SI_SEO_Page::seo_plugin() ) {
			case 'yoast':
				return array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc' );
			case 'rankmath':
				return array( 'rank_math_title', 'rank_math_description' );
			case 'seopress':
				return array( '_seopress_titles_title', '_seopress_titles_desc' );
		}
		return array( self::OWN_TITLE, self::OWN_DESC );
	}

	/** Reads the SEO title (field “title”) or description (“description”) of a post or a product category. */
	public static function get_meta( $type, $id, $field ) {
		$i = 'title' === $field ? 0 : 1;
		if ( 'term' === $type ) {
			if ( 'yoast' === SI_SEO_Page::seo_plugin() ) {
				$all = (array) get_option( 'wpseo_taxonomy_meta', array() );
				return (string) ( $all['product_cat'][ $id ][ 0 === $i ? 'wpseo_title' : 'wpseo_desc' ] ?? '' );
			}
			return (string) get_term_meta( $id, self::meta_keys()[ $i ], true );
		}
		return (string) get_post_meta( $id, self::meta_keys()[ $i ], true );
	}

	private static function set_meta( $type, $id, $field, $value ) {
		$i = 'title' === $field ? 0 : 1;
		if ( 'term' === $type ) {
			if ( 'yoast' === SI_SEO_Page::seo_plugin() ) {
				$all = (array) get_option( 'wpseo_taxonomy_meta', array() );
				$all['product_cat'][ $id ][ 0 === $i ? 'wpseo_title' : 'wpseo_desc' ] = $value;
				update_option( 'wpseo_taxonomy_meta', $all );
				return;
			}
			update_term_meta( $id, self::meta_keys()[ $i ], $value );
			return;
		}
		update_post_meta( $id, self::meta_keys()[ $i ], $value );
	}

	/* ---------- Current values ---------- */

	/** The present value of what a change touches (compared when approving, saved for “Revert”). */
	public static function current( $kind, $type, $id, $field ) {
		switch ( $kind ) {
			case 'meta':
				return self::get_meta( $type, $id, $field );
			case 'content':
				if ( 'term' === $type ) {
					$t = get_term( $id, 'product_cat' );
					return $t && ! is_wp_error( $t ) ? (string) $t->description : '';
				}
				$p = get_post( $id );
				return $p ? (string) ( 'short_description' === $field ? $p->post_excerpt : $p->post_content ) : '';
			case 'faq':
				return SI_FAQ::get( 'term' === $type ? 'term' : 'product', $id );
			case 'alt':
				return (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
			case 'article':
				return null; // a new draft – nothing exists before it
			case 'linked':
				$p = wc_get_product( $id );
				return $p ? array_values( array_map( 'intval', 'upsells' === $field ? $p->get_upsell_ids() : $p->get_cross_sell_ids() ) ) : array();
		}
		return null;
	}

	private static function write( $kind, $type, $id, $field, $value ) {
		switch ( $kind ) {
			case 'meta':
				self::set_meta( $type, $id, $field, (string) $value );
				return true;
			case 'content':
				if ( 'term' === $type ) {
					return ! is_wp_error( wp_update_term( $id, 'product_cat', array( 'description' => $value ) ) );
				}
				$r = wp_update_post( array( 'ID' => $id, 'short_description' === $field ? 'post_excerpt' : 'post_content' => $value ), true );
				if ( 'product' === get_post_type( $id ) && function_exists( 'wc_delete_product_transients' ) ) {
					wc_delete_product_transients( $id );
				}
				return ! is_wp_error( $r );
			case 'faq':
				$rows = array_values( (array) $value );
				'term' === $type ? update_term_meta( $id, SI_FAQ::META, $rows ) : update_post_meta( $id, SI_FAQ::META, $rows );
				if ( ! $rows ) {
					'term' === $type ? delete_term_meta( $id, SI_FAQ::META ) : delete_post_meta( $id, SI_FAQ::META );
				}
				return true;
			case 'alt':
				update_post_meta( $id, '_wp_attachment_image_alt', (string) $value );
				return true;
			case 'linked':
				$p = wc_get_product( $id );
				if ( ! $p ) {
					return false;
				}
				'upsells' === $field ? $p->set_upsell_ids( (array) $value ) : $p->set_cross_sell_ids( (array) $value );
				$p->save();
				return true;
		}
		return false;
	}

	/* ---------- Proposals ---------- */

	/** Stores a proposal. Returns its id or WP_Error. */
	public static function propose( $kind, $type, $id, $field, $new, $note, $key_id ) {
		global $wpdb;
		$t       = self::table();
		$pending = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE status = 'pending'" ); // phpcs:ignore
		if ( $pending >= self::MAX_PENDING ) {
			return new WP_Error( 'too_many', 'There are already ' . $pending . ' changes waiting for approval. Ask the shop owner to review them first.' );
		}
		$old = self::current( $kind, $type, $id, $field );
		if ( wp_json_encode( $old ) === wp_json_encode( $new ) ) {
			return new WP_Error( 'same', 'The proposed value is the same as the current one.' );
		}
		// A newer proposal for the same thing replaces the older one that still waits (articles are each their own).
		'article' !== $kind && $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'replaced', decided_at = %s WHERE status = 'pending' AND kind = %s AND object_type = %s AND object_id = %d AND field = %s", current_time( 'mysql', true ), $kind, $type, $id, $field ) ); // phpcs:ignore
		$wpdb->insert( $t, array(
			'kind'        => $kind,
			'object_type' => $type,
			'object_id'   => $id,
			'field'       => $field,
			'old_value'   => wp_json_encode( $old, JSON_UNESCAPED_UNICODE ),
			'new_value'   => wp_json_encode( $new, JSON_UNESCAPED_UNICODE ),
			'note'        => mb_substr( sanitize_textarea_field( (string) $note ), 0, 500 ),
			'key_id'      => (string) $key_id,
			'status'      => 'pending',
			'created_at'  => current_time( 'mysql', true ),
		) );
		$cid = (int) $wpdb->insert_id;
		do_action( 'si_ai_change_proposed', $cid );
		return $cid;
	}

	public static function get( $id ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) ); // phpcs:ignore
		if ( $r ) {
			$r->old = json_decode( $r->old_value, true );
			$r->new = json_decode( $r->new_value, true );
		}
		return $r;
	}

	public static function rows( $status, $limit = 200 ) {
		global $wpdb;
		$t    = self::table();
		$rows = 'history' === $status
			? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE status IN ('applied','rejected','reverted') ORDER BY decided_at DESC, id DESC LIMIT %d", $limit ) ) // phpcs:ignore
			: $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE status = %s ORDER BY id ASC LIMIT %d", $status, $limit ) ); // phpcs:ignore
		foreach ( $rows as $r ) {
			$r->old = json_decode( $r->old_value, true );
			$r->new = json_decode( $r->new_value, true );
		}
		return $rows;
	}

	public static function count_pending() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE status = 'pending'" ); // phpcs:ignore
	}

	/** True when the shop value changed after the AI proposed (someone edited it meanwhile). */
	public static function stale( $r ) {
		return wp_json_encode( self::current( $r->kind, $r->object_type, (int) $r->object_id, $r->field ) ) !== wp_json_encode( $r->old );
	}

	private static function decide( $id, $status, $old_now = null ) {
		global $wpdb;
		$data = array( 'status' => $status, 'decided_at' => current_time( 'mysql', true ), 'decided_by' => get_current_user_id() );
		if ( null !== $old_now ) {
			$data['old_value'] = wp_json_encode( $old_now, JSON_UNESCAPED_UNICODE ); // what was really replaced – used by “Revert”
		}
		$wpdb->update( self::table(), $data, array( 'id' => $id ) );
	}

	public static function approve( $id ) {
		$r = self::get( $id );
		if ( ! $r || 'pending' !== $r->status || ! self::can_edit( $r->object_type, (int) $r->object_id ) ) {
			return false;
		}
		if ( 'article' === $r->kind ) {
			$pid = self::create_draft( (array) $r->new );
			if ( ! $pid ) {
				return false;
			}
			global $wpdb;
			$wpdb->update( self::table(), array( 'object_id' => $pid ), array( 'id' => $id ) );
			self::decide( $id, 'applied' );
			return true;
		}
		$now = self::current( $r->kind, $r->object_type, (int) $r->object_id, $r->field );
		if ( ! self::write( $r->kind, $r->object_type, (int) $r->object_id, $r->field, $r->new ) ) {
			return false;
		}
		self::decide( $id, 'applied', $now );
		return true;
	}

	public static function reject( $id ) {
		$r = self::get( $id );
		if ( ! $r || 'pending' !== $r->status ) {
			return false;
		}
		self::decide( $id, 'rejected' );
		return true;
	}

	public static function revert( $id ) {
		$r = self::get( $id );
		if ( ! $r || 'applied' !== $r->status || ! self::can_edit( $r->object_type, (int) $r->object_id ) ) {
			return false;
		}
		if ( 'article' === $r->kind ) {
			// Only a draft nobody published goes to the trash; a published article stays.
			if ( 'draft' !== get_post_status( (int) $r->object_id ) || ! wp_trash_post( (int) $r->object_id ) ) {
				return false;
			}
			self::decide( $id, 'reverted' );
			return true;
		}
		if ( ! self::write( $r->kind, $r->object_type, (int) $r->object_id, $r->field, $r->old ) ) {
			return false;
		}
		self::decide( $id, 'reverted' );
		return true;
	}

	/** Saves an approved article as a draft with its SEO title and description. Returns the post id or 0. */
	private static function create_draft( $a ) {
		$pid = wp_insert_post( array(
			'post_type'     => 'post',
			'post_status'   => 'draft',
			'post_title'    => (string) ( $a['title'] ?? '' ),
			'post_content'  => wp_kses_post( (string) ( $a['html'] ?? '' ) ),
			'post_excerpt'  => (string) ( $a['excerpt'] ?? '' ),
			'post_author'   => get_current_user_id(),
			'post_category' => array_map( 'intval', (array) ( $a['categories'] ?? array() ) ),
			'tags_input'    => (array) ( $a['tags'] ?? array() ),
		), true );
		if ( is_wp_error( $pid ) || ! $pid ) {
			return 0;
		}
		foreach ( array( 'title' => 'seo_title', 'description' => 'seo_description' ) as $field => $key ) {
			if ( ! empty( $a[ $key ] ) ) {
				self::set_meta( 'post', $pid, $field, (string) $a[ $key ] );
			}
		}
		return (int) $pid;
	}

	private static function can_edit( $type, $id ) {
		if ( 'draft' === $type ) {
			return $id ? current_user_can( 'edit_post', $id ) : current_user_can( 'edit_posts' );
		}
		if ( 'term' === $type ) {
			return current_user_can( 'manage_product_terms' );
		}
		return current_user_can( 'edit_post', $id );
	}

	/** Name and edit link of the thing a change touches. */
	public static function label( $type, $id ) {
		if ( 'draft' === $type && ( ! $id || ! get_post( $id ) ) ) {
			return array( __( 'New article', 'store-insights' ), '', '' );
		}
		if ( 'draft' === $type ) {
			return array( wp_strip_all_tags( get_the_title( $id ) ), get_edit_post_link( $id, 'raw' ), get_preview_post_link( $id ) );
		}
		if ( 'term' === $type ) {
			$t = get_term( $id, 'product_cat' );
			return $t && ! is_wp_error( $t ) ? array( $t->name, get_edit_term_link( $id, 'product_cat' ), get_term_link( $t ) ) : array( '#' . $id, '', '' );
		}
		if ( 'attachment' === $type ) {
			// An image is named after the product or article it belongs to.
			$parent = (int) wp_get_post_parent_id( $id );
			/* translators: %s: product or article */
			$name = $parent ? sprintf( __( 'Image of: %s', 'store-insights' ), wp_strip_all_tags( get_the_title( $parent ) ) ) : ( get_the_title( $id ) ? get_the_title( $id ) : '#' . $id );
			return array( $name, get_edit_post_link( $id, 'raw' ), wp_get_attachment_url( $id ) );
		}
		return array( get_the_title( $id ) ? wp_strip_all_tags( get_the_title( $id ) ) : '#' . $id, get_edit_post_link( $id, 'raw' ), get_permalink( $id ) );
	}

	public static function cleanup() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . " WHERE status IN ('rejected','replaced') AND decided_at < %s", gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS ) ) ); // phpcs:ignore
	}
}
