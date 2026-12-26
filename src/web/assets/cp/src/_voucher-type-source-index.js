// Voucher type sources used to be keyed by ID, and each source still carries that key. Craft keeps the selected source and
// each source's view, sorting and columns in the browser by key, so find those under the old key as well.
export default Craft.BaseElementIndex.extend({
    currentSourceKeys: null,

    initSources: function($sources) {
        if (typeof $sources === 'undefined') {
            $sources = this.findSources();
        }

        this.currentSourceKeys = {};

        var sourceStates = Object.assign({}, this.sourceStates);
        var hasOldState = false;

        for (var i = 0; i < $sources.length; i++) {
            var $source = $($sources[i]);
            var legacyKey = $source.data('legacy-key');

            if (!legacyKey) {
                continue;
            }

            var key = $source.data('key');

            this.currentSourceKeys[legacyKey] = key;

            if (typeof sourceStates[legacyKey] !== 'undefined') {
                if (typeof sourceStates[key] === 'undefined') {
                    sourceStates[key] = sourceStates[legacyKey];
                }

                delete sourceStates[legacyKey];
                hasOldState = true;
            }
        }

        if (hasOldState) {
            this.sourceStates = sourceStates;
        }

        return this.base($sources);
    },

    getSourceByKey: function(key) {
        return this.base(key) || this.base(this.currentSourceKeys[key]);
    }
});
