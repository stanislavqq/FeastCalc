<?php

namespace App\Service\Table;

use App\Service\Fiscal\Check;

interface TableGeneratorInterface
{
    public function generate(string $savePath): void;

    public function setPersonCount(int $count): self;

    public function setTotal(Check $check): self;

    /**
     * @param \App\Service\Fiscal\CheckItem[] $items
     */
    public function setCheckItems(array $items): self;
}
