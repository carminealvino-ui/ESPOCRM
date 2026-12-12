/* global define, Espo */

define('custom:views/notification/badge', ['views/notification/badge'], function (BadgeModule) {

    const Parent = BadgeModule.default || BadgeModule;

    /** Un promemoria aperto alla volta, in ordine di scadenza. */
    return class PopupNotificationBadgeView extends Parent {

        afterRender() {
            this.wipeCollapsedOncePerSession();
            if (!this.reminderQueueListener) {
                this.reminderQueueListener = event => this.advanceReminderQueue(event.detail || {});
                window.addEventListener('crm:reminder-next', this.reminderQueueListener);
                this.once('remove', () => window.removeEventListener('crm:reminder-next', this.reminderQueueListener));
            }

            if (typeof Parent.prototype.afterRender === 'function') {
                Parent.prototype.afterRender.call(this);
            }
        }

        getCollapsedStorageKey(id) {
            return 'popupNotificationCollapsed-' + id;
        }

        getDeferredReminders() {
            try {
                return JSON.parse(sessionStorage.getItem('crmPopupDeferredV1') || '{}') || {};
            }
            catch (e) {
                return {};
            }
        }

        setDeferredReminder(id, until) {
            if (!id) return;
            const deferred = this.getDeferredReminders();
            deferred[id] = until;
            try {
                sessionStorage.setItem('crmPopupDeferredV1', JSON.stringify(deferred));
            }
            catch (e) {
                // La coda continua a funzionare nella pagina corrente.
                this.memoryDeferredReminders = deferred;
            }
        }

        async showPopupNotification(type, item, isNotFirstCheck = false) {
            if (type !== 'event') return super.showPopupNotification(type, item, isNotFirstCheck);
            const id = String(item.id || item.notificationId || '');
            if (this.reminderPopupOpening || (this.activeReminderId && this.activeReminderId !== id)) return;
            const visible = (this.shownNotificationIds || []).some(fullId =>
                String(fullId).startsWith('event_') && this.getPopupNotificationView(fullId));
            if (visible) return;
            this.activeReminderId = id;
            this.reminderPopupOpening = true;
            try {
                await super.showPopupNotification(type, item, isNotFirstCheck);
            } catch (error) {
                if (this.activeReminderId === id) this.activeReminderId = null;
                throw error;
            } finally {
                this.reminderPopupOpening = false;
            }
        }

        advanceReminderQueue(detail) {
            const id = String(detail.id || this.activeReminderId || '');
            if (this.activeReminderId && id !== this.activeReminderId) return;
            if (detail.kind === 'opportunity-pending') {
                this.pendingOpportunityReminderId = id;
                return;
            }
            if (detail.kind === 'opportunity-save-failed') {
                if (this.pendingOpportunityReminderId === id) this.pendingOpportunityReminderId = null;
                return;
            }
            if (this.pendingOpportunityReminderId) {
                if (this.pendingOpportunityReminderId !== id) return;
                this.pendingOpportunityReminderId = null;
            }
            if (id) {
                // Nascondi rinvia la sola visualizzazione; non cambia la scadenza CRM.
                this.setDeferredReminder(id, Date.now() + (detail.kind === 'completed' ? 60000 : 30 * 60000));
            }
            this.activeReminderId = null;
            this.fetchNextPopupNotification();
        }

        wipeCollapsedOncePerSession() {
            const flag = 'espoPopupCollapsedWipedSessionV5';

            try {
                if (sessionStorage.getItem(flag) === '1') {
                    return;
                }
            }
            catch (e) {
                // sessionStorage non disponibile: wipe comunque una volta
            }

            this.wipeAllCollapsedPopupState();

            try {
                sessionStorage.setItem(flag, '1');
            }
            catch (e2) {
                // ignore
            }
        }

        wipeAllCollapsedPopupState() {
            const markers = [
                'popupNotificationCollapsed-',
                'messageClosePopupNotificationId',
                'messageCollapsePopupNotificationId',
                'messageExpandPopupNotificationId',
            ];

            const toRemove = [];

            for (let i = 0; i < localStorage.length; i++) {
                const key = localStorage.key(i);

                if (!key) {
                    continue;
                }

                for (let m = 0; m < markers.length; m++) {
                    if (key.indexOf(markers[m]) !== -1) {
                        toRemove.push(key);
                        break;
                    }
                }
            }

            toRemove.forEach(key => {
                try {
                    localStorage.removeItem(key);
                }
                catch (e) {
                    // ignore
                }
            });

            if (toRemove.length) {
                console.info('[popup] wiped collapsed/close keys:', toRemove.length);
            }
        }

        shouldPollGroupedPopupNotifications() {
            const eventMeta = (this.popupNotificationsData && this.popupNotificationsData.event) || {};

            if (eventMeta.useWebSocket === false) {
                return true;
            }

            return !this.useWebSocket;
        }

        checkGroupedPopupNotifications() {
            this.fetchNextPopupNotification();

            if (!this.shouldPollGroupedPopupNotifications()) {
                return;
            }

            this.groupedTimeout = setTimeout(
                () => this.checkGroupedPopupNotifications(),
                this.groupedCheckInterval * 1000
            );
        }

        fetchNextPopupNotification() {
            if (this.checkBypass() || this.reminderRequestInFlight || this.pendingOpportunityReminderId || this.activeReminderId || this.reminderPopupOpening) return;
            this.reminderRequestInFlight = true;

            Espo.Ajax.getRequest('PopupNotification/action/grouped')
                .then(result => {
                    // Anche una richiesta iniziata prima del salvataggio deve attendere l'opportunità.
                    if (this.pendingOpportunityReminderId) return;
                    const items = [];
                    Object.keys(result || {}).forEach(type => {
                        (result[type] || []).forEach(item => {
                            if (item) items.push({type, item, id: String(item.id || item.notificationId || '')});
                        });
                    });
                    // The visible popup owns the slot until its explicit completion/hide event.
                    if (this.activeReminderId || this.reminderPopupOpening) return;

                    const now = Date.now();
                    const deferred = Object.assign({}, this.getDeferredReminders(), this.memoryDeferredReminders || {});
                    const next = items.find(entry => !entry.id || !deferred[entry.id] || deferred[entry.id] <= now);
                    if (!next) return;

                    this.activeReminderId = next.id;
                    const fullId = next.type + '_' + next.id;
                    const closedIndex = this.closedNotificationIds.indexOf(fullId);
                    if (closedIndex !== -1) this.closedNotificationIds.splice(closedIndex, 1);
                    return this.showPopupNotification(next.type, next.item, true);
                })
                .catch(err => console.error('PopupNotification/action/grouped failed', err))
                .finally(() => {
                    this.reminderRequestInFlight = false;
                });
        }
    };
});
