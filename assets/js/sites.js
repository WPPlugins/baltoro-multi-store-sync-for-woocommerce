/* global jQuery, baltmuSites */
/**
 * Baltoro MultiSync - Connections page (Primary).
 *
 * All server and remote strings are inserted with .text() / .val(), never .html().
 */
( function ( $ ) {
	'use strict';

	var cfg = window.baltmuSites || {};
	var i18n = cfg.i18n || {};

	function showResult( $el, ok, message, color ) {
		$el.empty().css( 'color', color || ( ok ? '#047857' : '#b91c1c' ) );
		$( '<span/>' )
			.addClass( 'dashicons ' + ( ok ? 'dashicons-yes-alt' : 'dashicons-no' ) )
			.attr( 'aria-hidden', 'true' )
			.css( { fontSize: '16px', width: '16px', height: '16px' } )
			.appendTo( $el );
		$el.append( document.createTextNode( ' ' + String( message ) ) );
	}

	function copyText( text ) {
		if ( navigator.clipboard && window.isSecureContext ) {
			return navigator.clipboard.writeText( text );
		}
		var $tmp = $( '<textarea/>' ).val( text ).css( { position: 'absolute', left: '-9999px' } ).appendTo( 'body' );
		$tmp.trigger( 'select' );
		document.execCommand( 'copy' );
		$tmp.remove();
		return $.Deferred().resolve().promise();
	}

	$( function () {
		$( '.baltmu-test-site-conn' ).on( 'click', function ( e ) {
			e.preventDefault();
			var $btn = $( this );
			var siteId = parseInt( $btn.data( 'site-id' ), 10 ) || 0;
			var $result = $( '#baltmu-test-result-' + siteId );

			$btn.prop( 'disabled', true ).text( i18n.testing );
			$result.text( i18n.testing ).css( 'color', '' );

			$.post( cfg.ajaxUrl, {
				action: 'baltmu_test_connection',
				type: 'secondary',
				site_id: siteId,
				security: cfg.nonce
			} ).done( function ( response ) {
				if ( response && response.success ) {
					var ms = parseInt( response.data.duration, 10 ) || 0;
					var color = '#047857';
					var label = i18n.fast;
					if ( ms > 500 ) {
						color = '#b91c1c';
						label = i18n.slow;
					} else if ( ms > 200 ) {
						color = '#92400e';
						label = i18n.medium;
					}
					showResult( $result, true, ms + 'ms (' + label + ')', color );
				} else {
					showResult( $result, false, response && response.data ? response.data : i18n.serverError );
				}
			} ).fail( function () {
				showResult( $result, false, i18n.serverError );
			} ).always( function () {
				$btn.prop( 'disabled', false ).text( i18n.test );
			} );
		} );

		$( '.baltmu-delete-site-form' ).on( 'submit', function () {
			return window.confirm( i18n.confirmDelete );
		} );

		$( '#baltmu-create-invite' ).on( 'click', function ( e ) {
			e.preventDefault();
			var $btn = $( this );
			var $error = $( '#baltmu-invite-error' );

			$btn.prop( 'disabled', true ).text( i18n.creating );
			$error.text( '' );

			$.post( cfg.ajaxUrl, {
				action: 'baltmu_create_invite',
				security: cfg.nonce
			} ).done( function ( response ) {
				if ( response && response.success && response.data && response.data.key ) {
					$( '#baltmu-invite-key' ).val( String( response.data.key ) );
					$( '#baltmu-invite-box' ).show();
					$( '#baltmu-copy-invite' ).text( i18n.copy );
				} else {
					$error.text( response && response.data ? String( response.data ) : i18n.serverError );
				}
			} ).fail( function () {
				$error.text( i18n.serverError );
			} ).always( function () {
				$btn.prop( 'disabled', false ).text( i18n.createInvite );
			} );
		} );

		$( '#baltmu-copy-invite' ).on( 'click', function ( e ) {
			e.preventDefault();
			var $btn = $( this );
			copyText( $( '#baltmu-invite-key' ).val() ).then( function () {
				$btn.text( i18n.copied );
			} );
		} );
	} );
}( jQuery ) );
