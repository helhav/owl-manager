<?php
/**
 * Fasta listor: lagtyper, viktklasser, tävlingsformer och distrikt.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Data {

	/** Tävlingens viktläge. */
	const MODE_CLASSES = 'classes';   // Mästerskap med viktklasser.
	const MODE_NONE    = 'none';      // Ingen viktklass, t.ex. serien (sorteras på anmäld total).
	const MODE_YOUTH   = 'youth';     // Ungdomstävling med ungdomsklasser.
	const MODE_OPEN    = 'open';      // Viktklass anges men man får väga över.

	/** Anmälningsstatus på en tävling. */
	const STATUS_HIDDEN = 'hidden';
	const STATUS_OPEN   = 'open';
	const STATUS_LOCKED = 'locked';

	public static function default_kinds() {
		return implode( "\n", array( 'Serieomgång', 'Mästerskap', 'Öppen tävling', 'Annan tävling' ) );
	}

	/**
	 * Typer av tävling, t.ex. serieomgång eller mästerskap. Kan ändras under Inställningar.
	 *
	 * @return array<string,string> nyckel => etikett.
	 */
	public static function kinds() {
		$out = array();
		foreach ( self::lines( get_option( 'owlm_kinds', self::default_kinds() ) ) as $label ) {
			$out[ sanitize_title( $label ) ] = $label;
		}
		return apply_filters( 'owlm_kinds', $out );
	}

	public static function weight_modes() {
		return array(
			self::MODE_CLASSES => 'Viktklasser',
			self::MODE_NONE    => 'Ingen viktklass (t.ex. serien)',
			self::MODE_YOUTH   => 'Ungdomstävling (ungdomsklasser)',
			self::MODE_OPEN    => 'Viktklass, men man får väga över',
		);
	}

	public static function statuses() {
		return array(
			self::STATUS_HIDDEN => 'Dold',
			self::STATUS_OPEN   => 'Öppen för anmälan och ändringar',
			self::STATUS_LOCKED => 'Låst, inga fler ändringar',
		);
	}

	/**
	 * Standardlista med lagtyper (STF:s allsvenska serie). Kan ändras under Inställningar.
	 */
	public static function default_team_types() {
		return implode( "\n", array( 'Senior herr', 'Senior dam', 'Veteran herr', 'Veteran dam', 'Junior herr', 'Junior dam', 'Ungdom herr', 'Ungdom dam', 'Parlag', 'Allianslag', 'U14' ) );
	}

	/**
	 * Lagtyper som föreningen kan kryssa i att den betalat för.
	 *
	 * @return array<string,string> nyckel => etikett.
	 */
	public static function team_types() {
		$raw   = get_option( 'owlm_team_types', self::default_team_types() );
		$types = array();
		foreach ( self::lines( $raw ) as $label ) {
			$types[ sanitize_title( $label ) ] = $label;
		}
		return apply_filters( 'owlm_team_types', $types );
	}

	/**
	 * Standardgränser för viktklasser (STF från 2026-08-01). Kan ändras under Inställningar.
	 */
	public static function default_weight_classes() {
		return array(
			'M_senior' => '60, 65, 70, 75, 85, 95, 110',
			'M_youth'  => '55, 60, 65, 70, 75, 85, 95',
			'F_senior' => '49, 53, 57, 61, 69, 77, 86',
			'F_youth'  => '45, 49, 53, 57, 61, 69, 77',
		);
	}

	/**
	 * Viktklasser för kön och åldersnivå. Sista gränsen får också en plusklass.
	 *
	 * @param string $gender M eller F.
	 * @param bool   $youth  Ungdomsklasser.
	 * @return array<string,int> etikett => antagen kroppsvikt (plusklass = gräns + 1).
	 */
	public static function weight_classes( $gender, $youth = false ) {
		$key      = ( 'F' === $gender ? 'F' : 'M' ) . ( $youth ? '_youth' : '_senior' );
		$saved    = get_option( 'owlm_weight_classes', array() );
		$defaults = self::default_weight_classes();
		$raw      = ! empty( $saved[ $key ] ) ? $saved[ $key ] : $defaults[ $key ];
		$limits   = array_values( array_filter( array_map( 'intval', preg_split( '/[\s,;]+/', (string) $raw ) ) ) );
		sort( $limits );

		$out = array();
		foreach ( $limits as $limit ) {
			$out[ (string) $limit ] = $limit;
		}
		if ( $limits ) {
			$last               = end( $limits );
			$out[ '+' . $last ] = $last + 1;
		}
		return apply_filters( 'owlm_weight_classes', $out, $gender, $youth );
	}

	/** Standardval för domarlunch och allergier. Ändras per tävling. */
	const DEFAULT_LUNCH     = "Kyckling\nLax\nVegetariskt\nVeganskt";
	const DEFAULT_ALLERGIES = "Gluten\nLaktos";

	/**
	 * Tävlingens inställning för lunch till domarna.
	 *
	 * @return array{ask: bool, options: string[], allergies: string[]}
	 */
	public static function lunch_config( array $c ) {
		return array(
			'ask'       => '1' === (string) ( $c['lunch'] ?? '1' ),
			'options'   => self::lines( $c['lunch_options'] ?? self::DEFAULT_LUNCH ),
			'allergies' => self::lines( $c['allergy_options'] ?? self::DEFAULT_ALLERGIES ),
		);
	}

	/**
	 * Lunchval och allergier från ett formulär. Kryssade allergier och fritext blir en sträng.
	 *
	 * @param array  $r      Formulärrad.
	 * @param string $prefix Fältprefix, t.ex. judge_ för lyftare som dömer.
	 * @return array{0: string, 1: string} lunch, allergier.
	 */
	public static function clean_diet( array $r, $prefix = '' ) {
		$lunch = mb_substr( sanitize_text_field( (string) ( $r[ $prefix . 'lunch' ] ?? '' ) ), 0, 64 );
		if ( isset( $r[ $prefix . 'allergy' ] ) || isset( $r[ $prefix . 'allergy_other' ] ) ) {
			$items   = is_array( $r[ $prefix . 'allergy' ] ?? null ) ? $r[ $prefix . 'allergy' ] : array();
			$items[] = (string) ( $r[ $prefix . 'allergy_other' ] ?? '' );
		} else {
			$items = array( (string) ( $r[ $prefix . 'allergies' ] ?? '' ) );
		}
		return array( $lunch, self::join_allergies( $items ) );
	}

	/**
	 * Slår ihop allergier till en kommaseparerad sträng utan dubbletter.
	 */
	public static function join_allergies( array $items ) {
		$out = array();
		foreach ( $items as $item ) {
			foreach ( explode( ',', sanitize_text_field( (string) $item ) ) as $part ) {
				$part = trim( $part );
				if ( '' !== $part && ! isset( $out[ mb_strtolower( $part ) ] ) ) {
					$out[ mb_strtolower( $part ) ] = $part;
				}
			}
		}
		return mb_substr( implode( ', ', $out ), 0, 255 );
	}

	/**
	 * Delar sparade allergier i kryssade val och övrig fritext.
	 *
	 * @return array{0: string[], 1: string} valda alternativ, övrigt.
	 */
	public static function split_allergies( $saved, array $options ) {
		$picked = array();
		$other  = array();
		$lower  = array();
		foreach ( $options as $opt ) {
			$lower[ mb_strtolower( $opt ) ] = $opt;
		}
		foreach ( array_filter( array_map( 'trim', explode( ',', (string) $saved ) ), 'strlen' ) as $part ) {
			if ( isset( $lower[ mb_strtolower( $part ) ] ) ) {
				$picked[] = $lower[ mb_strtolower( $part ) ];
			} else {
				$other[] = $part;
			}
		}
		return array( $picked, implode( ', ', $other ) );
	}

	/**
	 * Delar text i rader och tar bort tomma.
	 */
	public static function lines( $raw ) {
		return array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) $raw ) ), 'strlen' ) );
	}

	/**
	 * Distrikt som finns i kopplingen förening => distrikt.
	 */
	public static function districts() {
		$raw = get_option( 'owlm_club_districts', self::default_club_districts() );
		$out = array();
		foreach ( self::lines( $raw ) as $line ) {
			$parts = array_map( 'trim', explode( '=', $line, 2 ) );
			if ( 2 === count( $parts ) && '' !== $parts[1] ) {
				$out[ $parts[1] ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Förvald koppling förening => distrikt. Kan ändras under Inställningar.
	 */
	public static function default_club_districts() {
		$map = array(
			'Stockholms TF'       => 'Allmänna SK, Become an Athlete SS, Bettna AIS, Birka AK, Hägersten TLK, Klova TLK, Lagrets Lyftare AK, Solids TLS, Nordic AK, Nyköpings AK, Rosenlunds AF, Sigtuna AK, Spårvägens TLK, Stockholms AK, Sundbybergs TK, Södertälje AK, TK Södertälje Lyftarna, Upsala TK, Upsala TLK, Vallentuna SF, Vallentuna TLK, Väsby AK',
			'Södra Norrlands TF'  => 'Bergsjö AK, Enångers AK, Kramfors Alliansen, Sandvikens AK, Sundsvalls AK',
			'Västra Svealands TF' => 'Borlänge AK, Karlstads AK, Lugnet & Kristinegymnasiets IF, Mora AK, Vikmanshyttans AK, Örebro City\'s TLK, Örebro KK',
			'Västra Götalands TF' => 'Borås AK, Crossfit Gothenburg, Fysiken AK, Mariestads AIF, Mossebergs AK, Skara AK, TLK Lidköping, Vagnhallen AK',
			'Södra Götalands TF'  => 'Jönköpings AK, Kalmar AK, Linköpings AK, Linné AK, Norrköpings AK, När IF, Olofströms FK, Ronneby AK, Visby AK, Värnamo AK, Växjö AK',
			'Skåne-Hallands TF'   => 'C4 KS, HAK Greppet, KK Eleiko, Klippans KK, Landskrona AK, Malmö LK, Sörby BoIS, Trelleborgs ABK',
			'Norrbottens TF'      => 'Kiruna AIF, Malmbergets AIF, Luleå AK',
			'Västerbottens TF'    => 'Garaget AK, IFK Umeå, Skellefteå TLK, Vilhelmina TLK',
		);
		$lines = array();
		foreach ( $map as $district => $clubs ) {
			foreach ( array_map( 'trim', explode( ',', $clubs ) ) as $club ) {
				$lines[] = $club . ' = ' . $district;
			}
		}
		return implode( "\n", $lines );
	}

	/**
	 * Slår upp distrikt för en förening, skiftlägesokänsligt.
	 */
	public static function district_for_club( $club ) {
		static $map = null;
		if ( null === $map ) {
			$map = array();
			$raw = get_option( 'owlm_club_districts', self::default_club_districts() );
			foreach ( self::lines( $raw ) as $line ) {
				$parts = array_map( 'trim', explode( '=', $line, 2 ) );
				if ( 2 === count( $parts ) && '' !== $parts[0] ) {
					$map[ self::fold( $parts[0] ) ] = $parts[1];
				}
			}
		}
		$key = self::fold( $club );
		return $map[ $key ] ?? '';
	}

	/**
	 * Föreningarna i inställningen, grupperade per distrikt och sorterade.
	 *
	 * @return array<string, string[]> distrikt => föreningar
	 */
	public static function clubs_by_district() {
		$out = array();
		foreach ( self::lines( get_option( 'owlm_club_districts', self::default_club_districts() ) ) as $line ) {
			$parts = array_map( 'trim', explode( '=', $line, 2 ) );
			if ( '' === $parts[0] ) {
				continue;
			}
			$district           = ( $parts[1] ?? '' ) !== '' ? $parts[1] : 'Övriga';
			$out[ $district ][] = $parts[0];
		}
		foreach ( $out as &$clubs ) {
			$clubs = array_values( array_unique( $clubs ) );
			sort( $clubs, SORT_NATURAL | SORT_FLAG_CASE );
		}
		unset( $clubs );
		return $out;
	}

	/**
	 * Föreningens namn som det står i listan, om det finns där. Annars som det skrevs.
	 */
	public static function canonical_club( $club ) {
		$key = self::fold( $club );
		if ( '' === $key ) {
			return '';
		}
		foreach ( self::clubs_by_district() as $clubs ) {
			foreach ( $clubs as $name ) {
				if ( self::fold( $name ) === $key ) {
					return $name;
				}
			}
		}
		return trim( preg_replace( '/\s+/', ' ', (string) $club ) );
	}

	/**
	 * Lägger till föreningar som saknas i listan. Befintliga rader ändras inte.
	 *
	 * @param array<string,string> $pairs förening => distrikt, gärna versaler som i STF:s fil.
	 * @return int Antal nya föreningar.
	 */
	public static function merge_clubs( array $pairs ) {
		$raw   = (string) get_option( 'owlm_club_districts', self::default_club_districts() );
		$known = array();
		foreach ( self::lines( $raw ) as $line ) {
			$known[ self::fold( explode( '=', $line, 2 )[0] ) ] = true;
		}
		$new = array();
		foreach ( $pairs as $club => $district ) {
			$key = self::fold( $club );
			if ( '' === $key || isset( $known[ $key ] ) ) {
				continue;
			}
			$known[ $key ] = true;
			$new[]         = self::nice_name( $club ) . ' = ' . self::district_name( $district );
		}
		if ( $new ) {
			sort( $new, SORT_NATURAL | SORT_FLAG_CASE );
			update_option( 'owlm_club_districts', rtrim( $raw ) . "\n" . implode( "\n", $new ) );
		}
		return count( $new );
	}

	/**
	 * Distriktets namn som det redan står i listan, annars snyggat från versaler.
	 */
	public static function district_name( $district ) {
		$key = self::fold( $district );
		foreach ( array_keys( self::clubs_by_district() ) as $name ) {
			if ( self::fold( $name ) === $key ) {
				return $name;
			}
		}
		return self::nice_name( $district );
	}

	/**
	 * "ALLMÄNNA SK" blir "Allmänna SK". Korta förkortningar som SK, TLK och IF behålls i versaler.
	 */
	public static function nice_name( $text ) {
		$text = trim( preg_replace( '/\s+/', ' ', (string) $text ) );
		if ( $text !== mb_strtoupper( $text ) ) {
			return $text; // Redan blandade bokstäver, lita på stavningen.
		}
		$words = explode( ' ', $text );
		foreach ( $words as $i => $w ) {
			$letters = preg_replace( '/[^\p{L}]/u', '', $w );
			// Förkortningar: utan vokaler (AK, TLK, SK) eller vanliga idrottsförkortningar.
			$abbrev  = '' !== $letters && ( ! preg_match( '/[AEIOUYÅÄÖ]/u', $letters ) || in_array( $letters, array( 'AK', 'IF', 'IFK', 'IK', 'IS', 'AIK', 'AIF', 'AIS', 'AF', 'ABK', 'HAK', 'GIF', 'OK', 'BOIS', 'SAIK' ), true ) );
			if ( ! $abbrev ) {
				$words[ $i ] = mb_convert_case( mb_strtolower( $w ), MB_CASE_TITLE );
			}
		}
		return implode( ' ', $words );
	}

	public static function fold( $text ) {
		return mb_strtolower( trim( preg_replace( '/\s+/', ' ', (string) $text ) ) );
	}
}
