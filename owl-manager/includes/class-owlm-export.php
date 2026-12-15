<?php
/**
 * Export till OWLCMS (registreringsfil i SBDE-format), klubbloggor och domarlista.
 *
 * OWLCMS 68 läser registreringsfilen via rubrikerna, på engelska eller programmets språk.
 * Vi skriver de engelska rubrikerna så att filen fungerar oavsett språkinställning.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Export {

	/** Rubriker i OWLCMS registreringsmall (local/templates/registration/SBDE.xlsx). */
	const SBDE_HEADERS = array(
		'Membership #',
		'Lot',
		'Last Name',
		'First Name',
		'Team',
		'Birth Date or Birth Year',
		'M/F',
		'Category',
		'B.W.',
		'A/B/C/...',
		'Entry Total',
		'Session',
		'Coach',
		'Additional Info 1',
		'Additional Info 2',
		'Record Eligibility Federations',
		'Best Snatch',
		'Best Clean & Jerk',
		'Best Total',
		'Snatch decl.',
		'C&J decl.',
		'Presumed Weight Category',
		'Extra/Invited',
	);

	public static function init() {
		add_action( 'admin_post_owlm_export', array( __CLASS__, 'download_registration' ) );
		add_action( 'admin_post_owlm_export_logos', array( __CLASS__, 'download_logos' ) );
		add_action( 'admin_post_owlm_export_officials', array( __CLASS__, 'download_officials' ) );
		add_action( 'admin_post_owlm_export_speaker', array( __CLASS__, 'download_speaker' ) );
	}

	public static function capability() {
		return apply_filters( 'owlm_manage_capability', 'edit_others_posts' );
	}

	private static function guard() {
		$id = absint( $_GET['competition'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( 'Du har inte behörighet.', 403 );
		}
		check_admin_referer( 'owlm_export_' . $id );
		$c = OWLM_Competitions::get( $id );
		if ( ! $c ) {
			wp_die( 'Tävlingen finns inte.', 404 );
		}
		return $c;
	}

	/**
	 * Bygger raderna i registreringsfilen. Publik så att den kan testas.
	 */
	public static function registration_rows( array $c, array $lifters ) {

		// OWLCMS tar första raden som rubrikrad, precis som i programmets egen tomma registreringsfil.
		$rows   = array( self::SBDE_HEADERS );

		foreach ( $lifters as $l ) {
			$flags = array();
			if ( OWLM_Registrations::LICENSE_ORDERED === $l->license_status ) {
				$flags[] = 'LICENS BESTÄLLD';
			}
			if ( $l->judge_nr ) {
				$flags[] = 'Domare ' . $l->judge_nr;
			}

			// OWLCMS kopplar "69" eller "+110" till rätt kategori utifrån kön och ålder.
			$category = ( $l->weight_class && OWLM_Data::MODE_NONE !== $c['weight_mode'] ) ? $l->weight_class : '';

			$no_license = '' === $l->license;
			$rows[]     = array(
				$no_license ? OWLM_Registrations::NO_LICENSE_LABEL : $l->license,
				'',
				$l->last_name,
				$l->first_name,
				$l->club,
				(string) $l->birth_date,
				$l->gender,
				$category,
				'',
				'',
				OWLM_Registrations::entry_total( $l ),
				'',
				$l->coach,
				implode( ', ', $flags ),
				$l->district,
				'',
				null === $l->pb_snatch ? '' : (int) $l->pb_snatch,
				null === $l->pb_cj ? '' : (int) $l->pb_cj,
				null === $l->pb_total ? '' : (int) $l->pb_total,
				(int) $l->snatch_decl,
				(int) $l->cj_decl,
				'',
				( $l->out_of_competition || $no_license ) ? 'true' : '',
			);
		}
		return apply_filters( 'owlm_registration_rows', $rows, $c, $lifters );
	}

	public static function download_registration() {
		$c       = self::guard();
		$lifters = OWLM_Registrations::lifters_for_competition( $c['id'] );
		$rows    = self::registration_rows( $c, $lifters );
		$tmp     = wp_tempnam( 'owlm' );
		OWLM_Xlsx::write( $tmp, 'Athletes', $rows, array( 0 ) );
		self::send( $tmp, sanitize_file_name( 'OWLCMS-' . $c['title'] . '.xlsx' ), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
	}

	public static function download_officials() {
		$c    = self::guard();
		$rows = array( array( 'Förening', 'Förnamn', 'Efternamn', 'Domarnr', 'Kategori', 'I domarregistret', 'Lyfter också', 'E-post', 'Telefon', 'Kan döma' ) );
		foreach ( OWLM_Registrations::officials_for_competition( $c['id'] ) as $o ) {
			$rows[] = array( $o->club, $o->first_name, $o->last_name, $o->judge_nr, $o->level, $o->verified ? 'Ja' : 'Nej', 'Nej', $o->email, $o->phone, $o->availability );
		}
		foreach ( OWLM_Registrations::lifters_for_competition( $c['id'] ) as $l ) {
			if ( $l->judge_nr ) {
				$j      = OWLM_Judges::find( $l->judge_nr );
				$rows[] = array( $l->club, $l->first_name, $l->last_name, $l->judge_nr, $j ? $j->level : '', $j ? 'Ja' : 'Nej', 'Ja', '', '', '' );
			}
		}
		$tmp = wp_tempnam( 'owlm' );
		OWLM_Xlsx::write( $tmp, 'Domare', $rows, array( 0 ) );
		self::send( $tmp, sanitize_file_name( 'Domare-' . $c['title'] . '.xlsx' ), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
	}

	/**
	 * Speakerlista med PB, Instagram och låt.
	 */
	public static function download_speaker() {
		$c    = self::guard();
		$rows = array( array( 'Förening', 'Förnamn', 'Efternamn', 'Viktklass', 'Ryck', 'Stöt', 'PB ryck', 'PB stöt', 'PB total', 'Coach', 'Instagram', 'Låt' ) );
		foreach ( OWLM_Registrations::lifters_for_competition( $c['id'] ) as $l ) {
			$rows[] = array(
				$l->club, $l->first_name, $l->last_name, $l->weight_class,
				(int) $l->snatch_decl, (int) $l->cj_decl,
				null === $l->pb_snatch ? '' : (int) $l->pb_snatch,
				null === $l->pb_cj ? '' : (int) $l->pb_cj,
				null === $l->pb_total ? '' : (int) $l->pb_total,
				$l->coach, $l->instagram, $l->song,
			);
		}
		$tmp = wp_tempnam( 'owlm' );
		OWLM_Xlsx::write( $tmp, 'Speaker', $rows, array( 0 ) );
		self::send( $tmp, sanitize_file_name( 'Speaker-' . $c['title'] . '.xlsx' ), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
	}

	/**
	 * Zip med klubbloggor namngivna exakt som föreningen, för OWLCMS mapp local/flags.
	 */
	public static function download_logos() {
		$c   = self::guard();
		$tmp = wp_tempnam( 'owlm' );
		$zip = new ZipArchive();
		$zip->open( $tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$added = array();
		foreach ( OWLM_Registrations::entries_for_competition( $c['id'] ) as $e ) {
			$logo = (int) get_user_meta( $e->user_id, 'owlm_logo_id', true );
			$file = $logo ? get_attached_file( $logo ) : '';
			$name = self::flag_name( $e->club );
			if ( ! $file || ! is_readable( $file ) || '' === $name || isset( $added[ $name ] ) ) {
				continue;
			}
			$png = self::as_png( $file );
			if ( $png ) {
				$zip->addFile( $png, $name . '.png' );
				$added[ $name ] = true;
			}
		}
		if ( ! $added ) {
			$zip->addFromString( 'LÄS MIG.txt', "Ingen förening har laddat upp en logga än.\n" );
		} else {
			$zip->addFromString( 'LÄS MIG.txt', "Lägg bilderna i OWLCMS-mappen local/flags. Filnamnet måste vara exakt samma som föreningens namn i OWLCMS.\n" );
		}
		$zip->close();
		self::send( $tmp, sanitize_file_name( 'Klubbloggor-' . $c['title'] . '.zip' ), 'application/zip' );
	}

	/**
	 * Behåller föreningsnamnet så exakt som möjligt men tar bort tecken som inte får finnas i filnamn.
	 */
	private static function flag_name( $club ) {
		return trim( preg_replace( '#[\\\\/:*?"<>|]#u', '', (string) $club ) );
	}

	private static function as_png( $file ) {
		if ( 'png' === strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) ) {
			return $file;
		}
		$editor = wp_get_image_editor( $file );
		if ( is_wp_error( $editor ) ) {
			return '';
		}
		$out   = wp_tempnam( 'owlm-logo' ) . '.png';
		$saved = $editor->save( $out, 'image/png' );
		return is_wp_error( $saved ) ? '' : $saved['path'];
	}

	private static function send( $path, $filename, $mime ) {
		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"; filename*=UTF-8\'\'' . rawurlencode( $filename ) );
		header( 'Content-Length: ' . filesize( $path ) );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		wp_delete_file( $path );
		exit;
	}
}
