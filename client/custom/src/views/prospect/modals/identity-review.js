define('custom:views/prospect/modals/identity-review', ['views/modals/edit'], function (Dep) {
    return Dep.extend({
        setup: function () {
            Dep.prototype.setup.call(this);
            this.buttonList.forEach(button => {
                if (button.name === 'save') button.label = 'Conferma e continua';
            });
        },

        actionSave: function (data) {
            const editView = this.getRecordView();
            const save = editView.save;
            // Solo questa verifica accetta dati già corretti; gli altri salvataggi restano invariati.
            editView.save = function (options) {
                return save.call(this, {...(options || {}), skipNotModifiedWarning: true})
                    .catch(reason => {
                        if (reason !== 'notModified') throw reason;
                        if (this.validate()) {
                            this.afterNotValid();
                            this.lastSaveCancelReason = 'invalid';
                            throw 'invalid';
                        }
                        this.lastSaveCancelReason = null;
                        return this.model;
                    });
            };
            try {
                return Dep.prototype.actionSave.call(this, data);
            } finally {
                editView.save = save;
            }
        },
    });
});
