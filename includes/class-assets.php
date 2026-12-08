<?php
/**
 * Conditional asset loading for the shortcode.
 *
 * @package ShootCalWebCalendar
 */

declare( strict_types=1 );

namespace ShootCalWebCalendar;

defined( 'ABSPATH' ) || exit;

class Assets {

	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'register_frontend' ) );
		add_filter( 'the_content', array( $this, 'maybe_enqueue_for_content' ), 1 );
	}

	public function register_frontend(): void {
		wp_register_script(
			'shootcal-web-calendar-embed',
			PLUGIN_URL . 'assets/js/embed.js',
			array(), VERSION, array( 'in_footer' => true, 'strategy' => 'defer' )
		);
		wp_register_style(
			'shootcal-web-calendar',
			PLUGIN_URL . 'assets/css/frontend.css',
			array(),
			VERSION
		);
		wp_register_script(
			'shootcal-web-calendar',
			PLUGIN_URL . 'assets/js/frontend.js',
			array(),
			VERSION,
			array( 'in_footer' => true, 'strategy' => 'defer' )
		);
		// Used by the AJAX ("Page caching") render mode to fetch the calendar
		// from admin-ajax after the cached page loads. Harmless when that mode is
		// off (no placeholder exists for the script to hydrate).
		wp_localize_script(
			'shootcal-web-calendar',
			'ShootCalWebCalendarFront',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'errorText' => __( 'The calendar could not be loaded.', 'shootcal-web-calendar' ),
			)
		);

		// Pre-enqueue stylesheet in <head> on singular pages containing a
		// calendar shortcode or block to prevent late footer loading / FOUC.
		if ( is_singular() ) {
			$post = get_queried_object();
			if ( $post instanceof \WP_Post ) {
				$content = (string) $post->post_content;
				if ( has_shortcode( $content, Shortcode::TAG ) || has_block( 'shootcal-web-calendar/calendar', $post ) ) {
					wp_enqueue_style( 'shootcal-web-calendar' );
					wp_enqueue_script( 'shootcal-web-calendar' );
				}
			}
		}
	}

	/**
	 * Enqueue assets only when the shortcode is present in the rendered content.
	 *
	 * @param string $content
	 * @return string Unmodified content.
	 */
	public function maybe_enqueue_for_content( $content ) {
		if ( is_string( $content ) && has_shortcode( $content, Shortcode::TAG ) ) {
			wp_enqueue_style( 'shootcal-web-calendar' );
			wp_enqueue_script( 'shootcal-web-calendar' );
		}
		return $content;
	}
}
