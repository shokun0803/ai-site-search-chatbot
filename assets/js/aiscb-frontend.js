( function () {
	var HISTORY_TTL = 3 * 60 * 60 * 1000; // 3 hours
	var CONTEXT_TEXT_LIMIT = 500;

	// sessionStorage keeps the conversation across page navigation in the same
	// tab but drops it when the tab or browser is closed.
	function saveHistory( key, msgs ) {
		try {
			sessionStorage.setItem( key, JSON.stringify( { ts: Date.now(), messages: msgs } ) );
		} catch ( e ) {}
	}

	function loadHistory( key ) {
		try {
			// Histories saved by earlier versions in localStorage outlived the browser session.
			localStorage.removeItem( key );
		} catch ( e ) {}

		try {
			var raw = sessionStorage.getItem( key );
			if ( ! raw ) {
				return null;
			}
			var data = JSON.parse( raw );
			if ( Date.now() - data.ts > HISTORY_TTL ) {
				sessionStorage.removeItem( key );
				return null;
			}
			return data.messages;
		} catch ( e ) {
			return null;
		}
	}

	// Recent turns sent with each question so the server can treat a reply
	// such as "the Tokyo one" as a follow-up to the previous question.
	function buildConversationContext( msgs, limit ) {
		return msgs
			.filter( function ( msg ) {
				return ! msg.greeting && ( 'user' === msg.role || 'assistant' === msg.role ) && msg.text;
			} )
			.slice( -limit )
			.map( function ( msg ) {
				return {
					role: msg.role,
					text: String( msg.text ).slice( 0, CONTEXT_TEXT_LIMIT )
				};
			} );
	}

	function openWidget( widget, shouldOpen ) {
		var launcher = widget.querySelector( '.aiscb-widget__launcher' );
		var panel = widget.querySelector( '.aiscb-widget__panel' );

		if ( ! launcher || ! panel ) {
			return;
		}

		panel.hidden = ! shouldOpen;
		launcher.setAttribute( 'aria-expanded', shouldOpen ? 'true' : 'false' );
		widget.classList.toggle( 'is-open', shouldOpen );
	}

	function addMessage( container, role, text, sources ) {
		var bubble = document.createElement( 'div' );
		bubble.className = 'aiscb-widget__message aiscb-widget__message--' + role;
		bubble.textContent = text;

		if ( Array.isArray( sources ) && sources.length ) {
			var sourceWrap = document.createElement( 'div' );
			sourceWrap.className = 'aiscb-widget__sources';

			var sourceTitle = document.createElement( 'div' );
			sourceTitle.className = 'aiscb-widget__sources-title';
			sourceTitle.textContent = container.closest( '.aiscb-widget' ).dataset.sourceLabel || 'Sources';
			sourceWrap.appendChild( sourceTitle );

			var list = document.createElement( 'ul' );
			list.className = 'aiscb-widget__source-list';

			sources.forEach( function ( source ) {
				var item = document.createElement( 'li' );
				var link = document.createElement( 'a' );
				link.href = source.url;
				link.textContent = source.title;
				item.appendChild( link );
				list.appendChild( item );
			} );

			sourceWrap.appendChild( list );
			bubble.appendChild( sourceWrap );
		}

		container.appendChild( bubble );
		container.scrollTop = container.scrollHeight;
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		var widgets = document.querySelectorAll( '.aiscb-widget' );

		widgets.forEach( function ( widget ) {
			var endpoint = widget.dataset.endpoint;
			var greeting = widget.dataset.greeting || 'Hi, ask me a question about this site.';
			var thinkingLabel = widget.dataset.thinkingLabel || 'Thinking...';
			var errorLabel = widget.dataset.errorLabel || 'The chatbot is temporarily unavailable. Please try again later.';
			var launcher = widget.querySelector( '.aiscb-widget__launcher' );
			var panel = widget.querySelector( '.aiscb-widget__panel' );
			var close = widget.querySelector( '.aiscb-widget__close' );
			var messages = widget.querySelector( '.aiscb-widget__messages' );
			var form = widget.querySelector( '.aiscb-widget__form' );
			var input = widget.querySelector( '.aiscb-widget__input' );
			var submit = widget.querySelector( '.aiscb-widget__submit' );
			var hasGreeting = false;
			var historyMessages = [];
			var storageKey = 'aiscb_chat_' + endpoint;
			var historyLimit = parseInt( widget.dataset.historyLimit, 10 ) || 4;

			function restoreOrGreet() {
				var saved = loadHistory( storageKey );
				if ( saved && saved.length ) {
					saved.forEach( function ( msg ) {
						addMessage( messages, msg.role, msg.text, msg.sources || [] );
					} );
					historyMessages = saved.map( function ( msg, index ) {
						// Histories saved before the greeting flag existed start with the greeting.
						if ( 0 === index && 'assistant' === msg.role && msg.text === greeting ) {
							msg.greeting = true;
						}

						return msg;
					} );
				} else {
					addMessage( messages, 'assistant', greeting );
					historyMessages.push( { role: 'assistant', text: greeting, sources: [], greeting: true } );
					saveHistory( storageKey, historyMessages );
				}
				hasGreeting = true;
			}

			if ( launcher ) {
				launcher.addEventListener( 'click', function () {
					var nextState = launcher.getAttribute( 'aria-expanded' ) !== 'true';
					openWidget( widget, nextState );

					if ( nextState && ! hasGreeting ) {
						restoreOrGreet();
					}

					if ( nextState ) {
						input.focus();
					}
				} );
			}

			if ( close ) {
				close.addEventListener( 'click', function () {
					openWidget( widget, false );

					if ( launcher ) {
						launcher.focus();
					}
				} );
			}

			widget.addEventListener( 'keydown', function ( event ) {
				if ( 'Escape' === event.key ) {
					openWidget( widget, false );
				}
			} );

			if ( panel && ! panel.hidden && ! hasGreeting ) {
				restoreOrGreet();
			}

			input.addEventListener( 'keydown', function ( event ) {
				if ( 'Enter' !== event.key || event.shiftKey || event.isComposing ) {
					return;
				}

				event.preventDefault();
				form.requestSubmit();
			} );

			form.addEventListener( 'submit', async function ( event ) {
				event.preventDefault();

				var value = input.value.trim();

				if ( ! value ) {
					return;
				}

				var context = buildConversationContext( historyMessages, historyLimit );
				addMessage( messages, 'user', value );
				historyMessages.push( { role: 'user', text: value, sources: [] } );
				saveHistory( storageKey, historyMessages );
				input.value = '';
				submit.disabled = true;
				input.disabled = true;

				var pending = document.createElement( 'div' );
				pending.className = 'aiscb-widget__message aiscb-widget__message--assistant';
				pending.textContent = thinkingLabel;
				messages.appendChild( pending );
				messages.scrollTop = messages.scrollHeight;

				try {
					var response = await fetch( endpoint, {
						method: 'POST',
						headers: {
							'Content-Type': 'application/json'
						},
						body: JSON.stringify( {
							message: value,
							history: context
						} )
					} );

					var data = await response.json();
					messages.removeChild( pending );
					var answerText = data.answer || errorLabel;
					var answerSources = data.sources || [];
					addMessage( messages, 'assistant', answerText, answerSources );
					historyMessages.push( { role: 'assistant', text: answerText, sources: answerSources } );
					saveHistory( storageKey, historyMessages );
				} catch ( error ) {
					messages.removeChild( pending );
					addMessage( messages, 'assistant', errorLabel );
				} finally {
					submit.disabled = false;
					input.disabled = false;
					input.focus();
				}
			} );
		} );
	} );
} )();
