define('custom:views/modals/select-product-for-quote', ['views/modals/select-records'], function (Dep) {
    return Dep.extend({
        setup: function () {
            this.options = Object.assign({}, this.options, {scope: 'Product', entityType: 'Product', createButton: false});
            const filters = Object.assign({}, this.options.filters || {});
            this.contractCategory = filters.category;
            delete filters.category;
            this.options.filters = filters;
            Dep.prototype.setup.call(this);
        },
        setupSearch: function () {
            const category = this.contractCategory;
            if (category && category.value) {
                const getWhere = this.collection.getWhere.bind(this.collection);
                this.collection.getWhere = function () {
                    const selectedCategory = {type: 'inCategory', attribute: 'category', value: category.value};
                    const productScope = category.includeArielGifts ? {
                        type: 'withArielGifts', attribute: 'categoryId', value: category.value
                    } : selectedCategory;
                    return (getWhere() || []).concat([productScope]);
                };
            }
            Dep.prototype.setupSearch.call(this);
        },
    });
});
