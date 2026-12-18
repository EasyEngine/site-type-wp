<?php

namespace EE\Migration;

use EE;
use EE\Model\Cron;
use EE\Model\Site;
use EE\Site\Type\WordPress;

/**
 * Sets DISABLE_WP_CRON on WordPress sites that still have EasyEngine's cron job, which then is their only WP-Cron runner, and makes the job of a multisite run every subsite.
 *
 * WP-CLI 3 skips `wp cron event run --due-now` while WordPress's own doing_cron lock is live, and page loads re-arm that lock whenever the loopback to wp-cron.php fails, so the job could skip every run. Never fails the upgrade: sites that can't be changed get a warning.
 */
class DisableWpCron extends Base {

	private $sites = [];

	/** @var array site_url => [ 'path' => site dir, 'cron' => the job before up() rewrote it, or null ]. */
	private $changed = [];

	public function __construct() {

		parent::__construct();
		if ( $this->is_first_execution ) {
			$this->skip_this_migration = true;

			return;
		}

		$this->sites = array_filter(
			Site::all() ?: [],
			function ( $site ) {
				return 'wp' === $site->site_type;
			}
		);
		if ( empty( $this->sites ) ) {
			$this->skip_this_migration = true;
		}
	}

	public function up() {

		if ( $this->skip_this_migration ) {
			EE::debug( 'Skipping disable-wp-cron migration as it is not needed.' );

			return;
		}

		foreach ( $this->sites as $site ) {
			try {
				$this->update_site( $site );
			} catch ( \Throwable $e ) {
				EE::warning( "Could not set DISABLE_WP_CRON on $site->site_url: " . $e->getMessage() );
			}
		}
	}

	/**
	 * Put back the job commands and remove the constants added by up().
	 */
	public function down() {

		foreach ( array_reverse( $this->changed, true ) as $site_url => $change ) {
			try {
				if ( $change['cron'] ) {
					self::set_command( $change['cron']->id, $change['cron']->command );
				}
				chdir( $change['path'] );
				if ( 0 !== $this->wp( 'config delete DISABLE_WP_CRON --type=constant' )->return_code ) {
					throw new \Exception( '`wp config delete DISABLE_WP_CRON` failed' );
				}
			} catch ( \Throwable $e ) {
				EE::warning( "Could not remove DISABLE_WP_CRON from $site_url: " . $e->getMessage() );
			}
		}
		$this->changed = [];
	}

	/**
	 * @param Site $site Site to update.
	 */
	private function update_site( $site ) {

		$job = $this->get_default_job( $site->site_url );
		if ( ! $job ) {
			// Without the job, the constant would stop the site's WP-Cron.
			EE::log( "Left WP-Cron of $site->site_url as is: its EasyEngine cron job '" . WordPress::CRON_COMMAND . "' was removed or changed." );

			return;
		}

		$manual = "ee shell $site->site_url --command='wp config set DISABLE_WP_CRON true --raw --type=constant'";
		if ( 'wp' !== $site->app_sub_type ) {
			$manual .= " and ee cron update $job->id --command='" . WordPress::MULTISITE_CRON_COMMAND . "'";
		}

		if ( ! $site->site_enabled ) {
			EE::warning( "Skipped setting DISABLE_WP_CRON on $site->site_url: the site is disabled. After enabling it, run: $manual" );

			return;
		}

		chdir( $site->site_fs_path );
		// Loads WordPress, so a value set in a file wp-config.php requires, or in a plugin, counts too.
		$code   = 'echo "DISABLE_WP_CRON:", defined( "DISABLE_WP_CRON" ) ? "defined" : "undefined";';
		$result = $this->wp( 'eval ' . escapeshellarg( $code ) );
		if ( ! preg_match( '/DISABLE_WP_CRON:(defined|undefined)/', $result->stdout, $matches ) ) {
			EE::warning( "Skipped setting DISABLE_WP_CRON on $site->site_url: WordPress did not load (" . $this->last_line( $result ) . "). Once it works, run: $manual" );

			return;
		}
		if ( 'defined' === $matches[1] ) {
			EE::log( "Left WP-Cron of $site->site_url as is: DISABLE_WP_CRON is already defined." );

			return;
		}

		$result = $this->wp( 'config set DISABLE_WP_CRON true --raw --type=constant' );
		if ( 0 !== $result->return_code ) {
			EE::warning( "Could not set DISABLE_WP_CRON on $site->site_url (" . $this->last_line( $result ) . "). Run: $manual" );

			return;
		}
		$this->changed[ $site->site_url ] = [
			'path' => $site->site_fs_path,
			'cron' => null,
		];

		// The constant first: with WP-Cron still on, the loop's own `wp site list` would arm the main site's lock.
		if ( 'wp' !== $site->app_sub_type ) {
			self::set_command( $job->id, self::wrap( WordPress::MULTISITE_CRON_COMMAND ) );
			$this->changed[ $site->site_url ]['cron'] = $job;
		}
		EE::log( "Set DISABLE_WP_CRON on $site->site_url: its EasyEngine cron job now runs WP-Cron alone." );
	}

	/**
	 * @return Cron|null The site's cron job as site create added it.
	 */
	private function get_default_job( string $site_url ) {

		foreach ( Cron::where( 'site_url', $site_url ) as $cron ) {
			if ( self::wrap( WordPress::CRON_COMMAND ) === $cron->command ) {
				return $cron;
			}
		}

		return null;
	}

	private static function set_command( $cron_id, string $command ) {

		Cron::update(
			[
				'id' => $cron_id,
			],
			[
				'command' => $command,
			]
		);
	}

	/**
	 * The form `ee cron create` stores a command in.
	 */
	private static function wrap( string $command ) {

		return "sh -c '$command'";
	}

	/**
	 * Run WP-CLI in the php container of the site in the current directory.
	 *
	 * @param string $args Arguments, already shell-escaped.
	 */
	private function wp( string $args ) {

		return EE::launch( \EE_DOCKER::docker_compose_with_custom() . " exec -T --user='www-data' php wp $args" );
	}

	private function last_line( $result ) {

		$lines = array_filter( array_map( 'trim', explode( "\n", $result->stdout . "\n" . $result->stderr ) ) );

		return empty( $lines ) ? "exit code $result->return_code" : end( $lines );
	}
}
