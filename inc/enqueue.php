<?php
/**
 * Asset registration and the gates that decide when to enqueue.
 *
 * @package GroundworkCommonLocationFinder
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_enqueue_scripts', 'gwc_lfndr_register_front_assets', 5 );
add_action( 'admin_enqueue_scripts', 'gwc_lfndr_admin_assets' );

/* ── Two layers, and why the asymmetry is the design ─────────────────────────
 * Layer one runs at head time and guesses whether this page contains a finder.
 * It is cheap and it gets the stylesheet into <head>, so there is no flash of
 * unstyled list.
 *
 * Layer two is gwc_lfndr_render_finder() calling gwc_lfndr_enqueue_finder() as its very
 * first statement. It cannot be missed, because it runs from inside the thing
 * being rendered — but by then <head> is gone.
 *
 * So: layer one is fast and fallible, layer two is late and certain, and
 * wp_enqueue_* being idempotent means running both costs nothing. When layer one
 * guesses wrong the assets print from wp_footer instead: a visible reflow, and a
 * working finder.
 *
 * There is one case layer one simply cannot see. In a block theme the finder can
 * live in a template part, where the queried post's content is empty and there
 * is nothing to match against. Resolving the template hierarchy this early is
 * both fragile and expensive, so it is accepted rather than fought — the
 * consequence is a reflow, and `gwc_lfndr_load_assets` is there for anyone who wants
 * to fix it for their own template.
 * ─────────────────────────────────────────────────────────────────────────── */

/**
 * Register the front-end handles, and run layer one of the gate.
 */
function gwc_lfndr_register_front_assets(): void {
	wp_register_style( 'gwc-lfndr-leaflet', GWC_LFNDR_URL . 'assets/leaflet/leaflet.css', array(), '1.9.4' );
	wp_register_script( 'gwc-lfndr-leaflet', GWC_LFNDR_URL . 'assets/leaflet/leaflet.js', array(), '1.9.4', true );

	wp_register_style( 'gwc-lfndr-finder', GWC_LFNDR_URL . 'assets/css/location-finder.css', array( 'gwc-lfndr-leaflet' ), GWC_LFNDR_VERSION );
	wp_register_script(
		'gwc-lfndr-finder',
		GWC_LFNDR_URL . 'assets/js/location-finder.js',
		array( 'gwc-lfndr-leaflet', 'wp-i18n' ),
		GWC_LFNDR_VERSION,
		true
	);

	wp_set_script_translations( 'gwc-lfndr-finder', 'groundwork-common-location-finder', GWC_LFNDR_DIR . 'languages' );

	/* Attached to the handle, not printed directly: wp_add_inline_style() only
	 * ever outputs alongside a style that actually gets enqueued, so a site
	 * that has customized Appearance but has no finder on the current page
	 * prints nothing — the same gate that protects the base stylesheet
	 * protects this override without any extra code here. */
	$overrides = gwc_lfndr_appearance_css();
	if ( '' !== $overrides ) {
		wp_add_inline_style( 'gwc-lfndr-finder', $overrides );
	}

	if ( gwc_lfndr_page_may_have_finder() ) {
		gwc_lfndr_enqueue_finder();
	}
}

/**
 * Enqueue everything a finder needs. Idempotent, and safe to call twice.
 */
function gwc_lfndr_enqueue_finder(): void {
	wp_enqueue_style( 'gwc-lfndr-leaflet' );
	wp_enqueue_script( 'gwc-lfndr-leaflet' );
	wp_enqueue_style( 'gwc-lfndr-finder' );
	wp_enqueue_script( 'gwc-lfndr-finder' );
}

/**
 * Layer one: a cheap guess at whether this page renders a finder.
 *
 * Wrong only in the direction of loading assets a page did not need, which is
 * the harmless direction.
 *
 * @return bool
 */
function gwc_lfndr_page_may_have_finder(): bool {
	$post = get_post();

	if ( $post instanceof WP_Post ) {
		if ( has_shortcode( $post->post_content, 'gwc_lfndr_finder' ) ) {
			return true;
		}
		if ( has_block( 'groundwork-common-location-finder/finder', $post ) ) {
			return true;
		}
		if ( has_block( 'core/shortcode', $post ) && false !== strpos( $post->post_content, 'gwc_lfndr_finder' ) ) {
			return true;
		}
		/* A synced pattern keeps its content in a different post entirely, so
		 * there is nothing here to match. Over-loading is cheap. */
		if ( has_block( 'core/block', $post ) ) {
			return true;
		}
	}

	/**
	 * Force the finder's assets to load on a page the gate cannot detect —
	 * a block theme template part, a widget, a hand-built template.
	 *
	 * @param bool         $load Whether to load.
	 * @param WP_Post|null $post Current post, if any.
	 */
	return (bool) apply_filters( 'gwc_lfndr_load_assets', false, $post instanceof WP_Post ? $post : null );
}

/**
 * Admin assets, on our screens only.
 *
 * @param string $hook Current admin page hook.
 */
function gwc_lfndr_admin_assets( string $hook ): void {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

	$is_editor = in_array( $hook, array( 'post.php', 'post-new.php' ), true )
		&& $screen && GWC_LFNDR_POST_TYPE === $screen->post_type;

	$is_fields = $screen && false !== strpos( (string) $screen->id, GWC_LFNDR_FIELDS_PAGE );

	/* Which TAB, not which page. Appearance used to be its own submenu, and this
	 * gate still matched on that page's slug after the tabs replaced it — so on
	 * the Appearance tab the colour swatches silently had no script behind them,
	 * while the orphaned page nobody was meant to reach still worked. Read the
	 * tab, which is where the answer actually lives now. */
	$is_settings = $is_fields && 'appearance' === gwc_lfndr_current_tab();

	/* The Locations list table. It is the only screen that renders
	 * .lfndr-warn — the "Not on the map" flag on a location with no
	 * coordinates — and it was not in this gate, so that rule had never once
	 * applied: the flag rendered in the table's ordinary grey, which is the
	 * colour of every other cell and the opposite of being called out. The
	 * stylesheet is enqueued below before any of the per-screen script
	 * branches, so listing this screen adds the CSS and no JavaScript. */
	$is_list = 'edit.php' === $hook && $screen && GWC_LFNDR_POST_TYPE === $screen->post_type;

	if ( ! $is_editor && ! $is_fields && ! $is_list ) {
		return;
	}

	wp_enqueue_style( 'gwc-lfndr-admin', GWC_LFNDR_URL . 'assets/css/admin.css', array(), GWC_LFNDR_VERSION );

	if ( $is_settings ) {
		/* Not wp-color-picker: these fields accept currentColor and var(), which
		 * it cannot represent and would overwrite. See the note in
		 * gwc_lfndr_render_appearance_field(). */
		wp_enqueue_script( 'gwc-lfndr-admin-color', GWC_LFNDR_URL . 'assets/js/admin-color.js', array(), GWC_LFNDR_VERSION, true );
		return;
	}

	if ( $is_editor ) {
		wp_enqueue_script( 'gwc-lfndr-admin-repeater', GWC_LFNDR_URL . 'assets/js/admin-repeater.js', array(), GWC_LFNDR_VERSION, true );
		wp_localize_script(
			'gwc-lfndr-admin-repeater',
			'GWC_LFNDR_REPEATER',
			array(
				'added'   => __( 'Row added.', 'groundwork-common-location-finder' ),
				'removed' => __( 'Row removed.', 'groundwork-common-location-finder' ),
			)
		);

		wp_enqueue_script( 'gwc-lfndr-admin-geocode', GWC_LFNDR_URL . 'assets/js/admin-geocode.js', array(), GWC_LFNDR_VERSION, true );
		wp_localize_script(
			'gwc-lfndr-admin-geocode',
			'GWC_LFNDR_GEOCODE',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'gwc_lfndr_geocode' ),
				'strings' => array(
					'searching' => __( 'Searching…', 'groundwork-common-location-finder' ),
					'none'      => __( 'No matches. Try a fuller address.', 'groundwork-common-location-finder' ),
					'error'     => __( 'The address lookup failed. Enter the coordinates by hand.', 'groundwork-common-location-finder' ),
					'filled'    => __( 'Address and coordinates filled in.', 'groundwork-common-location-finder' ),
				),
			)
		);
		return;
	}

	if ( ! $is_fields ) {
		return;
	}

	wp_enqueue_script( 'gwc-lfndr-admin-fields', GWC_LFNDR_URL . 'assets/js/admin-fields.js', array(), GWC_LFNDR_VERSION, true );

	$with_options = array();
	foreach ( gwc_lfndr_field_types() as $slug => $meta ) {
		if ( ! empty( $meta['has_options'] ) ) {
			$with_options[] = $slug;
		}
	}

	/* These two strings go through wp_localize_script rather than wp.i18n
	 * because they are positional-placeholder sentences that translators need
	 * to reorder. Everything else in the admin JS is structural. */
	wp_localize_script(
		'gwc-lfndr-admin-fields',
		'GWC_LFNDR_ADMIN',
		array(
			'typesWithOptions' => $with_options,
			'strings'          => array(
				/* translators: 1: field label, 2: new position, 3: total number of shown fields. */
				'moved'  => __( '%1$s moved to position %2$s of %3$s.', 'groundwork-common-location-finder' ),
				/* translators: %s: field label. */
				'hidden' => __( '%s is no longer shown here.', 'groundwork-common-location-finder' ),
			),
		)
	);
}
