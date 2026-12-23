<?php
/**
 * Minimal testmiljö utan WordPress. Stubbar de få WP-funktioner som de rena klasserna använder.
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['owlm_test_options'] = array();

function get_option( $key, $default = false ) {
	return $GLOBALS['owlm_test_options'][ $key ] ?? $default;
}
function update_option( $key, $value ) {
	$GLOBALS['owlm_test_options'][ $key ] = $value;
}
function apply_filters( $hook, $value ) {
	return $value;
}
function wp_date( $format ) {
	return gmdate( $format );
}
function sanitize_title( $text ) {
	$text = mb_strtolower( $text );
	$text = strtr( $text, array( 'å' => 'a', 'ä' => 'a', 'ö' => 'o', 'é' => 'e' ) );
	return trim( preg_replace( '/[^a-z0-9]+/', '-', $text ), '-' );
}
function sanitize_email( $text ) {
	return filter_var( trim( (string) $text ), FILTER_VALIDATE_EMAIL ) ? trim( (string) $text ) : '';
}
function sanitize_text_field( $text ) {
	return trim( strip_tags( (string) $text ) );
}
function wp_specialchars_decode( $text ) {
	return html_entity_decode( (string) $text, ENT_QUOTES );
}
function sanitize_file_name( $name ) {
	return $name;
}
function current_time() {
	return gmdate( 'Y-m-d H:i:s' );
}

require_once dirname( __DIR__ ) . '/owl-manager/includes/class-owlm-data.php';
require_once dirname( __DIR__ ) . '/owl-manager/includes/class-owlm-xlsx.php';
require_once dirname( __DIR__ ) . '/owl-manager/includes/class-owlm-registrations.php';
require_once dirname( __DIR__ ) . '/owl-manager/includes/class-owlm-licenses.php';
require_once dirname( __DIR__ ) . '/owl-manager/includes/class-owlm-judges.php';
require_once dirname( __DIR__ ) . '/owl-manager/includes/class-owlm-export.php';
require_once dirname( __DIR__ ) . '/owl-manager/includes/class-owlm-schedule.php';
require_once dirname( __DIR__ ) . '/owl-manager/includes/class-owlm-competitions.php';
require_once dirname( __DIR__ ) . '/owl-manager/includes/class-owlm-account.php';
require_once dirname( __DIR__ ) . '/owl-manager/includes/class-owlm-ledger.php';
require_once dirname( __DIR__ ) . '/owl-manager/includes/class-owlm-invoice.php';
require_once dirname( __DIR__ ) . '/owl-manager/includes/class-owlm-swish.php';
require_once dirname( __DIR__ ) . '/owl-manager/includes/class-owlm-plusgiro.php';
require_once dirname( __DIR__ ) . '/owl-manager/includes/class-owlm-woocommerce.php';
require_once dirname( __DIR__ ) . '/owl-manager/includes/class-owlm-import.php';
require_once dirname( __DIR__ ) . '/owl-manager/includes/class-owlm-entries-admin.php';

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
$GLOBALS['owlm_failures'] = 0;
function check( $cond, $label ) {
	echo ( $cond ? "  ok   " : "  FAIL " ) . $label . "\n";
	if ( ! $cond ) {
		++$GLOBALS['owlm_failures'];
	}
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
require_once dirname( __DIR__ ) . '/owl-manager/includes/class-owlm-results.php';
require_once dirname( __DIR__ ) . '/owl-manager/includes/class-owlm-records.php';
