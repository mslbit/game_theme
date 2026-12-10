/**
 * Signup coupon popup.
 *
 * The dialog is drawn by this module instead of Magento_Ui/js/modal/modal.
 * The stock modal scrolls the whole dialog inside .modal-inner-wrap, which
 * puts a horizontal scrollbar under the popup (both the confetti and the
 * pocket bulge overflow horizontally) and cannot keep the pocket pinned while
 * the coupon list scrolls on its own.
 *
 * Two modes on one template:
 *  - register: rules whose sales_rule.coupon_type = SIGNUP_COUPON, shown to
 *              guests. Read straight from the DB so a cache flush cannot drop
 *              it;
 *  - issued:   coupons created for the customer on their first login, read
 *              from the signup-coupons customer-data section.
 *
 * "Already seen" lives in sessionStorage: clicking "Go to register" keeps it
 * across the navigation, but closing the browser clears it and the popup comes
 * back for the next session.
 */
define([
    'jquery',
    'underscore',
    'ko',
    'uiComponent',
    'Magento_Customer/js/customer-data'
], function ($, _, ko, Component, customerData) {
    'use strict';

    //  Pocket burst constants - the stylesheet owns the motion, these only
    //  feed it the per-piece random variables.
    var CONFETTI_COUNT = 28,
        CONFETTI_COLORS = [
            '#ffcf4a', '#ff7b54', '#66d6ff', '#b48cff', '#fff176', '#5ce6b8', '#ff8ac6',
            '#8fd7ff', '#ffd166', '#ef476f', '#06d6a0', '#7b61ff', '#ffa3a3', '#fff3a0',
            '#72f1d7', '#ff9bd2', '#9bd6ff', '#ffc857', '#ff6b6b', '#4ecdc4', '#f7fff7',
            '#ffe66d', '#ff70a6', '#70d6ff', '#caffbf', '#fdffb6', '#ffadad', '#bdb2ff'
        ],
        STORAGE_REGISTER = 'pgsc-register-seen',
        STORAGE_ISSUED_PREFIX = 'pgsc-issued-',
        BODY_LOCK_CLASS = 'pgsc-popup-open';

    /**
     * Session-scoped memory. sessionStorage throws when the browser blocks it
     * (some private modes), which is treated as "remember nothing".
     */
    var session = {
        get: function (key) {
            try {
                return sessionStorage.getItem(key);
            } catch (e) {
                return null;
            }
        },

        set: function (key) {
            try {
                sessionStorage.setItem(key, '1');
            } catch (e) {
                //  Nothing to fall back to: without memory the popup just shows
                //  again next time, which is the safer failure.
            }
        }
    };

    return Component.extend({
        defaults: {
            template: 'PortGame_SignupCoupon/signup-popup',
            registerRules: [],
            labels: {},
            registerUrl: '',
            accountUrl: '',
            mode: 'register',
            playing: false,
            isOpen: false
        },

        /** @api */
        initObservable: function () {
            this._super();
            this.observe(['mode', 'playing', 'isOpen']);
            this.coupons = ko.observable([]);
            this.copiedCode = ko.observable('');
            this.confettiPieces = ko.observableArray(this.buildConfetti());

            var self = this;

            //  Headline / note / button copy and target, per mode. All strings
            //  are translated server side and handed over by the block.
            this.headingText = ko.pureComputed(function () {
                return self.getLabel('heading');
            });
            this.noteText = ko.pureComputed(function () {
                return self.getLabel('note');
            });
            this.ctaText = ko.pureComputed(function () {
                return self.getLabel('cta');
            });
            this.tagLabel = ko.pureComputed(function () {
                return self.getLabel('tag');
            });
            this.ctaUrl = ko.pureComputed(function () {
                return (self.mode() === 'issued' ? self.accountUrl : self.registerUrl) || '#';
            });

            return this;
        },

        /** @api */
        initialize: function () {
            this._super();
            _.bindAll(this, 'onKeydown', 'refresh');

            this.customer = customerData.get('customer');
            this.signupSection = customerData.get('signup-coupons');

            //  Both sections resolve asynchronously and either of them can be
            //  the last to arrive, so every change re-runs the whole decision.
            this.customer.subscribe(this.refresh);
            this.signupSection.subscribe(this.refresh);

            this.refresh();
        },

        /**
         * Re-read both sections and decide what to show. Kept separate from
         * evaluate() so subscribers cannot pass a partial snapshot.
         */
        refresh: function () {
            this.evaluate(this.customer(), this.signupSection());
        },

        /**
         * Decide whether the dialog should open.
         *
         * @param {Object} customer - snapshot of the 'customer' section
         * @param {Object} section  - snapshot of the 'signup-coupons' section
         */
        evaluate: function (customer, section) {
            var isLoggedIn = !!(customer && customer.fullname),
                coupons = section && section.coupons ? section.coupons : [],
                fresh;

            if (isLoggedIn && section && section.just_issued) {
                //  Only pop for codes actually created on this request, so a
                //  previously earned coupon cannot re-trigger the dialog.
                fresh = _.filter(coupons, function (coupon) {
                    return !!coupon.is_new;
                });

                if (fresh.length > 0 && !this.wasShown(fresh)) {
                    this.mode('issued');
                    this.coupons(fresh);
                    this.openPopup();
                }
            } else if (!isLoggedIn && this.registerRules.length > 0) {
                if (session.get(STORAGE_REGISTER) === null) {
                    this.mode('register');
                    this.openPopup();
                }
            }
        },

        //  _____________________________________________
        //  Dialog visibility - this module owns the DOM
        //  _____________________________________________

        openPopup: function () {
            this.randomizeConfetti();

            //  playing 先于 isOpen 置位：overlay 节点是 isOpen 绑定新建的，第一次绘制
            //  就已经带上 --play，不会出现"先画成品再回头播动画"的闪烁。
            this.playing(true);
            this.isOpen(true);
            this.lockBody();
            $(document).on('keydown.pgsc-signup', this.onKeydown);
        },

        /** Close and record that this content has been seen. */
        closePopup: function () {
            this.rememberDismissed();
            this.hidePopup();
        },

        hidePopup: function () {
            this.isOpen(false);
            this.playing(false);
            this.unlockBody();
            $(document).off('keydown.pgsc-signup', this.onKeydown);
        },

        /**
         * "Go to register" / "My Coupons": remember first, then let the link
         * navigate. Returning true keeps the default anchor behaviour.
         */
        onCtaClick: function () {
            this.rememberDismissed();
            this.hidePopup();

            return true;
        },

        onKeydown: function (event) {
            if (event.which === 27) {
                this.closePopup();
            }
        },

        lockBody: function () {
            $('body').addClass(BODY_LOCK_CLASS);
        },

        unlockBody: function () {
            $('body').removeClass(BODY_LOCK_CLASS);
        },

        //  _____________________________________________
        //  Per-session memory
        //  _____________________________________________

        /**
         * Codes currently on screen, joined into a stable key.
         *
         * @param {Array} coupons
         * @return {String}
         */
        codesKey: function (coupons) {
            return _.map(coupons || [], function (coupon) {
                return coupon.code;
            }).sort().join(',');
        },

        /** @param {Array} coupons @return {Boolean} */
        wasShown: function (coupons) {
            var codes = this.codesKey(coupons);

            return codes === '' || session.get(STORAGE_ISSUED_PREFIX + codes) !== null;
        },

        /** Remember whatever mode is on screen for the rest of the session. */
        rememberDismissed: function () {
            if (this.mode() === 'issued') {
                session.set(STORAGE_ISSUED_PREFIX + this.codesKey(this.coupons()));
            } else {
                session.set(STORAGE_REGISTER);
            }
        },

        //  _____________________________________________
        //  Labels
        //  _____________________________________________

        /**
         * Mode-prefixed label lookup: issuedHeading / registerHeading,
         * falling back to the shared key.
         *
         * @param {String} key
         * @return {String}
         */
        getLabel: function (key) {
            var labels = this.labels || {},
                name = (this.mode() === 'issued' ? 'issued' : 'register')
                    + key.charAt(0).toUpperCase()
                    + key.slice(1);

            return labels[name] || labels[key] || '';
        },

        //  _____________________________________________
        //  Pocket burst
        //  _____________________________________________

        /** @return {Array} confetti pieces with their own random variables */
        buildConfetti: function () {
            var pieces = [],
                i;

            for (i = 0; i < CONFETTI_COUNT; i++) {
                pieces.push({
                    style: ko.observable(this.confettiStyle())
                });
            }

            return pieces;
        },

        /** Re-roll every piece so a reopen does not repeat the same scatter. */
        randomizeConfetti: function () {
            _.each(this.confettiPieces(), function (piece) {
                piece.style(this.confettiStyle());
            }, this);
        },

        /**
         * Per-piece custom properties, as an inline style string: LESS cannot
         * interpolate them and the KO style binding does not accept names
         * starting with "--".
         *
         * Ranges follow the reference site (|r| 220..470, duration 1.82..2.36s);
         * its delay starts at 0.05s, ours is shifted later so the burst lands
         * after the dialog has scaled in. x and y are scaled to our shell: the
         * stage clips its overflow, so a piece may not travel further than the
         * ~318px to a side or the ~340px from the mouth to the top edge.
         *
         * @return {String}
         */
        confettiStyle: function () {
            return [
                '--x:' + Math.round((Math.random() * 204 + 96) * (Math.random() < 0.5 ? -1 : 1)) + 'px',
                '--y:-' + Math.round(Math.random() * 226 + 86) + 'px',
                '--r:' + Math.round((Math.random() * 250 + 220) * (Math.random() < 0.5 ? -1 : 1)) + 'deg',
                '--delay:' + (Math.random() * 0.48 + 0.20).toFixed(2) + 's',
                '--duration:' + (Math.random() * 0.54 + 1.82).toFixed(2) + 's',
                '--color:' + CONFETTI_COLORS[Math.floor(Math.random() * CONFETTI_COLORS.length)]
            ].join(';');
        },

        //  _____________________________________________
        //  Issued mode helpers
        //  _____________________________________________

        /** @param {String} code */
        copyCode: function (code) {
            var self = this;

            this.copiedCode(code);

            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(code).catch(function () {
                    //  Clipboard may be blocked (insecure origin, permissions);
                    //  the code is on screen anyway.
                });
            }

            setTimeout(function () {
                if (self.copiedCode() === code) {
                    self.copiedCode('');
                }
            }, 1500);
        }
    });
});
