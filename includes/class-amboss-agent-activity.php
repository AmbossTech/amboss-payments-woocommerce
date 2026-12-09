<?php
/**
 * Daily agent-activity totals for the settings page.
 *
 * One non-autoloaded option stores four counters per UTC date. Pending
 * increments sit in the object cache (or one transient) and the option is
 * written at most once a minute, so a flood of catalog reads cannot write the
 * option on every request. The option has no IPs, emails, addresses, or
 * product ids.
 */

defined( 'ABSPATH' ) || exit;

final class Amboss_Agent_Activity {

	public const OPTION = 'amboss_agent_activity';

	/** @var Amboss_Agent_Activity_Counter|null */
	private static $counter;

	public static function register(): void {
		add_action( 'shutdown', array( self::class, 'flush' ) );
	}

	public static function record( string $metric ): void {
		self::counter()->record( $metric );
	}

	/**
	 * @return array{7: array<string, int>, 30: array<string, int>}
	 */
	public static function totals( int $now ): array {
		return self::counter()->totals( $now );
	}

	public static function flush(): void {
		if ( null === self::$counter ) {
			return;
		}
		self::$counter->flush( time() );
	}

	private static function counter(): Amboss_Agent_Activity_Counter {
		if ( null === self::$counter ) {
			self::$counter = new Amboss_Agent_Activity_Counter( new Amboss_Agent_Wp_Activity_Store() );
		}

		return self::$counter;
	}
}

final class Amboss_Agent_Activity_Counter {

	public const METRICS        = array( 'views', 'quotes', 'payments', 'paid' );
	public const RETENTION_DAYS = 31;
	public const FLUSH_SECONDS  = 60;

	/** @var Amboss_Agent_Activity_Store */
	private $store;

	/** @var array<string, int> */
	private $buffer = array();

	public function __construct( Amboss_Agent_Activity_Store $store ) {
		$this->store = $store;
	}

	public function record( string $metric ): void {
		if ( ! in_array( $metric, self::METRICS, true ) ) {
			return;
		}
		$this->buffer[ $metric ] = ( $this->buffer[ $metric ] ?? 0 ) + 1;
	}

	/**
	 * Moves this request's counts into the pending bucket, then writes the
	 * daily option when the flush interval has elapsed.
	 */
	public function flush( int $now ): void {
		if ( array() !== $this->buffer ) {
			$this->store->add_pending( $this->buffer );
			$this->buffer = array();
		}
		if ( array() === $this->store->peek_pending() ) {
			return;
		}
		if ( ! $this->store->claim_flush( $now, self::FLUSH_SECONDS ) ) {
			return;
		}

		$pending = $this->store->pull_pending();
		if ( array() === $pending ) {
			return;
		}

		$days = $this->sanitize_days( $this->store->read_days() );
		$day  = gmdate( 'Y-m-d', $now );
		if ( ! isset( $days[ $day ] ) ) {
			$days[ $day ] = self::empty_metrics();
		}
		foreach ( self::METRICS as $metric ) {
			$days[ $day ][ $metric ] += (int) ( $pending[ $metric ] ?? 0 );
		}

		$cutoff = gmdate( 'Y-m-d', $now - self::RETENTION_DAYS * 86400 );
		foreach ( array_keys( $days ) as $date ) {
			if ( $date < $cutoff ) {
				unset( $days[ $date ] );
			}
		}
		ksort( $days );
		$this->store->write_days( $days );
	}

	/**
	 * @return array{7: array<string, int>, 30: array<string, int>}
	 */
	public function totals( int $now ): array {
		$this->flush( $now );

		$days    = $this->sanitize_days( $this->store->read_days() );
		$pending = $this->store->peek_pending();
		$today   = gmdate( 'Y-m-d', $now );
		if ( array() !== $pending ) {
			if ( ! isset( $days[ $today ] ) ) {
				$days[ $today ] = self::empty_metrics();
			}
			foreach ( self::METRICS as $metric ) {
				$days[ $today ][ $metric ] += (int) ( $pending[ $metric ] ?? 0 );
			}
		}
		foreach ( $this->buffer as $metric => $count ) {
			if ( ! isset( $days[ $today ] ) ) {
				$days[ $today ] = self::empty_metrics();
			}
			$days[ $today ][ $metric ] = ( $days[ $today ][ $metric ] ?? 0 ) + $count;
		}

		return array(
			7  => $this->sum( $days, 7, $now ),
			30 => $this->sum( $days, 30, $now ),
		);
	}

	/**
	 * @return array<string, int>
	 */
	public static function empty_metrics(): array {
		return array(
			'views'    => 0,
			'quotes'   => 0,
			'payments' => 0,
			'paid'     => 0,
		);
	}

	/**
	 * @param array<string, array<string, int>> $days
	 * @return array<string, int>
	 */
	private function sum( array $days, int $window, int $now ): array {
		$totals = self::empty_metrics();
		$from   = gmdate( 'Y-m-d', $now - ( $window - 1 ) * 86400 );
		foreach ( $days as $date => $row ) {
			if ( $date < $from || $date > gmdate( 'Y-m-d', $now ) ) {
				continue;
			}
			foreach ( self::METRICS as $metric ) {
				$totals[ $metric ] += (int) ( $row[ $metric ] ?? 0 );
			}
		}

		return $totals;
	}

	/**
	 * Drops anything that is not a UTC date and the four counters.
	 *
	 * @param array<mixed> $days
	 * @return array<string, array<string, int>>
	 */
	private function sanitize_days( array $days ): array {
		$clean = array();
		foreach ( $days as $date => $row ) {
			if ( ! is_string( $date ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! is_array( $row ) ) {
				continue;
			}
			$metrics = self::empty_metrics();
			foreach ( self::METRICS as $metric ) {
				$metrics[ $metric ] = max( 0, (int) ( $row[ $metric ] ?? 0 ) );
			}
			$clean[ $date ] = $metrics;
		}

		return $clean;
	}
}

interface Amboss_Agent_Activity_Store {

	/**
	 * @param array<string, int> $counts
	 */
	public function add_pending( array $counts ): void;

	/**
	 * @return array<string, int>
	 */
	public function peek_pending(): array;

	/**
	 * @return array<string, int>
	 */
	public function pull_pending(): array;

	/**
	 * @return array<string, array<string, int>>
	 */
	public function read_days(): array;

	/**
	 * @param array<string, array<string, int>> $days
	 */
	public function write_days( array $days ): void;

	/**
	 * True when this caller may write the option. False when a flush already
	 * happened inside the interval.
	 */
	public function claim_flush( int $now, int $interval ): bool;

	public function writes(): int;
}

/**
 * In-memory stand-in used by the selfcheck. Production uses the WP store.
 */
final class Amboss_Agent_Memory_Activity_Store implements Amboss_Agent_Activity_Store {

	/** @var array<string, int> */
	public $pending = array();

	/** @var array<string, array<string, int>> */
	public $days = array();

	/** @var int */
	public $last_flush = 0;

	/** @var int */
	public $option_writes = 0;

	public function add_pending( array $counts ): void {
		foreach ( $counts as $metric => $amount ) {
			$this->pending[ $metric ] = ( $this->pending[ $metric ] ?? 0 ) + (int) $amount;
		}
	}

	public function peek_pending(): array {
		return $this->pending;
	}

	public function pull_pending(): array {
		$pending       = $this->pending;
		$this->pending = array();
		return $pending;
	}

	public function read_days(): array {
		return $this->days;
	}

	public function write_days( array $days ): void {
		$this->days = $days;
		++$this->option_writes;
	}

	public function claim_flush( int $now, int $interval ): bool {
		if ( $this->last_flush > 0 && ( $now - $this->last_flush ) < $interval ) {
			return false;
		}
		$this->last_flush = $now;
		return true;
	}

	public function writes(): int {
		return $this->option_writes;
	}
}

/**
 * Pending counts live in the object cache when one is installed, otherwise in
 * a single transient. The daily option is separate and is not autoloaded.
 */
final class Amboss_Agent_Wp_Activity_Store implements Amboss_Agent_Activity_Store {

	private const PENDING_KEY = 'amboss_agent_activity_pending';
	private const FLUSH_KEY   = 'amboss_agent_activity_flushed_at';
	private const CACHE_GROUP = 'amboss_agent';

	/** @var int */
	private $option_writes = 0;

	public function add_pending( array $counts ): void {
		if ( array() === $counts ) {
			return;
		}
		$this->locked(
			'activity-pending',
			function () use ( $counts ): void {
				$pending = $this->read_pending();
				foreach ( Amboss_Agent_Activity_Counter::METRICS as $metric ) {
					if ( ! isset( $counts[ $metric ] ) ) {
						continue;
					}
					$pending[ $metric ] = (int) ( $pending[ $metric ] ?? 0 ) + (int) $counts[ $metric ];
				}
				$this->write_pending( $pending );
			}
		);
	}

	public function peek_pending(): array {
		return $this->read_pending();
	}

	public function pull_pending(): array {
		$pending = array();
		$this->locked(
			'activity-pending',
			function () use ( &$pending ): void {
				$pending = $this->read_pending();
				$this->write_pending( array() );
			}
		);

		return $pending;
	}

	public function read_days(): array {
		$missing  = new stdClass();
		$existing = get_option( Amboss_Agent_Activity::OPTION, $missing );
		if ( $existing instanceof stdClass || ! is_array( $existing ) ) {
			return array();
		}

		return $existing;
	}

	public function write_days( array $days ): void {
		$missing  = new stdClass();
		$existing = get_option( Amboss_Agent_Activity::OPTION, $missing );
		if ( $existing instanceof stdClass ) {
			add_option( Amboss_Agent_Activity::OPTION, $days, '', false );
		} else {
			update_option( Amboss_Agent_Activity::OPTION, $days, false );
		}
		++$this->option_writes;
	}

	public function claim_flush( int $now, int $interval ): bool {
		$claimed = false;
		$this->locked(
			'activity-flush',
			function () use ( $now, $interval, &$claimed ): void {
				$last = (int) get_transient( self::FLUSH_KEY );
				if ( $last > 0 && ( $now - $last ) < $interval ) {
					return;
				}
				set_transient( self::FLUSH_KEY, $now, max( $interval, 60 ) );
				$claimed = true;
			},
			false
		);

		return $claimed;
	}

	public function writes(): int {
		return $this->option_writes;
	}

	/**
	 * @return array<string, int>
	 */
	private function read_pending(): array {
		$stored = $this->external_cache()
			? wp_cache_get( self::PENDING_KEY, self::CACHE_GROUP )
			: get_transient( self::PENDING_KEY );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$pending = array();
		foreach ( Amboss_Agent_Activity_Counter::METRICS as $metric ) {
			if ( isset( $stored[ $metric ] ) ) {
				$pending[ $metric ] = (int) $stored[ $metric ];
			}
		}

		return $pending;
	}

	/**
	 * @param array<string, int> $pending
	 */
	private function write_pending( array $pending ): void {
		if ( $this->external_cache() ) {
			wp_cache_set( self::PENDING_KEY, $pending, self::CACHE_GROUP, 2 * DAY_IN_SECONDS );
			return;
		}
		if ( array() === $pending ) {
			delete_transient( self::PENDING_KEY );
			return;
		}
		set_transient( self::PENDING_KEY, $pending, 2 * DAY_IN_SECONDS );
	}

	private function external_cache(): bool {
		return function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
	}

	private function locked( string $key, callable $callback, bool $fallback = true ): void {
		if ( class_exists( 'Amboss_Lock' ) && isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) ) {
			$ran = Amboss_Lock::run( $key, $callback, 5 );
			if ( $ran || ! $fallback ) {
				return;
			}
		}
		$callback();
	}
}
