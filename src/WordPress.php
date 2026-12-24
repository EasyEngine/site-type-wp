<?php

declare( ticks=1 );

namespace EE\Site\Type;

use EE;
use EE\Model\Site;
use EE\Model\Site_Meta;
use Symfony\Component\Filesystem\Filesystem;
use function EE\Site\Utils\auto_site_name;
use function EE\Site\Utils\get_site_info;
use function EE\Site\Utils\get_public_dir;
use function EE\Site\Utils\check_alias_in_db;
use function EE\Site\Utils\get_parent_of_alias;
use function EE\Site\Utils\split_alias_domains;
use function EE\Site\Utils\validate_alias_domains;
use function EE\Utils\get_flag_value;
use function EE\Utils\trailingslashit;
use function EE\Utils\get_value_if_flag_isset;

/**
 * Adds `wp` site type to `ee site` command.
 *
 * @package ee-cli
 */
class WordPress extends EE_Site_Command {

	/**
	 * Default PHP version for new sites, `latest` and the 8.x fallback. The create() docblock `default:` must match it.
	 */
	const DEFAULT_PHP_VERSION = '8.5';

	/**
	 * Versions `--php` accepts, as strings for the strict check in create(). Keep in sync with the create() docblock options.
	 */
	const SUPPORTED_PHP_VERSIONS = [ '5.6', '7.0', '7.2', '7.3', '7.4', '8.0', '8.1', '8.2', '8.3', '8.4', '8.5', '8.6', 'latest' ];

	/**
	 * Command of the site's EasyEngine cron job, its only WP-Cron runner: new sites get DISABLE_WP_CRON.
	 */
	const CRON_COMMAND = 'wp cron event run --due-now';

	/**
	 * Without --url only the main site's events run. Not `--network`: older WP-CLI lacks it, and it stops at the first site whose run is in progress.
	 * Archived, spam and deleted subsites are left out, as WordPress itself never runs their cron.
	 * The inner xargs turns a subsite's exit 255, which would stop the outer one, into 124, so the later subsites still run.
	 */
	const MULTISITE_CRON_COMMAND = 'wp site list --field=url --archived=0 --spam=0 --deleted=0 | xargs -I {} xargs wp cron event run --due-now --url={}';

	/**
	 * @var string $cache_type Type of caching being used.
	 */
	private $cache_type;

	/**
	 * @var int $level The level of creation in progress. Essential for rollback in case of failure.
	 */
	private $level;

	/**
	 * @var object $logger Object of logger.
	 */
	private $logger;

	/**
	 * @var string $locale Language to install WordPress in.
	 */
	private $locale;

	/**
	 * @var bool $skip_install To skip installation of WordPress.
	 */
	private $skip_install;

	/**
	 * @var bool $skip_status_check To skip site status check pre-installation.
	 */
	private $skip_status_check;

	/**
	 * @var bool $force To reset remote database.
	 */
	private $force;

	/**
	 * @var string $vip_go_mu_plugins WordPress VIP Go mu-plugins repo.
	 */
	private $vip_go_mu_plugins = 'https://github.com/Automattic/vip-go-mu-plugins-built';

	/**
	 * @var string $vip_go_mu_plugins WordPress VIP Go mu-plugins repo.
	 */
	private $vip_go_skeleton = 'https://github.com/Automattic/vip-go-skeleton.git';

	/**
	 * @var bool $is_vip To check if site is setup for vip.
	 */
	private $is_vip = false;

	/**
	 * @var bool $created_global_db Whether this run created the site's database and user on the global db.
	 */
	private $created_global_db = false;

	public function __construct() {

		parent::__construct();
		$this->level  = 0;
		$this->logger = \EE::get_file_logger()->withName( 'site_wp_command' );

		$this->site_data['site_type'] = 'wp';
	}

	/**
	 * Runs the standard WordPress Site installation.
	 *
	 * ## OPTIONS
	 *
	 * <site-name>
	 * : Name of website.
	 *
	 * [--cache]
	 * : Use redis cache for WordPress.
	 *
	 * [--vip]
	 * : Create WordPress VIP GO site using your vip repo which contains wp-content dir. Default it will use skeleton
	 * repo.
	 * ---
	 * default: https://github.com/Automattic/vip-go-skeleton.git
	 * ---
	 *
	 * [--mu=<subdir|subdom>]
	 * : Specify WordPress Multi-site type.
	 *
	 * [--alias-domains=<domains>]
	 * : Comma separated list of alias domains for the site.
	 *
	 * [--title=<title>]
	 * : Title of your site.
	 *
	 * [--admin-user=<admin-user>]
	 * : Username of the administrator.
	 *
	 * [--admin-email=<admin-email>]
	 * : E-Mail of the administrator.
	 *
	 * [--admin-pass=<admin-pass>]
	 * : Password for the the administrator.
	 *
	 * [--allow-insecure-pass]
	 * : Allow insecure password for the the administrator.
	 *
	 * [--local-db]
	 * : Create separate db container instead of using global db.
	 *
	 * [--with-local-redis]
	 * : Enable cache with local redis container.
	 *
	 * [--public-dir]
	 * : Set custom source directory for site inside htdocs.
	 *
	 * [--php=<php-version>]
	 * : PHP version for site. Currently only supports PHP 5.6, 7.0, 7.2, 7.3, 7.4, 8.0, 8.1, 8.2, 8.3, 8.4, 8.5, 8.6 and latest.
	 * ---
	 * default: 8.5
	 * options:
	 *	- 5.6
	 *	- 7.0
	 *	- 7.2
	 *	- 7.3
	 *	- 7.4
	 *	- 8.0
	 *	- 8.1
	 *	- 8.2
	 *	- 8.3
	 *	- 8.4
	 *	- 8.5
	 *	- 8.6
	 *	- latest
	 * ---
	 *
	 * [--dbname=<dbname>]
	 * : Set the database name.
	 *
	 * [--dbuser=<dbuser>]
	 * : Set the database user.
	 *
	 * [--dbpass=<dbpass>]
	 * : Set the database password.
	 *
	 * [--dbhost=<dbhost>]
	 * : Set the database host. Pass value only when remote dbhost is required.
	 *
	 * [--dbprefix=<dbprefix>]
	 * : Set the database table prefix.
	 *
	 * [--dbcharset=<dbcharset>]
	 * : Set the database charset.
	 * ---
	 * default: utf8mb4
	 * ---
	 *
	 * [--dbcollate=<dbcollate>]
	 * : Set the database collation.
	 *
	 * [--skip-check]
	 * : If set, the database connection is not checked.
	 *
	 * [--version=<version>]
	 * : Select which WordPress version you want to download. Accepts a version number, ‘latest’ or ‘nightly’.
	 *
	 * [--skip-content]
	 * : Download WP without the default themes and plugins.
	 *
	 * [--skip-install]
	 * : Skips wp-core install.
	 *
	 * [--skip-status-check]
	 * : Skips site status check.
	 *
	 * [--ssl]
	 * : Enables ssl on site.
	 * ---
	 * options:
	 *      - le
	 *      - self
	 *      - inherit
	 *      - custom
	 * ---
	 *
	 * [--ssl-key=<ssl-key-path>]
	 * : Path to the SSL key file.
	 *
	 * [--ssl-crt=<ssl-crt-path>]
	 * : Path to the SSL crt file.
	 *
	 * [--wildcard]
	 * : Gets wildcard SSL.
	 *
	 * [--proxy-cache=<on-or-off>]
	 * : Enable or disable proxy cache on site.
	 * ---
	 * default: off
	 * options:
	 *  - on
	 *  - off
	 * ---
	 *
	 * [--proxy-cache-max-size=<size-in-m-or-g>]
	 * : Max size for proxy-cache.
	 *
	 * [--proxy-cache-max-time=<time-in-s-or-m>]
	 * : Max time for proxy cache to last.
	 *
	 * [--yes]
	 * : Do not prompt for confirmation.
	 *
	 * [--force]
	 * : Resets the remote database if it is not empty.
	 *
	 * ## EXAMPLES
	 *
	 *     # Create WordPress site
	 *     $ ee site create example.com --type=wp
	 *
	 *     # Create WordPress multisite subdir site
	 *     $ ee site create example.com --type=wp --mu=subdir
	 *
	 *     # Create WordPress multisite subdom site
	 *     $ ee site create example.com --type=wp --mu=subdom
	 *
	 *     # Create WordPress site with ssl from letsencrypt
	 *     $ ee site create example.com --type=wp --ssl=le
	 *
	 *     # Create WordPress site with wildcard ssl
	 *     $ ee site create example.com --type=wp --ssl=le --wildcard
	 *
	 *     # Create WordPress site with self signed certificate
	 *     $ ee site create example.com --type=wp --ssl=self
	 *
	 *     # Create WordPress site with remote database
	 *     $ ee site create example.com --type=wp --dbhost=localhost --dbuser=username --dbpass=password
	 *
	 *     # Create WordPress site with custom site title, locale, admin user, admin email and admin password
	 *     $ ee site create example.com --type=wp --title=easyengine  --locale=nl_NL --admin-email=easyengine@example.com --admin-user=easyengine --admin-pass=easyengine
	 *
	 *     # Create WordPress site with custom source directory inside htdocs ( SITE_ROOT/app/htdocs/current )
	 *     $ ee site create example.com --type=wp --public-dir=current
	 *
	 *     # Create WordPress site with custom ssl certs
	 *     $ ee site create example.com --ssl=custom  --ssl-key='/path/to/example.com.key' --ssl-crt='/path/to/example.com.crt'
	 *
	 *     # Create subodm MU WordPress site with alias domains and ssl
	 *     $ ee site create example.com --type=wp --mu=subdom --alias-domains='a.com,*.a.com,b.com' --ssl=le
	 *
	 */
	public function create( $args, $assoc_args ) {

		\EE\Utils\delem_log( 'site create start' );
		$this->logger->debug( 'args:', $args );
		$this->logger->debug( 'assoc_args:', empty( $assoc_args ) ? array( 'NULL' ) : $assoc_args );
		$this->site_data['site_url']  = strtolower( \EE\Utils\remove_trailing_slash( $args[0] ) );
		// site-command's create router validates too; this guard keeps an older site-command working.
		if ( function_exists( '\EE\Site\Utils\validate_site_name' ) ) {
			\EE\Site\Utils\validate_site_name( $this->site_data['site_url'] );
		}

		$mu                              = \EE\Utils\get_flag_value( $assoc_args, 'mu' );
		$this->site_data['app_sub_type'] = $mu ?? 'wp';

		EE::log( 'Starting site creation.' );

		if ( isset( $assoc_args['mu'] ) && ! in_array( $mu, [ 'subdom', 'subdir' ], true ) ) {
			\EE::error( "Unrecognized multi-site parameter: $mu. Only `--mu=subdom` and `--mu=subdir` are supported." );
		}

		$vip_wp_content_repo = \EE\Utils\get_flag_value( $assoc_args, 'vip' );

		if ( ! empty( $vip_wp_content_repo ) && is_bool( $vip_wp_content_repo ) ) {
			$vip_wp_content_repo = $this->vip_go_skeleton;
			\EE::log( 'VIP Skeleton repo will be used for wp-content directory: ' . $vip_wp_content_repo );
		}

		if ( ! empty( $vip_wp_content_repo ) ) {
			$this->check_repo_access( $vip_wp_content_repo );
		}

		if ( Site::find( $this->site_data['site_url'] ) ) {
			\EE::error( sprintf( "Site %1\$s already exists. If you want to re-create it please delete the older one using:\n`ee site delete %1\$s`", $this->site_data['site_url'] ) );
		}

		$alias_domains = split_alias_domains( \EE\Utils\get_flag_value( $assoc_args, 'alias-domains', '' ) );
		validate_alias_domains( $alias_domains );

		$alias_domain_to_check   = $alias_domains;
		$alias_domain_to_check[] = $this->site_data['site_url'];
		check_alias_in_db( $alias_domain_to_check );

		// A subdomain multisite also serves `*.<site>`, which must not already belong to another site.
		if ( 'subdom' === $this->site_data['app_sub_type'] ) {
			$wildcard_parent = get_parent_of_alias( '*.' . $this->site_data['site_url'] );
			if ( ! empty( $wildcard_parent ) ) {
				\EE::error( sprintf( 'Cannot create a subdomain multisite for %1$s: *.%1$s is already an alias domain of site %2$s. Please delete it from the alias domains of %2$s first.', $this->site_data['site_url'], $wildcard_parent ) );
			}
		}

		$this->site_data['site_fs_path']        = WEBROOT . $this->site_data['site_url'];
		$this->cache_type                       = \EE\Utils\get_flag_value( $assoc_args, 'cache' );
		$wildcard_flag                          = \EE\Utils\get_flag_value( $assoc_args, 'wildcard' );
		$this->site_data['site_ssl_wildcard']   = 'subdom' === $this->site_data['app_sub_type'] || $wildcard_flag ? true : false;
		// The dispatcher passes the docblock default as a float, and its loose options check lets through values like '8' or ' 8.5'.
		$this->site_data['php_version']         = trim( (string) \EE\Utils\get_flag_value( $assoc_args, 'php', self::DEFAULT_PHP_VERSION ) );
		$this->site_data['app_admin_url']       = \EE\Utils\get_flag_value( $assoc_args, 'title', $this->site_data['site_url'] );
		$this->site_data['app_admin_username']  = \EE\Utils\get_flag_value( $assoc_args, 'admin-user', \EE\Utils\random_name_generator() );
		$this->site_data['app_admin_password']  = \EE\Utils\get_flag_value( $assoc_args, 'admin-pass', '' );
		$this->site_data['allow_insecure_pass'] = \EE\Utils\get_flag_value( $assoc_args, 'allow-insecure-pass', false );
		$this->site_data['db_name']             = \EE\Utils\get_flag_value( $assoc_args, 'dbname', \EE\Site\Utils\get_default_db_name( $this->site_data['site_url'] ) );
		$this->site_data['db_host']             = \EE\Utils\get_flag_value( $assoc_args, 'dbhost', GLOBAL_DB );
		$this->site_data['db_port']             = '3306';
		$this->site_data['db_user']             = \EE\Utils\get_flag_value( $assoc_args, 'dbuser', $this->create_site_db_user( $this->site_data['site_url'] ) );
		$this->site_data['db_password']         = \EE\Utils\get_flag_value( $assoc_args, 'dbpass', \EE\Utils\random_password() );
		$this->site_data['proxy_cache']         = \EE\Utils\get_flag_value( $assoc_args, 'proxy-cache' );
		$this->locale                           = \EE\Utils\get_flag_value( $assoc_args, 'locale', \EE::get_config( 'locale' ) );
		$local_cache                            = \EE\Utils\get_flag_value( $assoc_args, 'with-local-redis' );
		$this->site_data['cache_host']          = '';
		if ( 'on' === $this->site_data['proxy_cache'] ) {
			$this->cache_type = true;
		}
		if ( $this->cache_type ) {
			$this->site_data['cache_host'] = $local_cache ? 'redis' : 'global-redis';
		}

		if ( empty( $this->site_data['app_admin_password'] ) ) {
			$this->site_data['app_admin_password'] = \EE\Utils\random_password( 18 );
		} elseif ( ! $this->site_data['allow_insecure_pass'] ) {
			$pass_error_msg = [];
			if ( strlen( $this->site_data['app_admin_password'] ) < 8 ) {
				$pass_error_msg[] = "Password too short! Must be at least 8 characters long.";
			}

			if ( ! preg_match( "#[0-9]+#", $this->site_data['app_admin_password'] ) ) {
				$pass_error_msg[] = "Password must include at least one number!";
			}

			if ( ! preg_match( "#[a-zA-Z]+#", $this->site_data['app_admin_password'] ) ) {
				$pass_error_msg[] = "Password must include at least one letter!";
			}

			if ( ! empty( $pass_error_msg ) ) {
				$final_error_msg = "Issues found in the admin password:\n\t";
				foreach ( $pass_error_msg as $err_msg ) {
					$final_error_msg .= '* ' . $err_msg . "\n\t";
				}
				EE::error( $final_error_msg );
			}
		}

		$this->site_data['site_container_fs_path'] = get_public_dir( $assoc_args );
		$this->site_data['site_ssl']               = get_value_if_flag_isset( $assoc_args, 'ssl', 'le' );
		if ( 'custom' === $this->site_data['site_ssl'] ) {
			try {
				$this->validate_site_custom_ssl( get_flag_value( $assoc_args, 'ssl-key' ), get_flag_value( $assoc_args, 'ssl-crt' ) );
			} catch ( \Exception $e ) {
				$this->catch_clean( $e );
			}
		}

		$site_domains                     = ( 'subdom' === $this->site_data['app_sub_type'] ) ? [ $this->site_data['site_url'], '*.' . $this->site_data['site_url'] ] : [ $this->site_data['site_url'] ];
		$this->site_data['alias_domains'] = implode( ',', array_merge( $site_domains, $alias_domains ) );

		if ( ! in_array( $this->site_data['php_version'], self::SUPPORTED_PHP_VERSIONS, true ) ) {
			$old_version = $this->site_data['php_version'];
			$floor       = is_numeric( $old_version ) ? (int) floor( $old_version ) : 0;
			if ( 5 === $floor ) {
				$this->site_data['php_version'] = '5.6';
			} elseif ( 7 === $floor ) {
				$this->site_data['php_version'] = '7.4';
				$old_version                    .= ' yet';
			} elseif ( 8 === $floor ) {
				$this->site_data['php_version'] = self::DEFAULT_PHP_VERSION;
				$old_version                    .= ' yet';
			} else {
				EE::error( 'Unsupported PHP version: ' . $this->site_data['php_version'] );
			}
			\EE::confirm( sprintf( 'EEv4 does not support PHP %s. Continue with PHP %s?', $old_version, $this->site_data['php_version'] ), $assoc_args );
		}
		// Stored as the concrete version: a stored `latest` would move to a newer image on a later default bump and keep the old PHP config.
		if ( 'latest' === $this->site_data['php_version'] ) {
			$this->site_data['php_version'] = self::DEFAULT_PHP_VERSION;
		}

		if ( \EE\Utils\get_flag_value( $assoc_args, 'local-db' ) ) {
			$this->site_data['db_host'] = 'db';
		}
		$this->site_data['db_root_password'] = ( 'db' === $this->site_data['db_host'] ) ? \EE\Utils\random_password() : '';
		// Keeps the generated credentials out of the logged commands and their output.
		if ( method_exists( 'EE', 'obfuscate' ) ) {
			EE::obfuscate( [ $this->site_data['db_password'], $this->site_data['db_root_password'], $this->site_data['app_admin_password'] ] );
		}

		// Checked before the database is created, so a refused create leaves nothing behind.
		if ( 'inherit' === $this->site_data['site_ssl'] && ( 'subdom' === $mu || $this->site_data['site_ssl_wildcard'] ) ) {
			\EE::error( '--wildcard or --mu=subdom flag can not be passed together with --ssl=inherit flag.' );
		}
		\EE\Site\Utils\check_site_name_conflicts( $this->site_data['site_url'], $this->site_data['site_fs_path'] );

		\EE\Service\Utils\nginx_proxy_check();

		if ( $this->cache_type && ! $local_cache ) {
			\EE\Service\Utils\init_global_container( GLOBAL_REDIS );
		}

		if ( GLOBAL_DB === $this->site_data['db_host'] ) {
			\EE\Service\Utils\init_global_container( GLOBAL_DB );
			$this->site_data['db_name'] = \EE\Site\Utils\reserve_global_db_names( $this->site_data['db_name'], $this->site_data['db_user'], ! empty( $assoc_args['dbname'] ) );
			try {
				// One statement: a signal is only handled after it, so rollback() always sees a created database.
				$this->created_global_db = false !== ( $user_data = \EE\Site\Utils\create_user_in_db( GLOBAL_DB, $this->site_data['db_name'], $this->site_data['db_user'], $this->site_data['db_password'] ) );
				if ( ! $this->created_global_db ) {
					throw new \Exception( sprintf( 'Could not create user %s. Please check logs.', $this->site_data['db_user'] ) );
				}
			} catch ( \Exception $e ) {
				$this->catch_clean( $e );
			}
			$this->site_data['db_name']     = $user_data['db_name'];
			$this->site_data['db_user']     = $user_data['db_user'];
			$this->site_data['db_password'] = $user_data['db_pass'];
		} elseif ( 'db' !== $this->site_data['db_host'] ) {
			// If user wants to connect to remote database.
			if ( ! isset( $assoc_args['dbuser'] ) || ! isset( $assoc_args['dbpass'] ) ) {
				\EE::error( '`--dbuser` and `--dbpass` are required for remote db host.' );
			}
			$arg_host_port              = explode( ':', $this->site_data['db_host'] );
			$this->site_data['db_host'] = $arg_host_port[0];
			$this->site_data['db_port'] = empty( $arg_host_port[1] ) ? '3306' : $arg_host_port[1];
		}

		$default_email                      = \EE::get_runner()->config['wp-mail'] ?? 'admin@' . $this->site_data['site_url'];
		$this->site_data['app_admin_email'] = \EE\Utils\get_flag_value( $assoc_args, 'admin-email', strtolower( $default_email ) );
		$this->skip_install                 = \EE\Utils\get_flag_value( $assoc_args, 'skip-install' );
		$this->skip_status_check            = \EE\Utils\get_flag_value( $assoc_args, 'skip-status-check' );
		$this->force                        = \EE\Utils\get_flag_value( $assoc_args, 'force' );

		\EE::log( 'Configuring project.' );

		$this->create_site( $assoc_args );

		\EE\Utils\delem_log( 'site create end' );
	}

	/**
	 * Enable object cache.
	 */
	private function enable_object_cache() {

		$redis_host = $this->site_data['cache_host'];
		\EE_DOCKER::docker_compose_exec( 'wp config set --type=variable redis_server "array(\'host\'=> \'' . $redis_host . '\',\'port\'=> 6379,)" --raw', 'php', 'bash', 'www-data' );
		\EE_DOCKER::docker_compose_exec( "wp plugin install wp-redis --activate", 'php', 'bash', 'www-data' );
		\EE_DOCKER::docker_compose_exec( "wp redis enable", 'php', 'bash', 'www-data' );
	}

	/**
	 * Enable page cache.
	 */
	private function enable_page_cache() {

		$activate_nginx_helper = \EE_DOCKER::docker_compose_exec( 'wp plugin install nginx-helper --activate', 'php', 'bash', 'www-data' );
		$nginx_helper_fail_msg = 'Unable to download or activate nginx-helper plugin properly.';
		$page_cache_key_prefix = $this->site_data['site_url'] . '_page:';
		$obj_cache_key_prefix  = $this->site_data['site_url'] . '_obj:';

		$redis_host    = $this->site_data['cache_host'];
		$wp_cli_params = ( 'wp' === $this->site_data['app_sub_type'] ) ? 'option update' : 'network meta update 1';

		$plugin_data = sprintf( '{
				"log_level":"INFO",
				"log_filesize":5,
				"enable_purge":1,
				"enable_map":0,
				"enable_log":0,
				"enable_stamp":0,
				"purge_homepage_on_new":1,
				"purge_homepage_on_edit":1,
				"purge_homepage_on_del":1,
				"purge_archive_on_new":1,
				"purge_archive_on_edit":0,
				"purge_archive_on_del":0,
				"purge_archive_on_new_comment":0,
				"purge_archive_on_deleted_comment":0,
				"purge_page_on_mod":1,
				"purge_page_on_new_comment":1,
				"purge_page_on_deleted_comment":1,
				"cache_method":"enable_redis",
				"purge_method":"get_request",
				"redis_hostname":"%s",
				"redis_port":"6379",
				"redis_prefix":"%s"
			}',
			$redis_host,
			$page_cache_key_prefix
		);

		\EE_DOCKER::docker_compose_exec( "wp config set RT_WP_NGINX_HELPER_REDIS_HOSTNAME $redis_host --add=true --type=constant", 'php', 'bash', 'www-data' );
		\EE_DOCKER::docker_compose_exec( "wp config set RT_WP_NGINX_HELPER_REDIS_PORT 6379 --add=true --type=constant", 'php', 'bash', 'www-data' );
		\EE_DOCKER::docker_compose_exec( 'wp config set RT_WP_NGINX_HELPER_REDIS_PREFIX ' . escapeshellarg( $page_cache_key_prefix ) . ' --add=true --type=constant', 'php', 'bash', 'www-data' );
		\EE_DOCKER::docker_compose_exec( 'wp config set WP_CACHE_KEY_SALT ' . escapeshellarg( $obj_cache_key_prefix ) . ' --add=true --type=constant', 'php', 'bash', 'www-data' );
		\EE_DOCKER::docker_compose_exec( "wp config set WP_REDIS_MAXTTL 14400 --add=true --type=constant", 'php', 'bash', 'www-data' );
		\EE_DOCKER::docker_compose_exec( "wp $wp_cli_params rt_wp_nginx_helper_options " . escapeshellarg( $plugin_data ) . ' --format=json', 'php', 'bash', 'www-data' );

	}

	/**
	 * Creates database user for a site
	 *
	 * @param string $site_url URL of site.
	 *
	 * @return string Generated db user.
	 */
	private function create_site_db_user( string $site_url ): string {

		if ( strlen( $site_url ) > 53 ) {
			$site_url = substr( $site_url, 0, 53 );
		}

		return $site_url . '-' . \EE\Utils\random_password( 6 );
	}

	/**
	 * Display all the relevant site information, credentials and useful links.
	 *
	 * [<site-name>]
	 * : Name of the website whose info is required.
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Display site info
	 *     $ ee site info example.com
	 */
	public function info( $args, $assoc_args ) {

		$format = \EE\Utils\get_flag_value( $assoc_args, 'format' );

		\EE\Utils\delem_log( 'site info start' );
		if ( ! isset( $this->site_data['site_url'] ) ) {
			$args             = auto_site_name( $args, 'wp', __FUNCTION__ );
			$this->site_data  = get_site_info( $args, false );
			$this->cache_type = $this->site_data['cache_nginx_fullpage'];
		}

		if ( 'json' === $format ) {
			$site = (array) Site::find( $this->site_data['site_url'] );
			$site = reset( $site );
			// Printed for the user only: it holds the site's credentials.
			EE::line( json_encode( $site ) );

			return;
		}

		$ssl    = $this->site_data['site_ssl'] ? 'Enabled' : 'Not Enabled';
		$prefix = ( $this->site_data['site_ssl'] ) ? 'https://' : 'http://';
		$info   = [ [ 'Site', $prefix . $this->site_data['site_url'] ] ];
		if ( ! empty( $this->site_data['admin_tools'] ) ) {
			$info[] = [ 'Access admin-tools', $prefix . $this->site_data['site_url'] . '/ee-admin/' ];
		}
		$info[] = [ 'Site Root', $this->site_data['site_fs_path'] ];
		$info[] = [ 'Site Title', $this->site_data['app_admin_url'] ];
		if ( ! empty( $this->site_data['app_admin_username'] ) && ! $this->skip_install ) {
			$info[] = [ 'WordPress Username', $this->site_data['app_admin_username'] ];
			$info[] = [ 'WordPress Password', $this->site_data['app_admin_password'] ];
		}
		$alias_domains            = implode( ',', array_diff( explode( ',', $this->site_data['alias_domains'] ), [ $this->site_data['site_url'] ] ) );
		$info_alias_domains_value = empty( $alias_domains ) ? 'None' : $alias_domains;
		$info[]                   = [ 'Alias Domains', $info_alias_domains_value ];

		$info[] = [ 'DB Host', $this->site_data['db_host'] ];
		if ( ! empty( $this->site_data['db_root_password'] ) ) {
			$info[] = [ 'DB Root Password', $this->site_data['db_root_password'] ];
		}
		$info[] = [ 'DB Name', $this->site_data['db_name'] ];
		$info[] = [ 'DB User', $this->site_data['db_user'] ];
		$info[] = [ 'DB Password', $this->site_data['db_password'] ];
		$info[] = [ 'E-Mail', $this->site_data['app_admin_email'] ];
		$info[] = [ 'SSL', $ssl ];

		if ( $this->site_data['site_ssl'] ) {
			$info[] = [ 'SSL Wildcard', $this->site_data['site_ssl_wildcard'] ? 'Yes' : 'No' ];
		}
		$info[] = [ 'Cache', $this->cache_type ? 'Enabled' : 'None' ];
		$info[] = [ 'Proxy Cache', 'on' === $this->site_data['proxy_cache'] ? 'Enabled' : 'Off' ];

		\EE\Utils\format_table( $info );

		\EE\Utils\delem_log( 'site info end' );
	}

	/**
	 * Function to configure site and copy all the required files.
	 */
	private function configure_site_files() {

		$site_conf_dir           = $this->site_data['site_fs_path'] . '/config';
		$site_conf_env           = $this->site_data['site_fs_path'] . '/.env';
		$site_nginx_default_conf = $site_conf_dir . '/nginx/conf.d/main.conf';
		$site_php_ini            = $site_conf_dir . '/php/php/conf.d/custom.ini';
		$custom_conf_dest        = $site_conf_dir . '/nginx/custom/user.conf';
		$custom_conf_source      = SITE_WP_TEMPLATE_ROOT . '/config/nginx/user.conf.mustache';
		$admin_tools_conf_dest   = $site_conf_dir . '/nginx/custom/admin-tools.conf';
		$admin_tools_conf_source = SITE_WP_TEMPLATE_ROOT . '/config/nginx/admin-tools.conf.mustache';
		$process_user            = posix_getpwuid( posix_geteuid() );

		\EE::log( 'Creating WordPress site ' . $this->site_data['site_url'] );
		\EE::log( 'Copying configuration files.' );

		$server_name = implode( ' ', explode( ',', $this->site_data['alias_domains'] ) );

		$default_conf_content = $this->generate_default_conf( $this->site_data['app_sub_type'], $this->cache_type, $server_name );
		$local                = ( 'db' === $this->site_data['db_host'] ) ? true : false;

		$db_host  = $local ? $this->site_data['db_host'] : $this->site_data['db_host'] . ':' . $this->site_data['db_port'];
		$env_data = [
			'local'         => $local,
			'virtual_host'  => $this->site_data['site_url'],
			'root_password' => $this->site_data['db_root_password'],
			'database_name' => $this->site_data['db_name'],
			'database_user' => $this->site_data['db_user'],
			'user_password' => $this->site_data['db_password'],
			'wp_db_host'    => $db_host,
			'wp_db_user'    => $this->site_data['db_user'],
			'wp_db_name'    => $this->site_data['db_name'],
			'wp_db_pass'    => $this->site_data['db_password'],
			'user_id'       => $process_user['uid'],
			'group_id'      => $process_user['gid'],
		];

		$custom_ini      = '5.6' === (string) $this->site_data['php_version'] ? 'php.ini-56.mustache' : 'php.ini.mustache';
		$env_content     = \EE\Utils\mustache_render( SITE_WP_TEMPLATE_ROOT . '/config/.env.mustache', $env_data );
		$php_ini_content = file_get_contents( SITE_WP_TEMPLATE_ROOT . '/config/php-fpm/' . $custom_ini );

		try {
			$this->dump_docker_compose_yml( [ 'nohttps' => true ] );
			$this->fs->dumpFile( $site_conf_env, $env_content );
			if ( ! IS_DARWIN ) {
				\EE\Site\Utils\start_site_containers( $this->site_data['site_fs_path'], [ 'nginx', 'postfix' ] );
			}
			\EE\Site\Utils\set_postfix_files( $this->site_data['site_url'], $this->site_data['site_fs_path'] . '/services' );
			$this->fs->dumpFile( $site_nginx_default_conf, $default_conf_content );
			$this->fs->copy( $custom_conf_source, $custom_conf_dest );
			$this->fs->copy( $admin_tools_conf_source, $admin_tools_conf_dest );
			$this->fs->remove( $this->site_data['site_fs_path'] . '/app/html' );
			$this->fs->dumpFile( $site_php_ini, $php_ini_content );
			if ( IS_DARWIN ) {
				if ( 'db' === $this->site_data['db_host'] ) {
					$db_conf_file = $this->site_data['site_fs_path'] . '/services/mariadb/conf/my.cnf';
					$this->fs->copy( SITE_WP_TEMPLATE_ROOT . '/my.cnf.mustache', $db_conf_file );
				}
				\EE\Site\Utils\start_site_containers( $this->site_data['site_fs_path'], [ 'nginx', 'php', 'postfix' ] );
			} else {
				\EE\Site\Utils\restart_site_containers( $this->site_data['site_fs_path'], [ 'nginx', 'php' ] );
			}
		} catch ( \Exception $e ) {
			$this->catch_clean( $e );
		}
	}

	/**
	 * Generate and place docker-compose.yml file.
	 *
	 * @param array $additional_filters Filters to alter docker-compose file.
	 *
	 * @ignorecommand
	 */
	public function dump_docker_compose_yml( $additional_filters = [] ) {

		$site_conf_dir           = $this->site_data['site_fs_path'] . '/config';
		$site_nginx_default_conf = $site_conf_dir . '/nginx/conf.d/main.conf';
		$site_php_ini            = $site_conf_dir . '/php/php/conf.d/custom.ini';

		$volumes = [
			'nginx'   => [
				[
					'name'            => 'htdocs',
					'path_to_symlink' => $this->site_data['site_fs_path'] . '/app',
					'container_path'  => '/var/www',
				],
				[
					'name'            => 'config_nginx',
					'path_to_symlink' => dirname( dirname( $site_nginx_default_conf ) ),
					'container_path'  => '/usr/local/openresty/nginx/conf',
					'skip_darwin'     => true,
				],
				[
					'name'            => 'config_nginx',
					'path_to_symlink' => $site_nginx_default_conf,
					'container_path'  => '/usr/local/openresty/nginx/conf/conf.d/main.conf',
					'skip_linux'      => true,
					'skip_volume'     => true,
				],
				[
					'name'            => 'log_nginx',
					'path_to_symlink' => $this->site_data['site_fs_path'] . '/logs/nginx',
					'container_path'  => '/var/log/nginx',
				],
			],
			'php'     => [
				[
					'name'            => 'htdocs',
					'path_to_symlink' => $this->site_data['site_fs_path'] . '/app',
					'container_path'  => '/var/www',
				],
				[
					'name'            => 'config_php',
					'path_to_symlink' => $site_conf_dir . '/php',
					'container_path'  => '/usr/local/etc',
					'skip_darwin'     => true,
				],
				[
					'name'            => 'config_php',
					'path_to_symlink' => $site_php_ini,
					'container_path'  => '/usr/local/etc/php/php/conf.d/custom.ini',
					'skip_linux'      => true,
					'skip_volume'     => true,
				],
				[
					'name'            => 'log_php',
					'path_to_symlink' => $this->site_data['site_fs_path'] . '/logs/php',
					'container_path'  => '/var/log/php',
				],
			],
			'postfix' => [
				[
					'name'            => '/dev/log',
					'path_to_symlink' => '/dev/log',
					'container_path'  => '/dev/log',
					'skip_volume'     => true,
					'skip_darwin'     => true,
				],
				[
					'name'            => 'data_postfix',
					'path_to_symlink' => $this->site_data['site_fs_path'] . '/services/postfix/spool',
					'container_path'  => '/var/spool/postfix',
				],
				[
					'name'            => 'ssl_postfix',
					'path_to_symlink' => $this->site_data['site_fs_path'] . '/services/postfix/ssl',
					'container_path'  => '/etc/ssl/postfix',
				],
				[
					'name'            => 'config_postfix',
					'path_to_symlink' => $this->site_data['site_fs_path'] . '/config/postfix',
					'container_path'  => '/etc/postfix',
					'skip_darwin'     => true,
				],
			],
		];

		if ( 'db' === $this->site_data['db_host'] ) {
			$volumes['db'] = [
				[
					'name'            => 'db_data',
					'path_to_symlink' => $this->site_data['site_fs_path'] . '/services/mariadb/data',
					'container_path'  => '/var/lib/mysql',
				],
				[
					'name'            => 'db_conf',
					'path_to_symlink' => $this->site_data['site_fs_path'] . '/services/mariadb/conf',
					'container_path'  => '/etc/mysql',
					'skip_darwin'     => true,
				],
				[
					'name'            => 'db_conf',
					'path_to_symlink' => $this->site_data['site_fs_path'] . '/services/mariadb/conf/my.cnf',
					'container_path'  => '/etc/mysql/my.cnf',
					'skip_linux'      => true,
					'skip_volume'     => true,
				],
				[
					'name'            => 'db_logs',
					'path_to_symlink' => $this->site_data['site_fs_path'] . '/services/mariadb/logs',
					'container_path'  => '/var/log/mysql',
				],
			];
		}

		if ( ! IS_DARWIN && empty( \EE_DOCKER::get_volumes_by_label( $this->site_data['site_url'] ) ) ) {
			foreach ( $volumes as $volume ) {
				\EE_DOCKER::create_volumes( $this->site_data['site_url'], $volume );
			}
		}

		// Add newrelic volume later on as it is not required to be created. There is a global volume for it.
		$volumes['php'][] = [
			'name'            => 'newrelic_sock',
			'path_to_symlink' => '',
			'container_path'  => '/run/newrelic',
			'skip_darwin'     => true,
		];

		$site_docker_yml = $this->site_data['site_fs_path'] . '/docker-compose.yml';

		$filter                  = [];
		$filter[]                = $this->site_data['app_sub_type'];
		$filter[]                = $this->site_data['cache_host'];
		$filter[]                = $this->site_data['db_host'];
		$filter['is_ssl']        = $this->site_data['site_ssl'];
		$filter['site_url']      = $this->site_data['site_url'];
		$filter['site_prefix']   = \EE_DOCKER::get_docker_style_prefix( $this->site_data['site_url'] );
		$filter['php_version']   = ( string ) $this->site_data['php_version'];
		$filter['alias_domains'] = implode( ',', array_diff( explode( ',', $this->site_data['alias_domains'] ), [ $this->site_data['site_url'] ] ) );
		$site_docker             = new Site_WP_Docker();

		foreach ( $additional_filters as $key => $addon_filter ) {
			$filter[ $key ] = $addon_filter;
		}

		$docker_compose_content = $site_docker->generate_docker_compose_yml( $filter, $volumes );
		$this->fs->dumpFile( $site_docker_yml, $docker_compose_content );
	}


	/**
	 * Function to generate main.conf from mustache templates.
	 *
	 * @param string $site_type   Type of site (subdom, subdir etc..).
	 * @param boolean $cache_type Cache enabled or not.
	 * @param string $server_name Name of server to use in virtual_host.
	 *
	 * @return string Parsed mustache template string output.
	 */
	private function generate_default_conf( $site_type, $cache_type, $server_name ) {

		$default_conf_data['site_type']             = $site_type;
		$default_conf_data['site_url']              = $this->site_data['site_url'];
		$default_conf_data['server_name']           = $server_name;
		$default_conf_data['include_php_conf']      = ! $cache_type;
		$default_conf_data['include_wpsubdir_conf'] = $site_type === 'subdir';
		$default_conf_data['include_redis_conf']    = $cache_type;
		$default_conf_data['cache_host']            = $this->site_data['cache_host'];
		$default_conf_data['document_root']         = $this->site_data['site_container_fs_path'];

		return \EE\Utils\mustache_render( SITE_WP_TEMPLATE_ROOT . '/config/nginx/main.conf.mustache', $default_conf_data );
	}


	/**
	 * Verify if the passed database credentials are working or not.
	 *
	 * @throws \Exception
	 */
	private function maybe_verify_remote_db_connection() {

		if ( in_array( $this->site_data['db_host'], [ 'db', GLOBAL_DB ], true ) ) {
			return;
		}
		$db_host        = $this->site_data['db_host'];
		$img_versions   = \EE\Utils\get_image_versions();
		$container_name = \EE\Utils\random_password();
		$network        = ( GLOBAL_DB === $this->site_data['db_host'] ) ? "--network='" . GLOBAL_FRONTEND_NETWORK . "'" : '';

		$run_temp_container = sprintf(
			'docker run --name %s %s -e MYSQL_ROOT_PASSWORD=%s -d --restart always easyengine/mariadb:%s',
			$container_name,
			$network,
			\EE\Utils\random_password(),
			$img_versions['easyengine/mariadb']
		);
		if ( ! \EE::exec( $run_temp_container ) ) {
			\EE::exec( "docker rm -f $container_name" );
			throw new \Exception( 'There was a problem creating container to test mysql connection. Please check the logs' );
		}

		// Docker needs special handling if we want to connect to host machine.
		// The since we're inside the container and we want to access host machine,
		// we would need to replace localhost with default gateway.
		if ( '127.0.0.1' === $db_host || 'localhost' === $db_host ) {
			$launch = \EE::launch( sprintf( "docker exec %s bash -c \"ip route show default | cut -d' ' -f3\"", $container_name ) );

			if ( ! $launch->return_code ) {
				$db_host = trim( $launch->stdout, "\n" );
			} else {
				\EE::exec( "docker rm -f $container_name" );
				throw new \Exception( 'There was a problem in connecting to the database. Please check the logs' );
			}
		}

		\EE::log( 'Verifying connection to remote database' );

		// Each value is quoted for the shell inside the container, then the whole script for the host shell.
		$db_args = sprintf(
			'--host=%s --port=%s --user=%s --password=%s',
			escapeshellarg( $db_host ),
			escapeshellarg( $this->site_data['db_port'] ),
			escapeshellarg( $this->site_data['db_user'] ),
			escapeshellarg( $this->site_data['db_password'] )
		);
		$db_exec = function ( $shell, $script ) use ( $container_name ) {
			return sprintf( 'docker exec %s %s -c %s', $container_name, $shell, escapeshellarg( $script ) );
		};

		$check_db_connection = $db_exec( 'sh', "mysql $db_args --execute='EXIT'" );
		if ( ! \EE::exec( $check_db_connection ) ) {
			\EE::exec( "docker rm -f $container_name" );
			throw new \Exception( 'Unable to connect to remote db' );
		}
		\EE::success( 'Connection to remote db verified' );

		$name            = str_replace( '_', '\_', $this->site_data['db_name'] );
		$check_db_exists = $db_exec( 'bash', "mysqlshow $db_args " . escapeshellarg( $name ) );

		if ( ! \EE::exec( $check_db_exists ) ) {
			\EE::log( sprintf( 'Database `%s` does not exist. Attempting to create it.', $this->site_data['db_name'] ) );
			$create_db_command = $db_exec( 'bash', "mysql $db_args --execute=" . escapeshellarg( 'CREATE DATABASE ' . $this->site_data['db_name'] . ';' ) );

			if ( ! \EE::exec( $create_db_command ) ) {
				\EE::exec( "docker rm -f $container_name" );
				throw new \Exception( sprintf(
					'Could not create database `%s` on `%s:%s`. Please check if %s has rights to create database or manually create a database and pass with `--dbname` parameter.',
					$this->site_data['db_name'],
					$this->site_data['db_host'],
					$this->site_data['db_port'],
					$this->site_data['db_user']
				) );
			}
		} else {
			if ( $this->force ) {
				\EE::exec( $db_exec( 'bash', "mysql $db_args --execute=" . escapeshellarg( 'DROP DATABASE ' . $this->site_data['db_name'] . ';' ) ) );
				\EE::exec( $db_exec( 'bash', "mysql $db_args --execute=" . escapeshellarg( 'CREATE DATABASE ' . $this->site_data['db_name'] . ';' ) ) );
			}
			$check_tables = $db_exec( 'bash', "mysql $db_args --execute=" . escapeshellarg( 'USE ' . $this->site_data['db_name'] . '; show tables;' ) );

			$launch = \EE::launch( $check_tables );
			if ( ! $launch->return_code ) {
				$tables = trim( $launch->stdout, "\n" );
				if ( ! empty( $tables ) ) {
					\EE::exec( "docker rm -f $container_name" );
					throw new \Exception( sprintf( 'Some database tables seem to exist in database %s. Please backup and reset the database or use `--force` in the site create command to reset it.', $this->site_data['db_name'] ) );
				}
			} else {
				\EE::exec( "docker rm -f $container_name" );
				throw new \Exception( 'There was a problem in connecting to the database. Please check the logs' );
			}
		}
		\EE::exec( "docker rm -f $container_name" );
	}

	/**
	 * Function to create the site.
	 */
	private function create_site( $assoc_args ) {

		try {
			if ( 'inherit' === $this->site_data['site_ssl'] ) {
				$this->check_parent_site_certs( $this->site_data['site_url'] );
			}

			// Raised before the call: a signal during it is only handled once it returns.
			$this->level = 1;
			\EE\Site\Utils\create_site_root( $this->site_data['site_fs_path'], $this->site_data['site_url'] );
			$this->level = 2;
			$this->maybe_verify_remote_db_connection();
			$this->configure_site_files();
			$this->level = 3;

			\EE\Site\Utils\configure_postfix( $this->site_data['site_url'], $this->site_data['site_fs_path'] );
			$this->wp_download_and_config( $assoc_args );

			if ( ! $this->skip_install ) {
				if ( ! $this->site_data['site_ssl'] || 'self' === $this->site_data['site_ssl'] ) {
					\EE\Site\Utils\create_etc_hosts_entry( $this->site_data['site_url'] );
				}
				if ( ! $this->skip_status_check ) {
					$this->level = 4;
					\EE\Site\Utils\site_status_check( $this->site_data['site_url'] );
				}
				$this->install_wp();

				if ( $this->is_vip ) {
					$this->setup_vip( $assoc_args );
				}
			}

			if ( 'custom' === $this->site_data['site_ssl'] ) {
				$this->custom_site_ssl();
			}
			$this->run_ssl_step();
		} catch ( \Exception $e ) {
			$this->catch_clean( $e );
		}

		if ( ! empty( $this->cache_type ) ) {

			$this->enable_object_cache();
			$this->enable_page_cache();

			if ( 'on' === $this->site_data['proxy_cache'] ) {
				$this->update_proxy_cache( [], $assoc_args, true );
			}

			if ( $this->is_vip ) {
				EE::warning( 'Nginx-helper and wp-redis plugin is installed to enable cache. Please add it in your .gitignore to avoid it from git diff and commit' );
				EE::log( 'Note: Redis cache is setup for this site so it will use wp-redis object cache but not the memcache which is mentioned in VIP development doc from mu-plugin drop-ins.' );
			}
		}

		$public_dir_path = get_public_dir( $assoc_args );
		$wp_root_dir     = $this->site_data['site_fs_path'] . '/app/htdocs/' . str_replace( '/var/www/htdocs', '', $public_dir_path );

		if ( $this->is_vip && file_exists( $wp_root_dir . '/mu-plugins' ) ) {
			// Enable VIP MU plugins.
			$this->fs->rename( $wp_root_dir . '/mu-plugins', $wp_root_dir . '/wp-content/mu-plugins' );
		}

		// Reset wp-content permission which may have been changed during git clone from host machine.
		\EE_DOCKER::docker_compose_exec( "chown -R www-data: $public_dir_path/wp-content", 'php', 'bash', 'root' );

		$this->create_site_db_entry();
		\EE::log( 'Site entry created.' );

		\EE::log( 'Creating cron entry' );
		$this->add_cron_job();

		$env_type = \EE::get_runner()->config['env'];
		if ( ! empty( $env_type ) && in_array( $env_type, [ 'develop', 'development', 'local', 'staging' ] ) ) {
			\EE::log( 'Enabling mailhog as this is a ' . $env_type . ' server.' );
			\EE::runcommand( 'mailhog enable ' . $this->site_data['site_url'] );
		}

		$this->info( [ $this->site_data['site_url'] ], [] );
	}

	/**
	 * Runs the certificate step and switches the URLs back to http when the site isn't served over HTTPS afterwards.
	 */
	private function run_ssl_step() {

		// install_wp() used https:// URLs for any SSL type.
		$installed_with_https = ! $this->skip_install && ! empty( $this->site_data['site_ssl'] );

		$this->www_ssl_wrapper( [ 'nginx' ] );

		if ( $installed_with_https && ! $this->serves_https() ) {
			$this->replace_url_scheme( 'https', 'http', false );
		}
	}

	/**
	 * Download WordPress core into the site, retrying transient failures.
	 *
	 * @param array $assoc_args Associative arguments passed during site creation.
	 *
	 * @throws \Exception When core can't be downloaded or doesn't verify against checksums.
	 */
	private function download_wp_core( $assoc_args ) {

		// An undefined function would throw an \Error, which create_site()'s catch misses.
		if ( ! function_exists( '\EE\Site\Utils\get_wp_core_download_command' ) ) {
			throw new \Exception( 'Unable to download WordPress core: site-command is too old for this site-type-wp.' );
		}

		$download_args = [
			'version'      => \EE\Utils\get_flag_value( $assoc_args, 'version', '' ),
			'locale'       => (string) $this->locale,
			'skip-content' => (bool) \EE\Utils\get_flag_value( $assoc_args, 'skip-content', false ),
		];
		// Errors that retrying can't fix.
		$fatal_errors = [ 'Release not found', 'was not found', 'Nightly builds are only available', "doesn't verify against checksums" ];
		$max_attempts = 5;

		for ( $attempt = 1; $attempt <= $max_attempts; $attempt++ ) {
			// A failed attempt may have left files behind, which a download without force refuses to overwrite.
			$download_args['force'] = $attempt > 1;

			$command = \EE\Site\Utils\get_wp_core_download_command( $this->site_data['site_container_fs_path'], $download_args );
			// -T keeps WP-CLI's stderr separate so the reason can be reported.
			$result = \EE::launch( \EE_DOCKER::docker_compose_with_custom() . " exec -T --user='www-data' php bash -c \"$command\"" );
			if ( 0 === $result->return_code ) {
				// Printed when WordPress.org's checksums can't be fetched.
				foreach ( preg_grep( '/^Warning: Could not verify WordPress core checksums/', explode( "\n", $result->stderr ) ) as $warning ) {
					\EE::warning( substr( $warning, strlen( 'Warning: ' ) ) );
				}

				return;
			}

			$lines  = array_filter( array_map( 'trim', explode( "\n", $result->stderr ) ) );
			$errors = preg_grep( '/^Error: /', $lines );
			if ( ! empty( $errors ) ) {
				$reason = preg_replace( '/^Error: /', '', end( $errors ) );
			} else {
				$reason = empty( $lines ) ? "exit code $result->return_code" : end( $lines );
			}

			foreach ( $fatal_errors as $fatal_error ) {
				if ( false !== strpos( $reason, $fatal_error ) ) {
					break 2;
				}
			}
			if ( $attempt < $max_attempts ) {
				\EE::log( "Unable to download WordPress core ($reason). Retrying..." );
			}
		}

		throw new \Exception( "Unable to download WordPress core: $reason" );
	}

	/**
	 * Download and configure WordPress according to the user passed parameters.
	 *
	 * @param array $assoc_args Associative arguments passed during site creation.
	 *
	 * @throws \EE\ExitException
	 * @throws \Exception
	 */
	private function wp_download_and_config( $assoc_args ) {

		$config_args = [
			'dbprefix',
			'dbcharset',
			'dbcollate',
			'skip-check',
		];

		$config_arguments = '';
		if ( ! empty( $assoc_args ) ) {
			foreach ( $assoc_args as $key => $value ) {
				$config_arguments .= in_array( $key, $config_args, true ) ? ' --' . $key . '=' . $value : '';
			}
		}

		\EE::log( 'Downloading and configuring WordPress.' );

		// Get site src path from container fs path.
		$public_dir_path = str_replace( '/var/www/htdocs/', '', trailingslashit( $this->site_data['site_container_fs_path'] ) );
		if ( ! empty( $public_dir_path ) ) {

			$wp_cli_data = EE\Utils\mustache_render( SITE_WP_TEMPLATE_ROOT . '/wp-cli.yml.mustache', [ 'wp_path' => $public_dir_path ] );
			$this->fs->dumpFile( $this->site_data['site_fs_path'] . '/app/htdocs/wp-cli.yml', $wp_cli_data );

			\EE_DOCKER::docker_compose_exec( sprintf( 'mkdir -p %s', $public_dir_path ), 'php', 'bash', 'root' );
		}

		\EE_DOCKER::docker_compose_exec( 'chown -R www-data: /var/www/', 'php', 'bash', 'root' );

		$this->download_wp_core( $assoc_args );

		if ( 'db' === $this->site_data['db_host'] ) {
			$mysql_unhealthy = true;
			$health_chk      = sprintf( "mysql --user='root' --password='%s' --host='db' -e exit", $this->site_data['db_root_password'] );
			$count           = 0;
			while ( $mysql_unhealthy ) {
				$mysql_unhealthy = ! \EE_DOCKER::docker_compose_exec( $health_chk, 'php', 'bash', 'root' );
				if ( $count++ > 180 ) {
					break;
				}
				sleep( 1 );
			}
		}

		// Added wp-config.php debug constants referred from https://codex.wordpress.org/Debugging_in_WordPress.
		$extra_php = 'if ( isset( \$_SERVER[\'HTTP_X_FORWARDED_PROTO\'] ) && \$_SERVER[\'HTTP_X_FORWARDED_PROTO\'] == \'https\' ) {'
			. "\n" . '	\$_SERVER[\'HTTPS\'] = \'on\';'
			. "\n}\n\n"
			. '// Enable Debug logging to the /wp-content/debug.log file'
			. "\n" . 'define( \'WP_DEBUG_LOG\', false );' . "\n\n"
			. '// Disable display of errors and warnings.'
			. "\n" . 'define( \'WP_DEBUG_DISPLAY\', false );'
			. "\n" . '@ini_set( \'display_errors\', 0 );' . "\n\n"
			. '// Use dev versions of core JS and CSS files (only needed if you are modifying these core files)'
			. "\n" . 'define( \'SCRIPT_DEBUG\', false );';

		if ( 'wp' !== $this->site_data['app_sub_type'] ) {
			$extra_php .= "\n\n// Disable cookie domain.\ndefine( 'COOKIE_DOMAIN', false );";
		}

		if ( $this->is_vip ) {
			$extra_php .= "\n\nif ( file_exists( ABSPATH . '/wp-content/mu-plugins/000-pre-vip-config/requires.php' ) ) {\n	require_once( ABSPATH . '/wp-content/mu-plugins/000-pre-vip-config/requires.php' );\n}";
			$extra_php .= "\n\nif ( file_exists( ABSPATH . '/wp-content/vip-config/vip-config.php' ) ) {\n	require_once( ABSPATH . '/wp-content/vip-config/vip-config.php' );\n}";
		}

		$db_host                  = isset( $this->site_data['db_port'] ) ? $this->site_data['db_host'] . ':' . $this->site_data['db_port'] : $this->site_data['db_host'];
		$wp_config_create_command = sprintf( 'wp config create --dbuser=%s --dbname=%s --dbpass=%s --dbhost=%s %s --extra-php="%s"', escapeshellarg( $this->site_data['db_user'] ), escapeshellarg( $this->site_data['db_name'] ), escapeshellarg( $this->site_data['db_password'] ), escapeshellarg( $db_host ), $config_arguments, $extra_php );

		try {
			if ( ! \EE_DOCKER::docker_compose_exec( $wp_config_create_command, 'php', 'bash', 'www-data' ) ) {
				throw new \Exception( sprintf( 'Couldn\'t connect to %s:%s or there was issue in `wp config create`. Please check logs.', $this->site_data['db_host'], $this->site_data['db_port'] ) );
			}

			$default_wp_config_path = sprintf( '%s/wp-config.php', $this->site_data['site_container_fs_path'] );
			$level_above_path       = preg_replace( '/[^\/]+$/', '', $this->site_data['site_container_fs_path'] );
			$new_wp_config_path     = sprintf( '%swp-config.php', $level_above_path );

			$move_wp_config_command = sprintf( 'mv %1$s %2$s', $default_wp_config_path, $new_wp_config_path );
			if ( ! \EE_DOCKER::docker_compose_exec( $move_wp_config_command, 'php', 'bash', 'www-data' ) ) {
				throw new \Exception( sprintf( 'Couldn\'t move wp-config.php from %1$s to %2$s', $default_wp_config_path, $new_wp_config_path ) );
			}
			EE::log( sprintf( 'Moved %1$s to %2$s successfully', $default_wp_config_path, $new_wp_config_path ) );

		} catch ( \Exception $e ) {
			$this->catch_clean( $e );
		}

	}

	/**
	 * Adds the site's EasyEngine cron job and, once it exists, hands WP-Cron to it.
	 */
	private function add_cron_job() {

		$cron_interval = rand( 0, 9 );
		$cron_command  = 'wp' === $this->site_data['app_sub_type'] ? self::CRON_COMMAND : self::MULTISITE_CRON_COMMAND;
		$cron_create   = 'cron create ' . $this->site_data['site_url'] . " --user=www-data --command='$cron_command' --schedule='$cron_interval/10 * * * *'";
		$cron_result = \EE::runcommand(
			$cron_create,
			[
				'exit_error' => false,
				'return'     => 'all',
			]
		);
		// The site works without the job, so a failed create only keeps WP-Cron on page loads.
		if ( 0 === $cron_result->return_code ) {
			$this->disable_wp_cron();
		} else {
			$cron_warning = "The site's cron job was not created, so WP-Cron keeps running on page loads. Add the job later with: ee $cron_create";
			\EE::warning( $cron_warning . "\n" . $cron_result->stderr );
		}
	}

	/**
	 * Hands WP-Cron to the site's EasyEngine cron job. Called once the job exists, so the constant never leaves the site without a runner.
	 */
	private function disable_wp_cron() {

		// wp_download_and_config() moved wp-config.php one level above the WordPress root; /var/www is the site's app dir.
		$config_dir = substr( dirname( $this->site_data['site_container_fs_path'] ), strlen( '/var/www' ) );
		$wp_config  = $this->site_data['site_fs_path'] . "/app$config_dir/wp-config.php";
		$config     = (string) file_get_contents( $wp_config );
		$anchor     = strpos( $config, "/* That's all, stop editing!" );
		// Guarded and after the VIP requires, so a value set there wins.
		$define = "// WP-Cron runs from this site's EasyEngine cron job (ee cron list).\n"
			. "if ( ! defined( 'DISABLE_WP_CRON' ) ) {\n\tdefine( 'DISABLE_WP_CRON', true );\n}\n\n";

		if ( false === $anchor || ! $this->replace_file( $wp_config, substr_replace( $config, $define, $anchor, 0 ) ) ) {
			\EE::warning( "Could not set DISABLE_WP_CRON in $wp_config: WP-Cron still runs on page loads too." );
		}
	}

	/**
	 * Replaces a file through a complete temp copy with its mode and owner, so a failed write leaves the original intact.
	 */
	private function replace_file( $path, $content ) {

		// Next to the file, so rename() stays atomic; tempnam() may fall back to another filesystem.
		$tmp = "$path.ee-tmp";
		$ok  = strlen( $content ) === file_put_contents( $tmp, $content )
			&& chmod( $tmp, fileperms( $path ) & 07777 )
			&& chown( $tmp, fileowner( $path ) )
			&& chgrp( $tmp, filegroup( $path ) )
			&& rename( $tmp, $path );
		if ( ! $ok && file_exists( $tmp ) ) {
			unlink( $tmp );
		}

		return $ok;
	}

	/**
	 * Install WordPress with given credentials.
	 */
	private function install_wp() {

		\EE::log( "Installing WordPress site." );
		chdir( $this->site_data['site_fs_path'] );

		$wp_install_command   = 'install';
		$maybe_multisite_type = '';

		if ( 'subdom' === $this->site_data['app_sub_type'] || 'subdir' === $this->site_data['app_sub_type'] ) {
			$wp_install_command   = 'multisite-install';
			$maybe_multisite_type = $this->site_data['app_sub_type'] === 'subdom' ? '--subdomains' : '';
		}

		$prefix          = ( $this->site_data['site_ssl'] ) ? 'https://' : 'http://';
		$install_command = sprintf( 'wp core %s --url=%s --title=%s --admin_user=%s', $wp_install_command, escapeshellarg( $prefix . $this->site_data['site_url'] ), escapeshellarg( $this->site_data['app_admin_url'] ), escapeshellarg( $this->site_data['app_admin_username'] ) );
		$install_command .= $this->site_data['app_admin_password'] ? ' --admin_password=' . escapeshellarg( $this->site_data['app_admin_password'] ) : '';
		$install_command .= sprintf( ' --admin_email=%s %s', escapeshellarg( $this->site_data['app_admin_email'] ), $maybe_multisite_type );

		$secrets = array_filter( [ $this->site_data['app_admin_username'], $this->site_data['app_admin_email'], $this->site_data['app_admin_password'] ], function ( $value ) {
			return '' !== (string) $value;
		} );
		// The command holds the escaped forms, which differ from the raw values when they contain a quote; mask those first.
		$obfuscate    = array_merge( array_map( 'escapeshellarg', $secrets ), $secrets );
		$core_install = \EE_DOCKER::docker_compose_exec( $install_command, 'php', 'bash', 'www-data', '', false, false, $obfuscate );

		if ( ! $core_install ) {
			throw new \Exception( 'WordPress install failed. Please check logs.' );
		}

		\EE_DOCKER::docker_compose_exec( 'wp rewrite structure "/%year%/%monthnum%/%day%/%postname%/" --hard', 'php', 'bash', 'www-data' );

		$env_type = \EE::get_runner()->config['env'];
		$env_type = in_array( $env_type, [ 'production', 'staging', 'development', 'local' ] ) ? $env_type : '';
		if ( ! empty( $env_type ) ) {
			\EE_DOCKER::docker_compose_exec( 'wp config set --type=constant WP_ENVIRONMENT_TYPE  \'' . $env_type . '\' ', 'php', 'bash', 'www-data' );
		}

		\EE::success( $prefix . $this->site_data['site_url'] . ' has been created successfully!' );
	}

	/**
	 * Check access of wp-content repo provided from --vip flag/arg.
	 *
	 * @param string $wp_content_repo git repo url or user/repo-name.
	 *
	 * @return void
	 */
	private function check_repo_access( $wp_content_repo ) {

		$this->is_vip                    = true;
		$this->site_meta['vip_repo_url'] = $wp_content_repo;

		$git_check = \EE::exec( 'command -v git' );

		if ( ! $git_check ) {
			EE::error( 'git command not found. Please install git to setup vip github repo.' );
		}

		$check_repo_access = false;

		if ( $this->vip_go_skeleton !== $wp_content_repo ) {
			EE::warning( 'Your repo is being cloned at wp-content directory make sure the repo has wp-content data.' );

			EE::log( "Checking VIP repo access..." );

			$is_valid_git_url = false;

			if ( 0 === strpos( $wp_content_repo, 'git@github.com' ) ) {
				$is_valid_git_url = true;
			}

			if ( 0 === strpos( $wp_content_repo, 'https://github.com' ) ) {
				$is_valid_git_url = true;
			}

			if ( empty( $is_valid_git_url ) ) {
				$ssh_git_url = 'git@github.com:' . $wp_content_repo . '.git';

				$is_valid_git_url = EE::exec( 'git ls-remote --exit-code -h ' . $ssh_git_url );

				if ( $is_valid_git_url ) {
					$wp_content_repo                 = $ssh_git_url;
					$this->site_meta['vip_repo_url'] = $ssh_git_url;
					$check_repo_access               = true;
				} else {
					$https_git_url    = 'https://github.com/' . $wp_content_repo . '.git';
					$is_valid_git_url = EE::exec( 'git ls-remote --exit-code -h ' . $https_git_url );

					if ( $is_valid_git_url ) {
						$wp_content_repo                 = $https_git_url;
						$this->site_meta['vip_repo_url'] = $https_git_url;
						$check_repo_access               = true;
					}
				}
			}
		}

		if ( empty( $check_repo_access ) ) {
			$check_repo_access = \EE::exec( 'git ls-remote --exit-code -h ' . $wp_content_repo );

			if ( ! $check_repo_access ) {
				EE::error( "Could not read from remote repository. Please make sure you have the correct access rights and the repository exists." );
			}
		}

		EE::log( "Repo access check completed." );
	}

	/**
	 * Setup VIP Repo and mu plugins into wp-content.
	 */
	private function setup_vip( $assoc_args ) {

		\EE::log( "Setting up VIP Go environment. This may take time based on your repo size, please wait for a while..." );

		$public_dir_path  = get_public_dir( $assoc_args );
		$site_wp_root_dir = $this->site_data['site_fs_path'] . '/app/htdocs/' . str_replace( '/var/www/htdocs', '', $public_dir_path );

		chdir( $site_wp_root_dir );

		if ( file_exists( './wp-content' ) ) {
			$this->fs->rename( './wp-content', './wp-content-bkp' );
		}

		$repo_clone_cmd = 'git clone ' . $this->site_meta['vip_repo_url'] . ' wp-content';

		$vip_repo_clone = \EE::exec( $repo_clone_cmd, true, true );

		if ( ! $vip_repo_clone ) {
			\EE::warning( 'Git clone failed. Please check your repo access.' );

			$this->fs->rename( './wp-content-bkp', './wp-content' );
		}

		if ( file_exists( './wp-content-bkp' ) ) {
			$this->fs->remove( './wp-content-bkp' );
		}

		if ( ! empty( $this->cache_type ) ) {
			// Add uploads dir if not exists - this will require during cache operation from nginx-helper.
			$this->fs->mkdir( './wp-content/uploads' );
		}

		$skip_vip_mu_plugins = false;

		if ( file_exists( './wp-content/mu-plugins' ) ) {
			EE::warning( 'You already have mu-plugins directory from your remote repo. This should be used from VIP mu plugins. Please move your all current mu-plugins to client-mu-plugins.' );
			$move_mu_plugins = EE::confirm( 'Continue to move your mu-plugins to client-mu-plugins?', $assoc_args, false );

			if ( $move_mu_plugins ) {
				if ( file_exists( './wp-content/client-mu-plugins' ) ) {
					EE::warning( 'It seems you already have client-mu-plugins directory. Please move your mu-plugins to proper place to and manually install VIP mu-plugins using below command.' );
					EE::log( 'git clone --depth=1 ' . $this->vip_go_mu_plugins . ' mu-plugins' );
					$skip_vip_mu_plugins = true;
				} else {
					$this->fs->rename( './wp-content/mu-plugins', './wp-content/client-mu-plugins' );
					EE::log( 'Moved all mu-plugins to client-mu-plugins successfully.' );
				}
			} else {
				$skip_vip_mu_plugins = true;
			}
		}

		if ( $skip_vip_mu_plugins ) {
			EE::log( 'VIP mu-plugins installation is skipped.' );
		} else {
			// Clone at wp root dir and move it to wp-content dir later.
			// Spacial case for --cache where file operations are happening and vip mu plugins are preventing this.
			$mu_plugins_clone_cmd = 'git clone --depth=1 ' . $this->vip_go_mu_plugins . ' mu-plugins';

			$mu_plugins_clone = \EE::exec( $mu_plugins_clone_cmd );

			if ( ! $mu_plugins_clone ) {
				\EE::warning( 'VIP mu-plugin git clone failed. Please check if  ' . $this->vip_go_mu_plugins . ' repo is accessible to you.' );

				$this->fs->remove( './mu-plugins' );
			}
		}

		// Get back to root dir.
		chdir( $this->site_data['site_fs_path'] );

		// Reset wp-content permission which may have been changed during git clone from host machine. Making it `/var/www/htdocs/` so that it accomodates the changes of `--public-dir` input if any.
		\EE_DOCKER::docker_compose_exec( 'chown -R www-data: /var/www/htdocs/', 'php', 'bash', 'root' );

		\EE::log( "VIP Go environment setup completed." );
	}

	/**
	 * Function to save the site configuration entry into database.
	 */
	private function create_site_db_entry() {

		$data = [
			'site_url'               => $this->site_data['site_url'],
			'site_type'              => $this->site_data['site_type'],
			'app_admin_url'          => $this->site_data['app_admin_url'],
			'app_admin_email'        => $this->site_data['app_admin_email'],
			'app_mail'               => 'postfix',
			'app_sub_type'           => $this->site_data['app_sub_type'],
			'alias_domains'          => $this->site_data['alias_domains'],
			'cache_nginx_browser'    => (int) $this->cache_type,
			'cache_nginx_fullpage'   => (int) $this->cache_type,
			'cache_mysql_query'      => (int) $this->cache_type,
			'cache_app_object'       => (int) $this->cache_type,
			'cache_host'             => $this->site_data['cache_host'],
			'proxy_cache'            => $this->site_data['proxy_cache'],
			'site_fs_path'           => $this->site_data['site_fs_path'],
			'db_name'                => $this->site_data['db_name'],
			'db_user'                => $this->site_data['db_user'],
			'db_host'                => $this->site_data['db_host'],
			'db_port'                => isset( $this->site_data['db_port'] ) ? $this->site_data['db_port'] : '',
			'db_password'            => $this->site_data['db_password'],
			'db_root_password'       => $this->site_data['db_root_password'],
			'site_ssl'               => $this->site_data['site_ssl'],
			'site_ssl_wildcard'      => 'subdom' === $this->site_data['app_sub_type'] || $this->site_data['site_ssl_wildcard'] ? 1 : 0,
			'php_version'            => $this->site_data['php_version'],
			'created_on'             => date( 'Y-m-d H:i:s', time() ),
			'site_container_fs_path' => rtrim( $this->site_data['site_container_fs_path'], '/' ),
		];

		if ( ! $this->skip_install ) {
			$data['app_admin_username'] = $this->site_data['app_admin_username'];
			$data['app_admin_password'] = $this->site_data['app_admin_password'];
		}

		try {
			$site_id = Site::create( $data );

			if ( ! $site_id ) {
				throw new \Exception( 'Error creating site entry in database.' );
			}

			$vip_repo_url = $this->site_meta['vip_repo_url'] ?? '';

			if ( ! empty( $vip_repo_url ) ) {
				Site_Meta::set( $site_id, 'vip_repo_url', $vip_repo_url );
				Site_Meta::set( $site_id, 'is_vip', true );
			}
		} catch ( \Exception $e ) {
			$this->catch_clean( $e );
		}
	}

	/**
	 * Funciton to update ssl of a site.
	 */
	protected function update_ssl( $assoc_args ) {

		parent::update_ssl( $assoc_args );

		$ssl = get_flag_value( $assoc_args, 'ssl' );
		// A manual DNS-01 challenge keeps the site on HTTP; site_scheme_changed() switches the URLs once ssl-verify succeeds.
		if ( 'off' !== $ssl && ! $this->serves_https() ) {
			return;
		}

		$this->replace_url_scheme( 'off' === $ssl ? 'https' : 'http', 'off' === $ssl ? 'http' : 'https' );
	}

	/**
	 * Switches the WordPress URLs when site-command changes the site's scheme outside `ee site update --ssl`.
	 *
	 * @param string $scheme The scheme the site is served over now: http or https.
	 */
	protected function site_scheme_changed( $scheme ) {

		chdir( $this->site_data['site_fs_path'] );
		// A site created with --skip-install has no URLs to switch yet.
		if ( ! EE::exec( \EE_DOCKER::docker_compose_with_custom() . ' exec php wp core is-installed' ) ) {
			return;
		}

		$this->replace_url_scheme( 'https' === $scheme ? 'http' : 'https', $scheme );
	}

	/**
	 * Whether the site is served over HTTPS. site-command keeps it on HTTP when its certificate could not be issued (it
	 * clears site_ssl) and while a manual DNS-01 challenge waits for `ee site ssl-verify`.
	 *
	 * @return bool
	 */
	private function serves_https() {

		if ( empty( $this->site_data['site_ssl'] ) ) {
			return false;
		}

		// Older site-command versions have no pending state.
		return ! function_exists( '\EE\Site\Utils\is_le_ssl_pending' ) || ! \EE\Site\Utils\is_le_ssl_pending( $this->site_data['site_url'], $this->site_data['site_ssl'] );
	}

	/**
	 * Rewrites the site's URLs in its database from one scheme to the other.
	 *
	 * @param string $from   Scheme of the URLs now.
	 * @param string $to     Scheme to switch them to.
	 * @param bool   $backup Whether to export the database first.
	 */
	private function replace_url_scheme( $from, $to, $backup = true ) {

		chdir( $this->site_data['site_fs_path'] );

		EE::log( 'Running search-replace.' );
		$backup_success  = false;
		$backup_location = EE_BACKUP_DIR . '/' . $this->site_data['site_url'] . '/' . $this->site_data['site_url'] . '.db';
		if ( $backup ) {
			EE::log( 'Taking database backup before search-replace.' );
			EE::exec( sprintf( \EE_DOCKER::docker_compose_with_custom() . ' exec php wp db export --skip-ssl %s.db', $this->site_data['site_url'] ) );

			$db_file = $this->site_data['site_fs_path'] . '/app/htdocs/' . $this->site_data['site_url'] . '.db';
			$this->fs->mkdir( dirname( $backup_location ) );

			if ( $this->fs->exists( $db_file ) ) {
				$this->fs->remove( $backup_location );
				$this->fs->rename( $db_file, $backup_location );
				$backup_success = true;
			}
		}

		$extra_flags = '--precise';
		$extra_flags .= ( 'wp' === $this->site_data['app_sub_type'] ) ? '' : ' --network';

		$search_replace = sprintf( 'wp search-replace %2$s://%1$s %3$s://%1$s %4$s', $this->site_data['site_url'], $from, $to, $extra_flags );
		if ( EE::exec( \EE_DOCKER::docker_compose_with_custom() . ' exec php ' . $search_replace, true, true ) ) {
			EE::success( 'Successfully completed search-replace.' );
		} else {
			EE::warning( sprintf( 'The site URLs could not be switched to %1$s. Run `ee shell %2$s --command=\'%3$s\'` to switch them.', $to, $this->site_data['site_url'], $search_replace ) );
		}

		if ( 'subdom' === $this->site_data['app_sub_type'] ) {
			$this->replace_subsite_url_scheme( $from, $to );
		}

		if ( $backup_success ) {
			EE::log( "In case something is not working as intended, you can restore your DB from backup file generated before search-replace located at:\n `$backup_location`\nand proceed with search-replace according to your needs." );
		}
	}

	/**
	 * Switches the scheme of the subdomain subsites, whose origins the network-wide search for the site's own origin doesn't match.
	 *
	 * @param string $from Scheme of the URLs now.
	 * @param string $to   Scheme to switch them to.
	 */
	private function replace_subsite_url_scheme( $from, $to ) {

		$compose = \EE_DOCKER::docker_compose_with_custom();
		$sites   = EE::launch( $compose . ' exec -T php wp site list --field=url' );
		if ( $sites->return_code ) {
			EE::warning( 'Could not list the subsites, so their URLs were not switched to ' . $to . '.' );

			return;
		}

		$suffix = '.' . $this->site_data['site_url'];
		foreach ( preg_split( '/\R/', trim( $sites->stdout ) ) as $url ) {
			$host = (string) parse_url( trim( $url ), PHP_URL_HOST );
			// Only subdomains of the site are covered by its certificate; mapped domains keep their scheme.
			// The host goes into a shell command unquoted, so accept plain hostnames only.
			if ( parse_url( trim( $url ), PHP_URL_SCHEME ) !== $from || substr( $host, -strlen( $suffix ) ) !== $suffix || ! preg_match( '/^[a-z0-9.-]+$/i', $host ) ) {
				continue;
			}

			$search_replace = sprintf( 'wp search-replace %2$s://%1$s %3$s://%1$s --precise --network', $host, $from, $to );
			if ( ! EE::exec( $compose . ' exec php ' . $search_replace, true, true ) ) {
				EE::warning( sprintf( 'The URLs of %1$s could not be switched to %2$s. Run `ee shell %3$s --command=\'%4$s\'` to switch them.', $host, $to, $this->site_data['site_url'], $search_replace ) );
			}
		}
	}

	/**
	 * Restarts containers associated with site.
	 * When no service(--nginx etc.) is specified, all site containers will be restarted.
	 *
	 * [<site-name>]
	 * : Name of the site.
	 *
	 * [--all]
	 * : Restart all containers of site.
	 *
	 * [--nginx]
	 * : Restart nginx container of site.
	 *
	 * [--php]
	 * : Restart php container of site.
	 *
	 * [--db]
	 * : Restart db container of site.
	 *
	 * ## EXAMPLES
	 *
	 *     # Restart all containers of site
	 *     $ ee site restart example.com
	 *
	 *     # Restart single container of site
	 *     $ ee site restart example.com --nginx
	 *
	 */
	public function restart( $args, $assoc_args, $whitelisted_containers = [] ) {

		$args                   = auto_site_name( $args, 'site', __FUNCTION__ );
		$this->site_data        = get_site_info( $args, false );
		$whitelisted_containers = [ 'nginx', 'php' ];

		if ( 'db' === $this->site_data['db_host'] ) {
			$whitelisted_containers[] = 'db';
		}

		parent::restart( $args, $assoc_args, $whitelisted_containers );
	}

	/**
	 * Reload services in containers without restarting container(s) associated with site.
	 * When no service(--nginx etc.) is specified, all services will be reloaded.
	 *
	 * [<site-name>]
	 * : Name of the site.
	 *
	 * [--all]
	 * : Reload all services of site(which are supported).
	 *
	 * [--nginx]
	 * : Reload nginx service in container.
	 *
	 * [--php]
	 * : Reload php container of site.
	 *
	 * ## EXAMPLES
	 *
	 *     # Reload all containers of site
	 *     $ ee site reload example.com
	 *
	 *     # Reload single containers of site
	 *     $ ee site reload example.com --nginx
	 *
	 */
	public function reload( $args, $assoc_args, $whitelisted_containers = [], $reload_commands = [] ) {
		$whitelisted_containers = [ 'nginx', 'php' ];
		$reload_commands['php'] = "php bash -c 'kill -USR2 1'";
		parent::reload( $args, $assoc_args, $whitelisted_containers, $reload_commands );
	}


	/**
	 * Share a site online using ngrok.
	 *
	 * ## OPTIONS
	 *
	 * <site-name>
	 * : Name of website.
	 *
	 * [--disable]
	 * : Take online link down.
	 *
	 * [--refresh]
	 * : Refresh site share if link has expired.
	 *
	 * [--token=<token>]
	 * : ngrok token.
	 *
	 * ## EXAMPLES
	 *
	 *     # Share a site online
	 *     $ ee site share example.com
	 *
	 *     # Refresh shareed link if expired
	 *     $ ee site share example.com --refresh
	 *
	 *     # Disable online link
	 *     $ ee site share example.com --disable
	 *
	 */
	public function share( $args, $assoc_args ) {

		parent::share( $args, $assoc_args );

		$disable = get_flag_value( $assoc_args, 'disable', false );
		$refresh = get_flag_value( $assoc_args, 'refresh', false );

		if ( $refresh ) {
			return;
		}

		EE::log( 'Running additional WordPress configurations.' );
		chdir( $this->site_data->site_fs_path );
		if ( $disable ) {
			\EE_DOCKER::docker_compose_exec( 'wp plugin delete relative-url', 'php', 'bash', 'www-data' );
			\EE_DOCKER::docker_compose_exec( 'wp config delete WP_SITEURL', 'php', 'bash', 'www-data' );
			\EE_DOCKER::docker_compose_exec( 'wp config delete WP_HOME', 'php', 'bash', 'www-data' );
		} else {
			\EE_DOCKER::docker_compose_exec( 'wp plugin install relative-url --activate', 'php', 'bash', 'www-data' );
			$set_url = 'http://\' . empty( \$_SERVER[\'HTTP_HOST\'] ) ? \'' . $this->site_data->site_url . '\'  : \$_SERVER[\'HTTP_HOST\']';
			\EE_DOCKER::docker_compose_exec( 'wp config set --type=constant WP_SITEURL \'' . $set_url . '\' --raw', 'php', 'bash', 'www-data' );
			\EE_DOCKER::docker_compose_exec( 'wp config set --type=constant WP_HOME \'' . $set_url . '\' --raw', 'php', 'bash', 'www-data' );
		}

		EE::success( 'WordPress configurations updated for publish.' );
	}

	/**
	 * Database and user a failed create may drop: only the ones this run created.
	 *
	 * @return array
	 */
	private function get_rollback_db_data() {

		if ( ! $this->created_global_db ) {
			return [];
		}

		return [
			'db_host' => $this->site_data['db_host'],
			'db_user' => $this->site_data['db_user'],
			'db_name' => $this->site_data['db_name'],
		];
	}

	/**
	 * Catch and clean exceptions.
	 *
	 * @param \Exception $e
	 */
	private function catch_clean( $e ) {
		\EE\Utils\delem_log( 'site cleanup start' );
		\EE::warning( $e->getMessage() );
		\EE::warning( 'Initiating clean-up.' );
		$this->delete_site( $this->level, $this->site_data['site_url'], $this->site_data['site_fs_path'], $this->get_rollback_db_data() );
		\EE\Utils\delem_log( 'site cleanup end' );
		\EE::log( 'Report bugs here: https://github.com/EasyEngine/site-type-wp' );
		exit( 1 );
	}

	/**
	 * Roll back on interrupt.
	 */
	protected function rollback() {
		\EE::warning( 'Exiting gracefully after rolling back. This may take some time.' );
		if ( $this->level > 0 || $this->created_global_db ) {
			$this->delete_site( $this->level, $this->site_data['site_url'], $this->site_data['site_fs_path'], $this->get_rollback_db_data() );
		}
		\EE::success( 'Rollback complete. Exiting now.' );
		exit( 1 );
	}

}
