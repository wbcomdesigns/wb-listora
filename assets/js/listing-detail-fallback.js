/**
 * Listing-Detail vanilla-JS fallback.
 *
 * Activates tab/gallery/share/favorite/modal-close behaviour when the
 * Interactivity API isn't available (custom templates, plugins disabling
 * IAPI, or pre-WP 6.5 environments). The IAPI store at
 * src/interactivity/store.js is the source of truth when present.
 *
 * Extracted from blocks/listing-detail/render.php inline <script> per
 * the no-inline-script rule. Logic is
 * verbatim — the only addition is the DOMContentLoaded guard so the
 * script behaves identically whether enqueued in <head> or footer.
 */
( function () {
	/*
	 * On a phone the tabs are one row that scrolls sideways. Mark which edges hide tabs so CSS
	 * can fade them; measured by position, so RTL needs nothing extra.
	 */
	function markTabEdges( strip ) {
		var tabs = strip.querySelectorAll( '.listora-detail__tab' );
		if ( ! tabs.length ) {
			return;
		}
		var box = strip.getBoundingClientRect();
		var first = tabs[ 0 ].getBoundingClientRect();
		var last = tabs[ tabs.length - 1 ].getBoundingClientRect();
		strip.classList.toggle( 'has-more-left', Math.min( first.left, last.left ) < box.left - 1 );
		strip.classList.toggle( 'has-more-right', Math.max( first.right, last.right ) > box.right + 1 );
	}

	// Scroll the tab row (only the row, never the page) so the active tab is in view.
	function revealTab( tab ) {
		var strip = tab.closest( '.listora-detail__tabs' );
		if ( ! strip || strip.scrollWidth <= strip.clientWidth ) {
			return;
		}
		var box = strip.getBoundingClientRect();
		var rect = tab.getBoundingClientRect();
		var reduce = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
		strip.scrollBy( { left: rect.left + rect.width / 2 - ( box.left + box.width / 2 ), behavior: reduce ? 'auto' : 'smooth' } );
	}

	function init() {
		var d = document.querySelector( '.listora-detail' );
		if ( ! d ) {
			return;
		}

		d.addEventListener( 'click', function ( e ) {
			var tab = e.target.closest( '.listora-detail__tab' );
			if ( tab ) {
				var tabId = ( tab.id || '' ).replace( 'tab-', '' );
				if ( ! tabId ) {
					return;
				}
				d.querySelectorAll( '.listora-detail__tab' ).forEach( function ( t ) {
					t.classList.remove( 'is-active' );
					t.setAttribute( 'aria-selected', 'false' );
				} );
				d.querySelectorAll( '.listora-detail__panel' ).forEach( function ( p ) {
					p.hidden = true;
				} );
				tab.classList.add( 'is-active' );
				tab.setAttribute( 'aria-selected', 'true' );
				revealTab( tab );
				var panel = d.querySelector( '#panel-' + tabId );
				if ( panel ) {
					panel.hidden = false;
				}
				if ( typeof history !== 'undefined' ) {
					history.replaceState( null, '', '#' + tabId );
				}
				return;
			}

			var thumb = e.target.closest( '.listora-detail__gallery-thumb' );
			if ( thumb ) {
				var img = d.querySelector( '.listora-detail__gallery-image' );
				// Prefer the large URL pre-emitted by the IAPI context; fall back
				// to the thumb's own src so non-standard thumbnail dimensions
				// don't trip up a regex that only knows "150x150" / "thumbnail".
				var fullSrc = '';
				var raw = thumb.getAttribute( 'data-wp-context' );
				if ( raw ) {
					try {
						var ctx = JSON.parse( raw );
						if ( ctx && ctx.imageSrc ) {
							fullSrc = ctx.imageSrc;
						}
					} catch ( _err ) {
						/* fall through */
					}
				}
				if ( ! fullSrc ) {
					var src = thumb.querySelector( 'img' );
					if ( src ) {
						fullSrc = src.getAttribute( 'data-full-src' ) || src.src;
					}
				}
				if ( img && fullSrc ) {
					img.src = fullSrc;
				}
				d.querySelectorAll( '.listora-detail__gallery-thumb' ).forEach( function ( t ) {
					t.classList.remove( 'is-active' );
				} );
				thumb.classList.add( 'is-active' );
				return;
			}

			// Share button.
			// Only when the Interactivity store has not already handled the click
			// (its action calls preventDefault()). Only one may call
			// navigator.share(); the second throws "An earlier share has not
			// yet completed" on every share.
			var shareBtn = e.defaultPrevented ? null : e.target.closest( '[data-wp-on--click="actions.shareDialog"]' );
			if ( shareBtn ) {
				var title = d.querySelector( '.listora-detail__title' );
				var shareData = {
					title: title ? title.textContent : document.title,
					url: location.href,
				};
				if ( navigator.share ) {
					// Dismissing the share sheet rejects; that is not an error.
					navigator.share( shareData ).catch( function () {} );
				} else if ( navigator.clipboard && navigator.clipboard.writeText ) {
					navigator.clipboard.writeText( location.href ).then( function () {
						if ( window.listoraToast ) {
							listoraToast(
								( window.listoraI18n && listoraI18n.linkCopied ) || 'Link copied!',
								{ type: 'success' }
							);
						}
					} );
				} else {
					var ta = document.createElement( 'textarea' );
					ta.value = location.href;
					ta.style.position = 'fixed';
					ta.style.opacity = '0';
					document.body.appendChild( ta );
					ta.select();
					document.execCommand( 'copy' );
					document.body.removeChild( ta );
					if ( window.listoraToast ) {
						listoraToast(
							( window.listoraI18n && listoraI18n.linkCopied ) || 'Link copied!',
							{ type: 'success' }
						);
					}
				}
				return;
			}

			// Favorite button.
			var favBtn = e.target.closest( '[data-wp-on--click="actions.toggleFavorite"]' );
			if ( favBtn ) {
				favBtn.classList.toggle( 'is-favorited' );
			}

			// Modal close (X button, backdrop, Cancel button) and Escape key.
			//
			// We deliberately do NOT remove the `is-open` class or set `modal.hidden`
			// in this fallback — those would only de-sync the IAPI store from the DOM.
			// The X / Cancel / backdrop elements all carry `data-wp-on--click="actions.closeModal"`,
			// so the Interactivity API itself flips `state.activeModal` to null and
			// drops the `is-open` class via the `data-wp-class--is-open` directive.
			// All this fallback needs to do is keep the body-level scroll-lock class
			// in sync, which IAPI doesn't manage. Never toggle `modal.hidden` here: it fights
			// IAPI's class directive and leaves the modal stuck closed on the second open.
		} );

		// ESC key — synthesise a click on the modal's close button so the IAPI
		// `closeModal` action runs. This routes through the same single source of
		// truth the X button uses, instead of mutating the DOM directly.
		document.addEventListener( 'keydown', function ( e ) {
			if ( e.key !== 'Escape' && e.keyCode !== 27 ) {
				return;
			}
			var openModal = d.querySelector( '.listora-detail__modal.is-open' );
			if ( ! openModal ) {
				return;
			}
			var closeBtn = openModal.querySelector( '.listora-detail__modal-close' );
			if ( closeBtn ) {
				closeBtn.click();
			}
			document.body.classList.remove( 'listora-modal-open' );
		} );

		// Sidebar Location map without the Interactivity API: Leaflet only.
		var mapEl = d.querySelector( '.listora-detail__map-embed--sidebar' );
		if ( mapEl && typeof L !== 'undefined' && ! mapEl._leafletMap ) {
			var mLat = parseFloat( mapEl.getAttribute( 'data-lat' ) );
			var mLng = parseFloat( mapEl.getAttribute( 'data-lng' ) );
			if ( mLat && mLng ) {
				var fbMap = L.map( mapEl ).setView( [ mLat, mLng ], parseInt( mapEl.getAttribute( 'data-zoom' ), 10 ) || 15 );
				var fbTiles = ( mapEl.getAttribute( 'data-tile-url' ) || '' ).trim();
				if ( fbTiles ) {
					L.tileLayer( fbTiles, { attribution: mapEl.getAttribute( 'data-tile-attribution' ) || '', maxZoom: 19 } ).addTo( fbMap );
				}
				L.marker( [ mLat, mLng ] ).addTo( fbMap );
				mapEl._leafletMap = fbMap;
			}
		}

		// Lightbox: open from the hero image / "View all photos", close from its button.
		var lightbox = d.querySelector( '.listora-detail__lightbox' );
		if ( lightbox && typeof lightbox.showModal === 'function' ) {
			d.addEventListener( 'click', function ( e ) {
				if ( e.target.closest( '.listora-detail__gallery-viewall, .listora-detail__gallery-image' ) ) {
					var hero = d.querySelector( '.listora-detail__gallery-image' );
					var lbImg = lightbox.querySelector( '.listora-detail__lightbox-img' );
					if ( hero && lbImg ) {
						lbImg.src = hero.src;
						lbImg.alt = hero.alt;
					}
					if ( ! lightbox.open ) {
						lightbox.showModal();
					}
				} else if ( e.target.closest( '.listora-detail__lightbox-close' ) || e.target === lightbox ) {
					lightbox.close();
				}
			} );
		}

		// Script owns panel visibility from here. The CSS :target reveal for
		// no-JS deep links stops applying, so a stale :target can no longer
		// force the Reviews panel open under another tab.
		// Set first, so nothing below can leave it unset.
		d.classList.add( 'is-tabs-ready' );

		var strip = d.querySelector( '.listora-detail__tabs' );
		if ( strip ) {
			var mark = function () {
				markTabEdges( strip );
			};
			strip.addEventListener( 'scroll', mark, { passive: true } );
			window.addEventListener( 'resize', mark, { passive: true } );
			mark();
		}

		// Open the tab the URL points into: a tab id (#reviews), or any element
		// inside a panel (#review-123, #oldest-unanswered from the reminder
		// email), which must open the panel too, not rely on CSS alone. By id, not
		// selector: a hash such as #a.b or #x:y is not a valid selector and
		// querySelector threw, aborting the rest of this init.
		var hash = '';
		try {
			hash = decodeURIComponent( location.hash.slice( 1 ) );
		} catch ( _err ) {
			hash = '';
		}
		if ( hash ) {
			var t = document.getElementById( 'tab-' + hash );
			if ( ! t || ! d.contains( t ) ) {
				var target = document.getElementById( hash );
				var owner = target ? target.closest( '.listora-detail__panel' ) : null;
				t = owner ? document.getElementById( 'tab-' + owner.id.replace( 'panel-', '' ) ) : null;
			}
			if ( t && d.contains( t ) ) {
				t.click();
			}
		}
	}

	// "Contact owner" centres the form: themes' sticky headers differ in height, so a fixed
	// offset leaves its first fields underneath. Without script the plain anchor still works.
	document.addEventListener( 'click', function ( event ) {
		var jump = event.target.closest && event.target.closest( '.listora-detail__contact-jump' );
		var box = jump && document.getElementById( 'listora-contact' );
		if ( ! box ) {
			return;
		}
		event.preventDefault();
		box.scrollIntoView( { behavior: 'smooth', block: box.offsetHeight < window.innerHeight * 0.8 ? 'center' : 'start' } );
		var empty = Array.prototype.filter.call( box.querySelectorAll( 'input[required], textarea[required]' ), function ( field ) {
			return ! field.value;
		} )[ 0 ];
		if ( empty ) {
			empty.focus( { preventScroll: true } );
		}
	} );

	// The "More" menu closes once something is chosen, on a click elsewhere and on Escape.
	document.addEventListener( 'click', function ( event ) {
		document.querySelectorAll( '.listora-detail__more[open]' ).forEach( function ( menu ) {
			if ( ! menu.querySelector( 'summary' ).contains( event.target ) ) {
				menu.open = false;
			}
		} );
	} );
	document.addEventListener( 'keydown', function ( event ) {
		if ( 'Escape' !== event.key ) {
			return;
		}
		document.querySelectorAll( '.listora-detail__more[open]' ).forEach( function ( menu ) {
			menu.open = false;
			menu.querySelector( 'summary' ).focus();
		} );
	} );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
