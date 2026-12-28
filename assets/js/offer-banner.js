/**
 * WP License Manager: the offer banner's countdown. Runs from the end time the server printed
 * (data-wplm-offer-ends, Unix seconds), so a cached page still counts down correctly and hides the
 * banner once the offer is over. With prefers-reduced-motion it moves once a minute, without seconds.
 */
( function () {
	'use strict';
	var banners = document.querySelectorAll( '[data-wplm-offer-ends]' );
	if ( ! banners.length ) {
		return;
	}
	var calm = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
	function pad( n ) {
		return n < 10 ? '0' + n : String( n );
	}
	function format( left, el ) {
		var d = Math.floor( left / 86400 ),
			h = Math.floor( ( left % 86400 ) / 3600 ),
			m = Math.floor( ( left % 3600 ) / 60 ),
			s = left % 60,
			u = el.dataset,
			out = ( d > 0 ? d + ( u.d || 'd' ) + ' ' : '' ) + ( d > 0 ? pad( h ) : h ) + ( u.h || 'h' ) + ' ' + pad( m ) + ( u.m || 'm' );
		return calm ? out : out + ' ' + pad( s ) + ( u.s || 's' );
	}
	function tick() {
		var now = Math.floor( Date.now() / 1000 ), live = 0;
		Array.prototype.forEach.call( banners, function ( banner ) {
			var left = parseInt( banner.getAttribute( 'data-wplm-offer-ends' ), 10 ) - now;
			if ( ! ( left > 0 ) ) {
				banner.hidden = true;
				return;
			}
			live++;
			var clock = banner.querySelector( '[data-wplm-countdown]' );
			if ( clock ) {
				clock.textContent = format( left, clock );
			}
		} );
		return live;
	}
	if ( tick() ) {
		var timer = setInterval( function () {
			if ( ! tick() ) {
				clearInterval( timer );
			}
		}, calm ? 60000 : 1000 );
	}
} )();
