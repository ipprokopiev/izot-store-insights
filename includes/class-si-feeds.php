<?php
defined( 'ABSPATH' ) || exit;

/**
 * Product feeds for price-comparison sites.
 *
 *  - pazaruvaj: the XML format of the Árukereső / Compari / Pazaruvaj group (<Products><Product>…).
 *  - google:    Google Merchant Center RSS 2.0 with g: fields – also accepted by Facebook/Instagram catalogs.
 *  - reviews:   Google Merchant Center product reviews (Product Reviews Feed 2.3) – the approved reviews of the shop,
 *               matched to the products by the same SKU / GTIN / brand as the google feed.
 *
 * Every variation is a separate offer (grouped by the parent product). The file is generated into uploads,
 * refreshed by cron (and on demand), and served from there – reading the feed does not load the shop.
 * The address contains a secret key, so only the sites you give it to can read it.
 */
class SI_Feeds {

	const TYPES = array( 'pazaruvaj', 'google', 'reviews' );

	public static function init() {
		add_action( 'init', array( __CLASS__, 'serve' ), 99 ); // after WooCommerce has registered products and categories
		add_action( 'si_feeds_cron', array( __CLASS__, 'regenerate_all' ) );
		if ( ! wp_next_scheduled( 'si_feeds_cron' ) ) {
			wp_schedule_event( time() + 10 * MINUTE_IN_SECONDS, 'twicedaily', 'si_feeds_cron' );
		}
	}

	public static function key() {
		$k = (string) get_option( 'si_feed_key' );
		if ( ! preg_match( '/^[a-z0-9]{16}$/', $k ) ) {
			$k = strtolower( wp_generate_password( 16, false, false ) );
			update_option( 'si_feed_key', $k, false );
		}
		return $k;
	}

	public static function url( $type ) {
		return add_query_arg( array( 'izot_feed' => $type, 'key' => self::key() ), home_url( '/' ) );
	}

	public static function enabled( $type ) {
		return in_array( $type, (array) SI_Settings::get( 'feeds_enabled' ), true );
	}

	private static function path( $type ) {
		$up = wp_upload_dir( null, false );
		return trailingslashit( $up['basedir'] ) . 'izot-feeds/' . $type . '-' . self::key() . '.xml';
	}

	/** Why a product is not in the feed – translated when shown (the feed itself is made in the background). */
	public static function skip_reason( $code ) {
		$map = array(
			'price'    => __( 'no price', 'store-insights' ),
			'image'    => __( 'no image', 'store-insights' ),
			'category' => __( 'no category', 'store-insights' ),
		);
		return $map[ $code ] ?? $code;
	}

	public static function status( $type ) {
		$s = get_option( 'si_feed_status_' . $type );
		return is_array( $s ) ? $s : array();
	}

	/* ---------- Serving ---------- */

	public static function serve() {
		if ( empty( $_GET['izot_feed'] ) ) {
			return;
		}
		$type = sanitize_key( wp_unslash( $_GET['izot_feed'] ) );
		$key  = isset( $_GET['key'] ) ? sanitize_key( wp_unslash( $_GET['key'] ) ) : '';
		if ( ! in_array( $type, self::TYPES, true ) || ! self::enabled( $type ) || ! hash_equals( self::key(), $key ) ) {
			status_header( 404 );
			exit;
		}
		$file = self::path( $type );
		// Older than 12 hours or missing → generate now (normally cron keeps it fresh).
		if ( ! file_exists( $file ) || filemtime( $file ) < time() - 12 * HOUR_IN_SECONDS ) {
			self::generate( $type );
		}
		if ( ! file_exists( $file ) ) {
			status_header( 503 );
			exit;
		}
		nocache_headers();
		header( 'Content-Type: application/xml; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		readfile( $file ); // phpcs:ignore
		exit;
	}

	public static function regenerate_all() {
		foreach ( self::TYPES as $type ) {
			if ( self::enabled( $type ) ) {
				self::generate( $type );
			}
		}
	}

	/* ---------- Offers ---------- */

	/** All offers (one per simple product or variation) plus the skipped products with the reason. */
	public static function offers( $type ) {
		$s        = SI_Settings::all();
		$excluded = array_flip( array_map( 'absint', (array) $s['feeds_excluded_cats'] ) );
		$skip_ids = array_flip( SI_Sales::excluded() );
		$offers   = array();
		$skipped  = array();
		$page     = 1;
		do {
			$products = wc_get_products( array( 'status' => 'publish', 'visibility' => 'catalog', 'type' => array( 'simple', 'variable', 'external' ), 'limit' => 200, 'page' => $page, 'orderby' => 'ID', 'order' => 'ASC' ) );
			foreach ( $products as $p ) {
				if ( isset( $skip_ids[ $p->get_id() ] ) || array_intersect_key( array_flip( $p->get_category_ids() ), $excluded ) ) {
					continue;
				}
				if ( 'yes' === $p->get_meta( '_si_feed_exclude' ) ) {
					continue;
				}
				$items = $p->is_type( 'variable' ) ? array_filter( array_map( 'wc_get_product', $p->get_visible_children() ) ) : array( $p );
				foreach ( $items as $item ) {
					$o = self::offer( $item, $p, $type, $s );
					if ( is_string( $o ) ) {
						$skipped[] = array( $item->get_id(), self::title( $item, $p ), $o );
					} elseif ( $o ) {
						$offers[] = $o;
					}
				}
			}
			$page++;
		} while ( count( $products ) === 200 );
		return array( $offers, $skipped );
	}

	private static function title( $item, $parent ) {
		if ( $item->get_id() === $parent->get_id() ) {
			return wp_strip_all_tags( $parent->get_name() );
		}
		$names = array();
		foreach ( $item->get_attributes() as $tax => $slug ) {
			if ( '' === (string) $slug ) {
				continue;
			}
			$term    = taxonomy_exists( $tax ) ? get_term_by( 'slug', $slug, $tax ) : null;
			$names[] = $term ? $term->name : $slug;
		}
		return wp_strip_all_tags( $parent->get_name() ) . ( $names ? ' – ' . implode( ', ', $names ) : '' );
	}

	/** One offer as an array, a string with the reason it is skipped, or null when it is simply left out (out of stock). */
	private static function offer( WC_Product $item, WC_Product $parent, $type, $s ) {
		$in_stock = $item->is_in_stock();
		$backord  = 'onbackorder' === $item->get_stock_status();
		if ( ! $in_stock && ! $s['feeds_out_of_stock'] ) {
			return null;
		}
		$price = (float) wc_get_price_including_tax( $item, array( 'price' => $item->get_regular_price() ) );
		$sale  = $item->is_on_sale() ? (float) wc_get_price_including_tax( $item, array( 'price' => $item->get_sale_price() ) ) : 0;
		if ( $price <= 0 && $sale <= 0 ) {
			return 'price';
		}
		$image = $item->get_image_id() ? $item->get_image_id() : $parent->get_image_id();
		if ( ! $image ) {
			return 'image';
		}
		$cats = $parent->get_category_ids();
		if ( ! $cats ) {
			return 'category';
		}
		$utm   = array( 'utm_source' => $type, 'utm_medium' => 'cpc', 'utm_campaign' => 'product-feed' );
		$gtin  = method_exists( $item, 'get_global_unique_id' ) ? (string) $item->get_global_unique_id() : '';
		$gtin  = '' === $gtin && method_exists( $parent, 'get_global_unique_id' ) && $item->get_id() === $parent->get_id() ? (string) $parent->get_global_unique_id() : $gtin;
		$desc  = $item->get_description() ? $item->get_description() : ( $parent->get_short_description() ? $parent->get_short_description() : $parent->get_description() );
		$extra = array();
		foreach ( $parent->get_gallery_image_ids() as $gid ) {
			$extra[] = wp_get_attachment_url( $gid );
		}
		$attrs = array();
		foreach ( $parent->get_attributes() as $a ) {
			if ( ! $a->get_visible() ) {
				continue;
			}
			$label = wc_attribute_label( $a->get_name() );
			if ( $a->get_variation() && $item->get_id() !== $parent->get_id() ) {
				$val = $item->get_attribute( $a->get_name() );
			} else {
				$val = $a->is_taxonomy() ? implode( ', ', wc_get_product_terms( $parent->get_id(), $a->get_name(), array( 'fields' => 'names' ) ) ) : implode( ', ', $a->get_options() );
			}
			if ( '' !== trim( (string) $val ) ) {
				$attrs[ $label ] = $val;
			}
		}
		return array(
			'id'          => $item->get_sku() ? $item->get_sku() : (string) $item->get_id(),
			'group'       => $item->get_id() !== $parent->get_id() ? ( $parent->get_sku() ? $parent->get_sku() : (string) $parent->get_id() ) : '',
			'title'       => self::title( $item, $parent ),
			'description' => trim( mb_substr( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( $desc ) ) ), 0, 4900 ) ),
			'link'        => add_query_arg( $utm, $item->get_permalink() ),
			'image'       => wp_get_attachment_url( $image ),
			'images'      => array_slice( array_filter( $extra ), 0, 9 ),
			'price'       => $price > 0 ? $price : $sale,
			'sale'        => $sale > 0 && $sale < $price ? $sale : 0,
			'sale_from'   => $item->get_date_on_sale_from() ? $item->get_date_on_sale_from()->date( 'c' ) : '',
			'sale_to'     => $item->get_date_on_sale_to() ? $item->get_date_on_sale_to()->date( 'c' ) : '',
			'in_stock'    => $in_stock,
			'backorder'   => $backord,
			'brand'       => self::brand( $parent, $s ),
			'gtin'        => $gtin,
			'mpn'         => (string) $item->get_sku(),
			'category'    => self::category_path( $cats ),
			'attributes'  => $attrs,
			'weight'      => $item->get_weight() ? $item->get_weight() . ' ' . get_option( 'woocommerce_weight_unit', 'kg' ) : '',
		);
	}

	/** The brand of a product (taxonomy “Brand”, an attribute, or the default from the settings). */
	public static function brand_of( WC_Product $p ) {
		$parent = $p->get_parent_id() ? wc_get_product( $p->get_parent_id() ) : $p;
		return self::brand( $parent ? $parent : $p, SI_Settings::all() );
	}

	private static function brand( WC_Product $p, $s ) {
		foreach ( array( 'product_brand', 'pwb-brand', 'yith_product_brand' ) as $tax ) {
			if ( taxonomy_exists( $tax ) ) {
				$names = wp_get_post_terms( $p->get_id(), $tax, array( 'fields' => 'names' ) );
				if ( $names && ! is_wp_error( $names ) ) {
					return $names[0];
				}
			}
		}
		$attr = $p->get_attribute( 'pa_brand' ) ? $p->get_attribute( 'pa_brand' ) : $p->get_attribute( 'pa_marka' );
		return $attr ? $attr : (string) $s['feeds_brand'];
	}

	/** The deepest category as a path: “Филаменти > PETG”. */
	private static function category_path( $ids ) {
		$best = array();
		foreach ( $ids as $id ) {
			$path = array();
			$t    = get_term( $id, 'product_cat' );
			while ( $t && ! is_wp_error( $t ) ) {
				array_unshift( $path, $t->name );
				$t = $t->parent ? get_term( $t->parent, 'product_cat' ) : null;
			}
			if ( count( $path ) > count( $best ) ) {
				$best = $path;
			}
		}
		return implode( ' > ', $best );
	}

	/* ---------- Writing the XML ---------- */

	public static function generate( $type ) {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return false;
		}
		wc_set_time_limit( 300 );
		if ( 'reviews' === $type ) {
			list( $xml, $offers, $skipped ) = self::xml_reviews();
		} else {
			list( $offers, $skipped ) = self::offers( $type );
			$xml = 'google' === $type ? self::xml_google( $offers ) : self::xml_pazaruvaj( $offers );
		}
		$file = self::path( $type );
		wp_mkdir_p( dirname( $file ) );
		if ( ! file_exists( dirname( $file ) . '/index.html' ) ) {
			file_put_contents( dirname( $file ) . '/index.html', '' ); // phpcs:ignore – no directory listing
		}
		$ok = false !== file_put_contents( $file . '.tmp', $xml ) && rename( $file . '.tmp', $file ); // phpcs:ignore
		update_option( 'si_feed_status_' . $type, array(
			'time'    => time(),
			'offers'  => count( $offers ),
			'skipped' => array_slice( $skipped, 0, 200 ),
			'skipped_count' => count( $skipped ),
			'size'    => $ok ? filesize( $file ) : 0,
			'no_gtin' => count( array_filter( $offers, function ( $o ) {
				return '' === ( $o['gtin'] ?? '' );
			} ) ),
			'ok'      => $ok,
		), false );
		return $ok;
	}

	/* ---------- Product reviews (Google) ---------- */

	/** Identifiers of a product as in the google feed: [ [sku/id, gtin, mpn], … ] for every offer, plus the brand. */
	private static function review_ids( WC_Product $p, $s ) {
		$items = $p->is_type( 'variable' ) ? array_slice( array_filter( array_map( 'wc_get_product', $p->get_visible_children() ) ), 0, 50 ) : array( $p );
		$out   = array();
		foreach ( $items as $item ) {
			$gtin  = method_exists( $item, 'get_global_unique_id' ) ? (string) $item->get_global_unique_id() : '';
			$out[] = array( $item->get_sku() ? $item->get_sku() : (string) $item->get_id(), $gtin, (string) $item->get_sku() );
		}
		if ( ! $out ) {
			$out[] = array( $p->get_sku() ? $p->get_sku() : (string) $p->get_id(), method_exists( $p, 'get_global_unique_id' ) ? (string) $p->get_global_unique_id() : '', (string) $p->get_sku() );
		}
		return array( $out, self::brand( $p, $s ) );
	}

	/** Public name of the reviewer, shortened to the first name and an initial (“Ivan P.”). */
	private static function reviewer( $name ) {
		$parts = preg_split( '/\s+/u', trim( wp_strip_all_tags( (string) $name ) ) );
		if ( ! $parts || '' === $parts[0] ) {
			return '';
		}
		return $parts[0] . ( isset( $parts[1] ) && '' !== $parts[1] ? ' ' . mb_substr( $parts[1], 0, 1 ) . '.' : '' );
	}

	/** @return array [ xml, reviews (for the count), skipped ] */
	private static function xml_reviews() {
		$s        = SI_Settings::all();
		$excluded = array_flip( array_map( 'absint', (array) $s['feeds_excluded_cats'] ) );
		$comments = get_comments( array(
			'post_type' => 'product',
			'type'      => 'review',
			'status'    => 'approve',
			'parent'    => 0,
			'number'    => 5000,
			'orderby'   => 'comment_date_gmt',
			'order'     => 'DESC',
		) );
		$products = array();
		$reviews  = array();
		$skipped  = array();
		$body     = '';
		foreach ( $comments as $c ) {
			$pid    = (int) $c->comment_post_ID;
			$rating = (int) get_comment_meta( $c->comment_ID, 'rating', true );
			$text   = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $c->comment_content ) ) );
			if ( $rating < 1 || $rating > 5 || '' === $text ) {
				continue; // Google needs a rating and a text
			}
			if ( ! isset( $products[ $pid ] ) ) {
				$p = wc_get_product( $pid );
				$products[ $pid ] = ( $p && 'publish' === $p->get_status() && ! array_intersect_key( array_flip( $p->get_category_ids() ), $excluded ) ) ? array( $p, self::review_ids( $p, $s ) ) : false;
			}
			if ( ! $products[ $pid ] ) {
				continue;
			}
			list( $p, $ids ) = $products[ $pid ];
			$name = self::reviewer( $c->comment_author );
			$ts   = mysql2date( 'Y-m-d\TH:i:s\Z', $c->comment_date_gmt, false );

			$out  = "<review>\n";
			$out .= '<review_id>' . (int) $c->comment_ID . "</review_id>\n";
			$out .= '<reviewer>' . ( '' === $name ? '<name is_anonymous="true">' . self::x( __( 'Customer', 'store-insights' ) ) . '</name>' : '<name>' . self::x( $name ) . '</name>' ) . "</reviewer>\n";
			$out .= '<review_timestamp>' . self::x( $ts ) . "</review_timestamp>\n";
			$out .= '<content>' . self::x( mb_substr( $text, 0, 10000 ) ) . "</content>\n";
			$out .= '<review_url type="group">' . self::x( get_comment_link( $c ) ) . "</review_url>\n";
			$out .= '<ratings><overall min="1" max="5">' . $rating . "</overall></ratings>\n";
			$out .= "<products><product><product_ids>\n";
			$gtins = array_unique( array_filter( array_column( $ids[0], 1 ) ) );
			$mpns  = array_unique( array_filter( array_column( $ids[0], 2 ) ) );
			$skus  = array_unique( array_filter( array_column( $ids[0], 0 ) ) );
			if ( $gtins ) {
				$out .= '<gtins><gtin>' . implode( '</gtin><gtin>', array_map( array( __CLASS__, 'x' ), $gtins ) ) . "</gtin></gtins>\n";
			}
			if ( $mpns ) {
				$out .= '<mpns><mpn>' . implode( '</mpn><mpn>', array_map( array( __CLASS__, 'x' ), $mpns ) ) . "</mpn></mpns>\n";
			}
			$out .= '<skus><sku>' . implode( '</sku><sku>', array_map( array( __CLASS__, 'x' ), $skus ) ) . "</sku></skus>\n";
			if ( '' !== $ids[1] ) {
				$out .= '<brands><brand>' . self::x( $ids[1] ) . "</brand></brands>\n";
			}
			$out .= "</product_ids>\n";
			$out .= '<product_name>' . self::x( wp_strip_all_tags( $p->get_name() ) ) . "</product_name>\n";
			$out .= '<product_url>' . self::x( $p->get_permalink() ) . "</product_url>\n";
			$out .= "</product></products>\n";
			$out .= "<is_spam>false</is_spam>\n";
			$out .= "</review>\n";
			$body     .= $out;
			$reviews[] = array( 'id' => (int) $c->comment_ID );
		}
		$icon = get_site_icon_url( 32 );
		$xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<feed xmlns:vc="http://www.w3.org/2007/XMLSchema-versioning" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="http://www.google.com/shopping/reviews/schema/product/2.3/product_reviews.xsd">' . "\n"
			. "<version>2.3</version>\n"
			. '<publisher><name>' . self::x( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ) . '</name>' . ( $icon ? '<favicon>' . self::x( $icon ) . '</favicon>' : '' ) . "</publisher>\n"
			. "<reviews>\n" . $body . "</reviews>\n</feed>\n";
		return array( $xml, $reviews, $skipped );
	}

	public static function x( $s ) {
		return htmlspecialchars( (string) $s, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}

	private static function xml_pazaruvaj( $offers ) {
		$s    = SI_Settings::all();
		$cost = trim( (string) $s['feeds_delivery_cost'] );
		$out  = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<Products>\n";
		foreach ( $offers as $o ) {
			$days = $o['in_stock'] && ! $o['backorder'] ? (int) $s['feeds_delivery_days'] : (int) $s['feeds_backorder_days'];
			$out .= "\t<Product>\n";
			$out .= "\t\t<Identifier>" . self::x( $o['id'] ) . "</Identifier>\n";
			$out .= "\t\t<Manufacturer>" . self::x( $o['brand'] ) . "</Manufacturer>\n";
			$out .= "\t\t<Name>" . self::x( $o['title'] ) . "</Name>\n";
			$out .= "\t\t<ProductUrl>" . self::x( $o['link'] ) . "</ProductUrl>\n";
			$out .= "\t\t<Price>" . self::x( wc_format_decimal( $o['sale'] ? $o['sale'] : $o['price'], 2 ) ) . "</Price>\n";
			$out .= "\t\t<ImageUrl>" . self::x( $o['image'] ) . "</ImageUrl>\n";
			if ( ! empty( $o['images'][0] ) ) {
				$out .= "\t\t<ImageUrl2>" . self::x( $o['images'][0] ) . "</ImageUrl2>\n";
			}
			$out .= "\t\t<Category>" . self::x( $o['category'] ) . "</Category>\n";
			$out .= "\t\t<Description>" . self::x( $o['description'] ) . "</Description>\n";
			$out .= "\t\t<DeliveryTime>" . ( $o['in_stock'] ? (int) max( 1, $days ) : 'NO' ) . "</DeliveryTime>\n";
			if ( '' !== $cost ) {
				$out .= "\t\t<DeliveryCost>" . self::x( $cost ) . "</DeliveryCost>\n";
			}
			if ( '' !== $o['gtin'] ) {
				$out .= "\t\t<EanCode>" . self::x( $o['gtin'] ) . "</EanCode>\n";
			}
			if ( '' !== $o['group'] ) {
				$out .= "\t\t<GroupId>" . self::x( $o['group'] ) . "</GroupId>\n";
			}
			if ( $o['attributes'] ) {
				$out .= "\t\t<Attributes>\n";
				foreach ( $o['attributes'] as $n => $v ) {
					$out .= "\t\t\t<Attribute><Attribute_name>" . self::x( $n ) . '</Attribute_name><Attribute_value>' . self::x( $v ) . "</Attribute_value></Attribute>\n";
				}
				$out .= "\t\t</Attributes>\n";
			}
			$out .= "\t</Product>\n";
		}
		return $out . "</Products>\n";
	}

	private static function xml_google( $offers ) {
		$cur = get_woocommerce_currency();
		$out = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<rss version=\"2.0\" xmlns:g=\"http://base.google.com/ns/1.0\">\n<channel>\n";
		$out .= '<title>' . self::x( get_bloginfo( 'name' ) ) . "</title>\n<link>" . self::x( home_url( '/' ) ) . "</link>\n<description>" . self::x( get_bloginfo( 'description' ) ) . "</description>\n";
		foreach ( $offers as $o ) {
			$avail = ! $o['in_stock'] ? 'out_of_stock' : ( $o['backorder'] ? 'backorder' : 'in_stock' );
			$out  .= "<item>\n";
			$out  .= '<g:id>' . self::x( $o['id'] ) . "</g:id>\n";
			$out  .= '<title>' . self::x( mb_substr( $o['title'], 0, 150 ) ) . "</title>\n";
			$out  .= '<description>' . self::x( $o['description'] ) . "</description>\n";
			$out  .= '<link>' . self::x( $o['link'] ) . "</link>\n";
			$out  .= '<g:image_link>' . self::x( $o['image'] ) . "</g:image_link>\n";
			foreach ( $o['images'] as $img ) {
				$out .= '<g:additional_image_link>' . self::x( $img ) . "</g:additional_image_link>\n";
			}
			$out .= '<g:availability>' . $avail . "</g:availability>\n";
			$out .= '<g:price>' . self::x( wc_format_decimal( $o['price'], 2 ) . ' ' . $cur ) . "</g:price>\n";
			if ( $o['sale'] ) {
				$out .= '<g:sale_price>' . self::x( wc_format_decimal( $o['sale'], 2 ) . ' ' . $cur ) . "</g:sale_price>\n";
				if ( $o['sale_from'] && $o['sale_to'] ) {
					$out .= '<g:sale_price_effective_date>' . self::x( $o['sale_from'] . '/' . $o['sale_to'] ) . "</g:sale_price_effective_date>\n";
				}
			}
			$out .= '<g:condition>new</g:condition>' . "\n";
			$out .= '<g:brand>' . self::x( $o['brand'] ) . "</g:brand>\n";
			if ( '' !== $o['gtin'] ) {
				$out .= '<g:gtin>' . self::x( $o['gtin'] ) . "</g:gtin>\n";
			}
			if ( '' !== $o['mpn'] ) {
				$out .= '<g:mpn>' . self::x( $o['mpn'] ) . "</g:mpn>\n";
			}
			if ( '' === $o['gtin'] && '' === $o['mpn'] ) {
				$out .= "<g:identifier_exists>no</g:identifier_exists>\n";
			}
			if ( '' !== $o['group'] ) {
				$out .= '<g:item_group_id>' . self::x( $o['group'] ) . "</g:item_group_id>\n";
			}
			$out .= '<g:product_type>' . self::x( $o['category'] ) . "</g:product_type>\n";
			if ( $o['weight'] ) {
				$out .= '<g:shipping_weight>' . self::x( $o['weight'] ) . "</g:shipping_weight>\n";
			}
			$out .= "</item>\n";
		}
		return $out . "</channel>\n</rss>\n";
	}
}
