/**
 * FontMarket progressive enhancement (PRD §16.1, §27.1).
 *
 * Presentation interaction ONLY: modals, tabs, specimen controls, form feedback.
 * No business logic, no pricing, no permissions, no dataset filtering in JS
 * (FRONTEND-DATA-01/02) - all of those are server-side.
 */

(function () {
  'use strict';

  // ---- Tabs (aria-followed) ----
  document.querySelectorAll('[data-fm-tabs]').forEach(function (tabs) {
    var buttons = tabs.querySelectorAll('[data-fm-tab]');
    buttons.forEach(function (button) {
      button.addEventListener('click', function () {
        buttons.forEach(function (b) {
          b.setAttribute('aria-selected', String(b === button));
          var panel = tabs.querySelector('[data-fm-tab-panel="' + b.getAttribute('data-fm-tab') + '"]');
          if (panel) panel.classList.toggle('is-active', b === button);
        });
      });
    });
  });

  // ---- Modal (focus management + escape, WCAG 2.2 §16.4) ----
  document.querySelectorAll('[data-fm-modal]').forEach(function (modal) {
    var opener = document.querySelector('[data-fm-open="' + modal.getAttribute('data-fm-modal') + '"]');
    var closer = modal.querySelector('[data-fm-close]');

    function open() {
      modal.classList.add('is-open');
      var focusable = modal.querySelector('button, [href], input, select, textarea');
      if (focusable) focusable.focus();
    }
    function close() {
      modal.classList.remove('is-open');
      if (opener) opener.focus();
    }

    if (opener) opener.addEventListener('click', open);
    if (closer) closer.addEventListener('click', close);
    modal.addEventListener('click', function (e) {
      if (e.target === modal) close();
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && modal.classList.contains('is-open')) close();
    });
  });

  // ---- Flash auto-dismiss ----
  document.querySelectorAll('[data-fm-flash]').forEach(function (flash) {
    setTimeout(function () {
      flash.style.opacity = '0';
      setTimeout(function () {
        flash.remove();
      }, 600);
    }, 6000);
  });
})();
