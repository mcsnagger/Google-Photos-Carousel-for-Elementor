<?php
/**
 * Plugin Name:       Elementor Google Photos Carousel
 * Description:       Lightweight single-file Elementor carousel widget for shared Google Photos albums with Variable-Width Strip (zero whitespace), Auto-Fit Widest Image height mode, individual Past/Future edge overflow bleed with real-time opacity, blur & transition duration controls (hover disabled on overflow), full em sizing, hover zoom toggle, WebP optimization, selective blur with hover-to-unblur, Clear Album Cache button, and built-in lightbox with mobile pinch-to-zoom and thumbnail filmstrip.
 * Version:           1.2.9
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            MCSNGR
 * Text Domain:       elementor-gphotos-carousel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'EGPC_VERSION' ) ) {
	define( 'EGPC_VERSION', '1.2.9' );
}

if ( ! function_exists( 'egpc_preconnect_cdn' ) ) {
	function egpc_preconnect_cdn() {
		echo '<link rel="preconnect" href="https://lh3.googleusercontent.com" crossorigin>' . "\n";
	}
	add_action( 'wp_head', 'egpc_preconnect_cdn', 2 );
}

if ( ! function_exists( 'egpc_ajax_clear_album_cache' ) ) {
	function egpc_ajax_clear_album_cache() {
		check_ajax_referer( 'egpc_clear_cache_nonce', 'nonce' );

		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( [ 'message' => 'Permission denied.' ], 403 );
		}

		$album_url = isset( $_POST['album_url'] ) ? trim( (string) wp_unslash( $_POST['album_url'] ) ) : '';
		$deleted   = 0;

		if ( ! empty( $album_url ) ) {
			$key_1 = 'egpc_album_v3_' . md5( $album_url . '_1' );
			$key_0 = 'egpc_album_v3_' . md5( $album_url . '_0' );
			if ( delete_transient( $key_1 ) ) {
				$deleted++;
			}
			if ( delete_transient( $key_0 ) ) {
				$deleted++;
			}
		} else {
			global $wpdb;
			$like_main    = $wpdb->esc_like( '_transient_egpc_album_v3_' ) . '%';
			$like_timeout = $wpdb->esc_like( '_transient_timeout_egpc_album_v3_' ) . '%';
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $like_main, $like_timeout ) );
			$deleted = 1;
		}

		wp_send_json_success( [
			'message' => $deleted > 0 ? 'Album cache cleared!' : 'Cache already empty (fresh fetch on next load).',
		] );
	}
	add_action( 'wp_ajax_egpc_clear_album_cache', 'egpc_ajax_clear_album_cache' );
}

if ( ! function_exists( 'egpc_fetch_album_images' ) ) {
	function egpc_fetch_album_images( $url, $cache_hours = 6, $fix_cover = true ) {
		$url = trim( (string) $url );
		if ( empty( $url ) ) {
			return [ 'items' => [], 'error' => '' ];
		}

		$cache_key = 'egpc_album_v3_' . md5( $url . ( $fix_cover ? '_1' : '_0' ) );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) && ! empty( $cached ) ) {
			return [ 'items' => $cached, 'error' => '' ];
		}

		$response = wp_remote_get( esc_url_raw( $url ), [
			'timeout'     => 20,
			'redirection' => 10,
			'headers'     => [
				'User-Agent'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
				'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,*/*;q=0.8',
				'Accept-Language' => 'en-US,en;q=0.9',
				'Referer'         => 'https://photos.google.com/',
				'Cookie'          => 'SOCS=CAESHAgBEhJnd3NfMjAyMzA4MTAtMF9SQzIaAmVuIAEaBgiA_LyaBg',
			],
		] );

		if ( is_wp_error( $response ) ) {
			return [ 'items' => [], 'error' => 'Request failed: ' . $response->get_error_message() ];
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status_code ) {
			return [ 'items' => [], 'error' => 'Google Photos returned HTTP ' . intval( $status_code ) . '. Ensure link sharing is turned on.' ];
		}

		$html = wp_remote_retrieve_body( $response );
		if ( empty( $html ) ) {
			return [ 'items' => [], 'error' => 'Empty response from Google Photos.' ];
		}

		$unescaped = str_replace(
			[ '\\/', '\\u002f', '\\u002F', '\\u003d', '\\u003D', '&amp;' ],
			[ '/', '/', '/', '=', '=', '&' ],
			$html
		);

		$og_cover = '';
		if ( preg_match( '#<meta[^>]+property=["\']og:image["\'][^>]+content=["\'](https://lh3\.googleusercontent\.com/[a-zA-Z0-9_/-]+)#i', $unescaped, $og_match ) ) {
			$og_cover = strtok( $og_match[1], '=' );
		}

		$scan_html = preg_replace( '#<meta\b[^>]*>#is', '', $unescaped );

		$dimensions_map = [];
		if ( preg_match_all( '#\["(https://lh3\.googleusercontent\.com/(?:pw/)?[a-zA-Z0-9_-]{20,})",\s*(\d{2,5}),\s*(\d{2,5})#', $scan_html, $dim_matches, PREG_SET_ORDER ) ) {
			foreach ( $dim_matches as $dm ) {
				$d_url = $dm[1];
				$d_w   = intval( $dm[2] );
				$d_h   = intval( $dm[3] );
				if ( $d_w > 0 && $d_h > 0 && ! isset( $dimensions_map[ $d_url ] ) ) {
					$dimensions_map[ $d_url ] = [
						'w' => $d_w,
						'h' => $d_h,
					];
				}
			}
		}

		preg_match_all( '#https://lh3\.googleusercontent\.com/pw/[a-zA-Z0-9_-]{20,}#', $scan_html, $pw_matches );
		$raw_urls = ! empty( $pw_matches[0] ) ? $pw_matches[0] : [];

		if ( empty( $raw_urls ) ) {
			preg_match_all( '#https://lh3\.googleusercontent\.com/(?!a/|ogw/|cm/|s/|proxy/)[a-zA-Z0-9_-]{35,}#', $scan_html, $gen_matches );
			$raw_urls = ! empty( $gen_matches[0] ) ? $gen_matches[0] : [];
		}

		if ( $fix_cover && count( $raw_urls ) > 1 ) {
			$first     = $raw_urls[0];
			$remaining = array_slice( $raw_urls, 1 );

			if ( in_array( $first, $remaining, true ) ) {
				$raw_urls = $remaining;
			} elseif ( $og_cover !== '' && $first === $og_cover ) {
				$raw_urls   = $remaining;
				$raw_urls[] = $first;
			}
		}

		$unique_urls = array_values( array_unique( $raw_urls ) );

		if ( empty( $unique_urls ) ) {
			return [
				'items' => [],
				'error' => 'Album page loaded, but no public photos were found. Verify that Link Sharing is enabled on this Google Photos album.',
			];
		}

		$items = [];
		foreach ( $unique_urls as $u ) {
			$dims    = $dimensions_map[ $u ] ?? [ 'w' => 4, 'h' => 3 ];
			$items[] = [
				'url' => $u,
				'w'   => $dims['w'],
				'h'   => $dims['h'],
			];
		}

		set_transient( $cache_key, $items, HOUR_IN_SECONDS * max( 1, intval( $cache_hours ) ) );

		return [ 'items' => $items, 'error' => '' ];
	}
}

if ( ! function_exists( 'egpc_register_carousel_widget' ) ) {
	function egpc_register_carousel_widget( $widgets_manager ) {
		if ( ! class_exists( '\Elementor\Widget_Base' ) || ! class_exists( '\Elementor\Controls_Manager' ) ) {
			return;
		}

		if ( ! class_exists( 'Elementor_GPhotos_Carousel_Widget' ) ) {

			class Elementor_GPhotos_Carousel_Widget extends \Elementor\Widget_Base {

				public function get_name() {
					return 'gphotos_carousel';
				}

				public function get_title() {
					return 'Google Photos Carousel';
				}

				public function get_icon() {
					return 'eicon-media-carousel';
				}

				public function get_categories() {
					return [ 'general' ];
				}

				public function get_script_depends() {
					return [ 'swiper' ];
				}

				protected function register_controls() {
					// CONTENT TAB: ALBUM SOURCE
					$this->start_controls_section( 'section_album_source', [
						'label' => 'Album Source',
						'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
					] );

					$this->add_control( 'album_url', [
						'label'       => 'Shared Album URL',
						'type'        => \Elementor\Controls_Manager::TEXT,
						'placeholder' => 'https://photos.app.goo.gl/...',
						'label_block' => true,
					] );

					$this->add_control( 'fix_cover_order', [
						'label'        => 'Restore Cover Image Position',
						'type'         => \Elementor\Controls_Manager::SWITCHER,
						'default'      => 'yes',
						'return_value' => 'yes',
						'description'  => 'Prevents the album cover photo from being pinned as Slide 1.',
					] );

					$this->add_control( 'max_photos', [
						'label'       => 'Max Photos to Load',
						'type'        => \Elementor\Controls_Manager::NUMBER,
						'default'     => 0,
						'min'         => 0,
						'max'         => 200,
						'description' => 'Set to 0 to include all photos from the album.',
					] );

					$this->add_control( 'carousel_layout', [
						'label'   => 'Carousel Layout',
						'type'    => \Elementor\Controls_Manager::SELECT,
						'default' => 'strip',
						'options' => [
							'strip' => 'Variable-Width Strip (Zero Whitespace)',
							'grid'  => 'Uniform Grid (Fixed Aspect Ratio)',
						],
					] );

					$this->add_control( 'strip_height_mode', [
						'label'     => 'Strip Row Height Mode',
						'type'      => \Elementor\Controls_Manager::SELECT,
						'default'   => 'manual',
						'condition' => [ 'carousel_layout' => 'strip' ],
						'options'   => [
							'manual' => 'Manual Height',
							'widest' => 'Auto-Fit Widest Image',
						],
						'description' => 'Auto-Fit sizes the strip row height so the widest image fits cleanly inside the container width.',
					] );

					$this->add_responsive_control( 'strip_height', [
						'label'          => 'Strip Row Height',
						'type'           => \Elementor\Controls_Manager::SLIDER,
						'size_units'     => [ 'px', 'em' ],
						'range'          => [
							'px' => [ 'min' => 140, 'max' => 700 ],
							'em' => [ 'min' => 8, 'max' => 45, 'step' => 0.1 ],
						],
						'default'        => [ 'size' => 320, 'unit' => 'px' ],
						'tablet_default' => [ 'size' => 260, 'unit' => 'px' ],
						'mobile_default' => [ 'size' => 220, 'unit' => 'px' ],
						'condition'      => [
							'carousel_layout'   => 'strip',
							'strip_height_mode' => 'manual',
						],
						'selectors'      => [
							'{{WRAPPER}} .egpc-layout-strip .egpc-slide-card' => 'height: {{SIZE}}{{UNIT}};',
						],
					] );

					$this->add_responsive_control( 'strip_max_auto_height', [
						'label'          => 'Max Auto Row Height (Optional)',
						'type'           => \Elementor\Controls_Manager::SLIDER,
						'size_units'     => [ 'px', 'em' ],
						'range'          => [
							'px' => [ 'min' => 150, 'max' => 900 ],
							'em' => [ 'min' => 10, 'max' => 60, 'step' => 0.5 ],
						],
						'default'        => [ 'size' => 0, 'unit' => 'px' ],
						'condition'      => [
							'carousel_layout'   => 'strip',
							'strip_height_mode' => 'widest',
						],
						'description'    => 'Set to 0 for no cap, or cap the maximum height on wide desktop screens.',
						'selectors'      => [
							'{{WRAPPER}} .egpc-wrapper' => '--egpc-max-auto-h: {{SIZE}}{{UNIT}};',
						],
					] );

					$this->add_control( 'aspect_ratio', [
						'label'     => 'Slide Aspect Ratio',
						'type'      => \Elementor\Controls_Manager::SELECT,
						'default'   => '4 / 3',
						'condition' => [ 'carousel_layout' => 'grid' ],
						'options'   => [
							'1 / 1'  => '1:1 Square',
							'4 / 3'  => '4:3 Landscape',
							'16 / 9' => '16:9 Wide',
							'21 / 9' => '21:9 Cinematic',
							'3 / 4'  => '3:4 Portrait',
						],
						'selectors' => [
							'{{WRAPPER}} .egpc-layout-grid .egpc-slide-card' => 'aspect-ratio: {{VALUE}};',
						],
					] );

					$this->add_control( 'thumb_width', [
						'label'       => 'Slide Resolution (WebP)',
						'type'        => \Elementor\Controls_Manager::SELECT,
						'default'     => '800',
						'description' => 'Downscales 4K photos on Google CDN for fast carousel swiping.',
						'options'     => [
							'500'  => 'Fast (500px WebP)',
							'800'  => 'Balanced (800px WebP)',
							'1200' => 'High (1200px WebP)',
						],
					] );

					$this->add_control( 'lightbox_width', [
						'label'   => 'Lightbox Resolution (WebP)',
						'type'    => \Elementor\Controls_Manager::SELECT,
						'default' => '2048',
						'options' => [
							'1600' => 'Standard HD (1600px)',
							'2048' => '2K Sharp (2048px)',
							'3840' => 'Full 4K (3840px)',
						],
					] );

					$this->add_control( 'cache_hours', [
						'label'   => 'Cache Duration (Hours)',
						'type'    => \Elementor\Controls_Manager::NUMBER,
						'default' => 6,
						'min'     => 1,
						'max'     => 72,
					] );

					$ajax_url = esc_url( admin_url( 'admin-ajax.php' ) );
					$nonce    = wp_create_nonce( 'egpc_clear_cache_nonce' );
					$this->add_control( 'clear_cache_button', [
						'type' => \Elementor\Controls_Manager::RAW_HTML,
						'raw'  => '<button type="button" class="elementor-button elementor-button-default" style="width:100%;justify-content:center;" onclick="(function(btn){var orig=btn.textContent;btn.disabled=true;btn.textContent=\'Clearing...\';var urlInput=document.querySelector(\'input[data-setting=album_url]\');var albumUrl=urlInput?urlInput.value.trim():\'\';var fd=new FormData();fd.append(\'action\',\'egpc_clear_album_cache\');fd.append(\'nonce\',\'' . esc_js( $nonce ) . '\');fd.append(\'album_url\',albumUrl);fetch(\'' . esc_js( $ajax_url ) . '\',{method:\'POST\',body:fd,credentials:\'same-origin\'}).then(function(r){return r.json();}).then(function(res){btn.textContent=(res&&res.data&&res.data.message)?res.data.message:\'Done!\';if(window.elementor&&elementor.reloadPreview){elementor.reloadPreview();}setTimeout(function(){btn.textContent=orig;btn.disabled=false;},2200);}).catch(function(){btn.textContent=\'Error clearing cache\';setTimeout(function(){btn.textContent=orig;btn.disabled=false;},2200);});})(this);">Clear Album Cache</button>',
					] );

					$this->end_controls_section();

					// CONTENT TAB: CAROUSEL SETTINGS
					$this->start_controls_section( 'section_carousel_settings', [
						'label' => 'Carousel Settings',
						'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
					] );

					$this->add_responsive_control( 'slides_per_view', [
						'label'          => 'Slides Per View',
						'type'           => \Elementor\Controls_Manager::SELECT,
						'default'        => '3',
						'tablet_default' => '2',
						'mobile_default' => '1',
						'condition'      => [ 'carousel_layout' => 'grid' ],
						'options'        => [
							'1' => '1',
							'2' => '2',
							'3' => '3',
							'4' => '4',
							'5' => '5',
						],
					] );

					$this->add_responsive_control( 'slides_to_scroll', [
						'label'          => 'Slides to Scroll',
						'type'           => \Elementor\Controls_Manager::SELECT,
						'default'        => '1',
						'tablet_default' => '1',
						'mobile_default' => '1',
						'condition'      => [ 'carousel_layout' => 'grid' ],
						'options'        => [
							'1' => '1',
							'2' => '2',
							'3' => '3',
							'4' => '4',
						],
					] );

					$this->add_control( 'free_mode', [
						'label'        => 'Smooth Free-Scroll Drag',
						'type'         => \Elementor\Controls_Manager::SWITCHER,
						'default'      => 'yes',
						'return_value' => 'yes',
						'condition'    => [ 'carousel_layout' => 'strip' ],
						'description'  => 'Allows fluid momentum swiping across mixed portrait & landscape slides.',
					] );

					$this->add_control( 'overflow_bleed_target', [
						'label'       => 'Overflow Slides Direction',
						'type'        => \Elementor\Controls_Manager::SELECT,
						'default'     => 'none',
						'options'     => [
							'none'   => 'Disabled (Clip Both Edges)',
							'both'   => 'Both Past & Future Slides',
							'future' => 'Future Slides Only (Right)',
							'past'   => 'Past Slides Only (Left)',
						],
						'description' => 'Choose whether past (left), future (right), or both off-stage slide directions bleed outside the container. Ensure parent Elementor container Overflow is Default/Visible.',
					] );

					$this->add_control( 'overflow_slide_opacity', [
						'label'       => 'Overflow Slide Opacity',
						'type'        => \Elementor\Controls_Manager::SLIDER,
						'range'       => [ 'px' => [ 'min' => 0.1, 'max' => 1, 'step' => 0.05 ] ],
						'default'     => [ 'size' => 1 ],
						'condition'   => [ 'overflow_bleed_target!' => 'none' ],
						'description' => 'Dim slides that are outside or not fully visible inside the container (set to 1 for full brightness).',
						'selectors'   => [
							'{{WRAPPER}} .egpc-overflow-bleed .swiper-slide.egpc-slide-overflowing .egpc-slide-card' => 'opacity: {{SIZE}};',
						],
					] );

					$this->add_control( 'overflow_slide_blur', [
						'label'       => 'Overflow Slide Blur (px)',
						'type'        => \Elementor\Controls_Manager::SLIDER,
						'size_units'  => [ 'px' ],
						'range'       => [ 'px' => [ 'min' => 0, 'max' => 30, 'step' => 1 ] ],
						'default'     => [ 'size' => 0, 'unit' => 'px' ],
						'condition'   => [ 'overflow_bleed_target!' => 'none' ],
						'description' => 'Softly blur enabled past/future slides (including partially clipped edge slides) when not fully visible.',
						'selectors'   => [
							'{{WRAPPER}} .egpc-overflow-bleed .swiper-slide.egpc-slide-overflowing .egpc-slide-card:not(.egpc-blurred) img' => 'filter: blur({{SIZE}}{{UNIT}}); transform: scale(1.06);',
						],
					] );

					$this->add_control( 'overflow_transition_duration', [
						'label'       => 'Overflow Blur & Opacity Transition (ms)',
						'type'        => \Elementor\Controls_Manager::SLIDER,
						'range'       => [ 'px' => [ 'min' => 0, 'max' => 2000, 'step' => 50 ] ],
						'default'     => [ 'size' => 300 ],
						'condition'   => [ 'overflow_bleed_target!' => 'none' ],
						'description' => 'Duration of the blur/unblur and opacity fade transition on past & future slides.',
						'selectors'   => [
							'{{WRAPPER}} .egpc-wrapper' => '--egpc-overflow-dur: {{SIZE}}ms;',
						],
					] );

					$this->add_responsive_control( 'space_between', [
						'label'          => 'Slide Gap',
						'type'           => \Elementor\Controls_Manager::SLIDER,
						'size_units'     => [ 'px', 'em' ],
						'range'          => [
							'px' => [ 'min' => 0, 'max' => 60 ],
							'em' => [ 'min' => 0, 'max' => 5, 'step' => 0.1 ],
						],
						'default'        => [ 'size' => 14, 'unit' => 'px' ],
						'tablet_default' => [ 'size' => 12, 'unit' => 'px' ],
						'mobile_default' => [ 'size' => 10, 'unit' => 'px' ],
						'selectors'      => [
							'{{WRAPPER}} .egpc-wrapper' => '--egpc-gap: {{SIZE}}{{UNIT}};',
						],
					] );

					$this->add_control( 'show_arrows', [
						'label'        => 'Navigation Arrows',
						'type'         => \Elementor\Controls_Manager::SWITCHER,
						'default'      => 'yes',
						'return_value' => 'yes',
					] );

					$this->add_control( 'show_dots', [
						'label'        => 'Pagination Dots',
						'type'         => \Elementor\Controls_Manager::SWITCHER,
						'default'      => 'yes',
						'return_value' => 'yes',
					] );

					$this->add_control( 'infinite_loop', [
						'label'        => 'Infinite Loop',
						'type'         => \Elementor\Controls_Manager::SWITCHER,
						'default'      => 'yes',
						'return_value' => 'yes',
					] );

					$this->add_control( 'autoplay', [
						'label'        => 'Autoplay',
						'type'         => \Elementor\Controls_Manager::SWITCHER,
						'default'      => '',
						'return_value' => 'yes',
					] );

					$this->add_control( 'autoplay_speed', [
						'label'     => 'Autoplay Delay (ms)',
						'type'      => \Elementor\Controls_Manager::NUMBER,
						'default'   => 3500,
						'min'       => 1000,
						'max'       => 15000,
						'step'      => 250,
						'condition' => [ 'autoplay' => 'yes' ],
					] );

					$this->add_control( 'pause_on_hover', [
						'label'        => 'Pause on Hover',
						'type'         => \Elementor\Controls_Manager::SWITCHER,
						'default'      => 'yes',
						'return_value' => 'yes',
						'condition'    => [ 'autoplay' => 'yes' ],
					] );

					$this->add_control( 'transition_speed', [
						'label'   => 'Slide Speed (ms)',
						'type'    => \Elementor\Controls_Manager::NUMBER,
						'default' => 450,
						'min'     => 100,
						'max'     => 2000,
						'step'    => 50,
					] );

					$this->end_controls_section();

					// CONTENT TAB: LIGHTBOX FEATURES
					$this->start_controls_section( 'section_lightbox_options', [
						'label' => 'Lightbox Features',
						'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
					] );

					$this->add_control( 'enable_lightbox', [
						'label'        => 'Enable Lightbox',
						'type'         => \Elementor\Controls_Manager::SWITCHER,
						'default'      => 'yes',
						'return_value' => 'yes',
					] );

					$this->add_control( 'lb_enable_zoom', [
						'label'        => 'Enable Zoom (Button, Double-Click & Pinch)',
						'type'         => \Elementor\Controls_Manager::SWITCHER,
						'default'      => 'yes',
						'return_value' => 'yes',
						'condition'    => [ 'enable_lightbox' => 'yes' ],
					] );

					$this->add_control( 'lb_enable_thumbnails', [
						'label'        => 'Enable Thumbnail Filmstrip',
						'type'         => \Elementor\Controls_Manager::SWITCHER,
						'default'      => 'yes',
						'return_value' => 'yes',
						'condition'    => [ 'enable_lightbox' => 'yes' ],
					] );

					$this->add_control( 'lb_enable_fullscreen', [
						'label'        => 'Enable Fullscreen Toggle',
						'type'         => \Elementor\Controls_Manager::SWITCHER,
						'default'      => 'yes',
						'return_value' => 'yes',
						'condition'    => [ 'enable_lightbox' => 'yes' ],
					] );

					$this->add_control( 'lb_enable_download', [
						'label'        => 'Enable Download Button',
						'type'         => \Elementor\Controls_Manager::SWITCHER,
						'default'      => 'yes',
						'return_value' => 'yes',
						'condition'    => [ 'enable_lightbox' => 'yes' ],
					] );

					$this->end_controls_section();

					// CONTENT TAB: SELECTIVE BLUR
					$this->start_controls_section( 'section_spoiler_blur', [
						'label' => 'Selective Blur',
						'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
					] );

					$this->add_control( 'enable_blur', [
						'label'        => 'Enable Selective Blur',
						'type'         => \Elementor\Controls_Manager::SWITCHER,
						'default'      => '',
						'return_value' => 'yes',
					] );

					$this->add_control( 'blur_indexes', [
						'label'       => 'Slide Numbers to Blur',
						'type'        => \Elementor\Controls_Manager::TEXT,
						'placeholder' => 'e.g. 2, 5, 8',
						'description' => 'Comma-separated 1-based positions in the album. Lightbox remains unblurred.',
						'label_block' => true,
						'condition'   => [ 'enable_blur' => 'yes' ],
					] );

					$this->add_control( 'hover_unblur', [
						'label'        => 'Hover to Unblur',
						'type'         => \Elementor\Controls_Manager::SWITCHER,
						'default'      => 'yes',
						'return_value' => 'yes',
						'description'  => 'Temporarily reveals blurred slides and hides the badge when hovered.',
						'condition'    => [ 'enable_blur' => 'yes' ],
					] );

					$this->add_control( 'blur_strength', [
						'label'      => 'Blur Strength (px)',
						'type'       => \Elementor\Controls_Manager::SLIDER,
						'size_units' => [ 'px' ],
						'range'      => [ 'px' => [ 'min' => 2, 'max' => 40 ] ],
						'default'    => [ 'size' => 16, 'unit' => 'px' ],
						'condition'  => [ 'enable_blur' => 'yes' ],
						'selectors'  => [
							'{{WRAPPER}} .egpc-slide-card.egpc-blurred img'                                                                 => 'filter: blur({{SIZE}}{{UNIT}}); transform: scale(1.12);',
							'{{WRAPPER}} .egpc-wrapper:not(.egpc-hover-unblur) .egpc-slide-card.egpc-blurred:hover img'                     => 'filter: blur({{SIZE}}{{UNIT}}); transform: scale(1.12);',
							'{{WRAPPER}} .egpc-wrapper.egpc-hover-zoom:not(.egpc-hover-unblur) .egpc-slide-card.egpc-blurred:hover img'     => 'filter: blur({{SIZE}}{{UNIT}}); transform: scale(1.15);',
						],
					] );

					$this->add_control( 'blur_badge_text', [
						'label'       => 'Spoiler Badge Label',
						'type'        => \Elementor\Controls_Manager::TEXT,
						'default'     => 'Click to View',
						'placeholder' => 'Leave empty to hide badge',
						'condition'   => [ 'enable_blur' => 'yes' ],
					] );

					$this->end_controls_section();

					// STYLE TAB: CAROUSEL & SLIDE STYLING
					$this->start_controls_section( 'section_style_carousel', [
						'label' => 'Carousel & Slide Style',
						'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
					] );

					$this->add_responsive_control( 'base_font_size', [
						'label'      => 'Base Scale (em Unit Size)',
						'type'       => \Elementor\Controls_Manager::SLIDER,
						'size_units' => [ 'px', 'em', 'rem' ],
						'range'      => [
							'px'  => [ 'min' => 10, 'max' => 32 ],
							'em'  => [ 'min' => 0.5, 'max' => 2.5, 'step' => 0.05 ],
							'rem' => [ 'min' => 0.5, 'max' => 2.5, 'step' => 0.05 ],
						],
						'default'    => [ 'size' => 16, 'unit' => 'px' ],
						'selectors'  => [
							'{{WRAPPER}} .egpc-wrapper' => 'font-size: {{SIZE}}{{UNIT}};',
						],
					] );

					$this->add_control( 'wrapper_bg', [
						'label'     => 'Container Background Color',
						'type'      => \Elementor\Controls_Manager::COLOR,
						'default'   => '#0D0D0D',
						'selectors' => [
							'{{WRAPPER}} .egpc-wrapper' => 'background-color: {{VALUE}};',
						],
					] );

					$this->add_responsive_control( 'wrapper_padding', [
						'label'      => 'Container Padding',
						'type'       => \Elementor\Controls_Manager::DIMENSIONS,
						'size_units' => [ 'px', 'em', '%' ],
						'default'    => [
							'top'    => 1,
							'right'  => 1,
							'bottom' => 1,
							'left'   => 1,
							'unit'   => 'em',
						],
						'selectors'  => [
							'{{WRAPPER}} .egpc-wrapper' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
						],
					] );

					$this->add_control( 'slide_border_radius', [
						'label'      => 'Slide Border Radius',
						'type'       => \Elementor\Controls_Manager::SLIDER,
						'size_units' => [ 'px', 'em', '%' ],
						'range'      => [
							'px' => [ 'min' => 0, 'max' => 60 ],
							'em' => [ 'min' => 0, 'max' => 10, 'step' => 0.1 ],
							'%'  => [ 'min' => 0, 'max' => 50 ],
						],
						'default'    => [ 'size' => 0.5, 'unit' => 'em' ],
						'selectors'  => [
							'{{WRAPPER}} .egpc-slide-card' => 'border-radius: {{SIZE}}{{UNIT}};',
						],
					] );

					$this->add_control( 'slide_border_width', [
						'label'      => 'Slide Border Width',
						'type'       => \Elementor\Controls_Manager::SLIDER,
						'size_units' => [ 'px', 'em' ],
						'range'      => [
							'px' => [ 'min' => 0, 'max' => 12 ],
							'em' => [ 'min' => 0, 'max' => 1, 'step' => 0.05 ],
						],
						'default'    => [ 'size' => 0, 'unit' => 'px' ],
						'selectors'  => [
							'{{WRAPPER}} .egpc-slide-card' => 'border-style: solid; border-width: {{SIZE}}{{UNIT}};',
						],
					] );

					$this->add_control( 'slide_border_color', [
						'label'     => 'Slide Border Color',
						'type'      => \Elementor\Controls_Manager::COLOR,
						'default'   => 'transparent',
						'selectors' => [
							'{{WRAPPER}} .egpc-slide-card' => 'border-color: {{VALUE}};',
						],
					] );

					$this->add_control( 'enable_hover_zoom', [
						'label'        => 'Enable Hover Zoom',
						'type'         => \Elementor\Controls_Manager::SWITCHER,
						'default'      => 'yes',
						'return_value' => 'yes',
					] );

					$this->add_control( 'hover_zoom_scale', [
						'label'     => 'Hover Zoom Scale',
						'type'      => \Elementor\Controls_Manager::SLIDER,
						'range'     => [ 'px' => [ 'min' => 1.01, 'max' => 1.25, 'step' => 0.01 ] ],
						'default'   => [ 'size' => 1.03 ],
						'condition' => [ 'enable_hover_zoom' => 'yes' ],
						'selectors' => [
							'{{WRAPPER}} .egpc-hover-zoom .swiper-slide:not(.egpc-slide-overflowing) .egpc-slide-card:not(.egpc-blurred):hover img'            => 'transform: scale({{SIZE}});',
							'{{WRAPPER}} .egpc-hover-zoom.egpc-hover-unblur .swiper-slide:not(.egpc-slide-overflowing) .egpc-slide-card.egpc-blurred:hover img' => 'transform: scale({{SIZE}});',
						],
					] );

					$this->add_control( 'hover_overlay', [
						'label'     => 'Hover Tint Color',
						'type'      => \Elementor\Controls_Manager::COLOR,
						'default'   => 'rgba(134, 106, 76, 0.25)',
						'selectors' => [
							'{{WRAPPER}} .egpc-slide-card::after' => 'background-color: {{VALUE}};',
						],
					] );

					$this->add_control( 'badge_font_size', [
						'label'      => 'Spoiler Badge Font Size',
						'type'       => \Elementor\Controls_Manager::SLIDER,
						'size_units' => [ 'px', 'em' ],
						'range'      => [
							'px' => [ 'min' => 10, 'max' => 24 ],
							'em' => [ 'min' => 0.6, 'max' => 1.8, 'step' => 0.05 ],
						],
						'default'    => [ 'size' => 0.75, 'unit' => 'em' ],
						'condition'  => [ 'enable_blur' => 'yes' ],
						'selectors'  => [
							'{{WRAPPER}} .egpc-spoiler-badge' => 'font-size: {{SIZE}}{{UNIT}};',
						],
					] );

					$this->add_responsive_control( 'badge_padding', [
						'label'      => 'Spoiler Badge Padding',
						'type'       => \Elementor\Controls_Manager::DIMENSIONS,
						'size_units' => [ 'px', 'em' ],
						'default'    => [
							'top'    => 0.4,
							'right'  => 0.9,
							'bottom' => 0.4,
							'left'   => 0.9,
							'unit'   => 'em',
						],
						'condition'  => [ 'enable_blur' => 'yes' ],
						'selectors'  => [
							'{{WRAPPER}} .egpc-spoiler-badge' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
						],
					] );

					$this->add_control( 'badge_bg_color', [
						'label'     => 'Spoiler Badge Background',
						'type'      => \Elementor\Controls_Manager::COLOR,
						'default'   => 'rgba(13, 13, 13, 0.88)',
						'condition' => [ 'enable_blur' => 'yes' ],
						'selectors' => [
							'{{WRAPPER}} .egpc-spoiler-badge' => 'background-color: {{VALUE}};',
						],
					] );

					$this->add_control( 'badge_text_color', [
						'label'     => 'Spoiler Badge Text Color',
						'type'      => \Elementor\Controls_Manager::COLOR,
						'default'   => '#C4C4C2',
						'condition' => [ 'enable_blur' => 'yes' ],
						'selectors' => [
							'{{WRAPPER}} .egpc-spoiler-badge' => 'color: {{VALUE}}; border-color: {{VALUE}};',
						],
					] );

					$this->end_controls_section();

					// STYLE TAB: NAVIGATION ARROWS & DOTS
					$this->start_controls_section( 'section_style_nav', [
						'label' => 'Arrows & Pagination Dots',
						'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
					] );

					$this->add_responsive_control( 'arrow_size', [
						'label'      => 'Arrow Button Size',
						'type'       => \Elementor\Controls_Manager::SLIDER,
						'size_units' => [ 'px', 'em' ],
						'range'      => [
							'px' => [ 'min' => 24, 'max' => 72 ],
							'em' => [ 'min' => 1.5, 'max' => 4.5, 'step' => 0.1 ],
						],
						'default'    => [ 'size' => 2.4, 'unit' => 'em' ],
						'condition'  => [ 'show_arrows' => 'yes' ],
						'selectors'  => [
							'{{WRAPPER}} .egpc-nav-btn' => 'width: {{SIZE}}{{UNIT}}; height: {{SIZE}}{{UNIT}};',
						],
					] );

					$this->add_responsive_control( 'arrow_icon_size', [
						'label'      => 'Arrow Icon Size',
						'type'       => \Elementor\Controls_Manager::SLIDER,
						'size_units' => [ 'px', 'em' ],
						'range'      => [
							'px' => [ 'min' => 10, 'max' => 36 ],
							'em' => [ 'min' => 0.6, 'max' => 2.2, 'step' => 0.05 ],
						],
						'default'    => [ 'size' => 0.95, 'unit' => 'em' ],
						'condition'  => [ 'show_arrows' => 'yes' ],
						'selectors'  => [
							'{{WRAPPER}} .egpc-nav-btn' => 'font-size: {{SIZE}}{{UNIT}};',
						],
					] );

					$this->add_control( 'arrow_color', [
						'label'     => 'Arrow Icon Color',
						'type'      => \Elementor\Controls_Manager::COLOR,
						'default'   => '#C4C4C2',
						'condition' => [ 'show_arrows' => 'yes' ],
						'selectors' => [
							'{{WRAPPER}} .egpc-nav-btn' => 'color: {{VALUE}};',
						],
					] );

					$this->add_control( 'arrow_bg_color', [
						'label'     => 'Arrow Background Color',
						'type'      => \Elementor\Controls_Manager::COLOR,
						'default'   => 'rgba(13, 13, 13, 0.78)',
						'condition' => [ 'show_arrows' => 'yes' ],
						'selectors' => [
							'{{WRAPPER}} .egpc-nav-btn' => 'background-color: {{VALUE}};',
						],
					] );

					$this->add_control( 'arrow_hover_bg', [
						'label'     => 'Arrow Hover Background',
						'type'      => \Elementor\Controls_Manager::COLOR,
						'default'   => '#866A4C',
						'condition' => [ 'show_arrows' => 'yes' ],
						'selectors' => [
							'{{WRAPPER}} .egpc-nav-btn:hover' => 'background-color: {{VALUE}};',
						],
					] );

					$this->add_control( 'dots_top_spacing', [
						'label'      => 'Dots Top Spacing',
						'type'       => \Elementor\Controls_Manager::SLIDER,
						'size_units' => [ 'px', 'em' ],
						'range'      => [
							'px' => [ 'min' => 0, 'max' => 48 ],
							'em' => [ 'min' => 0, 'max' => 3, 'step' => 0.1 ],
						],
						'default'    => [ 'size' => 0.9, 'unit' => 'em' ],
						'condition'  => [ 'show_dots' => 'yes' ],
						'selectors'  => [
							'{{WRAPPER}} .egpc-pagination' => 'margin-top: {{SIZE}}{{UNIT}};',
						],
					] );

					$this->add_control( 'dot_size', [
						'label'      => 'Dot Height',
						'type'       => \Elementor\Controls_Manager::SLIDER,
						'size_units' => [ 'px', 'em' ],
						'range'      => [
							'px' => [ 'min' => 4, 'max' => 20 ],
							'em' => [ 'min' => 0.25, 'max' => 1.5, 'step' => 0.05 ],
						],
						'default'    => [ 'size' => 0.5, 'unit' => 'em' ],
						'condition'  => [ 'show_dots' => 'yes' ],
						'selectors'  => [
							'{{WRAPPER}} .egpc-pagination .swiper-pagination-bullet'        => 'width: {{SIZE}}{{UNIT}}; height: {{SIZE}}{{UNIT}};',
							'{{WRAPPER}} .egpc-pagination .swiper-pagination-bullet-active' => 'width: calc({{SIZE}}{{UNIT}} * 2.5);',
						],
					] );

					$this->add_control( 'dot_color', [
						'label'     => 'Pagination Dot Color',
						'type'      => \Elementor\Controls_Manager::COLOR,
						'default'   => 'rgba(196, 196, 194, 0.35)',
						'condition' => [ 'show_dots' => 'yes' ],
						'selectors' => [
							'{{WRAPPER}} .egpc-pagination .swiper-pagination-bullet' => 'background-color: {{VALUE}}; opacity: 1;',
						],
					] );

					$this->add_control( 'dot_active_color', [
						'label'     => 'Active Dot Color',
						'type'      => \Elementor\Controls_Manager::COLOR,
						'default'   => '#866A4C',
						'condition' => [ 'show_dots' => 'yes' ],
						'selectors' => [
							'{{WRAPPER}} .egpc-pagination .swiper-pagination-bullet-active' => 'background-color: {{VALUE}};',
						],
					] );

					$this->end_controls_section();

					// STYLE TAB: LIGHTBOX COLORS
					$this->start_controls_section( 'section_lightbox_style', [
						'label'     => 'Lightbox Colors',
						'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
						'condition' => [ 'enable_lightbox' => 'yes' ],
					] );

					$this->add_control( 'lb_backdrop_color', [
						'label'     => 'Backdrop Color',
						'type'      => \Elementor\Controls_Manager::COLOR,
						'default'   => 'rgba(13, 13, 13, 0.95)',
						'selectors' => [
							'{{WRAPPER}} .egpc-lightbox' => 'background-color: {{VALUE}};',
						],
					] );

					$this->add_control( 'lb_ui_color', [
						'label'     => 'Buttons & Counter Color',
						'type'      => \Elementor\Controls_Manager::COLOR,
						'default'   => '#C4C4C2',
						'selectors' => [
							'{{WRAPPER}} .egpc-lb-btn, {{WRAPPER}} .egpc-lb-counter' => 'color: {{VALUE}};',
						],
					] );

					$this->add_control( 'lb_accent_color', [
						'label'     => 'Button & Active Thumb Accent',
						'type'      => \Elementor\Controls_Manager::COLOR,
						'default'   => '#866A4C',
						'selectors' => [
							'{{WRAPPER}} .egpc-lb-btn:hover'         => 'color: {{VALUE}};',
							'{{WRAPPER}} .egpc-lb-thumb.is-active'   => 'border-color: {{VALUE}};',
						],
					] );

					$this->end_controls_section();
				}

				private function parse_blur_indexes( $settings ) {
					if ( ( $settings['enable_blur'] ?? '' ) !== 'yes' || empty( $settings['blur_indexes'] ) ) {
						return [];
					}

					$parts   = explode( ',', $settings['blur_indexes'] );
					$indexes = [];
					foreach ( $parts as $part ) {
						$num = intval( trim( $part ) );
						if ( $num > 0 ) {
							$indexes[] = $num;
						}
					}
					return array_unique( $indexes );
				}

				protected function render() {
					$settings  = $this->get_settings_for_display();
					$fix_cover = ( ( $settings['fix_cover_order'] ?? 'yes' ) === 'yes' );
					$result    = egpc_fetch_album_images( $settings['album_url'] ?? '', $settings['cache_hours'] ?? 6, $fix_cover );
					$items     = $result['items'] ?? [];
					$error_msg = $result['error'] ?? '';

					if ( empty( $items ) ) {
						if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
							$notice = ! empty( $error_msg )
								? esc_html( $error_msg )
								: 'Paste a public Google Photos shared album link (<code>https://photos.app.goo.gl/...</code>) in the widget settings.';
							echo '<div style="padding:1.25em;background:#0D0D0D;color:#C4C4C2;border:1px dashed #866A4C;">' . $notice . '</div>';
						}
						return;
					}

					$max_photos = max( 0, intval( $settings['max_photos'] ?? 0 ) );
					if ( $max_photos > 0 ) {
						$items = array_slice( $items, 0, $max_photos );
					}

					$widest_ratio = 1.0;
					foreach ( $items as $item ) {
						$iw = max( 1, intval( $item['w'] ?? 4 ) );
						$ih = max( 1, intval( $item['h'] ?? 3 ) );
						$r  = $iw / $ih;
						if ( $r > $widest_ratio ) {
							$widest_ratio = $r;
						}
					}

					$uid             = esc_attr( $this->get_id() );
					$is_strip        = ( ( $settings['carousel_layout'] ?? 'strip' ) === 'strip' );
					$auto_widest     = ( $is_strip && ( $settings['strip_height_mode'] ?? 'manual' ) === 'widest' );
					$overflow_target = $settings['overflow_bleed_target'] ?? 'none';
					if ( ! in_array( $overflow_target, [ 'none', 'both', 'future', 'past' ], true ) ) {
						$overflow_target = 'none';
					}
					$overflow_bleed  = ( 'none' !== $overflow_target );
					$hover_zoom      = ( ( $settings['enable_hover_zoom'] ?? 'yes' ) === 'yes' );
					$enable_blur     = ( ( $settings['enable_blur'] ?? '' ) === 'yes' );
					$hover_unblur    = ( $enable_blur && ( $settings['hover_unblur'] ?? 'yes' ) === 'yes' );
					$wrapper_cls     = 'egpc-wrapper '
						. ( $is_strip ? 'egpc-layout-strip' : 'egpc-layout-grid' )
						. ( $auto_widest ? ' egpc-strip-auto-widest' : '' )
						. ( $overflow_bleed ? ' egpc-overflow-bleed egpc-overflow-' . $overflow_target : '' )
						. ( $hover_zoom ? ' egpc-hover-zoom' : '' )
						. ( $hover_unblur ? ' egpc-hover-unblur' : '' );
					$lightbox       = ( ( $settings['enable_lightbox'] ?? 'yes' ) === 'yes' );
					$lb_zoom        = ( ( $settings['lb_enable_zoom'] ?? 'yes' ) === 'yes' );
					$lb_thumbs      = ( ( $settings['lb_enable_thumbnails'] ?? 'yes' ) === 'yes' );
					$lb_fullscreen  = ( ( $settings['lb_enable_fullscreen'] ?? 'yes' ) === 'yes' );
					$lb_download    = ( ( $settings['lb_enable_download'] ?? 'yes' ) === 'yes' );
					$blur_indexes   = $this->parse_blur_indexes( $settings );
					$badge_text     = trim( $settings['blur_badge_text'] ?? '' );
					$thumb_w        = max( 300, intval( $settings['thumb_width'] ?? 800 ) );
					$lb_w           = max( 1200, intval( $settings['lightbox_width'] ?? 2048 ) );

					$spv_desktop = max( 1, intval( $settings['slides_per_view'] ?? 3 ) );
					$spv_tablet  = max( 1, intval( $settings['slides_per_view_tablet'] ?? 2 ) );
					$spv_mobile  = max( 1, intval( $settings['slides_per_view_mobile'] ?? 1 ) );

					$sts_desktop = max( 1, intval( $settings['slides_to_scroll'] ?? 1 ) );
					$sts_tablet  = max( 1, intval( $settings['slides_to_scroll_tablet'] ?? 1 ) );
					$sts_mobile  = max( 1, intval( $settings['slides_to_scroll_mobile'] ?? 1 ) );

					$gap_desktop = isset( $settings['space_between']['size'] ) ? floatval( $settings['space_between']['size'] ) : 14;
					$gap_tablet  = isset( $settings['space_between_tablet']['size'] ) ? floatval( $settings['space_between_tablet']['size'] ) : $gap_desktop;
					$gap_mobile  = isset( $settings['space_between_mobile']['size'] ) ? floatval( $settings['space_between_mobile']['size'] ) : $gap_tablet;

					$show_arrows   = ( ( $settings['show_arrows'] ?? 'yes' ) === 'yes' );
					$show_dots     = ( ( $settings['show_dots'] ?? 'yes' ) === 'yes' );
					$free_mode     = ( $is_strip && ( $settings['free_mode'] ?? 'yes' ) === 'yes' );
					$infinite_loop = ( ( $settings['infinite_loop'] ?? 'yes' ) === 'yes' && count( $items ) > 2 );
					$autoplay      = ( ( $settings['autoplay'] ?? '' ) === 'yes' );
					$autoplay_ms   = max( 1000, intval( $settings['autoplay_speed'] ?? 3500 ) );
					$pause_hover   = ( ( $settings['pause_on_hover'] ?? 'yes' ) === 'yes' );
					$speed_ms      = max( 100, intval( $settings['transition_speed'] ?? 450 ) );
					?>
					<style>
						.egpc-wrapper {
							position: relative;
							--egpc-gap: 14px;
							--egpc-max-auto-h: 0px;
							--egpc-overflow-dur: 300ms;
							transition: background-color 0.25s ease;
						}
						.egpc-gap-probe,
						.egpc-maxh-probe {
							position: absolute;
							height: 0;
							visibility: hidden;
							pointer-events: none;
						}
						.egpc-gap-probe { width: var(--egpc-gap); }
						.egpc-maxh-probe { width: var(--egpc-max-auto-h); }
						.egpc-swiper {
							position: relative;
							overflow: hidden;
							width: 100%;
						}
						.egpc-overflow-bleed .egpc-swiper {
							overflow: visible;
						}
						.egpc-overflow-future .egpc-swiper {
							clip-path: inset(-100px -100vw -100px 0px);
						}
						.egpc-overflow-past .egpc-swiper {
							clip-path: inset(-100px 0px -100px -100vw);
						}
						.egpc-overflow-bleed .egpc-slide-card {
							transition: opacity var(--egpc-overflow-dur) ease;
						}
						.egpc-overflow-bleed .egpc-slide-card img {
							transition: transform var(--egpc-overflow-dur) ease, filter var(--egpc-overflow-dur) ease;
						}
						/* Disable hover & click interactions on overflowing slides */
						.egpc-overflow-bleed .swiper-slide.egpc-slide-overflowing .egpc-slide-card {
							pointer-events: none;
							cursor: default;
						}
						.egpc-overflow-bleed .swiper-slide.egpc-slide-overflowing .egpc-slide-card::after {
							opacity: 0 !important;
						}
						/* Variable-Width Strip Mode (Zero Whitespace) */
						.egpc-layout-strip .swiper-slide {
							width: auto !important;
							flex-shrink: 0;
						}
						.egpc-layout-strip .egpc-slide-card {
							width: auto;
							height: 20em;
						}
						.egpc-layout-strip.egpc-strip-auto-widest .egpc-slide-card {
							height: var(--egpc-auto-strip-h, 20em);
						}
						.egpc-layout-strip .egpc-slide-card img {
							width: auto;
							height: 100%;
							object-fit: contain;
						}
						/* Uniform Grid Mode */
						.egpc-layout-grid .egpc-slide-card {
							width: 100%;
						}
						.egpc-layout-grid .egpc-slide-card img {
							width: 100%;
							height: 100%;
							object-fit: cover;
						}
						.egpc-slide-card {
							position: relative;
							display: block;
							overflow: hidden;
							background-color: rgba(255, 255, 255, 0.04);
							cursor: <?php echo $lightbox ? 'zoom-in' : 'grab'; ?>;
						}
						.egpc-slide-card img {
							display: block;
							transition: transform 0.35s ease, filter 0.35s ease;
						}
						.egpc-hover-zoom .swiper-slide:not(.egpc-slide-overflowing) .egpc-slide-card:not(.egpc-blurred):hover img {
							transform: scale(1.03);
						}
						.egpc-hover-unblur .swiper-slide:not(.egpc-slide-overflowing) .egpc-slide-card.egpc-blurred:hover img {
							filter: blur(0) !important;
							transform: scale(1);
						}
						.egpc-hover-zoom.egpc-hover-unblur .swiper-slide:not(.egpc-slide-overflowing) .egpc-slide-card.egpc-blurred:hover img {
							transform: scale(1.03);
						}
						.egpc-hover-unblur .swiper-slide:not(.egpc-slide-overflowing) .egpc-slide-card.egpc-blurred:hover .egpc-spoiler-badge {
							opacity: 0;
						}
						.egpc-slide-card::after {
							content: "";
							position: absolute;
							inset: 0;
							opacity: 0;
							transition: opacity 0.25s ease;
							pointer-events: none;
						}
						.swiper-slide:not(.egpc-slide-overflowing) .egpc-slide-card:hover::after {
							opacity: 1;
						}
						.egpc-spoiler-badge {
							position: absolute;
							top: 50%;
							left: 50%;
							transform: translate(-50%, -50%);
							z-index: 2;
							padding: 0.4em 0.9em;
							font-size: 0.75em;
							letter-spacing: 0.06em;
							text-transform: uppercase;
							border: 1px solid;
							border-radius: 0.25em;
							pointer-events: none;
							white-space: nowrap;
							transition: opacity 0.25s ease;
						}
						.egpc-nav-btn {
							position: absolute;
							top: 50%;
							transform: translateY(-50%);
							z-index: 10;
							width: 2.4em;
							height: 2.4em;
							font-size: 0.95em;
							border: 1px solid rgba(196, 196, 194, 0.2);
							border-radius: 50%;
							display: flex;
							align-items: center;
							justify-content: center;
							cursor: pointer;
							transition: background-color 0.2s ease, transform 0.2s ease, opacity 0.2s ease;
						}
						.egpc-nav-btn:hover {
							transform: translateY(-50%) scale(1.06);
						}
						.egpc-nav-btn.swiper-button-disabled {
							opacity: 0.3;
							cursor: default;
							pointer-events: none;
						}
						.egpc-prev { left: 0.65em; }
						.egpc-next { right: 0.65em; }
						.egpc-pagination {
							display: flex;
							justify-content: center;
							align-items: center;
							gap: 0.38em;
							margin-top: 0.9em;
							flex-wrap: wrap;
						}
						.egpc-pagination .swiper-pagination-bullet {
							width: 0.5em;
							height: 0.5em;
							border-radius: 99em;
							transition: width 0.2s ease, background-color 0.2s ease;
							cursor: pointer;
						}
						.egpc-pagination .swiper-pagination-bullet-active {
							width: 1.25em;
						}
						.egpc-lightbox {
							position: fixed;
							inset: 0;
							z-index: 999999;
							display: none;
							flex-direction: column;
							align-items: center;
							justify-content: center;
							opacity: 0;
							transition: opacity 0.2s ease;
							user-select: none;
							overflow: hidden;
						}
						.egpc-lightbox.is-open {
							display: flex;
							opacity: 1;
						}
						.egpc-lb-stage {
							display: flex;
							align-items: center;
							justify-content: center;
							width: 100%;
							flex: 1 1 auto;
							min-height: 0;
							overflow: hidden;
							touch-action: none;
						}
						.egpc-lb-img {
							max-width: 90vw;
							max-height: <?php echo $lb_thumbs ? '76vh' : '84vh'; ?>;
							object-fit: contain;
							border-radius: 0.25em;
							box-shadow: 0 1.25em 3.125em rgba(0, 0, 0, 0.5);
							transition: opacity 0.18s ease, transform 0.22s ease;
							transform-origin: center center;
							cursor: <?php echo $lb_zoom ? 'zoom-in' : 'default'; ?>;
							touch-action: none;
						}
						.egpc-lb-img.is-zoomed,
						.egpc-lb-img.is-pinching {
							cursor: grab;
							transition: opacity 0.18s ease;
						}
						.egpc-lb-img.is-zoomed:active {
							cursor: grabbing;
						}
						.egpc-lb-topbar {
							position: absolute;
							top: 1em;
							left: 1.5em;
							right: 1.25em;
							display: flex;
							align-items: center;
							justify-content: space-between;
							z-index: 3;
							pointer-events: none;
						}
						.egpc-lb-actions {
							display: flex;
							align-items: center;
							gap: 0.38em;
							pointer-events: auto;
						}
						.egpc-lb-btn {
							background: none;
							border: none;
							cursor: pointer;
							font-size: 1.375em;
							line-height: 1;
							padding: 0.45em;
							display: inline-flex;
							align-items: center;
							justify-content: center;
							transition: color 0.2s ease, transform 0.2s ease;
							z-index: 3;
						}
						.egpc-lb-btn svg {
							width: 1.25em;
							height: 1.25em;
							stroke: currentColor;
							fill: none;
							stroke-width: 2;
							stroke-linecap: round;
							stroke-linejoin: round;
						}
						.egpc-lb-close { font-size: 1.875em; padding: 0.2em 0.35em; }
						.egpc-lb-prev  { position: absolute; left: 1em; top: 50%; transform: translateY(-50%); font-size: 1.75em; }
						.egpc-lb-next  { position: absolute; right: 1em; top: 50%; transform: translateY(-50%); font-size: 1.75em; }
						.egpc-lb-prev:hover { transform: translateY(-50%) scale(1.1); }
						.egpc-lb-next:hover { transform: translateY(-50%) scale(1.1); }
						.egpc-lb-counter {
							font-size: 0.8125em;
							letter-spacing: 0.08em;
							font-variant-numeric: tabular-nums;
							pointer-events: auto;
						}
						/* Lightbox Filmstrip Thumbnails */
						.egpc-lb-thumbs {
							flex: 0 0 auto;
							display: flex;
							align-items: center;
							gap: 0.45em;
							max-width: 92vw;
							padding: 0.6em 0.75em 0.9em;
							overflow-x: auto;
							overflow-y: hidden;
							scrollbar-width: thin;
							scrollbar-color: rgba(196, 196, 194, 0.35) transparent;
							-webkit-overflow-scrolling: touch;
							z-index: 3;
						}
						.egpc-lb-thumbs::-webkit-scrollbar {
							height: 4px;
						}
						.egpc-lb-thumbs::-webkit-scrollbar-thumb {
							background: rgba(196, 196, 194, 0.35);
							border-radius: 99px;
						}
						.egpc-lb-thumb {
							flex: 0 0 auto;
							width: 3.4em;
							height: 3.4em;
							padding: 0;
							border: 2px solid transparent;
							border-radius: 0.25em;
							overflow: hidden;
							background: rgba(255, 255, 255, 0.06);
							cursor: pointer;
							opacity: 0.48;
							transition: opacity 0.18s ease, border-color 0.18s ease, transform 0.18s ease;
						}
						.egpc-lb-thumb:hover {
							opacity: 0.85;
						}
						.egpc-lb-thumb.is-active {
							opacity: 1;
							border-color: #866A4C;
							transform: scale(1.06);
						}
						.egpc-lb-thumb img {
							width: 100%;
							height: 100%;
							object-fit: cover;
							display: block;
							pointer-events: none;
						}
					</style>

					<div class="<?php echo esc_attr( $wrapper_cls ); ?>" id="egpc-wrap-<?php echo $uid; ?>" data-widest-ratio="<?php echo esc_attr( number_format( $widest_ratio, 6, '.', '' ) ); ?>" data-overflow-target="<?php echo esc_attr( $overflow_target ); ?>">
						<span class="egpc-gap-probe" aria-hidden="true"></span>
						<span class="egpc-maxh-probe" aria-hidden="true"></span>
						<div class="swiper egpc-swiper" id="egpc-swiper-<?php echo $uid; ?>">
							<div class="swiper-wrapper">
								<?php foreach ( $items as $idx => $item ) :
									$base_url    = $item['url'];
									$nat_w       = max( 1, intval( $item['w'] ) );
									$nat_h       = max( 1, intval( $item['h'] ) );
									$position    = $idx + 1;
									$is_blurred  = in_array( $position, $blur_indexes, true );
									$card_class  = 'egpc-slide-card' . ( $is_blurred ? ' egpc-blurred' : '' );
									$effective_w = ( $is_blurred && ! $hover_unblur ) ? 300 : $thumb_w;
									$thumb_url   = esc_url( $base_url . '=w' . $effective_w . '-rw' );
									$mini_url    = esc_url( $base_url . '=w160-rw' );
									$full_url    = esc_url( $base_url . '=w' . $lb_w . '-rw' );
									$dl_url      = esc_url( $base_url . '=d' );
									$is_visible  = ( $idx < 4 );
									$card_style  = $is_strip ? sprintf( 'aspect-ratio: %d / %d;', $nat_w, $nat_h ) : '';
								?>
									<div class="swiper-slide">
										<div class="<?php echo esc_attr( $card_class ); ?>" style="<?php echo esc_attr( $card_style ); ?>" data-full="<?php echo $full_url; ?>" data-mini="<?php echo $mini_url; ?>" data-download="<?php echo $dl_url; ?>" data-index="<?php echo $idx; ?>">
											<img
												src="<?php echo $thumb_url; ?>"
												width="<?php echo $nat_w; ?>"
												height="<?php echo $nat_h; ?>"
												loading="<?php echo $is_visible ? 'eager' : 'lazy'; ?>"
												<?php echo $is_visible ? 'fetchpriority="high"' : 'decoding="async"'; ?>
												alt=""
											/>
											<?php if ( $is_blurred && $badge_text !== '' ) : ?>
												<span class="egpc-spoiler-badge"><?php echo esc_html( $badge_text ); ?></span>
											<?php endif; ?>
										</div>
									</div>
								<?php endforeach; ?>
							</div>

							<?php if ( $show_arrows ) : ?>
								<button type="button" class="egpc-nav-btn egpc-prev" aria-label="Previous Slide">&#10094;</button>
								<button type="button" class="egpc-nav-btn egpc-next" aria-label="Next Slide">&#10095;</button>
							<?php endif; ?>
						</div>

						<?php if ( $show_dots ) : ?>
							<div class="egpc-pagination" id="egpc-dots-<?php echo $uid; ?>"></div>
						<?php endif; ?>

						<?php if ( $lightbox ) : ?>
						<div class="egpc-lightbox" id="egpc-lb-<?php echo $uid; ?>" role="dialog" aria-modal="true">
							<div class="egpc-lb-topbar">
								<span class="egpc-lb-counter"></span>
								<div class="egpc-lb-actions">
									<?php if ( $lb_zoom ) : ?>
									<button type="button" class="egpc-lb-btn egpc-lb-zoom" aria-label="Toggle Zoom" title="Zoom">
										<svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/><line x1="11" y1="8" x2="11" y2="14"/><line x1="8" y1="11" x2="14" y2="11"/></svg>
									</button>
									<?php endif; ?>
									<?php if ( $lb_fullscreen ) : ?>
									<button type="button" class="egpc-lb-btn egpc-lb-fs" aria-label="Toggle Fullscreen" title="Fullscreen">
										<svg viewBox="0 0 24 24"><polyline points="15 3 21 3 21 9"/><polyline points="9 21 3 21 3 15"/><line x1="21" y1="3" x2="14" y2="10"/><line x1="3" y1="21" x2="10" y2="14"/></svg>
									</button>
									<?php endif; ?>
									<?php if ( $lb_download ) : ?>
									<button type="button" class="egpc-lb-btn egpc-lb-dl" aria-label="Download Image" title="Download">
										<svg viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
									</button>
									<?php endif; ?>
									<button type="button" class="egpc-lb-btn egpc-lb-close" aria-label="Close" title="Close">&times;</button>
								</div>
							</div>
							<button type="button" class="egpc-lb-btn egpc-lb-prev" aria-label="Previous">&#10094;</button>
							<div class="egpc-lb-stage">
								<img class="egpc-lb-img" src="" alt="" draggable="false" />
							</div>
							<button type="button" class="egpc-lb-btn egpc-lb-next" aria-label="Next">&#10095;</button>
							<?php if ( $lb_thumbs ) : ?>
								<div class="egpc-lb-thumbs" aria-label="Photo thumbnails"></div>
							<?php endif; ?>
						</div>
						<?php endif; ?>
					</div>

					<script>
					(function() {
						const wrap           = document.getElementById('egpc-wrap-<?php echo $uid; ?>');
						const swiperEl       = document.getElementById('egpc-swiper-<?php echo $uid; ?>');
						if (!wrap || !swiperEl) return;

						const isStrip        = <?php echo $is_strip ? 'true' : 'false'; ?>;
						const autoWidest     = <?php echo $auto_widest ? 'true' : 'false'; ?>;
						const overflowTarget = wrap.dataset.overflowTarget || 'none';
						const overflowBleed  = overflowTarget !== 'none';
						const widestRatio    = parseFloat(wrap.dataset.widestRatio) || 1.333333;
						const gapProbe       = wrap.querySelector('.egpc-gap-probe');
						const maxHProbe      = wrap.querySelector('.egpc-maxh-probe');
						let swiperInstance   = null;

						if (overflowBleed) {
							document.documentElement.style.overflowX = 'clip';
							document.body.style.overflowX = 'clip';
						}

						function measureProbePx(probe, fallbackPx) {
							if (!probe) return fallbackPx;
							const w = probe.getBoundingClientRect().width;
							return (w >= 0 && isFinite(w)) ? Math.round(w) : fallbackPx;
						}

						function syncAutoWidestHeight() {
							if (!autoWidest) return;
							const containerW = swiperEl.getBoundingClientRect().width;
							if (containerW <= 0) return;

							let targetH = Math.floor(containerW / widestRatio);
							const maxCap = measureProbePx(maxHProbe, 0);
							if (maxCap > 0 && targetH > maxCap) {
								targetH = maxCap;
							}
							wrap.style.setProperty('--egpc-auto-strip-h', Math.max(80, targetH) + 'px');
						}

						function syncOverflowStates(customTranslate) {
							if (!overflowBleed) return;
							const containerW = swiperEl.clientWidth;
							if (containerW <= 0) return;

							const translateX = (typeof customTranslate === 'number' && isFinite(customTranslate))
								? customTranslate
								: (swiperInstance && typeof swiperInstance.translate === 'number' && isFinite(swiperInstance.translate)
									? swiperInstance.translate
									: 0);

							const tolerance = 2;
							const slides = swiperEl.querySelectorAll('.swiper-slide');
							slides.forEach(slide => {
								const slideLeft  = slide.offsetLeft + translateX;
								const slideRight = slideLeft + slide.offsetWidth;
								const isPast     = slideLeft < -tolerance;
								const isFuture   = slideRight > (containerW + tolerance);

								slide.classList.toggle('egpc-slide-past', isPast);
								slide.classList.toggle('egpc-slide-future', isFuture);

								let shouldApplyEffect = false;
								if (overflowTarget === 'both') {
									shouldApplyEffect = isPast || isFuture;
								} else if (overflowTarget === 'future') {
									shouldApplyEffect = isFuture;
								} else if (overflowTarget === 'past') {
									shouldApplyEffect = isPast;
								}

								slide.classList.toggle('egpc-slide-overflowing', shouldApplyEffect);
							});
						}

						syncAutoWidestHeight();

						function initSwiper() {
							if (swiperEl.dataset.egpcInit) return;
							if (typeof Swiper === 'undefined') return;
							swiperEl.dataset.egpcInit = '1';

							syncAutoWidestHeight();
							const initialGap = measureProbePx(gapProbe, <?php echo round( $gap_mobile ); ?>);

							const config = {
								slidesPerView: isStrip ? 'auto' : <?php echo $spv_mobile; ?>,
								slidesPerGroup: isStrip ? 1 : <?php echo $sts_mobile; ?>,
								spaceBetween: initialGap,
								speed: <?php echo $speed_ms; ?>,
								loop: <?php echo $infinite_loop ? 'true' : 'false'; ?>,
								watchOverflow: true,
								observer: true,
								observeParents: true,
								breakpoints: {
									768: {
										slidesPerView: isStrip ? 'auto' : <?php echo $spv_tablet; ?>,
										slidesPerGroup: isStrip ? 1 : <?php echo $sts_tablet; ?>,
										spaceBetween: measureProbePx(gapProbe, <?php echo round( $gap_tablet ); ?>),
									},
									1025: {
										slidesPerView: isStrip ? 'auto' : <?php echo $spv_desktop; ?>,
										slidesPerGroup: isStrip ? 1 : <?php echo $sts_desktop; ?>,
										spaceBetween: measureProbePx(gapProbe, <?php echo round( $gap_desktop ); ?>),
									}
								},
								<?php if ( $free_mode ) : ?>
								freeMode: {
									enabled: true,
									sticky: false,
								},
								<?php endif; ?>
								<?php if ( $show_arrows ) : ?>
								navigation: {
									nextEl: '#egpc-swiper-<?php echo $uid; ?> .egpc-next',
									prevEl: '#egpc-swiper-<?php echo $uid; ?> .egpc-prev',
								},
								<?php endif; ?>
								<?php if ( $show_dots ) : ?>
								pagination: {
									el: '#egpc-dots-<?php echo $uid; ?>',
									clickable: true,
								},
								<?php endif; ?>
								<?php if ( $autoplay ) : ?>
								autoplay: {
									delay: <?php echo $autoplay_ms; ?>,
									disableOnInteraction: false,
									pauseOnMouseEnter: <?php echo $pause_hover ? 'true' : 'false'; ?>,
								},
								<?php endif; ?>
							};

							swiperInstance = new Swiper(swiperEl, config);

							if (overflowBleed) {
								swiperInstance.on('setTranslate', function(s, translate) {
									syncOverflowStates(translate);
								});
								swiperInstance.on('transitionStart', function() {
									syncOverflowStates(swiperInstance.translate);
								});
								swiperInstance.on('slideChange', function() {
									syncOverflowStates(swiperInstance.translate);
								});
								swiperInstance.on('update', function() {
									syncOverflowStates(swiperInstance.translate);
								});
							}

							function handleResize() {
								syncAutoWidestHeight();
								const px = measureProbePx(gapProbe, initialGap);
								if (swiperInstance.params.spaceBetween !== px) {
									swiperInstance.params.spaceBetween = px;
									if (swiperInstance.params.breakpoints) {
										Object.keys(swiperInstance.params.breakpoints).forEach(bp => {
											swiperInstance.params.breakpoints[bp].spaceBetween = px;
										});
									}
								}
								swiperInstance.update();
								syncOverflowStates();
							}

							handleResize();
							window.addEventListener('resize', handleResize);

							if (isStrip) {
								swiperEl.querySelectorAll('img').forEach(img => {
									if (!img.complete) {
										img.addEventListener('load', () => {
											swiperInstance.update();
											syncOverflowStates();
										});
									}
								});
							}
						}

						if (document.readyState === 'complete') {
							initSwiper();
						} else {
							window.addEventListener('load', initSwiper);
						}

						if (window.elementorFrontend && window.elementorFrontend.hooks) {
							window.elementorFrontend.hooks.addAction('frontend/element_ready/gphotos_carousel.default', initSwiper);
						}

						const lb = document.getElementById('egpc-lb-<?php echo $uid; ?>');
						if (!lb) return;

						const rawCards  = Array.from(wrap.querySelectorAll('.egpc-slide-card'));
						const total     = <?php echo count( $items ); ?>;
						const urls      = new Array(total);
						const miniUrls  = new Array(total);
						const dlUrls    = new Array(total);

						rawCards.forEach(card => {
							const idx = parseInt(card.getAttribute('data-index'), 10);
							if (!isNaN(idx) && idx >= 0 && idx < total) {
								urls[idx]     = card.getAttribute('data-full');
								miniUrls[idx] = card.getAttribute('data-mini') || urls[idx];
								dlUrls[idx]   = card.getAttribute('data-download');
							}
						});

						const imgEl    = lb.querySelector('.egpc-lb-img');
						const countEl  = lb.querySelector('.egpc-lb-counter');
						const zoomBtn  = lb.querySelector('.egpc-lb-zoom');
						const fsBtn    = lb.querySelector('.egpc-lb-fs');
						const dlBtn    = lb.querySelector('.egpc-lb-dl');
						const thumbsEl = lb.querySelector('.egpc-lb-thumbs');
						const canZoom  = <?php echo $lb_zoom ? 'true' : 'false'; ?>;
						let thumbBtns  = [];

						if (thumbsEl) {
							urls.forEach((_, idx) => {
								const btn = document.createElement('button');
								btn.type = 'button';
								btn.className = 'egpc-lb-thumb';
								btn.setAttribute('aria-label', 'View photo ' + (idx + 1));
								const tImg = document.createElement('img');
								tImg.src = miniUrls[idx];
								tImg.loading = 'lazy';
								tImg.decoding = 'async';
								tImg.alt = '';
								btn.appendChild(tImg);
								btn.addEventListener('click', (e) => {
									e.stopPropagation();
									show(idx);
								});
								thumbsEl.appendChild(btn);
								thumbBtns.push(btn);
							});
						}

						let current       = 0;
						let scale         = 1;
						let panX          = 0;
						let panY          = 0;
						let isDragging    = false;
						let dragStartX    = 0;
						let dragStartY    = 0;
						let touchStartX   = 0;
						let pinchStartD   = 0;
						let pinchStartS   = 1;
						let isPinching    = false;

						function applyTransform() {
							if (scale > 1.01) {
								imgEl.style.transform = 'translate(' + panX + 'px, ' + panY + 'px) scale(' + scale + ')';
								imgEl.classList.add('is-zoomed');
							} else {
								imgEl.style.transform = '';
								imgEl.classList.remove('is-zoomed');
							}
						}

						function resetZoom() {
							scale = 1;
							panX = 0;
							panY = 0;
							isPinching = false;
							imgEl.classList.remove('is-pinching');
							applyTransform();
						}

						function toggleZoom() {
							if (!canZoom) return;
							if (scale > 1.05) {
								resetZoom();
							} else {
								scale = 2;
								panX = 0;
								panY = 0;
								applyTransform();
							}
						}

						function getTouchDist(touches) {
							const dx = touches[0].clientX - touches[1].clientX;
							const dy = touches[0].clientY - touches[1].clientY;
							return Math.hypot(dx, dy);
						}

						function preload(index) {
							const target = urls[(index + urls.length) % urls.length];
							if (target) {
								const img = new Image();
								img.src = target;
							}
						}

						function syncActiveThumb() {
							if (!thumbBtns.length) return;
							thumbBtns.forEach((btn, idx) => {
								btn.classList.toggle('is-active', idx === current);
							});
							const active = thumbBtns[current];
							if (active && active.scrollIntoView) {
								active.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'center' });
							}
						}

						function show(index) {
							resetZoom();
							current = (index + urls.length) % urls.length;
							imgEl.style.opacity = '0.3';
							imgEl.src = urls[current];
							imgEl.onload = () => { imgEl.style.opacity = '1'; };
							countEl.textContent = (current + 1) + ' / ' + urls.length;
							syncActiveThumb();
							preload(current + 1);
							preload(current - 1);
						}

						function open(index) {
							show(index);
							lb.classList.add('is-open');
							document.body.style.overflow = 'hidden';
						}

						function close() {
							resetZoom();
							if (document.fullscreenElement) {
								document.exitFullscreen().catch(() => {});
							}
							lb.classList.remove('is-open');
							document.body.style.overflow = '';
						}

						swiperEl.addEventListener('click', (e) => {
							const slide = e.target.closest('.swiper-slide');
							if (slide && slide.classList.contains('egpc-slide-overflowing')) return;
							const card = e.target.closest('.egpc-slide-card');
							if (!card) return;
							const idx = parseInt(card.getAttribute('data-index'), 10);
							if (!isNaN(idx)) open(idx);
						});

						lb.querySelector('.egpc-lb-close').addEventListener('click', close);
						lb.querySelector('.egpc-lb-prev').addEventListener('click', (e) => { e.stopPropagation(); show(current - 1); });
						lb.querySelector('.egpc-lb-next').addEventListener('click', (e) => { e.stopPropagation(); show(current + 1); });

						if (zoomBtn) {
							zoomBtn.addEventListener('click', (e) => { e.stopPropagation(); toggleZoom(); });
						}

						if (canZoom) {
							imgEl.addEventListener('dblclick', (e) => { e.stopPropagation(); toggleZoom(); });

							imgEl.addEventListener('mousedown', (e) => {
								if (scale <= 1.01) return;
								e.preventDefault();
								isDragging = true;
								dragStartX = e.clientX - panX;
								dragStartY = e.clientY - panY;
							});

							window.addEventListener('mousemove', (e) => {
								if (!isDragging || scale <= 1.01) return;
								panX = e.clientX - dragStartX;
								panY = e.clientY - dragStartY;
								applyTransform();
							});

							window.addEventListener('mouseup', () => { isDragging = false; });

							// Mobile Pinch-to-Zoom & Pan
							imgEl.addEventListener('touchstart', (e) => {
								if (e.touches.length === 2) {
									e.preventDefault();
									isPinching = true;
									isDragging = false;
									pinchStartD = getTouchDist(e.touches);
									pinchStartS = scale;
									imgEl.classList.add('is-pinching');
								} else if (e.touches.length === 1 && scale > 1.01) {
									isDragging = true;
									dragStartX = e.touches[0].clientX - panX;
									dragStartY = e.touches[0].clientY - panY;
								}
							}, { passive: false });

							imgEl.addEventListener('touchmove', (e) => {
								if (isPinching && e.touches.length === 2 && pinchStartD > 0) {
									e.preventDefault();
									const dist = getTouchDist(e.touches);
									scale = Math.min(4, Math.max(1, pinchStartS * (dist / pinchStartD)));
									if (scale <= 1.01) {
										panX = 0;
										panY = 0;
									}
									applyTransform();
								} else if (isDragging && e.touches.length === 1 && scale > 1.01) {
									e.preventDefault();
									panX = e.touches[0].clientX - dragStartX;
									panY = e.touches[0].clientY - dragStartY;
									applyTransform();
								}
							}, { passive: false });

							imgEl.addEventListener('touchend', (e) => {
								if (e.touches.length < 2) {
									isPinching = false;
									imgEl.classList.remove('is-pinching');
								}
								if (e.touches.length === 0) {
									isDragging = false;
									if (scale <= 1.05) {
										resetZoom();
									}
								}
							}, { passive: true });
						}

						if (fsBtn) {
							fsBtn.addEventListener('click', (e) => {
								e.stopPropagation();
								if (!document.fullscreenElement) {
									lb.requestFullscreen().catch(() => {});
								} else {
									document.exitFullscreen().catch(() => {});
								}
							});
						}

						if (dlBtn) {
							dlBtn.addEventListener('click', async (e) => {
								e.stopPropagation();
								const targetUrl = urls[current] || dlUrls[current];
								const filename  = 'photo-' + (current + 1) + '.webp';
								try {
									const res  = await fetch(targetUrl);
									const blob = await res.blob();
									const a    = document.createElement('a');
									a.href     = URL.createObjectURL(blob);
									a.download = filename;
									document.body.appendChild(a);
									a.click();
									a.remove();
									URL.revokeObjectURL(a.href);
								} catch (err) {
									window.open(dlUrls[current] || targetUrl, '_blank', 'noopener');
								}
							});
						}

						lb.addEventListener('click', (e) => {
							if (e.target === lb || e.target.classList.contains('egpc-lb-stage')) {
								close();
							}
						});

						document.addEventListener('keydown', (e) => {
							if (!lb.classList.contains('is-open')) return;
							if (e.key === 'Escape') close();
							if (e.key === 'ArrowLeft') show(current - 1);
							if (e.key === 'ArrowRight') show(current + 1);
						});

						lb.addEventListener('touchstart', (e) => {
							if (e.touches.length === 1) {
								touchStartX = e.changedTouches[0].screenX;
							}
						}, { passive: true });
						lb.addEventListener('touchend', (e) => {
							if (scale > 1.05 || isPinching) return;
							if (thumbsEl && thumbsEl.contains(e.target)) return;
							const diff = touchStartX - e.changedTouches[0].screenX;
							if (Math.abs(diff) > 40) show(diff > 0 ? current + 1 : current - 1);
						}, { passive: true });
					})();
					</script>
					<?php
				}
			}
		}

		$widgets_manager->register( new \Elementor_GPhotos_Carousel_Widget() );
	}
	add_action( 'elementor/widgets/register', 'egpc_register_carousel_widget' );
}