<?php

namespace CoreIntegration\LaravelApi\Contracts;

use CoreIntegration\LaravelApi\Resources\CustomActionContext;

/** An explicitly registered RPC-style operation exposed under a resource. */
interface CustomAction
{
    /**
     * @return mixed array|Model|Arrayable|null — Models are serialized through the resource definition
     */
    public function handle(CustomActionContext $context): mixed;
}
