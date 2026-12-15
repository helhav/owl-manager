<?php
/**
 * Kör: php tests/run.php [utfil.xlsx]
 * Bygger en exportfil med testlyftare och kontrollerar data, viktklasser och xlsx-läsning.
 */

require __DIR__ . '/bootstrap.php';

$out = $argv[1] ?? sys_get_temp_dir() . '/owlm-test-export.xlsx';

echo "Viktklasser\n";
$m = OWLM_Data::weight_classes( 'M' );
check( array_map( 'strval', array_keys( $m ) ) === array( '60', '65', '70', '75', '85', '95', '110', '+110' ), 'herrar senior från 2026-08' );
check( 111 === $m['+110'], 'plusklass får gräns + 1' );
$fy = OWLM_Data::weight_classes( 'F', true );
check( '45' === (string) array_key_first( $fy ) && isset( $fy['+77'] ), 'damer ungdom' );
update_option( 'owlm_weight_classes', array( 'M_senior' => '61, 73' ) );
check( array_map( 'strval', array_keys( OWLM_Data::weight_classes( 'M' ) ) ) === array( '61', '73', '+73' ), 'viktklasser går att ändra i inställningar' );
update_option( 'owlm_weight_classes', array() );

echo "Lagtyper och distrikt\n";
check( count( OWLM_Data::team_types() ) === 11, 'elva lagtyper som standard' );
update_option( 'owlm_team_types', "Senior herr\nMastersmix" );
check( array_values( OWLM_Data::team_types() ) === array( 'Senior herr', 'Mastersmix' ), 'lagtyper styrs av inställning' );
check( 'Västra Svealands TF' === OWLM_Data::district_for_club( 'karlstads ak' ), 'distrikt slås upp skiftlägesokänsligt' );
check( in_array( 'Stockholms TF', OWLM_Data::districts(), true ), 'distriktslistan byggs från kopplingen' );

echo "Datum\n";
check( '1990-05-17' === OWLM_Xlsx::to_date( '1990-05-17' ), 'ISO-datum' );
check( '1990-05-17' === OWLM_Xlsx::to_date( '17.05.1990' ), 'svenskt datum med punkt' );
check( '1990-05-17' === OWLM_Xlsx::to_date( '33010' ), 'Excel-serienummer' );
check( '1985-01-01' === OWLM_Xlsx::to_date( '1985' ), 'bara födelseår' );

echo "Domarnummer\n";
check( '123' === OWLM_Judges::digits( 'K1-123' ) && '123' === OWLM_Judges::digits( 'F-0123' ), 'prefix och nollor ignoreras' );

echo "Instagram\n";
check( '@havlundskan' === OWLM_Registrations::instagram( 'havlundskan' ), 'utan @' );
check( '@havlundskan' === OWLM_Registrations::instagram( 'https://www.instagram.com/havlundskan/' ), 'profillänk' );
check( '' === OWLM_Registrations::instagram( '  ' ), 'tomt' );

echo "Export\n";
$c = array(
	'id' => 1, 'title' => 'Testomgång', 'date' => '2027-02-06', 'city' => 'Stockholm', 'site' => 'Hallen',
	'organizer' => 'Stockholms TF', 'weight_mode' => OWLM_Data::MODE_CLASSES,
);
$l = static function ( $a ) {
	return (object) array_merge(
		array(
			'license' => '', 'license_status' => 'ok', 'first_name' => '', 'last_name' => '', 'club' => 'Stockholms AK',
			'birth_date' => '1990-01-01', 'gender' => 'M', 'weight_class' => '', 'snatch_decl' => 80, 'cj_decl' => 100,
			'pb_snatch' => null, 'pb_cj' => null, 'pb_total' => null, 'out_of_competition' => 0, 'coach' => '',
			'judge_nr' => '', 'district' => 'Stockholms TF',
		),
		$a
	);
};
$lifters = array(
	$l( array( 'license' => '12345', 'first_name' => 'Anna', 'last_name' => 'Åberg', 'gender' => 'F', 'weight_class' => '69', 'snatch_decl' => 70, 'cj_decl' => 88, 'pb_snatch' => 75, 'pb_cj' => 92, 'pb_total' => 165, 'coach' => 'Kim Coach' ) ),
	$l( array( 'license' => '', 'license_status' => 'ordered', 'first_name' => 'Bo', 'last_name' => 'Ek', 'weight_class' => '+110', 'snatch_decl' => 120, 'cj_decl' => 150 ) ),
	$l( array( 'license' => '67890', 'first_name' => 'Cia', 'last_name' => 'Lind', 'gender' => 'F', 'weight_class' => '57', 'out_of_competition' => 1, 'judge_nr' => 'D-55' ) ),
);
$rows = OWLM_Export::registration_rows( $c, $lifters );
check( OWLM_Export::SBDE_HEADERS === $rows[0], 'rubrikrad först som i OWLCMS egen fil' );
$a = $rows[1];
check( '12345' === $a[0] && 'Åberg' === $a[2] && 'F' === $a[6], 'licens, namn och kön' );
check( 158 === $a[10], 'anmäld total = ryck + stöt' );
check( 75 === $a[16] && 92 === $a[17] && 165 === $a[18], 'PB i ryck, stöt och total' );
check( 70 === $a[19] && 88 === $a[20], 'startvikter' );
check( '69' === $a[7], 'viktklass i kategorikolumnen' );
check( 'Kim Coach' === $a[12], 'coach' );
$b = $rows[2];
check( 'INGEN LICENS' === $b[0] && 'true' === $b[22], 'utan licens: INGEN LICENS och utom tävlan' );
check( str_contains( $b[13], 'LICENS BESTÄLLD' ), 'licens beställd flaggas' );
check( '+110' === $b[7], 'plusklass som +110' );
$cc = $rows[3];
check( 'true' === $cc[22] && str_contains( $cc[13], 'Domare D-55' ), 'utom tävlan och domarnummer' );
$c['weight_mode'] = OWLM_Data::MODE_NONE;
check( '' === OWLM_Export::registration_rows( $c, $lifters )[1][7], 'klassfast tävling: ingen viktklass' );
$c['weight_mode'] = OWLM_Data::MODE_CLASSES;

OWLM_Xlsx::write( $out, 'Athletes', $rows, array( 0 ) );
$read = OWLM_Xlsx::read_first_sheet( $out );
check( 'Membership #' === $read[0][0] && 'Åberg' === $read[1][2] && '158' === $read[1][10], 'xlsx går att läsa tillbaka' );

echo "Licensfil\n";
list( $hr, $map ) = OWLM_Licenses::find_header( $read, OWLM_Licenses::HEADERS, array( 'license', 'last_name' ) );
check( 0 === $hr && 0 === $map['license'] && 5 === $map['birth_date'] && 6 === $map['gender'], 'OWLCMS-formatet känns igen som licenslista' );

echo "\nExportfil: $out\n";
echo $GLOBALS['owlm_failures'] ? "{$GLOBALS['owlm_failures']} test misslyckades\n" : "Alla test gick igenom\n";
exit( $GLOBALS['owlm_failures'] ? 1 : 0 );
