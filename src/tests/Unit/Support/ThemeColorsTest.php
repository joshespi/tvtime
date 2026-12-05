<?php

namespace Tests\Unit\Support;

use Tests\TestCase;

/**
 * Browser chrome colors (theme-color meta, PWA manifest) must come from the
 * same resources/paper.json that tailwind.config.js uses for gray-50/900, so
 * a palette swap can't leave them drifting.
 */
class ThemeColorsTest extends TestCase
{
    public function test_theme_colors_come_from_paper_palette(): void
    {
        $paper = json_decode(file_get_contents(resource_path('paper.json')), true);

        $this->assertSame(
            ['light' => $paper['50'], 'dark' => $paper['900']],
            config('app.theme_colors'),
        );
    }
}
