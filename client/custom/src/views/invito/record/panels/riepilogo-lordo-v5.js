define('custom:views/invito/record/panels/riepilogo-lordo-v5', ['views/record/panels/bottom'], function (Dep) {
    return Dep.extend({
        template: 'custom:invito/riepilogo-lordo-v5',
        events: {'click [data-action="openContract"]': function (e) {
            e.preventDefault(); e.stopPropagation();
            this.getRouter().navigate('Contratti/view/' + encodeURIComponent(e.currentTarget.dataset.id), {trigger: true});
        }, 'click [data-action="saveSupplier"]': function (e) { this.saveSupplier(e); }},
        setup: function () {
            Dep.prototype.setup.call(this);
            this.addActionHandler('openContract', (event, target) => {
                event.preventDefault(); event.stopPropagation();
                this.getRouter().navigate('Contratti/view/' + encodeURIComponent(target.dataset.id), {trigger: true});
            });
            this.totals = {};
            this.listenTo(this.model, 'sync update-related:righeProvvigionali', this.loadTotals);
            this.wait(this.loadTotals());
        },
        loadTotals: function () {
            if (!this.model.id) return Promise.resolve();
            return Espo.Ajax.getRequest('InvitoAFatturare/action/riepilogoVoci', {id: this.model.id}).then(data => {
                this.totals = data;
                if (this.isRendered()) return this.reRender();
            });
        },
        saveSupplier: async function (event) {
            if (this.saving) return;
            const row = event.currentTarget.closest('tr');
            const client = (this.totals.clienti || []).find(c => c.id === row.dataset.clientId);
            const scope = event.currentTarget.dataset.scope;
            const input = row.querySelector('input[data-scope="' + scope + '"]');
            const raw = input.value.trim().replace(',', '.');
            if (!/^-?\d+(\.\d{1,2})?$/.test(raw)) { Espo.Ui.error('Inserire un importo con massimo due decimali.'); return; }
            const amount = Number(raw);
            if (amount === client[scope]) return;
            this.saving = true;
            this.$el.find('button, input').prop('disabled', true);
            try {
                this.totals = await Espo.Ajax.postRequest('InvitoAFatturare/action/ripartisciCliente', {id: this.model.id, clientId: client.id, amount: amount, scope: scope, version: client.version});
                await this.model.fetch();
                const panels = this.getParentView();
                const lines = panels && panels.getView('righeProvvigionali');
                if (lines && lines.collection) { await lines.collection.fetch(); await lines.reRender(); }
                else this.model.trigger('update-related:righeProvvigionali');
                await this.loadTotals();
                Espo.Ui.success('Importo da Invito salvato e ripartito sulle voci.');
            } finally {
                this.saving = false;
                this.$el.find('button, input').prop('disabled', false);
            }
        },
        data: function () {
            const format = n => new Intl.NumberFormat('it-IT', {style: 'currency', currency: 'EUR'}).format(n || 0);
            const labels = {plus: 'Provvigioni Plus', minus: 'Provvigioni Minus', saldoPlusMinus: 'Saldo provvigioni Plus/Minus', storni: 'Rettifiche provvigionali', premi: 'Premi e bonus', altre: 'Altre provvigioni'};
            return {
                clienti: (this.totals.clienti || []).map(c => ({id: c.id, name: c.name, contracts: c.contracts || [], count: c.count, original: format(c.original), total: format(c.total), commissionTotal: format(Math.round((c.other + c.premi) * 100) / 100), input: c.other.toFixed(2).replace('.', ','), other: format(c.other), premi: format(c.premi), premiInput: c.premi.toFixed(2).replace('.', ','), premiEditable: c.premiEditable, plusBonus: format(c.plusMinusOriginal), plusMinus: format(c.plusMinus), plusMinusInput: c.plusMinus.toFixed(2).replace('.', ','), otherEditable: c.otherEditable, plusMinusEditable: c.plusMinusEditable, difference: format(c.difference), editable: c.editable})),
                totaleClienti: format(this.totals.totale), totaleCommissioni: format((this.totals.totale || 0) - (this.totals.saldoPlusMinus || 0)), totaleOther: format((this.totals.totale || 0) - (this.totals.saldoPlusMinus || 0) - (this.totals.premi || 0)), totalePlusMinus: format(this.totals.saldoPlusMinus), totalePremi: format(this.totals.premi), totalePlusBonus: format((this.totals.clienti || []).reduce((sum, c) => sum + Math.round((c.plusMinusOriginal || 0) * 100), 0) / 100),
                totals: Object.keys(labels).map(k => ({label: labels[k], value: format(this.totals[k])}))
            };
        }
    });
});
