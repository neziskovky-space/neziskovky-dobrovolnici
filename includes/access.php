<?php
/**
 * Who may see and edit `ponuka` / `organizacia` in the admin.
 * Org managers (um_custom_role_2) are linked to organizations via user meta `organization`;
 * they may edit (not delete) their organizations and those organizations' ponuky.
 * Moved from the Code Snippets snippet "Volunteers Management".
 */

defined( 'ABSPATH' ) || exit;

const NVMS_MANAGER_ROLE = 'um_custom_role_2';

/** Grant CPT caps to managers and admins (only writes to the DB when something is missing). */
function nvms_add_caps() {
	$caps = array();
	foreach ( array( 'ponuka' => 'ponuky', 'organizacia' => 'organizacie' ) as $one => $many ) {
		array_push( $caps, "edit_$many", "read_$one", "delete_$one", "edit_$one", "edit_others_$many", "publish_$many", "read_private_$many", "delete_$many", "delete_private_$many", "delete_published_$many", "delete_others_$many", "edit_private_$many", "edit_published_$many" );
	}
	foreach ( array( NVMS_MANAGER_ROLE, 'administrator' ) as $name ) {
		$role = get_role( $name );
		if ( ! $role ) {
			continue;
		}
		foreach ( $caps as $cap ) {
			if ( ! $role->has_cap( $cap ) ) {
				$role->add_cap( $cap );
			}
		}
	}
}
add_action( 'init', 'nvms_add_caps' );

/** IDs of the organizations in the user's `organization` field. */
function nvms_user_org_ids( $user_id ) {
	return array_filter( array_map( 'intval', (array) get_user_meta( $user_id, 'organization', true ) ) );
}

/** Can this user edit this post because of their organization? */
function nvms_can_edit_via_org( $user_id, $post ) {
	$orgs = nvms_user_org_ids( $user_id );
	if ( ! $orgs ) {
		return false;
	}
	if ( 'ponuka' === $post->post_type ) {
		$post_orgs = array_filter( array_map( 'intval', (array) get_post_meta( $post->ID, 'organizacia', true ) ) );
		return (bool) array_intersect( $orgs, $post_orgs );
	}
	if ( 'organizacia' === $post->post_type ) {
		return in_array( (int) $post->ID, $orgs, true );
	}
	return false;
}

/** IDs of posts of this type the user may see in the admin list (own + their organizations'). */
function nvms_visible_ids( $user_id, $type ) {
	static $cache = array();
	if ( isset( $cache[ $type ][ $user_id ] ) ) {
		return $cache[ $type ][ $user_id ];
	}

	$base = array(
		'post_type'      => $type,
		'post_status'    => array_keys( get_post_stati() ),
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'no_found_rows'  => true,
	);
	$own   = get_posts( $base + array( 'author' => $user_id ) );
	$orgs  = nvms_user_org_ids( $user_id );
	$extra = array();

	if ( $orgs && 'organizacia' === $type ) {
		$extra = get_posts( $base + array( 'post__in' => $orgs ) ); // only IDs that really are organizacia posts
	}
	if ( $orgs && 'ponuka' === $type ) {
		$meta_query = array( 'relation' => 'OR' );
		foreach ( $orgs as $org_id ) {
			$meta_query[] = array( 'key' => 'organizacia', 'value' => '"' . $org_id . '"', 'compare' => 'LIKE' );
		}
		$extra = get_posts( $base + array( 'meta_query' => $meta_query ) );
	}

	return $cache[ $type ][ $user_id ] = array_values( array_unique( array_merge( $own, $extra ) ) );
}

/** Admin lists: non-admins see only their visible posts. */
add_action(
	'pre_get_posts',
	function ( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() || current_user_can( 'administrator' ) ) {
			return;
		}
		$type = $query->get( 'post_type' );
		if ( in_array( $type, array( 'organizacia', 'ponuka' ), true ) ) {
			$ids = nvms_visible_ids( get_current_user_id(), $type );
			$query->set( 'post__in', $ids ? $ids : array( 0 ) ); // array(0) = show nothing
		}
	}
);

/** Status counts above the admin list match what the user can see. */
add_filter(
	'wp_count_posts',
	function ( $counts, $type ) {
		if ( ! in_array( $type, array( 'organizacia', 'ponuka' ), true ) || current_user_can( 'administrator' ) ) {
			return $counts;
		}
		$status_counts = array_fill_keys( array_keys( get_post_stati() ), 0 );
		foreach ( nvms_visible_ids( get_current_user_id(), $type ) as $id ) {
			$status = get_post_status( $id );
			if ( isset( $status_counts[ $status ] ) ) {
				$status_counts[ $status ]++;
			}
		}
		return (object) $status_counts;
	},
	10,
	2
);

/** Org members may edit their org's ponuky / the org itself (maps edit_post to the type's edit_posts cap). */
add_filter(
	'map_meta_cap',
	function ( $caps, $cap, $user_id, $args ) {
		if ( 'edit_post' !== $cap || empty( $args[0] ) ) {
			return $caps;
		}
		$post = get_post( $args[0] );
		if ( $post && in_array( $post->post_type, array( 'ponuka', 'organizacia' ), true ) && nvms_can_edit_via_org( $user_id, $post ) ) {
			return array( get_post_type_object( $post->post_type )->cap->edit_posts );
		}
		return $caps;
	},
	10,
	4
);

/** Everyone except admins, the author, and org members (edit only) loses edit/delete on a post. */
add_filter(
	'user_has_cap',
	function ( $allcaps, $cap, $args ) {
		if ( ! isset( $args[2] ) || ! in_array( $args[0], array( 'edit_post', 'delete_post' ), true ) ) {
			return $allcaps;
		}
		$post    = get_post( $args[2] );
		$user_id = (int) $args[1];
		$user    = get_userdata( $user_id );
		if ( ! $post || ! $user || in_array( 'administrator', $user->roles, true ) || (int) $post->post_author === $user_id ) {
			return $allcaps;
		}
		if ( 'edit_post' === $args[0] && nvms_can_edit_via_org( $user_id, $post ) ) {
			return $allcaps;
		}
		$allcaps[ $cap[0] ] = false;
		return $allcaps;
	},
	10,
	3
);

/** ACF: the ponuka's organization picker offers only the user's organizations. */
add_filter(
	'acf/fields/relationship/query/name=organizacia',
	function ( $args ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			$orgs             = nvms_user_org_ids( get_current_user_id() );
			$args['post__in'] = $orgs ? $orgs : array( 0 );
		}
		return $args;
	}
);

/** Saving a ponuka assigns it to the current user's organizations. */
add_action(
	'acf/save_post',
	function ( $post_id ) {
		if ( 'ponuka' !== get_post_type( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$orgs = nvms_user_org_ids( get_current_user_id() );
		if ( $orgs ) {
			update_field( 'organizacia', $orgs, $post_id );
		}
	},
	20
);

/* ---------- Site admins managing users on multisite ---------- */

/** Multisite gives only super admins user-edit caps; let site admins (edit_users etc.) manage users. */
add_filter(
	'map_meta_cap',
	function ( $caps, $cap ) {
		$map = array(
			'edit_user'    => 'edit_users',
			'edit_users'   => 'edit_users',
			'delete_user'  => 'delete_users',
			'delete_users' => 'delete_users',
			'create_users' => 'create_users',
		);
		foreach ( $caps as $key => $capability ) {
			if ( 'do_not_allow' === $capability && isset( $map[ $cap ] ) ) {
				$caps[ $key ] = $map[ $cap ];
			}
		}
		return $caps;
	},
	1,
	2
);
remove_all_filters( 'enable_edit_any_user_configuration' );
add_filter( 'enable_edit_any_user_configuration', '__return_true' );

/** ...but never a super admin, and only users of this site. */
add_action(
	'admin_head',
	function () {
		global $profileuser;
		$screen = get_current_screen();
		$me     = get_current_user_id();
		if ( ! $screen || ! $profileuser || is_super_admin( $me ) || ! in_array( $screen->base, array( 'user-edit', 'user-edit-network' ), true ) ) {
			return;
		}
		$blog = get_current_blog_id();
		if ( is_super_admin( $profileuser->ID ) || ! is_user_member_of_blog( $profileuser->ID, $blog ) || ! is_user_member_of_blog( $me, $blog ) ) {
			wp_die( esc_html__( 'You do not have permission to edit this user.' ) );
		}
	},
	1
);
