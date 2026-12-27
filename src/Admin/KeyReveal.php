<?php
/**
 * A licence key shown masked, with Show and Copy for administrators.
 *
 * @package WPLM\Admin
 */

namespace WPLM\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Admin screens show a licence key masked (`ABCD••••WXYZ`), so a glance or a screenshot does not leak
 * it. A user with WPLM's manage capability ({@see self::CAPABILITY}, the one every WPLM screen needs)
 * also gets **Show** (toggles the full key in place) and **Copy**.
 *
 * The full key reaches the browser only for such a user, in a `data-wplm-key` attribute of the row;
 * anyone else gets the masked text and nothing more. It is never put in a URL. A nonce'd admin-ajax
 * reveal would keep keys out of the page source too, but the same user can already open each licence's
 * own screen, where the key is shown in full; the attribute adds no exposure for them and needs no
 * extra endpoint to secure. The script is a few lines, printed once per page.
 */
class KeyReveal {

	/** WPLM's manage capability: every WPLM admin screen requires it. */
	public const CAPABILITY = 'manage_options';

	/** @var bool Whether this request printed the script already. */
	private static bool $script_printed = false;

	/**
	 * The masked form: first 4 and last 4 characters, the middle as dots.
	 *
	 * @param string $key Plain key.
	 * @return string Plain text (not escaped).
	 */
	public static function masked( string $key ): string {
		if ( strlen( $key ) > 8 ) {
			return substr( $key, 0, 4 ) . str_repeat( "\u{2022}", 4 ) . substr( $key, -4 );
		}
		return str_repeat( "\u{2022}", max( 8, strlen( $key ) ) );
	}

	/**
	 * A key, masked, with Show / Copy when the current user may see it in full.
	 *
	 * @param string $key  Plain key.
	 * @param string $link Optional URL the masked key links to.
	 * @return string Escaped HTML.
	 */
	public static function html( string $key, string $link = '' ): string {
		$text = '<code class="wplm-key-text">' . esc_html( self::masked( $key ) ) . '</code>';
		if ( '' !== $link ) {
			$text = '<a href="' . esc_url( $link ) . '" class="row-title">' . $text . '</a>';
		}
		if ( '' === $key || ! current_user_can( self::CAPABILITY ) ) {
			return '<span class="wplm-key">' . $text . '</span>';
		}
		return '<span class="wplm-key wplm-key-reveal" data-wplm-key="' . esc_attr( $key ) . '" data-wplm-masked="' . esc_attr( self::masked( $key ) ) . '">'
			. $text
			. ' <button type="button" class="button-link wplm-key-show" aria-expanded="false">' . esc_html__( 'Show', 'wp-license-manager' ) . '</button>'
			. ' | <button type="button" class="button-link wplm-key-copy">' . esc_html__( 'Copy', 'wp-license-manager' ) . '</button>'
			. '</span>'
			. self::script();
	}

	/**
	 * The click handler, once per page (delegated, so rows added later work too).
	 *
	 * @return string
	 */
	private static function script(): string {
		if ( self::$script_printed ) {
			return '';
		}
		self::$script_printed = true;
		$labels               = wp_json_encode(
			array(
				'show'   => __( 'Show', 'wp-license-manager' ),
				'hide'   => __( 'Hide', 'wp-license-manager' ),
				'copy'   => __( 'Copy', 'wp-license-manager' ),
				'copied' => __( 'Copied', 'wp-license-manager' ),
			)
		);
		return '<script>(function(){var L=' . $labels . ';'
			. 'document.addEventListener("click",function(e){var b=e.target.closest(".wplm-key-show,.wplm-key-copy");if(!b){return;}'
			. 'var w=b.closest(".wplm-key-reveal");if(!w){return;}e.preventDefault();var k=w.getAttribute("data-wplm-key");'
			. 'if(b.classList.contains("wplm-key-show")){var t=w.querySelector(".wplm-key-text"),open=b.getAttribute("aria-expanded")==="true";'
			. 't.textContent=open?w.getAttribute("data-wplm-masked"):k;b.setAttribute("aria-expanded",open?"false":"true");b.textContent=open?L.show:L.hide;return;}'
			. 'var done=function(){b.textContent=L.copied;setTimeout(function(){b.textContent=L.copy;},1500);};'
			. 'if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(k).then(done);return;}'
			. 'var a=document.createElement("textarea");a.value=k;a.setAttribute("readonly","");a.style.position="absolute";a.style.left="-9999px";'
			. 'document.body.appendChild(a);a.select();try{document.execCommand("copy");done();}catch(x){}document.body.removeChild(a);});})();</script>';
	}

	/** Tests: forget that the script was printed. */
	public static function reset(): void {
		self::$script_printed = false;
	}
}
