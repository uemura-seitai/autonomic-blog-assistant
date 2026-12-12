<?php
/**
 * Plugin Name: Uemura Director Post Status Sync
 * Description: Authenticated shared storage for director blog post status flags.
 * Version: 1.1.0
 */

if (!defined('ABSPATH')) {
	exit;
}

final class Uemura_Director_Post_Status_Sync {
	const REST_NAMESPACE = 'uemura-director-status/v1';
	const CAPABILITY = 'manage_director_post_status';
	const DB_VERSION = '1';
	const DB_VERSION_OPTION = 'uemura_director_post_status_db_version';
	const APP_ORIGIN = 'https://uemura-seitai.github.io';

	public static function init() {
		add_action('rest_api_init', array(__CLASS__, 'register_routes'));
		add_filter('rest_authentication_errors', array(__CLASS__, 'authenticate_status_api'), 1000);
		add_filter('rest_pre_serve_request', array(__CLASS__, 'add_cors_headers'), 15, 4);
		add_action('plugins_loaded', array(__CLASS__, 'maybe_upgrade_table'));
	}

	private static function is_status_api_request() {
		$route = '';
		if (isset($_GET['rest_route'])) {
			$route = (string) wp_unslash($_GET['rest_route']);
		} elseif (isset($_SERVER['REQUEST_URI'])) {
			$request_path = parse_url(wp_unslash($_SERVER['REQUEST_URI']), PHP_URL_PATH);
			$rest_path = parse_url(rest_url(), PHP_URL_PATH);
			$rest_path = is_string($rest_path) ? untrailingslashit($rest_path) : '';
			$namespace_path = $rest_path . '/' . self::REST_NAMESPACE;
			if (is_string($request_path) && strpos($request_path, $namespace_path) === 0) {
				$route = substr($request_path, strlen($rest_path));
			}
		}

		$route = '/' . ltrim($route, '/');
		return $route === '/' . self::REST_NAMESPACE || strpos($route, '/' . self::REST_NAMESPACE . '/') === 0;
	}

	public static function authenticate_status_api($result) {
		if (is_wp_error($result)) {
			return $result;
		}

		if (!self::is_status_api_request()) {
			return $result;
		}

		$request_method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : '';
		if ($request_method === 'OPTIONS') {
			return true;
		}

		if (!is_ssl()) {
			return new WP_Error('director_status_https_required', 'HTTPSで接続してください。', array('status' => 403));
		}

		$username = isset($_SERVER['HTTP_X_DIRECTOR_USERNAME'])
			? sanitize_user(wp_unslash($_SERVER['HTTP_X_DIRECTOR_USERNAME']), true)
			: '';
		$application_password = isset($_SERVER['HTTP_X_DIRECTOR_APPLICATION_PASSWORD'])
			? trim(wp_unslash($_SERVER['HTTP_X_DIRECTOR_APPLICATION_PASSWORD']))
			: '';
		if ($username === '' || $application_password === '') {
			return new WP_Error('director_status_auth_required', '認証に失敗しました。', array('status' => 401));
		}
		if (!function_exists('wp_authenticate_application_password')) {
			return new WP_Error('director_status_auth_unavailable', '認証機能を利用できません。', array('status' => 500));
		}

		$user = wp_authenticate_application_password(null, $username, $application_password);
		if (!$user instanceof WP_User) {
			return new WP_Error('director_status_auth_failed', '認証に失敗しました。', array('status' => 401));
		}

		wp_set_current_user($user->ID);
		return true;
	}

	public static function activate() {
		add_role('director_status_manager', '院長ブログ投稿状態管理', array(
			'read' => true,
			self::CAPABILITY => true,
		));

		$administrator = get_role('administrator');
		if ($administrator) {
			$administrator->add_cap(self::CAPABILITY);
		}

		self::create_table();
	}

	public static function maybe_upgrade_table() {
		if (get_option(self::DB_VERSION_OPTION) !== self::DB_VERSION) {
			self::create_table();
		}
	}

	private static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'uemura_director_post_status';
	}

	private static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();
		$sql = "CREATE TABLE {$table} (
			post_id bigint(20) unsigned NOT NULL,
			posted tinyint(1) NOT NULL,
			updated_at datetime NOT NULL,
			updated_by bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (post_id)
		) {$charset_collate};";
		dbDelta($sql);
		update_option(self::DB_VERSION_OPTION, self::DB_VERSION, false);
	}

	public static function register_routes() {
		register_rest_route(self::REST_NAMESPACE, '/statuses', array(
			'methods' => WP_REST_Server::READABLE,
			'callback' => array(__CLASS__, 'get_statuses'),
			'permission_callback' => array(__CLASS__, 'check_permission'),
		));

		register_rest_route(self::REST_NAMESPACE, '/statuses/(?P<post_id>\d+)', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array(__CLASS__, 'set_status'),
			'permission_callback' => array(__CLASS__, 'check_permission'),
			'args' => array(
				'post_id' => array('required' => true, 'sanitize_callback' => 'absint'),
				'posted' => array('required' => true, 'type' => 'boolean'),
				'import_only' => array('required' => false, 'type' => 'boolean', 'default' => false),
			),
		));
	}

	public static function check_permission() {
		if (current_user_can(self::CAPABILITY)) {
			return true;
		}
		return new WP_Error('director_status_forbidden', 'この操作を行う権限がありません。', array('status' => 403));
	}

	public static function get_statuses() {
		global $wpdb;
		$table = self::table_name();
		$rows = $wpdb->get_results("SELECT post_id, posted, updated_at FROM {$table} ORDER BY post_id ASC", ARRAY_A);
		if ($wpdb->last_error) {
			return new WP_Error('director_status_read_failed', '共有状態を読み込めませんでした。', array('status' => 500));
		}

		$statuses = array();
		foreach ($rows as $row) {
			$statuses[(string) $row['post_id']] = array(
				'posted' => ((int) $row['posted']) === 1,
				'updatedAt' => mysql_to_rfc3339($row['updated_at']),
			);
		}
		return rest_ensure_response((object) $statuses);
	}

	public static function set_status(WP_REST_Request $request) {
		global $wpdb;
		$post_id = absint($request['post_id']);
		$posted = $request->get_param('posted');
		$import_only = $request->get_param('import_only');
		if (!$post_id || !is_bool($posted) || !is_bool($import_only)) {
			return new WP_Error('director_status_invalid', '記事IDまたは投稿状態が不正です。', array('status' => 400));
		}

		$table = self::table_name();
		$updated_at = current_time('mysql', true);
		$sql = $wpdb->prepare(
			$import_only
				? "INSERT IGNORE INTO {$table} (post_id, posted, updated_at, updated_by) VALUES (%d, %d, %s, %d)"
				: "INSERT INTO {$table} (post_id, posted, updated_at, updated_by) VALUES (%d, %d, %s, %d) ON DUPLICATE KEY UPDATE posted = VALUES(posted), updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)",
			$post_id,
			$posted ? 1 : 0,
			$updated_at,
			get_current_user_id()
		);
		if ($wpdb->query($sql) === false) {
			return new WP_Error('director_status_write_failed', '共有状態を保存できませんでした。', array('status' => 500));
		}
		$imported = !$import_only || (int) $wpdb->rows_affected === 1;
		$row = $wpdb->get_row($wpdb->prepare("SELECT posted, updated_at FROM {$table} WHERE post_id = %d", $post_id), ARRAY_A);
		if (!$row) {
			return new WP_Error('director_status_read_failed', '保存結果を確認できませんでした。', array('status' => 500));
		}

		return rest_ensure_response(array(
			'postId' => $post_id,
			'posted' => ((int) $row['posted']) === 1,
			'updatedAt' => mysql_to_rfc3339($row['updated_at']),
			'imported' => $imported,
		));
	}

	public static function add_cors_headers($served, $result, $request, $server) {
		$route = $request->get_route();
		if (strpos($route, '/' . self::REST_NAMESPACE . '/') !== 0) {
			return $served;
		}

		$origin = isset($_SERVER['HTTP_ORIGIN']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_ORIGIN'])) : '';
		if ($origin !== self::APP_ORIGIN) {
			return $served;
		}

		if (function_exists('header_remove')) {
			header_remove('Access-Control-Allow-Origin');
		}
		header('Access-Control-Allow-Origin: ' . self::APP_ORIGIN);
		header('Vary: Origin', false);
		header('Access-Control-Allow-Headers: Content-Type, X-Director-Username, X-Director-Application-Password');
		header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
		header('Access-Control-Max-Age: 600');
		return $served;
	}
}

register_activation_hook(__FILE__, array('Uemura_Director_Post_Status_Sync', 'activate'));
Uemura_Director_Post_Status_Sync::init();
