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
		add_action( 'admin_post_owlm_export_schedule', array( __CLASS__, 'download_schedule' ) );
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
	public static function registration_rows( array $c, array $lifters, array $session_names = array() ) {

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
				( ! empty( $l->session_id ) && isset( $session_names[ (int) $l->session_id ] ) ) ? $session_names[ (int) $l->session_id ] : '',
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

	/**
	 * Gruppbladet som OWLCMS läser in: rad 1 är fri text, rad 2 rubriker, sedan en rad per grupp.
	 */
	public static function session_rows( array $sessions ) {
		$roles  = OWLM_Schedule::roles();
		$by_hdr = array();
		foreach ( $roles as $key => $role ) {
			$by_hdr[ $role[1] ] = $key;
		}
		$rows = array(
			array( 'Grupper från Owl Manager. De ersätter grupperna i OWLCMS när filen läses in.' ),
			OWLM_Schedule::OWLCMS_SESSION_HEADERS,
		);
		foreach ( $sessions as $x ) {
			$x   = (object) $x;
			$row = array();
			foreach ( OWLM_Schedule::OWLCMS_SESSION_HEADERS as $header ) {
				switch ( $header ) {
					case 'Session':
						$row[] = $x->name;
						break;
					case 'Platform':
						$row[] = $x->platform;
						break;
					case 'Description':
						$row[] = $x->description;
						break;
					case 'Weigh-in Time':
						$row[] = OWLM_Schedule::clean_datetime( $x->weighin_at );
						break;
					case 'Start Time':
						$row[] = OWLM_Schedule::clean_datetime( $x->start_at );
						break;
					default:
						$key   = $by_hdr[ $header ] ?? '';
						$row[] = $key ? ( $x->officials[ $key ] ?? '' ) : '';
				}
			}
			$rows[] = $row;
		}
		return $rows;
	}

	public static function download_registration() {
		$c        = self::guard();
		$lifters  = OWLM_Registrations::lifters_for_competition( $c['id'] );
		$sessions = OWLM_Schedule::sessions( $c['id'] );
		$names    = array();
		foreach ( $sessions as $x ) {
			$names[ (int) $x->id ] = $x->name;
		}
		$sheets = array(
			array(
				'title' => 'Athletes',
				'rows'  => self::registration_rows( $c, $lifters, $names ),
				'bold'  => array( 0 ),
			),
		);
		if ( $sessions ) {
			$sheets[] = array(
				'title' => 'Sessions',
				'rows'  => self::session_rows( $sessions ),
				'bold'  => array( 1 ),
			);
		}
		$tmp = wp_tempnam( 'owlm' );
		OWLM_Xlsx::write_book( $tmp, $sheets );
		self::send( $tmp, sanitize_file_name( 'OWLCMS-' . $c['title'] . '.xlsx' ), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
	}

	public static function download_officials() {
		$c    = self::guard();
		$rows = array( array( 'Förening', 'Förnamn', 'Efternamn', 'Domarnr', 'Kategori', 'I domarregistret', 'Lyfter också', 'E-post', 'Telefon', 'Kan döma', 'Kommentar', 'Lunch', 'Allergier' ) );
		$slots = OWLM_Schedule::slots();
		foreach ( OWLM_Registrations::officials_for_competition( $c['id'] ) as $o ) {
			$rows[] = array( $o->club, $o->first_name, $o->last_name, $o->judge_nr, $o->level, $o->verified ? 'Ja' : 'Nej', 'Nej', $o->email, $o->phone, $slots[ OWLM_Schedule::clean_slot( $o->slot ?? 'day' ) ], $o->availability, (string) ( $o->lunch ?? '' ), (string) ( $o->allergies ?? '' ) );
		}
		foreach ( OWLM_Registrations::lifters_for_competition( $c['id'] ) as $l ) {
			if ( $l->judge_nr ) {
				$j      = OWLM_Judges::find( $l->judge_nr );
				$rows[] = array( $l->club, $l->first_name, $l->last_name, $l->judge_nr, $j ? $j->level : '', $j ? 'Ja' : 'Nej', 'Ja', '', '', $slots[ OWLM_Schedule::clean_slot( $l->judge_slot ?? 'day' ) ], '', (string) ( $l->judge_lunch ?? '' ), (string) ( $l->judge_allergies ?? '' ) );
			}
		}
		$tmp    = wp_tempnam( 'owlm' );
		$sheets = array( array( 'title' => 'Domare', 'rows' => $rows, 'bold' => array( 0 ) ) );
		if ( OWLM_Data::lunch_config( $c )['ask'] ) {
			$sheets[] = array( 'title' => 'Lunch', 'rows' => self::lunch_rows( $c ), 'bold' => array( 0 ) );
		}
		OWLM_Xlsx::write_book( $tmp, $sheets );
		self::send( $tmp, sanitize_file_name( 'Domare-' . $c['title'] . '.xlsx' ), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
	}

	/**
	 * Lunchbeställning: antal per lunch och vilka som har allergier.
	 */
	public static function lunch_rows( array $c ) {
		$sum  = OWLM_Registrations::lunch_summary( $c );
		$rows = array( array( 'Lunch', 'Antal' ) );
		foreach ( $sum['counts'] as $label => $n ) {
			$rows[] = array( $label, $n );
		}
		$rows[] = array( 'Totalt', count( $sum['people'] ) );
		$rows[] = array();
		$rows[] = array( 'Allergier', 'Namn', 'Förening', 'Lunch' );
		foreach ( $sum['allergies'] as $p ) {
			$rows[] = array( $p['allergies'], $p['name'], $p['club'], $p['lunch'] );
		}
		return $rows;
	}

	/**
	 * Körschemat som Excel: översikt per grupp, domarschema, klovare, lyftare och kontakter.
	 *
	 * @param array $c        Tävlingen.
	 * @param array $sessions Grupper (objekt eller arrayer) med officials och loaders.
	 * @param array $lifters  Lyftare med session_id.
	 * @param array $entries  Anmälningar (club, contact_name, contact_phone, email).
	 * @param array $pool     Funktionärer, label => array( 'club', 'email', 'phone', 'lifts_in' ).
	 * @param array $roles    Rollnycklar som visas.
	 * @param array $settings Körschemats inställningar (parade_before).
	 */
	public static function schedule_sheets( array $c, array $sessions, array $lifters, array $entries, array $pool, array $roles, array $settings = array() ) {
		$all_roles = OWLM_Schedule::roles();
		$roles     = array_values( array_filter( $roles, static fn( $r ) => isset( $all_roles[ $r ] ) ) );
		$sessions  = array_map( static fn( $x ) => (object) $x, $sessions );
		$names     = array();
		$counts    = array();
		$clubs_in  = array();
		foreach ( $sessions as $x ) {
			$names[ (int) $x->id ] = $x->name;
		}
		foreach ( $lifters as $l ) {
			$sid = (int) ( $l->session_id ?? 0 );
			if ( isset( $names[ $sid ] ) ) {
				$counts[ $sid ]                = ( $counts[ $sid ] ?? 0 ) + 1;
				$clubs_in[ $l->club ][ $sid ] = ( $clubs_in[ $l->club ][ $sid ] ?? 0 ) + 1;
			}
		}
		$hm = static fn( $dt ) => OWLM_Schedule::time_of( $dt );

		// Översikt.
		$head = array( 'Grupp', 'Invägning', 'Defilering ca', 'Start ca', 'Lyftare' );
		foreach ( $roles as $r ) {
			$head[] = $all_roles[ $r ][0];
		}
		$head[] = 'Klovare';
		$place  = trim( implode( ', ', array_filter( array( $c['site'] ?? '', $c['city'] ?? '' ) ) ) );
		$day    = '';
		foreach ( $sessions as $x ) {
			if ( $x->start_at ) {
				$day = substr( (string) $x->start_at, 0, 10 );
				break;
			}
		}
		$over = array(
			array( 'Körschema – ' . $c['title'] ),
			array( trim( $place . ( $day ? ' · ' . $day : '' ), ' ·' ) ),
			array(),
			$head,
		);
		foreach ( $sessions as $x ) {
			$row = array( $x->name, $hm( $x->weighin_at ), $hm( OWLM_Schedule::parade_at( (string) $x->start_at, $settings ) ), $hm( $x->start_at ), $counts[ (int) $x->id ] ?? 0 );
			foreach ( $roles as $r ) {
				$row[] = $x->officials[ $r ] ?? '';
			}
			$loaders = array();
			foreach ( (array) $x->loaders as $club => $n ) {
				$loaders[] = $club . ' ' . $n;
			}
			$row[]  = implode( ', ', $loaders );
			$over[] = $row;
		}

		// Domarschema: en rad per person, en kolumn per grupp.
		$judges = array( array_merge( array( 'Domare', 'Förening', 'Tävlar i', 'E-post', 'Telefon', 'Pass' ), array_map( static fn( $x ) => $x->name . ( $x->start_at ? ' ' . $hm( $x->start_at ) : '' ), $sessions ) ) );
		$people = array();
		foreach ( $sessions as $x ) {
			foreach ( (array) $x->officials as $r => $name ) {
				$people[ $name ][ (int) $x->id ][] = $all_roles[ $r ][0] ?? $r;
			}
		}
		foreach ( $pool as $label => $p ) {
			if ( ! isset( $people[ $label ] ) ) {
				$people[ $label ] = array();
			}
		}
		ksort( $people );
		foreach ( $people as $name => $per ) {
			$p     = $pool[ $name ] ?? array();
			$lifts = array();
			foreach ( (array) ( $p['lifts_in'] ?? array() ) as $sid ) {
				if ( isset( $names[ (int) $sid ] ) ) {
					$lifts[] = $names[ (int) $sid ];
				}
			}
			$row = array( $name, $p['club'] ?? '', implode( ', ', $lifts ), $p['email'] ?? '', $p['phone'] ?? '', array_sum( array_map( 'count', $per ) ) );
			foreach ( $sessions as $x ) {
				$row[] = implode( ', ', $per[ (int) $x->id ] ?? array() );
			}
			$judges[] = $row;
		}

		// Klovare: en rad per förening.
		$load = array( array_merge( array( 'Förening', 'Tävlar i', 'Antal klovare' ), array_map( static fn( $x ) => $x->name . ( $x->start_at ? ' ' . $hm( $x->start_at ) : '' ), $sessions ) ) );
		$clubs = array();
		foreach ( $entries as $e ) {
			$clubs[ $e->club ] = true;
		}
		foreach ( $sessions as $x ) {
			foreach ( array_keys( (array) $x->loaders ) as $club ) {
				$clubs[ $club ] = true;
			}
		}
		ksort( $clubs );
		foreach ( array_keys( $clubs ) as $club ) {
			$in  = array();
			foreach ( $sessions as $x ) {
				if ( isset( $clubs_in[ $club ][ (int) $x->id ] ) ) {
					$in[] = $x->name . ' (' . $clubs_in[ $club ][ (int) $x->id ] . ')';
				}
			}
			$row   = array( $club, implode( ', ', $in ), 0 );
			$total = 0;
			foreach ( $sessions as $x ) {
				$n      = (int) ( $x->loaders[ $club ] ?? 0 );
				$total += $n;
				$row[]  = $n ? $n : '';
			}
			$row[2] = $total;
			$load[] = $row;
		}

		// Lyftare per grupp.
		$list = array( array( 'Grupp', 'Licens', 'Efternamn', 'Förnamn', 'Förening', 'Född', 'Kön', 'Klass', 'Ryck', 'Stöt', 'Total', 'Coach' ) );
		$sorted = $lifters;
		$order  = array();
		foreach ( $sessions as $i => $x ) {
			$order[ (int) $x->id ] = $i;
		}
		usort(
			$sorted,
			static function ( $a, $b ) use ( $order ) {
				$sa = $order[ (int) ( $a->session_id ?? 0 ) ] ?? PHP_INT_MAX;
				$sb = $order[ (int) ( $b->session_id ?? 0 ) ] ?? PHP_INT_MAX;
				return array( $sa, OWLM_Registrations::entry_total( $a ), $a->last_name ) <=> array( $sb, OWLM_Registrations::entry_total( $b ), $b->last_name );
			}
		);
		foreach ( $sorted as $l ) {
			$list[] = array(
				$names[ (int) ( $l->session_id ?? 0 ) ] ?? '',
				$l->license ? $l->license : OWLM_Registrations::NO_LICENSE_LABEL,
				mb_strtoupper( $l->last_name ),
				$l->first_name,
				$l->club,
				(string) $l->birth_date,
				$l->gender,
				$l->weight_class,
				(int) $l->snatch_decl,
				(int) $l->cj_decl,
				OWLM_Registrations::entry_total( $l ),
				$l->coach,
			);
		}

		$contacts = array( array( 'Förening', 'Kontaktperson', 'E-post', 'Telefon' ) );
		foreach ( $entries as $e ) {
			$mail = ! empty( $e->contact_email ) ? $e->contact_email : ( $e->email ?? '' );
			if ( '' === $mail && ! empty( $e->user_id ) && function_exists( 'get_userdata' ) ) {
				$user = get_userdata( (int) $e->user_id );
				$mail = $user ? $user->user_email : '';
			}
			$contacts[] = array( $e->club, $e->contact_name, $mail, $e->contact_phone );
		}

		return array(
			array( 'title' => 'Körschema', 'rows' => $over, 'bold' => array( 0, 3 ) ),
			array( 'title' => 'Domare', 'rows' => $judges, 'bold' => array( 0 ) ),
			array( 'title' => 'Klovare', 'rows' => $load, 'bold' => array( 0 ) ),
			array( 'title' => 'Lyftare', 'rows' => $list, 'bold' => array( 0 ) ),
			array( 'title' => 'Kontakter', 'rows' => $contacts, 'bold' => array( 0 ) ),
		);
	}

	public static function download_schedule() {
		$c       = self::guard();
		$entries = OWLM_Registrations::entries_for_competition( $c['id'] );
		foreach ( $entries as $e ) {
			$user     = get_userdata( $e->user_id );
			$e->email = $user ? $user->user_email : '';
		}
		$sheets = self::schedule_sheets(
			$c,
			OWLM_Schedule::sessions( $c['id'] ),
			OWLM_Registrations::lifters_for_competition( $c['id'] ),
			$entries,
			OWLM_Schedule::pool( $c['id'] ),
			OWLM_Schedule::settings( $c['id'] )['roles'],
			OWLM_Schedule::settings( $c['id'] )
		);
		$tmp = wp_tempnam( 'owlm' );
		OWLM_Xlsx::write_book( $tmp, $sheets );
		self::send( $tmp, sanitize_file_name( 'Korschema-' . $c['title'] . '.xlsx' ), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
	}

	/**
	 * Speakerlista med PB och coach.
	 */
	public static function download_speaker() {
		$c    = self::guard();
		$rows  = array( array( 'Grupp', 'Förening', 'Förnamn', 'Efternamn', 'Viktklass', 'Ryck', 'Stöt', 'PB ryck', 'PB stöt', 'PB total', 'Coach' ) );
		$names = array();
		$order = array();
		foreach ( OWLM_Schedule::sessions( $c['id'] ) as $i => $x ) {
			$names[ (int) $x->id ] = $x->name;
			$order[ (int) $x->id ] = $i;
		}
		$lifters = OWLM_Registrations::lifters_for_competition( $c['id'] );
		usort(
			$lifters,
			static fn( $a, $b ) => array( $order[ (int) $a->session_id ] ?? PHP_INT_MAX, OWLM_Registrations::entry_total( $a ) ) <=> array( $order[ (int) $b->session_id ] ?? PHP_INT_MAX, OWLM_Registrations::entry_total( $b ) )
		);
		foreach ( $lifters as $l ) {
			$rows[] = array(
				$names[ (int) $l->session_id ] ?? '',
				$l->club, $l->first_name, $l->last_name, $l->weight_class,
				(int) $l->snatch_decl, (int) $l->cj_decl,
				null === $l->pb_snatch ? '' : (int) $l->pb_snatch,
				null === $l->pb_cj ? '' : (int) $l->pb_cj,
				null === $l->pb_total ? '' : (int) $l->pb_total,
				$l->coach,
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

	public static function send( $path, $filename, $mime ) {
		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"; filename*=UTF-8\'\'' . rawurlencode( $filename ) );
		header( 'Content-Length: ' . filesize( $path ) );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		wp_delete_file( $path );
		exit;
	}
}
