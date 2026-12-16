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
