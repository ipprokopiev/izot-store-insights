<?php
defined( 'ABSPATH' ) || exit;

/**
 * Linking the global attributes and values of the file to the ones in this shop, so nothing is duplicated
 * (e.g. the file has “Син” with the slug “blue”, this shop has “Син” with the slug “sin”).
 *
 * - dictionary(): every global attribute in the file with its values (the top “attributes” list of the file,
 *   or – for older files – collected from the products).
 * - auto_map():   the proposal – the same slug first, then the same name (case does not matter); otherwise new.
 * - resolve():    the user's choice → target taxonomy and slug for every value (unique slugs for new ones).
 * - apply():      rewrites the products, variations and defaults to the target attributes and values,
 *                 so the importer simply finds the existing terms and creates only the new ones.
 *
 * A map is [ file taxonomy => [ 'to' => target taxonomy | '' (new), 'values' => [ file slug => target slug | '' (new) ] ] ].
 */
class IZOT_PT_Attributes {

	/** The global attributes of the file: [ [ name, label, type, values => [ [ name, slug, meta ] ] ] ]. */
	public static function dictionary( $data ) {
		$out = array();
		$add = function ( $a ) use ( &$out ) {
			if ( empty( $a['name'] ) ) {
				return;
			}
			$tax = (string) $a['name'];
			if ( ! isset( $out[ $tax ] ) ) {
				$out[ $tax ] = array(
					'name'   => $tax,
					'label'  => (string) ( $a['label'] ?? substr( $tax, 3 ) ),
					'type'   => (string) ( $a['type'] ?? 'select' ),
					'values' => array(),
				);
			}
			foreach ( (array) ( $a['options'] ?? $a['values'] ?? array() ) as $o ) {
				$slug = (string) ( $o['slug'] ?? sanitize_title( $o['name'] ?? '' ) );
				if ( '' !== $slug && ! isset( $out[ $tax ]['values'][ $slug ] ) ) {
					$out[ $tax ]['values'][ $slug ] = array( 'name' => (string) ( $o['name'] ?? $slug ), 'slug' => $slug, 'meta' => (array) ( $o['meta'] ?? array() ) );
				}
			}
		};
		foreach ( (array) ( $data['attributes'] ?? array() ) as $a ) {
			$add( $a );
		}
		foreach ( (array) ( $data['products'] ?? array() ) as $p ) {
			foreach ( (array) ( $p['attributes'] ?? array() ) as $a ) {
				if ( ! empty( $a['taxonomy'] ) ) {
					$add( $a );
				}
			}
		}
		foreach ( $out as $tax => $a ) {
			$out[ $tax ]['values'] = array_values( $a['values'] );
		}
		return array_values( $out );
	}

	private static function norm( $s ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( wp_specialchars_decode( (string) $s ) ) ) : strtolower( trim( (string) $s ) );
	}

	/** The global attributes of this shop: taxonomy => label. */
	public static function shop_attributes() {
		$out = array();
		foreach ( wc_get_attribute_taxonomies() as $t ) {
			$out[ wc_attribute_taxonomy_name( $t->attribute_name ) ] = $t->attribute_label;
		}
		return $out;
	}

	/** The values of an attribute of this shop: slug => name. */
	public static function shop_values( $tax ) {
		if ( ! $tax || ! taxonomy_exists( $tax ) ) {
			return array();
		}
		$terms = get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false, 'orderby' => 'name' ) );
		$out   = array();
		foreach ( is_wp_error( $terms ) ? array() : $terms as $t ) {
			$out[ $t->slug ] = $t->name;
		}
		return $out;
	}

	/** The best existing attribute for one from the file, or ''. */
	public static function match_attribute( $a, $shop ) {
		if ( isset( $shop[ $a['name'] ] ) ) {
			return $a['name'];
		}
		foreach ( $shop as $tax => $label ) {
			if ( self::norm( $label ) === self::norm( $a['label'] ) || self::norm( $label ) === self::norm( substr( $a['name'], 3 ) ) ) {
				return $tax;
			}
		}
		return '';
	}

	/** The best existing value (slug) for one from the file, or ''. */
	public static function match_value( $v, $values ) {
		if ( isset( $values[ $v['slug'] ] ) ) {
			return $v['slug'];
		}
		$slug = sanitize_title( $v['slug'] );
		if ( isset( $values[ $slug ] ) ) {
			return $slug;
		}
		foreach ( $values as $s => $name ) {
			if ( self::norm( $name ) === self::norm( $v['name'] ) ) {
				return (string) $s;
			}
		}
		return '';
	}

	/** The proposal for a file, keeping what the user already chose in $saved. */
	public static function auto_map( $dict, $saved = array() ) {
		$shop = self::shop_attributes();
		$map  = array();
		foreach ( $dict as $a ) {
			$to = isset( $saved[ $a['name'] ]['to'] ) && ( '' === $saved[ $a['name'] ]['to'] || isset( $shop[ $saved[ $a['name'] ]['to'] ] ) )
				? $saved[ $a['name'] ]['to'] : self::match_attribute( $a, $shop );
			$values = self::shop_values( $to );
			$vmap   = array();
			foreach ( $a['values'] as $v ) {
				$keep = $saved[ $a['name'] ]['values'][ $v['slug'] ] ?? null;
				// A saved choice counts only while it still fits the chosen attribute.
				$vmap[ $v['slug'] ] = null !== $keep && ( '' === $keep || isset( $values[ $keep ] ) ) && ( $saved[ $a['name'] ]['to'] ?? null ) === $to
					? $keep : ( $to ? self::match_value( $v, $values ) : '' );
			}
			$map[ $a['name'] ] = array( 'to' => $to, 'values' => $vmap );
		}
		return $map;
	}

	/** The map from the preview form: map[i][to], map[i][v][j] – by position in the dictionary. */
	public static function from_request( $dict, $in ) {
		$shop = self::shop_attributes();
		$map  = array();
		foreach ( $dict as $i => $a ) {
			if ( ! isset( $in[ $i ] ) || ! is_array( $in[ $i ] ) ) {
				continue;
			}
			$to     = sanitize_text_field( (string) ( $in[ $i ]['to'] ?? '' ) );
			$to     = isset( $shop[ $to ] ) ? $to : '';
			$values = self::shop_values( $to );
			$vmap   = array();
			foreach ( $a['values'] as $j => $v ) {
				$t                  = sanitize_text_field( (string) ( $in[ $i ]['v'][ $j ] ?? '' ) );
				$vmap[ $v['slug'] ] = $to && isset( $values[ $t ] ) ? $t : '';
			}
			$map[ $a['name'] ] = array( 'to' => $to, 'values' => $vmap );
		}
		return $map;
	}

	/** Target taxonomy, label and slug of every value; new attributes and values get free slugs. */
	public static function resolve( $dict, $map ) {
		$shop = self::shop_attributes();
		$out  = array();
		foreach ( $dict as $a ) {
			$m  = $map[ $a['name'] ] ?? array( 'to' => '', 'values' => array() );
			$to = (string) $m['to'];
			if ( '' === $to ) {
				// New attribute: its own slug, or a free one when that slug is taken by another attribute.
				$base = wc_attribute_taxonomy_slug( $a['name'] );
				$slug = $base;
				for ( $n = 2; isset( $shop[ wc_attribute_taxonomy_name( $slug ) ] ); $n++ ) {
					$slug = substr( $base, 0, 25 ) . '-' . $n;
				}
				$tax   = wc_attribute_taxonomy_name( $slug );
				$label = $a['label'];
				$have  = array();
			} else {
				$tax   = $to;
				$label = $shop[ $to ];
				$have  = self::shop_values( $to );
			}
			$values = array();
			foreach ( $a['values'] as $v ) {
				$target = (string) ( $m['values'][ $v['slug'] ] ?? '' );
				if ( '' !== $target && isset( $have[ $target ] ) ) {
					$values[ $v['slug'] ] = array( 'slug' => $target, 'name' => $have[ $target ], 'new' => false );
					continue;
				}
				// New value: a slug that no other value of the target attribute uses.
				$base = sanitize_title( $v['slug'] );
				$slug = $base;
				for ( $n = 2; isset( $have[ $slug ] ); $n++ ) {
					$slug = $base . '-' . $n;
				}
				$have[ $slug ]        = $v['name'];
				$values[ $v['slug'] ] = array( 'slug' => $slug, 'name' => $v['name'], 'new' => true );
			}
			$out[ $a['name'] ] = array( 'tax' => $tax, 'label' => $label, 'new' => '' === $to, 'values' => $values );
		}
		return $out;
	}

	/** Rewrites the file data to the target attributes and values. */
	public static function apply( $data, $resolved ) {
		$keys = array(); // sanitized file taxonomy (as used by variations) => file taxonomy
		foreach ( $resolved as $tax => $r ) {
			$keys[ sanitize_title( $tax ) ] = $tax;
		}
		$swap = function ( $attrs ) use ( $resolved, $keys ) {
			$out = array();
			foreach ( (array) $attrs as $k => $val ) {
				$file = $keys[ sanitize_title( $k ) ] ?? null;
				if ( null === $file ) {
					$out[ $k ] = $val;
					continue;
				}
				$r                 = $resolved[ $file ];
				$out[ $r['tax'] ] = '' === (string) $val ? '' : ( $r['values'][ (string) $val ]['slug'] ?? $r['values'][ rawurldecode( (string) $val ) ]['slug'] ?? $val );
			}
			return $out;
		};
		foreach ( $data['products'] as $pi => $p ) {
			foreach ( (array) ( $p['attributes'] ?? array() ) as $ai => $a ) {
				if ( empty( $a['taxonomy'] ) || ! isset( $resolved[ $a['name'] ] ) ) {
					continue;
				}
				$r                 = $resolved[ $a['name'] ];
				$a['name']         = $r['tax'];
				$a['label']        = $r['label'];
				$opts              = array();
				foreach ( (array) ( $a['options'] ?? array() ) as $o ) {
					$t = $r['values'][ (string) ( $o['slug'] ?? '' ) ] ?? null;
					if ( $t ) {
						$o['slug'] = $t['slug'];
						$o['name'] = $t['name'];
					}
					$opts[] = $o;
				}
				$a['options']                                  = $opts;
				$data['products'][ $pi ]['attributes'][ $ai ] = $a;
			}
			$data['products'][ $pi ]['default_attributes'] = $swap( $p['default_attributes'] ?? array() );
			foreach ( (array) ( $p['variations'] ?? array() ) as $vi => $v ) {
				$data['products'][ $pi ]['variations'][ $vi ]['attributes'] = $swap( $v['attributes'] ?? array() );
			}
		}
		return $data;
	}

	/** Everything at once: the file data as it will be imported with this map. */
	public static function mapped( $data, $map ) {
		$dict = self::dictionary( $data );
		return $dict ? self::apply( $data, self::resolve( $dict, $map ) ) : $data;
	}
}
