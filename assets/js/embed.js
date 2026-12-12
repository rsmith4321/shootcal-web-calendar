/* ShootCal hosted frames: resize and match host theme for each instance independently, without inline scripts. */
( function () {
	'use strict';
	var origin = 'https://api.shootcal.com';
	var selector = 'iframe[data-shootcal-embed]';

	function bgTheme( element ) {
		if ( ! element || typeof window.getComputedStyle !== 'function' ) return '';
		try {
			var cs = window.getComputedStyle( element );
			var bg = cs && cs.backgroundColor;
			var m = typeof bg === 'string' && bg.match( /^rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)(?:\s*,\s*([0-9.]+))?\s*\)$/ );
			if ( ! m ) return '';
			if ( m[ 4 ] !== undefined && parseFloat( m[ 4 ] ) < 0.5 ) return '';
			var lum = 0.2126 * ( +m[ 1 ] / 255 ) + 0.7152 * ( +m[ 2 ] / 255 ) + 0.0722 * ( +m[ 3 ] / 255 );
			return lum < 0.45 ? 'dark' : 'light';
		} catch ( e ) {
			return '';
		}
	}

	function hostTheme( frame ) {
		var el = frame && frame.parentNode;
		while ( el && el.nodeType === 1 ) {
			var detected = bgTheme( el );
			if ( detected ) return detected;
			el = el.parentNode;
		}
		var docEl = document.documentElement;
		var body = document.body;
		var bodyBg = bgTheme( body ) || bgTheme( docEl );
		if ( bodyBg ) return bodyBg;
		var c = '';
		if ( typeof window.getComputedStyle === 'function' ) {
			try {
				c = ( docEl && window.getComputedStyle( docEl ).colorScheme ) || ( body && window.getComputedStyle( body ).colorScheme ) || '';
			} catch ( e ) { c = ''; }
		}
		c = String( c ).replace( /\bonly\b/g, '' ).trim();
		if ( c === 'dark' ) return 'dark';
		if ( c === 'light' ) return 'light';
		return typeof window.matchMedia === 'function' && window.matchMedia( '(prefers-color-scheme: dark)' ).matches ? 'dark' : 'light';
	}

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
		if ( ! data ) return;
		var frames = document.querySelectorAll( selector );
		if ( data.shootcalThemeReady === 1 ) {
			for ( var j = 0; j < frames.length; j++ ) {
				var target = frames[ j ];
				if ( event.source !== target.contentWindow ) continue;
				target.contentWindow.postMessage( { shootcalTheme: 1, theme: hostTheme( target ) }, origin );
				return;
			}
			return;
		}
		if ( ! data.shootcalEmbed ) return;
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
