<?php
/**
 * Log of questions the chatbot could not answer (FR-23 AC2).
 *
 * Stores only the redacted question text, how often it was asked (typed and
 * spoken), when it was first and last asked, and the FAQ entry the chatbot
 * found closest (for the "Add to FAQ" approval). No IP address, name, email,
 * session or audio is stored. Entries older than the retention period are
 * deleted daily.
 *
 * @package OrgChatbot
 */

defined( 'ABSPATH' ) || exit;

/**
 * Custom table for unanswered questions.
 */
class Org_Chatbot_Log {

	const DB_VERSION = '2';
	const CRON_HOOK  = 'org_chatbot_purge_log';

	/**
	 * Hook the purge job and upgrade the table if needed.
	 */
	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'purge' ) );
		if ( get_option( 'org_chatbot_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'org_chatbot_unanswered';
	}

	/**
	 * Activation: create the table and schedule the daily purge.
	 */
	public static function activate() {
		self::install();
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Deactivation: stop the purge job (data stays until uninstall).
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Create or upgrade the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				question_hash char(40) NOT NULL,
				question varchar(300) NOT NULL,
				times_asked int(10) unsigned NOT NULL DEFAULT 1,
				times_spoken int(10) unsigned NOT NULL DEFAULT 0,
				first_asked datetime NOT NULL,
				last_asked datetime NOT NULL,
				suggested_faq bigint(20) unsigned NOT NULL DEFAULT 0,
				suggested_score float NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY question_hash (question_hash),
				KEY last_asked (last_asked)
			) {$charset};"
		);
		// Marked done only once both new columns exist, so a failed upgrade is retried on the next request.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- checks the upgrade just made.
		if ( ! array_diff( array( 'suggested_faq', 'suggested_score' ), $wpdb->get_col( $wpdb->prepare( 'DESCRIBE %i', $table ) ) ) ) {
			update_option( 'org_chatbot_db_version', self::DB_VERSION, false );
			Org_Chatbot_Knowledge_Base::mark_dirty(); // The FAQ feed is cached for an hour; an older version may have built it.
		}
	}

	/**
	 * Normalise a question so rephrasings with different punctuation or case count together.
	 *
	 * @param string $question Redacted question.
	 * @return string
	 */
	public static function hash( $question ) {
		$normal = strtolower( trim( preg_replace( '/[^\p{L}\p{N}\[\]]+/u', ' ', $question ) ) );
		return sha1( $normal );
	}

	/**
	 * Record one unanswered question.
	 *
	 * @param string $question Question text (redacted again here).
	 * @param string $source   "text" or "voice".
	 * @param int    $faq_id   FAQ entry the chatbot found closest, or 0.
	 * @param float  $score    Its match score.
	 * @return bool
	 */
	public static function record( $question, $source = 'text', $faq_id = 0, $score = 0.0 ) {
		global $wpdb;
		$question = mb_substr( Org_Chatbot_Redactor::redact( sanitize_textarea_field( $question ) ), 0, 300 );
		if ( '' === $question ) {
			return false;
		}
		$now    = current_time( 'mysql', true );
		$spoken = 'voice' === $source ? 1 : 0;
		$faq_id = Org_Chatbot_Faq::is_faq( $faq_id ) ? (int) $faq_id : 0;
		$score  = $faq_id ? round( min( 1.0, max( 0.0, (float) $score ) ), 4 ) : 0.0;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, write path.
		$result = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (question_hash, question, times_asked, times_spoken, first_asked, last_asked, suggested_faq, suggested_score)
				VALUES (%s, %s, 1, %d, %s, %s, %d, %f)
				ON DUPLICATE KEY UPDATE times_asked = times_asked + 1, times_spoken = times_spoken + %d, last_asked = %s, suggested_faq = %d, suggested_score = %f',
				self::table(),
				self::hash( $question ),
				$question,
				$spoken,
				$now,
				$now,
				$faq_id,
				$score,
				$spoken,
				$now,
				$faq_id,
				$score
			)
		);
		return false !== $result;
	}

	/**
	 * The text of a logged question.
	 *
	 * @param string $hash Question hash.
	 * @return string|null Null once it is no longer in the log.
	 */
	public static function get( $hash ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, admin action.
		return $wpdb->get_var( $wpdb->prepare( 'SELECT question FROM %i WHERE question_hash = %s', self::table(), $hash ) );
	}

	/**
	 * Delete entries not asked within the retention period.
	 */
	public static function purge() {
		global $wpdb;
		$days   = (int) Org_Chatbot_Settings::get( 'log_retention_days' );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, scheduled cleanup.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE last_asked < %s', self::table(), $cutoff ) );
	}

	/**
	 * Delete entries by question hash.
	 *
	 * @param string[] $hashes Question hashes.
	 * @return int How many were deleted.
	 */
	public static function delete( $hashes ) {
		global $wpdb;
		$deleted = 0;
		foreach ( (array) $hashes as $hash ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, admin action.
			$deleted += (int) $wpdb->delete( self::table(), array( 'question_hash' => (string) $hash ), array( '%s' ) );
		}
		return $deleted;
	}

	/**
	 * Delete everything.
	 */
	public static function clear() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- custom table, admin action.
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', self::table() ) );
	}

	/**
	 * A page of rows for the admin list.
	 *
	 * @param string $orderby  times_asked, last_asked or first_asked.
	 * @param string $order    ASC or DESC.
	 * @param int    $per_page Rows per page.
	 * @param int    $page     1-based page.
	 * @return array{rows: array, total: int}
	 */
	public static function page( $orderby, $order, $per_page, $page ) {
		global $wpdb;
		$orderby = in_array( $orderby, array( 'times_asked', 'last_asked', 'first_asked' ), true ) ? $orderby : 'last_asked';
		$order   = 'ASC' === strtoupper( $order ) ? 'ASC' : 'DESC';
		$offset  = max( 0, ( $page - 1 ) * $per_page );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, admin screen.
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				// The ORDER BY column and direction are whitelisted above.
				"SELECT question_hash, question, times_asked, times_spoken, first_asked, last_asked, suggested_faq, suggested_score FROM %i ORDER BY %i {$order} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::table(),
				$orderby,
				$per_page,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable
		return array(
			'rows'  => $rows ? $rows : array(),
			'total' => $total,
		);
	}
}
