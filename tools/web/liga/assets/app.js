/* Contagens regressivas, presença na sala do jogo e confirmações. */
(function () {
  function pad(n) { return n < 10 ? '0' + n : '' + n; }
  function tick() {
    var now = Date.now() / 1000;
    document.querySelectorAll('[data-until]').forEach(function (el) {
      var d = Math.round(+el.dataset.until - now);
      if (d <= 0) {
        el.textContent = el.dataset.done || '';
        if (el.dataset.reload && !el.dataset.reloaded) { el.dataset.reloaded = 1; setTimeout(function () { location.reload(); }, 1500); }
        return;
      }
      var h = Math.floor(d / 3600), m = Math.floor(d % 3600 / 60), s = d % 60;
      el.textContent = (h ? h + 'h ' : '') + pad(m) + 'min ' + pad(s) + 's';
    });
  }
  setInterval(tick, 1000);
  tick();

  /* Presença: enquanto o dono do time está na sala do jogo, avisa o site a cada 30 s. */
  var room = document.querySelector('[data-presence]');
  if (room) {
    var ping = function () {
      var f = new FormData();
      f.append('m', room.dataset.presence);
      f.append('src', 'site');
      f.append('status', 'scheduled');
      fetch(room.dataset.url, { method: 'POST', body: f, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          var box = document.getElementById('presence-list');
          if (box && j.present) box.innerHTML = j.present.map(function (p) { return '<li>✅ ' + p + '</li>'; }).join('') || '<li class="muted">Ninguém na sala ainda.</li>';
          if (j.reload) location.reload();
        }).catch(function () {});
    };
    ping();
    setInterval(ping, 30000);
  }

  document.addEventListener('submit', function (e) {
    var msg = e.target.dataset.confirm || (e.submitter && e.submitter.dataset.confirm);
    if (msg && !window.confirm(msg)) e.preventDefault();
  });
})();

/* Tabelas ordenáveis: clique no título da coluna. */
document.querySelectorAll('table.sortable').forEach(function (t) {
  var ths = t.querySelectorAll('thead th');
  ths.forEach(function (th, i) {
    th.addEventListener('click', function () {
      var asc = th.classList.contains('on') && !th.classList.contains('asc');
      ths.forEach(function (x) { x.classList.remove('on', 'asc'); });
      th.classList.add('on'); if (asc) th.classList.add('asc');
      var body = t.tBodies[0], rows = Array.prototype.slice.call(body.rows);
      rows.sort(function (a, b) {
        var x = a.cells[i].textContent.trim(), y = b.cells[i].textContent.trim();
        var nx = parseFloat(x), ny = parseFloat(y), r = isNaN(nx) || isNaN(ny) ? x.localeCompare(y) : ny - nx;
        return asc ? -r : r;
      });
      rows.forEach(function (r) { body.appendChild(r); });
    });
  });
});
