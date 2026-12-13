/**
 * Traditi Custom Extensions Loader
 * Separate from compiled distv* / bundle.js and preserved across core updates.
 */
(function () {
  'use strict';

  var LOADED_ATTR = 'data-tradity-ext-css';
  var EXECUTED_SLUGS = Object.create(null);

  function isSafeMode() {
    try {
      var params = new URLSearchParams(window.location.search);
      if (params.get('safe_mode') === '1') return true;
      if (window.localStorage && window.localStorage.getItem('tradity_ext_safe_mode') === '1') {
        return true;
      }
    } catch (_) {}
    return false;
  }

  function showSafeModeBanner() {
    if (document.getElementById('tradity-ext-safe-banner')) return;
    var banner = document.createElement('div');
    banner.id = 'tradity-ext-safe-banner';
    banner.className = 'tradity-ext-safe-banner';
    banner.innerHTML =
      '<span>Safe Mode: Extensions paused</span>' +
      '<button type="button" id="tradity-ext-exit-safe">Exit Safe Mode</button>' +
      '<button type="button" class="tradity-ext-safe-close" aria-label="Dismiss">&times;</button>';
    document.body.appendChild(banner);

    var exitBtn = document.getElementById('tradity-ext-exit-safe');
    if (exitBtn) {
      exitBtn.onclick = function () {
        try {
          if (window.localStorage) {
            window.localStorage.removeItem('tradity_ext_safe_mode');
          }
          var url = new URL(window.location.href);
          url.searchParams.delete('safe_mode');
          window.location.href = url.toString();
        } catch (_) {
          window.location.reload();
        }
      };
    }

    var closeBtn = banner.querySelector('.tradity-ext-safe-close');
    if (closeBtn) {
      closeBtn.onclick = function () {
        banner.remove();
      };
    }
  }

  function waitForRuntime(timeoutMs) {
    return new Promise(function (resolve) {
      if (window.TradityExt) {
        resolve(window.TradityExt);
        return;
      }
      var settled = false;
      var timer = setTimeout(function () {
        if (!settled) {
          settled = true;
          resolve(window.TradityExt || null);
        }
      }, timeoutMs || 5000);

      window.addEventListener('tradity:ext-ready', function onReady() {
        if (!settled) {
          settled = true;
          clearTimeout(timer);
          resolve(window.TradityExt);
        }
      }, { once: true });
    });
  }

  function clearInjectedStyles() {
    var existing = document.querySelectorAll('style[' + LOADED_ATTR + ']');
    existing.forEach(function (el) {
      el.remove();
    });
  }

  function injectExtensionCss(slug, css) {
    if (!css || !String(css).trim()) return;
    var selector = 'style[' + LOADED_ATTR + '="' + slug + '"]';
    var styleEl = document.querySelector(selector);
    if (!styleEl) {
      styleEl = document.createElement('style');
      styleEl.setAttribute(LOADED_ATTR, slug);
      document.head.appendChild(styleEl);
    }
    styleEl.textContent = css;
  }

  function executeExtensionJs(slug, code, runtime) {
    if (!code || !String(code).trim()) return;
    try {
      var fn = new Function('TradityExt', code);
      fn(runtime);
      EXECUTED_SLUGS[slug] = true;
    } catch (err) {
      console.error('[TradityExt] Extension "' + slug + '" failed during execution:', err);
    }
  }

  function loadLocalCustomAssets() {
    var cacheBust = Date.now();

    var existingCss = document.querySelector('link[data-tradity-ext-local-css="1"]');
    if (existingCss) existingCss.remove();
    var link = document.createElement('link');
    link.rel = 'stylesheet';
    link.setAttribute('data-tradity-ext-local-css', '1');
    link.href = 'custom/local.css?v=' + cacheBust;
    link.onerror = function () {
      link.remove();
    };
    document.head.appendChild(link);

    var existingJs = document.querySelector('script[data-tradity-ext-local-js="1"]');
    if (existingJs) existingJs.remove();
    var script = document.createElement('script');
    script.defer = true;
    script.setAttribute('data-tradity-ext-local-js', '1');
    script.src = 'custom/local.js?v=' + cacheBust;
    script.onerror = function () {
      script.remove();
    };
    document.body.appendChild(script);
  }

  async function loadExtensions(forceReload) {
    if (window.TradityExtLoader && window.TradityExtLoader.__builtin) {
      if (forceReload && typeof window.TradityExtLoader.reload === 'function') {
        return window.TradityExtLoader.reload();
      }
      return { safe_mode: isSafeMode(), count: 0 };
    }

    if (isSafeMode()) {
      console.info('[TradityExt] Safe mode active; skipping dynamic extensions.');
      if (document.body) {
        showSafeModeBanner();
      } else {
        document.addEventListener('DOMContentLoaded', showSafeModeBanner, { once: true });
      }
      return { safe_mode: true, count: 0 };
    }

    var runtime = await waitForRuntime(5000);
    if (!runtime) {
      console.warn('[TradityExt] Runtime not found; extensions not loaded.');
      return { safe_mode: false, count: 0 };
    }

    loadLocalCustomAssets();

    var baseHost = (runtime.apiHost || '/app/backend').replace(/\/+$/, '');
    var manifestUrl = baseHost + '/api/extensions/manifest';

    try {
      var res = await fetch(manifestUrl, { cache: 'no-store' });
      if (!res.ok) {
        return { safe_mode: false, count: 0 };
      }
      var data = await res.json();
      if (data && data.safe_mode) {
        showSafeModeBanner();
        return { safe_mode: true, count: 0 };
      }

      var extensions = (data && Array.isArray(data.extensions)) ? data.extensions : [];
      if (forceReload) {
        clearInjectedStyles();
        if (typeof runtime.clearSlots === 'function') {
          runtime.clearSlots();
        }
      }

      extensions.forEach(function (ext) {
        if (!ext || !ext.slug) return;
        injectExtensionCss(ext.slug, ext.style_css || '');
        if (forceReload || !EXECUTED_SLUGS[ext.slug]) {
          executeExtensionJs(ext.slug, ext.frontend_js || '', runtime);
        }
      });

      if (typeof runtime.mountSlots === 'function') {
        runtime.mountSlots(document);
      }
      if (typeof runtime.emit === 'function') {
        runtime.emit('extensions:loaded', { count: extensions.length });
      }
      return { safe_mode: false, count: extensions.length };
    } catch (err) {
      console.error('[TradityExt] Failed to load extension manifest:', err);
      return { safe_mode: false, count: 0 };
    }
  }

  window.TradityExtLoader = {
    reload: function () {
      return loadExtensions(true);
    },
    isSafeMode: isSafeMode,
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () {
      loadExtensions(false);
    });
  } else {
    loadExtensions(false);
  }
})();
