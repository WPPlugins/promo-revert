<?php
defined( 'ABSPATH' ) || exit;

/** Plain-text emails to the campaign owner. */
class Promo_Revert_Notifier {

	public static function needs_review( array $campaign ) {
		$end = Promo_Revert_Campaigns::format_time( $campaign['end_at'] );
		if ( Promo_Revert_Campaigns::FALLBACK_KEEP === $campaign['fallback'] ) {
			/* translators: %s: date and time */
			$next = sprintf( __( 'If nobody decides by %s, the current page stays live until someone does.', 'promo-revert' ), $end );
		} else {
			/* translators: %s: date and time */
			$next = sprintf( __( 'If nobody decides by %s, Promo Revert saves a copy of the current page and restores the regular version.', 'promo-revert' ), $end );
		}
		self::send(
			$campaign,
			/* translators: %s: page title */
			__( 'Review needed: %s was edited during your sale', 'promo-revert' ),
			array(
				__( 'Someone edited the page while your sale is live.', 'promo-revert' ),
				$next,
				/* translators: %s: URL */
				sprintf( __( 'See what changed: %s', 'promo-revert' ), self::review_url( $campaign ) ),
			)
		);
	}

	public static function deadline_unresolved( array $campaign ) {
		self::send(
			$campaign,
			/* translators: %s: page title */
			__( 'Decision needed: the sale on %s has passed its end time', 'promo-revert' ),
			array(
				__( 'The end time passed with an unreviewed edit, so the current page is still live. This follows the fallback chosen for this campaign.', 'promo-revert' ),
				/* translators: %s: URL */
				sprintf( __( 'Decide what happens next: %s', 'promo-revert' ), self::review_url( $campaign ) ),
			)
		);
	}

	public static function restored( array $campaign ) {
		$lines = array(
			sprintf(
				/* translators: 1: scheduled date and time, 2: actual date and time */
				__( 'Scheduled for %1$s. Restored at %2$s.', 'promo-revert' ),
				Promo_Revert_Campaigns::format_time( $campaign['end_at'] ),
				Promo_Revert_Campaigns::format_time( $campaign['restored_at'] )
			),
		);
		if ( $campaign['copies'] ) {
			$lines[] = __( 'The page had been edited, so a copy of that version was saved. Changes that should stay on the regular page need to be added again.', 'promo-revert' );
		}
		/* translators: %s: URL */
		$lines[] = sprintf( __( 'Campaign record: %s', 'promo-revert' ), self::review_url( $campaign ) );
		/* translators: %s: page title */
		self::send( $campaign, __( 'Restored: the regular version of %s is back', 'promo-revert' ), $lines );
	}

	public static function problem( array $campaign, $message ) {
		self::send(
			$campaign,
			/* translators: %s: page title */
			__( 'Attention needed: Promo Revert stopped on %s', 'promo-revert' ),
			array(
				$message,
				/* translators: %s: URL */
				sprintf( __( 'Campaign record: %s', 'promo-revert' ), self::review_url( $campaign ) ),
			)
		);
	}

	public static function cache_stale( array $campaign ) {
		self::send(
			$campaign,
			/* translators: %s: page title */
			__( 'Visitors may still see the sale on %s', 'promo-revert' ),
			array(
				__( 'The regular version was restored in WordPress, but the public page still showed the sale when Promo Revert checked. Clear your page cache or CDN.', 'promo-revert' ),
				/* translators: %s: URL */
				sprintf( __( 'Campaign record: %s', 'promo-revert' ), self::review_url( $campaign ) ),
			)
		);
	}

	public static function review_url( array $campaign ) {
		return admin_url( 'admin.php?page=promo-revert&campaign=' . (int) $campaign['id'] );
	}

	private static function send( array $campaign, $subject_format, array $lines ) {
		$owner = get_userdata( $campaign['owner'] );
		$to    = $owner ? array( $owner->user_email ) : array( get_option( 'admin_email' ) );
		$to    = (array) apply_filters( 'promo_revert_notify_recipients', $to, $campaign );
		if ( ! $to ) {
			return;
		}
		$title   = wp_specialchars_decode( get_the_title( $campaign['page_id'] ), ENT_QUOTES );
		$subject = sprintf( $subject_format, $title );
		wp_mail( $to, $subject, implode( "\n\n", $lines ) );
	}
}
