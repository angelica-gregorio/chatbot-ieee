<?php
// An entry is open in the editor while wordings are approved for it from the log. The old editor page is saved
// twice (the block editor keeps the box as it was), with one approved wording removed and one line typed in.
// Prints what the chatbot gets afterwards.
$_SERVER['HTTP_HOST'] = '127.0.0.1:8090';
require getenv( 'WP_TEST_DIR' ) . '/site/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/post.php';
wp_set_current_user( 1 );
$post    = get_page_by_title( 'How can my company partner with the organization?', OBJECT, 'org_faq' );
$removed = 'Can we sponsor one of your events?';
Org_Chatbot_Faq::add_alt_question( $post->ID, $removed );

ob_start();
Org_Chatbot_Faq::render_meta_box( $post );
$box = ob_get_clean();
preg_match( '#name="org_chatbot_alt_questions"[^>]*>(.*?)</textarea>#s', $box, $alts );
preg_match( '#name="org_chatbot_links"[^>]*>(.*?)</textarea>#s', $box, $links );
preg_match_all( '#name="org_chatbot_learned_shown\[\]" value="(\d+)"#', $box, $shown );

$later = 'Do you take "corporate" sponsors \\ partners?';
Org_Chatbot_Faq::add_alt_question( $post->ID, $later );

$typed = 'Who do I talk to about a partnership\\sponsorship?';
$lines = array_values( array_diff( explode( "\n", html_entity_decode( $alts[1], ENT_QUOTES ) ), array( $removed ) ) );
$_POST = wp_slash(
	array(
		Org_Chatbot_Faq::NONCE      => wp_create_nonce( Org_Chatbot_Faq::NONCE ),
		'org_chatbot_enabled'       => '1',
		'org_chatbot_alt_questions' => implode( "\n", array_merge( $lines, array( $typed ) ) ),
		'org_chatbot_links'         => html_entity_decode( $links[1], ENT_QUOTES ),
		'org_chatbot_learned_shown' => $shown[1],
	)
);
Org_Chatbot_Faq::save_meta( $post->ID, $post );
Org_Chatbot_Faq::add_alt_question( $post->ID, $removed ); // Asked and approved again after the first save.
Org_Chatbot_Faq::save_meta( $post->ID, $post );

echo wp_json_encode(
	array(
		'alt_questions' => Org_Chatbot_Faq::alt_questions( $post->ID ),
		'want'          => array_merge( $lines, array( $typed, $later, $removed ) ),
	)
);
