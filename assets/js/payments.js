/* पेमेंट फॉर्म: कस्टमर चुनते ही उसका लाइव बैलेंस (AJAX) */
(function () {
  'use strict';
  var form = document.getElementById('paymentForm');
  if (!form) { return; }
  var CP = window.CP;
  var sel = form.querySelector('.js-balance-customer');
  var box = document.getElementById('liveBalance');
  var endpoint = form.getAttribute('data-balance');
  if (!sel || !box) { return; }

  function show() {
    box.textContent = '';
    if (!sel.value) { return; }
    box.textContent = 'बैलेंस लोड हो रहा है…';
    CP.getJSON(endpoint + '?customer_id=' + encodeURIComponent(sel.value)).then(function (d) {
      box.textContent = '';
      box.appendChild(document.createTextNode('मौजूदा बैलेंस: '));
      var b = CP.el('strong', d.net > 0 ? 'bal-pos' : (d.net < 0 ? 'bal-neg' : 'bal-zero'), CP.inr(d.net) + ' — ' + d.label);
      b.id = 'liveBalanceValue';
      box.appendChild(b);
      box.appendChild(CP.el('div', 'muted small', d.text));
    }).catch(function (e) {
      box.textContent = 'बैलेंस नहीं मिल सका: ' + e.message;
    });
  }
  sel.addEventListener('change', show);
  show();
})();
