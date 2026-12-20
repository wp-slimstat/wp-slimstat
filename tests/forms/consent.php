<?php
/** Select a real consent source on the disposable Form Analytics site. @license GPL-2.0-or-later */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! preg_match( '/^test_form_analytics_/', DB_NAME ) ) {
	throw new RuntimeException( 'Use a disposable Form Analytics site.' );
}
$banner = $args[0] ?? 'on';
if ( ! in_array( $banner, array( 'on', 'off' ), true ) ) {
	throw new RuntimeException( 'Invalid fixture banner setting.' );
}
$options = get_option( 'slimstat_options', array() );
$options['gdpr_enabled']        = 'on';
$options['use_slimstat_banner'] = $banner;
$options['consent_integration'] = 'on' === $banner ? 'slimstat_banner' : '';
$options['consent_strict']      = 'on';
$options['set_tracker_cookie']  = 'on';
wp_slimstat::update_option( 'slimstat_options', $options );
