/**
 * Interactive specimen control (CAT-005: text, size, line-height, alignment
 * editable by the visitor; master files are never touched - client-side
 * preview only, server ships @font-face preview assets when permitted).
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

    if (input) {
      input.addEventListener('input', function () {
        preview.textContent = input.value || preview.dataset.initial || '';
      });
    }

    if (size) {
      size.addEventListener('input', function () {
        preview.style.fontSize = size.value + 'px';
        root.querySelector('[data-fm-specimen-size-value]').textContent = size.value + 'px';
      });
    }

    if (lineHeight) {
      lineHeight.addEventListener('input', function () {
        preview.style.lineHeight = lineHeight.value;
      });
    }

    if (align) {
      align.addEventListener('change', function () {
        preview.style.textAlign = align.value;
      });
    }
  });
})();
