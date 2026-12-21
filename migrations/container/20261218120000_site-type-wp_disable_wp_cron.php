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

	/**
	 * Loads WordPress, so a define in a file wp-config.php requires, or in a plugin, counts, and is_multisite() sees a site converted after create.
	 * A mention that defined nothing (commented out, in a branch that didn't run) is reported apart: `wp config set` and `delete` would edit it.
	 */
	const PROBE = 'echo "DISABLE_WP_CRON:", defined( "DISABLE_WP_CRON" ) ? var_export( (bool) DISABLE_WP_CRON, true )'
		. ' : ( false === strpos( file_get_contents( WP_CLI\Utils\locate_wp_config() ), "DISABLE_WP_CRON" ) ? "undefined" : "mentioned" ),'
		. ' " MULTISITE:", (int) is_multisite();';

	private $sites = [];

	/** @var array site_url => [ 'path' => site dir, 'added' => whether up() added the constant, 'cron' => the job before up() rewrote it, or null ]. */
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
	 * Remove the constants added by up() and put back the job commands.
	 */
	public function down() {

		foreach ( array_reverse( $this->changed, true ) as $site_url => $change ) {
			try {
				// On failure the loop job stays: with the constant still set, the old job would leave the subsites without cron.
				if ( $change['added'] && 0 !== $this->wp( $change['path'], 'config delete DISABLE_WP_CRON --type=constant' )->return_code ) {
					throw new \Exception( 'could not remove DISABLE_WP_CRON from wp-config.php' );
				}
				if ( $change['cron'] ) {
					self::set_command( $change['cron']->id, $change['cron']->command );
				}
			} catch ( \Throwable $e ) {
				EE::warning( "Could not revert the WP-Cron change of $site_url: " . $e->getMessage() );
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
			EE::log( "Left WP-Cron of $site->site_url as is: it has no EasyEngine cron job running '" . WordPress::CRON_COMMAND . "'." );

			return;
		}

		if ( 'www-data' !== $job->user ) {
			EE::log( "Left WP-Cron of $site->site_url as is: its EasyEngine cron job runs as '$job->user', not the 'www-data' site create set." );

			return;
		}

		// Site create's schedule at a random minute offset, as stored with the seconds field.
		if ( ! preg_match( '#^0 [0-9]/10 \* \* \* \*$#', $job->schedule ) ) {
			EE::log( "Left WP-Cron of $site->site_url as is: its EasyEngine cron job runs on '$job->schedule', not the schedule site create sets." );

			return;
		}

		// Not by app_sub_type: a site converted to multisite by hand still has wp there.
		$loop   = "ee cron update $job->id --command='" . WordPress::MULTISITE_CRON_COMMAND . "'";
		$set    = "ee shell $site->site_url --command='wp config set DISABLE_WP_CRON true --raw --type=constant'";
		$manual = "$loop if wp eval 'echo is_multisite();' prints 1, then $set";

		if ( ! $site->site_enabled ) {
			EE::warning( "Skipped setting DISABLE_WP_CRON on $site->site_url: the site is disabled. After enabling it, run: $manual" );

			return;
		}

		$result = $this->wp( $site->site_fs_path, 'eval ' . escapeshellarg( self::PROBE ) );
		if ( ! preg_match( '/DISABLE_WP_CRON:(true|false|mentioned|undefined) MULTISITE:([01])/', $result->stdout, $matches ) ) {
			$reason = $this->last_line( $result );
			EE::warning( "Skipped setting DISABLE_WP_CRON on $site->site_url: WordPress did not load ($reason). Once it works, run: $manual" );

			return;
		}

		$state     = $matches[1];
		$multisite = '1' === $matches[2];
		if ( 'false' === $state ) {
			EE::log( "Left WP-Cron of $site->site_url as is: DISABLE_WP_CRON is already set to false." );

			return;
		}
		if ( 'mentioned' === $state ) {
			EE::warning( "Skipped setting DISABLE_WP_CRON on $site->site_url: wp-config.php mentions it without defining it. Check it, then run: $manual" );

			return;
		}

		$change = [
			'path'  => $site->site_fs_path,
			'added' => false,
			'cron'  => null,
		];
		// Job first: a multisite with the constant but the main-site job would leave its subsites without WP-Cron.
		if ( $multisite ) {
			self::set_command( $job->id, self::wrap( WordPress::MULTISITE_CRON_COMMAND ) );
			$change['cron']                   = $job;
			$this->changed[ $site->site_url ] = $change;
		}

		if ( 'undefined' === $state ) {
			$result = $this->wp( $site->site_fs_path, 'config set DISABLE_WP_CRON true --raw --type=constant' );
			if ( 0 !== $result->return_code ) {
				if ( $change['cron'] ) {
					self::set_command( $job->id, $job->command );
					unset( $this->changed[ $site->site_url ] );
				}
				EE::warning( "Could not set DISABLE_WP_CRON on $site->site_url (" . $this->last_line( $result ) . "). Run: $manual" );

				return;
			}
			$change['added']                  = true;
			$this->changed[ $site->site_url ] = $change;
		}

		if ( $change['added'] ) {
			EE::log( "Set DISABLE_WP_CRON on $site->site_url: its EasyEngine cron job now runs WP-Cron alone." );
		} elseif ( $multisite ) {
			EE::log( "$site->site_url already sets DISABLE_WP_CRON: its EasyEngine cron job now runs every subsite." );
		} else {
			EE::log( "Left WP-Cron of $site->site_url as is: DISABLE_WP_CRON is already true." );
		}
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
	 * Run WP-CLI in the site's php container.
	 *
	 * @param string $site_path Site directory.
	 * @param string $args      Arguments, already shell-escaped.
	 */
	private function wp( string $site_path, string $args ) {

		// docker_compose_with_custom() looks for the site's custom compose files in the current directory.
		if ( ! is_dir( $site_path ) || ! chdir( $site_path ) ) {
			throw new \Exception( "could not change to $site_path" );
		}

		return EE::launch( \EE_DOCKER::docker_compose_with_custom() . " exec -T --user='www-data' php wp $args" );
	}

	private function last_line( $result ) {

		$lines = array_filter( array_map( 'trim', explode( "\n", $result->stdout . "\n" . $result->stderr ) ) );

		return empty( $lines ) ? "exit code $result->return_code" : end( $lines );
	}
}
