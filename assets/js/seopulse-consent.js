/**
 * SEOPulse Cookie Consent Banner — Frontend JavaScript
 *
 * GDPR/CNIL-compliant cookie consent management.
 * Vanilla JS, no dependencies.
 *
 * Features:
 * - Block scripts until explicit consent
 * - 4 categories: Essential (always), Statistics, Marketing, Preferences
 * - Google Consent Mode v2 integration
 * - Accessible (WCAG, ARIA, focus trap, keyboard navigation)
 * - Cookie storage with configurable expiry, confirmed by the server (Safari)
 * - Reopen panel at any time
 * - No FOUC (hidden by default, shown via JS)
 *
 * @package
 * @since 1.2.0
 */

( function () {
	'use strict';

	// ── Config & i18n ───────────────────────────────────────────
	const config = window.seopulseConsent || {};
	const settings = config.settings || {};
	const scripts = config.scripts || {};
	const i18n = config.i18n || {};

	const COOKIE_NAME = settings.cookieName || 'seopulse_consent';
	const COOKIE_EXPIRY = settings.cookieExpiry || 180;
	const GCM_V2 = settings.gcmV2 || false;
	const LOG_URL = settings.logUrl || '';
	const COOKIE_URL = settings.cookieUrl || '';
	// Buttons of the [seopulse_cookie_settings] shortcode, and links to this anchor in menus.
	const SETTINGS_TRIGGERS =
		'.seopulse-cookie-settings, a[href$="#seopulse-cookies"]';

	// ── DOM References ──────────────────────────────────────────
	let banner = null;
	let modal = null;
	let overlay = null;
	let backdrop = null;
	let reopenBtn = null;
	let previousFocusElement = null;
	// Delayed removals after a closing animation: showing again cancels them.
	let bannerTimer = 0;
	let modalTimer = 0;

	// ── Categories definition ───────────────────────────────────
	const CATEGORIES = [
		{
			id: 'essential',
			label: i18n.catEssential || 'Essential',
			description:
				i18n.catEssentialDesc || 'Required for basic functionality.',
			required: true,
		},
		{
			id: 'statistics',
			label: i18n.catStatistics || 'Statistics',
			description:
				i18n.catStatisticsDesc ||
				'Help us understand visitor behavior.',
			required: false,
		},
		{
			id: 'marketing',
			label: i18n.catMarketing || 'Marketing',
			description:
				i18n.catMarketingDesc || 'Used for personalized advertising.',
			required: false,
		},
		{
			id: 'preferences',
			label: i18n.catPreferences || 'Preferences',
			description:
				i18n.catPreferencesDesc ||
				'Remember your settings and choices.',
			required: false,
		},
	];

	// ── Utility: Cookie operations ──────────────────────────────
	function setCookie( name, value, days ) {
		let expires = '';
		if ( days ) {
			const date = new Date();
			date.setTime( date.getTime() + days * 24 * 60 * 60 * 1000 );
			expires = '; expires=' + date.toUTCString();
		}
		const sameSite = '; SameSite=Lax';
		const secure = location.protocol === 'https:' ? '; Secure' : '';
		document.cookie =
			name +
			'=' +
			encodeURIComponent( value ) +
			expires +
			'; path=/' +
			sameSite +
			secure;
	}

	function getCookie( name ) {
		const nameEQ = name + '=';
		const ca = document.cookie.split( ';' );
		for ( let i = 0; i < ca.length; i++ ) {
			const c = ca[ i ].trim();
			if ( c.indexOf( nameEQ ) === 0 ) {
				return decodeURIComponent( c.substring( nameEQ.length ) );
			}
		}
		return null;
	}

	// ── Utility: Parse stored consent ───────────────────────────
	function readConsentCookie() {
		const raw = getCookie( COOKIE_NAME );
		if ( ! raw ) {
			return null;
		}
		try {
			const parsed = JSON.parse( raw );
			if ( parsed && parsed.categories ) {
				return parsed;
			}
		} catch {
			// Invalid cookie
		}
		return null;
	}

	// A choice made for other services or purposes no longer counts: the visitor is asked again.
	// A page cached before 2.2.1 has no version: the stored choice then stands.
	function getStoredConsent() {
		const stored = readConsentCookie();
		if (
			stored &&
			settings.version &&
			stored.version !== settings.version
		) {
			return null;
		}
		return stored;
	}

	// ── Utility: Save consent ───────────────────────────────────
	// Random pseudonymous id (32 hex chars), kept with the consent so later changes link to the same proof.
	function newConsentId() {
		const bytes = new Uint8Array( 16 );
		( window.crypto || window.msCrypto ).getRandomValues( bytes );
		return Array.prototype.map
			.call( bytes, function ( b ) {
				return ( '0' + b.toString( 16 ) ).slice( -2 );
			} )
			.join( '' );
	}

	// Sends the proof of consent to the site (only when the admin enabled logging). Never blocks the banner.
	function logConsent( consentData ) {
		if ( ! LOG_URL || ! window.fetch ) {
			return;
		}
		try {
			window
				.fetch( LOG_URL, {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( {
						consent_id: consentData.consentId,
						categories: consentData.categories,
						version: consentData.version,
						banner: settings.proof || '',
					} ),
					keepalive: true,
					credentials: 'omit',
				} )
				.catch( function () {} );
		} catch {
			// logging must never break the banner
		}
	}

	// Safari erases after seven days a cookie written by a script: the server sends the same one back.
	// The cookie written above stays when this request fails.
	function persistConsent( consentData ) {
		if ( ! COOKIE_URL || ! window.fetch ) {
			return;
		}
		try {
			window
				.fetch( COOKIE_URL, {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( consentData ),
					keepalive: true,
					credentials: 'same-origin',
				} )
				.catch( function () {} );
		} catch {
			// must never break the banner
		}
	}

	function saveConsent( categories ) {
		// The id follows the visitor across versions; only a current choice can have loaded anything.
		const last = readConsentCookie();
		const previous = getStoredConsent();
		const consentData = {
			categories,
			timestamp: new Date().toISOString(),
			version: settings.version || '1.0',
			consentId:
				last && /^[a-f0-9]{32}$/.test( last.consentId || '' )
					? last.consentId
					: newConsentId(),
		};
		setCookie( COOKIE_NAME, JSON.stringify( consentData ), COOKIE_EXPIRY );

		persistConsent( consentData );
		logConsent( consentData );

		// 1. consent update  2. and then load allowed scripts
		applyConsent( categories );

		// Delete the cookies of every refused purpose, then again after the reload.
		purgeRefusedCookies( categories );

		fireConsentEvent( categories );

		// Already-loaded trackers cannot be unloaded: reload to stop them.
		const withdrawn = [ 'statistics', 'marketing', 'preferences' ].some(
			function ( category ) {
				return !! (
					previous &&
					previous.categories[ category ] &&
					! categories[ category ]
				);
			}
		);
		if ( withdrawn ) {
			location.reload();
		}
	}

	// This function applies the consent settings: updates Google Consent Mode first, then loads allowed scripts.
	function applyConsent( categories ) {
		shareWithWpConsentApi( categories );
		if ( GCM_V2 ) {
			updateGoogleConsentMode( categories );
		}
		pushConsentToDataLayer( categories );
		loadConsentedScripts( categories );
		allowedPurposes = categories;
		refreshEmbeds();
	}

	// ── Embedded content (videos, maps, social posts) ───────────
	// The server set its address aside (data-seopulse-src). Consent to its purpose restores
	// everything; the button of one element restores that one, without recording a choice.
	let allowedPurposes = {};

	function showFrame( frame ) {
		// A new element: changing the address of this one would add a step to the history.
		const clone = frame.cloneNode( false );
		const sandbox = frame.getAttribute( 'data-seopulse-sandbox' );
		[ 'srcdoc', 'data-seopulse-embed', 'data-seopulse-category' ]
			.concat( 'data-seopulse-sandbox', 'data-seopulse-src' )
			.forEach( function ( name ) {
				clone.removeAttribute( name );
			} );
		if ( sandbox !== null ) {
			clone.setAttribute( 'sandbox', sandbox );
		}
		clone.setAttribute( 'src', frame.getAttribute( 'data-seopulse-src' ) );
		frame.replaceWith( clone );
		return clone;
	}

	// The script of a social service handles every post of the page.
	function showScripts( service ) {
		const sources = [];
		document
			.querySelectorAll(
				'script[data-seopulse-src][data-seopulse-embed="' +
					service +
					'"]'
			)
			.forEach( function ( held ) {
				const src = held.getAttribute( 'data-seopulse-src' );
				const before = held.previousElementSibling;
				if (
					before &&
					before.classList.contains( 'seopulse-embed-button' )
				) {
					before.remove();
				}
				if ( sources.indexOf( src ) !== -1 ) {
					held.remove();
					return;
				}
				sources.push( src );
				const script = document.createElement( 'script' );
				script.async = true;
				script.src = src;
				held.replaceWith( script );
			} );
	}

	// The button of the explanation shown in a held back frame.
	function wireFrame( frame ) {
		let button = null;
		try {
			button = frame.contentDocument.querySelector( 'button' );
		} catch {
			return;
		}
		if ( button && button.hidden ) {
			button.hidden = false;
			button.addEventListener( 'click', function () {
				showFrame( frame ).focus();
			} );
		}
	}

	function addScriptButton( held ) {
		const before = held.previousElementSibling;
		if ( before && before.classList.contains( 'seopulse-embed-button' ) ) {
			return;
		}
		const button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'seopulse-embed-button';
		button.textContent = (
			i18n.showEmbed || 'Show the content from %s'
		).replace( '%s', held.getAttribute( 'data-seopulse-name' ) );
		button.addEventListener( 'click', function () {
			showScripts( held.getAttribute( 'data-seopulse-embed' ) );
		} );
		held.parentNode.insertBefore( button, held );
	}

	function refreshEmbeds() {
		if ( document.readyState === 'loading' ) {
			return;
		}
		document
			.querySelectorAll( '[data-seopulse-src]' )
			.forEach( function ( held ) {
				const allowed =
					!! allowedPurposes[
						held.getAttribute( 'data-seopulse-category' )
					];
				if ( held.tagName === 'SCRIPT' ) {
					if ( ! held.isConnected ) {
						return;
					}
					if ( allowed ) {
						showScripts(
							held.getAttribute( 'data-seopulse-embed' )
						);
					} else {
						addScriptButton( held );
					}
				} else if ( allowed ) {
					showFrame( held );
				} else {
					if ( ! held.seopulseWatched ) {
						held.seopulseWatched = true;
						held.addEventListener( 'load', function () {
							wireFrame( held );
						} );
					}
					wireFrame( held );
				}
			} );
	}

	// Also covers the content that the page adds later (infinite scroll).
	function startEmbeds() {
		refreshEmbeds();
		if ( ! window.MutationObserver ) {
			return;
		}
		new window.MutationObserver( function ( changes ) {
			const added = changes.some( function ( change ) {
				return Array.prototype.some.call(
					change.addedNodes,
					function ( node ) {
						return (
							node.nodeType === 1 &&
							( node.hasAttribute( 'data-seopulse-src' ) ||
								!! node.querySelector( '[data-seopulse-src]' ) )
						);
					}
				);
			} );
			if ( added ) {
				refreshEmbeds();
			}
		} ).observe( document.body, { childList: true, subtree: true } );
	}

	// GTM triggers can wait for this event to fire a tag for one purpose only.
	function pushConsentToDataLayer( categories ) {
		if ( ! scripts.gtm_id ) {
			return;
		}
		window.dataLayer = window.dataLayer || [];
		window.dataLayer.push( {
			event: 'seopulse_consent_update',
			seopulse_statistics: !! categories.statistics,
			seopulse_marketing: !! categories.marketing,
			seopulse_preferences: !! categories.preferences,
		} );
	}

	// Cookie names by category, from the site (filterable). A trailing "*" matches a prefix.
	function purgeRefusedCookies( categories ) {
		const patterns = settings.cookies || {
			statistics: [ '_ga*', '_gid', '_gat*', '_pk_*', '_cl*', '_hj*' ],
			marketing: [ '_gcl_*', '_fbp', '_fbc' ],
		};
		const names = [];
		Object.keys( patterns ).forEach( function ( category ) {
			if ( ! categories[ category ] ) {
				Array.prototype.push.apply( names, patterns[ category ] );
			}
		} );
		const matches = function ( name ) {
			return names.some( function ( pattern ) {
				return pattern.slice( -1 ) === '*'
					? name.indexOf( pattern.slice( 0, -1 ) ) === 0
					: name === pattern;
			} );
		};

		// The host and every parent domain: the browser ignores those it does not allow.
		const parts = location.hostname.split( '.' );
		const domains = [ '', location.hostname ];
		for ( let i = 0; i < parts.length - 1; i++ ) {
			domains.push( '.' + parts.slice( i ).join( '.' ) );
		}

		document.cookie.split( ';' ).forEach( function ( c ) {
			const name = c.split( '=' )[ 0 ].trim();
			if ( ! name || ! matches( name ) ) {
				return;
			}
			domains.forEach( function ( d ) {
				document.cookie =
					name +
					'=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/' +
					( d ? '; domain=' + d : '' );
			} );
		} );
	}

	// ── WP Consent API ──────────────────────────────────────────
	// The other plugins of the site read the choice made in this banner.
	function shareWithWpConsentApi( categories ) {
		if ( ! settings.wpConsent ) {
			return;
		}
		// The API script is printed in the footer, after this one.
		if ( typeof window.wp_set_consent !== 'function' ) {
			if ( document.readyState === 'loading' ) {
				document.addEventListener( 'DOMContentLoaded', function () {
					if ( typeof window.wp_set_consent === 'function' ) {
						shareWithWpConsentApi( categories );
					}
				} );
			}
			return;
		}
		const set = function ( name, granted ) {
			window.wp_set_consent( name, granted ? 'allow' : 'deny' );
		};
		set( 'functional', true );
		set( 'preferences', categories.preferences );
		set( 'statistics', categories.statistics );
		set( 'statistics-anonymous', categories.statistics );
		set( 'marketing', categories.marketing );
	}

	// No choice yet, or one that no longer counts: nothing stays allowed for the other plugins.
	function forgetWpConsent() {
		if ( settings.wpConsent ) {
			shareWithWpConsentApi( {} );
		}
	}

	// Another consent plugin decides: load the tags when it says yes, stop when it says no.
	function runWpConsentGate() {
		const loaded = {};
		const has = function ( category ) {
			// Without a consent type the API answers yes to everything: wait for one.
			const type =
				window.wp_consent_type || window.wp_fallback_consent_type;
			return !! (
				type &&
				typeof window.wp_has_consent === 'function' &&
				window.wp_has_consent( category )
			);
		};
		const sync = function () {
			const categories = {
				statistics: has( 'statistics' ),
				marketing: has( 'marketing' ),
			};
			loaded.statistics = loaded.statistics || categories.statistics;
			loaded.marketing = loaded.marketing || categories.marketing;
			loadConsentedScripts( categories );
		};

		window.SEOPulseConsent = { hasConsent: has };

		document.addEventListener(
			'wp_listen_for_consent_change',
			function ( e ) {
				const changed = e.detail || {};
				const withdrawn = Object.keys( loaded ).some(
					function ( category ) {
						return (
							loaded[ category ] && changed[ category ] === 'deny'
						);
					}
				);
				if ( withdrawn ) {
					purgeRefusedCookies( {
						statistics: has( 'statistics' ),
						marketing: has( 'marketing' ),
						preferences: true,
					} );
					location.reload();
					return;
				}
				sync();
			}
		);
		document.addEventListener( 'wp_consent_type_defined', sync );
		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', sync );
		} else {
			sync();
		}
		window.addEventListener( 'load', sync );
	}

	// ── Google Consent Mode v2 ──────────────────────────────────
	function updateGoogleConsentMode( categories ) {
		if ( typeof gtag !== 'function' ) {
			// Define gtag if not available
			window.dataLayer = window.dataLayer || [];
			window.gtag = function () {
				window.dataLayer.push( arguments );
			};
		}

		const consentUpdate = {
			analytics_storage: categories.statistics ? 'granted' : 'denied',
			ad_storage: categories.marketing ? 'granted' : 'denied',
			ad_user_data: categories.marketing ? 'granted' : 'denied',
			ad_personalization: categories.marketing ? 'granted' : 'denied',
			functionality_storage: categories.preferences
				? 'granted'
				: 'denied',
			personalization_storage: categories.preferences
				? 'granted'
				: 'denied',
			security_storage: 'granted',
		};

		window.gtag( 'consent', 'update', consentUpdate );
	}

	// ── Script loading after consent ────────────────────────────
	function loadConsentedScripts( categories ) {
		// A GTM container serves both purposes: it loads as soon as one is accepted,
		// and Consent Mode tells its Google tags which one. GA4 alone is statistics.
		if ( scripts.gtm_id ) {
			if ( categories.statistics || categories.marketing ) {
				loadGTM( scripts.gtm_id );
			}
		} else if ( categories.statistics && scripts.ga4_id ) {
			loadGA4( scripts.ga4_id );
		}

		// Matomo and Clarity (statistics category)
		if ( categories.statistics && scripts.matomo ) {
			loadMatomo( scripts.matomo.url, scripts.matomo.site_id );
		}

		if ( categories.statistics && scripts.clarity_id ) {
			loadClarity( scripts.clarity_id, categories );
		}

		// Custom code (head / footer), always provided by the server (unless the
		// user is excluded) and executed here once its category is accepted.
		// Guarded against double execution within the page.
		if ( categories.statistics && scripts.custom_code ) {
			loadCustomCode( 'statistics', scripts.custom_code );
		}
		if ( categories.marketing && scripts.custom_code_marketing ) {
			loadCustomCode( 'marketing', scripts.custom_code_marketing );
		}
	}

	function runInlineScript( code, parent ) {
		if ( ! code || ! parent ) {
			return;
		}
		const el = document.createElement( 'script' );
		el.textContent = code;
		parent.appendChild( el );
	}

	function loadCustomCode( category, custom ) {
		const loaded = ( window.__seopulseCustomCodeLoaded =
			window.__seopulseCustomCodeLoaded || {} );
		if ( loaded[ category ] ) {
			return;
		}
		loaded[ category ] = true;

		runInlineScript( custom.head, document.head );
		runInlineScript( custom.footer, document.body || document.head );
	}

	function loadMatomo( baseUrl, siteId ) {
		if ( window.__seopulseMatomoLoaded ) {
			return;
		}
		window.__seopulseMatomoLoaded = true;

		const _paq = ( window._paq = window._paq || [] );
		_paq.push( [ 'trackPageView' ] );
		_paq.push( [ 'enableLinkTracking' ] );
		_paq.push( [ 'setTrackerUrl', baseUrl + 'matomo.php' ] );
		_paq.push( [ 'setSiteId', siteId ] );

		const g = document.createElement( 'script' );
		g.async = true;
		g.src = baseUrl + 'matomo.js';
		document.head.appendChild( g );
	}

	// Clarity is told the choice again when it changes on the page (marketing accepted later).
	function loadClarity( projectId, categories ) {
		if ( ! window.__seopulseClarityLoaded ) {
			window.__seopulseClarityLoaded = true;
			injectClarity( projectId );
		}

		const consent = {
			ad_Storage: categories.marketing ? 'granted' : 'denied',
			analytics_Storage: categories.statistics ? 'granted' : 'denied',
		};
		const sent = JSON.stringify( consent );
		if ( window.__seopulseClarityConsent !== sent ) {
			window.__seopulseClarityConsent = sent;
			window.clarity( 'consentv2', consent );
		}
	}

	function injectClarity( projectId ) {
		( function ( c, l, a, r, i ) {
			c[ a ] =
				c[ a ] ||
				function () {
					( c[ a ].q = c[ a ].q || [] ).push( arguments );
				};
			const t = l.createElement( r );
			t.async = 1;
			t.src = 'https://www.clarity.ms/tag/' + i;
			const y = l.getElementsByTagName( r )[ 0 ];
			y.parentNode.insertBefore( t, y );
		} )( window, document, 'clarity', 'script', projectId );
	}

	// Is this Google script already in the page for this very identifier?
	function hasGoogleScript( file, id ) {
		const tags = document.querySelectorAll(
			'script[src*="googletagmanager.com/' + file + '"]'
		);
		return Array.prototype.some.call( tags, function ( script ) {
			return script.src.split( /[?&#]/ ).indexOf( 'id=' + id ) !== -1;
		} );
	}

	function loadGA4( ga4Id ) {
		// Another tag (Google Ads, another property) does not prevent this one.
		const configured = ( window.dataLayer || [] ).some( function ( entry ) {
			return !! entry && entry[ 0 ] === 'config' && entry[ 1 ] === ga4Id;
		} );
		if (
			window.__seopulseGa4Loaded ||
			configured ||
			hasGoogleScript( 'gtag/js', ga4Id )
		) {
			return;
		}
		window.__seopulseGa4Loaded = true;

		const script = document.createElement( 'script' );
		script.async = true;
		script.src = 'https://www.googletagmanager.com/gtag/js?id=' + ga4Id;
		document.head.appendChild( script );

		window.dataLayer = window.dataLayer || [];
		if ( typeof window.gtag !== 'function' ) {
			window.gtag = function () {
				window.dataLayer.push( arguments );
			};
		}
		window.gtag( 'js', new Date() );
		window.gtag( 'config', ga4Id );
	}

	function loadGTM( gtmId ) {
		// Avoid double-loading
		if (
			window.__seopulseGtmLoaded ||
			( window.google_tag_manager &&
				window.google_tag_manager[ gtmId ] ) ||
			hasGoogleScript( 'gtm.js', gtmId )
		) {
			return;
		}
		window.__seopulseGtmLoaded = true;

		( function ( w, d, s, l, i ) {
			w[ l ] = w[ l ] || [];
			w[ l ].push( {
				'gtm.start': new Date().getTime(),
				event: 'gtm.js',
			} );
			const f = d.getElementsByTagName( s )[ 0 ],
				j = d.createElement( s ),
				dl = l !== 'dataLayer' ? '&l=' + l : '';
			j.async = true;
			j.src = 'https://www.googletagmanager.com/gtm.js?id=' + i + dl;
			f.parentNode.insertBefore( j, f );
		} )( window, document, 'script', 'dataLayer', gtmId );
	}

	// ── Custom event ────────────────────────────────────────────
	function fireConsentEvent( categories ) {
		try {
			const event = new CustomEvent( 'seopulse:consent', {
				detail: { categories },
			} );
			document.dispatchEvent( event );
		} catch {
			// IE11 fallback — not strictly needed for modern browsers
		}
	}

	// ── Initialize banner ───────────────────────────────────────
	function init() {
		banner = document.getElementById( 'seopulse-consent-banner' );
		modal = document.getElementById( 'seopulse-consent-modal' );
		overlay = document.getElementById( 'seopulse-consent-overlay' );
		backdrop = document.getElementById( 'seopulse-consent-backdrop' );
		reopenBtn = document.getElementById( 'seopulse-consent-reopen' );

		if ( ! banner ) {
			return;
		}

		// Populate i18n text content
		populateTexts();

		// Build modal categories
		buildModalCategories();

		// Bind events
		bindEvents();

		// Versions before 2.2.1 kept a copy of the choice that nothing read.
		try {
			window.localStorage.removeItem( COOKIE_NAME );
		} catch {
			// localStorage not available
		}

		// Check existing consent
		const storedConsent = getStoredConsent();

		if ( storedConsent ) {
			// Consentment already exists, no need to show the banner again.
			showReopenButton();
		} else {
			showBanner();
		}
	}

	// ── Populate text content from i18n ─────────────────────────
	function populateTexts() {
		setText( 'seopulse-consent-title', i18n.bannerTitle );
		setText( 'seopulse-consent-description', i18n.bannerDescription );
		setText( 'seopulse-consent-accept-all', i18n.acceptAll );
		setText( 'seopulse-consent-reject-all', i18n.rejectAll );
		setText( 'seopulse-consent-customize', i18n.customize );
		setText( 'seopulse-modal-title', i18n.modalTitle );
		setText( 'seopulse-modal-reject-all', i18n.rejectAll );
		setText( 'seopulse-modal-accept-all', i18n.acceptAll );
		setText( 'seopulse-modal-save', i18n.saveChoices );

		// Privacy link
		const privacyLink = document.getElementById(
			'seopulse-consent-privacy-link'
		);
		if ( privacyLink && i18n.privacyPolicyUrl ) {
			privacyLink.href = i18n.privacyPolicyUrl;
			privacyLink.textContent = i18n.privacyPolicy || 'Privacy policy';
			privacyLink.style.display = '';
		} else if ( privacyLink ) {
			privacyLink.style.display = 'none';
		}
	}

	function setText( id, text ) {
		const el = document.getElementById( id );
		if ( el && text ) {
			el.textContent = text;
		}
	}

	// ── Build modal categories ──────────────────────────────────
	function buildModalCategories() {
		const container = document.getElementById(
			'seopulse-modal-categories'
		);
		if ( ! container ) {
			return;
		}

		let html = '';
		for ( let i = 0; i < CATEGORIES.length; i++ ) {
			const cat = CATEGORIES[ i ];
			const isRequired = cat.required;

			html +=
				'<div class="seopulse-consent-category" data-category="' +
				cat.id +
				'">';
			html += '  <div class="seopulse-consent-category__header">';
			html += '    <div class="seopulse-consent-category__info">';
			html +=
				'      <h3 class="seopulse-consent-category__title" id="seopulse-cat-title-' +
				cat.id +
				'">' +
				escapeHtml( cat.label ) +
				'</h3>';
			html +=
				'      <p class="seopulse-consent-category__desc">' +
				escapeHtml( cat.description ) +
				'</p>';
			html += '    </div>';
			html += '    <div class="seopulse-consent-category__toggle">';

			if ( isRequired ) {
				html +=
					'      <span class="seopulse-consent-category__always-active">' +
					escapeHtml( i18n.alwaysActive || 'Always active' ) +
					'</span>';
				html +=
					'      <input type="checkbox" checked disabled class="seopulse-consent-toggle" aria-labelledby="seopulse-cat-title-' +
					cat.id +
					'" data-category="' +
					cat.id +
					'">';
			} else {
				html +=
					'      <label class="seopulse-consent-switch" for="consent-cat-' +
					cat.id +
					'">';
				html +=
					'        <input type="checkbox" id="consent-cat-' +
					cat.id +
					'" class="seopulse-consent-toggle" data-category="' +
					cat.id +
					'">';
				html +=
					'        <span class="seopulse-consent-switch__slider"></span>';
				html +=
					'        <span class="sr-only">' +
					escapeHtml( cat.label ) +
					'</span>';
				html += '      </label>';
			}

			html += '    </div>';
			html += '  </div>';
			html += '</div>';
		}

		container.innerHTML = html;
	}

	function escapeHtml( text ) {
		const div = document.createElement( 'div' );
		div.appendChild( document.createTextNode( text || '' ) );
		return div.innerHTML;
	}

	// ── Event binding ───────────────────────────────────────────
	function bindEvents() {
		// Banner buttons
		on( 'seopulse-consent-accept-all', 'click', handleAcceptAll );
		on( 'seopulse-consent-reject-all', 'click', handleRejectAll );
		on( 'seopulse-consent-customize', 'click', handleOpenModal );

		// Modal buttons
		on( 'seopulse-modal-accept-all', 'click', handleAcceptAll );
		on( 'seopulse-modal-reject-all', 'click', handleRejectAll );
		on( 'seopulse-modal-save', 'click', handleSaveChoices );
		on( 'seopulse-modal-close', 'click', handleCloseModal );

		// Overlay click
		on( 'seopulse-consent-overlay', 'click', handleCloseModal );

		// Reopen button
		on( 'seopulse-consent-reopen', 'click', handleOpenModal );

		// Shortcode buttons and menu links, wherever and whenever they are in the page.
		document.addEventListener( 'click', function ( e ) {
			const trigger =
				e.target.closest && e.target.closest( SETTINGS_TRIGGERS );
			if ( ! trigger ) {
				return;
			}
			handleOpenModal( e );
			// Safari does not focus what is clicked: the keyboard must come back here.
			previousFocusElement = trigger;
		} );

		// Keyboard: Escape closes modal
		document.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Escape' || e.keyCode === 27 ) {
				if ( modal && modal.style.display !== 'none' ) {
					handleCloseModal();
				}
			}
		} );
	}

	function on( id, event, handler ) {
		const el = document.getElementById( id );
		if ( el ) {
			el.addEventListener( event, handler );
		}
	}

	// ── Handlers ────────────────────────────────────────────────
	function handleAcceptAll( e ) {
		if ( e ) {
			e.preventDefault();
		}
		const categories = {
			essential: true,
			statistics: true,
			marketing: true,
			preferences: true,
		};
		saveConsent( categories );
		hideBanner();
		hideModal();
		showReopenButton();
		restoreFocus();
	}

	function handleRejectAll( e ) {
		if ( e ) {
			e.preventDefault();
		}
		const categories = {
			essential: true,
			statistics: false,
			marketing: false,
			preferences: false,
		};
		saveConsent( categories );
		hideBanner();
		hideModal();
		showReopenButton();
		restoreFocus();
	}

	function handleSaveChoices( e ) {
		if ( e ) {
			e.preventDefault();
		}
		const categories = { essential: true };
		const toggles = document.querySelectorAll( '.seopulse-consent-toggle' );
		for ( let i = 0; i < toggles.length; i++ ) {
			const toggle = toggles[ i ];
			const catId = toggle.getAttribute( 'data-category' );
			if ( catId && catId !== 'essential' ) {
				categories[ catId ] = toggle.checked;
			}
		}
		saveConsent( categories );
		hideBanner();
		hideModal();
		showReopenButton();
		restoreFocus();
	}

	function handleOpenModal( e ) {
		if ( e ) {
			e.preventDefault();
		}
		// eslint-disable-next-line @wordpress/no-global-active-element -- front-end banner, never drawn inside an iframe.
		previousFocusElement = document.activeElement;
		hideBanner();
		showModal();
		showConsentReference();

		// Pre-populate toggles with stored consent
		const stored = getStoredConsent();
		if ( stored && stored.categories ) {
			const toggles = document.querySelectorAll(
				'.seopulse-consent-toggle'
			);
			for ( let i = 0; i < toggles.length; i++ ) {
				const catId = toggles[ i ].getAttribute( 'data-category' );
				if (
					catId &&
					catId !== 'essential' &&
					! toggles[ i ].disabled
				) {
					toggles[ i ].checked = !! stored.categories[ catId ];
				}
			}
		}
	}

	// The visitor can quote this to ask what was recorded.
	function showConsentReference() {
		const line = document.getElementById( 'seopulse-consent-reference' );
		if ( ! line ) {
			return;
		}
		const stored = getStoredConsent();
		const show = !! ( LOG_URL && stored && stored.consentId );
		line.style.display = show ? '' : 'none';
		if ( show ) {
			const date = stored.timestamp
				? new Date( stored.timestamp ).toLocaleDateString(
						document.documentElement.lang || undefined
				  )
				: '';
			line.textContent = (
				i18n.consentReference || 'Your consent reference: %1$s (%2$s)'
			)
				.replace( '%1$s', stored.consentId )
				.replace( '%2$s', date );
		}
	}

	function handleCloseModal() {
		hideModal();
		// If no consent stored, show banner again
		if ( ! getStoredConsent() ) {
			showBanner();
		} else {
			showReopenButton();
		}
		// Restore focus
		if ( previousFocusElement && previousFocusElement.focus ) {
			previousFocusElement.focus();
		}
	}

	// The dialog closes: the keyboard returns where it was, not to the start of the document.
	function restoreFocus() {
		const current = banner && banner.ownerDocument.activeElement;
		const inDialog = function ( el ) {
			return !! (
				el &&
				( ( banner && banner.contains( el ) ) ||
					( modal && modal.contains( el ) ) )
			);
		};
		// Never take the focus away from the page itself.
		if ( current && current !== document.body && ! inDialog( current ) ) {
			return;
		}
		let target = previousFocusElement;
		if (
			! target ||
			! target.isConnected ||
			target === document.body ||
			inDialog( target )
		) {
			target = document.querySelector(
				'main, [role="main"], #main, #content'
			);
		}
		if ( ! target ) {
			return;
		}
		if ( ! target.hasAttribute( 'tabindex' ) && target.tabIndex < 0 ) {
			target.setAttribute( 'tabindex', '-1' );
			target.addEventListener(
				'blur',
				function () {
					target.removeAttribute( 'tabindex' );
				},
				{ once: true }
			);
		}
		target.focus( { preventScroll: true } );
	}

	// ── Show/Hide helpers ───────────────────────────────────────
	function showBanner() {
		if ( ! banner ) {
			return;
		}
		clearTimeout( bannerTimer );
		banner.classList.remove( 'seopulse-consent-banner--hiding' );
		banner.style.display = '';
		banner.classList.add( 'seopulse-consent-banner--visible' );
		// Apply position class
		const pos = settings.position || 'bottom';
		banner.setAttribute( 'data-position', pos );
		// Apply theme
		applyTheme( banner );

		showBackdrop();

		// eslint-disable-next-line @wordpress/no-global-active-element -- front-end banner, never drawn inside an iframe.
		const before = document.activeElement;
		if ( before !== document.body && ! banner.contains( before ) ) {
			previousFocusElement = before;
		}

		// Focus the dialog, not one of the choices.
		requestAnimationFrame( function () {
			banner.focus( { preventScroll: true } );
		} );
	}

	function hideBanner() {
		if ( ! banner ) {
			return;
		}
		hideBackdrop();
		banner.classList.remove( 'seopulse-consent-banner--visible' );
		banner.classList.add( 'seopulse-consent-banner--hiding' );
		clearTimeout( bannerTimer );
		bannerTimer = setTimeout( function () {
			banner.style.display = 'none';
			banner.classList.remove( 'seopulse-consent-banner--hiding' );
		}, 300 );
	}

	// Optional page backdrop displayed together with the banner
	function showBackdrop() {
		if ( ! backdrop ) {
			return;
		}
		backdrop.style.display = '';
		requestAnimationFrame( function () {
			backdrop.classList.add( 'seopulse-consent-backdrop--visible' );
		} );
	}

	function hideBackdrop() {
		if ( ! backdrop ) {
			return;
		}
		backdrop.classList.remove( 'seopulse-consent-backdrop--visible' );
		setTimeout( function () {
			if (
				! backdrop.classList.contains(
					'seopulse-consent-backdrop--visible'
				)
			) {
				backdrop.style.display = 'none';
			}
		}, 300 );
	}

	function showModal() {
		if ( ! modal || ! overlay ) {
			return;
		}
		clearTimeout( modalTimer );
		modal.classList.remove( 'seopulse-consent-modal--hiding' );
		overlay.style.display = '';
		modal.style.display = '';
		overlay.setAttribute( 'aria-hidden', 'false' );
		applyTheme( modal );

		requestAnimationFrame( function () {
			overlay.classList.add( 'seopulse-consent-overlay--visible' );
			modal.classList.add( 'seopulse-consent-modal--visible' );
			modal.focus();
			setupFocusTrap( modal );
		} );

		// Prevent body scroll
		document.body.style.overflow = 'hidden';
	}

	function hideModal() {
		if ( ! modal || ! overlay ) {
			return;
		}
		modal.classList.remove( 'seopulse-consent-modal--visible' );
		overlay.classList.remove( 'seopulse-consent-overlay--visible' );
		modal.classList.add( 'seopulse-consent-modal--hiding' );

		clearTimeout( modalTimer );
		modalTimer = setTimeout( function () {
			modal.style.display = 'none';
			overlay.style.display = 'none';
			overlay.setAttribute( 'aria-hidden', 'true' );
			modal.classList.remove( 'seopulse-consent-modal--hiding' );
		}, 300 );

		// Restore body scroll
		document.body.style.overflow = '';
		removeFocusTrap();
	}

	function showReopenButton() {
		if ( ! reopenBtn ) {
			return;
		}
		reopenBtn.style.display = '';
		reopenBtn.classList.add( 'seopulse-consent-reopen--visible' );
	}

	// ── Theme ───────────────────────────────────────────────────
	function applyTheme( el ) {
		let theme = settings.theme || 'light';
		if ( theme === 'auto' ) {
			theme =
				window.matchMedia &&
				window.matchMedia( '(prefers-color-scheme: dark)' ).matches
					? 'dark'
					: 'light';
		}
		el.setAttribute( 'data-theme', theme );
	}

	// ── Focus trap (accessibility) ──────────────────────────────
	let focusTrapHandler = null;

	function setupFocusTrap( container ) {
		removeFocusTrap();
		focusTrapHandler = function ( e ) {
			if ( e.key !== 'Tab' && e.keyCode !== 9 ) {
				return;
			}

			const focusable = container.querySelectorAll(
				'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])'
			);
			if ( focusable.length === 0 ) {
				return;
			}

			const first = focusable[ 0 ];
			const last = focusable[ focusable.length - 1 ];

			if ( e.shiftKey ) {
				if ( first.ownerDocument.activeElement === first ) {
					e.preventDefault();
					last.focus();
				}
			} else if ( last.ownerDocument.activeElement === last ) {
				e.preventDefault();
				first.focus();
			}
		};
		document.addEventListener( 'keydown', focusTrapHandler );
	}

	function removeFocusTrap() {
		if ( focusTrapHandler ) {
			document.removeEventListener( 'keydown', focusTrapHandler );
			focusTrapHandler = null;
		}
	}

	if ( settings.mode === 'wp_consent_api' ) {
		runWpConsentGate();
		return;
	}

	// ── Public API ──────────────────────────────────────────────
	window.SEOPulseConsent = {
		/**
		 * Open the preferences modal programmatically
		 */
		openPreferences() {
			handleOpenModal();
		},

		/**
		 * Get current consent state
		 * @return {Object|null}
		 */
		getConsent() {
			const stored = getStoredConsent();
			return stored ? stored.categories : null;
		},

		/**
		 * Check if a specific category is consented
		 * @param {string} category
		 * @return {boolean}
		 */
		hasConsent( category ) {
			const stored = getStoredConsent();
			if ( ! stored || ! stored.categories ) {
				return false;
			}
			if ( category === 'essential' ) {
				return true;
			}
			return !! stored.categories[ category ];
		},

		/**
		 * Revoke all consents
		 */
		revokeAll() {
			const previous = getStoredConsent();
			const hadConsent = !! (
				previous &&
				( previous.categories.statistics ||
					previous.categories.marketing ||
					previous.categories.preferences )
			);
			setCookie( COOKIE_NAME, '', -1 );
			if ( GCM_V2 ) {
				updateGoogleConsentMode( {
					statistics: false,
					marketing: false,
					preferences: false,
				} );
			}
			purgeRefusedCookies( {} );
			forgetWpConsent();
			allowedPurposes = {};
			showBanner();
			if ( reopenBtn ) {
				reopenBtn.style.display = 'none';
			}
			// Stop what the withdrawn choice had loaded.
			if ( hadConsent ) {
				location.reload();
			}
		},

		/**
		 * Listen for consent changes
		 * @param {Function} callback
		 */
		onChange( callback ) {
			document.addEventListener( 'seopulse:consent', function ( e ) {
				callback( e.detail.categories );
			} );
		},
	};

	// ── Boot ────────────────────────────────────────────────────
	// Visitor has already made a choice: apply consent immediately without waiting for DOMContentLoaded.
	// This script is in the <head>, after the default Consent Mode and before any GTM loading.
	const earlyConsent = getStoredConsent();
	if ( earlyConsent && earlyConsent.categories ) {
		// A tracker may have written its cookie again while the page was being left.
		purgeRefusedCookies( earlyConsent.categories );
		applyConsent( earlyConsent.categories );
	} else {
		forgetWpConsent();
	}
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
		document.addEventListener( 'DOMContentLoaded', startEmbeds );
	} else {
		init();
		startEmbeds();
	}
} )();
