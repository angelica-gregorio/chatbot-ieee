<?php
// A site still on the 0.3.0 log table (schema 1) with a logged question: the next request upgrades it in place.
$_SERVER['HTTP_HOST'] = '127.0.0.1:8090';
require getenv( 'WP_TEST_DIR' ) . '/site/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
global $wpdb;
$table = Org_Chatbot_Log::table();
$wpdb->query( "DROP TABLE {$table}" );
dbDelta(
	"CREATE TABLE {$table} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		question_hash char(40) NOT NULL,
		question varchar(300) NOT NULL,
		times_asked int(10) unsigned NOT NULL DEFAULT 1,
		times_spoken int(10) unsigned NOT NULL DEFAULT 0,
		first_asked datetime NOT NULL,
		last_asked datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY question_hash (question_hash),
		KEY last_asked (last_asked)
	) {$wpdb->get_charset_collate()};"
);
$old = 'logged before the update';
$wpdb->insert( $table, array( 'question_hash' => Org_Chatbot_Log::hash( $old ), 'question' => $old, 'times_asked' => 2, 'first_asked' => '2026-01-01 00:00:00', 'last_asked' => '2026-01-01 00:00:00' ) );
update_option( 'org_chatbot_db_version', '1', false );

Org_Chatbot_Log::init(); // What every request does.
$faq_id = get_page_by_title( 'How can I volunteer?', OBJECT, 'org_faq' )->ID;
Org_Chatbot_Log::record( $old, 'text', $faq_id, 0.5 );
$row = $wpdb->get_row( $wpdb->prepare( 'SELECT question, times_asked, suggested_faq FROM %i', $table ), ARRAY_A );
Org_Chatbot_Log::clear();
echo wp_json_encode(
	array(
		'version' => get_option( 'org_chatbot_db_version' ),
		'faq_id'  => $faq_id,
		'row'     => array_merge( $row, array( 'times_asked' => (int) $row['times_asked'], 'suggested_faq' => (int) $row['suggested_faq'] ) ),
	)
);
