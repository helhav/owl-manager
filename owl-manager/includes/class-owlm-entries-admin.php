<?php
/**
 * Adminsidan Anmälda: flikarna Föreningar, Lyftare och Domare per tävling.
 * Arrangören kan ändra, ta bort och lägga till lyftare och domare och kontrollera licenser.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Entries_Admin {

	const SLUG = 'owlm-entries';

	public static function init() {
		add_action( 'admin_post_owlm_admin_lifter', array( __CLASS__, 'handle_lifter' ) );
		add_action( 'admin_post_owlm_admin_official', array( __CLASS__, 'handle_official' ) );
		add_action( 'admin_post_owlm_admin_entry', array( __CLASS__, 'handle_entry' ) );
		add_action( 'admin_post_owlm_admin_mail', array( __CLASS__, 'handle_mail' ) );
	}

	public static function tabs() {
		return array(
			'foreningar' => 'Föreningar',
			'lyftare'    => 'Lyftare',
			'domare'     => 'Domare',
			'mejl'       => 'Skicka mejl',
		);
	}

	public static function url( $competition_id, $tab = 'foreningar', array $args = array() ) {
		return add_query_arg(
			array_merge(
				array(
					'post_type'   => OWLM_Competitions::POST_TYPE,
					'page'        => self::SLUG,
					'competition' => (int) $competition_id,
					'tab'         => $tab,
				),
				$args
			),
			admin_url( 'edit.php' )
		);
	}

	private static function guard() {
		if ( ! current_user_can( OWLM_Export::capability() ) ) {
			wp_die( 'Du har inte behörighet.', 403 );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Sidan                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Tävlingarna i rullgardinen: öppna först, sedan kommande, dolda och avslutade.
	 * Närmast i tid kommer först i varje grupp, avslutade med den senaste först.
	 *
	 * @return array[] etikett => lista med tävlingar
	 */
	public static function competition_groups() {
		$posts = get_posts(
			array(
				'post_type'      => OWLM_Competitions::POST_TYPE,
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => 500,
			)
		);
		$list = array();
		foreach ( $posts as $p ) {
			$c = OWLM_Competitions::get( $p->ID );
			if ( $c ) {
				$list[] = $c;
			}
		}
		return self::group_competitions( $list, wp_date( 'Y-m-d' ) );
	}

	/**
	 * Delar upp tävlingar i grupper. Ren funktion så att den går att testa.
	 *
	 * @param array[] $list  tävlingar från OWLM_Competitions::get()
	 * @param string  $today Y-m-d
	 */
	public static function group_competitions( array $list, $today ) {
		$groups = array( 'Öppna för anmälan' => array(), 'Kommande' => array(), 'Dolda' => array(), 'Avslutade' => array() );
		foreach ( $list as $c ) {
			$date = (string) ( $c['date'] ?? '' );
			if ( '' !== $date && $date < $today ) {
				$key = 'Avslutade';
			} elseif ( ! $c['published'] || OWLM_Data::STATUS_HIDDEN === $c['status'] ) {
				$key = 'Dolda';
			} elseif ( OWLM_Data::STATUS_OPEN === $c['status'] && ! OWLM_Competitions::deadline_passed( $c, $today ) ) {
				$key = 'Öppna för anmälan';
			} else {
				$key = 'Kommande';
			}
			$groups[ $key ][] = $c;
		}
		$asc = static function ( $a, $b ) {
			// Tävlingar utan datum hamnar sist i gruppen.
			$x = '' === (string) $a['date'] ? '9999' : $a['date'];
			$y = '' === (string) $b['date'] ? '9999' : $b['date'];
			return strcmp( $x, $y ) ?: strcmp( $a['title'], $b['title'] );
		};
		foreach ( array( 'Öppna för anmälan', 'Kommande', 'Dolda' ) as $key ) {
			usort( $groups[ $key ], $asc );
		}
		usort( $groups['Avslutade'], static function ( $a, $b ) use ( $asc ) {
			return $asc( $b, $a );
		} );
		return $groups;
	}

	public static function page() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$groups  = self::competition_groups();
		$first   = 0;
		foreach ( $groups as $list ) {
			if ( $list ) {
				$first = $list[0]['id'];
				break;
			}
		}
		$current = absint( $_GET['competition'] ?? $first );
		$c       = $current ? OWLM_Competitions::get( $current ) : null;
		$tab     = sanitize_key( $_GET['tab'] ?? 'foreningar' );
		$tab     = isset( self::tabs()[ $tab ] ) ? $tab : 'foreningar';
		$edit    = absint( $_GET['edit'] ?? 0 );
		$add     = ! empty( $_GET['add'] );
		$filter  = absint( $_GET['entry'] ?? 0 );
		// phpcs:enable
		?>
		<div class="wrap owlm-admin">
			<h1 class="wp-heading-inline">Anmälda</h1>
			<form method="get" style="display:inline-block;margin-left:1em">
				<input type="hidden" name="post_type" value="<?php echo esc_attr( OWLM_Competitions::POST_TYPE ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>">
				<select name="competition" onchange="this.form.submit()">
					<?php foreach ( $groups as $label => $list ) : ?>
						<?php if ( $list ) : ?>
							<optgroup label="<?php echo esc_attr( $label ); ?>">
								<?php foreach ( $list as $p ) : ?>
									<option value="<?php echo (int) $p['id']; ?>" <?php selected( $current, $p['id'] ); ?>><?php echo esc_html( $p['title'] . ( $p['date'] ? ' (' . $p['date'] . ')' : '' ) ); ?></option>
								<?php endforeach; ?>
							</optgroup>
						<?php endif; ?>
					<?php endforeach; ?>
				</select>
			</form>
			<hr class="wp-header-end">
			<?php
			if ( ! $c ) {
				echo '<p>Ingen tävling vald.</p></div>';
				return;
			}
			$entries   = OWLM_Registrations::entries_for_competition( $c['id'] );
			$lifters   = OWLM_Registrations::lifters_for_competition( $c['id'] );
			$officials = OWLM_Registrations::officials_for_competition( $c['id'] );
			$counts    = array( 'foreningar' => count( $entries ), 'lyftare' => count( $lifters ), 'domare' => count( $officials ) + count( self::judging_lifters( $lifters, $officials ) ), 'mejl' => count( self::mail_recipients( $entries ) ) );

			echo '<nav class="nav-tab-wrapper">';
			foreach ( self::tabs() as $key => $label ) {
				printf(
					'<a href="%s" class="nav-tab%s">%s <span class="count">(%d)</span></a>',
					esc_url( self::url( $c['id'], $key ) ),
					$key === $tab ? ' nav-tab-active' : '',
					esc_html( $label ),
					(int) $counts[ $key ]
				);
			}
			echo '</nav>';

			$export = wp_nonce_url( admin_url( 'admin-post.php?action=owlm_export&competition=' . $c['id'] ), 'owlm_export_' . $c['id'] );
			printf( '<div class="owlm-admin-actions" style="display:flex;flex-wrap:wrap;gap:6px;align-items:flex-start;margin:1em 0"><a class="button" href="%s">Ladda ner OWLCMS-fil</a> <a class="button" href="%s" title="Betalningar, avgifter och netto för bokföringen, med avstämning per förening">Verifikat för bokföringen</a> ', esc_url( $export ), esc_url( OWLM_Ledger::url( $c['id'] ) ) );
			OWLM_Ledger::mail_form( $c );
			printf( ' <a class="button" href="%s" target="_blank" rel="noopener">Förhandsgranska tävlingen</a></div>', esc_url( OWLM_Frontend::preview_url( $c['id'] ) ) );

			if ( 'lyftare' === $tab ) {
				if ( $edit || $add ) {
					self::lifter_form( $c, $entries, $edit ? OWLM_Registrations::get_lifter( $edit ) : null );
				} else {
					self::lifters_tab( $c, $entries, $lifters, $filter );
				}
			} elseif ( 'domare' === $tab ) {
				if ( $edit || $add ) {
					self::official_form( $c, $entries, $edit ? OWLM_Registrations::get_official( $edit ) : null );
				} else {
					self::officials_tab( $c, $entries, $officials, $filter, $lifters );
				}
			} elseif ( 'mejl' === $tab ) {
				self::mail_tab( $c, $entries, $lifters );
			} else {
				self::clubs_tab( $c, $entries, $lifters, $officials );
			}
			?>
		</div>
		<style>
			.owlm-admin .owlm-st { display:inline-block; padding:1px 8px; border-radius:10px; font-size:12px; white-space:nowrap; }
			.owlm-admin .owlm-st--ok { background:#e6f4ea; color:#1a7f37; }
			.owlm-admin .owlm-st--warn { background:#fff4ce; color:#7a5b00; }
			.owlm-admin .owlm-st--no { background:#f0f0f1; color:#50575e; }
			.owlm-admin .owlm-st--info { background:#e7f0fa; color:#0a4b78; }
			.owlm-admin .owlm-toolbar { display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin:12px 0; }
			.owlm-admin .owlm-hits { margin:6px 0 0; max-width:480px; }
			.owlm-admin .owlm-hits button { display:block; width:100%; text-align:left; margin:2px 0; }
			.owlm-admin td .row-actions { left:0; }
		</style>
		<?php
	}

	private static function status_badge( $status ) {
		$map = array(
			OWLM_Registrations::LICENSE_OK        => array( 'Licens OK', 'ok' ),
			OWLM_Registrations::LICENSE_ORDERED   => array( 'Licens beställd', 'warn' ),
			OWLM_Registrations::LICENSE_UNCHECKED => array( 'Ej kontrollerad', 'no' ),
		);
		$b = $map[ $status ] ?? $map[ OWLM_Registrations::LICENSE_UNCHECKED ];
		return sprintf( '<span class="owlm-st owlm-st--%s">%s</span>', esc_attr( $b[1] ), esc_html( $b[0] ) );
	}

	private static function entry_filter( array $c, $tab, array $entries, $filter ) {
		printf( '<form method="get" style="display:inline">' );
		foreach ( array( 'post_type' => OWLM_Competitions::POST_TYPE, 'page' => self::SLUG, 'competition' => $c['id'], 'tab' => $tab ) as $k => $v ) {
			printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $k ), esc_attr( (string) $v ) );
		}
		echo '<select name="entry" onchange="this.form.submit()"><option value="0">Alla föreningar</option>';
		foreach ( $entries as $e ) {
			printf( '<option value="%d"%s>%s</option>', (int) $e->id, selected( $filter, (int) $e->id, false ), esc_html( $e->club ) );
		}
		echo '</select></form>';
	}

	private static function entries_by_id( array $entries ) {
		$out = array();
		foreach ( $entries as $e ) {
			$out[ (int) $e->id ] = $e;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Föreningar                                                          */
	/* ------------------------------------------------------------------ */

	private static function clubs_tab( array $c, array $entries, array $lifters, array $officials ) {
		if ( ! $entries ) {
			echo '<p>Inga anmälningar än.</p>';
			return;
		}
		$nl = array();
		$no = array();
		foreach ( $lifters as $l ) {
			$nl[ $l->entry_id ] = ( $nl[ $l->entry_id ] ?? 0 ) + 1;
		}
		foreach ( $officials as $o ) {
			$no[ $o->entry_id ] = ( $no[ $o->entry_id ] ?? 0 ) + 1;
		}
		$teams = OWLM_Data::team_types();
		printf( '<form method="post" action="%s" data-owlm-entries>', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( 'owlm_admin_' . $c['id'] );
		printf( '<input type="hidden" name="action" value="owlm_admin_entry"><input type="hidden" name="do" value="delete"><input type="hidden" name="competition" value="%d">', (int) $c['id'] );
		echo '<div class="owlm-toolbar"><button type="submit" class="button" data-owlm-bulk-delete disabled>Ta bort markerade anmälningar</button><span class="description">Lyftarna och domarna i anmälan tas bort. Betalningar i WooCommerce påverkas inte, återbetala dem där vid behov.</span></div>';
		echo '<table class="widefat striped"><thead><tr><td class="check-column"><input type="checkbox" data-owlm-check-all aria-label="Markera alla"></td><th>Förening</th><th>Kontaktperson</th><th>E-post</th><th>Telefon</th><th>Lag</th><th style="text-align:right">Lyftare</th><th style="text-align:right">Domare</th><th style="text-align:right">Betalda</th><th style="text-align:right">Obetalda</th><th>Meddelande</th></tr></thead><tbody>';
		$invoices = OWLM_Invoice::pending_for_competition( $c['id'] );
		foreach ( $entries as $e ) {
			$count  = $nl[ $e->id ] ?? 0;
			$unpaid = OWLM_Registrations::unpaid_count( $e, $count );
			$owed   = $unpaid ? '<strong style="color:#b32d2e">' . (int) $unpaid . '</strong>' : '0';
			foreach ( $invoices[ (int) $e->id ] ?? array() as $inv ) {
				$owed .= sprintf(
					'<div style="font-size:12px;white-space:nowrap;color:%s">Faktura %s, %s %s<br>%s<a href="%s">Skicka igen</a></div>',
					$inv['overdue'] ? '#b32d2e' : '#646970',
					esc_html( $inv['number'] ),
					$inv['overdue'] ? 'förföll' : 'förfaller',
					esc_html( $inv['due'] ),
					$inv['url'] ? '<a href="' . esc_url( $inv['url'] ) . '" target="_blank" rel="noopener">Visa</a> | ' : '',
					esc_url( OWLM_Invoice::remind_url( $inv['order'] ) )
				);
			}
			$user   = $e->user_id ? get_userdata( $e->user_id ) : null;
			$mail   = ! empty( $e->contact_email ) ? $e->contact_email : ( $user ? $user->user_email : '' );
			$labels = array_map(
				static function ( $k ) use ( $teams ) {
					return $teams[ $k ] ?? $k;
				},
				array_filter( explode( ',', (string) $e->team_types ) )
			);
			printf(
				'<tr><th scope="row" class="check-column"><input type="checkbox" name="entries[]" value="%13$d" data-label="%1$s" aria-label="Markera %1$s"></th><td><strong>%1$s</strong><div class="row-actions"><a href="%2$s">Lyftare</a> | <a href="%3$s">Domare</a> | <span class="trash"><a href="%14$s" class="submitdelete" data-owlm-delete-entry="%1$s" data-count="%8$d">Ta bort anmälan</a></span></div></td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td style="text-align:right">%8$d</td><td style="text-align:right">%9$d</td><td style="text-align:right">%10$d</td><td style="text-align:right">%11$s</td><td>%12$s</td></tr>',
				esc_html( $e->club ),
				esc_url( self::url( $c['id'], 'lyftare', array( 'entry' => $e->id ) ) ),
				esc_url( self::url( $c['id'], 'domare', array( 'entry' => $e->id ) ) ),
				esc_html( $e->contact_name ),
				$mail ? '<a href="mailto:' . esc_attr( $mail ) . '">' . esc_html( $mail ) . '</a>' : '',
				esc_html( $e->contact_phone ),
				esc_html( implode( ', ', $labels ) ),
				(int) $count,
				(int) ( $no[ $e->id ] ?? 0 ),
				(int) $e->paid_slots,
				$owed,
				esc_html( (string) $e->note ),
				(int) $e->id,
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=owlm_admin_entry&do=delete&competition=' . $c['id'] . '&entries[]=' . $e->id ), 'owlm_admin_' . $c['id'] ) )
			);
		}
		echo '</tbody></table></form>';
		?>
		<script>
		(function () {
			var form = document.querySelector('[data-owlm-entries]');
			if (!form) { return; }
			var boxes = function () { return form.querySelectorAll('input[name="entries[]"]'); };
			var bulk = form.querySelector('[data-owlm-bulk-delete]');
			var sync = function () {
				var n = form.querySelectorAll('input[name="entries[]"]:checked').length;
				bulk.disabled = !n;
				bulk.textContent = n ? 'Ta bort ' + n + (n === 1 ? ' anmälan' : ' anmälningar') : 'Ta bort markerade anmälningar';
			};
			form.querySelector('[data-owlm-check-all]').addEventListener('change', function (e) {
				boxes().forEach(function (b) { b.checked = e.target.checked; });
				sync();
			});
			boxes().forEach(function (b) { b.addEventListener('change', sync); });
			form.addEventListener('submit', function (e) {
				var names = Array.prototype.map.call(form.querySelectorAll('input[name="entries[]"]:checked'), function (b) { return b.getAttribute('data-label'); });
				if (!window.confirm('Ta bort anmälan för ' + names.join(', ') + '?\n\nAlla lyftare och domare i anmälan tas bort och det går inte att ångra.')) { e.preventDefault(); }
			});
			document.querySelectorAll('[data-owlm-delete-entry]').forEach(function (a) {
				a.addEventListener('click', function (e) {
					var msg = 'Ta bort anmälan för ' + a.getAttribute('data-owlm-delete-entry') + ' med ' + a.getAttribute('data-count') + ' lyftare?\n\nAlla lyftare och domare i anmälan tas bort och det går inte att ångra.';
					if (!window.confirm(msg)) { e.preventDefault(); }
				});
			});
		})();
		</script>
		<?php
	}

	public static function handle_entry() {
		self::guard();
		$raw = wp_unslash( $_REQUEST ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- kontrolleras nedan.
		$cid = absint( $raw['competition'] ?? 0 );
		check_admin_referer( 'owlm_admin_' . $cid );
		$back = self::url( $cid, 'foreningar' );
		if ( 'delete' !== sanitize_key( $raw['do'] ?? '' ) ) {
			self::go( $back );
		}
		$ids   = array_filter( array_map( 'absint', (array) ( $raw['entries'] ?? array() ) ) );
		$names = array();
		$nl    = 0;
		$no    = 0;
		foreach ( $ids as $id ) {
			$e = OWLM_Registrations::get_entry_by_id( $id );
			if ( ! $e || (int) $e->competition_id !== $cid ) {
				continue;
			}
			list( $l, $o ) = OWLM_Registrations::delete_entry( $id );
			$names[]       = $e->club;
			$nl           += $l;
			$no           += $o;
		}
		if ( $names ) {
			self::notice( 'success', sprintf( 'Anmälan för %s är borttagen, med %d lyftare och %d domare.', implode( ', ', $names ), $nl, $no ) );
		} else {
			self::notice( 'error', 'Ingen anmälan valdes.' );
		}
		self::go( $back );
	}

	/* ------------------------------------------------------------------ */
	/* Lyftare                                                             */
	/* ------------------------------------------------------------------ */

	private static function lifters_tab( array $c, array $entries, array $lifters, $filter ) {
		$by_id = self::entries_by_id( $entries );
		echo '<div class="owlm-toolbar">';
		printf( '<a class="button button-primary" href="%s">Lägg till lyftare</a>', esc_url( self::url( $c['id'], 'lyftare', array( 'add' => 1, 'entry' => $filter ) ) ) );
		printf(
			'<form method="post" action="%s" style="display:inline">%s<input type="hidden" name="action" value="owlm_admin_lifter"><input type="hidden" name="do" value="check_all"><input type="hidden" name="competition" value="%d"><button class="button">Kontrollera alla mot licenslistan</button></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			wp_nonce_field( 'owlm_admin_' . $c['id'], '_wpnonce', true, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			(int) $c['id']
		);
		printf(
			' <form method="post" action="%s" style="display:inline">%s<input type="hidden" name="action" value="owlm_admin_lifter"><input type="hidden" name="do" value="fetch_pb"><input type="hidden" name="competition" value="%d"><button class="button" title="Hämtar bästa ryck, stöt och total från tavling.tyngdlyftning.com. Ett lägre värde i anmälan skrivs över.">Hämta tävlings-PB från resultatportalen</button></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			wp_nonce_field( 'owlm_admin_' . $c['id'], '_wpnonce', true, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			(int) $c['id']
		);
		self::entry_filter( $c, 'lyftare', $entries, $filter );
		echo '</div>';

		$rows = array_filter(
			$lifters,
			static function ( $l ) use ( $filter ) {
				return ! $filter || (int) $l->entry_id === $filter;
			}
		);
		if ( ! $rows ) {
			echo '<p>Inga lyftare.</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>Namn</th><th>Förening</th><th>Licens</th><th>Född</th><th>Kön</th><th>Klass</th><th style="text-align:right">Ryck</th><th style="text-align:right">Stöt</th><th style="text-align:right">Total</th><th>PB r/s/t</th><th>Coach</th><th>Distrikt</th><th>Notering</th></tr></thead><tbody>';
		$where = array();
		foreach ( $lifters as $x ) {
			$k = OWLM_Registrations::person_key( $x->license, $x->first_name, $x->last_name, $x->birth_date );
			if ( '' !== $k ) {
				$where[ $k ][ (int) $x->entry_id ] = true;
			}
		}
		foreach ( $rows as $l ) {
			$entry = $by_id[ (int) $l->entry_id ] ?? null;
			$club  = $l->club ? $l->club : ( $entry ? $entry->club : '' );
			$note  = array();
			$key   = OWLM_Registrations::person_key( $l->license, $l->first_name, $l->last_name, $l->birth_date );
			if ( '' !== $key && count( $where[ $key ] ?? array() ) > 1 ) {
				$others = array();
				foreach ( array_keys( $where[ $key ] ) as $eid ) {
					if ( $eid !== (int) $l->entry_id && isset( $by_id[ $eid ] ) ) {
						$others[] = $by_id[ $eid ]->club . ( $by_id[ $eid ]->contact_name ? ' (' . $by_id[ $eid ]->contact_name . ')' : '' );
					}
				}
				$note[] = 'Dubblett, anmäld även av ' . implode( ', ', $others );
			}
			if ( $entry && $l->club && OWLM_Data::fold( $l->club ) !== OWLM_Data::fold( $entry->club ) ) {
				$note[] = 'Anmäld av ' . $entry->club;
			}
			if ( $l->out_of_competition ) {
				$note[] = 'Utom tävlan';
			}
			if ( $l->judge_nr ) {
				$note[] = 'Domare ' . $l->judge_nr . ', ' . mb_strtolower( OWLM_Schedule::slots()[ OWLM_Schedule::clean_slot( $l->judge_slot ?? 'day' ) ] ) . self::diet_text( $l->judge_lunch ?? '', $l->judge_allergies ?? '', ', ' );
			}
			$delete = wp_nonce_url( admin_url( 'admin-post.php?action=owlm_admin_lifter&do=delete&competition=' . $c['id'] . '&id=' . $l->id . '&entry=' . $filter ), 'owlm_admin_' . $c['id'] );
			$fetch  = wp_nonce_url( admin_url( 'admin-post.php?action=owlm_admin_lifter&do=license&competition=' . $c['id'] . '&id=' . $l->id . '&entry=' . $filter ), 'owlm_admin_' . $c['id'] );
			printf(
				'<tr><td><strong><a href="%1$s">%2$s</a></strong><div class="row-actions"><a href="%1$s">Ändra</a>%3$s | <span class="trash"><a href="%4$s" onclick="return confirm(\'Ta bort %5$s från tävlingen?\')">Ta bort</a></span></div></td><td>%6$s</td><td>%7$s<br><small>%8$s</small></td><td>%9$s</td><td>%10$s</td><td>%11$s</td><td style="text-align:right">%12$s</td><td style="text-align:right">%13$s</td><td style="text-align:right">%14$d</td><td>%15$s</td><td>%16$s</td><td>%17$s</td><td>%18$s</td></tr>',
				esc_url( self::url( $c['id'], 'lyftare', array( 'edit' => $l->id, 'entry' => $filter ) ) ),
				esc_html( trim( $l->first_name . ' ' . $l->last_name ) ),
				OWLM_Registrations::LICENSE_OK === $l->license_status ? '' : ' | <a href="' . esc_url( $fetch ) . '">Hämta från licenslistan</a>',
				esc_url( $delete ),
				esc_js( trim( $l->first_name . ' ' . $l->last_name ) ),
				esc_html( $club ),
				self::status_badge( $l->license_status ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				esc_html( $l->license ),
				esc_html( (string) $l->birth_date ),
				esc_html( $l->gender ),
				esc_html( $l->weight_class ),
				esc_html( (string) $l->snatch_decl ),
				esc_html( (string) $l->cj_decl ),
				(int) OWLM_Registrations::entry_total( $l ),
				esc_html( implode( '/', array( (string) $l->pb_snatch, (string) $l->pb_cj, (string) $l->pb_total ) ) ),
				esc_html( $l->coach ),
				esc_html( $l->district ),
				esc_html( implode( ', ', $note ) )
			);
		}
		echo '</tbody></table>';
	}

	private static function entry_select( array $entries, $current ) {
		echo '<select name="entry_id" id="owlm_entry_id">';
		foreach ( $entries as $e ) {
			printf( '<option value="%d"%s>%s</option>', (int) $e->id, selected( (int) $current, (int) $e->id, false ), esc_html( $e->club ) );
		}
		echo '<option value="new"' . ( $entries ? '' : ' selected' ) . '>Ny förening…</option></select>';
		echo '<div id="owlm_new_club" style="margin-top:6px">' . OWLM_Account::club_field( '' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		?>
		<script>
		(function () {
			var s = document.getElementById('owlm_entry_id'), box = document.getElementById('owlm_new_club');
			function t() {
				var on = s.value === 'new';
				box.style.display = on ? '' : 'none';
				box.querySelectorAll('select,input').forEach(function (el) { el.disabled = !on; });
			}
			s.addEventListener('change', t);
			var pick = box.querySelector('[data-owlm-club-pick]'), other = box.querySelector('[data-owlm-club-other]');
			if (pick && other) {
				pick.addEventListener('change', function () { other.hidden = pick.value !== '__annan'; });
			}
			t();
		})();
		</script>
		<?php
	}

	private static function lifter_form( array $c, array $entries, $l ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$filter = absint( $_GET['entry'] ?? 0 );
		$v      = static function ( $k ) use ( $l ) {
			return $l && isset( $l->$k ) ? (string) $l->$k : '';
		};
		$back   = self::url( $c['id'], 'lyftare', array( 'entry' => $filter ) );
		$youth  = OWLM_Data::MODE_YOUTH === $c['weight_mode'];
		$classes = array_unique( array_merge( array_keys( OWLM_Data::weight_classes( 'F', $youth ) ), array_keys( OWLM_Data::weight_classes( 'M', $youth ) ) ) );
		printf( '<h2>%s</h2>', $l ? 'Ändra lyftare' : 'Lägg till lyftare' );
		printf( '<p><a href="%s">← Tillbaka till lyftarna</a></p>', esc_url( $back ) );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'owlm_admin_' . $c['id'] ); ?>
			<input type="hidden" name="action" value="owlm_admin_lifter">
			<input type="hidden" name="competition" value="<?php echo (int) $c['id']; ?>">
			<input type="hidden" name="id" value="<?php echo (int) ( $l->id ?? 0 ); ?>">
			<input type="hidden" name="filter" value="<?php echo (int) $filter; ?>">
			<table class="form-table" role="presentation">
				<tr><th><label for="owlm_entry_id">Anmäld av förening</label></th><td><?php self::entry_select( $entries, $l ? $l->entry_id : $filter ); ?></td></tr>
				<tr><th>Licens</th><td>
					<input type="text" name="license" value="<?php echo esc_attr( $v( 'license' ) ); ?>" class="regular-text" placeholder="STF000123">
					<select name="license_status">
						<?php
						foreach ( array( OWLM_Registrations::LICENSE_OK => 'Licens OK', OWLM_Registrations::LICENSE_ORDERED => 'Licens beställd', OWLM_Registrations::LICENSE_UNCHECKED => 'Ej kontrollerad' ) as $k => $label ) {
							printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( $v( 'license_status' ) ? $v( 'license_status' ) : OWLM_Registrations::LICENSE_UNCHECKED, $k, false ), esc_html( $label ) );
						}
						?>
					</select>
					<p class="description">Knappen Spara och hämta från licenslistan letar på licensnumret, eller på namn och födelsedatum om numret saknas. Hittas lyftaren fylls uppgifterna i och licensen blir OK.</p>
				</td></tr>
				<tr><th>Namn</th><td><input type="text" name="first_name" value="<?php echo esc_attr( $v( 'first_name' ) ); ?>" placeholder="Förnamn" required> <input type="text" name="last_name" value="<?php echo esc_attr( $v( 'last_name' ) ); ?>" placeholder="Efternamn" required></td></tr>
				<tr><th>Född och kön</th><td><input type="date" name="birth_date" value="<?php echo esc_attr( $v( 'birth_date' ) ); ?>">
					<select name="gender"><option value="F"<?php selected( $v( 'gender' ), 'F' ); ?>>Kvinna</option><option value="M"<?php selected( $v( 'gender' ), 'M' ); ?>>Man</option></select></td></tr>
				<tr><th>Lyftarens förening</th><td><input type="text" name="club" value="<?php echo esc_attr( $v( 'club' ) ); ?>" class="regular-text" placeholder="Tomt = samma som anmälan"> Distrikt <input type="text" name="district" value="<?php echo esc_attr( $v( 'district' ) ); ?>"></td></tr>
				<tr><th>Viktklass</th><td><input type="text" name="weight_class" value="<?php echo esc_attr( $v( 'weight_class' ) ); ?>" list="owlm_classes" size="6"> kg
					<datalist id="owlm_classes"><?php foreach ( $classes as $k ) { printf( '<option value="%s">', esc_attr( (string) $k ) ); } ?></datalist></td></tr>
				<tr><th>Startvikter</th><td>Ryck <input type="number" name="snatch_decl" value="<?php echo esc_attr( $v( 'snatch_decl' ) ); ?>" min="0" max="499" style="width:80px"> Stöt <input type="number" name="cj_decl" value="<?php echo esc_attr( $v( 'cj_decl' ) ); ?>" min="0" max="499" style="width:80px"></td></tr>
				<tr><th>Tävlings-PB</th><td>Ryck <input type="number" name="pb_snatch" value="<?php echo esc_attr( $v( 'pb_snatch' ) ); ?>" min="0" max="499" style="width:80px"> Stöt <input type="number" name="pb_cj" value="<?php echo esc_attr( $v( 'pb_cj' ) ); ?>" min="0" max="499" style="width:80px"> Total <input type="number" name="pb_total" value="<?php echo esc_attr( $v( 'pb_total' ) ); ?>" min="0" max="999" style="width:80px"></td></tr>
				<tr><th>Coach</th><td><input type="text" name="coach" value="<?php echo esc_attr( $v( 'coach' ) ); ?>" class="regular-text"></td></tr>
				<tr><th>Domarnummer</th><td><input type="text" name="judge_nr" value="<?php echo esc_attr( $v( 'judge_nr' ) ); ?>"> <?php self::slot_select( 'judge_slot', $v( 'judge_slot' ) ); ?> <span class="description">Om lyftaren också dömer.</span>
					<?php self::diet_inputs( $c, 'judge_', $v( 'judge_lunch' ), $v( 'judge_allergies' ) ); ?></td></tr>
				<tr><th>Övrigt</th><td><label><input type="checkbox" name="out_of_competition" value="1"<?php checked( $v( 'out_of_competition' ), '1' ); ?>> Utom tävlan</label></td></tr>
				<?php if ( ! $l ) : ?>
				<tr><th>Betalning</th><td><label><input type="checkbox" name="paid" value="1" checked> Räkna lyftaren som betald</label></td></tr>
				<?php endif; ?>
			</table>
			<p>
				<button class="button button-primary" name="do" value="save">Spara</button>
				<button class="button" name="do" value="save_license">Spara och hämta från licenslistan</button>
			</p>
		</form>
		<?php
	}

	public static function handle_lifter() {
		self::guard();
		$raw = wp_unslash( $_REQUEST ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- kontrolleras nedan.
		$cid = absint( $raw['competition'] ?? 0 );
		check_admin_referer( 'owlm_admin_' . $cid );
		$c = OWLM_Competitions::get( $cid );
		if ( ! $c ) {
			wp_die( 'Tävlingen finns inte.' );
		}
		$do     = sanitize_key( $raw['do'] ?? 'save' );
		$id     = absint( $raw['id'] ?? 0 );
		$filter = absint( $raw['filter'] ?? ( $raw['entry'] ?? 0 ) );
		$back   = self::url( $cid, 'lyftare', array( 'entry' => $filter ) );

		if ( 'fetch_pb' === $do ) {
			$r = OWLM_Results::fill_competition( $cid );
			if ( $r['error'] ) {
				self::notice( 'error', 'Resultatportalen svarar inte: ' . $r['error'] . sprintf( ' %d lyftare hann uppdateras.', $r['updated'] ) );
			} else {
				self::notice( 'success', sprintf( '%d lyftare fick tävlings-PB från resultatportalen. %d finns inte där, troligen nya lyftare.', $r['updated'], $r['missing'] ) );
			}
			self::go( $back );
		}

		if ( 'check_all' === $do ) {
			list( $done, $left ) = OWLM_Registrations::check_all_licenses( $cid );
			self::notice( 'success', sprintf( '%d lyftare fick Licens OK. %d hittades inte i licenslistan.', $done, $left ) );
			self::go( $back );
		}

		$l = $id ? OWLM_Registrations::get_lifter( $id ) : null;
		if ( $id && ( ! $l || (int) $l->competition_id !== $cid ) ) {
			wp_die( 'Lyftaren finns inte.' );
		}
		if ( 'delete' === $do ) {
			OWLM_Registrations::delete_lifter( $id );
			self::notice( 'success', sprintf( '%s är borttagen.', trim( $l->first_name . ' ' . $l->last_name ) ) );
			self::go( $back );
		}
		if ( 'license' === $do ) {
			$ok = OWLM_Registrations::apply_license( $id );
			self::notice( $ok ? 'success' : 'error', $ok ? 'Uppgifterna är hämtade från licenslistan och licensen är OK.' : 'Lyftaren finns inte i licenslistan, varken på licensnummer eller på namn och födelsedatum.' );
			self::go( $back );
		}

		$entry_id = self::resolve_entry( $cid, $raw, $back );
		$data     = array(
			'license'            => OWLM_Licenses::normalize( sanitize_text_field( $raw['license'] ?? '' ) ),
			'license_status'     => in_array( $raw['license_status'] ?? '', array( OWLM_Registrations::LICENSE_OK, OWLM_Registrations::LICENSE_ORDERED, OWLM_Registrations::LICENSE_UNCHECKED ), true ) ? $raw['license_status'] : OWLM_Registrations::LICENSE_UNCHECKED,
			'first_name'         => sanitize_text_field( $raw['first_name'] ?? '' ),
			'last_name'          => sanitize_text_field( $raw['last_name'] ?? '' ),
			'birth_date'         => OWLM_Xlsx::to_date( $raw['birth_date'] ?? '' ),
			'gender'             => 'F' === ( $raw['gender'] ?? '' ) ? 'F' : 'M',
			'club'               => OWLM_Data::canonical_club( sanitize_text_field( $raw['club'] ?? '' ) ),
			'district'           => sanitize_text_field( $raw['district'] ?? '' ),
			'weight_class'       => sanitize_text_field( $raw['weight_class'] ?? '' ),
			'snatch_decl'        => self::kg( $raw['snatch_decl'] ?? '' ),
			'cj_decl'            => self::kg( $raw['cj_decl'] ?? '' ),
			'pb_snatch'          => self::kg( $raw['pb_snatch'] ?? '' ),
			'pb_cj'              => self::kg( $raw['pb_cj'] ?? '' ),
			'pb_total'           => self::kg( $raw['pb_total'] ?? '' ),
			'out_of_competition' => empty( $raw['out_of_competition'] ) ? 0 : 1,
			'coach'              => sanitize_text_field( $raw['coach'] ?? '' ),
			'judge_nr'           => OWLM_Judges::normalize( $raw['judge_nr'] ?? '' ),
			'judge_slot'         => OWLM_Schedule::clean_slot( $raw['judge_slot'] ?? '' ),
			'judge_lunch'        => OWLM_Data::clean_diet( $raw, 'judge_' )[0],
			'judge_allergies'    => OWLM_Data::clean_diet( $raw, 'judge_' )[1],
			'instagram'          => OWLM_Registrations::instagram( $raw['instagram'] ?? '' ),
			'song'               => mb_substr( sanitize_text_field( $raw['song'] ?? '' ), 0, 255 ),
		);
		if ( '' === $data['first_name'] || '' === $data['last_name'] ) {
			self::notice( 'error', 'Fyll i för- och efternamn.' );
			self::go( wp_get_referer() ? wp_get_referer() : $back );
		}
		if ( '' === $data['district'] ) {
			$entry            = OWLM_Registrations::get_entry_by_id( $entry_id );
			$data['district'] = OWLM_Data::district_for_club( $data['club'] ? $data['club'] : ( $entry ? $entry->club : '' ) );
		}
		$saved = OWLM_Registrations::save_lifter_row( $entry_id, $cid, $data, $id );
		if ( ! $id && ! empty( $raw['paid'] ) ) {
			OWLM_Registrations::add_paid_slots( $entry_id, 1 );
		}
		$msg = sprintf( '%s %s är sparad.', $data['first_name'], $data['last_name'] );
		if ( 'save_license' === $do ) {
			$msg .= OWLM_Registrations::apply_license( $saved ) ? ' Uppgifterna är hämtade från licenslistan och licensen är OK.' : ' Lyftaren hittades inte i licenslistan.';
		}
		self::notice( 'success', $msg );
		self::go( $back );
	}

	/* ------------------------------------------------------------------ */
	/* Domare                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Lyftare som också dömer och inte redan finns som anmäld domare med samma domarnummer.
	 */
	public static function judging_lifters( array $lifters, array $officials ) {
		$taken = array();
		foreach ( $officials as $o ) {
			$d = OWLM_Judges::digits( $o->judge_nr );
			if ( '' !== $d ) {
				$taken[ $d ] = true;
			}
		}
		return array_values(
			array_filter(
				$lifters,
				static function ( $l ) use ( $taken ) {
					$d = OWLM_Judges::digits( $l->judge_nr ?? '' );
					return '' !== $d && ! isset( $taken[ $d ] );
				}
			)
		);
	}

	private static function officials_tab( array $c, array $entries, array $officials, $filter, array $lifters = array() ) {
		echo '<div class="owlm-toolbar">';
		printf( '<a class="button button-primary" href="%s">Lägg till domare</a>', esc_url( self::url( $c['id'], 'domare', array( 'add' => 1, 'entry' => $filter ) ) ) );
		self::entry_filter( $c, 'domare', $entries, $filter );
		echo '</div>';
		$rows = array_filter(
			$officials,
			static function ( $o ) use ( $filter ) {
				return ! $filter || (int) $o->entry_id === $filter;
			}
		);
		$lifting = array_filter(
			self::judging_lifters( $lifters, $officials ),
			static function ( $l ) use ( $filter ) {
				return ! $filter || (int) $l->entry_id === $filter;
			}
		);
		if ( ! $rows && ! $lifting ) {
			echo '<p>Inga domare.</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>Namn</th><th>Förening</th><th>Domarnummer</th><th>Nivå</th><th>E-post</th><th>Telefon</th><th>Kan döma</th><th>Lunch</th></tr></thead><tbody>';
		foreach ( $rows as $o ) {
			$name   = trim( $o->first_name . ' ' . $o->last_name );
			$delete = wp_nonce_url( admin_url( 'admin-post.php?action=owlm_admin_official&do=delete&competition=' . $c['id'] . '&id=' . $o->id . '&entry=' . $filter ), 'owlm_admin_' . $c['id'] );
			printf(
				'<tr><td><strong><a href="%1$s">%2$s</a></strong><div class="row-actions"><a href="%1$s">Ändra</a> | <span class="trash"><a href="%3$s" onclick="return confirm(\'Ta bort %4$s som domare?\')">Ta bort</a></span></div></td><td>%5$s</td><td>%6$s %7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td><td>%11$s</td><td>%12$s</td></tr>',
				esc_url( self::url( $c['id'], 'domare', array( 'edit' => $o->id, 'entry' => $filter ) ) ),
				esc_html( $name ),
				esc_url( $delete ),
				esc_js( $name ),
				esc_html( $o->club ),
				esc_html( $o->judge_nr ),
				$o->verified ? '' : '<span class="owlm-st owlm-st--warn">Ej i registret</span>',
				esc_html( $o->level ),
				$o->email ? '<a href="mailto:' . esc_attr( $o->email ) . '">' . esc_html( $o->email ) . '</a>' : '',
				esc_html( $o->phone ),
				esc_html( trim( OWLM_Schedule::slots()[ OWLM_Schedule::clean_slot( $o->slot ?? 'day' ) ] . ( $o->availability ? '. ' . $o->availability : '' ) ) ),
				esc_html( ltrim( self::diet_text( $o->lunch ?? '', $o->allergies ?? '', '' ), ', ' ) )
			);
		}
		$by_id = self::entries_by_id( $entries );
		foreach ( $lifting as $l ) {
			$entry = $by_id[ (int) $l->entry_id ] ?? null;
			$name  = trim( $l->first_name . ' ' . $l->last_name );
			$reg   = OWLM_Judges::find( $l->judge_nr );
			$edit  = self::url( $c['id'], 'lyftare', array( 'edit' => $l->id, 'entry' => $filter ) );
			printf(
				'<tr><td><strong><a href="%1$s">%2$s</a></strong> <span class="owlm-st owlm-st--info">Tävlar också</span><div class="row-actions"><a href="%1$s">Ändra som lyftare</a></div></td><td>%3$s</td><td>%4$s %5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td></tr>',
				esc_url( $edit ),
				esc_html( $name ),
				esc_html( $l->club ? $l->club : ( $entry ? $entry->club : '' ) ),
				esc_html( $l->judge_nr ),
				$reg ? '' : '<span class="owlm-st owlm-st--warn">Ej i registret</span>',
				esc_html( $reg ? OWLM_Judges::level_label( $reg->level ?? '', $reg->judge_nr ) : '' ),
				$entry && $entry->contact_email ? '<span class="description">Kontakt: ' . esc_html( $entry->contact_email ) . '</span>' : '',
				esc_html( $entry ? $entry->contact_phone : '' ),
				esc_html( OWLM_Schedule::slots()[ OWLM_Schedule::clean_slot( $l->judge_slot ?? 'day' ) ] . '. Får inte döma sin egen grupp' ),
				esc_html( ltrim( self::diet_text( $l->judge_lunch ?? '', $l->judge_allergies ?? '', '' ), ', ' ) )
			);
		}
		echo '</tbody></table>';
		self::lunch_box( $c );
	}

	/**
	 * Lunch och allergier som kort text, t.ex. ", Lax (gluten)".
	 */
	private static function diet_text( $lunch, $allergies, $sep ) {
		if ( '' === (string) $lunch && '' === (string) $allergies ) {
			return '';
		}
		$text = '' !== (string) $lunch ? (string) $lunch : 'Lunch ej vald';
		if ( '' !== (string) $allergies ) {
			$text .= ' (' . mb_strtolower( (string) $allergies ) . ')';
		}
		return $sep . $text;
	}

	/**
	 * Lunchval och allergier i adminformulären.
	 */
	private static function diet_inputs( array $c, $prefix, $lunch, $allergies ) {
		$cfg  = OWLM_Data::lunch_config( $c );
		$list = 'owlm_lunch_' . ( $prefix ? $prefix : 'o' );
		printf( '<div style="margin-top:6px">Lunch <input type="text" name="%1$slunch" value="%2$s" list="%3$s" size="14"> Allergier <input type="text" name="%1$sallergies" value="%4$s" class="regular-text" placeholder="%5$s"></div>', esc_attr( $prefix ), esc_attr( $lunch ), esc_attr( $list ), esc_attr( $allergies ), esc_attr( implode( ', ', $cfg['allergies'] ) ) );
		printf( '<datalist id="%s">', esc_attr( $list ) );
		foreach ( $cfg['options'] as $opt ) {
			printf( '<option value="%s">', esc_attr( $opt ) );
		}
		echo '</datalist>';
	}

	/**
	 * Sammanställning för lunchbeställningen under domarlistan.
	 */
	private static function lunch_box( array $c ) {
		if ( ! OWLM_Data::lunch_config( $c )['ask'] ) {
			return;
		}
		$sum = OWLM_Registrations::lunch_summary( $c );
		if ( ! $sum['people'] ) {
			return;
		}
		$parts = array();
		foreach ( $sum['counts'] as $label => $n ) {
			if ( $n ) {
				$parts[] = esc_html( $label ) . ' <strong>' . (int) $n . '</strong>';
			}
		}
		echo '<h3>Lunch</h3><p>' . implode( ' &nbsp;·&nbsp; ', $parts ) . ' &nbsp;·&nbsp; Totalt <strong>' . count( $sum['people'] ) . '</strong> <span class="description">(domare och lyftare som dömer)</span></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped ovan.
		if ( $sum['allergies'] ) {
			echo '<p><strong>Allergier:</strong> ';
			$out = array();
			foreach ( $sum['allergies'] as $p ) {
				$out[] = esc_html( $p['name'] . ' (' . mb_strtolower( $p['allergies'] ) . ')' );
			}
			echo implode( ', ', $out ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	private static function slot_select( $field, $value ) {
		$value = OWLM_Schedule::clean_slot( $value );
		printf( '<select name="%s">', esc_attr( $field ) );
		foreach ( OWLM_Schedule::slots() as $key => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $value, $key, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	private static function official_form( array $c, array $entries, $o ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$filter = absint( $_GET['entry'] ?? 0 );
		$v      = static function ( $k ) use ( $o ) {
			return $o && isset( $o->$k ) ? (string) $o->$k : '';
		};
		printf( '<h2>%s</h2>', $o ? 'Ändra domare' : 'Lägg till domare' );
		printf( '<p><a href="%s">← Tillbaka till domarna</a></p>', esc_url( self::url( $c['id'], 'domare', array( 'entry' => $filter ) ) ) );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'owlm_admin_' . $c['id'] ); ?>
			<input type="hidden" name="action" value="owlm_admin_official">
			<input type="hidden" name="competition" value="<?php echo (int) $c['id']; ?>">
			<input type="hidden" name="id" value="<?php echo (int) ( $o->id ?? 0 ); ?>">
			<input type="hidden" name="filter" value="<?php echo (int) $filter; ?>">
			<table class="form-table" role="presentation">
				<tr><th><label for="owlm_entry_id">Förening</label></th><td><?php self::entry_select( $entries, $o ? $o->entry_id : $filter ); ?></td></tr>
				<tr><th><label for="owlm_jq">Sök i domarregistret</label></th><td>
					<input type="search" id="owlm_jq" class="regular-text" placeholder="Förnamn, efternamn eller förening" autocomplete="off">
					<div class="owlm-hits" id="owlm_jhits"></div>
					<p class="description">Välj en träff för att fylla i domarnummer, namn och nivå. Finns domaren inte i registret skriver du in uppgifterna själv.</p>
				</td></tr>
				<tr><th>Domarnummer</th><td><input type="text" name="judge_nr" id="owlm_j_nr" value="<?php echo esc_attr( $v( 'judge_nr' ) ); ?>"> Nivå <input type="text" name="level" id="owlm_j_level" value="<?php echo esc_attr( $v( 'level' ) ); ?>"></td></tr>
				<tr><th>Namn</th><td><input type="text" name="first_name" id="owlm_j_first" value="<?php echo esc_attr( $v( 'first_name' ) ); ?>" placeholder="Förnamn" required> <input type="text" name="last_name" id="owlm_j_last" value="<?php echo esc_attr( $v( 'last_name' ) ); ?>" placeholder="Efternamn" required></td></tr>
				<tr><th>Kontakt</th><td><input type="email" name="email" value="<?php echo esc_attr( $v( 'email' ) ); ?>" placeholder="E-post" class="regular-text"> <input type="tel" name="phone" value="<?php echo esc_attr( $v( 'phone' ) ); ?>" placeholder="Telefon"></td></tr>
				<tr><th>Kan döma</th><td><?php self::slot_select( 'slot', $v( 'slot' ) ); ?> <input type="text" name="availability" value="<?php echo esc_attr( $v( 'availability' ) ); ?>" class="regular-text" placeholder="Kommentar, t.ex. måste gå 15.00"></td></tr>
				<tr><th>Lunch</th><td><?php self::diet_inputs( $c, '', $v( 'lunch' ), $v( 'allergies' ) ); ?></td></tr>
			</table>
			<p><button class="button button-primary">Spara</button></p>
		</form>
		<script>
		(function () {
			var q = document.getElementById('owlm_jq'), hits = document.getElementById('owlm_jhits'), timer;
			var url = <?php echo wp_json_encode( esc_url_raw( rest_url( 'owlm/v1/judges' ) ) ); ?>, nonce = <?php echo wp_json_encode( wp_create_nonce( 'wp_rest' ) ); ?>;
			q.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
			q.addEventListener('input', function () {
				clearTimeout(timer);
				if (q.value.trim().length < 3) { hits.innerHTML = ''; return; }
				timer = setTimeout(function () {
					fetch(url + (url.indexOf('?') < 0 ? '?' : '&') + 'q=' + encodeURIComponent(q.value.trim()), { credentials: 'same-origin', headers: { 'X-WP-Nonce': nonce } })
						.then(function (r) { return r.json(); })
						.then(function (d) {
							hits.innerHTML = '';
							if (!d.hits || !d.hits.length) { hits.textContent = d.listLoaded ? 'Ingen träff i domarregistret.' : 'Domarregistret är inte inläst.'; return; }
							d.hits.forEach(function (h) {
								var b = document.createElement('button');
								b.type = 'button'; b.className = 'button';
								b.textContent = h.first_name + ' ' + h.last_name + ' · ' + [h.level, h.club, h.judge_nr].filter(Boolean).join(' · ');
								b.addEventListener('click', function () {
									document.getElementById('owlm_j_nr').value = h.judge_nr;
									document.getElementById('owlm_j_level').value = h.level || '';
									document.getElementById('owlm_j_first').value = h.first_name;
									document.getElementById('owlm_j_last').value = h.last_name;
									hits.innerHTML = '';
								});
								hits.appendChild(b);
							});
						});
				}, 300);
			});
		})();
		</script>
		<?php
	}

	public static function handle_official() {
		self::guard();
		$raw = wp_unslash( $_REQUEST ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- kontrolleras nedan.
		$cid = absint( $raw['competition'] ?? 0 );
		check_admin_referer( 'owlm_admin_' . $cid );
		$do     = sanitize_key( $raw['do'] ?? 'save' );
		$id     = absint( $raw['id'] ?? 0 );
		$filter = absint( $raw['filter'] ?? ( $raw['entry'] ?? 0 ) );
		$back   = self::url( $cid, 'domare', array( 'entry' => $filter ) );
		$o      = $id ? OWLM_Registrations::get_official( $id ) : null;
		if ( $id && ( ! $o || (int) $o->competition_id !== $cid ) ) {
			wp_die( 'Domaren finns inte.' );
		}
		if ( 'delete' === $do ) {
			OWLM_Registrations::delete_official( $id );
			self::notice( 'success', sprintf( '%s är borttagen som domare.', trim( $o->first_name . ' ' . $o->last_name ) ) );
			self::go( $back );
		}
		$entry_id = self::resolve_entry( $cid, $raw, $back );
		$nr       = OWLM_Judges::normalize( $raw['judge_nr'] ?? '' );
		$found    = $nr ? OWLM_Judges::find( $nr ) : null;
		$data     = array(
			'judge_nr'     => $found ? $found->judge_nr : $nr,
			'verified'     => $found ? 1 : 0,
			'first_name'   => sanitize_text_field( $raw['first_name'] ?? '' ),
			'last_name'    => sanitize_text_field( $raw['last_name'] ?? '' ),
			'level'        => sanitize_text_field( $raw['level'] ?? '' ),
			'email'        => sanitize_email( $raw['email'] ?? '' ),
			'phone'        => sanitize_text_field( $raw['phone'] ?? '' ),
			'slot'         => OWLM_Schedule::clean_slot( $raw['slot'] ?? '' ),
			'availability' => sanitize_text_field( $raw['availability'] ?? '' ),
			'lunch'        => OWLM_Data::clean_diet( $raw )[0],
			'allergies'    => OWLM_Data::clean_diet( $raw )[1],
		);
		if ( $found && '' === $data['level'] ) {
			$data['level'] = $found->level;
		}
		if ( '' === $data['first_name'] || '' === $data['last_name'] ) {
			self::notice( 'error', 'Fyll i för- och efternamn.' );
			self::go( wp_get_referer() ? wp_get_referer() : $back );
		}
		OWLM_Registrations::save_official_row( $entry_id, $cid, $data, $id );
		self::notice( 'success', sprintf( '%s %s är sparad som domare.%s', $data['first_name'], $data['last_name'], $found ? '' : ' Domarnumret finns inte i registret.' ) );
		self::go( $back );
	}

	/* ------------------------------------------------------------------ */
	/* Hjälp                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Vald anmälan, eller en ny förening som arrangören lägger in.
	 */
	private static function resolve_entry( $cid, array $raw, $back ) {
		$choice = (string) ( $raw['entry_id'] ?? '' );
		if ( 'new' !== $choice ) {
			$entry = OWLM_Registrations::get_entry_by_id( absint( $choice ) );
			if ( $entry && (int) $entry->competition_id === $cid ) {
				return (int) $entry->id;
			}
		}
		$club = OWLM_Account::posted_club( $raw );
		if ( '' === $club ) {
			self::notice( 'error', 'Välj vilken förening det gäller.' );
			self::go( wp_get_referer() ? wp_get_referer() : $back );
		}
		foreach ( OWLM_Registrations::entries_for_competition( $cid ) as $e ) {
			if ( OWLM_Data::fold( $e->club ) === OWLM_Data::fold( $club ) ) {
				return (int) $e->id;
			}
		}
		return OWLM_Registrations::create_admin_entry( $cid, $club );
	}

	private static function kg( $value ) {
		$n = (int) $value;
		return $n > 0 ? min( $n, 999 ) : null;
	}

	/* ------------------------------------------------------------------ */
	/* Mejl till anmälda föreningar                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Mottagare per anmälan: kontaktpersonens e-post och kontots e-post, utan dubbletter.
	 *
	 * @return array entry_id => array( 'club' => ..., 'name' => ..., 'emails' => string[] )
	 */
	public static function mail_recipients( array $entries ) {
		$out = array();
		foreach ( $entries as $e ) {
			$emails = array();
			if ( ! empty( $e->contact_email ) && is_email( $e->contact_email ) ) {
				$emails[] = strtolower( $e->contact_email );
			}
			$user = ! empty( $e->user_id ) ? get_userdata( (int) $e->user_id ) : null;
			if ( $user && is_email( $user->user_email ) && ! user_can( $user, 'manage_options' ) ) {
				$emails[] = strtolower( $user->user_email );
			}
			$emails = array_values( array_unique( $emails ) );
			if ( $emails ) {
				$out[ (int) $e->id ] = array(
					'club'   => (string) $e->club,
					'name'   => (string) $e->contact_name,
					'emails' => $emails,
				);
			}
		}
		return $out;
	}

	/** Byter {förening}, {kontaktperson}, {tävling} och {antal} mot riktiga värden. */
	public static function fill_mail( $text, array $values ) {
		return strtr(
			(string) $text,
			array(
				'{förening}'      => $values['club'] ?? '',
				'{kontaktperson}' => $values['name'] ?? '',
				'{tävling}'       => $values['competition'] ?? '',
				'{antal}'         => (string) ( $values['count'] ?? '' ),
			)
		);
	}

	private static function mail_tab( array $c, array $entries, array $lifters ) {
		$to = self::mail_recipients( $entries );
		if ( ! $to ) {
			echo '<p>Inga anmälda föreningar med e-postadress än.</p>';
			return;
		}
		$nl = array();
		foreach ( $lifters as $l ) {
			$nl[ (int) $l->entry_id ] = ( $nl[ (int) $l->entry_id ] ?? 0 ) + 1;
		}
		$test = class_exists( 'OWLM_Testmode' ) && OWLM_Testmode::on();
		echo '<div style="max-width:820px">';
		if ( $test ) {
			echo '<div class="notice notice-warning inline"><p><strong>Testläget är på.</strong> Mejlen skickas inte, de sparas under Owl → Testläge.</p></div>';
		}
		printf( '<form method="post" action="%s" data-owlm-mail>', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( 'owlm_admin_' . $c['id'] );
		printf( '<input type="hidden" name="action" value="owlm_admin_mail"><input type="hidden" name="competition" value="%d">', (int) $c['id'] );
		echo '<h2 style="margin-top:1em">Mottagare</h2><p class="description">Mejlet går till kontaktpersonen och till kontot som gjorde anmälan. Varje förening får ett eget mejl, så ingen ser de andras adresser.</p>';
		echo '<table class="widefat striped" style="margin-bottom:1em"><thead><tr><td class="check-column"><input type="checkbox" checked data-owlm-mail-all aria-label="Markera alla"></td><th>Förening</th><th>Kontaktperson</th><th>E-post</th><th style="text-align:right">Lyftare</th></tr></thead><tbody>';
		foreach ( $to as $eid => $r ) {
			printf(
				'<tr><th scope="row" class="check-column"><input type="checkbox" name="entries[]" value="%d" checked aria-label="Markera %s"></th><td><strong>%s</strong></td><td>%s</td><td>%s</td><td style="text-align:right">%d</td></tr>',
				(int) $eid,
				esc_attr( $r['club'] ),
				esc_html( $r['club'] ),
				esc_html( $r['name'] ),
				esc_html( implode( ', ', $r['emails'] ) ),
				(int) ( $nl[ $eid ] ?? 0 )
			);
		}
		echo '</tbody></table>';
		printf( '<p><label for="owlm_mail_subject"><strong>Ämne</strong></label><br><input type="text" class="large-text" id="owlm_mail_subject" name="subject" required value="%s"></p>', esc_attr( $c['title'] . ': ' ) );
		echo '<p><label for="owlm_mail_body"><strong>Meddelande</strong></label><br><textarea class="large-text" rows="12" id="owlm_mail_body" name="body" required>Hej {kontaktperson}!' . "



" . 'Hälsningar' . "
" . esc_textarea( wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ) ) . '</textarea></p>';
		echo '<p class="description">Du kan skriva {förening}, {kontaktperson}, {tävling} och {antal} (antal anmälda lyftare), så byts de mot rätt uppgifter i varje mejl. Svar kommer till ' . esc_html( (string) get_option( 'admin_email' ) ) . '.</p>';
		echo '<p><button type="submit" class="button button-primary" data-owlm-mail-send>Skicka</button></p></form>';
		$log = (array) get_post_meta( $c['id'], '_owlm_mail_log', true );
		if ( array_filter( $log ) ) {
			echo '<h2>Skickade mejl</h2><table class="widefat striped"><thead><tr><th>Datum</th><th>Ämne</th><th style="text-align:right">Föreningar</th></tr></thead><tbody>';
			foreach ( array_reverse( array_filter( $log ) ) as $row ) {
				printf( '<tr><td>%s</td><td>%s</td><td style="text-align:right">%d%s</td></tr>', esc_html( $row['date'] ?? '' ), esc_html( $row['subject'] ?? '' ), (int) ( $row['count'] ?? 0 ), ! empty( $row['test'] ) ? ' <span class="description">(testläge)</span>' : '' );
			}
			echo '</tbody></table>';
		}
		echo '</div>';
		?>
		<script>
		(function () {
			var form = document.querySelector('[data-owlm-mail]');
			if (!form) { return; }
			var boxes = form.querySelectorAll('input[name="entries[]"]');
			var btn = form.querySelector('[data-owlm-mail-send]');
			var sync = function () {
				var n = form.querySelectorAll('input[name="entries[]"]:checked').length;
				btn.disabled = !n;
				btn.textContent = n ? 'Skicka till ' + n + (n === 1 ? ' förening' : ' föreningar') : 'Skicka';
			};
			form.querySelector('[data-owlm-mail-all]').addEventListener('change', function (e) {
				boxes.forEach(function (b) { b.checked = e.target.checked; });
				sync();
			});
			boxes.forEach(function (b) { b.addEventListener('change', sync); });
			form.addEventListener('submit', function (e) {
				var n = form.querySelectorAll('input[name="entries[]"]:checked').length;
				if (!window.confirm('Skicka mejlet till ' + n + (n === 1 ? ' förening' : ' föreningar') + '?')) { e.preventDefault(); }
			});
			sync();
		})();
		</script>
		<?php
	}

	public static function handle_mail() {
		self::guard();
		$raw = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- kontrolleras nedan.
		$cid = absint( $raw['competition'] ?? 0 );
		check_admin_referer( 'owlm_admin_' . $cid );
		$c    = OWLM_Competitions::get( $cid );
		$back = self::url( $cid, 'mejl' );
		$subj = sanitize_text_field( $raw['subject'] ?? '' );
		$body = sanitize_textarea_field( $raw['body'] ?? '' );
		$ids  = array_filter( array_map( 'absint', (array) ( $raw['entries'] ?? array() ) ) );
		if ( ! $c || '' === $subj || '' === trim( $body ) || ! $ids ) {
			self::notice( 'error', 'Fyll i ämne och meddelande och välj minst en förening.' );
			self::go( $back );
		}
		$to      = self::mail_recipients( OWLM_Registrations::entries_for_competition( $cid ) );
		$counts  = array();
		foreach ( OWLM_Registrations::lifters_for_competition( $cid ) as $l ) {
			$counts[ (int) $l->entry_id ] = ( $counts[ (int) $l->entry_id ] ?? 0 ) + 1;
		}
		$reply   = sanitize_email( (string) get_option( 'admin_email' ) );
		$headers = $reply ? array( 'Reply-To: ' . $reply ) : array();
		$sent    = 0;
		$failed  = array();
		foreach ( $ids as $eid ) {
			if ( ! isset( $to[ $eid ] ) ) {
				continue;
			}
			$values = array(
				'club'        => $to[ $eid ]['club'],
				'name'        => $to[ $eid ]['name'],
				'competition' => $c['title'],
				'count'       => $counts[ $eid ] ?? 0,
			);
			if ( wp_mail( $to[ $eid ]['emails'], self::fill_mail( $subj, $values ), self::fill_mail( $body, $values ), $headers ) ) {
				++$sent;
			} else {
				$failed[] = $to[ $eid ]['club'];
			}
		}
		$test   = class_exists( 'OWLM_Testmode' ) && OWLM_Testmode::on();
		$log    = array_values( array_filter( (array) get_post_meta( $cid, '_owlm_mail_log', true ) ) );
		$log[]  = array( 'date' => wp_date( 'Y-m-d H:i' ), 'subject' => $subj, 'count' => $sent + count( $failed ), 'test' => $test );
		update_post_meta( $cid, '_owlm_mail_log', array_slice( $log, -50 ) );
		if ( $failed && ! $test ) {
			self::notice( 'error', sprintf( 'Mejlet skickades till %d föreningar. Det gick inte att skicka till %s.', $sent, implode( ', ', $failed ) ) );
		} else {
			self::notice( 'success', $test ? sprintf( 'Testläget är på, så %d mejl sparades under Owl → Testläge i stället för att skickas.', $sent + count( $failed ) ) : sprintf( 'Mejlet är skickat till %d %s.', $sent, 1 === $sent ? 'förening' : 'föreningar' ) );
		}
		self::go( $back );
	}

	private static function notice( $type, $message ) {
		set_transient( 'owlm_admin_notice_' . get_current_user_id(), array( $type, $message ), 60 );
	}

	private static function go( $url ) {
		wp_safe_redirect( $url );
		exit;
	}
}
