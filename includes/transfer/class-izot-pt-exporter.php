<?php
defined( 'ABSPATH' ) || exit;

/**
 * Builds the export file: products with all their data, variations, attributes, terms, images and meta
 * (incl. every IZOT Склад field, which is stored as product meta with the _ism_ prefix).
 */
class IZOT_PT_Exporter {

	const FORMAT  = 'izot-product';
	const VERSION = 1;

	/** Meta that belongs to this site only and is never transferred. */
	public static function skipped_meta() {
		return apply_filters( 'izot_pt_skipped_meta', array( '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_wc_average_rating', '_wc_rating_count', '_wc_review_count', '_product_version', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug' ) );
	}

	/**
	 * @param int[] $ids            Product IDs.
	 * @param bool  $embed_images   Put the image files into the export (works without access to this site).
	 */
	public static function build( $ids, $embed_images = false ) {
		$products = array();
		foreach ( array_unique( array_map( 'absint', (array) $ids ) ) as $id ) {
			$p = wc_get_product( $id );
			if ( $p && ! $p->is_type( 'variation' ) ) {
				$products[] = self::product( $p, $embed_images );
			}
		}
		return array(
			'format'      => self::FORMAT,
			'version'     => self::VERSION,
			'plugin'      => IZOT_PT_VERSION,
			'site'        => home_url( '/' ),
			'woocommerce' => defined( 'WC_VERSION' ) ? WC_VERSION : '',
			'exported_at' => gmdate( 'c' ),
			// All global attributes and values used by the products – at the top, so they can be linked to the
			// attributes of the other shop before the import.
			'attributes'  => IZOT_PT_Attributes::dictionary( array( 'products' => $products ) ),
			'products'    => $products,
		);
	}

	private static function product( WC_Product $p, $embed ) {
		$d = array(
			'id'                => $p->get_id(),
			'type'              => $p->get_type(),
			'status'            => $p->get_status(),
			'name'              => $p->get_name( 'edit' ),
			'slug'              => $p->get_slug( 'edit' ),
			'description'       => $p->get_description( 'edit' ),
			'short_description' => $p->get_short_description( 'edit' ),
			'menu_order'        => $p->get_menu_order( 'edit' ),
			'catalog_visibility' => $p->get_catalog_visibility( 'edit' ),
			'featured'          => $p->get_featured( 'edit' ),
			'reviews_allowed'   => $p->get_reviews_allowed( 'edit' ),
			'purchase_note'     => $p->get_purchase_note( 'edit' ),
			'categories'        => self::term_paths( $p->get_id(), 'product_cat' ),
			'tags'              => self::term_paths( $p->get_id(), 'product_tag' ),
			'taxonomies'        => array(),
			'attributes'        => array(),
			'default_attributes' => $p->get_default_attributes( 'edit' ),
			'images'            => array(
				'featured' => self::image( $p->get_image_id( 'edit' ), $embed ),
				'gallery'  => array_values( array_filter( array_map( function ( $iid ) use ( $embed ) {
					return IZOT_PT_Exporter::image( $iid, $embed );
				}, $p->get_gallery_image_ids( 'edit' ) ) ) ),
			),
			'upsells'           => self::skus( $p->get_upsell_ids( 'edit' ) ),
			'cross_sells'       => self::skus( $p->get_cross_sell_ids( 'edit' ) ),
			'children'          => $p->is_type( 'grouped' ) ? self::skus( $p->get_children( 'edit' ) ) : array(),
			'meta'              => self::meta( $p ),
			'variations'        => array(),
		) + self::stock_and_price( $p );

		if ( $p->is_type( 'external' ) ) {
			$d['product_url'] = $p->get_product_url( 'edit' );
			$d['button_text'] = $p->get_button_text( 'edit' );
		}
		if ( $p->get_downloadable( 'edit' ) ) {
			$d['downloads']       = array_values( array_map( function ( $dl ) {
				return array( 'name' => $dl->get_name(), 'file' => $dl->get_file() );
			}, $p->get_downloads( 'edit' ) ) );
			$d['download_limit']  = $p->get_download_limit( 'edit' );
			$d['download_expiry'] = $p->get_download_expiry( 'edit' );
		}

		// Other product taxonomies (brand etc.), except the ones handled separately.
		foreach ( get_object_taxonomies( 'product', 'names' ) as $tax ) {
			if ( in_array( $tax, array( 'product_cat', 'product_tag', 'product_type', 'product_visibility', 'product_shipping_class' ), true ) || 0 === strpos( $tax, 'pa_' ) ) {
				continue;
			}
			$paths = self::term_paths( $p->get_id(), $tax );
			if ( $paths ) {
				$d['taxonomies'][ $tax ] = $paths;
			}
		}

		foreach ( $p->get_attributes( 'edit' ) as $key => $a ) {
			$row = array(
				'name'      => $a->get_name(),
				'taxonomy'  => $a->is_taxonomy(),
				'position'  => $a->get_position(),
				'visible'   => $a->get_visible(),
				'variation' => $a->get_variation(),
				'options'   => array(),
			);
			if ( $a->is_taxonomy() ) {
				$row['label'] = wc_attribute_label( $a->get_name() );
				$tax_obj      = $a->get_taxonomy_object();
				$row['type']  = $tax_obj ? $tax_obj->attribute_type : 'select';
				if ( $tax_obj ) {
					$row['order_by']     = $tax_obj->attribute_orderby;
					$row['has_archives'] = (bool) $tax_obj->attribute_public;
				}
				foreach ( $a->get_terms() ? $a->get_terms() : array() as $term ) {
					// meta: the swatch colour / image and everything else that swatch plugins keep on the value.
					$row['options'][] = array( 'name' => $term->name, 'slug' => $term->slug, 'description' => $term->description, 'meta' => self::term_meta( $term->term_id, $embed ) );
				}
			} else {
				$row['options'] = array_values( $a->get_options() );
			}
			$d['attributes'][] = $row;
		}

		if ( $p->is_type( 'variable' ) ) {
			foreach ( $p->get_children( 'edit' ) as $vid ) {
				$v = wc_get_product( $vid );
				if ( ! $v ) {
					continue;
				}
				$d['variations'][] = array(
					'id'          => $v->get_id(),
					'status'      => $v->get_status( 'edit' ),
					'menu_order'  => $v->get_menu_order( 'edit' ),
					'description' => $v->get_description( 'edit' ),
					'attributes'  => $v->get_attributes( 'edit' ),
					'image'       => self::image( $v->get_image_id( 'edit' ), $embed ),
					'meta'        => self::meta( $v ),
				) + self::stock_and_price( $v );
			}
		}
		return apply_filters( 'izot_pt_export_product', $d, $p );
	}

	/** Prices, stock, identifiers, shipping and tax – shared by products and variations. */
	private static function stock_and_price( WC_Product $p ) {
		$d = array(
			'sku'               => $p->get_sku( 'edit' ),
			'regular_price'     => $p->get_regular_price( 'edit' ),
			'sale_price'        => $p->get_sale_price( 'edit' ),
			'date_on_sale_from' => $p->get_date_on_sale_from( 'edit' ) ? $p->get_date_on_sale_from( 'edit' )->date( 'c' ) : '',
			'date_on_sale_to'   => $p->get_date_on_sale_to( 'edit' ) ? $p->get_date_on_sale_to( 'edit' )->date( 'c' ) : '',
			'tax_status'        => $p->get_tax_status( 'edit' ),
			'tax_class'         => $p->get_tax_class( 'edit' ),
			'manage_stock'      => $p->get_manage_stock( 'edit' ),
			'stock_quantity'    => $p->get_stock_quantity( 'edit' ),
			'stock_status'      => $p->get_stock_status( 'edit' ),
			'backorders'        => $p->get_backorders( 'edit' ),
			'low_stock_amount'  => $p->get_low_stock_amount( 'edit' ),
			'sold_individually' => $p->get_sold_individually( 'edit' ),
			'weight'            => $p->get_weight( 'edit' ),
			'length'            => $p->get_length( 'edit' ),
			'width'             => $p->get_width( 'edit' ),
			'height'            => $p->get_height( 'edit' ),
			'virtual'           => $p->get_virtual( 'edit' ),
			'downloadable'      => $p->get_downloadable( 'edit' ),
			'shipping_class'    => $p->get_shipping_class(),
		);
		// The name too, so a missing shipping class is created with its real name, not the slug.
		$sc = $p->get_shipping_class_id( 'edit' ) ? get_term( $p->get_shipping_class_id( 'edit' ), 'product_shipping_class' ) : null;
		if ( $sc && ! is_wp_error( $sc ) ) {
			$d['shipping_class_name'] = $sc->name;
		}
		if ( method_exists( $p, 'get_global_unique_id' ) ) {
			$d['global_unique_id'] = $p->get_global_unique_id( 'edit' );
		}
		return $d;
	}

	/** All product meta that is not a core WooCommerce field – incl. every IZOT Склад (_ism_*) field. */
	private static function meta( WC_Product $p ) {
		$out  = array();
		$skip = self::skipped_meta();
		foreach ( $p->get_meta_data() as $m ) {
			$k = $m->key;
			if ( in_array( $k, $skip, true ) || 0 === strpos( $k, '_transient' ) ) {
				continue;
			}
			$m->value = self::portable_meta( $k, $m->value );
			// Several values under the same key are kept as a list.
			if ( array_key_exists( $k, $out ) ) {
				$out[ $k ] = isset( $out[ $k ]['__multi'] ) ? $out[ $k ] : array( '__multi' => array( $out[ $k ] ) );
				$out[ $k ]['__multi'][] = $m->value;
			} else {
				$out[ $k ] = $m->value;
			}
		}
		return $out;
	}

	/**
	 * Meta that holds ids of this site (SEO plugins): a category id is exported as its path, an image id as the image.
	 * Yoast: _yoast_wpseo_primary_{taxonomy}, _yoast_wpseo_opengraph-image-id, _yoast_wpseo_twitter-image-id;
	 * Rank Math: rank_math_primary_{taxonomy}, rank_math_facebook_image_id, rank_math_twitter_image_id.
	 */
	private static function portable_meta( $k, $v ) {
		if ( preg_match( '/^(?:_yoast_wpseo_primary_|rank_math_primary_)(.+)$/', $k, $m ) && taxonomy_exists( $m[1] ) && is_numeric( $v ) && (int) $v > 0 ) {
			$t = get_term( (int) $v, $m[1] );
			if ( $t && ! is_wp_error( $t ) ) {
				$path = array();
				for ( $cur = $t; $cur && ! is_wp_error( $cur ); $cur = $cur->parent ? get_term( $cur->parent, $m[1] ) : null ) {
					array_unshift( $path, array( 'name' => $cur->name, 'slug' => $cur->slug ) );
				}
				return array( '__term' => array( 'taxonomy' => $m[1], 'path' => $path ) );
			}
		}
		if ( in_array( $k, array( '_yoast_wpseo_opengraph-image-id', '_yoast_wpseo_twitter-image-id', 'rank_math_facebook_image_id', 'rank_math_twitter_image_id' ), true ) && is_numeric( $v ) && (int) $v > 0 ) {
			$img = self::image( (int) $v, false );
			return $img ? array( '__image' => $img ) : $v;
		}
		return $v;
	}

	/** Terms as paths from the top: [ ["Филаменти","PLA"] … ] with names and slugs. */
	private static function term_paths( $post_id, $tax ) {
		$terms = get_the_terms( $post_id, $tax );
		if ( ! $terms || is_wp_error( $terms ) ) {
			return array();
		}
		$out = array();
		foreach ( $terms as $t ) {
			$path = array();
			$cur  = $t;
			while ( $cur && ! is_wp_error( $cur ) ) {
				array_unshift( $path, array( 'name' => $cur->name, 'slug' => $cur->slug ) );
				$cur = $cur->parent ? get_term( $cur->parent, $tax ) : null;
			}
			$out[] = $path;
		}
		return $out;
	}

	/** Term meta that belongs to this site only. */
	public static function skipped_term_meta() {
		return apply_filters( 'izot_pt_skipped_term_meta', array( 'product_count_product_cat', 'product_count_product_tag' ) );
	}

	/**
	 * All meta of an attribute value – the colour of a colour swatch, the image of an image swatch and the rest.
	 * Works with any swatches plugin, because they all keep these as term meta.
	 * A value that points to an image in the media library is exported as that image: [ '__image' => … ].
	 */
	public static function term_meta( $term_id, $embed ) {
		$out  = array();
		$skip = self::skipped_term_meta();
		foreach ( (array) get_term_meta( $term_id ) as $k => $values ) {
			if ( in_array( $k, $skip, true ) || 0 === strpos( $k, '_wp_' ) ) {
				continue;
			}
			$values = array_map( 'maybe_unserialize', (array) $values );
			foreach ( $values as $i => $v ) {
				if ( preg_match( '/image|thumb|photo|picture/i', $k ) && is_numeric( $v ) && (int) $v > 0 && 'attachment' === get_post_type( (int) $v ) ) {
					$values[ $i ] = array( '__image' => self::image( (int) $v, $embed ) );
				}
			}
			$out[ $k ] = 1 === count( $values ) ? $values[0] : array( '__multi' => array_values( $values ) );
		}
		return apply_filters( 'izot_pt_export_term_meta', $out, $term_id );
	}

	private static function skus( $ids ) {
		return array_values( array_filter( array_map( function ( $id ) {
			$p = wc_get_product( $id );
			return $p ? $p->get_sku() : '';
		}, (array) $ids ) ) );
	}

	public static function image( $id, $embed ) {
		$id = absint( $id );
		if ( ! $id || 'attachment' !== get_post_type( $id ) ) {
			return null;
		}
		$file = get_attached_file( $id );
		$img  = array(
			'url'      => wp_get_attachment_url( $id ),
			'filename' => $file ? wp_basename( $file ) : wp_basename( (string) wp_get_attachment_url( $id ) ),
			'mime'     => get_post_mime_type( $id ),
			'title'    => get_the_title( $id ),
			'alt'      => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'caption'  => (string) wp_get_attachment_caption( $id ),
		);
		if ( $embed && $file && is_readable( $file ) && filesize( $file ) <= 8 * MB_IN_BYTES ) {
			$img['data'] = base64_encode( file_get_contents( $file ) ); // phpcs:ignore
		}
		return $img;
	}
}
