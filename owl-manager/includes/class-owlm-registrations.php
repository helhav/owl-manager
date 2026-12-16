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
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['lifters']} WHERE entry_id = %d ORDER BY sort_order ASC, id ASC", $entry_id ) );
	}

	public static function lifters_for_competition( $competition_id ) {
		global $wpdb;
		$t = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['lifters']} WHERE competition_id = %d ORDER BY club ASC, last_name ASC, first_name ASC", $competition_id ) );
	}

	public static function count_lifters( $competition_id ) {
		global $wpdb;
		$t = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['lifters']} WHERE competition_id = %d", $competition_id ) );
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
		$wpdb->query( $wpdb->prepare( "UPDATE {$t['entries']} SET paid_slots = paid_slots + %d, updated_at = %s WHERE id = %d", $qty, current_time( 'mysql' ), $entry_id ) );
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
			$clean[] = array(
				'id'           => absint( $r['id'] ?? 0 ),
				'judge_nr'     => $found ? $found->judge_nr : $nr,
				'verified'     => $found ? 1 : 0,
				'first_name'   => $first,
				'last_name'    => $last,
				'level'        => $found ? $found->level : '',
				'email'        => sanitize_email( $r['email'] ?? '' ),
				'phone'        => sanitize_text_field( $r['phone'] ?? '' ),
				'availability' => sanitize_text_field( $r['availability'] ?? '' ),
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
		$wpdb->query( $wpdb->prepare( "UPDATE {$t['entries']} SET judge_discounts_used = judge_discounts_used + %d WHERE id = %d", $qty, $entry_id ) );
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
