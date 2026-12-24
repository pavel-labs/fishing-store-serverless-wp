<?php
/**
 * Plugin Name: Contact messages
 * Description: Keeps what customers send through the forms of the storefront (contacts, account support, newsletter) and forwards it by e-mail. See "Messages" in the menu.
 * Version: 1.0.0
 * Requires at least: 6.4
 * Requires PHP: 8.1
 *
 * The storefront posts to /wp-json/wc-contact/v1/messages with its WooCommerce
 * keys. WooCommerce accepts them for every namespace that starts with "wc-", so
 * the route is closed to the public without a secret of its own.
 *
 * Works as a normal plugin and as a must-use one.
 */

defined( 'ABSPATH' ) || exit;

const FSS_MESSAGE = 'fss_message';

/** Which form a message comes from. */
const FSS_MESSAGE_TOPICS = array(
	'contact'    => 'Contact form',
	'support'    => 'Customer account',
	'newsletter' => 'Newsletter',
);

// ─── Storage ────────────────────────────────────────────────────────────────

add_action(
	'init',
	function () {
		register_post_type(
			FSS_MESSAGE,
			array(
				'labels'          => array(
					'name'               => 'Messages',
					'singular_name'      => 'Message',
					'edit_item'          => 'Message',
					'search_items'       => 'Search messages',
					'not_found'          => 'No messages yet.',
					'not_found_in_trash' => 'No messages in the trash.',
				),
				// Neither pages nor the REST and GraphQL APIs ever show them.
				'public'          => false,
				'show_ui'         => true,
				'menu_icon'       => 'dashicons-email-alt',
				'menu_position'   => 56,
				'supports'        => false,
				// Whoever handles orders also reads messages. Nobody writes them here.
				'capability_type' => 'shop_order',
				'map_meta_cap'    => true,
				'capabilities'    => array( 'create_posts' => 'do_not_allow' ),
			)
		);
	}
);

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'wc-contact/v1',
			'/messages',
			array(
				'methods'             => 'POST',
				'callback'            => 'fss_messages_receive',
				'permission_callback' => function () {
					return current_user_can( 'manage_woocommerce' );
				},
				'args'                => array(
					'topic'   => array(
						'type'    => 'string',
						'enum'    => array_keys( FSS_MESSAGE_TOPICS ),
						'default' => 'contact',
					),
					'email'   => array(
						'type'      => 'string',
						'format'    => 'email',
						'maxLength' => 100,
						'required'  => true,
					),
					'name'    => array(
						'type'      => 'string',
						'maxLength' => 100,
						'default'   => '',
					),
					'subject' => array(
						'type'      => 'string',
						'maxLength' => 200,
						'default'   => '',
					),
					'message' => array(
						'type'      => 'string',
						'maxLength' => 5000,
						'default'   => '',
					),
				),
			)
		);
	}
);

/**
 * Saves first, then sends the e-mail: a mailbox that does not answer must not
 * cost the shop a message.
 */
function fss_messages_receive( WP_REST_Request $request ) {
	$topic   = $request['topic'];
	$email   = strtolower( $request['email'] );
	$name    = sanitize_text_field( $request['name'] );
	$subject = sanitize_text_field( $request['subject'] );
	$message = trim( $request['message'] );

	if ( 'newsletter' === $topic ) {
		$known = fss_messages_find_subscriber( $email );
		if ( $known ) {
			return new WP_REST_Response( array( 'id' => $known, 'emailed' => false ), 200 );
		}
	} elseif ( '' === $message ) {
		return new WP_Error( 'fss_message_empty', 'The message is empty.', array( 'status' => 400 ) );
	}

	$id = wp_insert_post(
		wp_slash(
			array(
				'post_type'    => FSS_MESSAGE,
				'post_status'  => 'private',
				// Titles and contents are HTML in WordPress, this is text.
				'post_title'   => esc_html( '' === $name ? $email : "$name ($email)" ),
				'post_content' => esc_html( $message ),
				'meta_input'   => array(
					'_fss_topic'   => $topic,
					'_fss_email'   => $email,
					'_fss_name'    => $name,
					'_fss_subject' => $subject,
				),
			)
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		$id->add_data( array( 'status' => 500 ) );
		return $id;
	}

	$emailed = 'newsletter' !== $topic && fss_messages_forward( $id, $message );

	return new WP_REST_Response( array( 'id' => $id, 'emailed' => $emailed ), 201 );
}

function fss_messages_find_subscriber( string $email ): int {
	$found = get_posts(
		array(
			'post_type'      => FSS_MESSAGE,
			'post_status'    => 'private',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_query'     => array(
				array( 'key' => '_fss_email', 'value' => $email ),
				array( 'key' => '_fss_topic', 'value' => 'newsletter' ),
			),
		)
	);

	return (int) ( $found[0] ?? 0 );
}

// ─── E-mail ─────────────────────────────────────────────────────────────────

/** Sends a copy to CONTACT_EMAIL, or to the administrator's address. */
function fss_messages_forward( int $id, string $message ): bool {
	$email   = get_post_meta( $id, '_fss_email', true );
	$name    = get_post_meta( $id, '_fss_name', true );
	$subject = get_post_meta( $id, '_fss_subject', true );
	$topic   = FSS_MESSAGE_TOPICS[ get_post_meta( $id, '_fss_topic', true ) ];

	$failure = '';
	$listen  = function ( WP_Error $error ) use ( &$failure ) {
		$failure = $error->get_error_message();
	};

	add_action( 'wp_mail_failed', $listen );
	$sent = wp_mail(
		! empty( $_ENV['CONTACT_EMAIL'] ) ? $_ENV['CONTACT_EMAIL'] : get_option( 'admin_email' ),
		sprintf(
			'[%s] %s: %s',
			wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ),
			$topic,
			$subject ? "$subject, $name" : $name
		),
		"$name <$email>\n" . ( $subject ? "$subject\n" : '' ) . "\n$message\n\n--\n"
			. "Reply to this e-mail to answer the customer.\n"
			. 'All messages: ' . admin_url( 'edit.php?post_type=' . FSS_MESSAGE ) . "\n",
		array( "Reply-To: $email" )
	);
	remove_action( 'wp_mail_failed', $listen );

	update_post_meta( $id, '_fss_emailed', $sent ? '1' : '0' );
	if ( ! $sent ) {
		update_post_meta( $id, '_fss_email_error', wp_slash( $failure ? $failure : 'WordPress could not send it.' ) );
	}

	return $sent;
}

// ─── The list in wp-admin ───────────────────────────────────────────────────

/** "Sent", "Not sent: reason", or nothing where no e-mail is meant to go out. */
function fss_messages_delivery( int $id ): string {
	switch ( get_post_meta( $id, '_fss_emailed', true ) ) {
		case '1':
			return 'Sent';
		case '0':
			return 'Not sent: ' . get_post_meta( $id, '_fss_email_error', true );
		default:
			return '—';
	}
}

function fss_messages_topic( int $id ): string {
	$topic   = FSS_MESSAGE_TOPICS[ get_post_meta( $id, '_fss_topic', true ) ] ?? '—';
	$subject = get_post_meta( $id, '_fss_subject', true );

	return $subject ? "$topic: $subject" : $topic;
}

function fss_messages_reply_url( int $id ): string {
	return 'mailto:' . rawurlencode( get_post_meta( $id, '_fss_email', true ) );
}

add_filter(
	'manage_' . FSS_MESSAGE . '_posts_columns',
	function ( array $columns ): array {
		return array(
			'cb'          => $columns['cb'],
			'title'       => 'From',
			'fss_text'    => 'Message',
			'fss_topic'   => 'Form',
			'fss_emailed' => 'Copy by e-mail',
			'date'        => $columns['date'],
		);
	}
);

add_action(
	'manage_' . FSS_MESSAGE . '_posts_custom_column',
	function ( string $column, int $id ) {
		if ( 'fss_text' === $column ) {
			// Escaped when it was saved.
			echo wp_trim_words( get_post( $id )->post_content, 30 ); // phpcs:ignore WordPress.Security.EscapeOutput
		} elseif ( 'fss_topic' === $column ) {
			echo esc_html( fss_messages_topic( $id ) );
		} elseif ( 'fss_emailed' === $column ) {
			echo esc_html( fss_messages_delivery( $id ) );
		}
	},
	10,
	2
);

add_filter(
	'post_row_actions',
	function ( array $actions, WP_Post $post ): array {
		if ( FSS_MESSAGE !== $post->post_type || 'trash' === $post->post_status ) {
			return $actions;
		}

		return array_filter(
			array(
				'fss_open'  => sprintf( '<a href="%s">Open</a>', esc_url( get_edit_post_link( $post->ID ) ) ),
				'fss_reply' => sprintf( '<a href="%s">Reply</a>', esc_url( fss_messages_reply_url( $post->ID ) ) ),
				'trash'     => $actions['trash'] ?? '',
			)
		);
	},
	10,
	2
);

add_filter(
	'bulk_actions-edit-' . FSS_MESSAGE,
	function ( array $actions ): array {
		unset( $actions['edit'] );
		return $actions;
	}
);

// Every message is "private", which says nothing here.
add_filter(
	'display_post_states',
	function ( array $states, WP_Post $post ): array {
		return FSS_MESSAGE === $post->post_type ? array() : $states;
	},
	10,
	2
);

add_filter(
	'post_date_column_status',
	function ( string $status, WP_Post $post ): string {
		return FSS_MESSAGE === $post->post_type ? 'Received' : $status;
	},
	10,
	2
);

/** The links above the list choose a form instead of a post status. */
add_filter(
	'views_edit-' . FSS_MESSAGE,
	function ( array $views ): array {
		$url     = admin_url( 'edit.php?post_type=' . FSS_MESSAGE );
		$current = isset( $_GET['fss_topic'] ) ? sanitize_key( $_GET['fss_topic'] ) : '';
		$links   = array();
		foreach ( array( '' => 'All' ) + FSS_MESSAGE_TOPICS as $topic => $label ) {
			$links[ "fss_$topic" ] = sprintf(
				'<a href="%s"%s>%s</a>',
				esc_url( $topic ? add_query_arg( 'fss_topic', $topic, $url ) : $url ),
				$topic === $current && empty( $_GET['post_status'] ) ? ' class="current" aria-current="page"' : '',
				esc_html( $label )
			);
		}

		return $links + array_intersect_key( $views, array( 'trash' => '' ) );
	}
);

add_action(
	'pre_get_posts',
	function ( WP_Query $query ) {
		if ( is_admin() && $query->is_main_query() && FSS_MESSAGE === $query->get( 'post_type' ) && ! empty( $_GET['fss_topic'] ) ) {
			$query->set( 'meta_key', '_fss_topic' );
			$query->set( 'meta_value', sanitize_key( $_GET['fss_topic'] ) );
		}
	}
);

// ─── One message ────────────────────────────────────────────────────────────

add_action(
	'add_meta_boxes_' . FSS_MESSAGE,
	function () {
		remove_meta_box( 'submitdiv', FSS_MESSAGE, 'side' );
		remove_meta_box( 'slugdiv', FSS_MESSAGE, 'normal' );

		add_meta_box(
			'fss-message-text',
			'Message',
			function ( WP_Post $post ) {
				echo $post->post_content // Escaped when it was saved.
					? '<div style="font-size:15px;max-width:44em">' . wpautop( $post->post_content ) . '</div>' // phpcs:ignore WordPress.Security.EscapeOutput
					: '<p>No text: this is a newsletter subscription.</p>';
			},
			null,
			'normal'
		);

		add_meta_box(
			'fss-message-from',
			'From',
			function ( WP_Post $post ) {
				$rows = array(
					'Name'           => get_post_meta( $post->ID, '_fss_name', true ),
					'E-mail'         => get_post_meta( $post->ID, '_fss_email', true ),
					'Form'           => fss_messages_topic( $post->ID ),
					'Received'       => get_the_date( '', $post ) . ', ' . get_the_time( '', $post ),
					'Copy by e-mail' => fss_messages_delivery( $post->ID ),
				);
				foreach ( array_filter( $rows ) as $label => $value ) {
					printf( '<p><strong>%s</strong><br>%s</p>', esc_html( $label ), esc_html( $value ) );
				}
				printf(
					'<p><a class="button button-primary" href="%s">Reply by e-mail</a> <a class="submitdelete" style="margin-left:1em" href="%s">Move to trash</a></p>',
					esc_url( fss_messages_reply_url( $post->ID ) ),
					esc_url( get_delete_post_link( $post->ID ) )
				);
			},
			null,
			'side'
		);
	}
);
