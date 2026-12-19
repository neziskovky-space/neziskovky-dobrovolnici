<?php
/**
 * CI only (copied to mu-plugins): what the real site gets from its own setup (ACF / Ultimate Member):
 * post types `ponuka` / `organizacia` with their own capability types, and the org manager role.
 */
add_action(
	'init',
	function () {
		foreach ( array( 'ponuka' => 'ponuky', 'organizacia' => 'organizacie' ) as $type => $plural ) {
			if ( ! post_type_exists( $type ) ) {
				register_post_type( $type, array( 'public' => true, 'label' => $type, 'capability_type' => array( $type, $plural ), 'map_meta_cap' => true ) );
			}
		}
		if ( ! get_role( 'um_custom_role_2' ) ) {
			add_role( 'um_custom_role_2', 'Org manager', array( 'read' => true ) );
		}
		if ( ! get_role( 'um_custom_role_1' ) ) {
			add_role( 'um_custom_role_1', 'Volunteer', array( 'read' => true ) );
		}
	},
	0
);
