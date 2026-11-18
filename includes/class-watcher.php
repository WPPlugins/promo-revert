<?php
defined( 'ABSPATH' ) || exit;

/** Notices edits to a running page, adds the public marker, and serves the sale preview. */
class Promo_Revert_Watcher {

	public static function init() {
		add_action( 'post_updated', array( __CLASS__, 'on_page_updated' ), 20, 3 );
		add_action( 'wp_head', array( __CLASS__, 'print_marker' ), 1 );
		add_filter( 'the_posts', array( __CLASS__, 'apply_preview' ), 10, 2 );
	}

	public static function on_page_updated( $post_id, $after, $before ) {
		if ( Promo_Revert_Campaigns::$writing || $after->post_content === $before->post_content ) {
			return;
		}
		self::sync_page( $post_id );
	}

	public static function sync_page( $post_id ) {
		$pages = (array) get_option( 'promo_revert_running_pages', array() );
		if ( isset( $pages[ $post_id ] ) ) {
			Promo_Revert_Campaigns::sync( (int) $pages[ $post_id ], get_current_user_id() );
		}
	}

	public static function marker( $campaign_id ) {
		return '<!-- promo-revert:live:' . (int) $campaign_id . ' -->';
	}

	public static function print_marker() {
		if ( ! is_page() ) {
			return;
		}
		$pages = (array) get_option( 'promo_revert_running_pages', array() );
		$id    = get_queried_object_id();
		if ( isset( $pages[ $id ] ) ) {
			echo self::marker( $pages[ $id ] ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- integer only.
		}
	}

	public static function preview_url( array $campaign ) {
		return add_query_arg(
			array(
				'promo_revert_preview' => $campaign['id'],
				'_prnonce'             => wp_create_nonce( 'promo_revert_preview_' . $campaign['id'] ),
			),
			get_permalink( $campaign['page_id'] )
		);
	}

	/**
	 * Shows the sale document on the real page, in the real template, to the person previewing it.
	 * Nothing is saved, and the response is marked as uncacheable.
	 */
	public static function apply_preview( $posts, $query ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified below.
		if ( empty( $_GET['promo_revert_preview'] ) || is_admin() || ! $query->is_main_query() || 1 !== count( $posts ) ) {
			return $posts;
		}
		$id    = absint( $_GET['promo_revert_preview'] );
		$nonce = isset( $_GET['_prnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_prnonce'] ) ) : '';
		// phpcs:enable
		if ( ! wp_verify_nonce( $nonce, 'promo_revert_preview_' . $id ) ) {
			return $posts;
		}
		$campaign = Promo_Revert_Campaigns::get( $id );
		if ( ! $campaign || (int) $posts[0]->ID !== $campaign['page_id'] || ! current_user_can( 'edit_post', $campaign['page_id'] ) ) {
			return $posts;
		}
		$sale = Promo_Revert_Campaigns::read_page( $campaign['sale_id'] );
		if ( ! $sale ) {
			return $posts;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- cache-plugin interoperability constant; prevents a private sale preview from entering the public page cache.
		}
		nocache_headers();

		if ( $sale->elementor !== $campaign['elementor'] ) {
			return $posts;
		}
		if ( $campaign['elementor'] ) {
			if ( ! did_action( 'elementor/loaded' ) ) {
				return $posts;
			}
			$sale_id = $campaign['sale_id'];
			add_action(
				'wp_enqueue_scripts',
				static function () use ( $sale_id ) {
					if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
						\Elementor\Core\Files\CSS\Post::create( $sale_id )->enqueue();
					}
				}
			);
			add_filter(
				'the_content',
				static function ( $content ) use ( $campaign ) {
					if ( (int) get_the_ID() === $campaign['page_id'] ) {
						return self::kses_layout( \Elementor\Plugin::$instance->frontend->get_builder_content_for_display( $campaign['sale_id'], false ) );
					}
					return $content;
				},
				20
			);
			return $posts;
		}

		$preview               = clone $posts[0];
		$preview->post_content = $sale->post_content;
		return array( $preview );
	}

	/**
	 * Escapes rendered Elementor markup before it is returned to the_content.
	 * Style and script blocks (for example from HTML widgets) are moved to
	 * WordPress's style and script queues first, so they are not printed as text.
	 * Starts from the post allowlist and adds the SVG icons,
	 * media and form elements Elementor widgets render.
	 */
	public static function kses_layout( $html ) {
		$html    = (string) preg_replace_callback( '#<(style|script)\b([^>]*)>(.*?)</\1\s*>#is', array( __CLASS__, 'move_asset' ), (string) $html );
		$allowed = wp_kses_allowed_html( 'post' );
		$common  = array(
			'class'            => true,
			'id'               => true,
			'style'            => true,
			'title'            => true,
			'role'             => true,
			'data-*'           => true,
			'aria-label'       => true,
			'aria-hidden'      => true,
			'aria-expanded'    => true,
			'aria-controls'    => true,
			'aria-labelledby'  => true,
			'aria-describedby' => true,
		);
		$extra   = array(
			'svg'      => array( 'xmlns' => true, 'viewbox' => true, 'width' => true, 'height' => true, 'fill' => true, 'stroke' => true, 'aria-hidden' => true, 'focusable' => true, 'preserveaspectratio' => true ),
			'g'        => array( 'fill' => true, 'stroke' => true, 'transform' => true ),
			'path'     => array( 'd' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'fill-rule' => true, 'clip-rule' => true, 'transform' => true ),
			'circle'   => array( 'cx' => true, 'cy' => true, 'r' => true, 'fill' => true, 'stroke' => true ),
			'rect'     => array( 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true, 'ry' => true, 'fill' => true ),
			'line'     => array( 'x1' => true, 'y1' => true, 'x2' => true, 'y2' => true, 'stroke' => true ),
			'polygon'  => array( 'points' => true, 'fill' => true ),
			'polyline' => array( 'points' => true, 'fill' => true, 'stroke' => true ),
			'use'      => array( 'href' => true, 'xlink:href' => true ),
			'defs'     => array(),
			'symbol'   => array( 'viewbox' => true ),
			'iframe'   => array( 'src' => true, 'width' => true, 'height' => true, 'frameborder' => true, 'allow' => true, 'allowfullscreen' => true, 'loading' => true, 'name' => true ),
			'video'    => array( 'src' => true, 'poster' => true, 'autoplay' => true, 'loop' => true, 'muted' => true, 'controls' => true, 'playsinline' => true, 'preload' => true, 'width' => true, 'height' => true ),
			'source'   => array( 'src' => true, 'srcset' => true, 'type' => true, 'media' => true, 'sizes' => true ),
			'picture'  => array(),
			'form'     => array( 'action' => true, 'method' => true, 'name' => true, 'novalidate' => true ),
			'input'    => array( 'type' => true, 'name' => true, 'value' => true, 'placeholder' => true, 'required' => true, 'checked' => true, 'size' => true ),
			'select'   => array( 'name' => true, 'required' => true, 'multiple' => true ),
			'option'   => array( 'value' => true, 'selected' => true ),
			'textarea' => array( 'name' => true, 'rows' => true, 'placeholder' => true, 'required' => true ),
			'label'    => array( 'for' => true ),
			'button'   => array( 'type' => true, 'name' => true, 'value' => true ),
		);
		foreach ( $extra as $tag => $attributes ) {
			$allowed[ $tag ] = array_merge( isset( $allowed[ $tag ] ) ? $allowed[ $tag ] : array(), $common, $attributes );
		}
		foreach ( $allowed as $tag => $attributes ) {
			if ( is_array( $attributes ) ) {
				$allowed[ $tag ] = array_merge( $attributes, array( 'data-*' => true ) );
			}
		}
		return wp_kses( (string) $html, $allowed );
	}

	/**
	 * Moves one inline style or script block from the sale layout into the
	 * WordPress queues. Late-enqueued assets print in the footer.
	 *
	 * @param array $match Regex match: tag name, attributes, body.
	 * @return string Always empty; the block is removed from the markup.
	 */
	public static function move_asset( $match ) {
		static $count = 0;
		$handle = 'promo-revert-preview-' . ( ++$count );
		$attrs  = $match[2];
		$body   = $match[3];
		if ( 'style' === strtolower( $match[1] ) ) {
			if ( '' !== trim( $body ) ) {
				wp_register_style( $handle, false, array(), PROMO_REVERT_VERSION );
				wp_enqueue_style( $handle );
				wp_add_inline_style( $handle, $body );
			}
			return '';
		}
		if ( preg_match( '#\btype\s*=\s*["\']([^"\']*)#i', $attrs, $type ) && false === stripos( $type[1], 'javascript' ) ) {
			return '';
		}
		if ( preg_match( '#\bsrc\s*=\s*["\']([^"\']+)#i', $attrs, $src ) ) {
			wp_enqueue_script( $handle, esc_url_raw( $src[1] ), array(), PROMO_REVERT_VERSION, true );
			return '';
		}
		if ( '' !== trim( $body ) ) {
			wp_register_script( $handle, false, array(), PROMO_REVERT_VERSION, true );
			wp_enqueue_script( $handle );
			wp_add_inline_script( $handle, $body );
		}
		return '';
	}
}
