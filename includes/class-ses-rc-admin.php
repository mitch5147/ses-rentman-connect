<?php
/**
 * Admin page: WooCommerce > Rentman Connect.
 * Token status, connection test, sync, and settings (test mode on by default).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Admin {

	const SLUG = 'ses-rentman-connect';

	private SES_RC_API $api;
	private ?SES_RC_Sync $sync;

	public function __construct( SES_RC_API $api, ?SES_RC_Sync $sync = null ) {
		$this->api  = $api;
		$this->sync = $sync;
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_ses_rc_test_connection', array( $this, 'handle_test' ) );
		add_action( 'admin_post_ses_rc_sync_now', array( $this, 'handle_sync' ) );
		add_action( 'admin_post_ses_rc_preview', array( $this, 'handle_preview' ) );
		add_action( 'admin_post_ses_rc_save_settings', array( $this, 'handle_settings' ) );
		add_action( 'admin_post_ses_rc_save_token', array( $this, 'handle_token' ) );
		add_action( 'wp_ajax_ses_rc_sync_progress', array( $this, 'ajax_progress' ) );
	}

	/** Progress bar data, polled by the settings page while a sync runs. */
	public function ajax_progress(): void {
		if ( ! current_user_can( $this->capability() ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( 'ses_rc_sync_progress' );
		if ( $this->sync ) {
			$this->sync->drive(); // The open page helps: one short step of work if nothing else is working.
		}
		wp_send_json_success( SES_RC_Sync::progress() );
	}

	private function progress_bar(): void {
		$p = SES_RC_Sync::progress();
		if ( ! in_array( $p['state'], array( 'queued', 'running', 'done' ), true ) ) {
			return;
		}
		?>
		<div id="ses-rc-progress" style="max-width:700px;margin:12px 0 16px;padding:12px 14px;background:#fff;border:1px solid #dcdcde;border-radius:6px;">
			<div style="display:flex;justify-content:space-between;font-weight:600;margin-bottom:6px;">
				<span id="ses-rc-p-label"></span><span id="ses-rc-p-percent"></span>
			</div>
			<div style="height:18px;background:#f0f0f1;border-radius:9px;overflow:hidden;">
				<div id="ses-rc-p-bar" style="height:100%;width:0;background:#0BA14B;transition:width .6s;"></div>
			</div>
			<div id="ses-rc-p-info" style="margin-top:8px;color:#50575e;"></div>
		</div>
		<script>
		(function () {
			var data = <?php echo wp_json_encode( $p ); ?>;
			var url = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
			var nonce = <?php echo wp_json_encode( wp_create_nonce( 'ses_rc_sync_progress' ) ); ?>;
			function t(s) { s = Math.max(0, Math.round(s)); var m = Math.floor(s / 60), h = Math.floor(m / 60); return h ? h + ' h ' + (m % 60) + ' min' : (m ? m + ' min ' + (s % 60) + ' s' : s + ' s'); }
			function show(d) {
				var el = function (id) { return document.getElementById(id); };
				var label = d.state === 'done' ? 'Sync finished' : (d.state === 'queued' ? 'Sync queued, starting soon' : 'Syncing products');
				el('ses-rc-p-label').textContent = label;
				el('ses-rc-p-percent').textContent = d.percent + '%';
				el('ses-rc-p-bar').style.width = d.percent + '%';
				var info = d.done + ' of ' + d.total + ' items';
				info += ' · ' + d.created + ' new, ' + d.updated + ' updated, ' + d.hidden + ' set to draft';
				if (d.errors) { info += ' · ' + d.errors + ' problem(s)'; }
				info += ' · ' + (d.state === 'done' ? 'took ' : 'running for ') + t(d.elapsed);
				if (d.state === 'running') {
					info += d.eta !== null ? ' · about ' + t(d.eta) + ' left' : ' · working out time left';
					if (d.current) { info += '\nNow: ' + d.current; }
					info += '\nKeeping this page open helps the sync along.';
				}
				el('ses-rc-p-info').style.whiteSpace = 'pre-line';
				el('ses-rc-p-info').textContent = info;
			}
			show(data);
			if (data.state === 'done') { return; }
			function poll() {
				var body = new FormData(); body.append('action', 'ses_rc_sync_progress'); body.append('_ajax_nonce', nonce);
				fetch(url, { method: 'POST', body: body, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (r) {
					if (r && r.success) {
						show(r.data);
						if (r.data.state === 'done' || r.data.state === 'failed') { setTimeout(function () { location.reload(); }, 2500); return; }
					}
					setTimeout(poll, 4000);
				}).catch(function () { setTimeout(poll, 8000); });
			}
			setTimeout(poll, 3000);
		})();
		</script>
		<?php
	}

	/** WooCommerce adds manage_woocommerce; before it is installed, fall back to admins. */
	private function capability(): string {
		return class_exists( 'WooCommerce' ) ? 'manage_woocommerce' : 'manage_options';
	}

	private function page_url(): string {
		return admin_url( ( class_exists( 'WooCommerce' ) ? 'admin.php' : 'tools.php' ) . '?page=' . self::SLUG );
	}

	public function add_menu(): void {
		$parent = class_exists( 'WooCommerce' ) ? 'woocommerce' : 'tools.php';
		add_submenu_page( $parent, 'Rentman Connect', 'Rentman Connect', $this->capability(), self::SLUG, array( $this, 'render' ) );
	}

	private function form_start( string $action ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action );
	}

	public function render(): void {
		if ( ! current_user_can( $this->capability() ) ) {
			return;
		}

		$key    = 'ses_rc_result_' . get_current_user_id();
		$result = get_transient( $key );
		delete_transient( $key );
		$settings = SES_RC_Settings::all();
		$status   = SES_RC_Sync::status();
		$has_tok  = $this->api->has_token();
		$has_woo  = class_exists( 'WooCommerce' );
		?>
		<div class="wrap">
			<h1>Rentman Connect <span style="font-size:13px;color:#666;">v<?php echo esc_html( SES_RC_VERSION ); ?></span></h1>

			<?php if ( is_array( $result ) ) : ?>
				<div class="notice <?php echo $result['ok'] ? 'notice-success' : 'notice-error'; ?>" style="padding:10px 12px;">
					<?php foreach ( $result['lines'] as $line ) : ?>
						<p style="margin:4px 0;"><?php echo esc_html( $line ); ?></p>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<?php if ( ! $has_woo ) : ?>
				<div class="notice notice-warning"><p>WooCommerce isn't active. Install and activate it before syncing products.</p></div>
			<?php endif; ?>

			<h2>1. Rentman API token</h2>
			<?php $source = SES_RC_Token::source(); ?>
			<?php if ( 'config' === $source ) : ?>
				<p><span style="color:#0BA14B;font-weight:600;">&#10003; Token set in wp-config.php.</span> It takes priority over this page. Remove it from wp-config.php to manage it here instead.</p>
			<?php else : ?>
				<?php if ( 'settings' === $source ) : ?>
					<p><span style="color:#0BA14B;font-weight:600;">&#10003; Token saved.</span> For security it is never shown again. Paste a new one below to replace it.</p>
				<?php else : ?>
					<p><span style="color:#b32d2e;font-weight:600;">&#10007; No token yet.</span> In Rentman, go to Configuration &gt; Integrations &gt; API, create a token with these permissions, then paste it here:
					Equipment (read), Generic (read), Files (read), Requests (read and write), Projects (read), Project equipment (read), Finance documents (read), and Financial prices.</p>
				<?php endif; ?>
				<?php if ( ! SES_RC_Token::crypto_ok() ) : ?>
					<div class="notice notice-error inline"><p>This server's PHP has no sodium encryption, so the token can't be stored here. Add it to wp-config.php instead.</p></div>
				<?php else : ?>
					<?php $this->form_start( 'ses_rc_save_token' ); ?>
						<input type="password" name="ses_rc_token" class="regular-text" autocomplete="new-password" spellcheck="false" placeholder="<?php echo 'settings' === $source ? 'Paste a new token to replace the saved one' : 'Paste your Rentman API token'; ?>" value="">
						<?php submit_button( 'settings' === $source ? 'Replace token' : 'Save token', 'primary', 'save', false ); ?>
						<?php if ( 'settings' === $source ) : ?>
							<?php submit_button( 'Remove token', 'delete', 'remove', false, array( 'onclick' => "return confirm('Remove the Rentman token? The shop stops syncing until a new one is saved.');" ) ); ?>
						<?php endif; ?>
					</form>
				<?php endif; ?>
			<?php endif; ?>

			<h2>2. Test connection</h2>
			<p>Reads from Rentman only. Counts equipment and &ldquo;In webshop&rdquo; items, and lists the field names Rentman sends (so the pricing field can be picked below).</p>
			<?php
			$this->form_start( 'ses_rc_test_connection' );
			submit_button( 'Test connection', 'secondary', 'submit', false, $has_tok ? array() : array( 'disabled' => 'disabled' ) );
			echo '</form>';
			?>

			<h2>3. Product sync</h2>
			<p>Copies every Rentman item with &ldquo;In webshop&rdquo; = Yes into WooCommerce: name, day rate, descriptions, category (the Rentman folder, nested like in Rentman), featured flag, SEO fields and photo. The first sync only runs when you click Sync now; after that it runs every 6 hours. Products with &ldquo;Keep website content&rdquo; ticked keep their name, category, text and photo and only get the price. Items switched off in Rentman are set to Draft, never deleted. Nothing is written to Rentman.</p>
			<?php $this->progress_bar(); ?>
			<?php if ( $status ) : ?>
				<p>
					<strong>Last sync:</strong>
					<?php echo esc_html( ucfirst( (string) ( $status['state'] ?? 'unknown' ) ) ); ?>
					<?php if ( ! empty( $status['started'] ) ) : ?>
						&middot; started <?php echo esc_html( wp_date( 'j M Y g:i a', (int) $status['started'] ) ); ?>
					<?php endif; ?>
					<?php if ( isset( $status['total'] ) ) : ?>
						&middot; <?php echo (int) $status['total']; ?> items, <?php echo (int) ( $status['created'] ?? 0 ); ?> created, <?php echo (int) ( $status['updated'] ?? 0 ); ?> updated, <?php echo (int) ( $status['hidden'] ?? 0 ); ?> set to draft
					<?php endif; ?>
				</p>
				<?php if ( ! empty( $status['errors'] ) ) : ?>
					<details><summary><?php echo count( $status['errors'] ); ?> problem(s)</summary><ul style="list-style:disc;padding-left:20px;">
						<?php foreach ( $status['errors'] as $error ) : ?>
							<li><?php echo esc_html( $error ); ?></li>
						<?php endforeach; ?>
					</ul></details>
				<?php endif; ?>
			<?php endif; ?>
			<?php
			$preview = get_option( SES_RC_Sync::PREVIEW_OPTION );
			$this->form_start( 'ses_rc_preview' );
			submit_button( 'Preview sync', 'secondary', 'submit', false, ( $has_tok && $has_woo ) ? array() : array( 'disabled' => 'disabled' ) );
			echo ' <span class="description">Shows which website product each Rentman item would update, and which would be new. Changes nothing.</span></form>';
			if ( is_array( $preview ) && ! empty( $preview['rows'] ) ) {
				$counts = array_count_values( array_column( $preview['rows'], 'match' ) );
				echo '<p><strong>Preview ' . esc_html( wp_date( 'j M Y g:i a', (int) $preview['time'] ) ) . ':</strong> ';
				echo (int) ( $counts['id'] ?? 0 ) . ' linked, ' . (int) ( $counts['sku'] ?? 0 ) . ' matched by SKU, ' . (int) ( $counts['name'] ?? 0 ) . ' matched by name, ' . (int) ( $counts['new'] ?? 0 ) . ' new, ' . (int) ( $counts['skip'] ?? 0 ) . ' left off.</p>';
				$reasons = array_count_values( array_filter( array_map( static fn( $r ) => $r['reason'] ?? '', $preview['rows'] ) ) );
				foreach ( $reasons as $why => $n ) {
					echo '<p>Left off: ' . (int) $n . ' &times; ' . esc_html( $why ) . '.</p>';
				}
				$checks = array_filter( $preview['rows'], static fn( $r ) => ! empty( $r['check'] ) );
				if ( ! $checks ) {
					echo '<p style="color:#0a7d3b;">&#10003; No hire items named like sale items to check.</p>';
				}
				if ( $checks ) {
					echo '<p style="color:#b26200;"><strong>' . count( $checks ) . ' hire item(s) have &ldquo;sale&rdquo; or &ldquo;Shop |&rdquo; in the name</strong> (marked &ldquo;Check&rdquo; in the list). If any is really for sale, set it to Sale in Rentman or switch off &ldquo;In webshop&rdquo;.</p>';
				}
				$changed = 0;
				foreach ( $preview['rows'] as $row ) {
					if ( ! empty( $row['product_id'] ) && '' !== (string) ( $row['web_price'] ?? '' ) && '' !== (string) ( $row['new_price'] ?? '' ) && abs( (float) $row['web_price'] - (float) $row['new_price'] ) > 0.009 ) {
						++$changed;
					}
				}
				if ( $changed ) {
					echo '<p style="color:#b32d2e;"><strong>' . (int) $changed . ' existing website price(s) would change</strong> (shown in red in the list). Check them before Sync now.</p>';
				} else {
					echo '<p style="color:#0a7d3b;">&#10003; No existing website prices change.</p>';
				}
				$zero = array_filter( $preview['rows'], static fn( $r ) => 'skip' !== $r['match'] && isset( $r['rentman_price'] ) && (float) $r['rentman_price'] <= 0 );
				if ( $zero ) {
					echo '<p style="color:#b26200;"><strong>' . count( $zero ) . ' item(s) have no price ($0) in Rentman</strong>, so they will show &ldquo;Price on request&rdquo; (marked in the list). Add a day rate in Rentman to show a price.</p>';
				} else {
					echo '<p style="color:#0a7d3b;">&#10003; Every item has a price in Rentman.</p>';
				}
				echo '<details><summary>Show list</summary><table class="widefat striped" style="max-width:1200px;"><thead><tr><th>Rentman item</th><th>Code</th><th>Category</th><th>Match</th><th>Website product</th><th>Rentman price (ex GST)</th><th>Website price now</th><th>Website price after sync</th></tr></thead><tbody>';
				foreach ( $preview['rows'] as $row ) {
					echo '<tr><td>' . esc_html( $row['name'] ) . ' (#' . (int) $row['rentman_id'] . ')</td><td>' . esc_html( $row['code'] ) . '</td><td>' . esc_html( (string) ( $row['category'] ?? '' ) ) . '</td><td>' . esc_html( 'new' === $row['match'] ? 'New product' : ( 'skip' === $row['match'] ? 'Left off: ' . ( $row['reason'] ?? '' ) : 'By ' . $row['match'] ) ) . ( ! empty( $row['check'] ) ? ' &ndash; Check: name says sale/Shop' : '' ) . '</td><td>';
					echo $row['product_id'] ? '<a href="' . esc_url( get_edit_post_link( (int) $row['product_id'] ) ) . '">' . esc_html( $row['product_name'] ) . '</a>' : '&ndash;';
					$now   = (string) ( $row['web_price'] ?? '' );
					$after = (string) ( $row['new_price'] ?? '' );
					$diff  = '' !== $now && '' !== $after && abs( (float) $now - (float) $after ) > 0.009;
					echo '</td><td>' . ( isset( $row['rentman_price'] ) ? esc_html( '$' . number_format( (float) $row['rentman_price'], 2 ) ) : '&ndash;' ) . '</td>';
					echo '<td>' . ( '' !== $now ? esc_html( '$' . number_format( (float) $now, 2 ) ) : '&ndash;' ) . '</td>';
					$is_zero = 'skip' !== $row['match'] && isset( $row['rentman_price'] ) && (float) $row['rentman_price'] <= 0;
					if ( $is_zero ) {
						echo '<td style="color:#b26200;font-weight:600;">Price on request ($0 in Rentman)</td></tr>';
					} else {
						echo '<td' . ( $diff ? ' style="color:#b32d2e;font-weight:600;"' : '' ) . '>' . ( '' !== $after ? esc_html( '$' . number_format( (float) $after, 2 ) ) : '&ndash;' ) . '</td></tr>';
					}
				}
				echo '</tbody></table></details>';
			}
			$this->form_start( 'ses_rc_sync_now' );
			$busy = SES_RC_Sync::is_busy();
			submit_button( $busy ? 'Sync running&hellip;' : 'Sync now', 'primary', 'submit', false, ( $has_tok && $has_woo && ! $busy ) ? array() : array( 'disabled' => 'disabled' ) );
			echo ' <span class="description">' . ( $busy ? 'A sync is already running. The button comes back when it has finished.' : 'Runs in the background; the progress bar above shows how far it has got.' ) . '</span></form>';
			?>

			<h2>4. Settings</h2>
			<?php $this->form_start( 'ses_rc_save_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ses_pricing_field">Rentman pricing field</label></th>
						<td>
							<input name="pricing_field" id="ses_pricing_field" type="text" class="regular-text" value="<?php echo esc_attr( $settings['pricing_field'] ); ?>" placeholder="e.g. custom_3">
							<p class="description">The key of the Rentman custom field that says &ldquo;Show price&rdquo; or &ldquo;Price on request&rdquo;. Use Test connection to see the keys. Leave blank to show all prices, and set items one by one on the product screen.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ses_skip_folders">Leave off folders</label></th>
						<td>
							<input name="skip_folders" id="ses_skip_folders" type="text" class="regular-text" value="<?php echo esc_attr( $settings['skip_folders'] ); ?>" placeholder="Shop">
							<p class="description">Rentman folders whose items never go on the website, even with &ldquo;In webshop&rdquo; = Yes (and every folder inside them). Comma separated. &ldquo;Shop&rdquo; holds goods for sale, which stay off until selling is set up. Run Preview sync again after changing this.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">GST</th>
						<td>
							<label><input name="add_gst" type="checkbox" value="1" <?php checked( 1, (int) $settings['add_gst'] ); ?>>
							Rentman prices are ex GST: add 10% GST to website prices</label>
							<p class="description">Website prices then include GST, as Australian consumer prices must. Hire requests send Rentman the ex GST rate. Run Preview sync again after changing this.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ses_notify_email">Request emails to</label></th>
						<td>
							<input name="notify_email" id="ses_notify_email" type="email" class="regular-text" value="<?php echo esc_attr( $settings['notify_email'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ses_accounts_email">Accounts emails to</label></th>
						<td>
							<input name="accounts_email" id="ses_accounts_email" type="email" class="regular-text" value="<?php echo esc_attr( $settings['accounts_email'] ); ?>" placeholder="<?php echo esc_attr( SES_RC_Settings::notify_email() ); ?>">
							<p class="description">Gets the morning list of confirmed bookings with no invoice, and the steps for clearing a deleted customer in Rentman. Leave empty to use the address above.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ses_bank_from">Bank transfer from</label></th>
						<td>
							$ <input name="bank_from" id="ses_bank_from" type="number" min="0" step="1" class="small-text" style="width:7em" value="<?php echo esc_attr( $settings['bank_from'] ); ?>">
							<p class="description">Customers with an account can choose bank transfer when their booking comes to this much or more, with GST. Put 0 to take cards only.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Delivery prices</th>
						<td>
							<p>Local: $ <input name="delivery_local" aria-label="Local delivery, each way" type="number" min="0" step="0.01" style="width:7em" value="<?php echo esc_attr( $settings['delivery_local'] ); ?>"> each way, within <input name="delivery_km" aria-label="Local distance in km" type="number" min="0" step="0.5" style="width:5em" value="<?php echo esc_attr( $settings['delivery_km'] ); ?>"> km of the warehouse</p>
							<p>Sydney CBD: $ <input name="delivery_cbd" aria-label="Sydney CBD delivery, each way" type="number" min="0" step="0.01" style="width:7em" value="<?php echo esc_attr( $settings['delivery_cbd'] ); ?>"> each way, for postcodes <input name="delivery_cbd_codes" aria-label="Sydney CBD postcodes" type="text" style="width:12em" value="<?php echo esc_attr( $settings['delivery_cbd_codes'] ); ?>"></p>
							<p>Only when the gear comes to $ <input name="delivery_max" aria-label="Most gear per day for a delivery price" type="number" min="0" step="1" style="width:7em" value="<?php echo esc_attr( $settings['delivery_max'] ); ?>"> or less for one day, with GST</p>
							<p class="description">Before GST. Customers see both ways together, with GST. Bigger orders, other areas, stairs and lifts say "we'll confirm the price". Put 0 as a price to always say that.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ses_ga_id">Google Analytics</label></th>
						<td>
							<input name="ga_id" id="ses_ga_id" type="text" class="regular-text" value="<?php echo esc_attr( $settings['ga_id'] ); ?>" placeholder="G-XXXXXXXXXX">
							<p class="description"><?php echo '' === SES_RC_Stats::id() ? 'Off: no ID saved.' : ( SES_RC_Stats::counts_here() ? '<strong style="color:#0BA14B;">On:</strong> visits are being counted.' : 'Ready. Nothing is counted on this address. It starts by itself on ' . esc_html( SES_RC_Stats::HOST ) . '.' ); ?> Staff who are signed in aren't counted. To leave out another phone or computer, open <code><?php echo esc_html( home_url( '/?ses-stats=off' ) ); ?></code> on it once.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ses_fb_pixel">Facebook pixel</label></th>
						<td>
							<input name="fb_pixel_id" id="ses_fb_pixel" type="text" class="regular-text" value="<?php echo esc_attr( $settings['fb_pixel_id'] ); ?>" placeholder="123456789012345">
							<p class="description">The long number from Facebook Events Manager. Counts the same steps as above, for Facebook and Instagram ads. Same rules: main address only, never staff, never names or contact details.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ses_clarity">Microsoft Clarity</label></th>
						<td>
							<input name="clarity_id" id="ses_clarity" type="text" class="regular-text" value="<?php echo esc_attr( $settings['clarity_id'] ); ?>" placeholder="abcd1234ef">
							<p class="description">The project ID from clarity.microsoft.com. Records how people scroll and tap, as videos and heatmaps. Never runs on the contact, sign-in, booking or account pages, or for anyone signed in.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Send requests to Rentman</th>
						<td>
							<label><input name="live_requests" type="checkbox" value="1" <?php checked( 1, (int) $settings['live_requests'] ); ?>>
							Live: create a project request in Rentman for each hire request</label>
							<p class="description"><?php echo SES_RC_Settings::live() ? '<strong style="color:#b32d2e;">LIVE: requests go into your real Rentman account.</strong>' : '<strong style="color:#0BA14B;">Test mode:</strong> requests are saved on the order only (see the &ldquo;Rentman request&rdquo; box on each order). Nothing is sent to Rentman.'; ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">Follow Rentman jobs</th>
						<td>
							<label><input name="watch_rentman" type="checkbox" value="1" <?php checked( 1, (int) $settings['watch_rentman'] ); ?>>
							Confirm, update and cancel website bookings from their Rentman job</label>
							<p class="description">When the job reaches a confirmed status, the order is changed to match the job (gear, crew, transport, total + GST) and the customer's card is charged. Changes after that are emailed to you with a link to the order. Needs a token with Projects (read) and Project equipment (read). Checks every 15 minutes, and straight away when Rentman's webhook is set up.</p>
							<?php
							$last = get_option( SES_RC_Watch::LAST_OPTION );
							if ( is_array( $last ) && ! empty( $last['at'] ) ) {
								echo '<p class="description">Last check: ' . esc_html( wp_date( 'j M Y g:ia', (int) $last['at'] ) ) . ', ' . (int) $last['checked'] . ' booking(s).' . ( ! empty( $last['error'] ) ? ' <strong style="color:#b32d2e;">Problem: ' . esc_html( $last['error'] ) . '</strong>' : '' ) . '</p>';
							}
							?>
						</td>
					</tr>
					<tr>
						<th scope="row">Rentman statuses</th>
						<td>
							<p><label>Confirmed: <input name="confirm_statuses" type="text" class="regular-text" value="<?php echo esc_attr( $settings['confirm_statuses'] ); ?>"></label></p>
							<p><label>Past confirmed: <input name="later_statuses" type="text" class="regular-text" value="<?php echo esc_attr( $settings['later_statuses'] ); ?>"></label></p>
							<p><label>Cancelled: <input name="cancel_statuses" type="text" class="regular-text" value="<?php echo esc_attr( $settings['cancel_statuses'] ); ?>"></label></p>
							<p class="description">Status names exactly as in Rentman, comma separated. Any other status (Inquiry, Draft, Pending&hellip;) does nothing. A job that reaches &ldquo;past confirmed&rdquo; without being confirmed is emailed to you and not charged.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ses_job_url">Staff bookings page</label></th>
						<td>
							<p>Staff open: <a href="<?php echo esc_url( SES_RC_Staff::url() ); ?>"><?php echo esc_html( SES_RC_Staff::url() ); ?></a></p>
							<input name="job_url" id="ses_job_url" type="text" class="large-text" value="<?php echo esc_attr( (string) get_option( SES_RC_Staff::JOB_URL, '' ) ); ?>" placeholder="Open any job in Rentman and paste its web address">
							<p class="description">Used for the page's Rentman buttons. To add someone: Users &rarr; Add New, role &ldquo;Booking staff&rdquo;. They see this page only, and can send pay links and refunds.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ses_webhook_token">Rentman webhook</label></th>
						<td>
							<p>URL to paste in Rentman (Configuration &rarr; Integrations &rarr; Webhooks): <code><?php echo esc_html( SES_RC_Watch::webhook_url() ); ?></code></p>
							<input name="webhook_token" id="ses_webhook_token" type="password" class="regular-text" value="" autocomplete="off" placeholder="<?php echo '' !== SES_RC_Watch::webhook_token() ? 'Saved (paste a new one to replace)' : 'Paste the token Rentman shows'; ?>">
							<p class="description">Rentman signs every webhook with this token, so the website ignores anything that didn't come from your Rentman. Stored encrypted and never shown.</p>
							<?php
							$hook_last = get_option( SES_RC_Watch::HOOK_LAST );
							if ( is_array( $hook_last ) && ! empty( $hook_last['at'] ) ) {
								$when = esc_html( wp_date( 'j M Y g:i:sa', (int) $hook_last['at'] ) );
								echo $hook_last['ok']
									? '<p style="color:#0BA14B;"><strong>&#10004; Last webhook from Rentman: ' . $when . '</strong> (' . esc_html( trim( $hook_last['event'] . ' ' . $hook_last['type'] ) ) . '). Working.</p>'
									: '<p style="color:#b32d2e;"><strong>&#10008; A webhook arrived ' . $when . ' but its signature did not match.</strong> Paste the token from Rentman again and save.</p>';
							} else {
								echo '<p class="description"><strong>No webhook received yet.</strong> To test: change anything small in Rentman (e.g. a project or request note), wait a minute, then reload this page.</p>';
							}
							?>
						</td>
					</tr>
				</table>
				<?php submit_button( 'Save settings' ); ?>
			</form>
			<?php SES_RC_Places::settings_box(); ?>
		</div>
		<?php
	}

	private function finish( array $result ): void {
		set_transient( 'ses_rc_result_' . get_current_user_id(), $result, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( $this->page_url() );
		exit;
	}

	private function guard( string $action ): void {
		if ( ! current_user_can( $this->capability() ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( $action );
	}

	public function handle_test(): void {
		$this->guard( 'ses_rc_test_connection' );

		$start   = microtime( true );
		$records = $this->api->get_all( 'equipment', array( 'id', 'name', 'in_shop', 'in_archive', 'price' ) );

		if ( is_wp_error( $records ) ) {
			$this->finish(
				array(
					'ok'    => false,
					'lines' => array(
						'Connection failed.',
						'ses_rc_http_401' === $records->get_error_code() ? 'Rentman did not accept this token. Check it was copied in full, or make a new one.' : ( 'ses_rc_http_403' === $records->get_error_code() ? 'The token has no access to Equipment. Make a new token with Equipment (read) ticked.' : $records->get_error_message() ),
					),
				)
			);
		}

		$archived = count( array_filter( $records, static fn( $r ) => ! empty( $r['in_shop'] ) && ! empty( $r['in_archive'] ) ) );
		$in_shop  = array_values( array_filter( $records, array( 'SES_RC_Sync', 'is_shop_item' ) ) );
		$sample  = array_slice( array_map( static fn( $r ) => (string) ( $r['name'] ?? '' ), $in_shop ), 0, 5 );

		$lines = array(
			'Connected to Rentman.',
			sprintf( 'Equipment items in Rentman: %d', count( $records ) ),
			sprintf( 'Items with "In webshop" = Yes: %d (plus %d archived in Rentman, which are left off the website)', count( $in_shop ), $archived ),
		);
		if ( $records && ! array_key_exists( 'in_shop', $records[0] ) ) {
			$lines[] = 'Note: Rentman did not return the "in_shop" field. Please send this message to Claude so the field name can be checked.';
		}
		if ( $sample ) {
			$lines[] = 'First few webshop items: ' . implode( ', ', $sample );
		}
		if ( $records && ! array_key_exists( 'price', $records[0] ) ) {
			$lines[] = 'Prices: NOT sent. Regenerate the Rentman token with the "v1fields:financial_prices" scope, or website prices will not update.';
		} elseif ( $records ) {
			$lines[] = 'Prices: OK.';
		}

		// Field names on one full webshop item, to confirm what the sync reads.
		if ( $in_shop ) {
			$full = $this->api->get_one( '/equipment/' . (int) $in_shop[0]['id'] );
			if ( ! is_wp_error( $full ) && $full ) {
				$lines[] = 'Fields Rentman sends: ' . implode( ', ', array_keys( $full ) );
				if ( empty( $full['custom'] ) ) {
					$lines[] = 'Custom fields: none on this item. To choose "show price" or "price on request" from Rentman, add a custom field for it in Rentman; until then set it per product on the website.';
				}
				if ( is_array( $full['custom'] ?? null ) && $full['custom'] ) {
					$custom = array();
					foreach ( $full['custom'] as $k => $v ) {
						$custom[] = $k . ' = ' . ( is_scalar( $v ) ? (string) $v : wp_json_encode( $v ) );
					}
					$lines[] = 'Custom fields on "' . ( $full['name'] ?? '' ) . '": ' . implode( '; ', $custom );
				}
			}
		}

		// Which Rentman permissions (scopes) this token has, in plain words.
		$lines[] = 'Access check:';
		$lines[] = '  Equipment (read): OK';
		$lines[] = '  Financial prices: ' . ( ( $records && array_key_exists( 'price', $records[0] ) ) ? 'OK' : 'MISSING: prices will not update' );
		$checks = array(
			'Generic (read), for categories'  => '/folders?limit=1&fields=id',
			'Files (read), for photos'        => '/files?limit=1&fields=id',
			'Requests (read)'                 => '/projectrequests?limit=1&fields=id',
			'Projects (read), for following Rentman jobs'          => '/statuses?limit=1&fields=id',
			'Project equipment (read), for following Rentman jobs' => '/projectequipment?limit=1&fields=id',
			'Finance documents (read), for invoice numbers on the staff page' => '/invoices?limit=1&fields=id',
		);
		$missing = array();
		foreach ( $checks as $label => $path ) {
			$res = $this->api->get( $path );
			if ( is_wp_error( $res ) && in_array( $res->get_error_code(), array( 'ses_rc_http_401', 'ses_rc_http_403' ), true ) ) {
				$lines[]   = '  ' . $label . ': MISSING';
				$missing[] = $label;
			} elseif ( is_wp_error( $res ) ) {
				$lines[] = '  ' . $label . ': could not check (' . $res->get_error_message() . ')';
			} else {
				$lines[] = '  ' . $label . ': OK';
			}
		}
		$lines[] = '  Requests (write): can\'t be checked without sending a request. Make sure it is ticked on the token.';
		if ( $missing ) {
			$lines[] = 'Fix: in Rentman, make a new token with the missing permissions ticked, then paste it in section 1.';
		}

		$lines[] = sprintf( 'Took %.1f seconds.', microtime( true ) - $start );
		$this->finish(
			array(
				'ok'    => true,
				'lines' => $lines,
			)
		);
	}

	public function handle_sync(): void {
		$this->guard( 'ses_rc_sync_now' );
		$busy = SES_RC_Sync::is_busy();
		$ok   = ! $busy && $this->sync && $this->sync->queue_now();
		$this->finish(
			array(
				'ok'    => $ok,
				'lines' => array( $ok ? 'Sync queued. It runs in the background; the progress bar shows how far it has got.' : ( $busy ? 'A sync is already running, so no second one was started.' : 'Could not queue the sync. Is WooCommerce active?' ) ),
			)
		);
	}

	public function handle_preview(): void {
		$this->guard( 'ses_rc_preview' );
		$rows = $this->sync ? $this->sync->preview() : new WP_Error( 'ses_rc_no_woo', 'WooCommerce is not active.' );
		if ( is_wp_error( $rows ) ) {
			$this->finish(
				array(
					'ok'    => false,
					'lines' => array( 'Preview failed: ' . $rows->get_error_message() ),
				)
			);
		}
		$this->finish(
			array(
				'ok'    => true,
				'lines' => array( sprintf( 'Preview ready: %d webshop items checked. Nothing was changed. See the list under Product sync.', count( $rows ) ) ),
			)
		);
	}

	public function handle_token(): void {
		$this->guard( 'ses_rc_save_token' );
		if ( SES_RC_Token::from_constant() ) {
			$this->finish( array( 'ok' => false, 'lines' => array( 'The token is set in wp-config.php, so this page cannot change it.' ) ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification -- checked in guard().
		if ( isset( $_POST['remove'] ) ) {
			SES_RC_Token::remove();
			$this->finish( array( 'ok' => true, 'lines' => array( 'Token removed. Nothing will sync until a new token is saved.' ) ) );
		}
		$token = isset( $_POST['ses_rc_token'] ) ? preg_replace( '/\s+/', '', (string) wp_unslash( $_POST['ses_rc_token'] ) ) : '';
		// phpcs:enable
		if ( '' === $token ) {
			$this->finish( array( 'ok' => false, 'lines' => array( 'Paste the token first.' ) ) );
		}
		$ok = SES_RC_Token::save( $token );
		$this->finish(
			array(
				'ok'    => $ok,
				'lines' => array( $ok ? 'Token saved. Now click Test connection.' : 'The token could not be saved.' ),
			)
		);
	}

	public function handle_settings(): void {
		$this->guard( 'ses_rc_save_settings' );
		// phpcs:ignore WordPress.Security.NonceVerification -- checked in guard().
		SES_RC_Settings::save( wp_unslash( $_POST ) );
		$this->finish(
			array(
				'ok'    => true,
				'lines' => array( 'Settings saved.' . ( SES_RC_Settings::live() ? ' Requests will now be sent to Rentman.' : ' Test mode: nothing is sent to Rentman.' ) ),
			)
		);
	}
}
