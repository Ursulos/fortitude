<style>
/* 021 : cartes sobres et neutres, aucun ruban décoratif */
.catalogue021{--c021-border:#dedbd4;--c021-ink:#263143;--c021-paper:#fffefa;--c021-soft:#f5f2ed}
.catalogue021 .c021-card{background:var(--c021-paper);border:1px solid var(--c021-border);border-radius:10px;padding:20px;margin:0 0 18px;box-shadow:0 1px 5px rgba(35,45,60,.025)}
.catalogue021 .c021-metrics{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin:18px 0}
.catalogue021 .c021-metric{background:var(--c021-paper);border:1px solid var(--c021-border);border-radius:9px;padding:16px}
.catalogue021 .c021-metric small{display:block;color:#687180;margin-bottom:7px}
.catalogue021 .c021-metric strong{color:var(--c021-ink);font-size:1.45rem}
.catalogue021 .c021-formgrid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:13px}
.catalogue021 .c021-field{display:flex;flex-direction:column;gap:5px;min-width:0}
.catalogue021 .c021-field label{font-weight:600;font-size:.87rem;color:var(--c021-ink)}
.catalogue021 .c021-field input,.catalogue021 .c021-field select,.catalogue021 .c021-field textarea{width:100%;box-sizing:border-box;min-width:0;border:1px solid #cfd5db;border-radius:6px;background:#fff;padding:10px;color:#263143}
.catalogue021 .c021-wide{grid-column:1/-1}
.catalogue021 .c021-actions{display:flex;align-items:center;flex-wrap:wrap;gap:10px;margin-top:16px}
.catalogue021 .c021-btn{display:inline-block;background:#253348;color:#fff;padding:10px 15px;border:0;border-radius:6px;text-decoration:none;cursor:pointer;font:inherit;font-weight:600}
.catalogue021 .c021-mutedbtn{background:var(--c021-soft);color:#263143;border:1px solid var(--c021-border)}
.catalogue021 .c021-accordion{border:1px solid var(--c021-border);border-radius:9px;background:var(--c021-paper);margin-bottom:18px}
.catalogue021 .c021-accordion summary{cursor:pointer;padding:16px 20px;font-weight:650;list-style:disclosure-closed}
.catalogue021 .c021-accordion[open] summary{border-bottom:1px solid var(--c021-border)}
.catalogue021 .c021-accordion-body{padding:18px 20px}
.catalogue021 .c021-tablewrap{overflow-x:auto}
.catalogue021 .c021-table{width:100%;border-collapse:collapse;min-width:710px}
.catalogue021 .c021-table td,.catalogue021 .c021-table th{padding:12px 11px;text-align:left;border-bottom:1px solid #e8e8e5;vertical-align:middle}
.catalogue021 .c021-table th{color:#596579;font-weight:650;font-size:.85rem;background:#f9f8f5}
.catalogue021 .c021-table tbody tr:hover{background:#f9f8f6}
.catalogue021 .c021-link{font-weight:600;color:#244569;text-decoration:underline;text-underline-offset:2px}
.catalogue021 .c021-pill{display:inline-block;background:#edf3ef;color:#22513a;border-radius:5px;padding:4px 7px;font-size:.79rem}
.catalogue021 .c021-pill.inactive{background:#f0efed;color:#686e77}
.catalogue021 .c021-help{font-size:.84rem;color:#69717b}
.catalogue021 .c021-error{color:#a72b39;font-size:.83rem}
.catalogue021 .c021-pagination{margin-top:16px}
.catalogue021 .c021-history{margin:0;padding-left:20px}
.catalogue021 .c021-history li{margin:0 0 10px}
@media(max-width:900px){.catalogue021 .c021-formgrid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:620px){.catalogue021 .c021-formgrid,.catalogue021 .c021-metrics{grid-template-columns:1fr}}
</style>
