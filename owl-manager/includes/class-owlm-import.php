<?php
/**
 * Läser in en hel tävling från ett körschema i Excel: lyftare, domare, kontaktpersoner,
 * grupper med funktionärer och klovare. Används för testtävlingar.
 *
 * Bladen känns igen på sina rubriker, inte på namn eller ordning, så både Helenas
 * körschema och OWLCMS egna filer fungerar.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Import {

	const TEST_META = '_owlm_test';

	/** Rubriker för lyftarbladet. fält => möjliga rubriker. */
	const LIFTER_HEADERS = array(
		'license'      => array( 'membership #', 'membership', 'licensnr', 'licens', 'medlemskap' ),
		'last_name'    => array( 'last name', 'efternamn' ),
		'first_name'   => array( 'first name', 'förnamn' ),
		'club'         => array( 'team', 'förening', 'klubb' ),
		'birth_date'   => array( 'birth date or birth year', 'birth date', 'födelsedatum', 'född' ),
		'gender'       => array( 'm/f', 'kön' ),
		'weight_class' => array( 'category', 'kategori', 'viktklass' ),
		'session'      => array( 'session', 'grupp' ),
		'snatch_decl'  => array( 'snatch decl.', 'snatch declaration', 'ryck dekl.', 'ryck', 'startvikt ryck' ),
		'cj_decl'      => array( 'c&j decl.', 'c&j declaration', 'stöt dekl.', 'stöt', 'startvikt stöt' ),
		'coach'        => array( 'coach' ),
		'pb_snatch'    => array( 'pb ryck', 'best snatch' ),
		'pb_cj'        => array( 'pb stöt', 'best c&j' ),
		'pb_total'     => array( 'pb total', 'best total' ),
	);

	/** Rubriker i gruppbladet (svenska och OWLCMS) => roll. */
	const SESSION_ROLES = array(
		'invägningsdomare 1'    => 'weighin1',
		'invägningsdomarel 1'   => 'weighin1',
		'weigh-in 1'            => 'weighin1',
		'invägningsdomare 2'    => 'weighin2',
		'weigh-in 2'            => 'weighin2',
		'speaker'               => 'announcer',
		'announcer'             => 'announcer',
		'cm'                    => 'marshal',
		'cm 1'                  => 'marshal',
		'marshal'               => 'marshal',
		'cm 2'                  => 'marshal2',
		'marshal 2'             => 'marshal2',
		'tidtagare'             => 'timekeeper',
		'timekeeper'            => 'timekeeper',
		'teknisk kontrollant'   => 'tc1',
		'technical controller'  => 'tc1',
		'teknisk kontrollant 2' => 'tc2',
		'technical controller 2' => 'tc2',
		'domare 1'              => 'ref1',
		'referee 1'             => 'ref1',
		'domare 2'              => 'ref2',
		'referee 2'             => 'ref2',
		'domare 3'              => 'ref3',
		'referee 3'             => 'ref3',
		'jury 1'                => 'jury1',
		'jury 2'                => 'jury2',
		'jury 3'                => 'jury3',
		'reserve'               => 'reserve',
		'reservdomare'          => 'reserve',
	);

	/* ------------------------------------------------------------------ */
	/* Tolkning av bladen (rena funktioner, testas utan databas)           */
	/* ------------------------------------------------------------------ */

	/**
	 * Tolkar alla blad i en arbetsbok.
	 *
	 * @param array $sheets Bladnamn => rader (från OWLM_Xlsx::read_sheets).
	 * @return array lifters, officials, sessions, loaders, contacts.
	 */
	public static function parse( array $sheets ) {
		return array(
			'lifters'   => self::parse_lifters( $sheets ),
			'officials' => self::parse_officials( $sheets ),
			'sessions'  => self::parse_sessions( $sheets ),
			'loaders'   => self::parse_loaders( $sheets ),
			'contacts'  => self::parse_contacts( $sheets ),
		);
	}

	/**
	 * Hittar rubrikraden i ett blad.
	 *
	 * @param array $rows     Bladets rader.
	 * @param array $required Grupper av rubriker där minst en i varje grupp måste finnas.
	 * @return array{0:int,1:array}|null Radindex och rubrik => kolumn.
	 */
	public static function find_header( array $rows, array $required ) {
		$checked = 0;
		foreach ( $rows as $r => $cells ) {
			if ( ++$checked > 12 ) {
				break;
			}
			$map = array();
			foreach ( $cells as $col => $val ) {
				$key = OWLM_Data::fold( $val );
				if ( '' !== $key && ! isset( $map[ $key ] ) ) {
					$map[ $key ] = $col;
				}
			}
			foreach ( $required as $alternatives ) {
				if ( ! array_intersect( (array) $alternatives, array_keys( $map ) ) ) {
					continue 2;
				}
			}
			return array( $r, $map );
		}
		return null;
	}

	private static function col( array $map, array $alternatives ) {
		foreach ( $alternatives as $a ) {
			if ( isset( $map[ $a ] ) ) {
				return $map[ $a ];
			}
		}
		return null;
	}

	private static function rows_after( array $rows, $header_row ) {
		return array_filter(
			$rows,
			static fn( $r ) => $r > $header_row,
			ARRAY_FILTER_USE_KEY
		);
	}

	public static function parse_lifters( array $sheets ) {
		foreach ( $sheets as $rows ) {
			$found = self::find_header( $rows, array( self::LIFTER_HEADERS['last_name'], self::LIFTER_HEADERS['first_name'], self::LIFTER_HEADERS['snatch_decl'] ) );
			if ( ! $found ) {
				continue;
			}
			list( $h, $map ) = $found;
			$cols            = array();
			foreach ( self::LIFTER_HEADERS as $field => $alternatives ) {
				$cols[ $field ] = self::col( $map, $alternatives );
			}
			$out = array();
			foreach ( self::rows_after( $rows, $h ) as $cells ) {
				$get  = static fn( $f ) => null === $cols[ $f ] ? '' : trim( (string) ( $cells[ $cols[ $f ] ] ?? '' ) );
				$last = $get( 'last_name' );
				$first = $get( 'first_name' );
				if ( '' === $last || '' === $first ) {
					continue;
				}
				$license = strtoupper( preg_replace( '/\s+/', '', $get( 'license' ) ) );
				$has_nr  = (bool) preg_match( '/^[A-Z]{2,5}\d{2,}$/', $license );
				$gender  = strtoupper( substr( $get( 'gender' ), 0, 1 ) );
				$out[]   = array(
					'license'        => $has_nr ? $license : '',
					'license_note'   => $has_nr ? '' : $get( 'license' ),
					'first_name'     => OWLM_Data::nice_name( $first ),
					'last_name'      => OWLM_Data::nice_name( $last ),
					'club'           => self::club( $get( 'club' ) ),
					'birth_date'     => OWLM_Xlsx::to_date( $get( 'birth_date' ) ),
					'gender'         => in_array( $gender, array( 'F', 'K', 'W' ), true ) ? 'F' : 'M',
					'weight_class'   => $get( 'weight_class' ),
					'session'        => $get( 'session' ),
					'snatch_decl'    => self::kg( $get( 'snatch_decl' ) ),
					'cj_decl'        => self::kg( $get( 'cj_decl' ) ),
					'pb_snatch'      => self::kg( $get( 'pb_snatch' ) ),
					'pb_cj'          => self::kg( $get( 'pb_cj' ) ),
					'pb_total'       => self::kg( $get( 'pb_total' ) ),
					'coach'          => OWLM_Licenses::looks_like_district( $get( 'coach' ) ) ? '' : $get( 'coach' ),
				);
			}
			return $out;
		}
		return array();
	}

	/**
	 * Domare i ett domarschema: kolumnerna Domare, Förening och E-post.
	 * "Tävlar" någonstans på raden betyder att domaren också lyfter.
	 */
	public static function parse_officials( array $sheets ) {
		foreach ( $sheets as $rows ) {
			$found = self::find_header( $rows, array( array( 'domare', 'namn' ), array( 'förening', 'klubb' ), array( 'e-post', 'epost', 'mejl' ) ) );
			if ( ! $found ) {
				continue;
			}
			list( $h, $map ) = $found;
			$c_name  = self::col( $map, array( 'domare', 'namn' ) );
			$c_club  = self::col( $map, array( 'förening', 'klubb' ) );
			$c_mail  = self::col( $map, array( 'e-post', 'epost', 'mejl' ) );
			$c_phone = self::col( $map, array( 'telefonnr.', 'telefon', 'telefonnr', 'mobil' ) );
			$out     = array();
			foreach ( self::rows_after( $rows, $h ) as $cells ) {
				$person = self::parse_judge_name( $cells[ $c_name ] ?? '' );
				if ( ! $person ) {
					continue;
				}
				$competes = false;
				foreach ( $cells as $col => $val ) {
					if ( $col !== $c_name && 'tävlar' === OWLM_Data::fold( $val ) ) {
						$competes = true;
					}
				}
				$out[] = $person + array(
					'club'     => self::club( $cells[ $c_club ] ?? '' ),
					'email'    => sanitize_email( $cells[ $c_mail ] ?? '' ),
					'phone'    => null === $c_phone ? '' : trim( (string) ( $cells[ $c_phone ] ?? '' ) ),
					'competes' => $competes,
				);
			}
			return $out;
		}
		return array();
	}

	/**
	 * Delar upp "ENGMAN Daniel D-389", "ENGDAHL, Emma K2-231" och "Hagman Elisabeth K1-007".
	 *
	 * @return array|null first_name, last_name, judge_nr.
	 */
	public static function parse_judge_name( $raw ) {
		$raw = trim( preg_replace( '/\s+/u', ' ', (string) $raw ) );
		if ( '' === $raw ) {
			return null;
		}
		$nr = '';
		if ( preg_match( '/\s+((?:K1|K2|F|D)-?\s?\d+)$/iu', $raw, $m ) ) {
			$nr  = OWLM_Judges::normalize( $m[1] );
			$raw = trim( substr( $raw, 0, -strlen( $m[0] ) ) );
		}
		if ( str_contains( $raw, ',' ) ) {
			list( $last, $first ) = array_map( 'trim', explode( ',', $raw, 2 ) );
		} else {
			$words = explode( ' ', $raw );
			$upper = array();
			$rest  = array();
			foreach ( $words as $w ) {
				if ( mb_strlen( $w ) > 1 && mb_strtoupper( $w ) === $w ) {
					$upper[] = $w;
				} else {
					$rest[] = $w;
				}
			}
			if ( $upper && $rest ) {
				$last  = implode( ' ', $upper );
				$first = implode( ' ', $rest );
			} else {
				$last  = array_shift( $words );
				$first = implode( ' ', $words );
			}
		}
		if ( '' === $first || '' === $last ) {
			return null;
		}
		return array(
			'first_name' => OWLM_Data::nice_name( $first ),
			'last_name'  => OWLM_Data::nice_name( $last ),
			'judge_nr'   => $nr,
		);
	}

	/**
	 * Grupper med tider och funktionärer (bladet "domare owl" eller OWLCMS Sessions).
	 */
	public static function parse_sessions( array $sheets ) {
		foreach ( $sheets as $rows ) {
			$found = self::find_header( $rows, array( array( 'grupp', 'session' ), array( 'starttid', 'start time' ) ) );
			if ( ! $found ) {
				continue;
			}
			list( $h, $map ) = $found;
			$c_name  = self::col( $map, array( 'grupp', 'session' ) );
			$c_plat  = self::col( $map, array( 'plattform', 'platform' ) );
			$c_desc  = self::col( $map, array( 'beskrivning', 'description' ) );
			$c_wi    = self::col( $map, array( 'invägningstid', 'weigh-in time' ) );
			$c_start = self::col( $map, array( 'starttid', 'start time' ) );
			$out     = array();
			foreach ( self::rows_after( $rows, $h ) as $cells ) {
				$name = trim( (string) ( $cells[ $c_name ] ?? '' ) );
				if ( '' === $name ) {
					continue;
				}
				$officials = array();
				foreach ( $map as $head => $col ) {
					$role = self::SESSION_ROLES[ $head ] ?? '';
					$who  = self::parse_judge_name( $cells[ $col ] ?? '' );
					if ( $role && $who && ! isset( $officials[ $role ] ) ) {
						$officials[ $role ] = OWLM_Schedule::label( $who['first_name'], $who['last_name'], $who['judge_nr'] );
					}
				}
				$first = strtoupper( substr( $name, 0, 1 ) );
				$out[] = array(
					'name'        => $name,
					'gender'      => in_array( $first, array( 'F', 'M' ), true ) ? $first : '',
					'platform'    => null === $c_plat ? 'A' : (string) ( $cells[ $c_plat ] ?? 'A' ),
					'description' => null === $c_desc ? '' : (string) ( $cells[ $c_desc ] ?? '' ),
					'weighin_at'  => self::datetime( $cells[ $c_wi ] ?? '' ),
					'start_at'    => self::datetime( $cells[ $c_start ] ?? '' ),
					'officials'   => $officials,
					'loaders'     => array(),
				);
			}
			return $out;
		}
		return array();
	}

	/**
	 * Klovarbladet: en rad per klovare med föreningen först och en markering under gruppen.
	 *
	 * @return array grupp => array( förening => antal ).
	 */
	public static function parse_loaders( array $sheets ) {
		foreach ( $sheets as $rows ) {
			$found = self::find_header( $rows, array( array( 'förening' ) ) );
			if ( ! $found ) {
				continue;
			}
			list( $h, $map ) = $found;
			if ( 0 !== ( $map['förening'] ?? -1 ) || isset( $map['e-post'] ) || isset( $map['m1'] ) && isset( $map['totalt'] ) ) {
				continue;
			}
			$groups = array();
			foreach ( $rows[ $h ] as $col => $val ) {
				$key = OWLM_Data::fold( $val );
				if ( $col > 0 && '' !== $key && 'tävlar i grupp' !== $key ) {
					$groups[ $col ] = trim( $val );
				}
			}
			$out = array();
			foreach ( self::rows_after( $rows, $h ) as $cells ) {
				$club = self::club( $cells[0] ?? '' );
				if ( '' === $club ) {
					continue;
				}
				foreach ( $groups as $col => $group ) {
					if ( '' !== trim( (string) ( $cells[ $col ] ?? '' ) ) ) {
						$out[ $group ][ $club ] = ( $out[ $group ][ $club ] ?? 0 ) + 1;
					}
				}
			}
			if ( $out ) {
				return $out;
			}
		}
		return array();
	}

	/**
	 * Valfritt blad med kontaktpersoner: Förening, Kontaktperson, E-post, Telefon.
	 *
	 * @return array förening => array( name, email, phone ).
	 */
	public static function parse_contacts( array $sheets ) {
		foreach ( $sheets as $rows ) {
			$found = self::find_header( $rows, array( array( 'förening', 'klubb' ), array( 'kontaktperson', 'kontakt' ), array( 'e-post', 'epost', 'mejl' ) ) );
			if ( ! $found ) {
				continue;
			}
			list( $h, $map ) = $found;
			$c_club  = self::col( $map, array( 'förening', 'klubb' ) );
			$c_name  = self::col( $map, array( 'kontaktperson', 'kontakt' ) );
			$c_mail  = self::col( $map, array( 'e-post', 'epost', 'mejl' ) );
			$c_phone = self::col( $map, array( 'telefon', 'telefonnr.', 'mobil' ) );
			$out     = array();
			foreach ( self::rows_after( $rows, $h ) as $cells ) {
				$club = self::club( $cells[ $c_club ] ?? '' );
				if ( '' === $club ) {
					continue;
				}
				$out[ $club ] = array(
					'name'  => trim( (string) ( $cells[ $c_name ] ?? '' ) ),
					'email' => sanitize_email( $cells[ $c_mail ] ?? '' ),
					'phone' => null === $c_phone ? '' : trim( (string) ( $cells[ $c_phone ] ?? '' ) ),
				);
			}
			return $out;
		}
		return array();
	}

	private static function club( $name ) {
		$name = trim( (string) $name );
		return '' === $name ? '' : OWLM_Data::nice_name( OWLM_Data::canonical_club( $name ) );
	}

	private static function kg( $value ) {
		$v = (int) round( (float) str_replace( ',', '.', (string) $value ) );
		return $v > 0 && $v < 500 ? $v : null;
	}

	/** "2026-09-26 09:00:00" eller ett Excel-tal till "Y-m-d H:i". */
	public static function datetime( $value ) {
		$value = trim( (string) $value );
		if ( preg_match( '/^(\d{4}-\d{2}-\d{2})[ T](\d{1,2}):(\d{2})/', $value, $m ) ) {
			return sprintf( '%s %02d:%s', $m[1], $m[2], $m[3] );
		}
		if ( is_numeric( $value ) && (float) $value > 1000 ) {
			$ts = (int) round( ( (float) $value - 25569 ) * 86400 );
			return gmdate( 'Y-m-d H:i', $ts );
		}
		return '';
	}

	/* ------------------------------------------------------------------ */
	/* Skapa testtävlingen                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Skapar en dold testtävling med allt som finns i filen.
	 *
	 * @return array id och antal.
	 * @throws RuntimeException Om filen saknar lyftare.
	 */
	public static function create_test_competition( $path, $title ) {
		$data = self::parse( OWLM_Xlsx::read_sheets( $path ) );
		if ( ! $data['lifters'] ) {
			throw new RuntimeException( 'Hittade inga lyftare i filen. Ett blad behöver kolumnerna Last Name, First Name och Snatch decl. (eller Efternamn, Förnamn och Ryck).' );
		}

		$cid = self::create_post( $title, $data['sessions'] );

		// En anmälan per förening.
		$clubs = array();
		foreach ( array_merge( $data['lifters'], $data['officials'] ) as $row ) {
			if ( '' !== $row['club'] ) {
				$clubs[ $row['club'] ] = true;
			}
		}
		$entries = array();
		foreach ( array_keys( $clubs ) as $club ) {
			$entries[ $club ] = self::create_entry( $cid, $club, $data['contacts'][ $club ] ?? null );
		}

		// Lyftare.
		$lifter_ids = array();
		$by_name    = array();
		$per_entry  = array();
		foreach ( $data['lifters'] as $l ) {
			$club     = '' !== $l['club'] ? $l['club'] : 'Okänd förening';
			$entry_id = $entries[ $club ] ?? ( $entries[ $club ] = self::create_entry( $cid, $club, null ) );
			$row      = array_intersect_key( $l, array_flip( OWLM_Registrations::LIFTER_FIELDS ) );
			$row['license_status'] = '' === $l['license'] && '' !== $l['license_note'] ? OWLM_Registrations::LICENSE_ORDERED : 'unchecked';
			$row['out_of_competition'] = 0;
			$row['judge_slot']         = 'day';
			$id                        = OWLM_Registrations::save_lifter_row( $entry_id, $cid, $row );
			$lifter_ids[ $id ]         = $l['session'];
			$by_name[ OWLM_Data::fold( $l['first_name'] . ' ' . $l['last_name'] ) ] = $id;
			$per_entry[ $entry_id ]    = ( $per_entry[ $entry_id ] ?? 0 ) + 1;
		}
		OWLM_Registrations::check_all_licenses( $cid );

		// Domare. Den som tävlar får domarnumret på sin lyftarrad.
		global $wpdb;
		$t         = OWLM_Install::tables();
		$officials = 0;
		$judging   = 0;
		foreach ( $data['officials'] as $o ) {
			$key = OWLM_Data::fold( $o['first_name'] . ' ' . $o['last_name'] );
			if ( $o['competes'] && isset( $by_name[ $key ] ) ) {
				$wpdb->update( $t['lifters'], array( 'judge_nr' => $o['judge_nr'] ), array( 'id' => $by_name[ $key ] ) );
				++$judging;
				continue;
			}
			$club     = '' !== $o['club'] ? $o['club'] : 'Okänd förening';
			$entry_id = $entries[ $club ] ?? ( $entries[ $club ] = self::create_entry( $cid, $club, null ) );
			$found    = $o['judge_nr'] ? OWLM_Judges::find( $o['judge_nr'] ) : null;
			OWLM_Registrations::save_official_row(
				$entry_id,
				$cid,
				array(
					'judge_nr'     => $found ? $found->judge_nr : $o['judge_nr'],
					'verified'     => $found ? 1 : 0,
					'first_name'   => $o['first_name'],
					'last_name'    => $o['last_name'],
					'level'        => $found ? $found->level : OWLM_Judges::level_label( '', $o['judge_nr'] ),
					'email'        => $o['email'],
					'phone'        => $o['phone'],
					'slot'         => 'day',
					'availability' => '',
				)
			);
			++$officials;
		}

		// Alla lyftare räknas som betalda, testtävlingen ska inte gå till kassan.
		foreach ( $per_entry as $entry_id => $n ) {
			$wpdb->update( $t['entries'], array( 'paid_slots' => $n ), array( 'id' => $entry_id ) );
		}

		// Grupper, klovare och gruppindelning.
		$sessions = $data['sessions'];
		foreach ( $sessions as &$s ) {
			$s['loaders'] = $data['loaders'][ $s['name'] ] ?? array();
		}
		unset( $s );
		$session_ids = $sessions ? OWLM_Schedule::save_sessions( $cid, $sessions ) : array();
		$by_session  = array();
		foreach ( $sessions as $i => $s ) {
			if ( isset( $session_ids[ $i ] ) ) {
				$by_session[ OWLM_Data::fold( $s['name'] ) ] = $session_ids[ $i ];
			}
		}
		$map = array();
		foreach ( $lifter_ids as $id => $session ) {
			if ( isset( $by_session[ OWLM_Data::fold( $session ) ] ) ) {
				$map[ $id ] = $by_session[ OWLM_Data::fold( $session ) ];
			}
		}
		if ( $map ) {
			OWLM_Schedule::assign_lifters( $cid, $map );
		}

		return array(
			'id'        => $cid,
			'clubs'     => count( $entries ),
			'lifters'   => count( $lifter_ids ),
			'officials' => $officials,
			'judging'   => $judging,
			'sessions'  => count( $session_ids ),
			'contacts'  => count( $data['contacts'] ),
		);
	}

	private static function create_post( $title, array $sessions ) {
		$date = '';
		foreach ( $sessions as $s ) {
			if ( $s['start_at'] ) {
				$date = substr( $s['start_at'], 0, 10 );
				break;
			}
		}
		$cid = wp_insert_post(
			array(
				'post_type'   => OWLM_Competitions::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'TEST: ' . $title,
			),
			true
		);
		if ( is_wp_error( $cid ) ) {
			throw new RuntimeException( 'Testtävlingen gick inte att skapa: ' . $cid->get_error_message() );
		}

		// Mallen för serieomgång om den finns, så att pris, plats och körschema stämmer.
		$kind = '';
		foreach ( OWLM_Data::kinds() as $key => $label ) {
			if ( str_contains( OWLM_Data::fold( $label ), 'serie' ) ) {
				$kind = $key;
				break;
			}
		}
		$tpl    = $kind ? (array) OWLM_Competitions::template( $kind ) : array();
		$values = array_merge(
			OWLM_Competitions::FIELDS,
			array_intersect_key( $tpl, OWLM_Competitions::FIELDS ),
			array(
				'kind'   => $kind,
				'date'   => $date ? $date : current_time( 'Y-m-d' ),
				'status' => OWLM_Data::STATUS_OPEN,
			)
		);
		foreach ( $values as $key => $val ) {
			update_post_meta( $cid, '_owlm_' . $key, $val );
		}
		update_post_meta( $cid, self::TEST_META, 1 );

		$schedule = array_merge( OWLM_Schedule::default_settings(), (array) ( $tpl['schedule'] ?? array() ) );
		foreach ( $sessions as $s ) {
			if ( $s['start_at'] ) {
				$schedule['first_start'] = OWLM_Schedule::parade_at( $s['start_at'], $schedule );
				break;
			}
		}
		update_post_meta( $cid, OWLM_Schedule::META, $schedule );
		return (int) $cid;
	}

	private static function create_entry( $cid, $club, $contact ) {
		global $wpdb;
		$t        = OWLM_Install::tables();
		$entry_id = OWLM_Registrations::create_admin_entry( $cid, $club );
		$slug     = sanitize_title( $club );
		$wpdb->update(
			$t['entries'],
			array(
				'contact_name'  => $contact && $contact['name'] ? $contact['name'] : 'Kontaktperson ' . $club,
				'contact_email' => $contact && $contact['email'] ? $contact['email'] : 'kontakt-' . $slug . '@example.test',
				'contact_phone' => $contact ? $contact['phone'] : '',
				'note'          => 'Testdata',
			),
			array( 'id' => $entry_id )
		);
		return $entry_id;
	}

	/* ------------------------------------------------------------------ */
	/* Städning                                                            */
	/* ------------------------------------------------------------------ */

	public static function is_test( $competition_id ) {
		return (bool) get_post_meta( $competition_id, self::TEST_META, true );
	}

	public static function test_competitions() {
		return get_posts(
			array(
				'post_type'      => OWLM_Competitions::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 50,
				'meta_key'       => self::TEST_META,
				'meta_value'     => '1',
			)
		);
	}

	/**
	 * Tar bort anmälningar, lyftare, domare och grupper för en tävling.
	 * Körs också när en tävling raderas för gott.
	 */
	public static function delete_competition_data( $competition_id ) {
		global $wpdb;
		$t = OWLM_Install::tables();
		foreach ( array( 'lifters', 'officials', 'sessions', 'entries' ) as $table ) {
			$wpdb->delete( $t[ $table ], array( 'competition_id' => (int) $competition_id ) );
		}
	}

	public static function on_delete_post( $post_id ) {
		if ( OWLM_Competitions::POST_TYPE === get_post_type( $post_id ) ) {
			self::delete_competition_data( $post_id );
		}
	}
}
