<?php

declare(strict_types=1);

namespace Papier\Elements;

use Papier\Ui\Layout\Context;

/**
 * An element that reads the theme of the document.
 *
 * When the document has a theme, {@see \Papier\Structure\PdfPage::add()}
 * hands the element a rendering context just before it calls `render()`.
 * The element takes from the theme only what no explicit call has set.
 *
 * An element that does not implement this interface is drawn as before,
 * theme or no theme.  An element that implements it is drawn as before when
 * the document has no theme: `applyTheme()` is then never called.
 */
interface Themable
{
    /**
     * Receive the theme in force for the `render()` call that follows.
     *
     * The context is good for that one call: an element that is added to
     * another page later is handed the context of that page.
     */
    public function applyTheme(Context $context): void;
}
