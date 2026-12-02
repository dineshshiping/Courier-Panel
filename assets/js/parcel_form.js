/* पार्सल फॉर्म: लाइव वेट कैलकुलेशन, COD/स्टेटस तारीख फील्ड दिखाना-छिपाना */
(function () {
  'use strict';
  var form = document.getElementById('parcelForm');
  if (!form) { return; }
  var $ = function (id) { return document.getElementById(id); };
  var out = $('weightCalc');
  var divB2c = parseInt(form.getAttribute('data-div-b2c'), 10) || 5000;
  var divB2b = parseInt(form.getAttribute('data-div-b2b'), 10) || 5000;

  /** "1.2", "1.2kg", "500g" -> kg (सर्वर जैसा नियम) */
  function parseKg(v) {
    v = String(v || '').trim().toLowerCase().replace(',', '.');
    if (v === '') { return 0; }
    var m = v.match(/^(\d+(?:\.\d+)?|\.\d+)\s*(kg|kgs|kilo|kilos|kilogram|kilograms|g|gm|gms|gram|grams|gr|grm)?$/);
    if (!m) { return NaN; }
    var n = parseFloat(m[1]);
    if (m[2] && m[2].charAt(0) === 'g') { n = n / 1000; }
    return n;
  }
  function num(v) {
    v = String(v || '').trim().toLowerCase().replace(/cm$/, '').trim();
    if (v === '') { return 0; }
    return /^\d+(\.\d+)?$/.test(v) ? parseFloat(v) : NaN;
  }
  function r3(n) { return Math.round(n * 1000) / 1000; }
  function fmt(n) { return String(r3(n)); }

  function calc() {
    var type = $('shipment_type').value;
    var defDiv = type === 'B2B' ? divB2b : divB2c;
    var divInput = $('vol_divisor');
    divInput.placeholder = String(defDiv);
    var div = divInput.value.trim() === '' ? defDiv : parseInt(divInput.value, 10);
    var actual = parseKg($('actual_weight').value);
    var l = num($('length_cm').value), w = num($('width_cm').value), h = num($('height_cm').value);
    out.textContent = '';
    if (isNaN(actual) || isNaN(l) || isNaN(w) || isNaN(h) || !(div > 0)) {
      out.appendChild(document.createTextNode('वेट या नाप सही नहीं है (जैसे 1.5, 1.5kg, 500g; नाप cm में)।'));
      return;
    }
    var vol = (l > 0 && w > 0 && h > 0) ? r3((l * w * h) / div) : 0;
    actual = r3(actual);
    var isVol = vol > actual;
    var charged = isVol ? vol : actual;
    var parts = [
      'Actual: ' + fmt(actual) + ' kg',
      'Volumetric: ' + fmt(vol) + ' kg' + (vol > 0 ? ' (' + l + '×' + w + '×' + h + ' ÷ ' + div + ')' : ''),
      'Charged: ' + fmt(charged) + ' kg'
    ];
    out.appendChild(document.createTextNode(parts.join('  |  ') + '  —  '));
    var b = document.createElement('span');
    b.className = 'basis ' + (isVol ? 'vol' : 'act');
    b.id = 'weightBasisLabel';
    b.textContent = isVol ? 'Volumetric Weight लगा' : 'Actual Weight लगा';
    out.appendChild(b);
  }

  function toggleFields() {
    var cod = $('payment_type').value === 'COD';
    $('codWrap').hidden = !cod;
    if (!cod) { $('cod_amount').value = ''; }
    var st = $('status').value;
    $('statusDateWrap').hidden = !(st === 'Delivered' || st === 'RTO');
  }

  ['actual_weight', 'length_cm', 'width_cm', 'height_cm', 'vol_divisor'].forEach(function (id) {
    $(id).addEventListener('input', calc);
  });
  $('shipment_type').addEventListener('change', calc);
  $('payment_type').addEventListener('change', toggleFields);
  $('status').addEventListener('change', toggleFields);
  toggleFields();
  calc();
})();
