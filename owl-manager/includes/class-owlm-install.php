<?php
/**
 * Databastabeller och uppgradering.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Install {

	const DB_VERSION = '9';

	public static function tables() {
		global $wpdb;
		return array(
			'entries'  => $wpdb->prefix . 'owlm_entries',
			'lifters'  => $wpdb->prefix . 'owlm_lifters',
			'licenses'  => $wpdb->prefix . 'owlm_licenses',
			'officials' => $wpdb->prefix . 'owlm_officials',
			'judges'    => $wpdb->prefix . 'owlm_judges',
			'sessions'  => $wpdb->prefix . 'owlm_sessions',
		);
	}

	public static function activate() {
		self::create_tables();
		OWLM_Competitions::register_post_type();
		OWLM_Frontend::add_endpoint();
		flush_rewrite_rules();
	}

	public static function maybe_upgrade() {
		if ( get_option( 'owlm_db_version' ) !== self::DB_VERSION ) {
			self::create_tables();
		}
	}

	private static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$t       = self::tables();
		$charset = $wpdb->get_charset_collate();

		// Från DB 8 får en tävling ha flera anmälningar utan konto (user_id 0), så
		// det unika indexet på tävling och användare tas bort. Unikheten för
		// föreningskonton sköts i koden.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $wpdb->get_var( "SHOW TABLES LIKE '{$t['entries']}'" ) && $wpdb->get_results( "SHOW INDEX FROM {$t['entries']} WHERE Key_name = 'competition_user'" ) ) {
			$wpdb->query( "ALTER TABLE {$t['entries']} DROP INDEX competition_user" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		// En anmälan per förening (användare) och tävling.
		dbDelta(
			"CREATE TABLE {$t['entries']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				competition_id bigint(20) unsigned NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				club varchar(191) NOT NULL DEFAULT '',
				contact_name varchar(191) NOT NULL DEFAULT '',
				contact_phone varchar(64) NOT NULL DEFAULT '',
				contact_email varchar(191) NOT NULL DEFAULT '',
				team_types text NULL,
				note text NULL,
				paid_slots int(11) NOT NULL DEFAULT 0,
				judge_discounts_used int(11) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY competition_id (competition_id),
				KEY user_id (user_id)
			) $charset;"
		);

		dbDelta(
			"CREATE TABLE {$t['lifters']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				entry_id bigint(20) unsigned NOT NULL,
				competition_id bigint(20) unsigned NOT NULL,
				license varchar(64) NOT NULL DEFAULT '',
				license_status varchar(16) NOT NULL DEFAULT 'unchecked',
				first_name varchar(100) NOT NULL DEFAULT '',
				last_name varchar(100) NOT NULL DEFAULT '',
				birth_date date NULL,
				gender char(1) NOT NULL DEFAULT 'M',
				club varchar(191) NOT NULL DEFAULT '',
				district varchar(100) NOT NULL DEFAULT '',
				weight_class varchar(16) NOT NULL DEFAULT '',
				snatch_decl smallint(5) unsigned NULL,
				cj_decl smallint(5) unsigned NULL,
				pb_snatch smallint(5) unsigned NULL,
				pb_cj smallint(5) unsigned NULL,
				pb_total smallint(5) unsigned NULL,
				out_of_competition tinyint(1) NOT NULL DEFAULT 0,
				coach varchar(191) NOT NULL DEFAULT '',
				judge_nr varchar(32) NOT NULL DEFAULT '',
				judge_slot varchar(8) NOT NULL DEFAULT 'day',
				judge_lunch varchar(64) NOT NULL DEFAULT '',
				judge_allergies varchar(255) NOT NULL DEFAULT '',
				instagram varchar(64) NOT NULL DEFAULT '',
				song varchar(255) NOT NULL DEFAULT '',
				session_id bigint(20) unsigned NULL,
				sort_order int(11) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY entry_id (entry_id),
				KEY competition_id (competition_id),
				KEY session_id (session_id)
			) $charset;"
		);

		dbDelta(
			"CREATE TABLE {$t['licenses']} (
				license varchar(64) NOT NULL,
				first_name varchar(100) NOT NULL DEFAULT '',
				last_name varchar(100) NOT NULL DEFAULT '',
				birth_date date NULL,
				gender char(1) NOT NULL DEFAULT '',
				club varchar(191) NOT NULL DEFAULT '',
				district varchar(100) NOT NULL DEFAULT '',
				PRIMARY KEY  (license)
			) $charset;"
		);

		// Domare som föreningen anmäler (gratis). lifter_id sätts om domaren också lyfter.
		dbDelta(
			"CREATE TABLE {$t['officials']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				entry_id bigint(20) unsigned NOT NULL,
				competition_id bigint(20) unsigned NOT NULL,
				judge_nr varchar(32) NOT NULL DEFAULT '',
				verified tinyint(1) NOT NULL DEFAULT 0,
				first_name varchar(100) NOT NULL DEFAULT '',
				last_name varchar(100) NOT NULL DEFAULT '',
				level varchar(64) NOT NULL DEFAULT '',
				email varchar(191) NOT NULL DEFAULT '',
				phone varchar(64) NOT NULL DEFAULT '',
				availability varchar(255) NOT NULL DEFAULT '',
				slot varchar(8) NOT NULL DEFAULT 'day',
				lunch varchar(64) NOT NULL DEFAULT '',
				allergies varchar(255) NOT NULL DEFAULT '',
				sort_order int(11) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY entry_id (entry_id),
				KEY competition_id (competition_id)
			) $charset;"
		);

		// STF:s domarregister.
		dbDelta(
			"CREATE TABLE {$t['judges']} (
				judge_nr varchar(32) NOT NULL,
				first_name varchar(100) NOT NULL DEFAULT '',
				last_name varchar(100) NOT NULL DEFAULT '',
				level varchar(64) NOT NULL DEFAULT '',
				club varchar(191) NOT NULL DEFAULT '',
				district varchar(100) NOT NULL DEFAULT '',
				PRIMARY KEY  (judge_nr)
			) $charset;"
		);

		// Grupper (sessions i OWLCMS) med tider, funktionärer och klovare.
		dbDelta(
			"CREATE TABLE {$t['sessions']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				competition_id bigint(20) unsigned NOT NULL,
				name varchar(32) NOT NULL DEFAULT '',
				gender char(1) NOT NULL DEFAULT '',
				platform varchar(20) NOT NULL DEFAULT '',
				description varchar(191) NOT NULL DEFAULT '',
				weighin_at datetime NULL,
				start_at datetime NULL,
				officials text NULL,
				loaders text NULL,
				sort_order int(11) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY competition_id (competition_id)
			) $charset;"
		);

		update_option( 'owlm_db_version', self::DB_VERSION );
	}
}
