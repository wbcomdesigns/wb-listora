/**
 * Every Leaflet map: plain wheel scrolls the page, Ctrl/Cmd + wheel zooms.
 *
 * A map that zooms on every wheel turn traps a visitor scrolling past it. Pro's
 * Google Maps use gestureHandling 'cooperative'; this gives Leaflet maps the same
 * rule. Registered once as a dependency of the `leaflet` handle
 * (Assets::enqueue_leaflet()), so the directory map, listing map, location
 * picker and the no-Interactivity fallback all behave alike.
 *
 * @package WBListora
 */
( function () {
	if ( typeof L === 'undefined' || ! L.Map ) {
		return;
	}

	var strings = window.listoraMapWheel || {};
	var isMac = /Mac|iPhone|iPad/.test( navigator.platform || navigator.userAgent || '' );

	L.Map.addInitHook( function () {
		var container = this.getContainer();
		var hint = null;
		var timer = 0;

		// Capture phase: runs before Leaflet's own wheel listener on the container.
		container.addEventListener(
			'wheel',
			function ( event ) {
				if ( event.ctrlKey || event.metaKey ) {
					if ( hint ) {
						hint.classList.remove( 'is-visible' );
					}
					return; // Leaflet zooms and prevents the browser's page zoom.
				}

				event.stopImmediatePropagation();
				event.stopPropagation();

				if ( ! hint ) {
					hint = document.createElement( 'div' );
					hint.className = 'listora-map-wheel-hint';
					hint.setAttribute( 'aria-hidden', 'true' );
					hint.textContent = isMac ? strings.mac || 'Use ⌘ + scroll to zoom the map' : strings.other || 'Use Ctrl + scroll to zoom the map';
					container.appendChild( hint );
				}
				hint.classList.add( 'is-visible' );
				clearTimeout( timer );
				timer = setTimeout( function () {
					hint.classList.remove( 'is-visible' );
				}, 1200 );
			},
			{ capture: true, passive: true }
		);
	} );
}() );
