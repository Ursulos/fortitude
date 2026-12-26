@auth
@php $n039 = app(\App\Services\Notifications039::class)->compter(auth()->user()); @endphp
<a id="cloche039" class="button-link" href="{{ route('notifications.index') }}" data-url="{{ route('notifications.compteur') }}" data-urgents="{{ $n039['urgents'] }}" aria-label="Notifications : {{ $n039['total'] }}" title="Notifications" style="position:relative">
    <span aria-hidden="true">🔔</span><span id="cloche039-compteur" style="{{ $n039['total'] > 0 ? 'display:inline-block' : 'display:none' }};min-width:1.2em;padding:0 .35em;margin-left:.25em;border-radius:1em;color:#fff;font-size:.8em;text-align:center;background:{{ $n039['urgents'] > 0 ? '#c0392b' : '#d68910' }}">{{ $n039['total'] }}</span>
</a>
<script>
(function () {
    var c = document.getElementById('cloche039'); if (!c) { return; }
    var badge = document.getElementById('cloche039-compteur'), url = c.getAttribute('data-url'), last = parseInt(c.getAttribute('data-urgents'), 10) || 0, titre = document.title.replace(/^\(\d+\)\s*/, '');
    function bip() { try { var a = new (window.AudioContext || window.webkitAudioContext)(), o = a.createOscillator(), g = a.createGain(); o.connect(g); g.connect(a.destination); o.type = 'square'; o.frequency.value = 880; g.gain.value = 0.05; o.start(); setTimeout(function () { o.stop(); a.close(); }, 350); } catch (e) {} }
    function maj(d) {
        badge.textContent = d.total; badge.style.display = d.total > 0 ? 'inline-block' : 'none'; badge.style.background = d.urgents > 0 ? '#c0392b' : '#d68910';
        c.setAttribute('aria-label', 'Notifications : ' + d.total); document.title = (d.total > 0 ? '(' + d.total + ') ' : '') + titre;
        if (d.urgents > last) { bip(); } last = d.urgents;
    }
    function poll() { fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' }).then(function (r) { return r.ok ? r.json() : null; }).then(function (d) { if (d) { maj(d); } }).catch(function () {}); }
    setInterval(poll, 30000); document.addEventListener('visibilitychange', function () { if (!document.hidden) { poll(); } });
})();
</script>
@endauth
