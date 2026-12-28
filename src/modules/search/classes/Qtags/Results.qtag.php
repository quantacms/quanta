<?php

namespace Quanta\Qtags;

use Quanta\Common\SearchView;

class Results extends Qtag
{
    public function render()
    {
        return SearchView::render($this->env);
    }
}
