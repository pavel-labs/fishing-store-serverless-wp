<?php
/**
 * Plugin Name: Mail through SMTP
 * Description: There is no mail program in a serverless function, so WordPress cannot send anything on its own. With SMTP_HOST, SMTP_PORT, SMTP_USER, SMTP_PASSWORD and SMTP_FROM set in Vercel, all its mail goes through that mailbox: password resets, order e-mails, copies of customers' messages.
 * Version: 1.0.0
 *
 * Example for Gmail: smtp.gmail.com, 465, the address, an app password. Vercel
 * blocks port 25; 465 and 587 work.
 */

defined( 'ABSPATH' ) || exit;

if ( empty( $_ENV['SMTP_HOST'] ) ) {
	add_action(
		'admin_notices',
		function () {
			$screen = get_current_screen();
			if ( $screen && in_array( $screen->id, array( 'dashboard', 'edit-fss_message' ), true ) ) {
				echo '<div class="notice notice-warning"><p><strong>This site cannot send e-mail yet:</strong> no password resets, no order e-mails, no copies of messages. Set <code>SMTP_HOST</code>, <code>SMTP_PORT</code>, <code>SMTP_USER</code>, <code>SMTP_PASSWORD</code> and <code>SMTP_FROM</code> in the Vercel project and redeploy.</p></div>';
			}
		}
	);

	return;
}

add_action(
	'phpmailer_init',
	function ( $mailer ) {
		$mailer->isSMTP();
		$mailer->Host = $_ENV['SMTP_HOST'];
		$mailer->Port = (int) ( $_ENV['SMTP_PORT'] ?? 465 );

		// 465 is encrypted from the first byte. On any other port the connection
		// has to switch to TLS before the password is sent, or sending fails.
		$mailer->SMTPSecure = 465 === $mailer->Port ? 'ssl' : 'tls';

		$mailer->SMTPAuth = ! empty( $_ENV['SMTP_USER'] );
		$mailer->Username = $_ENV['SMTP_USER'] ?? '';
		$mailer->Password = $_ENV['SMTP_PASSWORD'] ?? '';

		// A customer may be waiting for this, and the default is five minutes:
		// seconds to connect, and seconds for each answer.
		$mailer->Timeout = 8;
		$mailer->getSMTPInstance()->Timelimit = 8;

		$mailer->SMTPOptions = array(
			'ssl' => array( 'cafile' => ABSPATH . WPINC . '/certificates/ca-bundle.crt' ),
		);
	}
);

// Mailboxes send only from their own address, so WooCommerce's setting (10) must
// not win. Its sender name stays.
add_filter(
	'wp_mail_from',
	function ( $from ) {
		foreach ( array( 'SMTP_FROM', 'SMTP_USER' ) as $name ) {
			if ( ! empty( $_ENV[ $name ] ) && is_email( $_ENV[ $name ] ) ) {
				return $_ENV[ $name ];
			}
		}
		return $from;
	},
	99
);

add_filter(
	'wp_mail_from_name',
	function ( $name ) {
		return 'WordPress' === $name ? wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ) : $name;
	}
);
