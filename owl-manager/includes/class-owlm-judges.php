<?php
/**
 * STF:s domarregister: import och uppslag.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Judges {

	const HEADERS = array(
		'judge_nr'   => array( 'domarnr', 'domarnummer', 'domare nr', 'licens', 'licensnr', 'membership #', 'membership', 'medlemskap #', 'iwf card number' ),
		'name'       => array( 'namn', 'name', 'full name' ),
		'first_name' => array( 'förnamn', 'first name' ),
		'last_name'  => array( 'efternamn', 'last name' ),
		'level'      => array( 'kategori', 'nivå', 'domarkategori', 'level', 'category' ),
		'club'       => array( 'förening', 'klubb', 'affiliation', 'team', 'lag', 'club' ),
		'district'   => array( 'distrikt', 'district', 'federation' ),
	);

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		register_rest_route(
			'owlm/v1',
			'/judges',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_search' ),
				'permission_callback' => static function () {
					return is_user_logged_in();
				},
				'args'                => array(
					'q'    => array( 'type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
					'club' => array( 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ),
				),
			)
		);
	}

	public static function rest_search( WP_REST_Request $req ) {
		$key   = 'owlm_jsearch_' . get_current_user_id();
		$count = (int) get_transient( $key );
		if ( $count >= (int) apply_filters( 'owlm_search_limit', 300 ) ) {
			return new WP_Error( 'owlm_rate_limited', 'För många sökningar. Vänta en stund.', array( 'status' => 429 ) );
		}
		set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );
		return new WP_REST_Response(
			array(
				'hits'       => self::search( (string) $req['q'], (string) $req['club'] ),
				'listLoaded' => self::count() > 0,
			),
			200
		);
	}

	/**
	 * Domare där varje sökord finns i förnamn, efternamn eller förening.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function search( $query, $club = '', $limit = 10 ) {
		$words = array_values( array_filter( preg_split( '/\s+/u', trim( (string) $query ) ), static fn( $w ) => mb_strlen( $w ) >= 2 ) );
		if ( mb_strlen( trim( (string) $query ) ) < 3 || ! $words ) {
			return array();
		}
		global $wpdb;
		$t     = OWLM_Install::tables();
		$where = array();
		$args  = array();
		foreach ( array_slice( $words, 0, 4 ) as $w ) {
			$like    = '%' . $wpdb->esc_like( $w ) . '%';
			$upper   = '%' . $wpdb->esc_like( mb_strtoupper( $w ) ) . '%';
			$where[] = '(first_name LIKE %s OR last_name LIKE %s OR club LIKE %s OR first_name LIKE %s OR last_name LIKE %s OR club LIKE %s)';
			array_push( $args, $like, $like, $like, $upper, $upper, $upper );
		}
		if ( '' !== trim( (string) $club ) ) {
			$where[] = '(club = %s OR club = %s)';
			array_push( $args, trim( $club ), mb_strtoupper( trim( $club ) ) );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['judges']} WHERE " . implode( ' AND ', $where ) . ' ORDER BY last_name, first_name LIMIT 300', $args ) );

		$want = OWLM_Data::fold( $club );
		$hits = array();
		foreach ( (array) $rows as $r ) {
			if ( '' !== $want && OWLM_Data::fold( $r->club ) !== $want ) {
				continue;
			}
			$hits[] = self::public_row( $r );
			if ( count( $hits ) >= $limit ) {
				break;
			}
		}
		return $hits;
	}

	public static function public_row( $r ) {
		return array(
			'judge_nr'   => $r->judge_nr,
			'first_name' => OWLM_Data::nice_name( $r->first_name ),
			'last_name'  => OWLM_Data::nice_name( $r->last_name ),
			'club'       => OWLM_Data::nice_name( OWLM_Data::canonical_club( $r->club ) ),
			'level'      => $r->level,
		);
	}

	public static function normalize( $nr ) {
		return strtoupper( preg_replace( '/\s+/', '', (string) $nr ) );
	}

	/**
	 * Sista siffergruppen i ett domarnummer (K1-123 och 123 är samma domare).
	 */
	public static function digits( $nr ) {
		return preg_match( '/(\d+)\D*$/', (string) $nr, $m ) ? ltrim( $m[1], '0' ) : '';
	}

	public static function find( $nr ) {
		global $wpdb;
		$t      = OWLM_Install::tables();
		$digits = self::digits( $nr );
		if ( '' === $digits ) {
			return null;
		}
		// Matcha på siffrorna så att prefix som K1-, F- och D- inte spelar roll.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['judges']} WHERE judge_nr LIKE %s", '%' . $wpdb->esc_like( $digits ) ) );
		foreach ( $rows as $row ) {
			if ( self::digits( $row->judge_nr ) === $digits ) {
				return $row;
			}
		}
		return null;
	}

	public static function count() {
		global $wpdb;
		$t = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['judges']}" );
	}

	/**
	 * Läser in domarregistret och ersätter hela listan.
	 *
	 * @throws RuntimeException Vid fel i filen.
	 */
	public static function import( $path, $filename ) {
		$rows = OWLM_Licenses::read_rows( $path, $filename );
		list( $header_row, $map ) = OWLM_Licenses::find_header( $rows, self::HEADERS, array( 'judge_nr' ) );
		if ( null === $header_row || ( ! isset( $map['name'] ) && ! isset( $map['last_name'] ) ) ) {
			throw new RuntimeException( 'Hittade ingen rubrikrad med domarnummer och namn.' );
		}

		$get = static function ( $cells, $field ) use ( $map ) {
			return isset( $map[ $field ] ) ? sanitize_text_field( $cells[ $map[ $field ] ] ?? '' ) : '';
		};

		$records = array();
		foreach ( $rows as $index => $cells ) {
			if ( $index <= $header_row ) {
				continue;
			}
			$nr = self::normalize( $get( $cells, 'judge_nr' ) );
			if ( '' === $nr ) {
				continue;
			}
			$first = $get( $cells, 'first_name' );
			$last  = $get( $cells, 'last_name' );
			if ( '' !== $first && self::normalize( $first ) === $nr ) {
				// STF:s OWLCMS-fil: domarnumret i förnamnskolumnen och "EFTERNAMN FÖRNAMN" i efternamnskolumnen.
				$parts = preg_split( '/\s+/', trim( $last ) );
				$first = count( $parts ) > 1 ? (string) array_pop( $parts ) : '';
				$last  = implode( ' ', $parts );
				$first = OWLM_Data::nice_name( $first );
			}
			if ( '' === $first && '' === $last ) {
				$parts = preg_split( '/\s+/', $get( $cells, 'name' ) );
				$last  = (string) array_pop( $parts );
				$first = implode( ' ', $parts );
			}
			$records[ $nr ] = array(
				'judge_nr'   => $nr,
				'first_name' => $first,
				'last_name'  => $last,
				'level'      => self::level_label( $get( $cells, 'level' ), $nr ),
				'club'       => $get( $cells, 'club' ),
				'district'   => $get( $cells, 'district' ),
			);
		}
		if ( ! $records ) {
			throw new RuntimeException( 'Filen innehöll inga domare.' );
		}

		global $wpdb;
		$t = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "TRUNCATE TABLE {$t['judges']}" );
		foreach ( $records as $r ) {
			$wpdb->insert( $t['judges'], $r );
		}
		update_option( 'owlm_judges_imported', array( 'file' => sanitize_file_name( $filename ), 'time' => current_time( 'mysql' ), 'count' => count( $records ) ), false );
		return count( $records );
	}

	/**
	 * Svensk nivå. OWLCMS-nivåerna Regional, National och IWF 1/2 översätts.
	 */
	public static function level_label( $level, $nr ) {
		$map = array(
			'regional' => 'Distriktsdomare',
			'national' => 'Förbundsdomare',
			'iwf 1'    => 'Internationell kat. 1',
			'iwf 2'    => 'Internationell kat. 2',
		);
		$key = OWLM_Data::fold( $level );
		if ( isset( $map[ $key ] ) ) {
			return $map[ $key ];
		}
		return '' !== trim( (string) $level ) ? (string) $level : self::level_from_prefix( $nr );
	}

	private static function level_from_prefix( $nr ) {
		$map = array(
			'K1-' => 'Internationell kat. 1',
			'K2-' => 'Internationell kat. 2',
			'F-'  => 'Förbundsdomare',
			'D-'  => 'Distriktsdomare',
		);
		foreach ( $map as $prefix => $label ) {
			if ( str_starts_with( $nr, $prefix ) ) {
				return $label;
			}
		}
		return '';
	}
}
