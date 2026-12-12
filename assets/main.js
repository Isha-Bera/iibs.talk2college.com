(function () {
  'use strict';

  // ---- Capture ad attribution (gclid + UTMs), persist for the session ----
  var KEYS = ['gclid', 'gbraid', 'wbraid', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];
  var params = new URLSearchParams(location.search);
  var attr = {};
  try { attr = JSON.parse(sessionStorage.getItem('iibs_attr') || '{}'); } catch (e) {}
  KEYS.forEach(function (k) { if (params.get(k)) attr[k] = params.get(k); });
  try { sessionStorage.setItem('iibs_attr', JSON.stringify(attr)); } catch (e) {}

  var loadedAt = Date.now();
  var leadId = (Math.random().toString(36).slice(2, 8) + Date.now().toString(36).slice(-6)).toUpperCase();

  function setHidden(form, name, value) {
    var el = form.elements[name];
    if (!el) {
      el = document.createElement('input');
      el.type = 'hidden';
      el.name = name;
      form.appendChild(el);
    }
    el.value = value;
  }

  function fillHidden(form) {
    KEYS.forEach(function (k) { setHidden(form, k, attr[k] || ''); });
    setHidden(form, 'page_url', location.href);
    setHidden(form, 'referrer', document.referrer || '');
    setHidden(form, 'lead_id', leadId);
    setHidden(form, 'partial', '0');
  }

  function track(name, extra) {
    try {
      if (window.gtag) window.gtag('event', name, extra || {});
      if (window.dataLayer) window.dataLayer.push(Object.assign({ event: name }, extra || {}));
    } catch (e) {}
  }

  function validateStep1(f) {
    if (f.name.value.trim().length < 2) return { el: f.name, text: 'Please enter your name.' };
    if (!/^[6-9]\d{9}$/.test(f.phone.value)) return { el: f.phone, text: 'Enter a valid 10-digit mobile number.' };
    if (f.consent && f.consent.type === 'checkbox' && !f.consent.checked) return { el: f.consent, text: 'Please tick the consent box to continue.' };
    return null;
  }

  function validateStep2(f) {
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(f.email.value.trim())) return { el: f.email, text: 'Enter a valid email address.' };
    if (f.city.value.trim().length < 2) return { el: f.city, text: 'Please enter your city.' };
    if (!f.program.value) return { el: f.program, text: 'Please choose a program.' };
    return null;
  }

  // ---- Brochure downloads: a PDF unlocks only after the form is submitted (the server enforces it) ----
  var DOCS = { brochure: 'Placement Brochure', nextgen: 'PGDM NextGen', mba: 'MBA Prime Program', pgdm: 'PGDM Prime' };
  var wantedDoc = '';

  function unlocked() { return /(?:^|;\s*)iibs_unlocked=1/.test(document.cookie); }

  // Take the student to the top form and say why
  function askForDetails(doc) {
    var card = document.getElementById('enquire');
    if (!card || !Object.prototype.hasOwnProperty.call(DOCS, doc)) return;
    wantedDoc = doc;
    var note = card.querySelector('.dl-note');
    if (note) {
      note.textContent = '🔒 Fill this short form to download the ' + DOCS[doc] + (doc === 'brochure' ? '.' : ' PDF.');
      note.hidden = false;
    }
    card.classList.add('is-asking');
    var sel = card.querySelector('select[name=program]');
    if (sel && doc !== 'brochure') sel.value = DOCS[doc];
    card.scrollIntoView({ behavior: 'smooth', block: 'start' });
    var field = card.querySelector('.step:not([hidden]) input:not([type=checkbox])');
    if (field) field.focus({ preventScroll: true });
  }

  // ---- Fee table: the lower half stays blurred until the student has filled the form ----
  var feeTable = document.querySelector('table.fees[data-fees-lock]');
  var wantedFees = false;
  function unlockFees() {
    if (!feeTable) return;
    feeTable.classList.remove('is-locked');
    feeTable.removeAttribute('data-fees-lock');
  }
  if (feeTable) {
    if (unlocked()) unlockFees();
    else document.querySelectorAll('a[data-unlock=fees]').forEach(function (a) {
      a.addEventListener('click', function (ev) {
        ev.preventDefault();
        var card = document.getElementById('enquire');
        if (!card) return;
        wantedFees = true; wantedDoc = '';
        var note = card.querySelector('.dl-note');
        if (note) { note.textContent = '\uD83D\uDD12 Fill this short form to see the full fee details.'; note.hidden = false; }
        card.classList.add('is-asking');
        card.scrollIntoView({ behavior: 'smooth', block: 'start' });
        var field = card.querySelector('.step:not([hidden]) input:not([type=checkbox])');
        if (field) field.focus({ preventScroll: true });
        track('unlock_fees_click');
      });
    });
  }

  // After submitting, the thank-you page puts the PDF they asked for first
  function thankYouUrl(program) {
    var doc = wantedFees ? 'fees' : wantedDoc || Object.keys(DOCS).filter(function (k) { return DOCS[k] === program; })[0] || 'brochure';
    var q = new URLSearchParams(location.search);
    q.set('doc', doc);
    return 'thank-you?' + q.toString();
  }

  document.querySelectorAll('a[data-doc]').forEach(function (a) {
    a.addEventListener('click', function (ev) {
      var doc = a.getAttribute('data-doc');
      if (unlocked()) return track('brochure_download', { doc: doc });   // already filled: the link downloads
      ev.preventDefault();
      askForDetails(doc);
    });
  });

  // download.php sends locked visitors back here with ?doc=...
  if (params.get('doc') && !unlocked()) askForDetails(params.get('doc'));

  // ---- Forms ----
  document.querySelectorAll('form.lead-form').forEach(function (form) {
    fillHidden(form);

    var multi = form.hasAttribute('data-steps');
    var card = form.closest('.formcard');
    var started = false;
    var current = 1;

    form.addEventListener('focusin', function () {
      if (!started) { started = true; track('form_start'); }
    });

    // Mobile: digits only. A pasted "+91 98765 43210" or "098765 43210" is cleaned to the 10 digits.
    var phone = form.elements.phone;
    if (phone) phone.addEventListener('input', function () {
      var d = phone.value.replace(/\D/g, '');
      if (d.length === 12 && d.indexOf('91') === 0) d = d.slice(2);        // +91 98765 43210
      else if (d.length === 11 && d.charAt(0) === '0') d = d.slice(1);   // 098765 43210
      phone.value = d.slice(0, 10);
    });

    // The red error state clears as soon as the student starts correcting the field
    form.addEventListener('input', function (ev) {
      var el = ev.target;
      if (!el.classList || !el.classList.contains('invalid')) return;
      el.classList.remove('invalid');
      el.removeAttribute('aria-invalid');
      form.querySelectorAll('.form-msg').forEach(function (m) { m.textContent = ''; });
    });
    form.addEventListener('change', function (ev) {
      var el = ev.target;
      if (el.classList && el.classList.contains('invalid')) {
        el.classList.remove('invalid');
        el.removeAttribute('aria-invalid');
        form.querySelectorAll('.form-msg').forEach(function (m) { m.textContent = ''; });
      }
    });

    function msgEl() {
      return form.querySelector('.step:not([hidden]) .form-msg') || form.querySelector('.form-msg');
    }
    function fail(err) {
      var m = msgEl();
      if (m) m.textContent = err.text;
      err.el.classList.add('invalid');
      err.el.setAttribute('aria-invalid', 'true');
      err.el.focus();
    }
    function reset() {
      form.querySelectorAll('.form-msg').forEach(function (m) { m.textContent = ''; });
      form.querySelectorAll('.invalid').forEach(function (n) { n.classList.remove('invalid'); n.removeAttribute('aria-invalid'); });
    }
    function stamp() {
      form.elements.ts.value = Math.round((Date.now() - loadedAt) / 1000);
    }

    // Step 1 -> save what we have (name + mobile) right away, then show step 2
    function goStep2() {
      reset();
      var err = validateStep1(form.elements);
      if (err) return fail(err);

      stamp();
      setHidden(form, 'partial', '1');
      try {
        fetch(form.action, {
          method: 'POST',
          body: new FormData(form),
          keepalive: true,
          headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' }
        }).catch(function () {});
      } catch (e) {}
      setHidden(form, 'partial', '0');
      track('lead_step1');

      current = 2;
      form.querySelector('[data-step="1"]').hidden = true;
      form.querySelector('[data-step="2"]').hidden = false;
      var first = form.elements.name.value.trim().split(/\s+/)[0];
      var hi = form.querySelector('[data-hi]');
      if (hi) hi.textContent = '🎉 Great, ' + first + '! You’re 1 step away from your personalised fee details.';
      if (card) {
        card.classList.add('is-step2');
        var cap = card.querySelector('[data-cap]'); if (cap) cap.textContent = 'Step 2 of 2 · almost done';
        var tt = card.querySelector('[data-title]'); if (tt) tt.textContent = 'You’re almost there!';
        var sb = card.querySelector('[data-sub]'); if (sb) sb.textContent = 'Tell us where to send your fee structure & scholarship options.';
      }
      var em = form.elements.email; if (em) em.focus();
    }

    var nextBtn = form.querySelector('[data-next]');
    if (nextBtn) nextBtn.addEventListener('click', goStep2);

    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      if (multi && current === 1) return goStep2();   // Enter key on step 1

      reset();
      var err = validateStep1(form.elements) || validateStep2(form.elements);
      if (err) return fail(err);

      stamp();
      setHidden(form, 'partial', '0');
      var btn = form.querySelector('button[type=submit]');
      var label = btn.textContent;
      btn.disabled = true;
      btn.textContent = 'Unlocking…';

      fetch(form.action, {
        method: 'POST',
        body: new FormData(form),
        headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' }
      })
        .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
        .then(function (res) {
          if (res.ok && res.j.ok) {
            track('generate_lead', { form_id: form.closest('#enquire') ? 'hero' : 'footer' });
            location.href = thankYouUrl(form.elements.program ? form.elements.program.value : '');
          } else {
            throw new Error((res.j && res.j.error) || 'Something went wrong.');
          }
        })
        .catch(function (e) {
          var m = msgEl();
          if (m) m.textContent = (e && e.message) || 'Could not submit. Call +91 94776 74220.';
          btn.disabled = false;
          btn.textContent = label;
        });
    });
  });

  // ---- Click-to-call tracking ----
  document.querySelectorAll('[data-track]').forEach(function (a) {
    a.addEventListener('click', function () { track('click_to_call', { placement: a.getAttribute('data-track') }); });
  });

  // ---- Program buttons pre-select the program in the hero form ----
  document.querySelectorAll('[data-program]').forEach(function (a) {
    a.addEventListener('click', function () {
      var sel = document.querySelector('#enquire select[name=program]');
      if (sel) sel.value = a.getAttribute('data-program');
    });
  });

  var yr = document.getElementById('yr');
  if (yr) yr.textContent = new Date().getFullYear();
})();

/* ===== slider dots (the .swipe layout itself is pure CSS, set in the HTML) ===== */
(function () {
  'use strict';
  function init() {
    document.querySelectorAll('.swipe').forEach(function (el) {
      if (el.children.length < 2) return;
      var dots = document.createElement('div');
      dots.className = 'dots';
      dots.setAttribute('aria-hidden', 'true');
      Array.prototype.forEach.call(el.children, function (child, i) {
        var b = document.createElement('button');
        b.type = 'button';
        b.tabIndex = -1;
        if (i === 0) b.className = 'on';
        b.addEventListener('click', function () { el.scrollTo({ left: child.offsetLeft - el.offsetLeft, behavior: 'smooth' }); });
        dots.appendChild(b);
      });
      el.parentNode.insertBefore(dots, el.nextSibling);

      var raf;
      el.addEventListener('scroll', function () {
        cancelAnimationFrame(raf);
        raf = requestAnimationFrame(function () {
          var idx = 0, best = Infinity;
          Array.prototype.forEach.call(el.children, function (c, i) {
            var d = Math.abs((c.offsetLeft - el.offsetLeft) - el.scrollLeft);
            if (d < best) { best = d; idx = i; }
          });
          Array.prototype.forEach.call(dots.children, function (b, i) { b.className = i === idx ? 'on' : ''; });
        });
      }, { passive: true });
    });
  }
  // only phones show the sliders, so only build the dots there, and only when the browser is idle
  if (window.matchMedia && window.matchMedia('(max-width: 760px)').matches) {
    (window.requestIdleCallback || function (f) { setTimeout(f, 800); })(init, { timeout: 2500 });
  }
})();

/* ===== floating lead prompts ===== */
(function () {
  'use strict';
  // Desktop sticky "Check Eligibility" pill: appears once the hero form has scrolled out of view
  var hero = document.getElementById('enquire');
  var pill = document.querySelector('.float-cta');
  if (hero && pill && 'IntersectionObserver' in window) {
    new IntersectionObserver(function (entries) {
      var out = !entries[0].isIntersecting && entries[0].boundingClientRect.top < 0;
      pill.classList.toggle('is-on', out);
    }, { threshold: 0 }).observe(hero);
  }
  document.querySelectorAll('.wa-float,[data-wa]').forEach(function (a) {
    a.addEventListener('click', function () {
      try {
        if (window.gtag) window.gtag('event', 'click_whatsapp', { placement: a.getAttribute('data-track') || 'wa' });
        if (window.dataLayer) window.dataLayer.push({ event: 'click_whatsapp' });
      } catch (e) {}
    });
  });
  // ---- Campus video: plays silently while it is on screen, pauses when it is not ----
  (function () {
    var vids = document.querySelectorAll('video[data-autoplay]');
    var saver = navigator.connection && navigator.connection.saveData;   // data saver on: let the student press play
    if (!vids.length || saver || !('IntersectionObserver' in window)) return;
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (e) {
        var v = e.target;
        if (e.isIntersecting) { var p = v.play(); if (p && p.catch) p.catch(function () {}); }
        else v.pause();
      });
    }, { threshold: 0.35 });
    vids.forEach(function (v) { v.muted = true; io.observe(v); });
  })();
})();
