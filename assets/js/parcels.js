/* पार्सल लिस्ट: AJAX लोड, फिल्टर, debounce सर्च, हाइलाइट (HTML सुरक्षित), पेज, URL में फिल्टर, export लिंक */
(function () {
  'use strict';
  var form = document.getElementById('parcelFilters');
  if (!form) { return; }
  var CP = window.CP;
  var endpoint = form.getAttribute('data-endpoint');
  var exportBase = form.getAttribute('data-export');
  var isAdmin = form.getAttribute('data-admin') === '1';
  var editBase = form.getAttribute('data-edit');
  var rowsEl = document.getElementById('parcelRows');
  var totalsEl = document.getElementById('parcelTotals');
  var pagerEl = document.getElementById('parcelPager');
  var pageInput = document.getElementById('f_page');
  var qInput = document.getElementById('f_q');
  var cols = isAdmin ? 10 : 8;
  var controller = null;
  var timer = null;

  function params(includePage) {
    var p = new URLSearchParams();
    var fd = new FormData(form);
    fd.forEach(function (v, k) {
      v = String(v).trim();
      if (v === '' || k === '_csrf') { return; }
      if (k === 'page' && (!includePage || v === '1')) { return; }
      if (k === 'per_page' && v === '50') { return; }
      p.append(k, v);
    });
    return p;
  }

  /** टेक्स्ट में मिला हुआ शब्द <mark> में — सिर्फ textContent, कोई innerHTML नहीं */
  function highlight(text, q, digits) {
    var frag = document.createDocumentFragment();
    text = text === null || text === undefined ? '' : String(text);
    var needles = [];
    if (q) { needles.push(q.toLowerCase()); }
    if (digits && digits.length >= 4 && digits !== q) { needles.push(digits); }
    if (!needles.length || !text) {
      frag.appendChild(document.createTextNode(text));
      return frag;
    }
    var lower = text.toLowerCase();
    var pos = 0;
    while (pos < text.length) {
      var best = -1;
      var len = 0;
      needles.forEach(function (n) {
        var i = lower.indexOf(n, pos);
        if (i !== -1 && (best === -1 || i < best)) { best = i; len = n.length; }
      });
      if (best === -1) { break; }
      if (best > pos) { frag.appendChild(document.createTextNode(text.slice(pos, best))); }
      var m = document.createElement('mark');
      m.textContent = text.slice(best, best + len);
      frag.appendChild(m);
      pos = best + len;
    }
    if (pos < text.length) { frag.appendChild(document.createTextNode(text.slice(pos))); }
    return frag;
  }

  function searchDigits(q) {
    var d = (q || '').replace(/\D+/g, '');
    if (d.length === 12 && d.indexOf('91') === 0) { d = d.slice(2); } else if (d.length === 11 && d[0] === '0') { d = d.slice(1); }
    return d;
  }

  function td(label, cls) {
    var c = CP.el('td', cls || '');
    c.setAttribute('data-label', label);
    return c;
  }

  function line(parent, frag, cls) {
    var d = CP.el('div', cls || '');
    d.appendChild(frag);
    parent.appendChild(d);
  }

  function render(data) {
    var q = (data.q || '').trim();
    var digits = searchDigits(q);
    rowsEl.textContent = '';
    if (!data.rows.length) {
      var tr0 = document.createElement('tr');
      var c0 = CP.el('td', 'empty', 'कोई पार्सल नहीं मिला।');
      c0.colSpan = cols;
      tr0.appendChild(c0);
      rowsEl.appendChild(tr0);
    }
    data.rows.forEach(function (r) {
      var tr = document.createElement('tr');
      var c;

      c = td('बुकिंग');
      c.textContent = r.booking_date;
      tr.appendChild(c);

      c = td('AWB / ऑर्डर');
      var awbWrap = CP.el('div');
      if (isAdmin && r.id) {
        var a = CP.el('a');
        a.href = editBase + '?id=' + encodeURIComponent(r.id);
        a.appendChild(highlight(r.awb, q));
        awbWrap.appendChild(a);
      } else {
        var b = CP.el('strong');
        b.appendChild(highlight(r.awb, q));
        awbWrap.appendChild(b);
      }
      c.appendChild(awbWrap);
      if (r.order_id) { line(c, highlight(r.order_id, q), 'muted small'); }
      tr.appendChild(c);

      if (isAdmin) {
        c = td('कस्टमर');
        line(c, highlight(r.customer_code, q));
        line(c, highlight(r.company_name || r.customer_name, q), 'muted small');
        tr.appendChild(c);
      }

      c = td('प्राप्तकर्ता');
      var info = CP.el('div');
      info.appendChild(highlight(r.receiver_name, q));
      c.appendChild(info);
      if (r.receiver_mobile) { line(c, highlight(r.receiver_mobile, q, digits), 'small'); }
      var place = [r.receiver_city, r.receiver_pincode].filter(Boolean).join(' - ');
      if (place) { line(c, highlight(place, q), 'muted small'); }
      if (r.remarks) { line(c, highlight(r.remarks, q), 'muted small'); }
      tr.appendChild(c);

      c = td('कोरियर');
      line(c, highlight(r.courier, q));
      c.appendChild(CP.el('small', 'muted', r.shipment_type));
      tr.appendChild(c);

      c = td('स्टेटस');
      var badgeCls = { 'Booked': 'b-booked', 'In-Transit': 'b-transit', 'Delivered': 'b-delivered', 'RTO': 'b-rto' }[r.status] || '';
      c.appendChild(CP.el('span', 'badge ' + badgeCls, r.status));
      if (r.status_date) { c.appendChild(CP.el('div', 'muted small', r.status_date)); }
      tr.appendChild(c);

      c = td('COD', 'num');
      if (r.payment_type === 'COD') { c.textContent = CP.inr(r.cod_amount); } else { c.appendChild(CP.el('span', 'muted', 'Prepaid')); }
      tr.appendChild(c);

      c = td('वेट', 'num');
      c.appendChild(CP.el('div', '', CP.num(r.charged_weight) + ' kg'));
      c.appendChild(CP.el('div', 'small ' + (r.weight_basis === 'Volumetric' ? 'basis-vol' : 'basis-act'), r.basis_label));
      c.title = 'Actual ' + CP.num(r.actual_weight) + ' kg, Volumetric ' + CP.num(r.volumetric_weight) + ' kg';
      tr.appendChild(c);

      c = td('चार्ज', 'num');
      c.textContent = CP.inr(r.total_charge);
      c.title = 'डिलीवरी ' + CP.inr(r.delivery_charge) + ' + अन्य ' + CP.inr(r.other_charge) + (r.status === 'RTO' ? ' + RTO ' + CP.inr(r.rto_charge) : '');
      tr.appendChild(c);

      if (isAdmin) {
        c = td('');
        var ed = CP.el('a', 'btn btn-sm', 'एडिट');
        ed.href = editBase + '?id=' + encodeURIComponent(r.id);
        c.appendChild(ed);
        tr.appendChild(c);
      }
      rowsEl.appendChild(tr);
    });

    // कुल
    var t = data.totals;
    totalsEl.textContent = '';
    [['पार्सल', CP.num(t.count, 0)], ['कुल COD', CP.inr(t.cod_total)], ['डिलीवर COD', CP.inr(t.cod_delivered)],
      ['कोरियर चार्ज', CP.inr(t.charges)], ['Charged Weight', CP.num(t.weight) + ' kg']].forEach(function (x) {
      var s = CP.el('span', '', x[0] + ': ');
      s.appendChild(CP.el('b', '', x[1]));
      totalsEl.appendChild(s);
    });

    // पेज
    pagerEl.textContent = '';
    if (data.pages > 1) {
      var addBtn = function (label, page, current) {
        var btn = CP.el(current ? 'span' : 'button', current ? 'current' : '', label);
        if (!current) {
          btn.type = 'button';
          btn.addEventListener('click', function () { pageInput.value = page; load(true); window.scrollTo(0, 0); });
        }
        pagerEl.appendChild(btn);
      };
      if (data.page > 1) { addBtn('« पिछला', data.page - 1, false); }
      var start = Math.max(1, data.page - 2);
      var end = Math.min(data.pages, data.page + 2);
      if (start > 1) { addBtn('1', 1, false); if (start > 2) { pagerEl.appendChild(CP.el('span', 'muted', '…')); } }
      for (var i = start; i <= end; i++) { addBtn(String(i), i, i === data.page); }
      if (end < data.pages) { if (end < data.pages - 1) { pagerEl.appendChild(CP.el('span', 'muted', '…')); } addBtn(String(data.pages), data.pages, false); }
      if (data.page < data.pages) { addBtn('अगला »', data.page + 1, false); }
      pagerEl.appendChild(CP.el('span', 'muted', 'पेज ' + data.page + ' / ' + data.pages));
    }
  }

  function updateExportLinks() {
    var p = params(false);
    ['xlsx', 'csv'].forEach(function (fmt) {
      var a = document.getElementById(fmt === 'xlsx' ? 'exportXlsx' : 'exportCsv');
      if (!a) { return; }
      var ep = new URLSearchParams(p.toString());
      ep.delete('per_page');
      ep.set('format', fmt);
      a.href = exportBase + '?' + ep.toString();
    });
  }

  function load(keepPage) {
    if (!keepPage) { pageInput.value = '1'; }
    var p = params(true);
    var qsUrl = p.toString();
    try { window.history.replaceState(null, '', window.location.pathname + (qsUrl ? '?' + qsUrl : '')); } catch (e) { /* ignore */ }
    updateExportLinks();
    if (controller) { controller.abort(); }
    controller = window.AbortController ? new AbortController() : null;
    rowsEl.setAttribute('aria-busy', 'true');
    CP.getJSON(endpoint + '?' + qsUrl, controller ? controller.signal : undefined).then(function (data) {
      rowsEl.removeAttribute('aria-busy');
      render(data);
    }).catch(function (err) {
      if (err && err.name === 'AbortError') { return; }
      rowsEl.removeAttribute('aria-busy');
      rowsEl.textContent = '';
      var tr = document.createElement('tr');
      var c = CP.el('td', 'empty', 'लिस्ट लोड नहीं हुई: ' + (err && err.message ? err.message : 'नेटवर्क एरर'));
      c.colSpan = cols;
      tr.appendChild(c);
      rowsEl.appendChild(tr);
    });
  }

  form.addEventListener('submit', function (ev) { ev.preventDefault(); load(false); });
  form.addEventListener('change', function (ev) {
    if (ev.target === qInput) { return; }
    load(false);
  });
  if (qInput) {
    qInput.addEventListener('input', function () {
      window.clearTimeout(timer);
      timer = window.setTimeout(function () { load(false); }, 350);
    });
  }
  var reset = document.getElementById('f_reset');
  if (reset) {
    reset.addEventListener('click', function (ev) {
      ev.preventDefault();
      Array.prototype.forEach.call(form.elements, function (el) {
        if (el.name === 'per_page') { el.value = '50'; } else if (el.tagName === 'SELECT') { el.selectedIndex = 0; } else if (el.type !== 'hidden' && el.type !== 'submit') { el.value = ''; }
      });
      load(false);
    });
  }
  load(true);
})();
