import template from './sw-order-detail.html.twig';
import Feature from '../../../../helper/feature.helper';

const { Criteria } = Shopware.Data;

Shopware.Component.override('sw-order-detail', {
    template,
    data() {
        return {
            isLoading: false,
            pairings: null,
            sortBy: 'createdAt',
            sortDirection: 'DESC',
            naturalSorting: true
        }
    },
    methods: {
        createdComponent() {
            this.$super('createdComponent');
            this.isLoading = true;
            this.getPairingList();
            // The core calls createdComponent() again when the order id changes on the
            // same instance: remove first, so the listener is never registered twice.
            this.removeTwintListeners();
            if (Feature.isActive('6.7.0.0')) {
                Shopware.Utils.EventBus.on('save-edits', this.onSaveEdits);
            }
            else{
                this.$root.$on('save-edits', this.onSaveEdits);
            }
        },
        removeTwintListeners() {
            if (Feature.isActive('6.7.0.0')) {
                Shopware.Utils.EventBus.off('save-edits', this.onSaveEdits);
            }
            else{
                this.$root.$off('save-edits', this.onSaveEdits);
            }
        },
        beforeDestroyComponent() {
            // Called by the core when the order page is left (beforeDestroy on Vue 2 /
            // Shopware 6.5, beforeUnmount on Vue 3 / Shopware 6.6+). The listener used to be
            // removed in a destroyed() hook, which Vue 3 never calls: every order page opened
            // in the same admin session kept its listener, and after a refund each of them
            // saved its own, already deleted order version ("Version ... does not exist").
            this.removeTwintListeners();

            return this.$super('beforeDestroyComponent');
        },
        getPairingList() {
            this.naturalSorting = this.sortBy === 'createdAt';
            const criteria = new Criteria();
            criteria.addSorting(Criteria.sort(this.sortBy, this.sortDirection, this.naturalSorting));
            criteria.addAssociation('order');
            criteria.addFilter(Criteria.equals('order.id', this.orderId))

            this.isLoading = true;
            this.twintPairingRepository.search(criteria).then((pairings) => {
                this.pairings = pairings;
                this.isLoading = false;
            }).catch(() => {
                this.isLoading = false;
            });;
        },
        async onSaveEdits() {
            const result = await this.$super('onSaveEdits');
            return result;
        }
    },
    computed: {
        twintPairingRepository() {
            return this.repositoryFactory.create('twint_pairing');
        },
        isTwintOrder() {
            let transactions = this.order?.transactions ?? [];

            for (let transaction of transactions) {
                if (transaction.paymentMethod.handlerIdentifier.includes('twint.')) {
                    return true;
                }
            }

            return false;
        }
    }
});
