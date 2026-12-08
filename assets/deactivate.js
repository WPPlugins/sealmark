/* Sealmark: ask before deactivating while images still have watermarks. */
( function () {
	'use strict';

	var cfg = window.sealmarkDeactivate || {};
	var row = document.querySelector( 'tr[data-plugin="' + cfg.plugin + '"]' );
	var link = row ? row.querySelector( '.deactivate a' ) : null;
	var modal = document.getElementById( 'sealmark-deactivate' );
	if ( ! link || ! modal ) {
		return;
	}
	var go = modal.querySelector( '[data-sealmark-continue]' );

	function close() {
		modal.hidden = true;
		link.focus();
	}

	link.addEventListener( 'click', function ( event ) {
		event.preventDefault();
		go.setAttribute( 'href', link.getAttribute( 'href' ) );
		modal.hidden = false;
		modal.querySelector( '.button-primary' ).focus();
	} );
	modal.querySelector( '[data-sealmark-close]' ).addEventListener( 'click', close );
	modal.addEventListener( 'click', function ( event ) {
		if ( event.target === modal ) {
			close();
		}
	} );
	document.addEventListener( 'keydown', function ( event ) {
		if ( ! modal.hidden && event.key === 'Escape' ) {
			close();
		}
	} );
}() );
