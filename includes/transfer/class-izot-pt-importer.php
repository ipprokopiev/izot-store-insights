<?php
defined( 'ABSPATH' ) || exit;

/**
 * Creates or updates products from an export file.
 *
 * Call preview() first to see what run() will do – it reads only and changes nothing.
 *
 * Options:
 *  - mode:   'new'    – always create a new product (if the SKU is taken, the copy gets no SKU);
 *            'update' – update the product with the same SKU (create it if there is none).
 *  - status: 'draft'  – imported as a draft; 'keep' – the status from the file.
 *  - stock:  true     – take the stock quantities from the file; false – start with 0 / out of stock.
 */
class IZOT_PT_Importer {

	private $opt;
	private $images  = array(); // url => attachment id (within one import)
	private $created = array(); // old id => new id
	private $links   = array(); // new id => [upsells, cross_sells, children] (SKUs)
	private $fresh   = array(); // term id => true for terms created by this import
	private $same_site = false;
	public $log      = array(); // [ [level, message] ]
	public $results  = array(); // [ [id, name, action] ]

	public function __construct( $options = array() ) {
		$this->opt = wp_parse_args( $options, array( 'mode' => 'new', 'status' => 'draft', 'stock' => true ) );
	}

	/** Reads and checks a file. Returns the data or WP_Error. */
	public static function parse( $json ) {
		$d = json_decode( (string) $json, true );
		if ( IZOT_PT_Values::is_file( $d ) ) {
			return $d; // the values of one attribute with their colours – see IZOT_PT_Values
		}
		if ( ! is_array( $d ) || ( $d['format'] ?? '' ) !== IZOT_PT_Exporter::FORMAT || empty( $d['products'] ) || ! is_array( $d['products'] ) ) {
			return new WP_Error( 'izot_pt_format', __( 'This is not an IZOT product file.', 'izot-product-transfer' ) );
		}
		if ( (int) ( $d['version'] ?? 0 ) > IZOT_PT_Exporter::VERSION ) {
			return new WP_Error( 'izot_pt_version', __( 'The file was made by a newer version of IZOT Product Transfer. Update the plugin and try again.', 'izot-product-transfer' ) );
		}
		return $d;
	}

	public function run( $data ) {
		wc_set_time_limit( 300 );
		$same_site       = self::same_site( $data );
		$this->same_site = $same_site;
		foreach ( $data['products'] as $p ) {
			try {
				$this->product( $p, $same_site );
			} catch ( Exception $e ) {
				/* translators: 1: product name, 2: error */
				$this->log( 'error', sprintf( __( '“%1$s” was not imported: %2$s', 'izot-product-transfer' ), $p['name'] ?? '?', $e->getMessage() ) );
			}
		}
		$this->link_products();
		return $this->results;
	}

	/** Was the file exported from this very site? */
	public static function same_site( $data ) {
		return untrailingslashit( (string) ( $data['site'] ?? '' ) ) === untrailingslashit( home_url( '/' ) );
	}

	/* ---------- Preview (reads only – nothing is saved) ---------- */

	/**
	 * What run() would do with these options, without changing anything:
	 *  - products:   [ name, sku, type, variations, action (create|update|create_nosku), id (the existing product), notes [ [level, text] ] ]
	 *  - variations: for updates – how many are matched and how many are new
	 *  - create:     terms, attributes and values that will be created, grouped by a readable label
	 *  - images:     reuse / embedded / download counts and the hosts to download from
	 *  - skipped:    taxonomies from the file that do not exist here
	 */
	public function preview( $data ) {
		$same_site = self::same_site( $data );
		$plan      = array( 'products' => array(), 'create' => array(), 'images' => array( 'reuse' => 0, 'embedded' => 0, 'download' => 0, 'hosts' => array() ), 'skipped' => array(), 'attr_types' => array(), 'swatches' => array() );
		$claimed   = array(); // SKUs that earlier products in the file will take
		$in_file   = array();
		$seen_img  = array();
		foreach ( $data['products'] as $p ) {
			if ( '' !== (string) ( $p['sku'] ?? '' ) ) {
				$in_file[ (string) $p['sku'] ] = true;
			}
		}

		$add = function ( $group, $label ) use ( &$plan ) {
			$plan['create'][ $group ][ $label ] = true;
		};
		// Same lookup as term_id(): by slug, created when missing.
		$term_missing = function ( $tax, $slug, $name ) {
			$slug = sanitize_title( $slug ? $slug : $name );
			return '' !== $slug && ! get_term_by( 'slug', $slug, $tax );
		};
		$paths = function ( $tax, $list, $group ) use ( $term_missing, $add ) {
			foreach ( (array) $list as $path ) {
				$names = array();
				foreach ( (array) $path as $node ) {
					$names[] = (string) ( $node['name'] ?? $node['slug'] ?? '' );
					if ( $term_missing( $tax, $node['slug'] ?? '', $node['name'] ?? '' ) ) {
						$add( $group, implode( ' › ', $names ) );
					}
				}
			}
		};
		$tax_label = function ( $tax ) {
			$t = get_taxonomy( $tax );
			return $t ? $t->labels->name : $tax;
		};
		$images = function ( $img ) use ( &$plan, &$seen_img, $same_site ) {
			if ( empty( $img ) || ( empty( $img['url'] ) && empty( $img['data'] ) ) ) {
				return;
			}
			$key = (string) ( $img['url'] ?? md5( (string) $img['data'] ) );
			if ( isset( $seen_img[ $key ] ) ) {
				return;
			}
			$seen_img[ $key ] = true;
			if ( self::existing_image( $img, $same_site ) ) {
				$plan['images']['reuse']++;
			} elseif ( ! empty( $img['data'] ) ) {
				$plan['images']['embedded']++;
			} else {
				$plan['images']['download']++;
				$u    = wp_parse_url( (string) $img['url'] );
				$host = ! empty( $u['host'] ) ? $u['host'] . ( ! empty( $u['port'] ) ? ':' . $u['port'] : '' ) : '';
				if ( $host ) {
					$plan['images']['hosts'][ $host ] = true;
				}
			}
		};
		$shipping = function ( $row ) use ( $term_missing, $add ) {
			if ( ! empty( $row['shipping_class'] ) && $term_missing( 'product_shipping_class', $row['shipping_class'], $row['shipping_class'] ) ) {
				$add( __( 'Shipping classes', 'izot-product-transfer' ), (string) ( $row['shipping_class_name'] ?? $row['shipping_class'] ) );
			}
		};
		$gtin_note = function ( $row, $own_id, &$notes ) {
			$gtin = (string) ( $row['global_unique_id'] ?? '' );
			if ( '' === $gtin || ! function_exists( 'wc_get_product_id_by_global_unique_id' ) ) {
				return;
			}
			$own = $own_id && wc_get_product( $own_id ) && (string) wc_get_product( $own_id )->get_global_unique_id( 'edit' ) === $gtin;
			if ( ! $own && wc_get_product_id_by_global_unique_id( $gtin ) ) {
				/* translators: %s: barcode */
				$notes[] = array( 'warning', sprintf( __( 'The barcode (GTIN) %s is already used – it will not be set.', 'izot-product-transfer' ), $gtin ) );
			}
		};

		// A sale price that is not below the regular one is most likely a typo.
		$price_note = function ( $row, $who, &$notes ) {
			$reg  = (string) ( $row['regular_price'] ?? '' );
			$sale = (string) ( $row['sale_price'] ?? '' );
			if ( '' !== $sale && ( '' === $reg || (float) $sale >= (float) $reg ) ) {
				/* translators: 1: product or variation, 2: sale price, 3: regular price */
				$notes[] = array( 'warning', sprintf( __( '%1$s: the sale price %2$s is not lower than the price %3$s.', 'izot-product-transfer' ), $who, $sale, '' === $reg ? '–' : $reg ) );
			}
		};

		foreach ( $data['products'] as $d ) {
			$type  = in_array( $d['type'] ?? 'simple', array( 'simple', 'variable', 'grouped', 'external' ), true ) ? $d['type'] : 'simple';
			$sku   = (string) ( $d['sku'] ?? '' );
			$found = self::product_by_sku( $sku );
			$notes = array();
			$row   = array( 'name' => (string) ( $d['name'] ?? '' ), 'sku' => $sku, 'type' => $type, 'variations' => count( (array) ( $d['variations'] ?? array() ) ), 'id' => 0, 'var_matched' => 0, 'var_new' => 0 );

			if ( '' !== $sku && isset( $claimed[ $sku ] ) && ! $found ) {
				// An earlier product in the same file takes this SKU first.
				/* translators: %s: SKU */
				$notes[] = array( 'warning', sprintf( __( 'SKU “%s” appears more than once in the file.', 'izot-product-transfer' ), $sku ) );
				$row['action'] = 'update' === $this->opt['mode'] ? 'update' : 'create_nosku';
			} elseif ( 'update' === $this->opt['mode'] && $found ) {
				$row['action'] = 'update';
				$row['id']     = $found;
				$existing_type = wc_get_product( $found )->get_type();
				if ( $existing_type !== $type ) {
					/* translators: 1: type in this shop, 2: type in the file */
					$notes[] = array( 'warning', sprintf( __( 'The product here is “%1$s”, in the file it is “%2$s”.', 'izot-product-transfer' ), wc_get_product_types()[ $existing_type ] ?? $existing_type, wc_get_product_types()[ $type ] ?? $type ) );
				}
			} elseif ( $found ) {
				$row['action'] = 'create_nosku';
				$row['id']     = $found;
			} else {
				$row['action'] = 'create';
			}
			if ( '' !== $sku ) {
				$claimed[ $sku ] = true;
			}
			$gtin_note( $d, 'update' === $row['action'] ? $row['id'] : 0, $notes );
			$price_note( $d, $row['name'], $notes );

			$paths( 'product_cat', $d['categories'] ?? array(), $tax_label( 'product_cat' ) );
			$paths( 'product_tag', $d['tags'] ?? array(), $tax_label( 'product_tag' ) );
			foreach ( (array) ( $d['taxonomies'] ?? array() ) as $tax => $list ) {
				if ( taxonomy_exists( $tax ) ) {
					$paths( $tax, $list, $tax_label( $tax ) );
				} else {
					$plan['skipped'][ $tax ] = true;
				}
			}
			$shipping( $d );

			foreach ( (array) ( $d['attributes'] ?? array() ) as $a ) {
				if ( empty( $a['taxonomy'] ) ) {
					continue;
				}
				$tax   = (string) $a['name'];
				$label = (string) ( $a['label'] ?? substr( $tax, 3 ) );
				$aid   = wc_attribute_taxonomy_id_by_name( $tax );
				$new   = ! $aid;
				if ( $new ) {
					$add( __( 'Attributes', 'izot-product-transfer' ), $label );
				}
				$state = self::type_state( $aid, $a );
				if ( 'ok' !== $state || ( $new && 'select' !== ( $a['type'] ?? 'select' ) ) ) {
					$plan['attr_types'][ $tax ] = array( 'label' => $label, 'type' => 'missing' === $state ? (string) $a['type'] : self::type_label( $a['type'] ), 'state' => $new && 'ok' === $state ? 'new' : $state );
				}
				foreach ( (array) ( $a['options'] ?? array() ) as $o ) {
					$vname   = (string) ( $o['name'] ?? $o['slug'] ?? '' );
					$missing = $new || $term_missing( $tax, $o['slug'] ?? '', $o['name'] ?? '' );
					if ( $missing ) {
						$add( __( 'Attribute values', 'izot-product-transfer' ), $label . ': ' . $vname );
					}
					$meta = (array) ( $o['meta'] ?? array() );
					if ( ! $meta || isset( $plan['swatches'][ $tax . '|' . ( $o['slug'] ?? $vname ) ] ) ) {
						continue;
					}
					$t     = $missing ? null : get_term_by( 'slug', sanitize_title( ( $o['slug'] ?? '' ) ? $o['slug'] : $vname ), $tax );
					$what  = array_count_values( $this->term_meta_plan( $t ? $t->term_id : 0, $meta, $missing ) );
					$image = null;
					foreach ( $meta as $mv ) {
						if ( is_array( $mv ) && ! empty( $mv['__image'] ) ) {
							$image = $mv['__image'];
							$images( $image );
						}
					}
					$color = self::swatch_color( $meta );
					if ( ! $color && ! $image ) {
						continue; // only order and other technical data – nothing to show
					}
					$cur = $t ? self::swatch_color( array_map( function ( $x ) {
						return $x[0] ?? '';
					}, (array) get_term_meta( $t->term_id ) ) ) : '';
					$action = ! empty( $what['replace'] ) ? 'replace' : ( ! empty( $what['set'] ) ? ( $missing ? 'new' : 'set' ) : 'keep' );
					if ( 'keep' === $action && ( ! $color || strtolower( $cur ) === strtolower( $color ) ) ) {
						continue; // the same as here – nothing to show
					}
					$plan['swatches'][ $tax . '|' . ( $o['slug'] ?? $vname ) ] = array(
						'label'   => $label . ': ' . $vname,
						'color'   => $color,
						'current' => $cur,
						'image'   => $image ? (string) ( $image['url'] ?? '' ) : '',
						'action'  => $action,
					);
				}
			}

			$images( $d['images']['featured'] ?? null );
			foreach ( (array) ( $d['images']['gallery'] ?? array() ) as $g ) {
				$images( $g );
			}

			// Variations: the same matching as variations().
			if ( 'variable' === $type ) {
				$existing = array();
				if ( 'update' === $row['action'] && $row['id'] ) {
					foreach ( wc_get_product( $row['id'] )->get_children() as $vid ) {
						$v = wc_get_product( $vid );
						if ( $v ) {
							$existing[] = $v;
						}
					}
				}
				$taken_skus = array();
				foreach ( (array) ( $d['variations'] ?? array() ) as $r ) {
					$attrs = array();
					foreach ( (array) ( $r['attributes'] ?? array() ) as $k => $val ) {
						$attrs[ sanitize_title( $k ) ] = (string) $val;
					}
					$match = null;
					foreach ( $existing as $e ) {
						if ( ( '' !== (string) ( $r['sku'] ?? '' ) && $e->get_sku() === $r['sku'] ) || $e->get_attributes() == $attrs ) { // phpcs:ignore
							$match = $e;
							break;
						}
					}
					$match ? $row['var_matched']++ : $row['var_new']++;
					$vsku = (string) ( $r['sku'] ?? '' );
					if ( '' !== $vsku ) {
						$taken = wc_get_product_id_by_sku( $vsku );
						if ( ( $taken && ( ! $match || $taken !== $match->get_id() ) ) || isset( $claimed[ $vsku ] ) ) {
							$taken_skus[] = $vsku;
						}
						$claimed[ $vsku ] = true;
					}
					$gtin_note( $r, $match ? $match->get_id() : 0, $notes );
					$price_note( $r, '' !== $vsku ? $vsku : implode( ', ', array_map( 'strval', (array) ( $r['attributes'] ?? array() ) ) ), $notes );
					$shipping( $r );
					$images( $r['image'] ?? null );
				}
				if ( $taken_skus ) {
					/* translators: 1: number of variations, 2: SKUs */
					$notes[] = array( 'warning', sprintf( _n( '%1$d variation SKU is already used – that variation will have no SKU: %2$s', '%1$d variation SKUs are already used – those variations will have no SKU: %2$s', count( $taken_skus ), 'izot-product-transfer' ), count( $taken_skus ), implode( ', ', $taken_skus ) ) );
				}
				if ( $row['var_matched'] && count( $existing ) > $row['var_matched'] ) {
					$extra = count( $existing ) - $row['var_matched'];
					/* translators: %d: number of variations */
					$notes[] = array( 'info', sprintf( _n( '%d variation here is not in the file – it stays as it is.', '%d variations here are not in the file – they stay as they are.', $extra, 'izot-product-transfer' ), $extra ) );
				}
			}

			// Linked products: in this shop or in the same file.
			$missing = array();
			foreach ( array( 'upsells', 'cross_sells', 'children' ) as $k ) {
				foreach ( array_filter( (array) ( $d[ $k ] ?? array() ) ) as $lsku ) {
					if ( ! isset( $in_file[ $lsku ] ) && ! wc_get_product_id_by_sku( $lsku ) ) {
						$missing[] = $lsku;
					}
				}
			}
			if ( $missing ) {
				/* translators: %s: SKUs */
				$notes[] = array( 'info', sprintf( __( 'Linked products not in this shop or in the file (they will be skipped): %s', 'izot-product-transfer' ), implode( ', ', array_unique( $missing ) ) ) );
			}

			$row['notes']         = $notes;
			$plan['products'][] = $row;
		}

		foreach ( $plan['create'] as $group => $labels ) {
			$plan['create'][ $group ] = array_keys( $labels );
		}
		$plan['images']['hosts'] = array_keys( $plan['images']['hosts'] );
		$plan['skipped']         = array_keys( $plan['skipped'] );
		$plan['attr_types']      = array_values( $plan['attr_types'] );
		$plan['swatches']        = array_values( $plan['swatches'] );
		return apply_filters( 'izot_pt_preview', $plan, $data, $this );
	}

	/** Id of the product (not a variation) with this SKU, or 0. */
	private static function product_by_sku( $sku ) {
		$id = '' !== (string) $sku ? wc_get_product_id_by_sku( $sku ) : 0;
		$p  = $id ? wc_get_product( $id ) : null;
		return $p && ! $p->is_type( 'variation' ) ? (int) $id : 0;
	}

	private function log( $level, $msg ) {
		$this->log[] = array( $level, $msg );
	}

	/* ---------- Product ---------- */

	private function product( $d, $same_site ) {
		$type  = in_array( $d['type'] ?? 'simple', array( 'simple', 'variable', 'grouped', 'external' ), true ) ? $d['type'] : 'simple';
		$sku   = (string) ( $d['sku'] ?? '' );
		$found = self::product_by_sku( $sku );

		$update = 'update' === $this->opt['mode'] && $found;
		if ( $update ) {
			$class = WC_Product_Factory::get_product_classname( $found, $type );
			$prod  = new $class( $found );
			$action = 'updated';
		} else {
			$class = WC_Product_Factory::get_product_classname( 0, $type );
			$prod  = new $class();
			$action = 'created';
			if ( $found ) {
				/* translators: %s: SKU */
				$this->log( 'warning', sprintf( __( 'SKU “%s” is already used by another product – the copy was created without a SKU.', 'izot-product-transfer' ), $sku ) );
				$sku = '';
			}
		}

		$prod->set_name( $d['name'] ?? '' );
		if ( ! $update ) {
			$prod->set_slug( $d['slug'] ?? '' );
		}
		$prod->set_description( $d['description'] ?? '' );
		$prod->set_short_description( $d['short_description'] ?? '' );
		$prod->set_menu_order( (int) ( $d['menu_order'] ?? 0 ) );
		$prod->set_catalog_visibility( $d['catalog_visibility'] ?? 'visible' );
		$prod->set_featured( ! empty( $d['featured'] ) );
		$prod->set_reviews_allowed( ! empty( $d['reviews_allowed'] ) );
		$prod->set_purchase_note( $d['purchase_note'] ?? '' );
		$prod->set_status( 'keep' === $this->opt['status'] ? ( $d['status'] ?? 'draft' ) : 'draft' );
		$this->common( $prod, $d, $sku, false );

		if ( 'external' === $type ) {
			$prod->set_product_url( $d['product_url'] ?? '' );
			$prod->set_button_text( $d['button_text'] ?? '' );
		}
		if ( ! empty( $d['downloads'] ) ) {
			$downloads = array();
			foreach ( $d['downloads'] as $dl ) {
				$o = new WC_Product_Download();
				$o->set_name( $dl['name'] ?? '' );
				$o->set_file( $dl['file'] ?? '' );
				$o->set_id( md5( $dl['file'] ?? '' ) );
				$downloads[] = $o;
			}
			$prod->set_downloads( $downloads );
			$prod->set_download_limit( $d['download_limit'] ?? -1 );
			$prod->set_download_expiry( $d['download_expiry'] ?? -1 );
		}

		$prod->set_category_ids( $this->terms( $d['categories'] ?? array(), 'product_cat' ) );
		$prod->set_tag_ids( $this->terms( $d['tags'] ?? array(), 'product_tag' ) );

		// Attributes (creating missing global attributes and their values).
		$attrs = array();
		foreach ( (array) ( $d['attributes'] ?? array() ) as $a ) {
			$obj = $this->attribute( $a );
			if ( $obj ) {
				$attrs[] = $obj;
			}
		}
		$prod->set_attributes( $attrs );
		$prod->set_default_attributes( (array) ( $d['default_attributes'] ?? array() ) );

		// Images.
		$img = ! empty( $d['images']['featured'] ) ? $this->image( $d['images']['featured'], $same_site ) : 0;
		$prod->set_image_id( $img );
		$gallery = array();
		foreach ( (array) ( $d['images']['gallery'] ?? array() ) as $g ) {
			$gid = $this->image( $g, $same_site );
			if ( $gid ) {
				$gallery[] = $gid;
			}
		}
		$prod->set_gallery_image_ids( $gallery );

		$this->meta( $prod, (array) ( $d['meta'] ?? array() ) );
		$id = $prod->save();

		// Other taxonomies (brand etc.) – only where the taxonomy exists on this site.
		foreach ( (array) ( $d['taxonomies'] ?? array() ) as $tax => $paths ) {
			if ( taxonomy_exists( $tax ) ) {
				wp_set_object_terms( $id, $this->terms( $paths, $tax ), $tax );
			} else {
				/* translators: %s: taxonomy name */
				$this->log( 'info', sprintf( __( 'The taxonomy “%s” does not exist on this site – skipped.', 'izot-product-transfer' ), $tax ) );
			}
		}

		if ( 'variable' === $type ) {
			$this->variations( $id, (array) ( $d['variations'] ?? array() ), $same_site, $update );
			WC_Product_Variable::sync( $id );
		}

		$this->created[ (int) ( $d['id'] ?? 0 ) ] = $id;
		$this->links[ $id ]                       = array( $d['upsells'] ?? array(), $d['cross_sells'] ?? array(), $d['children'] ?? array() );
		$this->results[]                          = array( $id, $prod->get_name(), $action );
		do_action( 'izot_pt_imported_product', $id, $d, $this );
	}

	/** Prices, stock, identifiers, shipping and tax – for products and variations. */
	private function common( WC_Product $p, $d, $sku, $is_variation ) {
		$this->safe( function () use ( $p, $sku ) {
			$p->set_sku( $sku );
		}, __( 'SKU', 'izot-product-transfer' ) );
		if ( method_exists( $p, 'set_global_unique_id' ) && ! empty( $d['global_unique_id'] ) ) {
			$gtin = (string) $d['global_unique_id'];
			$own  = $p->get_id() && (string) $p->get_global_unique_id( 'edit' ) === $gtin;
			if ( ! $own && function_exists( 'wc_get_product_id_by_global_unique_id' ) && wc_get_product_id_by_global_unique_id( $gtin ) ) {
				/* translators: %s: barcode */
				$this->log( 'warning', sprintf( __( 'The barcode (GTIN) %s is already used by another product – it was not set on the copy.', 'izot-product-transfer' ), $gtin ) );
			} else {
				$this->safe( function () use ( $p, $gtin ) {
					$p->set_global_unique_id( $gtin );
				}, 'GTIN' );
			}
		}
		$p->set_regular_price( $d['regular_price'] ?? '' );
		$p->set_sale_price( $d['sale_price'] ?? '' );
		$p->set_date_on_sale_from( ! empty( $d['date_on_sale_from'] ) ? $d['date_on_sale_from'] : null );
		$p->set_date_on_sale_to( ! empty( $d['date_on_sale_to'] ) ? $d['date_on_sale_to'] : null );
		$p->set_tax_status( $d['tax_status'] ?? 'taxable' );
		$p->set_tax_class( $d['tax_class'] ?? '' );
		$manage = $d['manage_stock'] ?? false;
		$p->set_manage_stock( $is_variation && 'parent' === $manage ? 'parent' : (bool) $manage );
		if ( $this->opt['stock'] ) {
			$p->set_stock_quantity( $d['stock_quantity'] ?? null );
			$p->set_stock_status( $d['stock_status'] ?? 'instock' );
		} else {
			$p->set_stock_quantity( $manage && 'parent' !== $manage ? 0 : null );
			$p->set_stock_status( 'outofstock' );
		}
		$p->set_backorders( $d['backorders'] ?? 'no' );
		$p->set_low_stock_amount( $d['low_stock_amount'] ?? '' );
		$p->set_sold_individually( ! empty( $d['sold_individually'] ) );
		$p->set_weight( $d['weight'] ?? '' );
		$p->set_length( $d['length'] ?? '' );
		$p->set_width( $d['width'] ?? '' );
		$p->set_height( $d['height'] ?? '' );
		$p->set_virtual( ! empty( $d['virtual'] ) );
		$p->set_downloadable( ! empty( $d['downloadable'] ) );
		$p->set_shipping_class_id( ! empty( $d['shipping_class'] ) ? $this->term_id( 'product_shipping_class', $d['shipping_class'], $d['shipping_class_name'] ?? $d['shipping_class'] ) : 0 );
	}

	private function safe( $fn, $what ) {
		try {
			$fn();
		} catch ( WC_Data_Exception $e ) {
			/* translators: 1: field, 2: error */
			$this->log( 'warning', sprintf( __( '%1$s was not set: %2$s', 'izot-product-transfer' ), $what, $e->getMessage() ) );
		}
	}

	/* ---------- Variations ---------- */

	private function variations( $parent_id, $rows, $same_site, $update ) {
		// When updating, existing variations are matched by SKU, then by their attributes.
		$existing = array();
		if ( $update ) {
			foreach ( wc_get_product( $parent_id )->get_children() as $vid ) {
				$v = wc_get_product( $vid );
				if ( $v ) {
					$existing[] = $v;
				}
			}
		}
		foreach ( $rows as $r ) {
			$attrs = array();
			foreach ( (array) ( $r['attributes'] ?? array() ) as $k => $val ) {
				$attrs[ sanitize_title( $k ) ] = (string) $val;
			}
			$v = null;
			foreach ( $existing as $e ) {
				if ( ( '' !== (string) ( $r['sku'] ?? '' ) && $e->get_sku() === $r['sku'] ) || $e->get_attributes() == $attrs ) { // phpcs:ignore
					$v = $e;
					break;
				}
			}
			if ( ! $v ) {
				$v = new WC_Product_Variation();
				$v->set_parent_id( $parent_id );
			}
			$sku = (string) ( $r['sku'] ?? '' );
			if ( '' !== $sku ) {
				$taken = wc_get_product_id_by_sku( $sku );
				if ( $taken && $taken !== $v->get_id() ) {
					/* translators: %s: SKU */
					$this->log( 'warning', sprintf( __( 'Variation SKU “%s” is already used – the variation was created without a SKU.', 'izot-product-transfer' ), $sku ) );
					$sku = '';
				}
			}
			$v->set_attributes( $attrs );
			$v->set_status( $r['status'] ?? 'publish' );
			$v->set_menu_order( (int) ( $r['menu_order'] ?? 0 ) );
			$v->set_description( $r['description'] ?? '' );
			$this->common( $v, $r, $sku, true );
			$v->set_image_id( ! empty( $r['image'] ) ? $this->image( $r['image'], $same_site ) : 0 );
			$this->meta( $v, (array) ( $r['meta'] ?? array() ) );
			$v->save();
		}
	}

	/* ---------- Meta (incl. IZOT Склад) ---------- */

	private function meta( WC_Product $p, $meta ) {
		$skip = IZOT_PT_Exporter::skipped_meta();
		foreach ( $meta as $k => $val ) {
			if ( in_array( $k, $skip, true ) ) {
				continue;
			}
			// Without stock: IZOT Склад keeps the locations, but with 0 units in each.
			if ( ! $this->opt['stock'] && '_ism_location_allocations' === $k && is_array( $val ) ) {
				$val = array_map( function () {
					return 0;
				}, $val );
			}
			$val = $this->portable_meta( $val );
			// Yoast keeps the social image both as an id and as an address – the address must follow the new id.
			if ( preg_match( '/^_yoast_wpseo_(opengraph|twitter)-image$/', $k, $m ) && isset( $meta[ $k . '-id' ] ) ) {
				$new = $this->portable_meta( $meta[ $k . '-id' ] );
				$val = $new && is_numeric( $new ) ? (string) wp_get_attachment_url( (int) $new ) : $val;
			}
			$p->delete_meta_data( $k );
			if ( is_array( $val ) && isset( $val['__multi'] ) ) {
				foreach ( $val['__multi'] as $one ) {
					$p->add_meta_data( $k, $one, false );
				}
			} else {
				$p->update_meta_data( $k, $val );
			}
		}
	}

	/** Back from the export form of id meta (SEO primary category, social images) to ids of this site. */
	private function portable_meta( $val ) {
		if ( is_array( $val ) && isset( $val['__term'] ) ) {
			$tax = (string) ( $val['__term']['taxonomy'] ?? '' );
			$ids = taxonomy_exists( $tax ) ? $this->terms( array( (array) ( $val['__term']['path'] ?? array() ) ), $tax ) : array();
			return $ids ? (string) $ids[0] : '';
		}
		if ( is_array( $val ) && isset( $val['__image'] ) ) {
			$id = $val['__image'] ? $this->image( $val['__image'], $this->same_site ) : 0;
			return $id ? (string) $id : '';
		}
		return $val;
	}

	/* ---------- Terms and attributes ---------- */

	/** Finds or creates the terms of each path (parent → child) and returns the ids of the last ones. */
	private function terms( $paths, $tax ) {
		$ids = array();
		foreach ( (array) $paths as $path ) {
			$parent = 0;
			$id     = 0;
			foreach ( (array) $path as $node ) {
				$id     = $this->term_id( $tax, $node['slug'] ?? '', $node['name'] ?? '', $parent );
				$parent = $id;
				if ( ! $id ) {
					break;
				}
			}
			if ( $id ) {
				$ids[] = $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	private function term_id( $tax, $slug, $name, $parent = 0, $description = '' ) {
		$slug = sanitize_title( $slug ? $slug : $name );
		if ( '' === $slug ) {
			return 0;
		}
		$t = get_term_by( 'slug', $slug, $tax );
		if ( $t ) {
			return (int) $t->term_id;
		}
		$r = wp_insert_term( $name ? $name : $slug, $tax, array( 'slug' => $slug, 'parent' => (int) $parent, 'description' => (string) $description ) );
		if ( is_wp_error( $r ) ) {
			if ( 'term_exists' === $r->get_error_code() ) {
				return (int) $r->get_error_data();
			}
			$this->log( 'warning', $r->get_error_message() );
			return 0;
		}
		$this->fresh[ (int) $r['term_id'] ] = true;
		return (int) $r['term_id'];
	}

	private function attribute( $a ) {
		$obj = new WC_Product_Attribute();
		if ( ! empty( $a['taxonomy'] ) ) {
			$tax = (string) $a['name'];                         // pa_color
			$id  = wc_attribute_taxonomy_id_by_name( $tax );
			if ( ! $id ) {
				$id = wc_create_attribute( array(
					'name'         => $a['label'] ?? substr( $tax, 3 ),
					'slug'         => wc_attribute_taxonomy_slug( $tax ),
					'type'         => $a['type'] ?? 'select',
					'order_by'     => $a['order_by'] ?? 'menu_order',
					'has_archives' => ! empty( $a['has_archives'] ),
				) );
				if ( is_wp_error( $id ) ) {
					$this->log( 'warning', $id->get_error_message() );
					return null;
				}
				/* translators: %s: attribute name */
				$this->log( 'info', sprintf( __( 'Created the attribute “%s”.', 'izot-product-transfer' ), $a['label'] ?? $tax ) );
			}
			$this->attribute_type( $id, $a );
			if ( ! taxonomy_exists( $tax ) ) { // a newly created attribute is registered on the next page load
				register_taxonomy( $tax, array( 'product', 'product_variation' ), array( 'hierarchical' => false, 'show_ui' => false, 'query_var' => true, 'rewrite' => false ) );
			}
			$term_ids = array();
			foreach ( (array) ( $a['options'] ?? array() ) as $o ) {
				$tid = $this->term_id( $tax, $o['slug'] ?? '', $o['name'] ?? '', 0, $o['description'] ?? '' );
				if ( $tid ) {
					$term_ids[] = $tid;
					$this->term_meta( $tid, (array) ( $o['meta'] ?? array() ), $a['label'] ?? $tax, $o['name'] ?? '' );
				}
			}
			$obj->set_id( $id );
			$obj->set_name( $tax );
			$obj->set_options( $term_ids );
		} else {
			$obj->set_id( 0 );
			$obj->set_name( (string) $a['name'] );
			$obj->set_options( array_map( 'strval', (array) ( $a['options'] ?? array() ) ) );
		}
		$obj->set_position( (int) ( $a['position'] ?? 0 ) );
		$obj->set_visible( ! empty( $a['visible'] ) );
		$obj->set_variation( ! empty( $a['variation'] ) );
		return $obj;
	}

	/**
	 * Attribute type (colour, image, button… from a swatches plugin). An existing attribute of the default
	 * type “select” takes the type from the file, when that type is available on this site.
	 * Returns 'ok' | 'change' | 'missing' (the type is not available here – install the same swatches plugin).
	 */
	private static function type_state( $id, $a ) {
		$type = (string) ( $a['type'] ?? 'select' );
		if ( 'select' === $type || '' === $type ) {
			return 'ok';
		}
		if ( ! array_key_exists( $type, wc_get_attribute_types() ) ) {
			return 'missing';
		}
		$cur = $id ? wc_get_attribute( $id ) : null;
		return $cur && 'select' === $cur->type ? 'change' : 'ok';
	}

	private function attribute_type( $id, $a ) {
		$label = $a['label'] ?? $a['name'];
		switch ( self::type_state( $id, $a ) ) {
			case 'change':
				$r = wc_update_attribute( $id, array( 'type' => $a['type'] ) );
				if ( ! is_wp_error( $r ) ) {
					/* translators: 1: attribute, 2: type */
					$this->log( 'info', sprintf( __( 'The attribute “%1$s” now has the type “%2$s”.', 'izot-product-transfer' ), $label, self::type_label( $a['type'] ) ) );
				}
				break;
			case 'missing':
				/* translators: 1: attribute, 2: type */
				$this->log( 'warning', sprintf( __( 'The attribute “%1$s” is of type “%2$s”, which is not available on this site – install the same swatches plugin. The colours and images of the values are imported and will show once it is active.', 'izot-product-transfer' ), $label, $a['type'] ) );
				break;
		}
	}

	private static function type_label( $type ) {
		$types = wc_get_attribute_types();
		return $types[ $type ] ?? $type;
	}

	/**
	 * What would happen with the meta of an attribute value: key => 'set' | 'replace' | 'keep'.
	 * New values get everything. Existing ones: missing meta is added; a different value is replaced only
	 * in “update” mode; images are never replaced.
	 */
	private function term_meta_plan( $tid, $meta, $fresh ) {
		$out  = array();
		$skip = IZOT_PT_Exporter::skipped_term_meta();
		foreach ( $meta as $k => $v ) {
			if ( in_array( $k, $skip, true ) ) {
				continue;
			}
			$cur = $tid && ! $fresh ? get_term_meta( $tid, $k, true ) : '';
			if ( '' === $cur || false === $cur || null === $cur ) {
				$out[ $k ] = 'set';
			} elseif ( is_array( $v ) && isset( $v['__image'] ) ) {
				$out[ $k ] = 'keep';
			} elseif ( $cur == $v ) { // phpcs:ignore
				$out[ $k ] = 'keep';
			} else {
				$out[ $k ] = 'update' === $this->opt['mode'] ? 'replace' : 'keep';
			}
		}
		return $out;
	}

	private function term_meta( $tid, $meta, $attr_label, $value_name ) {
		$changed = 0;
		foreach ( $this->term_meta_plan( $tid, $meta, isset( $this->fresh[ $tid ] ) ) as $k => $what ) {
			if ( 'keep' === $what ) {
				continue;
			}
			$values = is_array( $meta[ $k ] ) && isset( $meta[ $k ]['__multi'] ) ? $meta[ $k ]['__multi'] : array( $meta[ $k ] );
			delete_term_meta( $tid, $k );
			foreach ( $values as $v ) {
				if ( is_array( $v ) && isset( $v['__image'] ) ) {
					$v = $v['__image'] ? $this->image( $v['__image'], $this->same_site ) : 0;
					if ( ! $v ) {
						continue;
					}
				}
				add_term_meta( $tid, $k, $v );
			}
			$changed++;
		}
		if ( $changed && ! isset( $this->fresh[ $tid ] ) ) {
			/* translators: 1: attribute, 2: value */
			$this->log( 'info', sprintf( __( 'Updated the swatch / data of “%1$s: %2$s”.', 'izot-product-transfer' ), $attr_label, $value_name ) );
		}
	}

	/** A colour from the value meta (#1e73be / 1e73be), for the preview. */
	private static function swatch_color( $meta ) {
		foreach ( (array) $meta as $v ) {
			if ( is_string( $v ) && preg_match( '/^#?([0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/i', trim( $v ), $m ) ) {
				return '#' . $m[1];
			}
		}
		return '';
	}

	/* ---------- Images ---------- */

	/**
	 * Attachment id for an image from the file:
	 * embedded data → saved as a new file; same site → the existing image; another site → downloaded from its address.
	 */
	private function image( $img, $same_site ) {
		if ( empty( $img['url'] ) && empty( $img['data'] ) ) {
			return 0;
		}
		$key = (string) ( $img['url'] ?? md5( (string) $img['data'] ) );
		if ( isset( $this->images[ $key ] ) ) {
			return $this->images[ $key ];
		}
		$sig = self::image_signature( $img );
		$id  = self::existing_image( $img, $same_site );
		if ( ! $id ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			$name = sanitize_file_name( $img['filename'] ?? wp_basename( (string) ( $img['url'] ?? 'image.jpg' ) ) );
			if ( ! empty( $img['data'] ) ) {
				$bits = base64_decode( (string) $img['data'], true ); // phpcs:ignore
				$tmp  = $bits ? wp_tempnam( $name ) : '';
				if ( $tmp ) {
					file_put_contents( $tmp, $bits ); // phpcs:ignore
				}
			} else {
				$tmp = download_url( $img['url'], 60 );
			}
			if ( empty( $tmp ) || is_wp_error( $tmp ) ) {
				/* translators: %s: file name */
				$this->log( 'warning', sprintf( __( 'Image “%s” could not be downloaded from the other shop. Export again with “Put the images inside the file”.', 'izot-product-transfer' ), $name ) );
				$this->images[ $key ] = 0;
				return 0;
			}
			$id = media_handle_sideload( array( 'name' => $name, 'tmp_name' => $tmp ), 0, $img['title'] ?? '' );
			if ( is_wp_error( $id ) ) {
				wp_delete_file( $tmp );
				/* translators: 1: file name, 2: error */
				$this->log( 'warning', sprintf( __( 'Image “%1$s” could not be loaded: %2$s', 'izot-product-transfer' ), $name, $id->get_error_message() ) );
				$id = 0;
			} else {
				update_post_meta( $id, '_izot_pt_source', $sig );
				if ( ! empty( $img['alt'] ) ) {
					update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( $img['alt'] ) );
				}
				if ( ! empty( $img['caption'] ) ) {
					wp_update_post( array( 'ID' => $id, 'post_excerpt' => sanitize_text_field( $img['caption'] ) ) );
				}
			}
		}
		$this->images[ $key ] = (int) $id;
		return (int) $id;
	}

	/** The same picture from the same source. */
	private static function image_signature( $img ) {
		return md5( ! empty( $img['data'] ) ? (string) $img['data'] : (string) ( $img['url'] ?? '' ) );
	}

	/** An image already in this shop: the original on the same site, or one imported before (no duplicates). */
	private static function existing_image( $img, $same_site ) {
		$id = 0;
		if ( $same_site && ! empty( $img['url'] ) ) {
			$id = attachment_url_to_postid( $img['url'] );
		}
		if ( ! $id ) {
			$prev = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'fields' => 'ids', 'posts_per_page' => 1, 'meta_key' => '_izot_pt_source', 'meta_value' => self::image_signature( $img ) ) ); // phpcs:ignore
			$id   = $prev ? (int) $prev[0] : 0;
		}
		return (int) $id;
	}

	/* ---------- Linked products (by SKU, after all products are in) ---------- */

	private function link_products() {
		foreach ( $this->links as $id => $l ) {
			$p = wc_get_product( $id );
			if ( ! $p ) {
				continue;
			}
			$map = function ( $skus ) use ( $p ) {
				$ids = array();
				foreach ( array_filter( (array) $skus ) as $sku ) {
					$found = wc_get_product_id_by_sku( $sku );
					if ( $found ) {
						$ids[] = $found;
					} else {
						/* translators: 1: product name, 2: SKU */
						$this->log( 'info', sprintf( __( '“%1$s”: the linked product with SKU %2$s is not in this shop – export it too, or link it later.', 'izot-product-transfer' ), $p->get_name(), $sku ) );
					}
				}
				return $ids;
			};
			$p->set_upsell_ids( $map( $l[0] ) );
			$p->set_cross_sell_ids( $map( $l[1] ) );
			if ( $p->is_type( 'grouped' ) ) {
				$p->set_children( $map( $l[2] ) );
			}
			$p->save();
		}
	}
}
