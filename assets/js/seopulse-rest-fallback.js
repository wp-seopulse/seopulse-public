/**
 * SEOPulse: admin-ajax fallback for the REST API.
 *
 * Some hosts and security plugins block /wp-json/ (403, an HTML page, "REST API disabled"...). When a
 * request to /seopulse/v1/ fails that way, it is replayed through admin-ajax.php (action seopulse_rest),
 * which dispatches the very same route on the server, with the same permission checks.
 *
 * Plain JavaScript on purpose: it is printed inline after `wp-api-fetch` (see Core\Rest\AjaxFallback), so
 * it works for every SEOPulse screen without being part of a bundle. It reads its settings from
 * window.seopulseRestFallback = { url, nonce }.
 *
 * @param win
 * @since 2.0.0
 */
( function ( win ) {
	'use strict';

	const cfg = win.seopulseRestFallback;
	const wp = win.wp;

	if ( ! cfg || ! cfg.url || ! wp || ! wp.apiFetch || cfg.installed ) {
		return;
	}
	cfg.installed = true;

	const NAMESPACE = '/seopulse/v1';
	const STICKY_KEY = 'seopulse_rest_fallback';
	const STICKY_MS = 30 * 60 * 1000;

	// Failures that mean "the REST API could not be reached", not "SEOPulse refused the request".
	const TRANSPORT_CODES = [
		'fetch_error',
		'invalid_json',
		'rest_no_route',
		'rest_disabled',
		'rest_login_required',
		'rest_api_disabled',
	];

	/**
	 * The route (/seopulse/v1/...) and query of a request, or null when it is not for SEOPulse.
	 * @param options
	 */
	function parseTarget( options ) {
		let route = '';
		const query = {};
		const raw = options.path || options.url || '';
		const qIndex = raw.indexOf( '?' );
		let search = qIndex >= 0 ? raw.slice( qIndex + 1 ) : '';
		const base = qIndex >= 0 ? raw.slice( 0, qIndex ) : raw;

		if ( options.path ) {
			route = base;
		} else {
			const viaParam = /(?:^|&)rest_route=([^&]*)/.exec( search );
			if ( viaParam ) {
				route = decodeURIComponent( viaParam[ 1 ] );
				search = search
					.replace( /(?:^|&)rest_route=[^&]*/, '' )
					.replace( /^&/, '' );
			} else {
				const at = base.indexOf( '/wp-json' );
				route = at >= 0 ? base.slice( at + 8 ) : '';
			}
		}

		if ( route.charAt( 0 ) !== '/' ) {
			route = '/' + route;
		}
		if ( route !== NAMESPACE && route.indexOf( NAMESPACE + '/' ) !== 0 ) {
			return null;
		}

		if ( search ) {
			search.split( '&' ).forEach( function ( pair ) {
				if ( ! pair ) {
					return;
				}
				const eq = pair.indexOf( '=' );
				const key = decodeURIComponent(
					( eq >= 0 ? pair.slice( 0, eq ) : pair ).replace(
						/\+/g,
						' '
					)
				);
				const value =
					eq >= 0
						? decodeURIComponent(
								pair.slice( eq + 1 ).replace( /\+/g, ' ' )
						  )
						: '';
				query[ key ] = value;
			} );
		}

		return { route, query };
	}

	function readBody( options ) {
		if ( options.data !== undefined && options.data !== null ) {
			return options.data;
		}
		if ( typeof options.body === 'string' && options.body !== '' ) {
			try {
				return JSON.parse( options.body );
			} catch ( e ) {
				return null;
			}
		}
		return null;
	}

	function stickyActive() {
		if ( cfg.sticky ) {
			return true;
		}
		try {
			const at = parseInt( win.sessionStorage.getItem( STICKY_KEY ), 10 );
			return !! at && Date.now() - at < STICKY_MS;
		} catch ( e ) {
			return false;
		}
	}

	function setSticky( on ) {
		cfg.sticky = on;
		try {
			if ( on ) {
				win.sessionStorage.setItem( STICKY_KEY, String( Date.now() ) );
			} else {
				win.sessionStorage.removeItem( STICKY_KEY );
			}
		} catch ( e ) {
			// Storage unavailable: the flag lives for this page only.
		}
	}

	function shouldFallBack( error ) {
		if ( ! error ) {
			return false;
		}
		if ( error.name === 'AbortError' ) {
			return false;
		}
		return TRANSPORT_CODES.indexOf( error.code ) !== -1;
	}

	/**
	 * Replays the request through admin-ajax. Resolves like apiFetch, rejects with a REST-shaped error.
	 * @param options
	 * @param target
	 */
	function viaAjax( options, target ) {
		const method = String( options.method || 'GET' ).toUpperCase();
		const body = new win.URLSearchParams();
		body.set( 'action', 'seopulse_rest' );
		body.set( '_wpnonce', cfg.nonce );
		body.set( 'route', target.route );
		body.set( 'method', method );
		body.set( 'query', JSON.stringify( target.query ) );

		const payload = readBody( options );
		if ( payload !== null ) {
			body.set( 'body', JSON.stringify( payload ) );
		}

		return win
			.fetch( cfg.url, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type':
						'application/x-www-form-urlencoded; charset=UTF-8',
				},
				body: body.toString(),
				signal: options.signal,
			} )
			.then(
				function ( response ) {
					return response.text().then( function ( text ) {
						let data;
						try {
							data = text === '' ? null : JSON.parse( text );
						} catch ( e ) {
							return Promise.reject( {
								code: 'invalid_json',
								message:
									'The response is not a valid JSON response.',
								ajax: true,
							} );
						}
						if ( ! response.ok ) {
							return Promise.reject(
								data && data.code
									? data
									: {
											code: 'ajax_error',
											message: 'Request failed.',
											data: { status: response.status },
									  }
							);
						}
						return options.parse === false
							? new win.Response( text, {
									status: response.status,
							  } )
							: data;
					} );
				},
				function ( error ) {
					if ( error && error.name === 'AbortError' ) {
						return Promise.reject( error );
					}
					return Promise.reject( {
						code: 'fetch_error',
						message: 'You are probably offline.',
						ajax: true,
					} );
				}
			);
	}

	wp.apiFetch.use( function ( options, next ) {
		const target = parseTarget( options );

		if ( ! target ) {
			return next( options );
		}

		if ( stickyActive() ) {
			return viaAjax( options, target ).catch( function ( error ) {
				// admin-ajax itself is unreachable: go back to REST for the next calls.
				if ( error && error.ajax ) {
					setSticky( false );
					return next( options );
				}
				return Promise.reject( error );
			} );
		}

		return next( options ).catch( function ( error ) {
			if ( ! shouldFallBack( error ) ) {
				return Promise.reject( error );
			}
			return viaAjax( options, target ).then(
				function ( data ) {
					setSticky( true );
					return data;
				},
				function ( ajaxError ) {
					// Both ways failed: the caller sees the original REST error.
					return Promise.reject(
						ajaxError && ajaxError.ajax ? error : ajaxError
					);
				}
			);
		} );
	} );

	// For tests and for other scripts: the parsing helper.
	cfg.parseTarget = parseTarget;
} )( window );
