<?php
/**
 * Form handlers. Every staff screen is a plain HTML form posted to admin-post.php,
 * so it works on any phone, with or without JavaScript.
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

final class HSC_BT_Actions {

	private const ACTIONS = array(
		'hsc_save_counts'     => 'save_counts',
		'hsc_no_change'       => 'no_change',
		'hsc_no_change_all'   => 'no_change_all',
		'hsc_dropin_status'   => 'dropin_status',
		'hsc_save_details'    => 'save_details',
		'hsc_create_referral' => 'create_referral',
		'hsc_update_referral' => 'update_referral',
	);

	public static function init(): void {
		foreach ( self::ACTIONS as $action => $method ) {
			add_action( 'admin_post_' . $action, array( __CLASS__, $method ) );
			add_action( 'admin_post_nopriv_' . $action, array( __CLASS__, 'logged_out' ) );
		}
	}

	public static function logged_out(): void {
		wp_safe_redirect( wp_login_url( wp_get_referer() ?: home_url( '/' ) ) );
		exit;
	}

	/** Hidden inputs every form needs. */
	public static function form_fields( string $action, string $return_url = '' ): void {
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( $action ) );
		wp_nonce_field( $action, '_hsc_nonce', false );
		$return_url = $return_url ?: ( is_ssl() ? 'https://' : 'http://' ) . ( $_SERVER['HTTP_HOST'] ?? '' ) . ( $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		printf( '<input type="hidden" name="_hsc_return" value="%s">', esc_url( remove_query_arg( array( 'hsc_msg' ), $return_url ) ) );
	}

	public static function check( string $action ): void {
		if ( ! isset( $_POST['_hsc_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['_hsc_nonce'] ), $action ) ) {
			wp_die( esc_html__( 'This form expired. Go back, reload the page and try again.', 'hsc-bed-tracker' ), 403 );
		}
	}

	/**
	 * Save a notice for the next page and go back.
	 *
	 * @param array $extra Optional: phone => program id (adds the shelter's phone as a link),
	 *                     undo => referral id (adds an "Undo" button for a no-show).
	 */
	public static function done( string $type, string $text, string $anchor = '', array $extra = array() ): void {
		self::set_notice( $type, $text, $extra );
		$return = isset( $_POST['_hsc_return'] ) ? esc_url_raw( wp_unslash( $_POST['_hsc_return'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$return = wp_validate_redirect( $return, HSC_BT_Install::page_url( 'staff' ) );
		$return = add_query_arg( 'hsc_msg', 1, $return ) . ( $anchor ? '#' . $anchor : '' );
		wp_safe_redirect( $return );
		exit;
	}

	public static function set_notice( string $type, string $text, array $extra = array() ): void {
		set_transient( 'hsc_notice_' . get_current_user_id(), array( 'type' => $type, 'text' => $text ) + $extra, 120 );
	}

	/**
	 * Show and clear the last notice for this user. With JavaScript, hsc.js moves it into the
	 * card the action was on, so it is on screen where the person was looking.
	 */
	public static function notice(): string {
		if ( ! isset( $_GET['hsc_msg'] ) || ! is_user_logged_in() ) { // phpcs:ignore WordPress.Security.NonceVerification
			return '';
		}
		$key    = 'hsc_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! $notice ) {
			return '';
		}
		delete_transient( $key );
		$role  = 'error' === $notice['type'] ? 'alert' : 'status';
		$extra = '';
		$phone = ! empty( $notice['phone'] ) ? HSC_BT_Data::phone( (int) $notice['phone'] ) : '';
		if ( '' !== $phone ) {
			$extra .= ' ' . sprintf(
				/* translators: 1: shelter, 2: phone link */
				esc_html__( 'Call %1$s: %2$s', 'hsc-bed-tracker' ),
				esc_html( get_the_title( (int) $notice['phone'] ) ),
				HSC_BT_Screens::phone_link( $phone )
			);
		}
		if ( ! empty( $notice['undo'] ) ) {
			ob_start();
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="hsc-actionform hsc-notice__undo">
				<?php self::form_fields( 'hsc_update_referral' ); ?>
				<input type="hidden" name="referral_id" value="<?php echo (int) $notice['undo']; ?>">
				<input type="hidden" name="do" value="undo_no_show">
				<button type="submit" class="hsc-btn hsc-btn--secondary"><?php esc_html_e( 'Undo no-show', 'hsc-bed-tracker' ); ?></button>
			</form>
			<?php
			$undo = (string) ob_get_clean();
		}
		return sprintf(
			'<div class="hsc-notice hsc-notice--%1$s" role="%2$s" tabindex="-1" id="hsc-notice"><p>%3$s%4$s</p>%5$s</div>',
			esc_attr( $notice['type'] ),
			esc_attr( $role ),
			esc_html( $notice['text'] ),
			$extra,
			$undo ?? ''
		);
	}

	private static function program_from_post(): int {
		$program_id = isset( $_POST['program_id'] ) ? absint( $_POST['program_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! HSC_BT_Data::can_edit_program( $program_id ) ) {
			self::done( 'error', __( 'You can only update your own agency\'s programs.', 'hsc-bed-tracker' ) );
		}
		return $program_id;
	}

	public static function save_counts(): void {
		self::check( 'hsc_save_counts' );
		$program_id = self::program_from_post();
		$counts     = isset( $_POST['counts'] ) && is_array( $_POST['counts'] ) ? wp_unslash( $_POST['counts'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$rooms      = isset( $_POST['rooms'] ) && is_array( $_POST['rooms'] ) ? wp_unslash( $_POST['rooms'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		// A shared room needs at least one empty bed left, and fewer than the room fits: 0 means Full,
		// all of them means Empty. Say so instead of quietly saving something else.
		foreach ( HSC_BT_Data::bed_groups( $program_id ) as $g ) {
			if ( ! HSC_BT_Rooms::is_flex( $g->ID ) || ! isset( $rooms[ $g->ID ] ) || ! is_array( $rooms[ $g->ID ] ) ) {
				continue;
			}
			foreach ( HSC_BT_Rooms::rooms( $g->ID ) as $key => $room ) {
				$in = $rooms[ $g->ID ][ $key ] ?? array();
				if ( 'singles' !== ( $in['state'] ?? '' ) ) {
					continue;
				}
				$spots = absint( $in['spots'] ?? 0 );
				if ( $spots < 1 || $spots >= $room['size'] ) {
					self::done(
						'error',
						sprintf(
							/* translators: 1: room, 2: beds it fits */
							__( 'Nothing was saved. %1$s is marked Shared, so enter the empty beds left: from 1 to %2$d. If no beds are left, choose Full; if every bed is empty, choose Empty.', 'hsc-bed-tracker' ),
							$room['name'],
							max( 1, $room['size'] - 1 )
						),
						'program-' . $program_id
					);
				}
			}
		}

		$changed = 0;
		foreach ( HSC_BT_Data::bed_groups( $program_id ) as $g ) {
			if ( HSC_BT_Rooms::is_flex( $g->ID ) ) {
				// Flexible rooms: each room's state and who it can take today.
				if ( isset( $rooms[ $g->ID ] ) && is_array( $rooms[ $g->ID ] ) && HSC_BT_Rooms::save_states( $g->ID, $rooms[ $g->ID ] ) ) {
					++$changed;
				}
				continue;
			}
			if ( ! isset( $counts[ $g->ID ] ) || '' === trim( (string) $counts[ $g->ID ] ) ) {
				continue;
			}
			if ( HSC_BT_Data::set_empty_count( $g->ID, absint( $counts[ $g->ID ] ) ) ) {
				++$changed;
			}
		}
		HSC_BT_Data::verify( $program_id, 'confirmed', array( 'no_change' => $changed ? 0 : 1, 'groups_changed' => $changed ) );

		$title = get_the_title( $program_id );
		self::done(
			'success',
			$changed
				/* translators: %s: program name */
				? sprintf( __( 'Saved. %s counts are updated and confirmed.', 'hsc-bed-tracker' ), $title )
				/* translators: %s: program name */
				: sprintf( __( 'Confirmed. %s counts are marked up to date.', 'hsc-bed-tracker' ), $title ),
			'program-' . $program_id
		);
	}

	public static function no_change(): void {
		self::check( 'hsc_no_change' );
		$program_id = self::program_from_post();
		HSC_BT_Data::verify( $program_id, 'confirmed', array( 'no_change' => 1, 'groups_changed' => 0 ) );
		/* translators: %s: program name */
		self::done( 'success', sprintf( __( 'Confirmed with no change: %s.', 'hsc-bed-tracker' ), get_the_title( $program_id ) ), 'program-' . $program_id );
	}

	/** "No change" for every program of this user's agency that needs today's update, in one tap. */
	public static function no_change_all(): void {
		self::check( 'hsc_no_change_all' );
		$names = array();
		foreach ( HSC_BT_Data::my_programs() as $p ) {
			if ( HSC_BT_Data::can_edit_program( $p->ID ) && HSC_BT_Data::needs_update( $p->ID ) ) {
				HSC_BT_Data::verify( $p->ID, 'confirmed', array( 'no_change' => 1, 'groups_changed' => 0, 'all' => 1 ) );
				$names[] = html_entity_decode( get_the_title( $p ), ENT_QUOTES, 'UTF-8' );
			}
		}
		self::done(
			'success',
			$names
				/* translators: %s: program names */
				? sprintf( __( 'Confirmed with no change: %s.', 'hsc-bed-tracker' ), implode( ', ', $names ) )
				: __( 'All your programs were already up to date.', 'hsc-bed-tracker' )
		);
	}

	public static function dropin_status(): void {
		self::check( 'hsc_dropin_status' );
		$program_id = self::program_from_post();
		$fields     = HSC_BT_Fields::program();
		$submitted  = array(
			'dropin_status'  => isset( $_POST['dropin_status'] ) ? sanitize_key( $_POST['dropin_status'] ) : 'closed', // phpcs:ignore WordPress.Security.NonceVerification
		);
		if ( ! isset( HSC_BT_Fields::dropin_statuses()[ $submitted['dropin_status'] ] ) ) {
			$submitted['dropin_status'] = 'closed';
		}
		foreach ( HSC_BT_Fields::dropin_message_keys() as $key ) {
			if ( isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				$submitted[ $key ] = sanitize_text_field( wp_unslash( $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification
			}
		}
		if ( isset( $_POST['dropin_nights'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$submitted['dropin_nights'] = sanitize_textarea_field( wp_unslash( $_POST['dropin_nights'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		}
		$changed = HSC_BT_Fields::save( $program_id, array_intersect_key( $fields, $submitted ), $submitted );
		if ( $changed ) {
			HSC_BT_Log::add( 'program', $program_id, $program_id, 'dropin_status', (string) $submitted['dropin_status'] );
		}
		HSC_BT_Events::record( 'dropin_status', array( 'program_id' => $program_id, 'data' => array( 'status' => (string) $submitted['dropin_status'], 'changed' => $changed ? 1 : 0 ) ) );
		HSC_BT_Data::verify( $program_id );
		/* translators: %s: program name */
		self::done( 'success', sprintf( __( 'Saved public status for %s.', 'hsc-bed-tracker' ), get_the_title( $program_id ) ), 'program-' . $program_id );
	}

	public static function save_details(): void {
		self::check( 'hsc_save_details' );
		$program_id = self::program_from_post();
		$submitted  = isset( $_POST['hsc'] ) && is_array( $_POST['hsc'] ) ? wp_unslash( $_POST['hsc'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$changed    = HSC_BT_Fields::save( $program_id, HSC_BT_Fields::program(), $submitted, ! current_user_can( 'hsc_manage_all' ) );
		if ( $changed ) {
			HSC_BT_Log::add( 'program', $program_id, $program_id, 'details_updated', implode( ', ', array_keys( $changed ) ) );
		}
		self::done( 'success', __( 'Program details saved.', 'hsc-bed-tracker' ), 'program-' . $program_id );
	}

	public static function create_referral(): void {
		self::check( 'hsc_create_referral' );
		$post     = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification
		$same_day = ! empty( $post['same_day'] );
		// Screening at the door: outreach confirms they asked the shelter's yes/no questions.
		$id = $same_day && empty( $post['screened'] )
			? new WP_Error( 'hsc_screened', __( 'Ask the person each question under “Screening at the door”, tick what applies, then tick “I asked every question”.', 'hsc-bed-tracker' ) )
			: null;
		$id = $id ?? HSC_BT_Referrals::create(
			array(
				'program_id'   => $post['program_id'] ?? 0,
				'bed_group_id' => $post['bed_group_id'] ?? 0,
				'ref_code'     => $post['ref_code'] ?? '',
				'adults'       => $post['adults'] ?? 1,
				'children'     => $post['children'] ?? 0,
				'needs'        => $post['needs'] ?? array(),
				'accepted'     => isset( $post['accepted'] ) && is_array( $post['accepted'] ) ? $post['accepted'] : array(),
				'vuln_score'   => $post['vuln_score'] ?? '',
				'same_day'     => ! empty( $post['same_day'] ),
				'once'         => $post['once'] ?? '',
			)
		);
		if ( is_wp_error( $id ) ) {
			// A hold that can't be placed (no space that fits, or space kept for a need) can often
			// still go on the shelter's referral list. If it can, keep what was typed and offer a
			// one-press "Add to referral list" on the form, instead of making the user start over.
			$data = array(
				'program_id'   => $post['program_id'] ?? 0,
				'bed_group_id' => $post['bed_group_id'] ?? 0,
				'ref_code'     => $post['ref_code'] ?? '',
				'adults'       => $post['adults'] ?? 1,
				'children'     => $post['children'] ?? 0,
				'needs'        => isset( $post['needs'] ) && is_array( $post['needs'] ) ? array_map( 'strval', $post['needs'] ) : array(),
				'accepted'     => isset( $post['accepted'] ) && is_array( $post['accepted'] ) ? array_map( 'absint', $post['accepted'] ) : array(),
				'vuln_score'   => $post['vuln_score'] ?? '',
			);
			// Same-day placement that couldn't be saved: back to the same form, with what was typed.
			if ( $same_day && 'hsc_duplicate' !== $id->get_error_code() && absint( $data['bed_group_id'] ) ) {
				$bed = absint( $data['bed_group_id'] );
				set_transient( 'hsc_retry_' . get_current_user_id(), $data + array( 'program_id' => HSC_BT_Data::bed_group_program( $bed ), 'same_day' => 1, 'screened' => ! empty( $post['screened'] ) ), 10 * MINUTE_IN_SECONDS );
				self::set_notice( 'error', $id->get_error_message() );
				$kind = sanitize_key( (string) ( $post['kind'] ?? '' ) );
				wp_safe_redirect( add_query_arg( array( 'hsc_msg' => 1, 'hsc_retry' => 1 ), HSC_BT_Install::page_url( 'hold', array_filter( array( 'bed' => $bed, 'same_day' => 1, 'kind' => $kind ) ) ) ) );
				exit;
			}
			// Already on this shelter's list: take the user straight to that entry.
			if ( 'hsc_duplicate' === $id->get_error_code() ) {
				$pid   = absint( $data['bed_group_id'] ) ? HSC_BT_Data::bed_group_program( absint( $data['bed_group_id'] ) ) : absint( $data['program_id'] );
				$entry = HSC_BT_Referrals::open_entry( $pid, HSC_BT_Referrals::clean_code( (string) $data['ref_code'] ) );
				if ( $entry ) {
					self::set_notice( 'error', $id->get_error_message(), HSC_BT_Data::can_edit_program( $pid ) ? array() : array( 'phone' => $pid ) );
					wp_safe_redirect( add_query_arg( 'hsc_msg', 1, HSC_BT_Install::page_url( 'referrals', array( 'program' => $pid ) ) ) . '#referral-' . (int) $entry->id );
					exit;
				}
			}
			$bed = absint( $data['bed_group_id'] );
			if ( $bed && in_array( $id->get_error_code(), array( 'hsc_full', 'hsc_reserved' ), true ) ) {
				$list = array_merge( $data, array( 'bed_group_id' => 0, 'program_id' => HSC_BT_Data::bed_group_program( $bed ) ) );
				if ( true === HSC_BT_Referrals::create( $list, true ) ) {
					// Kept for 10 minutes for this user only; the same details a referral stores (no names).
					set_transient( 'hsc_retry_' . get_current_user_id(), $list, 10 * MINUTE_IN_SECONDS );
					self::set_notice( 'error', $id->get_error_message() );
					wp_safe_redirect( add_query_arg( array( 'hsc_msg' => 1, 'hsc_retry' => 1 ), HSC_BT_Install::page_url( 'hold', array( 'bed' => $bed ) ) ) . '#hsc-retry' );
					exit;
				}
			}
			self::done( 'error', $id->get_error_message() );
		}
		$r    = HSC_BT_Referrals::get( $id );
		$pid  = (int) $r->program_id;
		if ( HSC_BT_Referrals::is_same_day( $r ) ) {
			$text = sprintf(
				/* translators: 1: bed type (and room), 2: program name */
				__( 'Placed today by outreach: %1$s at %2$s. The bed is taken now. Call the shelter to say you are on your way, then mark them Moved in when you drop them off.', 'hsc-bed-tracker' ),
				HSC_BT_Rooms::place_label( (int) $r->bed_group_id, (string) $r->room ),
				HSC_BT_Data::program_label( $pid, true )
			);
			$text .= ' ' . self::code_text( $r );
			$size = HSC_BT_Rooms::size_warning( $r );
			self::set_notice( 'success', html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) . ( $size ? ' ' . $size : '' ), array( 'phone' => $pid ) );
			wp_safe_redirect( add_query_arg( 'hsc_msg', 1, HSC_BT_Install::page_url( 'mine' ) ) . '#referral-' . $id );
			exit;
		}
		if ( (int) $r->bed_group_id ) {
			$text = sprintf(
				/* translators: 1: bed type (and room), 2: program name */
				__( 'Bed held: %1$s at %2$s. Call the shelter to pass on contact details and set up intake.', 'hsc-bed-tracker' ),
				HSC_BT_Rooms::place_label( (int) $r->bed_group_id, (string) $r->room ),
				get_the_title( $pid )
			);
		} else {
			// Name the lists the household joined, so nobody assumes it is waiting for a bed type it isn't.
			$text = sprintf(
				/* translators: 1: program name, 2: bed types */
				__( 'Added to the %1$s referral list for: %2$s.', 'hsc-bed-tracker' ),
				get_the_title( $pid ),
				implode( ', ', array_map( array( 'HSC_BT_Data', 'plain_title' ), HSC_BT_Referrals::accepted( $r ) ) )
			);
			$from = absint( $post['from_bed'] ?? 0 );
			if ( $from && HSC_BT_Data::bed_group_program( $from ) === $pid && ! in_array( $from, HSC_BT_Referrals::accepted( $r ), true ) ) {
				$text .= ' ' . sprintf(
					/* translators: %s: bed type */
					__( 'Not on the %s list: it doesn\'t fit this household, or it is kept for households with a need this one doesn\'t have.', 'hsc-bed-tracker' ),
					HSC_BT_Data::plain_title( $from )
				);
			}
		}
		$text .= ' ' . self::code_text( $r );
		// Warn, don't block: they may have left the other shelter since.
		$moved = HSC_BT_Referrals::moved_in_elsewhere( $r );
		if ( $moved ) {
			$text .= ' ' . __( 'Already sheltered:', 'hsc-bed-tracker' ) . ' ' . HSC_BT_Referrals::moved_in_elsewhere_text( $moved ) . ' ' . __( 'If they are still staying there, remove them from this list.', 'hsc-bed-tracker' );
		}
		$size = HSC_BT_Rooms::size_warning( $r );
		self::set_notice(
			'success',
			html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) . ( $size ? ' ' . $size : '' ),
			HSC_BT_Data::can_edit_program( $pid ) ? array() : array( 'phone' => $pid )
		);
		wp_safe_redirect( add_query_arg( 'hsc_msg', 1, HSC_BT_Install::page_url( 'referrals', array( 'program' => (int) $r->program_id ) ) ) . '#referral-' . $id );
		exit;
	}

	/**
	 * "Referral code K7M-4Q2 ...": said after every new entry, so staff can write it down.
	 * The tracker never records who a code belongs to: each agency keeps that in its own records.
	 */
	public static function code_text( object $r ): string {
		$new = count( HSC_BT_Referrals::entries_for_code( (string) $r->ref_code ) ) < 2;
		return sprintf(
			/* translators: %s: referral code such as K7M-4Q2 */
			$new
				? __( 'Referral code: %s. Write it in your agency\'s own secure client records now, so you know who it is. This tracker never stores who a code belongs to. Use the same code to refer this household to other shelters.', 'hsc-bed-tracker' )
				: __( 'Referral code: %s (the same code as on the household\'s other lists).', 'hsc-bed-tracker' ),
			(string) $r->ref_code
		);
	}

	public static function update_referral(): void {
		self::check( 'hsc_update_referral' );
		$post   = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification
		$id     = absint( $post['referral_id'] ?? 0 );
		$action = sanitize_key( (string) ( $post['do'] ?? '' ) );
		$args   = array();
		foreach ( array( 'bed_group_id', 'intake_date', 'reason', 'adults', 'children', 'vuln_score', 'list' ) as $key ) {
			if ( isset( $post[ $key ] ) && ! is_array( $post[ $key ] ) ) {
				$args[ $key ] = (string) $post[ $key ];
			}
		}
		if ( 'edit_household' === $action ) {
			$args['needs'] = isset( $post['needs'] ) && is_array( $post['needs'] ) ? array_map( 'strval', $post['needs'] ) : array();
		}
		if ( 'set_types' === $action ) {
			$args['accepted'] = isset( $post['accepted'] ) && is_array( $post['accepted'] ) ? array_map( 'absint', $post['accepted'] ) : array();
		}
		$before = HSC_BT_Referrals::get( $id );
		$result = HSC_BT_Referrals::apply( $id, $action, $args );
		if ( is_wp_error( $result ) ) {
			self::done( 'error', $result->get_error_message(), 'referral-' . $id );
		}
		if ( 'set_types' === $action && $before && HSC_BT_Referrals::holds_bed( $before ) && ! HSC_BT_Referrals::holds_bed( HSC_BT_Referrals::get( $id ) ) ) {
			self::done( 'success', __( 'Bed types saved. The held bed type was unticked, so that bed is open again and the household is back on its lists.', 'hsc-bed-tracker' ), 'referral-' . $id );
		}
		$after = HSC_BT_Referrals::get( $id );
		$size  = ( 'hold' === $action && $after ) ? HSC_BT_Rooms::size_warning( $after ) : '';
		if ( 'hold' === $action && $before && HSC_BT_Referrals::holds_bed( $before ) ) {
			self::done( 'success', trim( __( 'Hold moved. The old bed is open again.', 'hsc-bed-tracker' ) . ' ' . $size ), 'referral-' . $id );
		}
		if ( 'hold' === $action && $after && '' !== (string) $after->room ) {
			/* translators: %s: room */
			self::done( 'success', trim( sprintf( __( 'Held: %s.', 'hsc-bed-tracker' ), html_entity_decode( HSC_BT_Rooms::place_label( (int) $after->bed_group_id, (string) $after->room ), ENT_QUOTES, 'UTF-8' ) ) . ' ' . $size ), 'referral-' . $id );
		}
		if ( $size ) {
			self::done( 'success', __( 'Bed held.', 'hsc-bed-tracker' ) . ' ' . $size, 'referral-' . $id );
		}
		$who = $before ? HSC_BT_Referrals::who( $before ) : '';
		// A same-day placement that moved in closes the person's entries on other lists: say so.
		$others = HSC_BT_Referrals::$closed_others
			/* translators: %d: entries */
			? ' ' . sprintf( _n( 'They were taken off %d other referral list.', 'They were taken off %d other referral lists.', HSC_BT_Referrals::$closed_others, 'hsc-bed-tracker' ), HSC_BT_Referrals::$closed_others )
			: '';
		if ( 'no_show' === $action ) {
			self::done(
				'success',
				$before && HSC_BT_Referrals::holds_bed( $before )
					/* translators: %s: referral code */
					? sprintf( __( 'No-show recorded for %s. The bed is open again and the household is still on the list.', 'hsc-bed-tracker' ), $who )
					/* translators: %s: referral code */
					: sprintf( __( 'No-show recorded for %s. The household is still on the list.', 'hsc-bed-tracker' ), $who ),
				'referral-' . $id,
				array( 'undo' => $id )
			);
		}
		if ( 'moved_in' === $action && $after ) {
			$bg = (int) $after->bed_group_id;
			if ( HSC_BT_Rooms::is_flex( $bg ) ) {
				$room = HSC_BT_Rooms::rooms( $bg )[ (string) $after->room ] ?? null;
				$now  = $room ? ( 'full' === $room['state']
					/* translators: %s: room */
					? sprintf( __( '%s is now full.', 'hsc-bed-tracker' ), $room['name'] )
					/* translators: 1: room, 2: spots */
					: sprintf( _n( '%1$s: %2$d spot left.', '%1$s: %2$d spots left.', (int) $room['spots'], 'hsc-bed-tracker' ), $room['name'], (int) $room['spots'] ) ) : '';
				/* translators: 1: referral code, 2: room state */
				self::done( 'success', trim( sprintf( __( '%1$s moved in. %2$s', 'hsc-bed-tracker' ), $who, $now ) ) . $others, 'referral-' . $id );
			}
			self::done(
				'success',
				sprintf(
					/* translators: 1: referral code, 2: bed type, 3: empty count */
					__( '%1$s moved in. %2$s now has %3$d empty.', 'hsc-bed-tracker' ),
					$who,
					HSC_BT_Data::plain_title( $bg ),
					HSC_BT_Data::empty_count( $bg )
				) . $others,
				'referral-' . $id
			);
		}
		$messages = array(
			'hold'           => __( 'Bed held.', 'hsc-bed-tracker' ),
			'schedule'       => __( 'Intake scheduled.', 'hsc-bed-tracker' ),
			'intake_done'    => __( 'Intake marked done.', 'hsc-bed-tracker' ),
			'undo_no_show'   => __( 'No-show undone. The household is back where it was.', 'hsc-bed-tracker' ),
			'remove'         => $before ? sprintf(
				/* translators: 1: referral code, 2: reason */
				__( '%1$s removed from the list: %2$s.', 'hsc-bed-tracker' ),
				$who,
				HSC_BT_Referrals::close_reasons()[ (string) ( $args['reason'] ?? '' ) ] ?? ''
			) : __( 'Removed from the list.', 'hsc-bed-tracker' ),
			'move_up'        => __( 'Moved up.', 'hsc-bed-tracker' ),
			'move_down'      => __( 'Moved down.', 'hsc-bed-tracker' ),
			'edit_household' => __( 'Household details saved.', 'hsc-bed-tracker' ),
			'set_types'      => __( 'Bed types saved.', 'hsc-bed-tracker' ),
		);
		self::done( 'success', $messages[ $action ] ?? __( 'Referral updated.', 'hsc-bed-tracker' ), 'referral-' . $id );
	}
}
