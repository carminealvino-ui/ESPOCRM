define('custom:views/dashlets/mc-report', ['views/dashlets/abstract/base'], function (Base) {
    return Base.extend({
        name: 'McReport',
        template: 'custom:dashlets/mc-report',
        events: {
            'change [data-role="mcReportCatalog"]': function (event) {
                this.previewId = event.currentTarget.value || null;
                this.loadReport();
            },
        },
        setup: function () {
            Base.prototype.setup.call(this);
            this.actionList = this.actionList.map(a => a?.name === 'refresh' ? {...a, text:'Aggiorna'} : a);
            this.actionList.splice(1,0,{name:'catalogMcReport',text:'Catalogo report',iconClass:'fas fa-list'});
            if (!this.getOption('autorefreshInterval')) {
                const timer = setInterval(() => { if (!document.hidden && this.isRendered()) this.loadReport(); }, 300000);
                this.once('remove', () => clearInterval(timer));
            }
            this.loadReport();
        },
        actionRefresh: function () { this.loadReport(); },
        actionCatalogMcReport: function () { this.openCatalog(); },
        openCatalog: function () {
            this.showCatalog = !this.showCatalog;
            if (!this.showCatalog) {
                this.previewId = null;
                this.loadReport();
                return;
            }
            if (this.catalog) {
                this.reRender();
                return;
            }
            Espo.Ajax.getRequest('McReports/catalog').then(response => {
                this.catalog = response.items;
                this.catalogError = null;
                if (this.isRendered()) this.reRender();
            }).catch(() => {
                this.catalogError = 'Catalogo report non disponibile.';
                if (this.isRendered()) this.reRender();
            });
        },
        loadReport: function () {
            const id = this.previewId || this.getOption('reportId');
            if (!id) {
                this.loadError = 'Seleziona un report M&C nelle opzioni.';
                return;
            }
            this.wait(true);
            const filters = {};
            if (id === '6aacdf49afdb09d74') {
                const from = this.getOption('dateFrom');
                const to = this.getOption('dateTo');
                if (from && to) filters.dateStart = [from, to];
                const fields = {productBrand:'brandId', productCategory:'categoryId', fornitorePartner:'partnerId',
                    'cAP.area':'areaId', teams:'testTeamsIds', assignedUsers:'agentsIds', callCenter:'callCenter'};
                for (const [field, option] of Object.entries(fields)) {
                    const value = this.getOption(option);
                    if (value && value.length) filters[field] = value;
                }
            }
            const directional = {
                '002': ['closeDate', {}],
                '003': ['dateStart', {}],
                '007': ['closeDate', {}],
                '009': ['closeDate', {}],
                '6aae2f4845a2e2223': [null, {assignedUser:'responsibleId', productBrand:'brandId',
                    fornitorePartner:'partnerId', description:'descriptionFilter'}],
                '6aad531a7dccf5b72': ['dataOpportunit', {productBrand:'brandId', productCategory:'categoryId',
                    fornitorePartner:'partnerId', 'cAP.area':'areaId', assignedUser:'responsibleId', teams:'testTeamsIds'}],
                '6aae2fd4ba1a9cb25': ['dataLiquidazionePrevista', {productBrand:'brandId', productCategory:'categoryId',
                    fornitorePartner:'partnerId', assignedUser:'responsibleId', statoProvvigione:'commissionStatus'}],
                '6aad549a2ca3c1278': ['invito.meseCompetenza', {'invito.productBrand':'brandId',
                    'invito.fornitorePartner':'partnerId', 'invito.consulente':'responsibleId',
                    'invito.stato':'invoiceStatus', movimento:'movement', tipo:'reportTypeFilter'}],
            };
            for (const contractReport of ['6aad53b967c0712aa', '6aad5438d557b7579', '6aae2e927d685500f']) {
                directional[contractReport] = ['dateQuoted', {productBrand:'brandId', productCategory:'categoryId',
                    fornitorePartner:'partnerId', assignedUser:'responsibleId', 'cAP.area':'areaId', teams:'testTeamsIds'}];
            }
            if (directional[id]) {
                const [dateField, fields] = directional[id];
                const from = this.getOption('dateFrom');
                const to = this.getOption('dateTo');
                if (dateField && from && to) filters[dateField] = [from, to];
                for (const [field, option] of Object.entries(fields)) {
                    const value = this.getOption(option);
                    if (value && value.length) filters[field] = value;
                }
            }
            const query = Object.keys(filters).length ? {filters: JSON.stringify(filters)} : {};
            query._ = Date.now();
            const request = this.lastRequest = {};
            Espo.Ajax.getRequest('McReports/dashboard/' + encodeURIComponent(id), query)
                .then(result => { if (request !== this.lastRequest) return; this.result = result; this.loadError = null; })
                .catch(xhr => { if (request !== this.lastRequest) return;
                    this.result = null;
                    this.loadError = xhr.status === 403 ? 'Report riservato agli amministratori.' : 'Report M&C non disponibile.';
                })
                .finally(() => { if (request !== this.lastRequest) return; this.wait(false); if (this.isRendered()) this.reRender(); });
        },
        data: function () {
            const result = this.result;
            const title = key => result?.labels?.[key] || ({Held:'Svolto','Not Held':'Non svolto',Planned:'Pianificato',Canceled:'Annullato'})[key] || this.translate(key,'fields',result?.entity) || key;
            const metrics = values => Object.entries(values).map(([key, value]) => {
                const field = key.split(':').pop().replace(/Converted$/, '');
                const label = key === 'COUNT:id' ? 'Totale' : title(field);
                return {label, value: typeof value === 'number' ? value.toLocaleString('it-IT',key.startsWith('SUM:') ? {style:'currency',currency:'EUR'} : {}) : value};
            });
            const groupRows = (node, path = []) => Object.entries(node).flatMap(([label, values]) => {
                const next = [...path, title(label) || 'Senza valore'];
                if (Object.values(values).every(value => value === null || typeof value !== 'object')) {
                    return [{label: next.join(' / '), values: metrics(values)}];
                }
                return groupRows(values, next);
            });
            return {
                error: this.loadError,
                ready: !!result,
                showCatalog: this.showCatalog, catalogError: this.catalogError,
                catalog: (this.catalog || []).map(item => ({...item, selected: item.id === this.previewId})),
                note: result?.note,
                total: result?.total,
                isList: Array.isArray(result?.list),
                columns: result?.columns?.map(title),
                rows: (result?.list || []).map(row => ({
                    url: '#' + result.entity + '/view/' + encodeURIComponent(row.id),
                    values: result.columns.map(column => ({value: row[column] ?? '—'})),
                })),
                totals: metrics(result?.sums || {}),
                groups: groupRows(result?.data || {}),
            };
        },
    });
});
