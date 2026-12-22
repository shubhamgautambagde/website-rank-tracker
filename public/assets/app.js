// Progressive enhancement only: confirm before destructive submits marked
// data-confirm, and live-filter keyword tables marked data-filter-table.
document.addEventListener('submit', function (ev) {
  var msg = ev.target.getAttribute && ev.target.getAttribute('data-confirm');
  if (msg && !window.confirm(msg)) ev.preventDefault();
});
document.querySelectorAll('[data-filter-input]').forEach(function (input) {
  var table = document.getElementById(input.getAttribute('data-filter-input'));
  if (!table) return;
  input.addEventListener('input', function () {
    var q = input.value.trim().toLowerCase();
    table.querySelectorAll('tbody tr').forEach(function (row) {
      row.style.display = row.textContent.toLowerCase().indexOf(q) === -1 ? 'none' : '';
    });
  });
});
