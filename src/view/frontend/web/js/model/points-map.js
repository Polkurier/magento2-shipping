/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
/**
 * The pickup point map, for any storefront page with shipping methods: open() shows it in a dialog
 * for one shipping method and hands back the point the customer picks. Its settings come from the
 * checkout's configuration, or on other pages from the polkurier_points_map layout handle.
 */
define([
    'mage/translate',
    'Magento_Ui/js/modal/alert',
    'Polkurier_Shipping/js/points-map-widget'
], function ($t, alert, pointsMapWidget) {
    'use strict';

    let widget = null,
        pageSettings = null;

    /**
     * Loads the map widget into the page once.
     *
     * @param {String} base
     * @returns {Promise}
     */
    function loadWidget(base) {
        if (widget === null) {
            widget = pointsMapWidget.loadInto(document, base).catch(function (error) {
                widget = null;

                return Promise.reject(error);
            });
        }

        return widget;
    }

    function getSettings() {
        return pageSettings || (window.checkoutConfig || {}).pickupPoints || {};
    }

    return {
        /**
         * @param {Object} settings as the polkurier_points_map layout handle puts them on the page
         */
        setSettings: function (settings) {
            pageSettings = settings;
        },

        /**
         * Opens the map for the shipping method.
         *
         * @param {{shippingMethod: String, searchQuery: String}} options the method, e.g.
         *     "polkurier_DPD", and where the map starts looking, such as the address's postcode
         * @param {Function} onChoose given the point the customer picks: {id, label, cod}, where the
         *     label is its name and address and cod whether it takes cash on delivery, as the map says
         */
        open: function (options, onChoose) {
            const settings = getSettings(),
                prefix = settings.carrierCode + '_',
                method = String(options.shippingMethod || ''),
                pointMethod = method.indexOf(prefix) === 0
                    ? (settings.methods || {})[method.slice(prefix.length)]
                    : null;

            if (!pointMethod) {
                alert({content: $t('The pickup point map could not be loaded. Try again later.')});

                return;
            }
            pointsMapWidget.fetchFreshToken(settings).then(function () {
                return loadWidget(settings.baseUrl);
            }).then(function () {
                const map = new window.POLKURIER.PointsMap({
                    token: settings.token,
                    baseUrl: settings.baseUrl,
                    providers: pointMethod.providers,
                    functions: settings.functions,
                    latitude: settings.latitude,
                    longitude: settings.longitude,
                    zoom: settings.zoom,
                    showList: settings.showList,
                    showSearchInput: settings.showSearch,
                    searchQuery: options.searchQuery || ''
                });

                map.onConfirm(function (point) {
                    onChoose({id: point.id, label: pointsMapWidget.formatLabel(point), cod: point.cod});
                    map.closeMapDialog();
                });
                map.showMapDialog();
            }).catch(function () {
                // Also when the widget fails to start once loaded.
                alert({content: $t('The pickup point map could not be loaded. Try again later.')});
            });
        }
    };
});
