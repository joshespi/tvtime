<?php

namespace App\View\Components;

use Illuminate\View\Component;
use Illuminate\View\View;

class AppLayout extends Component
{
    /**
     * @param  string|null  $title  Page name for the browser tab / app switcher;
     *                              the app name is appended by the head partial.
     * @param  string|null  $heading  On-page <h1> when it should differ from
     *                                $title. Pages needing markup after the
     *                                heading pass a `headingSuffix` slot; ones
     *                                needing a different header altogether pass
     *                                a `header` slot.
     * @param  string  $width  Tailwind max-width for the header row, so a narrow
     *                         page's title lines up with its content.
     * @param  string  $spacing  Tailwind vertical rhythm between the page's
     *                           top-level blocks.
     */
    public function __construct(
        public ?string $title = null,
        public ?string $heading = null,
        public string $width = 'max-w-7xl',
        public string $spacing = 'space-y-4',
    ) {}

    /**
     * Get the view / contents that represents the component.
     */
    public function render(): View
    {
        return view('layouts.app');
    }
}
