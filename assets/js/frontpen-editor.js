/**
 * Frontpen — front-end controller.
 *
 * No build step: plain ES5-ish JS that leans on wp.apiFetch for auth.
 * Turns annotated blocks into inline-editable regions, autosaves through the
 * REST API, guards against navigating away with unsaved work, and offers a
 * one-click undo of the last save.
 */
( function () {
	'use strict';

	if ( typeof window.FRONTPEN_CONFIG === 'undefined' || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}

	var cfg = window.FRONTPEN_CONFIG;
	var apiFetch = window.wp.apiFetch;
	var i18n = cfg.i18n || {};

	// Send the REST nonce with every request.
	apiFetch.use( apiFetch.createNonceMiddleware( cfg.nonce ) );

	var editing = false;
	var pending = 0; // in-flight saves
	var dirtyEls = []; // elements with unsaved edits
	var editableCache = null;
	var saveQueue = Promise.resolve();
	var statusEl, toggleBtn, undoBtn;

	/* ------------------------------------------------------------------ */
	/* Toolbar                                                             */
	/* ------------------------------------------------------------------ */

	function buildToolbar( hasEditableBlocks ) {
		var bar = document.createElement( 'div' );
		bar.id = 'frontpen-toolbar';
		bar.className = 'frontpen-toolbar';
		bar.setAttribute( 'role', 'toolbar' );
		bar.setAttribute( 'aria-label', 'Frontpen' );

		if ( hasEditableBlocks ) {
			toggleBtn = document.createElement( 'button' );
			toggleBtn.type = 'button';
			toggleBtn.className = 'frontpen-btn frontpen-btn-primary';
			toggleBtn.textContent = i18n.edit || 'Edit page';
			toggleBtn.addEventListener( 'click', toggleEditing );

			undoBtn = document.createElement( 'button' );
			undoBtn.type = 'button';
			undoBtn.className = 'frontpen-btn frontpen-btn-ghost';
			undoBtn.textContent = i18n.undo || 'Undo last save';
			undoBtn.addEventListener( 'click', undoLast );
		} else {
			toggleBtn = document.createElement( 'a' );
			toggleBtn.className = 'frontpen-btn frontpen-btn-primary';
			toggleBtn.href = cfg.editUrl || '#';
			toggleBtn.textContent = i18n.openEditor || 'Open editor';
		}

		statusEl = document.createElement( 'span' );
		statusEl.className = 'frontpen-status';
		statusEl.setAttribute( 'aria-live', 'polite' );

		bar.appendChild( toggleBtn );
		if ( undoBtn ) {
			bar.appendChild( undoBtn );
		}
		bar.appendChild( statusEl );
		document.body.appendChild( bar );

		if ( ! hasEditableBlocks ) {
			setStatus( i18n.noBlocks || 'No inline-editable text blocks were found on this page.' );
		}
	}

	function setStatus( text, kind ) {
		if ( ! statusEl ) {
			return;
		}
		statusEl.textContent = text || '';
		statusEl.className = 'frontpen-status' + ( kind ? ' is-' + kind : '' );
	}

	/* ------------------------------------------------------------------ */
	/* Edit mode                                                           */
	/* ------------------------------------------------------------------ */

	function editableEls() {
		if ( null === editableCache ) {
			editableCache = Array.prototype.slice.call(
				document.querySelectorAll( '[data-frontpen-editable="1"]' )
			);
		}
		return editableCache;
	}

	function toggleEditing() {
		editing ? stopEditing() : startEditing();
	}

	function startEditing() {
		editing = true;
		document.body.classList.add( 'frontpen-editing' );
		toggleBtn.textContent = i18n.done || 'Done';

		var unlocked = 0;
		editableEls().forEach( function ( el ) {
			if ( el.getAttribute( 'data-frontpen-locked' ) !== '1' ) {
				unlocked++;
			}
		} );

		editableEls().forEach( function ( el ) {
			if ( el.getAttribute( 'data-frontpen-locked' ) === '1' ) {
				el.classList.add( 'frontpen-locked' );
				el.setAttribute( 'title', i18n.locked || 'Locked' );
				return;
			}
			el.setAttribute( 'contenteditable', 'true' );
			el.setAttribute( 'spellcheck', 'true' );
			el.classList.add( 'frontpen-live' );
			el._frontpenBaseline = el.innerHTML;
			el.addEventListener( 'input', onInput );
			el.addEventListener( 'blur', onBlur, true );
			el.addEventListener( 'keydown', onKeydown );
		} );

		setStatus( ( i18n.regions || '%d text regions editable — click any text to edit.' ).replace( '%d', unlocked ) );
	}

	function stopEditing() {
		// Flush anything still dirty before leaving edit mode.
		dirtyEls.slice().forEach( saveElement );

		editing = false;
		document.body.classList.remove( 'frontpen-editing' );
		toggleBtn.textContent = i18n.edit || 'Edit page';

		editableEls().forEach( function ( el ) {
			el.removeAttribute( 'contenteditable' );
			el.classList.remove( 'frontpen-live', 'frontpen-dirty', 'frontpen-saved' );
			el.removeEventListener( 'input', onInput );
			el.removeEventListener( 'blur', onBlur, true );
			el.removeEventListener( 'keydown', onKeydown );
		} );
	}

	/* ------------------------------------------------------------------ */
	/* Editing events                                                      */
	/* ------------------------------------------------------------------ */

	function markDirty( el ) {
		if ( dirtyEls.indexOf( el ) === -1 ) {
			dirtyEls.push( el );
		}
		el.classList.add( 'frontpen-dirty' );
		el.classList.remove( 'frontpen-saved' );
	}

	function clearDirty( el ) {
		var i = dirtyEls.indexOf( el );
		if ( i !== -1 ) {
			dirtyEls.splice( i, 1 );
		}
		el.classList.remove( 'frontpen-dirty' );
	}

	function onInput( e ) {
		var el = e.currentTarget;
		markDirty( el );

		if ( cfg.autosave ) {
			clearTimeout( el._frontpenTimer );
			el._frontpenTimer = setTimeout( function () {
				saveElement( el );
			}, cfg.autosaveDelay || 1500 );
		}
	}

	function onBlur( e ) {
		var el = e.currentTarget;
		clearTimeout( el._frontpenTimer );
		if ( dirtyEls.indexOf( el ) !== -1 ) {
			saveElement( el );
		}
	}

	function onKeydown( e ) {
		// Enter must not create a new paragraph or list item outside the block;
		// Shift+Enter remains available for an inline <br>.
		if ( e.key === 'Enter' && ! e.shiftKey ) {
			e.preventDefault();
		}
		// Ctrl/Cmd+S saves immediately.
		if ( ( e.ctrlKey || e.metaKey ) && e.key.toLowerCase() === 's' ) {
			e.preventDefault();
			saveElement( e.currentTarget );
		}
		if ( e.key === 'Escape' ) {
			e.preventDefault();
			stopEditing();
			toggleBtn.focus();
		}
	}

	/* ------------------------------------------------------------------ */
	/* Persistence                                                         */
	/* ------------------------------------------------------------------ */

	function saveElement( el ) {
		clearTimeout( el._frontpenTimer );

		if ( dirtyEls.indexOf( el ) === -1 || el._frontpenQueued ) {
			return Promise.resolve();
		}

		var content = el.innerHTML;
		var original = el._frontpenBaseline;
		var saved = false;
		el._frontpenQueued = true;
		pending++;
		setStatus( i18n.saving || 'Saving…' );

		var data = {
			post_id: cfg.postId,
			index: parseInt( el.getAttribute( 'data-frontpen-index' ), 10 ),
			block_name: el.getAttribute( 'data-frontpen-block' ),
			original: original,
			content: content
		};

		// Classic (non-block) elements are addressed by tag + source position.
		if ( el.getAttribute( 'data-frontpen-mode' ) === 'classic' ) {
			data.mode = 'classic';
			data.tag = el.getAttribute( 'data-frontpen-tag' );
			data.source = parseInt( el.getAttribute( 'data-frontpen-source' ), 10 );
		}

		// Serialising writes avoids two block saves racing to update the same post.
		var request = function () {
			el._frontpenSaving = true;
			return apiFetch( {
				url: cfg.restUrl + '/save',
				method: 'POST',
				data: data
			} );
		};

		var task = saveQueue.then( request, request ).then( function ( response ) {
			var storedContent = response && typeof response.content === 'string' ? response.content : content;
			saved = true;
			el._frontpenBaseline = storedContent;

			// Do not mark newer keystrokes as saved with an older request.
			if ( el.innerHTML === content ) {
				el.innerHTML = storedContent;
				clearDirty( el );
				el.classList.add( 'frontpen-saved' );
			}
			setStatus( i18n.saved || 'Saved', 'ok' );
		} ).catch( function ( err ) {
			if ( err && ( err.code === 'frontpen_conflict' || err.code === 'frontpen_not_found' ) ) {
				setStatus( i18n.conflict || 'Content changed — please reload.', 'error' );
			} else {
				setStatus( ( err && err.message ) || i18n.saveFailed || 'Save failed', 'error' );
			}
		} ).finally( function () {
			el._frontpenSaving = false;
			el._frontpenQueued = false;
			pending--;

			if ( saved && dirtyEls.indexOf( el ) !== -1 && el.innerHTML !== content ) {
				saveElement( el );
			}
		} );

		// Keep later saves moving even when one request fails.
		saveQueue = task.catch( function () {} );
		return task;
	}

	function undoLast() {
		if ( dirtyEls.length > 0 || pending > 0 ) {
			setStatus( i18n.unsaved || 'You have unsaved changes.', 'error' );
			return;
		}
		setStatus( i18n.saving || 'Saving…' );
		apiFetch( {
			url: cfg.restUrl + '/revert',
			method: 'POST',
			data: { post_id: cfg.postId }
		} ).then( function () {
			setStatus( i18n.revertOk || 'Reverted. Reloading…', 'ok' );
			window.removeEventListener( 'beforeunload', onBeforeUnload );
			window.location.reload();
		} ).catch( function ( err ) {
			if ( err && err.code === 'frontpen_no_revision' ) {
				setStatus( i18n.nothingToUndo || 'Nothing to undo yet.', 'error' );
			} else {
				setStatus( ( err && err.message ) || i18n.saveFailed || 'Save failed', 'error' );
			}
		} );
	}

	/* ------------------------------------------------------------------ */
	/* Dirty guard                                                         */
	/* ------------------------------------------------------------------ */

	function onBeforeUnload( e ) {
		if ( dirtyEls.length > 0 || pending > 0 ) {
			e.preventDefault();
			e.returnValue = i18n.unsaved || 'You have unsaved changes.';
			return e.returnValue;
		}
	}

	/* ------------------------------------------------------------------ */
	/* Init                                                                */
	/* ------------------------------------------------------------------ */

	function init() {
		var hasEditableBlocks = editableEls().length > 0;
		if ( ! hasEditableBlocks && ! cfg.showFallback ) {
			return;
		}
		buildToolbar( hasEditableBlocks );
		if ( hasEditableBlocks ) {
			window.addEventListener( 'beforeunload', onBeforeUnload );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
