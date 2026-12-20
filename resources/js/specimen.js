/**
 * Interactive specimen control (CAT-005: text, size, line-height, alignment
 * editable by the visitor; master files are never touched - client-side
 * preview only, server ships @font-face preview assets when permitted).
 *
 * §6.12 engagement beacon: the FIRST interaction with each control kind
 * (text / size / line_height / align) fires ONE fire-and-forget POST to
 * /catalog/specimens/interaction (catalog.specimen_interacted) - an
 * interaction signal, not keystroke telemetry. The beacon is best-effort:
 * network or server failure is silently dropped (analytics may never
 * break the storefront). The page embeds the CSRF hash + endpoint +
 * product id on the section root (data-product-id / data-endpoint /
 * data-csrf); Security::$tokenRandomize = false keeps the token stable
 * for the session, so the embedded value stays valid.
 */

(function () {
  'use strict';

  document.querySelectorAll('[data-fm-specimen]').forEach(function (root) {
    var preview = root.querySelector('[data-fm-specimen-preview]');
    if (!preview) return;

    var input = root.querySelector('[data-fm-specimen-text]');
    var size = root.querySelector('[data-fm-specimen-size]');
    var lineHeight = root.querySelector('[data-fm-specimen-leading]');
    var align = root.querySelector('[data-fm-specimen-align]');

    // §6.12 beacon: at most ONE call per control kind per page view.
    var endpoint = root.dataset.endpoint || '';
    var csrf = root.dataset.csrf || '';
    var productId = root.dataset.productId || '';
    var sent = {};

    function beacon(kind) {
      if (sent[kind] || !endpoint || !productId) return;
      sent[kind] = true;

      try {
        var body = new URLSearchParams();
        body.set('product_id', String(productId));
        body.set('kind', kind);

        fetch(endpoint, {
          method: 'POST',
          headers: { 'X-CSRF-TOKEN': csrf },
          body: body.toString(),
          credentials: 'same-origin',
          keepalive: true
        }).catch(function () {
          /* best-effort by contract: drop silently */
        });
      } catch (e) {
        /* best-effort by contract: drop silently */
      }
    }

    if (input) {
      input.addEventListener('input', function () {
        preview.textContent = input.value || preview.dataset.initial || '';
        beacon('text');
      });
    }

    if (size) {
      size.addEventListener('input', function () {
        preview.style.fontSize = size.value + 'px';
        root.querySelector('[data-fm-specimen-size-value]').textContent = size.value + 'px';
        beacon('size');
      });
    }

    if (lineHeight) {
      lineHeight.addEventListener('input', function () {
        preview.style.lineHeight = lineHeight.value;
        beacon('line_height');
      });
    }

    if (align) {
      align.addEventListener('change', function () {
        preview.style.textAlign = align.value;
        beacon('align');
      });
    }
  });
})();
