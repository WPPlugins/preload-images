<?php
/*
  Plugin Name: Preload Images
  Plugin URI:  https://wordpress.org/plugins/preload-images
  Description:  Similar to DNS prefetching, preload imagaes/ prefetching with JavaScript to get faster page loading experience.
  Version: 1.1
  Author: ravipatel
  Author URI:  https://profiles.wordpress.org/ravipatel/
  Text Domain: preload-images
  Domain Path: /languages
  License: GPLv2 or later
 */

if ( !defined( 'ABSPATH' ) ) exit;

// Load text domain
function preload_images_text_domain() {
    load_plugin_textdomain('preload-images', false, basename(dirname(__FILE__)) . '/languages');
}
add_action('init', 'preload_images_text_domain');

class PreloadImages {
    
    private $preload_images_options;

    public function __construct() {
        add_action('admin_menu', array($this, 'preload_images_add_plugin_page'));
        add_action('admin_init', array($this, 'preload_images_page_init'));
    }

    public function preload_images_add_plugin_page() {
        add_menu_page('Preload Images','Preload Images','manage_options','preload-images',array($this, 'preload_images_create_admin_page'),'dashicons-images-alt',99);
    }

    public function preload_images_create_admin_page() {
        $this->preload_images_options = get_option('preload_images_option_name');
        ?>

        <div class="wrap">
            <h2><?php _e('Preload Images', 'preload-images'); ?></h2>
            <p> 
            <ul> 	
                <li>
                    <a href="https://wordpress.org/support/plugin/preload-images" target="_blank" ><?php _e('Support Forum on WordPress.org', 'preload-images'); ?>
                    </a>
                </li>
            </ul>  
        </p>
            <?php settings_errors(); ?>

        <form method="post" action="options.php">
            <?php
            settings_fields('preload_images_option_group');
            do_settings_sections('preload-images-admin');
            submit_button();
            ?>
        </form>
        </div>
    <?php
    }

    public function preload_images_page_init() {
        register_setting(
                'preload_images_option_group', // option_group
                'preload_images_option_name', // option_name
                array($this, 'preload_images_sanitize') // sanitize_callback
        );

        add_settings_section(
                'preload_images_setting_section', // id
                'Settings', // title
                array($this, 'preload_images_section_info'), // callback
                'preload-images-admin' // page
        );

        add_settings_field(
                'image_urls_0', // id
                'Image URLs', // title
                array($this, 'image_urls_0_callback'), // callback
                'preload-images-admin', // page
                'preload_images_setting_section' // section
        );
    }

    public function preload_images_sanitize($input) {
        $sanitary_values = array();
        if (isset($input['image_urls_0'])) {
            $sanitary_values['image_urls_0'] = esc_textarea($input['image_urls_0']);
        }

        return $sanitary_values;
    }

    public function preload_images_section_info() {
        
    }

    public function image_urls_0_callback() {
        printf(
                '<textarea class="large-text" rows="10" name="preload_images_option_name[image_urls_0]" id="image_urls_0">%s</textarea><br><strong>One URL per line.</strong> ', isset($this->preload_images_options['image_urls_0']) ? esc_attr($this->preload_images_options['image_urls_0']) : ''
        );
    }

}

if (is_admin()){
    $preload_images = new PreloadImages();
}
    

// Add settings link on plugins page
function preload_images_action_links($links) {
    $settings_link = '<a href="options-general.php?page=preload-images">' . __('Settings', 'preload-images') . '</a>';
    array_unshift($links, $settings_link);
    return $links;
}

$plugin = plugin_basename(__FILE__);
add_filter("plugin_action_links_$plugin", 'preload_images_action_links');

//plugin script function
function preload_images_scripts() {
    $result = '';
    //Retrieve options value
    $preload_images_options = get_option('preload_images_option_name'); // Array of All Options
    $image_urls_0 = (isset($preload_images_options) && !empty($preload_images_options['image_urls_0'])) ? $preload_images_options['image_urls_0'] : '';  // Image URLs
    
    if (!empty($image_urls_0)) {
        $urls = explode("\n", $image_urls_0); // Break a string into an array: explode(separator,string,limit) 
        $urls = array_map('esc_url', $urls);
        $i = 1;
        
        foreach ($urls as $imageurl) {
            if (count($urls) == $i):
                $result .= '"' . esc_url($imageurl) . '"' . "\n";
            else:
                $result .= '"' . esc_url($imageurl) . '",' . "\n";
            endif;
            $i++;
        }
    
    ?>
    <script type="text/javascript">
        var images = new Array()
        function preload() {
            for (i = 0; i < preload.arguments.length; i++) {
                images[i] = new Image()
                images[i].src = preload.arguments[i]
            }
        }
        preload(<?php echo $result; ?>)
    </script>
    <?php
    }
}
add_action('wp_footer', 'preload_images_scripts', 100);