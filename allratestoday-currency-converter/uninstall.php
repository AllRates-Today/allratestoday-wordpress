<?php
/**
 * Remove the plugin's options on uninstall.
 *
 * @package AllRatesToday_Currency_Converter
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'artcc_api_key' );
delete_option( 'artcc_show_credit' );
delete_option( 'artcc_wc_enabled' );
delete_option( 'artcc_wc_currencies' );
delete_option( 'artcc_wc_where' );
