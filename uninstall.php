<?php
/**
 * Uninstall: remove all plugin data.
 *
 * @package ShootCalWebCalendar
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$shootcal_calendar_cleanup = static function (): void {
	delete_option( 'shootcal_web_calendar_options' );
	delete_option( 'shootcal_web_calendar_cache_ver' );
	delete_transient( 'shootcal_web_calendar_ical' );
};

if ( is_multisite() && ! wp_is_large_network() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $shootcal_calendar_blog_id ) {
		switch_to_blog( (int) $shootcal_calendar_blog_id );
		$shootcal_calendar_cleanup();
		restore_current_blog();
	}
	unset( $shootcal_calendar_blog_id );
} else {
	$shootcal_calendar_cleanup();
}

unset( $shootcal_calendar_cleanup );

// Clean up the cached release check left behind by the self-updater that
// earlier builds (distributed outside the WordPress.org directory) shipped.
// Updates now come only from the directory; harmless no-op on sites that
// never ran that updater.
delete_site_transient( 'shootcal_web_calendar_github_release' );
