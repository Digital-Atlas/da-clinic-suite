/* Clinic Suite — Reviews: "Load More Reviews" (no jQuery). Reads the site's own copy via /wp-json/dacs/v1/reviews. */
( function () {
	'use strict';
	if ( ! window.dacsReviews || ! window.fetch ) return;

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest ? e.target.closest( '.ffd-load-more-btn[data-subject]' ) : null;
		if ( ! btn || btn.disabled ) return;
		e.preventDefault();

		var wrap = btn.closest( '.ffd-reviews-scrollable' );
		var list = wrap && wrap.querySelector( '.ffd-reviews-list' );
		if ( ! list ) return;

		var label = btn.textContent;
		btn.disabled = true;
		btn.textContent = 'Loading…';

		var url = window.dacsReviews.endpoint
			+ ( window.dacsReviews.endpoint.indexOf( '?' ) === -1 ? '?' : '&' )
			+ 'subject=' + encodeURIComponent( btn.getAttribute( 'data-subject' ) )
			+ '&offset=' + encodeURIComponent( btn.getAttribute( 'data-offset' ) )
			+ '&count=' + encodeURIComponent( btn.getAttribute( 'data-count' ) );

		fetch( url, { credentials: 'omit', headers: { Accept: 'application/json' } } )
			.then( function ( r ) { if ( ! r.ok ) throw new Error( r.status ); return r.json(); } )
			.then( function ( data ) {
				list.insertAdjacentHTML( 'beforeend', data.html || '' );
				btn.setAttribute( 'data-offset', data.offset );
				if ( ! data.more ) {
					btn.parentNode.remove();
					return;
				}
				btn.disabled = false;
				btn.textContent = label;
			} )
			.catch( function () {
				btn.disabled = false;
				btn.textContent = 'Couldn’t load more. Try again';
			} );
	} );
} )();
