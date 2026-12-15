<?php
/**
 * CI only (copied to mu-plugins): registers the site's post types the plugin relies on.
 * On the real sites `ponuka` and `organizacia` come from the site's own setup.
 */
add_action(
	'init',
	function () {
		foreach ( array( 'ponuka', 'organizacia' ) as $type ) {
			if ( ! post_type_exists( $type ) ) {
				register_post_type( $type, array( 'public' => true, 'label' => $type ) );
			}
		}
	},
	0
);
