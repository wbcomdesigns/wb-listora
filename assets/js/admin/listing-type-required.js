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
 * Publishing needs the fields the type requires. They sit in meta boxes, which the editor sends only after
 * it has published, so here they go first. When the server then refuses, the listing is saved without
 * publishing and the editor is reloaded, where a notice names the fields.
 */
( function ( wp ) {
	const { __ } = wp.i18n;
	const NOTICE_ID = 'wb-listora-type-required';
	const INCOMPLETE_ID = 'wb-listora-incomplete';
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

	let held = false;

	function fieldsBeforePublish( options, next ) {
		const data = options.data || {};
		const status = wp.data.select( 'core/editor' ).getCurrentPostAttribute( 'status' );
		if ( ! /^\/wp\/v2\/listings\/\d+/.test( options.path || '' ) || ! [ 'publish', 'future' ].includes( data.status ) || ! [ 'auto-draft', 'draft', 'pending' ].includes( status ) ) {
			return next( options );
		}
		wp.data.dispatch( 'core/notices' ).removeNotice( INCOMPLETE_ID );
		return Promise.resolve( wp.data.dispatch( 'core/edit-post' ).requestMetaBoxUpdates() ).then( function () {
			return next( options );
		} ).catch( function ( error ) {
			if ( ! error || 'listora_incomplete' !== error.code ) {
				throw error;
			}
			held = true;
			return next( Object.assign( {}, options, { data: Object.assign( {}, data, { status: 'auto-draft' === status ? 'draft' : status } ) } ) );
		} );
	}

	function reloadAfterTypeChange() {
		const initial = ( document.querySelector( SELECT ) || {} ).value;
		const isNew = document.body.classList.contains( 'post-new-php' );
		let wasSaving = false;

		wp.data.subscribe( function () {
			const editor = wp.data.select( 'core/editor' );
			const saving = editor.isSavingPost() && ! editor.isAutosavingPost();
			const select = document.querySelector( SELECT );

			if ( wasSaving && ! saving && ! editor.didPostSaveRequestFail() && ( held || ( select && select.value && ( isNew || select.value !== initial ) ) ) ) {
				window.location.assign( 'post.php?post=' + editor.getCurrentPostId() + '&action=edit' );
			}
			wasSaving = saving;
		} );
	}

	wp.domReady( function () {
		reloadAfterTypeChange();
		wp.apiFetch.use( fieldsBeforePublish );
		if ( window.wbListoraIncomplete ) {
			wp.data.dispatch( 'core/notices' ).createWarningNotice( window.wbListoraIncomplete, { id: INCOMPLETE_ID } );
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
