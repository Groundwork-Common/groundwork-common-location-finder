<?php
/**
 * The surfaces a core upgrade actually breaks.
 *
 * Run it under wp-env:
 *
 *     npx @wordpress/env run cli -- \
 *         wp eval-file wp-content/plugins/groundwork-common-location-finder/tests/integration/compat-smoke.php
 *
 * The other three integration scripts all go through the same door: build a
 * schema, save some meta, read it back. That is the right shape for the save
 * path and says nothing about the four places a new WordPress release is most
 * likely to land — block registration, the front-end render, the admin screens,
 * and uninstall. Those are core APIs rather than plugin logic, which is exactly
 * why the unit suite cannot stub them and exactly why they move between
 * releases.
 *
 * So this asserts the boring things: the block registers from block.json with
 * the apiVersion it declares, the hand-written edit.asset.php still resolves
 * into real script dependencies, the shortcode renders a location, the admin
 * menu and meta boxes come up, and uninstall.php still refuses to touch the
 * site's records. None of it is subtle. All of it is silent when it breaks.
 *
 * Run it last. The uninstall section deliberately executes uninstall.php, which
 * clears the plugin's options — the assertion is that it leaves the *posts*
 * alone, which is the promise that matters.
 *
 * @package GroundworkCommonLocationFinder
 */

function vok( string $label, bool $pass, string $detail = '' ): void {
	printf( "%s %s%s\n", $pass ? 'PASS' : 'FAIL', $label, '' !== $detail ? "\n   $detail" : '' );
	if ( ! $pass ) {
		$GLOBALS['gwc_lfndr_failed'] = true;
	}
}

wp_set_current_user( 1 );

// ── Post type ────────────────────────────────────────────────────────────────
$cpt = get_post_type_object( GWC_LFNDR_POST_TYPE );
vok( 'post type registered', null !== $cpt );
vok( 'post type is shown in the admin menu', ! empty( $cpt->show_ui ) );
vok( 'post type supports a title', post_type_supports( GWC_LFNDR_POST_TYPE, 'title' ) );

// ── Block ────────────────────────────────────────────────────────────────────
$registry = WP_Block_Type_Registry::get_instance();
$block    = $registry->get_registered( 'groundwork-common-location-finder/finder' );

vok( 'block registered from block.json', null !== $block );
vok( 'block keeps the apiVersion block.json declares', 3 === (int) ( $block->api_version ?? 0 ) );
vok( 'block has a render callback from the render: file', is_callable( $block->render_callback ?? null ) );
vok( 'editor script resolved from the hand-written asset file', ! empty( $block->editor_script_handles ) );

/* edit.asset.php is written by hand because there is no build step. If a
 * wp.* import is added to edit.js without being added there, the block fails
 * to register in the editor with nothing on the PHP side to show for it. */
$dep = ! empty( $block->editor_script_handles ) ? wp_scripts()->query( $block->editor_script_handles[0] ) : false;
vok(
	'editor script carries the dependencies edit.asset.php declares',
	$dep && in_array( 'wp-block-editor', (array) $dep->deps, true ),
	$dep ? 'deps: ' . implode( ', ', (array) $dep->deps ) : 'handle not registered'
);

// ── A location to render ─────────────────────────────────────────────────────
$id = wp_insert_post(
	array(
		'post_type'   => GWC_LFNDR_POST_TYPE,
		'post_title'  => 'Smoke Test Center',
		'post_status' => 'publish',
	)
);
update_post_meta( $id, '_gwc_lfndr_lat', '33.5186' );
update_post_meta( $id, '_gwc_lfndr_lng', '-86.8104' );
gwc_lfndr_flush_locations();

// ── Front-end assets and render ──────────────────────────────────────────────
do_action( 'wp_enqueue_scripts' );
vok( 'Leaflet style registered', wp_style_is( 'gwc-lfndr-leaflet', 'registered' ) );
vok( 'Leaflet script registered', wp_script_is( 'gwc-lfndr-leaflet', 'registered' ) );
vok( 'finder script registered', wp_script_is( 'gwc-lfndr-finder', 'registered' ) );

$html = do_shortcode( '[gwc_lfndr_finder]' );
vok( 'shortcode renders markup', '' !== trim( $html ) );
vok( 'render includes the location', false !== strpos( $html, 'Smoke Test Center' ) );
vok( 'render emits no error text into the page', false === stripos( $html, 'fatal error' ) && false === stripos( $html, 'Warning:' ) );

$rendered = render_block(
	array(
		'blockName'    => 'groundwork-common-location-finder/finder',
		'attrs'        => array( 'showMap' => true ),
		'innerBlocks'  => array(),
		'innerHTML'    => '',
		'innerContent' => array(),
	)
);
vok( 'block renders through render_block()', '' !== trim( $rendered ) );

/* The config is inlined for the script rather than rendered. A change in its
 * shape boots the map to an empty screen and raises no PHP error at all. */
$locations = gwc_lfndr_get_locations();
$config    = gwc_lfndr_finder_config( true, count( $locations ) );
vok( 'get_locations returns the published location', 1 <= count( array_filter( $locations, static fn( array $l ): bool => 'Smoke Test Center' === ( $l['name'] ?? '' ) ) ) );
vok( 'finder config builds', array() !== $config );
vok( 'finder config carries the tile url', ! empty( $config['tileUrl'] ) );
vok( 'finder config carries the strings bundle', ! empty( $config['strings'] ) );

// ── Admin ────────────────────────────────────────────────────────────────────
/* The whole admin bundle, the way a wp-admin request loads it. Requiring the
 * individual files instead only moves the undefined-function error along. */
require_once ABSPATH . 'wp-admin/includes/admin.php';
set_current_screen( 'dashboard' );

global $menu, $submenu, $_registered_pages, $_parent_pages;
$menu              = array();
$submenu           = array();
$_registered_pages = array();
$_parent_pages     = array();

do_action( 'admin_menu' );
$pages = array_filter(
	array_keys( (array) $_registered_pages ),
	static fn( string $p ): bool => false !== strpos( $p, 'gwc-lfndr' )
);
vok( 'admin pages registered', array() !== $pages, 'pages: ' . implode( ', ', $pages ) );

do_action( 'admin_init' );
vok( 'admin_init runs without fatalling', true );

/* The save path is covered by save-roundtrip.php. What is not covered anywhere
 * is whether the box that produces the payload still renders. */
global $wp_meta_boxes;
$wp_meta_boxes = array();
$post          = get_post( $id );

do_action( 'add_meta_boxes', GWC_LFNDR_POST_TYPE, $post );
vok( 'meta boxes registered for the post type', ! empty( $wp_meta_boxes[ GWC_LFNDR_POST_TYPE ] ) );

ob_start();
do_meta_boxes( GWC_LFNDR_POST_TYPE, 'normal', $post );
do_meta_boxes( GWC_LFNDR_POST_TYPE, 'side', $post );
$box = (string) ob_get_clean();

vok( 'meta boxes render', '' !== trim( $box ) );
vok( 'meta box emits the nonce the save path requires', false !== strpos( $box, 'gwc_lfndr_nonce' ) );

$columns = apply_filters( 'manage_' . GWC_LFNDR_POST_TYPE . '_posts_columns', array( 'title' => 'Title' ) );
vok( 'admin columns filter returns an array', is_array( $columns ) && array() !== $columns );

// ── uninstall.php keeps the site's records ───────────────────────────────────
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	define( 'WP_UNINSTALL_PLUGIN', 'groundwork-common-location-finder/groundwork-common-location-finder.php' );
}
require GWC_LFNDR_DIR . 'uninstall.php';

vok( 'uninstall leaves location posts alone', null !== get_post( $id ) );
vok( 'uninstall leaves the coordinates alone', '33.5186' === get_post_meta( $id, '_gwc_lfndr_lat', true ) );

wp_delete_post( $id, true );
gwc_lfndr_flush_locations();
delete_option( 'gwc_lfndr_schema' );

$gwc_lfndr_failed_any = ! empty( $GLOBALS['gwc_lfndr_failed'] );
echo $gwc_lfndr_failed_any ? "\nFAILURES\n" : "\nALL PASSED\n";

/* Exit non-zero so a failure fails the job. Printing FAILURES and returning 0
 * is how a red script reads green to anything that only reads the exit code. */
if ( $gwc_lfndr_failed_any ) {
	exit( 1 );
}
