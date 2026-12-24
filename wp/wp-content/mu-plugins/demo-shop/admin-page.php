<?php
/** The page "Demo shop" in wp-admin. */

defined( 'ABSPATH' ) || exit;

$fss_status = fss_demo_status();
$fss_busy   = '' !== $fss_status['action'];
$fss_own    = (int) wp_count_posts( 'product' )->publish + (int) wp_count_posts( 'post' )->publish;
?>
<div class="wrap" id="demo-shop">
	<h1>Demo shop</h1>
	<p style="max-width: 46em">
		Fills the shop with made-up products, reviews, questions, articles, customers and a year of orders, to show it
		the way it looks in full swing. Nobody gets an e-mail about it, and everything can be taken out again with one
		button. What was in the shop before stays.
	</p>

	<div class="card" style="max-width: 46em">
		<?php if ( $fss_busy ) : ?>
			<h2><?php echo 'fill' === $fss_status['action'] ? 'The shop is not full yet' : 'Not everything is removed yet'; ?></h2>
			<p>The work stopped at <?php echo (int) $fss_status['percent']; ?>&nbsp;%. It goes on where it left off.</p>
			<p>
				<button class="button button-primary" data-action="<?php echo esc_attr( $fss_status['action'] ); ?>">Continue</button>
				<?php if ( 'fill' === $fss_status['action'] ) : ?>
					<button class="button" data-action="remove">Remove the demo content</button>
				<?php endif; ?>
			</p>
		<?php elseif ( $fss_status['filled'] ) : ?>
			<h2>The shop is full</h2>
			<ul class="ul-disc">
				<?php foreach ( $fss_status['counts'] as $fss_name => $fss_count ) : ?>
					<li><?php echo esc_html( number_format_i18n( $fss_count ) . ' ' . $fss_name ); ?></li>
				<?php endforeach; ?>
			</ul>
			<p>The storefront keeps its pages for up to an hour. A new deployment of it shows everything at once.</p>
			<h3>An account to show</h3>
			<p>
				<strong>Anna Nowak</strong> has orders, addresses and favourites. Give the account a password to sign in
				to the shop with it. The password is shown only now, and a new one replaces it.
			</p>
			<p>
				<button class="button" data-customer>Set a new password</button>
				<code data-password hidden></code>
			</p>
			<h3>Clean up</h3>
			<p>Changes made to demo products and articles go with them. What was hidden before comes back.</p>
			<p><button class="button button-link-delete" data-action="remove">Remove the demo content</button></p>
		<?php else : ?>
			<h2>Fill the shop</h2>
			<p>This takes a few minutes. Keep the page open; if it closes, the work goes on where it left off.</p>
			<?php if ( $fss_own ) : ?>
				<p>
					<label>
						<input type="checkbox" data-hide checked />
						Hide the <?php echo esc_html( number_format_i18n( $fss_own ) ); ?> products and articles that are here now, so that only the demo shop shows. They come back when it is removed.
					</label>
				</p>
			<?php endif; ?>
			<p><button class="button button-primary" data-action="fill">Fill the shop</button></p>
		<?php endif; ?>

		<div data-progress hidden>
			<p><progress max="100" value="0" style="width: 100%; height: 1.5em"></progress></p>
			<p data-step aria-live="polite">Starting…</p>
		</div>
		<div class="notice notice-error inline" data-error hidden><p></p></div>
	</div>

	<?php foreach ( $fss_status['notes'] as $fss_note ) : ?>
		<div class="notice notice-info inline" style="max-width: 46em"><p><?php echo esc_html( $fss_note ); ?></p></div>
	<?php endforeach; ?>
</div>
<script>
	( () => {
		const page = document.getElementById( 'demo-shop' );
		const find = ( name ) => page.querySelector( `[data-${ name }]` );
		const buttons = page.querySelectorAll( 'button' );
		const pause = ( seconds ) => new Promise( ( done ) => setTimeout( done, seconds * 1000 ) );

		const call = async ( route, body = {} ) => {
			const response = await fetch( <?php echo wp_json_encode( rest_url( 'wc-demo/v1/' ) ); ?> + route, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': <?php echo wp_json_encode( wp_create_nonce( 'wp_rest' ) ); ?> },
				body: JSON.stringify( body ),
			} );
			const answer = await response.json().catch( () => null );
			if ( ! response.ok || ! answer ) {
				throw new Error( answer?.message ?? `The server answered with an error (${ response.status }).` );
			}
			return answer;
		};
		const fail = ( error ) => {
			find( 'error' ).hidden = false;
			find( 'error' ).querySelector( 'p' ).textContent = error.message;
			buttons.forEach( ( button ) => ( button.disabled = false ) );
		};

		const work = async ( action ) => {
			const options = { hide: find( 'hide' )?.checked ?? false };
			buttons.forEach( ( button ) => ( button.disabled = true ) );
			find( 'error' ).hidden = true;
			find( 'progress' ).hidden = false;

			// Every call works for some seconds and tells how far it got.
			for ( let failures = 0; ; ) {
				let status;
				try {
					status = await call( action, options );
					failures = 0;
				} catch ( error ) {
					if ( ++failures === 3 ) {
						return fail( error );
					}
					await pause( 4 );
					continue;
				}
				if ( ! status.action ) {
					return location.reload();
				}
				page.querySelector( 'progress' ).value = status.percent;
				find( 'step' ).textContent = `${ status.percent } % · ${ status.step }`;
				if ( status.waiting ) {
					await pause( 5 );
				}
			}
		};

		page.querySelectorAll( '[data-action]' ).forEach( ( button ) => {
			button.addEventListener( 'click', () => {
				const { action } = button.dataset;
				if ( action === 'fill' || confirm( 'Remove all demo products, articles, customers and orders?' ) ) {
					work( action );
				}
			} );
		} );
		find( 'customer' )?.addEventListener( 'click', async () => {
			try {
				const { login, password } = await call( 'customer' );
				find( 'password' ).textContent = `${ login }  ${ password }`;
				find( 'password' ).hidden = false;
			} catch ( error ) {
				fail( error );
			}
		} );
	} )();
</script>
