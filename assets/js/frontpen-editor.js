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
	var statusEl, toggleBtn, undoBtn, saveBtn;
	var finishing = false;
	var reverting = false;
	var hasSaved = false;
	var links = null;

	function refreshStatus() {
		if ( links ) { links.update( editing ); }
		var failed = dirtyEls.filter( function ( el ) { return el._frontpenError; } );
		if ( saveBtn ) {
			saveBtn.hidden = ! editing;
			saveBtn.disabled = finishing || reverting || ( ! dirtyEls.length && ! pending );
			undoBtn.disabled = reverting || finishing || pending > 0 || dirtyEls.length > 0 || ! hasSaved;
			toggleBtn.disabled = finishing || reverting;
			toggleBtn.setAttribute( 'aria-pressed', editing ? 'true' : 'false' );
		}
		if ( failed.length ) {
			setStatus( failed[0]._frontpenError, 'error' );
		} else if ( pending || reverting ) {
			setStatus( i18n.saving || 'Saving…' );
		} else if ( dirtyEls.length ) {
			setStatus( i18n.unsaved || 'You have unsaved changes.' );
		} else if ( hasSaved ) {
			setStatus( i18n.saved || 'Saved', 'ok' );
		}
	}

	function saveAll() {
		return Promise.all( dirtyEls.slice().map( saveElement ) ).then( function () {
			if ( pending ) { return saveQueue.then( saveAll ); }
			return dirtyEls.length === 0;
		} );
	}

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
			saveBtn = document.createElement( 'button' );
			saveBtn.type = 'button';
			saveBtn.className = 'frontpen-btn frontpen-btn-primary';
			saveBtn.textContent = i18n.save || 'Save changes';
			saveBtn.addEventListener( 'click', function () { saveAll(); } );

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
		if ( saveBtn ) { bar.appendChild( saveBtn ); }
		if ( undoBtn ) {
			bar.appendChild( undoBtn );
		}
		        if (hasEditableBlocks) {
            var review=document.createElement('button');
            review.className='frontpen-btn frontpen-btn-ghost';
            review.type='button';
            review.textContent=i18n.review;
            bar.appendChild(review);
            review.onclick=function(){
                var dialog=document.createElement('dialog');
                dialog.className='frontpen-review';
                dialog.setAttribute('aria-label',i18n.review);
                function field(tag,content){
                    var el=document.createElement(tag);
                    el.textContent=content;
                    dialog.appendChild(el);
                    return el;
                }
                var close=field('button',i18n.dismiss);
                close.onclick=function(){dialog.close();};
                dialog.onclose=function(){dialog.remove();review.focus();};
                var blocks=editableEls().filter(function(b){return b.getAttribute('data-frontpen-locked')!=='1';});
                var which=field('select','');
                which.setAttribute('aria-label',i18n.review);
                blocks.forEach(function(block,i){
                    which.add(new Option((i+1)+' · '+block.textContent.trim().slice(0,45),i));
                    if(!block._fpStart)block._fpStart={text:block.textContent};
                });
                field('h3',i18n.before);
                var before=field('p','');
                field('h3',i18n.current);
                var now=field('p','');
                var result=field('p','');
                result.setAttribute('role','status');
                var sequence=0;
                function activate(){
                    sequence++;
                    var el=blocks[which.selectedIndex];
                    before.textContent=el._fpStart.text;
                    now.textContent=el.textContent;
                    result.textContent='';
                }
                which.onchange=activate;
                activate();
                function action(mode,label){
                    var btn=field('button',label);
                    btn.onclick=function(){
                        var text=now.textContent.slice(0,4000);
                        if(mode==='check'){
                            text=Array.from(blocks[which.selectedIndex].querySelectorAll('a[href]')).filter(function(a){return a.origin===location.origin;}).map(function(a){return a.href;}).slice(0,20).join('\n');
                            if(!text || text.length>4000){result.textContent=i18n.noLinks;return;}
                        }
                        var request=++sequence;
                        result.textContent='…';
                        btn.disabled=true;
                        apiFetch({url:cfg.restUrl+'/review',method:'POST',data:{post_id:cfg.postId,mode:mode,text:text,language:language?language.value:''}}).then(function(r){
                            if(request===sequence)result.textContent=r.text;
                        }).catch(function(e){if(request===sequence)result.textContent=e.message||i18n.review;}).finally(function(){btn.disabled=false;});
                    };
                }
                action('check',i18n.checkLocal);
                if(cfg.hasAI){
                    field('p',i18n.aiNotice);
                    action('grammar',i18n.grammar);
                    action('links',i18n.suggest);
                    var language=field('input','');
                    language.setAttribute('aria-label',i18n.language);
                    language.value=document.documentElement.lang||'en';
                    language.maxLength=60;
                    action('translate',i18n.translate);
                }
                dialog.appendChild(result);
                document.body.appendChild(dialog);
                dialog.showModal();
            };
        }

        bar.appendChild( statusEl );
		document.body.appendChild( bar );
		if ( hasEditableBlocks && window.FrontpenLinks ) {
			links = window.FrontpenLinks( {
				config: cfg,
				toolbar: bar,
				canEdit: function () { return editing && ! pending && ! finishing && ! reverting; },
				status: setStatus,
				onClose: function () {
					if ( cfg.autosave ) {
						setTimeout( function () { dirtyEls.slice().forEach( saveElement ); }, 0 );
					}
				}
			} );
		}
		refreshStatus();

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
			if(!el._fpStart) el._fpStart={text:el.textContent};
            if ( typeof el._frontpenBaseline === 'undefined' ) { el._frontpenBaseline = el.innerHTML; }
			el._frontpenAttributes = {};
			[ 'role', 'aria-label', 'aria-multiline' ].forEach( function ( name ) {
				el._frontpenAttributes[ name ] = el.getAttribute( name );
			} );
			el.setAttribute( 'role', 'textbox' );
			el.setAttribute( 'aria-label', i18n.editableText || 'Editable text' );
			el.setAttribute( 'aria-multiline', 'true' );
			el.addEventListener( 'input', onInput );
			el.addEventListener( 'blur', onBlur, true );
			el.addEventListener( 'keydown', onKeydown );
			el.addEventListener( 'compositionstart', onCompositionStart );
			el.addEventListener( 'compositionend', onCompositionEnd );
		} );

		setStatus( ( i18n.regions || '%d text regions editable — click any text to edit.' ).replace( '%d', unlocked ) );
		refreshStatus();
	}

	function stopEditing() {
		if ( links && links.isOpen() ) { return; }
		if ( finishing || reverting ) { return; }
		finishing = true;
		refreshStatus();
		saveAll().then( function ( clean ) {
			finishing = false;
			if ( clean ) { leaveEditing(); }
			refreshStatus();
		} );
	}

	function leaveEditing() {
		editing = false;
		document.body.classList.remove( 'frontpen-editing' );
		toggleBtn.textContent = i18n.edit || 'Edit page';

		editableEls().forEach( function ( el ) {
			el.removeAttribute( 'contenteditable' );
			el.classList.remove( 'frontpen-live', 'frontpen-dirty', 'frontpen-saved' );
			el.removeEventListener( 'input', onInput );
			el.removeEventListener( 'blur', onBlur, true );
			el.removeEventListener( 'keydown', onKeydown );
			el.removeEventListener( 'compositionstart', onCompositionStart );
			el.removeEventListener( 'compositionend', onCompositionEnd );
			Object.keys( el._frontpenAttributes || {} ).forEach( function ( name ) {
				var value = el._frontpenAttributes[ name ];
				if ( value === null ) { el.removeAttribute( name ); } else { el.setAttribute( name, value ); }
			} );
		} );
		toggleBtn.focus();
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
		refreshStatus();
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

		if ( cfg.autosave && ! el._frontpenComposing ) {
			clearTimeout( el._frontpenTimer );
			el._frontpenTimer = setTimeout( function () {
				saveElement( el );
			}, cfg.autosaveDelay || 1500 );
		}
	}

	function onBlur( e ) {
		var el = e.currentTarget;
		clearTimeout( el._frontpenTimer );
		if ( cfg.autosave && ! el._frontpenComposing && dirtyEls.indexOf( el ) !== -1 ) {
			saveElement( el );
		}
	}

	function onKeydown( e ) {
		if ( e.isComposing || e.currentTarget._frontpenComposing ) { return; }
		// Enter must not create a new paragraph or list item outside the block;
		// Shift+Enter remains available for an inline <br>.
		if ( e.key === 'Enter' && ! e.shiftKey ) {
			e.preventDefault();
		}
		// Ctrl/Cmd+S saves immediately.
		if ( ( e.ctrlKey || e.metaKey ) && e.key.toLowerCase() === 's' ) {
			e.preventDefault();
			saveAll();
		}
		if ( e.key === 'Escape' ) {
			e.preventDefault();
			stopEditing();
			toggleBtn.focus();
		}
	}

	function onCompositionStart( e ) {
		e.currentTarget._frontpenComposing = true;
		clearTimeout( e.currentTarget._frontpenTimer );
	}

	function onCompositionEnd( e ) {
		e.currentTarget._frontpenComposing = false;
		onInput( e );
	}

	/* ------------------------------------------------------------------ */
	/* Persistence                                                         */
	/* ------------------------------------------------------------------ */

	function saveElement( el ) {
		clearTimeout( el._frontpenTimer );
		if ( links && links.isOpen() ) { return Promise.resolve(); }
		if ( reverting || el._frontpenComposing ) { return Promise.resolve(); }

		if ( el._frontpenQueued ) { return el._frontpenTask; }
		if ( dirtyEls.indexOf( el ) === -1 ) {
			return Promise.resolve();
		}

		var content = el.innerHTML;
		var original = el._frontpenBaseline;
		if ( content === original ) {
			el._frontpenError = null;
			clearDirty( el );
			refreshStatus();
			return Promise.resolve();
		}
		var saved = false;
		el._frontpenQueued = true;
		pending++;
		el._frontpenError = null;
		refreshStatus();

		var data = {
			post_id: cfg.postId,
			index: parseInt( el.getAttribute( 'data-frontpen-index' ), 10 ),
			block_name: el.getAttribute( 'data-frontpen-block' ),
			original: original,
			source_hash: el.getAttribute( 'data-frontpen-hash' ) || '',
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
			hasSaved = true;
			el._frontpenBaseline = storedContent;
			if ( response && response.source_hash ) { el.setAttribute( 'data-frontpen-hash', response.source_hash ); }

			// Do not mark newer keystrokes as saved with an older request.
			if ( el.innerHTML === content ) {
				if ( el.innerHTML !== storedContent ) { el.innerHTML = storedContent; }
				clearDirty( el );
				el.classList.add( 'frontpen-saved' );
			}
		} ).catch( function ( err ) {
			if ( err && ( err.code === 'frontpen_conflict' || err.code === 'frontpen_not_found' ) ) {
				el._frontpenError = i18n.conflict || 'Content changed — copy your edits before reloading.';
			} else {
				el._frontpenError = ( err && err.message ) || i18n.saveFailed || 'Save failed. Use Save changes to retry.';
			}
		} ).finally( function () {
			el._frontpenSaving = false;
			el._frontpenQueued = false;
			pending--;

			if ( saved && dirtyEls.indexOf( el ) !== -1 && el.innerHTML !== content ) {
				saveElement( el );
			}
			refreshStatus();
		} );

		// Keep later saves moving even when one request fails.
		saveQueue = task.catch( function () {} );
		el._frontpenTask = task;
		return task;
	}

	function undoLast() {
		if ( reverting || ! hasSaved ) { return; }
		if ( dirtyEls.length > 0 || pending > 0 ) {
			setStatus( i18n.unsaved || 'You have unsaved changes.', 'error' );
			return;
		}
		reverting = true;
		editableEls().forEach( function ( el ) {
			if ( el.getAttribute( 'contenteditable' ) === 'true' ) { el.setAttribute( 'contenteditable', 'false' ); }
		} );
		refreshStatus();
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
				hasSaved = false;
				setStatus( i18n.nothingToUndo || 'Nothing to undo yet.', 'error' );
			} else {
				setStatus( ( err && err.message ) || i18n.saveFailed || 'Save failed', 'error' );
			}
			reverting = false;
			if ( editing ) {
				editableEls().forEach( function ( el ) {
					if ( el.getAttribute( 'data-frontpen-locked' ) !== '1' ) { el.setAttribute( 'contenteditable', 'true' ); }
				} );
			}
			toggleBtn.disabled = false;
			undoBtn.disabled = ! hasSaved;
		} );
	}

	/* ------------------------------------------------------------------ */
	/* Dirty guard                                                         */
	/* ------------------------------------------------------------------ */

	function onBeforeUnload( e ) {
		if ( dirtyEls.length > 0 || pending > 0 || reverting ) {
			e.preventDefault();
			e.returnValue = i18n.unsaved || 'You have unsaved changes.';
			return e.returnValue;
		}
	}

	/* ------------------------------------------------------------------ */
	/* Init                                                                */
	/* ------------------------------------------------------------------ */

	function init() {
		var hasEditableBlocks = editableEls().some( function ( el ) { return el.getAttribute( 'data-frontpen-locked' ) !== '1'; } );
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
