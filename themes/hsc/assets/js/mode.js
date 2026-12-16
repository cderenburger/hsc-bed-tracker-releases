/**
 * Dark mode button in the header.
 *
 * The site is light for everyone (whatever the device setting) until someone
 * presses the button. Their choice is kept in this browser (localStorage) and
 * set on <html data-theme="dark"> by a tiny script in the page head, so the
 * page never flashes the wrong colors. Without JavaScript the button stays
 * hidden and the site stays light.
 */
( function () {
	'use strict';
	var KEY = 'hsc-theme';
	var root = document.documentElement;

	function isDark() {
		return root.getAttribute( 'data-theme' ) === 'dark';
	}

	function sync() {
		var dark = isDark();
		document.querySelectorAll( '.hsc-mode' ).forEach( function ( button ) {
			button.setAttribute( 'aria-pressed', dark ? 'true' : 'false' );
		} );
	}

	document.querySelectorAll( '.hsc-mode' ).forEach( function ( button ) {
		button.hidden = false;
		button.addEventListener( 'click', function () {
			var next = isDark() ? 'light' : 'dark';
			root.setAttribute( 'data-theme', next );
			try {
				window.localStorage.setItem( KEY, next );
			} catch ( e ) {
				// Private browsing can block storage: the change still applies to this page.
			}
			sync();
		} );
		// Escape hides the "Dark mode" tooltip until the pointer or focus leaves (WCAG 1.4.13).
		button.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'Escape' ) {
				button.classList.add( 'is-quiet' );
			}
		} );
		[ 'blur', 'mouseleave' ].forEach( function ( type ) {
			button.addEventListener( type, function () {
				button.classList.remove( 'is-quiet' );
			} );
		} );
	} );

	sync();
}() );
