/* global jQuery, baltmuReports */
jQuery( function ( $ ) {
	$( '#baltmu-generate-skus-btn' ).on( 'click', function ( e ) {
		e.preventDefault();
		var btn = $( this );

		// eslint-disable-next-line no-alert
		if ( ! window.confirm( baltmuReports.i18n.confirm ) ) {
			return;
		}

		btn.prop( 'disabled', true ).text( baltmuReports.i18n.generating );

		$.post( baltmuReports.ajaxUrl, {
			action: 'baltmu_generate_skus',
			nonce: baltmuReports.nonce
		} ).done( function ( response ) {
			var msg = response && response.data && response.data.message ? String( response.data.message ) : '';
			if ( response && response.success ) {
				$( '#baltmu-generate-skus-result' ).text( msg );
				window.location.reload();
			} else {
				$( '#baltmu-generate-skus-result' ).text( baltmuReports.i18n.error + msg );
				btn.prop( 'disabled', false ).text( baltmuReports.i18n.button );
			}
		} ).fail( function () {
			$( '#baltmu-generate-skus-result' ).text( baltmuReports.i18n.error );
			btn.prop( 'disabled', false ).text( baltmuReports.i18n.button );
		} );
	} );
} );
