<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\ViewModel;

use Magento\Framework\Serialize\Serializer\JsonHexTag;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Polkurier\Shipping\Model\PickupPoint\MapConfigProvider;

/**
 * The pickup point map's settings, put on a page by the polkurier_points_map layout handle for
 * Polkurier_Shipping/js/model/points-map to open the map with.
 */
readonly class PointsMap implements ArgumentInterface
{
    public function __construct(
        private MapConfigProvider $mapConfigProvider,
        private JsonHexTag $json,
    ) {}

    public function getSettingsJson(): string
    {
        return (string)$this->json->serialize($this->mapConfigProvider->getMapSettings());
    }
}
