( function () {
	'use strict';
	function restoreFocus() {
		var id = new URLSearchParams( window.location.search ).get( 'focus_campaign' );
		if ( ! id || ! /^\d+$/.test( id ) ) { return; }
		var target = document.getElementById( 'pr-campaign-' + id ) || document.querySelector( '.promo-revert .notice' );
		if ( target ) {
			target.setAttribute( 'tabindex', '-1' );
			target.focus();
		}
	}
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', restoreFocus, { once: true } );
	} else { restoreFocus(); }
}() );
