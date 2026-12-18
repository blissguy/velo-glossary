<?php
/**
 * Updates from the MixBus update server (Plugin Update Checker v5, bundled in lib/).
 *
 * The server is a Cloudflare Worker. It reads the plugin's latest GitHub release, returns
 * Plugin Update Checker metadata and streams the release zip. It only answers requests that
 * carry WordPress's user agent from a site on its list ("WordPress/<version>; <site URL>").
 * A user agent can be faked, so that list only keeps out casual downloads; it isn't access
 * control. The plugin holds no secrets, so sites need no token.
 *
 * Hardening of what the server returns (see filter_update()):
 * - translations are dropped (the plugin ships none, and a language pack can contain PHP);
 * - an update is dropped unless its download_url is https on the metadata URL's host.
 * When the server can't be reached, "View details" shows an error instead of falling back
 * to wordpress.org for this slug.
 *
 * @package Velo_Glossary
 */

defined( 'ABSPATH' ) || exit;

class Velo_Glossary_Updater {

	const METADATA_URL = 'https://mbm-plugin-updates.tom-c85.workers.dev/v1/velo-glossary/info.json';
	const SLUG         = 'velo-glossary';

	/**
	 * Plugin Update Checker instance.
	 *
	 * @var object|null
	 */
	protected $update_checker = null;

	/**
	 * Host of the metadata URL; downloads must come from it.
	 *
	 * @var string
	 */
	protected $metadata_host = '';

	/** The instance the plugin created (for tests and diagnostics). */
	public static $instance = null;

	/**
	 * @param string $plugin_file Main plugin file path.
	 */
	public function __construct( $plugin_file ) {
		self::$instance = $this;

		$library_file = dirname( __DIR__ ) . '/lib/plugin-update-checker/plugin-update-checker.php';
		if ( ! file_exists( $library_file ) ) {
			return;
		}

		require_once $library_file;

		if ( ! class_exists( '\YahnisElsts\PluginUpdateChecker\v5\PucFactory' ) ) {
			return;
		}

		$metadata_url = self::METADATA_URL;

		// A metadata URL (not a GitHub repository) makes PUC use its plain JSON mode.
		$this->update_checker = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
			$metadata_url,
			$plugin_file,
			self::SLUG
		);

		$this->metadata_host = (string) wp_parse_url( $metadata_url, PHP_URL_HOST );

		add_filter( 'puc_request_update_result-' . self::SLUG, array( $this, 'filter_update' ), 10, 1 );
		// After PUC's own plugins_api filter (priority 20).
		add_filter( 'plugins_api', array( __CLASS__, 'block_wporg_fallback' ), 21, 3 );
	}

	/**
	 * Clean an update from the server before PUC stores or offers it.
	 *
	 * Drops translations, and drops the whole update unless the download is https on the
	 * update server's own host.
	 *
	 * @param object|null $update PUC update object, or null.
	 * @return object|null
	 */
	public function filter_update( $update ) {
		if ( ! is_object( $update ) ) {
			return $update;
		}

		$update->translations = array();

		$download_url = isset( $update->download_url ) ? (string) $update->download_url : '';
		$scheme       = wp_parse_url( $download_url, PHP_URL_SCHEME );
		$host         = wp_parse_url( $download_url, PHP_URL_HOST );

		if ( 'https' !== $scheme || ! is_string( $host ) || '' === $this->metadata_host
			|| strtolower( $host ) !== strtolower( $this->metadata_host ) ) {
			return null;
		}

		return $update;
	}

	/**
	 * When PUC couldn't answer "View details" for this plugin, return an error so core
	 * doesn't ask wordpress.org about the same slug.
	 *
	 * @param false|object|array|WP_Error $result Result so far.
	 * @param string                      $action plugins_api action.
	 * @param object|array                $args   plugins_api arguments.
	 * @return false|object|array|WP_Error
	 */
	public static function block_wporg_fallback( $result, $action, $args ) {
		$slug = is_object( $args ) && isset( $args->slug ) ? $args->slug : ( is_array( $args ) && isset( $args['slug'] ) ? $args['slug'] : '' );

		if ( 'plugin_information' !== $action || self::SLUG !== $slug ) {
			return $result;
		}

		if ( false === $result || is_wp_error( $result ) ) {
			return new WP_Error(
				'velo_glossary_update_server_unavailable',
				__( "The update server can't be reached right now. Try again later.", 'velo-glossary' )
			);
		}

		return $result;
	}

	/** The PUC instance (for tests and diagnostics). */
	public function checker() {
		return $this->update_checker;
	}
}
