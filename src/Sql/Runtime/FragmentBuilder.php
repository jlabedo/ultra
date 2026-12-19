<?php

declare(strict_types=1);

namespace Ultra\Sql;

interface FragmentBuilder
{
    public function build(): Fragment;
}
