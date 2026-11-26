<?php

namespace Datacrest\Automation\Foundation\Ai;

/** A model provider. Implementations retry transport errors themselves and throw AiException when they give up. */
interface AiProvider
{
    public function complete(AiRequest $request, string $model): ProviderResponse;

    /** Cheap reachability check (no tokens used). Returns null when OK, otherwise a short reason. */
    public function ping(): ?string;
}
