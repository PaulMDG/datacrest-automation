<?php

namespace Datacrest\Automation\Foundation\Ai;

/** A provider that can turn short texts into embedding vectors (used for "same meaning" duplicate checks). */
interface EmbeddingProvider
{
    /**
     * @param list<string> $inputs
     *
     * @return array{vectors: list<list<float>>, tokens: int, model: string} one vector per input, same order
     */
    public function embed(array $inputs, string $model, int $dimensions): array;
}
