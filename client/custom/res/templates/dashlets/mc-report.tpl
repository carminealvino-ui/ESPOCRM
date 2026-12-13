<div class="dashlet-body" style="overflow:auto">
    {{#if showCatalog}}
        {{#if catalogError}}<p class="text-danger">{{catalogError}}</p>{{/if}}
        <select class="form-control" data-role="mcReportCatalog" aria-label="Report da visualizzare">
            <option value="">Report del widget</option>
            {{#each catalog}}<option value="{{id}}" {{#if selected}}selected{{/if}}>{{entity}} · {{name}}</option>{{/each}}
        </select>
    {{/if}}
    {{#if error}}<p class="text-danger">{{error}}</p>{{/if}}
    {{#if ready}}
        {{#if note}}<p>{{note}}</p>{{/if}}
        {{#if isList}}
            <p>{{total}} record</p>
            <table class="table table-condensed">
                <thead><tr>{{#each columns}}<th>{{this}}</th>{{/each}}<th>Record</th></tr></thead>
                <tbody>{{#each rows}}<tr>{{#each values}}<td>{{value}}</td>{{/each}}<td><a href="{{url}}">Apri</a></td></tr>{{/each}}</tbody>
            </table>
        {{else}}
            {{#each totals}}<p><strong>{{label}}</strong> {{value}}</p>{{/each}}
            {{#each groups}}<p><strong>{{label}}</strong> {{#each values}}{{label}} {{value}} {{/each}}</p>{{/each}}
        {{/if}}
    {{/if}}
</div>
