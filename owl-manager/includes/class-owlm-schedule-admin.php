<?php
/**
 * Adminsidan Körschema: grupper, gruppindelning, klovare och domarschema.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Schedule_Admin {

	const PAGE = 'owlm-schedule';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_owlm_schedule', array( __CLASS__, 'handle' ) );
	}

	public static function menu() {
		add_submenu_page( 'edit.php?post_type=' . OWLM_Competitions::POST_TYPE, 'Körschema', 'Körschema', OWLM_Export::capability(), self::PAGE, array( __CLASS__, 'page' ) );
	}

	public static function url( $competition_id, $anchor = '' ) {
		return admin_url( 'edit.php?post_type=' . OWLM_Competitions::POST_TYPE . '&page=' . self::PAGE . '&competition=' . (int) $competition_id ) . ( $anchor ? '#' . $anchor : '' );
	}

	public static function handle() {
		$id = absint( $_POST['competition'] ?? 0 );
		check_admin_referer( 'owlm_schedule_' . $id );
		if ( ! current_user_can( OWLM_Export::capability() ) ) {
			wp_die( 'Du har inte behörighet.', 403 );
		}
		$c = OWLM_Competitions::get( $id );
		if ( ! $c ) {
			wp_die( 'Tävlingen finns inte.', 404 );
		}
		$do   = sanitize_key( $_POST['do'] ?? 'save' );
		$in   = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$back = self::url( $id );

		// Spara alltid det som står i formuläret först, så att inget går förlorat när man trycker på en föreslå-knapp.
		update_post_meta( $id, OWLM_Schedule::META, OWLM_Schedule::sanitize_settings( (array) ( $in['settings'] ?? array() ), $c ) );
		if ( isset( $in['sessions'] ) && is_array( $in['sessions'] ) ) {
			$rows = array();
			foreach ( $in['sessions'] as $row ) {
				if ( ! empty( $row['delete'] ) ) {
					continue;
				}
				$rows[] = $row;
			}
			OWLM_Schedule::save_sessions( $id, $rows, true );
		}
		if ( isset( $in['lifter_session'] ) && is_array( $in['lifter_session'] ) ) {
			OWLM_Schedule::assign_lifters( $id, array_map( 'intval', $in['lifter_session'] ) );
		}

		switch ( $do ) {
			case 'groups':
				$n   = OWLM_Schedule::regroup( $id );
				$msg = sprintf( 'Lyftarna är indelade i %d grupper.', $n );
				$at  = 'grupper';
				break;
			case 'times':
				OWLM_Schedule::retime( $id );
				$msg = 'Tiderna är omräknade.';
				$at  = 'grupper';
				break;
			case 'add':
				$sessions = OWLM_Schedule::sessions( $id );
				$rows     = array_map( static fn( $x ) => (array) $x, $sessions );
				$rows[]   = array( 'name' => 'Ny grupp', 'platform' => OWLM_Schedule::settings( $id )['platform'] );
				OWLM_Schedule::save_sessions( $id, $rows );
				$msg = 'En ny grupp är tillagd längst ner.';
				$at  = 'grupper';
				break;
			case 'loaders':
				OWLM_Schedule::suggest_loaders( $id );
				$msg = 'Klovarna är fördelade. Ändra fritt och spara.';
				$at  = 'klovare';
				break;
			case 'officials':
				$empty = OWLM_Schedule::suggest_officials( $id );
				$msg   = 'Tomma roller är ifyllda. Det du redan skrivit in ligger kvar.';
				if ( $empty ) {
					$msg .= sprintf( ' %d roller är fortfarande tomma, eftersom ingen domare var ledig utan att krocka med ett annat pass, sin egen invägning eller sin egen tävling.', $empty );
				}
				$at  = 'domare';
				break;
			case 'clear_officials':
				$rows = array();
				foreach ( OWLM_Schedule::sessions( $id ) as $x ) {
					$row              = (array) $x;
					$row['officials'] = array();
					$rows[]           = $row;
				}
				OWLM_Schedule::save_sessions( $id, $rows );
				$msg = 'Domarschemat är tömt.';
				$at  = 'domare';
				break;
			default:
				$msg = 'Sparat.';
				$at  = sanitize_key( $in['anchor'] ?? '' );
		}
		set_transient( 'owlm_admin_notice_' . get_current_user_id(), array( 'success', $msg ), 60 );
		wp_safe_redirect( self::url( $id, $at ) );
		exit;
	}

	public static function page() {
		$competitions = get_posts(
			array(
				'post_type'      => OWLM_Competitions::POST_TYPE,
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => 200,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);
		$current = absint( $_GET['competition'] ?? ( $competitions[0]->ID ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$c       = $current ? OWLM_Competitions::get( $current ) : null;

		echo '<div class="wrap owlm-schedule"><h1>Körschema</h1>';
		self::styles();
		?>
		<form method="get" class="owlm-pick">
			<input type="hidden" name="post_type" value="<?php echo esc_attr( OWLM_Competitions::POST_TYPE ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
			<select name="competition" onchange="this.form.submit()">
				<?php foreach ( $competitions as $p ) : ?>
					<option value="<?php echo (int) $p->ID; ?>" <?php selected( $current, $p->ID ); ?>><?php echo esc_html( $p->post_title ); ?></option>
				<?php endforeach; ?>
			</select>
		</form>
		<?php
		if ( ! $c ) {
			echo '<p>Lägg till en tävling först.</p></div>';
			return;
		}

		$s        = OWLM_Schedule::settings( $c['id'] );
		$sessions = OWLM_Schedule::sessions( $c['id'] );
		$lifters  = OWLM_Registrations::lifters_for_competition( $c['id'] );
		$entries  = OWLM_Registrations::entries_for_competition( $c['id'] );
		$pool     = OWLM_Schedule::pool( $c['id'] );
		$roles    = OWLM_Schedule::roles();
		$counts   = OWLM_Schedule::lifter_counts( $c['id'] );

		$nonce_url = static fn( $action ) => wp_nonce_url( admin_url( 'admin-post.php?action=' . $action . '&competition=' . $c['id'] ), 'owlm_export_' . $c['id'] );
		printf(
			'<p class="owlm-downloads"><a class="button button-primary" href="%s">Ladda ner OWLCMS-fil med grupper</a> <a class="button" href="%s">Ladda ner körschema (Excel)</a> <a class="button" href="%s">Speakerlista</a></p>',
			esc_url( $nonce_url( 'owlm_export' ) ),
			esc_url( $nonce_url( 'owlm_export_schedule' ) ),
			esc_url( $nonce_url( 'owlm_export_speaker' ) )
		);

		foreach ( OWLM_Schedule::warnings( $c['id'] ) as $w ) {
			printf( '<div class="notice notice-warning inline"><p>%s</p></div>', esc_html( $w ) );
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'owlm_schedule_' . $c['id'] ); ?>
			<input type="hidden" name="action" value="owlm_schedule">
			<input type="hidden" name="competition" value="<?php echo (int) $c['id']; ?>">

			<h2 id="installningar">Inställningar</h2>
			<p class="description"><?php echo esc_html( count( $lifters ) ); ?> lyftare och <?php echo esc_html( count( $entries ) ); ?> föreningar är anmälda. Ändringar sparas med valfri knapp.</p>
			<table class="form-table" role="presentation">
				<tr>
					<th><label for="owlm_first_start">Första defilering</label></th>
					<td><input type="datetime-local" id="owlm_first_start" name="settings[first_start]" value="<?php echo esc_attr( str_replace( ' ', 'T', $s['first_start'] ) ); ?>"></td>
				</tr>
				<tr>
					<th>Grupper</th>
					<td>
						<label>Högst <input type="number" min="1" max="40" class="small-text" name="settings[group_size]" value="<?php echo (int) $s['group_size']; ?>"> lyftare per grupp</label><br>
						<label>Ordning <select name="settings[order]">
							<?php foreach ( OWLM_Schedule::orders() as $k => $label ) : ?>
								<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $s['order'], $k ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select></label><br>
						<label>Plattform <input type="text" class="small-text" name="settings[platform]" value="<?php echo esc_attr( $s['platform'] ); ?>"></label>
					</td>
				</tr>
				<tr>
					<th>Tider</th>
					<td>
						<label>Tävlingen startar <input type="number" min="0" max="60" class="small-text" name="settings[parade_before]" value="<?php echo (int) $s['parade_before']; ?>"> minuter efter defileringen</label><br>
						<label><input type="number" min="1" max="60" class="small-text" name="settings[minutes_per_lifter]" value="<?php echo (int) $s['minutes_per_lifter']; ?>"> minuter per lyftare, paus och defilering inräknade</label><br>
						<label>Invägningen börjar <input type="number" min="0" max="480" class="small-text" name="settings[weighin_before]" value="<?php echo (int) $s['weighin_before']; ?>"> minuter före tävlingsstart</label>
						<label>och pågår i <input type="number" min="0" max="240" class="small-text" name="settings[weighin_length]" value="<?php echo (int) $s['weighin_length']; ?>"> minuter</label>
						<p class="description">Defilering 09.00 ger tävlingsstart 09.10. Med 10 lyftare × 9 minuter startar nästa grupp 10.40, och dess defilering är 10.30, direkt när gruppen före är klar. Tiderna är cirka-tider. Starttiden i OWLCMS-filen är tävlingsstarten.</p>
						<label>Förmiddag är grupper som startar före <input type="time" name="settings[midday]" value="<?php echo esc_attr( $s['midday'] ); ?>"></label><br>
						<label><input type="checkbox" name="settings[rest_adjacent]" value="1" <?php checked( $s['rest_adjacent'], 1 ); ?>> Domare som lyfter dömer inte heller gruppen före sin egen (gruppen efter går bra)</label>
					</td>
				</tr>
				<tr>
					<th>Klovare</th>
					<td>
						<label><input type="number" min="0" max="20" class="small-text" name="settings[loaders_per_group]" value="<?php echo (int) $s['loaders_per_group']; ?>"> per grupp</label>,
						<label><input type="number" min="1" max="20" class="small-text" name="settings[loaders_per_club]" value="<?php echo (int) $s['loaders_per_club']; ?>"> från varje förening</label>
					</td>
				</tr>
				<tr>
					<th>Roller i domarschemat</th>
					<td class="owlm-roles">
						<?php foreach ( $roles as $key => $role ) : ?>
							<label><input type="checkbox" name="settings[roles][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $s['roles'], true ) ); ?>> <?php echo esc_html( $role[0] ); ?></label>
						<?php endforeach; ?>
					</td>
				</tr>
				<tr>
					<th>Föreningarna</th>
					<td><label><input type="checkbox" name="settings[published]" value="1" <?php checked( $s['published'], 1 ); ?>> Visa grupper, tider, klovarpass och domarpass under Mina anmälningar</label></td>
				</tr>
			</table>
			<p>
				<button class="button button-primary" name="do" value="save">Spara</button>
				<button class="button" name="do" value="groups" onclick="return confirm('Lyftarna delas in på nytt efter kön och anmäld total. Grupper med samma namn som förut behåller domare och klovare. Fortsätta?')">Föreslå grupper</button>
			</p>

			<h2 id="grupper">Grupper</h2>
			<?php if ( ! $sessions ) : ?>
				<p>Inga grupper än. Fyll i första defileringen och tryck på <strong>Föreslå grupper</strong>.</p>
			<?php else : ?>
				<table class="widefat striped owlm-sessions">
					<thead><tr><th>Grupp</th><th>Lyftare</th><th>Invägning</th><th>Defilering</th><th>Tävlingsstart</th><th>Plattform</th><th>Beskrivning</th><th>Ta bort</th></tr></thead>
					<tbody>
					<?php foreach ( $sessions as $i => $x ) : ?>
						<tr>
							<td>
								<input type="hidden" name="sessions[<?php echo (int) $i; ?>][id]" value="<?php echo (int) $x->id; ?>">
								<input type="hidden" name="sessions[<?php echo (int) $i; ?>][gender]" value="<?php echo esc_attr( $x->gender ); ?>">
								<input type="text" class="small-text" name="sessions[<?php echo (int) $i; ?>][name]" value="<?php echo esc_attr( $x->name ); ?>" required>
							</td>
							<td><?php echo (int) ( $counts[ (int) $x->id ] ?? 0 ); ?></td>
							<td><input type="datetime-local" name="sessions[<?php echo (int) $i; ?>][weighin_at]" value="<?php echo esc_attr( str_replace( ' ', 'T', OWLM_Schedule::clean_datetime( $x->weighin_at ) ) ); ?>"></td>
							<td><?php echo esc_html( OWLM_Schedule::time_of( OWLM_Schedule::parade_at( (string) $x->start_at, $s ) ) ); ?></td>
							<td><input type="datetime-local" name="sessions[<?php echo (int) $i; ?>][start_at]" value="<?php echo esc_attr( str_replace( ' ', 'T', OWLM_Schedule::clean_datetime( $x->start_at ) ) ); ?>"></td>
							<td><input type="text" class="small-text" name="sessions[<?php echo (int) $i; ?>][platform]" value="<?php echo esc_attr( $x->platform ); ?>"></td>
							<td><input type="text" name="sessions[<?php echo (int) $i; ?>][description]" value="<?php echo esc_attr( $x->description ); ?>"></td>
							<td><input type="checkbox" name="sessions[<?php echo (int) $i; ?>][delete]" value="1" aria-label="Ta bort <?php echo esc_attr( $x->name ); ?>"><?php self::hidden_officials( $i, $x ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p>
					<button class="button button-primary" name="do" value="save" onclick="this.form.anchor.value='grupper'">Spara grupper</button>
					<button class="button" name="do" value="times">Räkna om tider</button>
					<button class="button" name="do" value="add">Lägg till grupp</button>
				</p>

				<h3 id="lyftare">Gruppindelning</h3>
				<table class="widefat striped owlm-lifters">
					<thead><tr><th>Lyftare</th><th>Förening</th><th>Kön</th><th>Klass</th><th>Total</th><th>Grupp</th></tr></thead>
					<tbody>
					<?php
					$sorted = $lifters;
					usort(
						$sorted,
						static fn( $a, $b ) => array( $a->gender, OWLM_Registrations::entry_total( $a ), $a->last_name ) <=> array( $b->gender, OWLM_Registrations::entry_total( $b ), $b->last_name )
					);
					foreach ( $sorted as $l ) :
						?>
						<tr class="<?php echo $l->session_id ? '' : 'owlm-missing'; ?>">
							<td><?php echo esc_html( $l->first_name . ' ' . $l->last_name ); ?></td>
							<td><?php echo esc_html( $l->club ); ?></td>
							<td><?php echo esc_html( $l->gender ); ?></td>
							<td><?php echo esc_html( $l->weight_class ); ?></td>
							<td><?php echo (int) OWLM_Registrations::entry_total( $l ); ?></td>
							<td>
								<select name="lifter_session[<?php echo (int) $l->id; ?>]">
									<option value="0">Ingen grupp</option>
									<?php foreach ( $sessions as $x ) : ?>
										<option value="<?php echo (int) $x->id; ?>" <?php selected( (int) $l->session_id, (int) $x->id ); ?>><?php echo esc_html( $x->name ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p><button class="button button-primary" name="do" value="save" onclick="this.form.anchor.value='lyftare'">Spara gruppindelning</button></p>

				<h2 id="klovare">Klovare</h2>
				<p class="description">Antal klovare som varje förening ställer i varje grupp. Föreslå fördelar passen jämnt och undviker grupper där föreningen har egna lyftare.</p>
				<?php self::loaders_table( $sessions, $entries, $lifters ); ?>
				<p>
					<button class="button button-primary" name="do" value="save" onclick="this.form.anchor.value='klovare'">Spara klovare</button>
					<button class="button" name="do" value="loaders" onclick="return confirm('Nuvarande klovarfördelning ersätts. Fortsätta?')">Föreslå klovare</button>
				</p>

				<h2 id="domare">Domarschema</h2>
				<p class="description">Välj bland anmälda domare eller skriv ett namn. Föreslå fyller bara tomma rutor, ingen får döma en grupp där hen själv lyfter, och huvuddomaren tas från högsta domarkategorin.</p>
				<?php self::officials_table( $sessions, $pool, $s['roles'] ); ?>
				<p>
					<button class="button button-primary" name="do" value="save" onclick="this.form.anchor.value='domare'">Spara domarschema</button>
					<button class="button" name="do" value="officials">Föreslå domare</button>
					<button class="button-link-delete" name="do" value="clear_officials" onclick="return confirm('Hela domarschemat töms. Fortsätta?')">Töm domarschemat</button>
				</p>
				<?php self::pool_table( $pool, $sessions ); ?>
			<?php endif; ?>
			<input type="hidden" name="anchor" value="">
		</form>
		</div>
		<?php
	}

	/**
	 * Roller som inte visas i tabellen följer med dolda så att de inte försvinner vid sparning.
	 */
	private static function hidden_officials( $i, $x ) {
		$visible = OWLM_Schedule::settings( (int) $x->competition_id )['roles'];
		foreach ( (array) $x->officials as $role => $name ) {
			if ( ! in_array( $role, $visible, true ) ) {
				printf( '<input type="hidden" name="sessions[%d][officials][%s]" value="%s">', (int) $i, esc_attr( $role ), esc_attr( $name ) );
			}
		}
	}

	private static function loaders_table( array $sessions, array $entries, array $lifters ) {
		$clubs = array();
		foreach ( $entries as $e ) {
			$clubs[ $e->club ] = true;
		}
		foreach ( $sessions as $x ) {
			foreach ( array_keys( $x->loaders ) as $club ) {
				$clubs[ $club ] = true;
			}
		}
		ksort( $clubs );
		$busy = array();
		foreach ( $lifters as $l ) {
			if ( $l->session_id ) {
				$busy[ $l->club ][ (int) $l->session_id ] = ( $busy[ $l->club ][ (int) $l->session_id ] ?? 0 ) + 1;
			}
		}
		echo '<div class="owlm-scroll"><table class="widefat striped owlm-grid"><thead><tr><th>Förening</th>';
		foreach ( $sessions as $x ) {
			printf( '<th>%s<br><small>%s</small></th>', esc_html( $x->name ), esc_html( OWLM_Schedule::time_of( $x->start_at ) ) );
		}
		echo '<th>Klovare totalt</th><th>Lyftare</th></tr></thead><tbody>';
		foreach ( array_keys( $clubs ) as $club ) {
			$total = 0;
			printf( '<tr><th scope="row">%s</th>', esc_html( $club ) );
			foreach ( $sessions as $i => $x ) {
				$n      = (int) ( $x->loaders[ $club ] ?? 0 );
				$total += $n;
				$lifts  = (int) ( $busy[ $club ][ (int) $x->id ] ?? 0 );
				printf(
					'<td class="%s"><input type="number" min="0" max="20" class="tiny-text" name="sessions[%d][loaders][%s]" value="%s" aria-label="%s">%s</td>',
					$lifts ? 'owlm-busy' : '',
					(int) $i,
					esc_attr( $club ),
					$n ? (int) $n : '',
					esc_attr( $club . ', ' . $x->name . ( $lifts ? sprintf( ', %d lyftare i gruppen', $lifts ) : '' ) ),
					$lifts ? sprintf( '<br><small>%d lyfter</small>', $lifts ) : ''
				);
			}
			printf( '<td>%d</td><td>%d</td></tr>', (int) $total, (int) array_sum( $busy[ $club ] ?? array() ) );
		}
		echo '</tbody><tfoot><tr><th>Per grupp</th>';
		foreach ( $sessions as $x ) {
			printf( '<td>%d</td>', (int) array_sum( $x->loaders ) );
		}
		echo '<td></td><td></td></tr></tfoot></table></div>';
		echo '<p class="description"><span class="owlm-busy owlm-key"></span> Föreningen har lyftare i gruppen, antalet står i rutan. Förslaget låter föreningar klova efter att de tävlat, annars med minst en grupp emellan före sin egen. Föreningar med många lyftare sent klovar i början.</p>';
	}

	private static function officials_table( array $sessions, array $pool, array $visible ) {
		$roles   = OWLM_Schedule::roles();
		$clashes = $sessions ? OWLM_Schedule::clash_texts( (int) $sessions[0]->competition_id ) : array();
		echo '<datalist id="owlm-pool">';
		foreach ( $pool as $label => $p ) {
			printf( '<option value="%s">%s</option>', esc_attr( $label ), esc_html( $p['club'] ) );
		}
		echo '</datalist>';
		echo '<div class="owlm-scroll"><table class="widefat striped owlm-grid owlm-officials"><thead><tr><th>Grupp</th>';
		foreach ( $visible as $role ) {
			printf( '<th>%s</th>', esc_html( $roles[ $role ][0] ?? $role ) );
		}
		echo '</tr></thead><tbody>';
		foreach ( $sessions as $i => $x ) {
			printf( '<tr><th scope="row">%s<br><small>%s</small></th>', esc_html( $x->name ), esc_html( OWLM_Schedule::time_of( $x->start_at ) ) );
			foreach ( $visible as $role ) {
				$name     = (string) ( $x->officials[ $role ] ?? '' );
				$clash    = $clashes[ (int) $x->id ][ $role ] ?? '';
				$conflict = '' !== $clash || ( '' !== $name && isset( $pool[ $name ] ) && isset( $pool[ $name ]['blocked'][ (int) $x->id ] ) );
				printf(
					'<td><input type="text" list="owlm-pool" class="%s" name="sessions[%d][officials][%s]" value="%s" aria-label="%s"%s></td>',
					$conflict ? 'owlm-conflict' : '',
					(int) $i,
					esc_attr( $role ),
					esc_attr( $name ),
					esc_attr( $x->name . ', ' . ( $roles[ $role ][0] ?? $role ) ),
					'' !== $clash ? ' title="' . esc_attr( $clash ) . '"' : ''
				);
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function pool_table( array $pool, array $sessions ) {
		if ( ! $pool ) {
			echo '<p>Inga domare är anmälda än. Föreningarna anmäler domare i sin anmälan, och lyftare med domarnummer räknas också.</p>';
			return;
		}
		$names = array();
		$load  = array();
		foreach ( $sessions as $x ) {
			$names[ (int) $x->id ] = $x->name;
			foreach ( $x->officials as $name ) {
				$load[ $name ] = ( $load[ $name ] ?? 0 ) + 1;
			}
		}
		echo '<h3>Tillgängliga domare</h3><table class="widefat striped"><thead><tr><th>Namn</th><th>Förening</th><th>Kan döma</th><th>Lyfter i</th><th>Kan inte döma</th><th>Pass</th></tr></thead><tbody>';
		foreach ( $pool as $label => $p ) {
			$lifts = array();
			foreach ( $p['lifts_in'] as $sid ) {
				$lifts[] = $names[ $sid ] ?? '';
			}
			$blocked = array();
			foreach ( array_keys( $p['blocked'] ?? array() ) as $sid ) {
				$blocked[] = $names[ $sid ] ?? '';
			}
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%d</td></tr>',
				esc_html( $label ),
				esc_html( $p['club'] ),
				esc_html( OWLM_Schedule::slots()[ OWLM_Schedule::clean_slot( $p['slot'] ?? 'day' ) ] ),
				esc_html( implode( ', ', array_filter( $lifts ) ) ),
				esc_html( implode( ', ', array_filter( $blocked ) ) ),
				(int) ( $load[ $label ] ?? 0 )
			);
		}
		echo '</tbody></table>';
	}

	private static function styles() {
		?>
		<style>
			.owlm-schedule .owlm-pick { margin: 1em 0; }
			.owlm-schedule .owlm-roles label { display: inline-block; min-width: 13em; margin: 0 1em .4em 0; }
			.owlm-schedule .owlm-scroll { overflow-x: auto; }
			.owlm-schedule .owlm-grid th, .owlm-schedule .owlm-grid td { white-space: nowrap; }
			.owlm-schedule .owlm-officials input { width: 15em; }
			.owlm-schedule .owlm-busy { background: #fcf0d4 !important; }
			.owlm-schedule .owlm-key { display: inline-block; width: 1em; height: 1em; vertical-align: middle; border: 1px solid #dba617; }
			.owlm-schedule .owlm-conflict { border-color: #d63638 !important; background: #fcf0f1; }
			.owlm-schedule .owlm-missing td { color: #b32d2e; }
			.owlm-schedule .owlm-sessions input[type=text]:not(.small-text) { width: 100%; }
		</style>
		<?php
	}
}
