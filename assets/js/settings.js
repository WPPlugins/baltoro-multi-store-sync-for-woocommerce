/* global jQuery, baltmuSettings */
/**
 * Baltoro MultiSync - Settings page (Secondary connection to the Primary).
 *
 * All server and remote strings are inserted with .text(), never .html().
 */
( function ( $ ) {
	'use strict';

	var cfg = window.baltmuSettings || {};
	var i18n = cfg.i18n || {};

	function showResult( $el, ok, message ) {
		$el.empty().css( 'color', ok ? '#047857' : '#b91c1c' );
		$( '<span/>' )
			.addClass( 'dashicons ' + ( ok ? 'dashicons-yes-alt' : 'dashicons-no' ) )
			.attr( 'aria-hidden', 'true' )
			.css( 'vertical-align', 'middle' )
			.appendTo( $el );
		$el.append( document.createTextNode( ' ' + String( message ) ) );
	}

	function speedLabel( ms ) {
		if ( ms > 500 ) {
			return { color: '#b91c1c', label: i18n.slow };
		}
		if ( ms > 200 ) {
			return { color: '#92400e', label: i18n.medium };
		}
		return { color: '#047857', label: i18n.fast };
	}

	$( function () {
		$( '#baltmu-connect-with-key' ).on( 'click', function ( e ) {
			e.preventDefault();
			var $btn = $( this );
			var $result = $( '#baltmu-connect-result' );
			var key = $.trim( $( '#baltmu-connection-key' ).val() );

			if ( ! key ) {
				showResult( $result, false, i18n.enterKey );
				return;
			}

			$btn.prop( 'disabled', true ).text( i18n.connecting );
			$result.text( '' );

			$.post( cfg.ajaxUrl, {
				action: 'baltmu_connect_with_key',
				connection_key: key,
				security: cfg.nonce
			} ).done( function ( response ) {
				if ( response && response.success ) {
					showResult( $result, true, response.data );
					window.setTimeout( function () {
						window.location.reload();
					}, 1500 );
					return;
				}
				showResult( $result, false, response && response.data ? response.data : i18n.serverError );
				$btn.prop( 'disabled', false ).text( i18n.connect );
			} ).fail( function () {
				showResult( $result, false, i18n.serverError );
				$btn.prop( 'disabled', false ).text( i18n.connect );
			} );
		} );

		$( '#baltmu-test-primary-conn' ).on( 'click', function ( e ) {
			e.preventDefault();
			var $btn = $( this );
			var $result = $( '#baltmu-test-primary-result' );

			$btn.prop( 'disabled', true ).text( i18n.testing );
			$result.text( '' ).css( 'color', '' );

			$.post( cfg.ajaxUrl, {
				action: 'baltmu_test_connection',
				type: 'primary',
				security: cfg.nonce
			} ).done( function ( response ) {
				if ( response && response.success ) {
					var ms = parseInt( response.data.duration, 10 ) || 0;
					var speed = speedLabel( ms );
					showResult( $result, true, ms + 'ms (' + speed.label + ')' );
					$result.css( 'color', speed.color );
				} else {
					showResult( $result, false, response && response.data ? response.data : i18n.serverError );
				}
			} ).fail( function () {
				showResult( $result, false, i18n.serverError );
			} ).always( function () {
				$btn.prop( 'disabled', false ).text( i18n.testConnection );
			} );
		} );

		$( '#baltmu-disconnect-hub' ).on( 'click', function ( e ) {
			e.preventDefault();
			if ( ! window.confirm( i18n.confirmDisconnect ) ) {
				return;
			}

			var $btn = $( this );
			var $result = $( '#baltmu-test-primary-result' );
			$btn.prop( 'disabled', true ).text( i18n.disconnecting );

			$.post( cfg.ajaxUrl, {
				action: 'baltmu_disconnect_primary',
				security: cfg.nonce
			} ).done( function ( response ) {
				showResult( $result, !! ( response && response.success ), response && response.data ? response.data : i18n.serverError );
				window.setTimeout( function () {
					window.location.reload();
				}, 2000 );
			} ).fail( function () {
				showResult( $result, false, i18n.serverError );
				$btn.prop( 'disabled', false ).text( i18n.disconnect );
			} );
		} );
	} );
}( jQuery ) );
