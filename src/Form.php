<?php
/**
 * Class Form
 *
 * @package TrustedLogin\Client
 *
 * @copyright 2021 Katz Web Services, Inc.
 */

namespace TrustedLogin;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates the TrustedLogin support user form.
 *  - Makes the HTML
 *  - Manages assets
 * Does not
 *  - Handle the form submission. {@see ./Ajax.php }
 *  - Setup the menu {@see ./Admin.php}
 *
 * @since 1.5.0
 */
final class Form {

	/**
	 * URL pointing to the "About TrustedLogin" page, shown below the Grant Access dialog
	 *
	 * @since 1.5.0
	 */
	const ABOUT_TL_URL = 'https://www.trustedlogin.com/about/easy-and-safe/';

	/**
	 * URL pointing to the "About Live Access" page, used when the `vendor/about_live_access_url` setting is empty.
	 *
	 * @since 1.5.0
	 */
	const ABOUT_LIVE_ACCESS_URL = 'https://www.trustedlogin.com/about/live-access/';

	/**
	 * URL the "Secured by TrustedLogin" badge on the Grant Access screen links to.
	 *
	 * @since 1.11.0
	 */
	const SECURED_BY_EXPLAINER_URL = 'https://www.trustedlogin.com/what-is-this/?utm_source=grant-screen&utm_medium=badge';

	/**
	 * Query parameter added when a request is sent on to the site's login page, so it is sent at most once.
	 *
	 * @since 1.12.0
	 */
	const LOGIN_REDIRECT_PARAM = 'tl_login_redirect';

	/**
	 * Query parameters the Grant Access screen reads. Only these are carried over when a request is sent on to
	 * the site's login page, or back to the grant screen after logging in.
	 *
	 * Add a parameter here when the grant screen starts reading a new one.
	 *
	 * @since 1.12.0
	 *
	 * @var string[]
	 */
	private static $grant_screen_query_params = array(
		'action',
		'ns',
		'origin',
		'revoking',
		'revoked',
		'reference_id',
		'ref',
		'tl-preflight-retry',
		'_wpnonce',
		'debug',
	);

	/**
	 * Config object.
	 *
	 * @since 1.5.0
	 *
	 * @var Config $config
	 */
	private $config;

	/**
	 * SiteAccess object.
	 *
	 * @since 1.5.0
	 *
	 * @var SiteAccess $site_access
	 */
	private $site_access;

	/**
	 * SupportUser object.
	 *
	 * @since 1.5.0
	 *
	 * @var SupportUser $support_user
	 */
	private $support_user;

	/**
	 * Logging object.
	 *
	 * @since 1.5.0
	 *
	 * @var null|Logging $logging
	 */
	private $logging;

	/**
	 * Support users of each Grant Access screen being rendered, keyed by namespace.
	 *
	 * @since 1.11.0
	 *
	 * @var array<string, \WP_User[]>
	 */
	private static $support_users = array();

	/**
	 * Placeholder for the agent option in the Grant form template.
	 */
	const AGENT_OPTION_SLOT = 'tl-agent-option-slot-7c1f';

	/**
	 * Placeholder for the agent code below the access key.
	 */
	const AGENT_CODE_SLOT = 'tl-agent-code-slot-7c1f';

	/**
	 * Form constructor.
	 *
	 * @since 1.5.0
	 *
	 * @param Config      $config Config object.
	 * @param Logging     $logging Logging object.
	 * @param SupportUser $support_user SupportUser object.
	 * @param SiteAccess  $site_access SiteAccess object.
	 */
	public function __construct( Config $config, Logging $logging, SupportUser $support_user, SiteAccess $site_access ) {
		$this->config       = $config;
		$this->logging      = $logging;
		$this->support_user = $support_user;
		$this->site_access  = $site_access;
	}

	/**
	 * Register the required scripts and styles
	 *
	 * @since 1.0.0
	 */
	public function register_assets() {

		$registered = array();

		// Already registered by the integrating code.
		if ( wp_script_is( 'trustedlogin-' . $this->config->ns() ) ) {
			$registered['trustedlogin-js'] = true;
		} else {
			$registered['trustedlogin-js'] = wp_register_script(
				'trustedlogin-' . $this->config->ns(),
				$this->config->get_setting( 'paths/js' ),
				array( 'jquery', 'wp-a11y' ),
				Client::VERSION,
				true
			);
		}

		if ( wp_style_is( 'trustedlogin-' . $this->config->ns() ) ) {
			$registered['trustedlogin-css'] = true;
		} else {
			$registered['trustedlogin-css'] = wp_register_style(
				'trustedlogin-' . $this->config->ns(),
				$this->config->get_setting( 'paths/css' ),
				array(),
				Client::VERSION,
				'all'
			);
		}

		$registered_filtered = array_filter( $registered );

		if ( count( $registered ) !== count( $registered_filtered ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
			$this->logging->log( 'Not all scripts and styles were registered: ' . print_r( $registered_filtered, true ), __METHOD__, 'error' );
		}
	}

	/**
	 * If the current request is a valid login screen override, print the TrustedLogin request screen.
	 *
	 * @since 1.5.0
	 *
	 * @return void
	 */
	public function maybe_print_request_screen() {

		if ( ! $this->is_login_screen() ) {
			return;
		}

		// Once logged-in, take user back to auth request screen.
		if ( ! is_user_logged_in() ) {
			$args = $this->get_login_route_args() + $this->get_grant_screen_args();

			$_REQUEST['redirect_to'] = add_query_arg( rawurlencode_deep( $args ), $this->get_request_login_url() );

			return;
		}

		if ( ! current_user_can( 'create_users' ) ) {
			return;
		}

		$this->print_request_screen();
	}

	/**
	 * Returns the URL of the page the current request is for, without its query.
	 *
	 * The scheme, host and port come from site_url(). The path comes from the request, so a login page that is
	 * served at a renamed slug, in a subfolder or in its own folder is returned as it was requested, and filters
	 * on login_url do not change it. Without a request path, or when the request is for wp-login.php outside the
	 * site's folder (a proxy can remove the folder before the request reaches WordPress), it is the default
	 * wp-login.php of the site.
	 *
	 * @since 1.12.0
	 *
	 * @return string
	 */
	private function get_request_login_url() {
		$site_url = site_url();
		$site     = Utils::parse_url( $site_url );
		$site     = is_array( $site ) ? $site : array();

		$request_uri   = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$request_parts = Utils::parse_url( $request_uri );
		$request_path  = ( is_array( $request_parts ) && isset( $request_parts['path'] ) ) ? $request_parts['path'] : '';

		$has_path = 0 === strpos( $request_path, '/' ) && 0 !== strpos( $request_path, '//' );

		$site_path       = isset( $site['path'] ) ? rtrim( $site['path'], '/' ) : '';
		$is_inside_site  = '' === $site_path || 0 === strpos( $request_path, $site_path . '/' );
		$is_default_page = '/wp-login.php' === substr( $request_path, -13 );

		if ( ! $has_path || ( $is_default_page && ! $is_inside_site ) || ! isset( $site['scheme'], $site['host'] ) ) {
			return untrailingslashit( $site_url ) . '/wp-login.php';
		}

		$port = isset( $site['port'] ) ? ':' . $site['port'] : '';

		return $site['scheme'] . '://' . $site['host'] . $port . $request_path;
	}

	/**
	 * Returns the request parameters that are also in the site's login URL, with the same value, as unencoded strings.
	 *
	 * Without pretty permalinks, plugins that move the login page find it by a parameter, such as "?hidden-login".
	 *
	 * @since 1.12.0
	 *
	 * @return array<string, string>
	 */
	private function get_login_route_args() {
		wp_parse_str( (string) Utils::get_url_part( wp_login_url(), 'query' ), $login_args );

		$args = array();

		foreach ( $login_args as $param => $value ) {
			$is_in_request = is_string( $value ) && Utils::get_request_param( $param, null ) === $value;

			if ( $is_in_request ) {
				$args[ $param ] = $value;
			}
		}

		return $args;
	}

	/**
	 * Returns the request's Grant Access screen parameters, as unencoded strings.
	 *
	 * Only {@see Form::$grant_screen_query_params} are kept. Array values are skipped.
	 *
	 * @since 1.12.0
	 *
	 * @return array<string, string>
	 */
	private function get_grant_screen_args() {
		$args = array();

		foreach ( self::$grant_screen_query_params as $param ) {
			$value = Utils::get_request_param( $param, null );

			if ( is_string( $value ) ) {
				$args[ $param ] = $value;
			}
		}

		return $args;
	}

	/**
	 * Returns whether the request's origin parameter is on the vendor's website.
	 *
	 * @since 1.12.0
	 *
	 * @see Utils::get_url_site() for how the two URLs are compared.
	 *
	 * @return bool
	 */
	private function is_vendor_origin() {
		$origin_site  = Utils::get_url_site( Utils::get_request_param( 'origin', null ) );
		$website_site = Utils::get_url_site( $this->config->get_setting( 'vendor/website' ) );

		return null !== $origin_site && $origin_site === $website_site;
	}

	/**
	 * Returns the URL that sends a logged-in admin from a blocked login URL to the site's login page.
	 *
	 * Plugins such as WPS Hide Login and All In One WP Security move the login page to a custom slug and serve a
	 * 404 for wp-login.php. The vendor's Grant Access popup opens wp-login.php?action=trustedlogin, so on those
	 * sites the TrustedLogin screen only shows after this redirect.
	 *
	 * The redirect only happens when the request's origin parameter is on the vendor's website
	 * (the vendor/website setting). The URL keeps the request's host, takes the scheme from wp_login_url() and
	 * the path (and query, for sites without pretty permalinks) from wp_login_url(). It carries
	 * {@see Form::LOGIN_REDIRECT_PARAM} so the redirect happens at most once.
	 *
	 * @since 1.12.0
	 *
	 * @param bool $login_page_blocked Whether a plugin is about to block this request to wp-login.php. The request
	 *                                 is then redirected even though $pagenow is wp-login.php.
	 *
	 * @return string Redirect URL, or an empty string when the request should not be redirected.
	 */
	public function get_login_screen_redirect_url( $login_page_blocked = false ) {
		global $pagenow;

		$is_grant_request = 'trustedlogin' === Utils::get_request_param( 'action', null )
			&& $this->config->ns() === Utils::get_request_param( 'ns', null );

		$already_redirected = null !== Utils::get_request_param( self::LOGIN_REDIRECT_PARAM, null );

		if ( ! $is_grant_request || $already_redirected ) {
			return '';
		}

		$is_login_page = ( 'wp-login.php' === $pagenow ) && ! $login_page_blocked;

		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$is_get_request = in_array( $request_method, array( 'GET', 'HEAD' ), true );

		$is_background_request = Utils::doing_ajax()
			|| Utils::doing_cron()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'WP_CLI' ) && WP_CLI );

		if ( $is_login_page || ! $is_get_request || $is_background_request || is_admin() ) {
			return '';
		}

		$can_grant_access = is_user_logged_in() && current_user_can( 'create_users' );

		if ( ! $can_grant_access ) {
			return '';
		}

		$is_vendor_origin = $this->is_vendor_origin();

		if ( ! $is_vendor_origin ) {
			return '';
		}

		$login_parts  = Utils::parse_url( wp_login_url() );
		$login_parts  = is_array( $login_parts ) ? $login_parts : array();
		$login_scheme = isset( $login_parts['scheme'] ) ? strtolower( $login_parts['scheme'] ) : '';
		$login_path   = isset( $login_parts['path'] ) ? $login_parts['path'] : '';
		$login_query  = isset( $login_parts['query'] ) ? $login_parts['query'] : '';

		if ( '' === $login_path ) {
			$login_path = '/';
		}

		$default_login_path = (string) Utils::get_url_part( untrailingslashit( get_option( 'siteurl' ) ) . '/wp-login.php', 'path' );

		$login_page_moved = ( $login_path !== $default_login_path ) || ( '' !== $login_query );

		if ( ! $login_page_moved ) {
			return '';
		}

		$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';

		$is_valid_host = null !== Utils::get_url_site( 'http://' . $host . '/' );

		if ( ! $is_valid_host ) {
			return '';
		}

		$has_login_scheme = in_array( $login_scheme, array( 'http', 'https' ), true );

		if ( ! $has_login_scheme ) {
			$login_scheme = is_ssl() ? 'https' : 'http';
		}

		$login_url = $login_scheme . '://' . $host . $login_path . ( '' === $login_query ? '' : '?' . $login_query );

		$args = $this->get_grant_screen_args();

		$args[ self::LOGIN_REDIRECT_PARAM ] = '1';

		$url = add_query_arg( rawurlencode_deep( $args ), $login_url );

		$is_allowed_host = ( '' !== wp_validate_redirect( $url, '' ) );

		if ( ! $is_allowed_host ) {
			return '';
		}

		/**
		 * Filter trustedlogin/{ns}/login_screen/redirect_url
		 *
		 * Changes or turns off the redirect from a blocked wp-login.php URL to the site's login page.
		 *
		 * Runs only for a logged-in user who can create users, on a site whose login page has moved, when the
		 * Grant Access request comes from the vendor's website. The returned URL must be on an allowed redirect host
		 * ({@see wp_validate_redirect()}); any other URL turns the redirect off.
		 *
		 * @since 1.12.0
		 *
		 * @param string $url Login page URL with the Grant Access parameters. Return an empty string to turn the redirect off.
		 */
		$filtered_url = apply_filters( 'trustedlogin/' . $this->config->ns() . '/login_screen/redirect_url', $url );

		$is_filtered_url = is_string( $filtered_url ) && '' !== $filtered_url;

		if ( ! $is_filtered_url ) {
			return '';
		}

		return wp_validate_redirect( $filtered_url, '' );
	}

	/**
	 * Redirects a logged-in admin from a blocked login URL to the site's login page, once.
	 *
	 * @since 1.12.0
	 *
	 * @see Form::get_login_screen_redirect_url()
	 *
	 * @return void
	 */
	public function maybe_redirect_to_login_screen() {
		$this->redirect_to_login_screen( $this->get_login_screen_redirect_url() );
	}

	/**
	 * Redirects a logged-in admin to the site's login page, once, when a plugin is about to block wp-login.php.
	 *
	 * Hooked to an action the blocking plugin fires before it serves its 404.
	 *
	 * @since 1.12.0
	 *
	 * @see Form::get_login_screen_redirect_url()
	 *
	 * @return void
	 */
	public function maybe_redirect_blocked_login_request() {
		$this->redirect_to_login_screen( $this->get_login_screen_redirect_url( true ) );
	}

	/**
	 * Sends an uncached 302 redirect and ends the request. Does nothing when the URL is empty.
	 *
	 * @since 1.12.0
	 *
	 * @param string $url Redirect URL.
	 *
	 * @return void
	 */
	private function redirect_to_login_screen( $url ) {
		if ( '' === $url ) {
			return;
		}

		nocache_headers();
		wp_safe_redirect( $url, 302 );
		exit;
	}

	/**
	 * Print the TrustedLogin override of the WP Login screen.
	 *
	 * @since 1.5.0
	 *
	 * @return void
	 */
	public function print_request_screen() {
		global $interim_login, $wp_version;

		/**
		 * This prevents the `#backtoblog` "← Go to {Site Name}" link from showing up on the login page.
		 * Since we're overriding the login screen, setting this global using $_REQUEST['interim-login'] isn't possible.
		 *
		 * @see login_footer()
		 */
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$interim_login = true;

		// The login_headertitle filter was deprecated in WP 5.2.0 for login_headertext.
		if ( version_compare( $wp_version, '5.2.0', '<' ) ) {
			add_filter( 'login_headertitle', '__return_empty_string' );
		} else {
			add_filter( 'login_headertext', '__return_empty_string' );
		}

		add_filter( 'login_headerurl', array( $this, 'callback_return_vendor_website' ) );

		login_header();

		wp_enqueue_style( 'common' );

		$inline_css = $this->get_login_inline_css();
		wp_add_inline_style( 'common', $inline_css );

		// Print the styles before the HTML to prevent FOUC.
		wp_print_styles( 'trustedlogin-' . $this->config->ns() );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $this->get_auth_screen();

		login_footer();

		die();
	}

	/**
	 * Returns the vendor website setting.
	 * This needs to be a separate method because it's used as a callback, and PHP 5.3 doesn't support $this in
	 * anonymous functions.
	 *
	 * @since 1.8.0
	 * @internal
	 * @return array|false|int|string|null
	 */
	public function callback_return_vendor_website() {
		return (string) $this->config->get_setting( 'vendor/website' );
	}

	/**
	 * Returns inline CSS overrides for the `common` CSS dependency
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	private function get_login_inline_css() {
		// Skip the logo rule entirely when no URL is set so we don't
		// emit a `background-image: url("")` rule. Run esc_url through
		// the URL itself: the function URL-encodes any character that
		// could break out of the CSS string context (notably `"`),
		// and Config validation already rejects non-http(s) schemes.
		$logo_url = (string) $this->config->get_setting( 'vendor/logo_url' );
		$logo_css = '';

		if ( '' !== $logo_url ) {
			$logo_url = esc_url( $logo_url );
			if ( '' !== $logo_url ) {
				$logo_css = sprintf(
					'.login h1 a { background-image: url("%s")!important; background-size: contain!important; }',
					$logo_url
				);
			}
		}

		return '
	#login {
		width: auto;
	}
	.login .button-primary {
		float: none;
	}
	.login h1 {
		margin-top: 36px;
	}
	' . $logo_css . '
	';
	}

	/**
	 * Outputs the TrustedLogin authorization screen
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function print_auth_screen() {

		// Print the styles before the HTML to prevent FOUC.
		wp_print_styles( 'trustedlogin-' . $this->config->ns() );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $this->get_auth_screen();
	}

	/**
	 * Returns the HTML for the auth header, which shows whether support user has access, and the Revoke Access button.
	 *
	 * @since 1.5.0
	 *
	 * @return string
	 */
	public function get_auth_header_html() {
		$support_users = $this->get_support_users();

		if ( empty( $support_users ) ) {
			return '';
		}

		$support_user = $support_users[0];

		$_user_creator_id = get_user_option( $this->support_user->created_by_meta_key, $support_user->ID ); // @phpstan-ignore-line
		$_user_creator    = $_user_creator_id ? get_user_by( 'id', $_user_creator_id ) : false;

		// translators: %s is the ID of the user who created the support session. The user can't be found; only the User ID is known.
		$unknown_user_text = sprintf( esc_html__( 'Unknown (User #%d)', 'trustedlogin' ), $_user_creator_id );

		$auth_meta = ( $_user_creator && $_user_creator->exists() ) ? esc_html( $_user_creator->display_name ) : $unknown_user_text;

		$revoke_url = $this->support_user->get_revoke_url( $support_user );

		// When rendered on the login screen (popup flow), tell the revoke
		// handler to redirect back here so the opener gets a definitive
		// `revoked` postMessage instead of waiting for a timeout. Carry the
		// original `origin` param through so the postMessage can be targeted
		// at the correct opener origin after the redirect.
		if ( $this->is_login_screen() ) {
			$extra      = array( 'tl_return' => 'login' );
			$req_origin = Utils::get_request_param( 'origin' );
			if ( $req_origin ) {
				// Validate: must be an absolute http(s) URL we can parse.
				$parsed = Utils::parse_url( $req_origin );
				if ( $parsed && isset( $parsed['scheme'], $parsed['host'] ) && in_array( $parsed['scheme'], array( 'http', 'https' ), true ) ) {
					$extra['tl_origin'] = rawurlencode( $req_origin );
				}
			}
			$revoke_url = add_query_arg( $extra, $revoke_url );
		}

		$template = '
			{{revoke_access_button}}
			<h3>{{display_name}}</h3>
			<span class="tl-{{ns}}-auth__meta">{{auth_meta}}</span>';

		// Escape every value at the substitution site. prepare_output()
		// is a raw str_replace template engine — wp_kses strips
		// dangerous tags later but escape-at-source is the only
		// reliable defense (an integrator-controlled vendor/display_name
		// would otherwise reach the DOM via the Filament-style
		// substitution map). get_logo_html() at line 971-973 already
		// uses esc_attr() on the same vendor/title field; this is
		// closing the same gap on the auth header path.
		$content = array(
			'display_name'         => esc_html( $support_user->display_name ),
			'revoke_access_button' => sprintf( '<a href="%1$s" class="button button-danger alignright tl-client-revoke-button">%2$s</a>', esc_url( $revoke_url ), esc_html__( 'Revoke Access', 'trustedlogin' ) ),
			// translators: %1$s is how long ago access was created, %2$s the display name of the user who granted it.
			'auth_meta'            => sprintf( esc_html__( 'Created %1$s ago by %2$s', 'trustedlogin' ), esc_html( human_time_diff( strtotime( $support_user->user_registered ) ) ), esc_html( $auth_meta ) ),
		);

		return $this->prepare_output( $template, $content );
	}

	/**
	 * Runs the pre-flight pubkey check. Returns null when the plugin's
	 * support team's site is reachable (so the Grant Access form can
	 * render normally), or a WP_Error describing the failure (so the
	 * fallback screen renders instead).
	 *
	 * Wraps {@see Encryption::get_vendor_public_key()} — which handles
	 * its own 10-minute transient cache — and converts success (a key
	 * string) into `null`. Cached hits cost a single option read.
	 *
	 * @since 1.10.0
	 *
	 * @return null|\WP_Error
	 */
	private function get_preflight_error() {
		$remote     = new Remote( $this->config, $this->logging );
		$encryption = new Encryption( $this->config, $remote, $this->logging );

		$key = $encryption->get_vendor_public_key();

		return is_wp_error( $key ) ? $key : null;
	}

	/**
	 * Returns the message shown when this site's WordPress version is older than {@see Client::MINIMUM_WP_VERSION}.
	 *
	 * @since 1.12.0
	 *
	 * @param Config $config Configuration of the plugin asking for access.
	 *
	 * @return string
	 */
	public static function get_unsupported_wp_message( Config $config ) {
		return sprintf(
			// translators: %1$s is the plugin's name, %2$s is a WordPress version number, such as "4.5".
			esc_html__( 'To give %1$s support access to this site, update WordPress to version %2$s or newer.', 'trustedlogin' ),
			esc_html( $config->get_setting( 'vendor/title' ) ),
			Client::MINIMUM_WP_VERSION
		);
	}

	/**
	 * Builds the contents that populate the normal auth template's
	 * `.tl-{ns}-auth__response` container when pre-flight fails.
	 *
	 * Rather than diverging into a separate fallback template, we reuse
	 * the existing error-response surface (same peach-bordered styling
	 * used for a failed AJAX grant submission). Also builds:
	 *   - A "Contact <vendor> support" primary CTA that replaces the
	 *     greyed-out Grant Access button.
	 *   - A muted "Try reconnecting" link underneath, which clears the
	 *     10-minute pubkey transient and reloads.
	 *
	 * @since 1.10.0
	 *
	 * @param \WP_Error $error The pre-flight failure.
	 *
	 * @return array {
	 *     @type string $response_html    HTML to inject into `.tl-{ns}-auth__response`.
	 *     @type string $actions_html     HTML replacement for `.tl-{ns}-auth__actions`
	 *                                    (contact CTA + retry link, no grant button).
	 * }
	 */
	private function get_preflight_action_html( $error ) {
		$ns           = $this->config->ns();
		$vendor_title = (string) $this->config->get_setting( 'vendor/title' );
		$vendor_email = (string) $this->config->get_setting( 'vendor/email' );
		$support_url  = (string) $this->config->get_setting( 'vendor/support_url' );

		// Prefer the support URL (usually a portal / ticket form); fall
		// back to a mailto: on vendor/email — every integrator configures
		// one, so we always have a surface.
		$support_href = '' !== $support_url ? esc_url( $support_url ) : 'mailto:' . rawurlencode( $vendor_email );
		$support_text = '' !== $support_url
			? sprintf( /* translators: %s: the plugin's name */ esc_html__( 'Contact %s support', 'trustedlogin' ), esc_html( $vendor_title ) )
			: sprintf( /* translators: %s: the support email address */ esc_html__( 'Email %s', 'trustedlogin' ), esc_html( $vendor_email ) );

		$retry_url = add_query_arg(
			array(
				'tl-preflight-retry' => $ns,
				'_wpnonce'           => wp_create_nonce( 'tl-preflight-retry-' . $ns ),
			),
			remove_query_arg( 'tl-preflight-retry' )
		);

		$message = $error->get_error_message();
		if ( '' === $message ) {
			$message = esc_html__( 'Support access is temporarily unavailable. Please try again in a few minutes.', 'trustedlogin' );
		}

		$response_html = sprintf(
			'<div class="tl-%1$s-auth__response tl-%1$s-auth__response_error" role="alert" data-preflight-error="%2$s" aria-live="assertive">%3$s</div>',
			esc_attr( $ns ),
			esc_attr( $error->get_error_code() ),
			esc_html( $message )
		);

		$contact_html = '' !== $support_href
			? sprintf(
				'<a class="tl-%1$s-auth__contact button button-primary button-hero" href="%2$s" target="_blank" rel="noopener noreferrer">%3$s</a>',
				esc_attr( $ns ),
				$support_href, // esc_url() already applied.
				esc_html( $support_text )
			)
			: '';

		$retry_html = sprintf(
			'<p class="tl-%1$s-auth__retry-wrap"><a class="tl-%1$s-auth__retry" href="%2$s"><span class="dashicons dashicons-update" aria-hidden="true"></span> %3$s</a></p>',
			esc_attr( $ns ),
			esc_url( $retry_url ),
			esc_html__( 'Try reconnecting', 'trustedlogin' )
		);

		// Reconnecting can't help when WordPress itself needs an update.
		if ( 'unsupported_wordpress' === $error->get_error_code() ) {
			$retry_html = '';
		}

		return array(
			'response_html' => $response_html,
			'actions_html'  => $contact_html . $retry_html,
		);
	}

	/**
	 * Output the contents of the Auth Link Page in wp-admin
	 *
	 * @since 1.0.0
	 *
	 * @return string HTML of the Auth screen
	 *
	 * @throws \Exception Re-thrown from the render after the support users are forgotten.
	 * @throws \Error Re-thrown from the render after the support users are forgotten.
	 */
	public function get_auth_screen() {

		// If the CSS has not already been printed, make sure it's enqueued.
		wp_enqueue_style( 'trustedlogin-' . $this->config->ns() );

		self::$support_users[ $this->config->ns() ] = $this->support_user->get_all();

		try {
			$output = $this->render_auth_screen();
		} catch ( \Exception $exception ) {
			unset( self::$support_users[ $this->config->ns() ] );
			throw $exception;
		} catch ( \Error $error ) {
			unset( self::$support_users[ $this->config->ns() ] );
			throw $error;
		}

		unset( self::$support_users[ $this->config->ns() ] );

		return $output;
	}

	/**
	 * Builds the Auth screen HTML from the support users
	 * {@see Form::get_auth_screen()} read for this render.
	 *
	 * @since 1.11.0
	 *
	 * @return string HTML of the Auth screen
	 */
	private function render_auth_screen() {

		// Handle the "Try again" link from a prior fallback screen — nonce
		// verified, then clear the pubkey cache and let the pre-flight
		// below re-fetch. Any admin can click the link; no capability
		// gate because every code path that reaches get_auth_screen is
		// already gated by the admin-menu registration.
		$retry_ns = Utils::get_request_param( 'tl-preflight-retry' );
		if ( $retry_ns === $this->config->ns()
			&& wp_verify_nonce( (string) Utils::get_request_param( '_wpnonce' ), 'tl-preflight-retry-' . $this->config->ns() )
		) {
			$option_name = apply_filters(
				'trustedlogin/' . $this->config->ns() . '/options/vendor_public_key',
				'tl_' . $this->config->ns() . '_vendor_public_key',
				$this->config
			);
			Utils::delete_transient( $option_name );
		}

		// Pre-flight check: make sure the plugin's support team's site is
		// actually reachable BEFORE the customer types anything and clicks
		// Grant Access. The pubkey fetch is transient-cached for 10
		// minutes, so this is free on the hot path after the first
		// success — and catches firewall / misconfigure failures
		// up-front instead of after a wasted click + ajax round-trip.
		// Pre-flight outcome. Only checked for users who don't already
		// have access — existing access must be revokable even if the
		// support team's site is unreachable. On failure, the grant
		// button is replaced by a greyed-out version with a Contact +
		// Retry pair, inside the normal auth template (no template fork).
		$agent        = AgentAccess::get_owner( $this->config->ns() );
		$agent_screen = $agent ? $agent->screen() : null;
		$is_popup     = $this->is_login_screen();

		// Two plugins of the vendor can print this page together. One form is enough.
		if ( $agent_screen && ! $agent_screen->is_for_form( $this ) ) {
			return '';
		}

		if ( $agent_screen && ! $is_popup && ! current_user_can( 'create_users' ) ) {
			return $agent_screen->standalone_html();
		}

		$preflight_error = null;
		if ( ! Client::is_wp_supported() ) {
			$preflight_error = new \WP_Error( 'unsupported_wordpress', self::get_unsupported_wp_message( $this->config ) );
		} elseif ( ! $this->get_support_users() ) {
			$preflight_error = $this->get_preflight_error();
		}

		if ( is_wp_error( $preflight_error ) ) {
			$preflight       = $this->get_preflight_action_html( $preflight_error );
			$response_html   = $preflight['response_html'];
			$actions_html    = $preflight['actions_html'];
			$grant_container = 'tl-' . esc_attr( $this->config->ns() ) . '-auth__actions tl-' . esc_attr( $this->config->ns() ) . '-auth__actions--unavailable';
		} else {
			$response_html = '<div class="tl-' . esc_attr( $this->config->ns() ) . '-auth__response" aria-live="assertive"></div>';
			// tag=button: render as a real <button> so the browser\'s
			// native disabled-attribute click suppression prevents
			// double-submits during the in-flight AJAX (was: <a>
			// styled as a button, which has no native disabled state).
			$actions_html    = $this->generate_button( 'size=hero&class=authlink button-primary tl-client-grant-button&tag=button', false );
			$grant_container = 'tl-' . esc_attr( $this->config->ns() ) . '-auth__actions';
		}

		$content = array(
			'ns'                      => $this->config->ns(),
			'has_access_class'        => $this->get_support_users() ? 'has-access' : 'grant-access',
			'notices'                 => $this->get_notices_html(),
			'header'                  => $this->get_header_html(),
			'intro'                   => $this->get_intro(),
			'auth_header'             => $this->get_auth_header_html(),
			'details'                 => $this->get_details_html() . ( $agent_screen ? self::AGENT_CODE_SLOT : '' ),
			'response'                => $response_html,
			'actions'                 => $actions_html,
			'actions_container_class' => $grant_container,
			'secured_by_trustedlogin' => sprintf(
				'<a href="%1$s" target="_blank" rel="noopener" aria-label="%2$s"><span class="trustedlogin-logo-medium"></span>%3$s</a>',
				esc_url( self::SECURED_BY_EXPLAINER_URL ),
				esc_attr__( 'What is TrustedLogin?', 'trustedlogin' ),
				esc_html__( 'Secured by TrustedLogin', 'trustedlogin' )
			),
			'footer'                  => $this->get_footer_html(),
			'reference'               => $this->get_reference_html(),
			'admin_debug'             => $this->get_admin_debug_html(),
			'terms_of_service'        => $this->get_terms_of_service_html(),
			'agent_option'            => ( $agent_screen && ! $preflight_error ) ? self::AGENT_OPTION_SLOT : '',
		);

		$auth_screen_template = '
			<div class="tl-{{ns}}-auth tl-{{ns}}-{{has_access_class}}">
				{{header}}
				<section class="tl-{{ns}}-auth__body">
					<h2 class="tl-{{ns}}-auth__intro">{{intro}}</h2>
					<div class="tl-{{ns}}-auth__content">
						<header class="tl-{{ns}}-auth__header">
							{{auth_header}}
						</header>
						<div class="tl-{{ns}}-auth__details">
							{{details}}
						</div>
						{{response}}
						{{notices}}
						{{agent_option}}
						<div class="{{actions_container_class}}">
							{{actions}}
						</div>
						{{terms_of_service}}
					</div>
					<div class="tl-{{ns}}-auth__secured_by">{{secured_by_trustedlogin}}</div>
				</section>
				<footer class="tl-{{ns}}-auth__footer">
					{{footer}}
					{{reference}}
				</footer>
				{{admin_debug}}
			</div>';

		/**
		 * Filter trustedlogin/{ns}/template/auth
		 *
		 * @since 1.0.0
		 *
		 * @param string $output_template The Auth form HTML
		 */
		$auth_screen_template = apply_filters( 'trustedlogin/' . $this->config->ns() . '/template/auth', $auth_screen_template );

		if ( ! $agent_screen ) {
			return $this->prepare_output( $auth_screen_template, $content );
		}

		// Support logins move into the shared access list above the form. The popup has no list.
		if ( $is_popup ) {
			$top_html = $agent_screen->popup_top_html();
		} else {
			$content['auth_header'] = '';

			$top_html = $agent_screen->top_html( $this->get_access_rows(), $this->get_revoke_all_url() );
		}

		$form_html = $this->prepare_output( $auth_screen_template, $content );
		$form_html = str_replace( self::AGENT_CODE_SLOT, $agent_screen->agent_code_html(), $form_html );

		// The agent option holds form fields, so it is added after the
		// template is filtered through wp_kses(). A template without the
		// slot gets the option above the form.
		if ( '' !== $content['agent_option'] ) {
			$option_html = $agent_screen->grant_option_html( (bool) $this->get_support_users() );

			if ( false !== strpos( $form_html, self::AGENT_OPTION_SLOT ) ) {
				$form_html = str_replace( self::AGENT_OPTION_SLOT, $option_html, $form_html );
			} else {
				$top_html .= $option_html;
			}
		}

		return $top_html . $form_html;
	}

	/**
	 * Support logins as rows of the shared access list.
	 *
	 * @since 1.13.0
	 *
	 * @return array[] Each row: title, meta, expires, actions (HTML).
	 */
	private function get_access_rows() {
		$rows = array();

		foreach ( $this->get_support_users() as $support_user ) {
			$creator_id = get_user_option( $this->support_user->created_by_meta_key, $support_user->ID ); // @phpstan-ignore-line
			$creator    = $creator_id ? get_user_by( 'id', $creator_id ) : false;
			// translators: %d is the ID of the user who created the support session. The user can't be found; only the User ID is known.
			$creator_name = ( $creator && $creator->exists() ) ? $creator->display_name : sprintf( __( 'Unknown (User #%d)', 'trustedlogin' ), $creator_id );

			$revoke_url = $this->support_user->get_revoke_url( $support_user );

			$actions = $this->generate_button( 'size=normal&class=button&tag=button', false );
			if ( $revoke_url ) {
				$actions .= sprintf( '<a href="%1$s" class="button button-link-delete tl-client-revoke-button">%2$s</a>', esc_url( $revoke_url ), esc_html__( 'Revoke Access', 'trustedlogin' ) );
			}

			$rows[] = array(
				'title'   => $support_user->display_name,
				// translators: %1$s is how long ago access was created, %2$s the display name of the user who granted it.
				'meta'    => sprintf( __( 'Created %1$s ago by %2$s', 'trustedlogin' ), human_time_diff( strtotime( $support_user->user_registered ) ), $creator_name ),
				'expires' => (int) $this->support_user->get_expiration( $support_user ),
				'actions' => $actions,
			);
		}

		return $rows;
	}

	/**
	 * URL that revokes every support login, for users who may delete users.
	 *
	 * @since 1.13.0
	 *
	 * @return string Empty when the user may not revoke support logins.
	 */
	private function get_revoke_all_url() {
		if ( ! current_user_can( 'delete_users' ) ) {
			return '';
		}

		return (string) $this->support_user->get_revoke_url( 'all' );
	}

	/**
	 * Returns the support users, read once per Grant Access screen render.
	 *
	 * @since 1.11.0
	 *
	 * @return \WP_User[]
	 */
	private function get_support_users() {

		if ( isset( self::$support_users[ $this->config->ns() ] ) ) {
			return self::$support_users[ $this->config->ns() ];
		}

		return $this->support_user->get_all();
	}

	/**
	 * Returns the HTML for the header of the Auth screen, which includes the vendor logo.
	 *
	 * @since 1.5.0
	 *
	 * @return string
	 */
	private function get_header_html() {

		if ( $this->is_login_screen() ) {
			return '';
		}

		$header_template = '
			<header class="tl-{{ns}}-auth__header__top">
				<div class="tl-{{ns}}-auth__logo">{{logo}}</div>
			</header>';

		$variables = array(
			'ns'   => $this->config->ns(),
			'logo' => $this->get_logo_html(),
		);

		return $this->prepare_output( $header_template, $variables );
	}

	/**
	 * Returns the HTML for the optional Terms of Service agreement text & link.
	 *
	 * @since 1.6.0
	 *
	 * @return string Empty if `terms_of_service/url` setting is not set.
	 */
	private function get_terms_of_service_html() {

		$terms_of_service_url = $this->config->get_setting( 'terms_of_service/url' );

		if ( ! $terms_of_service_url ) {
			return '';
		}

		/**
		 * Filter trustedlogin/{ns}/template/auth/terms_of_service/anchor.
		 *
		 * @since 1.6.0
		 * @param string $tos_anchor The text of the link to the Terms of Service.
		 */
		$tos_anchor = apply_filters( 'trustedlogin/' . $this->config->ns() . '/template/auth/terms_of_service/anchor', esc_html__( 'Terms of Service', 'trustedlogin' ) );

		$tos_link_template = '<a href="{{url}}" target="_blank" rel="noopener noreferrer">{{anchor}}</a>';

		$tos_link_variables = array(
			'url'    => esc_url( $terms_of_service_url ),
			'anchor' => esc_html( $tos_anchor ),
		);

		$terms_of_service_template = '
			<div class="tl-{{ns}}-auth__tos">
				<p>{{tos_text}}</p>
			</div>';

		$variables = array(
			'ns'       => $this->config->ns(),
			'tos_text' => esc_html__( 'By granting access, you agree to the {{tos_link}}.', 'trustedlogin' ),
			'tos_link' => $this->prepare_output( $tos_link_template, $tos_link_variables ),
		);

		return $this->prepare_output( $terms_of_service_template, $variables );
	}

	/**
	 * Shows the current site URL and, if passed as $_GET['ref'], a support reference ID
	 *
	 * @since 1.5.0
	 *
	 * @return string Empty string if there is no reference or if the `trustedlogin/{ns}/template/auth/display_reference` filter returns false.
	 */
	private function get_reference_html() {

		$reference_id = Client::get_reference_id();

		if ( null === $reference_id ) {
			return '';
		}

		/**
		 * Filter trustedlogin/{ns}/template/auth/display_reference
		 *
		 * Used to hide or show the reference ID in the auth screen template.
		 *
		 * @since 1.3
		 *
		 * @param bool $display_reference Whether to display the reference ID on the auth screen. Default: true.
		 * @param bool $is_login_screen Whether the auth form is being displayed on the login screen.
		 * @param string $ref The reference ID.
		 */
		$display_reference = apply_filters( 'trustedlogin/' . $this->config->ns() . '/template/auth/display_reference', true, $this->is_login_screen(), $reference_id );

		if ( ! $display_reference ) {
			return '';
		}

		$template = '<div class="tl-{{ns}}-auth__ref"><p><span class="tl-{{ns}}-auth_ref__id">{{reference_text}}</span></p></div>';

		$content = array(
			// translators: %s is the reference ID.
			'reference_text' => sprintf( esc_html__( 'Reference #%s', 'trustedlogin' ), $reference_id ),
			'ns'             => $this->config->ns(),
			'site_url'       => esc_html( str_replace( array( 'https://', 'http://' ), '', get_site_url() ) ),
		);

		return $this->prepare_output( $template, $content );
	}

	/**
	 * Returns the HTML for the intro section of the Auth screen (e.g. "Grant Acme Widgets access to this site.")
	 *
	 * @since 1.5.0
	 *
	 * @return string
	 */
	private function get_intro() {

		$has_access = $this->get_support_users();

		if ( $has_access ) {
			foreach ( $has_access as $access ) {
				// translators: %1$s is replaced with the name of the software developer (e.g. "Acme Widgets"). %2$s is the amount of time remaining for access ("1 week").
				$intro = sprintf( esc_html__( '%1$s has site access that expires in %2$s.', 'trustedlogin' ), '<a href="' . esc_url( $this->config->get_setting( 'vendor/website' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $this->config->get_setting( 'vendor/title' ) ) . '</a>', str_replace( ' ', '&nbsp;', $this->support_user->get_expiration( $access, true, false ) ) );
			}

			return $intro;
		}

		if ( $this->is_login_screen() ) {
			// translators: %1$s is replaced with the name of the software developer (e.g. "Acme Widgets").
			$intro = sprintf( esc_html__( '%1$s would like support access to this site.', 'trustedlogin' ), '<a href="' . esc_url( $this->config->get_setting( 'vendor/website' ) ) . '">' . esc_html( $this->config->get_display_name() ) . '</a>' );
		} else {
			// translators: %1$s is replaced with the name of the software developer (e.g. "Acme Widgets").
			$intro = sprintf( esc_html__( 'Grant %1$s access to this site.', 'trustedlogin' ), '<a href="' . esc_url( $this->config->get_setting( 'vendor/website' ) ) . '">' . esc_html( $this->config->get_display_name() ) . '</a>' );
		}

		return $intro;
	}

	/**
	 * Returns whether sending support ticket to the vendor is enabled.
	 *
	 * @since 1.5.0
	 * @return bool
	 */
	private function is_create_ticket_enabled() {

		// There's already an existing ticket; no need to create another one.
		if ( Client::get_reference_id() ) {
			return false;
		}

		return $this->may_have_webhook_url() && $this->config->get_setting( 'webhook/create_ticket', false );
	}

	/**
	 * Returns whether sending debug data to the support vendor is enabled.
	 *
	 * @since 1.5.0
	 * @return bool
	 */
	private function is_debug_data_enabled() {
		return $this->may_have_webhook_url() && $this->config->get_setting( 'webhook/debug_data', false );
	}

	/**
	 * Whether a webhook may fire for this grant. True before the first grant
	 * has synced, when the dashboard URL is not known yet.
	 *
	 * @since 1.11.0
	 *
	 * @return bool
	 */
	private function may_have_webhook_url() {
		return '' !== Remote::get_webhook_url( $this->config ) || Remote::is_webhook_url_unknown( $this->config );
	}

	/**
	 * Returns the HTML for the details section, which includes the roles, capabilities, and expiration details.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	private function get_details_html() {

		$has_access = $this->get_support_users();

		// Has access.
		if ( $has_access ) {
			$output_template  = '';
			$output_template .= '{{users_table}}';
			$content          = array(
				'users_table' => $this->output_support_users( false ),
			);

			return $this->prepare_output( $output_template, $content, false );
		}

		$ns = $this->config->ns();

		// translators: %s is replaced with the name of the software developer (e.g. "Acme Widgets").
		$access_summary = sprintf( esc_html__( 'This will allow %s to:', 'trustedlogin' ), '<strong>{{name}}</strong>' );

		$output_template = '
				<p><span class="dashicons dashicons-info-outline dashicons--small"></span> ' . $access_summary . '</p>
				<div class="tl-{{ns}}-auth__roles">
					<h2>
						<span class="dashicons dashicons-admin-users dashicons--large"></span>{{roles_summary}}
					</h2>
					{{caps}}
				</div>
				<div class="tl-{{ns}}-auth__expire">
					<h2>
						<span class="dashicons dashicons-clock dashicons--large"></span>{{expire_summary}}{{expire_desc}}
					</h2>
				</div>
			';

		if ( $this->is_create_ticket_enabled() ) {
			$message_summary = sprintf(
				'<span
					class="tl-{{ns}}-toggle"
					data-toggle=".tl-{{ns}}-ticket__fields">
						%s <span class="dashicons dashicons--small dashicons-arrow-down-alt2"></span>
				</span>',
				esc_html__( 'Include a message for support?', 'trustedlogin' )
			);

			$message_fields = sprintf(
				'
				<fieldset class="tl-{{ns}}-ticket__fields hidden">
					<textarea
						class="tl-{{ns}}-ticket-field__message large-text"
						id="tl-{{ns}}-ticket-message"
						placeholder="%s"
						cols="50"
						rows="8"
					></textarea>
				</fieldset>
			',
				esc_html__( 'Please describe the issue you are having.', 'trustedlogin' )
			);

			$output_template .= $this->prepare_output(
				'<div class="tl-{{ns}}-ticket">
					<h2>
						<span class="dashicons dashicons-format-chat dashicons--large"></span>
						{{message_summary}}
					</h2>
					{{message_fields}}
				</div>',
				array(
					'ns'              => $ns,
					'message_summary' => $this->prepare_output( $message_summary, array( 'ns' => $ns ) ),
					'message_fields'  => $this->prepare_output( $message_fields, array( 'ns' => $ns ) ),
				)
			);
		}

		if ( $this->is_debug_data_enabled() ) {
			$output_template .= '
				<div class="tl-{{ns}}-auth__debug">
					{{debug_data_consent}}
				</div>';
		}

		// translators: %s is replaced with the of time that the login will be active for (e.g. "1 week").
		$expire_summary = sprintf( esc_html__( 'Access this site for %s.', 'trustedlogin' ), '<strong>' . human_time_diff( 0, $this->config->get_setting( 'decay' ) ) . '</strong>' );

		// translators: %s is replaced by the amount of time that the login will be active for (e.g. "1 week").
		$expire_desc = '<small>' . sprintf( esc_html__( 'Access auto-expires in %s. You may revoke access at any time.', 'trustedlogin' ), human_time_diff( 0, $this->config->get_setting( 'decay' ) ) ) . '</small>';

		$cloned_role = translate_user_role( ucfirst( $this->config->get_setting( 'role' ) ) );

		if ( $this->config->get_setting( 'clone_role' ) ) {

			// translators: %s is replaced with the name of the role (e.g. "Administrator").
			$roles_summary = sprintf( esc_html__( 'Create a user with a role based on %s.', 'trustedlogin' ), '<strong>' . $cloned_role . '</strong>' );

			if ( $this->config->get_setting( 'caps/add' ) || $this->config->get_setting( 'caps/remove' ) ) {
				$roles_summary .= sprintf( '<small class="tl-' . $ns . '-toggle" data-toggle=".tl-' . $ns . '-auth__role-container">%s <span class="dashicons dashicons--small dashicons-arrow-down-alt2"></span></small>', esc_html__( 'View modified role capabilities', 'trustedlogin' ) );
			}
		} else {

			// translators: %s is replaced with the name of the role (e.g. "Administrator").
			$roles_summary = sprintf( esc_html__( 'Create a user with a role of %s.', 'trustedlogin' ), '<strong>' . $cloned_role . '</strong>' );
		}

		$content = array(
			'ns'                 => $ns,
			'name'               => $this->config->get_display_name(),
			'expire_summary'     => $expire_summary,
			'expire_desc'        => $expire_desc,
			'debug_data_consent' => $this->get_debug_data_consent_html(),
			'roles_summary'      => $roles_summary,
			'caps'               => $this->get_caps_html(),
		);

		return $this->prepare_output( $output_template, $content );
	}

	/**
	 * Get the HTML for the debug data consent checkbox.
	 *
	 * Only shown when the webhook/debug_data setting is true and a webhook may fire ({@see Form::may_have_webhook_url()}).
	 *
	 * @since 1.4.0
	 *
	 * @return string
	 */
	private function get_debug_data_consent_html() {

		// translators: [link] and [/link] are replaced with a link to the Site Health page. Do not translate.
		$output = sprintf(
			'<h2><label><input type="checkbox" id="tl-{{ns}}-debug-data-consent" class="tl-{{ns}}-auth__checkbox--large" /> %s</label></h2>',
			strtr(
				esc_html__( 'Include the [link]Site Health[/link] troubleshooting report', 'trustedlogin' ),
				array(
					'[link]'  => '<a href="' . esc_url( admin_url( 'site-health.php?tab=debug' ) ) . '">',
					'[/link]' => '</a>',
				)
			)
		);

		$content = array(
			'ns' => $this->config->ns(),
		);

		return $this->prepare_output( $output, $content );
	}

	/**
	 * Get role capabilities HTML the Auth form
	 *
	 * @since 1.5.0
	 *
	 * @return string Empty string if there are no caps defined. Otherwise, HTML of caps in lists.
	 */
	private function get_caps_html() {

		$added   = $this->config->get_setting( 'caps/add' );
		$removed = $this->config->get_setting( 'caps/remove' );

		$caps  = '';
		$caps .= $this->get_caps_section( $added, __( 'Additional capabilities:', 'trustedlogin' ), 'dashicons-yes-alt' );
		$caps .= $this->get_caps_section( $removed, __( 'Removed capabilities:', 'trustedlogin' ), 'dashicons-dismiss' );

		if ( empty( $caps ) ) {
			return $caps;
		}

		return '<div class="tl-' . $this->config->ns() . '-auth__role-container hidden">' . $caps . '</div>';
	}

	/**
	 * Generate additional/removed capabilities sections.
	 *
	 * @since 1.5.0
	 *
	 * @param array  $caps_array Associative array of cap => reason why cap is set.
	 * @param string $heading Text to show for the heading of the caps section.
	 * @param string $dashicon CSS class for the specific dashicon.
	 *
	 * @return string
	 */
	private function get_caps_section( $caps_array, $heading = '', $dashicon = '' ) {

		$caps_array = array_filter( (array) $caps_array, array( $this->config, 'is_not_null' ) );

		if ( empty( $caps_array ) ) {
			return '';
		}

		$output  = '';
		$output .= '<div>';
		$output .= '<h3>' . esc_html( $heading ) . '</h3>';
		$output .= '<ul>';

		foreach ( (array) $caps_array as $cap => $reason ) {
			$dashicon = '<span class="dashicons ' . esc_attr( $dashicon ) . ' dashicons--small"></span>';
			$reason   = empty( $reason ) ? '' : '<small>' . esc_html( $reason ) . '</small>';
			$output  .= sprintf( '<li>%s<span class="code">%s</span>%s</li>', $dashicon, esc_html( $cap ), $reason );
		}

		$output .= '</ul>';
		$output .= '</div>';

		return $output;
	}

	/**
	 * Generates HTML for notices about current server environment perhaps not being accessible.
	 *
	 * @since 1.5.0
	 *
	 * @return string
	 */
	private function get_notices_html() {

		if ( ! function_exists( 'wp_get_environment_type' ) ) {
			return '';
		}

		if ( in_array( wp_get_environment_type(), array( 'staging', 'production' ), true ) ) {
			return '';
		}

		if ( defined( 'TRUSTEDLOGIN_DISABLE_LOCAL_NOTICE' ) && TRUSTEDLOGIN_DISABLE_LOCAL_NOTICE ) {
			return '';
		}

		$notice_template = '
			<div class="inline notice notice-alt notice-warning">
				<h3>{{local_site}}</h3>
				<p>{{need_access}} <a href="{{about_live_access_url}}" target="_blank" rel="noopener noreferrer">{{learn_more}}</a></p>
			</div>';

		$content = array(
			// translators: %s is replaced with the name of the software developer (e.g. "Acme Widgets").
			'local_site'            => sprintf( esc_html__( '%s support may not be able to access this site.', 'trustedlogin' ), $this->config->get_setting( 'vendor/title' ) ),
			'need_access'           => esc_html__( 'This website is running in a local development environment. To provide support, we must be able to access your site using a publicly-accessible URL.', 'trustedlogin' ),
			'about_live_access_url' => esc_url( $this->config->get_setting( 'vendor/about_live_access_url', self::ABOUT_LIVE_ACCESS_URL ) ),
			'learn_more'            => esc_html__( 'Learn more.', 'trustedlogin' ),
		);

		return $this->prepare_output( $notice_template, $content );
	}

	/**
	 * Returns the logo HTML shown at the top of the Auth form.
	 *
	 * @since 1.5.0
	 *
	 * @return string
	 */
	private function get_logo_html() {

		$logo_url = $this->config->get_setting( 'vendor/logo_url' );

		$logo_output = '';

		if ( ! empty( $logo_url ) ) {
			$logo_output = sprintf(
				'<a href="%1$s" title="%2$s" target="_blank" rel="noreferrer noopener"><img src="%3$s" alt="%4$s" /></a>',
				esc_url( $this->config->get_setting( 'vendor/website' ) ),
				// translators: %s is replaced with the name of the software developer (e.g. "Acme Widgets").
				sprintf( esc_attr__( 'Visit the %s website (opens in a new tab)', 'trustedlogin' ), esc_attr( $this->config->get_setting( 'vendor/title' ) ) ),
				esc_attr( $this->config->get_setting( 'vendor/logo_url' ) ),
				esc_attr( $this->config->get_setting( 'vendor/title' ) )
			);
		}

		return $logo_output;
	}

	/**
	 * Returns the HTML for the footer in the Auth form
	 *
	 * @since 1.5.0
	 *
	 * @return string
	 */
	private function get_footer_html() {

		$support_url = $this->config->get_setting( 'vendor/support_url' );

		$reference_id = Client::get_reference_id();

		if ( $reference_id ) {
			$support_args = array(
				'tl'  => Client::VERSION,
				'ref' => $reference_id,
				'ns'  => $this->config->ns(),
			);

			$support_url = add_query_arg( $support_args, $support_url );
		}

		$footer_links = array(
			esc_html__( 'Learn about TrustedLogin', 'trustedlogin' )                    => self::ABOUT_TL_URL,
			// translators: %s is replaced with the name of the software developer (e.g. "Acme Widgets").
			sprintf( __( 'Visit %s support', 'trustedlogin' ), $this->config->get_setting( 'vendor/title' ) ) => $support_url,
		);

		/**
		 * Filter trustedlogin/{ns}/template/auth/footer_links
		 *
		 * Used to add/remove Footer Links on grantlink page
		 *
		 * @since 1.0.0
		 *
		 * @param array $footer_links Array of links to show in auth footer (Key is anchor text; Value is URL)
		 */
		$footer_links = apply_filters( 'trustedlogin/' . $this->config->ns() . '/template/auth/footer_links', $footer_links );

		$footer_links_output = '';
		foreach ( $footer_links as $text => $link ) {
			$footer_links_output .= sprintf(
				'<li><a href="%1$s" target="_blank">%2$s</a></li>',
				esc_url( $link ),
				esc_html( $text )
			);
		}

		$footer_output = '';
		if ( ! empty( $footer_links_output ) ) {
			$footer_output = sprintf( '<ul>%1$s</ul>', $footer_links_output );
		}

		return $footer_output;
	}

	/**
	 * Reduces a host to its last two labels (`….pipedream.net`). IP addresses
	 * and two-label hosts are returned unchanged.
	 *
	 * @since 1.11.0
	 *
	 * @param string $host Host name.
	 *
	 * @return string
	 */
	private static function mask_host( $host ) {

		$labels = explode( '.', $host );
		$is_ip  = false !== filter_var( $host, FILTER_VALIDATE_IP );

		if ( $is_ip || count( $labels ) <= 2 ) {
			return $host;
		}

		return '….' . implode( '.', array_slice( $labels, -2 ) );
	}

	/**
	 * Returns the HTML for helpful debug info in the Auth form.
	 *
	 * Only shown if ?debug is present in the URL and the user has `manage_options` capability.
	 *
	 * @since 1.5.0
	 *
	 * @return string
	 */
	private function get_admin_debug_html() {

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['debug'] ) ) {
			return '';
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return '';
		}

		$remote     = new Remote( $this->config, $this->logging );
		$encryption = new Encryption( $this->config, $remote, $this->logging );

		// Build a safe log download URL. When ABSPATH is not a prefix
		// of the resolved log path (logs symlinked outside the
		// webroot, ABSPATH normalized differently on the host),
		// suppress the URL entirely rather than leaking the raw
		// filesystem path as a URL component to anyone screen-sharing
		// this page.
		$log_path = (string) $this->logging->get_log_file_path();
		$log_url  = 0 === strpos( $log_path, ABSPATH )
			? get_site_url() . '/' . substr( $log_path, strlen( ABSPATH ) )
			: '';

		// API and License keys are real secrets. The page is gated on
		// manage_options, but admins screen-share the debug surface
		// to support more often than is comfortable. Mask everything
		// but the last 4 chars so a glance can confirm "yes, the
		// expected key" without exposing the full credential.
		$api_key     = (string) $this->config->get_setting( 'auth/api_key' );
		$license_key = (string) $this->config->get_setting( 'auth/license_key' );
		$mask        = function ( $value, $tail = 4 ) {
			$value = (string) $value;
			$len   = strlen( $value );
			if ( $len <= $tail ) {
				return str_repeat( '•', $len );
			}
			return str_repeat( '•', $len - $tail ) . substr( $value, -$tail );
		};

		// Webhook URLs are bearer secrets, and some providers put the secret
		// in a subdomain, so only the parent domain is shown.
		$webhook_url        = Remote::get_webhook_url( $this->config );
		$config_webhook_url = Remote::get_config_webhook_url( $this->config );
		$webhook_domain     = self::mask_host( Remote::redact_url( $webhook_url ) );

		if ( '' === $webhook_url ) {
			$webhook_row = '<code>' . esc_html_x( '(Empty)', 'Webhook URL in the debug panel when none is set', 'trustedlogin' ) . '</code>';
		} elseif ( '' !== $config_webhook_url ) {
			$webhook_source = esc_html_x( 'from Config (deprecated)', 'Where the webhook URL in the debug panel is set', 'trustedlogin' );
			$webhook_row    = sprintf( '<code>%s</code> (%s)', esc_html( $webhook_domain ), $webhook_source );
		} else {
			$webhook_source = esc_html_x( 'from the TrustedLogin dashboard', 'Where the webhook URL in the debug panel is set', 'trustedlogin' );
			$webhook_row    = sprintf( '<code>%s</code> (%s)', esc_html( $webhook_domain ), $webhook_source );
		}

		$items = array(
			esc_html__( 'TrustedLogin Status', 'trustedlogin' ) => sprintf( '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', esc_url( 'https://status.trustedlogin.com' ), is_wp_error( wp_remote_request( 'https://app.trustedlogin.com/api/status' ) ) ? esc_html__( 'Offline', 'trustedlogin' ) : esc_html__( 'Online', 'trustedlogin' ) ),
			esc_html__( 'API Key', 'trustedlogin' )     => sprintf( '<code>%s</code>', esc_html( $mask( $api_key ) ) ),
			esc_html__( 'License Key', 'trustedlogin' ) => sprintf( '<code>%s</code>', esc_html( $mask( $license_key ) ) ),
			esc_html__( 'Log URL', 'trustedlogin' )     => '' === $log_url
				? esc_html__( '(Log path is outside ABSPATH; not exposing as URL.)', 'trustedlogin' )
				: sprintf( '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', esc_url( $log_url ), esc_html__( 'Download the log', 'trustedlogin' ) ),
			esc_html__( 'Log Level', 'trustedlogin' )   => esc_html( (string) $this->config->get_setting( 'logging/threshold', __( '(Default)', 'trustedlogin' ) ) ),
			esc_html__( 'Webhook URL', 'trustedlogin' ) => $webhook_row,
			esc_html__( 'Vendor Public Key', 'trustedlogin' ) => sprintf( '<code>%s</code> (<a href="%s" target="_blank">%s</a>)', esc_html( (string) $encryption->get_vendor_public_key() ), esc_url( (string) $encryption->get_remote_encryption_key_url() ), esc_html__( 'Verify key', 'trustedlogin' ) ),
		);

		$debugging_info = '';
		foreach ( $items as $label => $value ) {
			// $label was already wp-i18n'd through esc_html__; $value
			// was escape-at-source above. The wrapping <p><strong>
			// is the only added markup.
			$debugging_info .= sprintf( '<p><strong>%s</strong>: %s</p>', $label, $value );
		}

		// Strip secrets from the raw config dump that follows. Even on
		// a manage_options-gated screen, the print_r blob is the most
		// likely thing to end up in a paste to support; replacing the
		// known-secret keys' values keeps the structural debug value
		// (which fields are set, which aren't) without leaking the
		// secrets themselves.
		$config_dump = $this->config->get_settings();
		array_walk_recursive(
			$config_dump,
			function ( &$value, $key ) use ( $mask ) {
				if ( in_array( $key, array( 'api_key', 'license_key', 'public_key', 'private_key', 'secret', 'password' ), true ) ) {
					$value = $mask( $value );
				}
			}
		);

		$debugging_output = '<div class="tl-{{ns}}-auth__admin_debugging">
            <h3>{{debugging_label}}</h3>
            {{debugging_info}}

            <h3>{{tl_config_label}}</h3>
            {{tl_config}}
        </div>';

		return $this->prepare_output(
			$debugging_output,
			array(
				'ns'              => $this->config->ns(),
				'debugging_label' => esc_html__( 'Debugging Info', 'trustedlogin' ),
				'debugging_info'  => $debugging_info,
				'tl_config_label' => esc_html__( 'TrustedLogin Config', 'trustedlogin' ),
				'tl_config'       => '<pre>' . esc_html( print_r( $config_dump, true ) ) . '</pre>', // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
			)
		);
	}

	/**
	 * Replace placeholders in a template with content.
	 *
	 * @since 1.5.0
	 *
	 * @param string $template The template to use for the output.
	 * @param array  $content  The content to replace in the template.
	 * @param bool   $wp_kses Whether to run the output through wp_kses.
	 *
	 * @return string
	 */
	private function prepare_output( $template, $content, $wp_kses = true ) {

		$output_html = $template;

		foreach ( $content as $key => $value ) {
			$output_html = str_replace( '{{' . $key . '}}', $value, $output_html );
		}

		if ( $wp_kses ) {

			// Allow SVGs for logos.
			$allowed_protocols   = wp_allowed_protocols();
			$allowed_protocols[] = 'data';

			$output_html = wp_kses(
				$output_html,
				array(
					'a'        => array(
						'class'             => array(),
						'id'                => array(),
						'href'              => array(),
						'title'             => array(),
						'rel'               => array(),
						'target'            => array(),
						'aria-role'         => array(),
						'aria-label'        => array(),
						'data-toggle'       => array(),
						'data-access'       => array(),
						'data-tl-namespace' => array(),
					),
					'img'      => array(
						'class' => array(),
						'id'    => array(),
						'src'   => array(),
						'href'  => array(),
						'alt'   => array(),
						'title' => array(),
					),
					'span'     => array(
						'class'       => array(),
						'id'          => array(),
						'title'       => array(),
						'data-toggle' => array(),
						'style'       => array(),
					),
					'label'    => array(
						'class' => array(),
						'id'    => array(),
						'for'   => array(),
					),
					'code'     => array(
						'class' => array(),
						'id'    => array(),
					),
					'tt'       => array(
						'class' => array(),
						'id'    => array(),
					),
					'pre'      => array(
						'class' => array(),
						'id'    => array(),
					),
					'table'    => array(
						'class' => array(),
						'id'    => array(),
					),
					'thead'    => array(),
					'tfoot'    => array(),
					'td'       => array(
						'class'   => array(),
						'id'      => array(),
						'colspan' => array(),
					),
					'th'       => array(
						'class'   => array(),
						'id'      => array(),
						'colspan' => array(),
						'scope'   => array(),
					),
					'ul'       => array(
						'class' => array(),
						'id'    => array(),
					),
					'li'       => array(
						'class' => array(),
						'id'    => array(),
					),
					'p'        => array(
						'class' => array(),
						'id'    => array(),
					),
					'h1'       => array(
						'class' => array(),
						'id'    => array(),
					),
					'h2'       => array(
						'class' => array(),
						'id'    => array(),
					),
					'h3'       => array(
						'class' => array(),
						'id'    => array(),
						'style' => array(),
					),
					'h4'       => array(
						'class' => array(),
						'id'    => array(),
					),
					'h5'       => array(
						'class' => array(),
						'id'    => array(),
					),
					'div'      => array(
						'class'                => array(),
						'id'                   => array(),
						'role'                 => array(),
						'aria-live'            => array(),
						'data-preflight-error' => array(),
						'style'                => array(),
					),
					'small'    => array(
						'class'       => array(),
						'id'          => array(),
						'data-toggle' => array(),
					),
					'header'   => array(
						'class' => array(),
						'id'    => array(),
					),
					'footer'   => array(
						'class' => array(),
						'id'    => array(),
					),
					'section'  => array(
						'class' => array(),
						'id'    => array(),
					),
					'br'       => array(),
					'strong'   => array(),
					'em'       => array(),
					'fieldset' => array(
						'class' => array(),
						'id'    => array(),
					),
					'input'    => array(
						'class'      => array(),
						'id'         => array(),
						'type'       => array( 'text' ),
						'value'      => array(),
						'size'       => array(),
						'aria-live'  => array(),
						'aria-label' => array(),
						'style'      => array(),
					),
					'textarea' => array(
						'class'       => array(),
						'id'          => array(),
						'rows'        => array(),
						'cols'        => array(),
						'placeholder' => array(),
					),
					'button'   => array(
						'class'             => array(),
						'id'                => array(),
						'aria-live'         => array(),
						'style'             => array(),
						'title'             => array(),
						// `type` is needed to keep the rendered `<button>`
						// from defaulting to `submit` and breaking out of
						// any wrapping form. `data-access` drives the
						// extend-vs-grant copy in the JS click handler.
						// `data-tl-namespace` lets the delegated handler
						// resolve the right config when multiple TL plugins
						// coexist on a single page.
						'type'              => array( 'button' ),
						'data-access'       => array(),
						'data-tl-namespace' => array(),
					),
				),
				$allowed_protocols
			);
		}

		return $output_html;
	}

	/**
	 * Output the TrustedLogin Button and required scripts
	 *
	 * Returns an empty string when {@see Client::is_wp_supported()} is false.
	 *
	 * @since 1.0.0
	 *
	 * @param array|string $atts {@see get_button()} for configuration array.
	 * @param bool         $print_and_return Should results be printed and returned (true) or only returned (false).
	 *
	 * @return string the HTML output
	 */
	public function generate_button( $atts = array(), $print_and_return = true ) {

		if ( ! current_user_can( 'create_users' ) || ! Client::is_wp_supported() ) {
			return '';
		}

		if ( ! wp_script_is( 'trustedlogin-' . $this->config->ns(), 'registered' ) ) {
			$this->logging->log( 'JavaScript is not registered. Make sure `trustedlogin` handle is added to "no-conflict" plugin settings.', __METHOD__, 'error' );
		}

		if ( ! wp_style_is( 'trustedlogin-' . $this->config->ns(), 'registered' ) ) {
			$this->logging->log( 'Style is not registered. Make sure `trustedlogin` handle is added to "no-conflict" plugin settings.', __METHOD__, 'error' );
		}

		// Still enqueue the style, since the button may be generated separately from the auth page.
		wp_enqueue_style( 'trustedlogin-' . $this->config->ns() );

		$button_settings = array(
			'vendor'        => $this->config->get_setting( 'vendor' ),
			'ajaxurl'       => admin_url( 'admin-ajax.php' ),
			'_nonce'        => wp_create_nonce( 'tl_nonce-' . get_current_user_id() ),
			'lang'          => $this->translations(),
			'debug'         => $this->logging->is_enabled(),
			'selector'      => '.button-trustedlogin-' . $this->config->ns(),
			'reference_id'  => Client::get_reference_id(),
			// The JS assigns this to location.href, so it must not be HTML-escaped: esc_url() turns `&` into `&#038;` and drops every argument after the first.
			'query_string'  => esc_url_raw(
				remove_query_arg(
					array(
						Endpoint::REVOKE_SUPPORT_QUERY_PARAM,
						'_wpnonce',
					)
				)
			),
			'create_ticket' => $this->is_create_ticket_enabled(),
		);

		// Multi-namespace coexistence: when two TrustedLogin-using
		// plugins render their buttons on the same page, the legacy
		// wp_localize_script(..., 'tl_obj', ...) emits two competing
		// `var tl_obj = {...};` blobs and the second one wins — so the
		// first vendor's click handler dispatches to the wrong AJAX
		// action. The fix is a single shared root, namespaced by ns.
		// The companion JS reads window.trustedLogin[ns] and the
		// rendered button carries `data-tl-namespace` so the delegated
		// click handler can resolve the right config per click.
		$inline = sprintf(
			'window.trustedLogin = window.trustedLogin || {}; window.trustedLogin[%s] = %s;',
			wp_json_encode( $this->config->ns() ),
			wp_json_encode( $button_settings )
		);
		wp_add_inline_script( 'trustedlogin-' . $this->config->ns(), $inline, 'before' );

		wp_enqueue_script( 'trustedlogin-' . $this->config->ns() );

		$return = $this->get_button( $atts );

		if ( $print_and_return ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo $return;
		}

		return $return;
	}

	/**
	 * Generates HTML for a TrustedLogin Grant Access button
	 *
	 * @since 1.5.0
	 *
	 * @param array $atts {
	 * Settings for the button.
	 * @type string $text Button text to grant access. Sanitized using esc_html(). Default: "Grant %s Access"
	 *                      (%s replaced with vendor/title setting)
	 * @type string $exists_text Button text when vendor already has a support account. Sanitized using esc_html().
	 *                      Default: "Extend %s Access" (%s replaced with vendor/title setting)
	 * @type string $size WordPress CSS button size. Options: 'small', 'normal', 'large', 'hero'. Default: "hero"
	 * @type string $class CSS class added to the button. Default: "button-primary"
	 * @type string $tag Tag used to display the button. Options: 'a', 'button', 'span'. Default: "a"
	 * @type bool $powered_by Whether to display the TrustedLogin badge on the button. Default: true
	 * @type string $support_url The URL to use as a backup if JavaScript fails or isn't available. Sanitized using
	 *                      esc_url(). Default: `vendor/support_url` configuration setting URL.
	 * }
	 *
	 * @return string
	 */
	public function get_button( $atts = array() ) {

		$defaults = array(
			// translators: %s is replaced with the name of the software developer (e.g. "Acme Widgets").
			'text'        => sprintf( esc_html__( 'Grant %s Access', 'trustedlogin' ), $this->config->get_display_name() ),
			// translators: %s is replaced with the name of the software developer (e.g. "Acme Widgets").
			'exists_text' => sprintf( esc_html__( 'Extend %s Access', 'trustedlogin' ), $this->config->get_display_name(), ucwords( human_time_diff( time(), time() + (int) $this->config->get_setting( 'decay' ) ) ) ),
			'size'        => 'hero',
			'class'       => 'button-primary',
			'tag'         => 'a', // Inline tags only.
			'powered_by'  => false,
			'support_url' => $this->config->get_setting( 'vendor/support_url' ),
		);

		$sizes = array( 'small', 'normal', 'large', 'hero' );

		$atts = wp_parse_args( $atts, $defaults );

		switch ( $atts['size'] ) {
			case '':
				$css_class = '';
				break;
			case 'normal':
				$css_class = 'button';
				break;
			default:
				if ( ! in_array( $atts['size'], $sizes, true ) ) {
					$atts['size'] = 'hero';
				}

				$css_class = 'button button-' . $atts['size'];
		}

		$_valid_tags = array( 'a', 'button', 'span' );

		if ( ! empty( $atts['tag'] ) && in_array( strtolower( $atts['tag'] ), $_valid_tags, true ) ) {
			$tag = $atts['tag'];
		} else {
			$tag = 'a';
		}

		// `tl-namespace` lets the delegated click handler look up the
		// correct config under window.trustedLogin[ns] when more than
		// one TrustedLogin-using plugin coexists on the page.
		$data_atts = array(
			'tl-namespace' => $this->config->ns(),
		);

		if ( $this->get_support_users() ) {
			$text                = '<span class="dashicons dashicons-update-alt dashicons--small"></span> ' . esc_html( $atts['exists_text'] );
			$href                = admin_url( 'users.php?role=' . $this->support_user->role->get_name() );
			$data_atts['access'] = 'extend';
		} else {
			$text                = esc_html( $atts['text'] );
			$href                = $atts['support_url'];
			$data_atts['access'] = 'grant';
		}

		$css_class = implode( ' ', array( $css_class, $atts['class'] ) );
		$css_class = trim( $css_class );

		$data_string = '';
		foreach ( $data_atts as $key => $value ) {
			$data_string .= sprintf( ' data-%s="%s"', esc_attr( $key ), esc_attr( $value ) );
		}

		$powered_by = '';
		if ( $atts['powered_by'] ) {
			$powered_by = sprintf(
				'<small><span class="trustedlogin-logo"></span>%s</small>',
				esc_html__( 'Secured by TrustedLogin', 'trustedlogin' )
			);
		}

		$anchor_html = $text . $powered_by;

		// `<button>` is the right semantic when the click triggers
		// JS (the AJAX grant flow) rather than navigation. As a
		// real button, the browser natively blocks clicks once the
		// JS sets `disabled` — no JS-side hasClass guard required to
		// stop a rapid double-click from firing two AJAX requests.
		// `<a>` is kept as the legacy/fallback tag for integrators
		// that embed the grant button outside the auth screen.
		if ( 'button' === $tag ) {
			return sprintf(
				'<button type="button" class="%1$s button-trustedlogin-%2$s" %3$s>%4$s</button>',
				/* %1$s */
				esc_attr( $css_class ),
				/* %2$s */
				$this->config->ns(),
				/* %3$s */
				$data_string,
				/* %4$s */
				$anchor_html
			);
		}

		return sprintf(
			'<%1$s href="%2$s" class="%3$s button-trustedlogin-%4$s" aria-role="button" %5$s>%6$s</%1$s>',
			/* %1$s */
			$tag,
			/* %2$s */
			esc_url( $href ),
			/* %3$s */
			esc_attr( $css_class ),
			/* %4$s */
			$this->config->ns(),
			/* %5$s */
			$data_string,
			/* %6$s */
			$anchor_html
		);
	}

	/**
	 * Helper function: Build translate-able strings for alert messages
	 *
	 * @since 1.0.0
	 *
	 * @return array of Translations and strings to be localized to JS variables
	 */
	public function translations() {

		$vendor_title = $this->config->get_setting( 'vendor/title' );

		/**
		 * Filter: Allow for adding into GET parameters on support_url
		 *
		 * @since 1.0.0
		 *
		 * ```
		 * $url_query_args = [
		 *   'message' => (string) What error should be sent to the support system.
		 * ];
		 * ```
		 *
		 * @param array $url_query_args {
		 *
		 * @type string $message What error should be sent to the support system.
		 * @type string|null $ref A sanitized reference ID, if passed. Otherwise, null.
		 * }
		 */
		$query_args = apply_filters(
			'trustedlogin/' . $this->config->ns() . '/support_url/query_args',
			array(
				'message' => __( 'Could not create support access.', 'trustedlogin' ),
				'ref'     => Client::get_reference_id(),
			)
		);

		$error_content = sprintf(
			'<p>%s</p><p>%s</p>',
			sprintf(
			// translators: %s is replaced with the name of the software developer (e.g. "Acme Widgets").
				esc_html__( 'The user details could not be sent to %1$s automatically.', 'trustedlogin' ),
				$vendor_title
			),
			sprintf(
			// translators: %1$s is the vendor support url and %2$s is the vendor title.
				__( 'Please <a href="%1$s" target="_blank">click here</a> to go to the %2$s support site', 'trustedlogin' ),
				esc_url( add_query_arg( $query_args, $this->config->get_setting( 'vendor/support_url' ) ) ),
				$vendor_title
			)
		);

		$translations = array(
			'buttons' => array(
				'confirm'    => esc_html__( 'Confirm', 'trustedlogin' ),
				'ok'         => esc_html__( 'Ok', 'trustedlogin' ),
				// translators: %1$s is the vendor title.
				'go_to_site' => sprintf( __( 'Go to %1$s support site', 'trustedlogin' ), $vendor_title ),
				'close'      => esc_html__( 'Close', 'trustedlogin' ),
				'cancel'     => esc_html__( 'Cancel', 'trustedlogin' ),
				// translators: %1$s is the vendor title.
				'revoke'     => sprintf( esc_html__( 'Revoke %1$s support access', 'trustedlogin' ), $vendor_title ),
				'copy'       => esc_html__( 'Copy', 'trustedlogin' ),
				'copied'     => esc_html__( 'Copied!', 'trustedlogin' ),
			),
			'a11y'    => array(
				'opens_new_window' => esc_attr__( '(This link opens in a new window.)', 'trustedlogin' ),
				'copied_text'      => esc_html__( 'The access key has been copied to your clipboard.', 'trustedlogin' ),
			),
			'status'  => array(
				'synced'             => array(
					'title'   => esc_html__( 'Support access granted', 'trustedlogin' ),
					'content' => sprintf(
					// translators: %1$s is the vendor title.
						__( 'A temporary support user has been created, and sent to %1$s support.', 'trustedlogin' ),
						$vendor_title
					),
				),
				'pending'            => array(
					// translators: %1$s is the vendor title.
					'content' => sprintf( __( 'Generating & encrypting secure support access for %1$s', 'trustedlogin' ), $vendor_title ),
				),
				'extending'          => array(
					// translators: %1$s is the vendor title and %2$s is the human-readable expiration time (for example, "1 week").
					'content' => sprintf( __( 'Extending support access for %1$s by %2$s', 'trustedlogin' ), $vendor_title, human_time_diff( time(), time() + (int) $this->config->get_setting( 'decay' ) ) ),
				),
				'syncing'            => array(
					// translators: %1$s is the vendor title.
					'content' => sprintf( __( 'Sending encrypted access to %1$s.', 'trustedlogin' ), $vendor_title ),
				),
				'error'              => array(
					// translators: %1$s is the vendor title.
					'title'   => sprintf( __( 'Couldn\'t register support access with %1$s', 'trustedlogin' ), $vendor_title ),
					'content' => wp_kses(
						$error_content,
						array(
							'a' => array(
								'href'   => array(),
								'rel'    => array(),
								'target' => array(),
							),
							'p' => array(),
						)
					),
				),
				'cancel'             => array(
					'title'   => esc_html__( 'Action Cancelled', 'trustedlogin' ),
					'content' => sprintf(
					// translators: %1$s is the vendor title.
						__( 'A support account for %1$s was not created.', 'trustedlogin' ),
						$vendor_title
					),
				),
				'failed'             => array(
					'title'   => esc_html__( 'Support Access Was Not Granted', 'trustedlogin' ),
					'content' => esc_html__( 'There was an error granting access.', 'trustedlogin' ),
					// translators: %s is the reason access was not granted, a full sentence from the server.
					'detail'  => esc_html__( 'There was an error granting access: %s', 'trustedlogin' ),
				),
				'failed_permissions' => array(
					'content' => esc_html__( 'Your authorized session has expired. Please refresh the page.', 'trustedlogin' ),
				),
				'timeout'            => array(
					'content' => esc_html__( 'The request took too long to complete. Please try again.', 'trustedlogin' ),
				),
				'accesskey'          => array(
					'title'       => esc_html__( 'Support Access Key Created', 'trustedlogin' ),
					'content'     => sprintf(
					// translators: %1$s is the vendor title.
						__( 'Share this access key with %1$s to give them secure access:', 'trustedlogin' ),
						$vendor_title
					),
					'revoke_link' => esc_url( add_query_arg( array( Endpoint::REVOKE_SUPPORT_QUERY_PARAM => $this->config->ns() ), admin_url() ) ),
				),
				'error404'           => array(
					'title'   => esc_html__( 'The support team\'s site could not be found.', 'trustedlogin' ),
					'content' => '',
				),
				'error409'           => array(
					'title'   => sprintf(
					// translators: %1$s is the vendor title.
						__( '%1$s Support user already exists', 'trustedlogin' ),
						$vendor_title
					),
					'content' => sprintf(
						wp_kses(
						// translators: %1$s is the vendor title, %2$s is the URL to the users list page.
							__( 'A support user for %1$s already exists. You may revoke this support access from your <a href="%2$s" target="_blank">Users list</a>.', 'trustedlogin' ),
							array(
								'a' => array(
									'href'   => array(),
									'target' => array(),
								),
							)
						),
						$vendor_title,
						esc_url( admin_url( 'users.php?role=' . $this->support_user->role->get_name() ) )
					),
				),
			),
		);

		return $translations;
	}

	/**
	 * Outputs table of created support users
	 *
	 * @since 1.0.0
	 *
	 * @param bool|string $print_and_return Whether to print & return (true) or return (false) results. Default: true.
	 *
	 * @return string HTML table of active support users for vendor. Empty string if current user can't `create_users`
	 */
	public function output_support_users( $print_and_return = true ) {

		if ( ( ! is_admin() && ! $this->is_login_screen() ) || ! current_user_can( 'create_users' ) ) {
			return '';
		}

		// The `trustedlogin/{$ns}/button` action passes an empty string.
		if ( '' === $print_and_return ) {
			$print_and_return = true;
		}

		$support_users = $this->get_support_users();

		if ( empty( $support_users ) ) {

			// translators: %s is replaced with the name of the software developer (e.g. "Acme Widgets").
			$return = '<h3>' . sprintf( esc_html__( 'No %s users exist.', 'trustedlogin' ), esc_html( $this->config->get_setting( 'vendor/title' ) ) ) . '</h3>';

			if ( $print_and_return ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo $return;
			}

			return $return;
		}

		$return = '';

		$access_key = $this->site_access->get_access_key();

		if ( is_wp_error( $access_key ) ) {
			$access_key_template = <<<EOD
	<%3\$s class="tl-%1\$s-auth__accesskey">
		<h3>%2\$s</h3>
		<p>%4\$s <samp>%5\$s</samp></p>
	</%3\$s>
EOD;
			$access_key_output   = sprintf(
				$access_key_template,
				/* %1$s */
				sanitize_title( $this->config->ns() ),
				/* %2$s */
				esc_html__( 'Error', 'trustedlogin' ),
				/* %3$s */
				'div',
				/* %4$s */
				esc_html__( 'There was an error returning the access key.', 'trustedlogin' ),
				/* %5$s */
				esc_html( $access_key->get_error_message() )
			);
		} else {
			$access_key_template = <<<EOD
	<%6\$s class="tl-%1\$s-auth__accesskey">
		<label for="tl-%1\$s-access-key"><h3>%2\$s</h3></label>
		<p>%8\$s</p>

		<div class="tl-%1\$s-auth__accesskey_wrapper">
			<input id="tl-%1\$s-access-key" type="text" value="%4\$s" size="64" class="tl-%1\$s-auth__accesskey_field code" aria-label="%3\$s">
			<input id="tl-%1\$s-access-expiration" type="hidden" value="%9\$s">
			<button id="tl-%1\$s-copy" class="tl-%1\$s-auth__accesskey_copy button" aria-live="off" title="%7\$s"><span class="screen-reader-text">%5\$s</span></button>
		</div>
	</%6\$s>
EOD;
			$access_key_output   = sprintf(
				$access_key_template,
				/* %1$s */
				sanitize_title( $this->config->ns() ),
				/* %2$s */
				esc_html__( 'Site access key:', 'trustedlogin' ),
				/* %3$s */
				esc_html__( 'Access Key', 'trustedlogin' ),
				/* %4$s */
				esc_attr( $access_key ),
				/* %5$s */
				esc_html__( 'Copy', 'trustedlogin' ),
				/* %6$s */
				'div',
				/* %7$s */
				esc_html__( 'Copy the access key to your clipboard', 'trustedlogin' ),
				// %8$s
				// translators: %s is the display name of the TrustedLogin support user.
				sprintf( esc_html__( 'The access key is not a password; only %1$s will be able to access your site using this code. You may share this access key on support forums.', 'trustedlogin' ), esc_html( $support_users[0]->display_name ) ),
				/* %9$s */
				esc_attr( $this->support_user->get_expiration( $support_users[0] ) )
			);
		}

		$return .= $access_key_output;

		if ( $print_and_return ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo $return;
		}

		return $return;
	}


	/**
	 * Notice shown after a support-login attempt completes.
	 *
	 * Triggered by `?tl_notice=logged_in` (successful support login) or
	 * `?tl_notice=already_logged_in` (user was already authenticated and
	 * the support-login was skipped). Both cases redirect here from
	 * {@see Endpoint::maybe_login_support()} so the agent gets clear
	 * feedback instead of landing on wp-admin with no context.
	 *
	 * @since 1.10.0
	 *
	 * @return void
	 */
	public function admin_notice_login_outcome() {
		if ( empty( $_GET['tl_notice'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$notice = sanitize_key( wp_unslash( (string) $_GET['tl_notice'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		// Only show the notice to users actually holding the namespaced
		// support role — otherwise an attacker sending a logged-in admin
		// to `?tl_notice=logged_in` could confuse them. Matches the role
		// check used by Endpoint::maybe_login_support() and the Admin
		// support-user-list gates.
		$has_support = current_user_can( $this->support_user->role->get_name() );

		if ( 'logged_in' === $notice && $has_support ) {
			$vendor_title = (string) $this->config->get_setting( 'vendor/title' );
			$expiration   = '';
			$support      = $this->support_user->get_first();
			if ( $support ) {
				$expires_ts = $this->support_user->get_expiration( $support );
				if ( $expires_ts ) {
					$expiration = human_time_diff( time(), (int) $expires_ts );
				}
			}
			?>
			<div class="notice notice-success is-dismissible">
				<p>
					<strong>
					<?php
					echo esc_html(
						sprintf(
						// translators: %s vendor title (e.g. Acme Widgets).
							__( 'You are logged in as a %s support user.', 'trustedlogin' ),
							$vendor_title
						)
					);
					?>
					</strong>
					<?php if ( $expiration ) : ?>
						<br>
						<?php
						echo esc_html(
							sprintf(
							// translators: %s human-readable duration like "1 week".
								__( 'Access expires in %s.', 'trustedlogin' ),
								$expiration
							)
						);
						?>
					<?php endif; ?>
				</p>
			</div>
			<?php
			return;
		}

		if ( 'already_logged_in' === $notice ) {
			// Every integration registers this callback, but this message belongs to the WordPress user.
			static $displayed_notice = false;
			if ( $displayed_notice ) {
				return;
			}
			$displayed_notice = true;
			?>
			<div class="notice notice-info is-dismissible">
				<p>
					<?php
					printf(
						/* translators: %s: the currently signed-in user's display name */
						esc_html__( 'You were already signed in as %s, so the support login was skipped. You can grant or revoke access as usual.', 'trustedlogin' ),
						esc_html( wp_get_current_user()->display_name )
					);
					?>
				</p>
			</div>
			<?php
		}
	}

	/**
	 * Notice: Shown when a support user is manually revoked by admin;
	 *
	 * @since 1.5.0
	 *
	 * @return void
	 */
	public function admin_notice_revoked() {

		static $displayed_notice;

		// Only show notice once.
		if ( $displayed_notice ) {
			return;
		}

		?>
		<div class="notice notice-success is-dismissible">
			<h3>
			<?php
				// translators: %s is replaced with the name of the software developer (e.g. "Acme Widgets").
				echo esc_html( sprintf( __( '%s access revoked.', 'trustedlogin' ), $this->config->get_setting( 'vendor/title' ) ) );
			?>
				</h3>
			<?php if ( ! current_user_can( 'delete_users' ) ) { ?>
				<p><?php echo esc_html__( 'You may safely close this window.', 'trustedlogin' ); ?></p>
			<?php } ?>
		</div>
		<?php

		$displayed_notice = true;
	}

	/**
	 * Is this a login screen and should TrustedLogin override the login screen for the current namespace?
	 *
	 * @since 1.5.0
	 *
	 * @return bool
	 */
	private function is_login_screen() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return did_action( 'login_init' ) && isset( $_GET['ns'] ) && $_GET['ns'] === $this->config->ns();
	}
}
