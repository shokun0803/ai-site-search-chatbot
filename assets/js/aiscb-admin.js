( function () {
	function escapeHtml( text ) {
		var div = document.createElement( 'div' );
		div.textContent = text;
		return div.innerHTML;
	}

	function formatProviderInfo( provider, i18n ) {
		var html = '';
		var note = provider.note;

		if ( note ) {
			html += '<div class="aiscb-provider-info-item aiscb-provider-note">';
			html += '<strong>' + escapeHtml( i18n.noteTitle ) + '</strong>';
			html += '<p>' + escapeHtml( note ) + '</p>';
			html += '</div>';
		}

		return html;
	}

	function showNotice( element, type, message ) {
		element.className = 'notice inline aiscb-notice notice-' + type;
		element.textContent = message;
		element.hidden = false;
	}

	var maxPageNotices = 3;
	var pageNoticeDuration = 8000;

	// Removes a notice after a while, but not while it is being read or used.
	function removeNoticeLater( notice ) {
		var timer = null;

		function start() {
			window.clearTimeout( timer );
			timer = window.setTimeout( function () {
				notice.remove();
			}, pageNoticeDuration );
		}

		function stop() {
			window.clearTimeout( timer );
		}

		notice.addEventListener( 'mouseenter', stop );
		notice.addEventListener( 'mouseleave', start );
		notice.addEventListener( 'focusin', stop );
		notice.addEventListener( 'focusout', start );
		start();
	}

	// Shows a standard WordPress notice above the list.
	// Each action gets its own notice, newest first. Successes disappear by
	// themselves, warnings with the next notice, and errors only when dismissed.
	function showPageNotice( type, message ) {
		var container = document.getElementById( 'aiscb_notices' );

		if ( ! container ) {
			return;
		}

		var notice = document.createElement( 'div' );
		var text = document.createElement( 'p' );
		var dismiss = document.createElement( 'button' );
		var dismissLabel = document.createElement( 'span' );

		notice.className = 'notice notice-' + type + ' is-dismissible';
		text.textContent = message;
		dismiss.type = 'button';
		dismiss.className = 'notice-dismiss';
		dismissLabel.className = 'screen-reader-text';
		dismissLabel.textContent = AISCBAdmin.i18n.dismissNotice;
		dismiss.appendChild( dismissLabel );
		dismiss.addEventListener( 'click', function () {
			notice.remove();
		} );
		notice.appendChild( text );
		notice.appendChild( dismiss );

		container.querySelectorAll( '.notice' ).forEach( function ( shown ) {
			if ( shown.classList.contains( 'notice-warning' ) || shown.querySelector( 'p' ).textContent === message ) {
				shown.remove();
			}
		} );
		container.prepend( notice );

		while ( container.children.length > maxPageNotices ) {
			container.lastElementChild.remove();
		}

		if ( 'success' === type ) {
			removeNoticeLater( notice );
		}

		// The notices stay in view beside the list, but not from the form below it.
		var position = notice.getBoundingClientRect();

		if ( position.top < 0 || position.bottom > window.innerHeight ) {
			notice.scrollIntoView( { block: 'nearest' } );
		}
	}

	// REST URLs already have a query string on sites with plain permalinks.
	function addQuery( url, query ) {
		return url + ( -1 === url.indexOf( '?' ) ? '?' : '&' ) + query;
	}

	function formatMessage( template, values ) {
		return template.replace( /%(\d)\$[ds]|%[ds]/g, function ( placeholder, position ) {
			return String( values[ position ? Number( position ) - 1 : 0 ] );
		} );
	}

	// Disables a button and shows that its action is running. Returns a function that restores it.
	function setBusy( button, label ) {
		var originalLabel = button.textContent;
		var hadFocus = document.activeElement === button;

		button.disabled = true;
		button.setAttribute( 'aria-busy', 'true' );

		if ( label ) {
			button.textContent = label;
		}

		return function () {
			button.disabled = false;
			button.removeAttribute( 'aria-busy' );
			button.textContent = originalLabel;

			// Disabling a button drops its focus.
			if ( hadFocus && document.activeElement === document.body ) {
				button.focus( { preventScroll: true } );
			}
		};
	}

	function formatKnowledgeDateTime( isoText, fallbackText ) {
		if ( ! isoText ) {
			return fallbackText || '';
		}

		try {
			var parsedDate = new Date( isoText );

			if ( Number.isNaN( parsedDate.getTime() ) ) {
				return fallbackText || '';
			}

			return new Intl.DateTimeFormat( undefined, {
				dateStyle: 'medium',
				timeStyle: 'short'
			} ).format( parsedDate );
		} catch ( error ) {
			return fallbackText || '';
		}
	}

	function renderAdminTestAnswer( data, i18n ) {
		var container = document.getElementById( 'aiscb_test_answer' );
		container.innerHTML = '';

		if ( ! data || ! data.answer ) {
			container.hidden = true;
			return;
		}

		var answerTitle = document.createElement( 'strong' );
		answerTitle.textContent = i18n.assistantReply;
		container.appendChild( answerTitle );

		var answerBody = document.createElement( 'div' );
		answerBody.style.marginTop = '8px';
		answerBody.style.whiteSpace = 'pre-wrap';
		answerBody.textContent = data.answer;
		container.appendChild( answerBody );

		if ( Array.isArray( data.sources ) && data.sources.length ) {
			var sourceTitle = document.createElement( 'strong' );
			sourceTitle.style.display = 'block';
			sourceTitle.style.marginTop = '12px';
			sourceTitle.textContent = i18n.referencedSources;
			container.appendChild( sourceTitle );

			var sourceList = document.createElement( 'ul' );
			sourceList.style.margin = '8px 0 0 18px';

			data.sources.forEach( function ( source ) {
				var item = document.createElement( 'li' );
				var link = document.createElement( 'a' );
				link.href = source.url;
				link.textContent = source.title;
				item.appendChild( link );
				sourceList.appendChild( item );
			} );

			container.appendChild( sourceList );
		}

		container.hidden = false;
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		// Reset/keep actions for the system prompt are plain buttons, not submit
		// buttons, so pressing Enter in another field never triggers them.
		document.querySelectorAll( '.aiscb-system-prompt-action' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var form = button.closest( 'form' );
				var flag = document.createElement( 'input' );

				flag.type = 'hidden';
				flag.name = 'aiscb_settings[' + button.dataset.action + ']';
				flag.value = '1';
				form.appendChild( flag );
				form.requestSubmit();
			} );
		} );

		if ( 'undefined' === typeof AISCBAdmin ) {
			return;
		}

		var providers = AISCBAdmin.providers || {};
		var i18n = AISCBAdmin.i18n || {};
		var optionKey = AISCBAdmin.optionKey || 'aiscb_settings';
		var radioSelector = 'input[name="' + optionKey + '[ai_provider]"]';
		var providerInfo = document.getElementById( 'aiscb-provider-info-content' );
		var modelHelp = document.getElementById( 'aiscb_model_help' );
		var modelReference = document.getElementById( 'aiscb_model_reference' );
		var validationResult = document.getElementById( 'aiscb_validation_result' );
		var testResult = document.getElementById( 'aiscb_test_result' );

		function getSelectedProvider() {
			return document.querySelector( radioSelector + ':checked' );
		}

		function isSettingsUIAvailable() {
			return !! document.getElementById( 'aiscb_model' );
		}

		function updateProviderInfo() {
			if ( ! providerInfo ) {
				return;
			}

			var selectedProvider = getSelectedProvider();
			var provider = selectedProvider ? providers[ selectedProvider.value ] : null;
			providerInfo.innerHTML = provider ? formatProviderInfo( provider, i18n ) : '';
		}

		function updateModelOptions() {
			if ( ! isSettingsUIAvailable() ) {
				return;
			}

			var selectedProvider = getSelectedProvider();
			var provider = selectedProvider ? providers[ selectedProvider.value ] : null;

			if ( provider ) {
				modelHelp.textContent = i18n.modelExample + ' ' + ( provider.example_model || '' );

				if ( provider.model_docs_url ) {
					modelReference.innerHTML = escapeHtml( i18n.modelReference ) + ' <a href="' + escapeHtml( provider.model_docs_url ) + '" target="_blank" rel="noopener noreferrer">' + escapeHtml( provider.model_docs_label || provider.model_docs_url ) + '</a>';
				} else {
					modelReference.textContent = '';
				}
			} else {
				modelHelp.textContent = '';
				modelReference.textContent = '';
			}

			updateProviderInfo();
		}

		var knowledgePerPage = 20;
		var knowledgePage = 1;
		var knowledgeRequestId = 0;
		var knowledgeItems = [];
		var knowledgeTableBody = document.getElementById( 'aiscb_knowledge_table_body' );
		var knowledgeForm = document.getElementById( 'aiscb_knowledge_form' );
		var knowledgeFormTitle = document.getElementById( 'aiscb_knowledge_form_title' );

		function isKnowledgeUIAvailable() {
			return !! knowledgeForm && !! knowledgeTableBody;
		}

		// Names the entry in notices, so several actions in a row can be told apart.
		function getKnowledgeEntryName( item ) {
			var question = item && item.question_generalized ? item.question_generalized.trim() : '';
			var characters = Array.from( question );

			if ( ! question ) {
				return '#' + ( item ? item.id : '' );
			}

			return characters.length > 40 ? characters.slice( 0, 40 ).join( '' ) + '...' : question;
		}

		function getKnowledgeHeaders() {
			return {
				'Content-Type': 'application/json',
				'X-WP-Nonce': AISCBAdmin.restNonce
			};
		}

		function focusKnowledgeForm() {
			var questionField = document.getElementById( 'aiscb_knowledge_question' );

			if ( ! knowledgeForm || ! questionField ) {
				return;
			}

			knowledgeForm.scrollIntoView( {
				behavior: 'smooth',
				block: 'start'
			} );

			questionField.focus();
		}

		function resetKnowledgeForm( shouldFocus ) {
			if ( ! isKnowledgeUIAvailable() ) {
				return;
			}

			if ( 'undefined' === typeof shouldFocus ) {
				shouldFocus = true;
			}

			document.getElementById( 'aiscb_knowledge_id' ).value = '';
			document.getElementById( 'aiscb_knowledge_export_uid' ).value = '';
			document.getElementById( 'aiscb_knowledge_status' ).value = 'draft';
			document.getElementById( 'aiscb_knowledge_question' ).value = '';
			document.getElementById( 'aiscb_knowledge_answer' ).value = '';
			document.getElementById( 'aiscb_knowledge_source_post_ids' ).value = '';
			refreshSourcePostChips();
			document.getElementById( 'aiscb_knowledge_matching_method_hint' ).value = '';
			document.getElementById( 'aiscb_knowledge_confidence_note' ).value = '';
			document.getElementById( 'aiscb_knowledge_admin_notes' ).value = '';
			document.getElementById( 'aiscb_knowledge_pii_flag' ).checked = false;

			if ( knowledgeFormTitle ) {
				knowledgeFormTitle.textContent = i18n.knowledgeNewEntry;
			}

			if ( shouldFocus ) {
				focusKnowledgeForm();
			}
		}

		function fillKnowledgeForm( item ) {
			if ( ! item || ! isKnowledgeUIAvailable() ) {
				return;
			}

			document.getElementById( 'aiscb_knowledge_id' ).value = item.id || '';
			document.getElementById( 'aiscb_knowledge_export_uid' ).value = item.export_uid || '';
			document.getElementById( 'aiscb_knowledge_status' ).value = item.status || 'draft';
			document.getElementById( 'aiscb_knowledge_question' ).value = item.question_generalized || '';
			document.getElementById( 'aiscb_knowledge_answer' ).value = item.answer_generalized || '';
			document.getElementById( 'aiscb_knowledge_source_post_ids' ).value = Array.isArray( item.source_post_ids ) ? item.source_post_ids.join( ', ' ) : '';
			refreshSourcePostChips();
			document.getElementById( 'aiscb_knowledge_matching_method_hint' ).value = item.matching_method_hint || '';
			document.getElementById( 'aiscb_knowledge_confidence_note' ).value = item.confidence_note || '';
			document.getElementById( 'aiscb_knowledge_admin_notes' ).value = item.admin_notes || '';
			document.getElementById( 'aiscb_knowledge_pii_flag' ).checked = !! item.pii_flag;

			if ( knowledgeFormTitle ) {
				knowledgeFormTitle.textContent = i18n.knowledgeEditEntry;
			}

			focusKnowledgeForm();
		}

		var sourcePostCache = {};
		var sourcePostTimer = null;
		var sourcePostRequestSeq = 0;
		var sourcePostList = document.getElementById( 'aiscb_knowledge_source_posts' );
		var sourcePostField = document.getElementById( 'aiscb_knowledge_source_post_ids' );
		var sourcePostDialog = document.getElementById( 'aiscb_source_post_dialog' );

		function parseSourcePostIds( value ) {
			var seen = {};

			return String( value || '' ).split( ',' ).map( function ( part ) {
				return parseInt( part.trim(), 10 );
			} ).filter( function ( id ) {
				if ( ! id || id < 1 || seen[ id ] ) {
					return false;
				}

				seen[ id ] = true;
				return true;
			} );
		}

		function createSourcePostLink( url, label, icon ) {
			var link = document.createElement( 'a' );
			link.href = url;
			link.target = '_blank';
			link.rel = 'noopener noreferrer';
			link.className = 'aiscb-source-post__link';
			link.title = label;
			link.setAttribute( 'aria-label', label );
			link.innerHTML = '<span class="dashicons ' + icon + '" aria-hidden="true"></span>';

			return link;
		}

		function renderSourcePostChips( ids ) {
			if ( ! sourcePostList ) {
				return;
			}

			sourcePostList.innerHTML = '';

			ids.forEach( function ( id ) {
				var post = sourcePostCache[ id ];
				var chip = document.createElement( 'span' );
				chip.className = 'aiscb-source-post';

				if ( ! post ) {
					return;
				}

				if ( ! post.found || ! post.accessible ) {
					chip.className += ' aiscb-source-post--missing';
					chip.textContent = '#' + id + ' ' + ( post.found ? i18n.sourcePostRestricted : i18n.sourcePostNotFound );
					sourcePostList.appendChild( chip );
					return;
				}

				var title = post.title || i18n.sourcePostUntitled;
				var button = document.createElement( 'button' );
				button.type = 'button';
				button.className = 'button-link aiscb-source-post__title';
				button.dataset.sourcePostId = String( id );
				button.title = title + '\n' + post.post_type_label + ' / ' + post.status_label + '\n' + i18n.sourcePostPreview;
				button.textContent = '#' + id + ' ' + title;
				chip.appendChild( button );

				if ( ! post.is_available ) {
					chip.className += ' aiscb-source-post--unpublished';
					var status = document.createElement( 'span' );
					status.className = 'aiscb-source-post__status';
					status.textContent = post.is_published && post.has_password ? i18n.sourcePostProtected : post.status_label;
					chip.appendChild( status );
				}

				if ( post.view_url ) {
					chip.appendChild( createSourcePostLink( post.view_url, i18n.sourcePostView, 'dashicons-external' ) );
				}

				if ( post.edit_url ) {
					chip.appendChild( createSourcePostLink( post.edit_url, i18n.sourcePostEdit, 'dashicons-edit' ) );
				}

				sourcePostList.appendChild( chip );
			} );
		}

		async function refreshSourcePostChips() {
			if ( ! sourcePostList || ! sourcePostField || ! AISCBAdmin.knowledgeBaseSourcePostsEndpoint ) {
				return;
			}

			var ids = parseSourcePostIds( sourcePostField.value ).slice( 0, 50 );
			var missingIds = ids.filter( function ( id ) {
				return ! sourcePostCache[ id ];
			} );
			var requestSeq = ++sourcePostRequestSeq;

			if ( ! missingIds.length ) {
				renderSourcePostChips( ids );
				return;
			}

			sourcePostList.textContent = i18n.sourcePostLoading;

			try {
				var response = await fetch( addQuery( AISCBAdmin.knowledgeBaseSourcePostsEndpoint, 'ids=' + encodeURIComponent( missingIds.join( ',' ) ) ), {
					method: 'GET',
					headers: {
						'X-WP-Nonce': AISCBAdmin.restNonce
					}
				} );
				var data = await response.json();

				if ( ! response.ok || ! data || ! Array.isArray( data.items ) ) {
					throw new Error( 'source-posts' );
				}

				data.items.forEach( function ( item ) {
					sourcePostCache[ item.id ] = item;
				} );
			} catch ( error ) {
				if ( requestSeq === sourcePostRequestSeq ) {
					sourcePostList.textContent = i18n.sourcePostLoadFailed;
				}

				return;
			}

			// Ignore stale responses when the field changed while the request was in flight.
			if ( requestSeq === sourcePostRequestSeq ) {
				renderSourcePostChips( ids );
			}
		}

		function scheduleSourcePostRefresh() {
			window.clearTimeout( sourcePostTimer );
			sourcePostTimer = window.setTimeout( refreshSourcePostChips, 400 );
		}

		function openSourcePostDialog( id ) {
			var post = sourcePostCache[ id ];

			if ( ! post || ! post.accessible ) {
				return;
			}

			if ( ! sourcePostDialog || 'function' !== typeof sourcePostDialog.showModal ) {
				if ( post.view_url ) {
					window.open( post.view_url, '_blank', 'noopener' );
				}

				return;
			}

			var meta = [ '#' + post.id, post.post_type_label, post.status_label ];

			if ( post.date ) {
				meta.push( i18n.sourcePostPublished + ' ' + post.date );
			}

			if ( post.modified && post.modified !== post.date ) {
				meta.push( i18n.sourcePostModified + ' ' + post.modified );
			}

			document.getElementById( 'aiscb_source_post_dialog_title' ).textContent = post.title || i18n.sourcePostUntitled;
			document.getElementById( 'aiscb_source_post_dialog_meta' ).textContent = meta.join( ' / ' ) + ( post.is_available ? '' : ' — ' + i18n.sourcePostNotPublished );
			document.getElementById( 'aiscb_source_post_dialog_content' ).textContent = post.content || i18n.sourcePostNoContent;

			var actions = document.getElementById( 'aiscb_source_post_dialog_actions' );
			actions.innerHTML = '';

			[ [ post.view_url, i18n.sourcePostView, 'button button-primary' ], [ post.edit_url, i18n.sourcePostEdit, 'button' ] ].forEach( function ( action ) {
				if ( ! action[ 0 ] ) {
					return;
				}

				var link = document.createElement( 'a' );
				link.href = action[ 0 ];
				link.target = '_blank';
				link.rel = 'noopener noreferrer';
				link.className = action[ 2 ];
				link.textContent = action[ 1 ];
				actions.appendChild( link );
			} );

			sourcePostDialog.showModal();
			document.getElementById( 'aiscb_source_post_dialog_content' ).scrollTop = 0;
		}

		function getKnowledgePayload() {
			return {
				export_uid: document.getElementById( 'aiscb_knowledge_export_uid' ).value,
				status: document.getElementById( 'aiscb_knowledge_status' ).value,
				question_generalized: document.getElementById( 'aiscb_knowledge_question' ).value,
				answer_generalized: document.getElementById( 'aiscb_knowledge_answer' ).value,
				source_post_ids: document.getElementById( 'aiscb_knowledge_source_post_ids' ).value,
				matching_method_hint: document.getElementById( 'aiscb_knowledge_matching_method_hint' ).value,
				confidence_note: document.getElementById( 'aiscb_knowledge_confidence_note' ).value,
				admin_notes: document.getElementById( 'aiscb_knowledge_admin_notes' ).value,
				pii_flag: document.getElementById( 'aiscb_knowledge_pii_flag' ).checked ? 1 : 0
			};
		}

		function renderKnowledgeRows( items ) {
			if ( ! knowledgeTableBody ) {
				return;
			}

			if ( ! Array.isArray( items ) || ! items.length ) {
				knowledgeTableBody.innerHTML = '<tr><td colspan="4">' + escapeHtml( i18n.knowledgeNoEntries ) + '</td></tr>';
				return;
			}

			knowledgeTableBody.innerHTML = items.map( function ( item ) {
				var questionExcerpt = item.question_generalized || '';
				var answerExcerpt = item.answer_generalized || '';
				var updatedAtText = formatKnowledgeDateTime( item.updated_at_iso, item.updated_at );
				var statusOptions = Object.keys( AISCBAdmin.knowledgeStatuses || {} ).map( function ( statusKey ) {
					var selected = ( item.status || '' ) === statusKey ? ' selected' : '';
					return '<option value="' + escapeHtml( statusKey ) + '"' + selected + '>' + escapeHtml( AISCBAdmin.knowledgeStatuses[ statusKey ] || statusKey ) + '</option>';
				} ).join( '' );

				if ( questionExcerpt.length > 140 ) {
					questionExcerpt = questionExcerpt.slice( 0, 140 ) + '...';
				}

				if ( answerExcerpt.length > 160 ) {
					answerExcerpt = answerExcerpt.slice( 0, 160 ) + '...';
				}

				return '' +
					'<tr>' +
						'<td>' +
							'<div class="aiscb-knowledge-status-cell">' +
								( item.matching_method_hint === AISCBAdmin.knowledgeDateReviewHint ? '<span class="aiscb-knowledge-date-review" title="' + escapeHtml( i18n.knowledgeDateReviewNote ) + '"><span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span>' + escapeHtml( i18n.knowledgeDateReview ) + '</span>' : '' ) +
								'<select class="aiscb-knowledge-status-select" data-knowledge-id="' + escapeHtml( String( item.id || '' ) ) + '">' + statusOptions + '</select>' +
								'<button type="button" class="button button-small" data-knowledge-action="status" data-knowledge-id="' + escapeHtml( String( item.id || '' ) ) + '">' + escapeHtml( i18n.knowledgeApplyStatus ) + '</button>' +
								'<div class="aiscb-knowledge-actions">' +
									'<button type="button" class="button button-small" data-knowledge-action="edit" data-knowledge-id="' + escapeHtml( String( item.id || '' ) ) + '">' + escapeHtml( i18n.knowledgeEdit ) + '</button> ' +
									( AISCBAdmin.knowledgeFullAccess ? '<button type="button" class="button button-small" data-knowledge-action="delete" data-knowledge-id="' + escapeHtml( String( item.id || '' ) ) + '">' + escapeHtml( i18n.knowledgeDelete ) + '</button>' : '' ) +
								'</div>' +
							'</div>' +
						'</td>' +
						'<td><div class="aiscb-log-text">' + escapeHtml( questionExcerpt ) + '</div></td>' +
						'<td><div class="aiscb-log-text">' + escapeHtml( answerExcerpt ) + '</div></td>' +
						'<td>' + escapeHtml( updatedAtText ) + '</td>' +
					'</tr>';
			} ).join( '' );
		}

		function getKnowledgeItemById( id ) {
			var numericId = Number( id );

			return knowledgeItems.find( function ( item ) {
				return Number( item.id ) === numericId;
			} );
		}

		async function updateKnowledgeEntryStatus( id, button ) {
			var item = getKnowledgeItemById( id );
			var rowIndex = knowledgeItems.indexOf( item );
			var select = knowledgeTableBody ? knowledgeTableBody.querySelector( '.aiscb-knowledge-status-select[data-knowledge-id="' + String( id ) + '"]' ) : null;

			if ( ! item || ! select ) {
				return;
			}

			var status = select.value;
			var restoreButton = setBusy( button );

			try {
				var response = await fetch( AISCBAdmin.knowledgeBaseEndpoint + '/' + encodeURIComponent( id ), {
					method: 'POST',
					headers: getKnowledgeHeaders(),
					body: JSON.stringify( { status: status } )
				} );
				var data = await response.json();

				if ( ! response.ok ) {
					showPageNotice( 'error', data && data.message ? data.message : i18n.knowledgeSaveFailed );
					return;
				}

				showPageNotice( 'success', formatMessage( i18n.knowledgeStatusUpdated, [ getKnowledgeEntryName( item ), AISCBAdmin.knowledgeStatuses[ status ] || status ] ) );
				await loadKnowledgeEntries();
				focusKnowledgeAction( 'status', rowIndex );
			} catch ( error ) {
				showPageNotice( 'error', i18n.knowledgeSaveFailed );
			} finally {
				restoreButton();
			}
		}

		function renderKnowledgePagination( total ) {
			var pagination = document.getElementById( 'aiscb_knowledge_pagination' );
			var totalPages = Math.max( 1, Math.ceil( total / knowledgePerPage ) );

			if ( ! pagination ) {
				return;
			}

			pagination.hidden = total < 1;
			document.getElementById( 'aiscb_knowledge_total' ).textContent = i18n.knowledgeTotal.replace( '%d', String( total ) );
			document.getElementById( 'aiscb_knowledge_page_status' ).textContent = i18n.knowledgePageStatus
				.replace( '%1$d', String( knowledgePage ) )
				.replace( '%2$d', String( totalPages ) );
			document.getElementById( 'aiscb_knowledge_prev' ).disabled = knowledgePage <= 1;
			document.getElementById( 'aiscb_knowledge_next' ).disabled = knowledgePage >= totalPages;
		}

		// Loads the given page, or reloads the current one when no page is given.
		// Resolves to true once the list shows the requested entries.
		async function loadKnowledgeEntries( page ) {
			if ( ! isKnowledgeUIAvailable() ) {
				return false;
			}

			var searchField = document.getElementById( 'aiscb_knowledge_search' );
			var statusField = document.getElementById( 'aiscb_knowledge_status_filter' );
			var params = new URLSearchParams();
			var requestedPage = page || knowledgePage;
			var requestId = ++knowledgeRequestId;
			params.set( 'page', String( requestedPage ) );
			params.set( 'per_page', String( knowledgePerPage ) );

			if ( searchField && searchField.value.trim() ) {
				params.set( 'search', searchField.value.trim() );
			}

			if ( statusField && statusField.value ) {
				params.set( 'status', statusField.value );
			}

			knowledgeTableBody.setAttribute( 'aria-busy', 'true' );

			try {
				var response = await fetch( addQuery( AISCBAdmin.knowledgeBaseEndpoint, params.toString() ), {
					method: 'GET',
					headers: {
						'X-WP-Nonce': AISCBAdmin.restNonce
					}
				} );
				var data = await response.json();

				// A newer request has started, so this response is out of date.
				if ( requestId !== knowledgeRequestId ) {
					return false;
				}

				if ( ! response.ok ) {
					showPageNotice( 'error', data && data.message ? data.message : i18n.knowledgeLoadFailed );
					return false;
				}

				var total = Number( data.total ) || 0;
				var lastPage = Math.max( 1, Math.ceil( total / knowledgePerPage ) );

				// The page can disappear after a delete or a status change.
				if ( requestedPage > lastPage ) {
					return await loadKnowledgeEntries( lastPage );
				}

				if ( requestedPage !== knowledgePage ) {
					knowledgeTableBody.closest( '.aiscb-knowledge-table-wrap' ).scrollTop = 0;
				}

				knowledgePage = requestedPage;
				knowledgeItems = Array.isArray( data.items ) ? data.items : [];
				renderKnowledgeRows( knowledgeItems );
				renderKnowledgePagination( total );
				return true;
			} catch ( error ) {
				if ( requestId !== knowledgeRequestId ) {
					return false;
				}

				showPageNotice( 'error', i18n.knowledgeLoadFailed );
				return false;
			} finally {
				if ( requestId === knowledgeRequestId ) {
					knowledgeTableBody.removeAttribute( 'aria-busy' );
				}
			}
		}

		async function saveKnowledgeEntry( event ) {
			if ( event ) {
				event.preventDefault();
			}

			var id = document.getElementById( 'aiscb_knowledge_id' ).value;
			var endpoint = id ? AISCBAdmin.knowledgeBaseEndpoint + '/' + encodeURIComponent( id ) : AISCBAdmin.knowledgeBaseEndpoint;
			var button = document.getElementById( 'aiscb_knowledge_save' );
			var questionField = document.getElementById( 'aiscb_knowledge_question' );

			if ( ! questionField.value.trim() ) {
				// Shown at the field itself, because the notices are above the list.
				questionField.setCustomValidity( i18n.knowledgeQuestionMissing );
				questionField.reportValidity();
				return;
			}

			var restoreButton = setBusy( button, i18n.knowledgeSaving );

			try {
				var response = await fetch( endpoint, {
					method: 'POST',
					headers: getKnowledgeHeaders(),
					body: JSON.stringify( getKnowledgePayload() )
				} );
				var data = await response.json();

				if ( ! response.ok ) {
					showPageNotice( 'error', data && data.message ? data.message : i18n.knowledgeSaveFailed );
					return;
				}

				showPageNotice( 'success', formatMessage( i18n.knowledgeSaved, [ getKnowledgeEntryName( data ) ] ) );
				resetKnowledgeForm( false );
				// A new entry is listed first, so show the page it is on.
				await loadKnowledgeEntries( id ? knowledgePage : 1 );
			} catch ( error ) {
				showPageNotice( 'error', i18n.knowledgeSaveFailed );
			} finally {
				restoreButton();
			}
		}

		// The list is redrawn after an action, so move the focus to the same button in the same row.
		function focusKnowledgeAction( action, rowIndex ) {
			var buttons = knowledgeTableBody.querySelectorAll( '[data-knowledge-action="' + action + '"]' );
			var button = buttons[ Math.min( Math.max( rowIndex, 0 ), buttons.length - 1 ) ];

			if ( ! button ) {
				return;
			}

			button.focus( { preventScroll: true } );

			// Bring the button out from under the notices when they cover it.
			var notices = document.getElementById( 'aiscb_notices' ).getBoundingClientRect();
			var covered = notices.bottom - button.getBoundingClientRect().top;

			if ( covered > 0 && notices.height > 0 && covered < notices.height + button.offsetHeight ) {
				window.scrollBy( 0, -covered - 8 );
			}
		}

		async function deleteKnowledgeEntry( id, button ) {
			if ( ! window.confirm( i18n.knowledgeConfirmDelete ) ) {
				return;
			}

			var item = getKnowledgeItemById( id );
			var rowIndex = knowledgeItems.indexOf( item );
			var restoreButton = setBusy( button, i18n.knowledgeDeleting );

			try {
				var response = await fetch( AISCBAdmin.knowledgeBaseEndpoint + '/' + encodeURIComponent( id ), {
					method: 'DELETE',
					headers: {
						'X-WP-Nonce': AISCBAdmin.restNonce
					}
				} );
				var data = await response.json();

				if ( ! response.ok ) {
					showPageNotice( 'error', data && data.message ? data.message : i18n.knowledgeDeleteFailed );
					return;
				}

				showPageNotice( 'success', formatMessage( i18n.knowledgeDeleted, [ getKnowledgeEntryName( item ) ] ) );

				// Leave the form alone unless it is editing the deleted entry, and
				// keep the focus in the list so several entries can be deleted in a row.
				if ( document.getElementById( 'aiscb_knowledge_id' ).value === String( id ) ) {
					resetKnowledgeForm( false );
				}

				await loadKnowledgeEntries();
				focusKnowledgeAction( 'delete', rowIndex );
			} catch ( error ) {
				showPageNotice( 'error', i18n.knowledgeDeleteFailed );
			} finally {
				restoreButton();
			}
		}

		async function exportKnowledgeEntries() {
			var restoreButton = setBusy( document.getElementById( 'aiscb_knowledge_export' ), i18n.knowledgeExporting );

			try {
				var response = await fetch( AISCBAdmin.knowledgeBaseExportEndpoint, {
					method: 'GET',
					headers: {
						'X-WP-Nonce': AISCBAdmin.restNonce
					}
				} );
				var data = await response.json();

				if ( ! response.ok || ! data || ! data.content ) {
					showPageNotice( 'error', i18n.knowledgeExportFailed );
					return;
				}

				var blob = new Blob( [ data.content ], { type: 'text/csv;charset=utf-8;' } );
				var link = document.createElement( 'a' );
				link.href = URL.createObjectURL( blob );
				link.download = data.filename || 'aiscb-knowledge-base.csv';
				document.body.appendChild( link );
				link.click();
				document.body.removeChild( link );
				URL.revokeObjectURL( link.href );
				showPageNotice( 'success', formatMessage( i18n.knowledgeExported, [ link.download ] ) );
			} catch ( error ) {
				showPageNotice( 'error', i18n.knowledgeExportFailed );
			} finally {
				restoreButton();
			}
		}

		async function importKnowledgeEntries() {
			var fileInput = document.getElementById( 'aiscb_knowledge_import_file' );
			var file = fileInput && fileInput.files ? fileInput.files[ 0 ] : null;

			if ( ! file ) {
				showPageNotice( 'warning', i18n.knowledgeImportMissing );
				return;
			}

			var restoreButton = setBusy( document.getElementById( 'aiscb_knowledge_import' ), i18n.knowledgeImporting );

			try {
				var content = await file.text();
				var response = await fetch( AISCBAdmin.knowledgeBaseImportEndpoint, {
					method: 'POST',
					headers: getKnowledgeHeaders(),
					body: JSON.stringify( { content: content } )
				} );
				var data = await response.json();

				if ( ! response.ok ) {
					showPageNotice( 'error', data && data.message ? data.message : i18n.knowledgeImportFailed );
					return;
				}

				var errors = Array.isArray( data.errors ) ? data.errors : [];
				var imported = ( data.created || 0 ) + ( data.updated || 0 );
				var importMessage = errors.length && ! imported ? i18n.knowledgeImportFailed : formatMessage( i18n.knowledgeImported, [ data.created || 0, data.updated || 0 ] );

				if ( errors.length ) {
					// A large file can fail on every row, so give the number and the first few reasons.
					importMessage += ' ' + formatMessage( i18n.knowledgeImportErrors, [ errors.length ] ) + ' ' + Array.from( new Set( errors ) ).slice( 0, 3 ).join( ' ' );
				}

				showPageNotice( errors.length ? ( imported ? 'warning' : 'error' ) : 'success', importMessage );

				fileInput.value = '';
				await loadKnowledgeEntries();
			} catch ( error ) {
				showPageNotice( 'error', i18n.knowledgeImportFailed );
			} finally {
				restoreButton();
			}
		}

		async function validateSettings() {
			var button = document.getElementById( 'aiscb_validate_button' );
			var provider = getSelectedProvider();
			var model = document.getElementById( 'aiscb_model' );
			var systemPrompt = document.getElementById( 'aiscb_system_prompt' );

			if ( ! provider || ! model.value.trim() ) {
				showNotice( validationResult, 'warning', i18n.validationMissing );
				return;
			}

			button.disabled = true;
			showNotice( validationResult, 'info', i18n.validationRunning );

			try {
				var response = await fetch( AISCBAdmin.validateEndpoint, {
					method: 'POST',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': AISCBAdmin.restNonce
					},
					body: JSON.stringify( {
						ai_provider: provider.value,
						model: model.value,
						system_prompt: systemPrompt.value
					} )
				} );

				var data = await response.json();

				if ( response.ok && data.success ) {
					showNotice( validationResult, 'success', data.message || i18n.validationSuccess );
					return;
				}

				showNotice( validationResult, 'error', data && data.message ? data.message : i18n.validationFailed );
			} catch ( error ) {
				showNotice( validationResult, 'error', i18n.validationRequestFail );
			} finally {
				button.disabled = false;
			}
		}

		async function runAdminChatTest() {
			var button = document.getElementById( 'aiscb_test_chat_button' );
			var provider = getSelectedProvider();
			var model = document.getElementById( 'aiscb_model' );
			var systemPrompt = document.getElementById( 'aiscb_system_prompt' );
			var maxSources = document.getElementById( 'aiscb_max_sources' );
			var message = document.getElementById( 'aiscb_test_message' );

			if ( ! provider || ! model.value.trim() ) {
				showNotice( testResult, 'warning', i18n.adminTestMissingModel );
				renderAdminTestAnswer( null, i18n );
				return;
			}

			if ( ! message.value.trim() ) {
				showNotice( testResult, 'warning', i18n.adminTestMissingText );
				renderAdminTestAnswer( null, i18n );
				return;
			}

			button.disabled = true;
			showNotice( testResult, 'info', i18n.adminTestRunning );
			renderAdminTestAnswer( null, i18n );

			try {
				var response = await fetch( AISCBAdmin.testChatEndpoint, {
					method: 'POST',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': AISCBAdmin.restNonce
					},
					body: JSON.stringify( {
						ai_provider: provider.value,
						model: model.value,
						system_prompt: systemPrompt.value,
						max_sources: maxSources.value,
						message: message.value
					} )
				} );

				var data = await response.json();

				if ( response.ok && data.success ) {
					showNotice( testResult, 'success', i18n.adminTestSuccess );
					renderAdminTestAnswer( data, i18n );
					return;
				}

				showNotice( testResult, 'error', data && data.message ? data.message : i18n.adminTestFailed );
				renderAdminTestAnswer( null, i18n );
			} catch ( error ) {
				showNotice( testResult, 'error', i18n.adminTestRequestFail );
				renderAdminTestAnswer( null, i18n );
			} finally {
				button.disabled = false;
			}
		}

		async function retryChatLogEntry( button ) {
			var logId = button.dataset.logId;

			if ( ! logId || ! AISCBAdmin.chatLogRetryEndpointBase ) {
				return;
			}

			var restoreButton = setBusy( button, i18n.logRetrying );

			try {
				var response = await fetch( AISCBAdmin.chatLogRetryEndpointBase + '/' + encodeURIComponent( logId ) + '/retry', {
					method: 'POST',
					headers: {
						'X-WP-Nonce': AISCBAdmin.restNonce
					}
				} );
				var data = await response.json();

				if ( ! response.ok ) {
					showPageNotice( 'error', data && data.message ? data.message : i18n.logRetryFailed );
					restoreButton();
					return;
				}

				// The result is shown after the reload, where it would otherwise disappear at once.
				var url = new URL( window.location.href );
				url.searchParams.set( 'aiscb_notice', data.used_ai || 'knowledge-reused' === data.status ? 'log-retried' : 'log-retried-no-ai' );
				url.hash = '';
				window.location.assign( url.toString() );
			} catch ( error ) {
				showPageNotice( 'error', i18n.logRetryRequestFail );
				restoreButton();
			}
		}

		if ( isSettingsUIAvailable() ) {
			document.querySelectorAll( radioSelector ).forEach( function ( radio ) {
				radio.addEventListener( 'change', updateModelOptions );
			} );

			document.getElementById( 'aiscb_validate_button' ).addEventListener( 'click', validateSettings );
			document.getElementById( 'aiscb_test_chat_button' ).addEventListener( 'click', runAdminChatTest );
		}

		if ( isKnowledgeUIAvailable() ) {
			knowledgeTableBody.addEventListener( 'click', function ( event ) {
				var target = event.target;

				if ( ! target || ! target.dataset ) {
					return;
				}

				var action = target.dataset.knowledgeAction;
				var id = target.dataset.knowledgeId;

				if ( 'edit' === action ) {
					fillKnowledgeForm( getKnowledgeItemById( id ) );
					return;
				}

				if ( 'status' === action ) {
					updateKnowledgeEntryStatus( id, target );
					return;
				}

				if ( 'delete' === action ) {
					deleteKnowledgeEntry( id, target );
				}
			} );

			knowledgeForm.addEventListener( 'submit', saveKnowledgeEntry );
			document.getElementById( 'aiscb_knowledge_question' ).addEventListener( 'input', function ( event ) {
				event.target.setCustomValidity( '' );
			} );

			if ( sourcePostField ) {
				sourcePostField.addEventListener( 'input', scheduleSourcePostRefresh );
			}

			if ( sourcePostList ) {
				sourcePostList.addEventListener( 'click', function ( event ) {
					var button = event.target.closest ? event.target.closest( '[data-source-post-id]' ) : null;

					if ( button ) {
						openSourcePostDialog( Number( button.dataset.sourcePostId ) );
					}
				} );
			}

			if ( sourcePostDialog ) {
				document.getElementById( 'aiscb_source_post_dialog_close' ).addEventListener( 'click', function () {
					sourcePostDialog.close();
				} );

				// Close when the backdrop (the dialog element itself, outside its content) is clicked.
				sourcePostDialog.addEventListener( 'click', function ( event ) {
					if ( event.target === sourcePostDialog ) {
						sourcePostDialog.close();
					}
				} );
			}
			document.getElementById( 'aiscb_knowledge_cancel' ).addEventListener( 'click', resetKnowledgeForm );
			document.getElementById( 'aiscb_knowledge_refresh' ).addEventListener( 'click', async function ( event ) {
				var restoreButton = setBusy( event.currentTarget );

				if ( await loadKnowledgeEntries() ) {
					showPageNotice( 'success', i18n.knowledgeRefreshed );
				}

				restoreButton();
			} );
			document.getElementById( 'aiscb_knowledge_prev' ).addEventListener( 'click', function () {
				loadKnowledgeEntries( Math.max( 1, knowledgePage - 1 ) );
			} );
			document.getElementById( 'aiscb_knowledge_next' ).addEventListener( 'click', function () {
				loadKnowledgeEntries( knowledgePage + 1 );
			} );
			document.getElementById( 'aiscb_knowledge_create' ).addEventListener( 'click', resetKnowledgeForm );

			var knowledgeExportButton = document.getElementById( 'aiscb_knowledge_export' );
			var knowledgeImportButton = document.getElementById( 'aiscb_knowledge_import' );

			if ( knowledgeExportButton ) {
				knowledgeExportButton.addEventListener( 'click', exportKnowledgeEntries );
			}

			if ( knowledgeImportButton ) {
				knowledgeImportButton.addEventListener( 'click', importKnowledgeEntries );
			}

			[ 'aiscb_knowledge_search', 'aiscb_knowledge_status_filter' ].forEach( function ( fieldId ) {
				document.getElementById( fieldId ).addEventListener( 'change', function () {
					loadKnowledgeEntries( 1 );
				} );
			} );
			loadKnowledgeEntries();
			resetKnowledgeForm( false );
		}

		if ( isSettingsUIAvailable() ) {
			updateModelOptions();
		}

		var logTable = document.querySelector( '.aiscb-log-table' );

		if ( logTable ) {
			logTable.addEventListener( 'click', function ( event ) {
				var button = event.target.closest ? event.target.closest( '.aiscb-log-retry-button' ) : null;

				if ( button ) {
					retryChatLogEntry( button );
				}
			} );
		}
	} );
} )();
