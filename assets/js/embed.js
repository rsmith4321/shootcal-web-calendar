/* ShootCal hosted frames: resize each instance independently, without inline scripts. */
( function () {
	'use strict';
	var origin = 'https://api.shootcal.com';
	var selector = 'iframe[data-shootcal-embed]';

	function requestHeight( frame ) {
		// A lazy frame may still own its parent's initial blank document.
		var current = frame.contentDocument;
		if ( frame.contentWindow && ! ( current && current.URL === 'about:blank' ) ) {
			frame.contentWindow.postMessage( { shootcalEmbed: 1, requestHeight: true }, origin );
		}
	}

	window.addEventListener( 'message', function ( event ) {
		if ( event.origin !== origin ) return;
		var data = event.data;
		if ( ! data || ! data.shootcalEmbed ) return;
		var frames = document.querySelectorAll( selector );
		for ( var i = 0; i < frames.length; i++ ) {
			var frame = frames[ i ];
			if ( event.source !== frame.contentWindow ) continue;
			if ( typeof data.height === 'number' && Number.isFinite( data.height ) && data.height > 0 && data.height <= 20000 ) {
				frame.style.height = Math.ceil( data.height ) + 'px';
			}
			if ( data.scrollToTop === true ) {
				var top = frame.getBoundingClientRect().top;
				if ( top < 0 ) window.scrollBy( { top: top - 16, behavior: 'auto' } );
			}
			return;
		}
	} );

	// A fast child may report before this deferred script runs. Ask every
	// present frame for its current height after installing our listener.
	var frames = document.querySelectorAll( selector );
	for ( var i = 0; i < frames.length; i++ ) requestHeight( frames[ i ] );

	// A not-yet-loaded lazy frame arrives later, as can a dynamically printed
	// shortcode. Frame load does not bubble, so listen during capture.
	document.addEventListener( 'load', function ( event ) {
		var frame = event.target;
		if ( frame.matches && frame.matches( selector ) ) requestHeight( frame );
	}, true );
} )();
