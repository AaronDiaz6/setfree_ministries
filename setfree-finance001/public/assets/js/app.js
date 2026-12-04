document.addEventListener('submit', function (e) {
  var m = e.target.getAttribute && e.target.getAttribute('data-confirm');
  if (m && !window.confirm(m)) e.preventDefault();
  // block double submits
  if (!e.defaultPrevented) { var b = e.target.querySelector('button:not([type=button])'); if (b) setTimeout(function () { b.disabled = true; }, 0); }
});
document.addEventListener('click', function (e) {
  var t = e.target.closest('[data-print]'); if (t) { e.preventDefault(); window.print(); }
  t = e.target.closest('[data-back]'); if (t) { e.preventDefault(); history.back(); }
  t = e.target.closest('#menuBtn'); if (t) document.getElementById('sidebar').classList.toggle('open');
});
document.addEventListener('change', function (e) {
  if (e.target.hasAttribute('data-reset-dates')) { var f = e.target.form; f.from.value = ''; f.to.value = ''; f.submit(); }
  if (e.target.hasAttribute('data-autosubmit')) e.target.form.submit();
});
// Reversal buttons: ask for a reason and put it in the form's hidden "reason" field.
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-ask-reason]');
  if (!b) return;
  var reason = window.prompt('Reason for reversal (required):');
  if (!reason || !reason.trim()) { e.preventDefault(); return; }
  b.form.querySelector('input[name=reason]').value = reason.trim();
});
// Filter item options by selected expense head.
function filterItems() {
  document.querySelectorAll('[data-head-select]').forEach(function (hs) {
    var form = hs.form, is = form.querySelector('[data-item-select]');
    if (!is) return;
    Array.prototype.forEach.call(is.options, function (o) {
      var show = !o.value || o.getAttribute('data-head') === hs.value;
      o.hidden = !show; if (!show && o.selected) is.value = '';
    });
  });
}
document.addEventListener('change', function (e) { if (e.target.hasAttribute('data-head-select')) filterItems(); });
document.addEventListener('DOMContentLoaded', filterItems);
