<?php
/**
 * Chabad Mail as an installable app (2026-12-09, user: "make me a android app … easy to update when we make a change").
 * A Progressive Web App: on Android, Chrome → "Install app" (or the Install app button in the menu) puts Chabad Mail in the
 * app drawer with its own icon; it opens full screen without the browser bar. The app IS the live /mail page, so every change
 * we make to Chabad Mail shows up in the app right away — nothing to rebuild or reinstall.
 *   /mail/manifest.webmanifest  app name, icons, colors, start page
 *   /mail/sw.js                 tiny service worker: never stores mail; only an "You're offline" page for when there is no internet
 * Icons: cb-mail/icons/*-v3.png (2026-12-10: envelope whose flap is the Chabad menorah mark from chabadbrand.com, flame above;
 *   builder scratchpad icon/icon.html). New file names so installed apps notice the change.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

define( 'CBM_PWA_VER', '5' ); // 5: icon v3 (envelope + menorah letter) // 4: new Chabad icon // 3: open/click notifications open the Activity page // 2: phone notifications // bump only when sw.js below changes

add_action( 'init', function () {
	$p = (string) parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );
	if ( '/mail/manifest.webmanifest' === $p ) cbm_pwa_manifest();
	if ( '/mail/sw.js' === $p ) cbm_pwa_sw();
}, 0 );

function cbm_pwa_icon( $f ) { return plugins_url( 'icons/' . $f, __FILE__ ); }

function cbm_pwa_manifest() {
	header( 'Content-Type: application/manifest+json; charset=utf-8' );
	header( 'Cache-Control: no-cache, max-age=0' );
	echo wp_json_encode( array(
		'id'               => '/mail',
		'name'             => 'Chabad Mail',
		'short_name'       => 'Chabad Mail',
		'description'      => 'Email, tracking and reports for ' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '.',
		'start_url'        => '/mail?app=1',
		'scope'            => '/mail',
		'display'          => 'standalone',
		'orientation'      => 'any',
		'background_color' => '#f6f8fc',
		'theme_color'      => '#f6f8fc',
		'categories'       => array( 'productivity', 'business' ),
		'icons'            => array(
			array( 'src' => cbm_pwa_icon( 'icon-192-v3.png' ), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any' ),
			array( 'src' => cbm_pwa_icon( 'icon-512-v3.png' ), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any' ),
			array( 'src' => cbm_pwa_icon( 'icon-maskable-192-v3.png' ), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'maskable' ),
			array( 'src' => cbm_pwa_icon( 'icon-maskable-512-v3.png' ), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable' ),
		),
		'shortcuts'        => array(
			array( 'name' => 'New message', 'url' => '/mail?app=1&compose=1', 'icons' => array( array( 'src' => cbm_pwa_icon( 'icon-96-v3.png' ), 'sizes' => '96x96' ) ) ),
			array( 'name' => 'Reports', 'url' => '/mail?app=1&box=reports', 'icons' => array( array( 'src' => cbm_pwa_icon( 'icon-96-v3.png' ), 'sizes' => '96x96' ) ) ),
		),
	), JSON_UNESCAPED_SLASHES );
	exit;
}

function cbm_pwa_sw() {
	header( 'Content-Type: application/javascript; charset=utf-8' );
	header( 'Cache-Control: no-cache, no-store, max-age=0' );
	header( 'Service-Worker-Allowed: /mail' );
	$v = CBM_PWA_VER;
	$icon  = cbm_pwa_icon( 'icon-192-v3.png' );
	$badge = cbm_pwa_icon( 'badge-96-v3.png' );
	echo <<<JS
// Chabad Mail service worker v{$v}. Mail is never stored here: every page and every request goes to the server.
// Only a small "You're offline" page is kept, for when the phone has no internet.
const OFF = 'cbm-offline-{$v}';
const PAGE = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Chabad Mail</title><style>body{margin:0;font:16px/1.5 Roboto,Arial,sans-serif;background:#f6f8fc;color:#1f1f1f;display:grid;place-items:center;min-height:100vh;text-align:center;padding:24px;box-sizing:border-box}b{display:block;font-size:20px;margin-bottom:6px}button{margin-top:18px;height:44px;padding:0 22px;border:0;border-radius:22px;background:#0b57d0;color:#fff;font:inherit}</style></head><body><div><b>You’re offline</b>Chabad Mail needs an internet connection.<br><button onclick="location.reload()">Try again</button></div></body></html>';
self.addEventListener('install', e => { self.skipWaiting(); e.waitUntil(caches.open(OFF).then(c => c.put('/mail/offline', new Response(PAGE, { headers: { 'Content-Type': 'text/html; charset=utf-8' } })))); });
self.addEventListener('activate', e => { e.waitUntil(caches.keys().then(ks => Promise.all(ks.filter(k => k.indexOf('cbm-offline-') === 0 && k !== OFF).map(k => caches.delete(k)))).then(() => self.clients.claim())); });
// Notifications: the push itself is empty; ask our own site what to show (this device's secret is kept in cache 'cbm-push').
const ICON = '{$icon}', BADGE = '{$badge}';
const show = (t, o) => self.registration.showNotification(t, Object.assign({ icon: ICON, badge: BADGE }, o));
self.addEventListener('push', e => {
  e.waitUntil(caches.open('cbm-push').then(c => c.match('/mail/push-secret')).then(r => r ? r.text() : '')
    .then(s => s ? fetch('/m/n/' + s, { cache: 'no-store', credentials: 'omit' }).then(r => r.json()) : { items: [] })
    .then(d => {
      const it = (d && d.items) || [];
      if (!it.length) return show('Chabad Mail', { body: 'You have new activity.', tag: 'cbm', data: { url: '/mail' } });
      if (it.length > 4) return show('Chabad Mail', { body: it.length + ' new: ' + it.slice(0, 3).map(x => x.title).join(', ') + '…', tag: 'cbm-many', data: { url: it.every(x => String(x.url).indexOf('box=activity') > -1) ? '/mail?box=activity' : '/mail' } });
      return Promise.all(it.map(x => show(x.title, { body: x.body, tag: x.tag, renotify: true, data: { url: x.url } })));
    })
    .catch(() => show('Chabad Mail', { body: 'You have new activity.', tag: 'cbm', data: { url: '/mail' } })));
});
self.addEventListener('notificationclick', e => {
  e.notification.close();
  const url = (e.notification.data && e.notification.data.url) || '/mail';
  e.waitUntil(clients.matchAll({ type: 'window', includeUncontrolled: true }).then(cs => {
    const c = cs.find(w => new URL(w.url).pathname.indexOf('/mail') === 0);
    if (c) { c.postMessage({ cbm: 'go', url: url }); return c.focus().then(w => w.navigate ? w.navigate(url) : w); }
    return clients.openWindow(url);
  }));
});
self.addEventListener('fetch', e => {
  if (e.request.mode !== 'navigate') return; // everything else goes straight to the network as usual
  e.respondWith(fetch(e.request).catch(() => caches.match('/mail/offline')));
});
JS;
	exit;
}

/** <head> tags for /mail (app page and sign-in page). */
function cbm_pwa_head() {
	?>
<link rel="manifest" href="/mail/manifest.webmanifest">
<meta name="theme-color" content="#f6f8fc">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Chabad Mail">
<link rel="apple-touch-icon" href="<?php echo esc_url( cbm_pwa_icon( 'apple-touch-icon-v3.png' ) ); ?>">
<script>if ('serviceWorker' in navigator) addEventListener('load', function () { navigator.serviceWorker.register('/mail/sw.js', { scope: '/mail' }).catch(function () {}); });
window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); window.cbmInstall = e; document.documentElement.classList.add('cbm-can-install'); });</script>
	<?php
}
