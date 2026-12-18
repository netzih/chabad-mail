<?php
/**
 * Phone notifications for the Chabad Mail app (2026-12-09, user: "add notifications on phone app").
 * Standard Web Push (VAPID), built with PHP's openssl only (no libraries).
 * PRIVACY: the push sent through Google/Mozilla carries NO content — it only wakes the app. The app then asks
 * your site (/m/n/<device secret>) what to show, so names and subjects never pass through the push service.
 *
 * Kinds (each device picks): mail = new mail in the connected Gmail inboxes (checked by the 5-minute job),
 * opens = someone opened a tracked email (first real open per person), clicks = someone clicked a link (real clicks),
 * plus "snoozed email is back" (always on when mail is on).
 * Data: option cbm_push_subs {id: endpoint, secret, prefs, ua, created, last_ok}; table {prefix}cbm_push_q (the waiting notifications).
 * VAPID key: cb-mail-files/vapid.pem (outside the web root); public key in option cbm_vapid_pub.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

function cbm_push_table() { global $wpdb; return $wpdb->prefix . 'cbm_push_q'; }
add_action( 'init', function () {
	if ( '1' === get_option( 'cbm_push_db' ) ) return;
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( 'CREATE TABLE ' . cbm_push_table() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  sub_id varchar(32) NOT NULL,
  payload text NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY sub_id (sub_id)
) " . $wpdb->get_charset_collate() . ';' );
	update_option( 'cbm_push_db', '1', false );
}, 5 );

/* ---------- VAPID ---------- */
function cbm_b64u( $s ) { return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' ); }
function cbm_vapid_key() {
	$f = CBM_FILES . '/vapid.pem';
	if ( ! is_file( $f ) ) {
		$k = openssl_pkey_new( array( 'curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC ) );
		if ( ! $k ) return null;
		openssl_pkey_export( $k, $pem );
		wp_mkdir_p( CBM_FILES );
		file_put_contents( $f, $pem ); @chmod( $f, 0600 );
		$d = openssl_pkey_get_details( $k );
		update_option( 'cbm_vapid_pub', cbm_b64u( "\x04" . str_pad( $d['ec']['x'], 32, "\0", STR_PAD_LEFT ) . str_pad( $d['ec']['y'], 32, "\0", STR_PAD_LEFT ) ), false );
	}
	return openssl_pkey_get_private( file_get_contents( $f ) );
}
function cbm_vapid_pub() { if ( ! get_option( 'cbm_vapid_pub' ) ) cbm_vapid_key(); return (string) get_option( 'cbm_vapid_pub' ); }
/** DER ECDSA signature → raw 64-byte r||s (what JWT ES256 wants). */
function cbm_der2raw( $der ) {
	$o = 2 + ( ( ord( $der[1] ) & 0x80 ) ? ( ord( $der[1] ) & 0x7f ) : 0 ); // after the SEQUENCE header
	$out = '';
	for ( $i = 0; $i < 2; $i++ ) { // INTEGER r, then INTEGER s
		$len = ord( $der[ $o + 1 ] );
		$out .= str_pad( ltrim( substr( $der, $o + 2, $len ), "\0" ), 32, "\0", STR_PAD_LEFT );
		$o  += 2 + $len;
	}
	return $out;
}
function cbm_vapid_auth( $endpoint ) {
	$p   = parse_url( $endpoint );
	$aud = $p['scheme'] . '://' . $p['host'];
	$h   = cbm_b64u( wp_json_encode( array( 'typ' => 'JWT', 'alg' => 'ES256' ) ) );
	$c   = cbm_b64u( wp_json_encode( array( 'aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => cbm_app_live() ? 'https://' . cbm_app_host() . '/' : home_url( '/mail' ) ) ) );
	$key = cbm_vapid_key();
	if ( ! $key || ! openssl_sign( "$h.$c", $der, $key, OPENSSL_ALGO_SHA256 ) ) return null;
	return 'vapid t=' . "$h.$c." . cbm_b64u( cbm_der2raw( $der ) ) . ', k=' . cbm_vapid_pub();
}

/* ---------- devices ---------- */
function cbm_push_subs() { $s = get_option( 'cbm_push_subs', array() ); return is_array( $s ) ? $s : array(); }
function cbm_push_save( $s ) { update_option( 'cbm_push_subs', $s, false ); }

/** Wake one device (empty push). Removes devices the push service says are gone. */
function cbm_push_wake( $id ) {
	$subs = cbm_push_subs();
	if ( empty( $subs[ $id ]['endpoint'] ) ) return false;
	$auth = cbm_vapid_auth( $subs[ $id ]['endpoint'] );
	if ( ! $auth ) return false;
	$r = wp_remote_post( $subs[ $id ]['endpoint'], array( 'timeout' => 10, 'headers' => array( 'TTL' => '86400', 'Urgency' => 'high', 'Authorization' => $auth, 'Content-Length' => '0' ), 'body' => '' ) );
	$code = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
	if ( in_array( $code, array( 404, 410 ), true ) ) { unset( $subs[ $id ] ); cbm_push_save( $subs ); return false; }
	if ( $code >= 200 && $code < 300 ) { $subs[ $id ]['last_ok'] = time(); cbm_push_save( $subs ); return true; }
	return false;
}

/** Queue a notification for every device that wants this kind, then wake them. */
function cbm_push_notify( $kind, $title, $body, $url, $tag = '' ) {
	global $wpdb;
	$woke = 0;
	foreach ( cbm_push_subs() as $id => $s ) {
		if ( empty( $s['prefs'][ $kind ] ) ) continue;
		$wpdb->insert( cbm_push_table(), array( 'sub_id' => $id, 'payload' => wp_json_encode( array( 'title' => $title, 'body' => $body, 'url' => $url, 'tag' => $tag ? $tag : $kind . '-' . md5( $url ) ) ), 'created_at' => current_time( 'mysql', true ) ) );
		if ( function_exists( 'cbm_push_quiet_now' ) && cbm_push_quiet_now() ) { update_option( 'cbm_push_held', 1, false ); continue; } // 2026-12-09: quiet hours / Shabbat — they arrive together afterwards (extras.php)
		if ( cbm_push_wake( $id ) ) $woke++;
	}
	return $woke;
}

/* ---------- the app asks what to show: /m/n/<secret> ---------- */
add_action( 'init', function () {
	$p = (string) parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );
	if ( ! preg_match( '#^/m/n/([A-Za-z0-9]{32})$#', $p, $m ) ) return;
	global $wpdb;
	nocache_headers();
	header( 'Cache-Control: no-store, max-age=0, private' );
	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'X-Robots-Tag: noindex' );
	$id = '';
	foreach ( cbm_push_subs() as $k => $s ) if ( hash_equals( (string) $s['secret'], $m[1] ) ) { $id = $k; break; }
	if ( ! $id ) { echo '{"items":[]}'; exit; }
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, payload FROM ' . cbm_push_table() . ' WHERE sub_id = %s AND created_at > %s ORDER BY id LIMIT 20', $id, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ), ARRAY_A );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . cbm_push_table() . ' WHERE sub_id = %s OR created_at < %s', $id, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
	$items = array_map( function ( $r ) { return json_decode( $r['payload'], true ); }, $rows );
	// 2026-12-17 (user: "notification should include what it is"): two events close together wake the phone twice; the first wake takes both,
	// so the second found nothing and showed a bare "You have new activity". Now the second gets the last ones again (again=1) and the phone
	// redraws them quietly under the same tag instead of a generic one.
	$last = get_option( 'cbm_push_last', array() ); if ( ! is_array( $last ) ) $last = array();
	$again = 0;
	if ( $items ) { $last[ $id ] = array( 't' => time(), 'items' => array_slice( $items, -4 ) ); update_option( 'cbm_push_last', $last, false ); }
	elseif ( ! empty( $last[ $id ] ) && time() - (int) $last[ $id ]['t'] < 900 ) { $items = $last[ $id ]['items']; $again = 1; }
	echo wp_json_encode( array( 'items' => $items, 'again' => $again ) );
	exit;
}, 0 );

/* ---------- REST: turn on/off, choose kinds, test ---------- */
add_action( 'rest_api_init', function () {
	foreach ( array( array( '/push', 'GET', 'cbm_push_r_info' ), array( '/push/subscribe', 'POST', 'cbm_push_r_sub' ), array( '/push/prefs', 'POST', 'cbm_push_r_prefs' ), array( '/push/unsubscribe', 'POST', 'cbm_push_r_unsub' ), array( '/push/test', 'POST', 'cbm_push_r_test' ) ) as $r )
		register_rest_route( 'cbmail/v1', $r[0], array( 'methods' => $r[1], 'callback' => $r[2], 'permission_callback' => 'cbm_can' ) );
} );
function cbm_push_prefs_in( $req ) { $p = (array) json_decode( (string) $req['prefs'], true ); return array( 'mail' => ! empty( $p['mail'] ), 'opens' => ! empty( $p['opens'] ), 'clicks' => ! empty( $p['clicks'] ) ); }
function cbm_push_r_info( WP_REST_Request $req ) {
	$id = (string) $req['id']; $s = cbm_push_subs();
	return array( 'key' => cbm_vapid_pub(), 'on' => isset( $s[ $id ] ), 'prefs' => $s[ $id ]['prefs'] ?? array( 'mail' => false, 'opens' => true, 'clicks' => true ) ); // 2026-12-17 (user): activity only by default, new mail off
}
function cbm_push_r_sub( WP_REST_Request $req ) {
	$sub = (array) json_decode( (string) $req['sub'], true );
	$ep  = esc_url_raw( (string) ( $sub['endpoint'] ?? '' ) );
	if ( ! $ep || ! preg_match( '#^https://#', $ep ) ) return new WP_Error( 'cbm', 'The phone did not give a push address.', array( 'status' => 400 ) );
	$subs = cbm_push_subs();
	foreach ( $subs as $k => $s ) if ( $s['endpoint'] === $ep ) unset( $subs[ $k ] ); // same device again
	$id = substr( md5( $ep ), 0, 16 );
	$subs[ $id ] = array( 'endpoint' => $ep, 'secret' => wp_generate_password( 32, false ), 'prefs' => cbm_push_prefs_in( $req ), 'ua' => substr( sanitize_text_field( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 0, 160 ), 'created' => time(), 'last_ok' => 0 );
	cbm_push_save( $subs );
	return array( 'id' => $id, 'secret' => $subs[ $id ]['secret'] );
}
function cbm_push_r_prefs( WP_REST_Request $req ) {
	$subs = cbm_push_subs(); $id = (string) $req['id'];
	if ( ! isset( $subs[ $id ] ) ) return new WP_Error( 'cbm', 'Notifications are off on this device.', array( 'status' => 404 ) );
	$subs[ $id ]['prefs'] = cbm_push_prefs_in( $req ); cbm_push_save( $subs );
	return array( 'ok' => true );
}
function cbm_push_r_unsub( WP_REST_Request $req ) { $subs = cbm_push_subs(); unset( $subs[ (string) $req['id'] ] ); cbm_push_save( $subs ); return array( 'ok' => true ); }
function cbm_push_r_test( WP_REST_Request $req ) {
	global $wpdb;
	$id = (string) $req['id']; $subs = cbm_push_subs();
	if ( ! isset( $subs[ $id ] ) ) return new WP_Error( 'cbm', 'Notifications are off on this device.', array( 'status' => 404 ) );
	$wpdb->insert( cbm_push_table(), array( 'sub_id' => $id, 'payload' => wp_json_encode( array( 'title' => 'Chabad Mail', 'body' => 'Notifications are working on this phone.', 'url' => cbm_app_rel(), 'tag' => 'test' ) ), 'created_at' => current_time( 'mysql', true ) ) );
	return cbm_push_wake( $id ) ? array( 'ok' => true ) : new WP_Error( 'cbm', 'The push service did not accept it. Try turning notifications off and on again.', array( 'status' => 502 ) );
}

/* ---------- triggers ---------- */
/** A real (human) open or click on a tracked email — from track.php cbm_judge_one(). */
add_action( 'cbm_human_event', function ( $ev ) {
	if ( ! cbm_push_subs() ) return;
	global $wpdb;
	$t = cbm_t();
	$m = $wpdb->get_row( $wpdb->prepare( "SELECT m.id, m.batch_id, m.name, m.email, m.kind, b.subject FROM {$t['m']} m JOIN {$t['b']} b ON b.id = m.batch_id WHERE m.id = %d", (int) $ev['msg_id'] ), ARRAY_A );
	if ( ! $m ) return;
	$who  = 'all' === $m['kind'] ? 'Someone' : ( '' !== trim( (string) $m['name'] ) ? $m['name'] : $m['email'] );
	$subj = '“' . wp_html_excerpt( (string) $m['subject'], 70, '…' ) . '”';
	$pl   = function_exists( 'cbm_place_short' ) ? cbm_place_short( $ev ) : ''; // 2026-12-15: where they were, when the address is the reader's own
	if ( ! $pl && 'all' !== $m['kind'] && function_exists( 'cbm_last_place' ) && ( $lp = cbm_last_place( array( $m['email'] ) ) ) ) $pl = cbm_last_text( reset( $lp ) ); // Gmail etc.: their last known place
	if ( $pl ) $subj .= ' · ' . $pl;
	$url  = cbm_app_rel( '?box=activity' ); // 2026-12-09 (user): a notification opens the Activity page (newest first), not the whole email
	if ( 'open' === $ev['type'] ) {
		// only the first real open of this copy (people often reopen an email many times)
		$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['e']} WHERE msg_id = %d AND verdict = 'human' AND type IN ('open','click') AND id <> %d", (int) $m['id'], (int) $ev['id'] ) );
		if ( $n ) return;
		cbm_push_notify( 'opens', $who . ' opened your email', $subj, $url, 'o' . $m['id'] );
	} elseif ( 'click' === $ev['type'] ) {
		if ( get_transient( 'cbm_pn_c' . $m['id'] ) ) return; // one click notification per person per 10 minutes
		set_transient( 'cbm_pn_c' . $m['id'], 1, 600 );
		$host = (string) parse_url( (string) $ev['url'], PHP_URL_HOST );
		cbm_push_notify( 'clicks', $who . ' clicked a link', $subj . ( $host ? ' → ' . preg_replace( '/^www\./', '', $host ) : '' ), $url, 'c' . $m['id'] );
	}
} );

/** New mail in the connected inboxes — every 5 minutes (same job as scheduled sends). */
add_action( 'cbm_sched_tick', 'cbm_push_check_mail', 30 );
function cbm_push_check_mail() {
	if ( ! function_exists( 'cbm_g_accounts' ) ) return;
	$wants = array_filter( cbm_push_subs(), function ( $s ) { return ! empty( $s['prefs']['mail'] ); } );
	$seen  = (array) get_option( 'cbm_push_seen', array() );
	$first = empty( $seen ); // the very first run only remembers what is there (no flood of old mail)
	$changed = false;
	foreach ( cbm_g_accounts() as $e => $a ) {
		if ( ! empty( $a['error'] ) ) continue;
		$r = cbm_g_call( $e, 'GET', 'messages', array( 'q' => 'in:inbox is:unread newer_than:2d', 'maxResults' => 15 ) );
		if ( is_wp_error( $r ) ) continue;
		$old = (array) ( $seen[ $e ] ?? array() ); $new = array();
		foreach ( (array) ( $r['messages'] ?? array() ) as $msg ) if ( ! in_array( $msg['id'], $old, true ) ) $new[] = $msg;
		if ( ! $new ) continue;
		$seen[ $e ] = array_slice( array_merge( array_column( $new, 'id' ), $old ), 0, 300 );
		$changed = true;
		if ( $first || ! $wants || ! isset( $seen['_init'] ) ) continue;
		foreach ( array_slice( $new, 0, 5 ) as $msg ) {
			$d = cbm_g_call( $e, 'GET', 'messages/' . rawurlencode( $msg['id'] ), array( 'format' => 'metadata', 'metadataHeaders' => array( 'From', 'Subject' ) ) );
			if ( is_wp_error( $d ) ) continue;
			$from = preg_replace( '/\s*<[^>]+>\s*$/', '', (string) cbm_g_hdr( $d, 'From' ) );
			$from = trim( $from, " \"'" );
			cbm_push_notify( 'mail', $from ? $from : 'New email', (string) cbm_g_hdr( $d, 'Subject' ) . ( count( cbm_g_accounts() ) > 1 ? '  ·  ' . $e : '' ), cbm_app_rel( '#t/' ) . rawurlencode( $e ) . '/' . $msg['threadId'], 'm' . $msg['threadId'] );
		}
	}
	if ( ! isset( $seen['_init'] ) ) { $seen['_init'] = time(); $changed = true; }
	if ( $changed ) update_option( 'cbm_push_seen', $seen, false );
}
