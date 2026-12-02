/* Courier Panel — आम JS: hamburger मेनू, "/" quick search, confirm, copy, auto-submit */
(function () {
  'use strict';

  var body = document.body;
  var CP = window.CP = {
    base: body.getAttribute('data-base') || '',
    csrf: body.getAttribute('data-csrf') || '',
    inrFormatter: (window.Intl && Intl.NumberFormat) ? new Intl.NumberFormat('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : null,
    /** ₹1,23,456.00 */
    inr: function (n) {
      n = Number(n) || 0;
      var neg = n < 0;
      var s = CP.inrFormatter ? CP.inrFormatter.format(Math.abs(n)) : Math.abs(n).toFixed(2);
      return (neg ? '-₹' : '₹') + s;
    },
    num: function (n, d) {
      n = Number(n) || 0;
      return (window.Intl && Intl.NumberFormat) ? new Intl.NumberFormat('en-IN', { maximumFractionDigits: d === undefined ? 3 : d }).format(n) : String(n);
    },
    /** JSON GET (सेशन खत्म हो तो लॉगिन पेज) */
    getJSON: function (url, signal) {
      return fetch(url, {
        method: 'GET', credentials: 'same-origin', signal: signal,
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'fetch' }
      }).then(function (res) {
        return res.json().catch(function () { return { status: 'error', message: 'सर्वर से सही जवाब नहीं मिला।' }; })
          .then(function (data) {
            if (res.status === 401 && data && data.login) {
              window.location.href = data.login;
            }
            if (!res.ok) {
              var err = new Error((data && data.message) || ('एरर ' + res.status));
              err.status = res.status;
              throw err;
            }
            return data;
          });
      });
    },
    /** JSON POST (CSRF header के साथ) */
    postJSON: function (url, payload) {
      return fetch(url, {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'fetch', 'X-CSRF-Token': CP.csrf },
        body: JSON.stringify(payload || {})
      }).then(function (res) { return res.json(); });
    },
    el: function (tag, cls, text) {
      var e = document.createElement(tag);
      if (cls) { e.className = cls; }
      if (text !== undefined && text !== null) { e.textContent = String(text); }
      return e;
    }
  };

  // ---------- Hamburger मेनू ----------
  var toggle = document.getElementById('navToggle');
  var overlay = document.getElementById('navOverlay');
  function setNav(open) {
    body.classList.toggle('nav-open', open);
    if (toggle) { toggle.setAttribute('aria-expanded', open ? 'true' : 'false'); }
    if (overlay) { overlay.hidden = !open; }
  }
  if (toggle) {
    toggle.addEventListener('click', function () { setNav(!body.classList.contains('nav-open')); });
  }
  if (overlay) {
    overlay.addEventListener('click', function () { setNav(false); });
  }

  // ---------- "/" से quick search ----------
  var qs = document.getElementById('quickSearch');
  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape') { setNav(false); }
    if (ev.key !== '/' || ev.ctrlKey || ev.metaKey || ev.altKey) { return; }
    var t = ev.target;
    var tag = t && t.tagName ? t.tagName.toLowerCase() : '';
    if (tag === 'input' || tag === 'textarea' || tag === 'select' || (t && t.isContentEditable)) { return; }
    var target = qs || document.getElementById('f_q');
    if (target) {
      ev.preventDefault();
      target.focus();
      target.select();
    }
  });
  if (qs) {
    qs.form.addEventListener('submit', function (ev) {
      if (!qs.value.trim()) { ev.preventDefault(); }
    });
  }

  // ---------- confirm वाले फॉर्म ----------
  document.addEventListener('submit', function (ev) {
    var f = ev.target;
    if (f && f.getAttribute && f.hasAttribute('data-confirm')) {
      if (!window.confirm(f.getAttribute('data-confirm'))) {
        ev.preventDefault();
        return;
      }
    }
    // डबल-सबमिट रोकें
    if (f && f.method && f.method.toLowerCase() === 'post' && !ev.defaultPrevented) {
      window.setTimeout(function () {
        Array.prototype.forEach.call(f.querySelectorAll('button[type=submit]'), function (b) { b.disabled = true; });
      }, 0);
    }
  });

  // ---------- बदलते ही submit ----------
  Array.prototype.forEach.call(document.querySelectorAll('.js-autosubmit'), function (s) {
    s.addEventListener('change', function () { if (s.form) { s.form.submit(); } });
  });

  // ---------- कॉपी बटन ----------
  Array.prototype.forEach.call(document.querySelectorAll('.js-copy'), function (b) {
    b.addEventListener('click', function () {
      var input = document.getElementById(b.getAttribute('data-target'));
      if (!input) { return; }
      input.select();
      var done = function () { b.textContent = 'कॉपी हो गया ✓'; };
      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(input.value).then(done, function () { document.execCommand('copy'); done(); });
      } else {
        document.execCommand('copy');
        done();
      }
    });
  });
})();
