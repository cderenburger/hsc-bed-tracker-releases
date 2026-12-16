/**
 * HSC Bed Tracker: small enhancements. Every screen also works without this file.
 * - +/- buttons beside count boxes on "Update today".
 * - Bed board auto-refresh, with a pause button (WCAG 2.2.2).
 * - Each form is sent once, so a double-click can't add a household twice.
 */
( function () {
	'use strict';

	// Send each form once. A second click while the page is loading would add the same
	// household twice (the server refuses that too, but this avoids the confusing error).
	document.addEventListener( 'submit', function ( e ) {
		var form = e.target;
		if ( e.defaultPrevented || ! form.closest || ! form.closest( '.hsc-app' ) || 'post' !== ( form.getAttribute( 'method' ) || '' ).toLowerCase() ) {
			return;
		}
		if ( form.hasAttribute( 'data-hsc-sent' ) ) {
			e.preventDefault();
			return;
		}
		form.setAttribute( 'data-hsc-sent', '' );
		form.setAttribute( 'aria-busy', 'true' );
	} );
	// Coming back with the browser's Back button: let the form be sent again.
	window.addEventListener( 'pageshow', function () {
		document.querySelectorAll( 'form[data-hsc-sent]' ).forEach( function ( f ) {
			f.removeAttribute( 'data-hsc-sent' );
			f.removeAttribute( 'aria-busy' );
		} );
	} );

	// Update today, flexible rooms: show "spots still open" only for a shared room, and
	// "who can it take" only for an empty room. Without this script both are shown.
	document.querySelectorAll( '[data-hsc-room]' ).forEach( function ( room ) {
		function sync() {
			var on = room.querySelector( 'input[type=radio]:checked' );
			var state = on ? on.value : '';
			room.querySelectorAll( '[data-show]' ).forEach( function ( el ) {
				el.hidden = el.getAttribute( 'data-show' ) !== state;
			} );
		}
		room.addEventListener( 'change', sync );
		sync();
	} );

	// Beds and rooms: show "people one room fits" only for rooms, and the rooms list only for
	// flexible rooms. Without this script both are shown, with labels that say when they apply.
	document.querySelectorAll( '[data-hsc-unit-form]' ).forEach( function ( form ) {
		function sync() {
			var on = form.querySelector( 'input[name=unit]:checked' );
			var unit = on ? on.value : 'bed';
			form.querySelectorAll( '[data-unit]' ).forEach( function ( el ) {
				el.hidden = el.getAttribute( 'data-unit' ) !== unit;
			} );
		}
		form.addEventListener( 'change', sync );
		sync();
	} );

	// Steppers.
	document.querySelectorAll( '.hsc-stepper__btn' ).forEach( function ( btn ) {
		btn.hidden = false;
		btn.addEventListener( 'click', function () {
			var input = document.getElementById( btn.getAttribute( 'data-target' ) );
			if ( ! input ) {
				return;
			}
			var value = parseInt( input.value, 10 );
			if ( isNaN( value ) ) {
				value = 0;
			}
			value = Math.max( 0, Math.min( 999, value + parseInt( btn.getAttribute( 'data-step' ), 10 ) ) );
			input.value = value;
			input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
	} );

	// After a form post the page jumps to the card that was changed, but the notice is printed at
	// the top. Move it into that card (under its heading), so the result shows where the person
	// was looking, then focus it so screen reader users hear it.
	var notice = document.getElementById( 'hsc-notice' );
	if ( notice ) {
		var target = null;
		try {
			target = window.location.hash ? document.querySelector( window.location.hash ) : null;
		} catch ( err ) {
			target = null;
		}
		if ( target && target !== notice && ! target.contains( notice ) ) {
			var heading = target.querySelector( 'h2, h3, h4' );
			if ( heading && heading.parentNode === target ) {
				heading.insertAdjacentElement( 'afterend', notice );
			} else {
				target.insertBefore( notice, target.firstChild );
			}
			notice.classList.add( 'hsc-notice--in-card' );
		}
		notice.focus( { preventScroll: true } );
		notice.scrollIntoView( { block: 'center' } );
	}

	// Hold form: tick the bed types that fit the household's needs, and warn when a ticked type
	// (or the bed being held) doesn't fit. Navigators can't submit a conflict; the server refuses
	// it too. A pet only ever gives a reminder.
	var fitForm = document.querySelector( 'form[data-hsc-fit]' );
	var fitBox = document.getElementById( 'hsc-fit-warning' );
	if ( fitForm && fitBox ) {
		var fit = JSON.parse( fitForm.getAttribute( 'data-hsc-fit' ) );
		var fmt = function ( s, a, b, c ) {
			return s.replace( '%1$s', a ).replace( '%2$s', b ).replace( '%2$d', b ).replace( '%3$s', c ).replace( '%s', a );
		};
		var boxes = fitForm.querySelectorAll( 'input[name="accepted[]"]' );
		var touched = {};
		// The "kept for ADA" (or other kept need) warning on the bed being held waits until the
		// user tries to hold: the needs help already states the rule, so don't repeat it on load.
		var tried = false;
		// Ticks carried over from a hold that couldn't be placed: leave them as the user set them.
		Array.prototype.forEach.call( boxes, function ( box ) {
			if ( box.getAttribute( 'data-keep' ) ) {
				touched[ box.value ] = true;
			}
		} );
		var needsNow = function () {
			return Array.prototype.map.call( fitForm.querySelectorAll( 'input[name="needs[]"]:checked' ), function ( el ) {
				return el.value;
			} );
		};
		var labelsOf = function ( keys ) {
			return keys.map( function ( n ) {
				return fit.labels[ n ];
			} ).join( '”, “' );
		};
		var unmetFor = function ( bed, needs ) {
			return needs.filter( function ( n ) {
				return ( fit.unmet[ bed ] || [] ).indexOf( n ) !== -1;
			} );
		};
		var keptFor = function ( bed, needs ) {
			return ( fit.reserved[ bed ] || [] ).filter( function ( n ) {
				return needs.indexOf( n ) === -1;
			} );
		};
		// Problems with one bed type: { text, block } or null.
		var problem = function ( bed, isHold, needs ) {
			var kept = keptFor( bed, needs );
			if ( kept.length && ( tried || ! isHold ) ) {
				if ( fit.block ) {
					return { text: fmt( fit.i18n.reservedNav, fit.titles[ bed ], labelsOf( kept ) ), block: true };
				}
				var waiting = [];
				kept.forEach( function ( n ) {
					( fit.waiting[ n ] || [] ).forEach( function ( id ) {
						if ( waiting.indexOf( id ) === -1 ) {
							waiting.push( id );
						}
					} );
				} );
				if ( isHold && waiting.length ) {
					return { text: fmt( fit.i18n.reservedShelter, fit.titles[ bed ], labelsOf( kept ), waiting.join( ', ' ) ), block: true };
				}
			}
			var unmet = unmetFor( bed, needs );
			if ( ! unmet.length ) {
				return null;
			}
			var text = fmt( fit.i18n.conflict, labelsOf( unmet ), fit.titles[ bed ] );
			if ( isHold ) {
				var fits = Object.keys( fit.unmet ).filter( function ( g ) {
					return g !== bed && fit.open[ g ] > 0 && ! unmetFor( g, needs ).length && ! keptFor( g, needs ).length;
				} ).map( function ( g ) {
					return fmt( fit.i18n.open, fit.titles[ g ], fit.open[ g ] );
				} );
				if ( fits.length ) {
					text += ' ' + fmt( fit.i18n.fits, fits.join( ', ' ) );
				}
			}
			return { text: text + ' ' + ( fit.block ? fit.i18n.block : fit.i18n.allow ), block: fit.block };
		};
		// Re-tick the bed types the user hasn't changed by hand, and label the ones that don't fit.
		var prefill = function () {
			var needs = needsNow();
			Array.prototype.forEach.call( boxes, function ( box ) {
				var bed = box.value;
				var bad = unmetFor( bed, needs ).length > 0;
				var kept = keptFor( bed, needs ).length > 0;
				if ( box.getAttribute( 'data-held' ) ) {
					box.checked = true;
				} else if ( ! touched[ bed ] ) {
					box.checked = ! bad && ! kept;
				}
				var note = fitForm.querySelector( '.hsc-accepted-note[data-group="' + bed + '"]' );
				if ( note ) {
					note.textContent = bad ? fit.i18n.noteUnmet : ( kept && ! box.getAttribute( 'data-held' ) ? fit.i18n.noteKept : '' );
				}
			} );
		};
		// Flexible rooms: does the household (family or single adult) fit any open space? If not,
		// say so before submit and turn the button into "Add to referral list".
		var held = fitForm.querySelector( 'input[name="bed_group_id"]' );
		var submitBtn = fitForm.querySelector( '[data-hsc-submit]' );
		var num = function ( name ) {
			var el = fitForm.querySelector( 'input[name="' + name + '"]' );
			return el ? parseInt( el.value, 10 ) || 0 : 0;
		};
		var flexCheck = function ( needs ) {
			if ( ! fit.flex || ! held ) {
				return null;
			}
			var whole = num( 'children' ) > 0 || num( 'adults' ) > 1 || needs.indexOf( 'couple' ) !== -1;
			var ada = needs.indexOf( 'accessible' ) !== -1;
			var open = whole ? fit.flex.family + ( ada ? fit.flex.adaFamily : 0 ) : fit.flex.single + ( ada ? fit.flex.adaSingle : 0 );
			var bed = String( fit.flex.bed );
			if ( fit.sameDay ) {
				// A same-day placement takes this bed or nothing: it never becomes a list entry.
				if ( open > 0 ) {
					return 'ada' === fit.flex.kind && ! ada ? fit.i18n.adaRoomOther : null;
				}
				return { text: fmt( whole ? fit.i18n.noFamilyToday : fit.i18n.noSingleToday, fit.titles[ bed ] ), block: true };
			}
			held.value = open > 0 ? bed : '0';
			if ( submitBtn ) {
				submitBtn.textContent = open > 0 ? fit.i18n.holdBtn : fit.i18n.listBtn;
			}
			if ( open > 0 ) {
				return 'ada' === fit.flex.kind && ! ada ? fit.i18n.adaRoomOther : null;
			}
			return fmt( whole ? fit.i18n.noFamily : fit.i18n.noSingle, fit.titles[ bed ] );
		};
		var petBox = document.getElementById( 'hsc-pet-reminder' );
		var check = function () {
			var needs = needsNow();
			var flexMsg = flexCheck( needs );
			var heldBed = held && parseInt( held.value, 10 ) ? held.value : '';
			var out = [];
			var block = false;
			var add = function ( p ) {
				if ( p ) {
					out.push( p.text );
					block = block || p.block;
				}
			};
			if ( heldBed ) {
				add( problem( heldBed, true, needs ) );
			}
			var ticked = 0;
			Array.prototype.forEach.call( boxes, function ( box ) {
				if ( box.checked ) {
					++ticked;
					if ( box.value !== heldBed ) {
						add( problem( box.value, false, needs ) );
					}
				}
			} );
			if ( boxes.length && ! ticked && ! heldBed ) {
				out.push( fit.i18n.noneTicked );
				block = true;
			}
			// Reminder only: never blocks, and shown apart from problems in amber.
			if ( petBox ) {
				var pet = ! fit.petsOk && needs.indexOf( 'pet' ) !== -1;
				petBox.textContent = pet ? fit.i18n.pet : '';
				petBox.className = pet ? 'hsc-pet-reminder hsc-callout hsc-callout--pet' : 'hsc-pet-reminder';
			}
			var c = out.length ? { text: out.join( ' ' ), block: block } : null;
			if ( flexMsg && 'object' === typeof flexMsg ) {
				c = { text: flexMsg.text + ( c ? ' ' + c.text : '' ), block: true };
			} else if ( flexMsg ) {
				c = { text: flexMsg + ( c ? ' ' + c.text : '' ), block: c ? c.block : false, note: ! c };
			}
			return c;
		};
		var showFit = function () {
			var c = check();
			fitBox.textContent = c ? c.text : '';
			fitBox.className = c ? 'hsc-fit-warning hsc-callout' + ( c.note ? ' hsc-callout--note' : '' ) : 'hsc-fit-warning';
			return c;
		};
		fitBox.setAttribute( 'tabindex', '-1' );
		fitForm.addEventListener( 'change', function ( e ) {
			if ( e.target && 'accepted[]' === e.target.name ) {
				if ( e.target.getAttribute( 'data-held' ) ) {
					e.target.checked = true; // The bed being held is always included.
				}
				touched[ e.target.value ] = true;
			} else if ( e.target && 'needs[]' === e.target.name ) {
				prefill();
			}
			showFit();
		} );
		fitForm.addEventListener( 'input', function ( e ) {
			if ( e.target && ( 'adults' === e.target.name || 'children' === e.target.name ) ) {
				showFit();
			}
		} );
		fitForm.addEventListener( 'submit', function ( e ) {
			tried = true;
			var c = showFit();
			if ( c && c.block ) {
				e.preventDefault();
				fitBox.focus();
			}
		} );
		prefill();
		showFit();
	}

	// Bed board auto-refresh.
	var board = document.querySelector( '[data-hsc-board]' );
	if ( ! board || ! window.hscBT || ! window.fetch ) {
		return;
	}
	var cfg = window.hscBT;
	var toggle = document.querySelector( '.hsc-refresh__toggle' );
	var status = document.querySelector( '.hsc-refresh__status' );
	var paused = false;
	var lastSummary = summaryText();

	function summaryText() {
		var s = board.querySelector( '.hsc-board__summary' );
		return s ? s.textContent : '';
	}

	function setStatus( text ) {
		if ( status ) {
			status.textContent = text;
		}
	}

	if ( toggle ) {
		toggle.hidden = false;
		toggle.addEventListener( 'click', function () {
			paused = ! paused;
			toggle.setAttribute( 'aria-pressed', paused ? 'true' : 'false' );
			toggle.textContent = paused ? cfg.i18n.resume : cfg.i18n.pause;
		} );
	}

	function refresh() {
		if ( paused || document.hidden ) {
			return;
		}
		// Don't replace content under the user's keyboard focus.
		if ( board.contains( document.activeElement ) && document.activeElement !== document.body ) {
			return;
		}
		var url = cfg.rest + ( cfg.rest.indexOf( '?' ) === -1 ? '?' : '&' ) + window.location.search.replace( /^\?/, '' );
		fetch( url, { credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce } } )
			.then( function ( r ) {
				if ( ! r.ok ) {
					throw new Error( r.status );
				}
				return r.json();
			} )
			.then( function ( data ) {
				board.innerHTML = data.html;
				var now = summaryText();
				// Only announce when the numbers changed, to keep screen readers quiet otherwise.
				if ( now !== lastSummary ) {
					setStatus( now + ' ' + cfg.i18n.updated.replace( '%s', data.updated ) );
					lastSummary = now;
				} else if ( status ) {
					status.setAttribute( 'aria-live', 'off' );
					setStatus( cfg.i18n.updated.replace( '%s', data.updated ) );
					status.setAttribute( 'aria-live', 'polite' );
				}
			} )
			.catch( function () {
				setStatus( cfg.i18n.failed );
			} );
	}

	window.setInterval( refresh, Math.max( 30, cfg.refresh || 60 ) * 1000 );
}() );
