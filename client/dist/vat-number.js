/**
 * Checks the format of the VAT number when the customer leaves the field, with the same patterns as the server
 * (VatNumberFormat). It only shows or removes the message: the server decides, and asks VIES.
 */
(function () {
  function prefixOf(code) {
    var prefix = String(code || '').toUpperCase().slice(0, 2);
    return prefix === 'GR' ? 'EL' : prefix;
  }

  function wire(field) {
    var formats = JSON.parse(field.getAttribute('data-vat-formats'));
    var holder = field.closest('[id$="_Holder"]') || field.parentElement;
    var own = null;

    function country() {
      var select = field.form && field.form.querySelector('[name$="_Country"]');
      return prefixOf(select && select.value);
    }

    // The message for what is in the field now; empty when the format is right or the field is empty.
    function problem() {
      var value = field.value.toUpperCase().replace(/[^A-Z0-9]/g, '');
      if (value === '') { return ''; }
      var prefix = prefixOf(value);
      var format = formats[prefix];
      if (format && new RegExp('^' + format.pattern + '$').test(value.slice(2))) { return ''; }
      var example = format || formats[country()];
      return field.getAttribute('data-vat-message')
        .replace('{example}', example ? example.example : field.getAttribute('data-vat-example'));
    }

    function describe(id, on) {
      var ids = (field.getAttribute('aria-describedby') || '').split(/\s+/).filter(function (other) {
        return other && other !== id;
      });
      if (on) { ids.unshift(id); }
      if (ids.length) { field.setAttribute('aria-describedby', ids.join(' ')); }
      else { field.removeAttribute('aria-describedby'); }
    }

    function show(message) {
      // A message the server put here is about an earlier value.
      holder.querySelectorAll('span[class~="message"], div[id$="MessageBlock"]').forEach(function (old) {
        if (old === own) { return; }
        old.hidden = true;
        if (old.id) { describe(old.id, false); }
      });
      if (!own) {
        own = document.createElement('span');
        own.className = 'message error';
        own.id = field.id + '_VatFormat';
        own.setAttribute('role', 'alert');
        field.insertAdjacentElement('afterend', own);
      }
      own.textContent = message;
      own.hidden = message === '';
      if (message) { field.setAttribute('aria-invalid', 'true'); }
      else { field.removeAttribute('aria-invalid'); }
      describe(own.id, message !== '');
    }

    field.addEventListener('change', function () { show(problem()); });
    // While correcting: take the message away as soon as it is right, never add one halfway.
    field.addEventListener('input', function () {
      if (field.getAttribute('aria-invalid') === 'true' && problem() === '') { show(''); }
    });
  }

  function init() {
    document.querySelectorAll('[data-vat-formats]').forEach(wire);
  }

  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); }
  else { init(); }
})();
