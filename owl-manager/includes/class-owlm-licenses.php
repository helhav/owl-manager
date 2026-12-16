<?php
/**
 * STF:s licenslista: import och uppslag.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Licenses {

	/** Rubriker vi känner igen, i små bokstäver. Både OWLCMS-format och vanliga svenska rubriker. */
	const HEADERS = array(
		'license'    => array( 'membership #', 'membership', 'medlemskap #', 'medlemskap', 'licens', 'licensnr', 'licensnummer', 'license' ),
		'last_name'  => array( 'last name', 'efternamn', 'lastname' ),
		'first_name' => array( 'first name', 'förnamn', 'firstname' ),
		'club'       => array( 'team', 'lag', 'förening', 'klubb', 'club' ),
		'birth_date' => array( 'birth date or birth year', 'födelsedatum eller födelse år', 'födelsedatum', 'födelsedag', 'birth date', 'född' ),
		'gender'     => array( 'm/f', 'kön', 'gender' ),
		'district'   => array( 'distrikt', 'district', 'förbund', 'federation' ),
		// STF:s fil har distriktet i coach-kolumnen. Används bara om värdet ser ut som ett distrikt.
		'coach'      => array( 'coach', 'tränare' ),
	);

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		register_rest_route(
			'owlm/v1',
			'/license/(?P<nr>[A-Za-z0-9\-]{1,64})',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_lookup' ),
				'permission_callback' => static function () {
					return is_user_logged_in();
				},
			)
		);
		register_rest_route(
			'owlm/v1',
			'/search',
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

	/**
	 * Sökning på namn. Visar bara födelseår, hela datumet hämtas när man väljer lyftaren.
	 */
	public static function rest_search( WP_REST_Request $req ) {
		$key   = 'owlm_searches_' . get_current_user_id();
		$count = (int) get_transient( $key );
		if ( $count >= (int) apply_filters( 'owlm_search_limit', 300 ) ) {
			return new WP_Error( 'owlm_rate_limited', 'För många sökningar. Vänta en stund.', array( 'status' => 429 ) );
		}
		set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );

		$hits = self::search( (string) $req['q'], (string) $req['club'] );
		return new WP_REST_Response( array( 'hits' => $hits, 'listLoaded' => self::count() > 0 ), 200 );
	}

	/**
	 * Lyftare vars för- och efternamn innehåller alla sökorden, högst $limit träffar.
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
			// STF:s lista har versaler. Sök på båda varianterna så att det fungerar oavsett databasens sortering.
			$like    = '%' . $wpdb->esc_like( $w ) . '%';
			$upper   = '%' . $wpdb->esc_like( mb_strtoupper( $w ) ) . '%';
			$where[] = '(first_name LIKE %s OR last_name LIKE %s OR first_name LIKE %s OR last_name LIKE %s)';
			array_push( $args, $like, $like, $upper, $upper );
		}
		if ( '' !== trim( (string) $club ) ) {
			$where[] = '(club = %s OR club = %s)';
			array_push( $args, trim( $club ), mb_strtoupper( trim( $club ) ) );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['licenses']} WHERE " . implode( ' AND ', $where ) . ' ORDER BY last_name, first_name LIMIT 300', $args ) );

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

	/** Det som får visas i en träfflista. */
	public static function public_row( $r ) {
		$club = OWLM_Data::canonical_club( $r->club );
		return array(
			'license'    => $r->license,
			'first_name' => OWLM_Data::nice_name( $r->first_name ),
			'last_name'  => OWLM_Data::nice_name( $r->last_name ),
			'club'       => OWLM_Data::nice_name( $club ),
			'gender'     => $r->gender,
			'birth_year' => $r->birth_date ? substr( $r->birth_date, 0, 4 ) : '',
		);
	}

	public static function rest_lookup( WP_REST_Request $req ) {
		// Enkel spärr mot att någon läser av hela licenslistan.
		$key   = 'owlm_lookups_' . get_current_user_id();
		$count = (int) get_transient( $key );
		if ( $count >= (int) apply_filters( 'owlm_lookup_limit', 120 ) ) {
			return new WP_Error( 'owlm_rate_limited', 'För många uppslag. Vänta en stund.', array( 'status' => 429 ) );
		}
		set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );

		$row = self::find( $req['nr'] );
		if ( ! $row ) {
			return new WP_REST_Response( array( 'found' => false, 'listLoaded' => self::count() > 0 ), 200 );
		}
		return new WP_REST_Response(
			array(
				'found'      => true,
				'first_name' => OWLM_Data::nice_name( $row->first_name ),
				'last_name'  => OWLM_Data::nice_name( $row->last_name ),
				'birth_date' => $row->birth_date,
				'gender'     => $row->gender,
				'club'       => OWLM_Data::nice_name( OWLM_Data::canonical_club( $row->club ) ),
			),
			200
		);
	}

	public static function normalize( $license ) {
		return strtoupper( preg_replace( '/\s+/', '', (string) $license ) );
	}

	public static function find( $license ) {
		global $wpdb;
		$t = OWLM_Install::tables();
		$license = self::normalize( $license );
		if ( '' === $license ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['licenses']} WHERE license = %s", $license ) );
	}

	public static function count() {
		global $wpdb;
		$t = OWLM_Install::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['licenses']}" );
	}

	/**
	 * Läser in en licensfil (xlsx eller csv) och ersätter hela listan.
	 *
	 * @return int Antal inlästa licenser.
	 * @throws RuntimeException Vid fel i filen.
	 */
	public static function import( $path, $filename ) {
		$rows = self::read_rows( $path, $filename );

		list( $header_row, $map ) = self::find_header( $rows, self::HEADERS, array( 'license', 'last_name' ) );
		if ( null === $header_row ) {
			throw new RuntimeException( 'Hittade ingen rubrikrad med licensnummer och efternamn.' );
		}

		$records = array();
		foreach ( $rows as $index => $cells ) {
			if ( $index <= $header_row ) {
				continue;
			}
			$license = self::normalize( $cells[ $map['license'] ] ?? '' );
			$last    = $cells[ $map['last_name'] ] ?? '';
			if ( '' === $license || '' === $last ) {
				continue;
			}
			$gender = strtoupper( substr( (string) ( isset( $map['gender'] ) ? ( $cells[ $map['gender'] ] ?? '' ) : '' ), 0, 1 ) );
			if ( 'K' === $gender || 'D' === $gender ) {
				$gender = 'F';
			}
			$district = sanitize_text_field( isset( $map['district'] ) ? ( $cells[ $map['district'] ] ?? '' ) : '' );
			if ( '' === $district && isset( $map['coach'] ) && self::looks_like_district( $cells[ $map['coach'] ] ?? '' ) ) {
				$district = sanitize_text_field( $cells[ $map['coach'] ] );
			}
			$records[ $license ] = array(
				$license,
				sanitize_text_field( isset( $map['first_name'] ) ? ( $cells[ $map['first_name'] ] ?? '' ) : '' ),
				sanitize_text_field( $last ),
				isset( $map['birth_date'] ) ? OWLM_Xlsx::to_date( $cells[ $map['birth_date'] ] ?? '' ) : null,
				in_array( $gender, array( 'M', 'F' ), true ) ? $gender : '',
				sanitize_text_field( isset( $map['club'] ) ? ( $cells[ $map['club'] ] ?? '' ) : '' ),
				$district,
			);
		}
		if ( ! $records ) {
			throw new RuntimeException( 'Filen innehöll inga licenser.' );
		}

		global $wpdb;
		$t = OWLM_Install::tables();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "TRUNCATE TABLE {$t['licenses']}" );
		foreach ( array_chunk( array_values( $records ), 500 ) as $chunk ) {
			$placeholders = array();
			$values       = array();
			foreach ( $chunk as $r ) {
				$placeholders[] = null === $r[3] ? '(%s,%s,%s,NULL,%s,%s,%s)' : '(%s,%s,%s,%s,%s,%s,%s)';
				$values[]       = $r[0];
				$values[]       = $r[1];
				$values[]       = $r[2];
				if ( null !== $r[3] ) {
					$values[] = $r[3];
				}
				$values[] = $r[4];
				$values[] = $r[5];
				$values[] = $r[6];
			}
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$t['licenses']} (license, first_name, last_name, birth_date, gender, club, district) VALUES " . implode( ',', $placeholders ),
					$values
				)
			);
		}
		// phpcs:enable
		$pairs = array();
		foreach ( $records as $r ) {
			if ( '' !== $r[5] && '' !== $r[6] ) {
				$pairs[ $r[5] ] = $r[6];
			}
		}
		$added = OWLM_Data::merge_clubs( $pairs );
		update_option( 'owlm_licenses_imported', array( 'file' => sanitize_file_name( $filename ), 'time' => current_time( 'mysql' ), 'count' => count( $records ), 'clubs_added' => $added ), false );
		return count( $records );
	}

	/** "STOCKHOLMS TF", "Västra Svealands TF" och liknande. */
	public static function looks_like_district( $text ) {
		return (bool) preg_match( '/\bTF$|förbund$/iu', trim( (string) $text ) );
	}

	/**
	 * Läser en xlsx- eller csv-fil till rader.
	 *
	 * @throws RuntimeException Vid okänt format.
	 */
	public static function read_rows( $path, $filename ) {
		$ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		if ( 'xlsx' === $ext ) {
			return OWLM_Xlsx::read_first_sheet( $path );
		}
		if ( 'csv' === $ext ) {
			return self::read_csv( $path );
		}
		throw new RuntimeException( 'Använd Excel (.xlsx) eller CSV.' );
	}

	/**
	 * Letar upp rubrikraden bland de första 30 raderna.
	 *
	 * @param array $rows     Rader.
	 * @param array $headers  fält => möjliga rubriker i små bokstäver.
	 * @param array $required Fält som måste finnas.
	 * @return array{0:int|null,1:array} Radindex och fält => kolumn.
	 */
	public static function find_header( array $rows, array $headers, array $required ) {
		foreach ( $rows as $index => $cells ) {
			$map = array();
			foreach ( $cells as $col => $text ) {
				$text = OWLM_Data::fold( $text );
				foreach ( $headers as $field => $names ) {
					if ( ! isset( $map[ $field ] ) && in_array( $text, $names, true ) ) {
						$map[ $field ] = $col;
					}
				}
			}
			if ( ! array_diff( $required, array_keys( $map ) ) ) {
				return array( $index, $map );
			}
			if ( $index > 30 ) {
				break;
			}
		}
		return array( null, array() );
	}

	private static function read_csv( $path ) {
		$content = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content ) {
			throw new RuntimeException( 'Kunde inte läsa filen.' );
		}
		if ( ! mb_check_encoding( $content, 'UTF-8' ) ) {
			$content = mb_convert_encoding( $content, 'UTF-8', 'Windows-1252' );
		}
		$content   = preg_replace( '/^\xEF\xBB\xBF/', '', $content );
		$first     = strtok( $content, "\n" );
		$delimiter = substr_count( $first, ';' ) > substr_count( $first, ',' ) ? ';' : ',';
		$rows      = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $content ) as $i => $line ) {
			if ( '' !== trim( $line ) ) {
				$rows[ $i ] = array_map( 'trim', str_getcsv( $line, $delimiter ) );
			}
		}
		return $rows;
	}
}
