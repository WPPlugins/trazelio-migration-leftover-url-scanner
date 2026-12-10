/**
 * Trazelio admin screen.
 *
 * Builds the UI with DOM APIs only (never innerHTML with data) and talks to
 * the trazelio/v1 REST routes through wp.apiFetch.
 */
( function () {
	'use strict';

	var apiFetch = window.wp.apiFetch;
	var i18n = window.wp.i18n;
	var __ = i18n.__;
	var _n = i18n._n;
	var sprintf = i18n.sprintf;
	var config = window.trazelioConfig || {};
	var root = document.getElementById( 'trazelio-app' );

	if ( ! root || ! apiFetch ) {
		return;
	}

	var TYPES = {
		dev: {
			label: __( 'Local / development', 'trazelio-migration-leftover-url-scanner' ),
			help: __( 'Links to localhost, private IPs or .local/.test domains only work on a developer machine.', 'trazelio-migration-leftover-url-scanner' ),
		},
		staging: {
			label: __( 'Staging / temporary', 'trazelio-migration-leftover-url-scanner' ),
			help: __( 'Links to a staging copy or a temporary hosting domain.', 'trazelio-migration-leftover-url-scanner' ),
		},
		foreign: {
			label: __( 'Other WordPress address', 'trazelio-migration-leftover-url-scanner' ),
			help: __( 'WordPress file or page links on another domain. Often an old domain of this site, sometimes a legitimate external site.', 'trazelio-migration-leftover-url-scanner' ),
		},
		insecure: {
			label: __( 'Insecure http://', 'trazelio-migration-leftover-url-scanner' ),
			help: __( 'Links to this site over http:// cause mixed content warnings on an https:// site.', 'trazelio-migration-leftover-url-scanner' ),
		},
		path: {
			label: __( 'Old server path', 'trazelio-migration-leftover-url-scanner' ),
			help: __( 'Absolute folder paths from another server, usually stored by caching, backup or builder plugins. Re-save the settings of the plugin that owns them.', 'trazelio-migration-leftover-url-scanner' ),
		},
	};

	var state = {
		scan: null,
		runs: [],
		busy: false,
		open: {},
		preview: null,
		notice: null,
		details: {},
	};

	/**
	 * Creates an element.
	 *
	 * @param {string} tag      Tag name.
	 * @param {Object} attrs    Attributes, "on*" keys become listeners.
	 * @param {...*}   children Children: nodes, strings or arrays.
	 * @return {HTMLElement} Element.
	 */
	function el( tag, attrs ) {
		var node = document.createElement( tag );
		var children = Array.prototype.slice.call( arguments, 2 );

		Object.keys( attrs || {} ).forEach( function ( key ) {
			var value = attrs[ key ];
			if ( null === value || undefined === value || false === value ) {
				return;
			}
			if ( 0 === key.indexOf( 'on' ) && 'function' === typeof value ) {
				node.addEventListener( key.slice( 2 ).toLowerCase(), value );
			} else if ( 'className' === key ) {
				node.className = value;
			} else if ( true === value ) {
				node.setAttribute( key, '' );
			} else {
				node.setAttribute( key, String( value ) );
			}
		} );

		( function append( list ) {
			list.forEach( function ( child ) {
				if ( Array.isArray( child ) ) {
					append( child );
				} else if ( null !== child && undefined !== child && false !== child ) {
					node.appendChild( 'object' === typeof child ? child : document.createTextNode( String( child ) ) );
				}
			} );
		} )( children );

		return node;
	}

	function formatDate( ts ) {
		return ts ? new Date( ts * 1000 ).toLocaleString() : '—';
	}

	function errorMessage( error ) {
		return ( error && error.message ) || __( 'Something went wrong. Please try again.', 'trazelio-migration-leftover-url-scanner' );
	}

	function setNotice( type, message ) {
		state.notice = message ? { type: type, message: message } : null;
	}

	function api( path, method, data ) {
		var options = { path: '/trazelio/v1' + path, method: method || 'GET' };
		if ( data ) {
			options.data = data;
		}
		return apiFetch( options );
	}

	/* Actions -------------------------------------------------------------- */

	function load() {
		return Promise.all( [ api( '/scan' ), api( '/runs' ) ] ).then( function ( results ) {
			state.scan = results[ 0 ];
			state.runs = results[ 1 ];
			render();
		} ).catch( function ( error ) {
			setNotice( 'error', errorMessage( error ) );
			render();
		} );
	}

	function loopScan( promise ) {
		return promise.then( function ( scan ) {
			state.scan = scan;
			render();
			if ( 'running' === scan.status ) {
				return loopScan( api( '/scan/step', 'POST' ) );
			}
			return scan;
		} );
	}

	function startScan() {
		state.busy = true;
		state.open = {};
		state.preview = null;
		setNotice();
		render();
		loopScan( api( '/scan', 'POST' ) ).then( function ( scan ) {
			var found = scan.items.length;
			setNotice(
				found ? 'warning' : 'success',
				found
					? sprintf( /* translators: %d: number of finding groups. */ _n( 'Scan finished: %d kind of leftover found.', 'Scan finished: %d kinds of leftovers found.', found, 'trazelio-migration-leftover-url-scanner' ), found )
					: __( 'Scan finished: no migration leftovers found.', 'trazelio-migration-leftover-url-scanner' )
			);
		} ).catch( function ( error ) {
			setNotice( 'error', errorMessage( error ) );
		} ).then( function () {
			state.busy = false;
			render();
		} );
	}

	function resumeScan() {
		state.busy = true;
		render();
		loopScan( api( '/scan/step', 'POST' ) ).catch( function ( error ) {
			setNotice( 'error', errorMessage( error ) );
		} ).then( function () {
			state.busy = false;
			render();
		} );
	}

	function toggleLocations( item ) {
		if ( state.open[ item.id ] ) {
			delete state.open[ item.id ];
			render();
			return;
		}
		state.open[ item.id ] = { loading: true };
		render();
		api( '/items/locations?item=' + encodeURIComponent( item.id ) ).then( function ( data ) {
			state.open[ item.id ] = data;
		} ).catch( function ( error ) {
			delete state.open[ item.id ];
			setNotice( 'error', errorMessage( error ) );
		} ).then( render );
	}

	function loopFix( promise ) {
		return promise.then( function ( run ) {
			if ( 'running' === run.status ) {
				state.preview = Object.assign( {}, state.preview, { run: run } );
				render();
				return loopFix( api( '/fix/step', 'POST', { run: run.id } ) );
			}
			return run;
		} );
	}

	function preview( item ) {
		state.busy = true;
		state.preview = { item: item, run: null, confirmed: false };
		setNotice();
		render();
		loopFix( api( '/fix', 'POST', { item: item.id, mode: 'preview' } ) ).then( function ( run ) {
			state.preview.run = run;
		} ).catch( function ( error ) {
			state.preview = null;
			setNotice( 'error', errorMessage( error ) );
		} ).then( function () {
			state.busy = false;
			render();
		} );
	}

	function applyFix() {
		var item = state.preview.item;
		state.busy = true;
		state.preview.applying = true;
		render();
		loopFix( api( '/fix', 'POST', { item: item.id, mode: 'apply' } ) ).then( function ( run ) {
			setNotice(
				'success',
				sprintf(
					/* translators: 1: number of replaced URLs, 2: number of changed database values. */
					__( 'Fix applied: %1$d addresses replaced in %2$d database values. You can roll it back from the fix history.', 'trazelio-migration-leftover-url-scanner' ),
					run.replacements,
					run.total_rows
				)
			);
			state.preview = null;
			return load();
		} ).catch( function ( error ) {
			setNotice( 'error', errorMessage( error ) );
			state.preview = null;
			return load();
		} ).then( function () {
			state.busy = false;
			render();
		} );
	}

	function resumeRun( run ) {
		state.busy = true;
		render();
		loopFix( api( '/fix/step', 'POST', { run: run.id } ) ).then( function () {
			return load();
		} ).catch( function ( error ) {
			setNotice( 'error', errorMessage( error ) );
		} ).then( function () {
			state.busy = false;
			render();
		} );
	}

	function loopRollback( runId ) {
		return api( '/runs/rollback', 'POST', { run: runId } ).then( function ( run ) {
			if ( 'rolling_back' === run.status ) {
				return loopRollback( runId );
			}
			return run;
		} );
	}

	function rollback( run ) {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( __( 'Restore every value this fix changed? Values edited after the fix are left alone.', 'trazelio-migration-leftover-url-scanner' ) ) ) {
			return;
		}
		state.busy = true;
		render();
		loopRollback( run.id ).then( function ( result ) {
			var message = sprintf(
				/* translators: %d: number of restored values. */
				_n( 'Rollback finished: %d value restored.', 'Rollback finished: %d values restored.', result.restored, 'trazelio-migration-leftover-url-scanner' ),
				result.restored
			);
			if ( result.conflicts.length ) {
				message += ' ' + sprintf(
					/* translators: %d: number of values that were edited after the fix. */
					_n( '%d value was edited after the fix and was not touched.', '%d values were edited after the fix and were not touched.', result.conflicts.length, 'trazelio-migration-leftover-url-scanner' ),
					result.conflicts.length
				);
			}
			setNotice( result.conflicts.length ? 'warning' : 'success', message );
			return load();
		} ).catch( function ( error ) {
			setNotice( 'error', errorMessage( error ) );
		} ).then( function () {
			state.busy = false;
			render();
		} );
	}

	function deleteRun( run ) {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( __( 'Delete the backups of this fix? The fix stays in place but can no longer be rolled back.', 'trazelio-migration-leftover-url-scanner' ) ) ) {
			return;
		}
		state.busy = true;
		render();
		api( '/runs?run=' + encodeURIComponent( run.id ), 'DELETE' ).then( load ).catch( function ( error ) {
			setNotice( 'error', errorMessage( error ) );
		} ).then( function () {
			state.busy = false;
			render();
		} );
	}

	function ignoreHost( item ) {
		state.busy = true;
		render();
		api( '/settings', 'POST', { add_host: item.key } ).then( function ( data ) {
			config.ignoredHosts = data.ignored_hosts;
			state.resetDraft = true;
			setNotice( 'success', sprintf( /* translators: %s: host name. */ __( '%s is now ignored.', 'trazelio-migration-leftover-url-scanner' ), item.key ) );
			return load();
		} ).catch( function ( error ) {
			setNotice( 'error', errorMessage( error ) );
		} ).then( function () {
			state.busy = false;
			render();
		} );
	}

	function saveIgnored( event ) {
		event.preventDefault();
		var textarea = document.getElementById( 'trazelio-ignored' );
		state.busy = true;
		render();
		api( '/settings', 'POST', { ignored_hosts: textarea.value } ).then( function ( data ) {
			config.ignoredHosts = data.ignored_hosts;
			state.resetDraft = true;
			setNotice( 'success', __( 'Ignored hosts saved. Run a new scan to apply them.', 'trazelio-migration-leftover-url-scanner' ) );
		} ).catch( function ( error ) {
			setNotice( 'error', errorMessage( error ) );
		} ).then( function () {
			state.busy = false;
			render();
		} );
	}

	/* Rendering ------------------------------------------------------------ */

	function renderNotice() {
		if ( ! state.notice ) {
			return null;
		}
		return el( 'div', { className: 'notice inline notice-' + state.notice.type, role: 'status' }, el( 'p', null, state.notice.message ) );
	}

	function renderToolbar() {
		var scan = state.scan;
		var running = scan && 'running' === scan.status;
		var children = [
			el( 'button', { type: 'button', className: 'button button-primary', onClick: startScan, disabled: state.busy }, running ? __( 'Scanning…', 'trazelio-migration-leftover-url-scanner' ) : __( 'Scan database', 'trazelio-migration-leftover-url-scanner' ) ),
		];

		if ( running && ! state.busy ) {
			children.push( el( 'button', { type: 'button', className: 'button', onClick: resumeScan }, __( 'Resume unfinished scan', 'trazelio-migration-leftover-url-scanner' ) ) );
		}

		if ( running ) {
			children.push(
				el( 'div', { className: 'trazelio-progress' },
					el( 'progress', { max: 100, value: scan.progress, 'aria-label': __( 'Scan progress', 'trazelio-migration-leftover-url-scanner' ) } ),
					el( 'span', null, sprintf( /* translators: %s: name of the database area being scanned. */ __( 'Scanning: %s', 'trazelio-migration-leftover-url-scanner' ), scan.current ) )
				)
			);
		} else if ( scan && scan.finished ) {
			var total = Object.keys( scan.scanned ).reduce( function ( sum, key ) {
				return sum + scan.scanned[ key ];
			}, 0 );
			children.push(
				el( 'span', { className: 'trazelio-meta' },
					sprintf(
						/* translators: 1: date of the last scan, 2: number of scanned database rows. */
						__( 'Last scan: %1$s · %2$d rows checked', 'trazelio-migration-leftover-url-scanner' ),
						formatDate( scan.finished ),
						total
					)
				)
			);
		}

		return el( 'div', { className: 'trazelio-toolbar' }, children );
	}

	function renderSources( sources ) {
		var labels = {
			posts: __( 'Post content', 'trazelio-migration-leftover-url-scanner' ),
			postmeta: __( 'Post meta', 'trazelio-migration-leftover-url-scanner' ),
			termmeta: __( 'Term meta', 'trazelio-migration-leftover-url-scanner' ),
			options: __( 'Options', 'trazelio-migration-leftover-url-scanner' ),
		};
		return Object.keys( sources ).map( function ( key ) {
			return el( 'span', { className: 'trazelio-chip' }, ( labels[ key ] || key ) + ': ' + sources[ key ] );
		} );
	}

	function renderLocations( item ) {
		var data = state.open[ item.id ];
		if ( data.loading ) {
			return el( 'p', null, __( 'Loading…', 'trazelio-migration-leftover-url-scanner' ) );
		}
		var list = el( 'ul', { className: 'trazelio-locations' },
			data.locations.map( function ( loc ) {
				return el( 'li', null,
					el( 'span', { className: 'trazelio-chip' }, loc.source ),
					' ',
					loc.edit ? el( 'a', { href: loc.edit }, loc.label ) : loc.label,
					' ',
					el( 'code', null, loc.field )
				);
			} )
		);
		var more = data.total > data.locations.length
			? el( 'p', { className: 'description' }, sprintf( /* translators: %d: number of locations shown. */ __( 'Showing the first %d locations.', 'trazelio-migration-leftover-url-scanner' ), data.locations.length ) )
			: null;
		return [ list, more ];
	}

	function renderItem( item ) {
		var type = TYPES[ item.type ] || { label: item.type, help: '' };
		var busy = state.busy;
		var actions = [
			el( 'button', { type: 'button', className: 'button button-small', onClick: function () {
				toggleLocations( item );
			}, 'aria-expanded': state.open[ item.id ] ? 'true' : 'false' }, state.open[ item.id ] ? __( 'Hide locations', 'trazelio-migration-leftover-url-scanner' ) : __( 'Locations', 'trazelio-migration-leftover-url-scanner' ) ),
		];

		if ( item.fixable ) {
			actions.push( el( 'button', { type: 'button', className: 'button button-small button-primary', disabled: busy, onClick: function () {
				preview( item );
			} }, __( 'Preview fix', 'trazelio-migration-leftover-url-scanner' ) ) );
		}
		if ( 'path' !== item.type && 'insecure' !== item.type ) {
			actions.push( el( 'button', { type: 'button', className: 'button button-small button-link', disabled: busy, onClick: function () {
				ignoreHost( item );
			} }, __( 'Ignore host', 'trazelio-migration-leftover-url-scanner' ) ) );
		}

		var rows = [
			el( 'tr', null,
				el( 'td', null,
					el( 'span', { className: 'trazelio-badge trazelio-badge-' + item.type, title: type.help }, type.label ),
					item.confirmed ? el( 'span', { className: 'trazelio-badge trazelio-badge-confirmed', title: __( 'Files linked on this host exist in your uploads folder, so it is almost certainly an old address of this site.', 'trazelio-migration-leftover-url-scanner' ) }, __( 'Old address of this site', 'trazelio-migration-leftover-url-scanner' ) ) : null
				),
				el( 'td', null,
					el( 'strong', { className: 'trazelio-key' }, item.key ),
					el( 'div', { className: 'trazelio-sample' }, el( 'code', null, item.sample ) ),
					item.fixable ? el( 'div', { className: 'description' }, '→ ' + ( 'insecure' === item.type ? 'https://' + item.key : item.target ) ) : null
				),
				el( 'td', null,
					el( 'strong', null, String( item.count ) ),
					el( 'div', { className: 'description' }, sprintf( /* translators: %d: number of database values. */ _n( 'in %d value', 'in %d values', item.rows, 'trazelio-migration-leftover-url-scanner' ), item.rows ) )
				),
				el( 'td', null, renderSources( item.sources ) ),
				el( 'td', { className: 'trazelio-actions' }, actions )
			),
		];

		if ( state.open[ item.id ] ) {
			rows.push( el( 'tr', { className: 'trazelio-detail' }, el( 'td', { colspan: 5 }, renderLocations( item ) ) ) );
		}
		if ( state.preview && state.preview.item.id === item.id ) {
			rows.push( el( 'tr', { className: 'trazelio-detail' }, el( 'td', { colspan: 5 }, renderPreview() ) ) );
		}
		return rows;
	}

	function renderPreview() {
		var p = state.preview;
		var run = p.run;
		var item = p.item;
		var target = 'insecure' === item.type ? 'https://' + item.key : item.target;

		if ( ! run || 'running' === run.status ) {
			return el( 'div', { className: 'trazelio-preview' },
				el( 'p', null, p.applying ? __( 'Applying fix…', 'trazelio-migration-leftover-url-scanner' ) : __( 'Calculating preview… nothing is changed yet.', 'trazelio-migration-leftover-url-scanner' ) ),
				run ? el( 'progress', { max: 100, value: run.progress } ) : null
			);
		}

		var body = [
			el( 'h3', null, __( 'Preview', 'trazelio-migration-leftover-url-scanner' ) ),
			el( 'p', null,
				__( 'Replace', 'trazelio-migration-leftover-url-scanner' ), ' ',
				el( 'code', null, ( 'insecure' === item.type ? 'http://' : '' ) + item.key ), ' ',
				__( 'with', 'trazelio-migration-leftover-url-scanner' ), ' ',
				el( 'code', null, target ),
				' — ', __( 'paths after the domain stay the same.', 'trazelio-migration-leftover-url-scanner' )
			),
		];

		if ( ! run.total_rows ) {
			body.push( el( 'p', null, __( 'Nothing to change. The values may have been edited since the scan.', 'trazelio-migration-leftover-url-scanner' ) ) );
		} else {
			body.push(
				el( 'p', null, sprintf(
					/* translators: 1: number of addresses, 2: number of database values. */
					__( '%1$d addresses would be replaced in %2$d database values:', 'trazelio-migration-leftover-url-scanner' ),
					run.replacements,
					run.total_rows
				) ),
				el( 'ul', { className: 'trazelio-inline-list' }, run.changed.filter( function ( c ) {
					return c.rows > 0;
				} ).map( function ( c ) {
					return el( 'li', null, c.source + ': ' + c.rows );
				} ) )
			);

			if ( run.examples.length ) {
				body.push( el( 'table', { className: 'widefat striped trazelio-examples' },
					el( 'thead', null, el( 'tr', null,
						el( 'th', null, __( 'Location', 'trazelio-migration-leftover-url-scanner' ) ),
						el( 'th', null, __( 'Before', 'trazelio-migration-leftover-url-scanner' ) ),
						el( 'th', null, __( 'After', 'trazelio-migration-leftover-url-scanner' ) )
					) ),
					el( 'tbody', null, run.examples.map( function ( ex ) {
						return el( 'tr', null,
							el( 'td', null, ex.label ),
							el( 'td', null, el( 'code', null, ex.before ) ),
							el( 'td', null, el( 'code', null, ex.after ) )
						);
					} ) )
				) );
			}
		}

		if ( run.skipped.length ) {
			body.push( el( 'div', { className: 'notice notice-warning inline' },
				el( 'p', null, __( 'These values are skipped because they contain data that cannot be rewritten safely (custom PHP objects or broken serialization):', 'trazelio-migration-leftover-url-scanner' ) ),
				el( 'ul', null, run.skipped.map( function ( label ) {
					return el( 'li', null, label );
				} ) )
			) );
		}

		var actions = [
			el( 'button', { type: 'button', className: 'button', onClick: function () {
				state.preview = null;
				render();
			}, disabled: state.busy }, __( 'Cancel', 'trazelio-migration-leftover-url-scanner' ) ),
		];

		if ( run.total_rows ) {
			body.push( el( 'label', { className: 'trazelio-confirm' },
				el( 'input', { type: 'checkbox', checked: p.confirmed, onChange: function ( e ) {
					p.confirmed = e.target.checked;
					render();
				} } ),
				' ',
				__( 'I have a recent database backup and want to apply this fix.', 'trazelio-migration-leftover-url-scanner' )
			) );
			actions.unshift( el( 'button', { type: 'button', className: 'button button-primary', disabled: state.busy || ! p.confirmed, onClick: applyFix }, __( 'Apply fix', 'trazelio-migration-leftover-url-scanner' ) ) );
		}

		body.push( el( 'p', { className: 'trazelio-buttons' }, actions ) );
		return el( 'div', { className: 'trazelio-preview' }, body );
	}

	function renderResults() {
		var scan = state.scan;
		if ( ! scan || 'idle' === scan.status ) {
			return el( 'div', { className: 'trazelio-empty' },
				el( 'p', null, __( 'Run a scan to check post content, post and term meta and options for migration leftovers. Scanning never changes anything.', 'trazelio-migration-leftover-url-scanner' ) )
			);
		}
		if ( ! scan.items.length ) {
			return 'running' === scan.status ? null : el( 'div', { className: 'trazelio-empty trazelio-clean' }, el( 'p', null, __( 'No migration leftovers found. Your database only points at this site.', 'trazelio-migration-leftover-url-scanner' ) ) );
		}

		return el( 'table', { className: 'widefat trazelio-results' },
			el( 'thead', null, el( 'tr', null,
				el( 'th', { scope: 'col' }, __( 'Type', 'trazelio-migration-leftover-url-scanner' ) ),
				el( 'th', { scope: 'col' }, __( 'Address', 'trazelio-migration-leftover-url-scanner' ) ),
				el( 'th', { scope: 'col' }, __( 'Found', 'trazelio-migration-leftover-url-scanner' ) ),
				el( 'th', { scope: 'col' }, __( 'Where', 'trazelio-migration-leftover-url-scanner' ) ),
				el( 'th', { scope: 'col' }, __( 'Actions', 'trazelio-migration-leftover-url-scanner' ) )
			) ),
			el( 'tbody', null, scan.items.map( renderItem ) )
		);
	}

	function runStatus( run ) {
		var labels = {
			running: __( 'Unfinished', 'trazelio-migration-leftover-url-scanner' ),
			done: __( 'Applied', 'trazelio-migration-leftover-url-scanner' ),
			empty: __( 'Nothing changed', 'trazelio-migration-leftover-url-scanner' ),
			rolling_back: __( 'Rollback unfinished', 'trazelio-migration-leftover-url-scanner' ),
			rolled_back: __( 'Rolled back', 'trazelio-migration-leftover-url-scanner' ),
		};
		return labels[ run.status ] || run.status;
	}

	function renderRuns() {
		if ( ! state.runs.length ) {
			return null;
		}
		return el( 'div', { className: 'trazelio-section' },
			el( 'h2', null, __( 'Fix history', 'trazelio-migration-leftover-url-scanner' ) ),
			el( 'table', { className: 'widefat striped' },
				el( 'thead', null, el( 'tr', null,
					el( 'th', null, __( 'Date', 'trazelio-migration-leftover-url-scanner' ) ),
					el( 'th', null, __( 'Change', 'trazelio-migration-leftover-url-scanner' ) ),
					el( 'th', null, __( 'Values changed', 'trazelio-migration-leftover-url-scanner' ) ),
					el( 'th', null, __( 'Status', 'trazelio-migration-leftover-url-scanner' ) ),
					el( 'th', null, __( 'Actions', 'trazelio-migration-leftover-url-scanner' ) )
				) ),
				el( 'tbody', null, state.runs.map( function ( run ) {
					var actions = [];
					if ( 'running' === run.status && run.stale ) {
						actions.push( el( 'button', { type: 'button', className: 'button button-small', disabled: state.busy, onClick: function () {
							resumeRun( run );
						} }, __( 'Resume', 'trazelio-migration-leftover-url-scanner' ) ) );
					}
					if ( run.backups > 0 && ( 'running' !== run.status || run.stale ) ) {
						actions.push( el( 'button', { type: 'button', className: 'button button-small', disabled: state.busy, onClick: function () {
							rollback( run );
						} }, __( 'Roll back', 'trazelio-migration-leftover-url-scanner' ) ) );
					}
					if ( 'running' !== run.status || run.stale ) {
						actions.push( el( 'button', { type: 'button', className: 'button button-small button-link-delete', disabled: state.busy, onClick: function () {
							deleteRun( run );
						} }, run.backups > 0 ? __( 'Delete backups', 'trazelio-migration-leftover-url-scanner' ) : __( 'Remove', 'trazelio-migration-leftover-url-scanner' ) ) );
					}
					return el( 'tr', null,
						el( 'td', null, formatDate( run.created ) ),
						el( 'td', null, el( 'code', null, ( run.only_scheme ? run.only_scheme + '://' : '' ) + run.from ), ' → ', el( 'code', null, run.to ) ),
						el( 'td', null, String( run.total_rows ), run.restored ? el( 'div', { className: 'description' }, sprintf( /* translators: %d: restored values. */ __( '%d restored', 'trazelio-migration-leftover-url-scanner' ), run.restored ) ) : null ),
						el( 'td', null, runStatus( run ) ),
						el( 'td', { className: 'trazelio-actions' }, actions )
					);
				} ) )
			)
		);
	}

	function detailsAttrs( key, className ) {
		return {
			className: className,
			open: !! state.details[ key ],
			onToggle: function ( event ) {
				state.details[ key ] = event.target.open;
			},
		};
	}

	function renderSettings() {
		return el( 'details', detailsAttrs( 'settings', 'trazelio-section trazelio-settings' ),
			el( 'summary', null, __( 'Ignored hosts', 'trazelio-migration-leftover-url-scanner' ) ),
			el( 'form', { onSubmit: saveIgnored },
				el( 'p', null, el( 'label', { for: 'trazelio-ignored' }, __( 'Hosts that are never reported, one per line. Subdomains are included. Add CDNs or partner sites you link to on purpose.', 'trazelio-migration-leftover-url-scanner' ) ) ),
				el( 'textarea', { id: 'trazelio-ignored', rows: 6, className: 'large-text code' }, ( config.ignoredHosts || [] ).join( '\n' ) ),
				el( 'p', null, el( 'button', { type: 'submit', className: 'button', disabled: state.busy }, __( 'Save ignored hosts', 'trazelio-migration-leftover-url-scanner' ) ) )
			)
		);
	}

	function renderLegend() {
		return el( 'details', detailsAttrs( 'legend', 'trazelio-section' ),
			el( 'summary', null, __( 'What do the types mean?', 'trazelio-migration-leftover-url-scanner' ) ),
			el( 'dl', { className: 'trazelio-legend' }, Object.keys( TYPES ).map( function ( key ) {
				return [ el( 'dt', null, el( 'span', { className: 'trazelio-badge trazelio-badge-' + key }, TYPES[ key ].label ) ), el( 'dd', null, TYPES[ key ].help ) ];
			} ) )
		);
	}

	function render() {
		var draftField = document.getElementById( 'trazelio-ignored' );
		var draft = draftField && ! state.resetDraft ? draftField.value : null;
		state.resetDraft = false;

		while ( root.firstChild ) {
			root.removeChild( root.firstChild );
		}
		root.appendChild( el( 'div', null,
			renderNotice(),
			renderToolbar(),
			renderResults(),
			renderRuns(),
			renderLegend(),
			renderSettings()
		) );

		if ( null !== draft ) {
			document.getElementById( 'trazelio-ignored' ).value = draft;
		}
	}

	load();
}() );
