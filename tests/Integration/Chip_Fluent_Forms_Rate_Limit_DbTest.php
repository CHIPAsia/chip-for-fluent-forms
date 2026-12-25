<?php
/**
 * Integration coverage for the options-table rate-limit SQL.
 *
 * Runs against a real MariaDB/MySQL service in CI; skips when the database
 * environment is not configured.
 *
 * @package CHIPForFluentForms
 */

use PHPUnit\Framework\TestCase;

/**
 * Exercises the real INSERT ... ON DUPLICATE KEY UPDATE ... LAST_INSERT_ID()
 * counter SQL through the production consume_rate_limit() path.
 */
class Chip_Fluent_Forms_Rate_Limit_DbTest extends TestCase {

	/**
	 * PDO connection.
	 *
	 * @var PDO
	 */
	private $pdo;

	/**
	 * Original wpdb global.
	 *
	 * @var mixed
	 */
	private $original_wpdb;

	/**
	 * Whether the wpdb global was replaced.
	 *
	 * @var bool
	 */
	private $wpdb_replaced = false;

	/**
	 * Connects to the configured test database and creates the options table.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$host = getenv( 'FF_CHIP_TEST_DB_HOST' );
		if ( false === $host || '' === $host ) {
			$this->markTestSkipped( 'FF_CHIP_TEST_DB_HOST is not set; run the MySQL/MariaDB integration job.' );
		}

		if ( ! extension_loaded( 'pdo_mysql' ) ) {
			$this->markTestSkipped( 'pdo_mysql extension is not available.' );
		}

		$dsn = sprintf(
			'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
			$host,
			getenv( 'FF_CHIP_TEST_DB_PORT' ) ?: '3306',
			getenv( 'FF_CHIP_TEST_DB_NAME' ) ?: 'wordpress_test'
		);

		try {
			$this->pdo = new PDO(
				$dsn,
				getenv( 'FF_CHIP_TEST_DB_USER' ) ?: 'root',
				getenv( 'FF_CHIP_TEST_DB_PASSWORD' ) ?: '',
				array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION )
			);
		} catch ( Throwable $exception ) {
			$this->markTestSkipped( 'Test database unavailable: ' . $exception->getMessage() );
		}

		$this->pdo->exec(
			"CREATE TABLE IF NOT EXISTS wp_options (
				option_name varchar(191) NOT NULL,
				option_value longtext NOT NULL,
				autoload varchar(20) NOT NULL DEFAULT 'yes',
				PRIMARY KEY (option_name)
			)"
		);
		$this->clear_rate_limit_rows();

		$this->original_wpdb = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']     = new FF_Chip_Test_Pdo_Wpdb( $this->pdo );
		$this->wpdb_replaced = true;
	}

	/**
	 * Removes test rows and restores the wpdb global.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if ( $this->wpdb_replaced ) {
			if ( null === $this->original_wpdb ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				$GLOBALS['wpdb'] = $this->original_wpdb;
			}
		}

		if ( $this->pdo instanceof PDO ) {
			$this->clear_rate_limit_rows();
		}

		parent::tearDown();
	}

	/**
	 * Deletes the plugin's rate-limit rows from the test options table.
	 *
	 * @return void
	 */
	private function clear_rate_limit_rows() {
		$this->pdo->exec( "DELETE FROM wp_options WHERE option_name LIKE '\\_ff\\_chip\\_rl\\_%'" );
	}

	/**
	 * The real SQL increments to the limit, returns the caller's count, and
	 * resets after the stored expiry.
	 */
	public function test_real_sql_counts_and_resets_after_expiry() {
		$reflection = new ReflectionClass( Chip_Fluent_Forms_Purchase::class );
		$instance   = $reflection->newInstanceWithoutConstructor();
		$method     = new ReflectionMethod( Chip_Fluent_Forms_Purchase::class, 'consume_rate_limit' );
		$method->setAccessible( true );

		$bucket = 'integration-' . uniqid( '', true );

		$this->assertTrue( $method->invoke( $instance, $bucket, 2 ) );
		$this->assertTrue( $method->invoke( $instance, $bucket, 2 ) );
		$this->assertFalse( $method->invoke( $instance, $bucket, 2 ) );

		$stored = $this->pdo->query( "SELECT option_value FROM wp_options WHERE option_name LIKE '\\_ff\\_chip\\_rl\\_%' LIMIT 1" )->fetchColumn();
		$parts  = explode( ':', (string) $stored );

		$this->assertSame( '3', $parts[1] ?? '', 'The real SQL must count this request through LAST_INSERT_ID().' );
		$this->assertGreaterThan( time(), (int) ( $parts[0] ?? 0 ), 'The row must carry a future fixed expiry.' );

		$this->pdo->exec( "UPDATE wp_options SET option_value = '" . ( time() - 10 ) . ":99' WHERE option_name LIKE '\\_ff\\_chip\\_rl\\_%'" );

		$this->assertTrue( $method->invoke( $instance, $bucket, 2 ), 'An expired row must reset to count 1.' );
		$this->assertTrue( $method->invoke( $instance, $bucket, 2 ) );
		$this->assertFalse( $method->invoke( $instance, $bucket, 2 ) );
	}
}

/**
 * Minimal wpdb adapter backed by PDO for the integration test.
 */
class FF_Chip_Test_Pdo_Wpdb {

	/**
	 * Options table name.
	 *
	 * @var string
	 */
	public $options = 'wp_options';

	/**
	 * PDO connection.
	 *
	 * @var PDO
	 */
	private $pdo;

	/**
	 * Constructor.
	 *
	 * @param PDO $pdo PDO connection.
	 */
	public function __construct( PDO $pdo ) {
		$this->pdo = $pdo;
	}

	/**
	 * Substitutes the small wpdb placeholder subset used by the plugin.
	 *
	 * @param string $query Query template.
	 * @param mixed  ...$args Arguments.
	 * @return string
	 */
	public function prepare( $query, ...$args ) {
		$index = 0;

		return preg_replace_callback(
			'/%[sd]/',
			function ( $match ) use ( &$index, $args ) {
				$value = $args[ $index ] ?? '';
				$index++;
				if ( '%d' === $match[0] ) {
					return (string) (int) $value;
				}

				return $this->pdo->quote( (string) $value );
			},
			$query
		);
	}

	/**
	 * Executes a query.
	 *
	 * @param string $query Query.
	 * @return int
	 */
	public function query( $query ) {
		return $this->pdo->exec( $query );
	}

	/**
	 * Reads one scalar value.
	 *
	 * @param string $query Query.
	 * @return mixed
	 */
	public function get_var( $query ) {
		return $this->pdo->query( $query )->fetchColumn();
	}

	/**
	 * Escapes LIKE wildcards the way wpdb does.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public function esc_like( $text ) {
		return addcslashes( $text, '_%\\' );
	}
}
