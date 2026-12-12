(function () {
  'use strict';
  var form = document.getElementById('appForm');
  var $ = function (id) { return document.getElementById(id); };
  var errorBox = $('formError'), button = $('submitBtn');
  var STORE = 'iibs-application';
  var images = {};   // resized copies of the chosen pictures, by field name

  /* ---------- repeating table rows and tick boxes (positions match apply.html) ---------- */
  function place(x, y, w, h) {
    return ' style="--x:' + x + ';--y:' + y + ';--w:' + w + ';--h:' + h + '"';
  }
  function cell(name, label, required, x, y, w) {
    return '<td><label class="f cell"' + place(x + 1, y + 1, w - 2, 23) + '><span class="t">' + label + '</span>' +
      '<input name="' + name + '" maxlength="100"' + (required ? ' required' : '') + '></label></td>';
  }

  var academicRows = [722, 748, 773, 798, 824];
  [['x', 'X', true], ['xii', 'XII', true], ['grad', 'Graduation'], ['pg', 'Post Graduation'], ['others', 'Others']].forEach(function (r, i) {
    var cols = [['marks', 'Marks', 234, 102], ['year', 'Year', 336, 102], ['stream', 'Stream', 438, 102], ['institution', 'Institution', 540, 102], ['board', 'Board or University', 642, 179]];
    $('academic').insertAdjacentHTML('beforeend', '<tr><th>' + r[1] + '</th>' + cols.map(function (c) {
      return cell('academic[' + r[0] + '][' + c[0] + ']', r[1] + ' ' + c[1], r[2] && c[0] !== 'stream', c[2], academicRows[i], c[3]);
    }).join('') + '</tr>');
  });

  [['cat', 'CAT'], ['xat', 'XAT'], ['mat', 'MAT'], ['atma', 'ATMA'], ['cmat', 'CMAT'], ['other', 'Other Test Exam']].forEach(function (r, i) {
    var y = [1049, 1074, 1100, 1125, 1150, 1176][i];
    $('tests').insertAdjacentHTML('beforeend', '<tr><th>' + r[1] + '</th>' +
      cell('tests[' + r[0] + '][score]', r[1] + ' score', false, 237, y, 156) +
      cell('tests[' + r[0] + '][reg]', r[1] + ' registration number', false, 393, y, 213) +
      cell('tests[' + r[0] + '][date]', r[1] + ' date of examination', false, 606, y, 215) + '</tr>');
  });

  [257, 283, 308, 334].forEach(function (y, i) {
    $('work').insertAdjacentHTML('beforeend', '<tr>' +
      cell('work[' + i + '][organisation]', 'Organisation', i === 0, 80, y, 185) +
      cell('work[' + i + '][designation]', 'Designation', i === 0, 265, y, 196) +
      cell('work[' + i + '][from]', 'From (mm/yyyy)', i === 0, 461, y, 175) +
      cell('work[' + i + '][to]', 'To (mm/yyyy)', i === 0, 636, y, 183) + '</tr>');
  });

  ['News paper', 'Friends', 'Poster', 'Notification', 'Coaching Centre', 'SMS', 'Hoarding', 'Mail', 'Call Letter', 'Google Search', 'Social Media', 'Others'].forEach(function (s, i) {
    var x = [108, 370, 620][i % 3], y = [777, 828, 879, 930][Math.floor(i / 3)];
    $('sources').insertAdjacentHTML('beforeend', '<label class="f tick check"' + place(x, y, 30, 20) +
      '><input type="checkbox" name="sources[]" value="' + s + '"> <span class="t">' + s + '</span></label>');
  });

  /* ---------- typing helpers ---------- */
  // Page 2 repeats the name; boxed fields drop the boxes when the text is longer than them.
  function tidy() {
    $('nameEcho').value = form.elements.name.value;
    form.querySelectorAll('.box').forEach(function (box) {
      box.classList.toggle('over', box.querySelector('input').value.length > +box.style.getPropertyValue('--n'));
    });
    var dob = form.elements.dob, m = /^(\d\d)(\d\d)(\d{4})$/.exec(dob.value), ok = true;
    if (m) {
      var d = new Date(+m[3], +m[2] - 1, +m[1]);
      ok = d.getDate() === +m[1] && d.getMonth() === +m[2] - 1 && +m[3] >= 1950 && d < new Date();
    }
    dob.setCustomValidity(ok ? '' : dob.dataset.error);
  }

  form.addEventListener('input', function (e) {
    var el = e.target;
    if (el.hasAttribute && el.hasAttribute('data-digits')) el.value = el.value.replace(/\D/g, '');
    var next = { aadhaar1: 'aadhaar2', aadhaar2: 'aadhaar3' }[el.name];
    if (next && el.value.length === 4) form.elements[next].focus();
    tidy();
  });

  /* ---------- show / hide conditional parts ---------- */
  function checked(name) {
    var el = form.querySelector('input[name="' + name + '"]:checked');
    return el ? el.value : '';
  }

  // Hidden parts are disabled too, so they are neither validated nor sent.
  function toggle(box, show) {
    box.hidden = !show;
    box.querySelectorAll('input,select,textarea').forEach(function (el) { el.disabled = !show; });
  }

  function refresh() {
    toggle($('workBox'), checked('has_work') === 'Yes');
    toggle($('passportBox'), checked('has_passport') === 'Yes');
    toggle($('permanent'), !$('sameAddress').checked);
  }

  /* ---------- keep a draft in this tab, so a reload does not wipe the form ---------- */
  function fields() {
    return Array.prototype.filter.call(form.elements, function (el) {
      return el.name && el.type !== 'file' && el.name !== 'hp_field';
    });
  }
  function key(el) { return el.type === 'checkbox' || el.type === 'radio' ? el.name + '=' + el.value : el.name; }

  function saveDraft() {
    var d = {};
    fields().forEach(function (el) {
      d[key(el)] = el.type === 'checkbox' || el.type === 'radio' ? el.checked : el.value;
    });
    try { sessionStorage.setItem(STORE, JSON.stringify(d)); } catch (e) { /* private mode */ }
  }

  function loadDraft() {
    var d;
    try { d = JSON.parse(sessionStorage.getItem(STORE)); } catch (e) { return; }
    if (!d) return;
    fields().forEach(function (el) {
      var v = d[key(el)];
      if (v === undefined) return;
      if (el.type === 'checkbox' || el.type === 'radio') el.checked = v; else el.value = v;
    });
  }

  /* ---------- pictures: resize in the browser so uploads stay small ---------- */
  // A signature always becomes 480 x 120 (the picture is fitted inside, never stretched).
  // The photograph keeps its shape, at most 700 px on the longer side.
  function resize(img, isSignature) {
    var canvas = document.createElement('canvas');
    var scale = isSignature ? Math.min(480 / img.width, 120 / img.height) : Math.min(1, 700 / Math.max(img.width, img.height));
    var w = Math.round(img.width * scale), h = Math.round(img.height * scale);
    canvas.width = isSignature ? 480 : w;
    canvas.height = isSignature ? 120 : h;
    var ctx = canvas.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(img, (canvas.width - w) / 2, (canvas.height - h) / 2, w, h);
    return canvas;
  }

  ['photo', 'student_sign', 'parent_sign'].forEach(function (name) {
    var input = form.elements[name];
    input.addEventListener('change', function () {
      var field = input.closest('label');
      var preview = field.querySelector('img'), hint = field.querySelector('[data-hint]'), box = preview.parentNode;
      var file = input.files[0];
      delete images[name];
      preview.hidden = true;
      hint.hidden = false;
      box.classList.remove('filled');
      if (!file) return;

      var url = URL.createObjectURL(file), img = new Image();
      img.onload = function () {
        var canvas = resize(img, name !== 'photo');
        canvas.toBlob(function (blob) {
          images[name] = blob;
          preview.src = canvas.toDataURL('image/jpeg', 0.9);
          preview.hidden = false;
          hint.hidden = true;
          box.classList.add('filled');
          URL.revokeObjectURL(url);
        }, 'image/jpeg', 0.9);
      };
      img.onerror = function () {
        input.value = '';
        URL.revokeObjectURL(url);
        showError('That picture could not be read. Please choose a JPG or PNG image.');
      };
      img.src = url;
    });
  });

  /* ---------- validate and send ---------- */
  function showError(message) {
    errorBox.textContent = message;
    errorBox.hidden = !message;
  }

  function mark(el) {
    var boxed = el.type === 'checkbox' || el.type === 'radio' || el.type === 'file';
    (boxed ? el.closest('label') : el.closest('.f') || el).classList.toggle('bad', !el.validity.valid);
  }

  function validate() {
    var first = null;
    Array.prototype.forEach.call(form.elements, function (el) {
      if (!el.willValidate) return;
      if (el.type === 'text' || el.tagName === 'TEXTAREA') {
        if (el.required && el.value && !el.value.trim()) el.value = '';
      }
      mark(el);
      if (!first && !el.validity.valid) first = el;
    });
    if (!first) return true;

    var names = { gender: 'Gender', programme: 'Programme', has_work: 'Work experience (Yes or No)', has_passport: 'Passport (Yes or No)',
      photo: 'Upload your photograph', student_sign: 'Upload the applicant signature', parent_sign: 'Upload the parent/guardian signature', agree_student: 'Tick the applicant declaration', agree_parent: 'Tick the parent declaration' };
    var label = names[first.name] || first.closest('label').textContent.replace(/\s+/g, ' ').trim().slice(0, 60);
    showError(!first.validity.valueMissing && first.dataset.error ? first.dataset.error : 'Please check this field: ' + label);
    first.scrollIntoView({ block: 'center' });
    first.focus({ preventScroll: true });
    return false;
  }

  form.addEventListener('input', function (e) {
    showError('');
    if (e.target.type === 'radio') form.querySelectorAll('input[name="' + e.target.name + '"]').forEach(mark);
    else if (e.target.willValidate && e.target.closest('.bad')) mark(e.target);
    saveDraft();
  });
  form.addEventListener('change', function () { refresh(); saveDraft(); });

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    showError('');
    if (!validate()) return;

    var data = new FormData(form);
    Object.keys(images).forEach(function (name) { data.set(name, images[name], name + '.jpg'); });
    button.disabled = true;
    button.textContent = 'Submitting, please wait…';

    fetch(form.action, { method: 'POST', body: data, headers: { 'X-Requested-With': 'fetch' } })
      .then(function (res) { return res.json(); })
      .then(function (res) {
        if (!res.ok) throw new Error(res.error);
        try { sessionStorage.removeItem(STORE); } catch (err) { /* ignore */ }
        $('refNo').textContent = res.ref;
        $('done').hidden = false;
        // Keep the filled form on screen (read only) so the student can print it.
        form.querySelectorAll('input,select,textarea').forEach(function (el) { el.disabled = true; });
        button.hidden = true;
        $('done').focus();
        window.scrollTo(0, 0);
      })
      .catch(function (err) {
        button.disabled = false;
        button.textContent = 'Submit application';
        showError(err instanceof SyntaxError || err instanceof TypeError || !err.message
          ? 'Could not submit. Check your internet connection and try again, or call +91 94776 74220.'
          : err.message);
      });
  });

  // Page images are lazy so phones do not download them. Wide screens and printing need all of them.
  function loadPages() {
    return Promise.all(Array.prototype.map.call(document.querySelectorAll('.bg'), function (img) {
      img.loading = 'eager';
      return img.decode().catch(function () {});
    }));
  }
  if (window.matchMedia('(min-width:960px)').matches) loadPages();
  window.addEventListener('beforeprint', loadPages);
  $('printBtn').addEventListener('click', function () {
    loadPages().then(function () { window.print(); });
  });

  loadDraft();
  refresh();
  ['student_date', 'parent_date'].forEach(function (name) {
    var el = form.elements[name];
    if (!el.value) el.value = new Date().toLocaleDateString('en-GB');
  });
  tidy();
})();
