/* Sealmark: Existing images (bulk jobs) and Status (self-test). No external requests. */
( function ( $ ) {
	'use strict';

	var cfg = window.sealmarkAdmin || { text: {} };
	var t = cfg.text;

	function fmt( text ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		return text.replace( /%(\d)\$s/g, function ( m, n ) {
			return args[ n - 1 ];
		} );
	}

	// ------------------------------------------------------------- bulk
	var $bulk = $( '.sealmark-bulk' );
	if ( $bulk.length ) {
		var nonce = $bulk.data( 'nonce' );
		var $job = $bulk.find( '.sealmark-job' );
		var running = false;
		var stopAsked = false;

		var show = function ( p, state ) {
			if ( ! p ) {
				return;
			}
			$job.prop( 'hidden', false );
			var pct = p.total ? Math.round( 100 * p.pos / p.total ) : 100;
			$job.find( '.sealmark-job-title' ).text( p.finished ? t.jobDone : ( p.op === 'remove' ? t.jobRemove : t.jobApply ) );
			$job.find( '.sealmark-bar' ).attr( 'aria-valuenow', pct ).find( 'span' ).css( 'width', pct + '%' );
			var line = p.total ? fmt( t.jobCount, p.pos, p.total ) + ' — ' + fmt( t.jobCounts, p.counts.done, p.counts.skipped, p.counts.failed ) : t.jobNone;
			if ( state === 'paused' ) {
				line += ' ' + t.jobPaused;
			} else if ( state === 'waiting' ) {
				line = t.jobWaiting + ' ' + line;
			} else if ( state === 'network' ) {
				line += ' ' + t.jobNetwork;
			}
			$job.find( '.sealmark-job-count' ).text( line );
			$job.find( '[data-sealmark-continue]' ).prop( 'hidden', running || p.finished );
			$job.find( '[data-sealmark-pause]' ).prop( 'hidden', ! running || p.finished );
			$job.find( '[data-sealmark-cancel]' ).prop( 'hidden', running );
			$bulk.find( '[data-sealmark-job]' ).prop( 'disabled', running );
			var $list = $job.find( '.sealmark-problems ul' ).empty();
			$.each( p.problems || [], function ( i, item ) {
				var $li = $( '<li>' );
				$li.append( item.url ? $( '<a>' ).attr( 'href', item.url ).text( item.title ) : $( '<strong>' ).text( item.title ) );
				$li.append( document.createTextNode( ': ' + item.reason ) );
				$list.append( $li );
			} );
			$job.find( '.sealmark-problems' ).prop( 'hidden', ! ( p.problems && p.problems.length ) );
		};

		var step = function () {
			$.post( window.ajaxurl, { action: 'sealmark_job_step', nonce: nonce } )
				.done( function ( r ) {
					if ( ! r || ! r.success ) {
						running = false;
						$job.find( '.sealmark-job-count' ).text( r && r.data && r.data.message ? r.data.message : t.jobNetwork );
						return;
					}
					$job.data( 'last', r.data );
					if ( r.data.finished || stopAsked ) {
						running = false;
						show( r.data, r.data.finished ? 'done' : 'paused' );
						return;
					}
					show( r.data, 'running' );
					step();
				} )
				.fail( function () {
					running = false;
					show( $job.data( 'last' ), 'network' );
				} );
		};

		var run = function () {
			running = true;
			stopAsked = false;
			show( $job.data( 'last' ), 'running' );
			step();
		};

		$bulk.on( 'click', '[data-sealmark-job]', function () {
			var op = $( this ).data( 'sealmark-job' );
			if ( ! window.confirm( op === 'remove' ? t.confirmRem : t.confirmAll ) ) {
				return;
			}
			$.post( window.ajaxurl, { action: 'sealmark_job_start', nonce: nonce, op: op } ).done( function ( r ) {
				if ( r && r.success ) {
					$job.data( 'last', r.data );
					if ( r.data.total ) {
						run();
					} else {
						show( r.data, 'done' );
					}
				}
			} );
		} );
		$bulk.on( 'click', '[data-sealmark-continue]', run );
		$bulk.on( 'click', '[data-sealmark-pause]', function () {
			stopAsked = true;
		} );
		$bulk.on( 'click', '[data-sealmark-cancel]', function () {
			$.post( window.ajaxurl, { action: 'sealmark_job_cancel', nonce: nonce } ).done( function () {
				$job.prop( 'hidden', true );
			} );
		} );

		var saved = $bulk.data( 'job' );
		if ( saved && typeof saved === 'object' ) {
			$job.data( 'last', saved );
			// Arriving from the Media Library "Bulk actions" menu: start at once.
			if ( /[?&]run=1/.test( window.location.search ) && ! saved.finished ) {
				run();
			} else {
				show( saved, saved.finished ? 'done' : 'waiting' );
			}
		}
	}

	// -------------------------------------------------------- self-test
	var $status = $( '.sealmark-status' );
	$status.on( 'click', '[data-sealmark-selftest]', function () {
		var $btn = $( this ).prop( 'disabled', true );
		var $box = $status.find( '.sealmark-selftest' ).prop( 'hidden', false );
		var $steps = $box.find( '.sealmark-steps' ).empty();
		$box.find( '.sealmark-selftest-img' ).prop( 'hidden', true );
		$.post( window.ajaxurl, { action: 'sealmark_selftest', nonce: $status.data( 'nonce' ) } )
			.done( function ( r ) {
				if ( ! r || ! r.success ) {
					$steps.append( $( '<li class="is-bad">' ).text( t.testFail ) );
					return;
				}
				$.each( r.data.steps, function ( i, s ) {
					$steps.append( $( '<li>' ).addClass( s.ok ? 'is-ok' : 'is-bad' ).text( s.text ) );
				} );
				if ( r.data.image ) {
					$box.find( '.sealmark-selftest-img' ).attr( 'src', r.data.image ).prop( 'hidden', false );
				}
			} )
			.fail( function () {
				$steps.append( $( '<li class="is-bad">' ).text( t.testFail ) );
			} )
			.always( function () {
				$btn.prop( 'disabled', false );
			} );
	} );
}( jQuery ) );
