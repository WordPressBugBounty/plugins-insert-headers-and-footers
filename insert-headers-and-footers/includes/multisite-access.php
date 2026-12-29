<?php
/**
 * Multisite access gate: sub-site users need unfiltered_html, super admin status or a network opt-in to use WPCode.
 *
 * @package WPCode
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'map_meta_cap', 'wpcode_multisite_map_meta_cap', PHP_INT_MAX, 4 );
add_action( 'set_user_role', 'wpcode_multisite_reset_access_cache', 10, 0 );
add_action( 'add_user_role', 'wpcode_multisite_reset_access_cache', 10, 0 );
add_action( 'remove_user_role', 'wpcode_multisite_reset_access_cache', 10, 0 );
add_action( 'granted_super_admin', 'wpcode_multisite_reset_access_cache', 10, 0 );
add_action( 'revoked_super_admin', 'wpcode_multisite_reset_access_cache', 10, 0 );

/**
 * The WPCode capabilities the multisite gate protects.
 *
 * @return string[]
 */
function wpcode_multisite_gated_capabilities() {
	return array_merge(
		wpcode_custom_capabilities_keys(),
		array(
			'wpcode_edit_snippets',
			'wpcode_activate_snippets',
			'wpcode_manage_settings',
		)
	);
}

/**
 * Whether a capability check is one the multisite gate protects.
 *
 * Matches WPCode capabilities, block snippet capabilities, checks mapped to the snippet
 * primitives, and post checks on snippets (by ID or post object), which Access maps to an
 * empty list. Never matches unfiltered_html.
 *
 * @param string   $cap  Capability being checked.
 * @param string[] $caps Primitive capabilities the check was mapped to.
 * @param array    $args Adds context to the capability check, typically starting with an object ID or post.
 *
 * @return bool
 */
function wpcode_multisite_is_gated_check( $cap, $caps, $args ) {
	if ( 'unfiltered_html' === $cap ) {
		return false;
	}

	if ( in_array( $cap, wpcode_multisite_gated_capabilities(), true ) || false !== strpos( $cap, 'wpcodeblock' ) ) {
		return true;
	}

	if ( array_intersect( (array) $caps, array( 'wpcode_edit_snippets', 'wpcode_activate_snippets' ) ) ) {
		return true;
	}

	if ( in_array( $cap, array( 'edit_post', 'delete_post', 'read_post', 'publish_post' ), true ) && ! empty( $args[0] ) ) {
		$post = get_post( $args[0] );

		return $post && in_array( $post->post_type, array( 'wpcode', 'wpcode-blocks' ), true );
	}

	return false;
}

/**
 * Shared state for the access helpers: per blog and user caches plus the recursion guard.
 *
 * @return array Keys: restricted, unfiltered (keyed "blog_id:user_id") and guard (keyed by user ID).
 */
function &wpcode_multisite_access_state() {
	static $state = array(
		'restricted' => array(),
		'unfiltered' => array(),
		'guard'      => array(),
	);

	return $state;
}

/**
 * Clear the cached access answers, for example after a role change.
 *
 * @return void
 */
function wpcode_multisite_reset_access_cache() {
	$state = &wpcode_multisite_access_state();

	$state['restricted'] = array();
	$state['unfiltered'] = array();
}

/**
 * Whether the user holds unfiltered_html on the current site, from a real capability check.
 *
 * A nested call made while the check runs returns false, so the user counts as restricted
 * until the check finishes. Results are cached per site and user once init has fired.
 *
 * @param int $user_id The user ID.
 *
 * @return bool
 */
function wpcode_multisite_user_has_unfiltered_html( $user_id ) {
	$user_id = (int) $user_id;
	$state   = &wpcode_multisite_access_state();

	if ( ! empty( $state['guard'][ $user_id ] ) ) {
		return false;
	}

	$key = get_current_blog_id() . ':' . $user_id;
	if ( isset( $state['unfiltered'][ $key ] ) ) {
		return $state['unfiltered'][ $key ];
	}

	$state['guard'][ $user_id ] = true;
	try {
		$result = user_can( $user_id, 'unfiltered_html' );
	} finally {
		unset( $state['guard'][ $user_id ] );
	}

	if ( did_action( 'init' ) ) {
		$state['unfiltered'][ $key ] = $result;
	}

	return $result;
}

/**
 * Whether the multisite gate denies WPCode to this user on the current site.
 *
 * True for users who are not super admins, are not opted in through the
 * `wpcode_multisite_allow_site_admins` filter and lack unfiltered_html. User 0 is never
 * restricted: deploys run as user 0 and are authorized by the library connection instead.
 *
 * @param int $user_id The user ID.
 *
 * @return bool
 */
function wpcode_is_multisite_restricted_user( $user_id ) {
	$user_id = (int) $user_id;

	if ( ! is_multisite() || empty( $user_id ) ) {
		return false;
	}

	$state = &wpcode_multisite_access_state();
	$key   = get_current_blog_id() . ':' . $user_id;
	if ( isset( $state['restricted'][ $key ] ) ) {
		return $state['restricted'][ $key ];
	}

	// A result computed inside the unfiltered_html check is provisional.
	$guarded = ! empty( $state['guard'][ $user_id ] );

	/**
	 * Allow a multisite user who is not a super admin and lacks unfiltered_html to use WPCode.
	 *
	 * Add callbacks before `init`: from `init` on, results are cached per site and user.
	 * Callbacks must not call user_can() or current_user_can(), as they re-enter this gate.
	 *
	 * @param bool $allow   Whether to allow the user. Default false.
	 * @param int  $user_id The user ID.
	 */
	$restricted = ! is_super_admin( $user_id )
		&& ! apply_filters( 'wpcode_multisite_allow_site_admins', false, $user_id )
		&& ! wpcode_multisite_user_has_unfiltered_html( $user_id );

	if ( ! $guarded && did_action( 'init' ) ) {
		$state['restricted'][ $key ] = $restricted;
	}

	return $restricted;
}

/**
 * Final multisite gate for WPCode capabilities, hooked last on map_meta_cap.
 *
 * On multisite, a gated check (see wpcode_multisite_is_gated_check()) by a restricted user
 * (see wpcode_is_multisite_restricted_user()) maps to do_not_allow, so no earlier grant can
 * undo it. User 0 is exempt because library deploys run as user 0. Every other check, and
 * every check on a single site, returns $caps unchanged.
 *
 * @param string[] $caps    Primitive capabilities required of the user.
 * @param string   $cap     Capability being checked.
 * @param int      $user_id The user ID.
 * @param array    $args    Adds context to the capability check, typically starting with an object ID.
 *
 * @return string[]
 */
function wpcode_multisite_map_meta_cap( $caps, $cap, $user_id, $args ) {
	if ( is_multisite() && wpcode_multisite_is_gated_check( $cap, $caps, $args ) && wpcode_is_multisite_restricted_user( $user_id ) ) {
		return array( 'do_not_allow' );
	}

	return $caps;
}
