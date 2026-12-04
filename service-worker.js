const CACHE_NAME = 'traditi-v2.0.31';
const ASSETS_TO_CACHE = [
    '/static/css/distv2.0.31/my-styles.css',
    '/static/css/8c46555d9d35333a.css',
    '/static/css/52691ad4581ef084.css',
    '/static/css/d919e8d3191664cf.css',
    '/static/css/dde5e38c0aeb369d.css',
    '/static/css/f9a305572415850c.css',
    '/static/css/raven-hotfix.css',
    '/static/fonts/83afe278b6a6bb3c-s.p.2bn3s6zvc0dyp.woff2',
    '/static/fonts/0bcb14a778645c1f-s.80192c65.woff2',
    '/static/fonts/1bffadaabf893a1e-s.3-6t-g6q0vh0a.woff22',
    '/static/fonts/2bbe8d2671613f1f-s.0k62hbripvv8p.woff2',
    '/static/fonts/2c55a0e60120577a-s.0-dom-5bn10r2.woff2',
    '/static/fonts/3fd1b3eda9c5392f-s.2ae7fa5d.woff2',
    '/static/fonts/6ae070eaf7847c89-s.a5cdf1ce.woff2',
    '/static/fonts/9c72aa0f40e4eef8-s.1y4-pdgsjb-pw.woff2',
    '/static/fonts/14a9d8930cac1a04-s.84f01aea.woff2',
    '/static/fonts/83afe278b6a6bb3c-s.p.2bn3s6zvc0dyp.woff2',
    '/static/fonts/5476f68d60460930-s.2uwcyprjm3xu3.woff2',
    '/static/fonts/ad66f9afd8947f86-s.3lvt2whj97whp.woff2',
    '/static/fonts/cacc9745706895a8-s.7e35873a.woff2',
    '/static/fonts/Inter_variable-s.p.3-6ru9ha9le20.woff2',
    '/static/images/404.webp',
    '/static/library/i18nextHttpBackend.min.js',
    '/static/library/i18next.min.js',
    '/',
    '/index.html',
    '/distv2.0.31/107.bundle.js',
    '/distv2.0.31/12.bundle.js',
    '/distv2.0.31/145.bundle.js',
    '/distv2.0.31/172.bundle.js',
    '/distv2.0.31/200.bundle.js',
    '/distv2.0.31/205.bundle.js',
    '/distv2.0.31/210.bundle.js',
    '/distv2.0.31/227.bundle.js',
    '/distv2.0.31/233.bundle.js',
    '/distv2.0.31/244.bundle.js',
    '/distv2.0.31/250.bundle.js',
    '/distv2.0.31/260.bundle.js',
    '/distv2.0.31/266.bundle.js',
    '/distv2.0.31/283.bundle.js',
    '/distv2.0.31/286.bundle.js',
    '/distv2.0.31/3.bundle.js',
    '/distv2.0.31/301.bundle.js',
    '/distv2.0.31/323.bundle.js',
    '/distv2.0.31/393.bundle.js',
    '/distv2.0.31/480.bundle.js',
    '/distv2.0.31/484.bundle.js',
    '/distv2.0.31/488.bundle.js',
    '/distv2.0.31/533.bundle.js',
    '/distv2.0.31/549.bundle.js',
    '/distv2.0.31/580.bundle.js',
    '/distv2.0.31/59.bundle.js',
    '/distv2.0.31/593.bundle.js',
    '/distv2.0.31/654.bundle.js',
    '/distv2.0.31/659.bundle.js',
    '/distv2.0.31/670.bundle.js',
    '/distv2.0.31/690.bundle.js',
    '/distv2.0.31/720.bundle.js',
    '/distv2.0.31/748.bundle.js',
    '/distv2.0.31/75.bundle.js',
    '/distv2.0.31/754.bundle.js',
    '/distv2.0.31/769.bundle.js',
    '/distv2.0.31/793.bundle.js',
    '/distv2.0.31/819.bundle.js',
    '/distv2.0.31/838.bundle.js',
    '/distv2.0.31/841.bundle.js',
    '/distv2.0.31/849.bundle.js',
    '/distv2.0.31/891.bundle.js',
    '/distv2.0.31/900.bundle.js',
    '/distv2.0.31/939.bundle.js',
    '/distv2.0.31/971.bundle.js',
    '/distv2.0.31/994.bundle.js',
    '/distv2.0.31/bundle.js'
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