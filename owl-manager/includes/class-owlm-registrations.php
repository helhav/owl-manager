<?php
/**
 * Anmälningar och lyftare: läsning, validering och sparande.
 *
 * Betalmodell: varje anmälan har ett antal betalda platser (paid_slots). Föreningen kan
 * byta lyftare fritt inom sina platser. Fler lyftare än platser kräver att man köper till.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Registrations {

	const LICENSE_OK        = 'ok';
	const LICENSE_ORDERED   = 'ordered';
	const LICENSE_UNCHECKED = 'unchecked';

	const NO_LICENSE_LABEL = 'INGEN LICENS';

	public static function get_entry( $competition_id, $user_id ) {
		global $wpdb;
		$t = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['entries']} WHERE competition_id = %d AND user_id = %d", $competition_id, $user_id ) );
	}

	public static function get_entry_by_id( $entry_id ) {
		global $wpdb;
		$t = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['entries']} WHERE id = %d", $entry_id ) );
	}

	public static function entries_for_user( $user_id ) {
		global $wpdb;
		$t = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['entries']} WHERE user_id = %d ORDER BY created_at DESC", $user_id ) );
	}

	public static function entries_for_competition( $competition_id ) {
		global $wpdb;
		$t = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['entries']} WHERE competition_id = %d ORDER BY club ASC", $competition_id ) );
	}

	public static function get_lifters( $entry_id ) {
		global $wpdb;
		$t = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return self::with_entry_club( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['lifters']} WHERE entry_id = %d ORDER BY sort_order ASC, id ASC", $entry_id ) ) );
	}

	public static function lifters_for_competition( $competition_id ) {
		global $wpdb;
		$t    = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = self::with_entry_club( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['lifters']} WHERE competition_id = %d ORDER BY club ASC, last_name ASC, first_name ASC", $competition_id ) ) );
		usort( $rows, static fn( $a, $b ) => array( $a->club, $a->last_name, $a->first_name ) <=> array( $b->club, $b->last_name, $b->first_name ) );
		return $rows;
	}

	/**
	 * Lyftare med tom förening hör till anmälans förening ("Tomt = samma som anmälan").
	 * Rättar även rader som sparades tomma före 0.33.1.
	 */
	public static function with_entry_club( array $rows ) {
		$missing = array();
		foreach ( $rows as $r ) {
			if ( '' === trim( (string) ( $r->club ?? '' ) ) && ! empty( $r->entry_id ) ) {
				$missing[ (int) $r->entry_id ] = true;
			}
		}
		if ( ! $missing ) {
			return $rows;
		}
		$clubs = array();
		foreach ( array_keys( $missing ) as $eid ) {
			$e             = self::get_entry_by_id( $eid );
			$clubs[ $eid ] = $e ? (string) $e->club : '';
		}
		foreach ( $rows as $r ) {
			if ( '' === trim( (string) ( $r->club ?? '' ) ) && ! empty( $clubs[ (int) ( $r->entry_id ?? 0 ) ] ) ) {
				$r->club = $clubs[ (int) $r->entry_id ];
			}
		}
		return $rows;
	}

	public static function count_lifters( $competition_id ) {
		global $wpdb;
		$t = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['lifters']} WHERE competition_id = %d", $competition_id ) );
	}

	/**
	 * Lediga platser i tävlingen, eller null om det inte finns någon gräns.
	 * Med $entry_id räknas den anmälans egna lyftare som lediga, så att svaret
	 * blir hur många lyftare den anmälan får ha totalt.
	 */
	public static function spots_left( array $competition, $entry_id = 0 ) {
		$cap = (int) ( $competition['capacity'] ?? 0 );
		if ( $cap <= 0 ) {
			return null;
		}
		$taken = self::count_lifters( $competition['id'] );
		if ( $entry_id ) {
			$taken -= count( self::get_lifters( $entry_id ) );
		}
		return max( 0, $cap - $taken );
	}

	/**
	 * Kontrollerar att en anmälan med $wanted lyftare ryms. En anmälan som redan
	 * har fler än vad som ryms får behålla dem men inte lägga till nya.
	 *
	 * @return string Felmeddelande, eller tom sträng om det är ok.
	 */
	public static function capacity_error( array $competition, $wanted, $current, $room ) {
		if ( null === $room || $wanted <= $current || $wanted <= $room ) {
			return '';
		}
		$free = max( 0, $room - $current );
		if ( ! $free ) {
			return sprintf( 'Tävlingen är fullt bokad med %d lyftare. Det går inte att lägga till fler.', (int) $competition['capacity'] );
		}
		return sprintf( 'Det finns bara %1$d %2$s kvar i tävlingen. Ta bort %3$d lyftare innan du sparar.', $free, 1 === $free ? 'plats' : 'platser', $wanted - $room );
	}

	/**
	 * Skapar anmälan om den saknas och uppdaterar föreningsuppgifterna.
	 */
	public static function upsert_entry( $competition_id, $user_id, array $data ) {
		global $wpdb;
		$t     = OWLM_Install::tables();
		$now   = current_time( 'mysql' );
		$entry = self::get_entry( $competition_id, $user_id );
		$row   = array(
			'club'          => $data['club'],
			'contact_name'  => $data['contact_name'],
			'contact_phone' => $data['contact_phone'],
			'contact_email' => $data['contact_email'] ?? '',
			'team_types'    => implode( ',', $data['team_types'] ),
			'note'          => $data['note'],
			'updated_at'    => $now,
		);
		if ( $entry ) {
			$wpdb->update( $t['entries'], $row, array( 'id' => $entry->id ) );
			return (int) $entry->id;
		}
		$row['competition_id'] = $competition_id;
		$row['user_id']        = $user_id;
		$row['paid_slots']     = 0;
		$row['created_at']     = $now;
		$wpdb->insert( $t['entries'], $row );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Lägger till betalda platser atomärt.
	 */
	public static function add_paid_slots( $entry_id, $qty ) {
		global $wpdb;
		$t = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$t['entries']} SET paid_slots = GREATEST( 0, paid_slots + %d ), updated_at = %s WHERE id = %d", $qty, current_time( 'mysql' ), $entry_id ) );
	}

	/**
	 * Hur många lyftare som saknar betald plats.
	 */
	public static function unpaid_count( $entry, $lifter_count = null ) {
		if ( null === $lifter_count ) {
			$lifter_count = count( self::get_lifters( $entry->id ) );
		}
		return max( 0, (int) $lifter_count - (int) $entry->paid_slots );
	}

	/**
	 * Validerar inskickade lyftare.
	 *
	 * @param array $competition Tävlingens inställningar.
	 * @param array $rows        Rader från formuläret.
	 * @return array{0: array, 1: array} Rensade lyftare och felmeddelanden per rad.
	 */
	public static function validate_lifters( array $competition, array $rows ) {
		$mode        = $competition['weight_mode'];
		$needs_class = OWLM_Data::MODE_NONE !== $mode;
		$youth       = OWLM_Data::MODE_YOUTH === $mode;
		$list_loaded = OWLM_Licenses::count() > 0;

		$clean  = array();
		$errors = array();
		$seen   = array();

		foreach ( array_values( $rows ) as $i => $r ) {
			$nr   = $i + 1;
			$errs = array();

			$first   = sanitize_text_field( $r['first_name'] ?? '' );
			$last    = sanitize_text_field( $r['last_name'] ?? '' );
			$license = OWLM_Licenses::normalize( $r['license'] ?? '' );
			$ordered = ! empty( $r['license_ordered'] );

			// Hoppa över helt tomma rader.
			if ( '' === $first && '' === $last && '' === $license ) {
				continue;
			}

			$status = self::LICENSE_UNCHECKED;
			$found  = $license ? OWLM_Licenses::find( $license ) : null;
			if ( $found ) {
				$status = self::LICENSE_OK;
				$first  = $first ? $first : $found->first_name;
				$last   = $last ? $last : $found->last_name;
			} elseif ( $ordered ) {
				$status = self::LICENSE_ORDERED;
			} elseif ( '' === $license ) {
				$errs[] = 'Licensnummer saknas. Kryssa i "Licens beställd" om licensen är på gång.';
			} elseif ( $list_loaded ) {
				$errs[] = 'Licensnumret finns inte i STF:s licenslista. Kontrollera numret eller kryssa i "Licens beställd".';
			}

			if ( $license && isset( $seen[ $license ] ) ) {
				$errs[] = 'Samma licensnummer står två gånger.';
			}
			if ( $license ) {
				$seen[ $license ] = true;
			}

			if ( '' === $first || '' === $last ) {
				$errs[] = 'Fyll i för- och efternamn.';
			}

			$birth = OWLM_Xlsx::to_date( $r['birth_date'] ?? '' );
			if ( ! $birth && $found && $found->birth_date ) {
				$birth = $found->birth_date;
			}
			if ( ! $birth ) {
				$errs[] = 'Fyll i födelsedatum.';
			}

			$gender = strtoupper( (string) ( $r['gender'] ?? '' ) );
			if ( ! in_array( $gender, array( 'M', 'F' ), true ) && $found && $found->gender ) {
				$gender = $found->gender;
			}
			if ( ! in_array( $gender, array( 'M', 'F' ), true ) ) {
				$errs[]  = 'Välj kön.';
				$gender = 'M';
			}

			$class = sanitize_text_field( $r['weight_class'] ?? '' );
			if ( $needs_class ) {
				if ( ! array_key_exists( $class, OWLM_Data::weight_classes( $gender, $youth ) ) ) {
					$errs[] = 'Välj viktklass.';
				}
			} else {
				$class = '';
			}

			$snatch = self::kg( $r['snatch_decl'] ?? '' );
			$cj     = self::kg( $r['cj_decl'] ?? '' );
			if ( ! $snatch || ! $cj ) {
				$errs[] = 'Fyll i startvikt i både ryck och stöt.';
			}

			$club = sanitize_text_field( $r['club'] ?? '' );

			// Lyftare som också dömer: domarnumret kontrolleras mot domarregistret om det finns.
			$judge_nr = OWLM_Judges::normalize( $r['judge_nr'] ?? '' );
			if ( $judge_nr && OWLM_Judges::count() > 0 && ! OWLM_Judges::find( $judge_nr ) ) {
				$errs[] = 'Domarnumret finns inte i domarregistret.';
			}

			$diet    = OWLM_Data::clean_diet( $r, 'judge_' );
			$clean[] = array(
				'id'                 => absint( $r['id'] ?? 0 ),
				'license'            => $license,
				'license_status'     => $status,
				'first_name'         => $first,
				'last_name'          => $last,
				'birth_date'         => $birth,
				'gender'             => $gender,
				'club'               => $club,
				'weight_class'       => $class,
				'snatch_decl'        => $snatch,
				'cj_decl'            => $cj,
				'pb_snatch'          => self::kg( $r['pb_snatch'] ?? '' ),
				'pb_cj'              => self::kg( $r['pb_cj'] ?? '' ),
				'pb_total'           => self::kg( $r['pb_total'] ?? '' ),
				'out_of_competition' => empty( $r['out_of_competition'] ) ? 0 : 1,
				'coach'              => sanitize_text_field( $r['coach'] ?? '' ),
				'judge_nr'           => $judge_nr,
				'judge_slot'         => OWLM_Schedule::clean_slot( $r['judge_slot'] ?? '' ),
				'judge_lunch'        => $judge_nr ? $diet[0] : '',
				'judge_allergies'    => $judge_nr ? $diet[1] : '',
				'instagram'          => self::instagram( $r['instagram'] ?? '' ),
				'song'               => mb_substr( sanitize_text_field( $r['song'] ?? '' ), 0, 255 ),
				'district'           => $found && ! empty( $found->district ) ? OWLM_Data::district_name( $found->district ) : '',
			);
			if ( $errs ) {
				$errors[ count( $clean ) ] = $errs;
			}
		}

		if ( $competition['max_lifters'] > 0 && count( $clean ) > $competition['max_lifters'] ) {
			$errors[0] = array( sprintf( 'Max %d lyftare per förening på den här tävlingen.', $competition['max_lifters'] ) );
		}

		return array( $clean, $errors );
	}

	/**
	 * Sparar lyftarna på en anmälan. Rader med id uppdateras, nya läggs till och saknade tas bort.
	 */
	public static function save_lifters( $entry_id, $competition_id, $club, array $lifters ) {
		$district = OWLM_Data::district_for_club( $club );
		foreach ( $lifters as &$l ) {
			$l['club']     = $l['club'] ? $l['club'] : $club;
			if ( empty( $l['district'] ) ) {
				// Licenslistans distrikt går först. Annars föreningens distrikt enligt inställningen.
				$l['district'] = $l['club'] === $club ? $district : OWLM_Data::district_for_club( $l['club'] );
			}
		}
		unset( $l );
		self::sync_rows( OWLM_Install::tables()['lifters'], $entry_id, $competition_id, $lifters, wp_list_pluck( self::get_lifters( $entry_id ), 'id' ) );
	}

	public static function get_officials( $entry_id ) {
		global $wpdb;
		$t = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['officials']} WHERE entry_id = %d ORDER BY sort_order ASC, id ASC", $entry_id ) );
	}

	public static function officials_for_competition( $competition_id ) {
		global $wpdb;
		$t = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( "SELECT o.*, e.club FROM {$t['officials']} o JOIN {$t['entries']} e ON e.id = o.entry_id WHERE o.competition_id = %d ORDER BY e.club ASC, o.last_name ASC", $competition_id ) );
	}

	/**
	 * Lunch och allergier för alla som dömer: anmälda domare och lyftare med domarnummer.
	 *
	 * @param array      $c         Tävlingen.
	 * @param array|null $officials Domare, hämtas om de saknas.
	 * @param array|null $lifters   Lyftare, hämtas om de saknas.
	 * @return array{people: array, counts: array<string,int>, allergies: array}
	 */
	public static function lunch_summary( array $c, $officials = null, $lifters = null ) {
		$officials = null === $officials ? self::officials_for_competition( $c['id'] ) : $officials;
		$lifters   = null === $lifters ? self::lifters_for_competition( $c['id'] ) : $lifters;
		$counts    = array_fill_keys( OWLM_Data::lunch_config( $c )['options'], 0 );
		$people    = array();
		foreach ( $officials as $o ) {
			$people[] = array( 'name' => trim( $o->first_name . ' ' . $o->last_name ), 'club' => $o->club, 'lunch' => (string) ( $o->lunch ?? '' ), 'allergies' => (string) ( $o->allergies ?? '' ), 'lifter' => false );
		}
		foreach ( $lifters as $l ) {
			if ( $l->judge_nr ) {
				$people[] = array( 'name' => trim( $l->first_name . ' ' . $l->last_name ), 'club' => $l->club, 'lunch' => (string) ( $l->judge_lunch ?? '' ), 'allergies' => (string) ( $l->judge_allergies ?? '' ), 'lifter' => true );
			}
		}
		$allergies = array();
		$missing   = 0;
		foreach ( $people as $p ) {
			if ( '' === $p['lunch'] ) {
				++$missing;
			} else {
				$counts[ $p['lunch'] ] = ( $counts[ $p['lunch'] ] ?? 0 ) + 1;
			}
			if ( '' !== $p['allergies'] ) {
				$allergies[] = $p;
			}
		}
		if ( $missing ) {
			$counts['Inget val'] = $missing;
		}
		return array( 'people' => $people, 'counts' => $counts, 'allergies' => $allergies );
	}

	/**
	 * Validerar anmälda domare.
	 *
	 * @return array{0: array, 1: array} Rensade domare och felmeddelanden per rad.
	 */
	public static function validate_officials( array $rows ) {
		$clean    = array();
		$errors   = array();
		$register = OWLM_Judges::count() > 0;
		foreach ( array_values( $rows ) as $r ) {
			$first = sanitize_text_field( $r['first_name'] ?? '' );
			$last  = sanitize_text_field( $r['last_name'] ?? '' );
			$nr    = OWLM_Judges::normalize( $r['judge_nr'] ?? '' );
			if ( '' === $first && '' === $last && '' === $nr ) {
				continue;
			}
			$errs  = array();
			$found = $nr ? OWLM_Judges::find( $nr ) : null;
			if ( $found ) {
				$first = $first ? $first : $found->first_name;
				$last  = $last ? $last : $found->last_name;
			} elseif ( '' === $nr ) {
				$errs[] = 'Fyll i domarnummer.';
			} elseif ( $register ) {
				$errs[] = 'Domarnumret finns inte i domarregistret.';
			}
			if ( '' === $first || '' === $last ) {
				$errs[] = 'Fyll i för- och efternamn.';
			}
			$diet    = OWLM_Data::clean_diet( $r );
			$clean[] = array(
				'id'           => absint( $r['id'] ?? 0 ),
				'judge_nr'     => $found ? $found->judge_nr : $nr,
				'verified'     => $found ? 1 : 0,
				'first_name'   => $first,
				'last_name'    => $last,
				'level'        => $found ? $found->level : '',
				'email'        => sanitize_email( $r['email'] ?? '' ),
				'phone'        => sanitize_text_field( $r['phone'] ?? '' ),
				'slot'         => OWLM_Schedule::clean_slot( $r['slot'] ?? '' ),
				'availability' => sanitize_text_field( $r['availability'] ?? '' ),
				'lunch'        => $diet[0],
				'allergies'    => $diet[1],
			);
			if ( $errs ) {
				$errors[ count( $clean ) ] = $errs;
			}
		}
		return array( $clean, $errors );
	}

	public static function save_officials( $entry_id, $competition_id, array $officials ) {
		self::sync_rows( OWLM_Install::tables()['officials'], $entry_id, $competition_id, $officials, wp_list_pluck( self::get_officials( $entry_id ), 'id' ) );
	}

	/**
	 * Antal lyftare som dömer och ännu inte fått rabatt.
	 */
	public static function judge_discounts_available( $entry ) {
		$judges = 0;
		foreach ( self::get_lifters( $entry->id ) as $l ) {
			if ( $l->judge_nr && ( OWLM_Judges::count() === 0 || OWLM_Judges::find( $l->judge_nr ) ) ) {
				++$judges;
			}
		}
		return max( 0, $judges - (int) $entry->judge_discounts_used );
	}

	public static function add_judge_discounts_used( $entry_id, $qty ) {
		global $wpdb;
		$t = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$t['entries']} SET judge_discounts_used = GREATEST( 0, judge_discounts_used + %d ) WHERE id = %d", $qty, $entry_id ) );
	}

	/**
	 * Uppdaterar, lägger till och tar bort rader i en barntabell till en anmälan.
	 */
	private static function sync_rows( $table, $entry_id, $competition_id, array $rows, array $existing ) {
		global $wpdb;
		$now      = current_time( 'mysql' );
		$existing = array_map( 'intval', $existing );
		$keep     = array();
		foreach ( $rows as $order => $row ) {
			$id = (int) $row['id'];
			unset( $row['id'] );
			$row['sort_order'] = $order;
			$row['updated_at'] = $now;
			if ( $id && in_array( $id, $existing, true ) ) {
				$wpdb->update( $table, $row, array( 'id' => $id, 'entry_id' => $entry_id ) );
				$keep[] = $id;
			} else {
				$row['entry_id']       = $entry_id;
				$row['competition_id'] = $competition_id;
				$row['created_at']     = $now;
				$wpdb->insert( $table, $row );
				$keep[] = (int) $wpdb->insert_id;
			}
		}
		$remove = array_diff( $existing, $keep );
		if ( $remove ) {
			$ids = implode( ',', array_map( 'intval', $remove ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE entry_id = %d AND id IN ($ids)", $entry_id ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Arrangörens ändringar, en rad i taget                               */
	/* ------------------------------------------------------------------ */

	const LIFTER_FIELDS   = array( 'license', 'license_status', 'first_name', 'last_name', 'birth_date', 'gender', 'club', 'district', 'weight_class', 'snatch_decl', 'cj_decl', 'pb_snatch', 'pb_cj', 'pb_total', 'out_of_competition', 'coach', 'judge_nr', 'judge_slot', 'judge_lunch', 'judge_allergies', 'instagram', 'song' );
	const OFFICIAL_FIELDS = array( 'judge_nr', 'verified', 'first_name', 'last_name', 'level', 'email', 'phone', 'slot', 'availability', 'lunch', 'allergies' );

	public static function get_lifter( $id ) {
		global $wpdb;
		$t = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['lifters']} WHERE id = %d", $id ) );
	}

	public static function get_official( $id ) {
		global $wpdb;
		$t = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['officials']} WHERE id = %d", $id ) );
	}

	/**
	 * Skapar en anmälan åt en förening som arrangören lägger in själv (utan konto).
	 */
	public static function create_admin_entry( $competition_id, $club ) {
		global $wpdb;
		$t   = OWLM_Install::tables();
		$now = current_time( 'mysql' );
		$wpdb->insert(
			$t['entries'],
			array(
				'competition_id' => $competition_id,
				'user_id'        => 0,
				'club'           => $club,
				'contact_name'   => '',
				'contact_phone'  => '',
				'team_types'     => '',
				'note'           => 'Inlagd av arrangören',
				'paid_slots'     => 0,
				'created_at'     => $now,
				'updated_at'     => $now,
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Sparar en lyftare. Utan id läggs en ny till sist på anmälan.
	 *
	 * @return int Lyftarens id.
	 */
	public static function save_lifter_row( $entry_id, $competition_id, array $data, $id = 0 ) {
		if ( array_key_exists( 'club', $data ) && '' === trim( (string) $data['club'] ) ) {
			$entry = self::get_entry_by_id( $entry_id );
			if ( $entry && '' !== (string) $entry->club ) {
				$data['club']     = $entry->club;
				$data['district'] = ( $data['district'] ?? '' ) ? $data['district'] : (string) ( $entry->district ?? '' );
			}
		}
		return self::save_row( 'lifters', self::LIFTER_FIELDS, $entry_id, $competition_id, $data, $id );
	}

	public static function save_official_row( $entry_id, $competition_id, array $data, $id = 0 ) {
		return self::save_row( 'officials', self::OFFICIAL_FIELDS, $entry_id, $competition_id, $data, $id );
	}

	private static function save_row( $table_key, array $fields, $entry_id, $competition_id, array $data, $id ) {
		global $wpdb;
		$t     = OWLM_Install::tables();
		$table = $t[ $table_key ];
		$row   = array_intersect_key( $data, array_flip( $fields ) );
		$now   = current_time( 'mysql' );

		$row['entry_id']   = (int) $entry_id;
		$row['updated_at'] = $now;
		if ( $id ) {
			$wpdb->update( $table, $row, array( 'id' => (int) $id ) );
			return (int) $id;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row['sort_order']     = 1 + (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(sort_order) FROM {$table} WHERE entry_id = %d", $entry_id ) );
		$row['competition_id'] = (int) $competition_id;
		$row['created_at']     = $now;
		$wpdb->insert( $table, $row );
		return (int) $wpdb->insert_id;
	}

	public static function delete_lifter( $id ) {
		global $wpdb;
		$wpdb->delete( OWLM_Install::tables()['lifters'], array( 'id' => (int) $id ) );
	}

	public static function delete_official( $id ) {
		global $wpdb;
		$wpdb->delete( OWLM_Install::tables()['officials'], array( 'id' => (int) $id ) );
	}

	/**
	 * Nyckel för att känna igen samma lyftare i olika anmälningar: licensnummer,
	 * annars namn och födelseår.
	 */
	public static function person_key( $license, $first, $last, $birth ) {
		$license = OWLM_Licenses::normalize( (string) $license );
		if ( '' !== $license ) {
			return 'lic:' . $license;
		}
		$name = OWLM_Data::fold( $first . ' ' . $last );
		return '' !== $name ? 'namn:' . $name . ':' . substr( (string) $birth, 0, 4 ) : '';
	}

	/**
	 * Lyftare och domare som redan finns i en annan anmälan till samma tävling.
	 *
	 * @param array    $lifters       Lyftarna som ska sparas (rensade).
	 * @param array    $officials     Domarna som ska sparas (rensade).
	 * @param object[] $old_lifters   Alla lyftare i tävlingen.
	 * @param object[] $old_officials Alla domare i tävlingen.
	 * @param object[] $entries       Alla anmälningar i tävlingen.
	 * @param int      $own_entry     Anmälan som sparas, räknas inte som dubblett.
	 * @return string[] Felmeddelanden.
	 */
	public static function duplicate_errors( array $lifters, array $officials, array $old_lifters, array $old_officials, array $entries, $own_entry ) {
		$by_id = array();
		foreach ( $entries as $e ) {
			$by_id[ (int) $e->id ] = $e;
		}
		$who = static function ( $entry_id ) use ( $by_id ) {
			$e = $by_id[ (int) $entry_id ] ?? null;
			if ( ! $e ) {
				return 'en annan förening';
			}
			$name = trim( (string) $e->contact_name );
			return $e->club . ( '' !== $name ? ' (anmäld av ' . $name . ')' : '' );
		};
		$persons = array();
		$judges  = array();
		foreach ( $old_lifters as $l ) {
			if ( (int) $l->entry_id === (int) $own_entry ) {
				continue;
			}
			$k = self::person_key( $l->license, $l->first_name, $l->last_name, $l->birth_date );
			if ( '' !== $k ) {
				$persons[ $k ] = (int) $l->entry_id;
			}
			$d = OWLM_Judges::digits( $l->judge_nr ?? '' );
			if ( '' !== $d ) {
				$judges[ $d ] = (int) $l->entry_id;
			}
		}
		foreach ( $old_officials as $o ) {
			$d = OWLM_Judges::digits( $o->judge_nr );
			if ( '' !== $d && (int) $o->entry_id !== (int) $own_entry ) {
				$judges[ $d ] = (int) $o->entry_id;
			}
		}
		$errors = array();
		$msg    = '%s är redan anmäld till tävlingen av %s. Ta bort %s ur listan, eller kontakta arrangören om det är fel.';
		foreach ( $lifters as $l ) {
			$k    = self::person_key( $l['license'], $l['first_name'], $l['last_name'], $l['birth_date'] );
			$name = trim( $l['first_name'] . ' ' . $l['last_name'] );
			if ( '' !== $k && isset( $persons[ $k ] ) ) {
				$errors[] = sprintf( $msg, $name, $who( $persons[ $k ] ), 'lyftaren' );
				continue;
			}
			$d = OWLM_Judges::digits( $l['judge_nr'] ?? '' );
			if ( '' !== $d && isset( $judges[ $d ] ) ) {
				$errors[] = sprintf( '%s är redan anmäld som domare av %s. Ta bort domarnumret, eller kontakta arrangören om det är fel.', $name, $who( $judges[ $d ] ) );
			}
		}
		foreach ( $officials as $o ) {
			$d = OWLM_Judges::digits( $o['judge_nr'] ?? '' );
			if ( '' !== $d && isset( $judges[ $d ] ) ) {
				$errors[] = sprintf( $msg, trim( $o['first_name'] . ' ' . $o['last_name'] ), $who( $judges[ $d ] ), 'domaren' );
			}
		}
		return $errors;
	}

	/**
	 * Tar bort en hel anmälan med lyftare och domare. Betalningar i WooCommerce rörs inte.
	 *
	 * @return array array( lyftare, domare ) som togs bort, eller tom array om anmälan saknas.
	 */
	public static function delete_entry( $entry_id ) {
		global $wpdb;
		$t     = OWLM_Install::tables();
		$entry = self::get_entry_by_id( $entry_id );
		if ( ! $entry ) {
			return array();
		}
		$lifters   = (int) $wpdb->delete( $t['lifters'], array( 'entry_id' => (int) $entry_id ) );
		$officials = (int) $wpdb->delete( $t['officials'], array( 'entry_id' => (int) $entry_id ) );
		$wpdb->delete( $t['entries'], array( 'id' => (int) $entry_id ) );
		do_action( 'owlm_entry_deleted', $entry );
		return array( $lifters, $officials );
	}

	/**
	 * Letar upp lyftaren i licenslistan: först på licensnummer, sedan på namn och födelsedatum.
	 */
	public static function license_match( $lifter ) {
		$found = $lifter->license ? OWLM_Licenses::find( $lifter->license ) : null;
		if ( $found || ! $lifter->birth_date || ! $lifter->last_name ) {
			return $found;
		}
		global $wpdb;
		$t    = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['licenses']} WHERE birth_date = %s", $lifter->birth_date ) );
		foreach ( (array) $rows as $r ) {
			if ( OWLM_Data::fold( $r->last_name ) === OWLM_Data::fold( $lifter->last_name )
				&& OWLM_Data::fold( $r->first_name ) === OWLM_Data::fold( $lifter->first_name ) ) {
				return $r;
			}
		}
		return null;
	}

	/**
	 * Fyller i lyftaren från licenslistan och sätter Licens OK.
	 *
	 * @return bool Om lyftaren hittades.
	 */
	public static function apply_license( $lifter_id ) {
		$l     = self::get_lifter( $lifter_id );
		$found = $l ? self::license_match( $l ) : null;
		if ( ! $found ) {
			return false;
		}
		$data = array(
			'license'        => $found->license,
			'license_status' => self::LICENSE_OK,
			'first_name'     => OWLM_Data::nice_name( $found->first_name ),
			'last_name'      => OWLM_Data::nice_name( $found->last_name ),
		);
		if ( $found->birth_date ) {
			$data['birth_date'] = $found->birth_date;
		}
		if ( in_array( $found->gender, array( 'M', 'F' ), true ) ) {
			$data['gender'] = $found->gender;
		}
		if ( $found->club ) {
			$data['club'] = OWLM_Data::nice_name( OWLM_Data::canonical_club( $found->club ) );
		}
		if ( ! empty( $found->district ) ) {
			$data['district'] = OWLM_Data::district_name( $found->district );
		}
		self::save_lifter_row( $l->entry_id, $l->competition_id, $data, $l->id );
		return true;
	}

	/**
	 * Kontrollerar alla lyftare utan Licens OK mot licenslistan.
	 *
	 * @return array{0:int,1:int} Antal som blev klara och antal som fortfarande saknas.
	 */
	public static function check_all_licenses( $competition_id ) {
		$done = 0;
		$left = 0;
		foreach ( self::lifters_for_competition( $competition_id ) as $l ) {
			if ( self::LICENSE_OK === $l->license_status ) {
				continue;
			}
			if ( self::apply_license( $l->id ) ) {
				++$done;
			} else {
				++$left;
			}
		}
		return array( $done, $left );
	}

	public static function entry_total( $lifter ) {
		return (int) $lifter->snatch_decl + (int) $lifter->cj_decl;
	}

	/**
	 * Gör om "havlundskan", "@havlundskan" eller en profillänk till "@havlundskan".
	 */
	public static function instagram( $value ) {
		$value = trim( (string) $value );
		if ( preg_match( '#instagram\.com/([A-Za-z0-9._]+)#i', $value, $m ) ) {
			$value = $m[1];
		}
		$value = preg_replace( '/[^A-Za-z0-9._]/', '', ltrim( $value, '@' ) );
		return '' === $value ? '' : '@' . mb_substr( $value, 0, 30 );
	}

	private static function kg( $value ) {
		$value = (int) $value;
		return ( $value > 0 && $value < 500 ) ? $value : null;
	}
}
