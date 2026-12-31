<?php
/**
 * Tävlingar som egen inläggstyp med inställningar.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Competitions {

	const POST_TYPE = 'owlm_competition';

	/** Fält som sparas som metadata. nyckel => standardvärde. */
	const FIELDS = array(
		'date'        => '',
		'end_date'    => '',
		'city'        => '',
		'site'        => '',
		'organizer'   => '',
		'kind'        => '',
		'weight_mode' => OWLM_Data::MODE_NONE,
		'price'       => '0',
		'status'      => OWLM_Data::STATUS_HIDDEN,
		'deadline'    => '',
		'team_types'  => '1',
		'max_lifters' => '0',
		'capacity'    => '0',
		'judge_discount' => '0',
		'invoice_days'   => '10',
		'officials'   => '1',
		'whatsapp'    => '',
		'lunch'       => '1',
		'show_entries' => 'public',
		'band_size'    => '10',
		'lunch_options'   => OWLM_Data::DEFAULT_LUNCH,
		'allergy_options' => OWLM_Data::DEFAULT_ALLERGIES,
	);

	/** Fält som följer med i en mall per tävlingstyp. Datum och status är unika per tävling. */
	const TEMPLATE_FIELDS = array( 'weight_mode', 'city', 'site', 'organizer', 'price', 'max_lifters', 'capacity', 'judge_discount', 'invoice_days', 'officials', 'whatsapp', 'team_types', 'show_entries', 'band_size', 'lunch', 'lunch_options', 'allergy_options' );

	const TEMPLATE_OPTION = 'owlm_kind_templates';

	/**
	 * Mallar per tävlingstyp: kind => array( fält => värde, 'schedule' => körschemainställningar ).
	 */
	public static function templates() {
		$t = get_option( self::TEMPLATE_OPTION, array() );
		return is_array( $t ) ? array_intersect_key( $t, OWLM_Data::kinds() ) : array();
	}

	public static function template( $kind ) {
		return self::templates()[ $kind ] ?? null;
	}

	/**
	 * Bygger en mall av en tävlings inställningar.
	 */
	public static function make_template( array $values, array $schedule = array() ) {
		$tpl = array_intersect_key( $values, array_flip( self::TEMPLATE_FIELDS ) );
		if ( $schedule ) {
			// Starttid och publicering gäller en enskild tävling och följer inte med.
			unset( $schedule['first_start'], $schedule['published'] );
			$tpl['schedule'] = $schedule;
		}
		return $tpl;
	}

	public static function save_template( $kind, array $tpl ) {
		if ( ! array_key_exists( $kind, OWLM_Data::kinds() ) ) {
			return;
		}
		$all          = self::templates();
		$all[ $kind ] = $tpl;
		update_option( self::TEMPLATE_OPTION, $all, false );
	}

	public static function delete_template( $kind ) {
		$all = self::templates();
		unset( $all[ $kind ] );
		update_option( self::TEMPLATE_OPTION, $all, false );
	}

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_post_type' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'save_post_' . self::POST_TYPE, array( __CLASS__, 'save' ), 10, 2 );
		add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
	}

	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'       => array(
					'name'          => 'Tävlingar',
					'singular_name' => 'Tävling',
					'add_new'       => 'Lägg till tävling',
					'add_new_item'  => 'Lägg till tävling',
					'edit_item'     => 'Redigera tävling',
					'all_items'     => 'Alla tävlingar',
					'menu_name'     => 'Tävlingsanmälan',
				),
				'public'       => false,
				'show_ui'      => true,
				'show_in_menu' => true,
				'menu_icon'    => 'dashicons-awards',
				'supports'     => array( 'title', 'editor' ),
				'capability_type' => 'post',
				'map_meta_cap' => true,
			)
		);
	}

	/**
	 * Hämtar alla inställningar för en tävling.
	 */
	public static function get( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return null;
		}
		$c = array(
			'id'          => (int) $post->ID,
			'title'       => $post->post_title,
			'description' => $post->post_content,
			'published'   => 'publish' === $post->post_status,
		);
		foreach ( self::FIELDS as $key => $default ) {
			$val       = get_post_meta( $post->ID, '_owlm_' . $key, true );
			$c[ $key ] = '' === $val ? $default : $val;
		}
		$c['price']       = (float) $c['price'];
		$c['max_lifters']    = (int) $c['max_lifters'];
		$c['capacity']       = (int) $c['capacity'];
		$c['judge_discount'] = (float) $c['judge_discount'];
		$c['invoice_days']   = max( 1, (int) $c['invoice_days'] );
		$c['test']           = (bool) get_post_meta( $post->ID, '_owlm_test', true );
		return $c;
	}

	/**
	 * Vem som ser listan över anmälda.
	 */
	public static function entry_visibility() {
		return array(
			'public' => 'Alla, även utan inloggning',
			'clubs'  => 'Bara föreningar som har anmält',
			'0'      => 'Bara arrangören',
		);
	}

	/**
	 * Tävlingens synlighet för anmälda. Äldre värdet 1 betyder föreningar som anmält.
	 */
	public static function visibility( array $c ) {
		$v = (string) ( $c['show_entries'] ?? 'public' );
		return '1' === $v ? 'clubs' : ( array_key_exists( $v, self::entry_visibility() ) ? $v : 'public' );
	}

	/**
	 * Rensar en textruta med ett alternativ per rad.
	 */
	private static function clean_lines( $raw ) {
		return implode( "\n", array_map( 'sanitize_text_field', OWLM_Data::lines( $raw ) ) );
	}

	/**
	 * WhatsApp-länk för tävlingen, annars den allmänna från Inställningar.
	 */
	public static function whatsapp_url( array $c ) {
		return $c['whatsapp'] ? $c['whatsapp'] : (string) get_option( 'owlm_whatsapp', '' );
	}

	public static function is_open( array $c ) {
		return $c['published'] && OWLM_Data::STATUS_OPEN === $c['status'] && ! self::deadline_passed( $c ) && self::test_allowed( $c );
	}

	/**
	 * Sant från midnatt efter sista anmälningsdagen, i sajtens tidszon.
	 * Då stängs anmälan av sig själv, utan att statusen ändras.
	 *
	 * @param array       $c     Tävlingen.
	 * @param string|null $today Y-m-d, för test. Annars dagens datum på sajten.
	 */
	public static function deadline_passed( array $c, $today = null ) {
		$deadline = (string) ( $c['deadline'] ?? '' );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $deadline ) ) {
			return false;
		}
		$today = null === $today ? current_time( 'Y-m-d' ) : (string) $today;
		return $today > $deadline;
	}

	public static function is_visible( array $c ) {
		return $c['published'] && OWLM_Data::STATUS_HIDDEN !== $c['status'] && self::test_allowed( $c );
	}

	/** Testtävlingar syns bara för den som får se anmälningarna. */
	private static function test_allowed( array $c ) {
		return empty( $c['test'] ) || current_user_can( OWLM_Export::capability() );
	}

	/**
	 * Tävlingar som visas för föreningar, sorterade på datum.
	 */
	public static function visible() {
		$posts = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 200,
				'meta_key'       => '_owlm_date',
				'orderby'        => 'meta_value',
				'order'          => 'ASC',
				'meta_query'     => array(
					array(
						'key'     => '_owlm_status',
						'value'   => array( OWLM_Data::STATUS_OPEN, OWLM_Data::STATUS_LOCKED ),
						'compare' => 'IN',
					),
				),
			)
		);
		return array_filter( array_filter( array_map( array( __CLASS__, 'get' ), wp_list_pluck( $posts, 'ID' ) ) ), array( __CLASS__, 'is_visible' ) );
	}

	public static function add_meta_box() {
		add_meta_box( 'owlm_settings', 'Inställningar för anmälan', array( __CLASS__, 'render_meta_box' ), self::POST_TYPE, 'normal', 'high' );
	}

	public static function render_meta_box( $post ) {
		$c = self::get( $post->ID );
		wp_nonce_field( 'owlm_save_competition', 'owlm_competition_nonce' );
		$select = static function ( $name, $options, $current ) {
			echo '<select name="owlm[' . esc_attr( $name ) . ']" id="owlm_' . esc_attr( $name ) . '">';
			foreach ( $options as $value => $label ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $current, $value, false ), esc_html( $label ) );
			}
			echo '</select>';
		};
		?>
		<table class="form-table owlm-admin-table">
			<tr>
				<th><label for="owlm_status">Anmälan</label></th>
				<td>
					<?php $select( 'status', OWLM_Data::statuses(), $c['status'] ); ?>
					<p class="description">Öppen betyder att föreningar kan anmäla och ändra. Välj Låst när du vill stoppa alla ändringar.</p>
				</td>
			</tr>
			<tr>
				<th><label for="owlm_kind">Typ av tävling</label></th>
				<td><?php $select( 'kind', OWLM_Data::kinds(), $c['kind'] ); ?></td>
			</tr>
			<tr>
				<th>Mall</th>
				<td>
					<?php
					$templates = self::templates();
					$is_new    = ! $post->ID || 'auto-draft' === $post->post_status;
					?>
					<button type="button" class="button" id="owlm_apply_template" <?php disabled( ! isset( $templates[ $c['kind'] ] ) ); ?>>Fyll i från mallen</button>
					<label style="margin-left:1em"><input type="checkbox" name="owlm[save_template]" value="1"> Spara de här inställningarna som mall för tävlingstypen</label>
					<p class="description" id="owlm_template_info">
						<?php echo $is_new ? 'Välj typ av tävling så fylls pris och övriga inställningar i från mallen.' : 'Mallen fyller i pris, plats, viktklasser och körschemats inställningar. Datum och status rörs inte.'; ?>
					</p>
				</td>
			</tr>
			<tr>
				<th><label for="owlm_weight_mode">Viktklasser</label></th>
				<td><?php $select( 'weight_mode', OWLM_Data::weight_modes(), $c['weight_mode'] ); ?></td>
			</tr>
			<tr>
				<th><label for="owlm_date">Datum</label></th>
				<td>
					<input type="date" name="owlm[date]" id="owlm_date" value="<?php echo esc_attr( $c['date'] ); ?>">
					till <input type="date" name="owlm[end_date]" value="<?php echo esc_attr( $c['end_date'] ); ?>" aria-label="Slutdatum">
				</td>
			</tr>
			<tr>
				<th><label for="owlm_city">Ort</label></th>
				<td><input type="text" class="regular-text" name="owlm[city]" id="owlm_city" value="<?php echo esc_attr( $c['city'] ); ?>"></td>
			</tr>
			<tr>
				<th><label for="owlm_site">Plats</label></th>
				<td><input type="text" class="regular-text" name="owlm[site]" id="owlm_site" value="<?php echo esc_attr( $c['site'] ); ?>"></td>
			</tr>
			<tr>
				<th><label for="owlm_organizer">Arrangör</label></th>
				<td><input type="text" class="regular-text" name="owlm[organizer]" id="owlm_organizer" value="<?php echo esc_attr( $c['organizer'] ); ?>"></td>
			</tr>
			<tr>
				<th><label for="owlm_price">Pris per lyftare (kr)</label></th>
				<td><input type="number" min="0" step="1" name="owlm[price]" id="owlm_price" value="<?php echo esc_attr( $c['price'] ); ?>"></td>
			</tr>
			<tr>
				<th><label for="owlm_deadline">Sista anmälningsdag</label></th>
				<td>
					<input type="date" name="owlm[deadline]" id="owlm_deadline" value="<?php echo esc_attr( $c['deadline'] ); ?>">
					<p class="description">Anmälan stängs automatiskt vid midnatt efter den här dagen. Lämna tomt om du vill stänga själv med Låst ovan.</p>
				</td>
			</tr>
			<tr>
				<th><label for="owlm_invoice_days">Betaltid för faktura (dagar)</label></th>
				<td>
					<input type="number" min="1" max="60" step="1" name="owlm[invoice_days]" id="owlm_invoice_days" value="<?php echo esc_attr( $c['invoice_days'] ); ?>">
					<p class="description">Gäller föreningar som väljer Faktura i kassan. Fakturan förfaller aldrig senare än sista anmälningsdag.</p>
				</td>
			</tr>
			<tr>
				<th><label for="owlm_capacity">Max antal lyftare i tävlingen</label></th>
				<td>
					<input type="number" min="0" step="1" name="owlm[capacity]" id="owlm_capacity" value="<?php echo esc_attr( $c['capacity'] ); ?>"> <span class="description">0 = ingen gräns</span>
					<p class="description">Hur många som får plats totalt. Föreningarna ser hur många platser som är kvar, och när det är fullt går det inte att lägga till fler. Du kan alltid lägga till lyftare själv under Anmälda.</p>
				</td>
			</tr>
			<tr>
				<th><label for="owlm_max_lifters">Max lyftare per förening</label></th>
				<td><input type="number" min="0" step="1" name="owlm[max_lifters]" id="owlm_max_lifters" value="<?php echo esc_attr( $c['max_lifters'] ); ?>"> <span class="description">0 = ingen gräns</span></td>
			</tr>
			<tr>
				<th><label for="owlm_judge_discount">Rabatt för lyftare som dömer (kr)</label></th>
				<td>
					<input type="number" min="0" step="1" name="owlm[judge_discount]" id="owlm_judge_discount" value="<?php echo esc_attr( $c['judge_discount'] ); ?>">
					<p class="description">Dras av per lyftare som också är anmäld som domare med giltigt domarnummer. 0 = ingen rabatt.</p>
				</td>
			</tr>
			<tr>
				<th>Domare</th>
				<td><label><input type="checkbox" name="owlm[officials]" value="1" <?php checked( $c['officials'], '1' ); ?>> Låt föreningen anmäla domare (kostnadsfritt)</label></td>
			</tr>
			<tr>
				<th>Översikt över anmälda</th>
				<td><select name="owlm[show_entries]">
					<?php foreach ( self::entry_visibility() as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( self::visibility( $c ), $key ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="description">Visar namn, förening, startvikter och tävlings-PB. Födelseår och kontaktuppgifter visas aldrig.</p>
				<p><label>Byt färg var <input type="number" min="0" max="50" step="1" name="owlm[band_size]" value="<?php echo esc_attr( $c['band_size'] ); ?>" style="width:60px"> lyftare</label> <span class="description">Ger en ungefärlig bild av hur många grupper det blir. 0 = ingen färg. När körschemat är publicerat visas grupperna i stället.</span></p></td>
			</tr>
			<tr>
				<th>Lunch till domarna</th>
				<td>
					<label><input type="checkbox" name="owlm[lunch]" value="1" <?php checked( $c['lunch'], '1' ); ?>> Fråga domarna om lunch och allergier</label>
					<p><label for="owlm_lunch_options">Lunchalternativ, ett per rad</label><br>
					<textarea name="owlm[lunch_options]" id="owlm_lunch_options" rows="4" cols="30"><?php echo esc_textarea( $c['lunch_options'] ); ?></textarea></p>
					<p><label for="owlm_allergy_options">Allergier att kryssa i, en per rad</label><br>
					<textarea name="owlm[allergy_options]" id="owlm_allergy_options" rows="3" cols="30"><?php echo esc_textarea( $c['allergy_options'] ); ?></textarea></p>
					<p class="description">Domaren väljer en lunch och kan kryssa i allergier eller skriva egna. Tom ruta ger standardvalen.</p>
				</td>
			</tr>
			<tr>
				<th><label for="owlm_whatsapp">Länk till WhatsApp-grupp</label></th>
				<td>
					<input type="url" class="regular-text" name="owlm[whatsapp]" id="owlm_whatsapp" value="<?php echo esc_attr( $c['whatsapp'] ); ?>" placeholder="https://chat.whatsapp.com/...">
					<p class="description">Lämna tomt för att använda länken under Inställningar.</p>
				</td>
			</tr>
			<tr>
				<th>Lagtyper</th>
				<td>
					<label><input type="checkbox" name="owlm[team_types]" value="1" <?php checked( $c['team_types'], '1' ); ?>> Låt föreningen kryssa i vilka lag den betalat för</label>
				</td>
			</tr>
		</table>
		<?php // Skriptet ligger efter fälten så att alla finns när mallen fylls i. ?>
		<script>
		( function () {
			var templates = <?php echo wp_json_encode( (object) $templates ); ?>;
			var isNew = <?php echo $is_new ? 'true' : 'false'; ?>;
			var kind = document.getElementById( 'owlm_kind' );
			var btn = document.getElementById( 'owlm_apply_template' );
			function apply() {
				var t = templates[ kind.value ];
				if ( ! t ) { return; }
				Object.keys( t ).forEach( function ( key ) {
					if ( 'schedule' === key ) { return; }
					var el = document.querySelector( '[name="owlm[' + key + ']"]' );
					if ( ! el ) { return; }
					if ( 'checkbox' === el.type ) { el.checked = '1' === String( t[ key ] ); } else { el.value = t[ key ]; }
				} );
			}
			function refresh() { btn.disabled = ! templates[ kind.value ]; }
			kind.addEventListener( 'change', function () { refresh(); if ( isNew ) { apply(); } } );
			btn.addEventListener( 'click', apply );
			refresh();
			if ( isNew && templates[ kind.value ] ) { apply(); }
		}() );
		</script>
		<?php
		if ( $post->ID && 'auto-draft' !== $post->post_status ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=owlm_export&competition=' . $post->ID ), 'owlm_export_' . $post->ID );
			$logos = wp_nonce_url( admin_url( 'admin-post.php?action=owlm_export_logos&competition=' . $post->ID ), 'owlm_export_' . $post->ID );
			$list  = admin_url( 'edit.php?post_type=' . self::POST_TYPE . '&page=owlm-entries&competition=' . $post->ID );
			echo '<p><a class="button button-primary" href="' . esc_url( $url ) . '">Ladda ner OWLCMS-fil</a> ';
			$officials = wp_nonce_url( admin_url( 'admin-post.php?action=owlm_export_officials&competition=' . $post->ID ), 'owlm_export_' . $post->ID );
			echo '<a class="button" href="' . esc_url( $logos ) . '">Ladda ner klubbloggor</a> ';
			$speaker   = wp_nonce_url( admin_url( 'admin-post.php?action=owlm_export_speaker&competition=' . $post->ID ), 'owlm_export_' . $post->ID );
			echo '<a class="button" href="' . esc_url( $officials ) . '">Ladda ner domare</a> ';
			echo '<a class="button" href="' . esc_url( $speaker ) . '">Ladda ner speakerlista</a> ';
			echo '<a class="button" href="' . esc_url( $list ) . '">Visa anmälda</a> ';
			echo '<a class="button" href="' . esc_url( OWLM_Schedule_Admin::url( $post->ID ) ) . '">Körschema</a></p>';
		}
	}

	public static function save( $post_id, $post ) {
		if ( ! isset( $_POST['owlm_competition_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['owlm_competition_nonce'] ), 'owlm_save_competition' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$in = isset( $_POST['owlm'] ) && is_array( $_POST['owlm'] ) ? wp_unslash( $_POST['owlm'] ) : array();

		$clean = array(
			'date'        => self::clean_date( $in['date'] ?? '' ),
			'end_date'    => self::clean_date( $in['end_date'] ?? '' ),
			'city'        => sanitize_text_field( $in['city'] ?? '' ),
			'site'        => sanitize_text_field( $in['site'] ?? '' ),
			'organizer'   => sanitize_text_field( $in['organizer'] ?? '' ),
			'kind'        => array_key_exists( $in['kind'] ?? '', OWLM_Data::kinds() ) ? $in['kind'] : '',
			'weight_mode' => array_key_exists( $in['weight_mode'] ?? '', OWLM_Data::weight_modes() ) ? $in['weight_mode'] : OWLM_Data::MODE_NONE,
			'price'       => (string) max( 0, (float) ( $in['price'] ?? 0 ) ),
			'status'      => array_key_exists( $in['status'] ?? '', OWLM_Data::statuses() ) ? $in['status'] : OWLM_Data::STATUS_HIDDEN,
			'deadline'    => self::clean_date( $in['deadline'] ?? '' ),
			'team_types'  => empty( $in['team_types'] ) ? '0' : '1',
			'max_lifters' => (string) max( 0, (int) ( $in['max_lifters'] ?? 0 ) ),
			'capacity'    => (string) max( 0, (int) ( $in['capacity'] ?? 0 ) ),
			'judge_discount' => (string) max( 0, (float) ( $in['judge_discount'] ?? 0 ) ),
			'invoice_days'   => (string) max( 1, min( 60, (int) ( $in['invoice_days'] ?? 10 ) ) ),
			'officials'   => empty( $in['officials'] ) ? '0' : '1',
			'whatsapp'    => esc_url_raw( $in['whatsapp'] ?? '' ),
			'lunch'       => empty( $in['lunch'] ) ? '0' : '1',
			'show_entries' => array_key_exists( $in['show_entries'] ?? '', self::entry_visibility() ) ? $in['show_entries'] : 'public',
			'band_size'    => (string) max( 0, min( 50, (int) ( $in['band_size'] ?? 10 ) ) ),
			'lunch_options'   => self::clean_lines( $in['lunch_options'] ?? '' ),
			'allergy_options' => self::clean_lines( $in['allergy_options'] ?? '' ),
		);
		foreach ( $clean as $key => $val ) {
			update_post_meta( $post_id, '_owlm_' . $key, $val );
		}

		// En ny tävling får körschemats inställningar från mallen för sin typ.
		$tpl = $clean['kind'] ? self::template( $clean['kind'] ) : null;
		if ( $tpl && ! empty( $tpl['schedule'] ) && ! get_post_meta( $post_id, OWLM_Schedule::META, true ) ) {
			update_post_meta( $post_id, OWLM_Schedule::META, array_merge( OWLM_Schedule::default_settings(), $tpl['schedule'] ) );
		}

		if ( ! empty( $in['save_template'] ) && $clean['kind'] ) {
			self::save_template( $clean['kind'], self::make_template( $clean, OWLM_Schedule::settings( $post_id ) ) );
		}
	}

	private static function clean_date( $value ) {
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $value ) ? $value : '';
	}

	public static function columns( $cols ) {
		$new = array();
		foreach ( $cols as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'title' === $key ) {
				$new['owlm_date']    = 'Datum';
				$new['owlm_status']  = 'Anmälan';
				$new['owlm_lifters'] = 'Anmälda lyftare';
			}
		}
		unset( $new['date'] );
		return $new;
	}

	public static function column( $col, $post_id ) {
		$c = self::get( $post_id );
		if ( ! $c ) {
			return;
		}
		if ( 'owlm_date' === $col ) {
			echo esc_html( $c['date'] );
		} elseif ( 'owlm_status' === $col ) {
			echo esc_html( OWLM_Data::statuses()[ $c['status'] ] ?? '' );
		} elseif ( 'owlm_lifters' === $col ) {
			echo (int) OWLM_Registrations::count_lifters( $post_id );
			if ( $c['capacity'] > 0 ) {
				echo ' / ' . (int) $c['capacity'];
			}
		}
	}
}
