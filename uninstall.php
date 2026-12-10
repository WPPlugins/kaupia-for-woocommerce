<?php
// Removes everything Kaupia for WooCommerce stored when the plugin is deleted from Plugins. Orders it created stay.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
delete_option( 'kaupia_wc_settings' );
