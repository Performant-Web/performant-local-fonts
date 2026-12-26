/* Local Fonts screen: Scan, progress, Re-fetch, Remove all, preload save. No build step. */
( function () {
	'use strict';
	var cfg = window.perffonts;
	var errorBox = document.getElementById( 'perffonts-error' );
	var progress = document.getElementById( 'perffonts-progress' );
	var timer = null;

	function call( method, path, body ) {
		var options = { method: method, headers: { 'X-WP-Nonce': cfg.nonce, 'Content-Type': 'application/json' } };
		if ( body ) {
			options.body = JSON.stringify( body );
		}
		return fetch( cfg.root + path, options ).then( function ( response ) {
			return response.json().then( function ( data ) {
				if ( ! response.ok ) {
					throw new Error( data && data.message ? data.message : response.statusText );
				}
				return data;
			} );
		} );
	}

	function showError( error ) {
		errorBox.querySelector( 'p' ).textContent = error.message;
		errorBox.hidden = false;
	}

	function text( job ) {
		var pages = job.pages ? job.pages.length : 0;
		var found = ( job.finds ? Object.keys( job.finds ).length : 0 ) + ( job.files ? job.files.length : 0 );
		var done = job.results ? Object.keys( job.results ).length : 0;
		return 'Scanning: pages ' + Math.min( job.step, pages ) + ' of ' + pages + ', families ' + done + ' of ' + found;
	}

	function poll() {
		call( 'GET', '/scan' ).then( function ( job ) {
			if ( job.status === 'running' ) {
				progress.hidden = false;
				progress.className = 'notice notice-info inline';
				progress.innerHTML = '<p></p>';
				progress.firstChild.textContent = text( job );
				timer = setTimeout( poll, 2000 );
			} else {
				window.location.reload();
			}
		} ).catch( showError );
	}

	function disableScan() {
		document.querySelectorAll( '[data-perffonts="scan"]' ).forEach( function ( b ) {
			b.disabled = true;
		} );
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-perffonts]' );
		if ( ! button ) {
			return;
		}
		errorBox.hidden = true;
		var action = button.getAttribute( 'data-perffonts' );
		if ( action === 'scan' ) {
			disableScan();
			call( 'POST', '/scan' ).then( poll ).catch( function ( error ) {
				showError( error );
				poll();
			} );
		} else if ( action === 'refetch' ) {
			button.disabled = true;
			call( 'POST', '/families/' + button.getAttribute( 'data-id' ) + '/refetch' )
				.then( function () {
					window.location.reload();
				} )
				.catch( function ( error ) {
					button.disabled = false;
					showError( error );
				} );
		} else if ( action === 'copy' ) {
			var box = document.getElementById( 'perffonts-diagnostics' );
			navigator.clipboard.writeText( box.value ).then( function () {
				document.getElementById( 'perffonts-copied' ).textContent = cfg.copied;
			} ).catch( function () {
				box.select();
			} );
		} else if ( action === 'remove' && window.confirm( cfg.confirm ) ) {
			call( 'DELETE', '/families' ).then( function () {
				window.location.reload();
			} ).catch( showError );
		}
	} );

	var form = document.getElementById( 'perffonts-preload' );
	if ( form ) {
		form.addEventListener( 'change', function ( event ) {
			var checked = form.querySelectorAll( 'input[name="preload"]:checked' );
			if ( checked.length > 2 ) {
				event.target.checked = false;
				showError( new Error( cfg.tooMany ) );
			}
		} );
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			var body = { keep_data: form.elements.keep_data.checked };
			if ( form.querySelector( 'input[name="preload"]' ) ) {
				body.preload = Array.prototype.map.call( form.querySelectorAll( 'input[name="preload"]:checked' ), function ( input ) {
					return input.value;
				} );
			}
			call( 'POST', '/settings', body ).then( function () {
				errorBox.hidden = true;
			} ).catch( showError );
		} );
	}

	if ( progress && ! progress.hidden ) {
		disableScan();
		timer = setTimeout( poll, 2000 );
	}
}() );
