/**
 * Frontpen link editor. Uses DOM ranges and WordPress search; no external services.
 */
( function () {
	'use strict';
	window.FrontpenLinks = function ( options ) {
		var cfg = options.config;
		var strings = cfg.i18n || {};
		var selectionRange = null;
		var panel = null;
		var searchTimer;
		var searchSequence = 0;
		var button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'frontpen-btn frontpen-btn-ghost';
		button.textContent = text( 'link', 'Insert/edit link' );
		button.hidden = true;
		options.toolbar.appendChild( button );

		function text( key, fallback ) { return strings[ key ] || fallback; }
		function region( node ) {
			var element = node && ( node.nodeType === 1 ? node : node.parentElement );
			return element && element.closest( '[data-frontpen-editable="1"][contenteditable="true"]' );
		}
		function anchor( node ) {
			var element = node && ( node.nodeType === 1 ? node : node.parentElement );
			return element && element.closest( 'a' );
		}
		function remember() {
			if ( panel ) { return; }
			var selection = window.getSelection();
			selectionRange = null;
			if ( ! selection || ! selection.rangeCount ) { return; }
			var range = selection.getRangeAt( 0 );
			var el = region( range.startContainer );
			if ( el && el === region( range.endContainer ) ) { selectionRange = range.cloneRange(); }
		}
		function validUrl( value ) {
			if ( ! value || /[\s\\\u0000-\u001f\u007f]/.test( value ) ) { return false; }
			if ( ! /^(https?:|mailto:|tel:|\/|#|\?|\.\.?\/)/i.test( value ) ) { return false; }
			try {
				var url = new URL( value, window.location.href );
				return [ 'http:', 'https:', 'mailto:', 'tel:' ].indexOf( url.protocol ) !== -1 && ! url.username && ! url.password;
			} catch ( error ) { return false; }
		}
		function close( el, range ) {
			searchSequence++;
			clearTimeout( searchTimer );
			if ( panel ) { panel.remove(); panel = null; }
			if ( options.onClose ) { options.onClose(); }
			el.focus();
			if ( range && el.contains( range.commonAncestorContainer ) ) {
				var selection = window.getSelection();
				selection.removeAllRanges();
				selection.addRange( range );
			}
		}
		function open( explicitAnchor ) {
			if ( panel || ! options.canEdit() ) { return; }
			var range = selectionRange && selectionRange.cloneRange();
			var existing = explicitAnchor || ( range && anchor( range.startContainer ) );
			var el = explicitAnchor ? region( explicitAnchor ) : range && region( range.startContainer );
			if ( ! el || ( ! existing && ( ! range || range.collapsed ) ) ) {
				options.status( text( 'selectLinkText', 'Select the words to link, or click an existing link.' ) );
				return;
			}
			if ( existing && ! el.contains( existing ) ) { return; }
			if ( ! explicitAnchor && existing && anchor( range.endContainer ) !== existing ) {
				options.status( text( 'linkSelection', 'Select text within one region without crossing an existing link.' ) );
				return;
			}
			if ( existing ) {
				range = document.createRange();
				range.selectNodeContents( existing );
			} else if ( range.cloneContents().querySelector( 'a' ) ) {
				options.status( text( 'linkSelection', 'Select text within one region without crossing an existing link.' ) );
				return;
			}
			var baseline = el.innerHTML;
			panel = document.createElement( 'div' );
			panel.className = 'frontpen-link-overlay';
			var dialog = document.createElement( 'form' );
			dialog.className = 'frontpen-link-dialog';
			dialog.setAttribute( 'role', 'dialog' );
			dialog.setAttribute( 'aria-modal', 'true' );
			dialog.setAttribute( 'aria-labelledby', 'frontpen-link-title' );
			var heading = document.createElement( 'h2' );
			heading.id = 'frontpen-link-title';
			heading.textContent = text( 'link', 'Insert/edit link' );
			dialog.appendChild( heading );
			var description = document.createElement( 'p' );
			description.textContent = text( 'linkHelp', 'Use descriptive link text so readers know where the link leads.' );
			dialog.appendChild( description );

			function input( key, labelText, type ) {
				var label = document.createElement( 'label' );
				var field = document.createElement( 'input' );
				field.id = 'frontpen-' + key;
				field.type = type || 'text';
				if ( type === 'checkbox' ) {
					label.appendChild( field );
					label.appendChild( document.createTextNode( ' ' + labelText ) );
				} else {
					label.textContent = labelText;
					label.appendChild( field );
				}
				dialog.appendChild( label );
				return field;
			}
			var url = input( 'link-url', text( 'linkUrl', 'Link URL' ) );
			url.value = existing ? existing.getAttribute( 'href' ) || '' : '';
			url.required = true;
			url.autocomplete = 'off';
			url.spellcheck = false;
			var search = input( 'link-search', text( 'linkSearch', 'Or search published posts and pages' ), 'search' );
			search.autocomplete = 'off';
			var results = document.createElement( 'div' );
			results.className = 'frontpen-link-results';
			dialog.appendChild( results );
			var searchStatus = document.createElement( 'p' );
			searchStatus.setAttribute( 'role', 'status' );
			dialog.appendChild( searchStatus );
			var newTab = input( 'link-tab', text( 'linkNewTab', 'Open in a new tab' ), 'checkbox' );
			var sponsored = input( 'link-sponsored', text( 'linkSponsored', 'Sponsored or paid link' ), 'checkbox' );
			var nofollow = input( 'link-nofollow', text( 'linkNofollow', 'Mark as nofollow' ), 'checkbox' );
			var oldRel = existing ? ( existing.getAttribute( 'rel' ) || '' ).split( /\s+/ ) : [];
			newTab.checked = !! existing && existing.getAttribute( 'target' ) === '_blank';
			sponsored.checked = oldRel.indexOf( 'sponsored' ) !== -1;
			nofollow.checked = oldRel.indexOf( 'nofollow' ) !== -1;
			var error = document.createElement( 'p' );
			error.setAttribute( 'role', 'alert' );
			dialog.appendChild( error );
			var actions = document.createElement( 'div' );
			actions.className = 'frontpen-link-actions';
			function action( label, handler, submit ) {
				var control = document.createElement( 'button' );
				control.type = submit ? 'submit' : 'button';
				control.className = 'frontpen-btn ' + ( submit ? 'frontpen-btn-primary' : 'frontpen-btn-ghost' );
				control.textContent = label;
				if ( handler ) { control.addEventListener( 'click', handler ); }
				actions.appendChild( control );
				return control;
			}
			function unchanged() {
				if ( ! el.isConnected || el.innerHTML !== baseline || ! options.canEdit() ) {
					error.textContent = text( 'linkChanged', 'The text changed while this dialog was open. Cancel and select it again.' );
					return false;
				}
				return true;
			}
			function changed() {
				close( el );
				el.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			}
			action( text( 'applyLink', 'Apply link' ), null, true );
			if ( existing ) {
				action( text( 'removeLink', 'Remove link' ), function () {
					if ( ! unchanged() ) { return; }
					while ( existing.firstChild ) { existing.parentNode.insertBefore( existing.firstChild, existing ); }
					existing.remove();
					changed();
				} );
			}
			action( text( 'cancel', 'Cancel' ), function () { close( el, range ); } );
			dialog.appendChild( actions );
			dialog.addEventListener( 'submit', function ( event ) {
				event.preventDefault();
				if ( ! unchanged() ) { return; }
				var value = url.value.trim();
				if ( ! validUrl( value ) ) {
					error.textContent = text( 'invalidLink', 'Enter an http(s), mailto, tel, relative, or #anchor URL.' );
					url.focus();
					return;
				}
				var link = existing || document.createElement( 'a' );
				link.setAttribute( 'href', value );
				if ( newTab.checked ) { link.setAttribute( 'target', '_blank' ); } else { link.removeAttribute( 'target' ); }
				var rel = oldRel.filter( function ( token ) { return token && token !== 'sponsored' && token !== 'nofollow'; } );
				if ( sponsored.checked ) { rel.push( 'sponsored' ); }
				if ( nofollow.checked ) { rel.push( 'nofollow' ); }
				if ( newTab.checked && rel.indexOf( 'noopener' ) === -1 ) { rel.push( 'noopener' ); }
				if ( rel.length ) { link.setAttribute( 'rel', rel.join( ' ' ) ); } else { link.removeAttribute( 'rel' ); }
				if ( ! existing ) {
					link.appendChild( range.extractContents() );
					range.insertNode( link );
				}
				changed();
			} );
			search.addEventListener( 'input', function () {
				clearTimeout( searchTimer );
				var sequence = ++searchSequence;
				var term = search.value.trim();
				results.replaceChildren();
				searchStatus.textContent = '';
				if ( term.length < 2 ) { return; }
				searchStatus.textContent = text( 'searching', 'Searching…' );
				searchTimer = setTimeout( function () {
					window.wp.apiFetch( {
						path: '/wp/v2/search?type=post&subtype=post,page&per_page=6&search=' + encodeURIComponent( term )
					} ).then( function ( items ) {
						if ( ! panel || sequence !== searchSequence ) { return; }
						searchStatus.textContent = items.length ? text( 'chooseLink', 'Choose a page to use its URL.' ) : text( 'noLinkResults', 'No matching published posts or pages.' );
						items.forEach( function ( item ) {
							var result = document.createElement( 'button' );
							result.type = 'button';
							result.className = 'frontpen-link-result';
							result.textContent = item.title + ' — ' + item.url;
							result.addEventListener( 'click', function () { url.value = item.url; url.focus(); } );
							results.appendChild( result );
						} );
					} ).catch( function () {
						if ( panel && sequence === searchSequence ) { searchStatus.textContent = text( 'searchFailed', 'Search is unavailable. You can paste the URL above.' ); }
					} );
				}, 250 );
			} );
			dialog.addEventListener( 'keydown', function ( event ) {
				if ( event.key === 'Escape' ) { event.preventDefault(); close( el, range ); }
				if ( event.key !== 'Tab' ) { return; }
				var controls = Array.prototype.slice.call( dialog.querySelectorAll( 'input,button' ) );
				var first = controls[0], last = controls[ controls.length - 1 ];
				if ( event.shiftKey && document.activeElement === first ) { event.preventDefault(); last.focus(); }
				if ( ! event.shiftKey && document.activeElement === last ) { event.preventDefault(); first.focus(); }
			} );
			panel.appendChild( dialog );
			document.body.appendChild( panel );
			url.focus();
		}
		document.addEventListener( 'selectionchange', remember );
		button.addEventListener( 'mousedown', function ( event ) { event.preventDefault(); } );
		button.addEventListener( 'click', function () { open(); } );
		document.addEventListener( 'click', function ( event ) {
			var link = anchor( event.target );
			if ( ! link || ! region( link ) ) { return; }
			event.preventDefault();
			open( link );
		}, true );
		document.addEventListener( 'keydown', function ( event ) {
			if ( ! region( event.target ) || event.isComposing ) { return; }
			if ( ( event.ctrlKey || event.metaKey ) && event.key.toLowerCase() === 'k' ) {
				event.preventDefault();
				remember();
				open();
			}
		} );
		return {
			isOpen: function () { return !! panel; },
			update: function ( editing ) {
				button.hidden = ! editing;
				button.disabled = ! options.canEdit();
			}
		};
	};
} )();
