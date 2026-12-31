<?php
/**
 * Körschema: grupper med tider, klovare per förening och domarschema.
 *
 * Planeringsfunktionerna (plan_*) är rena och arbetar på vanliga arrayer så att de kan testas
 * utan WordPress. Resten läser och skriver databasen.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Schedule {

	const META = '_owlm_schedule';

	/**
	 * Funktionärsroller. Nyckel => array( svensk etikett, rubrik i OWLCMS gruppblad ).
	 * Rubrikerna är exakt de som OWLCMS 68 skriver i sin egen registreringsfil.
	 */
	public static function roles() {
		return apply_filters(
			'owlm_roles',
			array(
				'ref2'        => array( 'Huvuddomare', 'Referee 2' ),
				'ref1'        => array( 'Sidodomare 1', 'Referee 1' ),
				'ref3'        => array( 'Sidodomare 2', 'Referee 3' ),
				'marshal'     => array( 'CM 1', 'Marshal' ),
				'marshal2'    => array( 'CM 2', 'Marshal 2' ),
				'announcer'   => array( 'Speaker', 'Announcer' ),
				'timekeeper'  => array( 'Tidtagare', 'Timekeeper' ),
				'tc1'         => array( 'Teknisk kontrollant', 'Technical Controller' ),
				'tc2'         => array( 'Teknisk kontrollant 2', 'Technical Controller 2' ),
				'weighin1'    => array( 'Invägning 1', 'Weigh-In 1' ),
				'weighin2'    => array( 'Invägning 2', 'Weigh-In 2' ),
				'jury1'       => array( 'Jury 1', 'Jury 1' ),
				'jury2'       => array( 'Jury 2', 'Jury 2' ),
				'jury3'       => array( 'Jury 3', 'Jury 3' ),
				'reserve'     => array( 'Reservdomare', 'Reserve' ),
				'doctor'      => array( 'Läkare', 'Doctor' ),
				'director'    => array( 'Tävlingsledare', 'Competition Director' ),
			)
		);
	}

	/** Kolumnordningen i OWLCMS gruppblad (Sessions). */
	const OWLCMS_SESSION_HEADERS = array(
		'Session', 'Platform', 'Description', 'Weigh-in Time', 'Start Time',
		'Weigh-In 1', 'Weigh-In 2', 'Announcer', 'Marshal', 'Marshal 2', 'Timekeeper',
		'Technical Controller', 'Technical Controller 2', 'Technical Controller 3',
		'Referee 1', 'Referee 2', 'Referee 3', 'Jury 1', 'Jury 2', 'Jury 3', 'Jury 4', 'Jury 5',
		'Reserve', 'Masters', 'Reserve Jury', 'Doctor', 'Competition Director',
	);

	public static function default_settings() {
		return array(
			'group_size'         => 10,
			'first_start'        => '',
			'minutes_per_lifter' => 9,
			'parade_before'      => 10,
			'weighin_length'     => 60,
			'weighin_before'     => 120,
			'platform'           => 'A',
			'order'              => 'alternate',
			'loaders_per_group'  => 4,
			'loaders_per_club'   => 2,
			'roles'              => array( 'ref2', 'ref1', 'ref3', 'marshal', 'marshal2', 'announcer', 'tc1', 'weighin1', 'weighin2' ),
			'midday'             => '12:00',
			'rest_adjacent'      => 1,
			'published'          => 0,
		);
	}

	/** När en domare kan döma. Hela dagen är förvalt. */
	public static function slots() {
		return array(
			'day' => 'Hela dagen',
			'am'  => 'Bara förmiddag',
			'pm'  => 'Bara eftermiddag',
		);
	}

	public static function clean_slot( $slot ) {
		return array_key_exists( (string) $slot, self::slots() ) ? (string) $slot : 'day';
	}

	/**
	 * Grupper en person inte kan döma: sin egen grupp, gruppen närmast före (om rest_adjacent)
	 * och grupper utanför den tid personen angett. Gruppen direkt efter den egna går bra.
	 *
	 * @param array  $p        Personen: lifts_in, slot.
	 * @param array  $sessions Grupper i ordning: array( 'id', 'start_at' ).
	 * @param bool   $adjacent Skydda grupperna runt den egna.
	 * @param string $midday   Gräns mellan förmiddag och eftermiddag, HH:MM.
	 * @return array<int,string> grupp-id => orsak.
	 */
	public static function blocked_sessions( array $p, array $sessions, $adjacent, $midday ) {
		$out   = array();
		$ids   = array_values( array_map( static fn( $x ) => (int) $x['id'], $sessions ) );
		$lifts = array_map( 'intval', (array) ( $p['lifts_in'] ?? array() ) );
		foreach ( $ids as $i => $sid ) {
			if ( in_array( $sid, $lifts, true ) ) {
				$out[ $sid ] = 'lyfter i gruppen';
				continue;
			}
			if ( $adjacent && isset( $ids[ $i + 1 ] ) && in_array( $ids[ $i + 1 ], $lifts, true ) ) {
				$out[ $sid ] = 'lyfter i gruppen efter';
			}
		}
		$slot = $p['slot'] ?? 'day';
		if ( 'day' !== $slot ) {
			foreach ( $sessions as $x ) {
				$time = self::time_of( (string) ( $x['start_at'] ?? '' ) );
				if ( '' === $time || isset( $out[ (int) $x['id'] ] ) ) {
					continue;
				}
				$morning = $time < $midday;
				if ( ( 'am' === $slot && ! $morning ) || ( 'pm' === $slot && $morning ) ) {
					$out[ (int) $x['id'] ] = 'am' === $slot ? 'kan bara på förmiddagen' : 'kan bara på eftermiddagen';
				}
			}
		}
		return $out;
	}

	public static function orders() {
		return array(
			'alternate'   => 'Varannan dam- och herrgrupp (F1, M1, F2 ...)',
			'women_first' => 'Alla damgrupper först',
			'men_first'   => 'Alla herrgrupper först',
		);
	}

	public static function settings( $competition_id ) {
		$saved = get_post_meta( $competition_id, self::META, true );
		return self::upgrade_settings( is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Sparade inställningar från före 0.33.0 hade en paus som lades på utöver minuterna per
	 * lyftare. Nu ingår paus och defilering i minuterna, så den gamla pausen tas bort.
	 */
	public static function upgrade_settings( array $saved ) {
		unset( $saved['pause'] );
		return array_merge( self::default_settings(), $saved );
	}

	public static function sanitize_settings( array $in, array $c = array() ) {
		$d   = self::default_settings();
		$out = array(
			'group_size'         => max( 1, min( 40, (int) ( $in['group_size'] ?? $d['group_size'] ) ) ),
			'first_start'        => self::clean_datetime( $in['first_start'] ?? '' ),
			'minutes_per_lifter' => max( 1, min( 60, (int) ( $in['minutes_per_lifter'] ?? $d['minutes_per_lifter'] ) ) ),
			'parade_before'      => max( 0, min( 60, (int) ( $in['parade_before'] ?? $d['parade_before'] ) ) ),
			'weighin_length'     => max( 0, min( 240, (int) ( $in['weighin_length'] ?? $d['weighin_length'] ) ) ),
			'weighin_before'     => max( 0, min( 480, (int) ( $in['weighin_before'] ?? $d['weighin_before'] ) ) ),
			'platform'           => mb_substr( sanitize_text_field( $in['platform'] ?? $d['platform'] ), 0, 20 ),
			'order'              => array_key_exists( $in['order'] ?? '', self::orders() ) ? $in['order'] : $d['order'],
			'loaders_per_group'  => max( 0, min( 20, (int) ( $in['loaders_per_group'] ?? $d['loaders_per_group'] ) ) ),
			'loaders_per_club'   => max( 1, min( 20, (int) ( $in['loaders_per_club'] ?? $d['loaders_per_club'] ) ) ),
			'roles'              => array_values( array_intersect( array_keys( self::roles() ), (array) ( $in['roles'] ?? array() ) ) ),
			'midday'             => preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) ( $in['midday'] ?? '' ) ) ? $in['midday'] : $d['midday'],
			'rest_adjacent'      => array_key_exists( 'midday', $in ) ? ( empty( $in['rest_adjacent'] ) ? 0 : 1 ) : (int) ( $in['rest_adjacent'] ?? $d['rest_adjacent'] ),
			'published'          => empty( $in['published'] ) ? 0 : 1,
		);
		if ( '' === $out['platform'] ) {
			$out['platform'] = $d['platform'];
		}
		return $out;
	}

	public static function clean_datetime( $value ) {
		$value = str_replace( 'T', ' ', trim( (string) $value ) );
		if ( preg_match( '/^(\d{4}-\d{2}-\d{2}) (\d{1,2}):(\d{2})/', $value, $m ) ) {
			return sprintf( '%s %02d:%s', $m[1], $m[2], $m[3] );
		}
		return '';
	}

	/* ------------------------------------------------------------------
	 * Planering (rena funktioner).
	 * ------------------------------------------------------------------ */

	/**
	 * Delar in lyftare i grupper per kön efter anmäld total, lägst först.
	 *
	 * @param array $lifters Varje lyftare: array( 'id', 'gender', 'total' ).
	 * @param array $s       Inställningar (group_size, order).
	 * @return array Grupper i startordning: array( 'name', 'gender', 'lifter_ids' ).
	 */
	public static function plan_groups( array $lifters, array $s ) {
		$size     = max( 1, (int) $s['group_size'] );
		$by_sex   = array( 'F' => array(), 'M' => array() );
		foreach ( $lifters as $l ) {
			$g              = 'F' === strtoupper( (string) $l['gender'] ) ? 'F' : 'M';
			$by_sex[ $g ][] = $l;
		}
		$groups = array( 'F' => array(), 'M' => array() );
		foreach ( $by_sex as $g => $list ) {
			if ( ! $list ) {
				continue;
			}
			usort(
				$list,
				static function ( $a, $b ) {
					return array( (int) $a['total'], (int) $a['id'] ) <=> array( (int) $b['total'], (int) $b['id'] );
				}
			);
			// Jämnt stora grupper: 23 lyftare med max 10 blir 8 + 8 + 7, inte 10 + 10 + 3.
			$count = (int) ceil( count( $list ) / $size );
			$base  = intdiv( count( $list ), $count );
			$extra = count( $list ) % $count;
			$pos   = 0;
			for ( $i = 0; $i < $count; $i++ ) {
				// De större grupperna läggs sist, där de starkaste lyftarna finns.
				$n                = $base + ( $i >= $count - $extra ? 1 : 0 );
				$groups[ $g ][]   = array(
					'name'       => $g . ( $i + 1 ),
					'gender'     => $g,
					'lifter_ids' => array_map( 'intval', array_column( array_slice( $list, $pos, $n ), 'id' ) ),
				);
				$pos += $n;
			}
		}

		$order = $s['order'] ?? 'alternate';
		if ( 'women_first' === $order ) {
			return array_merge( $groups['F'], $groups['M'] );
		}
		if ( 'men_first' === $order ) {
			return array_merge( $groups['M'], $groups['F'] );
		}
		$out = array();
		$max = max( count( $groups['F'] ), count( $groups['M'] ) );
		for ( $i = 0; $i < $max; $i++ ) {
			foreach ( array( 'F', 'M' ) as $g ) {
				if ( isset( $groups[ $g ][ $i ] ) ) {
					$out[] = $groups[ $g ][ $i ];
				}
			}
		}
		return $out;
	}

	/**
	 * Räknar fram cirka-tider. first_start är första gruppens defilering, tävlingen startar
	 * parade_before minuter senare. Från en grupps start till nästa grupps start går antal
	 * lyftare × minutes_per_lifter, där paus och defilering ingår. Nästa defilering kommer
	 * alltså direkt när gruppen före är klar. Starttider avrundas uppåt till närmaste 5 minuter.
	 *
	 * @param array $counts Antal lyftare per grupp, i startordning.
	 * @return array Per grupp: array( 'start_at', 'weighin_at', 'parade_at' ), alla 'Y-m-d H:i'.
	 */
	public static function plan_times( array $counts, array $s ) {
		$first = self::clean_datetime( $s['first_start'] ?? '' );
		if ( '' === $first ) {
			return array_fill( 0, count( $counts ), array( 'start_at' => '', 'weighin_at' => '', 'parade_at' => '' ) );
		}
		$tz     = new DateTimeZone( 'UTC' );
		$parade = max( 0, (int) ( $s['parade_before'] ?? 10 ) );
		$t      = ( new DateTimeImmutable( $first, $tz ) )->modify( '+' . $parade . ' minutes' );
		$out    = array();
		foreach ( array_values( $counts ) as $n ) {
			$out[] = array(
				'start_at'   => $t->format( 'Y-m-d H:i' ),
				'weighin_at' => $t->modify( '-' . (int) $s['weighin_before'] . ' minutes' )->format( 'Y-m-d H:i' ),
				'parade_at'  => $t->modify( '-' . $parade . ' minutes' )->format( 'Y-m-d H:i' ),
			);
			$t    = $t->modify( '+' . ( max( 1, (int) $n ) * (int) $s['minutes_per_lifter'] ) . ' minutes' );
			$rest = ( 5 - ( (int) $t->format( 'i' ) % 5 ) ) % 5;
			$t    = $t->modify( '+' . $rest . ' minutes' );
		}
		return $out;
	}

	/**
	 * Defileringen för en grupp: parade_before minuter före tävlingsstarten.
	 *
	 * @return string 'Y-m-d H:i' eller tom sträng.
	 */
	public static function parade_at( $start_at, array $s ) {
		$start = self::clean_datetime( $start_at );
		if ( '' === $start ) {
			return '';
		}
		$t = new DateTimeImmutable( $start, new DateTimeZone( 'UTC' ) );
		return $t->modify( '-' . max( 0, (int) ( $s['parade_before'] ?? 10 ) ) . ' minutes' )->format( 'Y-m-d H:i' );
	}

	/**
	 * Fördelar klovare. Helst klovar en förening efter att den har tävlat klart, annars med
	 * minst en grupp emellan före sin första grupp. Gruppen direkt före den egna tas bara om
	 * inget annat finns, och den egna gruppen allra sist. Passen sprids jämnt, och bland
	 * föreningar som klovar före sin egen tävling går de som har flest lyftare senare först.
	 * Det betyder att föreningar med många i sista gruppen klovar i början.
	 *
	 * @param array $sessions Varje grupp i startordning: array( 'id', 'lifters' => förening => antal ).
	 *                        Äldre form: 'clubs' => föreningar med lyftare i gruppen.
	 * @param array $clubs    Alla föreningar som är anmälda.
	 * @return array session_id => array( förening => antal ).
	 */
	public static function plan_loaders( array $sessions, array $clubs, $per_group, $per_club ) {
		$per_group = max( 0, (int) $per_group );
		$per_club  = max( 1, (int) $per_club );
		$clubs     = array_values( array_unique( array_filter( array_map( 'strval', $clubs ) ) ) );
		$sessions  = array_values( $sessions );
		$in        = array();
		foreach ( $sessions as $i => $session ) {
			$counts = $session['lifters'] ?? array_fill_keys( array_map( 'strval', $session['clubs'] ?? array() ), 1 );
			foreach ( $counts as $club => $n ) {
				if ( (int) $n > 0 ) {
					$in[ (string) $club ][ $i ] = (int) $n;
					if ( ! in_array( (string) $club, $clubs, true ) ) {
						$clubs[] = (string) $club;
					}
				}
			}
		}
		$load  = array_fill_keys( $clubs, 0 );
		$out   = array();
		$count = count( $clubs );
		foreach ( $sessions as $i => $session ) {
			$out[ $session['id'] ] = array();
			if ( 0 === $per_group || ! $clubs ) {
				continue;
			}
			$key = array();
			foreach ( $clubs as $pos => $club ) {
				$mine  = $in[ $club ] ?? array();
				$last  = $mine ? max( array_keys( $mine ) ) : null;
				$later = 0;
				foreach ( $mine as $j => $n ) {
					if ( $j > $i ) {
						$later += $n * $j;
					}
				}
				if ( isset( $mine[ $i ] ) ) {
					$hard = 2; // Lyfter i gruppen.
				} elseif ( isset( $mine[ $i + 1 ] ) ) {
					$hard = 1; // Lyfter i gruppen direkt efter.
				} else {
					$hard = 0;
				}
				// Efter egen tävling (eller inga lyftare) är bäst, före med en grupp emellan näst bäst.
				$soft          = ( null === $last || $i > $last ) ? 0 : 1;
				$key[ $club ]  = array( $hard, $load[ $club ], $soft, -$later, ( $pos - $i + $count * count( $sessions ) ) % $count );
			}
			$candidates = $clubs;
			usort( $candidates, static fn( $a, $b ) => $key[ $a ] <=> $key[ $b ] );
			$left = $per_group;
			foreach ( $candidates as $club ) {
				if ( $left <= 0 ) {
					break;
				}
				$n                              = min( $per_club, $left );
				$out[ $session['id'] ][ $club ] = $n;
				$load[ $club ]                 += $n;
				$left                          -= $n;
			}
		}
		return $out;
	}

	/**
	 * Fyller tomma roller i domarschemat. Ingen dömer en grupp där hen själv lyfter,
	 * ingen har två roller vid flaket i samma grupp och passen sprids jämnt. Huvuddomare tas
	 * från den högsta domarkategorin.
	 *
	 * @param array $sessions Varje grupp: array( 'id', 'weighin_at', 'officials' => roll => namn ).
	 * @param array $pool     Varje person: array( 'label', 'rank', 'lifts_in' => grupp-id:n ).
	 * @param array $roles    Rollnycklar att fylla, i ordning.
	 * @param array $windows  Tider per grupp från windows(). Med dem får ingen två pass som
	 *                        överlappar i tid, och en domare som tävlar får inget pass medan
	 *                        hen själv vägs in eller lyfter. Går det inte lämnas rollen tom.
	 * @return array session_id => roll => namn.
	 */
	public static function plan_officials( array $sessions, array $pool, array $roles, array $windows = array() ) {
		$busy = self::busy_times( $sessions, $pool, $windows );
		$load = array();
		foreach ( $pool as $p ) {
			$load[ $p['label'] ] = 0;
		}
		foreach ( $sessions as $s ) {
			foreach ( (array) ( $s['officials'] ?? array() ) as $name ) {
				if ( isset( $load[ $name ] ) ) {
					++$load[ $name ];
				}
			}
		}

		$weighin_roles = array( 'weighin1', 'weighin2' );
		$by_weighin    = array();
		$out           = array();
		foreach ( $sessions as $s ) {
			$sid       = $s['id'];
			$assigned  = array_filter( (array) ( $s['officials'] ?? array() ), 'strlen' );
			$weigh_key = (string) ( $s['weighin_at'] ?? '' );

			foreach ( $roles as $role ) {
				if ( ! empty( $assigned[ $role ] ) ) {
					continue;
				}
				// Invägningen sker före gruppen, så invägningsdomaren kan också döma gruppen.
				// Ingen kan däremot ha två roller vid tävlingsflaket eller två roller i invägningen.
				$is_weighin = in_array( $role, $weighin_roles, true );
				$taken      = array();
				foreach ( $assigned as $r => $n ) {
					if ( in_array( $r, $weighin_roles, true ) === $is_weighin ) {
						$taken[] = $n;
					}
				}
				// Grupper med samma invägningstid vägs in tillsammans, av samma personer.
				$slot = self::role_slot( $role, $sid, $windows );
				if ( $is_weighin && '' !== $weigh_key && ! empty( $by_weighin[ $weigh_key ][ $role ] ) ) {
					$name = $by_weighin[ $weigh_key ][ $role ];
					if ( ! in_array( $name, $taken, true ) && null === self::clash( $busy[ $name ] ?? array(), $slot ) ) {
						$assigned[ $role ] = $name;
						if ( $slot ) {
							$busy[ $name ][] = $slot;
						}
						continue;
					}
				}
				$best = null;
				foreach ( $pool as $p ) {
					$blocked = isset( $p['blocked'] ) ? array_keys( (array) $p['blocked'] ) : (array) $p['lifts_in'];
					if ( in_array( $sid, array_map( 'intval', $blocked ), true ) || in_array( $p['label'], $taken, true ) ) {
						continue;
					}
					if ( null !== self::clash( $busy[ $p['label'] ] ?? array(), $slot ) ) {
						continue;
					}
					$key = 'ref2' === $role
						? array( -(int) $p['rank'], $load[ $p['label'] ], $p['label'] )
						: array( $load[ $p['label'] ], (int) $p['rank'], $p['label'] );
					if ( null === $best || $key < $best[0] ) {
						$best = array( $key, $p['label'] );
					}
				}
				if ( null === $best ) {
					continue;
				}
				$assigned[ $role ] = $best[1];
				++$load[ $best[1] ];
				if ( $slot ) {
					$busy[ $best[1] ][] = $slot;
				}
			}
			foreach ( $weighin_roles as $wr ) {
				if ( ! empty( $assigned[ $wr ] ) && '' !== $weigh_key ) {
					$by_weighin[ $weigh_key ][ $wr ] = $by_weighin[ $weigh_key ][ $wr ] ?? $assigned[ $wr ];
				}
			}
			$out[ $sid ] = $assigned;
		}
		return $out;
	}

	/**
	 * Tider per grupp: invägningen (weighin_length minuter från invägningstiden) och själva
	 * gruppen från defileringen till cirka när den är klar (nästa grupps defilering).
	 *
	 * @param array $sessions Grupper: array( 'id', 'weighin_at', 'start_at' ).
	 * @param array $counts   session_id => antal lyftare.
	 * @return array session_id => array( 'weighin' => array( från, till ), 'group' => array( från, till ) ).
	 */
	public static function windows( array $sessions, array $counts, array $s ) {
		$tz  = new DateTimeZone( 'UTC' );
		$out = array();
		foreach ( $sessions as $x ) {
			$x   = (array) $x;
			$sid = (int) $x['id'];
			$w   = array();
			$wi  = self::clean_datetime( (string) ( $x['weighin_at'] ?? '' ) );
			if ( '' !== $wi && (int) ( $s['weighin_length'] ?? 60 ) > 0 ) {
				$w['weighin'] = array( $wi, ( new DateTimeImmutable( $wi, $tz ) )->modify( '+' . (int) ( $s['weighin_length'] ?? 60 ) . ' minutes' )->format( 'Y-m-d H:i' ) );
			}
			$st = self::clean_datetime( (string) ( $x['start_at'] ?? '' ) );
			if ( '' !== $st ) {
				$t   = new DateTimeImmutable( $st, $tz );
				$par = max( 0, (int) ( $s['parade_before'] ?? 10 ) );
				$len = max( 1, (int) ( $counts[ $sid ] ?? 0 ) ) * max( 1, (int) ( $s['minutes_per_lifter'] ?? 9 ) ) - $par;
				$w['group'] = array( $t->modify( '-' . $par . ' minutes' )->format( 'Y-m-d H:i' ), $t->modify( '+' . max( 5, $len ) . ' minutes' )->format( 'Y-m-d H:i' ) );
			}
			$out[ $sid ] = $w;
		}
		return $out;
	}

	/**
	 * Tiden en roll tar: invägningsroller under invägningen, övriga under gruppen.
	 *
	 * @return array|null array( från, till, vad, delas, grupp ) eller null utan tider.
	 */
	public static function role_slot( $role, $sid, array $windows ) {
		$weighin = in_array( $role, array( 'weighin1', 'weighin2' ), true );
		$w       = $windows[ (int) $sid ][ $weighin ? 'weighin' : 'group' ] ?? null;
		if ( ! $w ) {
			return null;
		}
		// Grupper med samma invägningstid vägs in tillsammans, så samma invägningspass får delas.
		return array( $w[0], $w[1], $sid, $weighin ? 'w' . $w[0] : '', (int) $sid );
	}

	/**
	 * Allt en person redan är upptagen med: ifyllda pass och, för den som tävlar, egen
	 * invägning och egen grupp.
	 *
	 * @return array label => lista av array( från, till, vad, delas ).
	 */
	public static function busy_times( array $sessions, array $pool, array $windows ) {
		$busy = array();
		if ( ! $windows ) {
			return $busy;
		}
		foreach ( $pool as $p ) {
			foreach ( (array) ( $p['lifts_in'] ?? array() ) as $sid ) {
				foreach ( array( 'weighin' => 'vägs in', 'group' => 'lyfter' ) as $k => $what ) {
					if ( isset( $windows[ (int) $sid ][ $k ] ) ) {
						$busy[ $p['label'] ][] = array( $windows[ (int) $sid ][ $k ][0], $windows[ (int) $sid ][ $k ][1], 'own:' . $what . ':' . (int) $sid, '', (int) $sid );
					}
				}
			}
		}
		foreach ( $sessions as $x ) {
			$x = (array) $x;
			foreach ( (array) ( $x['officials'] ?? array() ) as $role => $name ) {
				$slot = '' !== (string) $name ? self::role_slot( $role, (int) $x['id'], $windows ) : null;
				if ( $slot ) {
					$slot[2]         = $role . ':' . (int) $x['id'];
					$busy[ $name ][] = $slot;
				}
			}
		}
		return $busy;
	}

	/**
	 * Första pass som krockar med $slot, eller null.
	 */
	public static function clash( array $busy, $slot ) {
		if ( ! $slot ) {
			return null;
		}
		foreach ( $busy as $b ) {
			// Samma gemensamma invägning i en annan grupp är samma pass.
			if ( '' !== $slot[3] && $b[3] === $slot[3] && $b[4] !== $slot[4] ) {
				continue;
			}
			if ( $b[0] < $slot[1] && $slot[0] < $b[1] ) {
				return $b;
			}
		}
		return null;
	}

	/**
	 * Krockar i ifyllda domarscheman, för varningar.
	 *
	 * @return array Lista av array( 'sid', 'role', 'name', 'with' ) där with beskriver det andra passet.
	 */
	public static function find_clashes( array $sessions, array $pool, array $windows ) {
		$out  = array();
		$busy = self::busy_times( $sessions, $pool, $windows );
		foreach ( $sessions as $x ) {
			$x = (array) $x;
			foreach ( (array) ( $x['officials'] ?? array() ) as $role => $name ) {
				$slot = '' !== (string) $name ? self::role_slot( $role, (int) $x['id'], $windows ) : null;
				if ( ! $slot ) {
					continue;
				}
				$self   = $role . ':' . (int) $x['id'];
				$others = array_values( array_filter( $busy[ $name ] ?? array(), static fn( $b ) => $b[2] !== $self ) );
				$b      = self::clash( $others, $slot );
				if ( $b ) {
					$out[] = array( 'sid' => (int) $x['id'], 'role' => $role, 'name' => $name, 'with' => $b[2] );
				}
			}
		}
		return $out;
	}

	/**
	 * Domarkategori som tal, högre är bättre: K1 > K2 > F > D.
	 */
	public static function rank( $judge_nr, $level = '' ) {
		$text = mb_strtoupper( (string) $judge_nr . ' ' . (string) $level );
		if ( preg_match( '/\bK1\b|KAT(EGORI)?\.? ?1|INTERNATIONELL KAT\. 1/u', $text ) ) {
			return 4;
		}
		if ( preg_match( '/\bK2\b|KAT(EGORI)?\.? ?2|INTERNATIONELL KAT\. 2/u', $text ) ) {
			return 3;
		}
		if ( preg_match( '/(^|\s)F-|FÖRBUND/u', $text ) ) {
			return 2;
		}
		if ( preg_match( '/(^|\s)D-|DISTRIKT/u', $text ) ) {
			return 1;
		}
		return 0;
	}

	/**
	 * Namn som i STF:s körschema: "HAVLUND Helena F-279".
	 */
	public static function label( $first, $last, $judge_nr = '' ) {
		return trim( mb_strtoupper( trim( (string) $last ) ) . ' ' . trim( (string) $first ) . ' ' . trim( (string) $judge_nr ) );
	}

	/* ------------------------------------------------------------------
	 * Databas.
	 * ------------------------------------------------------------------ */

	public static function sessions( $competition_id ) {
		global $wpdb;
		$t = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['sessions']} WHERE competition_id = %d ORDER BY sort_order ASC, id ASC", $competition_id ) );
		foreach ( $rows as $r ) {
			$r->officials = json_decode( (string) $r->officials, true ) ?: array();
			$r->loaders   = json_decode( (string) $r->loaders, true ) ?: array();
		}
		return $rows;
	}

	/**
	 * När starttiden ändras för hand men invägningen inte rörs flyttas invägningen lika mycket.
	 *
	 * @return string Invägningstid 'Y-m-d H:i' eller tom sträng.
	 */
	public static function follow_weighin( $old_start, $old_weighin, $new_start, $new_weighin ) {
		$old_start   = self::clean_datetime( $old_start );
		$old_weighin = self::clean_datetime( $old_weighin );
		$new_start   = self::clean_datetime( $new_start );
		$new_weighin = self::clean_datetime( $new_weighin );
		if ( '' === $old_start || '' === $new_start || '' === $old_weighin || $new_weighin !== $old_weighin || $old_start === $new_start ) {
			return $new_weighin;
		}
		$tz   = new DateTimeZone( 'UTC' );
		$diff = ( new DateTimeImmutable( $new_start, $tz ) )->getTimestamp() - ( new DateTimeImmutable( $old_start, $tz ) )->getTimestamp();
		return ( new DateTimeImmutable( $old_weighin, $tz ) )->modify( ( $diff >= 0 ? '+' : '' ) . (int) ( $diff / 60 ) . ' minutes' )->format( 'Y-m-d H:i' );
	}

	/**
	 * Sparar grupperna i den ordning de kommer. Rader med id uppdateras, övriga skapas,
	 * grupper som inte finns kvar tas bort och deras lyftare blir utan grupp.
	 *
	 * @param bool $follow Formuläret sparas: flytta orörd invägning när starttiden ändrats.
	 * @return array Gruppernas id i samma ordning.
	 */
	public static function save_sessions( $competition_id, array $rows, $follow = false ) {
		global $wpdb;
		$t        = OWLM_Install::tables();
		$now      = current_time( 'mysql' );
		$before   = array();
		foreach ( self::sessions( $competition_id ) as $x ) {
			$before[ (int) $x->id ] = $x;
		}
		$existing = array_keys( $before );
		$ids      = array();
		foreach ( array_values( $rows ) as $order => $r ) {
			$data = array(
				'name'        => mb_substr( sanitize_text_field( $r['name'] ?? '' ), 0, 32 ),
				'gender'      => in_array( $r['gender'] ?? '', array( 'F', 'M' ), true ) ? $r['gender'] : '',
				'platform'    => mb_substr( sanitize_text_field( $r['platform'] ?? '' ), 0, 20 ),
				'description' => mb_substr( sanitize_text_field( $r['description'] ?? '' ), 0, 191 ),
				'weighin_at'  => self::clean_datetime( $r['weighin_at'] ?? '' ) ?: null,
				'start_at'    => self::clean_datetime( $r['start_at'] ?? '' ) ?: null,
				'officials'   => wp_json_encode( self::clean_officials( $r['officials'] ?? array() ) ),
				'loaders'     => wp_json_encode( self::clean_loaders( $r['loaders'] ?? array() ) ),
				'sort_order'  => $order,
				'updated_at'  => $now,
			);
			if ( '' === $data['name'] ) {
				continue;
			}
			$id = (int) ( $r['id'] ?? 0 );
			if ( $follow && $id && isset( $before[ $id ] ) ) {
				$data['weighin_at'] = self::follow_weighin( (string) $before[ $id ]->start_at, (string) $before[ $id ]->weighin_at, (string) $data['start_at'], (string) $data['weighin_at'] ) ?: null;
			}
			if ( $id && in_array( $id, $existing, true ) ) {
				$wpdb->update( $t['sessions'], $data, array( 'id' => $id, 'competition_id' => $competition_id ) );
			} else {
				$data['competition_id'] = $competition_id;
				$data['created_at']     = $now;
				$wpdb->insert( $t['sessions'], $data );
				$id = (int) $wpdb->insert_id;
			}
			$ids[] = $id;
		}
		$remove = array_diff( $existing, $ids );
		if ( $remove ) {
			$list = implode( ',', array_map( 'intval', $remove ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['sessions']} WHERE competition_id = %d AND id IN ($list)", $competition_id ) );
			$wpdb->query( $wpdb->prepare( "UPDATE {$t['lifters']} SET session_id = NULL WHERE competition_id = %d AND session_id IN ($list)", $competition_id ) );
			// phpcs:enable
		}
		return $ids;
	}

	public static function assign_lifters( $competition_id, array $map ) {
		global $wpdb;
		$t     = OWLM_Install::tables();
		$valid = array_map( 'intval', wp_list_pluck( self::sessions( $competition_id ), 'id' ) );
		foreach ( $map as $lifter_id => $session_id ) {
			$session_id = (int) $session_id;
			$wpdb->update(
				$t['lifters'],
				array( 'session_id' => in_array( $session_id, $valid, true ) ? $session_id : null ),
				array( 'id' => (int) $lifter_id, 'competition_id' => $competition_id )
			);
		}
	}

	public static function clean_officials( $in ) {
		$out = array();
		foreach ( array_keys( self::roles() ) as $role ) {
			$name = mb_substr( sanitize_text_field( $in[ $role ] ?? '' ), 0, 120 );
			if ( '' !== $name ) {
				$out[ $role ] = $name;
			}
		}
		return $out;
	}

	public static function clean_loaders( $in ) {
		$out = array();
		foreach ( (array) $in as $club => $n ) {
			$n    = max( 0, min( 20, (int) $n ) );
			$club = sanitize_text_field( (string) $club );
			if ( $n > 0 && '' !== $club ) {
				$out[ $club ] = $n;
			}
		}
		return $out;
	}

	/**
	 * Alla som kan döma: anmälda domare och lyftare med domarnummer.
	 *
	 * @return array label => array( 'label', 'first_name', 'last_name', 'judge_nr', 'club', 'rank', 'email', 'phone', 'lifts_in' ).
	 */
	public static function pool( $competition_id ) {
		$pool    = array();
		$lifters = OWLM_Registrations::lifters_for_competition( $competition_id );

		$add = static function ( $first, $last, $nr, $club, $level, $email = '', $phone = '', $slot = 'day' ) use ( &$pool ) {
			$found = $nr ? OWLM_Judges::find( $nr ) : null;
			$nr    = $found ? $found->judge_nr : $nr;
			$level = $found && $found->level ? $found->level : $level;
			$label = self::label( $first, $last, $nr );
			if ( isset( $pool[ $label ] ) ) {
				$pool[ $label ]['email'] = $pool[ $label ]['email'] ? $pool[ $label ]['email'] : $email;
				$pool[ $label ]['phone'] = $pool[ $label ]['phone'] ? $pool[ $label ]['phone'] : $phone;
				if ( 'day' !== $slot ) {
					$pool[ $label ]['slot'] = $slot;
				}
				return;
			}
			$pool[ $label ] = array(
				'label'      => $label,
				'first_name' => $first,
				'last_name'  => $last,
				'judge_nr'   => $nr,
				'club'       => $club,
				'rank'       => self::rank( $nr, $level ),
				'email'      => $email,
				'phone'      => $phone,
				'lifts_in'   => array(),
				'slot'       => self::clean_slot( $slot ),
				'blocked'    => array(),
			);
		};

		foreach ( OWLM_Registrations::officials_for_competition( $competition_id ) as $o ) {
			$add( $o->first_name, $o->last_name, $o->judge_nr, $o->club, $o->level, $o->email, $o->phone, $o->slot ?? 'day' );
		}
		foreach ( $lifters as $l ) {
			if ( $l->judge_nr ) {
				$add( $l->first_name, $l->last_name, $l->judge_nr, $l->club, '', '', '', $l->judge_slot ?? 'day' );
			}
		}

		// Domare som också lyfter får inte döma sin egen grupp.
		foreach ( $pool as &$p ) {
			$digits = OWLM_Judges::digits( $p['judge_nr'] );
			foreach ( $lifters as $l ) {
				if ( ! $l->session_id ) {
					continue;
				}
				$same_nr   = $digits && $l->judge_nr && OWLM_Judges::digits( $l->judge_nr ) === $digits;
				$same_name = OWLM_Data::fold( $l->first_name . ' ' . $l->last_name ) === OWLM_Data::fold( $p['first_name'] . ' ' . $p['last_name'] );
				if ( $same_nr || $same_name ) {
					$p['lifts_in'][] = (int) $l->session_id;
				}
			}
			$p['lifts_in'] = array_values( array_unique( $p['lifts_in'] ) );
		}
		unset( $p );

		// Grupper personen inte kan döma, med orsak.
		$settings = self::settings( $competition_id );
		$order    = array();
		foreach ( self::sessions( $competition_id ) as $x ) {
			$order[] = array( 'id' => (int) $x->id, 'start_at' => (string) $x->start_at );
		}
		foreach ( $pool as &$p ) {
			$p['blocked'] = self::blocked_sessions( $p, $order, ! empty( $settings['rest_adjacent'] ), $settings['midday'] );
		}
		unset( $p );
		ksort( $pool );
		return $pool;
	}

	/**
	 * Gör om gruppindelningen. Grupper som får samma namn som förut behåller sina
	 * funktionärer och klovare.
	 */
	public static function regroup( $competition_id ) {
		$s       = self::settings( $competition_id );
		$lifters = OWLM_Registrations::lifters_for_competition( $competition_id );
		$input   = array();
		foreach ( $lifters as $l ) {
			$input[] = array(
				'id'     => (int) $l->id,
				'gender' => $l->gender,
				'total'  => OWLM_Registrations::entry_total( $l ),
			);
		}
		$groups = self::plan_groups( $input, $s );
		$times  = self::plan_times( array_map( static fn( $g ) => count( $g['lifter_ids'] ), $groups ), $s );

		$old = array();
		foreach ( self::sessions( $competition_id ) as $o ) {
			$old[ $o->name ] = $o;
		}
		$rows = array();
		foreach ( $groups as $i => $g ) {
			$prev   = $old[ $g['name'] ] ?? null;
			$rows[] = array(
				'id'          => $prev ? $prev->id : 0,
				'name'        => $g['name'],
				'gender'      => $g['gender'],
				'platform'    => $prev && $prev->platform ? $prev->platform : $s['platform'],
				'description' => $prev ? $prev->description : '',
				'weighin_at'  => $times[ $i ]['weighin_at'],
				'start_at'    => $times[ $i ]['start_at'],
				'officials'   => $prev ? $prev->officials : array(),
				'loaders'     => $prev ? $prev->loaders : array(),
			);
		}
		$ids = self::save_sessions( $competition_id, $rows );
		$map = array();
		foreach ( $groups as $i => $g ) {
			foreach ( $g['lifter_ids'] as $lid ) {
				$map[ $lid ] = $ids[ $i ];
			}
		}
		foreach ( $lifters as $l ) {
			if ( ! isset( $map[ (int) $l->id ] ) ) {
				$map[ (int) $l->id ] = 0;
			}
		}
		self::assign_lifters( $competition_id, $map );
		return count( $groups );
	}

	/**
	 * Räknar om tiderna utifrån nuvarande grupper och antal lyftare.
	 */
	public static function retime( $competition_id ) {
		$s        = self::settings( $competition_id );
		$sessions = self::sessions( $competition_id );
		$counts   = self::lifter_counts( $competition_id );
		$times    = self::plan_times( array_map( static fn( $x ) => $counts[ (int) $x->id ] ?? 0, $sessions ), $s );
		$rows     = array();
		foreach ( $sessions as $i => $x ) {
			$row               = (array) $x;
			$row['weighin_at'] = $times[ $i ]['weighin_at'];
			$row['start_at']   = $times[ $i ]['start_at'];
			$rows[]            = $row;
		}
		self::save_sessions( $competition_id, $rows );
	}

	public static function lifter_counts( $competition_id ) {
		$counts = array();
		foreach ( OWLM_Registrations::lifters_for_competition( $competition_id ) as $l ) {
			if ( $l->session_id ) {
				$counts[ (int) $l->session_id ] = ( $counts[ (int) $l->session_id ] ?? 0 ) + 1;
			}
		}
		return $counts;
	}

	/**
	 * Antal lyftare per förening och grupp.
	 *
	 * @return array session_id => förening => antal.
	 */
	public static function club_counts( $competition_id ) {
		$out = array();
		foreach ( OWLM_Registrations::lifters_for_competition( $competition_id ) as $l ) {
			if ( $l->session_id ) {
				$out[ (int) $l->session_id ][ $l->club ] = ( $out[ (int) $l->session_id ][ $l->club ] ?? 0 ) + 1;
			}
		}
		return $out;
	}

	public static function suggest_loaders( $competition_id ) {
		$s        = self::settings( $competition_id );
		$sessions = self::sessions( $competition_id );
		$per_club = self::club_counts( $competition_id );
		$input    = array();
		foreach ( $sessions as $x ) {
			$input[] = array(
				'id'      => (int) $x->id,
				'lifters' => $per_club[ (int) $x->id ] ?? array(),
			);
		}
		$clubs = wp_list_pluck( OWLM_Registrations::entries_for_competition( $competition_id ), 'club' );
		$plan  = self::plan_loaders( $input, $clubs, $s['loaders_per_group'], $s['loaders_per_club'] );
		$rows  = array();
		foreach ( $sessions as $x ) {
			$row            = (array) $x;
			$row['loaders'] = $plan[ (int) $x->id ] ?? array();
			$rows[]         = $row;
		}
		self::save_sessions( $competition_id, $rows );
	}

	public static function suggest_officials( $competition_id ) {
		$s        = self::settings( $competition_id );
		$sessions = self::sessions( $competition_id );
		$pool     = array_values( self::pool( $competition_id ) );
		$input    = array();
		foreach ( $sessions as $x ) {
			$input[] = array(
				'id'         => (int) $x->id,
				'weighin_at' => (string) $x->weighin_at,
				'officials'  => $x->officials,
			);
		}
		$plan  = self::plan_officials( $input, $pool, $s['roles'], self::competition_windows( $competition_id ) );
		$rows  = array();
		$empty = 0;
		foreach ( $sessions as $x ) {
			$row              = (array) $x;
			$row['officials'] = $plan[ (int) $x->id ] ?? $x->officials;
			foreach ( $s['roles'] as $role ) {
				if ( '' === (string) ( $row['officials'][ $role ] ?? '' ) ) {
					++$empty;
				}
			}
			$rows[] = $row;
		}
		self::save_sessions( $competition_id, $rows );
		return $empty;
	}

	public static function competition_windows( $competition_id ) {
		return self::windows( self::sessions( $competition_id ), self::lifter_counts( $competition_id ), self::settings( $competition_id ) );
	}

	/**
	 * Krockar i tävlingens domarschema med text, per grupp och roll.
	 *
	 * @return array session_id => roll => text.
	 */
	public static function clash_texts( $competition_id, $unique = false ) {
		$seen = array();
		$sessions = self::sessions( $competition_id );
		$names    = array();
		foreach ( $sessions as $x ) {
			$names[ (int) $x->id ] = $x->name;
		}
		$roles = self::roles();
		$out   = array();
		foreach ( self::find_clashes( array_map( static fn( $x ) => (array) $x, $sessions ), self::pool( $competition_id ), self::competition_windows( $competition_id ) ) as $c ) {
			$pair = array( $c['name'] . $c['role'] . ':' . $c['sid'], $c['name'] . $c['with'] );
			sort( $pair );
			if ( $unique && isset( $seen[ implode( '|', $pair ) ] ) ) {
				continue;
			}
			$seen[ implode( '|', $pair ) ] = true;
			$parts                          = explode( ':', $c['with'] );
			if ( 'own' === $parts[0] ) {
				$with = sprintf( '%s själv i %s', $parts[1], $names[ (int) $parts[2] ] ?? '' );
			} else {
				$with = sprintf( 'är %s i %s', mb_strtolower( $roles[ $parts[0] ][0] ?? $parts[0] ), $names[ (int) $parts[1] ] ?? '' );
			}
			$out[ $c['sid'] ][ $c['role'] ] = sprintf( '%s är %s i %s men %s samtidigt.', $c['name'], mb_strtolower( $roles[ $c['role'] ][0] ?? $c['role'] ), $names[ $c['sid'] ] ?? '', $with );
		}
		return $out;
	}

	/**
	 * Varningar som visas i admin: lyftare utan grupp, domare som dömer sin egen grupp.
	 */
	public static function warnings( $competition_id ) {
		$warn     = array();
		$sessions = self::sessions( $competition_id );
		if ( ! $sessions ) {
			return $warn;
		}
		$names    = array();
		foreach ( $sessions as $x ) {
			$names[ (int) $x->id ] = $x->name;
		}
		$without = 0;
		foreach ( OWLM_Registrations::lifters_for_competition( $competition_id ) as $l ) {
			if ( ! $l->session_id || ! isset( $names[ (int) $l->session_id ] ) ) {
				++$without;
			}
		}
		if ( $without ) {
			$warn[] = sprintf( '%d lyftare har ingen grupp.', $without );
		}
		$pool  = self::pool( $competition_id );
		$roles = self::roles();
		foreach ( $sessions as $x ) {
			foreach ( $x->officials as $role => $name ) {
				$why = isset( $pool[ $name ] ) ? ( $pool[ $name ]['blocked'][ (int) $x->id ] ?? '' ) : '';
				if ( '' !== $why ) {
					$warn[] = sprintf( '%s är %s i %s men %s.', $name, mb_strtolower( $roles[ $role ][0] ?? $role ), $x->name, $why );
				}
			}
		}
		foreach ( self::clash_texts( $competition_id, true ) as $sid => $per_role ) {
			foreach ( $per_role as $role => $text ) {
				$name = '';
				foreach ( $sessions as $x ) {
					if ( (int) $x->id === (int) $sid ) {
						$name = (string) ( $x->officials[ $role ] ?? '' );
					}
				}
				// Samma sak som spärren ovan redan säger.
				if ( '' !== $name && isset( $pool[ $name ]['blocked'][ (int) $sid ] ) && str_contains( $text, ' själv i ' ) ) {
					continue;
				}
				$warn[] = $text;
			}
		}
		return $warn;
	}

	public static function time_of( $datetime ) {
		return $datetime ? substr( (string) $datetime, 11, 5 ) : '';
	}
}
