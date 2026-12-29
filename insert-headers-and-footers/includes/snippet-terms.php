<?php
/**
 * One-time restore of tampered snippet type and location term slugs.
 *
 * @package wpcode
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'wpcode_before_version_update', 'wpcode_maybe_restore_snippet_terms' );
// After the install routine at priority 10, so the restore runs on the same request.
add_action( 'admin_init', 'wpcode_run_pending_snippet_terms_restore', 20 );
add_action( 'admin_init', 'wpcode_run_pending_network_snippet_cache_rebuild', 20 );

/**
 * Schedule the snippet terms restore for this site, when updating from a version before 2.4.4.
 *
 * The update saves the new version right after this hook, so the restore is only flagged here
 * and runs from admin_init, where it can wait for a request in the site's own snippet context.
 *
 * @param array $activated The activation data, with the previous version.
 *
 * @return void
 */
function wpcode_maybe_restore_snippet_terms( $activated ) {
	if ( ! empty( $activated['version'] ) && version_compare( $activated['version'], '2.4.4', '>=' ) ) {
		return;
	}

	update_option( 'wpcode_restore_snippet_terms', 1, true );
}

/**
 * Run the flagged snippet terms restore, outside network snippet requests.
 *
 * With the Multisite addon, network admin and network ajax requests load network snippets,
 * so a cache rebuild there would write the wrong snippets to this site's cache.
 *
 * @return void
 */
function wpcode_run_pending_snippet_terms_restore() {
	if ( ! get_option( 'wpcode_restore_snippet_terms' ) || 'wpcode' !== wpcode_get_post_type() ) {
		return;
	}

	// Only the request that deletes the flag runs the restore, so concurrent requests do not overlap.
	if ( ! delete_option( 'wpcode_restore_snippet_terms' ) ) {
		return;
	}
	wpcode_restore_snippet_terms();
}

/**
 * Rebuild the network snippet cache after the main site's terms were restored.
 *
 * Network snippets use the main site's terms, and their cache can only be built in a network
 * request (Multisite addon), so the main site's restore flags it for the next one.
 *
 * Only a network request on the main site rebuilds it: network admin URLs also load on other sites,
 * for any logged-in user, and a build there reads that site's tables and empties the cache.
 *
 * @return void
 */
function wpcode_run_pending_network_snippet_cache_rebuild() {
	if ( ! is_multisite() || ! is_main_site() || ! function_exists( 'wpcode_multisite' ) || 'wpcode_mu_snippet' !== wpcode_get_post_type() ) {
		return;
	}
	if ( ! get_site_option( 'wpcode_mu_rebuild_snippet_cache' ) || ! delete_site_option( 'wpcode_mu_rebuild_snippet_cache' ) ) {
		return;
	}
	wpcode_multisite()->cache->cache_all_loaded_snippets();
}

/**
 * Restore every type and location term whose name differs from its slug.
 *
 * WPCode creates these terms with name equal to slug, so a difference means the name or slug was
 * edited. A name that reads as the term's own slug, such as a case change, means only the name was
 * edited: the term keeps its slug and gets its name set back to it. So does a php or universal term
 * whose name is not a WPCode type, such as "PHP Snippets", when it is the only changed type term.
 * When an unchanged term holds the slug the name reads as, that slug was never this term's, since
 * slugs are unique: the term keeps its slug the same way. Otherwise the slug is set back from the name.
 *
 * A term is skipped when that would be unsafe or not possible. A type term with a php or universal
 * slug is skipped while another changed term reads as that type: one of them was moved, and a swap of
 * the names looks the same as a swap of the slugs, so neither can be trusted. When the slug is set
 * back from the name, a type term is never moved onto or off php or universal, so such a term is skipped
 * too, as are an empty name and a slug another changed term took first.
 *
 * A skipped term keeps a temporary name and slug, so a later save creates a clean term instead of
 * reusing it, and the active snippets of a skipped type term are set to draft, network snippets
 * included. The temporary value has a random suffix per run, so no term can claim it ahead. The snippet
 * cache is rebuilt only when a term was changed, and on the main site of a network the network snippet
 * cache is flagged for a rebuild too.
 *
 * @return array Term ids, keyed by "restored" and "skipped".
 */
function wpcode_restore_snippet_terms() {
	$result = array(
		'restored' => array(),
		'skipped'  => array(),
	);
	$terms  = array();
	foreach ( array( 'wpcode_type', 'wpcode_location' ) as $taxonomy ) {
		$terms = array_merge( $terms, wpcode_get_tampered_snippet_terms( $taxonomy ) );
	}
	if ( empty( $terms ) ) {
		return $result;
	}

	// Move every term out of the way first, so swapped slugs do not collide.
	$suffix = strtolower( wp_generate_password( 8, false ) );
	foreach ( $terms as $term ) {
		wp_update_term( $term->term_id, $term->taxonomy, array( 'slug' => 'wpcode-temp-' . $term->term_id . '-' . $suffix ) );
	}

	// The type term slugs WPCode creates; keep in step with WPCode_Snippet_Execute::load_types().
	$type_slugs    = array( 'html', 'text', 'blocks', 'css', 'scss', 'js', 'php', 'universal' );
	$code_slugs    = array( 'php', 'universal' );
	$ids           = wp_list_pluck( $terms, 'term_id' );
	$reads         = array();
	$changed_types = 0;
	foreach ( $terms as $term ) {
		$key            = $term->taxonomy . ':' . sanitize_title( $term->name );
		$reads[ $key ]  = isset( $reads[ $key ] ) ? $reads[ $key ] + 1 : 1;
		$changed_types += 'wpcode_type' === $term->taxonomy ? 1 : 0;
	}
	foreach ( $terms as $term ) {
		$target   = sanitize_title( $term->name );
		$is_type  = 'wpcode_type' === $term->taxonomy;
		$slug_key = $term->taxonomy . ':' . $term->slug;
		$others   = ( isset( $reads[ $slug_key ] ) ? $reads[ $slug_key ] : 0 ) - ( $target === $term->slug ? 1 : 0 );
		$is_code  = $is_type && in_array( $term->slug, $code_slugs, true );
		// A php or universal slug is in doubt while another changed term reads as that type: one of them was moved.
		$in_doubt = $is_code && $others > 0;
		// WPCode only names type terms after a type, so another name on the only changed type term was a rename.
		$renamed  = $is_code && '' !== $target && ! in_array( $target, $type_slugs, true ) && 1 === $changed_types;
		$update   = null;
		if ( ! $in_doubt && '' !== $target && ( $target === $term->slug || $renamed ) ) {
			// Only the name changed, such as its case or a name that is not a type.
			$update = array(
				'name' => $term->slug,
				'slug' => $term->slug,
			);
		} elseif ( ! $in_doubt ) {
			$holder = '' === $target ? false : get_term_by( 'slug', $target, $term->taxonomy );
			if ( $holder && ! in_array( $holder->term_id, $ids, true ) ) {
				// The name cannot be this term's slug, so keep the slug and set the name back to it.
				$update = array(
					'name' => $term->slug,
					'slug' => $term->slug,
				);
			} elseif ( '' !== $target && ! ( $is_type && ( in_array( $target, $code_slugs, true ) || in_array( $term->slug, $code_slugs, true ) ) ) ) {
				// A type term never moves onto or off php or universal: either way, code could run or print as the wrong type.
				$update = array( 'slug' => $target );
			}
		}

		if ( $update ) {
			$updated = wp_update_term( $term->term_id, $term->taxonomy, $update );
			clean_term_cache( $term->term_id, $term->taxonomy );
			$current = get_term( $term->term_id, $term->taxonomy );
			if ( ! is_wp_error( $updated ) && $current instanceof WP_Term && $update['slug'] === $current->slug ) {
				$result['restored'][] = (int) $term->term_id;
				continue;
			}
		}

		// A term still named php would be matched again by wp_set_post_terms() on a later save.
		wp_update_term( $term->term_id, $term->taxonomy, array( 'name' => 'wpcode-temp-' . $term->term_id . '-' . $suffix ) );
		clean_term_cache( $term->term_id, $term->taxonomy );
		if ( $is_type ) {
			wpcode_deactivate_snippets_in_term( $term->term_id );
		}
		$result['skipped'][] = (int) $term->term_id;
	}

	wpcode_rebuild_snippet_cache_after_restore();
	if ( is_multisite() && is_main_site() ) {
		update_site_option( 'wpcode_mu_rebuild_snippet_cache', 1 );
	}

	return $result;
}

/**
 * Get every term of a snippet taxonomy whose name differs from its slug, reading the terms in pages.
 *
 * @param string $taxonomy The taxonomy name.
 *
 * @return WP_Term[]
 */
function wpcode_get_tampered_snippet_terms( $taxonomy ) {
	$tampered = array();
	$offset   = 0;
	do {
		$page = get_terms(
			array(
				'taxonomy'               => $taxonomy,
				'hide_empty'             => false,
				'orderby'                => 'term_id',
				'number'                 => 200,
				'offset'                 => $offset,
				'update_term_meta_cache' => false,
			)
		);
		if ( is_wp_error( $page ) ) {
			break;
		}
		foreach ( $page as $term ) {
			if ( $term->name !== $term->slug ) {
				$tampered[] = $term;
			}
		}
		$offset += 200;
	} while ( 200 === count( $page ) );

	return $tampered;
}

/**
 * Set the active snippets of a type term to draft, network snippets included.
 *
 * Writes the status directly: wp_update_post() would run the code through kses for users
 * without unfiltered_html, and force_deactivate() logs an error and is changed by Testing Mode.
 *
 * @param int $term_id The wpcode_type term id.
 *
 * @return void
 */
function wpcode_deactivate_snippets_in_term( $term_id ) {
	global $wpdb;

	$ids = get_objects_in_term( (int) $term_id, 'wpcode_type' );
	if ( is_wp_error( $ids ) ) {
		return;
	}
	foreach ( $ids as $id ) {
		// Network snippets (Multisite addon) live on the main site and use its terms.
		$post_type = get_post_type( (int) $id );
		if ( ! in_array( $post_type, array( 'wpcode', 'wpcode_mu_snippet' ), true ) ) {
			continue;
		}
		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time upgrade write, the cache is cleared below.
			$wpdb->posts,
			array( 'post_status' => 'draft' ),
			array(
				'ID'          => (int) $id,
				'post_type'   => $post_type,
				'post_status' => 'publish',
			)
		);
		if ( $updated ) {
			clean_post_cache( (int) $id );
		}
	}
}

/**
 * Rebuild the snippet cache and, with Pro file loading on, the snippet files and their index.
 *
 * Testing Mode's filters are removed while the cache is built, otherwise its staged code
 * would be written to the live cache when the current user can edit snippets.
 *
 * @return void
 */
function wpcode_rebuild_snippet_cache_after_restore() {
	$testing = class_exists( 'WPCode_Testing_Mode' ) ? WPCode_Testing_Mode::get_instance() : null;
	$load    = $testing && remove_filter( 'wpcode_load_snippet', array( $testing, 'load_snippet_from_testing_data' ) );
	$read    = $testing && remove_filter( 'pre_option_wpcode_snippets', array( $testing, 'maybe_filter_snippets' ) );

	try {
		wpcode()->cache->cache_all_loaded_snippets();
		if ( class_exists( 'WPCode_Snippets_File_Handler' ) && wpcode()->settings->get_option( 'php_load_as_file', false ) ) {
			// The files store the code type of their save, so regenerate them before the index.
			WPCode_Snippets_File_Handler::bulk_generate_php_files();
			WPCode_Snippets_File_Handler::build_index_file( true );
		}
	} finally {
		if ( $load ) {
			add_filter( 'wpcode_load_snippet', array( $testing, 'load_snippet_from_testing_data' ) );
		}
		if ( $read ) {
			add_filter( 'pre_option_wpcode_snippets', array( $testing, 'maybe_filter_snippets' ) );
		}
	}
}
