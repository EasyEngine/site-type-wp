<?php

namespace EE\Migration;

use EE;
use EE\Model\Site;

/**
 * Brings the PHP rules in main.conf of existing WordPress sites in line with the template, where they are still as EasyEngine wrote them:
 * the subdirectory multisite php rewrite leaves admin-tools pages at /ee-admin/ only, and PHP under uploads is denied whatever the path's case.
 */
class UpdateNginxPhpRules extends Base {

	const OLD_RULE = 'rewrite ^(/[^/]+)?(/.*\.php) $2 last;';
	const NEW_RULE = 'rewrite ^(/(?!(?i)ee-admin/)[^/]+)?(/(?!(?i)ee-admin/).*\.php) $2 last;';

	const SUBDIR_MARKER = '# WPSUBDIRECTORY NGINX CONFIGURATION';

	const INDEX_LINE = "\tindex index.php index.html index.htm;\n";

	const UPLOADS_DENY = "\n\t# Disallow php in upload folder, whatever the case: macOS filesystems ignore case and may fold the long s (U+017F) to s.\n"
		. "\t# Kept above the \\.php$ locations: the first matching regex location wins.\n"
		. "\tlocation ~* \"(?s)^/wp-content/upload(?:s|\\xC5\\xBF)/.*\\.php$\" {\n"
		. "\t\tdeny all;\n"
		. "\t}\n";

	const OLD_UPLOADS = "\t# Disallow php in upload folder\n"
		. "\tlocation /wp-content/uploads/ {\n"
		. "\t\tlocation ~ \\.php$ {\n"
		. "\t\t\t#Prevent Direct Access Of PHP Files From Web Browsers\n"
		. "\t\t\tdeny all;\n"
		. "\t\t}\n"
		. "\t}\n";

	const NEW_UPLOADS = "\t# Missing uploads get nginx's 404 instead of a WordPress page.\n"
		. "\tlocation /wp-content/uploads/ {\n"
		. "\t}\n";

	/** @var Site[] */
	private $sites = [];

	/** @var array site_url => [ 'site' => Site, 'file' => string, 'dir' => string, 'backup' => string ] for every main.conf changed by up(). */
	private $changed = [];

	/** @var array site_url => nginx container ID seen by up(), for running sites. */
	private $containers = [];

	/** @var string|null */
	private $backup_root;

	public function __construct() {

		parent::__construct();
		if ( $this->is_first_execution ) {
			$this->skip_this_migration = true;

			return;
		}

		try {
			$sites = Site::all() ?: [];
		} catch ( \Throwable $e ) {
			EE::warning( "Skipped the nginx php rules update: could not list the sites ({$e->getMessage()})." );
			$sites = [];
		}
		$this->sites = array_filter(
			$sites,
			function ( $site ) {
				return 'wp' === $site->site_type;
			}
		);
		if ( empty( $this->sites ) ) {
			$this->skip_this_migration = true;
		}
	}

	/**
	 * Update the rules in every site's main.conf. Problems with one site are warnings, so they never block the upgrade.
	 */
	public function up() {

		if ( $this->skip_this_migration ) {
			EE::debug( 'Skipping nginx php rules migration as it is not needed.' );

			return;
		}

		$this->backup_root = EE_BACKUP_DIR . '/nginx-php-rules-' . date( 'Ymd-His' );
		if ( file_exists( $this->backup_root ) ) {
			$this->backup_root .= '-' . getmypid();
		}

		foreach ( $this->sites as $site ) {
			try {
				$this->update_site( $site );
			} catch ( \Throwable $e ) {
				EE::warning( "Skipped updating the nginx php rules of $site->site_url: {$e->getMessage()}. Run: ee site reload $site->site_url --nginx" );
			}
		}

		if ( empty( $this->changed ) ) {
			return;
		}

		EE::log( 'Updated the nginx php rules in main.conf of ' . count( $this->changed ) . ' site(s). The original files are in ' . $this->backup_root );

		// A container the image migration recreates reads the new file anyway; reload only the others, after it.
		EE::add_hook( 'after_docker_image_migration', [ $this, 'reload_unchanged_containers' ] );
	}

	/**
	 * Restore the original main.conf files and reload the running sites.
	 */
	public function down() {

		if ( empty( $this->changed ) ) {
			return;
		}

		$sites = array_column( $this->changed, 'site' );
		$this->restore_files();

		foreach ( $sites as $site ) {
			if ( $site->site_enabled ) {
				$id = $this->get_nginx_container( $site );
				if ( null !== $id && '' !== $id ) {
					$this->reload_nginx( $site->site_url, $id );
				}
			}
		}
	}

	/**
	 * Reload nginx of the sites whose nginx container is still the one up() saw.
	 */
	public function reload_unchanged_containers() {

		foreach ( $this->containers as $site_url => $id ) {
			if ( ! isset( $this->changed[ $site_url ] ) ) {
				continue;
			}
			$now = $this->get_nginx_container( $this->changed[ $site_url ]['site'] );
			if ( $now !== $id ) {
				if ( null !== $now ) {
					EE::debug( "$site_url: nginx container was recreated or stopped, no reload needed." );
				}
				continue;
			}
			$this->reload_nginx( $site_url, $id );
		}
		$this->containers = [];
	}

	/**
	 * Update the rules EasyEngine wrote in main.conf content.
	 *
	 * @param string $content Current content.
	 *
	 * @return array [ new content, names of the rules updated, names of the rules edited by hand ]
	 */
	public static function update_content( string $content ) {

		$updated = [];
		$edited  = [];

		$rewrite = '/^([ \t]*)' . preg_quote( self::OLD_RULE, '/' ) . '([ \t]*\r?)$/m';
		$content = preg_replace( $rewrite, '${1}' . str_replace( '$', '\$', self::NEW_RULE ) . '${2}', $content, -1, $count );
		if ( $count > 0 ) {
			$updated[] = 'subdirectory php rewrite';
		} elseif ( false !== strpos( $content, self::SUBDIR_MARKER ) && false === strpos( $content, self::NEW_RULE ) ) {
			$edited[] = 'subdirectory php rewrite';
		}

		// The deny must come before the first \.php$ location, so it goes right after the index line.
		if ( false !== strpos( $content, self::UPLOADS_DENY ) ) {
			return [ $content, $updated, $edited ];
		}
		if ( 1 === substr_count( $content, self::OLD_UPLOADS ) && 1 === substr_count( $content, self::INDEX_LINE ) ) {
			$content   = str_replace( [ self::OLD_UPLOADS, self::INDEX_LINE ], [ self::NEW_UPLOADS, self::INDEX_LINE . self::UPLOADS_DENY ], $content );
			$updated[] = 'uploads php deny';
		} else {
			$edited[] = 'uploads php deny';
		}

		return [ $content, $updated, $edited ];
	}

	/**
	 * Update one site's main.conf.
	 *
	 * @param Site $site Site to update.
	 */
	private function update_site( $site ) {

		$file   = $site->site_fs_path . '/config/nginx/conf.d/main.conf';
		$manual = "Compare the php rules in $file with a new site's main.conf, update them, then run: ee site reload $site->site_url --nginx";

		if ( ! file_exists( $file ) ) {
			return;
		}

		try {
			$base = realpath( $site->site_fs_path . '/config/nginx' );
			if ( false === $base ) {
				throw new \Exception( 'could not resolve config/nginx' );
			}
			$conf_dir = $base . '/conf.d';
			$content  = \EE\Site\Utils\get_container_file_contents( $file, $conf_dir );
		} catch ( \Throwable $e ) {
			EE::warning( "Skipped updating the nginx php rules of $site->site_url: {$e->getMessage()}. $manual" );

			return;
		}

		list( $new_content, $updated, $edited ) = self::update_content( $content );
		if ( $edited ) {
			EE::warning( "$site->site_url: main.conf has an edited " . implode( ' and ', $edited ) . ', left as is. ' . $manual );
		}
		if ( ! $updated ) {
			return;
		}

		$backup = $this->backup_root . '/' . $site->site_url . '/main.conf';
		try {
			$this->fs->mkdir( dirname( $backup ), 0700 );
			$this->fs->dumpFile( $backup, $content );
		} catch ( \Throwable $e ) {
			EE::warning( "Skipped updating the nginx php rules of $site->site_url: could not back up main.conf ({$e->getMessage()}). $manual" );

			return;
		}

		// In place, so owner, mode and inode stay (macOS bind-mounts this single file); a failed write puts the old content back itself.
		try {
			\EE\Site\Utils\put_container_file_contents( $file, $conf_dir, $new_content, $content );
		} catch ( \Throwable $e ) {
			EE::warning( "Could not update the nginx php rules of $site->site_url: {$e->getMessage()}. The original main.conf is $backup. $manual" );

			return;
		}

		$this->changed[ $site->site_url ] = [
			'site'   => $site,
			'file'   => $file,
			'dir'    => $conf_dir,
			'backup' => $backup,
		];

		$id = $site->site_enabled ? $this->get_nginx_container( $site ) : '';
		if ( null !== $id && '' !== $id ) {
			$this->containers[ $site->site_url ] = $id;
		}
		EE::debug( "$site->site_url: updated the " . implode( ' and ', $updated ) . ' in main.conf.' );
	}

	/**
	 * Restore every file changed by up().
	 */
	private function restore_files() {

		foreach ( array_keys( $this->changed ) as $site_url ) {
			$this->restore_file( $site_url );
		}
		$this->containers = [];

		if ( ! empty( $this->backup_root ) && is_dir( $this->backup_root ) && ! ( new \FilesystemIterator( $this->backup_root ) )->valid() ) {
			$this->fs->remove( $this->backup_root );
		}
	}

	/**
	 * Restore one file changed by up(); its backup is removed once restored.
	 *
	 * @param string $site_url Site.
	 */
	private function restore_file( string $site_url ) {

		$entry = $this->changed[ $site_url ];
		unset( $this->changed[ $site_url ] );

		try {
			$content = @file_get_contents( $entry['backup'] );
			if ( false === $content ) {
				throw new \Exception( 'could not read the backup' );
			}
			\EE\Site\Utils\put_container_file_contents( $entry['file'], $entry['dir'], $content );
		} catch ( \Throwable $e ) {
			EE::warning( "Could not restore {$entry['file']} ({$e->getMessage()}); its original is {$entry['backup']}" );

			return;
		}
		$this->fs->remove( dirname( $entry['backup'] ) );
		EE::debug( "$site_url: restored main.conf." );
	}

	/**
	 * @param Site $site Site.
	 *
	 * @return string|null ID of the site's running nginx container, '' when none runs, null when the lookup failed (already warned).
	 */
	private function get_nginx_container( $site ) {

		$cwd    = getcwd();
		$result = @chdir( $site->site_fs_path ) ? EE::launch( \EE_DOCKER::docker_compose_with_custom() . ' ps -q nginx' ) : null;
		if ( false !== $cwd ) {
			chdir( $cwd );
		}

		if ( null === $result || 0 !== $result->return_code ) {
			$fix = "Fix the error, then run: ee site reload $site->site_url --nginx";
			EE::warning( "Could not check the nginx container of $site->site_url, so it may still run the old configuration. $fix" );

			return null;
		}

		return trim( $result->stdout );
	}

	/**
	 * Same reload as `ee site reload --nginx`.
	 *
	 * @param string $site_url Site.
	 * @param string $id       nginx container ID.
	 */
	private function reload_nginx( string $site_url, string $id ) {

		$result = EE::launch( 'docker exec ' . escapeshellarg( $id ) . " sh -c 'nginx -t && nginx -s reload'" );
		if ( 0 === $result->return_code ) {
			EE::debug( "$site_url: reloaded nginx." );
		} else {
			EE::warning( "Could not reload nginx of $site_url: " . trim( $result->stderr ) . " Fix the error, then run: ee site reload $site_url --nginx" );
		}
	}
}
