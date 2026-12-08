/* Sealmark settings screen. No external requests. */
( function ( $ ) {
	'use strict';

	var cfg = window.sealmarkAdmin || { presets: {}, max: 20, text: {} };
	var $list = $( '.sealmark-list' );
	var dirty = false;

	function nextIndex() {
		var i = parseInt( $list.attr( 'data-next-index' ), 10 ) || 0;
		$list.attr( 'data-next-index', i + 1 );
		return 'n' + i;
	}

	function refreshEmpty() {
		$( '.sealmark-empty' ).prop( 'hidden', $list.children( '.sealmark-card' ).length > 0 );
	}

	function addCard( type, values ) {
		if ( $list.children( '.sealmark-card' ).length >= cfg.max ) {
			window.alert( cfg.text.tooMany );
			return null;
		}
		var html = $( '#sealmark-card-template' ).html().replace( /__i__/g, nextIndex() );
		var $card = $( html );
		$card.attr( 'data-type', type ).find( '.sealmark-type' ).val( type );
		$card.find( '[name$="[id]"]' ).val( '' );
		values = values || {};
		$.each( values, function ( key, value ) {
			var $field = $card.find( '[name$="[' + key + ']"]' ).not( '[type=range]' );
			$field.val( value ).trigger( 'input' );
		} );
		$list.append( $card );
		initCard( $card );
		refreshEmpty();
		dirty = true;
		$card.find( type === 'text' ? '.sealmark-text' : '[data-sealmark-logo]' ).trigger( 'focus' );
		return $card;
	}

	function initCard( $card ) {
		var $hidden = $card.find( '.sealmark-color' );
		var $pick = $card.find( '.sealmark-color-pick' );
		var $modes = $card.find( '.sealmark-color-mode' );

		function syncColor() {
			var mode = $modes.filter( ':checked' ).val();
			$hidden.val( mode === 'fixed' ? $pick.val() : 'auto' );
			$pick.prop( 'disabled', mode !== 'fixed' );
		}
		$modes.on( 'change', syncColor );
		$pick.on( 'input change', function () {
			$modes.filter( '[value=fixed]' ).prop( 'checked', true );
			syncColor();
		} );
		syncColor();
	}

	// Add buttons and presets.
	$( '[data-sealmark-add]' ).on( 'click', function () {
		addCard( $( this ).data( 'sealmark-add' ) );
	} );
	$( '[data-sealmark-preset]' ).on( 'click', function () {
		var preset = cfg.presets[ $( this ).data( 'sealmark-preset' ) ];
		if ( preset ) {
			addCard( 'text', preset );
		}
	} );

	// Card tools.
	$list.on( 'click', '[data-sealmark-delete]', function () {
		if ( window.confirm( cfg.text.confirmDel ) ) {
			$( this ).closest( '.sealmark-card' ).remove();
			refreshEmpty();
			dirty = true;
		}
	} );
	$list.on( 'click', '[data-sealmark-move]', function () {
		var $card = $( this ).closest( '.sealmark-card' );
		if ( $( this ).data( 'sealmark-move' ) === 'up' ) {
			$card.prev( '.sealmark-card' ).before( $card );
		} else {
			$card.next( '.sealmark-card' ).after( $card );
		}
		$( this ).trigger( 'focus' );
		dirty = true;
	} );

	// Slider and number box stay equal.
	$( document ).on( 'input change', '[data-sealmark-sync]', function () {
		$( this ).closest( '.sealmark-range-row' ).find( '[data-sealmark-sync]' ).not( this ).val( this.value );
	} );

	// Logo picker (WordPress media window).
	$list.on( 'click', '[data-sealmark-logo]', function () {
		var $card = $( this ).closest( '.sealmark-card' );
		var frame = wp.media( {
			title: cfg.text.chooseLogo,
			button: { text: cfg.text.useLogo },
			library: { type: [ 'image/png', 'image/webp', 'image/jpeg' ] },
			multiple: false
		} );
		frame.on( 'select', function () {
			var file = frame.state().get( 'selection' ).first().toJSON();
			var url = file.sizes && file.sizes.medium ? file.sizes.medium.url : file.url;
			$card.find( '.sealmark-logo-id' ).val( file.id );
			$card.find( '.sealmark-logo-preview' ).empty().append( $( '<img class="sealmark-logo-img" alt="">' ).attr( 'src', url ) );
			if ( ! $card.find( '.sealmark-name' ).val() && file.title ) {
				$card.find( '.sealmark-name' ).val( file.title );
			}
			$card.trigger( 'sealmark:logo' );
			if ( file.mime !== 'image/png' && file.mime !== 'image/webp' ) {
				window.alert( cfg.text.notPng );
			}
			dirty = true;
		} );
		frame.open();
	} );

	$( '.sealmark-card' ).each( function () {
		initCard( $( this ) );
	} );

	// Live preview: redraw shortly after each change.
	var $preview = $( '.sealmark-preview' );
	var previewPhoto = 0;
	var previewTimer = null;
	var previewRequest = null;

	function renderPreview() {
		if ( ! $preview.length ) {
			return;
		}
		var data = $( '.sealmark-form' ).serializeArray().filter( function ( field ) {
			return field.name.indexOf( 'sealmark[watermarks]' ) === 0;
		} );
		data.push( { name: 'action', value: 'sealmark_preview' } );
		data.push( { name: 'nonce', value: cfg.nonce } );
		data.push( { name: 'photo', value: previewPhoto } );
		if ( previewRequest ) {
			previewRequest.abort();
		}
		$preview.addClass( 'is-loading' );
		previewRequest = $.post( cfg.ajaxUrl, $.param( data ) )
			.done( function ( response ) {
				if ( response && response.success ) {
					$preview.find( '.sealmark-preview-img' ).attr( 'src', response.data.image ).prop( 'hidden', false );
					$preview.find( '.sealmark-preview-msg' ).text( response.data.message || '' );
				} else {
					$preview.find( '.sealmark-preview-msg' ).text( response && response.data && response.data.message ? response.data.message : cfg.text.previewFail );
				}
			} )
			.fail( function ( xhr, status ) {
				if ( status !== 'abort' ) {
					$preview.find( '.sealmark-preview-msg' ).text( cfg.text.previewFail );
				}
			} )
			.always( function () {
				$preview.removeClass( 'is-loading' );
			} );
	}

	function schedulePreview() {
		window.clearTimeout( previewTimer );
		previewTimer = window.setTimeout( renderPreview, 350 );
	}

	$( '.sealmark-form' ).on( 'input change', schedulePreview );
	$list.on( 'click', '[data-sealmark-delete], [data-sealmark-move]', schedulePreview );
	$( '[data-sealmark-add], [data-sealmark-preset]' ).on( 'click', schedulePreview );
	$list.on( 'sealmark:logo', schedulePreview );

	$( '[data-sealmark-preview-photo]' ).on( 'click', function () {
		var frame = wp.media( {
			title: cfg.text.choosePhoto,
			button: { text: cfg.text.usePhoto },
			library: { type: 'image' },
			multiple: false
		} );
		frame.on( 'select', function () {
			previewPhoto = frame.state().get( 'selection' ).first().get( 'id' );
			$( '[data-sealmark-preview-sample]' ).prop( 'hidden', false );
			renderPreview();
		} );
		frame.open();
	} );
	$( '[data-sealmark-preview-sample]' ).on( 'click', function () {
		previewPhoto = 0;
		$( this ).prop( 'hidden', true );
		renderPreview();
	} );
	renderPreview();

	// Warn before leaving with unsaved changes.
	$( '.sealmark-form' ).on( 'input change', function () {
		dirty = true;
	} ).on( 'submit', function () {
		dirty = false;
		// Number boxes are the real fields; sliders have no name.
	} );
	$( window ).on( 'beforeunload', function () {
		return dirty ? cfg.text.unsaved : undefined;
	} );
}( jQuery ) );
