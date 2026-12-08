/**
 * WebP Studio admin UI.
 *
 * Plain ES5-compatible browser JavaScript with jQuery for requests, matching how
 * wp-admin already ships scripts. No build step, no framework: the project has none.
 *
 * Responsibilities:
 * - Tab navigation (roving tabindex, arrow keys, ARIA tablist pattern).
 * - Conversion status polling (fast while a job runs, slow when idle, paused when hidden).
 * - Lightening: pushes one batch at a time while a job is active and the page is visible.
 * - Quality / max size controls, presets and the debounced preview.
 * - Rewrite queue, purge of originals and backups, activity log.
 *
 * All server data arrives through the endpoints; nothing here invents state.
 */
( function ( $, wps ) {
	'use strict';

	if ( ! $ || ! wps ) {
		return;
	}

	var ajax = wps.ajaxUrl;
	var nonce = wps.nonce;
	var L = wps.l10n;

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	function post( action, data, done, fail ) {
		return $.ajax( {
			url: ajax,
			type: 'POST',
			dataType: 'json',
			data: $.extend( {
				action: action,
				_ajax_nonce: nonce
			}, data || {} )
		} ).done( function ( response ) {
			if ( response && response.success ) {
				done( response.data );
			} else if ( fail ) {
				fail( ( response && response.data ) ? response.data : L.genericError );
			}
		} ).fail( function () {
			if ( fail ) {
				fail( L.networkError );
			}
		} );
	}

	/** sprintf for the translated templates: %d, %s, %1$d, %2$s and %%. */
	function fmt( template ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var next = 0;

		return String( template ).replace( /%(?:(\d+)\$)?([ds%])/g, function ( match, position, type ) {
			if ( type === '%' ) {
				return '%';
			}
			return args[ position ? position - 1 : next++ ];
		} );
	}

	function one( count, singular, plural ) {
		return count === 1 ? singular : fmt( plural, count );
	}

	/** Feedback line beside the step that was acted on. */
	function say( name, message, isError ) {
		$( '[data-feedback="' + name + '"]' ).text( message || '' ).toggleClass( 'is-error', !! isError );
	}

	/** Runs one button action: disables it, reports beside the step, then calls back. */
	function run( $btn, action, data, feedback, onDone ) {
		$btn.prop( 'disabled', true );

		post( action, data, function ( res ) {
			$btn.prop( 'disabled', false );
			say( feedback, res.message );
			if ( onDone ) {
				onDone( res );
			}
		}, function ( message ) {
			$btn.prop( 'disabled', false );
			say( feedback, message, true );
		} );
	}

	function visible() {
		return ! document.hidden;
	}

	/* ------------------------------------------------------------------ */
	/* Tabs                                                                */
	/* ------------------------------------------------------------------ */

	function initTabs() {
		var $tabs = $( '.wps-nav__tab' );
		var $panels = $( '.wps-panel' );

		if ( ! $tabs.length ) {
			return;
		}

		function select( id, focus ) {
			$tabs.each( function () {
				var $tab = $( this );
				var selected = $tab.attr( 'data-tab' ) === id;
				$tab.attr( 'aria-selected', selected ? 'true' : 'false' );
				$tab.attr( 'tabindex', selected ? '0' : '-1' );
			} );

			$panels.each( function () {
				$( this ).prop( 'hidden', $( this ).attr( 'data-panel' ) !== id );
			} );

			if ( focus ) {
				$tabs.filter( '[data-tab="' + id + '"]' ).trigger( 'focus' );
			}

			try {
				window.sessionStorage.setItem( 'wps-tab', id );
			} catch ( e ) {
				// Storage unavailable; the default tab is fine.
			}
		}

		$tabs.on( 'click', function () {
			select( $( this ).attr( 'data-tab' ) );
		} );

		$tabs.on( 'keydown', function ( e ) {
			var index = $tabs.index( this );
			var next = null;

			if ( e.key === 'ArrowRight' || e.key === 'ArrowDown' ) {
				next = ( index + 1 ) % $tabs.length;
			} else if ( e.key === 'ArrowLeft' || e.key === 'ArrowUp' ) {
				next = ( index - 1 + $tabs.length ) % $tabs.length;
			} else if ( e.key === 'Home' ) {
				next = 0;
			} else if ( e.key === 'End' ) {
				next = $tabs.length - 1;
			}

			if ( next !== null ) {
				e.preventDefault();
				select( $tabs.eq( next ).attr( 'data-tab' ), true );
			}
		} );

		var initial = $tabs.filter( '[aria-selected="true"]' ).attr( 'data-tab' );
		try {
			var stored = window.sessionStorage.getItem( 'wps-tab' );
			// An id stored by an older version matches no tab and is ignored.
			if ( stored && $tabs.filter( '[data-tab="' + stored + '"]' ).length ) {
				initial = stored;
			}
		} catch ( e ) {
			// Ignore and keep the default.
		}

		select( initial );
	}

	/* ------------------------------------------------------------------ */
	/* Conversion status                                                   */
	/* ------------------------------------------------------------------ */

	var STATE_LABELS = {
		idle: L.stateIdle,
		preparing: L.statePreparing,
		queued: L.stateQueued,
		running: L.stateRunning,
		done: L.stateDone,
		done_with_issues: L.stateDoneWithIssues,
		failed: L.stateFailed,
		misconfigured: L.stateMisconfigured,
		unknown: L.stateUnknown
	};

	function isBusy( state ) {
		return state === 'running' || state === 'preparing' || state === 'queued';
	}

	/** Label and message only: safe to call without counters (connection lost). */
	function renderState( state, message ) {
		var $step = $( '[data-step="convert"]' );

		$step.find( '.wps-status' ).attr( 'data-state', state );
		$step.find( '.wps-status__label' ).text( STATE_LABELS[ state ] || state );
		// "Idle" already says everything the button below says.
		$step.find( '.wps-status__message' ).text( state === 'idle' ? '' : ( message || '' ) );
	}

	function renderStatus( data ) {
		var state = data.state || 'unknown';
		var $step = $( '[data-step="convert"]' );

		renderState( state, data.message );

		if ( typeof data.coverage === 'number' ) {
			$( '.wps-coverage__fill' ).css( 'width', data.coverage + '%' )
				.toggleClass( 'is-complete', data.coverage >= 100 );
			$( '.wps-coverage' ).attr( 'aria-valuenow', data.coverage );
			$( '.wps-summary__percent' ).text( data.coverage + '%' );
		}

		$( '[data-metric="total"]' ).text( data.total );
		$( '[data-metric="converted"]' ).text( data.converted );
		$( '[data-metric="pending"]' ).text( data.pending );

		$( '[data-tab-count-n]' ).text( data.pending );
		$( '[data-tab-count="pending"]' ).prop( 'hidden', ! ( data.pending > 0 ) );

		$( '[data-run="processed"]' ).text( data.processed );
		$( '[data-run="skipped"]' ).text( data.skipped );
		$( '[data-run="updated"]' ).text( data.updated || L.never );

		// A progress bar only makes sense with a stable total.
		var $job = $step.find( '[data-job="convert"]' );
		if ( data.runTotal > 0 ) {
			$job.prop( 'hidden', false );
			$job.find( '.wps-job__fill' ).css( 'width', Math.min( 100, Math.round( ( data.processed / data.runTotal ) * 100 ) ) + '%' );
			$job.find( '.wps-job__text' ).text( fmt( L.runProgress, data.processed, data.runTotal ) );
		} else {
			$job.prop( 'hidden', true );
		}

		// The button reflects the real state and never starts a second job.
		$step.find( '[data-action="convert"]' )
			.prop( 'disabled', isBusy( state ) || ! ( data.pending > 0 ) )
			.text( data.pending > 0 ? one( data.pending, L.convertOne, L.convertN ) : L.convertedAll );
	}

	/* ------------------------------------------------------------------ */
	/* Polling: fast while a job runs, slow otherwise                      */
	/* ------------------------------------------------------------------ */

	var POLL_FAST = 3000;
	var POLL_IDLE = 30000;
	var POLL_MAX = 60000;
	var pollTimer = null;
	var pollDelay = POLL_FAST;
	var lastRunSignature = '';

	function stopPolling() {
		if ( pollTimer ) {
			window.clearTimeout( pollTimer );
			pollTimer = null;
		}
	}

	function schedulePoll( delay ) {
		stopPolling();
		if ( ! visible() ) {
			return;
		}
		pollTimer = window.setTimeout( function () {
			refreshStatus( false );
		}, delay );
	}

	function refreshStatus( initial ) {
		if ( ! visible() ) {
			return;
		}

		post( 'wp_image_webp_converter_get_status', {}, function ( data ) {
			pollDelay = POLL_FAST;
			renderStatus( data );

			// A changed run identity means new log entries are likely.
			var signature = data.runId + ':' + data.cursor;
			if ( initial || signature !== lastRunSignature ) {
				lastRunSignature = signature;
				refreshLog();
			}

			schedulePoll( isBusy( data.state ) ? POLL_FAST : POLL_IDLE );
		}, function () {
			// A transport error is not a job failure. Back off and keep asking;
			// never restart work because the browser lost the connection.
			pollDelay = Math.min( POLL_MAX, pollDelay * 2 );
			renderState( 'unknown', L.connectionLost );
			schedulePoll( pollDelay );
		} );
	}

	/* ------------------------------------------------------------------ */
	/* Activity log                                                        */
	/* ------------------------------------------------------------------ */

	function refreshLog( page ) {
		page = page || 1;

		post( 'wp_image_webp_converter_get_history', { page: page }, function ( data ) {
			renderLog( data.entries || [], data, page > 1 );
		} );
	}

	function renderLog( entries, data, append ) {
		var $log = $( '.wps-log' );

		if ( ! append ) {
			$log.empty();
		}
		$log.children( '.wps-log__empty' ).remove();

		$.each( entries, function ( i, entry ) {
			var $li = $( '<li class="wps-log__entry"></li>' ).attr( 'data-level', entry.level );
			$li.append( $( '<span class="wps-log__meta"></span>' ).text( entry.time ) );
			$li.append( document.createTextNode( entry.message ) );
			$log.append( $li );
		} );

		if ( ! $log.children().length ) {
			$log.append( $( '<li class="wps-log__empty"></li>' ).text( L.noActivity ) );
		}

		var $more = $( '[data-action="more-log"]' );
		$more.attr( 'data-page', data.page );
		$more.prop( 'hidden', ! ( data.total > data.page * data.perPage ) );
	}

	/* ------------------------------------------------------------------ */
	/* Settings: quality, max size, presets, preview                       */
	/* ------------------------------------------------------------------ */

	function initSettings() {
		var $slider = $( '[data-control="quality-slider"]' );
		var $number = $( '[data-control="quality-number"]' );
		var $size = $( '[data-control="max-size"]' );

		if ( ! $slider.length ) {
			return;
		}

		var maxQuality = parseInt( $slider.attr( 'max' ), 10 ) || 95;
		var timer = null;
		var seq = 0;

		function syncPresets( target ) {
			var current = parseInt( $( '[data-control="' + target + '"]' ).val(), 10 );

			$( '[data-preset][data-target="' + target + '"]' ).each( function () {
				$( this ).attr( 'aria-pressed', parseInt( $( this ).attr( 'data-preset' ), 10 ) === current ? 'true' : 'false' );
			} );
		}

		function clampQuality( value ) {
			value = parseInt( value, 10 );
			if ( isNaN( value ) ) {
				value = 88;
			}
			return Math.max( 0, Math.min( maxQuality, value ) );
		}

		function applyQuality( value ) {
			value = clampQuality( value );
			$slider.val( value );
			$number.val( value );
			syncPresets( 'quality-number' );
			return value;
		}

		// The server turns 1-319 into 320 and anything above 10000 into 10000: say so
		// in the field instead of letting the saved value surprise the user.
		function clampSize() {
			var value = parseInt( $size.val(), 10 );

			if ( isNaN( value ) || value <= 0 ) {
				value = 0;
			} else {
				value = Math.max( 320, Math.min( 10000, value ) );
			}
			$size.val( value );
			syncPresets( 'max-size' );
		}

		function requestPreview( quality ) {
			var mine = ++seq;
			var $item = $( '[data-preview="figure"]' );
			var $status = $( '[data-preview="status"]' );

			$item.addClass( 'is-loading' );
			$status.text( L.previewGenerating );

			post( 'wp_image_webp_converter_preview', { quality: quality }, function ( data ) {
				// A slower earlier request must not overwrite a newer result.
				if ( mine !== seq ) {
					return;
				}

				$item.removeClass( 'is-loading' );
				$( '[data-preview="image"]' ).attr( 'src', data.url + '?t=' + Date.now() );
				$( '[data-preview="size"]' ).text( data.sizeLabel );

				var $delta = $( '[data-preview="delta"]' ).removeClass( 'is-good is-warn is-neutral' );

				if ( data.savings > 0 ) {
					$delta.addClass( 'is-good' ).text( fmt( L.previewSaving, data.savings, data.jpegLabel, data.sizeLabel ) );
				} else if ( data.savings < 0 ) {
					$delta.addClass( 'is-warn' ).text( fmt( L.previewHeavier, Math.abs( data.savings ), data.jpegLabel ) );
				} else {
					$delta.addClass( 'is-neutral' ).text( L.previewSame );
				}

				$status.text( '' );
			}, function ( message ) {
				if ( mine !== seq ) {
					return;
				}
				$item.removeClass( 'is-loading' );
				$status.text( message || L.previewFailed );
			} );
		}

		function schedulePreview( quality ) {
			window.clearTimeout( timer );
			timer = window.setTimeout( function () {
				requestPreview( quality );
			}, 350 );
		}

		$slider.on( 'input change', function () {
			schedulePreview( applyQuality( $( this ).val() ) );
		} );

		// While typing the field is left alone: only a valid value moves the slider,
		// presets and preview. It is normalised when the user is done ('change').
		$number.on( 'input', function () {
			var raw = $.trim( $( this ).val() );
			var value = parseInt( raw, 10 );

			if ( /^\d+$/.test( raw ) && value >= 0 && value <= maxQuality ) {
				$slider.val( value );
				syncPresets( 'quality-number' );
				schedulePreview( value );
			}
		} );

		$number.on( 'change', function () {
			schedulePreview( applyQuality( $( this ).val() ) );
		} );

		$size.on( 'input', function () {
			syncPresets( 'max-size' );
		} );
		$size.on( 'change', clampSize );

		$( '[data-preset]' ).on( 'click', function () {
			var $target = $( '[data-control="' + $( this ).attr( 'data-target' ) + '"]' );

			$target.val( $( this ).attr( 'data-preset' ) ).trigger( 'input' ).trigger( 'change' );
		} );

		$( '[data-control="delete-original"]' ).on( 'change', function () {
			$( '#wps-originals-warning' ).prop( 'hidden', $( '[data-control="delete-original"]:checked' ).val() !== '1' );
		} );

		// Unsaved-changes marker: the library actions always use the saved values.
		var $form = $( '[data-form="settings"]' );
		$form.on( 'input change', 'input', function () {
			$( '[data-role="dirty"]' ).text( L.unsavedChanges );
		} );

		applyQuality( $slider.val() );
		syncPresets( 'max-size' );
		requestPreview( clampQuality( $slider.val() ) );
	}

	/* ------------------------------------------------------------------ */
	/* Step 1: convert                                                     */
	/* ------------------------------------------------------------------ */

	function initConvert() {
		$( '[data-action="convert"]' ).on( 'click', function () {
			var $btn = $( this );
			var $step = $btn.closest( '[data-step]' );
			var count = parseInt( $( '[data-metric="pending"]' ).text(), 10 ) || 0;

			if ( count <= 0 ) {
				return;
			}

			// The run uses the SAVED settings, so the confirmation reads them from the
			// markup the server rendered, never from the form.
			var maxSize = parseInt( $step.attr( 'data-max-size' ), 10 ) || 0;
			var message = fmt( L.confirmConvert, count ) + ' ' + fmt( L.confirmQuality, parseInt( $step.attr( 'data-quality' ), 10 ) );

			if ( maxSize > 0 ) {
				message += ' ' + fmt( L.confirmMaxSize, maxSize );
			}
			if ( $step.attr( 'data-delete-original' ) === '1' ) {
				message += '\n\n' + L.confirmIrreversible;
			}

			if ( ! window.confirm( message ) ) {
				return;
			}

			$btn.prop( 'disabled', true );

			post( 'wp_image_webp_converter_start_run', {}, function ( data ) {
				say( 'convert', data.message );
				lastRunSignature = '';
				pollDelay = POLL_FAST;
				refreshStatus( true );
			}, function ( msg ) {
				$btn.prop( 'disabled', false );
				say( 'convert', msg, true );
			} );
		} );
	}

	/* ------------------------------------------------------------------ */
	/* Step 2: lighten                                                     */
	/* ------------------------------------------------------------------ */

	var lightenState = wps.lighten || {};
	var pumping = false;
	var pumpTimer = null;
	var pumpBackoff = 0;
	var looping = false;

	function lightenText( p ) {
		if ( ! p.active && ! ( p.checked > 0 ) && ! p.finished ) {
			return L.lightenNone;
		}

		var text = fmt( L.lightenProgress, p.checked, p.total, p.lightened, p.savedLabel );
		if ( p.failed > 0 ) {
			text += fmt( L.lightenFailed, p.failed );
		}

		var lead = p.active ? L.lightenRunning : ( p.finished ? L.lightenDone : L.lightenStopped );

		return lead + ' ' + text;
	}

	function renderLighten( p ) {
		if ( ! p ) {
			return;
		}
		lightenState = p;

		var $step = $( '[data-step="lighten"]' );
		var idle = ! p.active && ! ( p.checked > 0 ) && ! p.finished;

		$step.find( '[data-job="lighten"]' ).prop( 'hidden', idle );
		$step.find( '[data-job="lighten"] .wps-job__fill' ).css( 'width', ( p.percent || 0 ) + '%' );
		$step.find( '[data-lighten="text"]' ).text( lightenText( p ) );

		$( '[data-lighten-action="start"]' ).prop( 'disabled', !! p.active );
		$( '[data-lighten-action="stop"]' ).prop( 'hidden', ! p.active );

		// Undo and delete are refused by the server while a job runs.
		$( '[data-lighten="undo-box"]' ).prop( 'hidden', ! ( p.backups > 0 ) );
		$( '[data-lighten-action="restore"]' )
			.prop( 'disabled', !! p.active || looping )
			.text( one( p.backups, L.undoOne, L.undoN ) );

		var backups = p.backups > 0
			? ( p.backupLabel ? fmt( L.backupsSome, p.backups, p.backupLabel ) : fmt( L.backupsCount, p.backups ) )
			: L.backupsNone;
		$( '[data-lighten="backups"]' ).text( backups );
		$( '[data-lighten-action="purge"]' ).prop( 'disabled', ! ( p.backups > 0 ) || !! p.active || looping );
	}

	function stopPump() {
		window.clearTimeout( pumpTimer );
		pumpTimer = null;
	}

	/** One request at a time, only while the page is visible. */
	function pump() {
		stopPump();

		if ( pumping || ! lightenState.active || ! visible() ) {
			return;
		}

		pumping = true;

		post( 'wp_image_webp_converter_lighten_batch', {}, function ( data ) {
			pumping = false;
			renderLighten( data.progress );

			var locked = data.result && data.result.reason === 'locked';
			pumpBackoff = locked ? Math.min( 30000, ( pumpBackoff || 2000 ) * 2 ) : 0;

			if ( ! data.progress.active ) {
				say( 'lighten', '' );
				refreshLog();
				return;
			}

			say( 'lighten', locked ? L.lightenWaiting : '' );
			pumpTimer = window.setTimeout( pump, pumpBackoff );
		}, function ( message ) {
			pumping = false;
			pumpBackoff = Math.min( 30000, ( pumpBackoff || 2000 ) * 2 );
			say( 'lighten', message, true );
			pumpTimer = window.setTimeout( pump, pumpBackoff );
		} );
	}

	/** Restore or purge, repeated while the server reports progress. */
	function backupLoop( $btn, action, data, feedback, template ) {
		var last = Infinity;

		function finish() {
			looping = false;
			$btn.prop( 'disabled', false );
			renderLighten( lightenState );
		}

		function step() {
			post( action, data, function ( res ) {
				renderLighten( res.progress );

				var remaining = res.result.remaining;

				if ( res.result.reason === 'budget' && remaining > 0 && remaining < last ) {
					last = remaining;
					say( feedback, fmt( template, remaining ) );
					step();
					return;
				}

				finish();
				say( feedback, res.message );
			}, function ( message ) {
				finish();
				say( feedback, message, true );
			} );
		}

		looping = true;
		$btn.prop( 'disabled', true );
		renderLighten( lightenState );
		step();
	}

	function initLighten() {
		if ( ! $( '[data-step="lighten"]' ).length ) {
			return;
		}

		$( '[data-lighten-action="start"]' ).on( 'click', function () {
			run( $( this ), 'wp_image_webp_converter_lighten_start', {}, 'lighten', function ( res ) {
				renderLighten( res.progress );
				pumpBackoff = 0;
				pump();
			} );
		} );

		$( '[data-lighten-action="stop"]' ).on( 'click', function () {
			run( $( this ), 'wp_image_webp_converter_lighten_stop', {}, 'lighten', function ( res ) {
				renderLighten( res.progress );
				refreshLog();
			} );
		} );

		$( '[data-lighten-action="restore"]' ).on( 'click', function () {
			if ( ! window.confirm( fmt( L.confirmRestore, lightenState.backups ) ) ) {
				return;
			}
			backupLoop( $( this ), 'wp_image_webp_converter_lighten_restore', {}, 'lighten', L.restoring );
		} );

		$( '[data-lighten-action="purge"]' ).on( 'click', function () {
			if ( ! window.confirm( fmt( L.confirmPurgeBackups, lightenState.backups ) ) ) {
				return;
			}
			backupLoop( $( this ), 'wp_image_webp_converter_lighten_purge', { confirm: '1' }, 'backups', L.purgingBackups );
		} );

		renderLighten( lightenState );
		// A job left running by an earlier visit resumes here.
		pump();
	}

	/* ------------------------------------------------------------------ */
	/* Step 3 and 4: rewrite queue, purge of originals                     */
	/* ------------------------------------------------------------------ */

	function queueOptions() {
		return {
			dry_run: $( '[data-queue-option="dry_run"]:checked' ).length > 0,
			restart: $( '[data-queue-option="restart"]:checked' ).length > 0,
			include_revisions: $( '[data-queue-option="include_revisions"]:checked' ).length > 0
		};
	}

	function blockerKey( purge ) {
		if ( ! ( purge.pending > 0 ) ) {
			return '';
		}
		if ( purge.openRewrite > 0 ) {
			return 'rewrite_pending';
		}
		if ( purge.ready !== false ) {
			return '';
		}
		return purge.blocker || 'scan_incomplete';
	}

	function renderQueue( data ) {
		if ( ! data ) {
			return;
		}

		var counts = data.counts || {};
		var purge = data.purge || {};
		var handled = ( counts.done || 0 ) + ( counts.skipped || 0 ) + ( counts.failed || 0 );
		var total = handled + ( counts.pending || 0 );
		var pending = counts.pending || 0;

		$( '[data-queue="pending"]' ).text( pending );
		$( '[data-queue="done"]' ).text( counts.done || 0 );
		$( '[data-queue="replacements"]' ).text( data.replacements || 0 );

		$( '[data-queue="job"]' ).prop( 'hidden', ! ( total > 0 ) );
		$( '[data-queue="fill"]' ).css( 'width', ( total > 0 ? Math.round( ( handled / total ) * 100 ) : 0 ) + '%' );
		$( '[data-queue="progress"]' ).text( fmt( L.queueProgress, handled, total ) );
		$( '[data-queue="summary"]' ).text( fmt( L.queueSummary, counts.skipped || 0, counts.failed || 0, ( L.queueScanPhase || {} )[ data.phase ] || data.phase || '' ) );

		// The scan is the main action until there is something to rewrite.
		$( '[data-queue-action="enqueue"]' ).toggleClass( 'wps-btn--primary', ! ( pending > 0 ) );
		$( '[data-queue-action="process"]' )
			.toggleClass( 'wps-btn--primary', pending > 0 )
			.prop( 'disabled', ! ( pending > 0 ) )
			.text( pending > 0 ? one( pending, L.updateOne, L.updateN ) : L.updateNone );
		$( '[data-queue-action="rollback"]' ).prop( 'disabled', ! ( data.logOpen > 0 ) );
		$( '[data-queue-action="purge-step-1"]' ).prop( 'disabled', ! ( data.logTotal > 0 ) );
		$( '[data-queue="tables-notice"]' ).prop( 'hidden', !! data.tablesReady );

		var $reasons = $( '[data-queue="reasons"]' );
		var $body = $reasons.find( 'tbody' ).empty();
		$.each( data.reasons || [], function ( i, row ) {
			$body.append(
				$( '<tr></tr>' )
					.append( $( '<th scope="row"></th>' ).text( ( L.queueReasons || {} )[ row.reason ] || row.reason ) )
					.append( $( '<td></td>' ).text( row.count ) )
			);
		} );
		$reasons.prop( 'hidden', ! ( data.reasons && data.reasons.length ) );

		var $last = $( '[data-queue="last"]' );
		if ( data.last ) {
			$last.text( fmt( L.queueLast, data.last.queueId, data.last.replacements, data.last.createdAt ) ).prop( 'hidden', false );
		} else {
			$last.prop( 'hidden', true );
		}

		// Originals.
		$( '[data-queue="purge-pending"]' ).text( purge.pending || 0 );
		$( '[data-queue="purge-waiting"]' ).text( purge.waiting || 0 );
		$( '[data-queue="purge-deleted"]' ).text( data.purgeLogTotal || 0 );

		// Not disabled while the index is incomplete: pressing it must be able to
		// explain why nothing was deleted.
		$( '[data-queue-action="purge-originals"], [data-queue-action="purge-simulate"]' ).prop( 'disabled', ! ( purge.pending > 0 ) );

		var key = blockerKey( purge );
		var templates = L.purgeBlocked || {};
		var template = templates[ key ] || templates.other || '';
		$( '[data-queue="purge-blocked"]' ).prop( 'hidden', key === '' );
		$( '[data-queue="purge-blocked-text"]' ).text( key === '' ? '' : fmt( template, key === 'rewrite_pending' ? purge.openRewrite : key ) );

		$( '[data-queue="refs-at"]' ).text( data.refs && data.refs.at ? fmt( L.refsAt, data.refs.at ) : L.refsNone );
	}

	function initQueue() {
		var $card = $( '[data-queue="card"]' );

		if ( ! $card.length ) {
			return;
		}

		function queueRun( $btn, action, data, feedback ) {
			run( $btn, action, data, feedback, function ( res ) {
				renderQueue( res.progress );
			} );
		}

		$( '[data-queue-action="install"]' ).on( 'click', function () {
			queueRun( $( this ), 'wp_image_webp_converter_queue_install', {}, 'links' );
		} );

		$( '[data-queue-action="enqueue"]' ).on( 'click', function () {
			var opts = queueOptions();

			if ( ! window.confirm( L.queueConfirmEnqueue ) ) {
				return;
			}

			queueRun( $( this ), 'wp_image_webp_converter_queue_enqueue', {
				dry_run: opts.dry_run ? '1' : '0',
				restart: opts.restart ? '1' : '0',
				include_revisions: opts.include_revisions ? '1' : '0'
			}, 'links' );
		} );

		$( '[data-queue-action="process"]' ).on( 'click', function () {
			var opts = queueOptions();

			if ( ! opts.dry_run && ! window.confirm( L.queueConfirmProcess ) ) {
				return;
			}

			queueRun( $( this ), 'wp_image_webp_converter_queue_process', { dry_run: opts.dry_run ? '1' : '0' }, 'links' );
		} );

		$( '[data-queue-action="rollback"]' ).on( 'click', function () {
			if ( ! window.confirm( L.queueConfirmRollback ) ) {
				return;
			}

			queueRun( $( this ), 'wp_image_webp_converter_queue_rollback', {}, 'links' );
		} );

		// Deletes files from disk. Has its own simulation button: it does not depend on
		// a checkbox that lives in another step.
		$( '[data-queue-action="purge-originals"]' ).on( 'click', function () {
			if ( ! window.confirm( L.queuePurgeOriginalsConfirm ) ) {
				return;
			}

			queueRun( $( this ), 'wp_image_webp_converter_queue_purge_originals', { dry_run: '0' }, 'originals' );
		} );

		$( '[data-queue-action="purge-simulate"]' ).on( 'click', function () {
			queueRun( $( this ), 'wp_image_webp_converter_queue_purge_originals', { dry_run: '1' }, 'originals' );
		} );

		// The history purge takes two clicks, and only the first one opens the second.
		var $confirm = $( '[data-queue="purge"]' );

		$( '[data-queue-action="purge-step-1"]' ).on( 'click', function () {
			$confirm.prop( 'hidden', false ).find( '[data-queue-action="purge-step-2"]' ).prop( 'disabled', false );
		} );

		$( '[data-queue-action="purge-cancel"]' ).on( 'click', function () {
			$confirm.prop( 'hidden', true );
		} );

		$( '[data-queue-action="purge-step-2"]' ).on( 'click', function () {
			var $btn = $( this );

			if ( ! window.confirm( L.queuePurgeConfirm ) ) {
				return;
			}

			run( $btn, 'wp_image_webp_converter_queue_purge', { confirm: '1' }, 'history', function ( res ) {
				$confirm.prop( 'hidden', true );
				renderQueue( res.progress );
			} );
		} );

		post( 'wp_image_webp_converter_queue_status', {}, renderQueue );
	}

	/* ------------------------------------------------------------------ */
	/* Activity                                                            */
	/* ------------------------------------------------------------------ */

	function initActivity() {
		$( '[data-action="clear-log"]' ).on( 'click', function () {
			if ( ! window.confirm( L.confirmClearLog ) ) {
				return;
			}

			post( 'wp_image_webp_converter_clear_history', {}, function ( data ) {
				say( 'activity', data.message );
				$( '[data-role="skips"]' ).prop( 'hidden', true );
				refreshLog();
			}, function ( message ) {
				say( 'activity', message, true );
			} );
		} );

		$( '[data-action="more-log"]' ).on( 'click', function () {
			refreshLog( ( parseInt( $( this ).attr( 'data-page' ), 10 ) || 1 ) + 1 );
		} );

		$( '[data-action="toggle-activity"]' ).on( 'change', function () {
			var $box = $( this );

			$box.prop( 'disabled', true );

			// The endpoint flips the stored value; the answer says what it is now.
			post( 'wp_image_webp_converter_toggle_activity', {}, function ( data ) {
				$box.prop( 'disabled', false ).prop( 'checked', !! data.activity_log );
				say( 'activity', data.message );
			}, function ( message ) {
				$box.prop( 'disabled', false ).prop( 'checked', ! $box.prop( 'checked' ) );
				say( 'activity', message, true );
			} );
		} );
	}

	/* ------------------------------------------------------------------ */
	/* Visibility                                                          */
	/* ------------------------------------------------------------------ */

	function initVisibility() {
		document.addEventListener( 'visibilitychange', function () {
			if ( visible() ) {
				// Resume immediately rather than waiting out the old timer.
				refreshStatus( true );
				pump();
			} else {
				stopPolling();
				stopPump();
			}
		} );
	}

	/* ------------------------------------------------------------------ */
	/* Boot                                                                */
	/* ------------------------------------------------------------------ */

	$( function () {
		initTabs();
		initSettings();
		initConvert();
		initLighten();
		initQueue();
		initActivity();
		initVisibility();
		refreshStatus( true );
	} );

} )( window.jQuery, window.wpsStudio );
