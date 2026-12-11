/**
 * SEOPulse: universal bubble on the front of the site.
 *
 * For the page builders that have no adapter of their own (Beaver Builder, Avada, Oxygen, Divi...): a
 * floating button that opens a small SEO panel on the page itself, where the person is editing. It reads
 * the saved analysis, shows the main issues, edits the title, the description and the focus keywords, and
 * links to the WordPress editor. It talks to the REST routes the editor sidebar uses.
 *
 * Plain JavaScript in a shadow root: no build, and no clash with the styles of the theme or of the builder.
 * Settings come from window.seopulseFrontBubble (see Modules\PageBuilders\FrontBubble).
 *
 * @param root
 * @since 2.0.0
 */
( function ( root ) {
	'use strict';

	/**
	 * Colour of a score, same thresholds as the editor sidebar.
	 * @param score
	 */
	function scoreColor( score ) {
		if ( score >= 80 ) {
			return '#10b981';
		}
		if ( score >= 60 ) {
			return '#3b82f6';
		}
		if ( score >= 40 ) {
			return '#f59e0b';
		}
		return '#ef4444';
	}

	const SEVERITIES = [ 'critical', 'high', 'medium', 'low' ];

	/**
	 * The issues of an analysis as a flat list, most severe first.
	 * @param issues
	 */
	function flattenIssues( issues ) {
		const out = [];
		SEVERITIES.forEach( function ( severity ) {
			( ( issues && issues[ severity ] ) || [] ).forEach(
				function ( issue ) {
					if ( issue && issue.message ) {
						out.push( {
							severity,
							message: String( issue.message ),
						} );
					}
				}
			);
		} );
		return out;
	}

	/**
	 * State of a text length against its target: 'empty', 'short', 'good' or 'long'.
	 * @param length
	 * @param min
	 * @param max
	 */
	function lengthState( length, min, max ) {
		if ( length === 0 ) {
			return 'empty';
		}
		if ( length < min ) {
			return 'short';
		}
		if ( length > max ) {
			return 'long';
		}
		return 'good';
	}

	/**
	 * "a, b ,, c" as ['a', 'b', 'c'], without duplicates (case-insensitive).
	 * @param text
	 */
	function parseKeywords( text ) {
		const seen = {};
		return String( text || '' )
			.split( ',' )
			.map( function ( k ) {
				return k.trim();
			} )
			.filter( function ( k ) {
				const key = k.toLowerCase();
				if ( ! k || seen[ key ] ) {
					return false;
				}
				seen[ key ] = true;
				return true;
			} );
	}

	const helpers = {
		scoreColor,
		flattenIssues,
		lengthState,
		parseKeywords,
	};

	if ( typeof module !== 'undefined' && module.exports ) {
		module.exports = helpers;
	}

	const cfg = root.seopulseFrontBubble;

	if (
		! cfg ||
		! root.document ||
		! cfg.postId ||
		( root.top !== root.self && ! cfg.allowFrame )
	) {
		return;
	}

	const doc = root.document;
	const DEFAULTS = {
		open: 'Open the SEOPulse panel',
		close: 'Close',
		title: 'SEOPulse',
		tabSummary: 'Summary',
		tabSnippet: 'Search appearance',
		noAnalysis: 'No analysis yet for this content.',
		noIssues: 'No issues found.',
		more: '%d more in the WordPress editor.',
		analyze: 'Analyze',
		analyzing: 'Analyzing…',
		analyzed: 'Analysis updated.',
		openEditor: 'Open the WordPress editor',
		savedNote:
			'The analysis covers the last saved version of the content: save your page in the builder first.',
		fieldTitle: 'SEO title',
		description: 'Meta description',
		keywords: 'Focus keywords',
		keywordsHelp: 'Separate them with commas.',
		save: 'Save',
		saving: 'Saving…',
		saved: 'Saved.',
		error: 'The request failed. Reload the page and try again.',
		tabSocial: 'Social',
		tabAdvanced: 'Advanced',
		tabSettings: 'Settings',
		checks: '%1$d of %2$d checks passed',
		byCategory: 'By category',
		quickWins: 'Quick wins',
		issuesTitle: 'Issues',
		points: '+%d points',
		catContent: 'Content structure',
		catMeta: 'Meta tags',
		catReadability: 'Readability',
		catTechnical: 'Technical SEO',
		catPerformance: 'Performance',
		preview: 'Search preview',
		ogTitle: 'Social title',
		ogDescription: 'Social description',
		ogImage: 'Social image URL',
		twitterCard: 'X / Twitter card',
		cardDefault: 'Default',
		cardSummary: 'Summary',
		cardLarge: 'Summary with a large image',
		socialHelp: 'Leave empty to use the SEO title and description.',
		robotsDefault: 'Use the default for this content type',
		noindex: 'Hide from search results (noindex)',
		nofollow: 'Do not follow the links (nofollow)',
		noimageindex: 'Do not index the images (noimageindex)',
		nosnippet: 'Show no snippet (nosnippet)',
		canonical: 'Canonical URL',
		canonicalHelp: 'Leave empty to use the address of the page.',
		moreInEditor:
			'The redirection, the sitemap and the other options are in the WordPress editor.',
		settingsNote: 'These settings only apply to you, in this browser.',
		showScore: 'Show the score on the button',
		widePanel: 'Wider panel',
		resetPosition: 'Reset the position',
		positionReset: 'Position reset.',
	};
	const t = Object.assign( {}, DEFAULTS, cfg.i18n || {} );
	const SETTINGS_KEY = 'seopulseBubbleSettings';
	let settings = { score: true, wide: false };
	try {
		settings = Object.assign(
			settings,
			JSON.parse( root.localStorage.getItem( SETTINGS_KEY ) || '{}' )
		);
	} catch ( e ) {}

	function saveSettings() {
		try {
			root.localStorage.setItem(
				SETTINGS_KEY,
				JSON.stringify( settings )
			);
		} catch ( e ) {}
	}
	const state = {
		open: false,
		loaded: false,
		analysis: null,
		meta: null,
		keywords: [],
	};

	const CSS =
		':host{all:initial}*{box-sizing:border-box;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}' +
		'.bubble{position:fixed;' +
		( cfg.position === 'right' ? 'right' : 'left' ) +
		':16px;bottom:16px;z-index:2147483000}' +
		'.btn{width:48px;height:48px;border-radius:50%;border:0;background:#1d2327;color:#fff;cursor:pointer;box-shadow:0 2px 10px rgba(0,0,0,.35);font-size:15px;font-weight:700;display:flex;align-items:center;justify-content:center}' +
		'.btn:focus-visible,.close:focus-visible,.tab:focus-visible,.action:focus-visible,input:focus-visible,textarea:focus-visible{outline:2px solid #3b82f6;outline-offset:2px}' +
		'.btn[data-score]{border:3px solid var(--c)}' +
		'.panel{position:absolute;bottom:60px;' +
		( cfg.position === 'right' ? 'right' : 'left' ) +
		':0;width:360px;max-width:calc(100vw - 32px);max-height:min(560px,calc(100vh - 100px));overflow:auto;background:#fff;color:#1d2327;border-radius:8px;box-shadow:0 8px 30px rgba(0,0,0,.3);font-size:13px;line-height:1.45}' +
		'.panel[hidden]{display:none}' +
		'.btn{touch-action:none}.bubble.moving .btn{cursor:grabbing}.bubble.moving{user-select:none}' +
		'.bubble.below .panel{bottom:auto;top:60px}.bubble.start .panel{left:0;right:auto}.bubble.end .panel{right:0;left:auto}' +
		'.head{display:flex;align-items:center;gap:8px;padding:12px 14px;border-bottom:1px solid #e0e0e0;position:sticky;top:0;background:#fff}' +
		'.head h2{margin:0;font-size:14px;flex:1}.close{border:0;background:none;font-size:20px;line-height:1;cursor:pointer;color:#50575e}' +
		'.score{font-weight:700;font-size:20px}.tabs{display:flex;border-bottom:1px solid #e0e0e0}' +
		'.tab{flex:1;padding:9px;border:0;background:none;cursor:pointer;font-size:13px;color:#50575e;border-bottom:2px solid transparent}' +
		'.tab[aria-selected=true]{color:#1d2327;border-bottom-color:#3b82f6;font-weight:600}.body{padding:14px}' +
		'.issue{display:flex;gap:8px;margin:0 0 8px}.dot{flex:none;width:8px;height:8px;border-radius:50%;margin-top:6px}' +
		'.critical{background:#ef4444}.high{background:#f59e0b}.medium{background:#3b82f6}.low{background:#9ca3af}' +
		'label{display:block;font-weight:600;margin:0 0 4px}.field{margin:0 0 12px}' +
		'input,textarea{width:100%;border:1px solid #8c8f94;border-radius:4px;padding:7px 8px;font-size:13px;color:#1d2327;background:#fff}textarea{min-height:70px;resize:vertical}' +
		'.count{font-size:12px;color:#50575e;margin-top:3px}.count.good{color:#047857}.count.long{color:#b91c1c}' +
		'.action{border:1px solid #1d2327;background:#1d2327;color:#fff;border-radius:4px;padding:7px 12px;font-size:13px;cursor:pointer}' +
		'.action.secondary{background:#fff;color:#1d2327}.action[disabled]{opacity:.6;cursor:default}.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}' +
		'.note{color:#50575e;font-size:12px;margin:10px 0 0}.msg{margin:10px 0 0;font-size:12px}.msg.error{color:#b91c1c}.msg.ok{color:#047857}' +
		'a{color:#2271b1}' +
		'.tabs{flex-wrap:wrap}.tab{flex:1 1 auto;padding:9px 4px;font-size:12px}.bubble.wide .panel{width:480px}' +
		'select{width:100%;border:1px solid #8c8f94;border-radius:4px;padding:6px 8px;font-size:13px;background:#fff;color:#1d2327}' +
		'.check{display:flex;gap:8px;align-items:flex-start;font-weight:400;margin:0 0 8px}.check input{width:auto;margin-top:2px}' +
		'h3{font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:#50575e;margin:16px 0 8px}h3:first-child{margin-top:0}' +
		'.meter{height:6px;border-radius:3px;background:#f0f0f1;overflow:hidden}.meter>span{display:block;height:100%}' +
		'.cat{display:grid;grid-template-columns:1fr auto;gap:2px 8px;margin:0 0 8px}.cat .meter{grid-column:1/3}.cat b{font-variant-numeric:tabular-nums}' +
		'.win{margin:0 0 8px;padding:6px 8px;border-left:3px solid #10b981;background:#f6f7f7;border-radius:0 4px 4px 0}.win small{display:block;color:#047857}' +
		'.serp{margin:0 0 14px;padding:10px 12px;border:1px solid #e0e0e0;border-radius:8px;font-family:Arial,sans-serif}.serp *{font-family:Arial,sans-serif}' +
		'.serp .u{color:#202124;font-size:12px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.serp .tt{color:#1a0dab;font-size:18px;line-height:1.3;margin:2px 0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}' +
		'.serp .dd{color:#4d5156;font-size:13px;line-height:1.5;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}' +
		'.og-img{display:block;max-width:100%;max-height:120px;margin-top:6px;border-radius:4px}';

	function el( tag, attrs, children ) {
		const node = doc.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( key ) {
			if ( key === 'text' ) {
				node.textContent = attrs[ key ];
			} else if ( key.slice( 0, 2 ) === 'on' ) {
				node.addEventListener( key.slice( 2 ), attrs[ key ] );
			} else {
				node.setAttribute( key, attrs[ key ] );
			}
		} );
		( children || [] ).forEach( function ( child ) {
			if ( child ) {
				node.appendChild( child );
			}
		} );
		return node;
	}

	function request( path, method, body ) {
		return root
			.fetch( cfg.restUrl + path, {
				method: method || 'GET',
				credentials: 'same-origin',
				headers: {
					'X-WP-Nonce': cfg.nonce,
					'Content-Type': 'application/json',
				},
				body: body ? JSON.stringify( body ) : undefined,
			} )
			.then( function ( response ) {
				return response.text().then( function ( text ) {
					let data = null;
					try {
						data = text ? JSON.parse( text ) : null;
					} catch ( e ) {
						throw new Error( t.error );
					}
					if ( ! response.ok || ! data ) {
						throw new Error( ( data && data.message ) || t.error );
					}
					return data;
				} );
			} );
	}

	const host = el( 'div', { id: 'seopulse-front-bubble' } );
	const shadow = host.attachShadow
		? host.attachShadow( { mode: 'open' } )
		: host;
	let button;
	let bubbleEl;
	let panel;
	let content;
	let tab = cfg.analysis ? 'summary' : 'snippet';

	function refreshButton() {
		const score =
			state.analysis && typeof state.analysis.total_score === 'number'
				? state.analysis.total_score
				: null;
		if ( score === null || ! settings.score ) {
			button.textContent = 'S';
			button.removeAttribute( 'data-score' );
		} else {
			button.textContent = String( Math.round( score ) );
			button.setAttribute( 'data-score', String( score ) );
			button.style.setProperty( '--c', scoreColor( score ) );
		}
	}

	function message( text, kind ) {
		const box = content.querySelector( '.msg' );
		if ( ! box ) {
			return;
		}
		box.textContent = text || '';
		box.className = 'msg ' + ( kind || '' );
	}

	const CATEGORY_LABELS = {
		content: 'catContent',
		meta: 'catMeta',
		readability: 'catReadability',
		technical: 'catTechnical',
		performance: 'catPerformance',
	};

	/**
	 * The category scores, rounded, the weakest first.
	 * @param scores
	 */
	function categoryRows( scores ) {
		return Object.keys( scores || {} )
			.map( function ( key ) {
				const entry = scores[ key ];
				const value =
					entry && typeof entry === 'object' ? entry.score : entry;
				return {
					key,
					label: CATEGORY_LABELS[ key ],
					score: Math.round( Number( value ) || 0 ),
				};
			} )
			.sort( function ( a, b ) {
				return a.score - b.score;
			} );
	}

	function meter( value ) {
		const pct = Math.max(
			0,
			Math.min( 100, Math.round( Number( value ) || 0 ) )
		);
		return el( 'div', { class: 'meter', role: 'presentation' }, [
			el( 'span', {
				style: 'width:' + pct + '%;background:' + scoreColor( pct ),
			} ),
		] );
	}

	function renderSummary() {
		const wrap = el( 'div', { class: 'body' } );
		const analysis = state.analysis;

		if ( ! analysis ) {
			wrap.appendChild( el( 'p', { text: t.noAnalysis } ) );
		} else {
			wrap.appendChild(
				el( 'p', {
					class: 'score',
					style: 'color:' + scoreColor( analysis.total_score || 0 ),
					text: Math.round( analysis.total_score || 0 ) + ' / 100',
				} )
			);
			const criteria = analysis.criteria_breakdown;
			if ( criteria && criteria.total_checks > 0 ) {
				wrap.appendChild( meter( criteria.completion_percentage ) );
				wrap.appendChild(
					el( 'p', {
						class: 'note',
						style: 'margin-top:4px',
						text: t.checks
							.replace( '%1$d', criteria.passed_checks )
							.replace( '%2$d', criteria.total_checks ),
					} )
				);
			}
			const cats = categoryRows( analysis.scores );
			if ( cats.length ) {
				wrap.appendChild( el( 'h3', { text: t.byCategory } ) );
				cats.forEach( function ( cat ) {
					wrap.appendChild(
						el( 'div', { class: 'cat' }, [
							el( 'span', { text: t[ cat.label ] || cat.key } ),
							el( 'b', {
								style: 'color:' + scoreColor( cat.score ),
								text: String( cat.score ),
							} ),
							meter( cat.score ),
						] )
					);
				} );
			}
			const wins = (
				( analysis.recommendations &&
					analysis.recommendations.quick_wins ) ||
				[]
			).slice( 0, 3 );
			if ( wins.length ) {
				wrap.appendChild( el( 'h3', { text: t.quickWins } ) );
				wins.forEach( function ( win ) {
					wrap.appendChild(
						el( 'div', { class: 'win' }, [
							el( 'span', { text: win.message } ),
							win.estimated_impact > 0
								? el( 'small', {
										text: t.points.replace(
											'%d',
											win.estimated_impact
										),
								  } )
								: null,
						] )
					);
				} );
			}
			const issues = flattenIssues( analysis.issues );
			if ( issues.length ) {
				wrap.appendChild( el( 'h3', { text: t.issuesTitle } ) );
			}
			if ( ! issues.length ) {
				wrap.appendChild( el( 'p', { text: t.noIssues } ) );
			}
			issues.slice( 0, 12 ).forEach( function ( issue ) {
				wrap.appendChild(
					el( 'p', { class: 'issue' }, [
						el( 'span', {
							class: 'dot ' + issue.severity,
							'aria-hidden': 'true',
						} ),
						el( 'span', { text: issue.message } ),
					] )
				);
			} );
			if ( issues.length > 12 ) {
				wrap.appendChild(
					el( 'p', {
						class: 'note',
						text: t.more.replace(
							'%d',
							String( issues.length - 12 )
						),
					} )
				);
			}
		}

		wrap.appendChild(
			el( 'div', { class: 'row' }, [
				el( 'button', {
					type: 'button',
					class: 'action',
					id: 'run',
					text: t.analyze,
					onclick: runAnalysis,
				} ),
				cfg.editUrl
					? el( 'a', {
							href: cfg.editUrl,
							target: '_blank',
							rel: 'noopener',
							text: t.openEditor,
					  } )
					: null,
			] )
		);
		wrap.appendChild( el( 'p', { class: 'note', text: t.savedNote } ) );
		wrap.appendChild( el( 'p', { class: 'msg', role: 'status' } ) );
		return wrap;
	}

	function counter( input, min, max ) {
		const out = el( 'div', { class: 'count' } );
		function update() {
			const n = input.value.length;
			out.textContent = n + ' / ' + max;
			out.className = 'count ' + lengthState( n, min, max );
		}
		input.addEventListener( 'input', update );
		update();
		return out;
	}

	function renderSnippet() {
		const meta = state.meta || {};
		const title = el( 'input', {
			type: 'text',
			id: 'f-title',
			value: meta.title || '',
		} );
		const desc = el( 'textarea', { id: 'f-desc' } );
		desc.value = meta.description || '';
		const kw = el( 'input', {
			type: 'text',
			id: 'f-kw',
			value: state.keywords.join( ', ' ),
		} );

		const pvTitle = el( 'div', { class: 'tt' } );
		const pvDesc = el( 'div', { class: 'dd' } );
		function updatePreview() {
			pvTitle.textContent = title.value || cfg.postTitle || '';
			pvDesc.textContent = desc.value;
		}
		title.addEventListener( 'input', updatePreview );
		desc.addEventListener( 'input', updatePreview );
		updatePreview();

		const wrap = el( 'div', { class: 'body' }, [
			el( 'div', { class: 'serp', 'aria-label': t.preview }, [
				el( 'div', { class: 'u', text: cfg.permalink || '' } ),
				pvTitle,
				pvDesc,
			] ),
			el( 'div', { class: 'field' }, [
				el( 'label', { for: 'f-title', text: t.fieldTitle } ),
				title,
				counter( title, 30, 60 ),
			] ),
			el( 'div', { class: 'field' }, [
				el( 'label', { for: 'f-desc', text: t.description } ),
				desc,
				counter( desc, 70, 160 ),
			] ),
			el( 'div', { class: 'field' }, [
				el( 'label', { for: 'f-kw', text: t.keywords } ),
				kw,
				el( 'div', { class: 'count', text: t.keywordsHelp } ),
			] ),
			el( 'div', { class: 'row' }, [
				el( 'button', {
					type: 'button',
					class: 'action',
					id: 'save',
					text: t.save,
					onclick() {
						save(
							{ title: title.value, description: desc.value },
							parseKeywords( kw.value )
						);
					},
				} ),
			] ),
			el( 'p', { class: 'msg', role: 'status' } ),
		] );
		return wrap;
	}

	function render() {
		content.textContent = '';

		const tabs = el( 'div', { class: 'tabs', role: 'tablist' } );
		[
			[ 'summary', t.tabSummary ],
			[ 'snippet', t.tabSnippet ],
			[ 'social', t.tabSocial ],
			[ 'advanced', t.tabAdvanced ],
			[ 'settings', t.tabSettings ],
		].forEach( function ( item ) {
			if ( item[ 0 ] === 'summary' && ! cfg.analysis ) {
				return;
			}
			tabs.appendChild(
				el( 'button', {
					type: 'button',
					role: 'tab',
					class: 'tab',
					'aria-selected': String( tab === item[ 0 ] ),
					text: item[ 1 ],
					onclick() {
						tab = item[ 0 ];
						render();
					},
				} )
			);
		} );

		content.appendChild( tabs );
		const renderers = {
			summary: renderSummary,
			snippet: renderSnippet,
			social: renderSocial,
			advanced: renderAdvanced,
			settings: renderSettings,
		};
		content.appendChild( ( renderers[ tab ] || renderSnippet )() );
	}

	function load() {
		if ( state.loaded ) {
			return;
		}
		state.loaded = true;
		const jobs = [
			request( 'meta-seo/' + cfg.postId ).then( function ( res ) {
				state.meta = ( res.data && res.data.meta ) || {};
				state.keywords = ( res.data && res.data.focus_keywords ) || [];
			} ),
		];
		if ( cfg.analysis ) {
			jobs.push(
				request( 'analyze/' + cfg.postId ).then( function ( res ) {
					state.analysis = ( res.data && res.data.analysis ) || null;
				} )
			);
		}
		Promise.all( jobs ).then( render, function ( error ) {
			state.loaded = false;
			render();
			message( error.message, 'error' );
		} );
	}

	function runAnalysis() {
		const run = content.querySelector( '#run' );
		run.disabled = true;
		message( t.analyzing );
		request( 'analyze', 'POST', {
			post_id: cfg.postId,
			force_refresh: true,
		} ).then(
			function ( res ) {
				state.analysis =
					( res.data && ( res.data.analysis || res.data ) ) || null;
				refreshButton();
				render();
				message( t.analyzed, 'ok' );
			},
			function ( error ) {
				run.disabled = false;
				message( error.message, 'error' );
			}
		);
	}

	/**
	 * Saves fields of the SEO meta of the post (the server merges them with what is stored).
	 * @param body
	 * @param after
	 */
	function saveMeta( body, after ) {
		const btn = content.querySelector( '#save' );
		btn.disabled = true;
		message( t.saving );
		request( 'meta-seo/' + cfg.postId, 'POST', body ).then(
			function () {
				const fields = Object.assign( {}, body );
				delete fields.focus_keywords;
				state.meta = Object.assign( {}, state.meta, fields );
				if ( body.focus_keywords ) {
					state.keywords = body.focus_keywords;
				}
				if ( after ) {
					after();
				}
				btn.disabled = false;
				message( t.saved, 'ok' );
			},
			function ( error ) {
				btn.disabled = false;
				message( error.message, 'error' );
			}
		);
	}

	function save( fields, keywords ) {
		const body = { title: fields.title, description: fields.description };
		if ( keywords.length || state.keywords.length ) {
			body.focus_keywords = keywords;
		}
		saveMeta( body, function () {
			state.keywords = keywords;
		} );
	}

	function field( id, label, input, help ) {
		return el( 'div', { class: 'field' }, [
			el( 'label', { for: id, text: label } ),
			input,
			help ? el( 'div', { class: 'count', text: help } ) : null,
		] );
	}

	function saveRow() {
		return [
			el( 'div', { class: 'row' }, [
				el( 'button', {
					type: 'button',
					class: 'action',
					id: 'save',
					text: t.save,
				} ),
			] ),
			el( 'p', { class: 'msg', role: 'status' } ),
		];
	}

	function renderSocial() {
		const meta = state.meta || {};
		const ogTitle = el( 'input', {
			type: 'text',
			id: 'f-ogt',
			value: meta.og_title || '',
		} );
		const ogDesc = el( 'textarea', { id: 'f-ogd' } );
		ogDesc.value = meta.og_description || '';
		const ogImage = el( 'input', {
			type: 'url',
			id: 'f-ogi',
			value: meta.og_image || '',
		} );
		const card = el( 'select', { id: 'f-card' }, [
			el( 'option', { value: '', text: t.cardDefault } ),
			el( 'option', { value: 'summary', text: t.cardSummary } ),
			el( 'option', { value: 'summary_large_image', text: t.cardLarge } ),
		] );
		card.value = meta.twitter_card || '';
		const img = el( 'img', { class: 'og-img', alt: '' } );
		function updateImage() {
			if ( /^https?:\/\//.test( ogImage.value ) ) {
				img.src = ogImage.value;
				img.hidden = false;
			} else {
				img.hidden = true;
			}
		}
		img.addEventListener( 'error', function () {
			img.hidden = true;
		} );
		ogImage.addEventListener( 'change', updateImage );
		updateImage();

		const wrap = el(
			'div',
			{ class: 'body' },
			[
				field( 'f-ogt', t.ogTitle, ogTitle ),
				field( 'f-ogd', t.ogDescription, ogDesc, t.socialHelp ),
				el( 'div', { class: 'field' }, [
					el( 'label', { for: 'f-ogi', text: t.ogImage } ),
					ogImage,
					img,
				] ),
				field( 'f-card', t.twitterCard, card ),
			].concat( saveRow() )
		);
		wrap.querySelector( '#save' ).addEventListener( 'click', function () {
			saveMeta( {
				og_title: ogTitle.value,
				og_description: ogDesc.value,
				og_image: ogImage.value.trim(),
				twitter_card: card.value,
			} );
		} );
		return wrap;
	}

	const ROBOTS_SWITCHES = [
		'noindex',
		'nofollow',
		'noimageindex',
		'nosnippet',
	];
	const ROBOTS_KNOWN = [
		'index',
		'follow',
		'all',
		'none',
		'noindex',
		'nofollow',
		'noimageindex',
		'nosnippet',
	];

	function robotsTokens( value ) {
		return String( value || '' )
			.toLowerCase()
			.split( ',' )
			.map( function ( token ) {
				return token.trim();
			} )
			.filter( Boolean );
	}

	/**
	 * The robots value of the four switches, keeping the directives the panel does not handle (noarchive, max-snippet...).
	 * @param on
	 * @param extras
	 */
	function composeRobots( on, extras ) {
		const parts = [
			on.noindex ? 'noindex' : 'index',
			on.nofollow ? 'nofollow' : 'follow',
		];
		[ 'noimageindex', 'nosnippet' ].forEach( function ( flag ) {
			if ( on[ flag ] ) {
				parts.push( flag );
			}
		} );
		return parts.concat( extras ).join( ',' );
	}

	function renderAdvanced() {
		const meta = state.meta || {};
		const tokens = robotsTokens( meta.robots );
		const extras = tokens.filter( function ( token ) {
			return ROBOTS_KNOWN.indexOf( token ) === -1;
		} );
		const inherit = el( 'input', { type: 'checkbox', id: 'f-inherit' } );
		inherit.checked = tokens.length === 0;
		const boxes = {};
		const rows = ROBOTS_SWITCHES.map( function ( name ) {
			const box = el( 'input', { type: 'checkbox', id: 'f-' + name } );
			box.checked =
				tokens.indexOf( name ) !== -1 ||
				( tokens.indexOf( 'none' ) !== -1 &&
					( name === 'noindex' || name === 'nofollow' ) );
			boxes[ name ] = box;
			return el( 'label', { class: 'check', for: 'f-' + name }, [
				box,
				el( 'span', { text: t[ name ] } ),
			] );
		} );
		function sync() {
			ROBOTS_SWITCHES.forEach( function ( name ) {
				boxes[ name ].disabled = inherit.checked;
			} );
		}
		inherit.addEventListener( 'change', sync );
		sync();
		const canonical = el( 'input', {
			type: 'url',
			id: 'f-canonical',
			value: meta.canonical || '',
		} );

		const wrap = el(
			'div',
			{ class: 'body' },
			[
				el( 'label', { class: 'check', for: 'f-inherit' }, [
					inherit,
					el( 'span', { text: t.robotsDefault } ),
				] ),
				el( 'div', { style: 'margin:0 0 12px 4px' }, rows ),
				field( 'f-canonical', t.canonical, canonical, t.canonicalHelp ),
			].concat( saveRow(), [
				el( 'p', { class: 'note', text: t.moreInEditor } ),
			] )
		);
		wrap.querySelector( '#save' ).addEventListener( 'click', function () {
			const on = {};
			ROBOTS_SWITCHES.forEach( function ( name ) {
				on[ name ] = boxes[ name ].checked;
			} );
			saveMeta( {
				robots: inherit.checked ? '' : composeRobots( on, extras ),
				canonical: canonical.value.trim(),
			} );
		} );
		return wrap;
	}

	function renderSettings() {
		function check( id, label, key, onChange ) {
			const box = el( 'input', { type: 'checkbox', id } );
			box.checked = !! settings[ key ];
			box.addEventListener( 'change', function () {
				settings[ key ] = box.checked;
				saveSettings();
				onChange();
			} );
			return el( 'label', { class: 'check', for: id }, [
				box,
				el( 'span', { text: label } ),
			] );
		}
		return el( 'div', { class: 'body' }, [
			check( 's-score', t.showScore, 'score', refreshButton ),
			check( 's-wide', t.widePanel, 'wide', applySettings ),
			el( 'div', { class: 'row' }, [
				el( 'button', {
					type: 'button',
					class: 'action secondary',
					id: 'reset',
					text: t.resetPosition,
					onclick: resetPosition,
				} ),
			] ),
			el( 'p', { class: 'msg', role: 'status' } ),
			el( 'p', { class: 'note', text: t.settingsNote } ),
		] );
	}

	function applySettings() {
		bubbleEl.classList.toggle( 'wide', !! settings.wide );
	}

	function resetPosition() {
		[ 'left', 'top', 'right', 'bottom' ].forEach( function ( side ) {
			bubbleEl.style[ side ] = '';
		} );
		[ 'below', 'start', 'end' ].forEach( function ( name ) {
			bubbleEl.classList.remove( name );
		} );
		try {
			root.localStorage.removeItem( STORE_KEY );
		} catch ( e ) {}
		message( t.positionReset, 'ok' );
	}

	function toggle( open ) {
		state.open = typeof open === 'boolean' ? open : ! state.open;
		panel.hidden = ! state.open;
		button.setAttribute( 'aria-expanded', String( state.open ) );
		if ( state.open ) {
			load();
		} else {
			button.focus();
		}
	}

	/** Alt + arrows on the button: 24 px at a time. */
	const MOVE_STEPS = {
		ArrowLeft: [ -1, 0 ],
		ArrowRight: [ 1, 0 ],
		ArrowUp: [ 0, -1 ],
		ArrowDown: [ 0, 1 ],
	};

	function moveWithKeyboard( event ) {
		const step = MOVE_STEPS[ event.key ];
		if ( ! event.altKey || ! step ) {
			return false;
		}
		const pos = currentPosition();
		savePosition( place( pos.x + step[ 0 ] * 24, pos.y + step[ 1 ] * 24 ) );
		return true;
	}

	/**
	 * A builder listens to the keyboard on the whole page (Divi: shortcuts for undo, copy, delete, the
	 * panels...). What is typed in the bubble is not for it. This listener sits on the window, in the capture
	 * phase and is registered as soon as the script runs, so it comes before the ones of the builder; it
	 * handles the keys of the bubble itself (Escape, Alt + arrows) and keeps the events away from the page.
	 * The keys still reach the field: only their spread is stopped, never their effect.
	 */
	function shieldKeys() {
		[ 'keydown', 'keyup', 'keypress' ].forEach( function ( type ) {
			root.addEventListener(
				type,
				function ( event ) {
					const path = event.composedPath ? event.composedPath() : [];
					if ( path.indexOf( host ) === -1 ) {
						return;
					}
					if ( type === 'keydown' ) {
						if ( event.key === 'Escape' && state.open ) {
							toggle( false );
						} else if (
							button &&
							event.target === host &&
							shadow.activeElement === button
						) {
							moveWithKeyboard( event ) && event.preventDefault();
						}
					}
					event.stopImmediatePropagation();
				},
				true
			);
		} );
	}
	shieldKeys();

	let justDragged = false;
	var STORE_KEY = 'seopulseBubblePosition';
	const SIZE = 48;
	const MARGIN = 8;

	function clamp( value, min, max ) {
		return Math.min( Math.max( value, min ), Math.max( min, max ) );
	}

	/**
	 * Put the bubble at x, y (top left of the button, in pixels), kept inside the window, and open the panel towards the free side.
	 * @param x
	 * @param y
	 */
	function place( x, y ) {
		const vw = root.innerWidth || doc.documentElement.clientWidth;
		const vh = root.innerHeight || doc.documentElement.clientHeight;
		x = clamp( x, MARGIN, vw - SIZE - MARGIN );
		y = clamp( y, MARGIN, vh - SIZE - MARGIN );
		bubbleEl.style.left = x + 'px';
		bubbleEl.style.top = y + 'px';
		bubbleEl.style.right = 'auto';
		bubbleEl.style.bottom = 'auto';
		bubbleEl.classList.toggle( 'below', y + SIZE / 2 < vh / 2 );
		bubbleEl.classList.toggle( 'end', x + SIZE / 2 > vw / 2 );
		bubbleEl.classList.toggle( 'start', x + SIZE / 2 <= vw / 2 );
		return { x, y };
	}

	function savePosition( pos ) {
		const vw = root.innerWidth || 1;
		const vh = root.innerHeight || 1;
		try {
			root.localStorage.setItem(
				STORE_KEY,
				JSON.stringify( {
					x: pos.x / ( vw - SIZE ),
					y: pos.y / ( vh - SIZE ),
				} )
			);
		} catch ( e ) {}
	}

	function savedPosition() {
		try {
			const saved = JSON.parse(
				root.localStorage.getItem( STORE_KEY ) || 'null'
			);
			if (
				saved &&
				typeof saved.x === 'number' &&
				typeof saved.y === 'number'
			) {
				return {
					x: saved.x * ( root.innerWidth - SIZE ),
					y: saved.y * ( root.innerHeight - SIZE ),
				};
			}
		} catch ( e ) {}
		return null;
	}

	function currentPosition() {
		const rect = button.getBoundingClientRect();
		return { x: rect.left, y: rect.top };
	}

	/**
	 * The button moves with the mouse, the finger or the keyboard (Alt + arrows). A press that barely moves is
	 * still a click. The place is kept as a share of the window, so it survives a resize and the next visit.
	 */
	function enableDrag() {
		let start = null;

		button.addEventListener( 'pointerdown', function ( event ) {
			if ( event.button !== 0 ) {
				return;
			}
			const pos = currentPosition();
			start = {
				px: event.clientX,
				py: event.clientY,
				x: pos.x,
				y: pos.y,
				moved: false,
			};
			try {
				button.setPointerCapture( event.pointerId );
			} catch ( e ) {}
		} );

		button.addEventListener( 'pointermove', function ( event ) {
			if ( ! start ) {
				return;
			}
			const dx = event.clientX - start.px;
			const dy = event.clientY - start.py;
			if ( ! start.moved && Math.abs( dx ) + Math.abs( dy ) < 5 ) {
				return;
			}
			start.moved = true;
			bubbleEl.classList.add( 'moving' );
			place( start.x + dx, start.y + dy );
		} );

		function end( event ) {
			if ( ! start ) {
				return;
			}
			const moved = start.moved;
			start = null;
			bubbleEl.classList.remove( 'moving' );
			try {
				button.releasePointerCapture( event.pointerId );
			} catch ( e ) {}
			if ( moved ) {
				// The click that follows the release is not a request to open the panel.
				justDragged = true;
				root.setTimeout( function () {
					justDragged = false;
				}, 0 );
				savePosition( currentPosition() );
			}
		}
		button.addEventListener( 'pointerup', end );
		button.addEventListener( 'pointercancel', end );

		const saved = savedPosition();
		if ( saved ) {
			place( saved.x, saved.y );
		}
		// A smaller window must not leave it out of reach.
		root.addEventListener( 'resize', function () {
			const rect = button.getBoundingClientRect();
			if ( bubbleEl.style.left ) {
				place( rect.left, rect.top );
			}
		} );
	}

	/**
	 * Builders such as Divi rebuild the body once their app is ready, which drops anything added to it
	 * before. Put the bubble back whenever it is detached (its state lives in this script, not in the node).
	 */
	function keepAttached() {
		if ( typeof root.MutationObserver !== 'function' ) {
			return;
		}
		let queued = false;
		function check() {
			queued = false;
			if ( host.parentNode !== doc.documentElement ) {
				mount();
			}
		}
		const observer = new root.MutationObserver( function () {
			if ( ! queued && host.parentNode !== doc.documentElement ) {
				queued = true;
				( root.requestAnimationFrame || root.setTimeout )( check );
			}
		} );
		observer.observe( doc.documentElement, { childList: true } );
		// Safety net for a builder that swaps the whole document element.
		root.setInterval( check, 2000 );
	}

	/**
	 * The bubble hangs off the root element, not the body: builders such as Divi rebuild, hide or restyle
	 * the body (their editor runs the page in an iframe, #et-fb-app-frame) and would take it along.
	 */
	function mount() {
		[
			[ 'display', 'block' ],
			[ 'visibility', 'visible' ],
			[ 'opacity', '1' ],
		].forEach( function ( rule ) {
			host.style.setProperty( rule[ 0 ], rule[ 1 ], 'important' );
		} );
		doc.documentElement.appendChild( host );
	}

	function build() {
		button = el( 'button', {
			type: 'button',
			class: 'btn',
			'aria-label': t.open,
			'aria-expanded': 'false',
			'aria-controls': 'panel',
			onclick() {
				if ( justDragged ) {
					justDragged = false;
					return;
				}
				toggle();
			},
			text: 'S',
		} );
		content = el( 'div' );
		panel = el(
			'div',
			{
				class: 'panel',
				id: 'panel',
				role: 'dialog',
				'aria-label': t.title,
				hidden: '',
			},
			[
				el( 'div', { class: 'head' }, [
					el( 'h2', { text: t.title } ),
					el( 'button', {
						type: 'button',
						class: 'close',
						'aria-label': t.close,
						text: '×',
						onclick() {
							toggle( false );
						},
					} ),
				] ),
				content,
			]
		);
		// On the document, not on the panel: a button disabled while it works drops the focus to the page.
		doc.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'Escape' && state.open ) {
				toggle( false );
			}
		} );

		shadow.appendChild( el( 'style', { text: CSS } ) );
		bubbleEl = el( 'div', { class: 'bubble' }, [ panel, button ] );
		shadow.appendChild( bubbleEl );
		mount();
		applySettings();
		enableDrag();
		keepAttached();
		render();

		// The score on the button as soon as it is known, without opening the panel.
		if ( cfg.analysis ) {
			request( 'analyze/' + cfg.postId ).then(
				function ( res ) {
					state.analysis = ( res.data && res.data.analysis ) || null;
					refreshButton();
				},
				function () {}
			);
		}
	}

	if ( doc.readyState === 'loading' ) {
		doc.addEventListener( 'DOMContentLoaded', build );
	} else {
		build();
	}
} )( typeof window !== 'undefined' ? window : this );
