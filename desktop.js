/* Tally — Desktop sync's page helpers, as The Scripts' Mac helper page has
 * them. Everything works without it; it only saves a click or a mistake. */
(function () {
  'use strict';

  // Forms that ask first: data-confirm="Are you sure…?"
  document.addEventListener('submit', function (event) {
    var question = event.target.getAttribute && event.target.getAttribute('data-confirm');
    if (question && !window.confirm(question)) event.preventDefault();
  });

  // Copy a command: data-copy="<id of the element holding it>". Quietly means
  // without a click: the browser may well refuse, and the button is still there.
  function copyFrom(button, quietly) {
    var source = document.getElementById(button.getAttribute('data-copy'));
    if (!source) return;
    var text = source.textContent.replace(/\n$/, '');
    var label = button.textContent;
    var copying = navigator.clipboard && window.isSecureContext
      ? navigator.clipboard.writeText(text)
      : new Promise(function (resolve, reject) {
          var box = document.createElement('textarea');
          box.value = text;
          box.setAttribute('readonly', '');
          box.className = 'offscreen';
          document.body.appendChild(box);
          box.select();
          var done = false;
          try { done = document.execCommand('copy'); } catch (e) { done = false; }
          document.body.removeChild(box);
          (done ? resolve : reject)();
        });
    copying.then(function () {
      button.textContent = 'Copied';
      setTimeout(function () { button.textContent = label; }, 1600);
    }, function () {
      if (quietly) return;
      button.textContent = 'Couldn’t copy';
      setTimeout(function () { button.textContent = label; }, 1600);
    });
  }

  document.addEventListener('click', function (event) {
    var button = event.target.closest && event.target.closest('[data-copy]');
    if (button) copyFrom(button, false);
  });

  // The command for this computer's system, copied as soon as it's made.
  var mac = /Mac/i.test(navigator.platform || navigator.userAgent);
  var now = document.querySelector(mac ? '[data-copy="cmd-mac"]' : '[data-copy="cmd-win"]');
  if (now && document.querySelector('[data-copy-now]')) copyFrom(now, true);
})();
