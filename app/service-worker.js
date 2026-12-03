const CACHE_NAME = 'traditi-v2.0.0';
const ASSETS_TO_CACHE = [
    'https://fonts.googleapis.com/css2?family=Inter:ital,opsz,wght@0,14..32,100..900;1,14..32,100..900&display=swap',
    'https://fonts.googleapis.com/css2?family=Red+Hat+Mono:ital,wght@0,300..700;1,300..700&display=swap',
    '/app/static/css/distv2.0.0/my-styles.css',
    '/app/static/css/distv2.0.0/admin-more-styles.css',
    '/app/static/css/distv2.0.0/admin-style.css',
    '/app/static/css/distv2.0.0/loader.css',
    '/app/static/home/1qmk9e72y4r3n.css',
    '/app/static/home/233l4174wl293.css',
    '/app/static/home/home.main.css',
    '/app/static/home/login.3p4es2svjbddf.css',
    '/app/static/home/quill.css',
    '/app/static/options-trader/core.traditi-vendor.3415adda5e6b9414925c.main.css',
    '/app/static/options-trader/core.vendor~7a1b9656.63d29943bf0c4230d216.main.css',
    '/app/static/options-trader/core.vendor~315c8f75.06f63954315464ea210d.main.css',
    '/app/static/options-trader/core.vendor~4744d429.57c1c2e6d0bac94c5cd1.main.css',
    '/app/static/options-trader/core.vendor~2044432d.47563eb813f7a497892b.main.css',
    '/app/static/options-trader/core.vendor~a8368969.f69af4a65160822a3988.main.css',
    '/app/static/options-trader/core.vendor~d5ef20ee.d780030119339588b70d.main.css',
    '/app/static/fonts/1bffadaabf893a1e-s.3-6t-g6q0vh0a.woff2',
    '/app/static/fonts/2bbe8d2671613f1f-s.0k62hbripvv8p.woff2',
    '/app/static/fonts/2c55a0e60120577a-s.0-dom-5bn10r2.woff2',
    '/app/static/fonts/9c72aa0f40e4eef8-s.1y4-pdgsjb-pw.woff2',
    '/app/static/fonts/83afe278b6a6bb3c-s.p.2bn3s6zvc0dyp.woff2',
    '/app/static/fonts/83afe278b6a6bb3c-s.p.45535valc9rzk.woff2',
    '/app/static/fonts/5476f68d60460930-s.2uwcyprjm3xu3.woff2',
    '/app/static/fonts/ad66f9afd8947f86-s.3lvt2whj97whp.woff2',
    '/app/static/fonts/Inter_variable-s.p.3-6ru9ha9le20.woff2',
    '/app/static/images/ask_andy_light.svg',
    '/app/static/images/ask_andy_mobile.svg',
    '/app/static/images/ask_andy.svg',
    '/app/static/images/livechat_button.svg',
    '/app/static/images/free_plan.png',
    '/app/static/images/basic_plan.png',
    '/app/static/images/premium_plan.png',
    '/app/static/images/vip_plan.png',
    '/app/static/images/triangle-warning.webp',
    '/app/static/images/TraditiLightOptions.343fafgahpe04.webp',
    '/app/static/images/TraditiLightMt5Standard.3f3dba6w-c9ve.webp',
    '/app/static/images/user.png',
    '/app/static/images/setup-complete.png',
    '/app/static/images/suzi-avatar-nc.svg',
    '/app/static/images/dep_banner_chart128.png',
    '/app/static/images/dep_banner_chart256.png',
    '/app/static/images/new/deposit_successful.png',
    '/app/static/images/new/transfer_success.png',
    '/app/static/images/new/passkeys_icon.png',
    '/app/',
    '/app/index.html',
    '/app/distv2.0.0/105.bundle.js',
    '/app/distv2.0.0/1057.bundle.js',
    '/app/distv2.0.0/1101.bundle.js',
    '/app/distv2.0.0/1145.bundle.js',
    '/app/distv2.0.0/1163.bundle.js',
    '/app/distv2.0.0/1175.bundle.js',
    '/app/distv2.0.0/1228.bundle.js',
    '/app/distv2.0.0/1259.bundle.js',
    '/app/distv2.0.0/126.bundle.js',
    '/app/distv2.0.0/1271.bundle.js',
    '/app/distv2.0.0/1332.bundle.js',
    '/app/distv2.0.0/1356.bundle.js',
    '/app/distv2.0.0/1408.bundle.js',
    '/app/distv2.0.0/1510.bundle.js',
    '/app/distv2.0.0/1600.bundle.js',
    '/app/distv2.0.0/1603.bundle.js',
    '/app/distv2.0.0/1730.bundle.js',
    '/app/distv2.0.0/182.bundle.js',
    '/app/distv2.0.0/1851.bundle.js',
    '/app/distv2.0.0/1903.bundle.js',
    '/app/distv2.0.0/1924.bundle.js',
    '/app/distv2.0.0/1935.bundle.js',
    '/app/distv2.0.0/1968.bundle.js',
    '/app/distv2.0.0/1991.bundle.js',
    '/app/distv2.0.0/2035.bundle.js',
    '/app/distv2.0.0/2174.bundle.js',
    '/app/distv2.0.0/2279.bundle.js',
    '/app/distv2.0.0/2392.bundle.js',
    '/app/distv2.0.0/2442.bundle.js',
    '/app/distv2.0.0/2477.bundle.js',
    '/app/distv2.0.0/2523.bundle.js',
    '/app/distv2.0.0/2604.bundle.js',
    '/app/distv2.0.0/261.bundle.js',
    '/app/distv2.0.0/2640.bundle.js',
    '/app/distv2.0.0/2693.bundle.js',
    '/app/distv2.0.0/2704.bundle.js',
    '/app/distv2.0.0/2720.bundle.js',
    '/app/distv2.0.0/2777.bundle.js',
    '/app/distv2.0.0/2802.bundle.js',
    '/app/distv2.0.0/2936.bundle.js',
    '/app/distv2.0.0/2971.bundle.js',
    '/app/distv2.0.0/2992.bundle.js',
    '/app/distv2.0.0/2999.bundle.js',
    '/app/distv2.0.0/302.bundle.js',
    '/app/distv2.0.0/3035.bundle.js',
    '/app/distv2.0.0/3036.bundle.js',
    '/app/distv2.0.0/3106.bundle.js',
    '/app/distv2.0.0/3141.bundle.js',
    '/app/distv2.0.0/3203.bundle.js',
    '/app/distv2.0.0/3217.bundle.js',
    '/app/distv2.0.0/324.bundle.js',
    '/app/distv2.0.0/3269.bundle.js',
    '/app/distv2.0.0/3284.bundle.js',
    '/app/distv2.0.0/3298.bundle.js',
    '/app/distv2.0.0/3323.bundle.js',
    '/app/distv2.0.0/3356.bundle.js',
    '/app/distv2.0.0/3429.bundle.js',
    '/app/distv2.0.0/3443.bundle.js',
    '/app/distv2.0.0/3465.bundle.js',
    '/app/distv2.0.0/3498.bundle.js',
    '/app/distv2.0.0/350.bundle.js',
    '/app/distv2.0.0/3526.bundle.js',
    '/app/distv2.0.0/362.bundle.js',
    '/app/distv2.0.0/3631.bundle.js',
    '/app/distv2.0.0/3632.bundle.js',
    '/app/distv2.0.0/3732.bundle.js',
    '/app/distv2.0.0/3793.bundle.js',
    '/app/distv2.0.0/3847.bundle.js',
    '/app/distv2.0.0/3860.bundle.js',
    '/app/distv2.0.0/3984.bundle.js',
    '/app/distv2.0.0/3991.bundle.js',
    '/app/distv2.0.0/3992.bundle.js',
    '/app/distv2.0.0/4029.bundle.js',
    '/app/distv2.0.0/4030.bundle.js',
    '/app/distv2.0.0/4049.bundle.js',
    '/app/distv2.0.0/4180.bundle.js',
    '/app/distv2.0.0/4218.bundle.js',
    '/app/distv2.0.0/4331.bundle.js',
    '/app/distv2.0.0/4332.bundle.js',
    '/app/distv2.0.0/4357.bundle.js',
    '/app/distv2.0.0/4453.bundle.js',
    '/app/distv2.0.0/4470.bundle.js',
    '/app/distv2.0.0/4520.bundle.js',
    '/app/distv2.0.0/4545.bundle.js',
    '/app/distv2.0.0/4586.bundle.js',
    '/app/distv2.0.0/4594.bundle.js',
    '/app/distv2.0.0/466.bundle.js',
    '/app/distv2.0.0/4700.bundle.js',
    '/app/distv2.0.0/4745.bundle.js',
    '/app/distv2.0.0/4826.bundle.js',
    '/app/distv2.0.0/4848.bundle.js',
    '/app/distv2.0.0/4855.bundle.js',
    '/app/distv2.0.0/4940.bundle.js',
    '/app/distv2.0.0/5039.bundle.js',
    '/app/distv2.0.0/5096.bundle.js',
    '/app/distv2.0.0/5113.bundle.js',
    '/app/distv2.0.0/512.bundle.js',
    '/app/distv2.0.0/5127.bundle.js',
    '/app/distv2.0.0/5141.bundle.js',
    '/app/distv2.0.0/5152.bundle.js',
    '/app/distv2.0.0/5162.bundle.js',
    '/app/distv2.0.0/5163.bundle.js',
    '/app/distv2.0.0/5246.bundle.js',
    '/app/distv2.0.0/5313.bundle.js',
    '/app/distv2.0.0/5323.bundle.js',
    '/app/distv2.0.0/5385.bundle.js',
    '/app/distv2.0.0/5404.bundle.js',
    '/app/distv2.0.0/5414.bundle.js',
    '/app/distv2.0.0/5495.bundle.js',
    '/app/distv2.0.0/5534.bundle.js',
    '/app/distv2.0.0/5549.bundle.js',
    '/app/distv2.0.0/5557.bundle.js',
    '/app/distv2.0.0/5571.bundle.js',
    '/app/distv2.0.0/5582.bundle.js',
    '/app/distv2.0.0/5637.bundle.js',
    '/app/distv2.0.0/5669.bundle.js',
    '/app/distv2.0.0/5686.bundle.js',
    '/app/distv2.0.0/5743.bundle.js',
    '/app/distv2.0.0/5841.bundle.js',
    '/app/distv2.0.0/5856.bundle.js',
    '/app/distv2.0.0/5884.bundle.js',
    '/app/distv2.0.0/5932.bundle.js',
    '/app/distv2.0.0/5955.bundle.js',
    '/app/distv2.0.0/5988.bundle.js',
    '/app/distv2.0.0/5998.bundle.js',
    '/app/distv2.0.0/6014.bundle.js',
    '/app/distv2.0.0/6016.bundle.js',
    '/app/distv2.0.0/6035.bundle.js',
    '/app/distv2.0.0/6056.bundle.js',
    '/app/distv2.0.0/6069.bundle.js',
    '/app/distv2.0.0/6109.bundle.js',
    '/app/distv2.0.0/6206.bundle.js',
    '/app/distv2.0.0/6217.bundle.js',
    '/app/distv2.0.0/6230.bundle.js',
    '/app/distv2.0.0/6237.bundle.js',
    '/app/distv2.0.0/6254.bundle.js',
    '/app/distv2.0.0/6271.bundle.js',
    '/app/distv2.0.0/6315.bundle.js',
    '/app/distv2.0.0/6320.bundle.js',
    '/app/distv2.0.0/6362.bundle.js',
    '/app/distv2.0.0/6378.bundle.js',
    '/app/distv2.0.0/6389.bundle.js',
    '/app/distv2.0.0/6414.bundle.js',
    '/app/distv2.0.0/6449.bundle.js',
    '/app/distv2.0.0/6479.bundle.js',
    '/app/distv2.0.0/6510.bundle.js',
    '/app/distv2.0.0/653.bundle.js',
    '/app/distv2.0.0/6683.bundle.js',
    '/app/distv2.0.0/6751.bundle.js',
    '/app/distv2.0.0/6835.bundle.js',
    '/app/distv2.0.0/6858.bundle.js',
    '/app/distv2.0.0/6859.bundle.js',
    '/app/distv2.0.0/6880.bundle.js',
    '/app/distv2.0.0/694.bundle.js',
    '/app/distv2.0.0/6957.bundle.js',
    '/app/distv2.0.0/6994.bundle.js',
    '/app/distv2.0.0/7025.bundle.js',
    '/app/distv2.0.0/7054.bundle.js',
    '/app/distv2.0.0/7082.bundle.js',
    '/app/distv2.0.0/7105.bundle.js',
    '/app/distv2.0.0/7165.bundle.js',
    '/app/distv2.0.0/7199.bundle.js',
    '/app/distv2.0.0/7236.bundle.js',
    '/app/distv2.0.0/726.bundle.js',
    '/app/distv2.0.0/7359.bundle.js',
    '/app/distv2.0.0/7375.bundle.js',
    '/app/distv2.0.0/7390.bundle.js',
    '/app/distv2.0.0/7420.bundle.js',
    '/app/distv2.0.0/7438.bundle.js',
    '/app/distv2.0.0/7491.bundle.js',
    '/app/distv2.0.0/7508.bundle.js',
    '/app/distv2.0.0/7522.bundle.js',
    '/app/distv2.0.0/76.bundle.js',
    '/app/distv2.0.0/7651.bundle.js',
    '/app/distv2.0.0/7691.bundle.js',
    '/app/distv2.0.0/7728.bundle.js',
    '/app/distv2.0.0/7731.bundle.js',
    '/app/distv2.0.0/7735.bundle.js',
    '/app/distv2.0.0/7745.bundle.js',
    '/app/distv2.0.0/7821.bundle.js',
    '/app/distv2.0.0/7839.bundle.js',
    '/app/distv2.0.0/7875.bundle.js',
    '/app/distv2.0.0/7959.bundle.js',
    '/app/distv2.0.0/805.bundle.js',
    '/app/distv2.0.0/8053.bundle.js',
    '/app/distv2.0.0/8054.bundle.js',
    '/app/distv2.0.0/8076.bundle.js',
    '/app/distv2.0.0/8113.bundle.js',
    '/app/distv2.0.0/8131.bundle.js',
    '/app/distv2.0.0/8164.bundle.js',
    '/app/distv2.0.0/8178.bundle.js',
    '/app/distv2.0.0/8201.bundle.js',
    '/app/distv2.0.0/8246.bundle.js',
    '/app/distv2.0.0/8255.bundle.js',
    '/app/distv2.0.0/8330.bundle.js',
    '/app/distv2.0.0/8374.bundle.js',
    '/app/distv2.0.0/8397.bundle.js',
    '/app/distv2.0.0/8421.bundle.js',
    '/app/distv2.0.0/8429.bundle.js',
    '/app/distv2.0.0/8456.bundle.js',
    '/app/distv2.0.0/8610.bundle.js',
    '/app/distv2.0.0/8627.bundle.js',
    '/app/distv2.0.0/8683.bundle.js',
    '/app/distv2.0.0/8781.bundle.js',
    '/app/distv2.0.0/8816.bundle.js',
    '/app/distv2.0.0/8866.bundle.js',
    '/app/distv2.0.0/8881.bundle.js',
    '/app/distv2.0.0/8945.bundle.js',
    '/app/distv2.0.0/8953.bundle.js',
    '/app/distv2.0.0/8999.bundle.js',
    '/app/distv2.0.0/90.bundle.js',
    '/app/distv2.0.0/906.bundle.js',
    '/app/distv2.0.0/9064.bundle.js',
    '/app/distv2.0.0/9086.bundle.js',
    '/app/distv2.0.0/914.bundle.js',
    '/app/distv2.0.0/917.bundle.js',
    '/app/distv2.0.0/9171.bundle.js',
    '/app/distv2.0.0/9174.bundle.js',
    '/app/distv2.0.0/9197.bundle.js',
    '/app/distv2.0.0/920.bundle.js',
    '/app/distv2.0.0/9219.bundle.js',
    '/app/distv2.0.0/9353.bundle.js',
    '/app/distv2.0.0/9396.bundle.js',
    '/app/distv2.0.0/9409.bundle.js',
    '/app/distv2.0.0/9477.bundle.js',
    '/app/distv2.0.0/9517.bundle.js',
    '/app/distv2.0.0/9566.bundle.js',
    '/app/distv2.0.0/9584.bundle.js',
    '/app/distv2.0.0/9605.bundle.js',
    '/app/distv2.0.0/9631.bundle.js',
    '/app/distv2.0.0/9634.bundle.js',
    '/app/distv2.0.0/9647.bundle.js',
    '/app/distv2.0.0/965.bundle.js',
    '/app/distv2.0.0/9652.bundle.js',
    '/app/distv2.0.0/9706.bundle.js',
    '/app/distv2.0.0/9775.bundle.js',
    '/app/distv2.0.0/9777.bundle.js',
    '/app/distv2.0.0/9780.bundle.js',
    '/app/distv2.0.0/98.bundle.js',
    '/app/distv2.0.0/9803.bundle.js',
    '/app/distv2.0.0/9859.bundle.js',
    '/app/distv2.0.0/9870.bundle.js',
    '/app/distv2.0.0/9884.bundle.js',
    '/app/distv2.0.0/9910.bundle.js',
    '/app/distv2.0.0/9944.bundle.js',
    '/app/distv2.0.0/9949.bundle.js',
    '/app/distv2.0.0/9964.bundle.js',
    '/app/distv2.0.0/999.bundle.js',
    '/app/distv2.0.0/bundle.js',
    '/app/distv2.0.0/i18n-ar.bundle.js',
    '/app/distv2.0.0/i18n-bn.bundle.js',
    '/app/distv2.0.0/i18n-de.bundle.js',
    '/app/distv2.0.0/i18n-es.bundle.js',
    '/app/distv2.0.0/i18n-fr.bundle.js',
    '/app/distv2.0.0/i18n-it.bundle.js',
    '/app/distv2.0.0/i18n-km.bundle.js',
    '/app/distv2.0.0/i18n-ko.bundle.js',
    '/app/distv2.0.0/i18n-pl.bundle.js',
    '/app/distv2.0.0/i18n-pt.bundle.js',
    '/app/distv2.0.0/i18n-ru.bundle.js',
    '/app/distv2.0.0/i18n-si.bundle.js',
    '/app/distv2.0.0/i18n-sw.bundle.js',
    '/app/distv2.0.0/i18n-th.bundle.js',
    '/app/distv2.0.0/i18n-tr.bundle.js',
    '/app/distv2.0.0/i18n-uz.bundle.js',
    '/app/distv2.0.0/i18n-vi.bundle.js',
    '/app/distv2.0.0/i18n-zh-CN.bundle.js',
    '/app/distv2.0.0/i18n-zh-TW.bundle.js',
    '/app/distv2.0.0/vendors-core-js.bundle.js',
    '/app/distv2.0.0/vendors-country-state-city.bundle.js',
    '/app/distv2.0.0/vendors-lightweight-charts.bundle.js',
    '/app/distv2.0.0/vendors-qrcode.bundle.js'
];

// Install: cache assets in chunks to prevent overwhelming the browser
self.addEventListener('install', event => {
  self.skipWaiting();
  event.waitUntil(
    caches.open(CACHE_NAME).then(async cache => {
      // Split assets into chunks of 20 to avoid overwhelming the browser
      const CHUNK_SIZE = 20;
      const chunks = [];
      
      for (let i = 0; i < ASSETS_TO_CACHE.length; i += CHUNK_SIZE) {
        chunks.push(ASSETS_TO_CACHE.slice(i, i + CHUNK_SIZE));
      }
      
      // Cache each chunk sequentially with error handling
      for (const chunk of chunks) {
        await Promise.allSettled(
          chunk.map(url => 
            cache.add(url).catch(err => {
              console.warn(`Failed to cache ${url}:`, err);
              return Promise.resolve(); // Don't fail the entire installation
            })
          )
        );
        
        // Small delay between chunks to give browser breathing room
        await new Promise(resolve => setTimeout(resolve, 50));
      }
      
      console.log(`Service Worker installed. Cached ${ASSETS_TO_CACHE.length} assets.`);
    }).catch(err => {
      console.error('Service Worker installation failed:', err);
      throw err;
    })
  );
});

// Activate: delete old caches
self.addEventListener('activate', event => {
  event.waitUntil(
    caches.keys().then(keys =>
      Promise.all(
        keys.map(key => {
          if (key !== CACHE_NAME) {
            return caches.delete(key);
          }
        })
      )
    ).then(() => self.clients.claim())
  );
});

// Fetch: try cache first, fallback to network with better error handling
self.addEventListener('fetch', event => {
  const url = new URL(event.request.url);
  
  // Skip non-GET requests and API requests
  if (event.request.method !== 'GET' || url.pathname.includes('/api/')) {
    return; // Don't call event.respondWith() - let browser handle it
  }
  
  // Allow caching for:
  // 1. Same-origin requests
  // 2. Google Fonts (fonts.googleapis.com and fonts.gstatic.com)
  // 3. CDNJS (cdnjs.cloudflare.com)
  const isGoogleFont = url.hostname === 'fonts.googleapis.com' || url.hostname === 'fonts.gstatic.com';
  const isCDNJS = url.hostname === 'cdnjs.cloudflare.com';
  const isSameOrigin = url.origin === self.location.origin;
  
  if (!isSameOrigin && !isGoogleFont && !isCDNJS) {
    return; // Skip other cross-origin requests
  }
  
  // Only cache static assets (CSS, JS, images, fonts, etc.)
  event.respondWith(
    caches.match(event.request).then(response => {
      if (response) {
        return response;
      }
      
      // Clone the request because it can only be used once
      return fetch(event.request.clone()).then(fetchResponse => {
        // Check if valid response (allow 'opaque' for cross-origin fonts)
        if (!fetchResponse || fetchResponse.status !== 200 || 
            (fetchResponse.type !== 'basic' && fetchResponse.type !== 'cors')) {
          return fetchResponse;
        }
        
        // Clone the response because it can only be used once
        const responseToCache = fetchResponse.clone();
        
        // Cache the fetched resource for next time
        caches.open(CACHE_NAME).then(cache => {
          cache.put(event.request, responseToCache);
        });
        
        return fetchResponse;
      }).catch(error => {
        console.error('Fetch failed:', error);
        // Return a custom offline page or response if needed
        throw error;
      });
    })
  );
});