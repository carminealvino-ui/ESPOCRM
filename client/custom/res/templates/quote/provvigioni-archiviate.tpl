{{#if error}}<div class="text-danger">{{error}}</div>{{else}}
{{#if empty}}<div class="text-muted">Nessuna provvigione archiviata.</div>{{else}}
<p class="text-muted">{{count}} voci archiviate · solo consultazione</p>
<div style="max-height:420px;overflow-y:auto">{{#each entries}}
<div class="form-group" style="padding-bottom:10px;border-bottom:1px solid var(--default-border-color,#ddd)">
<a role="button" tabindex="0" href="javascript:" data-archive-index="{{index}}">{{name}}</a>
<div style="margin-top:4px"><strong>{{amount}}</strong> · {{state}}</div>
<div class="text-muted small">Ultima modifica: {{modified}}</div>
</div>{{/each}}</div>
<p class="text-muted small">A parità di importi viene mostrato solo l’ultimo aggiornamento. Le variazioni restano distinte. Versioni storiche escluse dai totali attivi.</p>
{{/if}}{{/if}}
