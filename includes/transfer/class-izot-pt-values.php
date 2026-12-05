<?php
defined( 'ABSPATH' ) || exit;

/**
 * Export and import of the values of one attribute with their swatch colours – to give colours to many values at once
 * (export, fill in the colours – by hand or with Claude – and import), or to copy them to another shop.
 *
 * File: { format: izot-attribute-values, version: 1, color_key, attribute: { name, label, type },
 *         values: [ { name, slug, color: "#rrggbb" | "", description, meta } ] }
 * On import “color” is written to the meta key that this shop's swatches plugin uses (found from the values that
 * already have a colour), so the file works with any swatches plugin.
 */
class IZOT_PT_Values {

	const FORMAT  = 'izot-attribute-values';
	const VERSION = 1;

	/** Meta keys of the known swatches plugins – used only when no value has a colour yet. */
	const KNOWN_KEYS = array( 'product_attribute_color', 'cfvsw_color', 'color', 'swatch_color', 'pa_color', 'term_color' );

	public static function hex( $v ) {
		return is_string( $v ) && preg_match( '/^#?([0-9a-f]{3}|[0-9a-f]{6})$/i', trim( $v ), $m ) ? '#' . strtolower( $m[1] ) : '';
	}

	private static function terms( $tax ) {
		$t = taxonomy_exists( $tax ) ? get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false, 'orderby' => 'name' ) ) : array();
		return is_wp_error( $t ) ? array() : $t;
	}

	/** The meta key that holds the colour of the values of this attribute: the most used one with colour values. */
	public static function color_key( $tax, $hint = '' ) {
		$count = array();
		foreach ( self::terms( $tax ) as $t ) {
			foreach ( (array) get_term_meta( $t->term_id ) as $k => $vals ) {
				if ( self::hex( (string) ( $vals[0] ?? '' ) ) && ! in_array( $k, array( 'order' ), true ) ) {
					$count[ $k ] = ( $count[ $k ] ?? 0 ) + 1;
				}
			}
		}
		if ( $count ) {
			arsort( $count );
			return (string) key( $count );
		}
		return $hint ? $hint : self::KNOWN_KEYS[0];
	}

	public static function build( $tax ) {
		$key    = self::color_key( $tax );
		$attr   = wc_get_attribute( wc_attribute_taxonomy_id_by_name( $tax ) );
		$values = array();
		foreach ( self::terms( $tax ) as $t ) {
			$values[] = array(
				'name'        => $t->name,
				'slug'        => $t->slug,
				'color'       => self::hex( (string) get_term_meta( $t->term_id, $key, true ) ),
				'description' => $t->description,
				'meta'        => IZOT_PT_Exporter::term_meta( $t->term_id, false ),
			);
		}
		return array(
			'format'      => self::FORMAT,
			'version'     => self::VERSION,
			'plugin'      => IZOT_PT_VERSION,
			'site'        => home_url( '/' ),
			'exported_at' => gmdate( 'c' ),
			'color_key'   => $key,
			'attribute'   => array( 'name' => $tax, 'label' => $attr ? $attr->name : $tax, 'type' => $attr ? $attr->type : 'select' ),
			'values'      => $values,
		);
	}

	public static function is_file( $d ) {
		return is_array( $d ) && self::FORMAT === ( $d['format'] ?? '' ) && ! empty( $d['attribute']['name'] ) && is_array( $d['values'] ?? null );
	}

	/** The attribute of this shop for the file: the same taxonomy, or the same label. */
	public static function target( $d ) {
		$shop = IZOT_PT_Attributes::shop_attributes();
		return IZOT_PT_Attributes::match_attribute( array( 'name' => (string) $d['attribute']['name'], 'label' => (string) ( $d['attribute']['label'] ?? '' ) ), $shop );
	}

	/** Every value of the file with the term it matches here (by slug, then by name): [ value, term|null ]. */
	public static function rows( $d, $tax ) {
		$have = IZOT_PT_Attributes::shop_values( $tax );
		$rows = array();
		foreach ( $d['values'] as $v ) {
			$v    = array( 'name' => (string) ( $v['name'] ?? '' ), 'slug' => (string) ( $v['slug'] ?? '' ), 'color' => self::hex( (string) ( $v['color'] ?? '' ) ) );
			$slug = $tax ? IZOT_PT_Attributes::match_value( $v, $have ) : '';
			$rows[] = array( $v, $slug ? get_term_by( 'slug', $slug, $tax ) : null );
		}
		return $rows;
	}

	/* ---------- Admin ---------- */

	public static function render_export_card() {
		$shop = IZOT_PT_Attributes::shop_attributes();
		if ( ! $shop ) {
			return;
		}
		echo '<section class="izot-pt-card"><h2><span class="dashicons dashicons-art" aria-hidden="true"></span> ' . esc_html__( 'Attribute colours', 'izot-product-transfer' ) . '</h2>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="izot_pt_export_values">';
		wp_nonce_field( 'izot_pt_export_values', '_wpnonce', false );
		echo '<p><label for="izot-pt-attr" class="izot-pt-label">' . esc_html__( 'Attribute', 'izot-product-transfer' ) . '</label><select id="izot-pt-attr" name="tax">';
		foreach ( $shop as $tax => $label ) {
			echo '<option value="' . esc_attr( $tax ) . '">' . esc_html( $label . ' (' . $tax . ')' ) . '</option>';
		}
		echo '</select></p><p><button type="submit" class="button">' . esc_html__( 'Download the values with their colours', 'izot-product-transfer' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'Fill in the missing colours in the file (or let Claude do it) and import it with the import form – you see every colour before it is saved and can change it there.', 'izot-product-transfer' ) . '</p>';
		echo '</form></section>';
	}

	public static function export() {
		if ( ! current_user_can( IZOT_PT_Admin::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'izot-product-transfer' ) );
		}
		check_admin_referer( 'izot_pt_export_values' );
		$tax = isset( $_GET['tax'] ) ? sanitize_text_field( wp_unslash( $_GET['tax'] ) ) : '';
		if ( ! isset( IZOT_PT_Attributes::shop_attributes()[ $tax ] ) ) {
			wp_die( esc_html__( 'Choose an attribute.', 'izot-product-transfer' ) );
		}
		$data = self::build( $tax );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="izot-colours-' . sanitize_file_name( wc_attribute_taxonomy_slug( $tax ) ) . '-' . gmdate( 'Y-m-d' ) . '.json"' );
		echo wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore
		exit;
	}

	/** The preview: every value with its colour here and in the file; the colours can be changed. */
	public static function render_preview( $d, $pending ) {
		$tax  = self::target( $d );
		$key  = $tax ? self::color_key( $tax, (string) ( $d['color_key'] ?? '' ) ) : '';
		$rows = self::rows( $d, $tax );
		$n    = array( 'set' => 0, 'change' => 0, 'same' => 0, 'new' => 0, 'empty' => 0 );

		echo '<div class="izot-pt-preview"><h2>' . esc_html__( 'Check the colours before importing', 'izot-product-transfer' ) . '</h2>';
		echo '<p class="izot-pt-meta">';
		/* translators: %s: file name */
		echo esc_html( sprintf( __( 'File: %s', 'izot-product-transfer' ), $pending['name'] ) ) . ' · ';
		if ( $tax ) {
			/* translators: 1: attribute, 2: meta key */
			echo esc_html( sprintf( __( 'Attribute “%1$s” – the colour is saved in “%2$s”, like the values that already have one.', 'izot-product-transfer' ), IZOT_PT_Attributes::shop_attributes()[ $tax ], $key ) );
		}
		echo '</p>';
		if ( ! $tax ) {
			/* translators: %s: attribute */
			echo '<div class="notice notice-error inline"><p>' . esc_html( sprintf( __( 'There is no attribute “%s” in this shop. Create it first.', 'izot-product-transfer' ), $d['attribute']['label'] ?? $d['attribute']['name'] ) ) . '</p></div></div>';
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="izot-pt-confirm"><input type="hidden" name="action" value="izot_pt_confirm">';
		wp_nonce_field( 'izot_pt_confirm' );
		echo '<div class="izot-pt-table-wrap"><table class="widefat izot-pt-table izot-pt-colours"><thead><tr><th>' . esc_html__( 'Value', 'izot-product-transfer' ) . '</th><th>' . esc_html__( 'Now', 'izot-product-transfer' ) . '</th><th>' . esc_html__( 'Colour', 'izot-product-transfer' ) . '</th><th>' . esc_html__( 'Result', 'izot-product-transfer' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $j => $r ) {
			list( $v, $term ) = $r;
			$cur = $term ? self::hex( (string) get_term_meta( $term->term_id, $key, true ) ) : '';
			if ( ! $term ) {
				$state = 'new';
			} elseif ( ! $v['color'] ) {
				$state = 'empty';
			} elseif ( ! $cur ) {
				$state = 'set';
			} else {
				$state = $cur === $v['color'] ? 'same' : 'change';
			}
			$n[ $state ]++;
			echo '<tr class="is-' . esc_attr( $state ) . '"><td><strong>' . esc_html( $term ? $term->name : $v['name'] ) . '</strong>';
			if ( $term && $term->name !== $v['name'] ) {
				echo '<br><span class="description">' . esc_html( $v['name'] ) . '</span>';
			}
			echo '</td><td>' . ( $cur ? '<span class="izot-pt-chip" style="background:' . esc_attr( $cur ) . '"></span> <code>' . esc_html( $cur ) . '</code>' : '<span class="description">–</span>' ) . '</td>';
			echo '<td class="izot-pt-colour-cell"><input type="color" class="izot-pt-picker" value="' . esc_attr( $v['color'] ? ( 4 === strlen( $v['color'] ) ? '#' . str_repeat( $v['color'][1], 2 ) . str_repeat( $v['color'][2], 2 ) . str_repeat( $v['color'][3], 2 ) : $v['color'] ) : '#ffffff' ) . '"' . ( $v['color'] ? '' : ' data-empty="1"' ) . ' aria-label="' . esc_attr__( 'Colour', 'izot-product-transfer' ) . '">';
			echo '<input type="text" class="izot-pt-in code izot-pt-hex" name="colors[' . (int) $j . ']" value="' . esc_attr( $v['color'] ) . '" placeholder="#rrggbb" pattern="#?([0-9a-fA-F]{3}|[0-9a-fA-F]{6})"></td><td>';
			$labels = array(
				'new'    => __( 'new value – will be created', 'izot-product-transfer' ),
				'set'    => __( 'colour will be added', 'izot-product-transfer' ),
				'change' => __( 'colour will be replaced', 'izot-product-transfer' ),
				'same'   => __( 'no change', 'izot-product-transfer' ),
				'empty'  => __( 'no colour in the file – unchanged', 'izot-product-transfer' ),
			);
			echo '<span class="izot-pt-colour-state">' . esc_html( $labels[ $state ] ) . '</span></td></tr>';
		}
		echo '</tbody></table></div>';
		/* translators: 1: added, 2: replaced, 3: new values, 4: without colour */
		echo '<p class="izot-pt-colour-sum">' . esc_html( sprintf( __( 'Colours to add: %1$d · to replace: %2$d · new values: %3$d · without colour: %4$d', 'izot-product-transfer' ), $n['set'], $n['change'], $n['new'], $n['empty'] ) ) . '</p>';
		echo '<p class="izot-pt-actions"><button type="submit" class="button button-primary button-large">' . esc_html__( 'Save the colours', 'izot-product-transfer' ) . '</button> ';
		echo '<a class="button-link izot-pt-cancel" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=izot_pt_cancel' ), 'izot_pt_cancel' ) ) . '">' . esc_html__( 'Cancel', 'izot-product-transfer' ) . '</a></p>';
		echo '</form></div>';
		?>
		<script>
		document.querySelectorAll( '.izot-pt-colour-cell' ).forEach( function ( cell ) {
			var pick = cell.querySelector( '.izot-pt-picker' ), text = cell.querySelector( '.izot-pt-hex' );
			pick.addEventListener( 'input', function () { text.value = pick.value; text.classList.add( 'is-changed' ); } );
			text.addEventListener( 'input', function () {
				var v = text.value.trim(); if ( v && v[0] !== '#' ) { v = '#' + v; }
				if ( /^#[0-9a-f]{6}$/i.test( v ) ) { pick.value = v; }
				text.classList.toggle( 'is-changed', text.value !== text.defaultValue );
			} );
		} );
		</script>
		<?php
	}

	/** Saves the colours (from the form, else from the file); creates the values that are missing. */
	public static function apply( $d, $colors ) {
		$tax = self::target( $d );
		if ( ! $tax ) {
			return array( 'error' => __( 'The attribute of the file does not exist in this shop.', 'izot-product-transfer' ) );
		}
		$key     = self::color_key( $tax, (string) ( $d['color_key'] ?? '' ) );
		$results = array();
		foreach ( self::rows( $d, $tax ) as $j => $r ) {
			list( $v, $term ) = $r;
			$color  = isset( $colors[ $j ] ) ? self::hex( (string) $colors[ $j ] ) : $v['color'];
			$action = 'unchanged';
			if ( ! $term ) {
				$ins = wp_insert_term( $v['name'], $tax, array( 'slug' => $v['slug'] ) );
				if ( is_wp_error( $ins ) ) {
					continue;
				}
				$term   = get_term( $ins['term_id'], $tax );
				$action = 'created';
			}
			if ( $color && self::hex( (string) get_term_meta( $term->term_id, $key, true ) ) !== $color ) {
				update_term_meta( $term->term_id, $key, $color );
				$action = 'created' === $action ? 'created' : 'updated';
			}
			if ( 'unchanged' !== $action ) {
				$results[] = array( $term->term_id, $term->name, $action, get_edit_term_link( $term->term_id, $tax, 'product' ), $color );
			}
		}
		return array( 'results' => $results, 'log' => array(), 'kind' => 'values' );
	}
}
