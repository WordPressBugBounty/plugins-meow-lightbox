<?php

require_once MWL_PATH . '/vendor/autoload.php';

use DiDom\Document;
use KubAT\PhpSimple\HtmlDomParser;

class Meow_MWL_Core {
	public $images = [];
	public $isInfinite = false;
	public $isObMode = false; // use OB on the whole page, or only go through the the_content ($renderingMode will be ignored)
	public $parsingEngine = 'HtmlDomParser'; // 'HtmlDomParser' (less prone to break badly formatted HTML) or 'DiDom' (faster)
	public $renderingMode = 'rewrite'; // 'replace' for the content of a post, 'rewrite' for the whole page
	private $engine = 'HtmlDomParser'; // The engine which really parsed the current buffer
	public $imageSize = false;
	public $disableCache = false;
	private $isEnqueued = false;
	private $option_name = 'mwl_options';
	private $map = null;

	private $image_attributes = [ 'data-mwl-img-id', 'data-envira-item-id'];

	public function __construct() {

		add_action( 'init', array( $this, 'init' ) );
		add_action( 'save_post', array( $this, 'on_save_post' ), 10, 3 );
		//add_filter( 'mgl_force_rewrite_mwl_data', array( $this, 'mgl_force_rewrite_mwl_data' ), 10, 1 );
		add_action( 'edit_attachment', array( $this, 'edit_attachment' ), 10, 1 );
		// Perfect Images fires this when its CDN settings change; the cached URLs point to the old host.
		add_action( 'wr2x_cdn_settings_changed', array( $this, 'reset_cache' ) );

		if ( class_exists( 'MeowPro_MWL_Core' ) ) {
			$this->map = new MeowPro_MWL_Core( $this );
		}

		
		if ( !is_admin() ) {			

			// The Lightbox should be completely off if the request is asynchronous
			MeowKit_MWL_Helpers::is_rest() && new Meow_MWL_Rest( $this );

			$this->imageSize = $this->get_option( 'image_size', 'srcset' );
			$this->disableCache = $this->get_option( 'disable_cache' );

			$recent_common = method_exists( 'MeowKit_MWL_Helpers', 'is_pagebuilder_request' );
			if ( MeowKit_MWL_Helpers::is_asynchronous_request() || ( $recent_common && MeowKit_MWL_Helpers::is_pagebuilder_request() ) ) {
				return;
			}

			$this->isObMode = $this->get_option( 'use_output_buffering', $this->isObMode );
			$this->isInfinite = $this->get_option( 'infinite', false );
			$this->parsingEngine = $this->get_option( 'parsing_engine', $this->parsingEngine );
			$this->renderingMode = $this->isObMode ? 'rewrite' : 'replace';

			// MODE: Output Buffering
			if ( $this->isObMode ) {
				// Read the whole page, and add the mwl_data in the head.
				add_action( 'init', array( $this, 'start_ob' ) );
				add_action( 'shutdown', array( $this, 'end_ob' ), 100 );
			}
			// MODE: Standard (Non Responsive Images)
			else {
				// Analyze only page/post content and write the data in the footer.
				add_filter( 'the_content', array( $this, 'lightboxify' ), 20 );
				add_action( 'wp_footer', array( $this, 'wp_footer' ), 100 );
			}

		}

	}

	public function init() {
		load_plugin_textdomain( MWL_DOMAIN, false, basename( MWL_PATH ) . '/languages' );
		
		if ( is_admin() ) {
			new Meow_MWL_Admin( $this );
		}


		if ( !is_admin() ) {
			$this->construct_client();
		}
	}

	public function construct_client(){
		if ( !MeowKit_MWL_Helpers::is_rest() ) {
			new Meow_MWL_Filters();

			// Load the scripts for the lightbox
			$this->lightbox_added( );
			
			// The Pro assets (lightbox-pro.js, style-pro.min.css) only hold the map and Leaflet;
			// slideshow and deep linking live in lightbox.js. Loading them for those two shipped
			// 146 KB of Leaflet to every page (reported by Robert Seyfriedsberger, 2026-11-30).
			if ( $this->map !== null && $this->get_option( 'map', false ) ) {
				$this->map->lightbox_added();
			}


			// All Mode: Need to handle the Meow Gallery (which is JS only)
			add_action( 'mgl_gallery_created', array( $this, 'meow_gallery_created' ), 10, 3 );
			add_action( 'mgl_collection_created', array( $this, 'meow_gallery_created' ), 10, 3 );
		}
	}

	public function can_access_settings() {
		return apply_filters( 'mwl_allow_setup', current_user_can( 'manage_options' ) );
	}

	public function can_access_features() {
		return apply_filters( 'mwl_allow_usage', current_user_can( 'upload_files' ) );
	}

	public function lightbox_added(  ) {
		if ( $this->isEnqueued ) {
			return;
		}
		$this->isEnqueued = true;
		//add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		$this->log( '🟢 Lightbox Scripts sent.' );
		$this->enqueue_scripts();
		$this->enqueue_styles();
	}

	function enqueue_styles() {
		// CSS
		$physical_file = MWL_PATH . '/app/style.min.css';
		$cache_buster = file_exists( $physical_file ) ? filemtime( $physical_file ) : MWL_VERSION;
		wp_enqueue_style( 'leaflet-css', plugins_url( '/app/style.min.css', __DIR__ ), null, $cache_buster );
	}

	function enqueue_scripts() {
		// Touchswipe
		// $physical_file = MWL_PATH . '/app/touchswipe.min.js';
    // $cache_buster = file_exists( $physical_file ) ? filemtime( $physical_file ) : MWL_VERSION;
    // wp_enqueue_script( 'touchswipe-js', plugins_url( '/app/touchswipe.min.js', __DIR__ ), array('jquery'), $cache_buster, false );

		// JS
		$physical_file = MWL_PATH . '/app/lightbox.js';
    $cache_buster = file_exists( $physical_file ) ? filemtime( $physical_file ) : MWL_VERSION;
    wp_enqueue_script( 
		'mwl-build-js', 
		plugins_url( '/app/lightbox.js', __DIR__ ), 
		array(),
		$cache_buster, 
		false 
	);

		// Labels are translated here rather than with wp.i18n in JS: the minified bundle hides its
		// __() calls from translate.wordpress.org and Loco, so JS strings were never translatable.
		wp_localize_script( 'mwl-build-js', 'mwl_i18n', $this->get_lightbox_i18n() );

		wp_localize_script( 'mwl-build-js', 'mwl_settings',
			array(
				'api_url' => get_rest_url( null, '/meow-lightbox/v1/' ),
				'rest_nonce' => wp_create_nonce( 'wp_rest' ),
				'plugin_url' => MWL_URL . 'app/',
				'version' => $cache_buster,
				// Only administrators get a visible message when the EXIF cannot be fetched,
				// along with a direct link to the Diagnostics tab.
				'is_admin' => current_user_can( 'manage_options' ),
				'diagnostics_url' => admin_url( 'admin.php?page=mwl_settings&nekoTab=diagnostics' ),
				'settings' => array(
					'rtf_slider_fix' => $this->get_option( 'rtf_slider_fix', false ),
					'engine' => $this->get_option( 'engine', 'photoswipe' ),
					'backdrop_opacity' => $this->get_option( 'backdrop_opacity', 85 ),
					'theme' => $this->get_option( 'theme', 'dark-glass' ),
					'flat_orientation' => $this->get_option( 'flat_orientation', 'auto' ),
					'orientation' => $this->get_option( 'orientation', 'auto' ),
					'selector' => $this->get_option( 'selector', '.entry-content, .gallery, .mgl-root, .wp-block-gallery,  .wp-block-image' ),
					'selector_ahead' => $this->get_option( 'selector_ahead', false ),
					'deep_linking' => $this->get_option( 'deep_linking', false ),
					'deep_linking_slug' => $this->get_option( 'deep_linking_slug', 'mwl' ),
					'rendering_delay' => (int)$this->get_option( 'rendering_delay', 300 ),
					'skip_dynamic_fetch' => $this->get_option( 'skip_dynamic_fetch', false ),
					'include_orphans' => $this->get_option( 'include_orphans', false ),
					'js_logs' => $this->get_option( 'js_logs', false ),

					'social_sharing' => $this->get_option( 'social_sharing', false ),
					'social_sharing_facebook' => $this->get_option( 'social_sharing_facebook', true ),
					'social_sharing_twitter' => $this->get_option( 'social_sharing_twitter', true ),
					'social_sharing_pinterest' => $this->get_option( 'social_sharing_pinterest', true ),

					'separate_galleries' => $this->get_option( 'separate_galleries', false ),
					'disable_arrows_on_mobile' => $this->get_option( 'disable_arrows_on_mobile', false ),
					'animation_toggle' => $this->get_option( 'animation_toggle', 'none' ),
					'animation_speed' => $this->get_option( 'animation_speed', 'normal' ),
					'low_res_placeholder' => $this->get_option( 'low_res_placeholder', false ),
					'wordpress_big_image' => $this->get_option( 'wordpress_big_image', false ),
					'right_click_protection' => !$this->get_option( 'right_click', false ),
					'magnification' => $this->get_option( 'magnification', true ),
					'full_screen' => $this->get_option( 'full_screen', false ),
					'full_screen_start_desktop' => $this->get_option( 'full_screen_start_desktop', false ),
					'full_screen_start_mobile' => $this->get_option( 'full_screen_start_mobile', false ),
					'anti_selector' => $this->get_option( 'anti_selector', '.blog, .archive, .emoji, .attachment-post-image, .no-lightbox' ),
					'preloading' => $this->get_option( 'preloading', false ),
					'download_link' => $this->get_option( 'download_link', false ),
					'caption_source' => $this->get_option( 'caption_origin', 'caption' ),
					'caption_ellipsis' => $this->get_option( 'caption_ellipsis', true ),
					'exif' => array(
						'title' => $this->get_option( 'exif_title', true ),
						'caption' => $this->get_option( 'exif_caption', true ),
						'camera' => $this->get_option( 'exif_camera', true ),
						'lens' => $this->get_option( 'exif_lens', false ),
						'date' => $this->get_option( 'exif_date', false ),
						'time' => $this->get_option( 'exif_time', false ),
						'date_timezone' => $this->get_option( 'exif_date_timezone', false ),
						'shutter_speed' => $this->get_option( 'exif_shutter_speed', true ),
						'aperture' => $this->get_option( 'exif_aperture', true ),
						'focal_length' => $this->get_option( 'exif_focal_length', true ),
						'copyright' => $this->get_option( 'exif_copyright', false ),
						'author' => $this->get_option( 'exif_author', false ),
						'iso' => $this->get_option( 'exif_iso', true ),
						'keywords' => $this->get_option( 'exif_keywords', false ),
						'location' => $this->get_option( 'exif_location', false ),
						'metadata_toggle' => $this->get_option( 'metadata_toggle', false ),
						'metadata_toggle_start_hidden' => $this->get_option( 'metadata_toggle_start_hidden', false ),
					),
					'slideshow' => array(
						'enabled'  => $this->get_option( 'slideshow', false ),
						'timer'    => $this->get_option( 'slideshow_timer', 3000 ),
						'autoplay' => $this->get_option( 'slideshow_autoplay', false )
					),
					'map' => array(
						'enabled' => $this->get_option( 'map', false ),
						// 'engine' => $this->get_option( 'map_engine', 'googlemaps' ),
						// 'api_key' => $this->get_option( 'map_api_key', "" ),
						// 'style' => json_decode( $this->get_option( 'map_style', null ) )
						// 'position' => $this->get_option( 'map_position', 'bottom-right' ),
						// 'margin' => (int)$this->get_option( 'map_margin', 10 ),
						// 'size' => (int)$this->get_option( 'map_size', 70 )
					)
				)
			)
		);

		// Remove PrettyPhoto (Visual Composer's Lightbox)
		wp_enqueue_script( 'prettyphoto' );
		wp_deregister_script( 'prettyphoto' );
	}

	// Keys must match app/i18n/index.js, which holds the English fallbacks.
	function get_lightbox_i18n() {
		return array(
			'ARIA' => array(
				'ZOOM_IMAGE' => __( 'Zoom image', 'meow-lightbox' ),
			),
			'TOOLBAR' => array(
				'PREVIOUS' => __( 'Previous', 'meow-lightbox' ),
				'NEXT' => __( 'Next', 'meow-lightbox' ),
				'ACTIONS' => __( 'Actions', 'meow-lightbox' ),
				'PLAY' => __( 'Start Slideshow', 'meow-lightbox' ),
				'PAUSE' => __( 'Stop Slideshow', 'meow-lightbox' ),
				'SHOW_INFO' => __( 'Show Info', 'meow-lightbox' ),
				'HIDE_INFO' => __( 'Hide Info', 'meow-lightbox' ),
				'SHOW_IMAGE' => __( 'Show Image', 'meow-lightbox' ),
				'SHOW_ON_MAP' => __( 'Show on Map', 'meow-lightbox' ),
				'SHOW_METADATA' => __( 'Show Metadata', 'meow-lightbox' ),
				'HIDE_METADATA' => __( 'Hide Metadata', 'meow-lightbox' ),
				'DOWNLOAD' => __( 'Download', 'meow-lightbox' ),
				'CLOSE' => __( 'Close', 'meow-lightbox' ),
				'CLOSE_SHARING' => __( 'Close sharing options', 'meow-lightbox' ),
				'IMAGE_ERROR' => __( 'The image cannot be loaded', 'meow-lightbox' ),
				'IMAGE_CAPTION_AND_METADATA' => __( 'Image caption and metadata', 'meow-lightbox' ),
				'SHARE' => __( 'Share', 'meow-lightbox' ),
				'FULLSCREEN' => __( 'Fullscreen', 'meow-lightbox' ),
				'EXIT_FULLSCREEN' => __( 'Exit Fullscreen', 'meow-lightbox' ),
			),
			'EXIF' => array(
				'CAMERA_MODEL' => __( 'Camera model', 'meow-lightbox' ),
				'LENS' => __( 'Lens', 'meow-lightbox' ),
				'FOCAL_LENGTH' => __( 'Focal length', 'meow-lightbox' ),
				'SHUTTER_SPEED' => __( 'Shutter speed', 'meow-lightbox' ),
				'APERTURE' => __( 'Aperture', 'meow-lightbox' ),
				'ISO' => __( 'ISO', 'meow-lightbox' ),
				'DATE' => __( 'Date taken', 'meow-lightbox' ),
				'KEYWORDS' => __( 'Keywords', 'meow-lightbox' ),
				'COPYRIGHT' => __( 'Copyright', 'meow-lightbox' ),
				'AUTHOR' => __( 'Author', 'meow-lightbox' ),
				'LOCATION' => __( 'Location', 'meow-lightbox' ),
			),
		);
	}

	/*******************************************************************************
	 * RUNNING OPERATIONS
	 ******************************************************************************/

	function on_save_post( $post_id, $post, $update ) {
		// Check if it's an autosave or a revision
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}
		

		// $update is true if the post is being updated, false if it's a new post
		if ( $update ) {
			$url = get_permalink( $post_id );
			$this->delete_page_dynamic_cache( $url );
		}
	}

	function edit_attachment( $post_id ) {
		delete_transient( 'mwl_exif_v2_' . $post_id . '_XX' );
		delete_transient( 'mwl_exif_v2_' . $post_id . '_OO' );
		delete_transient( 'mwl_exif_v2_' . $post_id . '_XO' );
		delete_transient( 'mwl_exif_v2_' . $post_id . '_OX' );
		// Clear REST response cache for this attachment
		$this->clear_rest_cache_for_attachment( $post_id );
	}

	function reset_cache() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%_mwl_exif_%'" );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_mwl_page_dynamic_%'" );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_timeout_mwl_page_dynamic_%'" );
	}

	private function clear_rest_cache_for_attachment( $attachment_id ) {
		global $wpdb;
		// Clear page-level dynamic content caches
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_mwl_page_dynamic_%'" );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_timeout_mwl_page_dynamic_%'" );
	}

	private function get_page_dynamic_cache_key( $page_url = null ) {
		// Create a unique cache key based on the current page URL
		if ( $page_url === null ) {
			$page_url = $_SERVER['REQUEST_URI'] ?? '';
		} else {
			// In REST context, parse the URL to get just the path
			$parsed = parse_url( $page_url );
			$page_url = $parsed['path'] ?? '';
		}
		// Use MD5 hash to avoid exceeding WordPress transient name limit
		return 'mwl_page_dynamic_v2_' . md5( $page_url );
	}

	private function delete_page_dynamic_cache( $page_url = null ) {
		$cache_key = $this->get_page_dynamic_cache_key( $page_url );
		delete_transient( $cache_key );
	}

	public function get_page_dynamic_cache( $page_url = null, $apply_filters = true ) {
		if( empty( $page_url ) ) {
			$page_url = $_SERVER['REQUEST_URI'] ?? '';
		}

		if ( $this->disableCache ) {
			return null;
		}
		$cache_key = $this->get_page_dynamic_cache_key( $page_url );
		$cached = get_transient( $cache_key );
		if ( $cached !== false ) {
			$this->log( '📥 Served cached page dynamic data for: ' . $page_url );
			// The cache stores RAW data, so run the display filters on each entry.
			if ( $apply_filters && is_array( $cached ) ) {
				foreach ( $cached as $cached_id => $cached_info ) {
					$cached[$cached_id] = $this->apply_exif_filters( $cached_info, $cached_id );
				}
			}
		}
		return $cached;
	}

	public function set_page_dynamic_cache( $data, $page_url = null ) {
		if ( $this->disableCache ) {
			return;
		}
		$cache_key = $this->get_page_dynamic_cache_key( $page_url );
		set_transient( $cache_key, $data, 24 * HOUR_IN_SECONDS );
		$this->log( '💾 Cached page dynamic data for: ' . $page_url );
	}

	/*******************************************************************************
	 * HELPERS
	 ******************************************************************************/

	function is_valid_attachment_id( $id ) {
		$id = intval( $id );
		if ( !$id ) {
			return false;
		}
		return get_post_type( $id ) === 'attachment';
	}

	// Whether a visitor may see this media's details (title, caption, file URL, EXIF): the same rule as
	// WordPress' own /wp/v2/media, so images of private or draft posts stay private (reported 2026-10-25).
	function is_media_viewable( $id ) {
		if ( !$this->is_valid_attachment_id( $id ) ) {
			return false;
		}
		if ( current_user_can( 'read_post', $id ) ) {
			return true;
		}
		$parent = wp_get_post_parent_id( $id );
		return !$parent || is_post_publicly_viewable( $parent );
	}

	function get_exif_info( $id, $apply_filters = true ) {
		// Validate attachment ID first
		if ( !$this->is_valid_attachment_id( $id ) ) {
			return array(
				'success' => false,
				'message' => 'Invalid attachment ID.'
			);
		}

		// The transient should only match a certain media entry with three given options, as only those three options
		// has an influence on the process that follows
		if ( !$this->disableCache ) {
			$transient_name = 'mwl_exif_v2_' . $id . '_' . ( $this->get_option( 'map', false ) ? 'O' : 'X' ) .
				( $this->get_option( 'exif_lens', false ) ? 'O' : 'X' ) .
				( $this->get_option( 'exif_location', false ) ? 'O' : 'X' ) . ( $this->imageSize === 'srcset' ? '' : ( '_' . $this->imageSize ) );
			$info = get_transient( $transient_name );

			if ( is_array( $info ) && !empty( $info['data']['gps'] ) && $info['data']['gps'] !== 'N/A' && $this->get_option( 'map', false ) ) {
				if ($this->map !== null) {
						$this->map->lightbox_added();
					} else {
						$this->log( '❌ The pro version is not installed, but the map option is enabled.' );
					}
			}

			if ( $info ) {
				// The cache stores RAW data, so run the display filters on it (unless raw was requested).
				return $apply_filters ? $this->apply_exif_filters( $info, $id ) : $info;
			}
		}
		
		$message = null;

		$p = get_post( $id );
		if ( empty( $p ) ) {
			$message = "This attachment does not exist.";
			return array(
				'success' => false,
				'message' => $message
			);
		}

		$meta = wp_get_attachment_metadata( $id );
		if ( empty( $meta ) || $meta === false ) {
			$message = "No meta was found for this ID.";
			return array(
				'success' => false,
				'message' => $message
			);
		}

		if ( !array_key_exists( 'mime_type', $meta ) ) {
			$meta['mime_type'] = '';
		}
		$mime_type = $meta['mime_type'];

		$is_video = wp_attachment_is( 'video', $p ) || strpos( $mime_type, 'video' ) !== false;
		$is_image = wp_attachment_is_image( $p );

		if ( !$is_image && !$is_video ) {

			$message = "This attachment does not exist, is not an image, or is not a video.";
			return array(
				'success' => false,
				'message' => $message
			);
		}

		// Check for special metadata (gps, lens)
		
		if ( !array_key_exists( 'image_meta', $meta )  ) {
			$meta['image_meta'] = array();
		} 
		
		if ( !is_array( $meta['image_meta'] ) ) {
			$meta['image_meta'] = array();
		}

		$gps = array_key_exists( 'geo_coordinates', $meta['image_meta'] ) ? $meta['image_meta']['geo_coordinates'] : null;
		if ( !isset( $gps ) && $this->get_option( 'map', false ) ) {
			$gps = Meow_MWL_Exif::get_gps_data( $id, $meta );
		}

		// Only load the map scripts if we need them
		if ( !empty( $gps ) && $this->get_option( 'map', false ) ) {
			if ($this->map !== null) {
				$this->map->lightbox_added();
			} else {
				$this->log( '❌ The pro version is not installed, but the map option is enabled.' );
			}
		}


		$displayLens = $this->get_option( 'exif_lens', false );
		if ( $displayLens && !isset( $meta['image_meta']['lens'] ) ) {
			// The lens is cached in our own post meta (never in the attachment metadata), otherwise
			// the wp_update_attachment_metadata() call would let other plugins rewrite the caption
			// and the description of the media. An empty value means "read, but nothing found".
			if ( metadata_exists( 'post', $id, Meow_MWL_Exif::LENS_META_KEY ) ) {
				$meta['image_meta']['lens'] = (string) get_post_meta( $id, Meow_MWL_Exif::LENS_META_KEY, true );
			}
			else {
				$file = get_attached_file( $id );
				$pp = $file ? pathinfo( $file ) : array();
				$extension = isset( $pp['extension'] ) ? strtolower( $pp['extension'] ) : '';
				$meta['image_meta']['lens'] = "";
				if ( in_array( $extension, array( 'jpg', 'jpeg', 'tiff' ) ) ) {
					$exif = @exif_read_data( $file );
					if ( $exif && isset( $exif['UndefinedTag:0xA434'] ) )
						$meta['image_meta']['lens'] = empty( $exif['UndefinedTag:0xA434'] ) ? "" : $exif['UndefinedTag:0xA434'];
					update_post_meta( $id, Meow_MWL_Exif::LENS_META_KEY, $meta['image_meta']['lens'] );
				}
			}
		}

		// Prepare the final info variable containing the metadata
		$title = isset( $p->post_title ) ? $p->post_title : "";
		$caption =  isset( $p->post_excerpt ) ? $p->post_excerpt : "";
		$description = isset( $p->post_content ) ? $p->post_content : "";
		$alt = get_post_meta( $id, '_wp_attachment_image_alt', true );
		
		$dl = null;
		$file = null;
		$file_srcset = null;
		$file_sizes = null;

		if ( $this->imageSize === 'srcset' ) {
			$file = wp_get_attachment_url( $id );

			$file_srcset = wp_get_attachment_image_srcset( $id, 'full' );
			$file_sizes = wp_get_attachment_image_sizes( $id, 'full' );
			$dl = wp_get_attachment_image_url( $id, 'full' );

			//Remove "auto" from the file_sizes
			$file_sizes_array = explode( ', ', $file_sizes );
			$file_sizes_array = array_filter( $file_sizes_array, function( $size ) {
				return $size !== 'auto';
			} );
		
			$file_sizes = implode( ', ', $file_sizes_array );
		}
		else {
			$arr = wp_get_attachment_image_src( $id, $this->imageSize );

			$file = $arr[0];
			$dl = $arr[0];
		}

		if( empty( $dl ) ) $dl = $file;

		// Initialize metadata with an empty string if it does not exist.
		$image_meta_keys = [
			'geo_coordinates',
			'created_timestamp',
			'copyright',
			'camera',
			'lens',
			'aperture',
			'focal_length',
			'iso',
			'shutter_speed',
			'keywords',
		];
		foreach ($image_meta_keys as $image_meta_key) {
			if ( !isset( $meta['image_meta'][$image_meta_key] ) )
				$meta['image_meta'][$image_meta_key] = '';
		}

		// The way the date is calculated since November 2nd
		$date = "";
		if ( isset( $meta['image_meta']['created_timestamp'] ) && $meta['image_meta']['created_timestamp'] != 0 ) {
			$timestamp = (int) $meta['image_meta']['created_timestamp'];
			$using_timezone = $this->get_option( 'exif_date_timezone', false );
			if ( $using_timezone ) {
				$local_file = get_attached_file( $id );
				if ( $local_file && file_exists( $local_file ) ) {
					$ext = strtolower( pathinfo( $local_file, PATHINFO_EXTENSION ) );
					if ( in_array( $ext, array( 'jpg', 'jpeg', 'tiff' ) ) ) {
						$exif = @exif_read_data( $local_file );
						if ( $exif && isset( $exif['UndefinedTag:0x9010'] ) ) {
							$offset = $exif['UndefinedTag:0x9010'];
							$sign = substr( $offset, 0, 1 );
							$parts = explode( ':', substr( $offset, 1 ) );
							if ( count( $parts ) === 2 ) {
								$seconds = (int)$parts[0] * 3600 + (int)$parts[1] * 60;
								if ( $sign === '+' ) {
									$timestamp += $seconds;
								} else if ( $sign === '-' ) {
									$timestamp -= $seconds;
								}
							}
						}
					}
				}
			}

			// Build date format based on enabled options
			$show_date = $this->get_option( 'exif_date', false );
			$show_time = $this->get_option( 'exif_time', false );
			$date_parts = array();
			if ( $show_date ) {
				$date_parts[] = get_option( 'date_format' );
			}
			if ( $show_time ) {
				$date_parts[] = get_option( 'time_format' );
			}
			$date_format = implode( ' - ', $date_parts );
			// date_i18n, not date(): month and day names follow the site language (wp.org report,
			// 12-2026). It formats the EXIF time as is, without wp_date()'s timezone shift.
			$date = $date_format ? date_i18n( $date_format, $timestamp ) : '';
		}

		// Check if the Meow_MWL_Filters filters exist - Try with mwl_img_focal_length
		if ( !has_filter( 'mwl_img_focal_length' ) ){
			$filters = new Meow_MWL_Filters();
		}

		// Prepare the download link and the file based on the big image option
		$big_image = $this->get_option( 'wordpress_big_image', false );
		if ( $big_image && function_exists( 'wp_get_original_image_url' ) ) {
			$dl = wp_get_original_image_url( $id );
			$file = wp_get_original_image_url( $id );
		}


		// Remove the camera from the lens if it is there, so it doesn't show twice
		$camera = $meta['image_meta']['camera'];
		$lense  = $displayLens ? $meta['image_meta']['lens'] : '';
		$lense  = str_replace( $camera, '', $lense );

		$location = $this->get_option( 'exif_location', false ) ? Meow_MWL_Exif::get_location( $id, $meta ) : '';

		$keywords = $meta['image_meta']['keywords'];
		$keywords = is_array( $keywords ) ? implode( ', ', $keywords ) : $keywords;

		$author = get_post_field( 'post_author', $id );
		$author = get_the_author_meta( 'display_name', $author );
		$author = !empty( $author ) ? $author : 'Unknown Author';

		$copyright = $meta['image_meta']['copyright'];
		$copyright = str_replace( ['©', '@'], '', $copyright );
		$copyright = trim( $copyright );

		$info = array(
			'success' => true,
			'file' => $file,
			'file_srcset' => $file_srcset,
			'file_sizes' => $file_sizes,
			'dimension' => array( 
				'width' => isset($meta['width']) ? $meta['width'] : null, 
				'height' => isset($meta['height']) ? $meta['height'] : null 
			),
			'download_link' => $dl,
			'data' => array(
				'id' => (int)$id,
				'title' => $title,
				'caption' => $caption,
				'description' => $description,
				'alt_text' => $alt,
				'gps' => $meta['image_meta']['geo_coordinates'],
				'copyright' => $copyright,
				'author' => $author,
				'camera' => $camera,
				'date' => $date,
				'lens' => $lense,
				'aperture' => $meta['image_meta']['aperture'],
				'focal_length' => $meta['image_meta']['focal_length'],
				'iso' => $meta['image_meta']['iso'],
				'shutter_speed' => $meta['image_meta']['shutter_speed'],
				'keywords' => $keywords,
				'location' => $location,
			)
		);

		// Cache the RAW (unfiltered) info so the display filters always run on every request.
		if ( !$this->disableCache ) {
			set_transient( $transient_name, $info, 3 * MONTH_IN_SECONDS );
		}

		return $apply_filters ? $this->apply_exif_filters( $info, $id, $meta ) : $info;
	}

	function apply_exif_filters( $info, $id, $meta = null ) {
		if ( !is_array( $info ) || empty( $info['success'] ) || !isset( $info['data'] ) ) {
			return $info;
		}

		// Make sure the default filters are registered.
		if ( !has_filter( 'mwl_img_focal_length' ) ) {
			new Meow_MWL_Filters();
		}

		if ( $meta === null ) {
			$meta = wp_get_attachment_metadata( $id );
		}

		$info['download_link'] = apply_filters( 'mwl_download_link', $info['download_link'], $id, $meta );

		$data = $info['data'];
		$data['title'] = apply_filters( 'mwl_img_title', $data['title'], $id, $meta );
		$data['caption'] = apply_filters( 'mwl_img_caption', $data['caption'], $id, $meta );
		$data['description'] = apply_filters( 'mwl_img_description', $data['description'], $id, $meta );
		$data['alt_text'] = apply_filters( 'mwl_img_alt_text', $data['alt_text'], $id, $meta );
		$data['gps'] = apply_filters( 'mwl_img_gps', $data['gps'], $id, $meta );
		$data['copyright'] = apply_filters( 'mwl_img_copyright', $data['copyright'], $id, $meta );
		$data['author'] = apply_filters( 'mwl_img_author', $data['author'], $id, $meta );
		$data['camera'] = apply_filters( 'mwl_img_camera', $data['camera'], $id, $meta );
		$data['date'] = apply_filters( 'mwl_img_date', $data['date'], $id, $meta );
		$data['lens'] = apply_filters( 'mwl_img_lens', $data['lens'], $id, $meta );
		$data['aperture'] = apply_filters( 'mwl_img_aperture', $data['aperture'], $id, $meta );
		$data['focal_length'] = apply_filters( 'mwl_img_focal_length', $data['focal_length'], $id, $meta );
		$data['iso'] = apply_filters( 'mwl_img_iso', $data['iso'], $id, $meta );
		$data['shutter_speed'] = apply_filters( 'mwl_img_shutter_speed', $data['shutter_speed'], $id, $meta );
		$data['keywords'] = apply_filters( 'mwl_img_keywords', $data['keywords'], $id, $meta );
		$data['location'] = apply_filters( 'mwl_img_location', isset( $data['location'] ) ? $data['location'] : '', $id, $meta );
		$info['data'] = $data;

		return $info;
	}

	static function installed() {
		return true;
	}

	/******************************************************************************
		FUNCTIONS TO CLEAN AND GET THE MEDIA IDS FROM ATTACHMENT URLS
	******************************************************************************/

	// Clean the path from the domain and common folders
	// Originally written for the WP Retina 2x plugin
	function get_pathinfo_from_image_src( $image_src ) {
		$uploads = wp_upload_dir();
		$uploads_url = trailingslashit( $uploads['baseurl'] );
		if ( strpos( $image_src, $uploads_url ) === 0 )
			return ltrim( substr( $image_src, strlen( $uploads_url ) ), '/');
		else if ( strpos( $image_src, wp_make_link_relative( $uploads_url ) ) === 0 )
			return ltrim( substr( $image_src, strlen( wp_make_link_relative( $uploads_url ) ) ), '/');
		$img_info = parse_url( $image_src );
		return ltrim( $img_info['path'], '/' );
	}

	private function resolve_from_database( $url ) {
		global $wpdb;
		$pattern = '/[_-]\d+x\d+(?=\.[a-z]{3,4}$)/';
		$url = preg_replace( $pattern, '', $url );
		$url = $this->get_pathinfo_from_image_src( $url );
		$query = $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE guid LIKE '%s'", '%' . $url . '%' );
		$attachment = $wpdb->get_col( $query );
		return empty( $attachment ) ? null : $attachment[0];
	}

	private function convert_cdn( $url ) {
		$cdn_static_url = $this->get_option( 'cdn_support_dest', false );
		if( $cdn_static_url ) {
			$upload_folder = $this->get_option( 'cdn_support_src', '' );
			if ( empty( $upload_folder ) ) {
				$upload_folder = wp_upload_dir()['baseurl'];
			}
			$cdn_static_url = rtrim( $cdn_static_url, '/' );
			$upload_folder = rtrim( $upload_folder, '/' );

			$cdn_url = str_replace( $cdn_static_url, $upload_folder, $url );
			if ( filter_var( $cdn_url, FILTER_VALIDATE_URL ) ) {
				$url = $cdn_url;
			}else{
				$this->log( '❌ The CDN URL is not valid: ' . $cdn_url );
			}
		}
		return $url;
	}


	function resolve_image_id( $url ) {
		$url = $this->convert_cdn( $url );	
		return $this->resolve_from_database( $url );	
	}

	/**
	 * Resolve image ID from image data (id and/or url).
	 * Tries multiple strategies: direct ID, cleaned URL, original URL, and database resolve.
	 * 
	 * @param array $image Array with 'id' and/or 'url' keys.
	 * @return int|null The attachment ID or null if not found.
	 */
	function resolve_image_id_from_data( $image ) {
		// Try by direct ID first
		$id = isset( $image['id'] ) ? intval( $image['id'] ) : 0;
		if ( $this->is_valid_attachment_id( $id ) ) {
			return $id;
		}

		if ( empty( $image['url'] ) ) {
			return null;
		}

		// Try by cleaned URL (removing size suffixes)
		$pattern = '/[_-]\d+x\d+(?=\.[a-z]{3,4}$)/';
		$clean_url = preg_replace( $pattern, '', $image['url'] );
		
		$id = attachment_url_to_postid( $clean_url );
		if ( $this->is_valid_attachment_id( $id ) ) {
			return $id;
		}

		// Try by original attachment URL
		$id = attachment_url_to_postid( $image['url'] );
		if ( $this->is_valid_attachment_id( $id ) ) {
			return $id;
		}

		// Try by resolving (handles thumbnails and CDN URLs)
		$id = $this->resolve_image_id( $image['url'] );
		if ( $this->is_valid_attachment_id( $id ) ) {
			return $id;
		}

		return null;
	}

	/******************************************************************************
		GENERATING PAGE PROCESS
	******************************************************************************/

	// When we are lucky (within a gallery), we can do this nicely, no need of the ob
	function wp_get_attachment_image_attributes( $attr, $attachment ) {
		$id = $attachment->ID;
		if ( !strpos( $attr['class'], 'wp-image-' . $id ) ) {
			$attr['class'] .= ' wp-image-' . $id;
		}
		if ( empty( $attr['data-mwl-img-id'] ) ) {
			if ( !in_array( $id, $this->images ) ) {
				array_push( $this->images, $id );
			}
			$attr['data-mwl-img-id'] = $id;
		}
		return $attr;
	}

	function lightbox_ignore_element( $html ) {
		// Retrieve the anti-selectors and trim off any leading dots.
		$anti_selectors = $this->get_option( 'anti_selector', '.blog, .archive, .emoji, .attachment-post-image, .no-lightbox' );

		if ( empty( $anti_selectors ) ) {
			return;
		}

		$anti_selectors = str_replace( '.', '', $anti_selectors );
		$anti_selectors = explode( ',', $anti_selectors );
		$anti_selectors = array_map( 'trim', $anti_selectors );

		if ( empty( $anti_selectors ) ) {
			return;
		}

		// Build selector to find img and video elements within anti-selector containers or with anti-selector classes
		$selectors = [];
		foreach ( $anti_selectors as $anti_selector ) {
			$selectors[] = ".$anti_selector img";
			$selectors[] = ".$anti_selector video";

			$selectors[] = "img.$anti_selector";
			$selectors[] = "video.$anti_selector";
		}
		$selector_string = implode( ', ', $selectors );
		$elements = $html->find( $selector_string );

		foreach ( $elements as $element ) {
			// Get the classes from the element.
			if ( $this->engine === 'HtmlDomParser' ) {
				$element->{'data-mwl-ignored'} = 'true';
			} else {
				$element->attr( 'data-mwl-ignored', 'true' );
			}
		}
	}

	/**
	 * 	* How it works:
	 * 	The images needs to have the data-mwl-img-id attribute so we can link them to the mwl_data.
	 * 	This will also make sure we get the EXIF for the detected IDs ( to write the mwl_data ).
	 * 
	 *  The goal here is to find the media ID from the DOM element.
	 *      We first check if the element has a class with the ID.
	 * 	    Then we check if the element has an attribute with the ID. ( This can be done by other plugins, so we can add these attributes in $this->image_attributes )
 	 * 	    If not, we try to resolve the ID from the URL ( aggressive_resolve option ).

	 * Once we have the ID we can write data-mwl-img-id in the element. Then in the front we can link the element to the mwl_data.
	 * 
	 * @param $element
	 * @return array|null The attribute to add and its value.
	 * 
	 */
	private function lightboxify_element( $element ) {
		$mediaId = null;
		$classes = '';

		// Get the classes from the element.
		if ( $this->engine === 'HtmlDomParser' ) {
			$classes = $element->class;
			$isIgnored = $element->{'data-mwl-ignored'};
		} else {
			$classes = $element->attr( 'class' );
			$isIgnored = $element->attr( 'data-mwl-ignored' );
		}

		// Skip if element was marked as ignored by lightbox_ignore_element
		if ( $isIgnored ) {
			return null;
		}
	
		// Check for a WordPress media ID in the classes.
		if ( is_string( $classes ) ) {

			if ( preg_match( '/wp-image-([0-9]{1,10})/i', $classes, $matches ) ) {
				$mediaId = $matches[1];
			}
			// Added check for video class ( we add this through the Meow Gallery plugin )
			elseif ( preg_match( '/wp-video-([0-9]{1,10})/i', $classes, $matches ) ) {
				$mediaId = $matches[1];
			}
		}
	
		// If no mediaId was found via classes, resolve it from the element’s URL.
		if ( !$mediaId ) {
			$src = null;
			$mglSrc = null;
			$url = null;
			$tag = '';
	
			// Get the tag name and the src attributes based on the parsing engine.
			if ( $this->engine === 'HtmlDomParser' ) {
				$tag = $element->tag;
				$src = $element->src;
				$mglSrc = $element->{'mgl-src'};
			} else if ( $this->engine === 'DiDom' ) {
				$tag = $element->tagName();
				$src = $element->attr('src');
				$mglSrc = $element->attr('mgl-src');
			}
	
			// For video elements, if the src attribute is empty, check for a <source> tag.
			if ( $tag === 'video' && empty( $src ) ) {
				$sourceElements = $element->find('source');
				if ( !empty( $sourceElements) ) {
					if ( $this->engine === 'HtmlDomParser' ) {
						$src = $sourceElements[0]->src;
					} else {
						$src = $sourceElements[0]->attr('src');
					}
				}
			}
	
			// Decide which URL to use.
			if ( $this->isInfinite ) {
				$url = $mglSrc;
			}
			if ( empty( $url ) ) {
				$url = $src;
			}
	
			// If a URL was found, try to resolve a media ID.
			if ( !empty( $url ) ) {
				if ( $this->get_option( 'agressive_resolve' ) ) {
					// This is the same for both images and videos.
					$mediaId = $this->resolve_image_id( $url );

				} else {
					$filename = basename( $url );
					$this->log( '⚠️ No media ID could be found for ' . $filename . '. Enable the Agressive Resolve to force the ID detection.' );
				}
			}
		}
	
		// If still no mediaId, try to extract it from other element attributes.
		if ( !$mediaId ) {
			$attributes = apply_filters( 'mwl_image_attributes', $this->image_attributes );
			foreach ( $attributes as $attribute ) {
				if ( $this->engine === 'HtmlDomParser' ) {
					$mediaId = $element->{$attribute};
				} else {
					$mediaId = $element->attr( $attribute );
				}
				if ( $mediaId ) {
					break;
				}
			}
		}
	
		if ( !$mediaId ) {
			return null;
		}

		// Add the mediaId to the images array
		if ( !in_array( $mediaId, $this->images ) ) {
			array_push( $this->images, $mediaId );
		}

		$attribute = isset( $tag ) && $tag === 'video' ? 'data-mwl-video-id' : 'data-mwl-img-id';
		return array( $attribute, (string) $mediaId );
	}

	function lightboxify_component( $html ) {

		$component_sources = array(
			array(
				'selector'       => '[data-gallery-options]',
				'data_attribute' => 'data-gallery-options',
				'ids_key'        => 'image_ids',
			),
		);
		
		// Allow other plugins to add their own component sources
		$component_sources = apply_filters( 'mwl_component_sources', $component_sources );
		
		foreach ( $component_sources as $source ) {
			$selector       = $source['selector'] ?? '';
			$data_attribute = $source['data_attribute'] ?? '';
			$ids_key        = $source['ids_key'] ?? '';
			
			if ( empty( $selector ) || empty( $data_attribute ) || empty( $ids_key ) ) {
				continue;
			}
			
			$components = $html->find( $selector );
			
			if ( empty( $components ) ) {
				continue;
			}
			
			$this->log( '🟢 Found ' . count( $components ) . ' gallery component(s) matching: ' . $selector );
			
			foreach ( $components as $component ) {
				$options = null;
				
				if ( $this->engine === 'HtmlDomParser' ) {
					$options = $component->{$data_attribute};
				} else {
					$options = $component->attr( $data_attribute );
				}
				
				if ( empty( $options ) ) {
					continue;
				}
				
				$options = html_entity_decode( $options, ENT_QUOTES, 'UTF-8' );
				
				// Decode the JSON options
				$decoded = json_decode( $options, true );
				
				if ( json_last_error() !== JSON_ERROR_NONE ) {
					$this->log( '⚠️ Failed to parse ' . $data_attribute . ' JSON: ' . json_last_error_msg() );
					continue;
				}
				
				// Extract image IDs using the configured key
				if ( isset( $decoded[$ids_key] ) && is_array( $decoded[$ids_key] ) ) {
					foreach ( $decoded[$ids_key] as $imageId ) {
						$imageId = (int) $imageId;
						if ( $imageId > 0 && !in_array( $imageId, $this->images ) ) {
							array_push( $this->images, $imageId );
						}
					}
					$this->log( '🟢 Extracted ' . count( $decoded[$ids_key] ) . ' image ID(s) from component (' . $ids_key . ').' );
				}
			}
		}
	}

	function lightboxify( $buffer ) {
		if ( !isset( $buffer ) || trim( $buffer ) === '' ) {
			return $buffer;
		}

		// OB mode is disabled
		if ( $this->renderingMode === 'replace' ) {
			return $this->lightboxify_replace( $buffer );
		}

		// OB mode is enabled
		if ( $this->renderingMode === 'rewrite' ) {
			return $this->lightboxify_rewrite( $buffer );
		}

		throw new Exception( 'Invalid rendering mode: ' . $this->renderingMode );
	}

	/**
	 * Add the media IDs to the images and videos of the buffer.
	 *
	 * The DOM is only read, to know which elements match the selectors. The attributes are then added
	 * in place, in the original HTML. Never go back to:
	 * - replacing the text of an element with str_replace(): the same text inside another attribute (a
	 *   title, for instance) was modified too, and the added quotes closed it: stored XSS (2026-12).
	 * - printing the DOM: DiDom turns the accents inside scripts into entities, which breaks JSON-LD.
	 */
	private function lightboxify_tags( $buffer ) {
		// Before WordPress 6.2, the HTML is simply left as it is.
		if ( !class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $buffer;
		}

		// Number the elements, to find them again in the original HTML.
		$index = 0;
		$tags = new WP_HTML_Tag_Processor( $buffer );
		while ( $tags->next_tag() ) {
			if ( in_array( $tags->get_tag(), array( 'IMG', 'VIDEO' ), true ) ) {
				$tags->set_attribute( 'data-mwl-index', (string) $index++ );
			}
		}

		$html = $this->init_parser( $tags->get_updated_html() );
		if ( !$html ) {
			return $buffer;
		}

		$this->lightbox_ignore_element( $html );
		$this->lightboxify_component( $html );

		$found = array();
		foreach ( $this->get_selectors() as $selector ) {
			$elements = $html->find( "$selector img, img$selector, $selector video, video$selector" );
			$this->log_elements_found( $selector, $elements );

			foreach ( $elements as $element ) {
				$index = $this->engine === 'HtmlDomParser' ? $element->{'data-mwl-index'} : $element->attr( 'data-mwl-index' );
				if ( !is_string( $index ) || isset( $found[$index] ) ) {
					continue;
				}
				$attribute = $this->lightboxify_element( $element );
				if ( $attribute ) {
					$found[$index] = $attribute;
				}
			}
		}

		if ( empty( $found ) ) {
			return $buffer;
		}

		$index = 0;
		$tags = new WP_HTML_Tag_Processor( $buffer );
		while ( $tags->next_tag() ) {
			if ( in_array( $tags->get_tag(), array( 'IMG', 'VIDEO' ), true ) ) {
				if ( isset( $found[$index] ) ) {
					$tags->set_attribute( $found[$index][0], $found[$index][1] );
				}
				$index++;
			}
		}
		return $tags->get_updated_html();
	}

	/**
	 * Standard mode: the content of a post. The mwl_data is written in the footer.
	 */
	function lightboxify_replace( $buffer ) {
		return $this->lightboxify_tags( $buffer );
	}

	/**
	 * Output Buffering (OB) mode: the whole page, with the mwl_data.
	 */
	function lightboxify_rewrite( $buffer ) {
		// Ensure that the current buffer is post content with a HTML structure before we attempt anything.
		// This might just be a REST API response or something else that we don't want to mess with.
		if ( strpos( $buffer, '<html' ) === false || strpos( $buffer, '<body' ) === false ) {
			$this->log( '⚠️ The buffer does not contain a full HTML structure. Skipping lightboxification.' );
			return $buffer;
		}

		$html = $this->lightboxify_tags( $buffer );
		if ( $html === $buffer ) {
			return $buffer;
		}

		// Inject the mwl_data script before the closing </body> tag
		$mwlData = $this->write_mwl_data( true );
		$position = strripos( $html, '</body>' );
		if ( $position === false ) {
			$this->log( '⚠️ No </body> tag found in the buffer. Unable to inject mwl_data.' );
			return $html . $mwlData;
		}
		return substr_replace( $html, (string) $mwlData, $position, 0 );
	}

	/**
	 * Initialize the HTML parser based on the configured engine.
	 */
	private function init_parser( $buffer ) {
		$html = null;
		$this->engine = $this->parsingEngine;

		if ( $this->engine === 'HtmlDomParser' ) {
			$parser = new HtmlDomParser();
			$charset = defined( 'DEFAULT_TARGET_CHARSET' ) ? DEFAULT_TARGET_CHARSET : 'UTF-8';
			$html = $parser->str_get_html( $buffer, true, true, $charset, false );
		}

		if ( !$html ) {
			$this->log( '⚠️ HtmlDomParser wasn\'t used. Trying DiDom.' );
			// It refuses the pages over 600 KB. The elements are then DiDom ones, so the rest must know it.
			$this->engine = 'DiDom';
			$html = new Document();
			if ( defined( 'LIBXML_HTML_NOIMPLIED' ) && defined( 'LIBXML_HTML_NODEFDTD' ) ) {
				$html->loadHtml( $buffer, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
			} else {
				$html->loadHtml( $buffer, 0 );
			}
		}

		if ( !$html ) {
			$this->log( '🪲 the DOM is empty.' );
			return null;
		}

		return $html;
	}

	/**
	 * Get the CSS selectors for finding lightbox elements.
	 */
	private function get_selectors() {
		$selectors = $this->get_option( 'selector', '.entry-content, .gallery, .mgl-root, .wp-block-gallery, .wp-block-image' );
		$selectors = explode( ',', $selectors );
		$selectors = array_map( 'trim', $selectors );

		if ( empty( $selectors ) ) {
			$this->log( '🪲 No classes were found in the selector.' );
		}

		return $selectors;
	}

	/**
	 * Log the number of elements found for a selector.
	 */
	private function log_elements_found( $selector, $elements ) {
		if ( empty( $elements ) ) {
			$this->log( '🪲 No elements were found in the selector for the class: ' . $selector );
		} else {
			$this->log( '🟢 ' . count( $elements ) . ' elements were found in the selector for the class: ' . $selector );
		}
	}

	public function meow_gallery_created( $atts, $image_ids, $layout ) {
		// foreach ( $image_ids as $image_id ) {
		// 	$image_id = (int)$image_id;
		// 	if ( !in_array( $image_id, $this->images ) ) {
		// 		array_push( $this->images, $image_id );
		// 	}
		// }
	}

	public function mgl_force_rewrite_mwl_data( $images_ids ) {
		$images_ids = array_map( 'intval', $images_ids );
		$this->images = array_merge( $this->images, $images_ids );

		return $this->get_mwl_data();
	}

	function get_mwl_data() {
		$images_info = [];	
		foreach ( $this->images as $image ) {
			$info = $this->get_exif_info( $image );
			// Only include successful responses
			if ( isset( $info['success'] ) && $info['success'] === true ) {
				$images_info[$image] = $info;
			}
		}
		return $images_info;
	}

	function write_mwl_data( $returnOnly = false ) {
		$has_dynamic_cache = false;
		$images_info = [];
		
		if ( !empty( $this->images ) ) {
			$images_info = $this->get_mwl_data();
		}
		
		// Check if we have cached dynamic content for this page
		$dynamic_cache = $this->get_page_dynamic_cache();
		if ( $dynamic_cache !== null && $dynamic_cache !== false ) {
			$this->log( '✅ Using cached page dynamic data' );
			// Merge dynamic cache with static images
			$images_info = array_replace( $images_info, $dynamic_cache );
			$has_dynamic_cache = true;
		}
		
		if ( !empty( $images_info ) ) {
			// Build URL → ID index for fast JS lookups
			$url_index = [];
			foreach ( $images_info as $id => $info ) {
				if ( isset( $info['file'] ) && !empty( $info['file'] ) ) {
					$url_index[$info['file']] = $id;
				}
				// Include the rendered URLs recorded from previous dynamic fetches, so the
				// frontend can resolve these images locally without triggering a REST call.
				if ( isset( $info['requested_urls'] ) && is_array( $info['requested_urls'] ) ) {
					foreach ( $info['requested_urls'] as $requested_url ) {
						if ( !empty( $requested_url ) ) {
							$url_index[$requested_url] = $id;
						}
					}
				}
			}

			$html = '<script type="application/javascript" id="mwl-data-script">' . PHP_EOL;
			$html .= 'var mwl_data = ' . json_encode( $images_info ) . ';' . PHP_EOL;
			$html .= 'var mwl_url_index = ' . json_encode( $url_index ) . ';' . PHP_EOL;
			// Add flag to indicate if we have complete cached dynamic data
			$html .= 'var mwl_data_has_dynamic_cache = ' . ( $has_dynamic_cache ? 'true' : 'false' ) . ';' . PHP_EOL;
			$html .= '</script>' . PHP_EOL;
			if ( $returnOnly ) {
				return $html;
			}
			echo $html;
		}
	}




	function wp_footer() {
		$this->write_mwl_data();
	}

	/******************************************************************************
		OB MODE
	******************************************************************************/

	function start_ob() {
		ob_start( array( $this, "lightboxify" ) );
	}

	function end_ob() {
		if ( ob_get_level() > 0 ) {
			@ob_end_flush();
		}
	}

	/******************************************************************************
		Options
	******************************************************************************/

	function get_option( $option_name, $default = null ) {
		$options = $this->get_all_options();
		return $options[ $option_name ] ?? $default;
	}

	function reset_options() {
		delete_option( $this->option_name );
	}

	function list_options() {
		return array(
			'backdrop_opacity' => 85,
			'theme' => 'dark-glass',
			'flat_orientation' => 'below',
			'download_link' => false,
			'image_size' => 'srcset',
			'deep_linking' => false,
			'deep_linking_slug' => 'mwl',
			'low_res_placeholder' => false,
			'wordpress_big_image' => false,
			'agressive_resolve' => false,
			'cdn_support_src' => '',
			'cdn_support_dest' => '',
			'slideshow' => false,
			'slideshow_timer' => 3000,
			'slideshow_autoplay' => false,
			'map' => false,
			'exif_title' => true,
			'exif_caption' => true,
			'exif_camera' => true,
			'exif_lens' => true,
			'exif_shutter_speed' => true,
			'exif_aperture' => true,
			'exif_focal_length' => true,
			'exif_copyright' => false,
			'exif_author' => false,
			'exif_iso' => true,
			'exif_date' => false,
			'exif_time' => false,
			'exif_date_timezone' => false,
			'exif_keywords' => false,
			'exif_location' => false,
			'metadata_toggle' => false,
			'metadata_toggle_start_hidden' => false,
			'caption_origin' => 'caption',
			'caption_ellipsis' => true,
			'magnification' => true,
			'full_screen' => false,
			'full_screen_start_desktop' => false,
			'full_screen_start_mobile' => false,
			
			'social_sharing' => false,
			'social_sharing_facebook' => true,
			'social_sharing_twitter' => true,
			'social_sharing_pinterest' => true,

			'separate_galleries' => false,
			'disable_arrows_on_mobile' => false,
			'animation_toggle' => 'none',
			'animation_speed' => 'normal',
			'use_output_buffering' => false,
			'rendering_delay' => 300,
			'skip_dynamic_fetch' => false,
			'debug_logs' => false,
			'js_logs' => false,
			'parsing_engine' => 'HtmlDomParser',
			'selector_ahead' => false,
			'selector' => '.entry-content, .gallery, .mgl-root, .wp-block-gallery,  .wp-block-image',
			'anti_selector' => '.blog, .archive, .emoji, .attachment-post-image, .no-lightbox',
			// Only used when the option is absent (fresh installs): Google Maps errors without a token.
			'map_engine' => 'openstreetmap',
			'googlemaps_token' => '',
			'googlemaps_style' => '[]',
			'googlemaps_map_type' => 'satellite',
			'mapbox_token' => '',
			'mapbox_style' => '{"username":"", "style_id":""}',
			'maptiler_token' => '',
			'disable_cache' => '',
			'map_zoom_level' => 12,
			'engine' => 'photoswipe',
		);
	}

	function get_all_options() {
		$options = get_option( $this->option_name, null );
		$options = $this->check_options( $options );
		return $options;
	}

	// Upgrade from the old way of storing options to the new way.
	function check_options( $options = [] ) {
		$plugin_options = $this->list_options();
		$options = empty( $options ) ? [] : $options;
		$hasChanges = false;

		// Migration logic for theme
		if ( isset( $options['glass_theme'] ) ) {
			if ( !isset( $options['theme'] ) ) {
				if ( $options['glass_theme'] === 'light' ) {
					$options['theme'] = 'light-glass';
				} else {
					$options['theme'] = 'dark-glass';
				}
			}
			unset( $options['glass_theme'] );
			unset( $options['backdrop_theme'] );
			$hasChanges = true;
		}

		foreach ( $plugin_options as $option => $default ) {
			// The option already exists
			if ( isset( $options[$option] ) ) {
				continue;
			}
			// The option does not exist, so we need to add it.
			// Let's use the old value if any, or the default value.
			$options[$option] = get_option( 'mwl_' . $option, $default );
			delete_option( 'mwl_' . $option );
			$hasChanges = true;
		}
		if ( $hasChanges ) {
			update_option( $this->option_name , $options );
		}
		return $options;
	}

	function update_options( $options ) {
		if ( !update_option( $this->option_name, $options, false ) ) {
			return false;
		}
		$options = $this->sanitize_options();
		return $options;
	}


	// Validate and keep the options clean and logical.
	function sanitize_options() {
		$options = $this->get_all_options();
		// something to do
		return $options;
	}

	function get_logs() {
		$log_file_path = $this->get_logs_path();

		if ( !file_exists( $log_file_path ) ) {
			return "Empty log file.";
		}

		$content = file_get_contents( $log_file_path );
		$lines = explode( "\n", $content );
		$lines = array_filter( $lines );
		$lines = array_reverse( $lines );
		$content = implode( "\n", $lines );
		return $content;
	}

	function clear_logs() {
		$logPath = $this->get_logs_path();
		if ( file_exists( $logPath ) ) {
			unlink( $logPath );
		}

		$options = $this->get_all_options();
		$options['logs_path'] = null;
		$this->update_options( $options );
	}

	function get_logs_path() {
		$uploads_dir = wp_upload_dir();
		$uploads_dir_path = trailingslashit( $uploads_dir['basedir'] );

		$path = $this->get_option( 'logs_path' );

		if ( $path && file_exists( $path ) ) {
			// make sure the path is legal (within the uploads directory with the MWL_PREFIX and log extension)
			if ( strpos( $path, $uploads_dir_path ) !== 0 || strpos( $path, MWL_PREFIX ) === false || substr( $path, -4 ) !== '.log' ) {
				$path = null;
			} else {
				return $path;
			}
		}

		if ( !$path ) {
			$path = $uploads_dir_path . MWL_PREFIX . "_" . $this->random_ascii_chars() . ".log";
			if ( !file_exists( $path ) ) {
				touch( $path );
			}
			$options = $this->get_all_options();
			$options['logs_path'] = $path;
			$this->update_options( $options );
		}

		return $path;
	}

	function log( $data = null ) {
		if ( !$this->get_option( 'debug_logs', false ) ) { return false; }
		$log_file_path = $this->get_logs_path();
		$fh = @fopen( $log_file_path, 'a' );
		if ( !$fh ) { return false; }
		$date = date( "Y-m-d H:i:s" );
		if ( is_null( $data ) ) {
			fwrite( $fh, "\n" );
		}
		else {
			fwrite( $fh, "$date: {$data}\n" );
			//error_log( "[MEOW LIGHTBOX] $data" );
		}
		fclose( $fh );
		return true;
	}

	private function random_ascii_chars( $length = 8 ) {
		$characters = array_merge( range( 'A', 'Z' ), range( 'a', 'z' ), range( '0', '9' ) );
		$characters_length = count( $characters );
		$random_string = '';

		for ($i = 0; $i < $length; $i++) {
			$random_string .= $characters[rand(0, $characters_length - 1)];
		}

		return $random_string;
	}

}

?>