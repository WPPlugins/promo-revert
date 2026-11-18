( function () {
	'use strict';
	var config = window.promoRevertNotices;
	if ( ! config ) { return; }
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.pr-dismissible-notice .notice-dismiss' );
		if ( ! button ) { return; }
		var notice = button.closest( '.pr-dismissible-notice' );
		var body = new FormData();
		body.append( 'action', 'promo_revert_dismiss_notice' );
		body.append( 'key', notice.getAttribute( 'data-pr-notice' ) || '' );
		body.append( '_ajax_nonce', config.nonce );
		window.fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } );
	} );
}() );
