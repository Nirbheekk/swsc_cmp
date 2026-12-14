'use strict';

document.addEventListener('submit', function (event) {
  var form = event.target;
  if (!(form instanceof HTMLFormElement)) {
    return;
  }
  var message = form.getAttribute('data-confirm');
  if (message && !window.confirm(message)) {
    event.preventDefault();
  }
});

document.addEventListener('click', function (event) {
  var target = event.target;
  if (!(target instanceof Element)) {
    return;
  }
  var btn = target.closest('[data-copy-target]');
  if (!btn) {
    return;
  }
  var selector = btn.getAttribute('data-copy-target');
  if (!selector) {
    return;
  }
  var sourceEl = document.querySelector(selector);
  if (!sourceEl || !navigator.clipboard) {
    return;
  }
  var text = (sourceEl.textContent || '').trim();
  if (!text) {
    return;
  }
  navigator.clipboard.writeText(text).then(function () {
    var original = btn.textContent;
    btn.textContent = 'Copied';
    window.setTimeout(function () {
      btn.textContent = original;
    }, 1500);
  }).catch(function () {
    // Clipboard unavailable; ignore silently
  });
});
