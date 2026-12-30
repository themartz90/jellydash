<?php

declare(strict_types=1);

namespace Mk\Framework\Arrs;

interface ArrTransport
{
    public function request(ArrHttpRequest $request): ArrHttpResponse;
}
