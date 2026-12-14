<?php
/**
 * Based on version 0.1 of the Basic-Auth plugin available at https://github.com/WP-API/Basic-Auth
 * That code has been modified to only allow basic authorization on the WP SSO end points.
 */

/**
 * Check whether the current request is for the WP SSO check endpoint.
 *
 * The request must match one of the URLs that get_rest_url() can return for the
 * route, relative to this site's home path (which includes the subsite folder on
 * subfolder multisites). get_rest_url() itself isn't used because this can run
 * before $wp_rewrite is set up.
 *
 * @return bool
 */
function wpsso_is_check_endpoint_request() {
	$check_route  = '/wp-sso/v1/check';
	$home_path    = untrailingslashit( (string) wp_parse_url( get_option( 'home' ), PHP_URL_PATH ) );
	$request_uri  = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '';
	// Split off the query string by hand. wp_parse_url() would read a path starting with "//" as a host.
	$request_path = untrailingslashit( explode( '?', $request_uri, 2 )[0] );

	// A rest_route parameter decides which route WordPress serves, so if one is sent it must be ours,
	// and the request must go to the site's front controller (plain permalinks: /index.php?rest_route=...).
	if ( isset( $_GET['rest_route'] ) || isset( $_POST['rest_route'] ) ) {
		$rest_route = isset( $_POST['rest_route'] ) ? $_POST['rest_route'] : $_GET['rest_route'];

		return is_string( $rest_route )
			&& untrailingslashit( $rest_route ) === $check_route
			&& in_array( $request_path, array( $home_path, $home_path . '/index.php' ), true );
	}

	// Pretty permalinks (/wp-json/...) and index permalinks (/index.php/wp-json/...).
	$route_path = '/' . rest_get_url_prefix() . $check_route;

	return in_array( $request_path, array( $home_path . $route_path, $home_path . '/index.php' . $route_path ), true );
}

/**
 * Check for Basic Authentication headers.
 */
function wpsso_json_basic_auth_handler( $user ) {
	global $wp_json_basic_auth_error;

	$wp_json_basic_auth_error = null;

	// Don't run if not using SSL
	if ( ! is_ssl() ) {
		return $user;
	}

	// Don't run unless using our route.
	if ( ! wpsso_is_check_endpoint_request() ) {
		return $user;
	}

	// Don't authenticate twice
	if ( ! empty( $user ) ) {
		return $user;
	}

	// Check that we're trying to authenticate
	if ( !isset( $_SERVER['PHP_AUTH_USER'] ) ) {
		return $user;
	}

	$username = $_SERVER['PHP_AUTH_USER'];
	$password = $_SERVER['PHP_AUTH_PW'];

	/**
	 * In multi-site, wp_authenticate_spam_check filter is run on authentication. This filter calls
	 * get_currentuserinfo which in turn calls the determine_current_user filter. This leads to infinite
	 * recursion and a stack overflow unless the current function is removed from the determine_current_user
	 * filter during authentication.
	 */
	remove_filter( 'determine_current_user', 'wpsso_json_basic_auth_handler', 20 );

	$user = wp_authenticate( $username, $password );

	add_filter( 'determine_current_user', 'wpsso_json_basic_auth_handler', 20 );

	if ( is_wp_error( $user ) ) {
		$wp_json_basic_auth_error = $user;
		return null;
	}

	$wp_json_basic_auth_error = true;

	return $user->ID;
}
add_filter( 'determine_current_user', 'wpsso_json_basic_auth_handler', 20 );

/**
 * Show errors in REST responses.
 * Using the same global as the Basic Auth plugin so we don't duplicate errors.
 */
function wpsso_json_basic_auth_error( $error ) {
	// Passthrough other errors
	if ( ! empty( $error ) ) {
		return $error;
	}

	global $wp_json_basic_auth_error;

	return $wp_json_basic_auth_error;
}
add_filter( 'rest_authentication_errors', 'wpsso_json_basic_auth_error' );
