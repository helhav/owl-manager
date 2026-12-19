<?php
/**
 * Rekordhållare från STF:s resultatportal (tavling.tyngdlyftning.com/api/records).
 *
 * Portalen räknar fram svenska rekord och distriktsrekord per kön, kategori
 * (senior, junior, ungdom och masters per femårsklass) och viktklass för de
 * viktklasser som gäller nu. Rader med "standard" är rekordgränser utan
 * innehavare och hoppas över.
 *
 * Alla anrop för en nivå (Sverige eller ett distrikt) görs parallellt och
 * sparas en halv dag. Svarar portalen inte används senaste lyckade svaret.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Records {

	const CACHE_KEY = 'owlm_rec2_';
	const LAST_KEY  = 'owlm_rec2_last_';
	const TTL       = 12 * HOUR_IN_SECONDS;
	const DISTRICTS = 'owlm_rec_districts';

	/** Kategorier som har rekord i portalen. */
	const CATEGORIES = array( 'senior', 'junior', 'youth' );

	const LIFTS = array(
		'snatch'         => 'ryck',
		'clean_and_jerk' => 'stöt',
		'total'          => 'total',
	);

	/** Mastersklasser: 35, 40, … 90. */
	public static function masters_ages() {
		return range( 35, 90, 5 );
	}

	/**
	 * Alla frågor som behövs för en nivå: kön × kategori (+ mastersålder).
	 *
	 * @return array[] array( sex, category, masters_age|null )
	 */
	public static function queries() {
		$out = array();
		foreach ( array( 'male', 'female' ) as $sex ) {
			foreach ( self::CATEGORIES as $cat ) {
				$out[] = array( $sex, $cat, null );
			}
			foreach ( self::masters_ages() as $age ) {
				$out[] = array( $sex, 'masters', $age );
			}
		}
		return $out;
	}

	public static function category_label( $category, $age = null ) {
		$labels = array(
			'senior'  => 'Senior',
			'junior'  => 'Junior',
			'youth'   => 'Ungdom',
			'u23'     => 'U23',
			'u15'     => 'U15',
			'u14'     => 'U14',
			'masters' => 'Masters',
		);
		$label = $labels[ $category ] ?? (string) $category;
		return 'masters' === $category && $age ? 'Masters ' . (int) $age : $label;
	}

	public static function class_label( $wc ) {
		if ( ! is_array( $wc ) || ! isset( $wc['limit'] ) ) {
			return '';
		}
		$kg = rtrim( rtrim( number_format( (float) $wc['limit'], 1, '.', '' ), '0' ), '.' );
		return ( 'open' === ( $wc['kind'] ?? '' ) ? '+' : '' ) . $kg . ' kg';
	}

	/**
	 * Plockar ut innehavarna ur ett svar från /records.
	 *
	 * @return array[] array( lifter_id, category label, class label, lift, kg, datum, tävling )
	 */
	public static function holdings_of( $data ) {
		if ( ! is_array( $data ) || empty( $data['rows'] ) || ! is_array( $data['rows'] ) ) {
			return array();
		}
		$cat = self::category_label( (string) ( $data['category'] ?? '' ), $data['masters_age'] ?? null );
		$out = array();
		foreach ( $data['rows'] as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$class = self::class_label( $row['weight_class'] ?? null );
			foreach ( self::LIFTS as $key => $lift ) {
				$r = $row[ $key ] ?? null;
				if ( ! is_array( $r ) || ! empty( $r['standard'] ) || empty( $r['lifter_id'] ) || empty( $r['kg'] ) ) {
					continue;
				}
				$out[] = array( (int) $r['lifter_id'], $cat, $class, $lift, (float) $r['kg'], (string) ( $r['date'] ?? '' ), (string) ( $r['place'] ?? '' ) );
			}
		}
		return $out;
	}

	/**
	 * Portalens distrikt: namn => id. Läses ur ett rekordsvar och sparas.
	 */
	public static function districts() {
		$saved = get_option( self::DISTRICTS );
		if ( is_array( $saved ) && $saved ) {
			return $saved;
		}
		self::fetch_all( array( array( 'male', 'senior', null ) ), 0 );
		$saved = get_option( self::DISTRICTS );
		return is_array( $saved ) ? $saved : array();
	}

	public static function district_id( $name ) {
		$name = OWLM_Data::fold( (string) $name );
		if ( '' === $name ) {
			return 0;
		}
		foreach ( self::districts() as $dname => $id ) {
			if ( OWLM_Data::fold( $dname ) === $name ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/**
	 * Alla innehavare på en nivå. 0 = svenska rekord.
	 *
	 * @return array[] Se holdings_of().
	 */
	public static function holdings( $district_id = 0 ) {
		$district_id = (int) $district_id;
		$cached      = get_transient( self::CACHE_KEY . $district_id );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$res = self::fetch_all( self::queries(), $district_id );
		if ( null === $res ) {
			$last = get_option( self::LAST_KEY . $district_id );
			$last = is_array( $last ) ? $last : array();
			set_transient( self::CACHE_KEY . $district_id, $last, HOUR_IN_SECONDS );
			return $last;
		}
		set_transient( self::CACHE_KEY . $district_id, $res, self::TTL );
		update_option( self::LAST_KEY . $district_id, $res, false );
		return $res;
	}

	/**
	 * Hämtar flera rekordlistor parallellt. Null om portalen inte svarade alls.
	 */
	private static function fetch_all( array $queries, $district_id ) {
		$base     = OWLM_Results::api_base() . '/records';
		$requests = array();
		foreach ( $queries as $i => $q ) {
			$args = array( 'sex' => $q[0], 'category' => $q[1] );
			if ( null !== $q[2] ) {
				$args['masters_age'] = $q[2];
			}
			if ( $district_id ) {
				$args['district'] = $district_id;
			}
			$requests[ $i ] = array(
				'url'     => add_query_arg( $args, $base ),
				'headers' => array( 'Accept' => 'application/json' ),
			);
		}
		$bodies = self::multi_get( $requests );
		$out    = array();
		$ok     = 0;
		foreach ( $bodies as $body ) {
			$data = is_string( $body ) ? json_decode( $body, true ) : null;
			if ( ! is_array( $data ) || ! isset( $data['rows'] ) ) {
				continue;
			}
			++$ok;
			if ( ! empty( $data['districts'] ) && is_array( $data['districts'] ) ) {
				$map = array();
				foreach ( $data['districts'] as $d ) {
					if ( is_array( $d ) && ! empty( $d['id'] ) && ! empty( $d['name'] ) ) {
						$map[ (string) $d['name'] ] = (int) $d['id'];
					}
				}
				if ( $map ) {
					update_option( self::DISTRICTS, $map, false );
				}
			}
			foreach ( self::holdings_of( $data ) as $h ) {
				$out[] = $h;
			}
		}
		return $ok ? $out : null;
	}

	/**
	 * GET mot flera adresser samtidigt. Ger svarstext per nyckel, eller null.
	 */
	private static function multi_get( array $requests ) {
		$out  = array_fill_keys( array_keys( $requests ), null );
		$args = apply_filters( 'http_request_args', array( 'timeout' => 15, 'sslverify' => true, 'sslcertificates' => ABSPATH . WPINC . '/certificates/ca-bundle.crt' ), $requests ? reset( $requests )['url'] : '' );
		$cls  = class_exists( '\WpOrg\Requests\Requests' ) ? '\WpOrg\Requests\Requests' : ( class_exists( 'Requests' ) ? 'Requests' : '' );
		if ( $cls ) {
			$options = array(
				'timeout' => 15,
				'verify'  => ! empty( $args['sslverify'] ) ? $args['sslcertificates'] : false,
			);
			if ( defined( 'WP_PROXY_HOST' ) && defined( 'WP_PROXY_PORT' ) ) {
				$options['proxy'] = WP_PROXY_HOST . ':' . WP_PROXY_PORT;
			}
			foreach ( $requests as &$r ) {
				$r['type']    = 'GET';
				$r['options'] = $options;
			}
			unset( $r );
			try {
				$responses = $cls::request_multiple( $requests, $options );
				foreach ( $responses as $key => $res ) {
					if ( is_object( $res ) && isset( $res->status_code ) && 200 === (int) $res->status_code ) {
						$out[ $key ] = (string) $res->body;
					}
				}
				return $out;
			} catch ( \Throwable $e ) {
				// Faller tillbaka på ett anrop i taget nedan.
				unset( $e );
			}
		}
		foreach ( $requests as $key => $r ) {
			$res = wp_remote_get( $r['url'], array( 'timeout' => 10, 'headers' => $r['headers'] ) );
			if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
				$out[ $key ] = wp_remote_retrieve_body( $res );
			}
		}
		return $out;
	}

	/**
	 * Rekord per lyftare i en lista.
	 *
	 * @param array $lifters Rader med nyckel => array( license, first, last, birth_year, district ).
	 * @return array nyckel => array( 'sr' => [...], 'dr' => [...], 'district' => namn )
	 */
	public static function for_lifters( array $lifters ) {
		if ( ! $lifters ) {
			return array();
		}
		$index = OWLM_Results::index();
		if ( is_wp_error( $index ) || ! $index ) {
			return array();
		}
		$national = self::by_lifter( self::holdings( 0 ) );
		$district = array();
		$out      = array();
		foreach ( $lifters as $key => $l ) {
			$ids = OWLM_Results::match( $index, $l['license'], $l['first'], $l['last'], $l['birth_year'] );
			if ( ! $ids ) {
				continue;
			}
			$did = self::district_id( $l['district'] );
			if ( $did && ! isset( $district[ $did ] ) ) {
				$district[ $did ] = self::by_lifter( self::holdings( $did ) );
			}
			$sr = array();
			$dr = array();
			foreach ( $ids as $id ) {
				$sr = array_merge( $sr, $national[ $id ] ?? array() );
				if ( $did ) {
					$dr = array_merge( $dr, $district[ $did ][ $id ] ?? array() );
				}
			}
			// Ett svenskt rekord är också distriktsrekord. Visa bara det som inte redan står som SR.
			$seen = array();
			foreach ( $sr as $h ) {
				$seen[ $h[1] . '|' . $h[2] . '|' . $h[3] ] = true;
			}
			$dr = array_values(
				array_filter(
					$dr,
					static function ( $h ) use ( $seen ) {
						return ! isset( $seen[ $h[1] . '|' . $h[2] . '|' . $h[3] ] );
					}
				)
			);
			if ( $sr || $dr ) {
				$out[ $key ] = array(
					'sr'       => self::summarize( $sr ),
					'dr'       => self::summarize( $dr ),
					'district' => (string) $l['district'],
				);
			}
		}
		return $out;
	}

	private static function by_lifter( array $holdings ) {
		$out = array();
		foreach ( $holdings as $h ) {
			$out[ $h[0] ][] = $h;
		}
		return $out;
	}

	/**
	 * Slår ihop innehav per kategori och viktklass till läsbar text,
	 * till exempel "senior 60 kg: ryck 90, stöt 105, total 195".
	 *
	 * @return string[]
	 */
	public static function summarize( array $holdings ) {
		$groups = array();
		foreach ( $holdings as $h ) {
			$groups[ $h[1] . ' ' . $h[2] ][ $h[3] ] = $h;
		}
		$out = array();
		foreach ( $groups as $key => $lifts ) {
			$ordered = array();
			foreach ( self::LIFTS as $lift ) {
				if ( isset( $lifts[ $lift ] ) ) {
					$ordered[] = $lifts[ $lift ];
				}
			}
			// Samma tävling för alla lyft: skriv den en gång på slutet. Annars efter varje lyft.
			$where = array_unique(
				array_map(
					static function ( $h ) {
						return self::when( $h );
					},
					$ordered
				)
			);
			$same  = 1 === count( $where );
			$parts = array();
			foreach ( $ordered as $h ) {
				$w       = self::when( $h );
				$parts[] = $h[3] . ' ' . self::kg( $h[4] ) . ( ! $same && '' !== $w ? ' (' . $w . ')' : '' );
			}
			$line = $key . ' ' . implode( ', ', $parts );
			if ( $same && '' !== reset( $where ) ) {
				$line .= ' · ' . reset( $where );
			}
			$out[] = $line;
		}
		return $out;
	}

	/** "26 sep 2026, Serie 4 Sundbyberg 2026", eller tomt om portalen inte säger något. */
	public static function when( array $h ) {
		$date = (string) ( $h[5] ?? '' );
		$nice = '';
		if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})/', $date, $m ) ) {
			$months = array( 'jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec' );
			$nice   = (int) $m[3] . ' ' . $months[ (int) $m[2] - 1 ] . ' ' . $m[1];
		}
		$place = trim( (string) ( $h[6] ?? '' ) );
		return $nice && $place ? $nice . ', ' . $place : $nice . $place;
	}

	private static function kg( $v ) {
		return rtrim( rtrim( number_format( (float) $v, 1, ',', '' ), '0' ), ',' );
	}
}
