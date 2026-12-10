/* Fortitude 020-H : affichage progressif des longues tables de consultation.
   Aucun appel réseau, aucune écriture, aucune mémorisation ou changement de données. */
(() => {
  'use strict';
  const MAX_ROWS = 10;
  const init = () => {
    const containers = document.querySelectorAll('main .table-scroll, main .import020-tablewrap, main .recouvrement-table, main .holding-table');
    containers.forEach((wrapper) => {
      if (wrapper.dataset.ftTableEnhanced === '1') return;
      const table = wrapper.querySelector(':scope > table');
      if (!table || table.dataset.ftNoCollapse === '1') return;
      const body = table.tBodies[0];
      if (!body) return;
      const rows = Array.from(body.rows);
      // Ne jamais réduire un tableau qui contient des formulaires, cases à cocher
      // ou actions interactives complexes, ou dont une ancre est ciblée.
      if (rows.length <= MAX_ROWS || body.querySelector('form, input, select, textarea, button')) return;
      if (location.hash) { const target = document.getElementById(decodeURIComponent(location.hash.slice(1))); if (target && body.contains(target)) return; }
      wrapper.dataset.ftTableEnhanced = '1';
      const remaining = rows.slice(MAX_ROWS);
      const controls = document.createElement('div');
      controls.className = 'ft-table-more-020h';
      const info = document.createElement('span');
      info.textContent = `${MAX_ROWS} sur ${rows.length} lignes de cette page`;
      const toggle = document.createElement('button');
      toggle.type = 'button';
      toggle.setAttribute('aria-expanded', 'false');
      const render = (expanded) => {
        remaining.forEach(row => { row.hidden = !expanded; row.classList.toggle('ft-table-reduced-020h', !expanded); });
        toggle.textContent = expanded ? 'Réduire la liste' : `Afficher les ${remaining.length} autres lignes`;
        toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
        info.textContent = expanded ? `${rows.length} lignes affichées` : `${MAX_ROWS} sur ${rows.length} lignes de cette page`;
      };
      let expanded = false;
      toggle.addEventListener('click', () => { expanded = !expanded; render(expanded); });
      controls.append(info, toggle);
      wrapper.insertAdjacentElement('afterend', controls);
      render(false);
    });
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
  else init();
})();
