<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\PlayerMapProjection;
use PHPUnit\Framework\TestCase;

/**
 * Pins the playermap projection: the same offsets, scales and axis
 * swap as the classic map layout, with map 530 split by its parts.
 */
final class PlayerMapProjectionTest extends TestCase
{
    public function testProjectsEasternKingdoms(): void
    {
        // x=-8913, y=555: scale 0.025140 -> xpos -224, ypos 14.
        self::assertSame(
            ['x' => 738, 'y' => 515, 'layer' => 0],
            PlayerMapProjection::project(0, -8913.2, 554.6),
        );
    }

    public function testProjectsKalimdor(): void
    {
        // x=1629, y=-4373: xpos 41, ypos -110.
        self::assertSame(
            ['x' => 304, 'y' => 357, 'layer' => 0],
            PlayerMapProjection::project(1, 1629.4, -4373.4),
        );
    }

    public function testProjectsNorthrend(): void
    {
        // x=1000, y=1000: scale 0.050085 -> xpos 50, ypos 50.
        self::assertSame(
            ['x' => 455, 'y' => 592, 'layer' => 2],
            PlayerMapProjection::project(571, 1000.0, 1000.0),
        );
    }

    public function testProjectsOutland(): void
    {
        // 0,0 -> offset -3070,-1265 -> xpos -158, ypos -65.
        self::assertSame(
            ['x' => 749, 'y' => 387, 'layer' => 1],
            PlayerMapProjection::project(530, 0.0, 0.0),
        );
    }

    public function testProjectsEversongAsPartOfOutlandSheet(): void
    {
        // x=6000, y=-2000 -> -4349, 4357 -> xpos -109, ypos 110.
        self::assertSame(
            ['x' => 748, 'y' => 193, 'layer' => 1],
            PlayerMapProjection::project(530, 6000.0, -2000.0),
        );
    }

    public function testProjectsAzuremystAsPartOfOutlandSheet(): void
    {
        // x=-2500, y=-12000 -> 1461, 1931 -> xpos 37, ypos 49.
        self::assertSame(
            ['x' => 54, 'y' => 224, 'layer' => 1],
            PlayerMapProjection::project(530, -2500.0, -12000.0),
        );
    }

    public function testProjectsScarletEnclaveOnEasternKingdoms(): void
    {
        // x=2355, y=-5662 -> 0, 0 -> xpos 0, ypos 0.
        self::assertSame(
            ['x' => 896, 'y' => 232, 'layer' => 0],
            PlayerMapProjection::project(609, 2355.0, -5662.0),
        );
    }

    public function testInstanceMapsHaveNoWorldPosition(): void
    {
        self::assertNull(PlayerMapProjection::project(33, 100.0, 100.0));
        self::assertNull(PlayerMapProjection::project(533, 0.0, 0.0));
    }

    public function testInsideStageRejectsNullAndOutOfBounds(): void
    {
        self::assertFalse(PlayerMapProjection::insideStage(null));
        self::assertFalse(PlayerMapProjection::insideStage(['x' => -5, 'y' => 10, 'layer' => 0]));
        self::assertFalse(PlayerMapProjection::insideStage(['x' => 10, 'y' => 800, 'layer' => 0]));
        self::assertTrue(PlayerMapProjection::insideStage(['x' => 10, 'y' => 10, 'layer' => 0]));
    }
}
