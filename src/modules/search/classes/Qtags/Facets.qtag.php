<?php

namespace Quanta\Qtags;

use Quanta\Common\SearchView;

class Facets extends Qtag
{
    public function render()
    {
        return SearchView::render($this->env, (string) $this->getTarget());
    }
}
