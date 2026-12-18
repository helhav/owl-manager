<?php
/**
 * Tävlings-PB från STF:s resultatportal (tavling.tyngdlyftning.com).
 *
 * Portalen har ett öppet JSON-API utan dokumentation. Därför läses svaren försiktigt:
 * okända eller saknade fält ger inget PB i stället för fel, och senaste lyckade
 * lyftarlista sparas så att uppslaget fungerar även när portalen inte svarar.
 *
 * Matchning: licensnummer i första hand, annars namn och födelseår. Portalen kan ha
 * samma person under flera id (äldre resultat saknar licens), så alla träffar slås ihop.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Results {

	const DEFAULT_API  = 'https://tavling.tyngdlyftning.com/api';
	const OPTION_API   = 'owlm_results_api';
	const INDEX_KEY    = 'owlm_res_index';
	const INDEX_LAST   = 'owlm_res_index_last';
	const LIFTER_KEY   = 'owlm_res_lifter2_';
	const INDEX_TTL    = 12 * HOUR_IN_SECONDS;
	const LIFTER_TTL   = 6 * HOUR_IN_SECONDS;
	const PAGE_SIZE    = 1000;
	const MAX_PAGES    = 20;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		register_rest_route(
			'owlm/v1',
			'/pb',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_pb' ),
				'permission_callback' => static function () {
					return is_user_logged_in();
				},
			)
		);
	}

	public static function api_base() {
		$url = (string) get_option( self::OPTION_API, '' );
		return untrailingslashit( '' !== $url ? $url : self::DEFAULT_API );
	}

	/**
	 * GET mot portalen. Ger avkodad JSON eller WP_Error.
	 */
	private static function get( $path, array $query = array() ) {
		$url = self::api_base() . '/' . ltrim( $path, '/' );
		if ( $query ) {
			$url = add_query_arg( $query, $url );
		}
		$res = wp_remote_get(
			$url,
			array(
				'timeout' => 10,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = wp_remote_retrieve_response_code( $res );
		if ( 200 !== (int) $code ) {
			return new WP_Error( 'owlm_results_http', sprintf( 'Resultatportalen svarade %d.', (int) $code ) );
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'owlm_results_json', 'Resultatportalen gav ett oväntat svar.' );
		}
		return $data;
	}

	/**
	 * Alla lyftare i portalen i kort form: array of array( id, namn, födelseår, licens ).
	 *
	 * @return array|WP_Error
	 */
	public static function index() {
		$cached = get_transient( self::INDEX_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$out = array();
		for ( $page = 1; $page <= self::MAX_PAGES; $page++ ) {
			$data = self::get( 'lifters', array( 'page' => $page, 'page_size' => self::PAGE_SIZE ) );
			if ( is_wp_error( $data ) || ! isset( $data['items'] ) || ! is_array( $data['items'] ) ) {
				$last = get_option( self::INDEX_LAST );
				if ( is_array( $last ) && $last ) {
					// Portalen svarar inte. Använd senaste lyckade listan en stund.
					set_transient( self::INDEX_KEY, $last, HOUR_IN_SECONDS );
					return $last;
				}
				return is_wp_error( $data ) ? $data : new WP_Error( 'owlm_results_shape', 'Resultatportalens lyftarlista har ändrat format.' );
			}
			foreach ( $data['items'] as $item ) {
				$row = self::index_row( $item );
				if ( $row ) {
					$out[] = $row;
				}
			}
			$total = isset( $data['total'] ) ? (int) $data['total'] : 0;
			if ( count( $data['items'] ) < self::PAGE_SIZE || ( $total && $page * self::PAGE_SIZE >= $total ) ) {
				break;
			}
		}
		set_transient( self::INDEX_KEY, $out, self::INDEX_TTL );
		update_option( self::INDEX_LAST, $out, false );
		return $out;
	}

	/**
	 * En lyftare ur portalens lista i kort form, eller null.
	 */
	public static function index_row( $item ) {
		if ( ! is_array( $item ) || empty( $item['id'] ) ) {
			return null;
		}
		$name = isset( $item['first_name'], $item['last_name'] ) ? $item['first_name'] . ' ' . $item['last_name'] : (string) ( $item['name'] ?? '' );
		return array(
			(int) $item['id'],
			self::name_key( $name ),
			isset( $item['birth_year'] ) ? (int) $item['birth_year'] : 0,
			OWLM_Licenses::normalize( (string) ( $item['license'] ?? '' ) ),
		);
	}

	/**
	 * Jämförbart namn: gemener, utan accenter och extra mellanslag.
	 */
	public static function name_key( $name ) {
		$name = OWLM_Data::fold( $name );
		$name = strtr( $name, array( 'é' => 'e', 'è' => 'e', 'ü' => 'u', '-' => ' ' ) );
		return trim( preg_replace( '/\s+/', ' ', $name ) );
	}

	/**
	 * Portalens id för en lyftare.
	 *
	 * @param array $index      Från index().
	 * @param int   $birth_year 0 om okänt.
	 * @return int[]
	 */
	public static function match( array $index, $license, $first, $last, $birth_year ) {
		$license = OWLM_Licenses::normalize( $license );
		$name    = self::name_key( $first . ' ' . $last );
		$ids     = array();
		foreach ( $index as $row ) {
			list( $id, $rname, $year, $rlic ) = $row;
			if ( '' !== $license && $rlic === $license ) {
				$ids[] = $id;
				continue;
			}
			// Namn räcker bara tillsammans med födelseår, annars blir det fel person.
			if ( '' !== $name && $rname === $name && $birth_year && $year === (int) $birth_year && ( '' === $rlic || '' === $license || $rlic === $license ) ) {
				$ids[] = $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Bästa resultat för ett id i portalen.
	 *
	 * @return array|WP_Error array( snatch, cj, total, total_at, total_date )
	 */
	public static function lifter_best( $id ) {
		$key    = self::LIFTER_KEY . (int) $id;
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$data = self::get( 'lifters/' . (int) $id );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$best = self::best_of( $data );
		set_transient( $key, $best, self::LIFTER_TTL );
		return $best;
	}

	/**
	 * Räknar fram PB ur portalens svar för en lyftare. Läser "progress" och, om den saknas, "items".
	 */
	public static function best_of( array $data ) {
		$rows = array();
		foreach ( array( 'progress', 'items' ) as $field ) {
			if ( ! empty( $data[ $field ] ) && is_array( $data[ $field ] ) ) {
				$rows = $data[ $field ];
				break;
			}
		}
		$best = array( 'snatch' => null, 'cj' => null, 'total' => null, 'total_at' => '', 'total_date' => '' );
		foreach ( $rows as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$sn = self::kg( $r['best_snatch_kg'] ?? null );
			$cj = self::kg( $r['best_clean_and_jerk_kg'] ?? null );
			$to = self::kg( $r['total_kg'] ?? null );
			if ( $sn && ( null === $best['snatch'] || $sn > $best['snatch'] ) ) {
				$best['snatch'] = $sn;
			}
			if ( $cj && ( null === $best['cj'] || $cj > $best['cj'] ) ) {
				$best['cj'] = $cj;
			}
			if ( $to && ( null === $best['total'] || $to > $best['total'] ) ) {
				$best['total']      = $to;
				$best['total_at']   = (string) ( $r['competition_name'] ?? '' );
				$best['total_date'] = (string) ( $r['date'] ?? '' );
			}
		}
		$best['last'] = self::last_of( $data );
		return $best;
	}

	/**
	 * Senaste tävlingen med öppningsförsök i ryck och stöt, som förslag på startvikter.
	 *
	 * @return array|null array( name, date, snatch, cj )
	 */
	public static function last_of( array $data ) {
		$last = null;
		foreach ( (array) ( $data['items'] ?? array() ) as $r ) {
			if ( ! is_array( $r ) || empty( $r['date'] ) || empty( $r['attempts'] ) || ! is_array( $r['attempts'] ) ) {
				continue;
			}
			$open = array( 'snatch' => null, 'cj' => null );
			foreach ( $r['attempts'] as $a ) {
				if ( ! is_array( $a ) || 1 !== (int) ( $a['number'] ?? 0 ) ) {
					continue;
				}
				$lift = (string) ( $a['lift'] ?? '' );
				$key  = 'snatch' === $lift ? 'snatch' : ( 'clean_and_jerk' === $lift ? 'cj' : '' );
				if ( $key ) {
					$open[ $key ] = self::kg( $a['weight_kg'] ?? null );
				}
			}
			if ( null === $open['snatch'] && null === $open['cj'] ) {
				continue;
			}
			if ( ! $last || strcmp( (string) $r['date'], $last['date'] ) > 0 ) {
				$last = array(
					'name'   => (string) ( $r['competition_name'] ?? '' ),
					'date'   => (string) $r['date'],
					'snatch' => $open['snatch'],
					'cj'     => $open['cj'],
				);
			}
		}
		return $last;
	}

	/**
	 * Hela kilon. Portalen ger decimaler (t.ex. 85.0), fälten i anmälan är heltal.
	 */
	private static function kg( $v ) {
		if ( ! is_numeric( $v ) || (float) $v <= 0 ) {
			return null;
		}
		return (int) floor( (float) $v );
	}

	/**
	 * Tävlings-PB för en anmäld lyftare.
	 *
	 * @param string $birth Födelsedatum (YYYY-MM-DD) eller år.
	 * @return array|null|WP_Error null om lyftaren inte finns i portalen.
	 */
	public static function pb( $license, $first, $last, $birth ) {
		$index = self::index();
		if ( is_wp_error( $index ) ) {
			return $index;
		}
		$ids = self::match( $index, $license, $first, $last, (int) substr( (string) $birth, 0, 4 ) );
		if ( ! $ids ) {
			return null;
		}
		$merged = array( 'snatch' => null, 'cj' => null, 'total' => null, 'total_at' => '', 'total_date' => '', 'last' => null );
		foreach ( $ids as $id ) {
			$b = self::lifter_best( $id );
			if ( is_wp_error( $b ) ) {
				return $b;
			}
			foreach ( array( 'snatch', 'cj' ) as $k ) {
				if ( null !== $b[ $k ] && ( null === $merged[ $k ] || $b[ $k ] > $merged[ $k ] ) ) {
					$merged[ $k ] = $b[ $k ];
				}
			}
			if ( null !== $b['total'] && ( null === $merged['total'] || $b['total'] > $merged['total'] ) ) {
				$merged['total']      = $b['total'];
				$merged['total_at']   = $b['total_at'];
				$merged['total_date'] = $b['total_date'];
			}
			$bl = $b['last'] ?? null;
			if ( $bl && ( empty( $merged['last'] ) || strcmp( $bl['date'], $merged['last']['date'] ) > 0 ) ) {
				$merged['last'] = $bl;
			}
		}
		return $merged;
	}

	public static function rest_pb( WP_REST_Request $req ) {
		$pb = self::pb(
			sanitize_text_field( (string) $req->get_param( 'license' ) ),
			sanitize_text_field( (string) $req->get_param( 'first' ) ),
			sanitize_text_field( (string) $req->get_param( 'last' ) ),
			sanitize_text_field( (string) $req->get_param( 'birth' ) )
		);
		if ( is_wp_error( $pb ) ) {
			return new WP_REST_Response( array( 'found' => false, 'error' => 'Resultatportalen svarar inte just nu. Försök igen senare eller fyll i själv.' ), 200 );
		}
		if ( ! $pb || ( null === $pb['snatch'] && null === $pb['cj'] && null === $pb['total'] && empty( $pb['last'] ) ) ) {
			return new WP_REST_Response( array( 'found' => false ), 200 );
		}
		return new WP_REST_Response( array( 'found' => true ) + $pb, 200 );
	}

	/**
	 * Fyller i PB för alla lyftare i en tävling. Befintliga värden skrivs bara över om de är lägre.
	 *
	 * @return array{updated: int, missing: int, error: string}
	 */
	public static function fill_competition( $competition_id ) {
		global $wpdb;
		$t       = OWLM_Install::tables();
		$updated = 0;
		$missing = 0;
		foreach ( OWLM_Registrations::lifters_for_competition( $competition_id ) as $l ) {
			$pb = self::pb( $l->license, $l->first_name, $l->last_name, (string) $l->birth_date );
			if ( is_wp_error( $pb ) ) {
				return array( 'updated' => $updated, 'missing' => $missing, 'error' => $pb->get_error_message() );
			}
			if ( ! $pb ) {
				++$missing;
				continue;
			}
			$data = array();
			foreach ( array( 'pb_snatch' => 'snatch', 'pb_cj' => 'cj', 'pb_total' => 'total' ) as $col => $k ) {
				if ( null !== $pb[ $k ] && (int) $pb[ $k ] > (int) $l->$col ) {
					$data[ $col ] = (int) $pb[ $k ];
				}
			}
			if ( $data ) {
				$data['updated_at'] = current_time( 'mysql' );
				$wpdb->update( $t['lifters'], $data, array( 'id' => (int) $l->id ) );
				++$updated;
			}
		}
		return array( 'updated' => $updated, 'missing' => $missing, 'error' => '' );
	}
}
