/* global jQuery, baltmuAudit */
jQuery( function ( $ ) {
	$( document ).on( 'click', '.baltmu-force-sync', function ( e ) {
		e.preventDefault();
		var btn = $( this );
		btn.prop( 'disabled', true ).text( baltmuAudit.i18n.syncing );

		$.post( baltmuAudit.ajaxUrl, {
			action: 'baltmu_force_sync_inventory',
			id: btn.data( 'id' ),
			_wpnonce: baltmuAudit.nonce
		} ).done( function ( res ) {
			if ( res && res.success ) {
				btn.text( baltmuAudit.i18n.scheduled ).addClass( 'button-disabled' );
			} else {
				btn.text( baltmuAudit.i18n.failed ).prop( 'disabled', false );
			}
		} ).fail( function () {
			btn.text( baltmuAudit.i18n.failed ).prop( 'disabled', false );
		} );
	} );
} );
