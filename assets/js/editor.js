/* global PromoRevertEditor */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var C = wp.components;
	var apiFetch = wp.apiFetch;
	var data = wp.data;
	var config = window.PromoRevertEditor || {};

	var slots = wp.editor && wp.editor.PluginSidebar ? wp.editor : ( wp.editPost || {} );
	var PluginSidebar = slots.PluginSidebar;
	var PluginSidebarMoreMenuItem = slots.PluginSidebarMoreMenuItem;
	var PluginDocumentSettingPanel = slots.PluginDocumentSettingPanel;

	function notice( kind, message, actions ) {
		if ( config.elementor ) {
			window.dispatchEvent( new CustomEvent( 'promo-revert-editor-notice', { detail: message } ) );
			return;
		}
		data.dispatch( 'core/notices' ).createNotice( kind, message, {
			id: 'promo-revert-notice',
			isDismissible: true,
			actions: actions || [],
		} );
	}

	function Link( props ) {
		return el( C.Button, { variant: props.primary ? 'primary' : 'secondary', href: props.href, target: props.target || '_blank', disabled: props.disabled, className: 'pr-button' }, props.children );
	}

	var dateFieldCount = 0;
	function DateTimeField( props ) {
		var _open = useState( false );
		var pickerId = useRef( null );
		if ( ! pickerId.current ) { pickerId.current = 'pr-date-picker-' + ( ++dateFieldCount ); }
		return el( 'div', { className: 'pr-date-field' },
			el( C.TextControl, {
				type: 'datetime-local', id: props.id, label: props.label, value: props.value,
				onChange: props.onChange, disabled: props.disabled, __nextHasNoMarginBottom: true,
			} ),
			el( 'div', { className: 'pr-row pr-date-actions' }, el( C.Button, {
				variant: 'secondary', disabled: props.disabled,
				'aria-expanded': _open[ 0 ], 'aria-controls': pickerId.current,
				onClick: function () { _open[ 1 ]( ! _open[ 0 ] ); },
			}, _open[ 0 ] ? __( 'Hide calendar', 'promo-revert' ) : __( 'Choose date & time', 'promo-revert' ) ), props.actions ),
			_open[ 0 ] ? el( 'fieldset', { id: pickerId.current, className: 'pr-date-picker', disabled: props.disabled, 'aria-label': props.label },
				el( C.DateTimePicker, {
					currentDate: props.value || null, is12Hour: false,
					onChange: function ( value ) {
						// Keep the selected wall-clock time; the server applies the site time zone.
						if ( value ) { props.onChange( value.slice( 0, 16 ) ); }
					},
				} )
			) : null
		);
	}

	function elementorIsDirty() {
		var editor = window.elementor;
		if ( ! editor || ! editor.channels || ! editor.channels.editor ) {
			return true;
		}
		var current = editor.documents && editor.documents.getCurrent ? editor.documents.getCurrent() : null;
		if ( current && Number( current.id ) !== config.postId ) {
			return true;
		}
		return true === editor.channels.editor.request( 'status' );
	}

	// Save through the active editor so its complete layout and settings are persisted.
	async function saveEditor( status ) {
		var failed = __( 'The page could not be saved. Please try again.', 'promo-revert' );
		if ( config.elementor ) {
			var editor = window.elementor;
			var document = editor && editor.documents && editor.documents.getCurrent();
			if ( ! document || Number( document.id ) !== config.postId || ! window.$e || document.editor.isSaving ) {
				throw new Error( __( 'The editor is not ready to save this page. Wait for any current save to finish and try again.', 'promo-revert' ) );
			}
			var result = window.$e.run( 'document/save/publish', { document: document, status: status } );
			if ( ! result || typeof result.then !== 'function' ) {
				throw new Error( failed );
			}
			await result;
			if ( editor.documents.getCurrent() !== document || elementorIsDirty() || document.container.settings.get( 'post_status' ) !== status ) {
				throw new Error( __( 'The editor changed while saving. Check your changes and try again.', 'promo-revert' ) );
			}
		} else {
			var store = data.select( 'core/editor' );
			var postId = store.getCurrentPostId();
			if ( store.isSavingPost() ) {
				throw new Error( __( 'Wait for the current save to finish and try again.', 'promo-revert' ) );
			}
			await data.dispatch( 'core/editor' ).editPost( { status: status } );
			await data.dispatch( 'core/editor' ).savePost();
			store = data.select( 'core/editor' );
			if ( store.didPostSaveRequestFail() || ! store.didPostSaveRequestSucceed() || store.isEditedPostDirty() || store.getCurrentPostId() !== postId || store.getCurrentPostAttribute( 'status' ) !== status ) {
				throw new Error( failed );
			}
		}
	}

	function PageSidebar( props ) {
		var postId = data.useSelect( function ( select ) {
			return config.elementor ? config.postId : select( 'core/editor' ).getCurrentPostId();
		}, [] );
		var isDirty = data.useSelect( function ( select ) {
			return config.elementor ? false : select( 'core/editor' ).isEditedPostDirty();
		}, [] );
		var _elementorDirty = useState( !! config.elementor );
		var _reload = useState( false );
		if ( config.elementor ) {
			isDirty = _elementorDirty[ 0 ] || _reload[ 0 ];
		}

		var _state = useState( null );
		var state = _state[ 0 ];
		var setState = _state[ 1 ];
		var _busy = useState( false );
		var busy = _busy[ 0 ];
		var setBusy = _busy[ 1 ];
		var saving = useRef( false );
		var _progress = useState( '' );
		useEffect( function () {
			if ( props.onBusyChange ) { props.onBusyChange( busy ); }
		}, [ busy ] );
		var _error = useState( '' );
		var error = _error[ 0 ];
		var setError = _error[ 1 ];
		var errorFocus = useRef( null );
		var _feedback = useState( '' );
		useEffect( function () { if ( error && errorFocus.current ) { errorFocus.current.focus(); } }, [ error ] );
		var _end = useState( '' );
		var endLocal = _end[ 0 ];
		var setEndLocal = _end[ 1 ];
		var lastStatus = useRef( undefined );
		useEffect( function () {
			if ( ! config.elementor ) {
				return undefined;
			}
			function checkDirty() { _elementorDirty[ 1 ]( elementorIsDirty() ); }
			function showNotice( event ) { setError( event.detail ); }
			checkDirty();
			var timer = setInterval( checkDirty, 500 );
			window.addEventListener( 'promo-revert-editor-notice', showNotice );
			return function () {
				clearInterval( timer );
				window.removeEventListener( 'promo-revert-editor-notice', showNotice );
			};
		}, [] );

		function applyState( next ) {
			setState( next );
			var campaign = next.campaign;
			setEndLocal( campaign ? campaign.endLocal : '' );
		}

		function refresh() {
			return apiFetch( { path: '/promo-revert/v1/page/' + postId } ).then( function ( next ) {
				var status = next.campaign ? next.campaign.status : null;
				// Someone else's action changed this page while the editor was open. Saving now would overwrite it.
				if ( lastStatus.current !== undefined && lastStatus.current !== status && ! busy && ! saving.current ) {
					_reload[ 1 ]( true );
					notice( 'warning', __( 'This page’s campaign changed while you had it open. Reload before saving.', 'promo-revert' ), [
						{ label: __( 'Reload', 'promo-revert' ), onClick: function () { window.location.reload(); } },
					] );
				}
				lastStatus.current = status;
				setState( function ( prev ) {
					if ( ! prev || ( prev.campaign ? prev.campaign.status : null ) !== status ) {
						setEndLocal( next.campaign ? next.campaign.endLocal : '' );
					}
					return next;
				} );
				return next;
			} );
		}

		useEffect( function () {
			if ( ! postId ) {
				return undefined;
			}
			refresh().then( function ( next ) {
				if ( next.campaign && [ 'live', 'needs_review' ].indexOf( next.campaign.status ) !== -1 ) {
					notice( 'info', __( 'A sale is running on this page. If you change the content, the campaign owner will be asked to review it.', 'promo-revert' ) );
				}
			} ).catch( function ( e ) { setError( e.message ); } );
			var timer = setInterval( function () { refresh().catch( function () {} ); }, config.pollMs || 60000 );
			return function () { clearInterval( timer ); };
		}, [ postId ] ); // eslint-disable-line

		function call( path, body, reload ) {
			if ( config.elementor && /\/(capture|start|end|confirm-baseline|use-preset|schedule)$/.test( path ) &&
				( elementorIsDirty() || _reload[ 0 ] ) ) {
				setError( __( 'Save your Elementor changes first. If the campaign changed elsewhere, reload the editor before continuing.', 'promo-revert' ) );
				return Promise.resolve();
			}
			setBusy( true );
			setError( '' );
			_feedback[ 1 ]( '' );
			return apiFetch( { path: path, method: 'POST', data: body || {} } ).then( function ( next ) {
				if ( reload ) {
					// The page's content changed on the server, so the editor has to load it again.
					window.location.reload();
					return;
				}
				lastStatus.current = next.campaign ? next.campaign.status : null;
				applyState( next );
				_feedback[ 1 ]( __( 'Campaign updated.', 'promo-revert' ) );
				setBusy( false );
			} ).catch( function ( e ) {
				setError( e.message );
				setBusy( false );
			} );
		}

		async function saveRegular() {
			if ( saving.current || busy || _reload[ 0 ] ) { return; }
			saving.current = true;
			setBusy( true );
			setError( '' );
			try {
				var before = await refresh();
				if ( before.campaign || before.postStatus !== state.postStatus ) {
					throw new Error( __( 'The page or campaign changed. Review the current state before continuing.', 'promo-revert' ) );
				}
				if ( isDirty || state.postStatus !== 'publish' ) {
					_progress[ 1 ]( state.postStatus === 'publish' ? __( 'Saving page…', 'promo-revert' ) : __( 'Publishing page…', 'promo-revert' ) );
					await saveEditor( 'publish' );
				}
				// Re-read eligibility after publication; never capture an unsuccessful save.
				var next = await refresh();
				if ( true !== next.eligible || next.campaign || _reload[ 0 ] ) {
					throw new Error( true !== next.eligible ? next.eligible : __( 'The campaign changed. Review the current state before continuing.', 'promo-revert' ) );
				}
				if ( ! config.elementor && data.select( 'core/editor' ).isEditedPostDirty() ) {
					throw new Error( __( 'The page changed while saving. Save your latest changes and try again.', 'promo-revert' ) );
				}
				_progress[ 1 ]( __( 'Saving regular version…', 'promo-revert' ) );
				await call( '/promo-revert/v1/page/' + postId + '/capture' );
			} catch ( e ) {
				setError( ( e && e.message ) || __( 'The page could not be saved. Please try again.', 'promo-revert' ) );
			} finally {
				saving.current = false;
				setBusy( false );
				_progress[ 1 ]( '' );
			}
		}

		function body() {
			if ( ! state ) {
				return el( C.Spinner );
			}
			var campaign = state.campaign;
			var ctx = { state: state, el: el, refresh: refresh, call: call, busy: busy, isDirty: isDirty, setError: setError };
			var extras = wp.hooks.applyFilters( 'promoRevert.panelExtras', [], ctx );

			if ( ! campaign ) {
				return renderEmpty( ctx, extras );
			}
			switch ( campaign.status ) {
				case 'draft':
					return renderDraft( campaign, ctx, extras );
				case 'live':
					return renderLive( campaign, ctx, extras );
				case 'needs_review':
					return renderReview( campaign, extras );
				default:
					return el( 'div', null,
						el( 'p', null, el( 'strong', null, campaign.statusLabel ) ),
						extras,
						el( Link, { href: campaign.recordUrl }, __( 'Open campaign', 'promo-revert' ) )
					);
			}
		}

		function renderEmpty( ctx, extras ) {
			var last = state.last;
			var lastBlock = last ? el( 'p', { className: 'pr-muted' },
				'restored' === last.status
					? sprintf( /* translators: 1: scheduled date and time, 2: actual restore date and time */ __( 'Last sale: scheduled for %1$s, restored at %2$s.', 'promo-revert' ), last.scheduledAt, last.restoredAt )
					: sprintf( /* translators: %s: campaign status */ __( 'Last sale: %s.', 'promo-revert' ), last.statusLabel ),
				' ',
				el( 'a', { href: last.url, target: '_blank', rel: 'noopener' }, __( 'Record', 'promo-revert' ) )
			) : null;

			var canPublish = state.eligibleCode === 'promo_revert_not_published' && [ 'draft', 'pending', 'auto-draft' ].indexOf( state.postStatus ) !== -1;
			if ( true !== state.eligible && ! canPublish ) {
				return el( 'div', null, el( C.Notice, { status: 'warning', isDismissible: false }, state.eligible ), lastBlock );
			}
			return el( 'div', null,
				el( 'p', null, __( 'Put a sale version on this page for a set time. The regular page comes back when it ends.', 'promo-revert' ) ),
				el( 'p', null, canPublish
					? __( 'This publishes your page publicly and saves it as the version to restore when the sale ends.', 'promo-revert' )
					: ( isDirty ? __( 'This updates your live page and saves it as the version to restore when the sale ends.', 'promo-revert' ) : __( 'This saves the current page as the version to restore when the sale ends.', 'promo-revert' ) ) ),
				el( C.Button, {
					variant: 'primary',
					isBusy: busy,
					disabled: busy || _reload[ 0 ],
					onClick: saveRegular,
				}, busy ? ( _progress[ 0 ] || __( 'Please wait…', 'promo-revert' ) ) : ( canPublish ? __( 'Publish page & continue', 'promo-revert' ) : ( isDirty ? __( 'Save page & continue', 'promo-revert' ) : __( 'Use as regular version', 'promo-revert' ) ) ) ),
				el( 'span', { className: 'screen-reader-text', role: 'status' }, _progress[ 0 ] ),
				extras,
				lastBlock
			);
		}

		function renderDraft( campaign, ctx, extras ) {
			var base = '/promo-revert/v1/campaign/' + campaign.id;
			var saveSettings = function ( values ) { return call( base + '/settings', values ); };
			var saleReady = campaign.saleReady !== false;
			var endReady = !! campaign.endLocal && campaign.endValid !== false && endLocal === campaign.endLocal;
			var ready = endReady && saleReady && ! campaign.baselineChanged && ! isDirty;
			var nextStep = campaign.baselineChanged ? __( 'Next: confirm which regular version should come back.', 'promo-revert' )
				: ( ! saleReady ? __( 'Next: edit the private sale version, then Save & return to setup.', 'promo-revert' )
					: ( ! endReady ? __( 'Next: choose and save an end time in the future.', 'promo-revert' )
						: ( isDirty ? __( 'Next: save or undo the changes to this page.', 'promo-revert' )
							: __( 'Ready: review the details below, then start the sale.', 'promo-revert' ) ) ) );
			var steps = [
				{ label: __( 'Regular version', 'promo-revert' ), done: ! campaign.baselineChanged },
				{ label: __( 'Sale version', 'promo-revert' ), done: saleReady },
				{ label: __( 'End time', 'promo-revert' ), done: endReady },
				{ label: __( 'Start sale', 'promo-revert' ), done: false },
			];

			return el( 'div', { className: 'pr-steps' },
				el( 'div', { className: 'pr-setup-progress' },
					el( 'div', { className: 'pr-progress-heading' }, el( 'strong', null, __( 'Prepare your promo', 'promo-revert' ) ), el( 'span', null, sprintf( /* translators: %d: number of completed setup steps */ __( '%d of 3 ready', 'promo-revert' ), steps.slice( 0, 3 ).filter( function ( step ) { return step.done; } ).length ) ) ),
					el( 'progress', { max: 3, value: steps.slice( 0, 3 ).filter( function ( step ) { return step.done; } ).length, 'aria-label': __( 'Setup steps completed', 'promo-revert' ) } ),
					el( 'ol', { className: 'screen-reader-text', 'aria-label': __( 'Promo setup progress', 'promo-revert' ) }, steps.map( function ( step, index ) {
						return el( 'li', { key: index, className: step.done ? 'is-complete' : '' },
							el( 'span', null, step.label ),
							el( 'small', null, step.done ? __( 'Complete', 'promo-revert' ) : __( 'Pending', 'promo-revert' ) )
						);
					} ) ),
					el( 'p', { id: 'pr-next-step', role: 'status' }, nextStep )
				),
				el( 'details', { className: 'pr-setup-details', open: campaign.baselineChanged || undefined },
				el( 'summary', null, __( 'Regular version', 'promo-revert' ), el( 'span', { className: 'pr-step-status' }, campaign.baselineChanged ? __( 'Review needed', 'promo-revert' ) : __( 'Saved', 'promo-revert' ) ) ),
				el( 'p', null, sprintf( /* translators: %s: date and time */ __( 'Saved %s.', 'promo-revert' ), campaign.regularSavedAt ) ),
				campaign.baselineChanged ? el( C.Notice, { status: 'warning', isDismissible: false },
					__( 'This page changed after the regular version was saved. Which version should come back?', 'promo-revert' ),
					el( 'p', null, el( C.Button, { variant: 'secondary', disabled: busy || isDirty, onClick: function () { call( base + '/confirm-baseline' ); } }, __( 'Use the page as it is now', 'promo-revert' ) ) )
				) : null,
				),

				el( 'section', { className: 'pr-setup-section' },
				el( 'h3', null, __( 'Sale version', 'promo-revert' ), el( 'span', { className: 'pr-step-status' }, saleReady ? __( 'Ready', 'promo-revert' ) : __( 'Needs editing', 'promo-revert' ) ) ),
				el( 'p', null, __( 'Edit this private copy. Visitors won’t see it until you start.', 'promo-revert' ) ),
				el( 'div', { className: 'pr-row' },
					el( Link, { primary: ! saleReady, href: campaign.saleEditUrl, target: '_self', disabled: busy || isDirty }, __( 'Edit sale version', 'promo-revert' ) ),
					el( Link, { href: campaign.previewUrl, disabled: busy }, __( 'Preview', 'promo-revert' ) )
				),
				),

				el( 'section', { className: 'pr-setup-section' },
				el( 'h3', null, __( 'End time', 'promo-revert' ), el( 'span', { className: 'pr-step-status' }, endReady ? __( 'Saved', 'promo-revert' ) : __( 'Set a time', 'promo-revert' ) ) ),
				el( DateTimeField, {
					id: 'pr-end-time-input',
					label: sprintf( /* translators: %s: time zone name */ __( 'Time zone: %s', 'promo-revert' ), state.timezone ),
					value: endLocal,
					onChange: setEndLocal,
					disabled: busy,
					actions: el( C.Button, {
						variant: 'secondary', disabled: busy || ! endLocal || endLocal === campaign.endLocal,
						onClick: function () { saveSettings( { end_local: endLocal } ); },
					}, __( 'Save end time', 'promo-revert' ) ),
				} ),
				endLocal !== campaign.endLocal ? el( 'p', { className: 'pr-muted', role: 'status' }, __( 'Save the end time before starting the sale.', 'promo-revert' ) ) : null,
				),

				el( 'details', { className: 'pr-setup-details' },
				el( 'summary', null, __( 'If a review is missed', 'promo-revert' ), el( 'span', { className: 'pr-step-status' }, campaign.fallback === 'keep' ? __( 'Keep live', 'promo-revert' ) : __( 'Restore on time', 'promo-revert' ) ) ),
				el( 'p', { className: 'pr-muted' }, campaign.fallback === 'keep' ? __( 'Current choice: keep the page live until someone decides.', 'promo-revert' ) : __( 'Current choice: save a copy and restore on time.', 'promo-revert' ) ),
				el( C.RadioControl, {
					selected: campaign.fallback,
					options: [
						{ label: __( 'Save the current page as a copy and restore on time', 'promo-revert' ), value: 'restore' },
						{ label: __( 'Keep the current page live until someone decides', 'promo-revert' ), value: 'keep' },
					],
					onChange: function ( value ) { saveSettings( { fallback: value } ); },
				} ),
				),

				el( 'details', { className: 'pr-setup-details' },
				el( 'summary', null, __( 'Review saved versions & scope', 'promo-revert' ) ),
				el( 'ul', { className: 'pr-summary' },
					el( 'li', null, el( 'strong', null, __( 'Going live: ', 'promo-revert' ) ), sprintf( /* translators: %s: date and time */ __( 'sale version, saved %s', 'promo-revert' ), campaign.saleSavedAt ) ),
					el( 'li', null, el( 'strong', null, __( 'Coming back: ', 'promo-revert' ) ), sprintf( /* translators: %s: date and time */ __( 'regular version, saved %s', 'promo-revert' ), campaign.regularSavedAt ) ),
					el( 'li', null, el( 'strong', null, __( 'Ends: ', 'promo-revert' ) ), campaign.endLabel || __( 'not set', 'promo-revert' ) )
				),
				el( 'p', { className: 'pr-muted' }, __( 'Only this page’s content layout changes. Page settings, templates, global styles, shared content, and WooCommerce prices and coupons stay as they are.', 'promo-revert' ) ),
				),
				isDirty ? el( C.Notice, { status: 'warning', isDismissible: false }, __( 'Save or undo your changes to this page first.', 'promo-revert' ) ) : null,
				extras,
				el( 'div', { className: 'pr-row pr-setup-footer', role: 'group', 'aria-label': __( 'Campaign actions', 'promo-revert' ) },
					el( C.Button, {
						variant: 'primary',
						isBusy: busy,
						disabled: busy || ! ready,
						'aria-describedby': 'pr-next-step',
						onClick: function () { if ( ! busy && ready ) { call( base + '/start', {}, true ); } },
					}, __( 'Start now', 'promo-revert' ) ),
					el( C.Button, {
						variant: 'secondary', className: 'pr-discard',
						isDestructive: true,
						disabled: busy,
						onClick: function () {
							// eslint-disable-next-line no-alert
							if ( window.confirm( state.pageTitle ? sprintf( /* translators: %s: page title */ __( 'Discard the promo for “%s” and delete its private sale version? This cannot be undone.', 'promo-revert' ), state.pageTitle ) : __( 'Discard this campaign and its sale version?', 'promo-revert' ) ) ) {
								call( base + '/discard' );
							}
						},
					}, __( 'Discard', 'promo-revert' ) )
				)
			);
		}

		function renderLive( campaign, ctx, extras ) {
			var base = '/promo-revert/v1/campaign/' + campaign.id;
			return el( 'div', null,
				el( 'p', { className: 'pr-live' }, sprintf( /* translators: %s: date and time */ __( 'Live · Ends %s', 'promo-revert' ), campaign.endLabel ) ),
				campaign.overdue ? el( C.Notice, { status: 'warning', isDismissible: false }, __( 'The restore is overdue. The site’s scheduler may not be running.', 'promo-revert' ) ) : null,
				el( DateTimeField, {
					label: sprintf( /* translators: %s: time zone name */ __( 'Change end time (%s)', 'promo-revert' ), state.timezone ),
					value: endLocal,
					onChange: setEndLocal,
					disabled: busy,
				} ),
				el( 'div', { className: 'pr-row' },
					el( C.Button, { variant: 'secondary', disabled: busy || ! endLocal || endLocal === campaign.endLocal, onClick: function () { call( base + '/extend', { end_local: endLocal } ); } }, __( 'Save end time', 'promo-revert' ) ),
					el( C.Button, {
						variant: 'secondary',
						isDestructive: true,
						disabled: busy || isDirty,
						onClick: function () {
							// eslint-disable-next-line no-alert
							if ( window.confirm( state.pageTitle ? sprintf( /* translators: %s: page title */ __( 'End the sale on “%s” and restore its regular version now?', 'promo-revert' ), state.pageTitle ) : __( 'Restore the regular version now?', 'promo-revert' ) ) ) {
								call( base + '/end', {}, true );
							}
						},
					}, __( 'End now', 'promo-revert' ) )
				),
				extras,
				el( 'p', null, el( 'a', { href: campaign.recordUrl, target: '_blank', rel: 'noopener' }, __( 'Campaign record', 'promo-revert' ) ) )
			);
		}

		function renderReview( campaign, extras ) {
			return el( 'div', null,
				el( C.Notice, { status: 'warning', isDismissible: false }, campaign.problem || __( 'This page was edited during the sale and needs a decision.', 'promo-revert' ) ),
				el( 'p', null, sprintf( /* translators: %s: date and time */ __( 'Ends %s', 'promo-revert' ), campaign.endLabel ) ),
				el( Link, { href: campaign.recordUrl, primary: true }, __( 'Review changes', 'promo-revert' ) ),
				extras
			);
		}

		return el( 'div', { className: 'pr-panel', id: config.elementor ? undefined : 'pr-block-panel', tabIndex: config.elementor ? undefined : -1, 'aria-label': __( 'Promo Revert setup', 'promo-revert' ) },
			config.elementor && _reload[ 0 ] ? el( C.Button, {
				variant: 'secondary', onClick: function () { window.location.reload(); },
			}, __( 'Reload editor', 'promo-revert' ) ) : null,
			error ? el( 'div', { ref: errorFocus, tabIndex: -1, className: 'pr-error-focus' }, el( C.Notice, { status: 'error', onRemove: function () { setError( '' ); } }, error ) ) : null,
			el( 'span', { className: 'screen-reader-text', role: 'status' }, _feedback[ 0 ] ),
			body()
		);
	}

	function openSetupSidebar() {
		var timer;
		var cancelled = false;
		var attempts = 0;
		var name = 'promo-revert/promo-revert';
		function attempt() {
			if ( cancelled ) { return; }
			++attempts;
			var editor = data.select( 'core/editor' );
			var postId = editor && editor.getCurrentPostId ? editor.getCurrentPostId() : null;
			if ( postId && config.postId && Number( postId ) !== Number( config.postId ) ) { return; }
			if ( postId ) {
				var ui = data.select( 'core/edit-post' );
				var panel = document.getElementById( 'pr-block-panel' );
				if ( panel && ( ! ui || ! ui.getActiveGeneralSidebarName || ui.getActiveGeneralSidebarName() === name ) ) {
					panel.focus( { preventScroll: true } );
					return;
				}
				var actions = data.dispatch( 'core/edit-post' );
				if ( actions && actions.openGeneralSidebar ) { actions.openGeneralSidebar( name ); }
			}
			if ( attempts < 40 ) { timer = setTimeout( attempt, 250 ); }
		}
		// Defer until React has registered the sidebar and editor startup can settle.
		timer = setTimeout( attempt, 0 );
		return function () { cancelled = true; clearTimeout( timer ); };
	}

	function PromoIcon() {
		return el( 'svg', {
			width: 20, height: 20, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor',
			strokeWidth: 1.8, strokeLinecap: 'round', strokeLinejoin: 'round', 'aria-hidden': true,
		},
			el( 'path', { d: 'M12.5 2H5a3 3 0 0 0-3 3v7.5a2 2 0 0 0 .59 1.41l7.5 7.5a2 2 0 0 0 2.82 0l7.5-7.5a2 2 0 0 0 0-2.82l-7.5-7.5A2 2 0 0 0 12.5 2Z' } ),
			el( 'line', { x1: 9, y1: 15, x2: 15, y2: 9 } ),
			el( 'circle', { cx: 9.5, cy: 9.5, r: 1, fill: 'currentColor' } ),
			el( 'circle', { cx: 14.5, cy: 14.5, r: 1, fill: 'currentColor' } )
		);
	}

	function PageApp() {
		useEffect( function () { return config.openPanel ? openSetupSidebar() : undefined; }, [] );
		return el( wp.element.Fragment, null,
			el( PluginSidebarMoreMenuItem, { target: 'promo-revert', icon: el( PromoIcon ) }, __( 'Promo Revert', 'promo-revert' ) ),
			el( PluginSidebar, { name: 'promo-revert', title: __( 'Promo Revert', 'promo-revert' ), icon: el( PromoIcon ) }, el( PageSidebar ) )
		);
	}

	function SaleApp( props ) {
		var _busy = useState( false );
		var _error = useState( '' );
		var errorFocus = useRef( null );
		useEffect( function () { if ( _error[ 0 ] && errorFocus.current ) { errorFocus.current.focus(); } }, [ _error[ 0 ] ] );
		var _saved = useState( false );
		var saving = useRef( false );
		var blockDirty = data.useSelect( function ( select ) {
			return config.elementor ? false : select( 'core/editor' ).isEditedPostDirty();
		}, [] );
		var _dirty = useState( !! config.elementor );
		var isDirty = config.elementor ? _dirty[ 0 ] : blockDirty;
		useEffect( function () {
			if ( props.onBusyChange ) { props.onBusyChange( _busy[ 0 ] ); }
		}, [ _busy[ 0 ] ] );
		useEffect( function () {
			if ( ! config.elementor ) { return undefined; }
			function check() { _dirty[ 1 ]( elementorIsDirty() ); }
			check();
			var timer = setInterval( check, 500 );
			return function () { clearInterval( timer ); };
		}, [] );
		var sale = config.sale;
		if ( ! sale ) {
			return null;
		}
		var isCopy = 'copy' === sale.kind;
		async function saveSale( returnToSetup ) {
			if ( saving.current ) { return; }
			saving.current = true;
			_busy[ 1 ]( true );
			_error[ 1 ]( '' );
			_saved[ 1 ]( false );
			try {
				await saveEditor( 'private' );
				_dirty[ 1 ]( false );
				_saved[ 1 ]( true );
				if ( returnToSetup && sale.setupUrl ) {
					window.location.assign( sale.setupUrl );
				}
			} catch ( e ) {
				_error[ 1 ]( ( e && e.message ) || __( 'The sale version could not be saved. Please try again.', 'promo-revert' ) );
			} finally {
				saving.current = false;
				_busy[ 1 ]( false );
			}
		}

		// Document panels start closed, and this one explains what the document is.
		useEffect( function () {
			if ( config.elementor ) {
				return;
			}
			var panel = 'promo-revert/promo-revert-sale';
			var editor = data.select( 'core/editor' );
			if ( editor.isEditorPanelOpened && ! editor.isEditorPanelOpened( panel ) ) {
				data.dispatch( 'core/editor' ).toggleEditorPanelOpened( panel );
			}
		}, [] );

		return el( config.elementor ? 'div' : PluginDocumentSettingPanel,
			config.elementor ? { className: 'pr-panel' } : { name: 'promo-revert-sale', title: __( 'Promo Revert', 'promo-revert' ), initialOpen: true },
			el( 'div', { className: 'pr-sale-intro' },
				el( 'div', { className: 'pr-sale-heading' },
					el( 'span', { className: 'pr-sale-eyebrow' }, isCopy ? __( 'Saved copy', 'promo-revert' ) : __( 'Sale version', 'promo-revert' ) ),
					el( 'span', { className: 'pr-sale-badge' }, sale.draft && ! isCopy ? __( 'Private draft', 'promo-revert' ) : __( 'Not live', 'promo-revert' ) )
				),
				el( 'h3', { className: 'pr-sale-title' }, sale.pageTitle ),
			el( 'p', null, isCopy
				? sprintf( /* translators: %s: page title */ __( 'A saved copy of “%s”. It isn’t on the site. Copy anything you need from here.', 'promo-revert' ), sale.pageTitle )
				: ( sale.draft
					? __( 'Save your edits, then return to setup to start the sale. Changes here stay private until then.', 'promo-revert' )
					: sprintf( /* translators: %s: page title */ __( 'This sale has already started, so changes here won’t reach “%s”.', 'promo-revert' ), sale.pageTitle ) ) ),
				sale.draft && ! isCopy ? el( 'span', { className: 'pr-sale-save-state' }, _busy[ 0 ] ? __( 'Saving…', 'promo-revert' ) : ( isDirty ? __( 'Unsaved changes', 'promo-revert' ) : __( 'All changes saved', 'promo-revert' ) ) ) : null
			),
			_error[ 0 ] ? el( 'div', { ref: errorFocus, tabIndex: -1, className: 'pr-error-focus' }, el( C.Notice, { status: 'error', isDismissible: false }, _error[ 0 ] ) ) : null,
			_saved[ 0 ] && ! isDirty ? el( C.Notice, { status: 'success', isDismissible: false }, __( 'Sale version saved. Visitors won’t see it until you start the sale.', 'promo-revert' ) ) : null,
			sale.draft && ! isCopy ? el( 'div', { className: 'pr-row pr-sale-save-actions' },
				sale.setupUrl ? el( C.Button, {
					variant: 'primary', isBusy: _busy[ 0 ], disabled: _busy[ 0 ], onClick: function () { return saveSale( true ); },
				}, _busy[ 0 ] ? __( 'Saving sale version…', 'promo-revert' ) : __( 'Save & return to setup', 'promo-revert' ) ) : null,
				el( C.Button, {
					variant: sale.setupUrl ? 'secondary' : 'primary', isBusy: _busy[ 0 ], disabled: _busy[ 0 ] || ( ! isDirty && ! _error[ 0 ] ), onClick: function () { return saveSale( false ); },
				}, __( 'Save sale version', 'promo-revert' ) )
			) : null,
			el( 'span', { className: 'screen-reader-text', role: 'status' }, _busy[ 0 ] ? __( 'Saving sale version…', 'promo-revert' ) : ( _saved[ 0 ] ? __( 'Sale version saved.', 'promo-revert' ) : '' ) ),
			el( 'div', { className: 'pr-row pr-sale-navigation' },
				sale.draft && ! isCopy ? el( Link, { href: sale.previewUrl, disabled: _busy[ 0 ] }, __( 'Preview', 'promo-revert' ) ) : null,
				el( Link, { href: sale.draft ? ( sale.setupUrl || sale.pageUrl ) : sale.recordUrl, target: '_self', disabled: _busy[ 0 ] }, sale.draft ? __( 'Back to setup', 'promo-revert' ) : __( 'Campaign record', 'promo-revert' ) )
			)
		);
	}

	function ElementorApp() {
		var _open = useState( !! config.openPanel );
		var _busy = useState( false );
		var trigger = useRef( null );
		function close() {
			if ( _busy[ 0 ] ) { return; }
			_open[ 1 ]( false );
			if ( trigger.current ) {
				trigger.current.focus();
			}
		}
		return el( wp.element.Fragment, null,
			el( 'button', {
				className: 'pr-elementor-toggle', type: 'button', ref: trigger,
				'aria-expanded': _open[ 0 ], 'aria-controls': 'pr-elementor-panel',
				disabled: _busy[ 0 ],
				onClick: function () { _open[ 1 ]( ! _open[ 0 ] ); },
			}, el( 'span', { className: 'dashicons dashicons-megaphone', 'aria-hidden': true } ), config.title ),
			_open[ 0 ] ? el( C.Modal, {
				title: config.title, onRequestClose: close, className: 'pr-elementor-modal',
				isDismissible: ! _busy[ 0 ],
				overlayClassName: 'pr-elementor-overlay', shouldCloseOnClickOutside: false,
			}, el( 'div', { id: 'pr-elementor-panel' }, el( 'page' === config.postType ? PageSidebar : SaleApp, { onBusyChange: _busy[ 1 ] } ) ) ) : null
		);
	}

	if ( config.elementor ) {
		function mount() {
			var tabRoot = null;
			var tabHost = null;
			var routed = false;
			var autoOpen = !! config.openPanel || 'page' !== config.postType;

			function mountFallback() {
				if ( document.getElementById( 'pr-elementor-root' ) ) {
					return;
				}
				var root = document.createElement( 'div' );
				root.id = 'pr-elementor-root';
				document.body.appendChild( root );
				wp.element.createRoot( root ).render( el( ElementorApp ) );
			}

			function stopBubble( ev ) {
				ev.stopPropagation();
			}

			function syncTopBarButton() {
				var pageBtn = document.querySelector( 'button[value="Page Settings"], button[aria-label="Page Settings"]' );
				if ( ! pageBtn || ! pageBtn.parentElement || ! pageBtn.parentElement.parentElement ) {
					return;
				}
				var existing = document.getElementById( 'pr-elementor-topbar-btn' );
				var isPromoOpen = !! document.getElementById( 'pr-elementor-tab-host' );
				if ( existing ) {
					existing.classList.toggle( 'Mui-selected', isPromoOpen );
					existing.setAttribute( 'aria-pressed', isPromoOpen ? 'true' : 'false' );
					return;
				}
				var wrap = document.createElement( 'span' );
				wrap.className = pageBtn.parentElement.className;
				var btn = document.createElement( 'button' );
				btn.id = 'pr-elementor-topbar-btn';
				btn.type = 'button';
				btn.tabIndex = 0;
				btn.value = config.title || 'Promo Revert';
				btn.title = config.title || 'Promo Revert';
				btn.setAttribute( 'aria-label', config.title || 'Promo Revert' );
				btn.setAttribute( 'aria-pressed', isPromoOpen ? 'true' : 'false' );
				btn.className = pageBtn.className.replace( /\bMui-selected\b/g, '' ).trim() + ' pr-elementor-topbar-btn' + ( isPromoOpen ? ' Mui-selected' : '' );
				var refSvg = pageBtn.querySelector( 'svg' );
				var svgClass = refSvg ? ( refSvg.getAttribute( 'class' ) || '' ) : '';
				btn.innerHTML = '<svg class="' + svgClass + '" focusable="false" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">'
					+ '<path d="M12.5 2H5a3 3 0 0 0-3 3v7.5a2 2 0 0 0 .59 1.41l7.5 7.5a2 2 0 0 0 2.82 0l7.5-7.5a2 2 0 0 0 0-2.82l-7.5-7.5A2 2 0 0 0 12.5 2Z"/>'
					+ '<line x1="9" y1="15" x2="15" y2="9"/>'
					+ '<circle cx="9.5" cy="9.5" r="1" fill="currentColor"/>'
					+ '<circle cx="14.5" cy="14.5" r="1" fill="currentColor"/>'
					+ '</svg>';
				btn.addEventListener( 'click', function ( ev ) {
					ev.preventDefault();
					routeToPromoTab();
				} );
				wrap.appendChild( btn );
				pageBtn.parentElement.insertAdjacentElement( 'afterend', wrap );
			}

			function syncTabHost() {
				syncTopBarButton();
				var host = document.getElementById( 'pr-elementor-tab-host' );
				if ( host && host !== tabHost ) {
					if ( tabRoot && tabRoot.unmount ) {
						try { tabRoot.unmount(); } catch ( e ) {}
					}
					tabHost = host;
					// Prevent Promo Revert controls (end time, radio buttons) from bubbling into Elementor's
					// Marionette control view and falsely marking the Elementor document as unsaved/dirty.
					if ( ! host.dataset.prIsolated ) {
						host.dataset.prIsolated = '1';
						host.addEventListener( 'input', stopBubble );
						host.addEventListener( 'change', stopBubble );
						host.addEventListener( 'keyup', stopBubble );
					}
					tabRoot = wp.element.createRoot( host );
					tabRoot.render(
						el( 'div', { id: 'pr-elementor-panel', className: 'pr-elementor-in-tab' },
							el( 'page' === config.postType ? PageSidebar : SaleApp )
						)
					);
				} else if ( ! host && tabRoot ) {
					if ( tabRoot.unmount ) {
						try { tabRoot.unmount(); } catch ( e ) {}
					}
					tabRoot = null;
					tabHost = null;
				}
			}

			function canRoutePageSettings() {
				return !! ( window.$e && typeof window.$e.route === 'function' && window.elementor && window.elementor.documents );
			}

			function routeToPromoTab() {
				if ( ! canRoutePageSettings() ) {
					return false;
				}
				try {
					var current = window.elementor.documents.getCurrent && window.elementor.documents.getCurrent();
					if ( ! current || ! document.getElementById( 'elementor-panel' ) ) {
						return false;
					}
					if ( document.getElementById( 'pr-elementor-tab-host' ) ) {
						syncTabHost();
						return true;
					}
					try {
						window.$e.route( 'panel/page-settings/promo_revert' );
					} catch ( routeErr ) {
						window.$e.route( 'panel/page-settings/settings' );
					}
					setTimeout( function () {
						if ( ! document.getElementById( 'pr-elementor-tab-host' ) ) {
							var tabBtn = document.querySelector( '.elementor-tab-control-promo_revert' );
							if ( tabBtn && tabBtn.click ) { tabBtn.click(); }
						}
						syncTabHost();
					}, 60 );
					return !! document.getElementById( 'pr-elementor-tab-host' );
				} catch ( e ) {
					return false;
				}
			}

			function openTabOnce() {
				if ( routed || ! autoOpen ) {
					return true;
				}
				if ( routeToPromoTab() ) {
					routed = true;
					return true;
				}
				return false;
			}

			if ( typeof MutationObserver === 'function' ) {
				var observer = new MutationObserver( syncTabHost );
				observer.observe( document.body, { childList: true, subtree: true } );
			}

			var hookedPreview = false;
			var attempts = 0;
			var maxAttempts = 80;
			var timer = setInterval( function () {
				attempts += 1;
				syncTabHost();
				if ( canRoutePageSettings() ) {
					if ( window.elementor.channels && window.elementor.channels.editor && window.elementor.channels.editor.on ) {
						window.elementor.channels.editor.off( 'section:activated', syncTabHost );
						window.elementor.channels.editor.on( 'section:activated', syncTabHost );
					}
					if ( autoOpen && ! hookedPreview && window.elementor.once ) {
						hookedPreview = true;
						window.elementor.once( 'preview:loaded', function () {
							setTimeout( routeToPromoTab, 120 );
						} );
					}
					if ( ! autoOpen || openTabOnce() ) {
						clearInterval( timer );
					}
				} else if ( attempts >= maxAttempts ) {
					clearInterval( timer );
					mountFallback();
				}
			}, 250 );
		}
		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', mount, { once: true } );
		} else {
			mount();
		}
	} else {
		wp.plugins.registerPlugin( 'promo-revert', {
			render: 'page' === config.postType ? PageApp : SaleApp,
		} );
	}
}( window.wp ) );
