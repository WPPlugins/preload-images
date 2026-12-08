<?php
/**
 * Plugin Name:       Preload Images
 * Plugin URI:        https://wordpress.org/plugins/preload-images/
 * Description:       Preload or prefetch images (globally or per post) for a faster page loading experience.
 * Version:           1.3.0
 * Requires at least: 6.1
 * Requires PHP:      7.4
 * Author:            ravipatel
 * Author URI:        https://profiles.wordpress.org/ravipatel/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       preload-images
 *
 * @package PreloadImages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PRELOAD_IMAGES_VERSION', '1.3.0' );

/**
 * Main plugin class.
 */
final class Preload_Images {

	const OPTION   = 'preload_images_option_name';
	const META_KEY = 'preload_image_urls';
	const NONCE    = 'sections_images_urls_nonce';
	const PAGE     = 'preload-images';

	/**
	 * Allowed preload methods.
	 *
	 * @var string[]
	 */
	const METHODS = array( 'js', 'preload', 'prefetch' );

	/**
	 * Hook everything up.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_admin_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		// Late priority so custom post types registered on init already exist.
		add_action( 'init', array( __CLASS__, 'register_meta' ), 99 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_upgrade' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue_editor_assets' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'save_post', array( __CLASS__, 'save_meta_box' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'action_links' ) );

		// Front end output.
		add_filter( 'wp_preload_resources', array( __CLASS__, 'filter_preload_resources' ) );
		add_filter( 'wp_resource_hints', array( __CLASS__, 'filter_resource_hints' ), 10, 2 );
		add_action( 'wp_footer', array( __CLASS__, 'print_js_preloader' ), 100 );
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Get plugin options merged with defaults.
	 *
	 * @return array
	 */
	public static function get_options() {
		$options = get_option( self::OPTION, array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}

		// Default to the legacy JS method so existing sites keep the same behaviour.
		return wp_parse_args(
			$options,
			array(
				'image_urls_0' => '',
				'cpt_list'     => array(),
				'method'       => 'js',
			)
		);
	}

	/**
	 * Turn a "one URL per line" string into a clean array of URLs.
	 *
	 * Older versions stored values run through esc_textarea(), so entities
	 * like &amp; are decoded first.
	 *
	 * @param string $text Raw text.
	 * @return string[]
	 */
	public static function parse_urls( $text ) {
		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			return array();
		}

		$lines = preg_split( '/\r\n|\r|\n/', wp_specialchars_decode( $text, ENT_QUOTES ) );
		$urls  = array();

		foreach ( $lines as $line ) {
			$line = trim( $line );

			// Only absolute http(s) URLs, protocol-relative or root-relative paths.
			if ( ! preg_match( '#^(https?:)?//|^/#i', $line ) ) {
				continue;
			}

			$url = esc_url_raw( $line, array( 'http', 'https' ) );
			if ( '' !== $url ) {
				$urls[] = $url;
			}
		}

		return array_values( array_unique( $urls ) );
	}

	/**
	 * Sanitize a textarea of URLs back to a newline separated string.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	public static function sanitize_url_list( $text ) {
		return implode( "\n", self::parse_urls( $text ) );
	}

	/**
	 * Image URLs that should be loaded on the current front-end request.
	 *
	 * @return string[]
	 */
	public static function get_current_urls() {
		static $urls = null;

		if ( null !== $urls ) {
			return $urls;
		}

		$options = self::get_options();
		$urls    = self::parse_urls( $options['image_urls_0'] );

		$post_id = 0;
		if ( is_singular() ) {
			$post_id = get_queried_object_id();
		} elseif ( is_home() && ! is_front_page() ) {
			$post_id = (int) get_option( 'page_for_posts' );
		}

		// Per-post images of a password-protected post stay hidden until the password is entered.
		if ( $post_id && ! post_password_required( $post_id ) && in_array( get_post_type( $post_id ), (array) $options['cpt_list'], true ) ) {
			$urls = array_merge( $urls, self::parse_urls( get_post_meta( $post_id, self::META_KEY, true ) ) );
		}

		/**
		 * Filter the list of image URLs preloaded on the current page.
		 *
		 * @since 1.3.0
		 *
		 * @param string[] $urls    Image URLs.
		 * @param int      $post_id Current post ID (0 when not singular).
		 */
		$urls = apply_filters( 'preload_images_urls', array_values( array_unique( $urls ) ), $post_id );

		// Values added through the filter are cleaned too.
		$urls = array_values( array_filter( array_map( 'esc_url_raw', (array) $urls ) ) );

		return $urls;
	}

	/**
	 * Preload method in use.
	 *
	 * @return string
	 */
	public static function get_method() {
		$method = self::get_options()['method'];
		return in_array( $method, self::METHODS, true ) ? $method : 'js';
	}

	/**
	 * One-time data clean up when upgrading from 1.2.x.
	 *
	 * Older versions stored HTML-encoded values (e.g. &amp;), which would
	 * show up as text in the block editor panel.
	 */
	public static function maybe_upgrade() {
		if ( version_compare( (string) get_option( 'preload_images_version', '0' ), PRELOAD_IMAGES_VERSION, '>=' ) ) {
			return;
		}

		$options = get_option( self::OPTION );
		if ( is_array( $options ) && isset( $options['image_urls_0'] ) ) {
			$options['image_urls_0'] = self::sanitize_url_list( $options['image_urls_0'] );
			update_option( self::OPTION, $options );
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time upgrade.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s",
				self::META_KEY,
				'%' . $wpdb->esc_like( '&' ) . '%'
			)
		);

		foreach ( (array) $rows as $row ) {
			update_post_meta( (int) $row->post_id, self::META_KEY, self::sanitize_url_list( $row->meta_value ) );
		}

		update_option( 'preload_images_version', PRELOAD_IMAGES_VERSION, false );
	}

	/* ---------------------------------------------------------------------
	 * Front end
	 * ------------------------------------------------------------------ */

	/**
	 * Method "preload": high priority <link rel="preload" as="image"> in <head>.
	 *
	 * @param array $resources Resources from core.
	 * @return array
	 */
	public static function filter_preload_resources( $resources ) {
		if ( is_admin() || 'preload' !== self::get_method() ) {
			return $resources;
		}

		foreach ( self::get_current_urls() as $url ) {
			$resources[] = array(
				'href' => $url,
				'as'   => 'image',
			);
		}

		return $resources;
	}

	/**
	 * Method "prefetch": low priority <link rel="prefetch"> for later pages.
	 *
	 * @param array  $urls          URLs to print for resource hints.
	 * @param string $relation_type The relation type the URLs are printed for.
	 * @return array
	 */
	public static function filter_resource_hints( $urls, $relation_type ) {
		if ( 'prefetch' !== $relation_type || is_admin() || 'prefetch' !== self::get_method() ) {
			return $urls;
		}

		foreach ( self::get_current_urls() as $url ) {
			$urls[] = array(
				'href' => $url,
				'as'   => 'image',
			);
		}

		return $urls;
	}

	/**
	 * Method "js": load images in the background after the page has loaded.
	 */
	public static function print_js_preloader() {
		if ( 'js' !== self::get_method() ) {
			return;
		}

		$urls = self::get_current_urls();
		if ( empty( $urls ) ) {
			return;
		}

		$script = sprintf(
			'(function(u){function p(){for(var i=0;i<u.length;i++){var m=new Image();m.decoding="async";m.src=u[i];}}if(document.readyState==="complete"){p();}else{window.addEventListener("load",p);}})(%s);',
			wp_json_encode( $urls )
		);

		wp_print_inline_script_tag( $script, array( 'id' => 'preload-images-js' ) );
	}

	/* ---------------------------------------------------------------------
	 * Admin: settings page
	 * ------------------------------------------------------------------ */

	/**
	 * Register the admin menu page.
	 */
	public static function add_admin_page() {
		add_menu_page(
			__( 'Preload Images', 'preload-images' ),
			__( 'Preload Images', 'preload-images' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render_admin_page' ),
			'dashicons-images-alt',
			99
		);
	}

	/**
	 * Register settings, section and fields.
	 */
	public static function register_settings() {
		register_setting(
			'preload_images_option_group',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_options' ),
			)
		);

		add_settings_section( 'preload_images_setting_section', __( 'Settings', 'preload-images' ), '__return_false', 'preload-images-admin' );

		add_settings_field( 'method', __( 'Loading method', 'preload-images' ), array( __CLASS__, 'field_method' ), 'preload-images-admin', 'preload_images_setting_section' );
		add_settings_field( 'image_urls_0', __( 'Common Image URLs', 'preload-images' ), array( __CLASS__, 'field_urls' ), 'preload-images-admin', 'preload_images_setting_section', array( 'label_for' => 'image_urls_0' ) );
		add_settings_field( 'cpt_list', __( 'Post Types', 'preload-images' ), array( __CLASS__, 'field_post_types' ), 'preload-images-admin', 'preload_images_setting_section' );
	}

	/**
	 * Sanitize plugin options.
	 *
	 * @param mixed $input Submitted values.
	 * @return array
	 */
	public static function sanitize_options( $input ) {
		$input = is_array( $input ) ? $input : array();
		$clean = array(
			'image_urls_0' => isset( $input['image_urls_0'] ) ? self::sanitize_url_list( wp_unslash( $input['image_urls_0'] ) ) : '',
			'cpt_list'     => array(),
			'method'       => ( isset( $input['method'] ) && in_array( $input['method'], self::METHODS, true ) ) ? $input['method'] : 'js',
		);

		if ( ! empty( $input['cpt_list'] ) && is_array( $input['cpt_list'] ) ) {
			$allowed           = get_post_types( array( 'public' => true ) );
			$clean['cpt_list'] = array_values( array_intersect( array_map( 'sanitize_key', $input['cpt_list'] ), $allowed ) );
		}

		return $clean;
	}

	/**
	 * Render the settings page.
	 */
	public static function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<p>
				<a href="https://wordpress.org/support/plugin/preload-images/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Support Forum on WordPress.org', 'preload-images' ); ?></a>
			</p>
			<?php
			// Top-level menu pages do not show the "Settings saved." notice automatically.
			settings_errors();
			?>
			<form method="post" action="options.php">
				<?php
				settings_fields( 'preload_images_option_group' );
				do_settings_sections( 'preload-images-admin' );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * Field: loading method.
	 */
	public static function field_method() {
		$current = self::get_method();
		$choices = array(
			'js'       => __( 'Background (JavaScript) – images load after the page has finished loading. Safe default.', 'preload-images' ),
			'preload'  => __( 'Preload – adds &lt;link rel="preload"&gt; in the head. High priority; use only for a few above-the-fold images (e.g. hero/LCP image).', 'preload-images' ),
			'prefetch' => __( 'Prefetch – adds &lt;link rel="prefetch"&gt;. Low priority; images are cached for the next pages the visitor opens.', 'preload-images' ),
		);

		echo '<fieldset>';
		foreach ( $choices as $value => $label ) {
			printf(
				'<p><label><input type="radio" name="%1$s[method]" value="%2$s" %3$s> %4$s</label></p>',
				esc_attr( self::OPTION ),
				esc_attr( $value ),
				checked( $current, $value, false ),
				wp_kses( $label, array() )
			);
		}
		echo '</fieldset>';
	}

	/**
	 * Field: common image URLs.
	 */
	public static function field_urls() {
		$options = self::get_options();
		printf(
			'<textarea class="large-text code" rows="10" name="%1$s[image_urls_0]" id="image_urls_0">%2$s</textarea><p class="description">%3$s</p>',
			esc_attr( self::OPTION ),
			esc_textarea( implode( "\n", self::parse_urls( $options['image_urls_0'] ) ) ),
			esc_html__( 'One URL per line. These images are loaded on every page.', 'preload-images' )
		);
	}

	/**
	 * Field: post types that get the per-post meta box.
	 */
	public static function field_post_types() {
		$options    = self::get_options();
		$selected   = (array) $options['cpt_list'];
		$post_types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $post_types['attachment'] );

		echo '<fieldset>';
		foreach ( $post_types as $post_type ) {
			printf(
				'<p><label><input type="checkbox" name="%1$s[cpt_list][]" value="%2$s" %3$s> %4$s</label></p>',
				esc_attr( self::OPTION ),
				esc_attr( $post_type->name ),
				checked( in_array( $post_type->name, $selected, true ), true, false ),
				esc_html( $post_type->labels->name )
			);
		}
		echo '<p class="description">' . esc_html__( 'Adds a "Preload Images" box to the editor of these post types so you can set images per page.', 'preload-images' ) . '</p>';
		echo '</fieldset>';
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ), esc_html__( 'Settings', 'preload-images' ) )
		);
		return $links;
	}

	/* ---------------------------------------------------------------------
	 * Admin: per post meta box
	 * ------------------------------------------------------------------ */

	/**
	 * Selected post types that can use the block editor sidebar panel.
	 *
	 * The REST API (which the block editor uses) only exposes post meta for
	 * post types that support "custom-fields". Other post types keep the
	 * classic meta box, which also works in the block editor.
	 *
	 * @return string[]
	 */
	public static function get_panel_post_types() {
		return array_values(
			array_filter(
				(array) self::get_options()['cpt_list'],
				static function ( $post_type ) {
					return post_type_exists( $post_type ) && post_type_supports( $post_type, 'custom-fields' );
				}
			)
		);
	}

	/**
	 * Register the per-post meta so the block editor can read and save it.
	 */
	public static function register_meta() {
		foreach ( self::get_panel_post_types() as $post_type ) {
			register_post_meta(
				$post_type,
				self::META_KEY,
				array(
					'type'              => 'string',
					'single'            => true,
					'default'           => '',
					// Only returned in the "edit" context (users who can edit the post), so
					// URLs of drafts or password-protected posts are not exposed publicly.
					'show_in_rest'      => array(
						'prepare_callback' => static function ( $value, $request ) {
							return ( $request instanceof WP_REST_Request && 'edit' === $request['context'] ) ? $value : '';
						},
					),
					'sanitize_callback' => array( __CLASS__, 'sanitize_url_list' ),
					'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
						return current_user_can( 'edit_post', $post_id );
					},
				)
			);
		}
	}

	/**
	 * Load the block editor sidebar panel.
	 */
	public static function enqueue_editor_assets() {
		$screen     = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post_types = self::get_panel_post_types();

		if ( ! $screen || empty( $screen->post_type ) || ! in_array( $screen->post_type, $post_types, true ) ) {
			return;
		}

		wp_enqueue_script(
			'preload-images-editor',
			plugins_url( 'assets/js/editor.js', __FILE__ ),
			array( 'wp-block-editor', 'wp-components', 'wp-core-data', 'wp-data', 'wp-edit-post', 'wp-editor', 'wp-element', 'wp-i18n', 'wp-plugins' ),
			PRELOAD_IMAGES_VERSION,
			true
		);

		wp_add_inline_script(
			'preload-images-editor',
			'window.preloadImagesEditor = ' . wp_json_encode(
				array(
					'metaKey'   => self::META_KEY,
					'postTypes' => $post_types,
				)
			) . ';',
			'before'
		);

		wp_set_script_translations( 'preload-images-editor', 'preload-images' );
	}

	/**
	 * Register meta box for the selected post types.
	 *
	 * Post types that have the sidebar panel only show this box in the
	 * classic editor.
	 */
	public static function add_meta_box() {
		$post_types = (array) self::get_options()['cpt_list'];
		$panel      = self::get_panel_post_types();

		foreach ( $post_types as $post_type ) {
			add_meta_box(
				'sections_images_urls',
				__( 'Preload Images', 'preload-images' ),
				array( __CLASS__, 'render_meta_box' ),
				$post_type,
				'advanced',
				'default',
				array( '__back_compat_meta_box' => in_array( $post_type, $panel, true ) )
			);
		}
	}

	/**
	 * Render the meta box.
	 *
	 * @param WP_Post $post Current post.
	 */
	public static function render_meta_box( $post ) {
		wp_nonce_field( 'sections_images_urls_nonce_action', self::NONCE );
		$urls = self::parse_urls( get_post_meta( $post->ID, self::META_KEY, true ) );

		printf(
			'<p><label for="preload_image_urls"><strong>%1$s</strong></label></p><textarea class="large-text code" rows="6" name="preload_image_urls" id="preload_image_urls">%2$s</textarea><p class="description">%3$s</p>',
			esc_html__( 'Image URLs', 'preload-images' ),
			esc_textarea( implode( "\n", $urls ) ),
			esc_html__( 'One URL per line. Loaded only on this page, in addition to the common image URLs.', 'preload-images' )
		);
	}

	/**
	 * Save the meta box.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public static function save_meta_box( $post_id, $post ) {
		if ( ! isset( $_POST[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ), 'sections_images_urls_nonce_action' ) ) {
			return;
		}

		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( ! in_array( $post->post_type, (array) self::get_options()['cpt_list'], true ) ) {
			return;
		}

		// Sanitized line by line with esc_url_raw() in sanitize_url_list().
		$urls = isset( $_POST['preload_image_urls'] ) ? self::sanitize_url_list( wp_unslash( $_POST['preload_image_urls'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( '' === $urls ) {
			delete_post_meta( $post_id, self::META_KEY );
		} else {
			update_post_meta( $post_id, self::META_KEY, $urls );
		}
	}
}

Preload_Images::init();
