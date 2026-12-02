<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser;

/**
 * JavaScript used in pages. The files in resources/js are crawl4ai's snippets
 * (Apache-2.0, see NOTICE); the rest is written here. Every expression is
 * evaluated with Runtime.evaluate, which page CSP does not restrict.
 */
final class Scripts
{
    /** @var array<string, string> */
    private static array $cache = [];

    public static function snippet(string $name): string
    {
        if (!isset(self::$cache[$name])) {
            $file = dirname(__DIR__).'/resources/js/'.basename($name).'.js';
            $source = is_file($file) ? file_get_contents($file) : false;
            if (!is_string($source)) {
                throw new \LogicException('Missing JavaScript snippet '.$name);
            }
            self::$cache[$name] = trim($source);
        }
        return self::$cache[$name];
    }

    /** Invoke a snippet written as a function expression (`async () => {...}`). */
    public static function invoke(string $name): string
    {
        return '('.rtrim(self::snippet($name), ";\n ").')()';
    }

    /** crawl4ai js_code wrapper: the code is an async function body; errors become {success:false}. */
    public static function userScript(string $code): string
    {
        return "(async () => {\n  try {\n    return await (async () => {\n".$code."\n    })();\n  } catch (err) {\n    return { success: false, error: String(err), stack: err && err.stack ? String(err.stack) : null };\n  }\n})()";
    }

    /**
     * Classify a wait_for condition like crawl4ai's smart_wait.
     *
     * @return array{string, string} ['css'|'js'|'auto', condition]
     */
    public static function waitKind(string $condition): array
    {
        $condition = trim($condition);
        if (str_starts_with($condition, 'js:')) {
            return ['js', trim(substr($condition, 3))];
        }
        if (str_starts_with($condition, 'css:')) {
            return ['css', trim(substr($condition, 4))];
        }
        if (str_starts_with($condition, '()') || str_starts_with($condition, 'function') || str_starts_with($condition, 'async')) {
            return ['js', $condition];
        }
        return ['auto', $condition];
    }

    /** One poll of a JS wait condition (a function expression). */
    public static function jsCondition(string $function): string
    {
        return "(async () => { try { const f = (".$function."); return { ok: !!(await (typeof f === 'function' ? f() : f)) }; } catch (e) { return { error: String(e && e.message || e) }; } })()";
    }

    /** One poll of a CSS wait condition. */
    public static function cssCondition(string $selector): string
    {
        return '(() => { try { return { ok: !!document.querySelector('.self::json($selector).') }; } catch (e) { return { invalid: true, error: String(e && e.message || e) }; } })()';
    }

    public static function bodyReady(): string
    {
        return "(() => { const b = document.body; if (!b) return false; const s = getComputedStyle(b); return s.display !== 'none' && s.visibility !== 'hidden' && s.opacity !== '0'; })()";
    }

    /** Init script: remember when the DOM last changed (used to detect that client rendering settled). */
    public static function mutationClock(): string
    {
        return "(() => { if (window.__pamQuiet) return; const q = window.__pamQuiet = { t: performance.now() }; new MutationObserver(() => { q.t = performance.now(); }).observe(document, { subtree: true, childList: true, characterData: true }); })();";
    }

    /** Milliseconds since the last DOM mutation, -1 while the document is loading. */
    public static function domQuietFor(): string
    {
        return "(() => { if (document.readyState === 'loading') return -1; ".self::mutationClock()." return performance.now() - window.__pamQuiet.t; })()";
    }

    public static function imagesLoaded(): string
    {
        return "Array.from(document.images).every(img => img.complete)";
    }

    public static function dimensions(): string
    {
        return '(() => { const d = document.documentElement, b = document.body || d; return { width: Math.max(d.scrollWidth, b.scrollWidth, d.clientWidth), height: Math.max(d.scrollHeight, b.scrollHeight, d.offsetHeight, b.offsetHeight), viewport: window.innerHeight }; })()';
    }

    public static function scrollTo(int $y): string
    {
        return '(() => { window.scrollTo(0, '.$y.'); return window.scrollY; })()';
    }

    /** Final HTML with its doctype. */
    public static function html(): string
    {
        return "(() => (document.doctype ? new XMLSerializer().serializeToString(document.doctype) + '\\n' : '') + document.documentElement.outerHTML)()";
    }

    public static function flattenShadowDom(): string
    {
        return self::snippet('flatten_shadow_dom');
    }

    /** Init script that forces closed shadow roots open, so they can be serialized (crawl4ai). */
    public static function openShadowRoots(): string
    {
        return "(() => { const a = Element.prototype.attachShadow; Element.prototype.attachShadow = function (init) { return a.call(this, Object.assign({}, init, { mode: 'open' })); }; })();";
    }

    /** Replace same-origin iframes by their body content (crawl4ai process_iframes). */
    public static function inlineIframes(): string
    {
        return <<<'JS'
(() => {
  let done = 0, skipped = 0;
  Array.from(document.querySelectorAll('iframe')).forEach((iframe, i) => {
    let doc = null;
    try { doc = iframe.contentDocument; } catch (e) { doc = null; }
    if (!doc || !doc.body) { skipped++; return; }
    const div = document.createElement('div');
    div.className = 'extracted-iframe-content-' + i;
    if (iframe.src) div.setAttribute('data-src', iframe.src);
    div.innerHTML = doc.body.innerHTML;
    iframe.replaceWith(div);
    done++;
  });
  return { inlined: done, skipped: skipped };
})()
JS;
    }

    /**
     * Evaluated inside a cross-origin frame (its own session or an isolated world): inline its
     * same-origin children, then return its body HTML and URL.
     */
    public static function frameContent(): string
    {
        return '(() => { try { '.self::inlineIframes().'; } catch (e) {} '
            ."return { html: document.body ? document.body.innerHTML : '', url: location.href }; })()";
    }

    /**
     * Runtime.callFunctionOn on a cross-origin <iframe> element: replace it by a div holding the
     * frame's body HTML, like inlineIframes() does for same-origin frames.
     */
    public static function replaceFrameOwner(): string
    {
        return <<<'JS'
function (html, src) {
  let next = 0;
  document.querySelectorAll('[class^="extracted-iframe-content-"]').forEach(el => {
    const n = parseInt(el.className.replace(/^extracted-iframe-content-/, ''), 10);
    if (n >= next) next = n + 1;
  });
  const div = document.createElement('div');
  div.className = 'extracted-iframe-content-' + next;
  div.setAttribute('data-src', this.src || src || '');
  div.setAttribute('data-cross-origin', '1');
  div.innerHTML = html;
  this.replaceWith(div);
  return true;
}
JS;
    }

    /**
     * Stealth init script (crawl4ai navigator_overrider plus WebGL vendor, chrome
     * object, hardware hints, permissions).
     */
    public static function stealth(?string $locale = null): string
    {
        $languages = self::json($locale !== null ? array_values(array_unique([$locale, explode('-', $locale)[0]])) : ['en-US', 'en']);
        $overrider = str_replace('["en-US", "en"]', $languages, self::snippet('navigator_overrider'));
        return "(() => {\ntry {\n".$overrider."\n} catch (e) {}\n".<<<'JS'
try {
  Object.defineProperty(Navigator.prototype, 'webdriver', { get: () => undefined, configurable: true });
  Object.defineProperty(navigator, 'hardwareConcurrency', { get: () => 8 });
  Object.defineProperty(navigator, 'deviceMemory', { get: () => 8 });
  if (!window.chrome) { window.chrome = {}; }
  window.chrome.runtime = window.chrome.runtime || {};
  window.chrome.app = window.chrome.app || { isInstalled: false };
  if (window.outerWidth === 0) { Object.defineProperty(window, 'outerWidth', { get: () => window.innerWidth }); Object.defineProperty(window, 'outerHeight', { get: () => window.innerHeight + 85 }); }
  const patch = (proto) => {
    if (!proto) return;
    const get = proto.getParameter;
    proto.getParameter = function (p) {
      if (p === 37445) return 'Intel Inc.';
      if (p === 37446) return 'Intel Iris OpenGL Engine';
      return get.call(this, p);
    };
  };
  patch(window.WebGLRenderingContext && WebGLRenderingContext.prototype);
  patch(window.WebGL2RenderingContext && WebGL2RenderingContext.prototype);
} catch (e) {}
})();
JS;
    }

    /** Container state for virtual scroll (one step is driven from PHP). */
    public static function virtualScrollState(string $selector): string
    {
        return '(() => { const c = document.querySelector('.self::json($selector).'); if (!c) return null; return { html: c.innerHTML, top: c.scrollTop, client: c.clientHeight, height: c.scrollHeight, offset: c.offsetHeight, viewport: window.innerHeight }; })()';
    }

    public static function virtualScrollBy(string $selector, int $pixels): string
    {
        return '(() => { const c = document.querySelector('.self::json($selector).'); if (!c) return false; c.scrollTop += '.$pixels.'; return true; })()';
    }

    public static function setInnerHtml(string $selector, string $html): string
    {
        return '(() => { const c = document.querySelector('.self::json($selector).'); if (!c) return false; c.innerHTML = '.self::json($html).'; return true; })()';
    }

    /** Freeze media sizes before a viewport change for tall screenshots (crawl4ai). */
    public static function freezeMedia(bool $freeze): string
    {
        return $freeze
            ? "document.querySelectorAll('img, video, picture, svg, canvas').forEach(el => { const r = el.getBoundingClientRect(); if (r.width > 0 && r.height > 0) { el.style.setProperty('width', r.width + 'px', 'important'); el.style.setProperty('height', r.height + 'px', 'important'); el.dataset.pamFrozen = '1'; } })"
            : "document.querySelectorAll('[data-pam-frozen]').forEach(el => { el.style.removeProperty('width'); el.style.removeProperty('height'); delete el.dataset.pamFrozen; })";
    }

    public static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
