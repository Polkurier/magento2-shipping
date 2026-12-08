/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
/**
 * Receives the map's settings from the polkurier_points_map layout handle.
 */
define(['Polkurier_Shipping/js/model/points-map'], function (pointsMap) {
    'use strict';

    return function (settings) {
        pointsMap.setSettings(settings);
    };
});
