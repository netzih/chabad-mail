<?php
/**
 * Settings → Chabad Mail: everything a Chabad house sets once.
 *  - a checklist of what the site needs (CiviCRM, permalinks, files folder, cron, Google key, Gmail accounts)
 *  - the Google sign-in key (Client ID + secret; the secret is stored encrypted) and the return address to give Google
 *  - the optional shared team sign-in for /mail (WordPress admins can always sign in with their own WordPress login)
 *  - where unsubscribe alerts go
 *  - outgoing mail: SMTP2GO or Amazon SES (fills in CiviCRM's Outbound Email), and the delivery-status address for each
   (SMTP2GO webhook /m/h/<key>, Amazon SES via SNS /m/s/<key> — ses.php)
 *  - the ChatGPT plugin address (gpt.php): make one (shown once) or turn it off
 */
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'admin_menu', function () {
	add_options_page( 'Chabad Mail', 'Chabad Mail', 'manage_options', 'cbm-setup', 'cbm_setup_page' );
	add_submenu_page( '', 'Chabad Mail', 'Chabad Mail', 'manage_options', 'cbm-google', function () { // Google's return address lands here (handled in gmail.php)
		echo '<div class="wrap"><p>Connecting… If nothing happens, <a href="' . esc_url( home_url( '/mail#accounts' ) ) . '">open Chabad Mail</a>.</p></div>';
	} );
} );

add_action( 'admin_post_cbm_setup_save', function () {
	if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
	check_admin_referer( 'cbm_setup' );
	$in = wp_unslash( $_POST );
	$g  = (array) get_option( 'cbm_google', array() );
	$id = trim( sanitize_text_field( $in['g_id'] ?? '' ) );
	$se = trim( (string) ( $in['g_secret'] ?? '' ) );
	if ( '' === $id ) $g = array();
	else { $g['id'] = $id; if ( '' !== $se ) $g['secret'] = cbm_g_enc( $se ); }
	update_option( 'cbm_google', $g, false );

	$u = trim( sanitize_text_field( $in['team_user'] ?? '' ) );
	update_option( 'cbm_user', $u, false );
	if ( ! empty( $in['team_off'] ) || '' === $u ) { delete_option( 'cbm_pass_hash' ); update_option( 'cbm_sessions', array(), false ); }
	elseif ( '' !== (string) ( $in['team_pw'] ?? '' ) ) {
		if ( strlen( (string) $in['team_pw'] ) < 10 ) { wp_safe_redirect( admin_url( 'options-general.php?page=cbm-setup&msg=short' ) ); exit; }
		update_option( 'cbm_pass_hash', wp_hash_password( (string) $in['team_pw'] ), false );
		update_option( 'cbm_sessions', array(), false ); // a new password signs everyone out
	}
	$to = trim( (string) ( $in['unsub_to'] ?? '' ) );
	update_option( 'cbm_unsub_notify_to', '' === $to ? '' : ( is_email( $to ) ? sanitize_email( $to ) : get_option( 'admin_email' ) ), false );
	wp_safe_redirect( admin_url( 'options-general.php?page=cbm-setup&msg=saved' ) );
	exit;
} );

// Outgoing mail service for addresses that are not connected to Gmail: SMTP2GO or Amazon SES (writes CiviCRM's Outbound Email)
function cbm_out_presets() {
	return array(
		'smtp2go' => array( 'name' => 'SMTP2GO', 'port' => 2525, 'server' => function ( $in ) { return 'mail.smtp2go.com'; } ),
		'ses'     => array( 'name' => 'Amazon SES', 'port' => 587, 'server' => function ( $in ) { return 'email-smtp.' . $in['ses_region'] . '.amazonaws.com'; } ),
	);
}
function cbm_out_backend() { try { return cbm_civi() ? (array) \Civi::settings()->get( 'mailing_backend' ) : array(); } catch ( Throwable $e ) { return array(); } }

add_action( 'admin_post_cbm_out_save', function () {
	if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
	check_admin_referer( 'cbm_out' );
	$in   = wp_unslash( $_POST );
	$mode = sanitize_key( $in['out_mode'] ?? 'keep' );
	$back = function ( $m ) { wp_safe_redirect( admin_url( 'options-general.php?page=cbm-setup&msg=' . $m . '#outgoing' ) ); exit; };
	delete_transient( 'cbm_out_name' );
	$P = cbm_out_presets();
	if ( ! isset( $P[ $mode ] ) ) { update_option( 'cbm_out', 'keep', false ); $back( 'outkeep' ); }
	if ( ! cbm_civi() ) $back( 'outnociv' );
	$in['ses_region'] = strtolower( trim( (string) ( $in['ses_region'] ?? '' ) ) );
	if ( 'ses' === $mode && ! preg_match( '/^[a-z]{2}(-[a-z]+)+-\d$/', $in['ses_region'] ) ) $back( 'outregion' );
	$user = trim( (string) ( $in[ $mode . '_user' ] ?? '' ) );
	$pass = (string) ( $in[ $mode . '_pass' ] ?? '' );
	$mb     = cbm_out_backend();
	$server = $P[ $mode ]['server']( $in );
	$same   = ( $mb['smtpServer'] ?? '' ) === $server && ( $mb['smtpUsername'] ?? '' ) === $user && ! empty( $mb['smtpPassword'] );
	if ( '' === $user || ( '' === $pass && ! $same ) ) $back( 'outmissing' );
	$mb = array_merge( $mb, array( 'outBound_option' => 0, 'smtpServer' => $server, 'smtpPort' => $P[ $mode ]['port'], 'smtpAuth' => 1, 'smtpUsername' => $user ) );
	if ( '' !== $pass ) {
		try { $mb['smtpPassword'] = \Civi::container()->has( 'crypto.token' ) ? \Civi::service( 'crypto.token' )->encrypt( $pass, 'CRED' ) : CRM_Utils_Crypt::encrypt( $pass ); }
		catch ( Throwable $e ) { $back( 'outcrypt' ); }
	}
	\Civi::settings()->set( 'mailing_backend', $mb );
	update_option( 'cbm_out', $mode, false );
	$back( 'outsaved' );
} );

// ChatGPT plugin address (gpt.php): make a new secret address, or turn it off
add_action( 'admin_post_cbm_gpt', function () {
	if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
	check_admin_referer( 'cbm_gpt' );
	if ( 'off' === ( $_POST['do'] ?? '' ) ) { delete_option( 'cbm_gpt_key' ); $m = 'gptoff'; }
	else {
		$k = cbm_gpt_new_key();
		update_option( 'cbm_gpt_user', get_current_user_id(), false ); // ChatGPT emails use this person's signature
		set_transient( 'cbm_gpt_show_' . get_current_user_id(), home_url( '/m/a/' . $k ), 10 * MINUTE_IN_SECONDS ); // shown once
		$m = 'gptnew';
	}
	wp_safe_redirect( admin_url( 'options-general.php?page=cbm-setup&msg=' . $m . '#chatgpt' ) );
	exit;
} );

// Own address for the app (apphost.php) and the location lookup (where.php)
add_action( 'admin_post_cbm_apphost', function () {
	if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
	check_admin_referer( 'cbm_apphost' );
	$in   = wp_unslash( $_POST );
	$do   = (string) ( $in['do'] ?? '' );
	$back = function ( $m ) { wp_safe_redirect( admin_url( 'options-general.php?page=cbm-setup&msg=' . $m . ( 0 === strpos( $m, 'geo' ) ? '#location' : '#own-address' ) ) ); exit; };
	if ( 'off' === $do ) { update_option( 'cbm_app_live', '', false ); $back( 'hostoff' ); }
	if ( 'geo' === $do ) { cbm_geo_set( ! empty( $in['geo_on'] ) ); if ( ! empty( $in['geo_on'] ) ) wp_schedule_single_event( time() + 5, 'cbm_geo_first' ); $back( 'geosaved' ); }
	if ( defined( 'CBM_APP_HOST_FIXED' ) ) $host = cbm_app_host();
	else {
		$typed = trim( (string) ( $in['app_host'] ?? '' ) );
		$host  = cbm_host_clean( $typed );
		if ( '' !== $typed && '' === $host ) $back( 'hostbad' );
		if ( $host !== (string) get_option( 'cbm_app_host', '' ) ) { update_option( 'cbm_app_host', $host, false ); update_option( 'cbm_app_live', '', false ); } // a new address must be checked again
		if ( 'on' !== $do || '' === $host ) $back( '' === $host ? 'hostcleared' : 'hostsaved' );
	}
	if ( '' === $host ) $back( 'hostbad' );
	// switching on: the browser's signed answer from the address, or the server's own check
	$t  = (int) ( $in['chk_t'] ?? 0 );
	$ok = $t && abs( time() - $t ) < 15 * MINUTE_IN_SECONDS && hash_equals( cbm_hostcheck_sig( $host, $t ), (string) ( $in['chk_sig'] ?? '' ) );
	if ( ! $ok ) { $r = cbm_hostcheck_server( $host ); $ok = true === $r; if ( ! $ok ) set_transient( 'cbm_hostfail_' . get_current_user_id(), (string) $r, 10 * MINUTE_IN_SECONDS ); }
	if ( ! $ok ) $back( 'hostfail' );
	update_option( 'cbm_app_live', '1', false );
	$back( 'hoston' );
} );

/** Settings → Chabad Mail: Own address + Location sections. */
function cbm_setup_apphost_section() {
	$host  = cbm_app_host();
	$live  = cbm_app_live();
	$fixed = defined( 'CBM_APP_HOST_FIXED' );
	$home  = preg_replace( '/^www\./', '', (string) parse_url( home_url(), PHP_URL_HOST ) );
	$old   = preg_replace( '#^https?://#', '', home_url( '/mail' ) );
	$msg   = sanitize_key( $_GET['msg'] ?? '' );
	$fail  = get_transient( 'cbm_hostfail_' . get_current_user_id() );
	$notes = array( 'hostbad' => array( 'error', 'That isn’t an address Chabad Mail can use. Type something like mail.' . $home . ' (not the website’s own address).' ),
		'hostsaved' => array( 'success', 'Address saved. Now press Check, and then Use this address.' ), 'hostcleared' => array( 'success', 'The own address is removed. Chabad Mail is at ' . $old . '.' ),
		'hoston' => array( 'success', 'Chabad Mail now opens at https://' . $host . '. ' . $old . ' and wp-admin → Mail send everyone there, still signed in.' ),
		'hostoff' => array( 'success', 'Chabad Mail is back at ' . $old . '.' ),
		'hostfail' => array( 'error', 'Not switched on: https://' . $host . ' did not answer as this site' . ( $fail ? ' (' . $fail . ')' : '' ) . '. Check the steps above, then press Check again.' ) );
	if ( 'hostfail' === $msg ) delete_transient( 'cbm_hostfail_' . get_current_user_id() );
	?>
	<h2 id="own-address">Own address for the app (optional)</h2>
	<?php if ( isset( $notes[ $msg ] ) ) echo '<div class="notice notice-' . $notes[ $msg ][0] . ' inline"><p>' . esc_html( $notes[ $msg ][1] ) . '</p></div>'; ?>
	<p>Chabad Mail can have its own address, like <strong>mail.<?php echo esc_html( $home ); ?></strong>, instead of <?php echo esc_html( $old ); ?>. The phone app, notifications and the tracking links of new emails then use it. Links in emails you already sent keep working.</p>
	<?php if ( $live ) : ?>
		<p><strong style="color:#1e7a3c">✓ On.</strong> Chabad Mail is at <a href="<?php echo esc_url( 'https://' . $host . '/' ); ?>" target="_blank" rel="noopener">https://<?php echo esc_html( $host ); ?></a>. <?php echo esc_html( $old ); ?> sends people there, still signed in. If the phone app was installed from the old address, install it again from the new one.</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'cbm_apphost' ); ?><input type="hidden" name="action" value="cbm_apphost"><input type="hidden" name="do" value="off">
		<?php submit_button( 'Switch back to ' . $old, 'secondary', 'submit', false ); ?></form>
	<?php else : ?>
		<ol>
			<li><strong>Make the address in your hosting panel</strong> and point it to the <strong>same folder</strong> as this website:<br><code><?php echo esc_html( untrailingslashit( ABSPATH ) ); ?></code><br>
				<span style="color:#6b5f62">Plesk: Websites &amp; Domains → Add Subdomain → Document root = that folder. cPanel: Domains → Create A New Domain → Document root = that folder. Other hosts: ask support to “add mail.<?php echo esc_html( $home ); ?> as an alias of the WordPress site”.</span></li>
			<li><strong>Turn on HTTPS</strong> for it (a free Let’s Encrypt certificate, usually one click in the panel). If your domain’s DNS is managed elsewhere (Cloudflare, your registrar), add a record for <code>mail</code> there too, the same as your website’s.</li>
			<li><strong>Type the address below, press Check</strong>, then <strong>Use this address</strong>. A new address can take up to an hour to start working.</li>
		</ol>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="cbm-host-form"><?php wp_nonce_field( 'cbm_apphost' ); ?><input type="hidden" name="action" value="cbm_apphost">
		<input type="hidden" name="chk_t" value=""><input type="hidden" name="chk_sig" value="">
		<p><label for="app_host"><strong>Address</strong></label><br>
		<input type="text" id="app_host" name="app_host" class="regular-text code" value="<?php echo esc_attr( $host ); ?>" placeholder="mail.<?php echo esc_attr( $home ); ?>" autocomplete="off" spellcheck="false"<?php echo $fixed ? ' readonly' : ''; ?>>
		<button type="button" class="button" id="cbm-host-check">Check</button> <span id="cbm-host-res" style="margin-left:6px"></span></p>
		<p><button type="submit" class="button button-primary" name="do" value="on" id="cbm-host-on" disabled>Use this address</button> <?php if ( ! $fixed ) : ?><button type="submit" class="button" name="do" value="save">Save without switching on</button><?php endif; ?></p>
		</form>
		<script>(function () {
			var f = document.getElementById('cbm-host-form'), inp = f.app_host, res = document.getElementById('cbm-host-res'), on = document.getElementById('cbm-host-on');
			var clean = function (v) { return String(v || '').trim().toLowerCase().replace(/^[a-z]+:\/\//, '').replace(/[\/?#].*$/, '').replace(/:\d+$/, ''); };
			var say = function (c, t) { res.style.color = c; res.textContent = t; };
			inp.addEventListener('input', function () { on.disabled = true; f.chk_t.value = f.chk_sig.value = ''; res.textContent = ''; });
			document.getElementById('cbm-host-check').addEventListener('click', function () {
				var h = clean(inp.value); if (!h) { say('#b3261e', 'Type the address first.'); return; }
				inp.value = h; say('#6b5f62', 'Checking https://' + h + ' …');
				fetch('https://' + h + '/wp-json/cbmail/v1/hostcheck?_=' + Date.now(), { credentials: 'omit', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
					if (!d || d.app !== 'chabad-mail' || !d.sig) throw new Error('it answered, but not as Chabad Mail');
					if (d.host !== h) throw new Error('it answered as ' + d.host);
					f.chk_t.value = d.t; f.chk_sig.value = d.sig; on.disabled = false;
					say('#1e7a3c', '✓ Works: https://' + h + ' reaches this site. Press “Use this address”.');
				}).catch(function (e) {
					on.disabled = false; // the server tries once more when the button is pressed
					say('#b3261e', '✗ https://' + h + ' could not be reached from this browser (' + e.message + '). Check the steps above; a new address can take up to an hour. You can still press “Use this address”: the server checks once more.');
				});
			});
		})();</script>
	<?php endif; ?>

	<h2 id="location">Location of opens and clicks</h2>
	<?php if ( 'geosaved' === $msg ) echo '<div class="notice notice-success inline"><p>Saved.</p></div>'; ?>
	<p>Each open and click shows the city, internet provider and device it came from when the address belongs to the reader. A click always does. Opens in Gmail, Yahoo and Apple Mail show only the mail company’s server, so for those the person’s last known place is shown instead. The lookup runs on your own server with two free databases from <a href="https://db-ip.com" target="_blank" rel="noopener">DB-IP</a> (about 135 MB, refreshed monthly). Nothing about your readers is sent anywhere.</p>
	<?php if ( cbm_geo_on() ) echo '<p>' . ( is_file( cbm_geo_file() ) ? '<strong style="color:#1e7a3c">✓ Ready.</strong> City database from ' . esc_html( wp_date( 'F Y', filemtime( cbm_geo_file() ) ) ) . ( cbm_asn_source() ? ', provider lookup ready.' : ', provider database not downloaded yet.' ) : '<strong>Downloading…</strong> The databases download in the background within a few minutes (this needs WP-Cron). Until then only the country is shown.' ) . '</p>'; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'cbm_apphost' ); ?><input type="hidden" name="action" value="cbm_apphost"><input type="hidden" name="do" value="geo">
	<p><label><input type="checkbox" name="geo_on" value="1"<?php checked( cbm_geo_on() ); ?>> Show the location of opens and clicks</label> &nbsp; <?php submit_button( 'Save', 'secondary', 'submit', false ); ?></p></form>
	<?php
}

function cbm_setup_checks() {
	$c = array();
	$c[] = array( function_exists( 'civicrm_initialize' ) || class_exists( 'CRM_Core_Config' ) || is_plugin_active_safe( 'civicrm/civicrm.php' ), 'CiviCRM is installed on this WordPress site', 'Chabad Mail reads and writes your contacts in CiviCRM. Install CiviCRM for WordPress first.' );
	$c[] = array( '' !== (string) get_option( 'permalink_structure' ), 'Pretty permalinks are on', 'Settings → Permalinks: choose anything except “Plain”, so yoursite/mail and the tracking links work.' );
	$c[] = array( function_exists( 'openssl_encrypt' ), 'PHP has OpenSSL', 'Needed to keep the Gmail keys encrypted. Ask your host to enable the PHP openssl extension.' );
	$c[] = array( is_dir( CBM_FILES ) && is_writable( CBM_FILES ), 'The private files folder is ready (' . esc_html( CBM_FILES ) . ')', 'Deactivate and activate the plugin, or create this folder and let the web server write to it.' );
	$cron = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
	$c[] = array( (bool) wp_next_scheduled( 'cbm_sched_tick' ), 'The 5-minute timer runs (scheduled emails, snooze, reminders)' . ( $cron ? ' — WP-Cron is turned off here, so make sure a server cron job runs it' : '' ), 'Deactivate and activate the plugin. For reliable timing, have a server cron job run WordPress cron every 5 minutes.' );
	list( $cid ) = cbm_g_client();
	$c[] = array( '' !== $cid, 'A Google sign-in key is set', 'Fill in the Google sign-in key below (SETUP.md shows how to make one).' );
	$n = count( array_filter( cbm_g_accounts(), function ( $a ) { return empty( $a['error'] ); } ) );
	$c[] = array( $n > 0, $n ? $n . ' Gmail account' . ( $n > 1 ? 's' : '' ) . ' connected' : 'Gmail accounts connected', 'Open Chabad Mail → Accounts → Connect Gmail, once for each address (rabbi@, info@ …).' );
	return $c;
}
function is_plugin_active_safe( $p ) { return in_array( $p, (array) get_option( 'active_plugins', array() ), true ); }

function cbm_setup_page() {
	if ( ! current_user_can( 'manage_options' ) ) return;
	$g    = (array) get_option( 'cbm_google', array() );
	$hook = home_url( '/m/h/' . get_option( 'cbm_hook_key', '' ) );
	$msg  = sanitize_key( $_GET['msg'] ?? '' );
	?>
	<div class="wrap" style="max-width:860px">
	<h1>Chabad Mail</h1>
	<?php if ( 'saved' === $msg ) echo '<div class="notice notice-success"><p>Saved.</p></div>'; ?>
	<?php if ( 'short' === $msg ) echo '<div class="notice notice-error"><p>The team password needs at least 10 characters. Nothing was changed.</p></div>'; ?>
	<?php $outmsg = array( 'outsaved' => array( 'success', 'Outgoing mail saved in CiviCRM. Send yourself a test from Chabad Mail (Compose → Send test).' ), 'outkeep' => array( 'success', 'Chabad Mail keeps using CiviCRM’s own Outbound Email settings.' ),
		'outmissing' => array( 'error', 'Enter the username and password. Nothing was changed.' ), 'outregion' => array( 'error', 'Enter the Amazon SES region, for example us-east-1. Nothing was changed.' ),
		'outnociv' => array( 'error', 'CiviCRM is not available, so nothing was changed.' ), 'outcrypt' => array( 'error', 'CiviCRM could not encrypt the password. Nothing was changed.' ) );
	if ( isset( $outmsg[ $msg ] ) ) echo '<div class="notice notice-' . $outmsg[ $msg ][0] . '"><p>' . esc_html( $outmsg[ $msg ][1] ) . '</p></div>'; ?>
	<p><a class="button button-primary" href="<?php echo esc_url( home_url( '/mail' ) ); ?>">Open Chabad Mail</a><?php if ( cbm_app_live() ) echo ' <span style="color:#6b5f62">(at ' . esc_html( cbm_app_host() ) . ')</span>'; ?> &nbsp; <a class="button" href="<?php echo esc_url( home_url( '/mail#accounts' ) ); ?>">Connect Gmail accounts</a></p>

	<h2>Checklist</h2>
	<table class="widefat striped" style="max-width:860px"><tbody>
	<?php foreach ( cbm_setup_checks() as $x ) : ?>
		<tr><td style="width:28px;font-size:18px"><?php echo $x[0] ? '<span style="color:#1e7a3c">✓</span>' : '<span style="color:#b3261e">✗</span>'; ?></td>
		<td><strong><?php echo esc_html( $x[1] ); ?></strong><?php if ( ! $x[0] ) echo '<br><span style="color:#6b5f62">' . esc_html( $x[2] ) . '</span>'; ?></td></tr>
	<?php endforeach; ?>
	</tbody></table>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
	<?php wp_nonce_field( 'cbm_setup' ); ?><input type="hidden" name="action" value="cbm_setup_save">

	<h2>Google sign-in key</h2>
	<p>Lets Chabad Mail open your Gmail inboxes. You make it once in Google Cloud for your own Google Workspace (SETUP.md, step 4).</p>
	<table class="form-table" role="presentation">
	<tr><th scope="row">Return address</th><td><input type="text" readonly class="large-text code" value="<?php echo esc_attr( admin_url( 'admin.php?page=cbm-google' ) ); ?>" onclick="this.select()"><p class="description">Paste this into Google Cloud → Credentials → your OAuth client → <em>Authorized redirect URIs</em>.</p></td></tr>
	<tr><th scope="row"><label for="g_id">Client ID</label></th><td><input type="text" id="g_id" name="g_id" class="large-text code" value="<?php echo esc_attr( $g['id'] ?? '' ); ?>" placeholder="1234567890-abc.apps.googleusercontent.com"></td></tr>
	<tr><th scope="row"><label for="g_secret">Client secret</label></th><td><input type="password" id="g_secret" name="g_secret" class="regular-text code" value="" placeholder="<?php echo ! empty( $g['secret'] ) ? 'Saved (leave empty to keep it)' : 'GOCSPX-…'; ?>" autocomplete="off"><p class="description">Stored encrypted.</p></td></tr>
	</table>

	<h2>Signing in at <?php echo esc_html( preg_replace( '#^https?://|/$#', '', cbm_app_url() ) ); ?></h2>
	<p>Anyone who is an administrator on this WordPress site signs in with their <strong>normal WordPress username and password</strong>. You don’t need anything else.</p>
	<p>Optional: a shared team login for staff who don’t have a WordPress account. They can read and send from every connected inbox.</p>
	<table class="form-table" role="presentation">
	<tr><th scope="row"><label for="team_user">Team username</label></th><td><input type="text" id="team_user" name="team_user" class="regular-text" value="<?php echo esc_attr( get_option( 'cbm_user', '' ) ); ?>" autocomplete="off"></td></tr>
	<tr><th scope="row"><label for="team_pw">Team password</label></th><td><input type="password" id="team_pw" name="team_pw" class="regular-text" value="" placeholder="<?php echo get_option( 'cbm_pass_hash' ) ? 'Set (leave empty to keep it)' : 'At least 10 characters'; ?>" autocomplete="new-password">
		<?php if ( get_option( 'cbm_pass_hash' ) ) : ?><p><label><input type="checkbox" name="team_off" value="1"> Turn off the team login (signs out everyone using it)</label></p><?php endif; ?></td></tr>
	</table>

	<h2>Alerts</h2>
	<table class="form-table" role="presentation">
	<tr><th scope="row"><label for="unsub_to">When someone unsubscribes, email</label></th><td><input type="email" id="unsub_to" name="unsub_to" class="regular-text" value="<?php echo esc_attr( get_option( 'cbm_unsub_notify_to', get_option( 'admin_email' ) ) ); ?>"><p class="description">Leave empty for no alert.</p></td></tr>
	</table>
	<?php submit_button( 'Save' ); ?>
	</form>

	<?php cbm_setup_apphost_section(); ?>

	<h2 id="outgoing">Outgoing mail</h2>
	<?php
	$mb   = cbm_out_backend();
	$mode = (string) get_option( 'cbm_out', 'keep' );
	$host = (string) ( $mb['smtpServer'] ?? '' );
	if ( 'keep' === $mode ) $mode = false !== strpos( $host, 'amazonaws.com' ) ? 'ses' : ( false !== strpos( $host, 'smtp2go' ) ? 'smtp2go' : 'keep' ); // show what CiviCRM already uses
	$region = preg_match( '/email-smtp\.([a-z0-9-]+)\.amazonaws\.com/', $host, $rm ) ? $rm[1] : 'us-east-1';
	$uval = function ( $m ) use ( $mode, $mb ) { return $m === $mode ? (string) ( $mb['smtpUsername'] ?? '' ) : ''; };
	$pset = function ( $m ) use ( $mode, $mb ) { return $m === $mode && ! empty( $mb['smtpPassword'] ) ? 'Saved (leave empty to keep it)' : ''; };
	?>
	<p>Email from addresses that are <strong>not</strong> connected to Gmail goes out through CiviCRM’s outgoing mail. Choose <strong>SMTP2GO</strong> or <strong>Amazon SES</strong> and Chabad Mail fills in CiviCRM’s Outbound Email for you. CiviCRM mass mailings use it too.
	<br><span style="color:#6b5f62">Now: <?php echo esc_html( cbm_out_name() ); ?><?php echo $host ? ' (' . esc_html( $host ) . ')' : ''; ?>.</span></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
	<?php wp_nonce_field( 'cbm_out' ); ?><input type="hidden" name="action" value="cbm_out_save">
	<fieldset style="display:grid;gap:8px;margin:6px 0 4px">
		<label><input type="radio" name="out_mode" value="keep" <?php checked( 'keep', $mode ); ?>> Keep CiviCRM’s own setting (Administer → System Settings → Outbound Email)</label>
		<label><input type="radio" name="out_mode" value="smtp2go" <?php checked( 'smtp2go', $mode ); ?>> <strong>SMTP2GO</strong></label>
		<label><input type="radio" name="out_mode" value="ses" <?php checked( 'ses', $mode ); ?>> <strong>Amazon SES</strong></label>
	</fieldset>
	<div class="cbm-out" data-for="smtp2go"><table class="form-table" role="presentation">
		<tr><th scope="row"><label for="smtp2go_user">SMTP username</label></th><td><input type="text" id="smtp2go_user" name="smtp2go_user" class="regular-text" value="<?php echo esc_attr( $uval( 'smtp2go' ) ); ?>" autocomplete="off"><p class="description">SMTP2GO → Sending → SMTP Users. Server mail.smtp2go.com, port 2525 are filled in for you.</p></td></tr>
		<tr><th scope="row"><label for="smtp2go_pass">SMTP password</label></th><td><input type="password" id="smtp2go_pass" name="smtp2go_pass" class="regular-text" value="" placeholder="<?php echo esc_attr( $pset( 'smtp2go' ) ); ?>" autocomplete="new-password"></td></tr>
	</table></div>
	<div class="cbm-out" data-for="ses"><table class="form-table" role="presentation">
		<tr><th scope="row"><label for="ses_region">Region</label></th><td><input type="text" id="ses_region" name="ses_region" class="regular-text code" value="<?php echo esc_attr( $region ); ?>"><p class="description">Where your SES is set up, e.g. <code>us-east-1</code> (shown at the top right of the AWS console).</p></td></tr>
		<tr><th scope="row"><label for="ses_user">SMTP username</label></th><td><input type="text" id="ses_user" name="ses_user" class="regular-text code" value="<?php echo esc_attr( $uval( 'ses' ) ); ?>" autocomplete="off"><p class="description">Amazon SES → SMTP settings → <em>Create SMTP credentials</em>. These are SMTP credentials, not your AWS access keys. Port 587 is filled in for you.</p></td></tr>
		<tr><th scope="row"><label for="ses_pass">SMTP password</label></th><td><input type="password" id="ses_pass" name="ses_pass" class="regular-text" value="" placeholder="<?php echo esc_attr( $pset( 'ses' ) ); ?>" autocomplete="new-password"><p class="description">Your sending domain must be a verified identity in SES, and the account must be out of the SES sandbox.</p></td></tr>
	</table></div>
	<?php submit_button( 'Save outgoing mail' ); ?>
	</form>
	<script>(function () { var r = document.querySelectorAll('input[name=out_mode]'), b = document.querySelectorAll('.cbm-out');
		function sh() { var v = (document.querySelector('input[name=out_mode]:checked') || {}).value; b.forEach(function (d) { d.style.display = d.dataset.for === v ? '' : 'none'; }); }
		r.forEach(function (x) { x.addEventListener('change', sh); }); sh(); })();</script>

	<h2>Delivered and bounced status (optional)</h2>
	<p>So Chabad Mail can show <em>delivered</em>, <em>bounced</em> and <em>marked as spam</em> for every email, and put bounced addresses on hold in CiviCRM. Use the one for your service.</p>
	<?php if ( 'ses' !== $mode ) : ?>
	<h3>SMTP2GO</h3>
	<p>SMTP2GO → Settings → Webhooks → add this address (JSON; events: delivered, bounce, spam, reject, unsubscribe).</p>
	<p><input type="text" readonly class="large-text code" value="<?php echo esc_attr( $hook ); ?>" onclick="this.select()"></p>
	<?php endif; if ( 'smtp2go' !== $mode ) : ?>
	<h3>Amazon SES</h3>
	<ol>
		<li>AWS console → <strong>Simple Notification Service → Topics → Create topic</strong> (Standard, name <code>chabad-mail</code>).</li>
		<li>In the topic: <strong>Create subscription</strong> → Protocol <strong>HTTPS</strong> → Endpoint = the address below. Chabad Mail confirms it by itself within a few seconds.</li>
		<li><strong>Amazon SES → Identities →</strong> your domain → <strong>Notifications → Edit</strong>: choose that topic for <strong>Bounce</strong>, <strong>Complaint</strong> and <strong>Delivery</strong>, and tick <strong>Include original email headers</strong>.</li>
	</ol>
	<p><input type="text" readonly class="large-text code" value="<?php echo esc_attr( home_url( '/m/s/' . get_option( 'cbm_hook_key', '' ) ) ); ?>" onclick="this.select()"></p>
	<?php $tp = (array) get_option( 'cbm_ses_topics', array() ); $last = (string) get_option( 'cbm_ses_last', '' );
	echo '<p style="color:#6b5f62">' . ( $tp ? 'Connected topic: <code>' . esc_html( implode( ', ', $tp ) ) . '</code>' . ( $last ? '. Last event: ' . esc_html( get_date_from_gmt( $last, 'M j, g:i A' ) ) . '.' : '. No events yet.' ) : 'No SNS topic connected yet.' ) . '</p>';
	endif; ?>

	<h2 id="chatgpt">ChatGPT (optional)</h2>
	<p>Lets you write and send tracked emails by asking ChatGPT, for example “email the volunteers a reminder about Sunday”. ChatGPT looks people up in CiviCRM, shows you the email, and sends it through Chabad Mail only after you approve. Tracking, CiviCRM and unsubscribe work like any other Chabad Mail email.</p>
	<?php
	$show = get_transient( 'cbm_gpt_show_' . get_current_user_id() );
	if ( $show ) delete_transient( 'cbm_gpt_show_' . get_current_user_id() );
	if ( 'gptoff' === $msg ) echo '<div class="notice notice-success inline"><p>The ChatGPT address is turned off.</p></div>';
	if ( $show ) : ?>
		<div class="notice notice-warning inline" style="padding:12px 14px"><p><strong>Your ChatGPT address. Copy it now: it is shown only once.</strong> Anyone who has it can send email as you, so keep it private.</p>
		<p><input type="text" readonly class="large-text code" value="<?php echo esc_attr( $show ); ?>" onclick="this.select()"></p></div>
	<?php elseif ( get_option( 'cbm_gpt_key' ) ) : ?>
		<p><strong>On.</strong> Emails sent from ChatGPT use <?php $gu = get_userdata( cbm_gpt_uid() ); echo esc_html( $gu ? $gu->display_name : 'an administrator' ); ?>’s signature. Lost the address? Make a new one (the old one stops working).</p>
	<?php endif; ?>
	<ol>
		<li>Click <strong><?php echo get_option( 'cbm_gpt_key' ) ? 'Make a new ChatGPT address' : 'Make my ChatGPT address'; ?></strong> below and copy the address.</li>
		<li>On chatgpt.com go to <strong>Plugins</strong> (chatgpt.com/plugins) → <strong>+</strong> → <strong>Add custom MCP server</strong>.</li>
		<li>Name: <code>Chabad Mail</code>. Server URL: the address. Authentication: <strong>No authentication</strong> (the secret is in the address). Tick <em>I understand</em> → <strong>Create as a plugin</strong>, then install it.</li>
		<li>In any chat type <code>@</code>, pick Chabad Mail, and ask. ChatGPT asks you before every send.</li>
	</ol>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
		<?php wp_nonce_field( 'cbm_gpt' ); ?><input type="hidden" name="action" value="cbm_gpt"><input type="hidden" name="do" value="new">
		<?php submit_button( get_option( 'cbm_gpt_key' ) ? 'Make a new ChatGPT address' : 'Make my ChatGPT address', get_option( 'cbm_gpt_key' ) ? 'secondary' : 'primary', 'submit', false, get_option( 'cbm_gpt_key' ) ? array( 'onclick' => "return confirm('The old ChatGPT address will stop working. Continue?')" ) : null ); ?>
	</form>
	<?php if ( get_option( 'cbm_gpt_key' ) ) : ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;margin-left:8px">
		<?php wp_nonce_field( 'cbm_gpt' ); ?><input type="hidden" name="action" value="cbm_gpt"><input type="hidden" name="do" value="off">
		<?php submit_button( 'Turn off', 'delete', 'submit', false ); ?>
	</form>
	<?php endif; ?>
	</div>
	<?php
}

// a link to the settings from the Plugins list
add_filter( 'plugin_action_links_' . plugin_basename( __DIR__ . '/cb-mail.php' ), function ( $l ) {
	array_unshift( $l, '<a href="' . esc_url( admin_url( 'options-general.php?page=cbm-setup' ) ) . '">Settings</a>' );
	return $l;
} );
