/**
 * Vio Red: fallback capture for pages served from a cache.
 *
 * On a cached page PHP does not run, so the HttpOnly cookie is not set. This
 * writes a second cookie instead (viosync_click_js = "<click id>.<unix
 * seconds>"); at checkout the plugin keeps whichever of the two is newer. It
 * reads nothing but the vio_click parameter of the current URL. With the WP
 * Consent API it waits for "marketing" consent on this page and drops the
 * cookie when that consent is withdrawn. Nothing is kept before consent.
 *
 * Settings come from PHP in window.viosyncClick (Click_Tracker::script_config).
 */
( function () {
	'use strict';

	var cfg = window.viosyncClick;
	if ( ! cfg || ! cfg.cookie || ! cfg.param ) {
		return;
	}

	// Same shape as Click_Tracker::CLICK_PATTERN (ADR-0058 D4).
	var PATTERN = /^[A-Za-z0-9_]{8,64}$/;

	function clickFromUrl() {
		var id = '';
		try {
			id = new URLSearchParams( window.location.search ).get( cfg.param ) || '';
		} catch ( e ) {
			id = '';
		}
		return PATTERN.test( id ) ? id : '';
	}

	function allowed() {
		if ( 'function' === typeof window.wp_has_consent ) {
			return !! window.wp_has_consent( cfg.category );
		}
		return !! cfg.allowed;
	}

	function scope() {
		return '; path=' + ( cfg.path || '/' ) + ( cfg.domain ? '; domain=' + cfg.domain : '' );
	}

	function write( id ) {
		var value = id + '.' + Math.floor( Date.now() / 1000 );
		document.cookie = cfg.cookie + '=' + value + '; max-age=' + parseInt( cfg.maxAge, 10 ) + scope() +
			'; SameSite=Lax' + ( 'https:' === window.location.protocol ? '; Secure' : '' );
	}

	function forget() {
		document.cookie = cfg.cookie + '=; max-age=0' + scope() + '; SameSite=Lax';
	}

	var click   = clickFromUrl();
	var written = false;

	function capture() {
		if ( click && ! written && allowed() ) {
			write( click );
			written = true;
		}
	}

	// Consent given or withdrawn while the visitor is on this page.
	document.addEventListener( 'wp_listen_for_consent_change', function ( e ) {
		var changed = ( e && e.detail ) || {};
		if ( ! Object.prototype.hasOwnProperty.call( changed, cfg.category ) ) {
			return;
		}
		if ( 'allow' === changed[ cfg.category ] ) {
			capture();
		} else {
			written = false;
			forget();
		}
	} );
	document.addEventListener( 'wp_consent_type_defined', capture );

	// Wait for the page's scripts (the Consent API among them) before deciding.
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', capture );
	} else {
		capture();
	}
}() );
