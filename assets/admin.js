/* Decamp Importer: upload in pieces, unpack, read, import in batches. Each step is one short request. */
( function () {
	'use strict';

	var cfg = window.decampImporter;
	if ( ! cfg ) {
		return;
	}
	var t = cfg.i18n;
	var $ = function ( id ) {
		return document.getElementById( id );
	};
	var running = false;

	function format( text ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return text.replace( /%(\d+\$)?([sd%])/g, function ( match, pos, type ) {
			if ( '%' === type ) {
				return '%';
			}
			var value = pos ? args[ parseInt( pos, 10 ) - 1 ] : args[ i++ ];
			return 'd' === type ? String( parseInt( value, 10 ) || 0 ) : String( value );
		} );
	}

	function show( id, visible ) {
		$( id ).hidden = ! visible;
	}

	function error( message ) {
		var box = $( 'decamp-error' );
		box.querySelector( 'p' ).textContent = message;
		box.hidden = ! message;
	}

	function stage( text, percent ) {
		show( 'decamp-progress', true );
		$( 'decamp-stage' ).textContent = text;
		$( 'decamp-bar' ).value = Math.max( 0, Math.min( 100, percent ) );
	}

	function post( action, fields ) {
		var body = new FormData();
		body.append( 'action', 'decamp_importer_' + action );
		body.append( '_ajax_nonce', cfg.nonce );
		Object.keys( fields || {} ).forEach( function ( key ) {
			body.append( key, fields[ key ] );
		} );
		return fetch( cfg.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } ).then( function ( res ) {
			return res.text().then( function ( text ) {
				var json = null;
				try {
					json = JSON.parse( text );
				} catch ( e ) {
					json = null;
				}
				if ( json && json.success ) {
					return json.data;
				}
				var err = new Error( json && json.data && json.data.message ? json.data.message : t.serverError + ' (HTTP ' + res.status + ')' );
				err.final = !! ( json && json.data && json.data.message );
				throw err;
			} );
		} );
	}

	// Network hiccups and host timeouts are retried; an error the server explains is not.
	function retry( fn, tries ) {
		return fn().catch( function ( err ) {
			if ( err.final || tries <= 1 ) {
				throw err;
			}
			return new Promise( function ( resolve ) {
				setTimeout( resolve, 2000 );
			} ).then( function () {
				return retry( fn, tries - 1 );
			} );
		} );
	}

	function uploadFile( file, index, count ) {
		var size = cfg.chunkSize;
		var chunks = Math.max( 1, Math.ceil( file.size / size ) );
		var chunk = 0;
		function next() {
			if ( chunk >= chunks ) {
				return Promise.resolve();
			}
			stage( format( t.uploading, file.name, index + 1, count, Math.floor( ( chunk / chunks ) * 100 ) ), ( ( index + chunk / chunks ) / count ) * 100 );
			var piece = file.slice( chunk * size, ( chunk + 1 ) * size );
			return retry( function () {
				return post( 'chunk', { file: index, chunk: chunk, chunks: chunks, data: new File( [ piece ], 'piece.bin' ) } );
			}, 4 ).then( function () {
				chunk++;
				return next();
			} );
		}
		return next();
	}

	function importLoop() {
		return retry( function () {
			return post( 'run' );
		}, 3 ).then( function ( job ) {
			stage( format( t.importing, job.done, job.units ), job.units ? ( job.done / job.units ) * 100 : 100 );
			return 'done' === job.stage ? job : importLoop();
		} );
	}

	function finish( job ) {
		running = false;
		show( 'decamp-progress', false );
		show( 'decamp-form', false );
		show( 'decamp-resume', false );
		var s = job.stats;
		var box = $( 'decamp-result' );
		box.textContent = '';
		var h = document.createElement( 'h2' );
		h.textContent = t.done;
		box.appendChild( h );
		[ format( t.statsItems, s.posts, s.pages, s.comments ), format( t.statsMedia, s.media_local, s.media_download ), s.already ? format( t.already, s.already ) : '' ].forEach( function ( line ) {
			if ( line ) {
				var p = document.createElement( 'p' );
				p.textContent = line;
				box.appendChild( p );
			}
		} );
		if ( job.errors && job.errors.length ) {
			var h3 = document.createElement( 'h3' );
			h3.textContent = t.problems;
			box.appendChild( h3 );
			if ( s.media_failed ) {
				var pf = document.createElement( 'p' );
				pf.textContent = format( t.failed, s.media_failed );
				box.appendChild( pf );
			}
			var ul = document.createElement( 'ul' );
			ul.className = 'decamp-errors';
			job.errors.forEach( function ( message ) {
				var li = document.createElement( 'li' );
				li.textContent = message;
				ul.appendChild( li );
			} );
			box.appendChild( ul );
		}
		var actions = document.createElement( 'p' );
		[ [ cfg.postsUrl, t.viewPosts, 'button button-primary' ], [ cfg.pagesUrl, t.viewPages, 'button' ] ].forEach( function ( l ) {
			var a = document.createElement( 'a' );
			a.href = l[ 0 ];
			a.textContent = l[ 1 ];
			a.className = l[ 2 ];
			actions.appendChild( a );
			actions.appendChild( document.createTextNode( ' ' ) );
		} );
		var clean = document.createElement( 'button' );
		clean.type = 'button';
		clean.className = 'button';
		clean.textContent = t.cleanup;
		clean.addEventListener( 'click', function () {
			clean.disabled = true;
			post( 'reset' ).then( function () {
				clean.replaceWith( document.createTextNode( t.cleaned ) );
			}, function ( err ) {
				clean.disabled = false;
				error( err.message );
			} );
		} );
		actions.appendChild( clean );
		box.appendChild( actions );
		show( 'decamp-result', true );
	}

	function failed( err ) {
		running = false;
		show( 'decamp-progress', false );
		error( err.message + ' ' + t.stopped );
		offerResume( { stage: 'import' } );
	}

	function offerResume( job ) {
		// Only an import that got past the upload can continue; an interrupted upload has to start again.
		var canResume = job && 'import' === job.stage;
		$( 'decamp-resume-text' ).textContent = t.unfinished;
		$( 'decamp-resume-btn' ).textContent = t.resume;
		$( 'decamp-restart-btn' ).textContent = t.startOver;
		$( 'decamp-resume-btn' ).hidden = ! canResume;
		show( 'decamp-resume', canResume );
		show( 'decamp-form', ! canResume );
	}

	function start() {
		var files = Array.prototype.slice.call( $( 'decamp-files' ).files || [] );
		error( '' );
		if ( ! files.length ) {
			error( t.chooseZip );
			return;
		}
		for ( var i = 0; i < files.length; i++ ) {
			if ( ! /\.zip$/i.test( files[ i ].name ) ) {
				error( format( t.notZip, files[ i ].name ) );
				return;
			}
		}
		// Part 1 holds the posts; the order only matters for what the bar shows.
		files.sort( function ( a, b ) {
			return a.name.localeCompare( b.name, undefined, { numeric: true } );
		} );
		var scanned = false;
		running = true;
		show( 'decamp-form', false );
		show( 'decamp-resume', false );
		show( 'decamp-result', false );
		post( 'start' )
			.then( function () {
				return files.reduce( function ( p, file, index ) {
					return p.then( function () {
						return uploadFile( file, index, files.length );
					} ).then( function () {
						stage( format( t.unpacking, file.name ), ( ( index + 1 ) / files.length ) * 100 );
						return retry( function () {
							return post( 'extract', { file: index } );
						}, 2 );
					} );
				}, Promise.resolve() );
			} )
			.then( function () {
				stage( t.reading, 0 );
				return post( 'scan' );
			} )
			.then( function ( job ) {
				scanned = true;
				stage( format( t.importing, 0, job.units ), 0 );
				return importLoop();
			} )
			.then( finish, function ( err ) {
				if ( scanned ) {
					failed( err );
					return;
				}
				running = false;
				show( 'decamp-progress', false );
				error( err.message );
				show( 'decamp-form', true );
			} );
	}

	function resume() {
		error( '' );
		running = true;
		show( 'decamp-resume', false );
		stage( format( t.importing, cfg.job ? cfg.job.done : 0, cfg.job ? cfg.job.units : 0 ), 0 );
		importLoop().then( finish, failed );
	}

	$( 'decamp-start' ).addEventListener( 'click', start );
	$( 'decamp-resume-btn' ).addEventListener( 'click', resume );
	$( 'decamp-restart-btn' ).addEventListener( 'click', function () {
		post( 'reset' ).then( function () {
			cfg.job = null;
			show( 'decamp-resume', false );
			show( 'decamp-form', true );
		}, function ( err ) {
			error( err.message );
		} );
	} );
	window.addEventListener( 'beforeunload', function ( e ) {
		if ( running ) {
			e.preventDefault();
			e.returnValue = t.leaveWarn;
		}
	} );

	if ( cfg.job ) {
		if ( 'done' === cfg.job.stage ) {
			finish( cfg.job );
			show( 'decamp-form', true );
		} else {
			offerResume( cfg.job );
		}
	}
} )();
