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

echo "Grupper\n";
$pl = array();
for ( $i = 1; $i <= 23; $i++ ) {
	$pl[] = array( 'id' => $i, 'gender' => 'F', 'total' => 300 - $i );
}
for ( $i = 24; $i <= 35; $i++ ) {
	$pl[] = array( 'id' => $i, 'gender' => 'M', 'total' => $i * 5 );
}
$gs = OWLM_Schedule::default_settings();
$groups = OWLM_Schedule::plan_groups( $pl, $gs );
check( array( 'F1', 'M1', 'F2', 'M2', 'F3' ) === array_column( $groups, 'name' ), 'varannan dam- och herrgrupp' );
check( array( 7, 6, 8, 6, 8 ) === array_map( static fn( $g ) => count( $g['lifter_ids'] ), $groups ), '23 damer blir 7+8+8, 12 herrar 6+6' );
check( 23 === $groups[0]['lifter_ids'][0], 'lägst anmäld total i första gruppen' );
check( 1 === end( $groups[4]['lifter_ids'] ), 'högst total sist' );
$gs['order'] = 'women_first';
check( array( 'F1', 'F2', 'F3', 'M1', 'M2' ) === array_column( OWLM_Schedule::plan_groups( $pl, $gs ), 'name' ), 'damer först' );

$gs['first_start'] = '2027-02-06T09:00';
$times = OWLM_Schedule::plan_times( array( 10, 7, 8 ), $gs );
check( '2027-02-06 09:00' === $times[0]['parade_at'] && '2027-02-06 09:10' === $times[0]['start_at'], 'första defilering 09.00, tävlingsstart 09.10' );
check( '2027-02-06 07:10' === $times[0]['weighin_at'], 'invägningen räknas från tävlingsstarten' );
check( '2027-02-06 10:40' === $times[1]['start_at'] && '2027-02-06 10:30' === $times[1]['parade_at'], '10 lyftare × 9 min från start till nästa start, paus och defilering ingår' );
check( '2027-02-06 11:45' === $times[2]['start_at'], 'avrundas uppåt till 5 minuter (11:43 blir 11:45)' );
check( '2027-02-06 08:50' === OWLM_Schedule::parade_at( '2027-02-06 09:00:00', array( 'parade_before' => 10 ) ), 'defilering 10 minuter före en handskriven starttid' );
$t15 = OWLM_Schedule::plan_times( array( 6 ), array_merge( $gs, array( 'parade_before' => 15 ) ) );
check( '2027-02-06 09:15' === $t15[0]['start_at'], 'tiden mellan defilering och start går att ställa' );
check( '2027-02-06 08:00' === OWLM_Schedule::follow_weighin( '2027-02-06 09:10:00', '2027-02-06 07:10:00', '2027-02-06 10:00', '2027-02-06 07:10' ), 'invägningen följer med när starttiden ändras för hand' );
check( '2027-02-06 06:40' === OWLM_Schedule::follow_weighin( '2027-02-06 09:10:00', '2027-02-06 07:10:00', '2027-02-06 08:40', '2027-02-06 07:10' ), 'även bakåt' );
check( '2027-02-06 07:30' === OWLM_Schedule::follow_weighin( '2027-02-06 09:10:00', '2027-02-06 07:10:00', '2027-02-06 10:00', '2027-02-06 07:30' ), 'en invägning som ändrats för hand ligger kvar' );
$up = OWLM_Schedule::upgrade_settings( array( 'pause' => 10, 'minutes_per_lifter' => 8 ) );
check( ! isset( $up['pause'] ) && 8 === $up['minutes_per_lifter'] && 10 === $up['parade_before'], 'gammal paus i sparade inställningar räknas inte längre' );
check( '' === OWLM_Schedule::plan_times( array( 5 ), array_merge( $gs, array( 'first_start' => '' ) ) )[0]['start_at'], 'utan starttid blir tiderna tomma' );

echo "Klovare\n";
$sess  = array(
	array( 'id' => 1, 'clubs' => array( 'A', 'B' ) ),
	array( 'id' => 2, 'clubs' => array( 'C' ) ),
	array( 'id' => 3, 'clubs' => array( 'A', 'D' ) ),
	array( 'id' => 4, 'clubs' => array() ),
);
$plan  = OWLM_Schedule::plan_loaders( $sess, array( 'A', 'B', 'C', 'D' ), 4, 2 );
check( 4 === array_sum( $plan[1] ) && 2 === count( $plan[1] ), 'fyra klovare från två föreningar' );
check( ! isset( $plan[1]['A'] ) && ! isset( $plan[1]['B'] ), 'inga klovare från föreningar som lyfter i gruppen' );
check( ! isset( $plan[3]['A'] ) && ! isset( $plan[3]['D'] ), 'samma i grupp 3' );
$tot = array();
foreach ( $plan as $p ) {
	foreach ( $p as $club => $n ) {
		$tot[ $club ] = ( $tot[ $club ] ?? 0 ) + $n;
	}
}
check( 4 === count( $tot ) && max( $tot ) - min( $tot ) <= 2, 'passen sprids jämnt: ' . json_encode( $tot ) );
check( array( 'A' => 3 ) === OWLM_Schedule::plan_loaders( array( array( 'id' => 9, 'clubs' => array( 'A' ) ) ), array( 'A' ), 3, 5 )[9], 'bara en förening: den får ta passet ändå' );

// Sex grupper. E har många i sista gruppen, F i första. Alla klovar ett pass.
$s6   = array(
	array( 'id' => 1, 'lifters' => array( 'F' => 4, 'A' => 2 ) ),
	array( 'id' => 2, 'lifters' => array( 'B' => 3 ) ),
	array( 'id' => 3, 'lifters' => array( 'C' => 3 ) ),
	array( 'id' => 4, 'lifters' => array( 'D' => 3 ) ),
	array( 'id' => 5, 'lifters' => array( 'A' => 1 ) ),
	array( 'id' => 6, 'lifters' => array( 'E' => 6 ) ),
);
$p6   = OWLM_Schedule::plan_loaders( $s6, array( 'A', 'B', 'C', 'D', 'E', 'F' ), 2, 2 );
$when = array();
foreach ( $p6 as $sid => $p ) {
	foreach ( array_keys( $p ) as $club ) {
		$when[ $club ] = $sid;
	}
}
check( 6 === count( $when ), 'alla sex föreningar får ett pass: ' . json_encode( $when ) );
check( 1 === $when['E'], 'föreningen med många i sista gruppen klovar första gruppen' );
check( $when['F'] > 1 && $when['B'] > 2 && $when['C'] > 3, 'de som redan tävlat klovar efter sin grupp' );
check( 2 !== $when['C'] && 3 !== $when['D'], 'ingen klovar gruppen direkt före sin egen när det finns andra' );
$p2 = OWLM_Schedule::plan_loaders( array( array( 'id' => 1, 'lifters' => array( 'A' => 5, 'B' => 5 ) ), array( 'id' => 2, 'lifters' => array( 'A' => 1, 'B' => 1 ) ) ), array( 'A', 'B' ), 2, 2 );
check( 2 === array_sum( $p2[1] ) && 2 === array_sum( $p2[2] ), 'ingen förening är helt ledig: förslag ändå' );

echo "Domarschema\n";
$pool = array(
	array( 'label' => 'HAGMAN Elisabeth K1-007', 'rank' => 4, 'lifts_in' => array() ),
	array( 'label' => 'HAVLUND Helena F-279', 'rank' => 2, 'lifts_in' => array() ),
	array( 'label' => 'NYQVIST Lisa D-401', 'rank' => 1, 'lifts_in' => array( 2 ) ),
	array( 'label' => 'KLING Patrick D-369', 'rank' => 1, 'lifts_in' => array() ),
	array( 'label' => 'MÅRD Christina D-391', 'rank' => 1, 'lifts_in' => array() ),
	array( 'label' => 'BERG Johan D-403', 'rank' => 1, 'lifts_in' => array() ),
);
$ses = array(
	array( 'id' => 1, 'weighin_at' => '2027-02-06 07:45', 'officials' => array() ),
	array( 'id' => 2, 'weighin_at' => '2027-02-06 07:45', 'officials' => array( 'announcer' => 'KLING Patrick D-369' ) ),
	array( 'id' => 3, 'weighin_at' => '2027-02-06 11:00', 'officials' => array() ),
);
$roles = array( 'ref2', 'ref1', 'ref3', 'marshal', 'announcer', 'weighin1' );
$op = OWLM_Schedule::plan_officials( $ses, $pool, $roles );
check( 'HAGMAN Elisabeth K1-007' === $op[1]['ref2'], 'huvuddomare från högsta kategorin' );
check( ! in_array( 'NYQVIST Lisa D-401', $op[2], true ), 'ingen dömer sin egen grupp' );
check( 'KLING Patrick D-369' === $op[2]['announcer'], 'det som redan är ifyllt ligger kvar' );
foreach ( $op as $sid => $a ) {
	unset( $a['weighin1'] );
	check( count( $a ) === count( array_unique( $a ) ), "grupp $sid: ingen har två roller vid flaket" );
}
check( $op[1]['weighin1'] === $op[2]['weighin1'], 'samma invägningstid ger samma invägningsdomare' );
$cnt = array_count_values( array_merge( ...array_map( 'array_values', $op ) ) );
check( max( $cnt ) - min( $cnt ) <= 2, 'passen sprids jämnt: ' . json_encode( $cnt, JSON_UNESCAPED_UNICODE ) );
check( 4 === OWLM_Schedule::rank( 'K1-007' ) && 2 === OWLM_Schedule::rank( 'F-279' ) && 1 === OWLM_Schedule::rank( 'D-389' ) && 2 === OWLM_Schedule::rank( '279', 'Förbundsdomare' ), 'domarkategorier' );
check( 'HAVLUND Helena F-279' === OWLM_Schedule::label( 'Helena', 'Havlund', 'F-279' ), 'namn som i körschemat' );

echo "Domare: invägningen krockar inte\n";
$wx  = array(
	array( 'id' => 1, 'weighin_at' => '2027-02-06 07:10', 'start_at' => '2027-02-06 09:10' ),
	array( 'id' => 2, 'weighin_at' => '2027-02-06 08:40', 'start_at' => '2027-02-06 10:40' ),
	array( 'id' => 3, 'weighin_at' => '2027-02-06 10:10', 'start_at' => '2027-02-06 12:10' ),
);
$win = OWLM_Schedule::windows( $wx, array( 1 => 10, 2 => 10, 3 => 10 ), array( 'weighin_length' => 60, 'parade_before' => 10, 'minutes_per_lifter' => 9 ) );
check( array( '2027-02-06 10:30', '2027-02-06 12:00' ) === $win[2]['group'] && array( '2027-02-06 10:10', '2027-02-06 11:10' ) === $win[3]['weighin'], 'grupptid från defilering till nästa defilering, invägning en timme' );
$wp = array(
	array( 'label' => 'A D-1', 'rank' => 1, 'lifts_in' => array(), 'blocked' => array() ),
	array( 'label' => 'B D-2', 'rank' => 1, 'lifts_in' => array( 3 ), 'blocked' => array( 3 => 'x', 2 => 'x' ) ),
);
$ws = array_map( static fn( $x ) => $x + array( 'officials' => array() ), $wx );
$wo = OWLM_Schedule::plan_officials( $ws, $wp, array( 'ref1', 'weighin1' ), $win );
check( 'A D-1' === $wo[2]['ref1'], 'A dömer M1' );
check( empty( $wo[3]['weighin1'] ), 'ingen kan väga in F2: A dömer M1 och B vägs in själv, rollen lämnas tom' );
check( empty( $wo[2]['weighin1'] ) || $wo[2]['weighin1'] !== $wo[1]['ref1'], 'den som dömer F1 väger inte in M1 samtidigt' );
$ws[1]['officials'] = array( 'ref1' => 'A D-1' );
$ws[2]['officials'] = array( 'weighin1' => 'A D-1' );
$cl = OWLM_Schedule::find_clashes( $ws, $wp, $win );
check( 2 === count( $cl ) && 'weighin1' === $cl[1]['role'] && 'ref1:2' === $cl[1]['with'], 'krock som satts för hand hittas: ' . json_encode( $cl ) );
$ws[1]['officials'] = array();
$ws[2]['officials'] = array( 'weighin1' => 'B D-2' );
$cl = OWLM_Schedule::find_clashes( $ws, $wp, $win );
check( 1 === count( $cl ) && 'own:vägs in:3' === $cl[0]['with'], 'invägning medan man själv vägs in hittas' );
$ws[2]['officials'] = array();
$ws[0]['weighin_at'] = $ws[1]['weighin_at'] = '2027-02-06 07:10';
$win2 = OWLM_Schedule::windows( $ws, array( 1 => 10, 2 => 10, 3 => 10 ), array( 'weighin_length' => 60 ) );
$ws[0]['officials'] = array( 'weighin1' => 'A D-1' );
$ws[1]['officials'] = array( 'weighin1' => 'A D-1' );
check( array() === OWLM_Schedule::find_clashes( $ws, $wp, $win2 ), 'gemensam invägning för två grupper är ingen krock' );
$ws[1]['officials'] = array( 'weighin2' => 'A D-1' );
check( array() === OWLM_Schedule::find_clashes( $ws, $wp, $win2 ), 'invägning 1 i ena och invägning 2 i andra gruppen vid gemensam invägning är ingen krock' );
$ws[1]['officials'] = array( 'weighin1' => 'A D-1', 'weighin2' => 'A D-1' );
check( 2 <= count( OWLM_Schedule::find_clashes( $ws, $wp, $win2 ) ), 'två invägningsroller i samma grupp är en krock' );

echo "Domare: egen grupp, grupper intill och tid på dagen\n";
$sx4 = array(
	array( 'id' => 11, 'start_at' => '2027-02-06 09:00:00' ),
	array( 'id' => 12, 'start_at' => '2027-02-06 10:30:00' ),
	array( 'id' => 13, 'start_at' => '2027-02-06 12:30:00' ),
	array( 'id' => 14, 'start_at' => '2027-02-06 14:00:00' ),
);
$b = OWLM_Schedule::blocked_sessions( array( 'lifts_in' => array( 12 ), 'slot' => 'day' ), $sx4, true, '12:00' );
check( array( 11, 12 ) === array_keys( $b ) && 'lyfter i gruppen' === $b[12] && 'lyfter i gruppen efter' === $b[11], 'egen grupp och gruppen före spärras, gruppen efter går bra' );
$b = OWLM_Schedule::blocked_sessions( array( 'lifts_in' => array( 12 ), 'slot' => 'day' ), $sx4, false, '12:00' );
check( array( 12 ) === array_keys( $b ), 'utan vila spärras bara egen grupp' );
$b = OWLM_Schedule::blocked_sessions( array( 'lifts_in' => array(), 'slot' => 'am' ), $sx4, true, '12:00' );
check( array( 13, 14 ) === array_keys( $b ) && 'kan bara på förmiddagen' === $b[13], 'förmiddag spärrar grupper från 12.00' );
$b = OWLM_Schedule::blocked_sessions( array( 'lifts_in' => array(), 'slot' => 'pm' ), $sx4, true, '13:00' );
check( array( 11, 12, 13 ) === array_keys( $b ), 'eftermiddag följer inställt klockslag' );
check( 'day' === OWLM_Schedule::clean_slot( 'kväll' ) && 'pm' === OWLM_Schedule::clean_slot( 'pm' ), 'okänt tidsval blir hela dagen' );
$pool4 = array(
	array( 'label' => 'A K1-1', 'rank' => 4, 'lifts_in' => array(), 'blocked' => array( 13 => 'x', 14 => 'x' ) ),
	array( 'label' => 'B F-2', 'rank' => 2, 'lifts_in' => array(), 'blocked' => array( 11 => 'x', 12 => 'x' ) ),
	array( 'label' => 'C D-3', 'rank' => 1, 'lifts_in' => array(), 'blocked' => array() ),
	array( 'label' => 'D D-4', 'rank' => 1, 'lifts_in' => array(), 'blocked' => array() ),
);
$ses4 = array_map( static fn( $x ) => array( 'id' => $x['id'], 'weighin_at' => '', 'officials' => array() ), $sx4 );
$op4  = OWLM_Schedule::plan_officials( $ses4, $pool4, array( 'ref2', 'ref1', 'ref3' ) );
check( in_array( 'A K1-1', $op4[11], true ) && ! in_array( 'A K1-1', $op4[13], true ) && ! in_array( 'A K1-1', $op4[14], true ), 'förmiddagsdomare bara på förmiddagen' );
check( ! in_array( 'B F-2', $op4[11], true ) && in_array( 'B F-2', $op4[14], true ), 'eftermiddagsdomare bara på eftermiddagen' );
$st = OWLM_Schedule::sanitize_settings( array( 'midday' => '25:99' ) );
check( '12:00' === $st['midday'] && 0 === $st['rest_adjacent'], 'ogiltigt klockslag blir 12:00, vila av när rutan inte är ikryssad' );

echo "Gruppblad till OWLCMS\n";
$sx = array(
	(object) array( 'id' => 5, 'name' => 'F1', 'platform' => 'A', 'description' => '', 'weighin_at' => '2027-02-06 07:45:00', 'start_at' => '2027-02-06 09:00:00', 'officials' => array( 'ref2' => 'HAGMAN Elisabeth K1-007', 'weighin1' => 'HAVLUND Helena F-279', 'marshal' => 'BERG Johan D-403' ), 'loaders' => array( 'A' => 2 ) ),
);
$sr = OWLM_Export::session_rows( $sx );
check( 'Session' === $sr[1][0] && 'Weigh-in Time' === $sr[1][3] && 'Referee 2' === $sr[1][15], 'rubriker som OWLCMS egen fil på rad 2' );
check( 'F1' === $sr[2][0] && '2027-02-06 07:45' === $sr[2][3] && '2027-02-06 09:00' === $sr[2][4], 'grupp och tider' );
check( 'HAGMAN Elisabeth K1-007' === $sr[2][15] && 'HAVLUND Helena F-279' === $sr[2][5] && 'BERG Johan D-403' === $sr[2][8], 'domare på rätt kolumn' );
$lifters[0]->session_id = 5;
$rr = OWLM_Export::registration_rows( $c, $lifters, array( 5 => 'F1' ) );
check( 'F1' === $rr[1][11] && '' === $rr[2][11], 'Session i lyftarbladet' );
$book = OWLM_Export::schedule_sheets( $c, $sx, $lifters, array( (object) array( 'club' => 'Stockholms AK', 'contact_name' => 'Kim', 'contact_phone' => '070', 'email' => 'k@x.se' ) ), array(), array( 'ref2', 'weighin1' ) );
check( array( 'Körschema', 'Domare', 'Klovare', 'Lyftare', 'Kontakter' ) === array_column( $book, 'title' ), 'körschemat har fem flikar' );
check( array( 'F1', '07:45', '08:50', '09:00', 1, 'HAGMAN Elisabeth K1-007', 'HAVLUND Helena F-279', 'A 2' ) === $book[0]['rows'][4], 'översiktsraden för F1 med defilering 10 min före start' );
$tmp2 = tempnam( sys_get_temp_dir(), 'owlm' ) . '.xlsx';
OWLM_Xlsx::write_book( $tmp2, array( array( 'title' => 'Athletes', 'rows' => $rr ), array( 'title' => 'Sessions', 'rows' => $sr ) ) );
$zip = new ZipArchive();
$zip->open( $tmp2 );
check( false !== $zip->getFromName( 'xl/worksheets/sheet2.xml' ) && str_contains( $zip->getFromName( 'xl/workbook.xml' ), 'name="Sessions"' ), 'xlsx med två blad' );
$zip->close();

echo "Mall per tävlingstyp\n";
$tpl = OWLM_Competitions::make_template(
	array( 'date' => '2027-02-05', 'status' => 'open', 'kind' => 'serieomgang', 'price' => '250', 'site' => 'CrossFit Kinetics', 'weight_mode' => 'classes', 'officials' => '1' ),
	array( 'group_size' => 10, 'first_start' => '2027-02-06 09:00', 'published' => 1, 'minutes_per_lifter' => 9 )
);
check( '250' === $tpl['price'] && 'CrossFit Kinetics' === $tpl['site'] && 'classes' === $tpl['weight_mode'], 'pris, plats och viktklasser följer med' );
check( ! isset( $tpl['date'] ) && ! isset( $tpl['status'] ) && ! isset( $tpl['kind'] ), 'datum och status följer inte med' );
check( 10 === $tpl['schedule']['group_size'] && ! isset( $tpl['schedule']['first_start'] ) && ! isset( $tpl['schedule']['published'] ), 'körschemats inställningar utan starttid' );
OWLM_Competitions::save_template( 'serieomgang', $tpl );
check( '250' === OWLM_Competitions::template( 'serieomgang' )['price'], 'mallen sparas per typ' );
OWLM_Competitions::save_template( 'finns-inte', $tpl );
check( null === OWLM_Competitions::template( 'finns-inte' ), 'okänd typ sparas inte' );
OWLM_Competitions::delete_template( 'serieomgang' );
check( null === OWLM_Competitions::template( 'serieomgang' ), 'mallen kan tas bort' );

echo "Bekräftelsemejl\n";
$mail = OWLM_Account::confirmation_text(
	(object) array( 'club' => 'Spårvägens TLK' ),
	array( 'title' => 'Allsvenska serien omgång 1', 'date' => '2027-02-06', 'site' => 'CrossFit Kinetics' ),
	array(
		array( 'first_name' => 'Anna', 'last_name' => 'Berg', 'weight_class' => '63', 'snatch_decl' => 60, 'cj_decl' => 75 ),
		array( 'first_name' => 'Bo', 'last_name' => 'Ek', 'weight_class' => '', 'snatch_decl' => '', 'cj_decl' => '' ),
	),
	'https://exempel.se/anmalan/?owlm_tavling=748',
	'https://exempel.se/wp-login.php?action=lostpassword'
);
check( str_contains( $mail, 'Spårvägens TLK till Allsvenska serien omgång 1' ), 'förening och tävling i mejlet' );
check( str_contains( $mail, 'Anmälda lyftare (2)' ) && str_contains( $mail, '- Anna Berg, 63 kg, ryck 60 / stöt 75' ) && str_contains( $mail, '- Bo Ek' ), 'lyftarna listas' );
check( str_contains( $mail, '?owlm_tavling=748' ) && str_contains( $mail, 'lostpassword' ), 'länk för att ändra och glömt lösenord' );
check( isset( OWLM_Account::messages()['exists'] ), 'felkoder har text' );
check( ! str_contains( $mail, 'inte betald' ), 'betald anmälan nämner inte betalning' );
$pay  = array( 'unpaid' => 2, 'amount' => 500.0, 'pay_url' => 'https://exempel.se/?owlm_betala=5', 'invoices' => array() );
$mail = OWLM_Account::confirmation_text( (object) array( 'club' => 'Testklubben' ), array( 'title' => 'Omg 1', 'date' => '', 'site' => '' ), array(), 'u', 'l', $pay );
check( str_contains( $mail, 'inte betald än' ) && str_contains( $mail, '500 kr' ) && str_contains( $mail, 'owlm_betala=5' ), 'obetald anmälan: belopp och betallänk i mejlet' );
$pay['invoices'] = array( array( 'number' => 'ANM-12', 'amount' => 500.0, 'due' => '2027-01-04', 'url' => 'https://exempel.se/faktura', 'overdue' => false, 'qty' => 2 ) );
$lines = implode( "\n", OWLM_Account::payment_lines( $pay ) );
check( str_contains( $lines, 'ANM-12' ) && ! str_contains( $lines, 'owlm_betala' ), 'fakturerade platser ger fakturalänk i stället för betallänk' );
check( OWLM_Account::pay_reminder_due( '2026-12-27', '2026-12-24', '2026-12-23', 0, '' ), 'påminnelse två dagar efter anmälan' );
check( ! OWLM_Account::pay_reminder_due( '2026-12-25', '2026-12-24', '2026-12-23', 0, '' ), 'ingen påminnelse samma vecka som anmälan sparades' );
check( ! OWLM_Account::pay_reminder_due( '2026-12-30', '2026-12-20', '2026-12-23', 0, '' ), 'gamla anmälningar påminns aldrig' );
check( ! OWLM_Account::pay_reminder_due( '2027-01-01', '2026-12-24', '2026-12-23', 1, '2026-12-27' ) && OWLM_Account::pay_reminder_due( '2027-01-03', '2026-12-24', '2026-12-23', 1, '2026-12-27' ), 'sedan en gång i veckan' );
check( ! OWLM_Account::pay_reminder_due( '2027-02-01', '2026-12-24', '2026-12-23', 3, '2027-01-10' ), 'högst tre påminnelser' );

echo "Föreningslista\n";
$by = OWLM_Data::clubs_by_district();
check( in_array( 'Spårvägens TLK', $by['Stockholms TF'] ?? array(), true ), 'föreningar grupperas per distrikt' );
check( 'Spårvägens TLK' === OWLM_Data::canonical_club( '  spårvägens   tlk ' ), 'stavning rättas till listans namn' );
check( 'Ny Klubb AK' === OWLM_Data::canonical_club( 'Ny Klubb AK' ), 'okänd förening behålls' );
check( 'Hägersten TLK' === OWLM_Account::posted_club( array( 'club_pick' => 'Hägersten TLK' ) ), 'vald förening' );
check( 'Egen IF' === OWLM_Account::posted_club( array( 'club_pick' => '__annan', 'club_other' => 'Egen IF' ) ), 'annan förening' );
check( '' === OWLM_Account::posted_club( array( 'club_pick' => '__annan', 'club_other' => ' ' ) ), 'tom annan förening godtas inte' );

echo "STF:s licensfiler\n";
check( 'Allmänna SK' === OWLM_Data::nice_name( 'ALLMÄNNA SK' ), 'versaler blir snyggt namn' );
check( 'IFK Umeå' === OWLM_Data::nice_name( 'IFK UMEÅ' ) && 'När IF' === OWLM_Data::nice_name( 'NÄR IF' ), 'förkortningar behålls' );
check( 'Crossfit Gothenburg' === OWLM_Data::nice_name( 'Crossfit Gothenburg' ), 'blandad stavning lämnas' );
check( 'Stockholms TF' === OWLM_Data::district_name( 'STOCKHOLMS TF' ), 'distrikt matchas mot listan' );
check( OWLM_Licenses::looks_like_district( 'STOCKHOLMS TF' ) && ! OWLM_Licenses::looks_like_district( 'Anna Coach' ), 'distrikt i coach-kolumnen' );
check( 'Förbundsdomare' === OWLM_Judges::level_label( 'National', 'F-088' ) && 'Internationell kat. 1' === OWLM_Judges::level_label( 'IWF 1', 'K1-1' ), 'OWLCMS-nivåer översätts' );
check( 'Distriktsdomare' === OWLM_Judges::level_label( '', 'D-12' ), 'nivå från domarnumret' );
$before = OWLM_Data::clubs_by_district();
$added  = OWLM_Data::merge_clubs( array( 'SPÅRVÄGENS TLK' => 'STOCKHOLMS TF', 'NYA KLUBBEN AK' => 'STOCKHOLMS TF' ) );
check( 1 === $added && in_array( 'Nya Klubben AK', OWLM_Data::clubs_by_district()['Stockholms TF'], true ), 'bara saknade föreningar läggs till' );

echo "Sök i licenslistan\n";
$pub = OWLM_Licenses::public_row( (object) array( 'license' => 'STF000007', 'first_name' => 'ANNA-KARIN', 'last_name' => 'BERGKVIST', 'club' => 'SPÅRVÄGENS TLK', 'gender' => 'F', 'birth_date' => '2000-08-22' ) );
check( 'Anna-Karin' === $pub['first_name'] && 'Bergkvist' === $pub['last_name'] && 'Spårvägens TLK' === $pub['club'], 'snygga namn i träfflistan' );
check( '2000' === $pub['birth_year'] && ! isset( $pub['birth_date'] ), 'bara födelseår i träfflistan' );

echo "Testtävling från körschema\n";
$sheets = array(
	'Körschema'       => array( 0 => array( '', '', 'Serietävling 4 - 2026' ), 6 => array( '', '', 'Domare', 'Roll', 'Förening', 'Kommentar' ) ),
	'Anmälda lyftare' => array(
		array( 'Membership #', 'Last Name', 'First Name', 'Team', 'Birth Date or Birth Year', 'M/F', 'Category', 'Entry Total', 'Session', 'B.W.', 'Snatch decl.', 'C&J decl.' ),
		array( 'STF000102', 'ENGMAN', 'DANIEL', 'HÄGERSTEN TLK', '30251.0', 'M', '', '150.0', 'M1', '', '65.0', '85.0' ),
		array( 'Under registrering', 'BLYCKERT', 'ANNA', 'BECOME AN ATHLETE SS', '1995-06-29', 'F', '', '110', 'F2', '', '45', '65' ),
	),
	'Klovare'         => array(
		array( 'Klovare', '', '0.375', '0.4666' ),
		array( 'Förening', 'Tävlar i grupp', 'M1', 'F1' ),
		array( 'NORDIC AK', '', 'Klovare', '' ),
		array( 'NORDIC AK', '', 'Klovare', '' ),
		array( 'SPÅRVÄGENS TLK', '', '', 'Klovare' ),
	),
	'Domare'          => array(
		0 => array( '', 'DOMARSCHEMA' ),
		3 => array( '', 'Domare', '', 'Behörighet', 'Förening', 'E-post', 'Telefonnr.', '1', '2', 'M1' ),
		4 => array( '', 'ENGMAN Daniel D-389', 'Tävlar', '', 'HÄGERSTENS TK', 'd@example.test', '070', '', '', 'x' ),
		5 => array( '', 'ENGDAHL, Emma K2-231', '', '', 'VÄSBY AK', 'e@example.test', '073' ),
		6 => array( '', 'Hagman Elisabeth K1-007', '', '', 'SPÅRVÄGENS TLK', 'h@example.test', '070' ),
	),
	'Antal - grupp'   => array( array( 'Förening', 'M1', 'F1', 'Totalt' ), array( 'ALLMÄNNA SK', '3', '3', '6' ) ),
	'domare owl'      => array(
		array( 'Grupp', 'Plattform', 'Beskrivning', 'Invägningstid', 'Starttid', 'Invägningsdomarel 1', 'Speaker', 'CM 2', 'Domare 1', 'Domare 2', 'Domare 3' ),
		array( 'M1', 'A', 'M1', '2026-09-26 07:45:00', '2026-09-26 09:00:00', 'HAVLUND Helena F-279', 'KLING Patrick D-369', 'ENGDAHL, Emma K2-231', 'BERG Johan D-403', 'Hagman Elisabeth K1-007', 'KIBAMBE RAMLJAK, Myriam D-436' ),
	),
	'Kontakter'       => array( array( 'Förening', 'Kontaktperson', 'E-post', 'Telefon' ), array( 'Hägersten TLK', 'Kim Kontakt', 'kim@example.test', '08-1' ) ),
);
$imp = OWLM_Import::parse( $sheets );
check( 2 === count( $imp['lifters'] ) && 'Daniel' === $imp['lifters'][0]['first_name'] && 'Engman' === $imp['lifters'][0]['last_name'], 'lyftare läses från OWLCMS-bladet' );
check( '1982-10-27' === $imp['lifters'][0]['birth_date'] && 65 === $imp['lifters'][0]['snatch_decl'] && 'M1' === $imp['lifters'][0]['session'], 'datum, startvikt och grupp' );
check( '' === $imp['lifters'][1]['license'] && 'Under registrering' === $imp['lifters'][1]['license_note'], 'text i licenskolumnen blir licens beställd' );
check( 3 === count( $imp['officials'] ) && $imp['officials'][0]['competes'] && ! $imp['officials'][1]['competes'], 'domare och vem som tävlar' );
check( array( 'first_name' => 'Emma', 'last_name' => 'Engdahl', 'judge_nr' => 'K2-231' ) === OWLM_Import::parse_judge_name( 'ENGDAHL, Emma K2-231' ), 'namn med komma' );
check( array( 'first_name' => 'Elisabeth', 'last_name' => 'Hagman', 'judge_nr' => 'K1-007' ) === OWLM_Import::parse_judge_name( 'Hagman Elisabeth K1-007' ), 'namn utan versaler' );
check( 'Kibambe Ramljak' === OWLM_Import::parse_judge_name( 'KIBAMBE RAMLJAK, Myriam D-436' )['last_name'], 'dubbelt efternamn' );
$s1 = $imp['sessions'][0] ?? array();
check( 'M1' === ( $s1['name'] ?? '' ) && '2026-09-26 09:00' === $s1['start_at'] && 'M' === $s1['gender'], 'grupp med starttid' );
check( 'ENGDAHL Emma K2-231' === ( $s1['officials']['marshal2'] ?? '' ) && 'HAGMAN Elisabeth K1-007' === ( $s1['officials']['ref2'] ?? '' ) && 'HAVLUND Helena F-279' === ( $s1['officials']['weighin1'] ?? '' ), 'funktionärer i rätt roll' );
check( array( 'M1' => array( 'Nordic AK' => 2 ), 'F1' => array( 'Spårvägens TLK' => 1 ) ) === $imp['loaders'], 'klovare per grupp och förening' );
check( 'kim@example.test' === ( $imp['contacts']['Hägersten TLK']['email'] ?? '' ), 'kontaktpersoner per förening' );

echo "Lunch och allergier för domare\n";
$cfg = OWLM_Data::lunch_config( array() );
check( $cfg['ask'] && array( 'Kyckling', 'Lax', 'Vegetariskt', 'Veganskt' ) === $cfg['options'] && array( 'Gluten', 'Laktos' ) === $cfg['allergies'], 'standardval för lunch och allergier' );
check( array( 'Pasta', 'Soppa' ) === OWLM_Data::lunch_config( array( 'lunch_options' => "Pasta\n\n Soppa " ) )['options'], 'egna lunchval per tävling' );
check( ! OWLM_Data::lunch_config( array( 'lunch' => '0' ) )['ask'], 'lunchfrågan kan stängas av' );
check( array( 'Lax', 'Gluten, nötter' ) === OWLM_Data::clean_diet( array( 'lunch' => 'Lax', 'allergy' => array( 'Gluten', '' ), 'allergy_other' => 'nötter, gluten' ) ), 'kryss och fritext slås ihop utan dubbletter' );
check( array( '', 'Laktos' ) === OWLM_Data::clean_diet( array( 'judge_allergies' => 'Laktos' ), 'judge_' ), 'allergier som en textrad' );
check( array( array( 'Gluten' ), 'Nötter' ) === OWLM_Data::split_allergies( 'gluten, Nötter', array( 'Gluten', 'Laktos' ) ), 'sparade allergier delas i kryss och övrigt' );

echo "Tävlings-PB från resultatportalen\n";
$best = OWLM_Results::best_of( array( 'progress' => array(
	array( 'competition_name' => 'USM 2025', 'date' => '2025-05-24', 'best_snatch_kg' => 23.0, 'best_clean_and_jerk_kg' => 30.0, 'total_kg' => 53.0 ),
	array( 'competition_name' => 'UJDM 2025', 'date' => '2025-10-25', 'best_snatch_kg' => null, 'best_clean_and_jerk_kg' => 52.5, 'total_kg' => null ),
	array( 'competition_name' => 'Serie 4 2026', 'date' => '2026-09-26', 'best_snatch_kg' => 35.0, 'best_clean_and_jerk_kg' => 50.0, 'total_kg' => 85.0 ),
) ) );
check( 35 === $best['snatch'] && 52 === $best['cj'] && 85 === $best['total'] && 'Serie 4 2026' === $best['total_at'], 'bästa ryck, stöt och total, även ur tävlingar utan total' );
check( null === OWLM_Results::best_of( array( 'okänt' => 1 ) )['total'], 'okänt svar ger inget PB' );
check( 90 === OWLM_Results::best_of( array( 'items' => array( array( 'total_kg' => 90 ) ) ) )['total'], 'läser items om progress saknas' );
$last = OWLM_Results::last_of( array( 'items' => array(
	array( 'date' => '2026-05-09', 'competition_name' => 'Ungdoms SM 2026', 'attempts' => array( array( 'lift' => 'snatch', 'number' => 1, 'weight_kg' => 30.0 ), array( 'lift' => 'clean_and_jerk', 'number' => 1, 'weight_kg' => 40.0 ) ) ),
	array( 'date' => '2026-09-26', 'competition_name' => 'Serie 4 Sandviken 2026', 'attempts' => array( array( 'lift' => 'clean_and_jerk', 'number' => 1, 'weight_kg' => 45.0 ), array( 'lift' => 'snatch', 'number' => 2, 'weight_kg' => 35.0 ), array( 'lift' => 'snatch', 'number' => 1, 'weight_kg' => 35.0 ) ) ),
) ) );
check( 'Serie 4 Sandviken 2026' === $last['name'] && 35 === $last['snatch'] && 45 === $last['cj'], 'öppningsförsök från senaste tävlingen' );
check( null === OWLM_Results::last_of( array( 'items' => array( array( 'date' => '2026-01-01' ) ) ) ), 'tävling utan försök ger inget förslag' );
$idx = array(
	OWLM_Results::index_row( array( 'id' => 1, 'first_name' => 'Aaron', 'last_name' => 'NORRBOM', 'license' => 'STF000843', 'birth_year' => 2013 ) ),
	OWLM_Results::index_row( array( 'id' => 2, 'first_name' => 'Aaron', 'last_name' => 'Norrbom', 'license' => null, 'birth_year' => 2013 ) ),
	OWLM_Results::index_row( array( 'id' => 3, 'first_name' => 'Aaron', 'last_name' => 'Norrbom', 'license' => null, 'birth_year' => 1980 ) ),
	OWLM_Results::index_row( array( 'name' => 'saknar id' ) ),
);
$idx = array_values( array_filter( $idx ) );
check( 3 === count( $idx ), 'rader utan id hoppas över' );
check( array( 1, 2 ) === OWLM_Results::match( $idx, 'stf000843', 'Aaron', 'Norrbom', 2013 ), 'licens och namn med samma födelseår slås ihop' );
check( array( 1 ) === OWLM_Results::match( $idx, 'STF000843', 'Annat', 'Namn', 0 ), 'licens räcker' );
check( array() === OWLM_Results::match( $idx, '', 'Aaron', 'Norrbom', 0 ), 'namn utan födelseår matchar inte' );
check( array( 3 ) === OWLM_Results::match( $idx, '', 'Aaron', 'Norrbom', 1980 ), 'namn och födelseår' );

echo "\nMax antal lyftare i tävlingen\n";
$cap = array( 'capacity' => 40 );
check( '' === OWLM_Registrations::capacity_error( $cap, 5, 0, null ), 'ingen gräns släpper igenom' );
check( '' === OWLM_Registrations::capacity_error( $cap, 5, 2, 5 ), 'ryms precis' );
check( false !== strpos( OWLM_Registrations::capacity_error( $cap, 6, 2, 5 ), 'bara 3 platser kvar' ), 'för många nya ger antal kvar' );
check( false !== strpos( OWLM_Registrations::capacity_error( $cap, 4, 3, 3 ), 'fullt bokad med 40' ), 'fullt när inget är ledigt' );
check( '' === OWLM_Registrations::capacity_error( $cap, 4, 6, 3 ), 'överbokad anmälan får ta bort lyftare' );
check( '' === OWLM_Registrations::capacity_error( $cap, 6, 6, 3 ), 'överbokad anmälan får ändra befintliga' );

echo "\nRekordhållare\n";
$data = array(
	'category' => 'masters', 'masters_age' => 45,
	'rows' => array(
		array( 'weight_class' => array( 'kind' => 'bounded', 'limit' => 60.0 ), 'snatch' => array( 'kg' => 66.0, 'standard' => false, 'lifter_id' => 503, 'date' => '2026-09-26', 'place' => 'Serie 4' ), 'clean_and_jerk' => array( 'kg' => 90.5, 'standard' => false, 'lifter_id' => 503, 'date' => '2026-09-26', 'place' => 'Serie 4' ), 'total' => array( 'kg' => 156.0, 'standard' => true, 'lifter_id' => null ) ),
		array( 'weight_class' => array( 'kind' => 'open', 'limit' => 110.0 ), 'snatch' => null, 'clean_and_jerk' => null, 'total' => array( 'kg' => 189.0, 'standard' => false, 'lifter_id' => 337 ) ),
	),
);
$h = OWLM_Records::holdings_of( $data );
check( 3 === count( $h ), 'standardrekord utan innehavare hoppas över' );
check( array( 503, 'Masters 45', '60 kg', 'ryck', 66.0, '2026-09-26', 'Serie 4' ) === $h[0], 'kategori, viktklass, lyft, datum och tävling' );
check( '+110 kg' === $h[2][2], 'öppen klass får plus' );
check( array( 'Masters 45 60 kg ryck 66, stöt 90,5 · 26 sep 2026, Serie 4' ) === OWLM_Records::summarize( array( $h[1], $h[0] ) ), 'samma tävling skrivs en gång' );
$h2 = $h[1]; $h2[5] = '2026-10-24'; $h2[6] = 'Veteran-SM';
check( array( 'Masters 45 60 kg ryck 66 (26 sep 2026, Serie 4), stöt 90,5 (24 okt 2026, Veteran-SM)' ) === OWLM_Records::summarize( array( $h[0], $h2 ) ), 'olika tävlingar per lyft' );
check( 'Ungdom' === OWLM_Records::category_label( 'youth' ), 'ungdom på svenska' );
check( 30 === count( OWLM_Records::queries() ), 'två kön, tre kategorier och tolv mastersklasser' );

echo "\nAvsändare på mejl\n";
update_option( 'blogname', 'Stockholms Tyngdlyftningsförbund' );
update_option( 'admin_email', 'hej@stockholmtyngdlyftning.se' );
check( 'Stockholms Tyngdlyftningsförbund' === OWLM_Account::mail_from_name( 'WordPress' ), 'sajtens namn i stället för WordPress' );
check( 'Butiken' === OWLM_Account::mail_from_name( 'Butiken' ), 'annat avsändarnamn lämnas orört' );
check( 'hej@stockholmtyngdlyftning.se' === OWLM_Account::mail_from( 'wordpress@stockholmtyngdlyftning.se' ), 'adress på samma domän' );
update_option( 'woocommerce_email_from_address', 'info@gmail.com' );
check( 'wordpress@stockholmtyngdlyftning.se' === OWLM_Account::mail_from( 'wordpress@stockholmtyngdlyftning.se' ), 'adress på annan domän används inte' );

echo "\nDubbelanmälan\n";
$ents = array( (object) array( 'id' => 1, 'club' => 'Spårvägens TLK', 'contact_name' => 'Kalle Coach' ), (object) array( 'id' => 2, 'club' => 'Spårvägens TLK', 'contact_name' => 'Anna Lyftare' ) );
$old_l = array(
	(object) array( 'entry_id' => 1, 'license' => '12345', 'first_name' => 'Anna', 'last_name' => 'Lyftare', 'birth_date' => '1990-01-01', 'judge_nr' => '' ),
	(object) array( 'entry_id' => 1, 'license' => '', 'first_name' => 'Bo', 'last_name' => 'Utan', 'birth_date' => '1985-03-03', 'judge_nr' => 'D-401' ),
);
$old_o = array( (object) array( 'entry_id' => 1, 'judge_nr' => 'F-200' ) );
$new_l = array( array( 'license' => '12345', 'first_name' => 'Anna', 'last_name' => 'Lyftare', 'birth_date' => '1990-01-01', 'judge_nr' => '' ) );
$err = OWLM_Registrations::duplicate_errors( $new_l, array(), $old_l, $old_o, $ents, 2 );
check( 1 === count( $err ) && false !== strpos( $err[0], 'Spårvägens TLK (anmäld av Kalle Coach)' ), 'samma licens i annan anmälan stoppas med förening och namn' );
check( array() === OWLM_Registrations::duplicate_errors( $new_l, array(), $old_l, $old_o, $ents, 1 ), 'egen anmälan räknas inte' );
$err = OWLM_Registrations::duplicate_errors( array( array( 'license' => '', 'first_name' => 'bo', 'last_name' => 'utan ', 'birth_date' => '1985-12-12', 'judge_nr' => '' ) ), array(), $old_l, $old_o, $ents, 2 );
check( 1 === count( $err ), 'utan licens känns igen på namn och födelseår' );
check( array() === OWLM_Registrations::duplicate_errors( array( array( 'license' => '999', 'first_name' => 'Cia', 'last_name' => 'Ny', 'birth_date' => '2000-01-01', 'judge_nr' => '' ) ), array(), $old_l, $old_o, $ents, 2 ), 'olika personer från samma förening går bra' );
$err = OWLM_Registrations::duplicate_errors( array(), array( array( 'first_name' => 'Bo', 'last_name' => 'Utan', 'judge_nr' => '401' ), array( 'first_name' => 'Eva', 'last_name' => 'Domare', 'judge_nr' => 'F-200' ) ), $old_l, $old_o, $ents, 2 );
check( 2 === count( $err ), 'domare känns igen på domarnummer, även lyftare som dömer' );

echo "\nVerifikat för bokföringen\n";
$lc = array( 'title' => 'Serie 1', 'date' => '2027-02-06', 'price' => 250 );
$lo = array(
	array( 'number' => '817', 'date' => '2026-12-19', 'club' => 'Spårvägens TLK', 'entry' => 13, 'qty' => 2, 'amount' => 500.0, 'refunded' => 0.0, 'fee' => 9.5, 'method' => 'Apple Pay', 'status' => 'Slutförd' ),
	array( 'number' => '820', 'date' => '2026-12-20', 'club' => 'Nordic AK', 'entry' => 14, 'qty' => 1, 'amount' => 250.0, 'refunded' => 250.0, 'fee' => 5.75, 'method' => 'Kort', 'status' => 'Återbetald' ),
);
$le = array( 13 => (object) array( 'id' => 13, 'club' => 'Spårvägens TLK', 'contact_name' => 'Kalle', 'paid_slots' => 2 ), 14 => (object) array( 'id' => 14, 'club' => 'Nordic AK', 'contact_name' => '', 'paid_slots' => 0 ) );
$ls = OWLM_Ledger::sheets( $lc, $lo, $le, array( 13 => 3, 14 => 1 ), 'Stockholms TF', '2026-12-19' );
check( array( 'Netto totalt', 484.75 ) === $ls[0]['rows'][13], 'netto = belopp minus återbetalt minus avgift' );
check( array( 'Period', '2026-12-19 – 2026-12-20' ) === $ls[0]['rows'][4], 'period från första till sista betalning' );
$last = end( $ls[1]['rows'] );
check( 3 === $last[3] && 750.0 === $last[4] && 484.75 === $last[7], 'summarad i betalningslistan' );
check( array( 'Spårvägens TLK', 'Kalle', 3, 2, 1, 500.0, '' ) === $ls[2]['rows'][1], 'avstämning per förening: anmälda, betalda, obetalda' );
check( 0.0 === $ls[2]['rows'][2][5], 'återbetald anmälan räknas som 0 kr' );
$ls1 = OWLM_Ledger::sheets( $lc, array( $lo[0] ), $le, array( 13 => 3 ), 'Stockholms TF', '2026-12-19' );
check( '0' === (string) $ls1[0]['rows'][11][1] && '0' === var_export( $ls1[0]['rows'][11][1] * 1, true ) . '' || '0.0' === var_export( $ls1[0]['rows'][11][1], true ), 'återbetalt blir 0 och inte -0 när inget återbetalats' );
unset( $le[14] );
$ls2 = OWLM_Ledger::sheets( $lc, $lo, $le, array( 13 => 3 ), 'Stockholms TF', '2026-12-19' );
check( 'Borttagen anmälan: Nordic AK' === $ls2[2]['rows'][2][0], 'betalning till borttagen anmälan syns per förening' );
$lo3 = array(
	array( 'number' => '900', 'date' => '2026-12-22', 'club' => 'Testklubben', 'entry' => 13, 'qty' => 3, 'amount' => 500.0, 'invoiced' => 750.0, 'refunded' => 0.0, 'fee' => 0.0, 'method' => 'Faktura, plusgiro', 'status' => 'Slutförd', 'account' => 'Plusgiro (Nordea)' ),
	array( 'number' => '901', 'date' => '2026-12-22', 'club' => 'Testklubben', 'entry' => 13, 'qty' => 1, 'amount' => 250.0, 'invoiced' => 250.0, 'refunded' => 0.0, 'fee' => 4.0, 'method' => 'Kort', 'status' => 'Slutförd', 'account' => 'Stripe (förbundets konto)' ),
);
$ls3  = OWLM_Ledger::sheets( $lc, $lo3, $le, array( 13 => 4 ), 'Stockholms TF', '2026-12-23' );
$flat = array_map( static fn( $r ) => implode( '|', $r ), $ls3[0]['rows'] );
check( 750.0 === $ls3[0]['rows'][10][1], 'intäkten är det inbetalda, inte det fakturerade' );
check( in_array( 'Plusgiro (Nordea)|500|0|0|500|1', $flat, true ) && in_array( 'Stripe (förbundets konto)|250|0|-4|246|1', $flat, true ), 'summor per konto' );
check( (bool) array_filter( $flat, static fn( $r ) => str_contains( $r, 'inte samma belopp som fakturan' ) ), 'avvikande belopp flaggas' );
check( 750.0 === $ls3[1]['rows'][1][11], 'fakturerat belopp i betalningslistan' );
check( 'Plusgiro (Nordea)' === OWLM_Ledger::account( 'owlm_plusgiro' ) && 'Stripe (förbundets konto)' === OWLM_Ledger::account( 'stripe' ) && 'WooPayments (Stripe)' === OWLM_Ledger::account( 'woocommerce_payments' ), 'betalsätt till konto' );

echo "\nÅterbetalning tar bort platser\n";
check( 3 === OWLM_WooCommerce::slots_to_remove( 3, true, 0, 0, 250 ), 'hel återbetalning tar alla platser' );
check( 1 === OWLM_WooCommerce::slots_to_remove( 3, false, -1, 250, 250 ), 'återbetalt antal' );
check( 2 === OWLM_WooCommerce::slots_to_remove( 3, false, 0, 500, 250 ), 'återbetalt belopp räknas om till platser' );
check( 0 === OWLM_WooCommerce::slots_to_remove( 3, false, 0, 100, 250 ), 'del av en plats tar inte bort någon' );

echo "\nSista anmälningsdag\n";
$dl = array( 'deadline' => '2027-01-30', 'published' => true, 'status' => 'open' );
check( ! OWLM_Competitions::deadline_passed( $dl, '2027-01-30' ), 'öppen hela sista dagen' );
check( OWLM_Competitions::deadline_passed( $dl, '2027-01-31' ), 'stängd från midnatt efter sista dagen' );
check( ! OWLM_Competitions::deadline_passed( array( 'deadline' => '' ), '2030-01-01' ), 'utan sista dag stängs inget' );
$gd = OWLM_Entries_Admin::group_competitions( array( array( 'id' => 9, 'title' => 'X', 'date' => '2027-03-01', 'status' => 'open', 'published' => true, 'deadline' => '2027-01-30' ) ), '2027-02-01' );
check( isset( $gd['Kommande'] ) && 9 === $gd['Kommande'][0]['id'], 'passerad sista dag räknas inte som öppen i Anmälda' );

echo "\nTävlingar i Anmälda\n";
$mk = static function ( $id, $title, $date, $status, $pub = true ) {
	return array( 'id' => $id, 'title' => $title, 'date' => $date, 'status' => $status, 'published' => $pub );
};
$gr = OWLM_Entries_Admin::group_competitions(
	array(
		$mk( 4, 'Omg 4', '2027-05-01', 'hidden' ),
		$mk( 2, 'Omg 2', '2027-03-01', 'open' ),
		$mk( 1, 'Omg 1', '2027-02-06', 'open' ),
		$mk( 5, 'Lag-SM', '2027-04-01', 'open', false ),
		$mk( 6, 'Gammal', '2026-10-01', 'locked' ),
		$mk( 7, 'Äldre', '2026-09-01', 'open' ),
		$mk( 3, 'Låst', '2027-01-15', 'locked' ),
	),
	'2026-12-20'
);
check( array( 1, 2 ) === array_column( $gr['Öppna för anmälan'], 'id' ), 'öppna först, närmast i tid överst' );
check( array( 3 ) === array_column( $gr['Kommande'], 'id' ), 'låsta kommande i egen grupp' );
check( array( 5, 4 ) === array_column( $gr['Dolda'], 'id' ), 'dolda och opublicerade sist av de kommande' );
check( array( 6, 7 ) === array_column( $gr['Avslutade'], 'id' ), 'avslutade med den senaste först' );

echo "\nFaktura via Stripe\n";
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
check( '2026-12-31' === OWLM_Invoice::due_date( 10, '2027-01-30', '2026-12-21' ), 'förfaller tio dagar efter anmälan' );
check( '2027-01-30' === OWLM_Invoice::due_date( 10, '2027-01-30', '2027-01-25' ), 'men senast sista anmälningsdag' );
check( '2027-02-02' === OWLM_Invoice::due_date( 10, '2027-01-30', '2027-02-01' ), 'efter anmälningsstopp förfaller den tidigast dagen efter' );
check( '2027-01-04' === OWLM_Invoice::due_date( 14, '', '2026-12-21' ), 'utan anmälningsstopp gäller bara betaltiden' );
$body = '{"type":"invoice.paid"}';
$t    = 1766300000;
$sig  = 't=' . $t . ',v1=' . hash_hmac( 'sha256', $t . '.' . $body, 'whsec_test' );
check( OWLM_Invoice::verify( $body, $sig, 'whsec_test', $t + 10 ), 'giltig signatur från Stripe godkänns' );
check( ! OWLM_Invoice::verify( $body . ' ', $sig, 'whsec_test', $t + 10 ), 'ändrat innehåll avvisas' );
check( ! OWLM_Invoice::verify( $body, $sig, 'whsec_annan', $t + 10 ), 'fel nyckel avvisas' );
check( ! OWLM_Invoice::verify( $body, $sig, 'whsec_test', $t + 600 ), 'gammal händelse avvisas' );

echo "\nSwish via Stripe\n";
check( OWLM_Swish::amount_ok( 750, 'SEK' ), '750 kr går med Swish' );
check( ! OWLM_Swish::amount_ok( 2, 'SEK' ), 'under 3 kr går inte' );
check( ! OWLM_Swish::amount_ok( 150001, 'SEK' ), 'över 150 000 kr går inte' );
check( ! OWLM_Swish::amount_ok( 750, 'EUR' ), 'bara svenska kronor' );
check( 'Order-817' === OWLM_Swish::reference( '817' ), 'referensen i Swish-appen' );
check( 'Order-12Ax' === OWLM_Swish::reference( '12 A/x' ), 'otillåtna tecken tas bort ur referensen' );
check( 35 === strlen( OWLM_Swish::reference( str_repeat( '9', 50 ) ) ), 'lång referens kortas till 35 tecken' );
check( 'Anmälan till Serie 1, order 900' === OWLM_Swish::line_name( array( 'Serie 1', 'Serie 1' ), 900 ), 'en rad per order på betalsidan, utan dubbletter' );

echo "\nPlusgiro och filen från Nordea\n";
check( 'ANM-839' === OWLM_Plusgiro::reference( '839' ), 'fakturanumret har prefix så att det skiljs från kassörens nummer' );
check( '839' === OWLM_Plusgiro::find_reference( 'Faktura anm 839 Testklubben' ), 'numret hittas med text runt om och små bokstäver' );
check( '839' === OWLM_Plusgiro::find_reference( 'ANM839' ) && '839' === OWLM_Plusgiro::find_reference( 'ANM - 839' ), 'utan eller med extra mellanslag' );
check( '' === OWLM_Plusgiro::find_reference( 'Fakturanummer 24016' ), 'kassörens egna fakturor känns inte igen som anmälningar' );
check( '' === OWLM_Plusgiro::find_reference( 'BANM 12' ), 'ANM inne i ett ord räknas inte' );
check( 1600.0 === OWLM_Plusgiro::parse_amount( '1 600,00' ) && -45.5 === OWLM_Plusgiro::parse_amount( '-45,50' ), 'belopp med decimalkomma och mellanslag' );
check( '2026-01-05' === OWLM_Plusgiro::parse_date( '2026/01/05' ), 'datum med snedstreck' );
$csv = "\xEF\xBB\xBF" . "Datum;Belopp;Avsändare;Mottagare;Namn;Ytterligare detaljer;Meddelande;Egna anteckningar;Saldo;Valuta;\n"
	. "2026/01/12;750,00;;;Testklubben AK;TESTKLUBBEN AK;ANM-901;;10000,00;SEK;\n"
	. "2026/01/12;500,00;;;Exempel TK;EXEMPEL TK;Anm 902 serien;;;SEK;\n"
	. "2026/01/11;250,00;;;Prov IF;PROV IF;903;;9000,00;SEK;\n"
	. "2026/01/10;2400,00;;;Annan klubb;ANNAN KLUBB;Fakturanummer 24099;;8000,00;SEK;\n"
	. "2026/01/09;-45,00;;;;AVGIFTER;;;7000,00;SEK;\n"
	. "2026/01/08;750,00;;;Testklubben AK;TESTKLUBBEN AK;ANM-904;;6000,00;SEK;\n"
	. "2026/01/08;100,00;;;Ny klubb;NY KLUBB;ANM-999;;5000,00;SEK;\n";
$rows = OWLM_Plusgiro::parse_csv( $csv );
check( 7 === count( $rows ) && 'TESTKLUBBEN AK' === $rows[0]['payer'] && 750.0 === $rows[0]['amount'], 'Nordea-filen läses, även rader utan saldo' );
check( $rows === OWLM_Plusgiro::parse_csv( $csv ), 'samma fil ger samma radnycklar' );
$latin = mb_convert_encoding( substr( $csv, 3 ), 'Windows-1252', 'UTF-8' );
check( count( OWLM_Plusgiro::parse_csv( $latin ) ) === 7, 'fil i Windows-teckenkodning läses också' );
$orders = array(
	'901' => array( 'id' => 901, 'total' => 750.0, 'paid' => false ),
	'902' => array( 'id' => 902, 'total' => 750.0, 'paid' => false ),
	'903' => array( 'id' => 903, 'total' => 250.0, 'paid' => false ),
	'904' => array( 'id' => 904, 'total' => 750.0, 'paid' => true ),
);
$st = array_column( OWLM_Plusgiro::classify( $rows, $orders, array() ), 'state' );
check( array( 'match', 'amount', 'guess', 'none', 'out', 'paid', 'unknown' ) === $st, 'stämmer, fel belopp, förslag, okänd, utbetalning, redan betald, okänt nummer' );
$vo = array( '950' => array( 'id' => 950, 'total' => 300.0, 'paid' => true, 'void' => true ), '951' => array( 'id' => 951, 'total' => 300.0, 'paid' => true, 'void' => false ), '952' => array( 'id' => 952, 'total' => 300.0, 'paid' => false ) );
$vr = OWLM_Plusgiro::classify(
	array(
		array( 'key' => 'v1', 'date' => '2026-12-22', 'amount' => 300.0, 'payer' => 'A', 'message' => 'ANM-950' ),
		array( 'key' => 'v2', 'date' => '2026-12-22', 'amount' => 300.0, 'payer' => 'B', 'message' => 'ANM-951' ),
		array( 'key' => 'v3', 'date' => '2026-12-22', 'amount' => 400.0, 'payer' => 'C', 'message' => 'ANM-952' ),
	),
	$vo,
	array()
);
check( 'void' === $vr[0]['state'] && str_contains( $vr[0]['note'], 'tillbaka' ), 'betalning av makulerad faktura ska betalas tillbaka' );
check( 'paid' === $vr[1]['state'] && str_contains( $vr[1]['note'], 'Dubbel betalning' ), 'dubbel betalning flaggas' );
check( 'amount' === $vr[2]['state'] && str_contains( $vr[2]['note'], '100 kr för mycket' ), 'överbetalning flaggas' );
check( array( '12', '13' ) === OWLM_Plusgiro::find_references( 'ANM-12 och 13' ) && array( '12', '14' ) === OWLM_Plusgiro::find_references( 'anm 12, ANM-14' ), 'flera fakturanummer i ett meddelande' );
check( array( '5' => 300.0, '6' => 200.0 ) === OWLM_Plusgiro::allocate( 500, array( '5' => 300.0, '6' => 200.0 ) ), 'inbetalningen delas på fakturorna' );
check( array( '5' => 300.0, '6' => 100.0 ) === OWLM_Plusgiro::allocate( 400, array( '5' => 300.0, '6' => 200.0 ) ), 'för lite: sista fakturan får resten' );
$mo = array( '960' => array( 'id' => 960, 'total' => 300.0, 'paid' => false ), '961' => array( 'id' => 961, 'total' => 200.0, 'paid' => false ) );
$mr = OWLM_Plusgiro::classify(
	array(
		array( 'key' => 'm1', 'date' => '2026-12-22', 'amount' => 500.0, 'payer' => 'A', 'message' => 'ANM-960 ANM-961' ),
		array( 'key' => 'm2', 'date' => '2026-12-22', 'amount' => 450.0, 'payer' => 'A', 'message' => 'ANM-960, 961' ),
	),
	$mo,
	array()
);
check( 'multi' === $mr[0]['state'] && $mr[0]['select'] && array( '960', '961' ) === $mr[0]['orders'], 'en inbetalning för två fakturor stämmer' );
check( 'amount' === $mr[1]['state'] && ! $mr[1]['select'], 'två fakturor med fel summa granskas' );
$mo2 = array( '27' => array( 'id' => 27, 'total' => 250.0, 'paid' => false ), '2' => array( 'id' => 2, 'total' => 500.0, 'paid' => false ), '25' => array( 'id' => 25, 'total' => 100.0, 'paid' => true ), '26' => array( 'id' => 26, 'total' => 150.0, 'paid' => true ) );
$mr2 = OWLM_Plusgiro::classify(
	array(
		array( 'key' => 'n1', 'date' => '2026-12-22', 'amount' => 250.0, 'payer' => 'A', 'message' => 'ANM-27, 2 lyftare' ),
		array( 'key' => 'n2', 'date' => '2026-12-22', 'amount' => 250.0, 'payer' => 'A', 'message' => 'ANM-27, 3 lyftare' ),
		array( 'key' => 'n3', 'date' => '2026-12-22', 'amount' => 250.0, 'payer' => 'A', 'message' => 'ANM-25 och 26' ),
	),
	$mo2,
	array()
);
check( 'match' === $mr2[0]['state'] && 'match' === $mr2[1]['state'], 'antal lyftare efter fakturanumret blir inte en faktura till' );
check( 'paid' === $mr2[2]['state'] && str_contains( $mr2[2]['note'], 'tillbaka' ), 'två redan betalda fakturor flaggas som dubbel betalning' );
$sc = array(
	'970' => array( 'total' => 300.0, 'name' => 'Testklubben AK', 'paid' => false ),
	'971' => array( 'total' => 200.0, 'name' => 'Testklubben AK', 'paid' => false ),
	'972' => array( 'total' => 250.0, 'name' => 'Annan TK', 'paid' => false ),
);
check( array( '970', '971' ) === OWLM_Plusgiro::suggest_set( 'TESTKLUBBEN', 500, $sc ), 'förslag på två fakturor från samma förening' );
check( array( '972' ) === OWLM_Plusgiro::suggest_set( 'X', 250, $sc ), 'en faktura föreslås först' );
$cl = OWLM_Plusgiro::classify( $rows, $orders, array() );
check( $cl[0]['select'] && ! $cl[1]['select'] && ! $cl[2]['select'], 'bara rader som stämmer är förkryssade' );
$again = OWLM_Plusgiro::classify( $rows, $orders, array( $rows[0]['key'] => 901, $rows[3]['key'] => 0 ) );
check( 'done' === $again[0]['state'] && 'removed' === $again[3]['state'], 'en fil som laddas upp igen räknas inte två gånger, och borttagna rader kommer inte tillbaka' );
$dup = OWLM_Plusgiro::parse_csv( $csv . "2026/01/12;750,00;;;Testklubben AK;TESTKLUBBEN AK;ANM-901;;10750,00;SEK;\n" );
check( $dup[0]['key'] !== $dup[7]['key'], 'två likadana betalningar samma dag hålls isär' );
$bad = false;
try {
	OWLM_Plusgiro::parse_csv( "a;b\n1;2\n" );
} catch ( Exception $e ) {
	$bad = true;
}
check( $bad, 'fel fil ger ett tydligt fel' );
$cands = array(
	'910' => array( 'total' => 500.0, 'name' => 'Exempel TK', 'paid' => false ),
	'911' => array( 'total' => 500.0, 'name' => 'Testklubben AK', 'paid' => false ),
	'912' => array( 'total' => 750.0, 'name' => 'Testklubben AK', 'paid' => false ),
	'913' => array( 'total' => 500.0, 'name' => 'Testklubben AK', 'paid' => true ),
);
check( '911' === OWLM_Plusgiro::suggest( 'TESTKLUBBEN ATLETKLUBB', 500, $cands ), 'förslag: samma belopp och liknande föreningsnamn' );
check( '912' === OWLM_Plusgiro::suggest( 'Någon annan', 750, $cands ), 'förslag på belopp när namnet inte hjälper' );
check( '' === OWLM_Plusgiro::suggest( 'Testklubben AK', 123, $cands ), 'inget förslag när inget belopp stämmer' );
check( '2026-12-23' === OWLM_Plusgiro::next_bank_day( '2026-12-22' ), 'plusgirofakturan förfaller nästa bankdag' );
check( '2026-12-28' === OWLM_Plusgiro::next_bank_day( '2026-12-23' ), 'julafton, juldagen, annandagen och helgen hoppas över' );
check( '2027-03-30' === OWLM_Plusgiro::next_bank_day( '2027-03-25' ), 'påsken hoppas över' );
check( '2027-01-07' === OWLM_Plusgiro::next_bank_day( '2027-01-05' ), 'trettondagen hoppas över' );
check( OWLM_Plusgiro::reminder_due( '2027-01-12', 'daily', '', 3 ), 'påminnelse en vanlig tisdag när en faktura har förfallit' );
check( ! OWLM_Plusgiro::reminder_due( '2027-01-12', 'daily', '', 0 ), 'ingen påminnelse när inget har förfallit' );
check( ! OWLM_Plusgiro::reminder_due( '2027-01-12', 'daily', '2027-01-12', 3 ), 'högst en påminnelse per dag' );
check( ! OWLM_Plusgiro::reminder_due( '2027-01-16', 'daily', '', 3 ) && ! OWLM_Plusgiro::reminder_due( '2026-12-24', 'daily', '', 3 ), 'ingen påminnelse på helger och julafton' );
check( OWLM_Plusgiro::reminder_due( '2027-01-11', 'weekly', '', 3 ) && ! OWLM_Plusgiro::reminder_due( '2027-01-12', 'weekly', '', 3 ), 'veckovis går på måndagen' );
check( OWLM_Plusgiro::reminder_due( '2027-03-30', 'weekly', '', 3 ), 'veckovis går på tisdagen efter annandag påsk' );

echo "\nExportfil: $out\n";
echo $GLOBALS['owlm_failures'] ? "{$GLOBALS['owlm_failures']} test misslyckades\n" : "Alla test gick igenom\n";
exit( $GLOBALS['owlm_failures'] ? 1 : 0 );
