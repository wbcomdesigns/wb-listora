/**
 * Block editor: a listing needs a type before it can be saved.
 *
 * The server keeps a typeless listing as a draft, but the block editor does not
 * print admin_notices and still announces "Listing published.", so the owner
 * left believing it was live. While the Listing Type box reads "No type set"
 * saving is locked and a notice says why; choosing a type lifts both.
 *
 * The editor also draws only the meta boxes that were on the page when it loaded, so the field
 * groups of a type chosen on a new listing (or changed on an existing one) stay missing, and the
 * screen keeps reading "Add New", until it is reloaded. After a save that changed the type the
 * editor is reloaded once on the listing's edit screen.
 *
 * A listing published with a required field empty is kept as a draft by the server too. The editor is then
 * reloaded, and the notice on a draft names the fields.
 */
( function ( wp ) {
	const { __ } = wp.i18n;
	const NOTICE_ID = 'wb-listora-type-required';
	const SELECT = '#wb-listora-listing-type';

	function sync() {
		const select = document.querySelector( SELECT );
		if ( ! select ) {
			return;
		}
		const notices = wp.data.dispatch( 'core/notices' );
		const editor = wp.data.dispatch( 'core/editor' );
		if ( '' === select.value ) {
			editor.lockPostSaving( NOTICE_ID );
			notices.createWarningNotice( __( 'Choose a listing type in the Listing Type box to save or publish this listing.', 'wb-listora' ), { id: NOTICE_ID, isDismissible: false } );
		} else {
			editor.unlockPostSaving( NOTICE_ID );
			notices.removeNotice( NOTICE_ID );
		}
	}

	function reloadIfHeld( id ) {
		wp.apiFetch( { path: '/wp/v2/listings/' + id + '?context=edit&_fields=status' } ).then( function ( post ) {
			if ( 'publish' !== post.status ) {
				window.location.assign( 'post.php?post=' + id + '&action=edit' );
			}
		} ).catch( function () {} );
	}

	function reloadAfterTypeChange() {
		const initial = ( document.querySelector( SELECT ) || {} ).value;
		const isNew = document.body.classList.contains( 'post-new-php' );
		let wasSaving = false;
		let wasLive = false;

		wp.data.subscribe( function () {
			const editor = wp.data.select( 'core/editor' );
			const saving = editor.isSavingPost() && ! editor.isAutosavingPost();
			const select = document.querySelector( SELECT );

			if ( saving && ! wasSaving ) {
				wasLive = 'publish' === editor.getCurrentPostAttribute( 'status' );
			}
			if ( wasSaving && ! saving && ! editor.didPostSaveRequestFail() && ! wasLive && 'publish' === editor.getCurrentPostAttribute( 'status' ) ) {
				reloadIfHeld( editor.getCurrentPostId() );
			}
			if ( wasSaving && ! saving && ! editor.didPostSaveRequestFail() && select && select.value && ( isNew || select.value !== initial ) ) {
				window.location.assign( 'post.php?post=' + editor.getCurrentPostId() + '&action=edit' );
			}
			wasSaving = saving;
		} );
	}

	wp.domReady( function () {
		reloadAfterTypeChange();
		if ( window.wbListoraIncomplete ) {
			wp.data.dispatch( 'core/notices' ).createWarningNotice( window.wbListoraIncomplete, { id: 'wb-listora-incomplete' } );
		}
		document.addEventListener( 'change', function ( event ) {
			if ( event.target && event.target.matches && event.target.matches( SELECT ) ) {
				sync();
			}
		} );
		// Meta boxes render after the editor shell.
		[ 500, 2000 ].forEach( function ( delay ) {
			window.setTimeout( sync, delay );
		} );
	} );
}( window.wp ) );
